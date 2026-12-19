<?php
/** Run the real system plugin counter with the Joomla inputs and database writes recorded. */
class Factory
{
	public static $route, $writes = [], $uniqueChecks = 0;
	public $input;
	public static function getApplication() { $app = new self; $app->input = $app; return $app; }
	public static function getContainer() { return new self; }
	public function getSession() { return $this; }
	public function has($key, $namespace) { return false; }
	public function set($key, $value, $namespace) {}
	public function get($key, $default = null, $type = null) {
		return $type === null ? $this : (self::$route[$key] ?? $default);
	}
	public function setQuery($query) { self::$writes[] = $query; }
	public function execute() {}
}
class ComponentHelper
{
	public static $params;
	public static function getParams($name) {
		if ($name !== 'com_content') throw new RuntimeException($name);
		return new self;
	}
	public function get($key, $default) { return self::$params[$key] ?? $default; }
}

$source = file_get_contents(__DIR__ . '/../plugins/system/flexisystem/flexisystem.php');
$start = strpos($source, 'function countHit()');
$end = strpos($source, 'function count_new_hit(', $start);
eval('class CounterFixture {
	public $extension = "com_flexicontent";
	public $newHit = true;
	public function count_new_hit($id) { ++Factory::$uniqueChecks; return $this->newHit; }
	' . substr($source, $start, $end - $start) . '
}');

$plugin = new CounterFixture;
foreach ([[], ['show_hits' => 0], ['record_hits' => '0'], ['record_hits' => 1]] as $settings)
{
	ComponentHelper::$params = $settings;
	$record = $settings['record_hits'] ?? 1;
	foreach (['item', 'article', 'category'] as $view)
	{
		Factory::$route = ['option' => $view === 'article' ? 'com_content' : 'com_flexicontent',
			'view' => $view, 'id' => 7, 'cid' => 8];
		Factory::$writes = [];
		Factory::$uniqueChecks = 0;
		$plugin->countHit();
		$expected = $view === 'category' ? 1 : ($record ? ($view === 'item' ? 2 : 1) : 0);
		if (count(Factory::$writes) !== $expected || Factory::$uniqueChecks !== (int) ($record && $view === 'item'))
		{
			throw new RuntimeException($view . ' ' . json_encode($settings));
		}
	}
}
$plugin->newHit = false;
Factory::$route = ['option' => 'com_flexicontent', 'view' => 'item', 'id' => 7];
Factory::$writes = [];
$plugin->countHit();
if (Factory::$writes) throw new RuntimeException('Duplicate item view counted');
echo "Record Hits, Show Hits, category and unique visit checks passed\n";
