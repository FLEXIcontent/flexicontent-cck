<?php
/**
 * @package         FLEXIcontent
 * @version         5.5
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

require_once __DIR__ . '/fccheckbox.php';
require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';

/**
 * The reactions offered by a Comments / Questions field: the checkboxes of fccheckbox, each with the icon of
 * the reaction in the icon set of the field (the icons that the visitors see, not the emoji of the system of
 * the administrator). Changing the icon set (field dc_reactions_icons) changes the icons at once
 */
class JFormFieldFcdcreactions extends JFormFieldFccheckbox
{
	public $type = 'Fcdcreactions';

	function getInput()
	{
		$html  = parent::getInput();
		$group = $this->group ?: 'attribs';
		$set   = (string) ($this->form ? $this->form->getValue('dc_reactions_icons', $group, 'flat') : 'flat');
		$set   = isset(FlexicontentDiscussion::REACTION_ICON_SETS[$set]) ? $set : 'flat';

		// The icons of every set, for the script that follows the icon set
		$icons = array();

		foreach (array_keys(FlexicontentDiscussion::REACTION_ICON_SETS) as $_set)
		{
			foreach (FlexicontentDiscussion::REACTIONS as $name)
			{
				$icons[$_set][$name] = FlexicontentDiscussion::reactionIcon($_set, $name, 20);
			}
		}

		$html = preg_replace_callback('~value="([a-z]+)" />(\s*<label for="[^"]*" >)~', function ($m) use ($icons, $set) {
			return isset($icons[$set][$m[1]])
				? $m[0] . '<span class="fcdc-cfg-icon" data-reaction="' . $m[1] . '">' . $icons[$set][$m[1]] . '</span>'
				: $m[0];
		}, $html);

		$id = htmlspecialchars($this->id, ENT_QUOTES, 'UTF-8');

		return $html . '
		<style>
			.fcdc-cfg-icon { display: inline-flex; vertical-align: -5px; margin: 0 6px 0 2px; }
			.fcdc-cfg-icon .fcdc-emoji { display: block; flex: none; }
			.fcdc-cfg-icon .fcdc-emoji-mask { background-color: currentColor; -webkit-mask: var(--fcdc-emoji) center / contain no-repeat; mask: var(--fcdc-emoji) center / contain no-repeat; }
			.fcdc-cfg-icon .fcdc-emoji-char { display: inline-flex; align-items: center; justify-content: center; line-height: 1; font-family: "Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji", sans-serif; }
		</style>
		<script>
		(function () {
			var icons = ' . json_encode($icons, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';
			var box = document.getElementById(' . json_encode($id) . ');
			var form = box && box.closest("form");
			var select = form && form.querySelector("[name$=\"[dc_reactions_icons]\"]");

			select && select.addEventListener("change", function () {
				var set = icons[select.value] ? select.value : "flat";

				box.querySelectorAll(".fcdc-cfg-icon").forEach(function (el) {
					el.innerHTML = icons[set][el.getAttribute("data-reaction")] || "";
				});
			});
		})();
		</script>';
	}
}
