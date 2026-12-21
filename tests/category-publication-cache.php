<?php
/** Exercise the plugin's count query and cache across publication dates without sleeping. */
namespace CategoryScheduleTest;

use PDO;
use RuntimeException;

const FLEXI_CACHE_TIME = 3600;
const FLEXI_CAT_EXTENSION = 'com_content';
const FLEXI_LFT_CATEGORY = 1;
const FLEXI_RGT_CATEGORY = 6;
define('FLEXI_CACHE', true);

function time() { return Factory::$now; }

class Factory
{
	public static $db, $cache, $now;
	public static function getContainer() { return new self; }
	public function get($id) { return $id === \Joomla\Database\DatabaseInterface::class ? self::$db : $this; }
	public function createCacheController($type, $options) {
		if ($type !== 'callback' || $options['lifetime'] !== FLEXI_CACHE_TIME || !$options['caching']) {
			throw new RuntimeException('Keep the configured Data Cache lifetime');
		}
		if ($options['defaultgroup'] !== 'com_flexicontent_tree') {
			throw new RuntimeException('The tree must not share a group with category permissions');
		}
		return self::$cache;
	}
}

class Cache
{
	public $entries = [], $canRemove = true;
	public function get($build, $args, $id) {
		return $this->entries[$id] ??= $build(...$args);
	}
	public function clean($group = null) {
		if ($group !== null && $group !== 'com_flexicontent_tree') throw new RuntimeException('Unrelated cache group cleared');
		$this->entries = [];
	}
	public function remove($id) {
		if (!$this->canRemove) return false;
		unset($this->entries[$id]);
		return true;
	}
}

class Database
{
	public $pdo, $sql, $queries = 0;
	public function getNullDate() { return '1000-01-01 00:00:00'; }
	public function quote($value) { return $this->pdo->quote($value); }
	public function setQuery($sql) {
		$this->sql = str_replace(['#__', 'TIMESTAMPDIFF(SECOND,'], ['fc_', "TIMESTAMPDIFF('SECOND',"], $sql);
		return $this;
	}
	public function loadObjectList($key) {
		++$this->queries;
		$rows = [];
		foreach ($this->pdo->query($this->sql, PDO::FETCH_OBJ) as $row) $rows[$row->$key] = $row;
		return $rows;
	}
}

$source = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
class CMSPlugin {}
eval('namespace CategoryScheduleTest; ' . substr($source, strpos($source, 'class plgSystemFlexisystem extends CMSPlugin')));

$db = Factory::$db = new Database;
$cache = Factory::$cache = new Cache;
$pdo = $db->pdo = class_exists('Pdo\Sqlite') ? new \Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$register = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
$pdo->$register('UTC_TIMESTAMP', static fn() => gmdate('Y-m-d H:i:s', time()));
$pdo->$register('TIMESTAMPDIFF', static fn($unit, $from, $to) => strtotime($to . ' UTC') - strtotime($from . ' UTC'));
$pdo->$register('CHAR_LENGTH', 'strlen');
$pdo->$register('CONCAT_WS', static fn($separator, ...$values) => implode($separator, $values));
$pdo->exec("CREATE TABLE fc_categories (id, parent_id, published, access, title, level, lft INTEGER, rgt INTEGER, language, alias, extension);
	INSERT INTO fc_categories VALUES (2,1,1,1,'Parent',1,2,5,'*','parent','com_content'), (3,2,1,1,'Child',2,3,4,'*','child','com_content');
	CREATE TABLE fc_flexicontent_cats_item_relations (catid, itemid);
	INSERT INTO fc_flexicontent_cats_item_relations VALUES (2,1),(3,2),(3,3),(3,4);
	CREATE TABLE fc_content (id, state, publish_up, publish_down);
	INSERT INTO fc_content VALUES (1,1,NULL,NULL), (2,1,'2030-01-01 00:00:05','2030-01-01 00:00:08'),
		(3,-5,'2030-01-01 00:00:09','2030-01-01 00:00:11'), (4,0,'2030-01-01 00:00:02',NULL);");

$check = static function ($second, $count, $expectedQueries) use ($db) {
	Factory::$now = strtotime('2030-01-01 UTC') + $second;
	$db->queries = 0;
	$tree = plgSystemFlexisystem::loadCategoriesTree();
	if ($db->queries !== $expectedQueries || (int) $tree[3]->numitems !== $count
		|| (int) $tree[2]->totalitems !== 1 + $count || serialize($tree) !== serialize(plgSystemFlexisystem::getCategoriesTree())) {
		throw new RuntimeException("Wrong count, cache use or tree at second $second");
	}
};

$check(0, 0, 2);
$check(2, 0, 0);  // Unpublished article.
$check(5, 1, 2);
$check(8, 1, 0);  // The end second is inclusive.
$check(9, 1, 2);  // Another article starts as the first expires.
$check(11, 1, 0);
$cache->canRemove = false;
$check(12, 0, 2); // Never return stale counts if removal fails.
$cache->canRemove = true;
$check(13, 0, 2);
$check(20, 0, 0);

// Internal article saves also need to invalidate the tree, without clearing permissions.
class FCModelAdmin { public static function internalContentEvents() { return true; } }
class_alias(FCModelAdmin::class, 'FCModelAdmin');
$plugin = (new \ReflectionClass(plgSystemFlexisystem::class))->newInstanceWithoutConstructor();
foreach (['com_content.article', 'com_content.form'] as $context) {
	$plugin->onContentAfterSave($context, (object) [], false);
	$check(21, 0, 2);
	$check(22, 0, 0);
}
echo "Scheduled category counts, parent totals and cache reuse passed\n";
