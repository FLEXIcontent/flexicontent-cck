<?php
// Search, suggestions and the content module filter by the exact language of the page, not by all its regions.
namespace Joomla\CMS {
    class Factory {
        public static $tag;
        public $input;
        function __construct() { $this->input = new class { function getWord() { return ''; } }; }
        static function getApplication() { return new self; }
        function getLanguage() { return $this; }
        function getTag() { return self::$tag; }
        function isClient($name) { return $name === 'site'; }
        function getLanguageFilter() { return true; }
    }
}
namespace {
    define('FLEXI_J16GE', true);
    define('FLEXI_FISH', false);
    class flexicontent_html {
        static function getUserCurrentLang($short = true) { $tag = \Joomla\CMS\Factory::$tag; return $short ? substr($tag, 0, 2) : $tag; }
    }
    class Pages {
        function Quote($text) { return "'" . $text . "'"; }
        function _getLanguageTag() { return \Joomla\CMS\Factory::$tag; }
        function where($code, $lang, $method_curlang) {
            $db = $this;
            $app = \Joomla\CMS\Factory::getApplication();
            $jinput = new class ($lang) { function __construct(public $lang) {} function get() { return $this->lang; } };
            $filter_lang = $filtercat = 1;
            $where = $andlang = $lang_where = '';
            eval($code);
            return $where . $andlang . $lang_where;
        }
    }
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE i (language TEXT, category TEXT)');
    foreach (['zh-TW', 'zh-CN', 'de-DE', '*'] as $language) $db->exec("INSERT INTO i VALUES ('$language', '*')");
    $db->exec("INSERT INTO i VALUES ('zh-TW', 'zh-CN')");

    $parts = [
        'plugins/search/flexiadvsearch/flexiadvsearch.php' => [["\$lang = ", "\n"], ["\$andlang = '';", '// Filter by currently']],
        'plugins/search/flexisearch/flexisearch.php' => [["\$cntLang = ", '// COMPONENT PARAMETERS'], ["\$andlang = '';", '// search articles']],
        'modules/mod_flexicontent/helper.php' => [["\$lang = flexicontent_html", '// Items of any language']],
        'site/tasks/core.php' => [["\$lang = \$jinput->get('lang'", '// [FIX 2'], ["\$lang_where = '';", "\$access_where = '';"]],
    ];
    $pages = new Pages;
    foreach (['zh-TW' => ['*', 'zh-TW'], 'zh-CN' => ['*', 'zh-CN'], 'de-DE' => ['*', 'de-DE'], 'fr-FR' => ['*']] as $tag => $own) {
        \Joomla\CMS\Factory::$tag = $tag;
        $exclude = array_values(array_diff(['*', 'de-DE', 'zh-CN', 'zh-TW'], array_diff($own, ['*'])));
        foreach ($parts as $file => $ranges) {
            $source = file_get_contents(dirname(__DIR__) . '/' . $file);
            $code = '';
            foreach ($ranges as [$from, $to]) {
                $start = strpos($source, $from);
                $end = strpos($source, $to, (int) $start);
                if (!$start || !$end) throw new RuntimeException("$file: missing $from");
                $code .= substr($source, $start, $end - $start) . "\n";
            }
            $tests = [[$tag, 2, $own]];
            if (strpos($file, 'helper.php')) $tests[] = [$tag, 1, $exclude];
            // A page that sends no language gets the words of all languages, as before
            if (strpos($file, 'core.php')) $tests[] = ['', 2, ['*', 'de-DE', 'zh-CN', 'zh-TW']];
            foreach ($tests as [$lang, $method, $expected]) {
                $where = $pages->where($code, $lang, $method);
                $where = str_replace(['ie.language', 'i.language', 'c.language', '"*"'], ['language', 'language', 'category', "'*'"], $where);
                $found = $db->query('SELECT DISTINCT language FROM i WHERE 1' . $where . ' ORDER BY language')->fetchAll(PDO::FETCH_COLUMN);
                if ($found !== $expected) throw new RuntimeException("$file, $tag: " . implode(', ', $found) . ' instead of ' . implode(', ', $expected));
            }
        }
    }
    echo "Exact language of search and module passed\n";
}
