<?php
/**
 * @package         FLEXIcontent
 * @version         5.0
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

/**
 * Safe client for server-side access to remote (HTTP / HTTPS) files
 *
 * Every server-side request to a user supplied URL must go through this class:
 *  - only http / https, no credentials inside the URL, only default ports (unless the host is trusted)
 *  - the host must resolve (IPv4 and IPv6) to public addresses only, unless it is the site's own host or a trusted host.
 *    The site's own host is the host of the configured 'live_site', otherwise the site host stored in the component
 *    configuration ('remote_site_host', filled in from a backend request of a configuration administrator)
 *  - an IDN host is used in its ASCII (punycode) form, a host that is not a plain hostname or IP literal is refused
 *  - the connection is pinned to the validated address (CURLOPT_RESOLVE), redirects are never followed automatically,
 *    at most MAX_REDIRECTS redirects are followed manually and every redirect target is validated and pinned again
 *  - connect and total timeouts are applied, TLS verification is kept, and without cURL no request is made at all
 *
 * Trusted hosts are configured in the component configuration ('remote_trusted_hosts', one 'host' or 'host:port' per line).
 * When the list is set, downloads of URL files are only proxied for these hosts.
 */
class flexicontent_remote
{
	const MAX_REDIRECTS   = 5;
	const CONNECT_TIMEOUT = 5;
	const TOTAL_TIMEOUT   = 15;
	const STREAM_TIMEOUT  = 600;
	const SAVE_SIZE_TIMEOUT = 5;
	const USER_AGENT      = 'FLEXIcontent remote file client';

	/**
	 * Cached configuration (null = not loaded yet)
	 */
	protected static $trusted_hosts = null;
	protected static $site_host = null;

	// One HTTP budget for all automatic size probes in the current PHP request.
	protected static $size_probe_deadline = null;


	/**
	 * Override the trusted hosts list (e.g. for tests), array or a string with one host per line
	 */
	public static function setTrustedHosts($hosts)
	{
		self::$trusted_hosts = self::normalizeHostList($hosts);
	}


	/**
	 * Override the site's own hostname (e.g. for tests)
	 */
	public static function setSiteHost($host)
	{
		self::$site_host = self::idnToAscii(strtolower(trim((string) $host, '.')));
	}


	/**
	 * Get the trusted hosts list from the component configuration
	 *
	 * @return  array
	 */
	public static function getTrustedHosts($params = null)
	{
		if ($params !== null)
		{
			return self::normalizeHostList($params->get('remote_trusted_hosts', ''));
		}

		if (self::$trusted_hosts === null)
		{
			$list = '';

			if (class_exists('\Joomla\CMS\Component\ComponentHelper'))
			{
				try
				{
					$list = (string) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('remote_trusted_hosts', '');
				}
				catch (\Throwable $e)
				{
					$list = '';
				}
			}

			self::$trusted_hosts = self::normalizeHostList($list);
		}

		return self::$trusted_hosts;
	}


	/**
	 * Get the site's own hostname (exempted from the public address requirement, like in addurl() before)
	 *
	 * @return  string  Empty when neither 'live_site' nor the site host of the component configuration is set: no host gets the exception then
	 */
	public static function getSiteHost($params = null)
	{
		if (self::$site_host === null || $params !== null)
		{
			$host = '';

			// Use only a stored, administrator-level value: the 'live_site' URL, otherwise the site host of the component
			// configuration (see rememberSiteHost()). Uri::root() and SERVER_NAME of the current request are based on
			// request data (the Host header) on many servers, so they must not define an SSRF trust exception.
			if (class_exists('\Joomla\CMS\Factory'))
			{
				try
				{
					$live_site = (string) \Joomla\CMS\Factory::getApplication()->get('live_site', '');
					$host = $live_site ? (string) parse_url($live_site, PHP_URL_HOST) : '';

					if ($host === '' && class_exists('\Joomla\CMS\Component\ComponentHelper'))
					{
						$config = $params ?? \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
						$host = self::cleanSiteHost($config->get('remote_site_host', ''));
					}
				}
				catch (\Throwable $e)
				{
					$host = '';
				}
			}

			$host = self::idnToAscii(strtolower(trim($host, '.[]')));
			if ($params !== null) return $host;
			self::$site_host = $host;
		}

		return self::$site_host;
	}


