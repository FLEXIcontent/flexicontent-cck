<?php
/**
 * Tag cloud: a tag without a linked Joomla tag is shown with its own name. Runs the real query of the helper on SQLite and
 * the real line that takes the name.
 *
 *   php tests/tagcloud-tag-names.php
 */
$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/modules/mod_flexitagcloud/helper.php'));

if (!preg_match('~\$query = \$db->getQuery\(true\)\n\s*(->select\(\'tag\.id AS _id.*?);\n~s', $source, $query) || !preg_match('~\$lists\[\$i\]->name = (.*?);~', $source, $name))
{
	throw new RuntimeException('The tag query of the helper was not found');
}

$builder = new class {
	public $select = array(), $from, $join = '', $where, $order;
	public function select($columns) { $this->select[] = $columns; return $this; }
	public function from($table) { $this->from = $table; return $this; }
	public function leftjoin($join) { $this->join = $join; return $this; }
	public function where($where) { $this->where = $where; return $this; }
	public function order($order) { $this->order = $order; return $this; }
	public function sql() { return 'SELECT ' . implode(', ', $this->select) . " FROM $this->from LEFT JOIN $this->join WHERE $this->where ORDER BY $this->order"; }
};
$tag_counts = array(1 => 1, 2 => 1, 3 => 1);
eval('$builder' . $query[1] . ';');

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE fc_tags (id INTEGER, name TEXT, alias TEXT, jtag_id INTEGER)');
$db->exec('CREATE TABLE j_tags (id INTEGER, title TEXT, description TEXT)');
$db->exec("INSERT INTO fc_tags VALUES (1, 'Old name', 'one', 71), (2, 'Not linked', 'two', 0), (3, 'Joomla tag deleted', 'three', 99)");
$db->exec("INSERT INTO j_tags VALUES (71, 'Joomla title', 'Text')");

// The slug (CASE ... CONCAT_WS) is not needed here, and not every SQLite knows it
$sql  = preg_replace('~, CASE WHEN .*? END as slug~', '', str_replace(array('#__flexicontent_tags', '#__tags'), array('fc_tags', 'j_tags'), $builder->sql()));
$rows = $db->query($sql)->fetchAll(PDO::FETCH_OBJ);

set_error_handler(function ($level, $message) { throw new ErrorException($message); });
$names = array();

foreach ($rows as $row)
{
	try { $names[$row->_id] = eval('return ' . $name[1] . ';'); }
	catch (ErrorException $e) { $names[$row->_id] = $e->getMessage(); }
}

if ($names !== array(1 => 'Joomla title', 2 => 'Not linked', 3 => 'Joomla tag deleted'))
{
	fwrite(STDERR, 'FAILED: ' . json_encode($names) . "\n");
	exit(1);
}

echo "tagcloud-tag-names: the names of 3 tags are right\n";
