<?php
/**
 * An update does not switch on an editor button or a field plugin that the administrator disabled; one that is new is
 * enabled. Runs the real install loop of the package script with the plugins of the real manifest.
 *
 *   php tests/update-keeps-disabled-buttons.php
 */
$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/script.php'));

if (!preg_match('~\n(\t\tforeach \(\$extensions as \$i => \$extension\)\n\t\t\{\n.*?\n\t\t\})\n\n\t\t/\*\*\n\t\t \* Disabled bootstrap~s', $source, $loop))
{
	throw new RuntimeException('The install loop was not found');
}

define('FLEXI_NEW_INSTALL', 0);

/** Joomla's installer: a new extension is added as disabled, one that exists keeps its state */
class InstallerDouble
{
	private $name;
	public function setOverwrite($on) {}
	public function setUpgrade($on) {}
	public function setDatabase($db) {}
	public function getManifest() { return (object) array('name' => $this->name); }
	public function install($key) { global $db; $this->name = $key; $db->state += array($key => 0); return true; }
}

$db = new class {
	public $state = array(), $sql;
	public function Quote($value) { return "'" . $value . "'"; }
	public function setQuery($sql) { $this->sql = $sql; return $this; }
	private function key() {
		preg_match("~folder = '([^']*)'~", $this->sql, $folder); preg_match("~element = '([^']*)'~", $this->sql, $element);
		return $folder[1] . '/' . $element[1];
	}
	public function loadResult() { return isset($this->state[$this->key()]) ? 1 : 0; }
	public function execute() { if (preg_match('~, enabled = (\d+)~', $this->sql, $enabled)) $this->state[$this->key()] = (int) $enabled[1]; }
};

$manifest   = simplexml_load_file(dirname(__DIR__) . '/flexicontent.xml');
$extensions = array();

foreach ($manifest->xpath('additional/plugin') as $plugin)
{
	$extensions[] = array('name' => (string) $plugin, 'type' => 'plugin', 'folder' => $plugin['instfolder'] . '/' . $plugin['name'], 'ext_name' => (string) $plugin['name'],
		'ext_folder' => (string) $plugin['instfolder'], 'enabled' => (string) $plugin['enabled'], 'installer' => new InstallerDouble, 'status' => null);
}

$run = function (array $state) use ($extensions, $loop, $db) {
	$db->state = $state;
	eval($loop[1]);
	return $db->state;
};
$failures = array();
$buttons  = array('editors-xtd/fcfile', 'editors-xtd/fcitem', 'editors-xtd/fccat');

$new = $run(array());
foreach (array_merge($buttons, array('flexicontent_fields/text')) as $key) if (($new[$key] ?? null) !== 1) $failures[] = "a new installation enables $key";
foreach (array('flexicontent/flexinotify', 'content/flexibreak') as $key) if (($new[$key] ?? null) !== 0) $failures[] = "a new installation leaves $key off";

$old = $run(array('editors-xtd/fcfile' => 0, 'editors-xtd/fcitem' => 1, 'flexicontent_fields/text' => 0));
foreach (array('editors-xtd/fcfile' => 0, 'editors-xtd/fcitem' => 1, 'editors-xtd/fccat' => 1, 'flexicontent_fields/text' => 0) as $key => $state)
	if ($old[$key] !== $state) $failures[] = "an update: $key is " . $old[$key] . ", expected $state";

if ($failures)
{
	fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
	exit(1);
}

echo 'update-keeps-disabled-buttons: ' . count($extensions) . " plugins checked\n";
