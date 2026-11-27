<?php
/**
 * Hooks for Swoole Push Server
 *
 * @link https://www.egroupware.org
 * @author Ralf Becker <rb-At-egroupware.org>
 * @package swoolepush
 * @copyright (c) 2019 by Ralf Becker <rb-At-egroupware.org>
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\SwoolePush;

use EGroupware\Api;
use notifications_push;

/**
 * Class to push json requests to client-side
 */
class Backend extends Credentials implements Api\Json\PushBackend
{
	protected $connection;
	protected $url;

	/**
	 * After how many failed attempts, stop trying (default, see maxFailedAttempts())
	 */
	const MAX_FAILED_ATTEMPTS = 3;
	/**
	 * How long to stop trying after N failed attempts
	 */
	const MIN_BACKOFF_TIME = 60;
	const MAX_BACKOFF_TIME = 3600;

	/**
	 * Error of the last failed attempt to reach the push server, for logFailedAttempt()
	 *
	 * @var ?string
	 */
	protected static $lastError;

	/**
	 * Effective max-failed-attempts threshold: an admin-configured one (Site Configuration's
	 * custom/free-form config, read like eg. $GLOBALS['egw_info']['server']['nm_filter_validation'])
	 * takes precedence over MAX_FAILED_ATTEMPTS
	 *
	 * @return int
	 */
	public static function maxFailedAttempts() : int
	{
		$configured = $GLOBALS['egw_info']['server']['push_max_failed_attempts'] ?? '';
		return $configured !== '' ? (int)$configured : self::MAX_FAILED_ATTEMPTS;
	}

	/**
	 * Log details of a failed attempt to reach the push server
	 *
	 * Only once an admin explicitly configured push_max_failed_attempts (used as the opt-in
	 * signal: otherwise a single misbehaving client could spam the log for every install)
	 *
	 * @param string $error
	 */
	protected function logFailedAttempt(string $error) : void
	{
		if (($GLOBALS['egw_info']['server']['push_max_failed_attempts'] ?? '') === '')
		{
			return;
		}
		error_log(__METHOD__.'() url='.$this->url.
			', user='.($GLOBALS['egw_info']['user']['account_lid'] ?? '(unknown)').
			', ip='.($_SERVER['REMOTE_ADDR'] ?? '(unknown)').
			', error='.$error);
	}

	/**
	 * Constructor
	 */
	function __construct()
	{
		if (!empty($_SERVER['EGW_PUSH_SERVER']))
		{
			$this->url = $_SERVER['EGW_PUSH_SERVER'];
			if (!str_starts_with($this->url, 'http'))
			{
				$this->url = 'https://'.$this->url;
			}
			$this->url = rtrim($this->url, '/').parse_url(Api\Framework::link('/push'), PHP_URL_PATH);
		}
		else
		{
			$this->url = Api\Framework::getUrl(Api\Framework::link('/push'));
		}
		// stopping cli with default URL "/egroupware" and endless Travis logs because of http:///egroupware/ url not reachable
		if (substr($this->url, 0, 8) === 'http:///' ||
			($n=self::failedAttempts()) > self::maxFailedAttempts())
		{
			throw new Api\Exception\NotFound("Stopped trying to connect to push server $this->url".
				(isset($n) ? " after $n failed attempts!" : "!"));
		}
	}

	/**
	 * Return or increment failed attempts
	 *
	 * If the failed attempts exceed maxFailedAttempts() (default MAX_FAILED_ATTEMPTS=3), we stop
	 * trying to talk to push server for a exponential increased (doubled) time between
	 * MIN_BACKOFF_TIME=60 and MAX_BACKOFF_TIME=3600.
	 *
	 * @param ?int $incr =null
	 * @return int number of failed attempts
	 */
	public static function failedAttempts($incr=null)
	{
		static $failed_attempts;

		if (!isset($failed_attempts))
		{
			$failed_attempts = (int)Api\Cache::getInstance(__CLASS__, 'failed-attempts');
		}
		if (isset($incr))
		{
			if (($failed_attempts += $incr) < 0) $failed_attempts = 0;

			Api\Cache::setInstance(__CLASS__, 'failed-attempts', $failed_attempts,
				self::backoffTime($failed_attempts > self::maxFailedAttempts() ? true : ($failed_attempts ? null : false)));
		}
		return $failed_attempts;
	}

