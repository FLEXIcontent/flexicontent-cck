<?php
/**
 * The dashboard button for the default menu item repairs or adds that item and keeps the other links of the hidden menu.
 * Runs the real task against real tables (SQLite), no bootstrap.
 *
 *   php tests/default-menu-item-button.php
 */
namespace Joomla\Database { interface DatabaseInterface {} }
namespace Joomla\CMS\Cache { interface CacheControllerFactoryInterface {} }
namespace Joomla\CMS {
	final class Factory
	{
		public static $db;
		public static function getContainer() { return new class { public function get($service) {
			return strpos($service, 'Database') ? Factory::$db : new class { public function createCacheController($type, $options) { return $this; } public function clean($group = '') {} };
		} }; }
	}
}
namespace Joomla\CMS\Component {
	final class ComponentHelper
	{
		public static $default;
		public static function getComponent($name) { return (object) array('id' => 9); }
		public static function getParams($name) { return new class { public function get($name, $default = null) { return ComponentHelper::$default ?? $default; } public function set($name, $value) { ComponentHelper::$default = (int) $value; } public function toString() { return ''; } }; }
	}
}
namespace {
	use Joomla\CMS\Component\ComponentHelper;
	use Joomla\CMS\Factory;

	define('FLEXI_J16GE', true);
	define('FLEXI_J40GE', true);
	function jexit($text = '') { throw new RuntimeException(strip_tags($text)); }

	Factory::$db = $db = new class extends PDO {
		private $sql;
		public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
		public function setQuery($sql) { $this->sql = str_replace(array('#__', '\\_'), array('x_', '_'), $sql); return $this; }
		public function execute() { $this->exec($this->sql); return true; }
		public function loadResult() { return $this->query($this->sql)->fetchColumn(); }
		public function loadObject() { return $this->query($this->sql)->fetchObject() ?: null; }
		public function loadObjectList($key) { return array_column($this->query($this->sql)->fetchAll(PDO::FETCH_OBJ), null, $key); }
		public function insertid() { return $this->lastInsertId(); }
	};

	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/controllers/flexicontent.raw.php'));
	if (!preg_match('~\n\tfunction createMenuItems\(.*?\n\t\}\n~s', $source, $method)) throw new RuntimeException('Task not found');
	eval('final class Task { protected function requireMaintenanceAccess() {}' . $method[0] . '}');

	$columns = 'menutype, title, alias, path, link, type, published DEFAULT 1, parent_id DEFAULT 1, component_id, level, checked_out, checked_out_time, browserNav, access DEFAULT 1, params, lft, rgt, home, language DEFAULT \'*\', img, client_id DEFAULT 0, publish_up, publish_down';
	$fc      = 'index.php?option=com_flexicontent&view=';

	// the item that is there, expected default item: id, alias, menu; other items of the site
	$cases = array(
		'not public'                    => array(array('access' => 2), array(5, 'content_page', 'flexihiddenmenu')),
		'in the trash'                  => array(array('published' => -2), array(5, 'content_page', 'flexihiddenmenu')),
		'ended, in another menu'        => array(array('publish_down' => '2020-01-01', 'menutype' => 'main'), array(5, 'content_page', 'main')),
		'scheduled category'            => array(array('menutype' => 'main', 'link' => $fc . 'category&cid=9', 'access' => 3, 'publish_up' => '2030-02-01'), array(6, 'content_page-2', 'flexihiddenmenu')),
		'unrelated directory'           => array(array('menutype' => 'main', 'access' => 3), array(6, 'content_page-2', 'flexihiddenmenu')),
		'renamed default'               => array(array('menutype' => 'main', 'alias' => 'renamed', 'published' => 0), array(5, 'renamed', 'main')),
		'saved in the menu manager'     => array(array('published' => 0, 'link' => $fc . 'flexicontent&rootcat=1'), array(5, 'content_page', 'flexihiddenmenu')),
		'parameters in another order'   => array(array('published' => 0, 'link' => 'index.php?view=flexicontent&rootcat=1&option=com_flexicontent'), array(5, 'content_page', 'flexihiddenmenu')),
		'link to another site'          => array(array('type' => 'url', 'published' => 0, 'access' => 3, 'publish_up' => '2030-02-01', 'link' => 'https://example.org/' . $fc . 'flexicontent&rootcat=1'), array(6, 'content_page-2', 'flexihiddenmenu')),
		'link to this site, type URL'   => array(array('type' => 'url', 'published' => 0, 'access' => 3, 'link' => $fc . 'flexicontent&rootcat=1'), array(6, 'content_page-2', 'flexihiddenmenu')),
		'another script'                => array(array('published' => 0, 'link' => 'other/' . $fc . 'flexicontent&rootcat=1'), array(6, 'content_page-2', 'flexihiddenmenu')),
		'category view with rootcat'    => array(array('link' => $fc . 'category&rootcat=1&cid=9'), array(6, 'content_page-2', 'flexihiddenmenu')),
		'deleted'                       => array(null, array(5, 'content_page', 'flexihiddenmenu')),
		'the alias is another page'     => array(array('link' => 'index.php?option=com_users&view=login'), array(6, 'content_page-2', 'flexihiddenmenu')),
		'same alias in another language' => array(array('language' => 'de-DE', 'published' => 0), array(6, 'content_page-2', 'flexihiddenmenu')),
		'aliases in two languages'      => array(array('language' => 'de-DE'), array(11, 'content_page-3', 'flexihiddenmenu'), array(array('id' => 10, 'alias' => 'content_page-2', 'language' => 'fr-FR'))),
		'alias as saved by Joomla'      => array(array('alias' => 'content-page', 'link' => $fc . 'category&cid=9'), array(6, 'content_page-2', 'flexihiddenmenu')),
		'below a public parent'         => array(array('published' => 0, 'parent_id' => 3, 'level' => 2, 'alias' => 'branch', 'link' => $fc . 'flexicontent&rootcat=1'), array(5, 'branch', 'flexihiddenmenu')),
		'below an unpublished parent'   => array(array('published' => 0, 'parent_id' => 10, 'level' => 2, 'alias' => 'branch'), array(11, 'content_page', 'flexihiddenmenu'), array(array('id' => 10, 'alias' => 'parent', 'published' => 0))),
		'below a parent in the trash'   => array(array('published' => 0, 'parent_id' => 10, 'level' => 3, 'alias' => 'branch'), array(12, 'content_page', 'flexihiddenmenu'), array(array('id' => 10, 'alias' => 'parent', 'parent_id' => 11, 'level' => 2), array('id' => 11, 'alias' => 'grandparent', 'published' => -2))),
		'below a parent that is gone'   => array(array('published' => 0, 'parent_id' => 99, 'level' => 2, 'alias' => 'branch'), array(6, 'content_page', 'flexihiddenmenu')),
		'child, alias also at the top'  => array(array('published' => 0, 'parent_id' => 3, 'level' => 2), array(5, 'content_page', 'flexihiddenmenu'), array(array('id' => 10, 'alias' => 'content_page', 'link' => 'index.php?option=com_users&view=login'))),
		'alias of an unrelated child'   => array(array('parent_id' => 3, 'level' => 2, 'link' => 'index.php?option=com_users&view=login'), array(6, 'content_page', 'flexihiddenmenu')),
	);
	$failures = array();

