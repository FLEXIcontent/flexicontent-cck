<?php
/**
 * Setting "Access of new files" of the File and Media file fields: it is used for every new file when no access level was
 * submitted (CSV import, upload, link), a submitted level has priority. Runs the real code of the helper and of the import.
 *
 *   php tests/new-file-access.php
 */
error_reporting(E_ALL);
define('_JEXEC', 1);

// Levels 1, 2, 3 exist, others become public, as in flexicontent_html
class flexicontent_html
{
	public static function dataFilter($v, $maxlength = 0, $validation = 'string', $check_callable = 0)
	{
		if ($validation !== 'ACCESSLEVEL') throw new RuntimeException('Unexpected filter');
		return in_array((int) $v, array(1, 2, 3), true) ? (int) $v : 1;
	}
}
class Params
{
	private $v;
	public function __construct($v) { $this->v = $v; }
	public function get($n, $d = null) { return $this->v[$n] ?? $d; }
}

$root = dirname(__DIR__);
require $root . '/site/classes/helpers/upload.php';
$read = static function ($path) use ($root) { return str_replace("\r", '', file_get_contents($root . '/' . $path)); };

$failed = 0; $count = 0;
$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
	$count++;
	if ($expected === $actual) return;
	$failed++;
	echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
};
$field = static function ($v) { return (object) array('parameters' => new Params($v)); };
$registered = $field(array('iform_access_default' => '2'));

$same(2, flexicontent_upload::getNewFileAccess(null, $registered), 'nothing submitted: default of the field');
$same(2, flexicontent_upload::getNewFileAccess('', $registered), 'empty value submitted: default of the field');
$same(1, flexicontent_upload::getNewFileAccess('1', $registered), 'Public was selected: kept');
$same(3, flexicontent_upload::getNewFileAccess(3, $registered), 'other level selected: kept');
$same(1, flexicontent_upload::getNewFileAccess('99', $registered), 'unknown level submitted');
$same(2, flexicontent_upload::getNewFileAccess(array('3'), $registered), 'not a level submitted');
$same(1, flexicontent_upload::getNewFileAccess(null, $field(array())), 'field never saved with the setting: Public as before');
$same(1, flexicontent_upload::getNewFileAccess(null, null), 'no field: Public as before');
$same(1, flexicontent_upload::getNewFileAccess(null, false), 'no field (false): Public as before');

foreach (array('file', 'mediafile') as $type)
{
	$php = $read("plugins/flexicontent_fields/$type/$type.php");

	// The import statements of the plugin, run with a field that is set to Registered
	$same(1, preg_match_all('/^\t+(\$Fobj->access\s*=.*;)$/m', $php, $m), "$type: import of a local file sets the access");
	$Fobj = new stdClass; $saved = $field; $field = $registered;
	eval($m[1][0] ?? '');
	$same(2, $Fobj->access ?? null, "$type: imported local file");
	if ($type === 'file')
	{
		$same(1, preg_match_all('/^\t+(\$_fo->access\s*=.*;)$/m', $php, $m), 'file: import of a link sets the access');
		$_fo = new stdClass;
		eval($m[1][0] ?? '');
		$same(2, $_fo->access ?? null, 'file: imported link');
	}

	// Saving the item form: the selector counts only when it is shown
	$same(1, preg_match_all('/^\t+(\$v\[\'file-access\'\]\s*=.*;)$/m', $php, $m), "$type: item form sets the access");
	foreach (array(array(0, '1', 2), array(0, null, 2), array(1, '1', 1), array(1, '3', 3), array(1, null, 2)) as list($iform_access, $posted, $expected))
	{
		$v = $posted === null ? array() : array('file-access' => $posted);
		eval($m[1][0] ?? '');
		$same($expected, $v['file-access'] ?? null, "$type: item form, selector " . ($iform_access ? 'shown' : 'hidden') . ', posted ' . json_encode($posted));
	}
	$field = $saved;

	// The setting exists once and is visible also when "Edit properties" is off
	$xml = simplexml_load_string($read("plugins/flexicontent_fields/$type/$type.xml"));
	$nodes = $xml->xpath('//field[@name="iform_access_default"]');
	$same(1, count($nodes), "$type: one setting");
	$same('', (string) $nodes[0]['depend_class'], "$type: setting is always visible");
}

// Upload, link and server folder tasks
$php = $read('admin/controllers/filemanager.php');
$same(2, substr_count($php, '$fileaccess = flexicontent_upload::getNewFileAccess($fileaccess, $field);'), 'upload and link use the field');
$same(1, substr_count($php, 'flexicontent_upload::getNewFileAccess(isset($Fobj->access) ? $Fobj->access :'), 'server folder uses the level of its caller');

$ini = parse_ini_file($root . '/admin/language/en-GB/en-GB.com_flexicontent.ini', false, INI_SCANNER_RAW);
foreach (array('FLEXI_NEW_FILES', 'FLEXI_NEW_FILES_ACCESS', 'FLEXI_NEW_FILES_ACCESS_DESC') as $key) $same(true, !empty($ini[$key]), "text $key");

echo $failed ? "$failed of $count checks failed\n" : "new-file-access: $count checks passed\n";
exit($failed ? 1 : 0);
