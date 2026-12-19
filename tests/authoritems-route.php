<?php
/** A native Joomla article loads the field plugin without the FLEXIcontent component bootstrap. */
define('_JEXEC', 1);
define('JPATH_SITE', sys_get_temp_dir() . '/fc-authoritems-' . bin2hex(random_bytes(6)));
define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
class FCField {}

$dir = JPATH_SITE . '/components/com_flexicontent/helpers';
mkdir($dir, 0700, true);
file_put_contents($dir . '/route.php', '<?php class FlexicontentHelperRoute {}');
try {
	require dirname(__DIR__) . '/plugins/flexicontent_fields/authoritems/authoritems.php';
	if (!class_exists('FlexicontentHelperRoute'))
	{
		throw new RuntimeException('The Author Items field cannot load the site route helper');
	}
} finally {
	unlink($dir . '/route.php');
	rmdir($dir);
	rmdir(dirname($dir));
	rmdir(dirname($dir, 2));
	rmdir(JPATH_SITE);
}
echo "Author Items route helper loaded without the component\n";
