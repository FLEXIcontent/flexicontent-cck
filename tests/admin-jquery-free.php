<?php
/**
 * The administrator code does not call jQuery: no direct jQuery(...) / jQuery.x / $(document) use, no request for the
 * jQuery framework, no jQuery-only plugin. Compatibility hooks that test for jQuery first (window.jQuery, typeof jQuery)
 * stay allowed, so old third-party plugins keep working on pages that load jQuery themselves.
 */
error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });
$root = dirname(__DIR__);
$fail = [];

/** Source without PHP comments; JavaScript comments in inline HTML and strings are removed too */
$code = static function (string $path): string {
    $source = file_get_contents($path);
    if (str_ends_with($path, '.php')) {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $out .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }
        $source = $out;
    }
    $source = preg_replace_callback('#/\*.*?\*/#s', static fn($m) => str_repeat("\n", substr_count($m[0], "\n")), $source);
    return preg_replace('#(?<![:\'"\\\\])//[^\n]*#', '', $source);
};

$files = [];
foreach (['admin'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $name = $file->getPathname();
        if (preg_match('#\.(php|js)$#', $name) && !str_ends_with($name, '.min.js')) $files[] = $name;
    }
}
$files[] = "$root/plugins/system/flexisystem/flexisystem.php";
foreach (glob("$root/plugins/flexicontent_fields/*/tmpl/field*.php") as $layout) $files[] = $layout;
foreach (glob("$root/plugins/flexicontent_fields/*/js/form.js") as $script) $files[] = $script;

$patterns = [
    'calls jQuery'               => '/(?<![\w.$\'"])jQuery\s*[(.]/',
    'passes jQuery as $'         => '/\(\s*jQuery\s*\)\s*;/',
    'uses $(document)'           => '/(?<![\w$])\$\(\s*document\s*\)/',
    'loads the jQuery framework' => '/jquery\.framework|loadJQuery\s*\(|loadFramework\(\s*[\'"](jQuery|touch-punch|bootstrap-toggle)[\'"]|useScript\(\s*[\'"]jquery/i',
    'loads a Joomla 3 jui file'  => '#[\'"]jui/|system/subform-repeatable\.js#',
];
foreach ($files as $path) {
    $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
    // The admin item view also renders the front-end item page, where the site rules apply
    $lines = explode("\n", $code($path));
    foreach ($lines as $n => $line) {
        if (str_contains($line, 'window.jQuery') || str_contains($line, 'typeof jQuery')) continue;   // guarded hook
        foreach ($patterns as $what => $re) {
            if (!preg_match($re, $line)) continue;
            if ($relative === 'admin/views/item/view.html.php' && str_contains($line, "loadFramework('jQuery')")) {
                // _displayItem() is the front-end item page: allowed only there
                $before = implode("\n", array_slice($lines, 0, $n));
                if (strrpos($before, 'function _displayItem') > strrpos($before, 'function _displayForm')) continue;
            }
            $fail[] = "$relative:" . ($n + 1) . " $what: " . trim($line);
        }
    }
}

// Pages and handlers fixed by this change
$parent = file_get_contents("$root/admin/helpers/fcfield/parentfield.php");
if (!str_contains($parent, "(this.closest(\\'.fc-xpended-btns\\'));")) $fail[] = 'Generic "Add value" button: native closest() expected';
$flexisystem = file_get_contents("$root/plugins/system/flexisystem/flexisystem.php");
if (preg_match("/loadFramework\('(jQuery|touch-punch)'\)/", $flexisystem)) $fail[] = 'Joomla article form still requests jQuery';

// jQuery plugins that no page loads: not shipped, and removed from updated sites
$installer = file_get_contents("$root/script.php");
foreach (['jquery.autogrow.js', 'jquery.pager.js', 'plupload-extend.js'] as $file) {
    if (is_file("$root/site/assets/js/$file")) $fail[] = "Unused jQuery script still shipped: site/assets/js/$file";
    if (!str_contains($installer, "'$file'")) $fail[] = "Updates do not remove assets/js/$file";
}

if ($fail) {
    fwrite(STDERR, implode("\n", $fail) . "\n");
    exit(1);
}
echo 'PASS: ' . count($files) . " administrator files have no direct jQuery use\n";