	/**
	 * Reduce a configured or requested site address to its hostname (scheme, port and path are dropped)
	 *
	 * @param   mixed  $value
	 *
	 * @return  string  Empty if the value has no plain hostname or IP address
	 */
	protected static function cleanSiteHost($value)
	{
		$host = is_string($value) ? strtolower(trim($value)) : '';
		$host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
		$host = preg_replace('#[/?\#].*$#', '', $host);
		$host = preg_match('/^\[([0-9a-f:.]+)\]/', $host, $m) ? $m[1] : preg_replace('/:\d+$/', '', $host);
		$host = self::idnToAscii(trim($host, '.'));

		return filter_var($host, FILTER_VALIDATE_IP) || preg_match('/^[a-z0-9_.-]+$/', $host) ? $host : '';
	}


	/**
	 * Store the hostname of the current request as the site host of the component configuration, if none is set yet
	 *
	 * The hostname of a request is chosen by its sender. It is therefore taken only from a backend request of a user
	 * that may change the component configuration, and it is stored, so that later requests can not replace it.
	 * Nothing is stored when 'live_site' is set, that is used instead.
	 *
	 * @return  string  The hostname that was stored, empty if nothing was stored
	 */
	public static function rememberSiteHost()
	{
		try
		{
			$app  = \Joomla\CMS\Factory::getApplication();
			$user = $app->getIdentity();

			if (!$app->isClient('administrator') || !$user || !$user->authorise('core.admin', 'com_flexicontent')
				|| (string) $app->get('live_site', '') !== '')
			{
				return '';
			}

			$params = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
			$host   = self::cleanSiteHost(\Joomla\CMS\Uri\Uri::getInstance()->getHost());

			if ($host === '' || trim((string) $params->get('remote_site_host', '')) !== '')
			{
				return '';
			}

			$db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$row = $db->setQuery($db->getQuery(true)
				->select($db->qn(array('extension_id', 'params')))
				->from($db->qn('#__extensions'))
				->where($db->qn('type') . ' = ' . $db->q('component'))
				->where($db->qn('element') . ' = ' . $db->q('com_flexicontent'))
			)->loadObject();

			if (!$row)
			{
				return '';
			}

			$stored = new \Joomla\Registry\Registry($row->params);

			if (trim((string) $stored->get('remote_site_host', '')) !== '')
			{
				return '';
			}

			$stored->set('remote_site_host', $host);
			$db->setQuery($db->getQuery(true)
				->update($db->qn('#__extensions'))
				->set($db->qn('params') . ' = ' . $db->q($stored->toString()))
				->where($db->qn('extension_id') . ' = ' . (int) $row->extension_id)
			)->execute();

			// Component parameters are cached, also update the ones of the current request
			$params->set('remote_site_host', $host);
			self::$site_host = null;

			try
			{
				\Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)
					->createCacheController('callback', array('defaultgroup' => '_system'))->clean();
			}
			catch (\Throwable $e)
			{
			}

			return $host;
		}
		catch (\Throwable $e)
		{
			return '';
		}
	}


	/**
	 * Whether a trusted hosts list is configured
	 *
	 * @return  boolean
	 */
	public static function hasTrustedHosts()
	{
		return count(self::getTrustedHosts()) > 0;
	}


	/**
	 * Check if a host is trusted. A 'host' entry matches any port, a 'host:port' entry matches that port only
	 *
	 * @param   string   $host  The hostname (or IP address)
	 * @param   integer  $port  The port
	 *
	 * @return  boolean
	 */
	public static function isTrustedHost($host, $port = null)
	{
		$host = strtolower(trim((string) $host, '.[]'));

		foreach (self::getTrustedHosts() as $entry)
		{
			if ($entry === $host)
			{
				return true;
			}

			if ($port !== null && $entry === $host . ':' . (int) $port)
			{
				return true;
			}
		}

		return false;
	}


	/**
	 * Normalize a hosts list: lowercase, no scheme / path, unique
	 *
	 * @param   array|string  $hosts
	 *
	 * @return  array
	 */
	protected static function normalizeHostList($hosts)
	{
		if (!is_array($hosts))
		{
			$hosts = preg_split('/[\s,;]+/', (string) $hosts);
		}

		$out = array();

		foreach ($hosts as $h)
		{
			$h = strtolower(trim((string) $h));
			$h = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $h);
			$h = preg_replace('#/.*$#', '', $h);
			$h = trim($h, '.');

			// An IDN entry is compared in its ASCII (punycode) form, like the host of a validated URL
			if (preg_match('/[\x80-\xff]/', $h))
			{
				$port = preg_match('/:\d+$/', $h, $m) ? $m[0] : '';
				$h    = self::idnToAscii(substr($h, 0, strlen($h) - strlen($port)));
				$h    = $h !== '' ? $h . $port : '';
			}

			if ($h !== '')
			{
				$out[$h] = $h;
			}
		}

		return array_values($out);
	}


	/**
	 * Get the ASCII (punycode) form of a hostname that has non-ASCII characters, other hostnames are returned as they are
	 *
	 * @param   string  $host
	 *
	 * @return  string  Empty when the hostname can not be converted
	 */
	protected static function idnToAscii($host)
	{
		if (!preg_match('/[\x80-\xff]/', $host))
		{
			return $host;
		}

		$ascii = '';

		try
		{
			// Same conversion as when a URL is stored, the intl extension is not always installed
			if (class_exists('\Joomla\CMS\String\PunycodeHelper'))
			{
				$labels = explode('.', $host);

				foreach ($labels as $i => $label)
				{
					$labels[$i] = preg_match('/[\x80-\xff]/', $label) ? \Joomla\CMS\String\PunycodeHelper::toPunycode($label) : $label;
				}

				$ascii = implode('.', $labels);
			}
			elseif (function_exists('idn_to_ascii'))
			{
				$ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
			}
		}
		catch (\Throwable $e)
		{
			$ascii = '';
		}

		// A converter can leave characters unconverted, never return such a result
		return is_string($ascii) && !preg_match('/[^\x21-\x7e]/', $ascii) ? strtolower(trim($ascii, '.')) : '';
	}


	/**
	 * Check that an IP address (v4 or v6) is a public, globally routable unicast address
	 *
	 * @param   string  $ip
	 *
	 * @return  boolean
	 */
	public static function isPublicIp($ip)
	{
		$ip = trim((string) $ip, " \t\n\r\0\x0B[]");

		if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false)
		{
			return false;
		}

		// IPv6
		if (strpos($ip, ':') !== false)
		{
			$packed = @inet_pton($ip);

			if ($packed === false || strlen($packed) !== 16)
			{
				return false;
			}

			$hex = bin2hex($packed);

			// IPv4-mapped (::ffff:0:0/96) and NAT64 (64:ff9b::/96) addresses embed an IPv4 address: validate that one
			if (substr($hex, 0, 24) === str_repeat('0', 20) . 'ffff' || substr($hex, 0, 24) === '0064ff9b' . str_repeat('0', 16))
			{
				return self::isPublicIp(long2ip((int) hexdec(substr($hex, 24, 8))));
			}

			// 6to4 and Teredo also embed an IPv4 endpoint. Refuse the IPv6 form
			// whenever that endpoint is not globally routable.
			if (substr($hex, 0, 4) === '2002')
			{
				return self::isPublicIp(long2ip((int) hexdec(substr($hex, 4, 8))));
			}

			if (substr($hex, 0, 8) === '20010000')
			{
				$embedded = ((int) hexdec(substr($hex, 24, 8))) ^ 0xffffffff;

				return self::isPublicIp(long2ip($embedded));
			}

			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)
			{
				return false;
			}

			$first = hexdec(substr($hex, 0, 4));

			if (($first & 0xfe00) === 0xfc00)   // fc00::/7 unique local
			{
				return false;
			}

			if (($first & 0xffc0) === 0xfe80)   // fe80::/10 link local
			{
				return false;
			}

			if (($first & 0xff00) === 0xff00)   // ff00::/8 multicast
			{
				return false;
			}

			if ($hex === str_repeat('0', 32) || $hex === str_repeat('0', 31) . '1')   // :: and ::1
			{
				return false;
			}

			if (substr($hex, 0, 8) === '20010db8')   // 2001:db8::/32 documentation
			{
				return false;
			}

			return true;
		}

		// IPv4
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)
		{
			return false;
		}

		$long = ip2long($ip);

		$blocks = array(
			array('0.0.0.0', 8), array('10.0.0.0', 8), array('100.64.0.0', 10), array('127.0.0.0', 8), array('169.254.0.0', 16),
			array('172.16.0.0', 12), array('192.0.0.0', 24), array('192.0.2.0', 24), array('192.168.0.0', 16), array('198.18.0.0', 15),
			array('198.51.100.0', 24), array('203.0.113.0', 24), array('224.0.0.0', 4), array('240.0.0.0', 4),
		);

		foreach ($blocks as $block)
		{
			$mask = $block[1] === 0 ? 0 : ((~0 << (32 - $block[1])) & 0xffffffff);

			if (($long & $mask) === (ip2long($block[0]) & $mask))
			{
				return false;
			}
		}

		return true;
	}


	/**
	 * Resolve a hostname to all its IPv4 and IPv6 addresses
	 *
	 * @param   string  $host
	 *
	 * @return  array
	 */
	public static function resolveHost($host)
	{
		$host = trim((string) $host, '.[]');

		if (filter_var($host, FILTER_VALIDATE_IP))
		{
			return array($host);
		}

		$ips = array();

		if (function_exists('dns_get_record'))
		{
			$records = @dns_get_record($host, DNS_A | DNS_AAAA);

			foreach ((array) $records as $record)
			{
				if (!empty($record['ip']))
				{
					$ips[] = $record['ip'];
				}
				elseif (!empty($record['ipv6']))
				{
					$ips[] = $record['ipv6'];
				}
			}
		}

		if (!$ips && function_exists('gethostbynamel'))
		{
			$ips = array_filter((array) @gethostbynamel($host));
		}

		return array_values(array_unique($ips));
	}


	/**
	 * Confirm that a private resolution of the site hostname points back to the
	 * current web server. Public resolutions do not need this exception.
	 */
	protected static function isSiteResolution($ips)
	{
		$server_ip = isset($_SERVER['SERVER_ADDR']) ? trim((string) $_SERVER['SERVER_ADDR'], '[]') : '';

		if (filter_var($server_ip, FILTER_VALIDATE_IP) === false)
		{
			return false;
		}

		$matched = false;
		$has_private = false;

		foreach ($ips as $ip)
		{
			$ip = trim((string) $ip, '[]');

			if (self::isPublicIp($ip))
			{
				continue;
			}

			$has_private = true;

			$same_ip = @inet_pton($ip) === @inet_pton($server_ip);
			$both_loopback = ($ip === '::1' || strpos($ip, '127.') === 0)
				&& ($server_ip === '::1' || strpos($server_ip, '127.') === 0);

			if (!$same_ip && !$both_loopback)
			{
				return false;
			}

			$matched = true;
		}

		return !$has_private || $matched;
	}


	/**
	 * Validate a remote file URL
	 *
	 * @param   string  $url    The URL (a missing scheme is normalized to http://)
	 * @param   string   $error        Set to a message when validation fails
	 * @param   boolean  $listed_only  Require an explicit trusted-host entry, even for the site host
	 *
	 * @return  array|boolean  false when invalid, otherwise an array with keys:
	 *                         url (normalized), scheme, host, port, ips, pin (CURLOPT_RESOLVE entry), trusted, is_site
	 */
	public static function validateUrl($url, & $error = null, $listed_only = false)
	{
		$error = '';
		$url   = trim((string) $url);

		if ($url === '')
		{
			$error = 'URL is empty';

			return false;
		}

		if (preg_match('/[\x00-\x1f\x7f]/', $url))
		{
			$error = 'URL contains control characters';

			return false;
		}

		$url = str_replace(' ', '%20', $url);

		if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url))
		{
			$url = 'http://' . ltrim($url, '/');
		}

		$parts = parse_url($url);

		if ($parts === false || empty($parts['host']))
		{
			$error = 'URL is not valid';

			return false;
		}

		$scheme = strtolower(isset($parts['scheme']) ? $parts['scheme'] : '');

		if ($scheme !== 'http' && $scheme !== 'https')
		{
			$error = 'Only HTTP and HTTPS URLs are supported';

			return false;
		}

		if (isset($parts['user']) || isset($parts['pass']))
		{
			$error = 'Credentials inside the URL are not allowed';

			return false;
		}

		// libcurl converts an IDN or percent-encoded host by itself before its lookup and then does not use the address pin.
		// Use the ASCII (punycode) form everywhere, and refuse a host that is not a plain hostname or an IP literal
		$host_literal = self::idnToAscii(strtolower(trim($parts['host'], '.')));
		$host         = trim($host_literal, '[]');
		$default_port = $scheme === 'https' ? 443 : 80;
		$port         = isset($parts['port']) ? (int) $parts['port'] : $default_port;

		$host_valid = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
			? $host_literal === '[' . $host . ']'
			: $host_literal === $host && preg_match('/^[a-z0-9_.-]+$/', $host);

		if (!$host_valid || $port < 1 || $port > 65535)
		{
			$error = 'URL is not valid';

			return false;
		}

		// The site hostname identifies the web site. Other services on it need their own host:port entry.
		$site_host = self::getSiteHost();
		$trusted = ($host === $site_host && $port !== $default_port)
			? in_array($host_literal . ':' . $port, self::getTrustedHosts(), true)
			: self::isTrustedHost($host, $port);

		// Automatic sizing is stricter than the download proxy policy. Require
		// an explicit entry even for the site host, before resolving any address.
		if ($listed_only && !$trusted)
		{
			$error = 'Host is not in the trusted remote hosts list';

			return false;
		}

		$ips = self::resolveHost($host);

		if (!$ips)
		{
			$error = 'Host could not be resolved';

			return false;
		}

		$is_site = $host === $site_host && $host !== '' && self::isSiteResolution($ips);

		if ($port !== $default_port && !$trusted)
		{
			$error = 'Only the default HTTP / HTTPS ports are allowed for hosts that are not trusted';

			return false;
		}

		if (!$trusted && !$is_site)
		{
			foreach ($ips as $ip)
			{
				if (!self::isPublicIp($ip))
				{
					$error = 'Host resolves to a non-public address';

					return false;
				}
			}
		}

		$pin_ip = $ips[0];

		if (strpos($pin_ip, ':') !== false)
		{
			$pin_ip = '[' . trim($pin_ip, '[]') . ']';
		}

		$normalized = $scheme . '://' . $host_literal
			. ($port !== $default_port ? ':' . $port : '')
			. (isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/')
			. (isset($parts['query']) ? '?' . $parts['query'] : '');

		return array(
			'url'     => $normalized,
			'scheme'  => $scheme,
			'host'    => $host,
			'port'    => $port,
			'ips'     => $ips,
			'pin'     => $host . ':' . $port . ':' . $pin_ip,
			'trusted' => $trusted,
			'is_site' => $is_site,
		);
	}


	/**
	 * Resolve a (possibly relative) redirect Location against the current target
	 *
	 * @param   string  $location
	 * @param   array   $target    Validated target array (see validateUrl())
	 *
	 * @return  string
	 */
	public static function resolveRedirect($location, $target)
	{
		$location = trim((string) $location);

		if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location))
		{
			return $location;
		}

		if (substr($location, 0, 2) === '//')
		{
			return $target['scheme'] . ':' . $location;
		}

		$base   = parse_url($target['url']);
		$origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');

		if (substr($location, 0, 1) === '?')
		{
			return $origin . (isset($base['path']) ? $base['path'] : '/') . $location;
		}

		if (substr($location, 0, 1) === '/')
		{
			return $origin . self::normalizePath($location);
		}

		$path = isset($base['path']) ? $base['path'] : '/';
		$path = substr($path, 0, strrpos($path, '/') + 1);

		return $origin . self::normalizePath($path . $location);
	}


	/**
	 * Remove dot segments from a URL path
	 *
	 * @param   string  $path
	 *
	 * @return  string
	 */
	protected static function normalizePath($path)
	{
		$query = '';

		if (($pos = strpos($path, '?')) !== false)
		{
			$query = substr($path, $pos);
			$path  = substr($path, 0, $pos);
		}

		$out = array();

		foreach (explode('/', $path) as $segment)
		{
			if ($segment === '..')
			{
				array_pop($out);
			}
			elseif ($segment !== '.')
			{
				$out[] = $segment;
			}
		}

		$result = implode('/', $out);

		return '/' . ltrim($result, '/') . $query;
	}


	/**
	 * Perform one pinned request that never follows redirects
	 *
	 * @param   string    $method  'HEAD', 'RANGE' (GET of the first byte) or 'GET'
	 * @param   array     $target  Validated target array (see validateUrl())
	 * @param   callable  $sink    For 'GET': callable receiving body chunks
	 * @param   integer   $max     For 'GET': maximum number of bytes to pass to the sink (0 = unlimited)
	 * @param   float     $deadline  Optional shared HTTP deadline (microtime), used by automatic sizing
	 *
	 * @return  array  status, headers (lowercase names), errno, error, sent
	 */
	protected static function request($method, $target, $sink = null, $max = 0, $deadline = null)
	{
		$status  = 0;
		$headers = array();
		$sent    = 0;
		$expected_abort = false;

		if (!function_exists('curl_init'))
		{
			return array('status' => 0, 'headers' => array(), 'errno' => -1, 'error' => 'cURL is not available', 'sent' => 0);
		}

		$remaining_ms = $deadline === null ? null : (int) floor(($deadline - microtime(true)) * 1000);

		if ($remaining_ms !== null && $remaining_ms <= 0)
		{
			return array('status' => 0, 'headers' => array(), 'errno' => -1, 'error' => 'Automatic size lookup timed out', 'sent' => 0);
		}

		$ch = curl_init();

		$options = array(
			CURLOPT_URL            => $target['url'],
			CURLOPT_RESOLVE        => array($target['pin']),
			CURLOPT_PROXY          => '',
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_MAXREDIRS      => 0,
			CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
			CURLOPT_TIMEOUT        => $method === 'GET' ? self::STREAM_TIMEOUT : self::TOTAL_TIMEOUT,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_USERAGENT      => self::USER_AGENT,
			CURLOPT_HEADERFUNCTION => function ($ch, $line) use (& $status, & $headers)
			{
				if (preg_match('#^HTTP/[\d.]+\s+(\d{3})#i', $line, $m))
				{
					$status  = (int) $m[1];
					$headers = array();
				}
				elseif (($pos = strpos($line, ':')) !== false)
				{
					$headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
				}

				return strlen($line);
			},
		);

		if ($remaining_ms !== null)
		{
			$options[CURLOPT_CONNECTTIMEOUT_MS] = min(self::CONNECT_TIMEOUT * 1000, $remaining_ms);
			$options[CURLOPT_TIMEOUT_MS] = min(self::TOTAL_TIMEOUT * 1000, $remaining_ms);
		}

		if (defined('CURLOPT_PROTOCOLS_STR'))
		{
			$options[CURLOPT_PROTOCOLS_STR] = 'http,https';
		}
		elseif (defined('CURLOPT_PROTOCOLS'))
		{
			$options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
		}

		if ($method === 'HEAD')
		{
			$options[CURLOPT_NOBODY] = true;
		}
		elseif ($method === 'RANGE')
		{
			$options[CURLOPT_HTTPGET]     = true;
			$options[CURLOPT_RANGE]       = '0-0';
			$options[CURLOPT_MAXFILESIZE] = 1024 * 1024;
			$options[CURLOPT_WRITEFUNCTION] = function ($ch, $data) use (& $expected_abort)
			{
				// Headers are all a range probe needs. Abort before buffering a body if
				// the server ignores Range or uses an unknown-length response.
				$expected_abort = true;

				return 0;
			};
		}
		else
		{
			$options[CURLOPT_HTTPGET]       = true;
			$options[CURLOPT_WRITEFUNCTION] = function ($ch, $data) use (& $status, & $sent, $sink, $max)
			{
				// Discard the body of non-successful responses
				if ($status < 200 || $status >= 300)
				{
					return strlen($data);
				}

				$sent += strlen($data);

				if ($max > 0 && $sent > $max)
				{
					return 0;   // abort the transfer
				}

				if ($sink)
				{
					call_user_func($sink, $data);
				}

				return strlen($data);
			};
		}

		curl_setopt_array($ch, $options);
		curl_exec($ch);

		$errno = curl_errno($ch);
		$error = curl_error($ch);

		return array(
			'status'         => $status,
			'headers'        => $headers,
			'errno'          => $errno,
			'error'          => $error,
			'sent'           => $sent,
			'expected_abort' => $expected_abort,
		);
	}


	/**
	 * Follow redirects manually (validating and pinning every hop) until a final response is received
	 *
	 * @param   string  $url
	 * @param   string   $error
	 * @param   boolean  $trusted_only  Require every hop to match the proxy trusted-host policy
	 * @param   boolean  $listed_only   Require every hop to be explicitly listed (no site-host exception)
	 * @param   float    $deadline      Optional shared HTTP deadline; DNS lookups use the system resolver
	 *
	 * @return  array|boolean  false on failure, otherwise: target, status, headers, size (-1 if unknown)
	 */
	public static function resolveFinal($url, & $error = null, $trusted_only = false, $listed_only = false, $deadline = null)
	{
		$error = '';

		if (!function_exists('curl_init'))
		{
			$error = 'cURL is not available, the remote file cannot be accessed';

			return false;
		}

		if ($deadline !== null && microtime(true) >= $deadline)
		{
			$error = 'Automatic size lookup timed out';

			return false;
		}

		$target = self::validateUrl($url, $error, $listed_only);

		if (!$target)
		{
			return false;
		}

		if ($trusted_only && self::hasTrustedHosts() && !$target['trusted'] && !$target['is_site'])
		{
			$error = 'Host is not in the trusted remote hosts list';

			return false;
		}

		for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++)
		{
			$res = self::request('HEAD', $target, null, 0, $deadline);

			// Servers not supporting HEAD: retry with a GET of the first byte
			if (!$res['errno'] && in_array($res['status'], array(405, 501), true))
			{
				$res = self::request('RANGE', $target, null, 0, $deadline);
			}

			// The filesize limit of the ranged GET being exceeded still gives us the headers
			if ($res['errno'] && $res['errno'] !== CURLE_FILESIZE_EXCEEDED && empty($res['expected_abort']))
			{
				$error = 'Connection failed: ' . $res['error'];

				return false;
			}

			$status = $res['status'];

			if ($status >= 300 && $status < 400 && !empty($res['headers']['location']))
			{
				if ($hop === self::MAX_REDIRECTS)
				{
					$error = 'Too many redirects';

					return false;
				}

				$next   = self::resolveRedirect($res['headers']['location'], $target);
				$target = self::validateUrl($next, $error, $listed_only);

				if (!$target)
				{
					$error = 'Redirect target was rejected: ' . $error;

					return false;
				}

				if ($trusted_only && self::hasTrustedHosts() && !$target['trusted'] && !$target['is_site'])
				{
					$error = 'Redirect target host is not in the trusted remote hosts list';

					return false;
				}

				continue;
			}

			if ($status < 200 || $status >= 300)
			{
				$error = 'HTTP ' . $status;

				return false;
			}

			$size = -1;

			if ($status === 206 && !empty($res['headers']['content-range']) && preg_match('#/\s*(\d+)\s*$#', $res['headers']['content-range'], $m))
			{
				$size = (int) $m[1];
			}
			elseif ($status !== 206 && isset($res['headers']['content-length']) && is_numeric($res['headers']['content-length']))
			{
				$size = (int) $res['headers']['content-length'];
			}

			return array('target' => $target, 'status' => $status, 'headers' => $res['headers'], 'size' => $size);
		}

		$error = 'Too many redirects';

		return false;
	}


	/**
	 * Optional metadata lookup when a URL record is stored without a supplied size.
	 * Configuration is always read server-side, including calls during frontend item saves.
	 * Existing size/recalculation and proxy callers keep their original policies.
	 *
	 * @return  integer  Size in bytes, or 0 when disabled, disallowed, unavailable or unknown
	 */
	public static function getSizeOnSave($url)
	{
		try
		{
			if (!function_exists('curl_init') || !self::hasTrustedHosts()
				|| !class_exists('\Joomla\CMS\Component\ComponentHelper')
				|| !(int) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('remote_probe_size', 0))
			{
				return 0;
			}

			if (self::$size_probe_deadline === null)
			{
				self::$size_probe_deadline = microtime(true) + self::SAVE_SIZE_TIMEOUT;
			}

			$error = '';
			$size = self::headSize($url, $error, true, self::$size_probe_deadline);

			return max(0, (int) $size);
		}
		catch (\Throwable $e)
		{
			// Optional metadata must never prevent a valid URL record from saving.
			return 0;
		}
	}


	/**
	 * Get the size of a remote file without downloading it
	 *
	 * @param   string  $url
	 * @param   string   $error        Set to a message when -999 is returned
	 * @param   boolean  $listed_only  Require explicitly listed hosts for the whole lookup
	 * @param   float    $deadline     Optional shared HTTP deadline
	 *
	 * @return  integer  The size, -1 if it could not be determined, -999 on error (URL rejected, connection failed, HTTP error)
	 */
	public static function headSize($url, & $error = null, $listed_only = false, $deadline = null)
	{
		$error = '';

		if (!function_exists('curl_init'))
		{
			return -1;
		}

		$final = self::resolveFinal($url, $error, false, $listed_only, $deadline);

		if ($final === false)
		{
			return -999;
		}

		if ($final['size'] >= 0)
		{
			return $final['size'];
		}

		// No length in the response headers: try a GET of the first byte (no redirects are followed)
		$res = self::request('RANGE', $final['target'], null, 0, $deadline);

		if ((!$res['errno'] || $res['errno'] === CURLE_FILESIZE_EXCEEDED || !empty($res['expected_abort'])) && $res['status'] >= 200 && $res['status'] < 300)
		{
			if ($res['status'] === 206 && !empty($res['headers']['content-range']) && preg_match('#/\s*(\d+)\s*$#', $res['headers']['content-range'], $m))
			{
				return (int) $m[1];
			}

			if ($res['status'] !== 206 && isset($res['headers']['content-length']) && is_numeric($res['headers']['content-length']))
			{
				return (int) $res['headers']['content-length'];
			}
		}

		return -1;
	}


	/**
	 * Prepare proxying a remote file to the browser: validate the URL and all redirects, apply the trusted hosts
	 * policy (when a list is configured only trusted hosts, or the site itself, are proxied) and the size limit
	 *
	 * @param   string   $url
	 * @param   integer  $max_bytes  Maximum allowed size (0 = unlimited)
	 * @param   string   $error
	 *
	 * @return  array|boolean  false when the file must not be proxied, otherwise the data for streamDownload()
	 */
	public static function prepareDownload($url, $max_bytes = 0, & $error = null)
	{
		$error = '';

		if (!function_exists('curl_init'))
		{
			$error = 'cURL is not available';

			return false;
		}

		$final = self::resolveFinal($url, $error, true);

		if (!$final)
		{
			return false;
		}

		if ($max_bytes > 0 && $final['size'] > $max_bytes)
		{
			$error = 'File is too large to be proxied';

			return false;
		}

		$final['max_bytes'] = (int) $max_bytes;

		return $final;
	}


	/**
	 * Stream a prepared remote file to the output (the caller sends the HTTP headers before calling this)
	 *
	 * @param   array  $prepared  The result of prepareDownload()
	 *
	 * @return  boolean  true if the remote server answered with a success status
	 */
	public static function streamDownload($prepared)
	{
		if (empty($prepared['target']))
		{
			return false;
		}

		$sink = function ($data)
		{
			echo $data;
			flush();
		};

		$res = self::request('GET', $prepared['target'], $sink, isset($prepared['max_bytes']) ? (int) $prepared['max_bytes'] : 0);

		// An aborted transfer (e.g. the size limit was exceeded while streaming) is reported as a failure
		return $res['status'] >= 200 && $res['status'] < 300 && !$res['errno'];
	}
}
