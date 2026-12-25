<?php
// Backend View of the Description field: its settings exist, and the text in the items list has the configured length.
// Run: php tests/description-backend-view.php
namespace Joomla\String { class StringHelper {
	static function strlen($s) { return mb_strlen($s); } static function substr($s, $a, $b = null) { return mb_substr($s, $a, $b); }
	static function strrpos($s, $n) { return mb_strrpos($s, $n); } } }
namespace Joomla\CMS\Language { class Text { static function _($s) { return $s; } } }
namespace Joomla\CMS\Component { class ComponentHelper { static $appearance = 0; static function getParams() { return new self; } function get($n, $d) { return self::$appearance; } } }
namespace {
use Joomla\String\StringHelper;
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException($msg, 0, $no, $file, $line); });
$root = dirname(__DIR__);
$count = 0;
$check = function ($ok, $name) use (&$count) { if (!$ok) { echo "FAIL $name\n"; exit(1); } $count++; };
$method = function ($file, $name) use ($root) {
	preg_match('/^\t(?:public |protected )?static function ' . $name . '\(.*?^\t\}/ms', str_replace("\r\n", "\n", file_get_contents("$root/$file")), $m);
	return $m[0];
};
eval('use Joomla\String\StringHelper; class flexicontent_html { ' . $method('site/classes/helpers/html.php', 'striptagsandcut') . ' }');
eval('class Items { static $tooltip_class = "hasTooltip"; ' . $method('admin/helpers/html/fcitems.php', 'col_field_value') . $method('admin/helpers/html/fcitems.php', 'plain_text') . ' }');

// Settings
$xml = simplexml_load_file("$root/plugins/flexicontent_fields/core/core.xml");
$values = array_map('strval', $xml->xpath('//fieldset[@name="group-maintext-viewing"]/field[@name="backend_view_appearance"]/option/@value'));
$check($values === array('0', '1', '2'), 'appearance options');
$check(count($xml->xpath('//fieldset[@name="group-maintext-viewing"]/field[@name="backend_view_trim_chars"]')) === 1, 'trim length');

// The real code of the core field that prepares the text of the items list
preg_match('/if \(static::\$isItemsManager\)\s*(\{.*?\$cut_options\);\s*\})/s', file_get_contents("$root/plugins/flexicontent_fields/core/core.php"), $m);
$list = function ($html, $params) use ($m) {
	$field = new stdClass; $prop = 'display'; $field->display = $html;
	$cut_options = array('cut_at_word' => true, 'more_toggler' => 2, 'more_icon' => '', 'more_txt' => '...', 'modal_title' => '...', 'keep_jplugins_code' => false);
	$field->parameters = new class($params) { public $p; function __construct($p) { $this->p = $p; } function get($n, $d = null) { return $this->p[$n] ?? $d; } };
	eval($m[1]);
	$appearance = (int) $field->parameters->get('backend_view_appearance', 0) ?: Joomla\CMS\Component\ComponentHelper::$appearance;
	return $appearance ? Items::col_field_value($field->display, $appearance, (int) $field->parameters->get('backend_view_trim_chars', 100)) : $field->display;
};
$html = '<p>Опис&nbsp;програми &amp; <b>гри</b></p><p>' . str_repeat('слово ', 300) . '</p>';
$default = $list($html, array());
$check(mb_strlen(html_entity_decode(trim(explode('<div', $default)[0]))) <= 200 && strpos($default, '<button') !== false, 'default: about 200 characters and a button for the full text');
foreach (array(20, 100, 200, 450) as $n)
{
	$text = html_entity_decode($list($html, array('backend_view_appearance' => 2, 'backend_view_trim_chars' => $n)), ENT_QUOTES, 'UTF-8');
	$check($text === mb_substr('Опис програми & гри ' . str_repeat('слово ', 300), 0, $n), "trim length $n");
}
$tip = $list($html, array('backend_view_appearance' => 1));
$check(strpos($tip, 'icon-checkmark') !== false && mb_strlen($tip) > 500, 'check mark with a tooltip');
$check($list('', array('backend_view_appearance' => 1)) === '' && $list('<p></p>', array('backend_view_appearance' => 1)) === '', 'no check mark for an empty description');

// Appearance set in the component configuration
Joomla\CMS\Component\ComponentHelper::$appearance = 2;
$check(mb_strlen(html_entity_decode($list($html, array('backend_view_trim_chars' => 300)), ENT_QUOTES, 'UTF-8')) === 300, 'global appearance');

// Values of the other fields come as HTML
$check(Items::col_field_value('<p>A&nbsp;&amp; B</p><p>C &lt;i&gt;</p>', 2) === 'A &amp; B C &lt;i&gt;', 'clean text, escaped once');
echo "OK, $count checks\n";
}
