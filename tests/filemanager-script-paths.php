<?php
/** The file manager layout is also the site's file picker: its scripts must load from where the package installs them. */
$root = dirname(__DIR__);
$source = file_get_contents($root . '/admin/views/filemanager/tmpl/default.php');
if (!preg_match_all('/Uri::(base|root)\(\)\s*\.\s*\'([^\']+\.js)\'/', $source, $scripts, PREG_SET_ORDER)) throw new RuntimeException('No script URLs found');
$found = 0;
foreach ($scripts as [, $base, $path])
{
	// Uri::base() is the administrator folder in the back end, but the site root when the site shows this layout
	if ($base === 'base') throw new RuntimeException($path . ' is loaded relative to the current application, so the site requests a file that does not exist');
	$map = ['administrator/components/com_flexicontent/' => 'admin/', 'components/com_flexicontent/' => 'site/'];
	foreach ($map as $installed => $repo)
	{
		if (str_starts_with($path, $installed))
		{
			if (!is_file($root . '/' . $repo . substr($path, strlen($installed)))) throw new RuntimeException('Missing script: ' . $path);
			$found++;
			continue 2;
		}
	}
	throw new RuntimeException('Unknown script location: ' . $path);
}
if (!$found) throw new RuntimeException('No component script checked');
echo "PASS: the file manager layout loads its scripts from paths that exist for both the back end and the site\n";
