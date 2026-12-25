<?php
/**
 * The rows of a CSV import that were started and finished are known after the server has stopped PHP in the middle of a row,
 * when the session was not stored, and a step that still runs does not import together with the next one.
 *
 * Run: php tests/import-interrupted-row.php
 */
define('_JEXEC', 1);
$worker = ($argv[1] ?? '') === 'worker';
define('JPATH_ROOT', $worker ? $argv[2] : sys_get_temp_dir() . '/fc-csv-row-' . bin2hex(random_bytes(10)));
if (!$worker) mkdir(JPATH_ROOT, 0700);
require dirname(__DIR__) . '/admin/helpers/importrows.php';

if ($worker)
{
	// Rows 1 and 2 are finished, the server stops PHP inside row 3
	FlexicontentImportRows::resumeJob($argv[3]);
	foreach (array(1, 2) as $row) { FlexicontentImportRows::markRow($row, false); FlexicontentImportRows::markRow($row, true); }
	FlexicontentImportRows::markRow(3, false);
	if (in_array('sqlite', PDO::getAvailableDrivers(), true))
	{
		$db = new PDO('sqlite:' . JPATH_ROOT . '/items.sqlite');
		$db->exec('CREATE TABLE items (rownum INTEGER PRIMARY KEY)');
		$db->beginTransaction();
		$db->exec('INSERT INTO items VALUES (3)');
		$db->commit();
	}
	echo "ready\n";
	sleep(30);
	exit;
}

$same = static function ($expected, $actual, $label) use (&$checks) {
	if ($expected !== $actual) throw new RuntimeException($label . ': ' . var_export($actual, true));
	$checks++;
};
$id = FlexicontentImportRows::createJob();
$refused = static function ($action, $label) use ($same) {
	try { $action(); $blocked = false; }
	catch (RuntimeException $e) { $blocked = true; }
	$same(true, $blocked, $label);
};
$dir = realpath(sys_get_temp_dir()) . '/fc-import-' . substr(hash('sha256', realpath(JPATH_ROOT)), 0, 24);

try
{
	$same(0, FlexicontentImportRows::finishedRow($id), 'Nothing is known before the import starts');
	$cmd = array(PHP_BINARY);
	if (in_array('--load-sqlite', $argv, true)) array_push($cmd, '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=pdo_sqlite');
	$process = proc_open(array_merge($cmd, array(__FILE__, 'worker', JPATH_ROOT, $id)), array(1 => array('pipe', 'w')), $pipes);
	$same("ready\n", fgets($pipes[1]), 'The first step runs');

	// A keepalive request during the running step must neither wait for nor release its lock.
	touch($dir . '/' . $id . '.row', time() - 1800);
	clearstatcache();
	$before = microtime(true);
	FlexicontentImportRows::keepAlive(null, $id);
	$same(true, microtime(true) - $before < 5, 'Keepalive did not wait for the running batch');

	try { FlexicontentImportRows::resumeJob($id); $busy = false; }
	catch (RuntimeException $e) { $busy = true; }
	$same(true, $busy, 'A second step is refused while the first one runs');

	proc_terminate($process, 9);
	proc_close($process);

	if (in_array('--load-sqlite', $argv, true) && !is_file(JPATH_ROOT . '/items.sqlite'))
	{
		throw new RuntimeException('The worker did not exercise the SQLite commit');
	}
	if (is_file(JPATH_ROOT . '/items.sqlite'))
	{
		$db = new PDO('sqlite:' . JPATH_ROOT . '/items.sqlite');
		$same(3, (int) $db->query('SELECT rownum FROM items')->fetchColumn(), 'The last item committed before worker termination');
		$db = null;
	}
	$same(2, FlexicontentImportRows::finishedRow($id), 'The progress after the stop');
	$same(array(3, 2), FlexicontentImportRows::resumeJob($id), 'Row 3 was started, row 2 is finished');
	FlexicontentImportRows::markRow(3, true);
	$same(array(3, 3), FlexicontentImportRows::resumeJob($id), 'The interrupted row is not started again');
	$refused(fn() => FlexicontentImportRows::resumeJob('../' . $id), 'Invalid job id');
	$refused(fn() => FlexicontentImportRows::markRow(4, false), 'Cannot store without a checkpoint');
	$path = $dir . '/' . $id . '.row';
	$job = new ReflectionProperty(FlexicontentImportRows::class, 'job');
	$job->setValue(null, fopen($path, 'rb'));
	$refused(fn() => FlexicontentImportRows::markRow(4, false), 'Read-only checkpoint rejects writes');
	$job->setValue(null, null);
	foreach (array('', '0000000004', '0000000004 0000000001') as $broken)
	{
		file_put_contents($path, $broken);
		$refused(fn() => FlexicontentImportRows::resumeJob($id), 'Broken progress never restarts at zero');
		$refused(fn() => FlexicontentImportRows::finishedRow($id), 'Broken progress never reports success');
	}
	FlexicontentImportRows::removeJob($id);
	$refused(fn() => FlexicontentImportRows::resumeJob($id), 'Cannot recreate a missing checkpoint');
	$same(false, is_file($dir . '/' . $id . '.row'), 'The file is removed with the import');
}
finally
{
	@unlink($dir . '/' . $id . '.row');
	@unlink($dir . '/maintenance.lock');
	@rmdir($dir);
	@unlink(JPATH_ROOT . '/items.sqlite');
	rmdir(JPATH_ROOT);
}

echo "CSV import interrupted row passed ($checks checks)\n";
