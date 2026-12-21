<?php
/**
 * Multi-file download: every file gets its own name in the archive, and a name made unique with the file id
 * still fits the 255 bytes that a file system accepts.
 *
 * Run: php tests/download-archive-names.php
 */

error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) { throw new ErrorException($message, 0, $severity, $file, $line); });

$source = file_get_contents(dirname(__DIR__) . '/site/controller.php');
$start  = strpos($source, 'protected function _archiveEntryName(');
if ($start === false) throw new RuntimeException('_archiveEntryName() not found');
$method = ''; $depth = 0; $opened = false;
foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
{
	if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
	$method .= is_array($token) ? $token[1] : $token;
	if ($token === '{') { $depth++; $opened = true; }
	if ($token === '}' && --$depth === 0 && $opened) break;
}
eval('class ArchiveNames { public static function name($n, $id, &$used) { return (new self)->_archiveEntryName($n, $id, $used); } ' . $method . ' }');

if (strpos($source, '$this->_archiveEntryName(basename($file->filename), (int) $file->id, $used_names)') === false)
{
	throw new RuntimeException('The download task does not use _archiveEntryName()');
}

$fail  = static function ($label) { throw new RuntimeException($label); };
$names = static function (array $files) { $used = array(); $out = array(); foreach ($files as $f) $out[] = ArchiveNames::name($f[0], $f[1], $used); return $out; };
$count = 0;

// 1. Ordinary names: the first keeps its name, later ones get the id, then the id and a counter. Letter case is ignored
foreach (array(
	array(array(array('a.pdf', 5), array('b.pdf', 6)), array('a.pdf', 'b.pdf')),
	array(array(array('a.pdf', 5), array('a.pdf', 7), array('a.pdf', 7), array('a.pdf', 7)), array('a.pdf', '7_a.pdf', '7_2_a.pdf', '7_3_a.pdf')),
	array(array(array('a.pdf', 5), array('A.PDF', 7)), array('a.pdf', '7_A.PDF')),
	array(array(array('7_a.pdf', 3), array('a.pdf', 5), array('a.pdf', 7)), array('7_a.pdf', 'a.pdf', '7_2_a.pdf')),
	array(array(array('README', 1), array('README', 2)), array('README', '2_README')),
) as $case)
{
	if ($names($case[0]) !== $case[1]) $fail('Names: ' . json_encode($names($case[0])));
	$count++;
}

// 2. Long names: 253 bytes each, the same name four times. Every name is unique, at most 255 bytes, keeps id and extension
$long = str_repeat('n', 249) . '.pdf';
$got  = $names(array(array($long, 101), array($long, 102), array($long, 102), array($long, 103)));
if ($got[0] !== $long) $fail('The first long name changed');
if (count(array_unique(array_map('strtolower', $got))) !== 4) $fail('Long names are not unique');
foreach ($got as $i => $name)
{
	if (strlen($name) > 255) $fail('A name of ' . strlen($name) . ' bytes');
	if (substr($name, -4) !== '.pdf') $fail('The extension is lost: ' . substr($name, -12));
}
if (strpos($got[1], '102_nnn') !== 0 || strpos($got[2], '102_2_nnn') !== 0 || strpos($got[3], '103_nnn') !== 0) $fail('The id is not in front');
if (strlen($got[1]) !== 255) $fail('The name is cut more than needed: ' . strlen($got[1]));
$count++;

// 3. Multi-byte characters are cut whole, a name that is short enough is not cut at all
$wide = str_repeat("\u{4E2D}", 83) . '.pdf';
$got  = $names(array(array($wide, 1), array($wide, 20)));
if (strlen($got[1]) > 255 || !preg_match('//u', $got[1]) || !preg_match('/^20_\x{4E2D}+\.pdf$/u', $got[1])) $fail('Multi-byte name: ' . strlen($got[1]) . ' bytes');
$got  = $names(array(array(str_repeat('n', 240) . '.pdf', 1), array(str_repeat('n', 240) . '.pdf', 123456)));
if ($got[1] !== '123456_' . str_repeat('n', 240) . '.pdf') $fail('A name that fits was cut');
$count += 2;

// 4. No usual extension: a long name without a dot, a dot far from the end, a leading dot
foreach (array(str_repeat('x', 255), 'a.' . str_repeat('y', 250), '.' . str_repeat('z', 252)) as $name)
{
	$got = $names(array(array($name, 1), array($name, 9), array($name, 9)));
	$whole = min(255, strlen($name) + 2);
	if (strlen($got[1]) !== $whole || strlen($got[2]) !== 255 || $got[1] === $got[2] || strpos($got[1], '9_') !== 0 || strpos($got[2], '9_2_') !== 0) $fail('Name without extension: ' . strlen($got[1]) . ', ' . strlen($got[2]));
	$count++;
}

// 5. A real copy, where the file system takes the 253 byte source name at all (a long temporary path on Windows may not)
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fc' . bin2hex(random_bytes(3));
$copied = 'not tried here';
if (@mkdir($dir) && @file_put_contents($dir . DIRECTORY_SEPARATOR . $long, 'x') !== false)
{
	$second = $names(array(array($long, 101), array($long, 102)))[1];
	$ok = @copy($dir . DIRECTORY_SEPARATOR . $long, $dir . DIRECTORY_SEPARATOR . $second);
	@unlink($dir . DIRECTORY_SEPARATOR . $second);
	if (!$ok) { @unlink($dir . DIRECTORY_SEPARATOR . $long); @rmdir($dir); $fail('The file system refused the shortened name'); }
	$copied = 'done';
}
@unlink($dir . DIRECTORY_SEPARATOR . $long);
@rmdir($dir);

echo $count . ' archive name checks passed, copy with a long name: ' . $copied . "\n";
