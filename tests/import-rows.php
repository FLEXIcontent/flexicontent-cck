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
