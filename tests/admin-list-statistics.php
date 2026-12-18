<?php
namespace Joomla\CMS\MVC\Model {
	class BaseDatabaseModel {
		public $_db;
	}
}
namespace Joomla\CMS\Language {
	class Text {
		public static function _($key) { return $key; }
	}
}
namespace {
	define('_JEXEC', 1);
	define('FLEXI_CAT_EXTENSION', 'com_content');
	define('FLEXI_LFT_CATEGORY', 1);
	define('FLEXI_RGT_CATEGORY', 99);
	require __DIR__ . '/../admin/models/stats.php';

	$model = new class extends FlexicontentModelStats {
		public function __construct() { $this->_rating_resolution = 5; }
	};
	$model->_db = new class {
		public $rows = [];
		public function quote($v) { return (string) $v; }
		public function setQuery($sql) {
			if (!str_contains($sql, 'COUNT(*) AS amount') || !str_contains($sql, 'GROUP BY ')) {
				throw new RuntimeException('Expected grouped database results');
			}
		}
		public function loadObjectList() { return array_map(fn($row) => (object) $row, $this->rows); }
	};
	$empty = ['values' => '', 'labels' => ''];
	if ($model->getStatestats() !== $empty || $model->getVotesstats() !== $empty) {
		throw new RuntimeException('Empty statistics');
	}
	$model->_db->rows = [
		['state' => 0, 'amount' => '2'], ['state' => 1, 'amount' => '7'], ['state' => 2, 'amount' => '1'],
	];
	$states = $model->getStatestats();
	if ($states['published'] !== 7 || $states['values'] !== '70,20') {
		throw new RuntimeException('Unknown states must still count toward the denominator');
	}
	$model->_db->rows = [
		['bucket' => 'novotes', 'amount' => '3'], ['bucket' => 'ignored', 'amount' => '1'],
		['bucket' => '100', 'amount' => '4'], ['bucket' => '020', 'amount' => '2'],
	];
	$votes = $model->getVotesstats();
	if ($votes['values'] !== '2,4,3' || !str_contains($votes['labels'], '40 % (4)') || $votes['novotes'] !== 3) {
		throw new RuntimeException('Vote label order, totals or percentages changed');
	}
	echo "Grouped administrator statistics passed\n";
}
