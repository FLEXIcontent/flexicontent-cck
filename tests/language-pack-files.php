<?php
/* The language tool of the dashboard (layout=language) runs the model's createLanguagePack() on a temporary site:
   files of uninstalled extensions are not listed, a file that cannot be created is reported instead of ending the
   request, and the archive is a Joomla 4+ "file" extension that lists only the folders it contains. */
namespace Joomla\Filesystem {
	class File {
		// As Joomla's own copy(): an unreadable source or a failed copy throws
		public static $unwritable;
		public static function copy($src, $dest) {
			if ($dest === self::$unwritable) throw new \RuntimeException("Copy failed");
			if (!is_readable($src) || is_dir($src)) throw new \UnexpectedValueException('Cannot find or read file: ' . $src);
			if (is_dir($dest) || !@copy($src, $dest)) throw new \RuntimeException('Copy failed: ' . $dest);
			return true;
		}
		public static function delete($file) { return unlink($file); }
		public static function write($file, $data) { return file_put_contents($file, $data) !== false; }
	}
	class Folder {
		public static function create($path) { return is_dir($path) || mkdir($path, 0755, true); }
		public static function delete($path) {
			if (!is_dir($path)) return false;
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
				$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
			}
			return rmdir($path);
		}
		public static function files($path, $filter = '.', $recurse = false, $full = false, $exclude = []) {
			$out = [];
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $f) $out[] = $f->getPathname();
			sort($out);
			return $out;
		}
	}
}
namespace Joomla\Archive {
	class Zip {
		public static $archives = [];
		public static $failure = '';
		public function create($name, $files) {
			if (self::$failure) {
				file_put_contents($name, 'partial');
				if (self::$failure === 'throw') throw new \RuntimeException('Archive failed');
				return false;
			}
			self::$archives[$name] = $files;
			return true;
		}
	}
}
namespace Joomla\CMS {
	class Factory {
		public static function getDate() { return new class { public function format($f, $local = false) { return date($f, 1765843200); } }; }
	}
}
namespace Joomla\CMS\Language {
	class Text {
		public static function _($key) { return $key; }
		public static function sprintf($key, ...$args) { return $key . ' ' . implode(' ', $args); }
	}
}
namespace {
	define('_JEXEC', 1);
	define('DS', DIRECTORY_SEPARATOR);
	define('FLEXI_J16GE', true);
	define('FLEXI_VERSION', '5.5-test');
	$root = sys_get_temp_dir() . '/fc-language-pack-' . bin2hex(random_bytes(4));
	define('JPATH_ADMINISTRATOR', $root . '/administrator');
	define('JPATH_SITE', $root);
	mkdir("$root/tmp", 0755, true);
	set_error_handler(static function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

	// The model methods of the tool, as the component ships them
	$source = file_get_contents(__DIR__ . '/../admin/models/flexicontent.php');
	$methods = '';
	foreach (['public static function assertInstalledLanguageTag', 'private static function copyLanguageFile', 'function createLanguagePack'] as $signature) {
		$start = strpos($source, $signature);
		if ($start === false && str_contains($signature, 'copyLanguageFile')) continue;  // older versions copy directly
		if ($start === false) throw new RuntimeException("Missing model method: $signature");
		$depth = 0;
		for ($i = strpos($source, '{', $start); ; $i++) {
			if ($source[$i] === '{') $depth++;
			elseif ($source[$i] === '}' && --$depth === 0) break;
		}
		$methods .= substr($source, $start, $i - $start + 1) . "\n";
	}
	eval('use Joomla\CMS\Factory; class LanguagePackModel {' . $methods . '}');

	$put = static function ($path, $text = "KEY=\"Value\"\n") { if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, true); file_put_contents($path, $text); };
	$admin = JPATH_ADMINISTRATOR . '/language';
	$site = JPATH_SITE . '/language';
	// English: the component, its system plugin and one module. The tag cloud module is not installed.
	foreach (['com_flexicontent', 'com_flexicontent.sys', 'plg_system_flexisystem'] as $f) $put("$admin/en-GB/en-GB.$f.ini");
	foreach (['com_flexicontent', 'mod_flexicontent'] as $f) $put("$site/en-GB/en-GB.$f.ini");
	// French: one administrator file so far. German: administrator only.
	$put("$admin/fr-FR/fr-FR.com_flexicontent.ini", "KEY=\"Valeur\"\n");
	mkdir("$site/fr-FR", 0755, true);
	$put("$admin/de-DE/de-DE.com_flexicontent.ini", "KEY=\"Wert\"\n");

