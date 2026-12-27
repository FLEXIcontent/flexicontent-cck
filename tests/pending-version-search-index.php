<?php
/**
 * A version that waits for approval must not remove the live item from the search indexes.
 *
 *   php tests/pending-version-search-index.php
 */
namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($no, $text, $file, $line) { if (error_reporting() & $no) throw new \ErrorException($text, 0, $no, $file, $line); });
	define('_JEXEC', 1);
	defined('DS') || define('DS', DIRECTORY_SEPARATOR);

	/** The source of a method of the component, with its comments */
	function method_source($file, $name)
	{
		$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/' . $file));
		if (!preg_match('/^([ \t]+)(?:[a-z]+ )*function ' . $name . '\(.*?^\1\}$/ms', $code, $m)) throw new \RuntimeException("Missing $name() in $file");
		return $m[0];
	}
	/** A part of the source, from one text up to another one */
	function source_part($file, $from, $to)
	{
		$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/' . $file));
		$a = strpos($code, $from);
		$b = $a === false ? false : strpos($code, $to, $a + strlen($from));
		if ($b === false) throw new \RuntimeException("Missing in $file: $from");
		return substr($code, $a, $b - $a);
	}
	$failed = 0; $count = 0;
	$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
		$count++;
		if ($expected === $actual) return;
		$failed++;
		echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
	};

	/** The queries run against real tables (SQLite) */
	final class TestDb
	{
		public $pdo; public $log = array(); private $sql;
		public function __construct(array $tables)
		{
			$this->pdo = class_exists('Pdo\Sqlite')
				? new \Pdo\Sqlite('sqlite::memory:')
				: new \PDO('sqlite::memory:');
			$this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
			$register = method_exists($this->pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
			$this->pdo->$register('UTC_TIMESTAMP', static function () { return gmdate('Y-m-d H:i:s'); });
			foreach ($tables as $name => $columns) $this->pdo->exec("CREATE TABLE x_$name ($columns)");
		}
		public function setQuery($sql) { $this->sql = $this->log[] = str_replace(array('#__', 'INSERT IGNORE'), array('x_', 'INSERT OR IGNORE'), (string) $sql); return $this; }
		public function execute() { $this->pdo->exec($this->sql); return true; }
		public function loadColumn() { return $this->pdo->query($this->sql)->fetchAll(\PDO::FETCH_COLUMN); }
		public function loadResult() { return $this->loadColumn()[0] ?? null; }
		public function loadAssocList($key = null) { $rows = $this->pdo->query($this->sql)->fetchAll(\PDO::FETCH_ASSOC); return $key ? array_column($rows, null, $key) : $rows; }
		public function loadObjectList($key = '') { $rows = array_map(static function ($row) { return (object) $row; }, $this->loadAssocList()); return $key ? array_column($rows, null, $key) : $rows; }
		public function quote($text) { return $this->pdo->quote((string) $text); }
		public function getNullDate() { return '0000-00-00 00:00:00'; }
		/** All rows of a table as "a,b,c" */
		public function rows($table, $columns, $order) { return array_map(static function ($r) { return implode(',', $r); }, $this->pdo->query("SELECT $columns FROM x_$table ORDER BY $order")->fetchAll(\PDO::FETCH_NUM)); }
	}

	$db = new TestDb(array('flexicontent_advsearch_index' => 'item_id INTEGER, field_id INTEGER', 'flexicontent_advsearch_index_field_5' => 'item_id INTEGER, field_id INTEGER'));
	$loop  = source_part('admin/models/parentclassitem.php', "\t\tforeach(\$tbl_names as \$tbl_name)\n", "\t\t/**\n\t\t * VERIFY all search tables exist");
	$clear = source_part('admin/models/parentclassitem.php', "\t\tif (\$data['vstate'] == 2 || \$isNew)\n\t\t{\n\t\t\tflexicontent_db::replaceBasicSearchIndex", "\t\t// Store item's advanced search index entries");
	eval('final class flexicontent_db { public static function replaceBasicSearchIndex($ids, $rows) {} } final class IndexClear { public $_db; public function run($item, $data, $isNew) { $basic_index = array(); $tbl_prefix = "x_flexicontent_advsearch_index_field_"; $tbl_names = array($tbl_prefix . 5); $filterables = array(5 => 0);' . $loop . $clear . ' } }');
	$model = new IndexClear; $model->_db = $db;
	$left = static function ($vstate, $isNew) use ($db, $model) {
		$db->pdo->exec('DELETE FROM x_flexicontent_advsearch_index'); $db->pdo->exec('DELETE FROM x_flexicontent_advsearch_index_field_5');
		foreach (array('', '_field_5') as $table) $db->pdo->exec("INSERT INTO x_flexicontent_advsearch_index$table VALUES (7,5),(8,5)");
		$model->run((object) array('id' => 7), array('vstate' => $vstate), $isNew);
		return array($db->rows('flexicontent_advsearch_index', 'item_id', '1'), $db->rows('flexicontent_advsearch_index_field_5', 'item_id', '1'));
	};
	$same(array(array('7', '8'), array('7', '8')), $left(1, false), 'waits for approval: the rows of the live version stay');
	$same(array(array('8'), array('8')), $left(2, false), 'approved: the old rows of this item are removed');
	$same(array(array('8'), array('8')), $left(1, true), 'a new item is indexed at once');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
