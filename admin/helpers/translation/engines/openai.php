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
 * OpenAI API, Responses, https://developers.openai.com/api/docs/guides/structured-outputs
 */
class FlexicontentTranslationOpenai extends FlexicontentTranslationLlm
{
	const NAME  = 'openai';
	const LABEL = 'OpenAI';

	const API = 'https://api.openai.com/v1';

	/**
	 * https://developers.openai.com/api/docs/guides/reasoning
	 */
	const REASONING = array('none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max');


	protected function complete($instructions, $input, array $schema)
	{
		$data = array(
			'model'        => $this->model,
			'instructions' => $instructions,
			'input'        => $input,
			'text'         => array('format' => array('type' => 'json_schema', 'name' => 'translations', 'strict' => true, 'schema' => $schema)),
			// The texts and their translations are not stored by the service
			'store'        => false,
		);

		if ($this->reasoning !== '')
		{
			$data['reasoning'] = array('effort' => $this->reasoning);
		}

		$response = $this->post(self::API . '/responses', $this->authorization(), $data);

		$status = $response['status'] ?? '';

		// The answer was cut off, e.g. at the limit of its length
		if ($status === 'incomplete')
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_INCOMPLETE', $this->getName(), $this->model,
				(string) ($response['incomplete_details']['reason'] ?? '')));
		}

		if ($status === 'failed')
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_FAILED', $this->getName(), $this->model,
				(string) ($response['error']['message'] ?? '')));
		}

		$answer = '';

		// The output can begin with items of the reasoning of the model
		foreach ($response['output'] ?? array() as $item)
		{
			foreach (($item['type'] ?? '') === 'message' ? $item['content'] ?? array() : array() as $content)
			{
				if (($content['type'] ?? '') === 'refusal')
				{
					throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_DECLINED', $this->getName(), $this->model,
						(string) ($content['refusal'] ?? '')));
				}

				if (($content['type'] ?? '') === 'output_text')
				{
					$answer .= (string) ($content['text'] ?? '');
				}
			}
		}

		return $answer;
	}


	/**
	 * The list of the models is free of charge, it tells whether the key is accepted and has the entered models
	 */
	public function verify()
	{
		try
		{
			$response = $this->get(self::API . '/models', $this->authorization());
		}
		catch (FlexicontentTranslationException $e)
		{
			// A restricted key may translate, and still not be allowed to list the models
			if ($e->status !== 403)
			{
				throw $e;
			}

			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_NO_LIST', $e->getMessage()));
		}

		if (!$this->models)
		{
			$exception         = new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_NO_MODEL', $this->getName()), true);
			$exception->reason = 'model';

			throw $exception;
		}

		$missing = array_diff($this->models, array_column($response['data'] ?? array(), 'id'));

		if ($missing)
		{
			$exception         = new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_MODELS', $this->getName(), implode(', ', $missing)), true);
			$exception->reason = 'model';

			throw $exception;
		}

		return null;
	}


	private function authorization()
	{
		return array('Authorization' => 'Bearer ' . $this->key);
	}


	protected function failure($status, $message)
	{
		$exception = parent::failure($status, $message);
		$code      = (string) ($this->response_error['code'] ?? '');
		$param     = (string) ($this->response_error['param'] ?? '');

		// The model does not accept the reasoning effort, every request would be refused
		if ($status === 400 && $this->reasoning !== '' && (strpos($param, 'reasoning') === 0 || stripos($message, 'reasoning') !== false))
		{
			$exception         = new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_REASONING', $this->getName(), $this->model,
				$this->reasoning, $message), true);
			$exception->reason = 'reasoning';

			return $exception;
		}

		// No credit, or a limit of spending or of requests
		if ($status === 429)
		{
			$exception->reason = 'limit';
			$exception->fatal  = ($this->response_error['type'] ?? '') === 'insufficient_quota'
				|| (bool) preg_match('/exhausted|(spend|usage)_limit_exceeded|insufficient_quota/', $code);
		}
		// A model that does not exist, or one that the key has no access to
		elseif ($status === 404 || $code === 'model_not_found')
		{
			$exception->reason = 'model';
			$exception->fatal  = true;
		}

		return $exception;
	}
}
