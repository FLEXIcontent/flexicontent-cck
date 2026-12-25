<?php
/** The maximum length of field values is a number of characters: a cut inside a character is refused by the database. */
namespace Joomla\CMS\Filter {
    class InputFilter { public static function getInstance(...$x) { return new self; } public function clean($v, $type) { return strip_tags((string) $v); } }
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

eval('class flexicontent_html { ' . source_method('site/classes/helpers/html.php', 'static function dataFilter(') . '}');
$chinese = '台北市中正區重慶南路';
same('10 characters, limit 10', flexicontent_html::dataFilter($chinese, 10, 'STRING', 0), $chinese);
same('12 characters, limit 10', flexicontent_html::dataFilter($chinese . '一段', 10, 'STRING', 0), $chinese);
same('accents', flexicontent_html::dataFilter(str_repeat('é', 12), 10, 'STRING', 0), str_repeat('é', 10));
same('4 byte characters', flexicontent_html::dataFilter('😀😁abc', 4, 'STRING', 0), '😀😁ab');
same('ASCII', flexicontent_html::dataFilter('abcdefghijkl', 10, 'STRING', 0), 'abcdefghij');
same('no limit', flexicontent_html::dataFilter($chinese, 0, 'STRING', 0), $chinese);
same('a number', flexicontent_html::dataFilter(123456, 3, 'STRING', 0), '123');
foreach (['abc', '台北', ''] as $value) { same('always valid UTF-8', mb_check_encoding(flexicontent_html::dataFilter($value, 1, 'STRING', 0), 'UTF-8'), true); }

// Phone numbers cut their parts themselves
$method = source_method('plugins/flexicontent_fields/phonenumbers/phonenumbers.php', 'public function onBeforeSaveField(');
preg_match_all('~^\s*\$newpost\[\$new\]\[\'(?:phone[123]|cc)\'\].*$~m', $method, $lines);
same('lines of the phone parts', count($lines[0]), 4);
eval('function phone($v) { $new = 0; $phone1_maxlength = $phone2_maxlength = $phone3_maxlength = $cc_maxlength = 3; $newpost = []; ' . implode('', $lines[0]) . ' return $newpost[0]; }');
same('phone parts', phone(['phone1' => '分機一二', 'phone2' => '1234', 'phone3' => '', 'cc' => '+886']), ['phone1' => '分機一', 'phone2' => '123', 'phone3' => '', 'cc' => '+88']);
echo "$checks length checks passed\n";
}
