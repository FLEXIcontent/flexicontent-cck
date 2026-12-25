<?php
defined('_JEXEC') or die;

/**
 * Optional, site-local storage for prepared imports. Session data identifies the file
 * and indexes blocks so a retry can seek to its first row without replaying earlier rows.
 */
final class FlexicontentImportRows
{
	public const PREVIEW_LIMIT = 200;
	private const BLOCK_SIZE = 200;
	private const CIPHER = 'aes-256-gcm';
	private const IV_BYTES = 12;
	private const TAG_BYTES = 16;

	private static function directory()
	{
		$tmp = realpath(sys_get_temp_dir());
		$root = realpath(JPATH_ROOT);
		if (!$tmp || !$root || str_starts_with(strtolower($tmp . DIRECTORY_SEPARATOR), strtolower($root . DIRECTORY_SEPARATOR)))
		{
			return false;
		}

		$dir = $tmp . DIRECTORY_SEPARATOR . 'fc-import-' . substr(hash('sha256', $root), 0, 24);
		if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) return false;
		if (is_link($dir) || !is_readable($dir) || !is_writable($dir)) return false;
		// Windows ACLs are not represented by POSIX mode bits.
		if (PHP_OS_FAMILY !== 'Windows')
		{
			$mode = @fileperms($dir);
			if ($mode === false || ($mode & 0077) !== 0) return false;
			if (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid()) return false;
		}

