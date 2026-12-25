<?php
/** Web link field: an address without protocol (//host/path) stays as it is, on a site in the root of its domain too. */
namespace Joomla\CMS\Uri {
    class Uri { public static $path = ''; public static function root($pathonly = false) { return $pathonly ? self::$path : 'https://www.example.com' . self::$path . '/'; } }
}
namespace {
use Joomla\CMS\Uri\Uri;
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

// The part of the save handler that makes the address absolute or relative
$method = source_method('plugins/flexicontent_fields/weblink/weblink.php', 'public function onBeforeSaveField(');
$start  = strpos($method, '$Abs_Path = ');
$end    = strpos($method, '// Skip empty value', $start);
if ($start === false || $end === false) { throw new RuntimeException('The code of the address is missing'); }
eval('function address($link, $force_absolute) { ' . substr($method, $start, $end - $start) . ' return $link; }');

foreach (['', '/shop'] as Uri::$path) {
    $root = 'https://www.example.com' . Uri::$path . '/';
    foreach ([true, false] as $absolute) {
        same('other host', address('//cdn.example.org/a.pdf', $absolute), '//cdn.example.org/a.pdf');
        same('saved a second time', address(address('//www.example.com/a', $absolute), $absolute), '//www.example.com/a');
        same('full address of an other site', address('https://example.org/a', $absolute), 'https://example.org/a');
        same('path on this site', address(Uri::$path . '/a/b', $absolute), $absolute ? $root . 'a/b' : 'a/b');
        same('full address on this site', address($root . 'a/b', $absolute), $absolute ? $root . 'a/b' : 'a/b');
    }
}
echo "$checks web link checks passed\n";
}
