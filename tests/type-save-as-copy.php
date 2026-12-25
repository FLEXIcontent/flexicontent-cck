<?php
/**
 * "Save as copy" in the type form gives the new type the fields of the original type, in the same order; a new type and a
 * normal save get no fields of another type. Runs the real code of the model on SQLite.
 *
 *   php tests/type-save-as-copy.php
 */
namespace Joomla\CMS {
	class Factory {
		public static $task, $form;
		public static function getApplication() { return new class {
			public $input;
			public function __construct() { $this->input = new class { public $post; public function get($name, $default = null, $filter = '') { return $name === 'task' ? Factory::$task : (Factory::$form ?? $default); } }; $this->input->post = $this->input; }
		}; }
	}
}
namespace {
	use Joomla\CMS\Factory;

	define('_JEXEC', 1);
	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/models/type.php'));
	$start  = strpos($source, "\t\t// Only insert default relations if the type is new\n");
	$end    = strpos($source, "\n\t}\n", (int) $start);
	if (!$start || !$end) throw new RuntimeException('The code after storing a type was not found');

	$db = new class extends PDO {
		private $sql;
		public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
		public function setQuery($sql) { $this->sql = str_replace('#__flexicontent_', '', $sql); return $this; }
		public function execute() { return $this->exec($this->sql) !== false; }
	};
	$db->exec('CREATE TABLE fields_type_relations (field_id INTEGER, type_id INTEGER, ordering INTEGER, PRIMARY KEY (field_id, type_id))');

	eval('class TypeCopy { public $_db, $_record; private function _addCoreFieldRelations() { $this->_db->exec("INSERT INTO fields_type_relations VALUES (1, {$this->_record->id}, 0), (2, {$this->_record->id}, 0)"); }
		private function _addCorepropsFieldFields($ids) { $this->_db->exec("REPLACE INTO fields_type_relations VALUES (30, {$ids[0]}, 0)"); }
		public function run($data) {' . substr($source, $start, $end - $start) . '} }');

	$model = new TypeCopy;
	$model->_db = $db;
	$model->_record = (object) array('id' => 8);
	$failures = array();

	foreach (array(
		'save as copy'     => array('save2copy', array('id' => '7'), array('id' => 0), array('1:4', '2:1', '30:0', '50:3', '51:2')),
		'a new type'       => array('save', array('id' => '0'), array('id' => 0), array('1:0', '2:0', '30:0')),
		'apply, new type'  => array('apply', array('id' => '7'), array('id' => 0), array('1:0', '2:0', '30:0')),
		'no form'          => array('save2copy', null, array('id' => 0), array('1:0', '2:0', '30:0')),
		'an existing type' => array('save', array('id' => '8'), array('id' => 8), array()),
	) as $case => list($task, $form, $data, $expected))
	{
		$db->exec('DELETE FROM fields_type_relations');
		$db->exec('INSERT INTO fields_type_relations VALUES (1, 7, 4), (2, 7, 1), (50, 7, 3), (51, 7, 2), (60, 6, 1)');
		Factory::$task = $task; Factory::$form = $form;
		$model->run($data);
		$got  = $db->query("SELECT field_id || ':' || ordering FROM fields_type_relations WHERE type_id = 8 ORDER BY field_id")->fetchAll(PDO::FETCH_COLUMN);
		$kept = (int) $db->query('SELECT COUNT(*) FROM fields_type_relations WHERE type_id <> 8')->fetchColumn();
		if ($got !== $expected || $kept !== 5) $failures[] = "$case: " . json_encode($got) . ', expected ' . json_encode($expected) . ", rows of the other types $kept";
	}

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "type-save-as-copy: 5 cases passed\n";
}
