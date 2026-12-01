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

/**
 * Google Cloud Translation API, Basic (v2), https://docs.cloud.google.com/translate/docs/reference/rest/v2/translate
 */
class FlexicontentTranslationGoogle extends FlexicontentTranslationEngine
{
	const NAME  = 'google';
	const LABEL = 'Google Translate';

	/**
	 * 100K bytes, https://docs.cloud.google.com/translate/quotas
	 */
	const MAX_REQUEST = 100000;


	/**
	 * The list of languages is free of charge, https://docs.cloud.google.com/translate/docs/reference/rest/v2/languages
	 */
	public function verify()
	{
		$this->get('https://translation.googleapis.com/language/translate/v2/languages', array('X-goog-api-key' => $this->key));

		return null;
	}


	public static function languageCode($tag)
	{
		$tag  = (string) $tag;
		$code = strtolower(explode('-', $tag)[0]);

		if ($code === 'zh')
		{
			return in_array(strtoupper($tag), array('ZH-TW', 'ZH-HK'), true) ? 'zh-TW' : 'zh-CN';
		}

		if (strtoupper($tag) === 'PT-PT')
		{
			return 'pt-PT';
		}

		return $code === 'nb' ? 'no' : $code;
	}


	protected function request(array $texts, $source, $target, $html)
	{
		// The default format of the API is HTML
		$data = array('q' => $texts, 'target' => self::languageCode($target), 'format' => $html ? 'html' : 'text');

		if ($source !== '')
		{
			$data['source'] = self::languageCode($source);
		}

		// The key is sent in a header, not in the URL (URLs are logged)
		$response = $this->post('https://translation.googleapis.com/language/translate/v2', array('X-goog-api-key' => $this->key), $data);

		return array_column($response['data']['translations'] ?? array(), 'translatedText');
	}


	protected function failure($status, $message)
	{
		$exception = parent::failure($status, $message);

		// A reached limit is reported as a refusal too, only its message tells
		if ($status === 429 || ($status === 403 && preg_match('/limit exceeded|quota|exhausted/i', $message)))
		{
			$exception->reason = 'limit';
		}
		// A wrong or expired key is reported as a bad request
		elseif ($status === 400 && stripos($message, 'API key') !== false)
		{
			$exception->reason = 'key';
			$exception->fatal  = true;
		}

		return $exception;
	}
}