		return $dir;
	}

	private static function path($id)
	{
		if (!is_string($id) || !preg_match('/^[a-f0-9]{40}$/D', $id)) return false;
		$dir = self::directory();
		if (!$dir) return false;
		$file = $dir . DIRECTORY_SEPARATOR . $id;
		return !is_link($file) && is_file($file) ? $file : false;
	}

	/** The open row file of the running import step */
	private static $job = null;

	private static function jobPath($id, &$privateDir = null)
	{
		if (!is_string($id) || !preg_match('/^[a-f0-9]{40}$/D', $id)) return false;
		$privateDir = self::directory();
		$dir = $privateDir;
		if (!$dir)
		{
			$dir = rtrim((string) \Joomla\CMS\Factory::getApplication()->get('tmp_path', JPATH_ROOT . '/tmp'), '/\\');
			if (!is_dir($dir) || !is_writable($dir)) return false;
		}
		$file = $dir . DIRECTORY_SEPARATOR . $id . '.row';
		return is_link($file) ? false : $file;
	}

	/** Create only at preparation time. A missing checkpoint on resume must never restart at row one. */
	public static function createJob(): string
	{
		$id = bin2hex(random_bytes(20));
		self::openJob($id, 'x+b');
		try
		{
			self::markRow(0, true);
		}
		catch (RuntimeException $e)
		{
			self::removeJob($id);
			throw $e;
		}
		self::$job = null;
		return $id;
	}

	private static function openJob($id, string $mode): void
	{
		self::$job = null;
		$file = self::jobPath($id);
		$stream = $file ? @fopen($file, $mode) : false;
		if (!$stream) throw new RuntimeException('Cannot open the import checkpoint');
		if (!@flock($stream, LOCK_EX | LOCK_NB, $busy))
		{
			fclose($stream);
			if ($busy) throw new RuntimeException('The previous import step is still running', 409);
			throw new RuntimeException('Cannot lock the import checkpoint');
		}
		self::$job = $stream;
	}

	/** Hold the lock throughout the batch. Only one row may be in progress. */
	public static function resumeJob($id): array
	{
		self::openJob($id, 'r+b');
		$text = @stream_get_contents(self::$job, 22);
		if (!is_string($text) || !preg_match('/^(\d{10}) (\d{10})$/D', $text, $m)
			|| !in_array((int) $m[1] - (int) $m[2], array(0, 1), true))
		{
			self::$job = null;
			throw new RuntimeException('Invalid import checkpoint');
		}
		return array((int) $m[1], (int) $m[2]);
	}

	/** Read progress under the same lock, never during a partial write. */
	public static function finishedRow($id): int
	{
		$rows = self::resumeJob($id);
		self::$job = null;
		return $rows[1];
	}

	public static function markRow(int $row, bool $finished): void
	{
		$record = sprintf('%010d %010d', $row, $finished ? $row : $row - 1);
		if (!self::$job || !@rewind(self::$job) || @fwrite(self::$job, $record) !== strlen($record)
			|| !@fflush(self::$job) || (function_exists('fsync') && !@fsync(self::$job)))
		{
			throw new RuntimeException('Cannot save the import checkpoint');
		}
	}

	public static function removeJob($id): void
	{
		if (self::$job)
		{
			fclose(self::$job);
			self::$job = null;
		}
		$file = self::jobPath($id, $dir);
		if (!$file || !is_file($file)) return;

		// Checkpoints in Joomla's fallback folder are never refreshed or pruned here.
		$lock = $dir ? self::maintenanceLock($dir, LOCK_EX) : null;
		if ($lock === false) return;
		@unlink($file);
		if ($lock) fclose($lock);
	}

	// A shared lock on the checkpoint itself would make a new import step report "busy".
	// Keep one stable lock file per site, outside the names recognised by prune().
	private static function maintenanceLock($dir, int $operation)
	{
		$path = $dir . DIRECTORY_SEPARATOR . 'maintenance.lock';
		$lock = is_link($path) ? false : @fopen($path, 'c+b');
		if (!$lock) return false;
		if (@flock($lock, $operation)) return $lock;
		fclose($lock);
		return false;
	}

	private static function keepJobAlive($id): void
	{
		$file = self::jobPath($id, $dir);
		if (!$file || !$dir || !is_file($file) || @filemtime($file) > time() - 900) return;

		$lock = self::maintenanceLock($dir, LOCK_SH | LOCK_NB);
		if (!$lock) return;
		// A deletion between the existence check and touch() would recreate an empty checkpoint.
		clearstatcache(true, $file);
		if (!is_link($file) && is_file($file) && @filemtime($file) <= time() - 900) @touch($file);
		fclose($lock);
	}

	// Existing Joomla administrator requests, including keepalive, protect a paused import.
	public static function keepAlive($id, $jobId = null): void
	{
		// Session-backed imports have a checkpoint even when they have no rows file.
		if ($jobId) self::keepJobAlive($jobId);
		$file = self::path($id);
		if (!$file || @filemtime($file) > time() - 900) return;
		$stream = @fopen($file, 'rb');
		if (!$stream) return;
		if (flock($stream, LOCK_SH))
		{
			clearstatcache(true, $file);
			if (is_file($file) && !is_link($file)) @touch($file);
		}
		fclose($stream);
	}

	// Runs only when preparing another file-backed import. Never prune an active reader.
	private static function prune($dir, $maxAge)
	{
		$cutoff = time() - max(86400, $maxAge);
		$directory = @opendir($dir);
		if (!$directory) return;

		while (($name = readdir($directory)) !== false)
		{
			if (!preg_match('/^[a-f0-9]{40}(\.row)?$/D', $name)) continue;
			$file = $dir . DIRECTORY_SEPARATOR . $name;
			if (is_link($file) || !is_file($file) || @filemtime($file) >= $cutoff) continue;
			$stream = @fopen($file, 'rb');
			if (!$stream) continue;
			if (flock($stream, LOCK_EX | LOCK_NB))
			{
				$lock = str_ends_with($name, '.row') ? self::maintenanceLock($dir, LOCK_EX | LOCK_NB) : null;
				if ($lock !== false && (fstat($stream)['mtime'] ?? PHP_INT_MAX) < $cutoff) @unlink($file);
				if ($lock) fclose($lock);
			}
			fclose($stream);
		}
		closedir($directory);
	}

	public static function save(array &$conf, int $sessionSeconds = 0): bool
	{
		if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')
			|| !function_exists('openssl_get_cipher_methods') || !in_array(self::CIPHER, openssl_get_cipher_methods(), true)) return false;
		$dir = self::directory();
		if (!$dir || empty($conf['contents_parsed'])) return false;
		self::prune($dir, $sessionSeconds);
		$id = bin2hex(random_bytes(20));
		$file = $dir . DIRECTORY_SEPARATOR . $id;
		$stream = @fopen($file, 'xb');
		if (!$stream) return false;

		$ok = false;
		try
		{
			if ((PHP_OS_FAMILY !== 'Windows' && !@chmod($file, 0600)) || !flock($stream, LOCK_EX)) return false;

			// Only the session holds the key. Bind each block to this file and position.
			$secret = random_bytes(32);
			$total = count($conf['contents_parsed']);
			$offsets = [0];
			$block = [];
			$n = 0;
			foreach ($conf['contents_parsed'] as $key => $row)
			{
				if ($key !== ++$n || !is_array($row)) return false;
				$block[$n] = $row;
				if ($n % self::BLOCK_SIZE && $n !== $total) continue;

				$iv = random_bytes(self::IV_BYTES);
				$aad = $id . ':' . (count($offsets) - 1);
				$data = openssl_encrypt(serialize($block), self::CIPHER, $secret, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_BYTES);
				if ($data === false || strlen($tag) !== self::TAG_BYTES) return false;
				$record = $iv . $tag . $data;
				if (@fwrite($stream, $record) !== strlen($record)) return false;
				$offsets[] = end($offsets) + strlen($record);
				$block = [];
			}
			if (!@fflush($stream)) return false;

			$conf['rows_id'] = $id;
			$conf['rows_key'] = $secret;
			$conf['rows_count'] = $total;
			$conf['rows_offsets'] = $offsets;
			unset($conf['contents_parsed']);
			$ok = true;
			return true;
		}
		finally
		{
			fclose($stream);
			if (!$ok) @unlink($file);
		}
	}

	// Validate the entire requested range before the controller attempts to import any of it.
	public static function read(array $conf, int $first, int $last): array
	{
		if (!function_exists('openssl_decrypt') || strlen($conf['rows_key'] ?? '') !== 32)
		{
			throw new RuntimeException('CSV data unavailable');
		}
		$file = self::path($conf['rows_id'] ?? null);
		$stream = $file ? @fopen($file, 'rb') : false;
		if (!$stream) throw new RuntimeException('CSV data unavailable');

		try
		{
			if (!flock($stream, LOCK_SH)) throw new RuntimeException('CSV data unavailable');
			$offsets = $conf['rows_offsets'];
			if ($first < 1 || $last > $conf['rows_count'] || $first > $last
				|| (fstat($stream)['size'] ?? -1) !== end($offsets))
			{
				throw new RuntimeException('Invalid CSV data range');
			}

			$rows = [];
			$index = intdiv($first - 1, self::BLOCK_SIZE);
			if (fseek($stream, $offsets[$index]) !== 0) throw new RuntimeException('CSV seek failed');
			for (; $index <= intdiv($last - 1, self::BLOCK_SIZE); ++$index)
			{
				$size = $offsets[$index + 1] - $offsets[$index];
				$record = stream_get_contents($stream, $size);
				if ($record === false || strlen($record) !== $size || $size <= self::IV_BYTES + self::TAG_BYTES)
				{
					throw new RuntimeException('Incomplete CSV block');
				}
				$iv = substr($record, 0, self::IV_BYTES);
				$tag = substr($record, self::IV_BYTES, self::TAG_BYTES);
				$data = openssl_decrypt(substr($record, self::IV_BYTES + self::TAG_BYTES), self::CIPHER,
					$conf['rows_key'], OPENSSL_RAW_DATA, $iv, $tag, $conf['rows_id'] . ':' . $index);
				if ($data === false) throw new RuntimeException('Invalid CSV block');
				$block = @unserialize($data, ['allowed_classes' => false]);
				$end = min($last, ($index + 1) * self::BLOCK_SIZE);
				for ($n = max($first, $index * self::BLOCK_SIZE + 1); $n <= $end; ++$n)
				{
					if (!is_array($block[$n] ?? null)) throw new RuntimeException('Missing CSV row');
					$rows[$n] = $block[$n];
				}
			}
			@touch($file);
			return $rows;
		}
		finally
		{
			fclose($stream);
		}
	}

	public static function remove($id): void
	{
		if ($file = self::path($id)) @unlink($file);
	}
}
