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
 * The failures after which the key rotation of a translation engine uses the next key, in the component configuration
 */
class JFormFieldFctranslationswitch extends \Joomla\CMS\Form\FormField
{
	/**
	 * Element name
	 *
	 * @var  string
	 */
	protected $type = 'Fctranslationswitch';

	function getInput()
	{
		// All are checked until a choice is saved: the value is then the default of the field, a string
		$chosen = is_array($this->value) ? $this->value : explode(',', (string) $this->element['default']);
		$name   = htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8');

		// The list is posted even with nothing checked, so that this choice is saved too
		$html = '<input type="hidden" name="' . $name . '" value="" />';

		foreach (array('limit', 'key', 'other') as $reason)
		{
			$id = htmlspecialchars($this->id . '_' . $reason, ENT_QUOTES, 'UTF-8');

			$html .= '<div class="form-check">'
				. '<input type="checkbox" class="form-check-input" name="' . $name . '" id="' . $id . '" value="' . $reason . '"'
				. (in_array($reason, $chosen, true) ? ' checked="checked"' : '') . ' />'
				. '<label class="form-check-label" for="' . $id . '">'
				. htmlspecialchars(Text::_('FLEXI_TRANSLATION_SWITCH_' . strtoupper($reason)), ENT_QUOTES, 'UTF-8') . '</label>'
				. '</div>';
		}

		// A column: the options page lays out a div of a field as a row
		return '<div style="display:flex;flex-direction:column;flex-wrap:nowrap;align-items:flex-start;gap:4px;">' . $html . '</div>';
	}
}
