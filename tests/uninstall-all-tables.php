<?php
/**
 * The uninstall file drops every table that the component's installer creates: a table that stays gives its rows to the
 * records of a later installation, which start at id 1 again.
 *
 *   php tests/uninstall-all-tables.php
 */
$root    = dirname(__DIR__);
$created = array();

foreach (array('admin/installation/install.mysql.utf8.sql', 'script.php') as $file)
{
	preg_match_all('~CREATE TABLE IF NOT EXISTS\s+`?#__(flexicontent_\w+)~', file_get_contents("$root/$file"), $match);
	$created = array_merge($created, $match[1]);
}

$sql = file_get_contents("$root/admin/installation/uninstall.mysql.utf8.sql");
preg_match_all('~#__(flexicontent_\w+)~', $sql, $match);
$missing = array_diff(array_unique($created), $match[1]);

if (count($created) < 30 || $missing)
{
	fwrite(STDERR, 'FAILED: ' . count($created) . ' tables found, not dropped: ' . implode(', ', $missing) . "\n");
	exit(1);
}

// One statement with a comma between all names
if (!preg_match('~^\s*DROP TABLE IF EXISTS\s+(`#__flexicontent_\w+`,\s*)+`#__flexicontent_\w+`;\s*$~D', $sql) || count($match[1]) !== count(array_unique($match[1])))
{
	fwrite(STDERR, "FAILED: the uninstall file is not one valid DROP statement\n");
	exit(1);
}

echo 'uninstall-all-tables: ' . count(array_unique($created)) . " tables are dropped\n";
