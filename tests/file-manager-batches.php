<?php
namespace Joomla\Filesystem {
	class Path {
		public static function clean($s) { return preg_replace('#[/\\\\]+#', '/', $s); }
	}
}
namespace {
	define('_JEXEC', 1);
	define('DS', DIRECTORY_SEPARATOR);
	define('COM_FLEXICONTENT_MEDIAPATH', __DIR__ . '/public');
	define('COM_FLEXICONTENT_FILEPATH', __DIR__ . '/private');
	require __DIR__ . '/../site/classes/helpers/upload.php';

	$source = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../admin/models/filemanager.php'));
	$start = strpos($source, 'function countFieldRelationsSingleProp(');
	$end = strpos($source, "\n\t}", $start);
	eval('class FileCountFixture { public $_db, $_total, $fileValueIndex; ' . substr($source, $start, $end - $start) . ' } }');

	$db = new class {
		public $calls = [];
		public $other = [];
		public function quote($value, $escape = true) { return "'" . $value . "'"; }
		public function escape($value, $extra = false) { return $value; }
		public function setQuery($sql) { $this->calls[] = $sql; return $this; }
		public function loadObjectList($key = '') {
			if (str_starts_with(end($this->calls), 'SHOW INDEX')) return [(object) []];
			if (!$key) return $this->other;
			if (!preg_match('/rel\.value IN \(([^)]+)\)/', end($this->calls), $match)) throw new RuntimeException('Missing text filter');
			$result = [];
			foreach (explode(',', $match[1]) as $quoted) {
				if (!preg_match("/^'[0-9]+'$/D", $quoted)) throw new RuntimeException('Unquoted identifier');
				$id = (int) trim($quoted, "'");
				if (in_array($id, [1, 500, 501])) {
					$result[$id] = (object) ['count'=>3, 'item_list'=>'30,31'];
				}
			}
			return $result;
		}
	};
	$model = new FileCountFixture();
	$model->_db = $db;
	$rows = [];
	$model->countFieldRelationsSingleProp($rows, 'file');
	if ($db->calls || flexicontent_upload::getReferencedLocalFiles($db, [])) throw new RuntimeException('Empty input');
	foreach (range(1,501) as $id) $rows[$id] = (object) ['id'=>$id];
	$rows[] = (object) ['id'=>501];
	$model->countFieldRelationsSingleProp($rows, 'file');
	if (count($db->calls)!==3 || $rows[2]->assigned_file!==0 || $rows[1]->assigned_file!==3
		|| $rows[500]->total_usage!==2 || $rows[501]->item_list['file']!=='30,31' || $rows[502]->assigned_file!==3) {
		throw new RuntimeException('Chunk boundary, duplicate id or item count');
	}

	$model->_total = 501;
	$db->calls = [];
	$model->_db = new class {
		public $calls = [];
		public function quote($s) { return "'" . $s . "'"; }
		public function setQuery($sql) { $this->calls[] = $sql; return $this; }
		public function loadObjectList($key) { return []; }
	};
	$model->countFieldRelationsSingleProp($rows, 'mediafile');
	if (count($model->_db->calls)!==1 || str_contains($model->_db->calls[0], ' LIKE ')) {
		throw new RuntimeException('Full list should use one join without additional prefix checks');
	}

	// A missing or disabled text index must use the numeric join on both Joomla drivers.
	foreach (array(array(), array((object) array('Visible' => 'NO')), array((object) array('Ignored' => 'YES'))) as $keys)
	{
		$model = new FileCountFixture;
		$model->_total = 1000;
		$model->_db = new class ($keys) {
			public $calls = [];
			public function __construct(private $keys) {}
			public function quote($s) { return "'" . $s . "'"; }
			public function setQuery($sql) { $this->calls[] = $sql; return $this; }
			public function loadObjectList($key = null) {
				$sql = end($this->calls);
				if (str_starts_with($sql, 'SHOW INDEX')) return $this->keys;
				if (str_contains($sql, ' FORCE INDEX ') || str_contains($sql, 'rel.value IN')) throw new RuntimeException('Expected ordinary join');
				return [];
			}
		};
		$model->countFieldRelationsSingleProp($rows, 'mediafile');
		$model->countFieldRelationsSingleProp($rows, 'file');
		if (count($model->_db->calls) !== 3) throw new RuntimeException('Check the index once and use one join per field type');
	}

	$file = static fn($name, $secure=0) => (object) ['filename'=>$name, 'secure'=>$secure];
	$db->calls = [];
	$db->other = [$file('dir/shared.jpg'), $file('another/no.jpg'), $file('other.jpg', 1)];
	$list = [1=>$file('dir\\shared.jpg'), 4=>$file('other.jpg'), 6=>$file('no.jpg'), 8=>$file('dir/shared.jpg')];
	$protected = flexicontent_upload::getReferencedLocalFiles($db,$list);
	if (count($db->calls)!==1 || array_keys($protected)!==[1,8]) throw new RuntimeException('Shared paths or storage roots');
	if (!flexicontent_upload::hasLocalFileReference($db,$list[1],[10,11]) || !str_contains(end($db->calls),'NOT IN (10,11)')) {
		throw new RuntimeException('Replacement excludes its own rows');
	}
	echo "Empty lists, quoted file IDs, chunk boundaries, shared uploads and replacement checks passed\n";
}
