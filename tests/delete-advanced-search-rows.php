<?php
/** Run the search cleanup from the permanent item deletion path against real tables. */
$source = file_get_contents(dirname(__DIR__) . '/admin/models/items.php');
$start = strpos($source, "\$this->_db->setQuery('DELETE FROM #__flexicontent_basicsearch_index", strpos($source, 'public function delete('));
$end = strpos($source, '// *** Remove extended item data', $start);
if (!$start || !$end) throw new RuntimeException('Search cleanup not found');
$cleanup = substr($source, $start, $end - $start);

$db = new class extends PDO {
	private $queryText;
	public function __construct() { parent::__construct('sqlite::memory:'); }
	public function getPrefix() { return 'qa_'; }
	public function getTableList() { return $this->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN); }
	public function quoteName($table) { return '"' . $table . '"'; }
	public function setQuery($sql) { $this->queryText = str_replace('#__', 'qa_', $sql); return $this; }
	public function execute() { $this->exec($this->queryText); }
};
$model = new class($db) {
	public function __construct(public $_db) {}
	public function remove($code, $cid_list) { eval($code); }
};
$basic = 'qa_flexicontent_basicsearch_index';
$shared = 'qa_flexicontent_advsearch_index';
$field = $shared . '_field_';
$other = [$field . '8_old', $field . 'x', 'other_flexicontent_advsearch_index_field_5'];

foreach ([[], [$field . '5', $field . '82']] as $tables)
{
	$indexes = array_merge([$basic, $shared], $tables);
	foreach (array_merge($indexes, $other) as $name)
	{
		$db->exec("CREATE TABLE $name (item_id INTEGER)");
		$db->exec("INSERT INTO $name VALUES (3), (7), (8), (8)");
	}
	$model->remove($cleanup, '3,8');
	foreach (array_merge($indexes, $other) as $name)
	{
		$ids = $db->query("SELECT item_id FROM $name ORDER BY item_id")->fetchAll(PDO::FETCH_COLUMN);
		if ($ids !== (in_array($name, $other, true) ? [3, 7, 8, 8] : [7])) throw new RuntimeException($name);
		$db->exec("DROP TABLE $name");
	}
}
echo "Permanent deletion removes only the selected items from all search indexes\n";
