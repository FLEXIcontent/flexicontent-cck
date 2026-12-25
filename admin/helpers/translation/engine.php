<?php
/**
 * @package         FLEXIcontent
 * @version         5.3
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

require_once __DIR__ . '/exception.php';
require_once __DIR__ . '/splitter.php';

/**
 * Base class of the translation engines, they call the HTTP API of a translation service.
 *
 * To add a service: extend this class in engines/<name>.php, register it in FlexicontentTranslator::ENGINES, and add
 * its fields to the component configuration (translation_<name>_on, _key, _keys and _switch).
 * A class sets NAME and LABEL, implements request(), and changes what differs for its service: the limits of a request
 * (MAX_STRINGS, MAX_REQUEST, TIMEOUT), failure() for the reasons of its refusals, getUsage() or verify()
 */
abstract class FlexicontentTranslationEngine
{
	/**
	 * Replacement of the HTTP transport (used by tests): function($url, $headers, $body) returning array(status, response body, error)
	 *
	 * @var callable|null
	 */
	public static $transport = null;

	/**
	 * Seconds to wait before repeating a request refused because of too many requests or a server error
	 *
	 * @var array
	 */
	public static $retry_delays = array(1, 3);

	/**
	 * The name of the service in the configuration and in the stored translations, lowercase letters
	 */
	const NAME = '';

	/**
	 * The name of the service shown to the user
	 */
	const LABEL = '';

	/**
	 * Do the keys of the service take part in the key rotation
	 */
	const ROTATES = true;

	/**
	 * Is the service switched on before the configuration says it
	 */
	const ENABLED = true;

	/**
	 * Seconds that the service may take to answer a translation request
	 */
	const TIMEOUT = 90;

	/**
	 * Maximum number of strings sent in a request
	 */
	const MAX_STRINGS = 50;

	/**
	 * Maximum size of a request in bytes, each engine sets the limit of its service
	 */
	const MAX_REQUEST = 100000;

	/**
	 * Bytes of a request kept for what is not the strings (languages, options, punctuation)
	 */
	const REQUEST_OVERHEAD = 1024;

	/**
	 * Replacement of the memory of the key rotation (used by tests): function($engine, $value) storing the value,
	 * or returning the stored one if the value is null
	 *
	 * @var callable|null
	 */
	public static $memory = null;

	/**
	 * The API key in use
	 */
	protected $key;

	/**
	 * The error of the last refused request, as the service describes it
	 *
	 * @var array
	 */
	protected $response_error = array();

	/**
	 * Number of the keys that have not been tried yet by the current request
	 */
	protected $spare = 0;

	private $keys;
	private $current = 0;
	private $switch_on = FlexicontentTranslationException::REASONS;


	/**
	 * @param   array|string   $keys   The API key, or the keys of a rotation in their order
	 */
	public function __construct($keys)
	{
		$this->keys = array_values((array) $keys);

		// A rotation goes on with the key that worked last time
		if (count($this->keys) > 1)
		{
			$last = self::memory(static::class);

			foreach ($this->keys as $n => $key)
			{
				if (sha1($key) === $last)
				{
					$this->current = $n;
				}
			}
		}

		$this->useKey($this->current);
	}


	/**
	 * The name of the service shown to the user
	 */
	public function getName()
	{
		return static::LABEL;
	}


	/**
	 * The name of the service in the configuration, e.g. 'deepl'
	 */
	public function serviceName()
	{
		return static::NAME;
	}


	/**
	 * Maximum size of a request in bytes
	 */
	public function maxRequest()
	{
		return static::MAX_REQUEST;
	}


	/**
	 * Maximum number of strings of a request
	 */
	public function maxStrings()
	{
		return static::MAX_STRINGS;
	}


	public function countKeys()
	{
		return count($this->keys);
	}


	/**
	 * The position of the key in use, starting from 0
	 */
	public function currentKey()
	{
		return $this->current;
	}


	public function useKey($n)
	{
		$this->current = (int) $n;
		$this->key     = $this->keys[$this->current] ?? '';
	}


	/**
	 * Choose the failures after which the next key is used, see FlexicontentTranslationException::REASONS
	 */
	public function setSwitchReasons(array $reasons)
	{
		$this->switch_on = $reasons;
	}


	/**
	 * Is another key to be tried after this failure
	 */
	public function switchesKey(FlexicontentTranslationException $e)
	{
		return in_array($e->reason, $this->switch_on, true);
	}


