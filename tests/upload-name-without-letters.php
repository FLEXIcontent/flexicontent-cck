<?php
/**
 * Upload names of which no Latin letter or digit is left: without PHP's intl extension Joomla returns Chinese or Cyrillic
 * names unchanged. They must get a date as name, not lose their extension. Runs the real makeSafe(), no Joomla.
 */
namespace Joomla\CMS {
    class Factory {
        public static $transliterate;
        public static function getContainer() { return new class { public function get($name) { return new class {
            public function createLanguage($language, $debug) { return new class { public function transliterate($text) { return (Factory::$transliterate)($text); } }; }
        }; } }; }
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper { public static function getParams($name) { return new class { public function get($name, $default = null) { return 'en-GB'; } }; } }
}
namespace {
    use Joomla\CMS\Factory;

    error_reporting(E_ALL);
    date_default_timezone_set('UTC');
    $source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/site/classes/helpers/upload.php'));
    $code = '';
    foreach (array('makeSafe', 'getExt') as $name) {
        $start = strpos($source, 'static function ' . $name . '(');
        $code .= substr($source, $start, strpos($source, "\n\t}", $start) - $start + 3) . "\n";
    }
    eval('use Joomla\CMS\Language\LanguageFactoryInterface; class Upload { ' . $code . '}');

    $failures = array();
    $check = static function ($name, $expected, $message) use (&$failures) {
        $safe = preg_replace('/^\d{4}-\d\d-\d\d_\d\d\.\d\d\.\d\d/', 'DATE', Upload::makeSafe($name));
        if ($safe !== $expected) $failures[] = "$message: $name => $safe";
    };

    // Joomla without intl: the name stays as it is
    Factory::$transliterate = static function ($text) { return strtolower($text); };
    $check('報告.pdf', 'DATE.pdf', 'Chinese name');
    $check('отчет.pdf', 'DATE.pdf', 'Cyrillic name');
    $check('報告 - 月報.jpg', 'DATE.jpg', 'only signs are left');
    $check('報告 2026.pdf', '2026.pdf', 'digits are a name');
    $check('報告 pdf.pdf', 'pdf.pdf', 'letters are a name, also when they equal the extension');
    $check('Annual report.pdf', 'annual-report.pdf', 'Latin name');

    // With intl, or a language with own transliteration
    Factory::$transliterate = static function ($text) { return strtr($text, array('報告' => 'bao gao')); };
    $check('報告.pdf', 'bao-gao.pdf', 'transliterated name');

    // A transliteration that removes most of the name
    Factory::$transliterate = static function ($text) { return preg_replace('/[^a-z.]/', '', $text); };
    $check('報告.pdf', 'DATE.pdf', 'less than half of the name is left');

    if ($failures) { fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n"); exit(1); }
    echo "Upload names without letters: 8 checks passed\n";
}
