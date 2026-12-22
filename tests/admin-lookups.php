<?php
/** Exercise repeated lookups within a request. Rendered choices and permission decisions stay separate. */
namespace Joomla\CMS {
	class Factory {
		public static $db;
		public static function getContainer() { return new self; }
		public function get($name) { return self::$db; }
	}
}
namespace Joomla\CMS\Access {
	class Access {
		public static $reads = 0;
		public static function getActionsFromFile($file, $section) {
			++self::$reads;
			return [(object) ['name' => strpos($section, 'article') !== false ? 'core.edit' : 'flexicontent.editfield']];
		}
	}
}
namespace Joomla\CMS\Form {
	class FormHelper { public static function loadFieldClass($name) {} }
	class FormField { public $name = 'groups', $id = 'groups', $value, $element; }
	class Form {
		public static $reads = 0;
		public function load($xml, ...$args) { ++self::$reads; }
		public function getField($name, $group) { return true; }
	}
}
namespace Joomla\CMS\Language {
	class Text { public static function _($key) { return $key; } }
}
namespace Joomla\CMS\HTML {
	class HTMLHelper {
		public static function _($task, $arg, ...$args) {
			return $task === 'select.option' ? (object) ['text' => $args[0]] : array_column($arg, 'text');
		}
	}
}
namespace Joomla\Filesystem {
	class Path { public static function clean($path) { return $path; } }
}
namespace {
	define('_JEXEC', 1);
	define('FLEXI_J16GE', 1);
	define('DS', DIRECTORY_SEPARATOR);
	define('JPATH_SITE', dirname(__DIR__) . '/site');
	define('JPATH_ADMINISTRATOR', dirname(__DIR__) . '/admin');
	define('JPATH_PLUGINS', dirname(__DIR__) . '/plugins');
	define('COM_FLEXICONTENT_MEDIAPATH', 'media');
	class JFormFieldGroupedList { public $element; }
	$db = \Joomla\CMS\Factory::$db = new class {
		public $sql, $images = 0, $groups = 0, $users = 0;
		public function quote($text) { return "'" . $text . "'"; }
		public function setQuery($sql) { $this->sql = $sql; return $this; }
		public function loadObjectList() {
			if (strpos($this->sql, '#__usergroups') !== false) {
				++$this->groups;
				return [(object) ['text'=>'Member', 'level'=>1]];
			}
			++$this->images;
			return [(object) ['value'=>strpos($this->sql, 'SELECT id ') === 0 ? 7 : 'cover', 'text'=>'Cover']];
		}
		public function loadUserById($id) {
			++$this->users;
			return new class($id) {
				public function __construct(private $id) {}
				public function authorise($action, $asset) {
					return $this->id === 42 && in_array($asset, ['com_flexicontent.field.7', 'com_content.article.7'], true);
				}
			};
		}
	};

	function check($ok, $label) { if (!$ok) throw new RuntimeException($label); }
	function methodCode($file, $start, $end) {
		$source = file_get_contents($file);
		$offset = strpos($source, $start);
		return substr($source, $offset, strpos($source, $end, $offset) - $offset);
	}
	eval('class Rights { ' . methodCode(JPATH_SITE . '/helpers/permission.php', 'static function checkAllItemAccess(', '/*') . '}');
	check(Rights::checkAllItemAccess(42, 'field', 7) === ['editfield'], 'allowed field');
	check(Rights::checkAllItemAccess(42, 'field', 8) === [], 'another field');
	check(Rights::checkAllItemAccess(43, 'field', 7) === [], 'another user');
	check(Rights::checkAllItemAccess(42, 'item', 7) === ['edit'], 'another section');
	check($db->users === 2 && \Joomla\CMS\Access\Access::$reads === 2, 'one load per user and section');
	Rights::checkAllItemAccess(42, 'field', 7, true);
	check($db->users === 3 && \Joomla\CMS\Access\Access::$reads === 3, 'forced refresh');

	require JPATH_ADMINISTRATOR . '/elements/fcimage.php';
	foreach (['name'=>'cover', 'id'=>7] as $column=>$expected) {
		foreach (['A','B'] as $prompt) {
			$f = new JFormFieldFcimage;
			$f->element = new SimpleXMLElement('<field valcolumn="'.$column.'" prompt_text="'.$prompt.'"/>');
			$options = $f->getGroups();
			check($options[0][0]['text'] === $prompt && $options['FLEXI_FIELD'][0]['value'] === $expected, 'image choices');
		}
	}
	check($db->images === 2, 'one read per value column');
	require JPATH_ADMINISTRATOR . '/elements/flexiusergroup.php';
	class GroupField extends JFormFieldFLEXIUsergroup { public function render() { return $this->getInput(); } }
	foreach ([1,0,1] as $all) {
		$f = new GroupField;
		$f->element = new SimpleXMLElement('<field allowall="'.$all.'"/>');
		check($f->render() === ($all ? ['JOPTION_ACCESS_SHOW_ALL_GROUPS','- Member'] : ['- Member']), 'independent group options');
	}
	check($db->groups === 1, 'one user group query');

	class Fields {
		public function getField($id) {
			return (object) ['field_type'=>'image', 'parameters'=>new class($id) {
				public function __construct(private $id) {}
				public function get($key, $default = '') { return $key === 'image_source' ? $this->id % 2 : $default; }
			}];
		}
	}
	eval('class Paths extends Fields { ' . methodCode(JPATH_ADMINISTRATOR . '/models/filemanager.php', 'function getFieldFolderPath(', '/**') . '}');
	$model = new Paths;
	foreach ([1,2,3] as $id) {
		$options = [];
		$model->getFieldFolderPath(10, $id, $options);
		check($options['image_source'] === $id % 2, 'per-field configuration');
	}
	check(\Joomla\CMS\Form\Form::$reads === 1, 'one form definition per type');
	echo "Repeated administrator lookups passed\n";
}
