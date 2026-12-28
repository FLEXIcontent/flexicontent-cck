<?php
/**
 * Image field, option "use the first image as intro / full image": the paths that are stored in the article are the ones
 * of the thumbnails. In media manager mode the value of the field is a path (images/folder/file.jpg), and the stored
 * thumbnail path had that whole path after "m_". Runs the real lines of the plugin.
 *
 *   php tests/image-first-as-intro-path.php
 */
error_reporting(E_ALL);
$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/plugins/flexicontent_fields/image/image.php'));
$from = strpos($code, "\t\t\t\tlist(\$file_path, \$src_path, \$dest_path, \$field_index, \$extra_prefix) = \$this->getThumbPaths(\$field, \$item, \$value, \$relative = true);\n");
$to   = strpos($code, "\t\t\t\t\$item->images->image_intro = \$thumb_M;", (int) $from);
if (!$from || !$to) throw new RuntimeException('The lines of the option were not found');

$run = new class {
	public $paths;
	public function getThumbPaths($field, $item, $value, $rel) { return $this->paths; }
	public function run($lines, $value) { $field = $item = null; eval($lines); return array($thumb_M, $thumb_L); }
};
$lines = preg_replace('#/\*.*?\*/#s', '', substr($code, $from, $to - $from));
$failed = 0; $count = 0;

foreach (array(
	'media manager mode'                 => array(array('', '', 'images/thumbs/mediaman/1487544a2f/', '', ''), 'images/tours/ridge.jpg', 'images/thumbs/mediaman/1487544a2f/m_ridge.jpg'),
	'media manager mode, Windows server' => array(array('', '', 'images\\thumbs\\mediaman\\1487544a2f\\', '', ''), 'images/tours/ridge.jpg', 'images/thumbs/mediaman/1487544a2f/m_ridge.jpg'),
	'reusable images'                    => array(array('', '', 'images/thumbs/', '', ''), 'coast.png', 'images/thumbs/m_coast.png'),
	'reusable images, shared by fields'  => array(array('', '', 'images/thumbs/', '', 'fld12_'), 'coast.png', 'images/thumbs/m_fld12_coast.png'),
	'folder of the item'                 => array(array('', '', 'images/thumbs/item_5_field_12/', '', ''), 'coast.png', 'images/thumbs/item_5_field_12/m_coast.png'),
) as $case => list($paths, $original, $expected))
{
	$run->paths = $paths;
	$got = $run->run($lines, array('originalname' => $original));
	$count++;
	if ($got !== array($expected, str_replace('/m_', '/l_', $expected)))
	{
		$failed++;
		echo "FAILED: $case\n  expected " . json_encode($expected) . "\n  found    " . json_encode($got) . "\n";
	}
}

echo $failed ? "$failed of $count cases failed\n" : "image-first-as-intro-path: $count cases passed\n";
exit($failed ? 1 : 0);
