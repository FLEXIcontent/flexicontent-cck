<?php
/**
 * The "Item actions" field replaces the buttons of the item template only when the field is displayed, and has no link
 * to a PDF that does not exist. Runs the real methods on doubles.
 *
 * Run: php tests/item-actions-buttons.php
 */
$root   = dirname(__DIR__);
$fields = str_replace("\r\n", "\n", file_get_contents($root . '/site/classes/flexicontent.fields.php'));
$plugin = str_replace("\r\n", "\n", file_get_contents($root . '/plugins/flexicontent_fields/item_actions/item_actions.php'));
$check  = static function ($ok, $label) { if (!$ok) throw new RuntimeException($label); };

$start = strpos($fields, 'private static function markItemButtons(');
$check($start !== false, 'markItemButtons() not found');
eval('class Marker { public static function run($item, $field) { self::markItemButtons($item, $field); } '
	. substr($fields, $start, strpos($fields, "\n\t}\n", $start) + 3 - $start) . '}');

$item = new stdClass;
Marker::run($item, (object) array('name' => 'text'));
$check(empty($item->_fc_actions_buttons_rendered), 'Another field does not hide the buttons');
Marker::run($item, (object) array('replaces_item_buttons' => false));
$check(empty($item->_fc_actions_buttons_rendered), 'The option of the field is off');
Marker::run($item, (object) array('replaces_item_buttons' => true));
$check($item->_fc_actions_buttons_rendered === true, 'The displayed field replaces the buttons');

// Creating the display of the field is not enough
$check(strpos($plugin, '_fc_actions_buttons_rendered') === false, 'The field does not mark the item itself');
$check(strpos($plugin, '$field->replaces_item_buttons = ') !== false, 'The field tells that it has the buttons');

// The two places where a field is displayed: a template position (after the check for an empty display), and by name
$positions = substr($fields, strpos($fields, 'static function &renderPositions('));
$positions = substr($positions, 0, strpos($positions, "\n\t}\n"));
$empty     = strpos($positions, 'if ( !isset($field->display) || !strlen($field->display) ) continue;');
$check($empty && strpos($positions, 'self::markItemButtons($item, $field);') > $empty, 'Template position');
$single = substr($fields, strpos($fields, 'static function getFieldDisplay('));
$check(strpos(substr($single, 0, strpos($single, "\n\t}\n")), 'self::markItemButtons($item, $field);') !== false, 'Displayed by its name');

$check(strpos($plugin, 'format=pdf') !== false ? strpos($plugin, "&format=pdf") === false : true, 'No link to a PDF');

echo "Item actions buttons passed\n";
