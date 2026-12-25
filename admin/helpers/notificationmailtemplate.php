<?php
/**
 * @package         FLEXIcontent
 * @version         5.1
 *
 * @author          FLEXIcontent team, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright (C) 2025, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Mail\MailTemplate;

/**
 * MailTemplate subclass that renders the FLEXIcontent {if ...} blocks.
 *
 * The conditions are evaluated on the raw template fields, before Joomla
 * translates the language keys and replaces the {TAG} tags. This way the value
 * of a custom field can never be interpreted as a condition.
 */
class FlexicontentMailTemplate extends MailTemplate
{
	/** Mailers currently sending; a stack also isolates nested sends. */
	protected static $sendingMailers = array();

	/**
	 * Raw condition context.
	 *
	 * @var array
	 */
	protected $conditionContext = array();

	/**
	 * Diagnostics collected while rendering the conditions.
	 *
	 * @var array
	 */
	protected $conditionErrors = array();

	/** Escape the values of the tags in the HTML version. */
	protected $escapeValues = false;

	/** 1: the subject is filled next, 2: the text version, 3: the HTML version, 0: nothing to escape. */
	protected $escapeStep = 0;

	/** The text version, before its tags are filled. */
	protected $textVersion = '';

	/** Plain text derived from an HTML-only template before any visitor values are inserted. */
	protected $plainFallback = '';

	/** Joomla can recurse into array tags. Only the outer calls advance the rendering step. */
	protected $replacing = false;

	/**
	 * Set the raw condition context.
	 *
	 * @param   array  $context  Condition context
	 *
	 * @return  void
	 */
	public function setConditionContext(array $context)
	{
		$this->conditionContext = $context;
	}

	/**
	 * Get the diagnostics collected while rendering the conditions.
	 *
	 * @return  array
	 */
	public function getConditionErrors()
	{
		return $this->conditionErrors;
	}

	/**
	 * Escape the values of the tags in the HTML version, for a Joomla version that does not do it (before 5.1.3).
	 *
	 * @param   bool  $escape
	 *
	 * @return  void
	 */
	public function setEscapeValues($escape)
	{
		$this->escapeValues = (bool) $escape;
	}

	/** Match the legacy HTML-to-text fallback without stripping or encoding the values of tags. */
	public function setPlainFallback($html)
	{
		$text = strip_tags(str_ireplace(array('<br>', '<br />', '<br/>'), "\n", (string) $html));
		$this->plainFallback = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * These Joomla versions fill the subject, the text version and the HTML version, in this order and with the same
	 * values. The subject and the text version keep the values as they were written.
	 *
	 * @param   string  $text    The text
	 * @param   array   $tags    The values
	 * @param   bool    $isHtml  Only in newer Joomla versions
	 *
	 * @return  string
	 */
	protected function replaceTags($text, $tags, $isHtml = false)
	{
		if ($this->replacing || !$this->escapeStep)
		{
			return parent::replaceTags($text, $tags, $isHtml);
		}

		$this->replacing = true;

		try
		{
			switch ($this->escapeStep++)
			{
				case 2:
					if (trim((string) $text) === '') $text = $this->plainFallback;
					$this->textVersion = $text;
					break;

				case 3:
					$this->escapeStep = 0;

					// Without an own HTML version Joomla makes it of the text version, with its values
					$text = trim((string) $text) === '' ? nl2br((string) $this->textVersion, false) : $text;
					if ($this->escapeValues) $tags = static::escapeTags($tags);
					break;
			}

			return parent::replaceTags($text, $tags, $isHtml);
		}
		finally
		{
			$this->replacing = false;
		}
	}

	/** Safe inside HTML text and inside quoted attributes. */
	protected static function escapeTags(array $tags)
	{
		return array_map(static function ($value) {
			return is_array($value) ? static::escapeTags($value) : (is_string($value) ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : $value);
		}, $tags);
	}

	/**
	 * Scope the context used by Joomla's static template loader to this send.
	 *
	 * @return  boolean
	 */
	public function send()
	{
		self::$sendingMailers[] = $this;
		$this->escapeStep = ($this->escapeValues || $this->plainFallback !== '') ? 1 : 0;

		try
		{
			return parent::send();
		}
		finally
		{
			array_pop(self::$sendingMailers);
		}
	}

	/**
	 * Load the raw template before Joomla translates fields and replaces tags.
	 *
	 * @param   string  $key       Template identifier
	 * @param   string  $language  Language code of the template
	 *
	 * @return  object|null
	 */
	public static function getTemplate($key, $language)
	{
		$mail = parent::getTemplate($key, $language);
		$mailer = end(self::$sendingMailers);

		return $mailer ? $mailer->renderTemplateConditions($mail) : $mail;
	}

	/**
	 * Joomla 6 loads the template with $this->loadTemplate() inside send(). Its static
	 * getTemplate() uses a plain MailTemplate instance and is not called by send().
	 *
	 * @param   string  $key       Template identifier
	 * @param   string  $language  Language code of the template
	 *
	 * @return  \stdClass|null
	 */
	protected function loadTemplate(string $key, string $language): ?\stdClass
	{
		return $this->renderTemplateConditions(parent::loadTemplate($key, $language));
	}

	/** Render only template fields, never data substituted by replaceTags(). */
	protected function renderTemplateConditions($mail)
	{
		if (!$mail || !$this->conditionContext)
		{
			return $mail;
		}

		$original = array(
			'subject'  => $mail->subject ?? '',
			'body'     => $mail->body ?? '',
			'htmlbody' => $mail->htmlbody ?? '',
		);

		foreach (array('subject', 'body', 'htmlbody') as $property)
		{
			if (isset($mail->$property) && $mail->$property !== '')
			{
				$mail->$property = FlexicontentHelperNotificationMail::renderConditions(
					$mail->$property,
					$this->conditionContext,
					$this->conditionErrors
				);
			}
		}

		// Never send an email without subject when the original subject was not empty
		if (trim((string) $mail->subject) === '' && trim((string) $original['subject']) !== '')
		{
			$mail->subject = FlexicontentHelperNotificationMail::stripConditionMarkers($original['subject']);
			$this->conditionErrors[] = 'Empty rendered subject, original subject kept';
		}

		if (trim((string) $mail->body) === '' && trim((string) $mail->htmlbody) === ''
			&& (trim((string) $original['body']) !== '' || trim((string) $original['htmlbody']) !== ''))
		{
			$this->conditionErrors[] = 'Empty rendered body';
		}

		return $mail;
	}
}
