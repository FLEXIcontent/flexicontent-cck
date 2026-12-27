<?php
// The text filter of the Tags and Favourites pages follows the search settings of category lists.
class flexicontent_db {
    public static $search;
    static function getViewableTextFieldsScope() { return null; }
    static function getQuotedSearchTerms($text, $phrase) { return str_contains($text, '"') ? [$text] : null; }
    static function getBooleanSearchWords($words) { return $words; }
    static function useLikeSearch($likeAny, $text) { return $likeAny && !preg_match('/[a-z]/', $text); }
    static function getLikeSearchCondition($column, $text, $phrase) { self::$search = ['like', $phrase, $text]; return 'LIKE'; }
    static function getQuotedFulltextCondition($column, $terms, $phrase) { self::$search = ['quoted', $phrase, $terms[0]]; return 'QUOTED'; }
    static function getFulltextSearch($phrase, $text) {
        self::$search = ['index', $phrase, $text];
        return ['match' => 'INDEX', 'terms' => [], 'stopwords' => [], 'skippedwords' => [], 'prefixwords' => []];
    }
}
class Values {
    public $values;
    function __construct($values) { $this->values = $values; }
    function get($name, $default = null) { return $this->values[$name] ?? $default; }
    function getWord($name, $default = '') { return preg_replace('/[^A-Z_]/i', '', $this->get($name, $default)); }
    function set($name, $value) {}
}
class TextFilterCase {
    public $_params;
    function run($code, $text, $jinput) { $where = ''; return eval($code); }
}
$cases = [
    'nothing set: all words' => ['garden bench', [], [], ['index', 'all', 'garden bench'], 'INDEX'],
    'the setting is used' => ['garden bench', ['default_searchphrase' => 'any'], [], ['index', 'any', 'garden bench'], 'INDEX'],
    'exact as setting' => ['garden bench', ['default_searchphrase' => 'exact'], [], ['index', 'exact', 'garden bench'], 'INDEX'],
    'the visitor chooses' => ['garden bench', ['default_searchphrase' => 'any'], ['p' => 'exact'], ['index', 'exact', 'garden bench'], 'INDEX'],
    'long name of the choice' => ['garden bench', [], ['searchphrase' => 'any', 'p' => 'exact'], ['index', 'any', 'garden bench'], 'INDEX'],
    'phrase in quotes' => ['"garden bench"', [], [], ['quoted', 'all', '"garden bench"'], 'QUOTED'],
    'text without spaces, setting on' => ["\u{53F0}\u{5317}", ['filter_word_like_any' => 1, 'add_search_prefix' => 1], [], ['like', 'all', "\u{53F0}\u{5317}"], 'LIKE'],
    'text without spaces, setting off' => ["\u{53F0}\u{5317}", [], [], ['index', 'all', "\u{53F0}\u{5317}"], 'INDEX'],
];
foreach (['tags', 'favourites'] as $view) {
    $source = file_get_contents(dirname(__DIR__) . "/site/models/$view.php");
    $start = strpos($source, '// Check for LIKE %word% search');
    $end = strpos($source, 'return $where;', $start) + strlen('return $where;');
    foreach ($cases as $name => [$text, $params, $request, $expected, $where]) {
        $model = new TextFilterCase;
        $model->_params = new Values($params);
        $result = $model->run(substr($source, $start, $end - $start), $text, new Values($request));
        if (flexicontent_db::$search !== $expected || $result !== " AND $where") {
            throw new RuntimeException("$view, $name: " . json_encode([flexicontent_db::$search, $result], JSON_UNESCAPED_UNICODE));
        }
    }
}
echo "Text filter of tags and favourites passed\n";
