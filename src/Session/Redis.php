<?php
/**
 * Readonly non-blocking sessions for Swoole
 *
 * @link https://www.egroupware.org
 * @author Ralf Becker <rb-At-egroupware.org>
 * @package swoolpush
 * @copyright (c) 2026 by Ralf Becker <rb-At-egroupware.org>
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\SwoolePush\Session;

/**
 * Readonly non-blocking sessions for Swoole, backed by a Redis Hash (one key per session,
 * "sess:$id", one field per value the main app's Redis session handler patches into it)
 *
 * Deliberately has NO knowledge of EGroupware\Api\Session's specific field-naming scheme
 * (eg. how it flattens $_SESSION[EGW_APPSESSION_VAR][$app][$location]) - every Hash field is
 * just unserialize()'d and set as a flat top-level $_SESSION key, same "agnostic to the actual
 * session structure" stance Files/Memcached already take via a plain session_decode(). Nothing
 * in this codebase reads open()'s returned array beyond exists()'s own null-check, so an exact
 * reconstruction of the live nested $_SESSION shape isn't needed - only "did this decode to
 * something", matching the other two backends' contract.
 *
 * $path selects direct-connect vs Sentinel-discovery mode:
 * - "host:port" (no "/") - connect directly to that Redis
 * - "sentinel1:26379,sentinel2:26379/mastergroupname" - discover the current master via
 *   RedisSentinel::getMasterAddrByName(), trying each listed sentinel in turn
 */
class Redis implements Backend
{
	protected $id;

	/**
	 * @var \Redis
	 */
	protected static $redis;
	protected static $save_path;

	/**
	 * Timestamp of the last successful call to the backend
	 *
	 * @var int
	 */
	protected static $last_success;

	/**
	 * How long the backend may stay unreachable before we give up and exit, to force a restart
	 * (eg. by Kubernetes) and thus a guaranteed fresh reconnect / master re-discovery.
	 *
	 * Mirrors Session\Memcached::BACKEND_DOWN_TIMEOUT's reasoning.
	 */
	const BACKEND_DOWN_TIMEOUT = 60;

	/**
	 * Constructor
	 *
	 * @param string $id
	 * @param string $path =null "host:port" or "sentinel1:26379[,sentinel2:26379]/mastergroupname",
	 *  default ini_get('session.save_path')
	 * @throws \RuntimeException
	 */
	function __construct($id, $path=null, $reconnect=false)
	{
		$this->id = $id;

		if (!isset(self::$redis) || $reconnect)
		{
			self::$save_path = $path ?? ini_get('session.save_path');
			self::connect();
		}
	}

	/**
	 * (Re-)connect, resolving self::$save_path to a real Redis master first if it looks like a
	 * Sentinel spec
	 */
	protected static function connect()
	{
		[$host, $port] = self::resolveMaster(self::$save_path);

		self::$redis = new \Redis();
		if (!self::$redis->connect($host, $port, 2.0))
		{
			throw new \Exception("Could not connect to Redis at $host:$port");
		}
		self::$last_success = time();
	}

	/**
	 * Resolve a configured save_path into [host, port] to actually connect to
	 *
	 * @param string $save_path
	 * @return array [$host, $port]
	 * @throws \RuntimeException if a Sentinel spec is given but no sentinel can name the master
	 */
	protected static function resolveMaster($save_path)
	{
		// plain "host:port" - direct connection, no Sentinel involved
		if (strpos($save_path, '/') === false)
		{
			[$host, $port] = array_pad(explode(':', $save_path), 2, 6379);
			return [$host, (int)$port];
		}

		// "sentinel1:26379[,sentinel2:26379,...]/mastergroupname"
		[$sentinels, $master_group] = explode('/', $save_path, 2);
		$last_exception = null;
		foreach (explode(',', $sentinels) as $host_port)
		{
			[$shost, $sport] = array_pad(explode(':', $host_port), 2, 26379);
			try
			{
				$sentinel = new \RedisSentinel(['host' => $shost, 'port' => (int)$sport, 'connectTimeout' => 2.0]);
				if (($addr = $sentinel->getMasterAddrByName($master_group)))
				{
					return [$addr[0], (int)$addr[1]];
				}
			}
			catch (\Exception $e)
			{
				$last_exception = $e;
			}
		}
		throw new \RuntimeException("Could not discover Redis master '$master_group' via any of '$sentinels'".
			($last_exception ? ': '.$last_exception->getMessage() : ''));
	}

	/**
	 * Check if given session exists
	 *
	 * @return bool
	 * @throws \Exception on failed connection AFTER reconnect
	 */
	public function exists()
	{
		try
		{
			return $this->open() !== null;
		}
		catch (\RuntimeException $e)
		{
			error_log(__METHOD__."() ".$e->getMessage());
			return false;
		}
	}

	/**
	 * Open session readonly and return its values
	 *
	 * @param bool $try_reconnect
	 * @return array
	 * @throws \RuntimeException if session is not found
	 * @throws \Exception on failed connection AFTER reconnect
	 */
	public function open(bool $try_reconnect=true)
	{
		if (session_status() !== PHP_SESSION_ACTIVE)
		{
			if (!session_start())
			{
				throw new \Exception('session_start() failed');
			}
		}
		$_SESSION = [];	// session_decode does NOT clear it, matching the other backends

		$key = $this->key();
		try
		{
			$fields = self::$redis->hGetAll($key);
			self::$last_success = time();
		}
		catch (\Exception $e)
		{
			if ($try_reconnect)
			{
				error_log(__METHOD__."('$key') ".$e->getMessage().' - trying to reconnect now');
				self::$redis = null;
				self::connect();
				return $this->open(false);
			}
			$down_for = time() - (self::$last_success ?? time());
			if ($down_for > self::BACKEND_DOWN_TIMEOUT)
			{
				error_log(__METHOD__."('$key') FATAL: redis backend unreachable for {$down_for}s (> ".
					self::BACKEND_DOWN_TIMEOUT."s), last error: ".$e->getMessage().' --> exiting to force a restart/reconnect');
				exit(1);
			}
			throw $e;
		}
		if (!$fields)
		{
			throw new \RuntimeException("Could not open session $this->id!");
		}
		foreach ($fields as $field => $raw)
		{
			$_SESSION[$field] = unserialize($raw);
		}
		return $_SESSION;
	}

	/**
	 * Get the Redis key used for the session
	 */
	protected function key()
	{
		return 'sess:'.$this->id;
	}
}
