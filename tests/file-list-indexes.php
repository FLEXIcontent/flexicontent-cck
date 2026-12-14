<?php
/**
 * The lookup indexes of the files table, in a disposable Joomla installation with FLEXIcontent installed:
 *
 *   check  the table has an index that starts with the uploader (and holds the size), with the extension, with the file name
 *   drop   remove them, to have the table of a site that was installed before these indexes existed
 *
 * A new site gets them from the install SQL. An existing site gets them from the installer: drop, install the
 * package again, check.
 */
$mode = $argv[2] ?? '';

if (PHP_SAPI !== 'cli' || !in_array($mode, array('check', 'drop'), true) || !is_file(($argv[1] ?? '') . '/configuration.php'))
{
	throw new RuntimeException('Usage: php file-list-indexes.php DISPOSABLE_JOOMLA_ROOT check|drop');
}

require $argv[1] . '/configuration.php';
$config = new JConfig;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$host = explode(':', $config->host, 2);
$link = new mysqli($host[0] === 'localhost' ? '127.0.0.1' : $host[0], $config->user, $config->password, $config->db, (int) ($host[1] ?? 3306));
$table = '`' . $config->dbprefix . 'flexicontent_files`';

$indexes = function () use ($link, $table) {
	$indexes = array();

	foreach ($link->query('SHOW INDEX FROM ' . $table)->fetch_all(MYSQLI_ASSOC) as $index)
	{
		$indexes[$index['Key_name']][(int) $index['Seq_in_index']] = $index['Column_name'];
	}

	return $indexes;
};

// The columns that the lists of files and of authors look up: [first column of the index, the columns it must hold]
$wanted = array(
	array('uploaded_by', array('uploaded_by', 'size')),
	array('ext', array('ext')),
	array('filename', array('filename')),
);

if ($mode === 'drop')
{
	foreach ($indexes() as $name => $columns)
	{
		if ($name !== 'PRIMARY' && in_array($columns[1], array_column($wanted, 0), true))
		{
			$link->query('ALTER TABLE ' . $table . ' DROP INDEX `' . $name . '`');
		}
	}
}

$found = array();

foreach ($indexes() as $name => $columns)
{
	$found[$columns[1]][] = array_values($columns);
}

foreach ($wanted as list($first, $columns))
{
	$has = false;

	foreach ($found[$first] ?? array() as $index_columns)
	{
		$has = $has || array_slice($index_columns, 0, count($columns)) === $columns;
	}

	if ($has !== ($mode === 'check'))
	{
		throw new RuntimeException($mode === 'check'
			? 'The files table has no index on (' . implode(', ', $columns) . ')'
			: 'Could not remove the index on ' . $first);
	}
}

// One index per lookup: installing again must not add a second one
if ($mode === 'check')
{
	foreach ($wanted as list($first))
	{
		if (count($found[$first]) !== 1)
		{
			throw new RuntimeException('The files table has ' . count($found[$first]) . ' indexes that start with ' . $first);
		}
	}
}

echo 'PASS: file list indexes (' . $mode . ")\n";