	// Every English file that the package installs has a place in the list, also those of new plugins
	$listed = substr($methods, strpos($methods, '$adminfiles = array('));
	$listed = substr($listed, 0, strpos($listed, "if (\$method === 'create'"));
	$repository = dirname(__DIR__);
	$shipped = array_merge(
		glob("$repository/plugins/*/*/en-GB.plg_*.ini"),
		glob("$repository/plugins/*/*/language/en-GB.plg_*.ini"), glob("$repository/plugins/*/*/language/en-GB/en-GB.plg_*.ini"),
		glob("$repository/modules/*/language/en-GB.mod_*.ini"));
	if (count($shipped) < 70) throw new RuntimeException('Only ' . count($shipped) . ' English files found');
	foreach ($shipped as $file) {
		$name = substr(basename($file, '.ini'), 6);
		if (!str_contains($listed, "'$name'")) throw new RuntimeException("Not in the language pack: $name");
	}

	$model = new LanguagePackModel;
	$checks = 0;
	$same = static function ($actual, $expected, $what) use (&$checks) {
		if ($actual !== $expected) throw new RuntimeException("$what\nexpected: " . var_export($expected, true) . "\nactual:   " . var_export($actual, true));
		$checks++;
	};

	// 1. The list names the missing files of installed extensions only
	$same($model->createLanguagePack('fr-FR', ''), ['admin' => ['fr-FR.com_flexicontent.sys.ini', 'fr-FR.plg_system_flexisystem.ini'], 'site' => ['fr-FR.com_flexicontent.ini', 'fr-FR.mod_flexicontent.ini']], 'Missing files of fr-FR');

	// 2. "Create missing files": a file that cannot be written is reported, the others are created
	\Joomla\Filesystem\File::$unwritable = "$site/fr-FR/fr-FR.mod_flexicontent.ini";
	$result = $model->createLanguagePack('fr-FR', 'create');
	$same($result['failed'] ?? null, ['site' => ['fr-FR.mod_flexicontent.ini']], 'Files that could not be created');
	foreach (["$admin/fr-FR/fr-FR.com_flexicontent.sys.ini", "$admin/fr-FR/fr-FR.plg_system_flexisystem.ini", "$site/fr-FR/fr-FR.com_flexicontent.ini"] as $f) {
		$same(is_file($f), true, "Created: $f");
	}
	$same(file_exists("$site/fr-FR/fr-FR.mod_flexitagcloud.ini"), false, 'No file for the uninstalled tag cloud module');
	\Joomla\Filesystem\File::$unwritable = null;

	// 3. The archive is an installable Joomla "file" extension
	$archive = static function ($code, $params) use ($model) {
		\Joomla\Archive\Zip::$archives = [];
		ob_start();
		$message = $model->createLanguagePack($code, 'zip', $params);
		ob_end_clean();
		if (count(\Joomla\Archive\Zip::$archives) !== 1) throw new RuntimeException("No archive for $code: " . var_export($message, true));
		$entries = [];
		foreach (reset(\Joomla\Archive\Zip::$archives) as $file) $entries[str_replace('\\', '/', $file['name'])] = $file['data'];
		ksort($entries);
		return $entries;
	};
	$entries = $archive('fr-FR', ['name' => 'Ana & Co <dev>', 'email' => 'ana@example.invalid', 'web' => 'https://example.invalid/?a=1&b=2', 'message' => '']);
	$same(array_keys($entries), ['admin/fr-FR.com_flexicontent.ini', 'admin/fr-FR.com_flexicontent.sys.ini', 'admin/fr-FR.plg_system_flexisystem.ini', 'flexicontent_language_fr-fr.xml', 'site/fr-FR.com_flexicontent.ini'], 'Archive entries');
	$xml = simplexml_load_string($entries['flexicontent_language_fr-fr.xml']);
	$same([$xml->getName(), (string) $xml['type'], (string) $xml['method']], ['extension', 'file', 'upgrade'], 'Manifest root');
	$same((string) $xml->author, 'Ana & Co <dev>', 'Author text');
	$same((string) $xml->version, '5.5-test', 'Version');
	$sets = [];
	foreach ($xml->fileset->files as $set) {
		foreach ($set->filename as $name) {
			$sets[(string) $set['folder'] . ' > ' . (string) $set['target']][] = (string) $name;
			$same(isset($entries[$set['folder'] . '/' . $name]), true, "Listed file is in the archive: {$set['folder']}/$name");
		}
	}
	$same($sets, [
		'admin > administrator/language/fr-FR' => ['fr-FR.com_flexicontent.ini', 'fr-FR.com_flexicontent.sys.ini', 'fr-FR.plg_system_flexisystem.ini'],
		'site > language/fr-FR' => ['fr-FR.com_flexicontent.ini'],
	], 'File sets and their targets');

