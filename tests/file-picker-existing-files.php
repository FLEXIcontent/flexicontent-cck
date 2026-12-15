<?php
/**
 * FlexicontentModelFilemanager::_getExistingFiles(): which of the file names that the values of an image field hold
 * exist in the folder of the field. The file picker of the field asks this for every name (90.000 on a large site).
 *
 * The method lists the folder once instead of asking the file system about every name. Its answer must be that of
 * file_exists() for every name: other case, paths, odd characters, names that only the file system can judge.
 * The checks run on the real file system, and again as on a file system that ignores the case of names.
 */
namespace FcExistingFilesTest {
	final class Disk
	{
		public static $asked = 0;
		public static $opened = 0;
		public static $read = 0;
		public static $entry = null;
		public static $ignore_case = false;

		// file_exists(), on request as a file system that ignores the case of the last part of a path answers
		public static function exists($path)
		{
			if (\file_exists($path))
			{
				return true;
			}

			if (!self::$ignore_case || !\is_dir(\dirname($path)))
			{
				return false;
			}

			foreach (\scandir(\dirname($path)) as $name)
			{
				if (\strtolower($name) === \strtolower(\basename($path)))
				{
					return true;
				}
			}

			return false;
		}
	}

	// What the method asks from the file system, counted
	function file_exists($path) { Disk::$asked++; return Disk::exists($path); }
	function opendir($path) { Disk::$opened++; return \opendir($path); }
	function readdir($handle)
	{
		$offset = Disk::$read++;
		return Disk::$entry ? (Disk::$entry)($offset) : \readdir($handle);
	}
}

namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		// Not what the model silences with @
		if (!(error_reporting() & $severity))
		{
			return false;
		}

		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	use FcExistingFilesTest\Disk;

	$checks = 0;
	$same = function ($expected, $actual, $what) use (&$checks) {
		if ($expected !== $actual)
		{
			throw new RuntimeException($what . ': ' . json_encode(array('expected' => $expected, 'actual' => $actual), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
		}

		$checks++;
	};

	$method_source = function ($source, $name) {
		$start = strpos($source, 'function ' . $name . '(');

		if ($start === false)
		{
			throw new RuntimeException('method not found: ' . $name);
		}

		$method = '';
		$depth  = 0;
		$opened = false;

		foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
		{
			if (is_array($token) && $token[0] === T_OPEN_TAG) continue;

			$method .= is_array($token) ? $token[1] : $token;

			if ($token === '{') { ++$depth; $opened = true; }
			if ($token === '}' && --$depth === 0 && $opened) break;
		}

		return $method . "\n";
	};

	// The two methods as they are in the model, in a namespace whose file functions count the calls
	$model_source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/models/filemanager.php'));

	eval('namespace FcExistingFilesTest; final class Model {'
		. ' public function existing($path, $filenames) { return $this->_getExistingFiles($path, $filenames); }'
		. ' public function listing($path, &$matches) { return $this->_listFolder($path, $matches); }'
		. ' protected ' . $method_source($model_source, '_getExistingFiles')
		. ' protected ' . $method_source($model_source, '_listFolder')
		. '}');
	$model = new FcExistingFilesTest\Model;

	// The caller keeps the names that exist, as the loop did before: one question to the file system per name
	$one_by_one = function ($path, $filenames) {
		$existing = array();

		foreach ($filenames as $filename)
		{
			if (!$filename) continue;

			if (Disk::exists($path . $filename))
			{
				$existing[] = $filename;
			}
		}

		return $existing;
	};

	$reset = function () {
		Disk::$asked = Disk::$opened = Disk::$read = 0;
		Disk::$entry = null;
	};

	$folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fc-existing-files-' . bin2hex(random_bytes(6));
	$path   = $folder . DIRECTORY_SEPARATOR;
	mkdir($folder);
	mkdir($path . 'sub');
	$created = array();
	$create  = function ($name) use ($path, &$created) {
		if (file_put_contents($path . $name, 'x') !== 1)
		{
			throw new RuntimeException('can not create ' . $name);
		}

		$created[] = $name;
	};

	try
	{
		/**
		 * 1. A folder of 320 files, and names of every kind
		 */
		$on_disk = array('Photo.JPG', 'UPPER.PNG', 'lower.png', 'Mixed-Case_Name.WebP', '123', '0123.jpg', 'x.tar.gz', '-dash.jpg', '_under.jpg', 'no-extension', 'a b.jpg', "e\u{0301}te\u{0301}.jpg", 'sub/in.jpg');

		for ($n = 0; $n < 300; $n++)
		{
			$on_disk[] = sprintf($n % 3 ? 'img-%03d.jpg' : 'IMG-%03d.JPG', $n);
		}

		array_map($create, $on_disk);

		// The files with a name of the characters that an uploaded file gets
		$exact = array_values(array_filter($on_disk, function ($name) { return (bool) preg_match('/^[A-Za-z0-9._-]+$/', $name); }));
		$same(310, count($exact), 'files with a plain name');

		// Their names, the same in another case, names that are not there
		$plain = $exact;

		foreach ($exact as $name)
		{
			$plain[] = strtolower($name);
			$plain[] = strtoupper($name);
			$plain[] = 'missing-' . $name;
		}

		$plain = array_merge($plain, array('1234', '0123', 'photo.jpg', 'PHOTO.jpg', 'Photo.jpeg', 'Photo', 'JPG', 'img-001', 'img-001.jpg.bak', 'sub', 'SUB'));

		// Names that the listing can not judge: only the file system knows what they reach
		$odd = array(
			'sub/in.jpg', 'sub/missing.jpg', 'sub\\in.jpg', './Photo.JPG', '../' . basename($folder) . '/Photo.JPG', '/Photo.JPG', '.', '..',
			'Photo.JPG.', 'missing.', 'Photo.JPG ', ' Photo.JPG', "Photo.JPG\n", 'Photo.JPG::$DATA', 'PHOTO~1.JPG', 'Photo.JPG?', 'Phot*.JPG', 'Photo.JPG%00',
			'nul', 'NUL', 'nul.jpg', 'con', 'CON.png', 'aux', 'prn.txt', 'com1', 'COM9.jpg', 'lpt1', 'lpt5.gif',
			'a b.jpg', 'A B.JPG', 'missing a b.jpg', "e\u{0301}te\u{0301}.jpg", "E\u{0301}TE\u{0301}.JPG", "\u{00e9}t\u{00e9}.jpg", '東京.jpg',
		);

		// Values that are not a name: skipped, as before
		$empty = array('', null, false, 0, '0');

		$names = array_merge($plain, $odd, $empty);
		$same(true, count($names) > 1200, 'more names than the folder is listed for');

		foreach (array(false, true) as $ignore_case)
		{
			Disk::$ignore_case = $ignore_case;
			$mode = $ignore_case ? 'a file system that ignores case' : 'the file system of this machine';

			$expected = $one_by_one($path, $names);
			$reset();
			$actual = $model->existing($path, $names);

			$same($expected, $actual, 'the names that exist, as file_exists() answers for each, on ' . $mode);
			$same(1, Disk::$opened, 'the folder is listed once, on ' . $mode);
			$same(true, Disk::$asked <= count($odd) + 1, 'the file system is asked only about the names that the listing can not judge (and once about case), on ' . $mode . ': ' . Disk::$asked);
			$same(true, in_array('Photo.JPG', $actual, true) && in_array('123', $actual, true) && in_array('sub/in.jpg', $actual, true) && in_array('sub', $actual, true), 'a file, a file with a number as name, a file in a folder and a folder exist, on ' . $mode);
			$same(false, in_array('missing-Photo.JPG', $actual, true) || in_array('1234', $actual, true) || in_array('img-001', $actual, true), 'a name that is not in the folder does not exist, on ' . $mode);

			// The same names in another order, and each name twice
			$shuffled = array_merge(array_reverse($names), $names);
			$same($one_by_one($path, $shuffled), $model->existing($path, $shuffled), 'the same names reversed and twice, on ' . $mode);

			// Only names that are in the folder: no question about case is needed
			$reset();
			$same($one_by_one($path, array_slice($on_disk, 0, 12)), $model->existing($path, array_slice($on_disk, 0, 12)), 'a few names, on ' . $mode);
			$same(array(0, 12), array(Disk::$opened, Disk::$asked), 'a few names: one question per name, no listing, on ' . $mode);

			$reset();
			$same($exact, $model->existing($path, $exact), 'the files of the folder by their own names, on ' . $mode);
			$same(array(1, 0), array(Disk::$opened, Disk::$asked), 'names that are all in the listing: no question to the file system, on ' . $mode);
		}

		Disk::$ignore_case = false;

		// On a file system that ignores case the file is found under its name in another case; on one that does not, it is not
		$ignores = \file_exists($path . 'photo.jpg');
		$same($ignores, in_array('photo.jpg', $model->existing($path, $names), true), 'a name in another case: found only where the file system ignores case');
		Disk::$ignore_case = true;
		$same(true, in_array('photo.jpg', $model->existing($path, $names), true) && in_array('IMG-001.JPG', $model->existing($path, $names), true), 'a name in another case: found where the file system ignores case');
		Disk::$ignore_case = false;

		/**
		 * 2. The listing of a folder
		 */
		$reset();
		$matches = array('photo.jpg' => false, '123' => false, 'sub' => false, 'missing.jpg' => false);
		Disk::$entry = static fn($i) => array('unrelated.jpg', 'Photo.JPG', '123', 'sub')[$i] ?? false;
		$same(true, $model->listing($path, $matches), 'end of the listing reached');
		$same(array('photo.jpg' => 'Photo.JPG', '123' => '123', 'sub' => 'sub', 'missing.jpg' => false), $matches, 'only requested names kept with their on-disk spelling');

		$reset();
		$matches = array('photo.jpg' => false, 'other.jpg' => false);
		Disk::$entry = static fn($i) => array('Photo.JPG', 'photo.jpg')[$i] ?? false;
		$same(true, $model->listing($path, $matches), 'two spellings of the same name');
		$same(false, isset($matches['photo.jpg']), 'ambiguous case must go to the file system');
		$same(false, $model->listing($path . 'no-such-folder' . DIRECTORY_SEPARATOR, $matches), 'a folder that is not there is not listed');

		// A folder that can not be listed: every name is asked, and none exists
		$reset();
		$same(array(), $model->existing($path . 'no-such-folder' . DIRECTORY_SEPARATOR, $plain), 'a folder that is not there has none of the files');
		$same(count($plain), Disk::$asked, 'a folder that can not be listed: one question per name');

		/**
		 * 3. A folder with far more files than there are names: listing it would cost more than asking
		 */
		for ($n = 0; $n < 4200; $n++)
		{
			$create('bulk-' . $n . '.jpg');
		}

		$few = array_slice($exact, 0, 201);
		$few[] = 'missing.jpg';
		$few[] = 'bulk-7.jpg';
		$reset();
		$same($one_by_one($path, $few), $model->existing($path, $few), 'a folder with over 20 times more entries than names');
		$same(array(1, 20 * count($few)), array(Disk::$opened, Disk::$read), 'reading stops at 20 entries per name');

		// A partial scan must reuse exact matches, without treating the unvisited names as missing.
		$small = array_map(static fn($i) => 'bulk-' . $i . '.jpg', range(0, 999));
		$reset();
		Disk::$entry = static fn($i) => $i < 500 ? $small[$i] : 'unrelated-' . $i;
		$same($small, $model->existing($path, $small), 'the rest of the files are found directly');
		$same(array(20000, 500), array(Disk::$read, Disk::$asked), 'a partial scan avoids rechecking the first 500 hits');

		// A scan that is too short misses the benefit of listing a folder up to 20 times the size of the field.
		foreach (array(4000, 11000, 18999) as $others)
		{
			$reset();
			Disk::$entry = static fn($i) => $i < $others ? 'other-' . $i : ($small[$i - $others] ?? false);
			$same($small, $model->existing($path, $small), 'matches at the end of a folder of ' . ($others + 1000) . ' entries');
			$same(0, Disk::$asked, 'no extra lookups for late matches after ' . $others . ' other entries');
		}

		// One limit for every field size above the 200-name direct lookup.
		foreach (array(200 => 0, 201 => 4020, 2000 => 40000, 2001 => 40020) as $count => $reads)
		{
			$requested = array_map(static fn($i) => 'bulk-' . $i . '.jpg', range(0, $count - 1));
			$reset();
			Disk::$entry = static fn($i) => $i < $count - 1 ? $requested[$i] : 'other-' . $i;
			$same($requested, $model->existing($path, $requested), 'all names at the cutoff: ' . $count);
			$same($reads, Disk::$read, 'scan budget for ' . $count . ' names');
		}

		// With more names the same folder is listed
		$many = array_merge($few, array_map(function ($n) { return 'bulk-' . $n . '.jpg'; }, range(0, 4500)));
		$reset();
		$same($one_by_one($path, $many), $model->existing($path, $many), 'a folder of 4500 files and as many names');
		$same(array(1, 0), array(Disk::$opened, Disk::$asked), 'no case probe needed for missing names');

		// A large shared folder, generated one entry at a time. Keep the first 54,999 matches
		// while scanning a million unrelated entries for the last (missing) name.
		$large = array_map(static fn($i) => 'photo-2026-image-' . $i . '.jpg', range(0, 54999));
		$reset();
		Disk::$entry = static fn($i) => $i < 54999 ? $large[$i] : ($i < 1080000 ? 'unrelated-' . $i . '.jpg' : false);
		$before = memory_get_peak_usage();
		$found = $model->existing($path, $large);
		$growth = memory_get_peak_usage() - $before;
		$same(array_slice($large, 0, -1), $found, 'all requested files except the missing one');
		$same(array(1080001, 0), array(Disk::$read, Disk::$asked), 'large field keeps its scan budget');
		$same(true, $growth < 32 * 1024 * 1024, 'listing memory stays below 32 MiB above the prior peak: ' . $growth);

		echo $checks . " existing file checks passed\n";
	}
	finally
	{
		foreach (array_reverse($created) as $name)
		{
			@unlink($path . $name);
		}

		@rmdir($path . 'sub');
		@rmdir($folder);
	}
}
