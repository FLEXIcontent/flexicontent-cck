<?php
/**
 * The permissions field of the front-end item form. Joomla's field sends every changed rule at once to com_config,
 * task 'application.store', which only the administrator has: on the site the request ended in a 404 and the field
 * showed an error for each change. The front-end form now uses the field 'fcrulesform': same markup, but no rule is
 * sent when a select changes, and a note says that the rules are stored when the item is saved.
 * Runs the real field class on the markup of Joomla's layout (layouts/joomla/form/field/rules.php).
 */
namespace Joomla\CMS\Form\Field {
	/** Joomla's permissions field: only its markup, with the line breaks of Joomla's layout */
	class RulesField
	{
		public $form;
		public $element;
		public static function select($action, $group, $selected)
		{
			$option = static function ($value, $text) use ($selected) { return '<option value="' . $value . '" ' . ($selected === $value ? ' selected="selected"' : '') . '>' . "\n" . $text . '</option>'; };
			return '<div class="d-flex align-items-center">' . "\n"
				. '    <select data-onchange-task="permissions.apply"' . "\n"
				. '            class="form-select novalidate"' . "\n"
				. '            name="jform[rules][' . $action . '][' . $group . ']"' . "\n"
				. '            id="jform_rules_' . $action . '_' . $group . '" >' . "\n"
				. $option('', 'Inherited') . $option('1', 'Allowed') . $option('0', 'Denied') . "\n"
				. '    </select>&#160;' . "\n"
				. '    <span id="icon_jform_rules_' . $action . '_' . $group . '"></span>' . "\n"
				. '</div>';
		}
		protected function getInput()
		{
			$html = '<details><summary class="rule-notes">Expand for notes</summary><div class="rule-notes">If you change the setting, it will apply to this item.</div></details>' . "\n"
				. '<joomla-field-permissions class="row mb-2" data-uri="/index.php/component/config/?task=application.store&amp;format=json&amp;0123456789abcdef0123456789abcdef=1&amp;Itemid=101" >' . "\n"
				. '<joomla-tab orientation="vertical" id="permissions-sliders" recall breakpoint="728">';
			foreach (array(1, 2) as $group)
			{
				$html .= '<joomla-tab-element class="tab-pane" name="Group ' . $group . '" id="permission-' . $group . '"><table class="table respTable"><tbody>';
				foreach (array('core.delete' => '', 'core.edit' => '1', 'core.edit.state' => '0') as $action => $selected)
				{
					$html .= '<tr><td>' . self::select($action, $group, $selected) . '</td></tr>';
				}
				$html .= '</tbody></table></joomla-tab-element>';
			}
			return $html . '</joomla-tab></joomla-field-permissions>';
		}
		public function input() { return $this->getInput(); }
	}
}
namespace Joomla\CMS\Language {
	final class Text
	{
		public static $strings = array();
		public static function _($key) { return self::$strings[$key] ?? $key; }
	}
}
namespace {
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	define('_JEXEC', 1);
	$root = dirname(__DIR__);

	// The front-end item form uses the field and can find its class; the other attributes of the rules field are as before
	$xml   = simplexml_load_file($root . '/site/models/forms/item.xml');
	$rules = $xml->xpath('//field[@name="rules"]');
	if (count($rules) !== 1) throw new RuntimeException('site item.xml: expected one rules field');
	if ((string) $rules[0]['type'] !== 'fcrulesform') throw new RuntimeException('site item.xml: the rules field is of type "' . $rules[0]['type'] . '", which sends every changed rule to a task that the site does not have');
	if ((string) $rules[0]['addfieldpath'] !== '/administrator/components/com_flexicontent/elements') throw new RuntimeException('site item.xml: the rules field does not say where its class is');
	if ((string) $rules[0]['filter'] !== 'rules' || (string) $rules[0]['validate'] !== 'rules' || (string) $rules[0]['component'] !== 'com_flexicontent' || (string) $rules[0]['section'] !== 'article')
	{
		throw new RuntimeException('site item.xml: other attributes of the rules field changed');
	}

	// The back-end form keeps its own field, which stores a rule at once on the asset of the item
	$admin = simplexml_load_file($root . '/admin/models/forms/item.xml')->xpath('//field[@name="rules"]');
	if (count($admin) !== 1 || (string) $admin[0]['type'] !== 'fcrules') throw new RuntimeException('admin item.xml: the rules field changed');