	/**
	 * Return current backoff time
	 *
	 * @param ?bool $double=null true: double the time up to MAX_BACKOFF_TIME, false: reset time to MIN_BACKOFF_TIME
	 * @return int backoff time
	 */
	public static function backoffTime($double=null)
	{
		static $backoff_time;
		if (!isset($backoff_time) && !($backoff_time = (int)Api\Cache::getInstance(__CLASS__, 'backoff-time')))
		{
			$backoff_time = self::MIN_BACKOFF_TIME;
		}
		if ($double === false && $backoff_time > self::MIN_BACKOFF_TIME)
		{
			Api\Cache::setInstance(__CLASS__, 'backoff-time', $backoff_time = self::MIN_BACKOFF_TIME);
			error_log(__METHOD__."($incr) reset backoff-time to $backoff_time seconds");
		}
		elseif ($double)
		{
			if (($backoff_time *= 2) > self::MAX_BACKOFF_TIME) $backoff_time = self::MAX_BACKOFF_TIME;
			error_log(__METHOD__."($incr) increased backoff-time to $backoff_time seconds");
			Api\Cache::setInstance(__CLASS__, 'backoff-time', $backoff_time);
		}
		return $backoff_time;
	}

	/**
	 * Adds any type of data to the message
	 *
	 * @param ?int|int[] $account_id account_id(s) to push message too, null: session, 0: whole instance
	 * @param string $key
	 * @param mixed $data
	 * @return string|false response from push server "N subscribers notified"
	 *	or false if push server could not be reached or did not return 2xx HTTP status
	 */
	public function addGeneric($account_id, $key, $data)
	{
		if (!isset($account_id))
		{
			$token = Tokens::session();
		}
		elseif (is_int($account_id) && $account_id === 0)
		{
			$token = Tokens::instance();
		}
		else
		{
			$token = [];
			foreach((array)$account_id as $account_id)
			{
				$token[] = Tokens::User($account_id);
			}
		}
		//error_log(__METHOD__."($account_id, '$key', ".json_encode($data).") pushing to token $token");
		$header = [];
		if (($sock = self::http_open($this->url, 'POST', json_encode([
				'token' => $token,
				'type' => $key,
				'data' => $data,
			]), [
				'Content-Type' => 'application/json'
			])) &&
			($response = stream_get_contents($sock)) &&
			($body = self::parse_http_response($response, $header)) &&
            substr($header[0], 9, 3)[0] == 2)
		{
			self::failedAttempts(-1);
			return $body;
		}
		// not try again for 1h
		self::failedAttempts(1);
		$this->logFailedAttempt(self::$lastError ?? 'push server did not return a successful response');

		// send it now via the fallback method, if notifications installed and enabled for the user
		if (!empty($GLOBALS['egw_info']['user']['apps']['notifications']))
		{
			$fallback = new notifications_push();
			$fallback->addGeneric($account_id, $key, $data);
		}

		return false;
	}

	/**
	 * Get users online / connected to push-server
	 *
	 * @return array of integer account_id currently available for push
	 */
	public function online()
	{
		if (($sock = self::http_open($this->url.'?token='.urlencode(Tokens::instance()))) &&
			($response = stream_get_contents($sock)) &&
			($data = self::parse_http_response($response, $header)) &&
			substr($header[0], 9, 3)[0] == 2)
		{
			self::failedAttempts(-1);
			return json_decode($data, true);
		}
		// not try again for 1h
		self::failedAttempts(1);
		$this->logFailedAttempt(self::$lastError ?? 'push server did not return a successful response');

		// send it now via the fallback method
		$fallback = new notifications_push();
		return $fallback->online();
	}

