<?php
/** Empty labels and wrappers can bypass translation without sharing per-item output. */
namespace Joomla\CMS {
	class Factory {
		static function getApplication() { return new self; }
		static function getContainer() { return new self; }
		function getInput() { return $this; }
		function getCmd($key, $default) { return $default; }
		function get($key) { return null; }
	}
}
namespace Joomla\CMS\Language {
	class Text {
		static $calls = [];
		static $strings = [];
		static function _($key) {
			self::$calls[] = $key;
			return self::$strings[$key] ?? $key;
		}
	}
}
namespace Joomla\Registry {
	class Registry {
		public $data;
		function __construct($data) { $this->data = json_decode($data, true); }
		function get($key, $default = null) { return $this->data[$key] ?? $default; }
	}
}
namespace {
	use Joomla\CMS\Language\Text;
	if (PHP_SAPI !== 'cli') exit;
	function checkText($ok, $what) {
		if (!$ok) throw new RuntimeException($what);
	}
	function fieldMethod($file, $start, $end) {
		$s = file_get_contents(dirname(__DIR__) . '/' . $file);
		$a = strpos($s, $start);
		$b = strpos($s, $end, $a);
		checkText($a !== false && $b !== false, 'method extraction');
		return substr($s, $a, $b - $a);
	}
	class FieldStubs {
		public static $expanded = [];
		static function replaceFieldValue($field, $item, $text, $key) {
			self::$expanded[] = $key;
			return str_replace('{{item->id}}', $item->id, $text);
		}
	}
	class FieldBase {
		public $field, $item;
		function getSeparatorF($before, $after, $default) { return $default; }
		function read() { return $this->getCommonParams(); }
	}
	eval('class FieldRenderer extends FieldBase {' .
		fieldMethod('admin/helpers/fcfield/parentfield.php', 'protected function & getCommonParams(', '// Unserialize array') . '}');
	eval('class FlexicontentFields extends FieldStubs {' .
		fieldMethod('site/classes/flexicontent.fields.php', 'static function loadFieldConfig(', 'static function _getTypeToCoreFieldParams') . '
		static function _getTypeToCoreFieldParams($id, &$info, &$params) {
			$info = ["typename"=>"Type".$id, "typealias"=>"t".$id];
			$params = new \Joomla\Registry\Registry(json_encode(["title_label"=>"TYPE_".$id]));
		}
		static function _getLangSpecificValue($id, $value, $key, $target) { $target->$key = $value; }
		static function _fieldNameExists($name) { return false; }
	}');
	$p = new FieldRenderer;
	$p->item = (object) ['id'=>21, 'type_id'=>1];
	$f = (object) ['id'=>22, 'name'=>'sample', 'iscore'=>0, 'field_type'=>'text',
		'description'=>null, 'label'=>'', 'attribs'=>'{}'];
	FlexicontentFields::loadFieldConfig($f, $p->item);
	$p->field = $f;
	$data = $p->read();
	checkText($f->description === '' && $f->label === '' && $data['closetag'] === '', 'empty output');
	checkText(!Text::$calls && !FlexicontentFields::$expanded, 'no work for empty wrappers or labels');
	$f->parameters->data['pretext'] = 'local';
	$f->label = '0';
	$f->description = 'CAPTION';
	Text::$strings['CAPTION'] = 'First';
	FlexicontentFields::loadFieldConfig($f, $p->item);
	checkText($f->label === '0' && $f->description === 'First' && !$f->parameters->data, 'independent registry');
	Text::$strings['CAPTION'] = 'Second';
	$f->description = 'CAPTION';
	FlexicontentFields::loadFieldConfig($f, $p->item);
	checkText($f->description === 'Second', 'late translation');
	Text::$strings['WRAP'] = 'Item {{item->id}}';
	foreach ([1,2,1] as $i=>$type) {
		$p->item = (object) ['id'=>30+$i, 'type_id'=>$type];
		$f = (object) ['id'=>5,'iscore'=>1,'name'=>'title','field_type'=>'title','attribs'=>'{}'];
		Text::$strings['TYPE_'.$type] = 'Heading '.$type;
		FlexicontentFields::loadFieldConfig($f, $p->item);
		checkText($f->label === 'Heading '.$type, 'core label isolation');
		$f->parameters->data = ['pretext'=>'WRAP','posttext'=>'0','opentag'=>'<b>','closetag'=>'</b>',
			'remove_space'=>$type===2,'show_no_value'=>1,'no_value_msg'=>'CAPTION'];
		$p->field = $f;
		$data = $p->read();
		checkText($data['pretext'] === 'Item '.(30+$i).($type===2?'':' '), 'per-item token and spaces');
		checkText($data['posttext'] === '0' && $data['no_value_msg'] === 'Second' && $data['closetag']==='</b>', 'literal and no-value text');
	}
	echo "Empty wrappers, mixed types, late translations and item overrides passed\n";
}
