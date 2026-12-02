<?php
/**
 * Readonly non-blocking sessions for Swoole
 *
 * @link https://www.egroupware.org
 * @author Ralf Becker <rb-At-egroupware.org>
 * @package swoolpush
 * @copyright (c) 2019-24 by Ralf Becker <rb-At-egroupware.org>
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\SwoolePush;

/**
 * Readonly non-blocking sessions for Swoole
 *
 * Tries one or more backends, IN ORDER, before giving up on a session-id. This allows running a
 * new backend (eg. redis) alongside the currently-active one (eg. memcache) for a subset of
 * accounts/instances - only if NONE of the configured backends have the session is it treated as
 * invalid - without having to switch every account over (or risk disturbing production) at once.
 *
 * Configure via `$session_backends` in config.inc.php, eg.:
 *   $session_backends = ['memcache', 'redis'];
 * (checks memcache first, falling back to redis). Falls back to the single handler PHP itself is
 * configured with (`session.save_handler`) if `$session_backends` isn't set - existing behaviour,
 * unchanged for anyone not using this.
 *
 * Optionally give each backend its own connection info via `$session_paths` (keyed by backend
 * name, not positional - order-independent), eg.:
 *   $session_paths = [
 *       'memcache' => 'memcached-0.memcached:11211,memcached-1.memcached:11211',
 *       'redis'    => 'sentinel-0.redis:26379,sentinel-1.redis:26379/mymaster',
 *   ];
 * A backend without an entry here falls back to its own default (eg. ini_get('session.save_path')
 * for memcache).
 */
class Session
{
	protected $id;

	/**
	 * @var Session\Backend[]
	 */
	protected $backends = [];

	/**
	 * Constructor
	 *
	 * @param string $id
	 * @param string|string[] $path =null path(s) for the backend(s) below, positionally matched -
	 *  a single string is used for every backend, an array gives a distinct path per backend
	 *  (a missing/null entry falls back to that backend's own default, eg.
	 *  ini_get('session.save_path') for memcache). Only relevant for explicit/test construction -
	 *  normal use lets each backend find its own connection info.
	 * @param string|string[] $handlers =null backend name(s) to try, in order - default
	 *  self::configuredBackends()
	 * @throws RuntimeException for an unknown backend name
	 */
	function __construct($id, $path=null, $handlers=null)
	{
		$this->id = $id;
		if (empty($handlers)) $handlers = self::configuredBackends();
		$handlers = (array)$handlers;
		$configured_paths = is_array($path) ? null : self::configuredPaths();	// only consulted if $path wasn't given explicitly
		$paths = is_array($path) ? $path : array_fill(0, count($handlers), $path);

		foreach (array_values($handlers) as $n => $handler)
		{
			$this->backends[] = self::createBackend($handler, $this->id,
				$paths[$n] ?? $configured_paths[$handler] ?? null);
		}
	}

	/**
	 * Instantiate a single named backend
	 *
	 * @param string $handler
	 * @param string $id
	 * @param string $path =null
	 * @return Session\Backend
	 * @throws RuntimeException for an unknown backend name
	 */
	protected static function createBackend($handler, $id, $path=null)
	{
		switch($handler)
		{
			case 'files':
				return new Session\Files($id, $path);

			case 'memcache':
			case 'memcached':
				return new Session\Memcached($id, $path);

			case 'redis':
				return new Session\Redis($id, $path);

			default:
				throw new RuntimeException("Not implemented session.save_handler=$handler!");
		}
	}

	/**
	 * Read $session_backends/$session_paths from config.inc.php, once per process
	 *
	 * Same file/mechanism as Credentials::getBearerToken()'s $bearer_token.
	 *
	 * @return array [$session_backends, $session_paths] - either may be null/empty if unset
	 */
	protected static function readConfig()
	{
		static $config = null;
		if (!isset($config))
		{
			$session_backends = $session_paths = null;
			$file = dirname(__DIR__).'/config.inc.php';
			if (is_readable($file))
			{
				include $file;
			}
			$config = [$session_backends, $session_paths];
		}
		return $config;
	}

	/**
	 * Which backend(s) to try, and in which order
	 *
	 * Falls back to the single handler PHP itself is configured with if $session_backends isn't
	 * set in config.inc.php - existing single-backend behaviour, unchanged by default.
	 *
	 * @return string[]
	 */
	protected static function configuredBackends()
	{
		[$session_backends] = self::readConfig();
		return !empty($session_backends) ? (array)$session_backends : [ini_get('session.save_handler')];
	}

	/**
	 * Per-backend connection info configured via $session_paths in config.inc.php, keyed by
	 * backend name
	 *
	 * @return array
	 */
	protected static function configuredPaths()
	{
		[, $session_paths] = self::readConfig();
		return (array)$session_paths;
	}

	/**
	 * Check if given session exists in any configured backend
	 *
	 * Tries backends in the configured order, returning true as soon as one reports the session
	 * exists. A backend erroring out (eg. connection failure) is logged and treated the same as
	 * "not found there" - falls through to the next backend, rather than failing the whole check,
	 * since the whole point of multiple backends is staying available if one of them is down.
	 *
	 * @return bool
	 */
	function exists()
	{
		foreach ($this->backends as $backend)
		{
			try
			{
				if ($backend->exists()) return true;
			}
			catch (\Exception $e)
			{
				error_log(__METHOD__."() ".get_class($backend)."->exists('$this->id') failed: ".$e->getMessage());
			}
		}
		return false;
	}

	/**
	 * Open session readonly and return its values, from whichever configured backend has it
	 *
	 * @return array
	 * @throws RuntimeException if the session is not found in, or errors out on, EVERY configured backend
	 */
	function open()
	{
		$errors = [];
		foreach ($this->backends as $backend)
		{
			try
			{
				return $backend->open();
			}
			catch (\Exception $e)
			{
				$errors[] = get_class($backend).': '.$e->getMessage();
			}
		}
		throw new RuntimeException("Could not open session $this->id in any configured backend: ".
			implode('; ', $errors));
	}
}