	// An administrator-only translation lists no site folder, which Joomla would refuse as missing
	$entries = $archive('de-DE', ['name' => '', 'email' => '', 'web' => '', 'message' => '']);  // the controller always sends the four values
	$xml = simplexml_load_string($entries['flexicontent_language_de-de.xml']);
	$same(count($xml->fileset->files), 1, 'One file set for an administrator-only translation');
	$same((string) $xml->fileset->files['target'], 'administrator/language/de-DE', 'Administrator target');

	// Prefer the same translations as Joomla when both names exist. Never create a second copy.
	$put("$admin/fr-FR/com_flexicontent.ini", 'Preferred translation');
	rename("$site/fr-FR/fr-FR.com_flexicontent.ini", "$site/fr-FR/com_flexicontent.ini");
	rename("$site/en-GB/en-GB.mod_flexicontent.ini", "$site/en-GB/mod_flexicontent.ini");
	$same($model->createLanguagePack('fr-FR'), ['site' => ['mod_flexicontent.ini']], 'Only one missing file');
	$model->createLanguagePack('fr-FR', 'create');
	$same(file_exists("$site/fr-FR/fr-FR.com_flexicontent.ini"), false, 'No duplicate prefix');
	$same(file_get_contents("$site/fr-FR/mod_flexicontent.ini"), file_get_contents("$site/en-GB/mod_flexicontent.ini"), 'Unprefixed source');
	$entries = $archive('fr-FR', ['name' => "A\x00B\x01 & 王\tC\nD", 'email' => "a\x0B@example.invalid", 'web' => "https://example.invalid/\x1F", 'message' => '']);
	$same($entries['admin/com_flexicontent.ini'], 'Preferred translation', 'Unprefixed translation wins');
	$same(isset($entries['admin/fr-FR.com_flexicontent.ini']), false, 'Only one copy in ZIP');
	$same(isset($entries['site/com_flexicontent.ini'], $entries['site/mod_flexicontent.ini']), true, 'Unprefixed site files');
	$xml = simplexml_load_string($entries['flexicontent_language_fr-fr.xml']);
	$same((string) $xml->author, "AB & 王\tC\nD", 'Keep text, tabs and line breaks');
	$same((string) $xml->authorEmail, 'a@example.invalid', 'Email without controls');
	$same((string) $xml->authorUrl, 'https://example.invalid/', 'URL without controls');
	$same((string) $xml->fileset->files[0]->filename[0], 'com_flexicontent.ini', 'Manifest matches the archive');

	// A partial ZIP must disappear on either kind of failure. Leave other files alone.
	$put("$root/tmp/keep.zip", 'unrelated');
	foreach (['false', 'throw'] as $failure) {
		\Joomla\Archive\Zip::$failure = $failure;
		ob_start();
		$message = $model->createLanguagePack('fr-FR', 'zip');
		ob_end_clean();
		$same($message, 'FLEXI_OPERATION_FAILED', "Report a $failure failure");
		$same(scandir("$root/tmp"), ['.', '..', 'keep.zip'], "No leftovers after $failure");
	}

	\Joomla\Filesystem\Folder::delete($root);
	echo "PASS: language pack tool, $checks checks\n";
}