	/**
	 * The number of the keys that can be tried if the next request fails
	 */
	public function setSpare($number)
	{
		$this->spare = (int) $number;
	}


	/**
	 * Remember the key in use, the next requests start with it
	 */
	public function rememberKey()
	{
		self::memory(static::class, sha1($this->key));
	}


	/**
	 * Get the usage of the key in use, or at least make the service tell whether it accepts the key
	 *
	 * @return  array|null   See getUsage()
	 *
	 * @throws  FlexicontentTranslationException
	 */
	public function verify()
	{
		return $this->getUsage();
	}


	/**
	 * Send a request, going on to the next key when the one in use fails (see switchesKey)
	 */
	private function rotate(callable $request)
	{
		$first = $this->currentKey();
		$count = $this->countKeys();

		for ($tried = 1; ; $tried++)
		{
			$this->setSpare($count - $tried);

			try
			{
				$result = $request();
				break;
			}
			catch (FlexicontentTranslationException $e)
			{
				if ($count < 2 || !$this->switchesKey($e))
				{
					throw $e;
				}

				if ($tried >= $count)
				{
					$all         = new FlexicontentTranslationException($this->allFailedMessage($count, $e), $e->fatal);
					$all->reason = $e->reason;
					throw $all;
				}

				$this->useKey(($this->currentKey() + 1) % $count);
				@set_time_limit(120);
			}
		}

		if ($this->currentKey() !== $first)
		{
			$this->rememberSwitch();
		}

		return $result;
	}


	/**
	 * Called after a request succeeded with another key than the one it started with
	 */
	protected function rememberSwitch()
	{
		$this->rememberKey();
	}


	protected function allFailedMessage($count, FlexicontentTranslationException $e)
	{
		return Text::sprintf('FLEXI_TRANSLATION_ERR_ALL_KEYS', $count, $e->getMessage());
	}


	/**
	 * Remember a value between requests. It is kept in the cache: if it is lost, the rotation starts with the first key
	 */
	protected static function memory($id, $value = null)
	{
		if (self::$memory)
		{
			return (string) call_user_func(self::$memory, $id, $value);
		}

		try
		{
			$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('output', array(
				'defaultgroup' => 'com_flexicontent_translation',
				'cachebase'    => JPATH_ADMINISTRATOR . '/cache',
				'caching'      => true,
				// Minutes
				'lifetime'     => 45 * 24 * 60,
			));

			if ($value === null)
			{
				return (string) $cache->get($id);
			}

			$cache->store($value, $id);
		}
		catch (\Throwable $e)
		{
		}

		return '';
	}


	/**
	 * Send one request to the service
	 *
	 * @param   array    $texts    The strings
	 * @param   string   $source   Language tag, e.g. 'ru-RU', empty: detected by the service
	 * @param   string   $target   Language tag
	 * @param   boolean  $html     The strings are HTML
	 *
	 * @return  array    The translated strings, in the same order
	 */
	abstract protected function request(array $texts, $source, $target, $html);


	/**
	 * The characters used in the current period of the plan of the API key
	 *
	 * @return  array|null  null if the service does not report it, otherwise: used, limit (null: no limit), key_used,
	 *                      key_limit (null: no limit of the key itself), period_end (date Y-m-d, empty if not reported)
	 *
	 * @throws  FlexicontentTranslationException
	 */
	public function getUsage()
	{
		return null;
	}


