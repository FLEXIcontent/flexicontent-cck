<?php
/**
 * File fields with the Media Manager: the file that is selected is shown at once, so the preview box has to exist for an
 * empty value too. Without a file it is hidden by CSS.
 *
 * Run: php tests/media-manager-preview.php
 */
$root = dirname(__DIR__);
foreach (array('file', 'mediafile') as $type)
{
	foreach (array('InlineBoxes', 'Table') as $layout)
	{
		$code = file_get_contents("$root/plugins/flexicontent_fields/$type/tmpl/field_$layout.php");
		if (!preg_match("/'preview' => 'true',/", $code)) throw new RuntimeException("$type, $layout: no preview box for an empty value");
		// The layout is included by the plugin, a class name without "use" would be looked up as \\ComponentHelper
		if (strpos($code, ' ComponentHelper::') && strpos($code, 'use Joomla\\CMS\\Component\\ComponentHelper;') === false)
		{
			throw new RuntimeException("$type, $layout: ComponentHelper is not imported");
		}
	}
}
foreach (array('site/assets/less/flexi_containers%s.less', 'site/assets/css/flexi_containers%s.css', 'site/assets/css/flexicontent%s.css',
	'admin/assets/css/flexicontentbackend%s.css') as $file)
{
	foreach (array('', '_rtl') as $rtl)
	{
		if (!strpos(file_get_contents($root . '/' . sprintf($file, $rtl)), '.fc_media_file_box .field-media-preview:has(> .field-media-preview-icon)'))
		{
			throw new RuntimeException('No rule for the empty preview box: ' . sprintf($file, $rtl));
		}
	}
}
echo "Media Manager preview passed\n";
