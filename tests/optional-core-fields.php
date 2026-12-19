<?php
/** Run the component's review gates for each site setting in an independent request fixture. */
class Factory
{
	public static $fields, $reads = 0;
	public static function getApplication() { return new self; }
	public function getInput() { return $this; }
	public function getTemplate() { return 'testing'; }
	public function set($key, $value) {}
	public static function getContainer() { return new self; }
	public function get($class) { return $this; }
	public function setQuery($query) { ++self::$reads; return $this; }
	public function loadObjectList($key) { return self::$fields; }
}
class Registry
{
	public function __construct(private string $json) {}
	public function get($key, $default) { return json_decode($this->json, true)[$key] ?? $default; }
}
class Text
{
	public static function _($key) { return $key; }
}

$source = file_get_contents(__DIR__ . '/../site/classes/flexicontent.fields.php');
$start = strpos($source, 'public static function optionalCoreFields(');
$end = strpos($source, 'static function renderFields(', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing core field methods');
$methods = substr($source, $start, $end - $start);

foreach ([[1, 0, 1, 1], [1, 1, 0, 1], [0, 1, 1, 0], [0, 0, 0, 0]] as [$voting, $reviews, $tags, $hits])
{
	Factory::$reads = 0;
	Factory::$fields = [
		'voting' => (object) ['published' => (string) $voting, 'attribs' => json_encode(['allow_reviews' => $reviews])],
		'tags' => (object) ['published' => (string) $tags],
		'hits' => (object) ['published' => (string) $hits],
	];
	$class = 'Fields' . $voting . $reviews;
	eval('class ' . $class . ' { ' . $methods . ' }');
	$core = $class::optionalCoreFields();
	$enabled = $voting && $reviews;
	if ($core['tags'] !== (bool) $tags || $core['hits'] !== (bool) $hits || $core['reviews'] !== $enabled)
	{
		throw new RuntimeException('Field switches are independent');
	}

	$check = static function ($view, $controller, $task, $expected) use ($class) {
		try {
			$class::checkReviewRequest($view, $controller, $task);
			$allowed = true;
		} catch (RuntimeException $e) {
			if ($e->getCode() !== 404) throw $e;
			$allowed = false;
		}
		if ($allowed !== $expected) throw new RuntimeException("$class $view $controller $task");
	};
	$check('reviews', '', '', $enabled);
	$check('item', 'review', 'save', $enabled);
	$check('item', '', 'ajaxvote', (bool) $voting);
	$check('item', '', 'vote', (bool) $voting);
	$check('discussions', 'discussions', 'edit', true);
	$check('item', 'items', 'edit', true);
	foreach (['getreviewform', 'storereviewform', 'deletereviewform', 'getreviewslist', 'getreviewtext',
		'getreviewsrefresh', 'votereviewuseful', 'getreviewedit', 'savereviewedit', 'approvereview', 'trashreview'] as $task)
	{
		$check('item', '', strtoupper($task), $enabled);
	}
	if (Factory::$reads !== 1) throw new RuntimeException('Expected a single settings lookup');
}
echo "Optional field settings and review routes passed\n";

// Exercise the actual item rendering decision. The modular layout consumes
// display_reviews even if no template position contains the Voting field.
class_alias(Factory::class, 'Joomla\CMS\Factory');
define('FLEXI_ITEMVIEW', 'item');
define('JPATH_SITE', __DIR__ . '/no-site-override');
class flexicontent_tmpl
{
	public static function getFieldsByPositions($folder, $view) { return []; }
}
$start = strpos($source, 'static function &renderPositions(');
$end = strpos($source, 'static function _getCustomValues(', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing position renderer');
eval('class FlexicontentFields {
	public static function loadFieldConfig($field, $item) {
		$field->parameters = new Registry($field->attribs);
	}
	public static function renderField($items, $name, $values, $method, $view) {
		foreach ($items as $item) $item->fields[$name]->display_reviews = "list";
	}
	' . substr($source, $start, $end - $start) . '
}');
foreach (['table', 'grid', 'faq', 'items-tabbed'] as $layout)
{
	foreach ([0, 1] as $reviews)
	{
		$voting = (object) ['name' => 'voting', 'iscore' => 1, 'attribs' => json_encode(['allow_reviews' => $reviews])];
		$items = [(object) ['fields' => ['voting' => $voting]]];
		$params = new Registry(json_encode(['ilayout' => $layout]));
		FlexicontentFields::renderPositions($items, 'item', $params);
		if (isset($voting->display_reviews) !== (bool) $reviews)
			throw new RuntimeException("Unplaced Voting in $layout with Reviews set to $reviews");
	}
}
echo "Unplaced Voting and modular review lists passed\n";
