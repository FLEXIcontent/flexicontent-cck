<?php
define('_JEXEC', 1);
// Unique fixture directory so the cleanup checks cannot touch other imports.
define('JPATH_ROOT', sys_get_temp_dir() . '/fc-csv-test-' . bin2hex(random_bytes(10)));
mkdir(JPATH_ROOT, 0700);
require dirname(__DIR__) . '/admin/helpers/importrows.php';

function verifyRows($condition, $message)
{
	if (!$condition) throw new RuntimeException($message);
}
function expectMissing($conf)
{
	try {
		FlexicontentImportRows::read($conf, 1, 1);
	} catch (RuntimeException $e) {
		return;
	}
	throw new RuntimeException('Expected an unavailable import');
}

// Run the system plugin's administrator guard against a session with either or both IDs.
function importKeepAlive($rows, $job)
{
	$session = new class($rows, $job) {
		public function __construct(private $rows, private $job) {}
		public function get($key, $default, $namespace) {
			verifyRows($namespace === 'flexicontent', 'Wrong session namespace');
			return ['csvimport_rows' => $this->rows, 'csvimport_job' => $this->job][$key] ?? $default;
		}
	};
	$app = new class { public function isClient($name) { return $name === 'administrator'; } };
	$source = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
	$start = strpos($source, '// A paused CSV import');
	$end = strpos($source, '// Clear categories cache', $start);
	verifyRows($start !== false && $end !== false, 'Missing CSV keepalive block');
	// The helper is already loaded from the source tree above.
	eval(str_replace("require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/importrows.php';", '', substr($source, $start, $end - $start)));
}