	/**
	 * Translate strings. A string that is too long for one request is translated in parts, cut between
	 * its paragraphs or HTML elements
	 *
	 * @param   array         $texts    The strings, the keys are preserved; empty strings are returned empty
	 * @param   string        $source   Language tag of the strings, empty: detected by the service
	 * @param   string        $target   Language tag of the translation
	 * @param   boolean|null  $html     Translate the strings as HTML, keeping their tags in place. null: the strings that have HTML markup,
	 *                                  if the configuration preserves HTML formatting. Plain text is not sent as HTML: its line breaks
	 *                                  would be lost
	 *
	 * @return  array    The translated strings
	 *
	 * @throws  FlexicontentTranslationException
	 */
	public function translate(array $texts, $source, $target, $html = null)
	{
		$preserve = $html === null && (int) ComponentHelper::getParams('com_flexicontent')->get('translation_preserve_html', 1);
		$limit    = $this->maxRequest() - static::REQUEST_OVERHEAD;
		$result   = array();
		$parts    = array();
		$groups   = array();

		foreach ($texts as $i => $text)
		{
			$result[$i] = '';
			$text       = (string) $text;

			if (trim($text) === '')
			{
				continue;
			}

			// A request translates either plain text or HTML
			$mode = $html === null ? $preserve && self::isHtml($text) : (bool) $html;

			$pieces = self::size($text) <= $limit
				? array(array(true, $text))
				// The parts are measured without the 2 quotes of a string, they are added to each other
				: FlexicontentTranslationSplitter::split($text, $mode || self::isHtml($text), $limit - 2, function ($part) {
					return self::size($part) - 2;
				});

			foreach ($pieces as $n => $piece)
			{
				$parts[$i][$n] = $piece[1];

				if ($piece[0])
				{
					$groups[(int) $mode][] = array($i, $n);
				}
			}
		}

		foreach ($groups as $mode => $positions)
		{
			$strings = array();

			foreach ($positions as $position)
			{
				$strings[] = $parts[$position[0]][$position[1]];
			}

			$batches = $this->batches($strings);

			foreach ($batches as $batch)
			{
				// A long text takes several requests, each of them gets its time
				if (count($batches) > 1)
				{
					@set_time_limit(max(120, static::TIMEOUT + 30));
				}

				$translated = $this->rotate(function () use ($batch, $source, $target, $mode) {
					$translated = $this->request(array_values($batch), (string) $source, (string) $target, (bool) $mode);

					if (count($translated) !== count($batch))
					{
						throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_RESPONSE', $this->getName()));
					}

					foreach (array_values($batch) as $n => $text)
					{
						$translated[$n] = $this->keepShortcodes($text, (string) $translated[$n]);
					}

					return $translated;
				});

				foreach (array_keys($batch) as $n => $k)
				{
					$parts[$positions[$k][0]][$positions[$k][1]] = (string) $translated[$n];
				}
			}
		}

		foreach ($parts as $i => $pieces)
		{
			$result[$i] = implode('', $pieces);
		}

		return $result;
	}


