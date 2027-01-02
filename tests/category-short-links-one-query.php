<?php
/** A list under a category menu with a landing item or short child URLs reads its item rows once, and builds the same addresses. */
namespace Joomla\CMS {
	class Factory {
		public static $db, $app;
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
	}
}
namespace Joomla\CMS\Component\Router {
	interface RouterInterface {
		public function preprocess($query);
		public function build(&$query);
		public function parse(&$segments);
	}
}
namespace Joomla\CMS\Component {
	class ComponentHelper {
		public static function getParams($name) {
			return new class {
				public function get($key, $default) { return $key === 'sef_ids' ? 0 : ($key === 'add_item_sef_segment' ? 1 : $default); }
			};
		}
	}
}
namespace Joomla\CMS\Language {
	class Multilanguage { public static function isEnabled() { return true; } }
	class Associations {
		public static function getAssociations($component, $table, $context, $id) {
			return $id === 500 ? ['zh-TW' => (object) ['id' => '501:overview-zh', 'catid' => '50:services']] : [];
		}
	}
	class Text { public static function _($key) { return $key; } }
}
namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		throw new \ErrorException($message, 0, $severity, $file, $line);
	});
	define('_JEXEC', 1);
	require __DIR__ . '/../site/router.php';

	$db = new class('sqlite::memory:') extends \PDO {
		public $itemQueries = [];
		private $queryText;
		public function setQuery($sql, $offset = 0, $limit = 0) {
			$this->queryText = str_replace('#__', '', $sql) . ($limit ? ' LIMIT ' . (int) $limit : '');
			// The queries of the landing item / short URL branch: one item (id=N AND catid=N) or the rows of a list (id IN)
			if (preg_match('/FROM #__content WHERE id(=\d+ AND catid=| IN )/', $sql)) { $this->itemQueries[] = $sql; }
			return $this;
		}
		public function loadResult() { return $this->query($this->queryText)->fetchColumn(); }
		public function loadObject() { return $this->query($this->queryText)->fetchObject() ?: null; }
		public function loadObjectList($key = '') {
			$rows = [];
			foreach ($this->query($this->queryText)->fetchAll(\PDO::FETCH_OBJ) as $row) { $rows[$row->$key] = $row; }
			return $rows;
		}
	};
	\Joomla\CMS\Factory::$db = $db;
	$db->exec('CREATE TABLE categories (id INTEGER, extension TEXT, params TEXT);
		CREATE TABLE content (id INTEGER, catid INTEGER, alias TEXT, language TEXT)');
	$category = $db->prepare('INSERT INTO categories VALUES (?, ?, ?)');
	$item = $db->prepare('INSERT INTO content (id,catid,alias,language) VALUES (?,?,?,?)');

	// 30: landing item and short child URLs, 31: landing item only, 32: short child URLs only (a list of 620, and the items
	// of checks 7 to 9), 33: neither,
	// 50: a landing item with a translation
	foreach ([30 => ['landing_item_id' => 300, 'short_child_urls' => 1], 31 => ['landing_item_id' => 310],
		32 => ['short_child_urls' => 1], 33 => [], 40 => [], 50 => ['landing_item_id' => 500]] as $cat => $params) {
		$category->execute([$cat, 'com_content', json_encode($params)]);
	}
	$list = [300 => [30, 'overview', '*'], 400 => [40, 'guest', '*'], 401 => [30, '', '*']];
	for ($id = 3001; $id <= 3100; $id++) { $list[$id] = [30, 'story-' . $id, $id % 2 ? 'en-GB' : '*']; }
	$other = [310 => [31, 'overview', '*'], 311 => [31, 'story', '*'], 330 => [33, 'story', '*'],
		500 => [50, 'overview-en', 'en-GB'], 501 => [50, 'overview-zh', 'zh-TW'], 502 => [50, 'story-zh', 'zh-TW']];
	$long = [];
	for ($id = 5001; $id <= 5620; $id++) { $long[$id] = [32, 'long-' . $id, '*']; }
	$head = [6001 => [32, 'head-6001', '*'], 6002 => [32, 'head-6002', '*'], 6003 => [32, 'head-6003', '*']];
	$late = [6201 => [32, 'late-6201', '*'], 6202 => [32, 'late-6202', '*'], 6203 => [32, 'late-6203', '*']];
	$bulk = [];
	for ($id = 20001; $id <= 26000; $id++) { $bulk[$id] = [32, 'bulk-' . $id, '*']; }
	$db->exec('BEGIN');
	foreach ($list + $other + $long + $head + $late + $bulk + [6101 => [32, 'before', '*']] as $id => $values) { $item->execute(array_merge([$id], $values)); }
	$db->exec('COMMIT');

	function expect($actual, $expected, $case) {
		if ($actual === $expected) return;
		if (is_array($actual) && is_array($expected) && count($expected) > 5) { $actual = array_diff_assoc($actual, $expected); $expected = array_intersect_key($expected, $actual); }
		throw new \RuntimeException($case . ': ' . var_export($actual, true) . ' instead of ' . var_export($expected, true));
	}
	$menu = new class {
		public function getItem($id) { return (object) ['id' => $id, 'query' => ['view' => 'category', 'cid' => $id - 1000]]; }
	};
	\Joomla\CMS\Factory::$app = new class($menu) {
		public function __construct(private $menu) {}
		public function get($key, $default) { return $default; }
		public function getMenu($name, $options) { return $this->menu; }
	};
	// Every link is asked under the menu item of the category it is listed in (menu id = category id + 1000)
	$build = static function ($cat, $id, $alias, $more = []) {
		$query = ['Itemid' => $cat + 1000, 'view' => 'item', 'cid' => $cat, 'id' => $alias === '' ? (string) $id : "$id:$alias"] + $more;
		return FLEXIcontentBuildRoute($query);
	};
	$buildAll = static function ($rows, $cat) use ($build) {
		$paths = [];
		foreach ($rows as $id => $values) { $paths[$id] = implode('/', $build($cat, $id, $values[1])); }
		return $paths;
	};
	$count = static function () use ($db) { $n = count($db->itemQueries); $db->itemQueries = []; return $n; };

	// 1. Outside a page view (CLI, or a request that saves) every link asks the database, as before
	unset($_SERVER['REQUEST_METHOD']);
	$expected = $buildAll($list, 30);
	expect($count(), count($list), 'CLI: one query per link');
	expect($expected[300], '', 'the landing item uses the menu address');
	expect($expected[3001], 'story-3001', 'a child uses its alias');
	expect($expected[400], 'item/400:guest', 'an item of another main category keeps its long address');
	expect($expected[401], 'item/401', 'an item without alias keeps its long address');
	$_SERVER['REQUEST_METHOD'] = 'POST';
	expect($buildAll($list, 30), $expected, 'POST: same addresses');
	expect($count(), count($list), 'POST: one query per link');

	// 2. A page view: the rows of the page's list are read in one query, and only the stored values count.
	//    The rows of the page are of no use here: an item row can hold the category it is displayed in, and another alias.
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$GLOBALS['fc_list_items'] = [];
	foreach ($list as $id => $values) {
		$GLOBALS['fc_list_items'][$id] = (object) ['id' => $id, 'catid' => 30, 'maincatid' => $values[0], 'alias' => $values[1] === '' ? '' : 'shown-' . $id, 'language' => 'zh-TW'];
	}
	$GLOBALS['fc_list_items'][999] = false;
	expect($buildAll($list, 30), $expected, 'page view: same addresses');
	expect($count(), 1, 'page view: one query for the list of ' . count($list));
	expect($buildAll($list, 30), $expected, 'page view, second link of each item: same addresses');
	expect($build(30, 3001, 'story-3001', ['format' => 'feed']), ['story-3001'], 'another link of a known item');
	expect($count(), 0, 'page view: no query for further links of the same items');

	// 3. The same item under another menu: its row is known, the answer depends on the menu's category
	expect($build(40, 400, 'guest'), ['item', '400:guest'], 'category without landing item or short URLs');
	expect($build(31, 3001, 'story-3001'), ['item', '3001:story-3001'], 'landing category that is not the main category');
	expect($count(), 0, 'no query for a known item under another menu');

	// 4. An item that is not in the page's list: one query, once
	expect($build(31, 310, 'overview'), [], 'landing item outside the list');
	expect($build(31, 311, 'story'), ['item', '311:story'], 'child without short URLs');
	expect($build(31, 311, 'story', ['format' => 'feed']), ['item', '311:story'], 'child without short URLs, again');
	expect($count(), 2, 'one query per item outside the list');
	expect($build(30, 77777, 'gone'), ['item', '77777:gone'], 'an item that does not exist');
	expect($build(30, 77777, 'gone', ['format' => 'feed']), ['item', '77777:gone'], 'an item that does not exist, again');
	expect($count(), 1, 'one query for an item that does not exist');
	expect($build(33, 330, 'story'), ['item', '330:story'], 'category with neither setting');
	expect($count(), 0, 'no query without a landing item or short URLs');

	// 5. A translated landing item is still found by the stored language of the linked item
	expect($build(50, 500, 'overview-en'), [], 'landing item');
	expect($build(50, 501, 'overview-zh'), [], 'translation of the landing item');
	expect($build(50, 502, 'story-zh'), ['item', '502:story-zh'], 'another item in that language');
	expect($count(), 3, 'one query per item outside the list, with a translated landing item');

	// 6. A very long list is read in runs of 500
	unset($_SERVER['REQUEST_METHOD']);
	$expectedLong = $buildAll($long, 32);
	expect($count(), 620, 'CLI: one query per link of the long list');
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$GLOBALS['fc_list_items'] = array_fill_keys(array_keys($long), (object) []);
	expect($buildAll($long, 32), $expectedLong, 'long list: same addresses');
	expect($count(), 2, 'long list of 620: two queries');

	// 7. A HEAD request builds the same page as GET: one query for its list
	$_SERVER['REQUEST_METHOD'] = 'HEAD';
	$GLOBALS['fc_list_items'] = array_fill_keys(array_keys($head), (object) []);
	expect($buildAll($head, 32), [6001 => 'head-6001', 6002 => 'head-6002', 6003 => 'head-6003'], 'HEAD: addresses');
	expect($count(), 1, 'HEAD: one query for the list');

	// 8. The rows are kept for one page view: there, a row that changes after its first link keeps its first answer.
	//    A request that is not a page view sees the change at once.
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$GLOBALS['fc_list_items'] = [];
	expect($build(32, 6101, 'before'), ['before'], 'page view: first link');
	$db->exec("UPDATE content SET alias = 'after' WHERE id = 6101");
	expect($build(32, 6101, 'after'), ['before'], 'page view: the first answer is kept after the alias changed');
	expect($count(), 1, 'page view: one query for both links');
	$_SERVER['REQUEST_METHOD'] = 'POST';
	expect($build(32, 6101, 'after'), ['after'], 'POST: the changed alias is seen at once');
	expect($count(), 1, 'POST: one query');

	// 9. The kept rows have a limit. A page view that links very many different items (a sitemap of a whole site)
	//    keeps at most 5000 rows. Past the limit every link asks again, as before, and the addresses stay right.
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$expectedBulk = array_map(static function ($values) { return $values[1]; }, $bulk);
	expect($buildAll($bulk, 32), $expectedBulk, '6000 items outside a list: addresses');
	expect($count(), count($bulk), '6000 items outside a list: one query per item');
	expect($buildAll($bulk, 32), $expectedBulk, '6000 items, second link of each: same addresses');
	$asked = $count();
	expect($asked > 0 && $asked < count($bulk) && count($bulk) - $asked <= 5000, true, 'not more than 5000 rows are kept (asked again: ' . $asked . ' of 6000)');
	expect($buildAll($bulk, 32), $expectedBulk, '6000 items, third link of each: same addresses');
	expect($count(), $asked, 'past the limit no further row is kept');
	expect($build(32, 5001, 'long-5001'), ['long-5001'], 'a row that was kept before the limit');
	expect($count(), 0, 'no query for a row that was kept before the limit');
	$GLOBALS['fc_list_items'] = array_fill_keys(array_keys($late), (object) []);
	expect($buildAll($late, 32), [6201 => 'late-6201', 6202 => 'late-6202', 6203 => 'late-6203'], 'a list past the limit: addresses');
	expect($count(), count($late), 'a list past the limit: one query per link');

	restore_error_handler();
	echo "Category short link query checks passed\n";
}