$dir = realpath(sys_get_temp_dir()) . '/fc-import-' . substr(hash('sha256', realpath(JPATH_ROOT)), 0, 24);
$size = (int) ($argv[1] ?? 5000);
$rows = [];
for ($i = 1; $i <= $size; ++$i) $rows[$i] = ['title' => ["line\n$i", "\0\xff"], 'custom' => ['a', 'b']];
$original = ['contents_parsed' => $rows];
$before = strlen(serialize($original));
$conf = $original;
try
{
	// A non-directory at the storage path should leave all rows in the session.
	touch($dir);
	verifyRows(!FlexicontentImportRows::save($conf) && $conf === $original, 'Fallback lost data');
	unlink($dir);

	if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')
		|| !function_exists('openssl_get_cipher_methods') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true))
	{
		verifyRows(!FlexicontentImportRows::save($conf) && $conf === $original, 'Missing encryption lost data');
		echo "OpenSSL unavailable, session fallback passed\n";
		return;
	}
	verifyRows(FlexicontentImportRows::save($conf), 'Could not prepare import');
	verifyRows(!isset($conf['contents_parsed']) && $conf['rows_count'] === $size, 'Unexpected session data');
	$path = $dir . '/' . $conf['rows_id'];
	if (PHP_OS_FAMILY !== 'Windows')
	{
		verifyRows((fileperms($path) & 0077) === 0 && (fileperms($dir) & 0077) === 0, 'Permissions');
	}
	verifyRows(!str_contains(file_get_contents($path), "line\n1"), 'Plaintext row in file');
	expectMissing(array_replace($conf, ['rows_key' => random_bytes(32)]));
	$missingKey = $conf;
	unset($missingKey['rows_key']);
	expectMissing($missingKey);
	touch($path, time() - 4 * 86400);
	clearstatcache();
	FlexicontentImportRows::keepAlive($conf['rows_id']);
	clearstatcache();
	verifyRows(filemtime($path) > time() - 60, 'Paused import not refreshed');
	verifyRows(FlexicontentImportRows::read($conf, 1, 200) === array_slice($rows, 0, 200, true), 'Preview differs');
	verifyRows(FlexicontentImportRows::read($conf, 1, $size) === $rows, 'Show all differs');
	for ($n = 1; $n <= $size; $n += 51)
	{
		$part = FlexicontentImportRows::read($conf, $n, min($n + 50, $size));
		verifyRows($part === array_slice($rows, $n - 1, 51, true), 'Resume failed');
	}
	$other = ['contents_parsed' => [1 => ['title'=>'independent']]];
	verifyRows(FlexicontentImportRows::save($other), 'Second import');
	$otherPath = $dir . '/' . $other['rows_id'];
	touch($otherPath, time() - 172800);
	$handle = fopen($otherPath, 'rb');
	flock($handle, LOCK_SH);
	$test = ['contents_parsed' => [2=>['bad sequence']]];
	verifyRows(!FlexicontentImportRows::save($test) && is_file($otherPath), 'Active import removed');
	fclose($handle);
	clearstatcache();
	verifyRows(!FlexicontentImportRows::save($test) && !is_file($otherPath), 'Abandoned import retained');
	verifyRows(is_file($path), 'Other import removed');
	// A prepares an import and pauses after row 200. B's next preparation runs cleanup.
	foreach (['file', 'session', 'fallback'] as $mode)
	{
		$job = FlexicontentImportRows::createJob();
		$checkpoint = $dir . '/' . $job . '.row';
		$paused = ['contents_parsed' => array_fill(1, 1000, ['title' => 'A'])];
		if ($mode === 'file') verifyRows(FlexicontentImportRows::save($paused), 'Prepare A');
		if ($mode === 'fallback')
		{
			// Force storage to decline the rows while the session retains them.
			$paused['contents_parsed'][1002] = ['title' => 'gap'];
			verifyRows(!FlexicontentImportRows::save($paused), 'Expected session fallback');
		}
		$rowsId = $paused['rows_id'] ?? null;
		FlexicontentImportRows::resumeJob($job);
		FlexicontentImportRows::markRow(200, true);
		verifyRows(FlexicontentImportRows::finishedRow($job) === 200, 'Pause A');
		touch($checkpoint, time() - 90000);
		if ($rowsId) touch($dir . '/' . $rowsId, time() - 90000);
		clearstatcache();
		importKeepAlive($rowsId, $job);
		$second = ['contents_parsed' => [1 => ['title' => 'B']]];
		verifyRows(FlexicontentImportRows::save($second, 900), 'Prepare B');
		clearstatcache();
		verifyRows(is_file($checkpoint) && filemtime($checkpoint) > time() - 60, "Lost paused $mode checkpoint");
		verifyRows(FlexicontentImportRows::resumeJob($job) === [200, 200], "Wrong $mode checkpoint");
		$next = $rowsId ? FlexicontentImportRows::read($paused, 201, 201) : $paused['contents_parsed'];
		verifyRows($next[201]['title'] === 'A', "Cannot continue $mode import");
		FlexicontentImportRows::removeJob($job);
		FlexicontentImportRows::remove($rowsId);
		FlexicontentImportRows::remove($second['rows_id']);
		importKeepAlive($rowsId, $job);
		clearstatcache();
		verifyRows(!file_exists($checkpoint), 'Refresh recreated a removed checkpoint');
	}

	$job = FlexicontentImportRows::createJob();
	$checkpoint = $dir . '/' . $job . '.row';
	$recent = time() - 120;
	touch($checkpoint, $recent);
	clearstatcache();
	importKeepAlive(null, $job);
	clearstatcache();
	verifyRows(filemtime($checkpoint) === $recent, 'Refreshed too soon');
	touch($checkpoint, time() - 90000);
	clearstatcache();
	$guard = fopen($dir . '/maintenance.lock', 'r+b');
	verifyRows(flock($guard, LOCK_SH), 'Simulate a refresh in progress');
	try
	{
		verifyRows(FlexicontentImportRows::resumeJob($job) === [0, 0], 'Refresh blocked batch start');
		FlexicontentImportRows::finishedRow($job);
		FlexicontentImportRows::save($test);
		clearstatcache();
		verifyRows(is_file($checkpoint), 'Cleanup ran during refresh');
		verifyRows(flock($guard, LOCK_EX), 'Simulate deletion');
		importKeepAlive(null, $job);
		clearstatcache();
		verifyRows(filemtime($checkpoint) < time() - 86400, 'Refresh ignored deletion lock');
	}
	finally
	{
		fclose($guard);
	}
	FlexicontentImportRows::save($test, 172800);
	clearstatcache();
	verifyRows(is_file($checkpoint), 'Longer session lifetime ignored');
	FlexicontentImportRows::save($test);
	clearstatcache();
	verifyRows(!is_file($checkpoint), 'Abandoned checkpoint retained');
	echo "Paused file and session imports, job locks and cleanup passed\n";

	$after = strlen(serialize($conf));
	echo "$size rows, serialized row state $before to $after bytes, file ", filesize($path), " bytes\n";
	$stream = fopen($path,'r+b');
	fwrite($stream, str_repeat('X', 32));
	fclose($stream);
	expectMissing($conf);
	file_put_contents($path, 'truncated');
	expectMissing($conf);
	FlexicontentImportRows::remove($conf['rows_id']);
	expectMissing($conf);
	echo "Preview, show all, resume across blocks, separate imports, fallback, keepalive, expiry, encryption, corrupt and missing files passed\n";
}
finally
{
	if (is_dir($dir))
	{
		foreach (glob($dir . '/*') as $file) unlink($file);
		rmdir($dir);
	}
	rmdir(JPATH_ROOT);
}