	/**
	 * Put back the constructs in curly brackets, e.g. {loadposition name}, that a service has translated.
	 * A translation service does not know them, and Joomla and its plugins do not know the translated ones.
	 * The translation is refused when it is not certain which one of the original a translated one was: the service can
	 * have changed their order too
	 *
	 * @param   string  $text          The original
	 * @param   string  $translation   Its translation
	 *
	 * @return  string  The translation with the constructs of the original
	 *
	 * @throws  FlexicontentTranslationException  If some of them are missing or added, or cannot be told apart
	 */
	private function keepShortcodes($text, $translation)
	{
		$pattern = '~\{[^{}\r\n]{0,300}\}~';

		preg_match_all($pattern, $text, $before);
		preg_match_all($pattern, $translation, $after);

		// Those that were kept can have another place in the sentence
		$changed = array();
		$missing = $before[0];

		foreach ($after[0] as $n => $shortcode)
		{
			$k = array_search($shortcode, $missing, true);

			if ($k === false)
			{
				$changed[] = $n;
			}
			else
			{
				unset($missing[$k]);
			}
		}

		$original = count($changed) === count($missing) ? $this->matchShortcodes($after[0], $changed, $missing) : null;

		if ($original === null)
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_DAMAGED', $this->getName(),
				Text::_('FLEXI_TRANSLATION_ERR_ANSWER_SHORTCODES')));
		}

		if (!$changed)
		{
			return $translation;
		}

		$n = -1;

		return preg_replace_callback($pattern, function ($match) use ($original, &$n) {
			$n++;
			return $original[$n] ?? $match[0];
		}, $translation);
	}


	/**
	 * Find the original of every changed construct. The words are translated, the other characters are not: they tell an
	 * opening from a closing one, or one with a number from another one
	 *
	 * @param   array  $found    All constructs of the translation
	 * @param   array  $changed  The positions of the changed ones
	 * @param   array  $missing  The constructs of the original that the translation does not have
	 *
	 * @return  array|null  position => original, null when more than one original is possible
	 */
	private function matchShortcodes(array $found, array $changed, array $missing)
	{
		if (count(array_unique($missing)) < 2)
		{
			return array_combine($changed, $missing);
		}

		$form      = static function ($shortcode) { return preg_replace('~[\p{L}\p{M}\s]+~u', '', $shortcode); };
		$originals = array();
		$matched   = array();

		foreach ($missing as $shortcode)
		{
			$originals[$form($shortcode)][] = $shortcode;
		}

		foreach ($changed as $n)
		{
			$key = $form($found[$n]);

			if (empty($originals[$key]) || count(array_unique($originals[$key])) > 1)
			{
				return null;
			}

			$matched[$n] = array_pop($originals[$key]);
		}

		return $matched;
	}


	/**
	 * The size of a string in a request
	 */
	public static function size($text)
	{
		return strlen(self::encode((string) $text));
	}


	/**
	 * JSON of a request. Characters are not escaped: an escaped Cyrillic letter takes 6 bytes instead of 2
	 */
	private static function encode($data)
	{
		return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	}


	/**
	 * Has the string HTML markup (a tag or a comment), a '<' of a plain text like '<3' is not one
	 */
	public static function isHtml($text)
	{
		return (bool) preg_match('~<(?:!--|/?[a-z][a-z0-9:-]*(?:\s[^<>]*)?/?>)~i', (string) $text);
	}


	/**
	 * Split strings into the parts that are sent in a request each, the keys are preserved
	 */
	private function batches(array $texts)
	{
		$batches = array();
		$batch   = array();
		$bytes   = 0;

		foreach ($texts as $i => $text)
		{
			// The comma between the strings is counted too
			$size = self::size($text) + 1;

			if ($batch && (count($batch) >= $this->maxStrings() || $bytes + $size > $this->maxRequest() - static::REQUEST_OVERHEAD))
			{
				$batches[] = $batch;
				$batch     = array();
				$bytes     = 0;
			}

			$batch[$i] = $text;
			$bytes    += $size;
		}

		if ($batch)
		{
			$batches[] = $batch;
		}

		return $batches;
	}


	/**
	 * POST a JSON request and get the decoded JSON response, repeating it after temporary refusals
	 *
	 * @param   string  $url       The URL
	 * @param   array   $headers   The headers (name => value)
	 * @param   array   $data      The request data
	 *
	 * @return  array   The decoded response
	 *
	 * @throws  FlexicontentTranslationException
	 */
	protected function post($url, array $headers, array $data)
	{
		return $this->call($url, $headers + array('Content-Type' => 'application/json; charset=utf-8'), self::encode($data));
	}


	/**
	 * Send a GET request and get the decoded JSON response, see post()
	 */
	protected function get($url, array $headers)
	{
		return $this->call($url, $headers, null);
	}


	private function call($url, array $headers, $body)
	{
		$headers += array('User-Agent' => 'FLEXIcontent');
		$delays   = static::$retry_delays;

		while (true)
		{
			list($status, $response, $error) = static::$transport
				? call_user_func(static::$transport, $url, $headers, $body)
				: self::send($url, $headers, $body, static::TIMEOUT);

			if (($status !== 429 && $status < 500) || !$delays)
			{
				break;
			}

			// Another key is tried at once, instead of repeating the request
			if ($this->spare && $this->switchesKey($this->failure($status, '')))
			{
				break;
			}

			sleep((int) array_shift($delays));
		}

		if (!$status)
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_CONNECT', $this->getName(), $error), true);
		}

		$decoded = json_decode((string) $response, true);

		if ($status !== 200)
		{
			$message = '';

			$this->response_error = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : array();

			if (is_array($decoded))
			{
				$message = $decoded['error']['message'] ?? $decoded['message'] ?? '';
			}

			$exception         = $this->failure($status, (string) $message);
			$exception->status = $status;

			throw $exception;
		}

		if (!is_array($decoded))
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_RESPONSE', $this->getName()));
		}

		return $decoded;
	}


	/**
	 * The exception for a refused request
	 */
	protected function failure($status, $message)
	{
		$refused   = in_array($status, array(401, 403), true);
		$exception = new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_REQUEST', $this->getName(), $status, $message), $refused);

		if ($refused)
		{
			$exception->reason = 'key';
		}

		return $exception;
	}


	private static function send($url, array $headers, $body, $timeout = self::TIMEOUT)
	{
		if (!function_exists('curl_init'))
		{
			return array(0, '', 'cURL is not available');
		}

		$lines = array();

		foreach ($headers as $name => $value)
		{
			// A header value must stay on its line
			$lines[] = $name . ': ' . str_replace(array("\r", "\n"), '', $value);
		}

		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_HTTPHEADER     => $lines,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			// The translation of a long text takes time, a request without a body (GET) only reads a few numbers
			CURLOPT_TIMEOUT        => $body === null ? 15 : $timeout,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		));

		if ($body !== null)
		{
			curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body));
		}

		$response = curl_exec($ch);
		$result   = array(
			$response === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
			(string) $response,
			(string) curl_error($ch),
		);

		// The handle is closed when it is destroyed
		unset($ch);

		return $result;
	}
}
