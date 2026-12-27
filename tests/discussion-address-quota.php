<?php
/** Quotas are independent per address and enforce a single allowance across concurrent workers. */
namespace Joomla\CMS {
	final class Factory {
		public static $app;
		public static function getApplication() { return self::$app; }
	}
}
namespace {
	use Joomla\CMS\Factory;

	define('_JEXEC', 1);
	define('JPATH_ROOT', dirname(__DIR__));
	require JPATH_ROOT . '/site/classes/helpers/security.php';

	function check($ok, $message)
	{
		if (!$ok) throw new RuntimeException($message);
	}

	if (($argv[1] ?? '') === '--quota-worker')
	{
		Factory::$app = new class($argv[2]) {
			public function __construct(private string $dir) {}
			public function get($name, $default = null) { return $name === 'tmp_path' ? $this->dir : 'test-only'; }
		};
		try
		{
			flexicontent_security::consumeAddressQuota('discussion-confirm', $argv[3], 3, 86400);
			exit(0);
		}
		catch (RuntimeException $e)
		{
			exit($e->getCode() === 429 ? 2 : 3);
		}
	}

	// Concurrent confirmation requests for the same normalized address share exactly three slots.
	$dir = sys_get_temp_dir() . '/fc-quota-' . bin2hex(random_bytes(10));
	if (!mkdir($dir, 0700)) throw new RuntimeException('Cannot prepare quota fixture');
	try
	{
		$workers = array();
		for ($i = 0; $i < 6; $i++)
		{
			$email = $i % 2 ? ' Ann@Example.test ' : 'ann@example.test';
			$workers[] = proc_open(array(PHP_BINARY, __FILE__, '--quota-worker', $dir, $email), array(), $pipes);
		}
		$codes = array_map('proc_close', $workers);
		sort($codes);
		check($codes === array(0, 0, 0, 2, 2, 2), 'concurrent requests share one normalized address quota');
	}
	finally
	{
		foreach (glob($dir . '/flexicontent-mail-*.php') as $file) unlink($file);
		rmdir($dir);
	}

	// Force independent keys into the same quota file, including entries beyond 4096 bytes.
	$bucket = new ReflectionMethod('flexicontent_security', 'consumeQuotaBucket');
	$path = tempnam(sys_get_temp_dir(), 'fc-quota-');
	try
	{
		for ($i = 0; $i < 64; $i++)
		{
			$bucket->invoke(null, $path, 1, 86400, str_pad((string) $i, 64, 'a'));
		}
		foreach (array(0, 63) as $i)
		{
			$blocked = false;
			try { $bucket->invoke(null, $path, 1, 86400, str_pad((string) $i, 64, 'a')); }
			catch (RuntimeException $e) { $blocked = $e->getCode() === 429; }
			check($blocked, 'each address retains its own quota in a shared file: ' . $i);
		}
	}
	finally { unlink($path); }

	echo "Address quota passed (3 checks)\n";
}
