<?php
/**
 * Search view: the FLEXIcontent search plugin returns only the shown page when no other search plugin can add rows.
 * With a search plugin of another extension installed the page is taken from the rows of all plugins together.
 * The same holds for a plugin that extends one of the two FLEXIcontent classes, and for a second paging plugin.
 *
 * Run: php tests/search-page-providers.php
 */

namespace Joomla\CMS\Plugin { class PluginHelper { public static function importPlugin($group) {} } }
namespace Joomla\CMS { class Factory { public static $app; public static function getApplication() { return self::$app; } } }

namespace {
	define('FLEXI_J40GE', true);

	class JEventDispatcher { public static function getInstance() { return new self; } }
	class plgSearchFlexiadvsearch {}
	class plgSearchFlexisearch {}
	class OtherSearchPlugin {}
	class DerivedAdvancedSearch extends plgSearchFlexiadvsearch {}
	class DerivedBasicSearch extends plgSearchFlexisearch {}

	/** The application: values, the listeners of the event and the event itself */
	class SearchApp
	{
		public $values = array(), $listeners = array(), $pages = array();
		public function get($key) { return $this->values[$key] ?? null; }
		public function set($key, $value) { $this->values[$key] = $value; }
		public function getDispatcher() { return $this; }
		public function getListeners($event) { return array_column($this->listeners, 0); }
		public function triggerEvent($event, $args)
		{
			$results = array();
			foreach ($this->listeners as $listener) $results[] = $listener[1]($args[3]);
			return $results;
		}
	}

	$source = file_get_contents(dirname(__DIR__) . '/site/models/search.php');
	if (!preg_match('/\R\tfunction getData\(\).*?\R\t}\R/s', $source, $method)) throw new RuntimeException('getData() not found');
	eval('class SearchPages {
		public $_data, $_total, $state;
		public function getAreas() { return array("search" => array("flexicontent" => "FLEXICONTENT")); }
		public function getState($key) { return $this->state[$key] ?? null; }
		' . $method[0] . '}');

	$fail = static function ($label) { throw new RuntimeException($label); };

	// A listener as Joomla registers a plugin method: a closure bound to the plugin
	$listener = static function ($plugin, $rows) { return array(\Closure::bind(function () {}, $plugin, get_class($plugin)), $rows); };

	// FLEXIcontent: four results. Asked for a page it returns that page and reports the total, else all rows
	$flexi = static function ($app) { return function ($areas) use ($app) {
		$all = array(1, 2, 3, 4); $page = $app->get('flexicontent.search_page'); $app->pages[] = $page;
		if (!$page) return $all;
		$app->set('flexicontent.search_paged_total', count($all));
		return array_slice($all, $page[0], $page[1]);
	}; };

	$run = static function (array $others, $start) use ($listener, $flexi) {
		$app = \Joomla\CMS\Factory::$app = new SearchApp;
		$app->listeners[] = $listener(new plgSearchFlexiadvsearch, $flexi($app));
		foreach ($others as $other) $app->listeners[] = $listener($other[0], $other[1]);
		$model = new SearchPages; $model->state = array('limit' => 2, 'limitstart' => $start, 'keyword' => 'x');
		$rows = $model->getData();
		return array($rows, $model->_total, $app->pages, $app->values);
	};

	// 1. Only the plugins of FLEXIcontent: the plugin is asked for the page, the total is the one it reports
	$nothing = static function ($areas) { return array(); };
	foreach (array(array(), array(array(new plgSearchFlexisearch, $nothing))) as $own)
	{
		foreach (array(0 => array(1, 2), 2 => array(3, 4), 4 => array()) as $start => $expected)
		{
			list($rows, $total, $pages, $values) = $run($own, $start);
			if ($rows !== $expected || $total !== 4 || $pages !== array(array($start, 2))) $fail('own plugins: page at ' . $start);
			if (array_filter($values, static function ($v) { return $v !== null; })) $fail('own plugins: the page request is left behind');
		}
	}

	// 2. A plugin of another extension that answers every area: full lists, one page of all rows, every row is reachable
	$extra = array(new OtherSearchPlugin, static function ($areas) { return array(99); });
	foreach (array(0 => array(1, 2), 2 => array(3, 4), 4 => array(99)) as $start => $expected)
	{
		list($rows, $total, $pages) = $run(array($extra), $start);
		if ($rows !== $expected || $total !== 5 || $pages !== array(null)) $fail('other plugin: page at ' . $start . ' is ' . json_encode($rows) . ' of ' . $total);
	}

	// 2b. A plugin that extends a FLEXIcontent search class and adds a row of its own counts as another extension
	foreach (array(new DerivedBasicSearch, new DerivedAdvancedSearch) as $derived)
	{
		$extra = array($derived, static function ($areas) { return array(99); });
		foreach (array(0 => array(1, 2), 2 => array(3, 4), 4 => array(99)) as $start => $expected)
		{
			list($rows, $total, $pages) = $run(array($extra), $start);
			if ($rows !== $expected || $total !== 5 || $pages !== array(null)) $fail(get_class($derived) . ': page at ' . $start . ' is ' . json_encode($rows) . ' of ' . $total);
		}
	}

	// 2c. The paging plugin registered twice: both return full lists, the page is taken from all eight rows
	$app = \Joomla\CMS\Factory::$app = new SearchApp;
	$app->listeners[] = $listener(new plgSearchFlexiadvsearch, $flexi($app));
	$app->listeners[] = $listener(new plgSearchFlexiadvsearch, $flexi($app));
	$model = new SearchPages; $model->state = array('limit' => 2, 'limitstart' => 4, 'keyword' => 'x');
	if ($model->getData() !== array(1, 2) || $model->_total !== 8 || $app->pages !== array(null, null)) $fail('paging plugin twice');

	// 3. A listener that is not a plugin method (a plain function): not known to be ours, so no page request either
	$app = \Joomla\CMS\Factory::$app = new SearchApp;
	$app->listeners[] = $listener(new plgSearchFlexiadvsearch, $flexi($app));
	$app->listeners[] = array('strtolower', $nothing);
	$model = new SearchPages; $model->state = array('limit' => 2, 'limitstart' => 2, 'keyword' => 'x');
	if ($model->getData() !== array(3, 4) || $model->_total !== 4 || $app->pages !== array(null)) $fail('unknown listener');

	// 4. No page size ("all"): never a page request
	$app = \Joomla\CMS\Factory::$app = new SearchApp;
	$app->listeners[] = $listener(new plgSearchFlexiadvsearch, $flexi($app));
	$model = new SearchPages; $model->state = array('limit' => 0, 'limitstart' => 0, 'keyword' => 'x');
	if ($model->getData() !== array(1, 2, 3, 4) || $model->_total !== 4 || $app->pages !== array(null)) $fail('no page size');

	echo "Search pages with one and with several search plugins passed\n";
}
