<?php
/** Search index: the options of every value are indexed, and the related items of every value set. */
namespace Joomla\CMS {
    class Factory { public static $db; public static function getContainer() { return new class { public function get($id) { return Factory::$db; } }; } }
}
namespace {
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

class Params { public function get($k, $d = null) { return $d; } }
class RelationDb
{
    public $query = '';
    public function setQuery($query) { $this->query = $query; return $this; }
    public function loadAssocList($key = null, $column = null)
    {
        $rows = [];
        preg_match('~IN \(([\d,]+)\)~', $this->query, $m);
        foreach ([7 => 'Seven', 8 => 'Eight', 9 => 'Nine'] as $id => $title) {
            if (!in_array((string) $id, explode(',', $m[1]), true)) { continue; }
            if ($key) { $rows[$id] = $title; } else { $rows[] = ['value_id' => $id, 'value' => $title]; }
        }
        return $rows;
    }
}
\Joomla\CMS\Factory::$db = new RelationDb;
eval('class FlexicontentFields { public static $indexed;
    public static function onIndexAdvSearch(&$field, &$values, ...$x) { self::$indexed = $values; }
    public static function onIndexSearch(&$field, &$values, ...$x) { self::$indexed = $values; }
    ' . source_method('site/classes/flexicontent.fields.php', 'static function indexedField_getValues(') . '}');
$field = (object) ['field_type' => 'relation', 'isadvsearch' => 1, 'isadvfilter' => 1, 'issearch' => 1, 'parameters' => new Params];
$elements = []; foreach (['a' => 'Apple', 'b' => 'Banana', 'c' => 'Cherry'] as $k => $text) { $elements[$k] = (object) ['value' => $k, 'text' => $text]; }
$labels = static function ($v) use (&$field, &$elements) { return array_map('trim', array_column(FlexicontentFields::indexedField_getValues($field, $elements, $v), 'text')); };
same('one option per value', $labels([['a'], ['b'], ['c']]), ['Apple', 'Banana', 'Cherry']);
same('two options in the first value', $labels([['a', 'b'], ['c']]), ['Apple', 'Banana', 'Cherry']);
same('an empty row of a group', $labels([[], ['a'], ['c']]), ['Apple', 'Cherry']);
same('a text and a list', $labels(['a', ['b', 'c']]), ['Apple', 'Banana', 'Cherry']);
same('one list', $labels(['a', 'c', 'x']), ['Apple', 'Cherry']);

$source = 'plugins/flexicontent_fields/relation/relation.php';
$helper = strpos(file_get_contents(__DIR__ . '/../' . $source), 'function getRelatedTitles(') ? source_method($source, 'protected function getRelatedTitles(') : '';
eval('use Joomla\CMS\Factory; class RelationFixture { public static $field_types = ["relation"]; ' . $helper . source_method($source, 'public function onIndexAdvSearch(') . source_method($source, 'public function onIndexSearch(') . '}');
$item = null;
foreach (['onIndexAdvSearch', 'onIndexSearch'] as $method) {
    foreach ([
        'one value set'        => [['7:2', '8:2'], [7 => 'Seven', 8 => 'Eight']],
        'several value sets'   => [[['7:2', '8:2'], ['9:3']], [7 => 'Seven', 8 => 'Eight', 9 => 'Nine']],
        'no related items'     => [[], []],
        'only empty sets'      => [[[], []], []],
        'values of the database' => [null, null],
    ] as $name => [$post, $want]) {
        FlexicontentFields::$indexed = 'not called';
        (new RelationFixture)->$method($field, $post, $item);
        same($method . ', ' . $name, FlexicontentFields::$indexed, $want);
    }
}
echo "$checks index checks passed\n";
}
