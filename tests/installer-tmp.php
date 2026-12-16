<?php
define('FLEXI_J40GE', true);
$root = dirname(__DIR__);
$schema = file_get_contents($root . '/admin/installation/install.mysql.utf8.sql');
function definitions($sql) {
    preg_match('/`#__flexicontent_items_tmp`\s*\((.*?)\)\s*ENGINE/s', $sql, $match);
    preg_match_all('/^\s*(?:`(\w+)`|((?:FULLTEXT |PRIMARY )?KEY .*?)),?\s*$/m', $match[1], $keys);
    preg_match_all('/^\s*`(\w+)`/m', $match[1], $columns);
    return [$columns[1], $keys[2]];
}
foreach (['script.php', 'admin/script.php'] as $file) {
    $src = file_get_contents($root . '/' . $file);
    $start = strpos($src, 'if ( !$content_cache_tbl_exists )');
    $block = substr($src, $start, strpos($src, '$upgrade_count', $start) - $start);
    $tbl_fields = ['#__flexicontent_items_tmp' => ['is_uptodate' => 1]];
    foreach ([false, true] as $content_cache_tbl_exists) {
        $queries = [];
        eval($block);
        if (!$content_cache_tbl_exists && definitions($queries[0]) !== definitions($schema)) {
            throw new RuntimeException("Rebuilt columns or indexes differ in $file");
        }
        if ($content_cache_tbl_exists && !str_contains($queries[0], 'DROP `is_uptodate`')) {
            throw new RuntimeException("Stray column retained in $file");
        }
    }
}
