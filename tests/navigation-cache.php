<?php
/**
 * The optional data cache of the two navigation lists of guests: the letters of the alphabetical index
 * of a category, and the item ids the previous / next links of the page navigation field are taken from.
 * It is off by default. When on, it is used only for guests, without filters or text search, and never for
 * a random order. Runs the real flexicontent_db::navigationColumn() against stand-ins.
 */
namespace Joomla\CMS\Component
{
	class ComponentHelper
	{
		public static $option = 0, $minutes = 0;

		public static function getParams($component)
		{
			return new class {
				public function get($key, $default = null)
				{
					if ($key === 'guest_navigation_minutes') return ComponentHelper::$minutes;
					return $key === 'cache_guest_navigation' ? ComponentHelper::$option : $default;
				}
			};
		}
	}
}

namespace Joomla\CMS\Cache
{
	interface CacheControllerFactoryInterface {}
}

namespace Joomla\CMS
{
	class Factory
	{
		public static $userId = 0, $siteMinutes = 15;
		public static $cacheFactory;

		public static function getApplication()
		{
			return new class {
				public function get($key, $default) { return $key === 'cachetime' ? Factory::$siteMinutes : $default; }
				public function getIdentity()
				{
					return (object) array('id' => Factory::$userId);
				}
			};
		}

		public static function getContainer()
		{
			return new class {
				public function get($class)
				{
					return Factory::$cacheFactory;
				}
			};
		}
	}
}

namespace
{
	if (PHP_SAPI !== 'cli') exit;

	$root   = dirname(__DIR__);
	$source = file_get_contents($root . '/site/classes/helpers/db.php');
	$start  = strpos($source, 'public static function navigationColumn(');
	$end    = strpos($source, '/**', $start);
	if ($start === false || $end === false) throw new RuntimeException('Missing navigation helper');

	class NavState
	{
		public static $componentCache = 1;
	}

	eval('class NavProbe { ' . str_replace('FLEXI_CACHE', 'NavState::$componentCache', substr($source, $start, $end - $start)) . ' }');

	// A database that counts the statements it runs
	$db = new class {
		public $runs = 0, $last = array(), $probes = 0, $seconds = 7200;
		public function loadResult() { $this->probes++; return $this->seconds; }
		public function setQuery($query, $offset = 0, $limit = 0) { $this->last = array($query, $offset, $limit); return $this; }
		public function loadColumn() { $this->runs++; return array('row of run ' . $this->runs); }
	};

	// A cache factory that remembers what it was asked for and keeps the stored lists
	\Joomla\CMS\Factory::$cacheFactory = new class {
		public $store = array(), $made = array();
		public function createCacheController($type, $options)
		{
			$factory = $this;
			$this->made[] = $controller = new class($factory, $type, $options['defaultgroup']) {
				public $caching = null, $lifetime = null, $factory, $type, $group;
				public function __construct($factory, $type, $group) { $this->factory = $factory; $this->type = $type; $this->group = $group; }
				public function setCaching($on) { $this->caching = $on; }
				public function setLifeTime($minutes) { $this->lifetime = $minutes; }
				public function remove($id) { unset($this->factory->store[$this->group . ':' . $id]); }
				public function get($callback, $args, $id)
				{
					$key = $this->group . ':' . $id;
					if (!isset($this->factory->store[$key])) $this->factory->store[$key] = $callback();
					return $this->factory->store[$key];
				}
			};
			return $controller;
		}
	};
	$factory = \Joomla\CMS\Factory::$cacheFactory;

	$failures = 0;
	$check = static function ($ok, $label) use (&$failures) {
		if (!$ok) $failures++;
		echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
	};
	$reset = static function () use ($db, $factory) {
		global $fc_catview;
		$fc_catview = array('filters_where' => array(), 'search' => '');
		\Joomla\CMS\Component\ComponentHelper::$option = 1;
		\Joomla\CMS\Factory::$userId = 0;
		NavState::$componentCache = 1;
		$db->runs = $db->probes = 0;
		$db->seconds = 7200;
		\Joomla\CMS\Component\ComponentHelper::$minutes = 0;
		\Joomla\CMS\Factory::$siteMinutes = 15;
		$factory->store = $factory->made = array();
	};
	$letters = 'SELECT DISTINCT LOWER(SUBSTRING(i.title FROM 1 FOR 1)) AS alpha FROM items AS i ORDER BY alpha ASC';
	$ids     = 'SELECT DISTINCT i.id FROM items AS i ORDER BY i.created DESC';

	// Off by default: every call reads the database and no cache is made
	$reset();
	\Joomla\CMS\Component\ComponentHelper::$option = 0;
	NavProbe::navigationColumn($db, $letters);
	NavProbe::navigationColumn($db, $letters);
	$check($db->runs === 2 && !$factory->made, 'option off: the list is read on every call and nothing is cached');

