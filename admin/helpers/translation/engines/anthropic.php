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

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;

/**
 * Anthropic API (Claude), Messages with structured outputs, https://platform.claude.com/docs/en/api/messages
 */
class FlexicontentTranslationAnthropic extends FlexicontentTranslationLlm
{
	const NAME  = 'anthropic';
	const LABEL = 'Anthropic';

	const API     = 'https://api.anthropic.com/v1';
	const VERSION = '2026-10-21';

	/**
	 * The values of the effort parameter, older models such as claude-haiku-4-5 take none of them
	 */
	const REASONING = array('low', 'medium', 'high', 'xhigh', 'max');

	/**
	 * The limit of an answer, the thinking of the model included
	 */
	const MAX_TOKENS = 16000;

	/**
	 * The models whose declined requests the API can repeat on another model, and the beta that does it
	 */
	const FALLBACK_MODELS = array('claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5');
	const FALLBACK_BETA   = 'server-side-fallback-2026-07-01';

	private $fallback = true;


	public function __construct($keys)
	{
		parent::__construct($keys);

		$this->setFallback(ComponentHelper::getParams('com_flexicontent')->get('translation_anthropic_fallback', 1));
	}


	/**
	 * Have a request that the safety filters decline repeated on the model that Anthropic recommends
	 */
	public function setFallback($on)
	{
		$this->fallback = (bool) (int) $on;
	}


	protected function complete($instructions, $input, array $schema)
	{
		$output = array('format' => array('type' => 'json_schema', 'schema' => $schema));

		if ($this->reasoning !== '')
		{
			$output['effort'] = $this->reasoning;
		}

		$data = array(
			'model'         => $this->model,
			'max_tokens'    => self::MAX_TOKENS,
			'system'        => $instructions,
			'messages'      => array(array('role' => 'user', 'content' => $input)),
			'output_config' => $output,
		);

		$headers = $this->authorization();

		if ($this->fallback && in_array($this->model, self::FALLBACK_MODELS, true))
		{
			$headers['anthropic-beta'] = self::FALLBACK_BETA;
			$data['fallbacks']         = 'default';
		}

		$response = $this->post(self::API . '/messages', $headers, $data);
		$stop     = (string) ($response['stop_reason'] ?? '');

		// A declined request is answered successfully, only the reason of the stop tells
		if ($stop === 'refusal')
		{
			$details = $response['stop_details'] ?? array();

			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_DECLINED', $this->getName(), $this->model,
				trim(($details['category'] ?? '') . ' ' . ($details['explanation'] ?? ''))));
		}

		// The answer was cut off
		if ($stop === 'max_tokens' || $stop === 'model_context_window_exceeded')
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_INCOMPLETE', $this->getName(), $this->model, $stop));
		}

		$answer = '';

		// The content can begin with blocks of the thinking of the model
		foreach ($response['content'] ?? array() as $block)
		{
			if (($block['type'] ?? '') === 'text')
			{
				$answer .= (string) ($block['text'] ?? '');
			}
		}

		return $answer;
	}


	/**
	 * Asking for the models is free of charge, it tells whether the key is accepted and has the entered models.
	 * Each is asked for by itself: the list of the API does not contain the aliases of the models
	 */
	public function verify()
	{
		if (!$this->models)
		{
			$this->get(self::API . '/models?limit=1', $this->authorization());

			$exception         = new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_NO_MODEL', $this->getName()), true);
			$exception->reason = 'model';

			throw $exception;
		}

		$missing = array();

		foreach ($this->models as $model)
		{
			try
			{
				$this->get(self::API . '/models/' . rawurlencode($model), $this->authorization());
			}
			catch (FlexicontentTranslationException $e)
			{
				if ($e->status !== 404)
				{
					throw $e;
				}

				$missing[] = $model;
			}
		}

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
		return array('x-api-key' => $this->key, 'anthropic-version' => self::VERSION);
	}


	/**
	 * https://platform.claude.com/docs/en/api/errors
	 */
	protected function failure($status, $message)
	{
		$exception = parent::failure($status, $message);

		// No credit
		if ($status === 402 || ($status === 400 && stripos($message, 'credit balance') !== false))
		{
			$exception->reason = 'limit';
			$exception->fatal  = true;
		}
		// A limit of requests passes, the monthly limit of spending does not
		elseif ($status === 429)
		{
			$exception->reason = 'limit';
			$exception->fatal  = ($this->response_error['details']['error_code'] ?? '') === 'enforced_spend_limit_reached';
		}
		// A model that does not exist, or one that the key has no access to
		elseif ($status === 404)
		{
			$exception->reason = 'model';
			$exception->fatal  = true;
		}
		// The model does not accept the reasoning effort, every request would be refused
		elseif ($status === 400 && $this->reasoning !== '' && stripos($message, 'effort') !== false)
		{
			$exception         = new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_REASONING', $this->getName(), $this->model,
				$this->reasoning, $message), true);
			$exception->reason = 'reasoning';
		}

		return $exception;
	}
}
