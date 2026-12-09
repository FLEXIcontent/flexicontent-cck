<?php
/**
 * The task entry files (tasks/core.php, tasks/estorage.php) find the Joomla folder through tasks/defines.php, which stores an
 * absolute path. Runs their real start-up block inside temporary site folders: a site that was moved or copied to another folder
 * must use its own folder, a site that was not moved and an installation that links to the files must work as before.
 */
set_error_handler(static function ($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$repo = dirname(__DIR__);

// The entry files: repository path, folder inside a site, the Joomla folder (relative to the site) that they must find
$entries = [
	['site/tasks/core.php', 'components/com_flexicontent/tasks', ''],
	['site/tasks/estorage.php', 'components/com_flexicontent/tasks', ''],
	['admin/tasks/core.php', 'administrator/components/com_flexicontent/tasks', 'administrator'],
];

// The component writes defines.php in this form (admin/models/flexicontent.php)
$generator = file_get_contents($repo . '/admin/models/flexicontent.php');
foreach (['JPATH_SITE', 'JPATH_ADMINISTRATOR'] as $constant)
{
	if (strpos($generator, "'<?php'.\"\\n\".'define(\\'JPATH_BASE\\', \\''." . $constant . ".'\\');'.\"\\n\"") === false)
	{
		throw new RuntimeException('The component writes tasks/defines.php in another form now, review this test and the task entry files');
	}
}
$defines = static fn ($path) => "<?php\ndefine('JPATH_BASE', '" . $path . "');\n";

$tmp = rtrim(str_replace('\\', '/', realpath(sys_get_temp_dir())), '/') . '/fc-task-paths-' . getmypid();
$remove = static function ($path) use (&$remove) {
	if (is_link($path)) { @unlink($path) || @rmdir($path); return; }
	if (is_dir($path)) { foreach (array_diff(scandir($path), ['.', '..']) as $name) $remove($path . '/' . $name); @rmdir($path); return; }
	if (file_exists($path)) @unlink($path);
};
$remove($tmp);
register_shutdown_function(static function () use ($remove, $tmp) { $remove($tmp); });

$same = static function ($a, $b) {
	$a = str_replace('\\', '/', (string) $a); $b = str_replace('\\', '/', (string) $b);
	return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($a, $b) === 0 : $a === $b;
};

// Runs the start-up block of an entry file as that file and returns the JPATH_BASE that it defines
$run = static function ($file, $cwd) {
	$process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
	if (!is_resource($process)) throw new RuntimeException('Cannot start PHP');
	$out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	proc_close($process);
	if (!preg_match('/^BASE=\[(.*)\]$/', trim($out), $match)) throw new RuntimeException('Unexpected output of ' . $file . ': ' . $out);
	return $match[1];
};

$checks = 0; $linked = 0;
foreach ($entries as [$source, $folder, $base])
{
	$code = file_get_contents($repo . '/' . $source);
	if (!preg_match('/\Rif \(!defined\(\'JPATH_BASE\'\)\)\R\{.*?\R\}\R/s', $code, $block)) throw new RuntimeException($source . ': start-up block not found');
	$script = "<?php\n" . $block[0] . "\necho 'BASE=[' . JPATH_BASE . ']';\n";
	$name   = basename($source);
	$id     = str_replace(['/', '.'], '-', $source);

	// Makes a site folder with the entry file in it, returns [task folder, Joomla folder that the entry file must find]
	$site = static function ($label, $stored = null) use ($tmp, $id, $folder, $base, $name, $script) {
		$root = $tmp . '/' . $id . '/' . $label;
		mkdir($root . '/' . $folder, 0777, true);
		if ($base !== '') @mkdir($root . '/' . $base . '/includes', 0777, true);
		@mkdir($root . '/includes', 0777, true);
		file_put_contents($root . '/' . $folder . '/' . $name, $script);
		if ($stored !== null) file_put_contents($root . '/' . $folder . '/defines.php', $stored);
		return [$root . '/' . $folder, realpath($root . ($base !== '' ? '/' . $base : ''))];
	};

	$expect = static function ($what, $tasks, $want) use ($run, $same, $name, $source, $tmp, &$checks) {
		// A web request runs in the folder of the script, the command line in any folder
		foreach ([$tasks, $tmp] as $cwd)
		{
			$got = $run($tasks . '/' . $name, $cwd);
			if (!$same(realpath($got), $want)) throw new RuntimeException($source . ', ' . $what . ': the Joomla folder is ' . var_export($got, true) . ', expected ' . $want);
			++$checks;
		}
	};

	// A site that was not moved: defines.php names its own folder, in the form of the operating system
	[$tasks, $own] = $site('home');
	file_put_contents($tasks . '/defines.php', $defines($own));
	$expect('site that was not moved', $tasks, $own);

	// No defines.php yet (no back-end page was opened since the installation)
	[$tasks, $own] = $site('fresh');
	$expect('no defines.php', $tasks, $own);

	// Moved: defines.php still names the old folder, which does not exist any more
	[$tasks, $own] = $site('moved', $defines($tmp . '/' . $id . '/old-folder' . ($base !== '' ? '/' . $base : '')));
	$expect('moved site', $tasks, $own);

	// Copied: defines.php still names the folder of the original site, which exists and has the same files
	[, $original] = $site('original');
	[$tasks, $own] = $site('copy', $defines($original));
	$expect('copied site', $tasks, $own);

	// A defines.php that the component did not write is run as before
	[$tasks, $own] = $site('custom', "<?php\ndefine('JPATH_BASE', dirname(__DIR__, 3));\n");
	$expect('custom defines.php', $tasks, $own);

	// The files are linked from outside the Joomla folder: only defines.php knows the Joomla folder
	$shared = $tmp . '/' . $id . '/shared/' . basename(dirname($folder)) . '-files';
	mkdir($shared . '/tasks', 0777, true);
	[$tasks, $own] = $site('linked');
	$remove(dirname($tasks));
	if (@symlink($shared, dirname($tasks)))
	{
		file_put_contents($shared . '/tasks/' . $name, $script);
		file_put_contents($shared . '/tasks/defines.php', $defines($own));
		$expect('linked files', dirname($tasks) . '/tasks', $own);
		++$linked;
	}
}

if ($checks < 30) throw new RuntimeException('Only ' . $checks . ' checks ran');

echo 'PASS: the task entry files find the Joomla folder of a moved or copied site (' . $checks . ' checks' . ($linked ? '' : ', linked files not checked: no symlinks here') . ")\n";