	// On, guest, no filters: one read, then the stored list
	$reset();
	$first  = NavProbe::navigationColumn($db, $letters);
	$second = NavProbe::navigationColumn($db, $letters);
	$check($db->runs === 1 && $first === $second, 'option on: a second guest request gets the stored letters');
	$check($db->last === array($letters, 0, 0), 'the letters are read without a row limit');
	$made = $factory->made[0];
	$check($made->type === 'callback' && $made->group === 'com_flexicontent_filters', 'the letters are stored in the group that an item save clears');
	$check($made->caching === true && $made->lifetime === 15, 'use Joomla Cache Time in minutes by default');
	$check($db->probes === 1, 'a hit does not recheck the publication schedule');
	\Joomla\CMS\Factory::$siteMinutes = 30;
	NavProbe::navigationColumn($db, $letters);
	$check($factory->made[2]->lifetime === 30 && $db->runs === 2, 'changing the global time replaces the key');
	\Joomla\CMS\Component\ComponentHelper::$minutes = 60;
	$db->seconds = 45;
	$now = time();
	NavProbe::navigationColumn($db, $letters);
	$key = array_key_last($factory->store);
	$check($factory->made[3]->lifetime === 60 && $factory->store[$key][0] >= $now + 45
		&& $factory->store[$key][0] <= time() + 45, 'a scheduled change shortens a custom hour');
	$factory->store[$key][0] = time();
	$fresh = NavProbe::navigationColumn($db, $letters);
	$check($fresh === ['row of run 4'] && !isset($factory->store[$key]), 'a scheduled transition discards the old list immediately');
	$reset();
	\Joomla\CMS\Factory::$siteMinutes = 0;
	NavProbe::navigationColumn($db, $ids);
	$check(!$factory->made && !$db->probes && $db->runs === 1, 'no caching if inherited time is zero');

	// The id list of the page navigation field: its own group, the row limit is passed on and is part of the key
	$reset();
	NavProbe::navigationColumn($db, $ids, 50000);
	NavProbe::navigationColumn($db, $ids, 50000);
	$check($db->runs === 1 && $db->last === array($ids, 0, 50000), 'the page navigation ids are read once, with their row limit');
	$check($factory->made[0]->group === 'com_flexicontent_items', 'the page navigation ids are stored with the item caches');
	NavProbe::navigationColumn($db, $ids, 100);
	NavProbe::navigationColumn($db, $ids . ' ', 50000);
	$check($db->runs === 3, 'another row limit or another query is another stored list');

	// Never from the cache: logged-in users, filtered or searched lists, random order, component cache off
	$cases = array(
		'a logged-in user'            => static function () { \Joomla\CMS\Factory::$userId = 42; },
		'a list narrowed by a filter' => static function () { global $fc_catview; $fc_catview['filters_where'] = array(7 => ' AND i.id IN (1,2)'); },
		'a list narrowed by a search' => static function () { global $fc_catview; $fc_catview['search'] = 'harbour'; },
		'the component cache off'     => static function () { NavState::$componentCache = 0; },
	);
	foreach ($cases as $label => $prepare)
	{
		$reset();
		$prepare();
		NavProbe::navigationColumn($db, $ids, 50000);
		NavProbe::navigationColumn($db, $ids, 50000);
		$check($db->runs === 2 && !$factory->made, $label . ' always reads the database');
	}
	foreach (array('ORDER BY RAND()', 'ORDER BY rand ( 5 )') as $order)
	{
		$reset();
		NavProbe::navigationColumn($db, 'SELECT i.id FROM items AS i ' . $order, 50000);
		NavProbe::navigationColumn($db, 'SELECT i.id FROM items AS i ' . $order, 50000);
		$check($db->runs === 2 && !$factory->made, 'a random order (' . $order . ') is never stored');
	}
	$reset();
	NavProbe::navigationColumn($db, 'SELECT i.id FROM items AS i ORDER BY i.random_title', 50000);
	NavProbe::navigationColumn($db, 'SELECT i.id FROM items AS i ORDER BY i.random_title', 50000);
	$check($db->runs === 1, 'a column whose name only contains "rand" does not switch the cache off');

	// The option, its texts, and the two places that use the helper
	$config = simplexml_load_file($root . '/admin/config.xml');
	$fields = $config->xpath('//field[@name="cache_guest_navigation"]');
	$check(count($fields) === 1 && (string) $fields[0]['default'] === '0', 'the option exists once and defaults to No');
	$duration = $config->xpath('//field[@name="guest_navigation_minutes"]');
	$check(count($duration) === 1 && (string) $duration[0]['default'] === '0', 'lifetime inherits global by default');
	$language = file_get_contents($root . '/admin/language/en-GB/en-GB.com_flexicontent.ini');
	$check(preg_match('/^FLEXI_CACHE_GUEST_NAVIGATION="[^"]+"/m', $language) && preg_match('/^FLEXI_CACHE_GUEST_NAVIGATION_DESC="[^"]+"/m', $language), 'the option has its label and description');
	$check(substr_count(file_get_contents($root . '/site/models/category.php'), 'flexicontent_db::navigationColumn(') === 1, 'the alphabetical index reads its letters through the helper');
	$check(substr_count(file_get_contents($root . '/plugins/flexicontent_fields/fcpagenav/fcpagenav.php'), 'flexicontent_db::navigationColumn(') === 1, 'the page navigation field reads its ids through the helper');

	if ($failures)
	{
		echo $failures . " check(s) failed\n";
		exit(1);
	}
	echo "Guest navigation cache: option, bypass rules and stored lists passed\n";
}