	/**
	 * Open connection for HTTP request
	 *
	 * @param string|array $url string with url or already passed like return from parse_url
	 * @param string $method ='GET'
	 * @param string $body =''
	 * @param array $header =array() additional header like array('Authentication' => 'basic xxxx')
	 * @param resource $context =null to set eg. ssl context like ca
	 * @param float $timeout =.2 0 for async connection
	 * @return resource|boolean socket still in blocking mode
	 */
	protected static function http_open($url, $method='GET', $body='', array $header=[], $context=null, $timeout=.2)
	{
		$parts = is_array($url) ? $url : parse_url($url);
		$addr = ($parts['scheme'] == 'https'?'ssl://':'tcp://').$parts['host'].':';
		$addr .= isset($parts['port']) ? (int)$parts['port'] : ($parts['scheme'] == 'https' ? 443 : 80);
		if (!isset($context)) $context = stream_context_create ();
		$errno = $errstr = null;
		// $errstr/$errno are for the TCP connect itself - a TLS handshake/certificate failure (eg.
		// a peer-name mismatch) happens one layer up and is only reported via a PHP warning, hence
		// the explicit error_get_last() fallback below
		error_clear_last();
		if (!($sock = @stream_socket_client($addr, $errno, $errstr, $timeout,
			$timeout ? STREAM_CLIENT_CONNECT : STREAM_CLIENT_ASYNC_CONNECTC, $context)))
		{
			self::$lastError = $errstr !== null && $errstr !== '' ? "$errstr ($errno)" :
				(error_get_last()['message'] ?? 'unknown connection error');
			error_log(__METHOD__."('$url', ...) stream_socket_client('$addr', ...) ".self::$lastError);
			return false;
		}
		$request = $method.' '.$parts['path'].(empty($parts['query'])?'':'?'.$parts['query'])." HTTP/1.1\r\n".
			"Host: ".$parts['host'].(empty($parts['port'])?'':':'.$parts['port'])."\r\n".
			"User-Agent: swoolepush/src/Backend.php\r\n".
			"Authorization: Bearer ".self::getBearerToken()."\r\n".
			"Accept: application/json\r\n".
			"Cache-Control: no-cache\r\n".
			"Pragma:no-cache\r\n".
			"Connection: close\r\n";

		// Content-Length header is required for methods containing a body
		if (in_array($method, array('PUT','POST','PATCH')))
		{
			$header['Content-Length'] = strlen($body);
		}
		foreach($header as $name => $value)
		{
			$request .= $name.': '.$value."\r\n";
		}
		$request .= "\r\n";
		//if ($method != 'GET') error_log($request.$body);

		// fwrite() is NOT guaranteed to write the whole buffer in one call (PHP manual: "may write
		// fewer bytes than requested"), it only returns false on a hard error - a large body (eg. a
		// push message carrying a REST-uploaded mail attachment) can silently truncate here,
		// sending a Content-Length that doesn't match what's actually on the wire. Loop until
		// everything is written, or we cannot make further progress.
		$data = $request.$body;
		for ($written = 0, $len = strlen($data); $written < $len; $written += $n)
		{
			if (($n = fwrite($sock, substr($data, $written))) === false || $n === 0)
			{
				self::$lastError = "error sending request (wrote $written of $len bytes)";
				error_log(__METHOD__."('$url', ...) ".self::$lastError."!");
				fclose($sock);
				return false;
			}
		}
		return $sock;
	}

	/**
	 * Parse body from HTTP response and dechunk it if necessary
	 *
	 * @param string $response
	 * @param array& $headers =null headers on return, lowercased name => value pairs
	 * @return string body of response
	 */
	protected static function parse_http_response($response, array &$headers=null)
	{
		list($header, $body) = explode("\r\n\r\n", $response, 2);
		$headers = array();
		foreach(explode("\r\n", $header) as $line)
		{
			$parts = preg_split('/:\s*/', $line, 2);
			if (count($parts) == 2)
			{
				$headers[strtolower($parts[0])] = $parts[1];
			}
			else
			{
				$headers[] = $parts[0];
			}
		}
		// dechunk body if necessary
		if (isset($headers['transfer-encoding']) && $headers['transfer-encoding'] == 'chunked')
		{
			$chunked = $body;
			$body = '';
			while($chunked && (list($size, $chunked) = explode("\r\n", $chunked, 2)) && $size)
			{
				$body .= substr($chunked, 0, hexdec($size));
				if (true) $chunked = substr($chunked, hexdec($size)+2);	// +2 for "\r\n" behind chunk
			}
		}
		return $body;
	}
}