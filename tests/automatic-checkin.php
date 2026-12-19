<?php
/** Exercise the system plugin's check-in SQL against actual rows, including changes between SELECT and UPDATE. */
class Factory
{
	public static $db;
	public static function getContainer() { return new self; }
	public function get($id) { return is_array($id) ? 0 : ($id === \Joomla\Database\DatabaseInterface::class ? self::$db : $this); }
	public function createCacheController(...$args) { return $this; }
	public function setCaching($enabled) {}
	public function setLifeTime($lifetime) {}
	public function clean($group) {}
	public static function getDate($value) {
		return new class($value, new DateTimeZone('UTC')) extends DateTimeImmutable {
			public function toUnix() { return $this->getTimestamp(); }
		};
	}
}

class CheckinDatabase extends PDO
{
	public $sql, $queries = [], $beforeUpdate;
	public function setQuery($sql) {
		$this->queries[] = $this->sql = str_replace('#__', 'fc_', $sql);
		return $this;
	}
	public function loadObjectList() { return $this->query($this->sql)->fetchAll(PDO::FETCH_OBJ); }
	public function loadColumn() { return $this->query($this->sql)->fetchAll(PDO::FETCH_COLUMN); }
	public function execute() {
		if ($this->beforeUpdate) {
			($this->beforeUpdate)();
			$this->beforeUpdate = null;
		}
		$this->exec($this->sql);
	}
}

$source = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
if (!preg_match('/function checkinRecords\(\).*?^\t\}/ms', $source, $method)) {
	throw new RuntimeException('Cannot find checkinRecords()');
}
eval('class CheckinPlugin { public $_name = "flexisystem", $params; ' . $method[0] . ' }');
$plugin = new CheckinPlugin;
$plugin->params = new class {
	public $options = [];
	public function get($key, $default) { return $this->options[$key] ?? $default; }
};
$db = Factory::$db = new CheckinDatabase('sqlite::memory:');
$tables = ['content', 'categories', 'modules', 'menu', 'flexicontent_files', 'flexicontent_fields', 'flexicontent_types'];
foreach ($tables as $table) {
	$db->exec("CREATE TABLE fc_$table (id INTEGER PRIMARY KEY, checked_out INTEGER, checked_out_time TEXT)");
}
$db->exec('CREATE TABLE fc_session (userid INTEGER, guest INTEGER)');
$db->exec('INSERT INTO fc_session VALUES (1,0), (1,0), (2,1)');
$check = static function ($ok, $message) {
	if (!$ok) throw new RuntimeException($message);
};
$run = static function ($session = true, $age = true) use ($plugin, $db) {
	$plugin->params->options = ['limit_checkout_hours' => $age, 'checkin_on_session_end' => $session];
	$db->queries = [];
	$plugin->checkinRecords();
	return count($db->queries);
};
$check($run(false, false) === 0, 'Disabled maintenance queried the database');
$check($run() === 1, 'Empty check should not read sessions');
$now = gmdate('Y-m-d H:i:s');
$old = gmdate('Y-m-d H:i:s', time() - 90000);
$db->exec("INSERT INTO fc_content VALUES (1, 1, '$now')");
$check($run() === 2, 'One active checkout should require two reads');
$check($run(false, true) === 1, 'Age alone should not read sessions');

foreach ([[true, false], [false, true], [true, true], [false, false]] as [$session, $age]) {
	foreach ($tables as $table) {
		$db->exec("DELETE FROM fc_$table");
		$db->exec("INSERT INTO fc_$table VALUES (1,1,'$now'), (2,1,'$old'), (3,2,'$now'), (4,2,NULL), (5,0,NULL), (6,1,'0000-00-00 00:00:00')");
	}
	$run($session, $age);
	foreach ($tables as $table) {
		$owners = $db->query("SELECT checked_out FROM fc_$table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
		$check($owners === [1, $age ? 0 : 1, $session ? 0 : 2, $session ? 0 : 2, 0, $age ? 0 : 1], "Incorrect check-in in $table");
		$db->exec("DELETE FROM fc_$table");
	}
}

// The first row changes editor. The second is renewed by its original editor. Only the third is still expired.
$db->exec("INSERT INTO fc_content VALUES (1,2,'$now'), (2,1,'$old'), (3,1,'$old')");
$db->beforeUpdate = static function () use ($db, $now) {
	$db->exec("UPDATE fc_content SET checked_out = 1 WHERE id = 1");
	$db->exec("UPDATE fc_content SET checked_out_time = '$now' WHERE id = 2");
};
$run();
$check($db->query('SELECT checked_out FROM fc_content ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [1,1,0],
	'Changed or renewed checkout was cleared');
for ($id = 4; $id <= 253; ++$id) {
	$db->exec("INSERT INTO fc_content VALUES ($id, 1, '$old')");
}
$check($run() === 5, 'Expected two reads and three batches');
$check((int) $db->query('SELECT COUNT(*) FROM fc_content WHERE checked_out > 0')->fetchColumn() === 2,
	'Batched check-in changed active rows');
echo "Automatic check-in passed\n";
