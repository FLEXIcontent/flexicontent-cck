<?php
/** "Require all" of a filter counts the column of the values, the search index has no column named "value". Needs pdo_sqlite. */
namespace Joomla\CMS {
    class Factory { public static $app, $db; public static function getApplication() { return self::$app; } public static function getContainer() { return new class { public function get($id) { return Factory::$db; } }; } }
}
namespace {
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
error_reporting(E_ALL & ~E_DEPRECATED);

function source_method($file, $signature)
{
    $source = file_get_contents(__DIR__ . '/../' . $file);
    $start = strpos($source, $signature);
    if ($start === false) { throw new RuntimeException($signature . ' is missing in ' . $file); }
    $method = ''; $depth = 0;
    foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
        if (is_array($token) && $token[0] === T_OPEN_TAG) { continue; }
        $method .= is_array($token) ? $token[1] : $token;
        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; }
        if ($token === '}' && --$depth === 0) { return $method; }
    }
}
$checks = 0;
function same($name, $got, $want)
{
    global $checks;
    if ($got !== $want) { throw new RuntimeException($name . ': ' . var_export($got, true) . ' instead of ' . var_export($want, true)); }
    $checks++;
}

class SqliteDb
{
    public $pdo; private $query;
    public function __construct() { $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
    public function setQuery($query) { $this->query = $query; return $this; }
    public function loadColumn() { return array_map('intval', $this->pdo->query(str_replace(['#__', ' ORDER BY NULL'], '', $this->query))->fetchAll(PDO::FETCH_COLUMN)); }
    public function loadObjectList() { return []; }   // SHOW TABLES: the field has no own index table
    public function Quote($v, $escape = true) { return $this->pdo->quote((string) $v); }
}
class Params { public function __construct(private $v) {} public function get($k, $d = null) { return $this->v[$k] ?? $d; } }
class flexicontent_db { public static function getTableEngine($t) { return 'innodb'; } }
Factory::$db = $db = new SqliteDb;
Factory::$app = new class { public function get($k) { return ''; } };
$db->pdo->exec("CREATE TABLE flexicontent_advsearch_index (field_id INT, item_id INT, search_index TEXT, value_id TEXT);
    CREATE TABLE flexicontent_fields_item_relations (field_id INT, item_id INT, value TEXT);
    CREATE TABLE ritems (rid INT, value TEXT);
    CREATE TABLE content (id INT);
    INSERT INTO content VALUES (1), (2), (3)");
foreach ([[1, 'a'], [1, 'b'], [2, 'a'], [3, 'b'], [3, 'c'], [1, 'a']] as [$item, $v]) {
    $db->pdo->exec("INSERT INTO flexicontent_advsearch_index VALUES (5, $item, 'Text $v', '$v')");
    $db->pdo->exec("INSERT INTO flexicontent_fields_item_relations VALUES (5, $item, '$v')");
}
// Relation field: item 1 has the related items 70 and 71, item 2 has 71. The values of the filter are those of the related items
$db->pdo->exec("INSERT INTO flexicontent_fields_item_relations VALUES (6, 1, '70'), (6, 1, '71'), (6, 2, '71'); INSERT INTO ritems VALUES (70, 'a'), (71, 'b')");
eval('use Joomla\Database\DatabaseInterface; class FlexicontentFields {
    public static function getPropertySupport(...$x) { return (object) ["supportadvsearch" => 1, "supportadvfilter" => 1, "supportfilter" => 1]; }
    public static function createFilterValueMatchSQL(&$filter, &$value, ...$x) { return " AND _v_ IN (\'" . implode("\',\'", $value) . "\')"; }
    ' . source_method('site/classes/flexicontent.fields.php', 'static function getFilteredSearch(') . source_method('site/classes/flexicontent.fields.php', 'static function indexedDateAgeColumn(') . source_method('site/classes/flexicontent.fields.php', 'static function searchCalendarValueFormat(') . source_method('site/classes/flexicontent.fields.php', 'static function getFiltered(') . '}');
$filter = static function ($all, $more = []) { return (object) ($more + ['id' => 5, 'name' => 'f', 'field_type' => 'checkbox', 'iscore' => 0, 'isindexed' => 1, 'parameters' => new Params(['filter_values_require_all' => $all])]); };
$ids = static function ($method, $filter, $value) { $r = FlexicontentFields::$method($filter, $value, false); sort($r); return $r; };
foreach (['getFilteredSearch', 'getFiltered'] as $method) {
    same("$method all of a, b", $ids($method, $filter(1), ['a', 'b']), [1]);
    same("$method all of b, c", $ids($method, $filter(1), ['b', 'c']), [3]);
    same("$method all of a, c", $ids($method, $filter(1), ['a', 'c']), []);
    same("$method one of a, b", $ids($method, $filter(0), ['a', 'b']), [1, 2, 3]);
}
same('texts of the search index', $ids('getFilteredSearch', $filter(1, ['isindexed' => 0]), ['Text a', 'Text b']), [1]);
$related = ['id' => 6, 'filter_colname' => ' relv.value', 'filter_valuesjoin' => ' JOIN flexicontent_fields_item_relations AS rel ON rel.item_id = c.id AND rel.field_id = 6 JOIN ritems AS relv ON relv.rid = rel.value'];
same('category filter with own joins', $ids('getFiltered', $filter(1, $related), ['a', 'b']), [1]);
echo "$checks require all checks passed\n";
}
