<?php
/* SqueezeBox was the MooTools modal of Joomla 3. Joomla 4 and later do not ship it, so no FLEXIcontent code may use it.
   Template overrides of the image and web link form layouts copied from older versions still test $use_jformfields
   to choose between SqueezeBox and the Joomla media field: the fields keep defining it, so those copies use the media field. */
$root = dirname(__DIR__);
$problems = [];

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$scanned = 0;
foreach ($files as $file) {
	$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
	if (!preg_match('/\.(php|js|xml|ini)$/', $path) || preg_match('#^(\.git|tests|node_modules|vendor)/#', $path)) continue;
	$scanned++;
	foreach (file($file->getPathname()) as $n => $line) {
		if (stripos($line, 'squeezebox') !== false) $problems[] = "$path:" . ($n + 1) . ' uses SqueezeBox: ' . trim($line);
	}
}

foreach (['image', 'weblink'] as $field) {
	$source = file_get_contents("$root/plugins/flexicontent_fields/$field/$field.php");
	$start = strpos($source, 'function onDisplayField');
	$flag = strpos($source, '$use_jformfields', $start);
	$include = strpos($source, 'include(self::getFormPath(', $start);
	if ($start === false || $include === false) {
		$problems[] = "$field: the form layout include was not found";
	} elseif ($flag === false || $flag > $include || !preg_match('/\$use_jformfields\s*=\s*true;/', substr($source, $flag, 40))) {
		$problems[] = "$field: \$use_jformfields = true is not set before the form layout, so older template overrides fall back to SqueezeBox";
	}
	if (str_contains(file_get_contents("$root/plugins/flexicontent_fields/$field/tmpl/field_InlineBoxes.php"), '$use_jformfields')) {
		$problems[] = "$field: the shipped form layout still has a Joomla 3 branch";
	}
}

if ($problems) {
	echo implode("\n", $problems), "\n";
	exit(1);
}
echo "PASS: no SqueezeBox in $scanned files; image and web link keep older template overrides on the media field\n";
