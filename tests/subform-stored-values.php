<?php
/** Subform field: stored values that are given back survive, a value that is not valid stops the save. */
namespace Joomla\CMS {
    class Factory { public static $app; public static function getApplication() { return self::$app; } }
}
namespace {
use Joomla\CMS\Factory;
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

class Text { public static function sprintf($key, ...$x) { return $key; } }
class Params { public function __construct(private $v) {} public function get($k, $d = null) { return $this->v[$k] ?? $d; } }
Factory::$app = new class {
    public $task = 'apply', $messages = [];
    public function getInput() { return $this; }
    public function getCmd($name, $default = '') { return $this->task; }
    public function enqueueMessage($text, $type) { $this->messages[] = $text; }
};
// The rows have a mail that must contain "@", unknown names are filtered
class RowForm { public function validate($v) { return ($v['mail'] ?? '') === '' || strpos($v['mail'], '@') !== false; } public function getErrors() { return [new RuntimeException('mail')]; } }
class RowField
{
    public function __construct(private $multiple) {}
    public function loadSubForm() { return new RowForm; }
    private function row($v) { return array_intersect_key((array) $v, ['name' => 1, 'mail' => 1]); }
    public function filter($value) { return $this->multiple ? array_map([$this, 'row'], $value) : $this->row($value); }
}
eval('use Joomla\CMS\Factory; class SubformFixture { public static $field_types = ["subform"];
    protected function createSubformField($field, $post) { return new RowField((int) $field->parameters->get("allow_multiple", 0)); }
    ' . source_method('plugins/flexicontent_fields/subform/subform.php', 'public function onBeforeSaveField(') . '}');
function save($post, $multiple, $stored = null)
{
    $field = (object) ['field_type' => 'subform', 'label' => 'Rows', 'parameters' => new Params(['allow_multiple' => $multiple]), 'value' => $stored];
    $file = $item = null;
    return (new SubformFixture)->onBeforeSaveField($field, $post, $file, $item) === false ? 'refused' : $post;
}
$a = '{"name":"one","mail":"a@example.org"}'; $b = '{"name":"two","mail":""}'; $odd = '{"name":"old","mail":"no mail"}';
foreach ([0, 1] as $multiple) {
    same('stored value', save([$a], $multiple, [$a]), [$a]);
    same('stored value that is not valid now', save([$odd], $multiple, [$odd]), [$odd]);
    same('JSON text of a CSV file', save([$b], $multiple), [$b]);
    same('nothing posted', save([], $multiple, [$a]), []);
    same('wrong value', save($multiple ? [['name' => 'x', 'mail' => 'wrong']] : ['name' => 'x', 'mail' => 'wrong'], $multiple, [$a]), 'refused');
}
same('stored values', save([$a, $b], 1, [$a, $b]), [$a, $b]);
same('typed value', save(['name' => 'one', 'mail' => 'a@example.org', 'other' => 'x'], 0, [$b]), [$a]);
same('typed values', save(['v0' => ['name' => 'one', 'mail' => 'a@example.org'], 'v1' => ['name' => 'two', 'mail' => '', 'other' => 'x']], 1), [$a, $b]);
Factory::$app->task = 'importcsv';
same('CSV import leaves out the wrong value only', save([$odd, $a], 1), [$a]);
echo "$checks subform value checks passed\n";
}
