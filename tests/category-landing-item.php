<?php
/** Exercise the category selection and child-alias queries without a Joomla installation. */
namespace Joomla\CMS {
	class Factory {
		public static $db, $app;
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
		public static function getDate() { return new class { public function toSql() { return '2020-06-01 00:00:00'; } }; }
	}
}
namespace Joomla\CMS\Router {
	class Route { public static function _($url, $xhtml = true) { return $url; } }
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
		public static $itemSegment = 1;
		public static $removeIds = 0;
		public static function getParams($name) {
			return new class {
				public function get($key, $default) {
					if ($key === 'sef_ids') return ComponentHelper::$removeIds;
					return $key === 'add_item_sef_segment' ? ComponentHelper::$itemSegment : $default;
				}
			};
		}
	}
}
namespace Joomla\CMS\Language {
	class Multilanguage { public static function isEnabled() { return true; } }
	class Associations {
		public static function getAssociations($component, $table, $context, $id) {
			if ([$component, $table, $context, $id] !== ['com_content', '#__content', 'com_content.item', 3]) {
				throw new \RuntimeException('Unexpected association lookup');
			}
			return [
				'zh-TW' => (object) ['id' => '4:overview', 'catid' => '12:services'],
				'de-DE' => (object) ['id' => '5:overview', 'catid' => '99:another-category'],
			];
		}
	}
	class Text { public static function _($key) { return $key; } }
}
namespace {
	define('_JEXEC', 1);
	require __DIR__ . '/../site/router.php';
	$db = new class('sqlite::memory:') extends \PDO {
		private $queryText;
		public function setQuery($sql, $offset = 0, $limit = 0) {
			$this->queryText = str_replace('#__', '', $sql) . ($limit ? ' LIMIT ' . (int) $limit : '');
			return $this;
		}
		public function loadResult() { return $this->query($this->queryText)->fetchColumn(); }
		public function loadObject() { return $this->query($this->queryText)->fetchObject(); }
		public function getNullDate() { return '0000-00-00 00:00:00'; }
	};
	\Joomla\CMS\Factory::$db = $db;
	$db->exec('CREATE TABLE categories (id INTEGER, extension TEXT, params TEXT);
		CREATE TABLE content (id INTEGER, catid INTEGER, alias TEXT, language TEXT, state INTEGER DEFAULT 1, publish_up TEXT, publish_down TEXT)');
	$category = $db->prepare('INSERT INTO categories VALUES (?, ?, ?)');
	foreach ([10 => 1, 11 => 2, 12 => 3, 13 => 6, 14 => 0] as $cat => $selection) {
		$category->execute([$cat, 'com_content', json_encode(['landing_item_id' => $selection])]);
	}
	$item = $db->prepare('INSERT INTO content (id,catid,alias,language) VALUES (?,?,?,?)');
	foreach ([[1,10,'overview','en-GB'],[2,11,'overview','zh-TW'],[3,12,'overview-en','en-GB'],[4,12,'overview-zh','zh-TW'],
		[5,99,'overview','de-DE'],[6,13,'common','*'],[7,12,'service','*'],[8,12,'service','zh-TW']] as $values) {
		$item->execute($values);
	}

	function expect($actual, $expected, $case) {
		if ($actual !== $expected) throw new \RuntimeException($case . ': ' . var_export($actual, true));
	}
	expect(FlexicontentCategoryLanding::itemId(14), 0, 'cleared selection');
	expect(FlexicontentCategoryLanding::translatedId(10, 'en-GB'), 1, 'English category');
	expect(FlexicontentCategoryLanding::translatedId(11, 'zh-TW'), 2, 'Chinese category with the same item alias');
	expect(FlexicontentCategoryLanding::translatedId(12, 'en-GB'), 3, 'selected language');
	expect(FlexicontentCategoryLanding::translatedId(12, 'zh-TW'), 4, 'associated translation in shared category');
	expect(FlexicontentCategoryLanding::translatedId(12, 'fr-FR'), 0, 'missing translation');
	expect(FlexicontentCategoryLanding::translatedId(12, 'de-DE'), 0, 'association in another main category');
	expect(FlexicontentCategoryLanding::translatedId(13, 'zh-TW'), 6, 'All Languages item');
	expect(FlexicontentCategoryLanding::childId(12, 'service', 'zh-TW'), 8, 'exact language precedes wildcard');
	expect(FlexicontentCategoryLanding::childId(12, 'service', 'en-GB'), 7, 'wildcard child');
	expect(FlexicontentCategoryLanding::childId(10, 'overview', 'zh-TW'), 0, 'wrong-language alias');
	FlexicontentCategoryLanding::assertPublished(4, 12);
	foreach (["state=0", "publish_up='2020-07-01'", "publish_down='2020-01-01'"] as $change) {
		$db->exec("UPDATE content SET state=1,publish_up=NULL,publish_down=NULL WHERE id=4");
		$db->exec("UPDATE content SET $change WHERE id=4");
		try {
			FlexicontentCategoryLanding::assertPublished(4, 12);
			throw new \LogicException('Unavailable landing item displayed for ' . $change);
		} catch (\RuntimeException $e) {
			expect($e->getCode(), 404, $change);
		}
	}
	expect(FlexicontentCategoryLanding::isPublished(4, 12), false, 'an expired item has no landing page');
	expect(FlexicontentCategoryLanding::isPublished(0, 12), false, 'no item');

	// The item view sends a visitor to the category page only when that page shows the same thing
	$source = file_get_contents(__DIR__ . '/../admin/views/item/view.html.php');
	$start = strpos($source, "\$landingCategory = (int) \$app->get('flexicontent.landing_category'");
	$block = substr($source, $start, strpos($source, '$_run_time', $start) - $start);
	eval('function openItem($app, $item, $jinput, $globalcats, $version = 0, $preview = 0) { ' . $block . ' }');
	$visit = static function ($request = [], $state = 1, $categoryLanguage = '*') use ($db) {
		$db->exec("UPDATE content SET state=$state,publish_up=NULL,publish_down=NULL WHERE id=3");
		$app = new class {
			public $redirect = '';
			public function get($key, $default) { return $default; }
			public function getLanguage() { return new class { public function getTag() { return 'en-GB'; } }; }
			public function redirect($url, $status) { $this->redirect = $url; }
		};
		$input = new class($request) {
			public function __construct(private $values) {}
			public function getInt($key, $default = 0) { return (int) ($this->values[$key] ?? $default); }
			public function getCmd($key, $default = '') { return (string) ($this->values[$key] ?? $default); }
			public function getMethod() { return 'GET'; }
		};
		openItem($app, (object) ['id' => 3, 'maincatid' => 12], $input, [12 => (object) ['slug' => '12:services', 'language' => $categoryLanguage]]);
		return $app->redirect !== '';
	};
	expect($visit(), true, 'the plain address of the item');
	expect($visit([], -5), true, 'an item in progress is displayed by the category too');
	foreach (['print' => 1, 'pop' => 1, 'tmpl' => 'component', 'limitstart' => 1, 'start' => 1, 'showall' => 1, 'format' => 'raw'] as $name => $value) {
		expect($visit([$name => $value]), false, "the item with $name");
	}
	expect($visit([], 2), false, 'an archived item has no landing page');
	expect($visit([], 0), false, 'an unpublished item opened by its editor');
	expect($visit([], 1, 'zh-TW'), false, 'a category in another language');
	$db->exec('UPDATE content SET state=1 WHERE id=3');

	$form = simplexml_load_file(__DIR__ . '/../admin/models/forms/category.xml');
	$fields = $form->xpath('//fields[@name="params"]/fieldset[@name="basic"]/field[@name="short_child_urls"]');
	expect(count($fields), 1, 'category editor exposes the short URL setting');
	expect((string) $fields[0]['default'], '0', 'short URL override is off by default');
	expect((string) $fields[0]['not_inherited'], '1', 'short URL override applies only to this category');

	// Exercise the real route builder and parser with both global item-segment settings.
	$menu = new class {
		public $active;
		public $items = [];
		public function getActive() { return $this->active; }
		public function getItem($id) { return $this->items[$id] ?? $this->active; }
	};
	\Joomla\CMS\Factory::$app = new class($menu) {
		public function __construct(private $menu) {}
		public function get($key, $default) { return $default; }
		public function getMenu($name, $options) { return $this->menu; }
		public function getLanguage() { return new class { public function getTag() { return 'en-GB'; } }; }
	};
	$build = static function ($cat, $slug) {
		$query = ['Itemid' => 100, 'view' => 'item', 'cid' => $cat, 'id' => $slug];
		$segments = FLEXIcontentBuildRoute($query);
		expect($query, ['Itemid' => 100], 'only the menu id remains after building the route');
		return $segments;
	};
	foreach ([[20, false, false], [21, true, false], [22, false, true], [23, true, true]] as [$cat, $landing, $short]) {
		$overview = $cat * 10;
		$story = $overview + 1;
		$params = $landing ? ['landing_item_id' => $overview] : [];
		if ($short || $cat === 21) {
			$params['short_child_urls'] = (int) $short;
		}
		$category->execute([$cat, 'com_content', json_encode($params)]);
		$item->execute([$overview, $cat, 'overview', 'en-GB']);
		$item->execute([$story, $cat, 'school-reopens', 'en-GB']);
		$menu->active = (object) ['query' => ['view' => 'category', 'cid' => $cat]];
		expect(FlexicontentCategoryLanding::itemId($cat), $landing ? $overview : 0, 'landing selection');
		foreach ([1, 0] as $globalSegment) {
			\Joomla\CMS\Component\ComponentHelper::$itemSegment = $globalSegment;
			$prefix = $globalSegment ? ['item'] : [];
			$childPath = $short ? ['school-reopens'] : array_merge($prefix, ["$story:school-reopens"]);
			expect($build($cat, "$story:school-reopens"), $childPath, 'child path in category ' . $cat);
			$overviewPath = $short ? ['overview'] : array_merge($prefix, ["$overview:overview"]);
			expect($build($cat, "$overview:overview"), $landing ? [] : $overviewPath, 'overview path in category ' . $cat);
			$segments = ['school-reopens'];
			$parsed = FLEXIcontentParseRoute($segments);
			expect((int) ($parsed['id'] ?? 0), $short ? $story : 0, 'short child lookup in category ' . $cat);
		}
	}
	// Even with the override off, the associated landing article links to the category menu.
	$menu->active = (object) ['query' => ['view' => 'category', 'cid' => 12]];
	expect($build(12, '4:overview-zh'), [], 'translated landing address with global routing');

	// Joomla snapshots the menu before building the segments of a strict SEF redirect.
	class FlexicontentHelperRoute {
		public static function getCategoryRoute($slug) { return 'category/' . $slug; }
		public static function getItemRoute($id, $cid, $mode, $item) {
			expect([(int) $id, (int) $cid, $mode, $item->language], [201, 20, -1, 'en-GB'], 'item menu lookup');
			return 230;
		}
	}
	$menu->items = [
		101 => (object) ['id' => 101, 'route' => '', 'query' => ['view' => 'item', 'id' => 3, 'cid' => 12]],
		230 => (object) ['id' => 230, 'route' => 'news', 'query' => ['view' => 'category', 'cid' => 20]],
	];
	$globalcats = [20 => (object) ['slug' => '20:news', 'descendantsarray' => []]];
	$router = new FlexicontentRouter;
	$raw = ['option' => 'com_flexicontent', 'view' => 'item', 'id' => 201, 'cid' => 20];
	// With IDs in URLs an item slug is left alone; a bare numeric ID gets its alias and category menu.
	$slug = ['id' => '201:school-reopens', 'Itemid' => 101] + $raw;
	expect($router->preprocess($slug), $slug, 'IDs enabled: item slug left alone');
	foreach ([$raw + ['Itemid' => 230], $raw, ['id' => '201', 'cid' => 12, 'Itemid' => 101] + $raw] as $query) {
		$query = $router->preprocess($query);
		expect([$query['id'], $query['Itemid']], ['201:school-reopens', 230], 'IDs enabled: numeric ID resolved');
		$path = $menu->items[$query['Itemid']]->route;
		expect($path . '/' . implode('/', $router->build($query)), 'news/201-school-reopens', 'IDs enabled: item URL keeps its ID');
	}
	\Joomla\CMS\Component\ComponentHelper::$removeIds = 1;
	\Joomla\CMS\Component\ComponentHelper::$itemSegment = 2;
	foreach ([
		$raw + ['Itemid' => 230],
		$raw,
		['view' => 'item', 'option' => 'com_flexicontent', 'id' => '201'],
		['id' => '201:school-reopens', 'Itemid' => 101] + $raw,
		['id' => '201', 'cid' => 12, 'Itemid' => 101] + $raw,
	] as $query) {
		$query = $router->preprocess($query);
		expect($query['Itemid'], 230, 'category menu selected before build');
		$path = $menu->items[$query['Itemid']]->route;
		$segments = $router->build($query);
		expect($path . '/' . implode('/', $segments), 'news/school-reopens', 'clean item URL');
		ksort($query);
		expect($query, ['Itemid' => 230, 'option' => 'com_flexicontent'], 'no leftover item parameters');
	}
	$home = ['id' => 3, 'cid' => 12, 'Itemid' => 101] + $raw;
	expect($router->preprocess($home), $home, 'matching item menu retained');
	expect($router->build($home), [], 'home keeps its own address');
	$task = ['task' => 'download'] + $raw;
	expect($router->preprocess($task), $task, 'download ID left alone');
	echo "Category landing item checks passed\n";
}
