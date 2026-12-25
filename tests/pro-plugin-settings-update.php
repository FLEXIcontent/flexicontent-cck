<?php
/**
 * An update takes over the settings of the former Pro system plugin (flexisyspro): the emails about expiring items and
 * the emails to collaborators are features of the component now and are off there by default. Runs the real method of
 * the installer on a double of the database.
 *
 * Run: php tests/pro-plugin-settings-update.php
 */

namespace Joomla\Database {
	interface DatabaseInterface {}
}

namespace Joomla\CMS\Language {
	class Text { public static function _($key) { return $key; } }
}

namespace Joomla\CMS {
	class Factory
	{
		public static $db, $app;
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
	}
}

namespace {
	error_reporting(E_ALL);

	use Joomla\CMS\Factory;

	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/script.php'));
	$fail   = static function ($label) { throw new \RuntimeException($label); };

	$start = strpos($source, 'private function _adoptProPluginSettings(');
	if ($start === false) $fail('_adoptProPluginSettings() not found');
	$code = substr($source, $start);
	eval('class ProSettings { public function run() { $this->_adoptProPluginSettings("/package"); } ' . substr($code, 0, strpos($code, "\n\t}\n") + 3) . '}');

	$postflight = substr($source, strpos($source, 'function postflight('));
	if (!preg_match('/if \(\$type == \'update\'\)\s*\{\s*\$this->_adoptProPluginSettings\(/', $postflight)) $fail('The update does not call it');

	class ExtensionsDb implements \Joomla\Database\DatabaseInterface
	{
		public $plugin, $component = '{}', $tables = array('j_content_expired_notifications'), $writes = array(), $broken = false;
		private $sql;
		public function quote($text) { return "'" . $text . "'"; }
		public function getPrefix() { return 'j_'; }
		public function getTableList() { return $this->tables; }
		public function setQuery($sql) { $this->sql = $sql; return $this; }
		public function loadObject()
		{
			if ($this->broken) throw new \RuntimeException('database is gone');
			if (strpos($this->sql, "'plugin'")) return $this->plugin ? (object) $this->plugin : null;
			return (object) array('extension_id' => 5, 'params' => $this->component);
		}
		public function execute()
		{
			$this->writes[] = $this->sql;
			if (preg_match("/^UPDATE #__extensions SET params = '(.*)' WHERE extension_id = 5$/s", $this->sql, $m)) $this->component = $m[1];
		}
	}

	$run = static function ($plugin, $component = '{"other":{"a":{}},"list":["1"]}', $tables = null, $broken = false)
	{
		Factory::$db = new ExtensionsDb;
		Factory::$db->plugin    = $plugin;
		Factory::$db->component = $component;
		Factory::$db->broken    = $broken;
		if ($tables !== null) Factory::$db->tables = $tables;
		Factory::$app = new class {
			public $messages = array(), $loaded = array();
			public function enqueueMessage($text, $type) { $this->messages[] = $type . ': ' . $text; }
			public function getLanguage() { $app = $this; return new class($app) {
				private $app;
				public function __construct($app) { $this->app = $app; }
				public function load($name, $path, $tag, $reload) { $this->app->loaded[] = $path; }
			}; }
		};
		(new ProSettings)->run();
		return json_decode(Factory::$db->component, true);
	};
	$old = array('replace_fields' => '1', 'expiration_notifications' => '1', 'expiration_notify_days' => '14,1', 'expiration_notify_owner' => '0',
		'expiration_notify_groups' => array('7', '8'), 'expiration_send_as_bcc' => '0', 'expiration_main_recipient' => 'office@x.test');
	$plugin = static function (array $params, $enabled = 1) { return array('enabled' => $enabled, 'params' => json_encode($params)); };

	// 1. Everything that was set is there afterwards, and nothing else is changed
	$new = $run($plugin($old));
	foreach (array_slice($old, 1) as $name => $value) if (($new[$name] ?? null) !== $value) $fail("$name was not taken over");
	if (isset($new['replace_fields'])) $fail('A setting of the shortcodes does not belong to the component');
	if (($new['enable_collaboration_email'] ?? '') !== '1') $fail('The collaboration button is gone');
	if (strpos(Factory::$db->component, '{"other":{"a":{}},"list":["1"],') !== 0) $fail('Other settings changed: ' . Factory::$db->component);
	if (count(Factory::$app->messages) !== 2 || Factory::$app->loaded !== array('/package/admin')) $fail('The administrator is not told');
	if (count(preg_grep('/^INSERT IGNORE INTO #__flexicontent_expiry_mail/', Factory::$db->writes)) !== 1) $fail('Emails that were sent already are sent again');

	// 2. The next update changes nothing, also when the administrator switched the emails off in the meantime
	$new['expiration_notifications'] = '0'; $new['enable_collaboration_email'] = '0';
	$again = $run($plugin($old), json_encode($new));
	if (Factory::$db->writes || Factory::$app->messages || $again['expiration_notifications'] !== '0') $fail('The second update changed the settings');

	// 3. The emails were off in the plugin: they stay off, the button stays
	$new = $run($plugin(array('expiration_notifications' => '0') + $old));
	if (isset($new['expiration_notifications']) || ($new['enable_collaboration_email'] ?? '') !== '1' || count(Factory::$db->writes) !== 1) $fail('Emails that were off');

	// 4. Nothing to do: no plugin, a plugin that was off, the plugin of today (only shortcodes), unreadable settings
	foreach (array('no plugin' => null, 'plugin off' => $plugin($old, 0), 'shortcode plugin' => $plugin(array('replace_fields' => '1', 'debug_replacements' => '0')),
		'no settings' => array('enabled' => 1, 'params' => '')) as $label => $row)
	{
		$run($row);
		if (Factory::$db->writes || Factory::$app->messages) $fail('Not a former Pro plugin in use: ' . $label);
	}

	// 5. A component that was never configured, and a site without the table of the sent emails
	$new = $run($plugin($old), '', array());
	if ($new['expiration_notify_days'] !== '14,1' || count(Factory::$db->writes) !== 1) $fail('Component without settings');

	// 6. A failure does not stop the update, it is told
	$run($plugin($old), '{}', null, true);
	if (count(Factory::$app->messages) !== 1 || strpos(Factory::$app->messages[0], 'warning: ') !== 0) $fail('A failure must be a warning');

	$texts = parse_ini_file(dirname(__DIR__) . '/admin/language/en-GB/en-GB.com_flexicontent.ini');
	if (empty($texts['FLEXI_PRO_EXPIRY_SETTINGS_MOVED']) || empty($texts['FLEXI_PRO_COLLABORATE_SETTING_MOVED'])) $fail('Language strings');

	// Every setting that is taken over exists in the configuration
	$config = simplexml_load_file(dirname(__DIR__) . '/admin/config.xml');
	foreach (array_merge(array_slice(array_keys($old), 1), array('enable_collaboration_email')) as $name)
	{
		if (!$config->xpath('//field[@name="' . $name . '"]')) $fail("The configuration has no $name");
	}

	echo "The settings of the former Pro plugin are taken over once\n";
}
