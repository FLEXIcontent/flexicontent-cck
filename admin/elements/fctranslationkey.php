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

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

require_once __DIR__ . '/../helpers/translation/translator.php';

/**
 * API key of a translation engine, in the component configuration. Every key has a button that tests it, before
 * the configuration is saved too. With multiple="true" it is a list of keys, with buttons that add and remove them
 */
class JFormFieldFctranslationkey extends \Joomla\CMS\Form\FormField
{
	/**
	 * Element name
	 *
	 * @var  string
	 */
	protected $type = 'Fctranslationkey';

	function getInput()
	{
		$document = Factory::getApplication()->getDocument();
		$script   = '/administrator/components/com_flexicontent/assets/js/fc-translate.js';

		// Needed by the script to read its options and by its requests
		HTMLHelper::_('behavior.core');
		$document->addScript(Uri::root(true) . $script, array('version' => (string) @filemtime(JPATH_ROOT . $script)), array('defer' => true));

		$list = (bool) $this->multiple;
		$keys = $list
			? array_values(array_filter((array) $this->value, function ($key) { return is_string($key) && trim($key) !== ''; }))
			: array(is_string($this->value) ? $this->value : '');
		$rows = '';

		foreach ($keys as $n => $key)
		{
			$rows .= $this->row($key, $list ? $this->id . '_' . $n : $this->id, $list);
		}

		$service = (string) $this->element['engine'];

		// Shown by the script when the main service of the configuration is switched off
		$offNote = Text::sprintf('FLEXI_TRANSLATION_MAIN_OFF', FlexicontentTranslator::getLabel($service));

		// A column of a fixed width: the options page lays out a div of a field as a row, as wide as its content
		return '<div class="fc-tkeys" data-engine="' . $this->escape($service) . '" data-token="' . Session::getFormToken() . '"'
			. ' data-off-note="' . $this->escape($offNote) . '"'
			. ' style="display:flex;flex-direction:column;flex-wrap:nowrap;align-items:flex-start;gap:8px;width:100%;max-width:640px;flex:0 1 640px;">'
			// The list is posted even with no key in it, so that removing the last one is saved
			. ($list ? '<input type="hidden" name="' . $this->escape($this->name) . '" value="" />' : '')
			. $rows
			. ($list
				? '<button type="button" class="btn btn-sm btn-outline-success fc-tkey-add"><span class="icon-plus" aria-hidden="true"></span> '
					. $this->escape(Text::_('FLEXI_TRANSLATION_KEY_ADD')) . '</button>'
					. '<template>' . $this->row('', '', true) . '</template>'
				: '')
			. '</div>';
	}


	/**
	 * The input of a key, with its buttons and the place of the answers about it
	 */
	private function row($key, $id, $removable)
	{
		$button = function ($class, $style, $label, $icon) {
			return '<button type="button" class="btn ' . $style . ' ' . $class . '" title="' . $this->escape(Text::_($label)) . '" aria-label="' . $this->escape(Text::_($label)) . '">'
				. '<span class="' . $icon . '" aria-hidden="true"></span></button>';
		};

		// 'new-password': the browser does not fill the input with a saved password
		return '<div class="fc-tkey" style="width:100%;">'
			. '<div class="input-group">'
			. '<input type="password" class="form-control" name="' . $this->escape($this->name) . '"' . ($id !== '' ? ' id="' . $this->escape($id) . '"' : '')
			. ' value="' . $this->escape($key) . '" autocomplete="new-password" spellcheck="false" />'
			. $button('fc-tkey-show', 'btn-secondary', 'FLEXI_TRANSLATION_KEY_SHOW', 'icon-eye')
			. '<button type="button" class="btn btn-outline-primary fc-tkey-test">' . $this->escape(Text::_('FLEXI_TRANSLATION_TEST_BTN')) . '</button>'
			. ($removable ? $button('fc-tkey-remove', 'btn-outline-danger', 'FLEXI_TRANSLATION_KEY_REMOVE', 'icon-times') : '')
			. '</div>'
			. '<div class="fc-tkey-status" aria-live="polite"></div>'
			. '</div>';
	}


	private function escape($value)
	{
		return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
	}
}