	// The note has a text in the language file of the site
	$ini = file_get_contents($root . '/site/language/en-GB/en-GB.com_flexicontent.ini');
	if (!preg_match('/^FLEXI_RULES_SAVED_WITH_FORM="([^"\r\n]+)"\r?$/m', $ini, $text)) throw new RuntimeException('The note FLEXI_RULES_SAVED_WITH_FORM has no text in the site language file');
	\Joomla\CMS\Language\Text::$strings['FLEXI_RULES_SAVED_WITH_FORM'] = $text[1];

	require $root . '/admin/elements/fcrulesform.php';

	$joomla = (new \Joomla\CMS\Form\Field\RulesField)->input();
	$field  = new JFormFieldFcrulesform;
	$html   = $field->input();

	// Joomla's script listens to every element with the attribute data-onchange-task and sends the rule for 'permissions.apply'
	if (substr_count($joomla, 'data-onchange-task="permissions.apply"') !== 6) throw new RuntimeException('The markup of the test lost its selects');
	if (stripos($html, 'data-onchange-task') !== false) throw new RuntimeException('A select still makes the script send its rule at once');

	// The note comes first and says when the rules are stored
	$note = '<div class="alert alert-info fc-rules-save-note">' . htmlspecialchars($text[1], ENT_COMPAT, 'UTF-8') . '</div>' . "\n";
	if (strpos($html, $note) !== 0) throw new RuntimeException('The note is missing: ' . substr($html, 0, 200));

	// Nothing else changed: the element of the script and its URL (the script needs both to start), the tabs, and every
	// select with its name, id, class and chosen option, so the rules are posted with the form as before
	$expected = str_replace("\n" . '    <select data-onchange-task="permissions.apply"' . "\n", "\n" . '    <select' . "\n", $joomla);
	if (substr($html, strlen($note)) !== $expected) throw new RuntimeException('Other markup of the field changed');
	if (preg_match_all('/<select\s+class="form-select novalidate"\s+name="jform\[rules\]\[(core\.[a-z.]+)\]\[([12])\]"\s+id="jform_rules_\1_\2" >/', $html, $selects) !== 6) throw new RuntimeException('A select lost its name or id');
	if (substr_count($html, ' selected="selected"') !== 6 || substr_count($html, '<span id="icon_jform_rules_') !== 6) throw new RuntimeException('The chosen options or the icons changed');
	if (substr_count($html, '<joomla-field-permissions class="row mb-2" data-uri="/index.php/component/config/?task=application.store&amp;format=json&amp;0123456789abcdef0123456789abcdef=1&amp;Itemid=101" >') !== 1) throw new RuntimeException('The element of the field changed');

	// Other markup: a layout override may write the attribute on one line, with single quotes or on another element;
	// an attribute for another task stays
	$cases = array(
		'<select data-onchange-task="permissions.apply" class="a" name="n" id="i">'         => '<select class="a" name="n" id="i">',
		'<select class="a" data-onchange-task=\'permissions.apply\' name="n">'              => '<select class="a" name="n">',
		"<select class=\"a\"\n\tdata-onchange-task=\"permissions.apply\"\n\tname=\"n\">"    => "<select class=\"a\"\n\tname=\"n\">",
		'<input type="checkbox" data-onchange-task="permissions.apply">'                    => '<input type="checkbox">',
		'<select data-onchange-task="other.apply" name="n"><option>permissions.apply</option></select>' => '<select data-onchange-task="other.apply" name="n"><option>permissions.apply</option></select>',
		'<p>data-onchange-task="permissions.apply"</p>'                                     => '<p>data-onchange-task="permissions.apply"</p>',
		''                                                                                   => '',
	);
	foreach ($cases as $in => $out)
	{
		$got = JFormFieldFcrulesform::saveWithForm($in, 'x');
		if ($got !== '<div class="alert alert-info fc-rules-save-note">x</div>' . "\n" . $out) throw new RuntimeException('Unexpected markup for ' . $in . ': ' . $got);
	}

	// The text of the note cannot bring markup
	if (JFormFieldFcrulesform::saveWithForm('', 'a <b onclick="x">&') !== '<div class="alert alert-info fc-rules-save-note">a &lt;b onclick=&quot;x&quot;&gt;&amp;</div>' . "\n") throw new RuntimeException('The note is not escaped');

	echo "PASS: the permissions field of the front-end item form sends no rule at once and says that the rules are stored with the item\n";
}
