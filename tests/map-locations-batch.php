<?php
/**
 * Map module, fixed categories with popup templates: field values are loaded in one batch, and only for
 * the locations that get a marker. A value without latitude or longitude must not cause any field loading.
 *
 * Run: php tests/map-locations-batch.php
 */

error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) { throw new ErrorException($message, 0, $severity, $file, $line); });
define('_JEXEC', 1);

$root = dirname(__DIR__);
$helper = file_get_contents($root . '/modules/mod_flexigooglemap/helper.php');
$start = strpos($helper, 'public static function getUsableCoordinates(');
if ($start === false) throw new RuntimeException('getUsableCoordinates() not found');
$method = ''; $depth = 0; $opened = false;
foreach (token_get_all('<?php ' . substr($helper, $start)) as $token)
{
	if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
	$method .= is_array($token) ? $token[1] : $token;
	if ($token === '{') { $depth++; $opened = true; }
	if ($token === '}' && --$depth === 0 && $opened) break;
}

final class flexicontent_db
{
	public static function unserialize_array($v, $force_array = false, $force_value = true)
	{
		if (is_array($v)) return $v;
		$result = is_string($v) && preg_match('/^a:\d+:{.*}$/s', $v) ? @unserialize($v, array('allowed_classes' => false)) : false;

		return is_array($result) ? $result : false;
	}
}

final class FlexicontentFields
{
	public static $calls = array();
	public static function getFields(&$items) { self::$calls[] = array_map(static function ($item) { return $item->id . '/' . $item->valueorder; }, array_values($items)); }
}

final class MapParams
{
	private $data;
	public function __construct(array $data) { $this->data = $data; }
	public function get($key, $default = null) { return $this->data[$key] ?? $default; }
}

eval('final class modFlexigooglemapHelper
{
	public static $locations = array(), $rendered = array();
	public static function _checkConfiguration($params, $print_error = false) { return true; }
	public static function getItemsLocations($params) { return self::$locations; }
	public static function renderLocation($params, $item, $coords, &$mapLocations, &$mapItems, $module, $valueOrder)
	{
		self::$rendered[] = $item->id . "/" . $valueOrder . (empty($item->fcmap_fields_loaded) ? "" : "+");
		if (self::getUsableCoordinates($coords)) { $mapLocations[] = $item->id; $mapItems[] = $item; }
	}
	' . $method . '
}');

$fail = static function ($label) { throw new RuntimeException($label); };
$location = static function ($id, $order, $value) { return (object) array('id' => $id, 'valueorder' => $order, 'value' => $value); };
$address = static function ($lat, $lon) { return serialize(array('lat' => $lat, 'lon' => $lon, 'addr_display' => 'x')); };
$run = static function (array $locations, $mode) use ($root)
{
	modFlexigooglemapHelper::$locations = $locations;
	modFlexigooglemapHelper::$rendered  = array();
	FlexicontentFields::$calls = array();
	$params = new MapParams(array('catidmode' => 0, 'infotextmode' => $mode, 'fieldaddressid' => 5));
	$mapItems = array(); $module = (object) array('id' => 1);
	include $root . '/modules/mod_flexigooglemap/tmpl/default_mapLocations.php';

	return array($renderedMapLocations, FlexicontentFields::$calls, modFlexigooglemapHelper::$rendered, $mapItems);
};

// 1. The coordinate check itself
foreach (array(
	array($address('25.03', '121.56'), true), array($address(25.03, 121.56), true), array($address('0', '0'), true),
	array($address('', '121.56'), false), array($address('25.03', ''), false), array($address(null, '121.56'), false),
	array($address(array(1), '121.56'), false), array(serialize(array('addr_display' => 'x')), false),
	array('', false), array('not serialized', false), array(null, false), array(array('lat' => '1', 'lon' => '2'), true),
) as $i => $case)
{
	if ((bool) modFlexigooglemapHelper::getUsableCoordinates($case[0]) !== $case[1]) $fail('Coordinate check, case ' . $i);
}

// 2. Twenty addresses without coordinates: no markers and no field loading at all
$blank = array();
for ($i = 1; $i <= 20; $i++) $blank[] = $location($i, 1, $address('', ''));
list($markers, $calls, $rendered) = $run($blank, 1);
if ($markers !== array() || $calls !== array()) $fail('Blank coordinates: ' . count($markers) . ' markers, ' . array_sum(array_map('count', $calls)) . ' items passed to field loading');
if (count($rendered) !== 20) $fail('Blank coordinates: the location layout was not asked for every value');

// 3. A mix, an item with two addresses, an empty value: one batch with the locations that get a marker, in order
$sources = array(
	$location(1, 1, $address('1', '1')), $location(2, 1, $address('', '')), $location(3, 1, $address('3', '3')),
	$location(3, 2, $address('4', '4')), $location(4, 1, ''), $location(5, 1, $address('5', '')), $location(6, 1, $address('6', '6')),
);
list($markers, $calls, $rendered, $items) = $run($sources, 1);
if ($calls !== array(array('1/1', '3/1', '3/2', '6/1'))) $fail('Batch: ' . json_encode($calls));
if ($rendered !== array('1/1+', '2/1', '3/1+', '3/2+', '5/1', '6/1+')) $fail('Order of the locations: ' . json_encode($rendered));
if ($markers !== array(1, 3, 3, 6)) $fail('Markers: ' . json_encode($markers));
if ($items[1] === $items[2]) $fail('Two addresses of one item share one item copy');
foreach ($sources as $source) if (isset($source->fcmap_fields_loaded)) $fail('The cached location rows were changed');

// 4. Plain popups: never a batch
list($markers, $calls, $rendered) = $run($sources, 0);
if ($calls !== array() || $markers !== array(1, 3, 3, 6) || $rendered !== array('1/1', '2/1', '3/1', '3/2', '5/1', '6/1')) $fail('Plain popups');

// 5. The location layout uses the same check
$layout = file_get_contents($root . '/modules/mod_flexigooglemap/tmpl/default_mapLocation.php');
if (strpos($layout, '$locationCoords = modFlexigooglemapHelper::getUsableCoordinates($locationCoords);') === false) $fail('The location layout has its own coordinate check');

echo "Map locations: field values are loaded only for locations with coordinates\n";
