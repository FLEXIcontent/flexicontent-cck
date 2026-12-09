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
 * Joomla's permissions field, for the form of a FLEXIcontent record (content type, field, item)
 *
 * When a rule is changed, Joomla's field stores it at once (com_config, task 'application.store'). Its script names
 * the asset after the URL of the page that shows the form: (option).(view).(id). For a FLEXIcontent form that is
 *  - 'not', when the URL has no 'view' (e.g. task=items.edit&cid=N). Joomla creates an asset with that name under
 *    the root asset, stores the rule there and answers "success", while the record keeps its old rules
 *  - 'com_flexicontent.(list view).false', after the toolbar button "Edit" of a manager. Joomla stores nothing
 *  - 'com_flexicontent.item.N' for an item, but the asset of an item is 'com_content.article.N'
 *
 * This field adds the asset of the record to the URL that the script posts the rule to. The system plugin gives
 * that name to Joomla (see plgSystemFlexisystem::getRecordAssetName), so the form can be shown at any URL
 *
 * Usage:  <field name="rules" type="fcrules" record_asset="com_flexicontent.type" component="com_flexicontent" section="type" ... />
 *
 * The asset name is (record_asset).(value of the form field 'id')
 */
class JFormFieldFcrules extends \Joomla\CMS\Form\Field\RulesField
{
	/**
	 * Method to get the field input markup
	 *
	 * @return  string  The field input markup
	 */
	protected function getInput()
	{
		$id = (int) $this->form->getValue('id');

		// A new record has no asset. Joomla's own forms name it '(...).false' then, and Joomla stores nothing for such a name
		return self::addRecordAsset(parent::getInput(), (string) $this->element['record_asset'] . '.' . ($id ?: 'false'));
	}


	/**
	 * Add the asset name of the record to the URL that the permissions field posts a changed rule to
	 *
	 * @param   string  $html   The markup of Joomla's permissions field
	 * @param   string  $asset  The asset name of the record
	 *
	 * @return  string  The markup
	 */
	public static function addRecordAsset($html, $asset)
	{
		if (!preg_match('/^[a-z0-9_]+(?:\.[a-z0-9_]+)+$/D', (string) $asset))
		{
			return $html;
		}

		return preg_replace_callback(
			'/(<joomla-field-permissions\b[^>]*?\sdata-uri=")([^"]*)"/',
			static function ($found) use ($asset)
			{
				return $found[1] . $found[2] . (strpos($found[2], '?') === false ? '?' : '&amp;') . 'fcasset=' . $asset . '"';
			},
			(string) $html,
			1
		);
	}
}
