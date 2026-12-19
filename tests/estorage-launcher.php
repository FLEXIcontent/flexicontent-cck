<?php
/** Run the real launcher with a controllable cache timestamp, database lock and PHP process recorder. */
namespace TransferTest;

const JPATH_ROOT = '/test';
function shell_exec($command) {
	Factory::$commands[] = $command;
	if (str_contains($command, 'PHP_VERSION')) return PHP_VERSION;
	if (!str_contains($command, 'tasks/estorage.php')) throw new \RuntimeException('Unexpected command');
	if (Factory::$failWorker) throw new \RuntimeException('Test worker error');
	return '';
}

class Log
{
	const ALL = 1, WARNING = 2, ERROR = 3, INFO = 4;
	public static $messages = [];
	public static function addLogger(...$args) {}
	public static function add($message, $level, $category) { self::$messages[] = $level; }
}

class Factory
{
	public static $app, $commands = [], $failWorker = false;
	public $last = false, $queries = [], $sql, $lock = '1', $afterRead, $db;
	public static function getContainer() { return self::$app; }
	public static function getApplication() { return self::$app; }
	public function createCacheController(...$args) { return $this; }
	public function setCaching($enabled) {}
	public function setLifeTime($lifetime) {}
	public function get($key) { return $key === 'last_check' ? $this->last : ($key === 'db' ? 'demo' : $this); }
	public function store($data, $key) { $this->last = $data; }
	public function getPrefix() { return 'fc_'; }
	public function quote($value) { return $this->db->quote($value); }
	public function setQuery($sql, $offset = 0, $limit = 0) {
		$this->queries[] = $this->sql = str_replace('#__', 'fc_', $sql) . ($limit ? " LIMIT $limit" : '');
		return $this;
	}
	public function loadResult() {
		if (str_contains($this->sql, 'GET_LOCK(')) {
			if (!str_contains($this->sql, ', 0)')) throw new \LogicException('Lock must not wait');
			if ($this->lock === 'denied') throw new \RuntimeException('Test host restriction');
			if ($this->afterRead) $this->last = time();
			return $this->lock;
		}
		if (str_contains($this->sql, 'RELEASE_LOCK(')) return 1;
		return $this->db->query($this->sql)->fetchColumn();
	}
}

$source = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
$methods = '';
foreach (['handleFileTranfers', 'logFileTransfer'] as $name) {
	if (!preg_match('/function ' . $name . '\(.*?^\t\}/ms', $source, $method)) {
		throw new \RuntimeException("Cannot find $name");
	}
	$methods .= $method[0] . "\n";
}
eval('namespace TransferTest; class Plugin { public $_name = "flexisystem"; ' . $methods . ' }');
$app = Factory::$app = new Factory;
$app->db = new \PDO('sqlite::memory:');
$app->db->exec('CREATE TABLE fc_flexicontent_files (estorage_fieldid INTEGER)');
$app->db->exec('INSERT INTO fc_flexicontent_files VALUES (0), (-45)');
$plugin = new Plugin;
$check = static function ($ok, $message) {
	if (!$ok) throw new \RuntimeException($message);
};
$due = static function () use ($app, $plugin) {
	$app->last = time() - 60;
	$app->queries = Factory::$commands = Log::$messages = [];
	$plugin->handleFileTranfers();
};
$plugin->handleFileTranfers();
$plugin->handleFileTranfers();
$check(!$app->queries && !Factory::$commands, 'Cold and recent checks should do no work');
$due();
$plugin->handleFileTranfers();
$check(count($app->queries) === 1 && !Factory::$commands, 'Idle timer or in-progress file launched PHP');
$app->db->exec('INSERT INTO fc_flexicontent_files VALUES (45)');
$plugin->handleFileTranfers();
$check(count($app->queries) === 1 && !Factory::$commands, 'Pending work ran before the next interval');
$due();
$check(count(Factory::$commands) === 2 && str_contains(end($app->queries), 'RELEASE_LOCK('), 'Expected PHP probe, worker and release');
foreach ([0, '0'] as $lock) {
	$app->lock = $lock;
	$due();
	$check(!Factory::$commands && count($app->queries) === 2 && !Log::$messages, 'Busy lock must skip quietly without release');
}
$app->lock = 1;
$app->afterRead = true;
$due();
$check(!Factory::$commands && count($app->queries) === 3, 'Another request refreshed the timer');
$app->afterRead = false;
foreach ([null, 'denied'] as $lock) {
	$app->lock = $lock;
	$due();
	$plugin->handleFileTranfers();
	$check(count(Factory::$commands) === 2 && count($app->queries) === 2 && Log::$messages === [Log::WARNING], 'Unavailable lock fallback');
}
$app->lock = 1;
Factory::$failWorker = true;
try {
	$due();
	throw new \RuntimeException('Worker exception not observed');
} catch (\RuntimeException $e) {
	$check($e->getMessage() === 'Test worker error' && str_contains(end($app->queries), 'RELEASE_LOCK('), 'Error left the lock held');
}
$app->db->exec('DROP TABLE fc_flexicontent_files');
$due();
$plugin->handleFileTranfers();
$check(count($app->queries) === 1 && !Factory::$commands && Log::$messages === [Log::ERROR], 'Queue error should wait until next interval');
echo "eStorage launcher passed\n";
