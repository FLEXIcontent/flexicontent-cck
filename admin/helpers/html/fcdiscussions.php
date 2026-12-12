<?php
/**
 * @package         FLEXIcontent
 * @version         5.5
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die;

require_once('fcbase.php');


/**
 * Fcdiscussions HTML helper: the manager of the comments / questions of the 'discussion' fields
 */
abstract class JHtmlFcdiscussions extends JHtmlFcbase
{
	static $tooltip_class  = 'hasTooltip';
	static $btn_sm_class   = 'btn btn-sm';
	static $btn_iv_class   = 'btn-dark';
	static $btn_mbar_class = 'btn-outline-info';
	static $ctrl = 'discussions';
	static $name = 'discussion';
	static $title_propname = 'text';
	static $state_propname = 'state';
	static $layout_type = null;


	/**
	 * The item page (the row is the commented item)
	 */
	protected static function _getPreviewUrl($row)
	{
		return FlexicontentHelperRoute::getItemRoute($row->id . ':' . $row->alias, $row->categoryslug, 0, $row);
	}


	/**
	 * The approve / unapprove toggler
	 *
	 * @param   object   $row  The row
	 * @param   int      $i    Row number
	 *
	 * @return  string   HTML code
	 */
	public static function approved($row, $i)
	{
		static $states = null;

		if ($states === null)
		{
			$svg_open  = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false" style="display:block;"><path fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" d="';
			$svg_check = $svg_open . 'M4 12.5l5 5L20 6.5"/></svg>';
			$svg_cross = $svg_open . 'M6 6l12 12M18 6L6 18"/></svg>';

			// Icon, task, title, action, style
			$states = array(
				0 => array($svg_cross, static::$ctrl . '.approved', \Joomla\CMS\HTML\HTMLHelper::tooltipText('FLEXI_DC_UNAPPROVED'), \Joomla\CMS\HTML\HTMLHelper::tooltipText('FLEXI_TOGGLE'), 'color: #b45309;'),
				1 => array($svg_check, static::$ctrl . '.unapproved', \Joomla\CMS\HTML\HTMLHelper::tooltipText('FLEXI_DC_APPROVED'), \Joomla\CMS\HTML\HTMLHelper::tooltipText('FLEXI_TOGGLE'), 'color: #198754;'),
			);
		}

		$state = $states[(int) $row->approved ? 1 : 0];

		return $row->canEditState && $row->canCheckin
			? '
			<a href="javascript:;" onclick="return Joomla.listItemTask(\'cb' . $i . '\',\'' . $state[1] . '\')" class="fclink-approved ' . static::$tooltip_class . '" title="' . $state[3] . '"
				style="display:inline-block;text-decoration:none;cursor:pointer;' . $state[4] . '">' . $state[0] . '</a>
			' : '
			<span class="fclink-approved ' . static::$tooltip_class . '" title="' . $state[2] . '" style="display:inline-block;opacity:0.6;' . $state[4] . '">' . $state[0] . '</span>';
	}
}
