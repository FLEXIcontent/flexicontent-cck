<?php
/**
 * New thumbnail settings must clear the stored pages in every Joomla cache storage. Only file storage treats an empty
 * group as "everything". The other storages need the group names. Keys of sessions and other sites must survive.
 */
namespace Joomla\CMS\Cache\Exception {
	interface CacheExceptionInterface extends \Throwable {}
}

namespace Joomla\CMS\Cache {
	interface CacheControllerFactoryInterface {}
}

namespace Joomla\CMS {
	final class Factory
	{
		public static $cache;

		public static function getContainer()
		{
			return new class {
				public function get($class) { return $this; }

				public function createCacheController($type, $options)
				{
					if ($type !== 'callback' || $options !== array('defaultgroup' => '')) throw new \RuntimeException('Unexpected cache controller');
					return Factory::$cache;
				}
			};
		}
	}
}

namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	final class StorageDown extends RuntimeException implements Joomla\CMS\Cache\Exception\CacheExceptionInterface {}

	/** The rules of Joomla's Cache class with its file storage or a shared key storage */
	final class CacheFixture
	{
		public $keys;
		public $cleaned = array();
		public $rebuild = false;
		public $down = false;
		private $file;
		private $caching;

		public function __construct($file, $caching, array $keys)
		{
			$this->file = $file;
			$this->caching = $caching;
			$this->keys = $keys;
		}

		public function setCaching($enabled) { $this->caching = $enabled; }

		public function getAll()
		{
			if (!$this->caching) return false;
			if ($this->down) throw new StorageDown('down');

			$groups = array();
			foreach ($this->keys as $key)
			{
				$parts = explode('-', $key);
				if ($parts[0] === 'site' && ($parts[1] ?? '') === 'cache') $groups[$parts[2]] = (object) array('group' => $parts[2]);
			}
			return $groups;
		}

		public function clean($group = null, $mode = 'group')
		{
			if ($this->down)
			{
				if ($this->caching) throw new StorageDown('down');
				return false;
			}

			$this->cleaned[] = $group = (string) $group;
			$prefix = $this->file && $group === '' ? 'site-cache-' : 'site-cache-' . $group . '-';
			$this->keys = array_values(array_filter($this->keys, static function ($key) use ($prefix, $mode) {
				return (strpos($key, $prefix) === 0) !== ($mode === 'group');
			}));

			// A visitor asks for the page while old module output is still stored
			if ($this->rebuild && $group === 'page' && preg_grep('/^site-cache-mod_/', $this->keys)) $this->keys[] = 'site-cache-page-old';
			return true;
		}
	}

	define('_JEXEC', 1);
	define('JPATH_SITE', sys_get_temp_dir());
	require dirname(__DIR__) . '/site/classes/helpers/images.php';

	$check = static function ($condition, $message) {
		if (!$condition) throw new RuntimeException($message);
	};
	$stored = array('site-cache-page-1', 'site-cache-com_flexicontent-1', 'site-cache-mod_flexicontent-1', 'site-cache-mod_flexicontent-2', 'site-cache-com_x-y-1');
	$others = array('jfwsession', 'other-cache-page-1', 'unrelated');

	foreach (array('file' => true, 'shared' => false) as $name => $file)
	{
		foreach (array(true, false) as $caching)
		{
			foreach (array(false, true) as $rebuild)
			{
				$cache = Joomla\CMS\Factory::$cache = new CacheFixture($file, $caching, array_merge($stored, $others));
				$cache->rebuild = $rebuild;
				flexicontent_images::phpThumbClearCaches();
				$label = $name . ' storage, caching ' . ($caching ? 'on' : 'off');
				$check(!preg_grep('/^site-cache-/', $cache->keys), $label . ': an old entry is still stored');
				$check($cache->keys === $others, $label . ': a session or another site lost its data');
			}

			$cache = Joomla\CMS\Factory::$cache = new CacheFixture($file, $caching, $others);
			flexicontent_images::phpThumbClearCaches();
			$check($cache->cleaned === array('') && $cache->keys === $others, $label . ': an empty cache needs one call');
		}
	}

	// An unavailable storage is an error only when caching is on
	foreach (array(true, false) as $caching)
	{
		$cache = Joomla\CMS\Factory::$cache = new CacheFixture(false, $caching, array());
		$cache->down = true;
		$thrown = false;
		try { flexicontent_images::phpThumbClearCaches(); } catch (StorageDown $e) { $thrown = true; }
		$check($thrown === $caching, 'Unavailable storage, caching ' . ($caching ? 'on' : 'off'));
	}

	echo "Every cache storage is cleared and other data is kept\n";
}
