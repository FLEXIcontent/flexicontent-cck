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

use Joomla\CMS\Language\Text;

/**
 * DeepL API, https://developers.deepl.com/api-reference/translate
 */
class FlexicontentTranslationDeepl extends FlexicontentTranslationEngine
{
	const NAME  = 'deepl';
	const LABEL = 'DeepL';

	/**
	 * The value that the service reports for a limit that is not set
	 */
	const NO_LIMIT = 1000000000000;

	/**
	 * 128 KiB, https://developers.deepl.com/docs/resources/usage-limits
	 */
	const MAX_REQUEST = 131072;


	/**
	 * DeepL code of the language of the strings (languages only, without variants)
	 */
	public static function sourceCode($tag)
	{
		$code = strtoupper(explode('-', (string) $tag)[0]);

		return $code === 'NO' ? 'NB' : $code;
	}


	/**
	 * DeepL code of the language of the translation, some languages need a variant
	 */
	public static function targetCode($tag)
	{
		$tag  = strtoupper((string) $tag);
		$code = self::sourceCode($tag);

		switch ($code)
		{
			case 'EN':
				return $tag === 'EN-US' ? 'EN-US' : 'EN-GB';

			case 'PT':
				return $tag === 'PT-BR' ? 'PT-BR' : 'PT-PT';

			case 'ZH':
				return in_array($tag, array('ZH-TW', 'ZH-HK'), true) ? 'ZH-HANT' : 'ZH-HANS';

			case 'FR':
				return $tag === 'FR-CA' ? 'FR-CA' : 'FR';

			case 'DE':
				return $tag === 'DE-CH' ? 'DE-CH' : 'DE';
		}

		return $code;
	}


	protected function request(array $texts, $source, $target, $html)
	{
		$data = array('text' => $texts, 'target_lang' => self::targetCode($target));

		if ($source !== '')
		{
			$data['source_lang'] = self::sourceCode($source);
		}

		if ($html)
		{
			$data['tag_handling'] = 'html';
		}

		$response = $this->post($this->host() . '/v2/translate', $this->authorization(), $data);

		return array_column($response['translations'] ?? array(), 'text');
	}


	/**
	 * https://developers.deepl.com/api-reference/usage-and-quota
	 */
	public function getUsage()
	{
		$response = $this->get($this->host() . '/v2/usage', $this->authorization());

		if (!isset($response['character_count'], $response['character_limit']))
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_RESPONSE', $this->getName()));
		}

		$limit = function ($value) {
			return $value === null || $value >= self::NO_LIMIT ? null : (int) $value;
		};

		return array(
			'used'       => (int) $response['character_count'],
			'limit'      => $limit($response['character_limit']),
			// Reported for the keys of the Pro plan only
			'key_used'   => (int) ($response['api_key_character_count'] ?? 0),
			'key_limit'  => $limit($response['api_key_character_limit'] ?? null),
			'period_end' => substr((string) ($response['end_time'] ?? ''), 0, 10),
		);
	}


	private function host()
	{
		// The keys of the free plan end with ':fx', they use another server
		return substr($this->key, -3) === ':fx' ? 'https://api-free.deepl.com' : 'https://api.deepl.com';
	}


	private function authorization()
	{
		return array('Authorization' => 'DeepL-Auth-Key ' . $this->key);
	}


	protected function failure($status, $message)
	{
		// 456: the characters limit of the plan was reached
		if ($status === 456)
		{
			$exception         = new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_QUOTA', $this->getName()), true);
			$exception->reason = 'limit';

			return $exception;
		}

		return parent::failure($status, $message);
	}
}
