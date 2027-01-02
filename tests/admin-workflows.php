<?php
/** Check the administrator shortcuts on both the common and fallback paths. */
if (PHP_SAPI !== 'cli') exit;

$grab = static function ($file, $signature, $class) {
	$source = file_get_contents(dirname(__DIR__) . $file);
	$start  = strpos($source, $signature);
	$end    = strpos($source, '/**', $start);
	if ($start === false || $end === false) throw new RuntimeException('Missing ' . $signature);
	eval('class ' . $class . ' { ' . substr($source, $start, $end - $start) . ' }');
};
$grab('/site/classes/helpers/upload.php', 'static function sanitize(', 'UploadProbe');

$failures = 0;
$check = static function ($ok, $label) use (&$failures) {
	if (!$ok) $failures++;
	echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
};
define('FLEXI_CAT_EXTENSION', 'com_content');
$source = file_get_contents(dirname(__DIR__) . '/admin/models/flexicontent.php');
$start = strpos($source, 'function getDiffVersions(');
$end = strpos($source, 'function checkCurrentVersionData(', $start);
eval('class DashboardProbe { ' . substr($source, $start, $end - $start) . ' }');
$rows = [['id' => 3, 'version' => 1], ['id' => 2, 'version' => 4], ['id' => 7, 'version' => 5]];
$versions = [['id' => '3', 'version' => '2'], ['id' => '3', 'version' => '1'], ['id' => '2', 'version' => '3']];
$check((new DashboardProbe)->getDiffVersions($rows, $versions) === [1 => $rows[1], 2 => $rows[2]], 'version differences preserve keys, duplicates and numeric strings');

$source = file_get_contents(dirname(__DIR__) . '/admin/models/parentclassitem.php');
$start = strpos($source, 'function syncFeaturedOnSave(');
$end = strpos($source, '/**', $start);
eval('class FeaturedProbe {
	public $_db, $records_dbtbl = "content", $actions = [], $matches = false;
	public function __construct() { $this->_db = $this; }
	public function setQuery($sql) { $this->actions[] = "read"; return $this; }
	public function loadResult() { return $this->matches; }
	public function cleanCache($group, $client) { $this->actions[] = $client; }
	public function featured($pks, $flag) { $this->actions[] = ["write", $pks, $flag]; }
	public ' . substr($source, $start, $end - $start) . '}');
foreach ([0, 1] as $flag)
{
	foreach ([[true, true], [false, false], [false, true]] as [$changed, $matches])
	{
		$probe = new FeaturedProbe();
		$probe->matches = $matches;
		$probe->syncFeaturedOnSave((object) ['featured' => $flag, 'id' => 123], $changed);
		$write = ['write', [123], $flag];
		$expected = $changed ? [$write] : ($matches ? ['read', 0, 1] : ['read', $write]);
		$check($probe->actions === $expected, 'save updates changed or inconsistent featured flags and clears both caches');
	}
}

// Upload names in a folder of its own
$dir = sys_get_temp_dir() . '/fc-upload-names-' . getmypid() . '/';
mkdir($dir);
$fill = static function (array $numbers, array $extra = array()) use ($dir) {
	foreach (glob($dir . '*') as $file) unlink($file);
	foreach ($numbers as $n) touch($dir . ($n ? 'Photo-' . $n . '.jpg' : 'Photo.jpg'));
	foreach ($extra as $name) touch($dir . $name);
};
$names = array(
	'no file of that name yet'             => array(array(), 'Photo.jpg'),
	'the name is taken once'               => array(array(0), 'Photo-1.jpg'),
	'twenty copies (the last quick check)' => array(range(0, 19), 'Photo-20.jpg'),
	'twenty-one copies (the folder is read)' => array(range(0, 20), 'Photo-21.jpg'),
	'six hundred copies'                   => array(range(0, 600), 'Photo-601.jpg'),
	'a gap below twenty is reused'         => array(array_merge(array(0), range(2, 40)), 'Photo-1.jpg'),
	'a gap above twenty is reused'         => array(array_merge(range(0, 30), range(32, 60)), 'Photo-31.jpg'),
);

foreach ($names as $label => $case)
{
	$fill($case[0], array('Photo-007.jpg', 'Photo-22.jpeg', 'Photos-21.jpg', 'Photo-21x.jpg', 'Photo-x.jpg'));
	$got = UploadProbe::sanitize($dir, 'Photo.jpg');
	$check($got === $case[1], 'upload name: ' . $label . ' gives ' . $case[1] . ($got === $case[1] ? '' : ', got ' . $got));
}

$fill(range(0, 25));
$check(UploadProbe::sanitize($dir, 'My  photo (1).jpg') === 'My-photo-1-.jpg', 'upload name: another name is only cleaned');

foreach (glob($dir . '*') as $file) unlink($file);
rmdir($dir);

if ($failures)
{
	echo $failures . " check(s) failed\n";
	exit(1);
}
echo "Administrator workflow checks passed\n";
