<?php
// Exercise Joomla-style cache misses, warm reads and failed eviction with the shipping helper.
if (PHP_SAPI !== 'cli') exit;
$source = file_get_contents(dirname(__DIR__).'/site/classes/flexicontent.fields.php');
$first = strpos($source, 'private static function cachedCategoryCounts(');
$end = strpos($source, '// Method to create a category (content list) or search filter', $first);
$method = str_replace('private static function', 'public static function', substr($source, $first, $end-$first));
eval('class ClockCheck {
	public static $calls = 0;
	public static $boundary;
	static function filterPublicationDeadline() { return self::$boundary; }
	static function createFilterValues(...$args) { return [++self::$calls, $args]; }
	'.$method.'}');
$cache = new class {
	public $data = [];
	public $fail = 0;
	public function get($callback, $args, $id) {
		return $this->data[$id] ??= $callback(...$args);
	}
	public function remove($id) {
		if ($this->fail === 2) throw new RuntimeException('failed');
		if (!$this->fail) unset($this->data[$id]);
	}
};
function checkDeadline($test) {
	if (!$test) throw new RuntimeException('unexpected cached count');
}
$guest = [(object)['id'=>2], 'join', 'WHERE 1 AND i.access=1', [], true, '', ''];
$member = $guest;
$member[2] = 'WHERE 1 AND i.access IN (1,2)';
ClockCheck::$boundary = time()+300;
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [1,$guest]);
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [1,$guest]);
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $member) === [2,$member]);
$key = array_key_first($cache->data);
$cache->data[$key][0] = time();
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [3,$guest]);
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [3,$guest]);
$cache->data[$key][0] = time()-1;
$cache->fail = 1;
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [4,$guest]);
$cache->fail = 2;
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [5,$guest]);
$cache->fail = 0;
ClockCheck::$boundary = 0;
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [6,$guest]);
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $guest) === [7,$guest]);
checkDeadline(ClockCheck::cachedCategoryCounts($cache, $member) === [2,$member]);
echo "Ten cached count checks passed for deadlines, permissions and failed eviction\n";