	foreach ($cases as $case => $data)
	{
		list($item, $expected) = $data;
		$db->exec('DROP TABLE IF EXISTS x_menu');
		$db->exec('DROP TABLE IF EXISTS x_menu_types');
		$db->exec('DROP TABLE IF EXISTS x_extensions');
		$db->exec("CREATE TABLE x_menu (id INTEGER PRIMARY KEY, $columns)");
		$db->exec('CREATE UNIQUE INDEX i ON x_menu (client_id, parent_id, alias, language)');
		$db->exec('CREATE TABLE x_menu_types (menutype, title, description, client_id DEFAULT 0)');
		$db->exec('CREATE TABLE x_extensions (extension_id, element, type, params)');
		$db->exec("INSERT INTO x_extensions VALUES (9, 'com_flexicontent', 'component', '')");
		if ($item !== null) $db->exec("INSERT INTO x_menu_types (menutype) VALUES ('flexihiddenmenu')");
		$db->exec("INSERT INTO x_menu (id, menutype, alias, link) VALUES (3, 'flexihiddenmenu', 'own-1', '{$fc}category&cid=1'), (4, 'flexihiddenmenu', 'own-2', '{$fc}category&cid=2')");

		foreach (array_merge($item !== null ? array($item) : array(), $data[2] ?? array()) as $item)
		{
			$item += array('id' => 5, 'menutype' => 'flexihiddenmenu', 'alias' => 'content_page', 'type' => 'component', 'link' => $fc . 'flexicontent');
			$db->exec('INSERT INTO x_menu (' . implode(', ', array_keys($item)) . ') VALUES (' . implode(', ', array_map(function ($v) use ($db) { return $db->quote((string) $v); }, $item)) . ')');
		}

		ComponentHelper::$default = $case === 'unrelated directory' ? 99 : 5;
		$others   = 'SELECT * FROM x_menu WHERE id <= 11 AND id <> ' . $expected[0] . ' ORDER BY id';
		$original = $db->query($others)->fetchAll(PDO::FETCH_ASSOC);
		for ($run = 1; $run <= 2; $run++)
		{
			$error = '';
			ob_start();
			try { (new Task)->createMenuItems(); } catch (Throwable $e) { $error = $e->getMessage(); }
			$output = ob_get_clean();
			if ($error !== '' || strpos($output, 'install-ok') === false) $failures[] = "$case run $run: $error";
			if (ComponentHelper::$default !== $expected[0]) $failures[] = "$case run $run: unexpected default ID";
			if ($original !== $db->query($others)->fetchAll(PDO::FETCH_ASSOC))
				$failures[] = "$case run $run: unrelated item changed";
		}

		$row = $db->query('SELECT * FROM x_menu WHERE id = ' . (int) ComponentHelper::$default)->fetch(PDO::FETCH_ASSOC) ?: array();
		$got = array((int) ($row['id'] ?? 0), $row['alias'] ?? '', $row['menutype'] ?? '');

		if ($got !== $expected) $failures[] = "$case: the default item is " . json_encode($got);
		if ($row && ((int) $row['published'] !== 1 || (int) $row['access'] !== 1 || $row['publish_down'] !== null)) $failures[] = "$case: the default item is not public and published";
		if ((int) $db->query('SELECT COUNT(*) FROM x_menu WHERE id IN (3, 4)')->fetchColumn() !== 2) $failures[] = "$case: the other links of the hidden menu are deleted";
		if ((int) $db->query('SELECT COUNT(*) FROM x_menu_types')->fetchColumn() !== 1) $failures[] = "$case: the hidden menu exists once";
	}

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo 'default-menu-item-button: ' . count($cases) . " cases passed\n";
}
