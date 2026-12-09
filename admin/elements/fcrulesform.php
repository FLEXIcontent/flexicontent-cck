<?php
/**
 * @package         FLEXIcontent
 * @version         3.4
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2020, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

// Check to ensure this file is included in Joomla!
defined('_JEXEC') or die('Restricted access');

/**
 * Joomla's permissions field, for a form that is shown on the site (the front-end item form)
 *
 * When a rule is changed, Joomla's field stores it at once (com_config, task 'application.store'). Only the
 * administrator has that task. On the site the request ends in "404 Invalid controller class: application": nothing
 * is stored, and the field shows an error for every rule that the user changes, although the rules are stored
 * when the form is saved.
 *
 * This field prints the same markup without the attribute that makes Joomla's script send a changed rule, and
 * with a note that the rules are stored with the form. The rules are posted with the form as before.
 *
 * Usage:  <field name="rules" type="fcrulesform" component="com_flexicontent" section="article" filter="rules" ... />
 */
class JFormFieldFcrulesform extends \Joomla\CMS\Form\Field\RulesField
{
	/**
	 * Method to get the field input markup
	 *
	 * @return  string  The field input markup
	 */
	protected function getInput()
	{
		return self::saveWithForm(parent::getInput(), \Joomla\CMS\Language\Text::_('FLEXI_RULES_SAVED_WITH_FORM'));
	}


	/**
	 * Make the permissions field a plain part of its form: no rule is sent when a select changes
	 *
	 * Joomla's script (joomla-field-permissions) listens to the elements that have the attribute
	 * data-onchange-task and sends the rule if its value is 'permissions.apply'
	 *
	 * @param   string  $html  The markup of Joomla's permissions field
	 * @param   string  $note  The text that tells the user when the rules are stored
	 *
	 * @return  string  The markup
	 */
	public static function saveWithForm($html, $note)
	{
		$html = preg_replace('/(<[a-z][^<>]*?)\s+data-onchange-task=(["\'])permissions\.apply\2/i', '$1', (string) $html);

		return '<div class="alert alert-info fc-rules-save-note">' . htmlspecialchars((string) $note, ENT_COMPAT, 'UTF-8') . '</div>' . "\n" . $html;
	}
}
