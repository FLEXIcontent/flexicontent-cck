<?php
/** Run the plugin's publication queries against SQLite and control the order of cache writes. */
namespace Joomla\CMS\Cache\Exception {
	interface CacheExceptionInterface {}
}

namespace ScheduleTest {
	if (PHP_SAPI !== 'cli') exit;

	function time() { return Factory::$now; }
	function check($ok, $what) {
		if (!$ok) throw new \RuntimeException($what);
	}
	class CacheFailure extends \RuntimeException implements \Joomla\CMS\Cache\Exception\CacheExceptionInterface {}

	class Factory
	{
		public static $now = 1800000000, $db, $cache, $app;
		public $config = ['caching' => 1, 'cache_handler' => 'memcached', 'cache_platformprefix' => true];
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return new self; }
		public function get($key) {
			if ($key === \Joomla\Database\DatabaseInterface::class) return self::$db;
			if ($key === CacheControllerFactoryInterface::class) return $this;
			return $this->config[$key] ?? null;
		}
		public function set($key, $value) { $this->config[$key] = $value; }
		public function isClient($client) { return $client === 'site'; }
		public function createCacheController($type, $options = []) {
			if ($type === 'output') {
				check($options['language'] === '*', 'Timer must span languages');
				check(!empty($options['application']), 'Timer must not depend on the client configuration path');
			}
			return self::$cache;
		}
		public static function getDate($t) {
			return new class($t) {
				public function __construct(public $t) {}
				public function toSql() { return gmdate('Y-m-d H:i:s', $this->t); }
			};
		}
	}

	class Database extends \PDO
	{
		private $sql;
		public $queries = 0, $during;
		public function setQuery($sql, $offset = 0, $limit = 0) {
			$this->queries++;
			$this->sql = str_replace('#__', 'fc_', $sql) . ($limit ? ' LIMIT ' . $limit : '');
			return $this;
		}
		public function loadColumn() { return $this->query($this->sql)->fetchAll(\PDO::FETCH_COLUMN); }
		public function loadResult() {
			$result = $this->query($this->sql)->fetchColumn();
			if ($run = $this->during) { $this->during = null; $run(); }
			return $result;
		}
	}

	class Cache
	{
		public $groups = [], $timer = false, $rows = 0, $fail = '', $locked = false, $beforeStore, $beforeRegister, $checks = [], $concurrent = false;
		public function get($key, $group = null) {
			if ($group) return $this->checks[$key] ?? false;
			check(!Factory::$app->get('cache_platformprefix'), 'Device split the timer');
			return $this->timer;
		}
		public function lock($key, $group, $timeout) {
			$result = (object) ['locked' => !$this->locked || $this->concurrent];
			$this->locked = true;
			return $result;
		}
		public function unlock($key, $group) { $this->locked = false; }
		public function clean($group) {
			if ($group === 'plg_flexisystem_handleScheduledItems_checks') {
				if ($this->fail === 'cancel') return false;
				$this->checks = [];
				return true;
			}
			if ($group === 'plg_flexisystem_handleScheduledItems') {
				if ($this->fail === 'index') return false;
				$this->rows = 0;
				$this->timer = false;
				return true;
			}
			$this->groups[] = $group;
			if ($this->fail === 'throw' && $group === 'mod_news') throw new CacheFailure;
			return $group !== $this->fail;
		}
		public function remove($key, $group = null) {
			if ($group) { unset($this->checks[$key]); return; }
			$this->timer = false;
			$this->rows = 0;
		}
		public function store($data, $key, $group = null) {
			if ($group) {
				check($group === 'plg_flexisystem_handleScheduledItems_checks', 'Check must survive timer replacement');
				if ($this->fail === 'guard') return false;
				if ($run = $this->beforeRegister) { $this->beforeRegister = null; $run(); }
				$this->checks[$key] = $data;
				return true;
			}
			if ($run = $this->beforeStore) { $this->beforeStore = null; $run(); }
			if ($this->fail === 'write') return false;
			if ($this->fail === 'exception') throw new CacheFailure;
			$this->rows = Factory::$app->get('cache_handler') === 'memcached' ? $this->rows + 1 : 1;
			$this->timer = $data;
			return true;
		}
	}

	$file = dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php';
	$source = str_replace("\r", '', file_get_contents($file));
	$methods = '';
	foreach (['handleScheduledItems', '_clearStoredPages', 'onContentCleanCache', 'onPageCacheGetKey'] as $name) {
		check(preg_match('/^\t(?:public |private )?function ' . $name . '\(.*?^\t\}$/ms', $source, $match), $name);
		$methods .= $match[0] . "\n";
	}
	eval('namespace ScheduleTest; class Plugin { public $_name = "flexisystem"; private $pageCacheVersion; ' . $methods . '}');
	Factory::$app = new Factory;
	$cache = Factory::$cache = new Cache;
	$db = Factory::$db = new Database('sqlite::memory:');
	$db->exec('CREATE TABLE fc_content (id INTEGER, publish_up TEXT, publish_down TEXT)');
	$db->exec('CREATE TABLE fc_modules (id INTEGER, module TEXT, client_id INTEGER, published INTEGER, publish_up TEXT, publish_down TEXT)');
	$db->exec("INSERT INTO fc_modules VALUES (1,'mod_news',0,1,NULL,NULL),(2,'mod_admin',1,1,NULL,NULL),(3,'mod_off',0,0,NULL,NULL)");

	$visit = static function ($seconds = 300) use ($cache) {
		Factory::$now += $seconds;
		$cache->groups = [];
		$plugin = new Plugin;
		$plugin->handleScheduledItems();
		check(!$cache->checks && !$cache->locked, 'Check left a token or lock behind');
		check(Factory::$app->get('cache_platformprefix') === true, 'Platform setting leaked');
		return $plugin->onPageCacheGetKey();
	};
	$before = $visit();
	$queries = $db->queries;
	check($visit(299) === $before && $db->queries === $queries, 'Early visit ran SQL or changed key');
	$stamp = $db->quote(gmdate('Y-m-d H:i:s', Factory::$now));
	$db->exec("UPDATE fc_modules SET publish_up=$stamp, publish_down=$stamp WHERE id IN (2,3)");
	check($visit(1) === $before && !$cache->groups, 'Admin or unpublished module cleared pages');
	$db->exec('UPDATE fc_modules SET publish_up=NULL, publish_down=NULL');
	for ($i = 0; $i < 2016; ++$i) {
		check($visit() === $before && !$cache->groups && $cache->rows === 1, 'Quiet week changed key, pages or timer count');
	}

	$up = $db->quote(gmdate('Y-m-d H:i:s', Factory::$now + 300));
	$db->exec("UPDATE fc_modules SET publish_up=$up WHERE id=1");
	$cache->fail = 'page';
	check($visit() !== $before && end($cache->groups) === 'page', 'Module start did not invalidate pages');
	$cache->fail = 'throw';
	$visit();
	check(end($cache->groups) === 'page', 'An exception skipped later groups');
	$cache->fail = 'com_flexicontent';
	$visit();
	check(end($cache->groups) === 'page', 'Failed retry was forgotten');
	$cache->fail = '';
	$visit();
	check(end($cache->groups) === 'page', 'Did not retry on recovery');
	$visit();
	check(!$cache->groups, 'Continued to flush after recovery');

	$down = $db->quote(gmdate('Y-m-d H:i:s', Factory::$now + 300));
	$db->exec("INSERT INTO fc_content VALUES (10,NULL,$down)");
	$visit();
	check(!$cache->groups, 'Expired item during its last visible second');
	$visit();
	check(end($cache->groups) === 'page', 'Missed end on the previous check boundary');
	$visit();
	$old = $visit();
	$save = new Plugin;
	$save->onContentCleanCache('com_content');
	check(!$cache->groups, 'Unrelated cache event cleared pages');
	$save->onContentCleanCache('com_modules');
	check($visit(0) !== $old, 'Late page write can still reach the new key');
	$visit();
	check(in_array('mod_news', $cache->groups, true) && end($cache->groups) === 'page', 'Missing follow-up for late component writes');
	$visit();
	check(!$cache->groups, 'More than one successful follow-up');

	$refresh = static function ($case) use ($visit, $cache) {
		$old = $visit(0);
		$new = $visit();
		check($new && $new !== $old && $visit(0) === $new, "$case did not keep a fresh page key");
		$cache->fail = '';
		$visit();
		check(in_array('mod_news', $cache->groups, true) && end($cache->groups) === 'page', "$case lost the follow-up");
		$visit();
		check(!$cache->groups && $cache->rows === 1, "$case kept clearing or left extra timers");
	};

	// A save can finish during the queries or after the final read, just before the write.
	$saveModule = static function () use ($save) { $save->onContentCleanCache('com_modules'); };
	$db->during = $saveModule;
	$refresh('Save during a quiet check');
	$cache->beforeStore = $saveModule;
	$refresh('Save during the timer write');

	// Joomla's fallback lock can admit two writers. Only a change should expire pages.
	Factory::$app->set('cache_handler', 'redis');
	$cache->concurrent = true;
	$old = $visit(0);
	$db->during = static function () { (new Plugin)->handleScheduledItems(); };
	check($visit() === $old && !$cache->groups && $visit(0) === $old, 'Concurrent quiet checks expired a page');
	$db->during = $saveModule;
	$refresh('Concurrent writer saving a module');

	// Pause the save just before it publishes its key. Let the check register
	// and read the old key, then finish the save immediately before the check writes.
	$cache->beforeRegister = static function () use ($cache, $saveModule) {
		$save = new \Fiber($saveModule);
		$cache->beforeStore = static function () { \Fiber::suspend(); };
		$save->start();
		check($save->isSuspended(), 'Save did not reach the timer write');
		$cache->beforeStore = static function () use ($save) { $save->resume(); };
	};
	$refresh('Check registering during a concurrent save');
	$cache->concurrent = false;
	Factory::$app->set('cache_handler', 'memcached');

	// Memcached removes the timer before replacing it. Keep the retry if it
	// disappears between the two reads, even when the check marker survives.
	$cache->beforeRegister = static function () use ($cache) { $cache->remove('last_check'); };
	$refresh('Timer disappearing during a check');

	$saveModule();
	$db->during = static function () use ($save) { $save->handleScheduledItems(true); };
	$refresh('Second save during a follow-up');
	$cache->fail = 'cancel';
	$db->during = $saveModule;
	$refresh('Failed check cancellation');
	$cache->fail = 'guard';
	$refresh('Failed check registration');

	foreach (['write', 'index', 'exception'] as $failure) {
		$cache->fail = $failure;
		$save->onContentCleanCache('com_modules');
		check(!$cache->locked && !$cache->timer, 'Timer failed without releasing the lock or invalidating state');
		$cache->fail = '';
		check($visit(0) && end($cache->groups) === 'page', 'Missing timer did not recover');
	}
	echo "Publication cache checks passed\n";
}
