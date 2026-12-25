<?php
/** Checkbox, multiple select and checkbox image fields: every value keeps its row when the stored values are given back. */
namespace Joomla\CMS {
    class Factory { public static $app; public static function getApplication() { return self::$app; } }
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

class Params { public function __construct(private $v) {} public function get($k, $d = null) { return $this->v[$k] ?? $d; } }
class FlexicontentFields { public static function indexedField_getElements(...$x) { return ['a' => 1, 'b' => 1, 'c' => 1]; } }
\Joomla\CMS\Factory::$app = new class {
    public $input, $custom = [];
    public function __construct() { $this->input = $this; }
    public function get($name, $default = null, $type = '') { return $name === 'custom' ? $this->custom : $default; }
};
$code = 'public static $field_types = ["choice"], $extra_props = [];
    public function unserialize_array($v, $force_array = false, $force_value = false) { return is_array($v) ? $v : ($force_array ? ($force_value ? [$v] : []) : false); }
    ' . source_method('admin/helpers/fcfield/indexedfield.php', 'public function onBeforeSaveField(');
eval('class ManyFixture { protected static $valueIsArr = 1; ' . $code . '} class OneFixture { protected static $valueIsArr = 0; ' . $code . '}');
function save($post, $stored = null, $params = ['use_ingroup' => 1], $class = 'ManyFixture')
{
    $field = (object) ['field_type' => 'choice', 'name' => 'f', 'parameters' => new Params($params), 'value' => $stored];
    $file = $item = null;
    (new $class)->onBeforeSaveField($field, $post, $file, $item);
    return $post;
}
foreach ([['use_ingroup' => 1], ['allow_multiple' => 1]] as $params) {
    same('one option per row', save($v = ['a', 'b', 'c'], $v, $params), [['a'], ['b'], ['c']]);
    same('two options in the second row', save($v = ['a', ['b', 'c']], $v, $params), [['a'], ['b', 'c']]);
    same('two options in the first row', save($v = [['a', 'b'], 'c'], $v, $params), [['a', 'b'], ['c']]);
}
same('second row of a group is empty', save($v = [0 => 'a', 2 => 'c'], $v), [['a'], [], ['c']]);
same('second row of a group is empty, radio', save($v = [0 => 'a', 2 => 'c'], $v, ['use_ingroup' => 1], 'OneFixture'), ['a', null, 'c']);
// As before: the form posts arrays, a list of texts that is not the stored one is one row, no multiple rows
same('posted rows', save([['a', 'b'], ['c']], ['a']), [['a', 'b'], ['c']]);
same('a list of texts', save(['a', 'b'], ['c'], ['allow_multiple' => 1]), [['a', 'b']]);
same('one row only', save($v = ['a', 'b'], $v, []), ['a', 'b']);
echo "$checks choice row checks passed\n";
}
