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

require_once __DIR__ . '/../helpers/translation/translator.php';

/**
 * The prompt of the language models, in the component configuration. It starts with the default prompt,
 * a button puts the default back
 */
class JFormFieldFctranslationprompt extends \Joomla\CMS\Form\FormField
{
	/**
	 * Element name
	 *
	 * @var  string
	 */
	protected $type = 'Fctranslationprompt';

	function getInput()
	{
		$default = FlexicontentTranslationLlm::DEFAULT_PROMPT;
		$value   = is_string($this->value) && trim($this->value) !== '' ? $this->value : $default;
		$escape  = function ($text) {
			return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
		};

		// A column: the options page lays out a div of a field as a row. The button is handled by fc-translate.js
		return '<div class="fc-tprompt" style="display:flex;flex-direction:column;flex-wrap:nowrap;align-items:flex-start;gap:8px;width:100%;max-width:900px;flex:0 1 900px;">'
			. '<textarea class="form-control" style="width:100%;" rows="14" name="' . $escape($this->name) . '" id="' . $escape($this->id) . '"'
			. ' data-default="' . $escape($default) . '" spellcheck="false">' . $escape($value) . '</textarea>'
			. '<button type="button" class="btn btn-sm btn-outline-secondary fc-tprompt-reset">' . $escape(Text::_('FLEXI_TRANSLATION_PROMPT_RESET')) . '</button>'
			. '</div>';
	}
}
