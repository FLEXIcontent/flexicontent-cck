<?php
/**
 * Items list: sorting by the ordering column works within one category. When the list sets the category filter for it, it
 * says so, once, and not when a category was chosen. Runs the real code of the model.
 *
 *   php tests/items-ordering-filter-message.php
 */
namespace Joomla\CMS\Language {
	class Text { public static $strings; public static function sprintf($key, ...$values) { return vsprintf(self::$strings[$key], $values); } }
}
namespace {
	use Joomla\CMS\Language\Text;

	define('_JEXEC', 1);
	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/models/items.php'));
	$start  = strpos($source, "\t\t// Category filtering\n");
	$end    = strpos($source, "\t\t// Featured filtering", (int) $start);
	if (!$start || !$end) throw new RuntimeException('The category filter was not found');
	Text::$strings = parse_ini_file(dirname(__DIR__) . '/admin/language/en-GB/en-GB.com_flexicontent.ini', false, INI_SCANNER_RAW);

	class Session {
		public $state = array(), $messages = array();
		public function getUserStateFromRequest($key, $name, $default, $type) { return $this->state[$key] ?? $default; }
		public function enqueueMessage($text, $type) { $this->messages[] = "$type: $text"; }
		public function set($name, $value) {}
	}
	eval('class ItemList { public $order, $type; public function getState($name) { return $name === "filter_order" ? $this->order : $this->type; }
		public function run($app, $p) { $fcform = 0; $jinput = $app; global $globalcats; ' . substr($source, $start, $end - $start) . ' $app->state[$p . "filter_cats"] = $filter_cats; return $filter_cats; } }');

	$globalcats = array(2 => (object) array('id' => 2, 'title' => 'News <1>'), 9 => (object) array('id' => 9, 'title' => 'Sport'));
	$failures = array(); $checks = 0;

	foreach (array(
		'another column'            => array('a.title', 0, '', array('', ''), 0),
		'ordering, no category'     => array('a.ordering', 0, '', array(2, 2), 1),
		'per category, no category' => array('catsordering', 1, '', array(2, 2), 1),
		'ordering, a category'      => array('a.ordering', 0, 9, array(9, 9), 0),
	) as $case => list($order, $type, $filter, $expected, $count))
	{
		$app = new Session; $app->state['p.filter_cats'] = $filter;
		$list = new ItemList; $list->order = $order; $list->type = $type;
		$got = array($list->run($app, 'p.'), $list->run($app, 'p.'));   // the second one: the page is opened again
		$checks++;
		if ($got !== $expected || count($app->messages) !== $count || ($count && strpos($app->messages[0], 'notice: ') !== 0) || ($count && strpos($app->messages[0], '<b>News &lt;1&gt;</b>') === false))
		{
			$failures[] = "$case: " . json_encode(array($got, $app->messages));
		}
	}

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "items-ordering-filter-message: $checks cases passed\n";
}
