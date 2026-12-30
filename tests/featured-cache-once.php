<?php
/** Check the actual featured() call path for single items, batches and explicit cache suppression. */
namespace Joomla\Utilities {
	final class ArrayHelper {
		public static function toInteger($ids) { return array_map('intval', $ids); }
	}
}
namespace {
	use Joomla\Utilities\ArrayHelper;
	$src = str_replace("\r", '', file_get_contents(__DIR__ . '/../admin/models/parentclassitem.php'));
	if (!preg_match('/^\tpublic function featured\(.*?^\t\}$/ms', $src, $match)) {
		throw new RuntimeException('Missing item model method');
	}

	class FeaturedRecorder {
		protected $records_dbtbl = 'content';
		protected $_db;
		public $calls = [];
		public $writes = [];
		public function __construct() { $this->_db = $this; }
		public function setQuery($query) { $this->writes[] = $query; return $this; }
		public function execute() {}
		public function loadColumn() { return []; }
		public function quoteName($name) { return $name; }
		public function getTable($type, $prefix) { return $this; }
		public function reorder() {}
		protected function cleanCache($group = null, $client = 0) { $this->calls[] = [$group, $client]; }
	}
	eval('use Joomla\Utilities\ArrayHelper; class FeaturedProbe extends FeaturedRecorder {' . $match[0] . '}');
	foreach ([[[42], 0, true], [[42], 1, true], [[42, 43], 1, true], [[42], 1, false], [[], 1, true]] as [$ids, $value, $clean]) {
		$model = new FeaturedProbe;
		$expected = $ids && $clean ? [[null, 0]] : [];
		if (!$model->featured($ids, $value, $clean) || $model->calls !== $expected) {
			throw new RuntimeException('Unexpected cache invalidation calls ' . json_encode($model->calls));
		}
		if (count($model->writes) !== ($ids ? ($value ? 4 : 3) : 0)) {
			throw new RuntimeException('Unexpected featured update queries');
		}
	}
	echo "Featured cache checks passed\n";
}
