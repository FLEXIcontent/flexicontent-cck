<?php
/** A timestamp field must retain its own saved values without depending on another field. */
namespace Joomla\CMS {
	class Factory {
		public static function getDate($time) {
			return new class extends \DateTime {
				public function toSql() { return '2030-01-02 03:04:05'; }
			};
		}
		public static function getApplication() {
			return new class {
				public function getConfig() { return null; }
				public function getIdentity() { return null; }
			};
		}
	}
}
namespace {
	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', __DIR__);
	class FCField {}
	class FlexicontentFields {
		public static $rows;
		public static function getFieldValsById($fields, $items) {
			if ($fields !== [7] || $items !== [9]) throw new \RuntimeException('Incorrect stored timestamp lookup');
			return [9 => [7 => self::$rows]];
		}
	}
	require __DIR__ . '/../plugins/flexicontent_fields/date/date.php';
	plgFlexicontent_fieldsDate::$field_types = ['date'];
	$plugin = (new \ReflectionClass(plgFlexicontent_fieldsDate::class))->newInstanceWithoutConstructor();
	$params = new class {
		public function get($key, $default = null) { return $key === 'date_source' ? 3 : $default; }
	};
	$field = (object) ['id' => 7, 'field_type' => 'date', 'parameters' => $params];
	$first = '2011-01-10 09:00:00';
	$second = '2014-02-12 10:11:12';
	$now = '2030-01-02 03:04:05';
	FlexicontentFields::$rows = [$first, $second];
	$check = function ($itemId, $posted, $expected) use ($plugin, $field) {
		$item = (object) ['id' => $itemId];
		$file = null;
		$plugin->onBeforeSaveField($field, $posted, $file, $item);
		if ($posted !== $expected) throw new \RuntimeException('Unexpected timestamp values ' . json_encode($posted));
	};
	$check(9, ['1', '0', ''], [$second, $first, $now]);
	$check(9, ['1'], [$second]);
	$check(9, [$first, $second], [$first, $second]);
	$check(9, ['99', '1999-01-01 00:00:00'], [$now, $now]);
	$check(0, [''], [$now]);
	$field->value = [$second];  // The model has loaded a specific revision.
	$check(9, ['0'], [$second]);
	echo "6 timestamp save checks passed\n";
}
