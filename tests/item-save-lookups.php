<?php
// One typed-value statement per save, and version lookups that read each article once.
namespace Joomla\Database {
	interface DatabaseInterface {}
}
namespace Joomla\CMS {
	class Factory {
		public static $db;
		public static function getContainer() { return new class { public function get($id) { return Factory::$db; } }; }
	}
}
namespace {
	define('_JEXEC', 1);
	define('DS', DIRECTORY_SEPARATOR);
	define('FLEXI_J16GE', true);
	define('FLEXI_CAT_EXTENSION', 'com_content');

	\Joomla\CMS\Factory::$db = $db = new class implements \Joomla\Database\DatabaseInterface {
		public $log = [];
		public $rows = [];
		public function setQuery($sql) { $this->log[] = (string) $sql; return $this; }
		public function execute() { return true; }
		public function loadAssocList($key = null)
		{
			$sql = end($this->log);
			$table = str_contains($sql, '#__flexicontent_versions') ? 'last' : 'current';
			$rows = $this->rows[$table];
			if (preg_match('/(?:item_id|i\.id)=(\d+)/', $sql, $m))
			{
				$rows = array_intersect_key($rows, [(int) $m[1] => 1]);
			}
			return $rows;
		}
	};
	$expect = function ($condition, $message) { if (!$condition) throw new RuntimeException($message); };

	require __DIR__ . '/../site/classes/helpers/db.php';
	require __DIR__ . '/../site/classes/helpers/flexiutilities.php';

	// Typed values: nothing for an empty save, one statement for one value or many
	flexicontent_db::setValues_commonDataTypes(array());
	$expect($db->log === [], 'An empty save must not run a statement');
	$one = (object) ['item_id' => 7, 'field_id' => 3, 'valueorder' => 1, 'suborder' => 2];
	flexicontent_db::setValues_commonDataTypes($one);
	$expect(count($db->log) === 1 && str_ends_with($db->log[0], 'WHERE (item_id,field_id,valueorder,suborder) IN ((7,3,1,2))'), 'One value: ' . end($db->log));
	$two = (object) ['item_id' => '7', 'field_id' => '4 OR 1=1', 'valueorder' => 2, 'suborder' => 1];
	flexicontent_db::setValues_commonDataTypes(array($one, $two));
	$expect(count($db->log) === 2 && str_ends_with($db->log[1], 'IN ((7,3,1,2),(7,4,2,1))'), 'Several values, as integers: ' . end($db->log));
	flexicontent_db::setValues_commonDataTypes(null, true);
	$expect(count($db->log) === 3 && !str_contains($db->log[2], 'WHERE'), 'The full rebuild keeps no WHERE clause');

	// Versions: a new article reads nothing, an article is read once, a forced read sees new and removed rows
	$db->log = [];
	$db->rows = ['last' => [5 => ['id' => 5, 'version' => 3], 6 => ['id' => 6, 'version' => 1]], 'current' => [5 => ['id' => 5, 'version' => 4], 6 => ['id' => 6, 'version' => 1]]];
	foreach (['getLastVersions' => 3, 'getCurrentVersions' => 4] as $method => $five)
	{
		$db->log = [];
		$expect(FLEXIUtilities::$method(0, true) === 0 && $db->log === [], "$method: a new article must not read the table");
		$expect((int) FLEXIUtilities::$method(5, true) === $five && count($db->log) === 1, "$method: first read of article 5");
		$expect((int) FLEXIUtilities::$method(6, true) === 1 && count($db->log) === 2, "$method: article 6 is read on its own");
		$expect((int) FLEXIUtilities::$method(5, true) === $five && count($db->log) === 2, "$method: article 5 is not read again");
		$expect(FLEXIUtilities::$method(9, true) === null && FLEXIUtilities::$method(9, true) === null && count($db->log) === 3, "$method: an article without a row is read once");
		$table = $method === 'getLastVersions' ? 'last' : 'current';
		$db->rows[$table][5]['version'] = 8;
		unset($db->rows[$table][6]);
		$expect((int) FLEXIUtilities::$method(5, true) === $five, "$method: no silent refresh");
		$expect((int) FLEXIUtilities::$method(5, true, true) === 8, "$method: a forced read returns the new version");
		$expect(FLEXIUtilities::$method(6, true, true) === null, "$method: a forced read forgets a removed row");
		$all = FLEXIUtilities::$method();
		$expect(array_keys($all) === [5] && (int) $all[5]['version'] === 8, "$method: the full list");
	}
	echo "Typed value batches and version lookups passed\n";
}
