<?php
// Exercise the list decisions in the HTML view with an isolated template path.
define('DS', DIRECTORY_SEPARATOR);
define('JPATH_SITE', sys_get_temp_dir() . DS . 'fc-lists-' . bin2hex(random_bytes(6)));
$app = new class {
	public function getTemplate() { return 'example'; }
};
$model = new class {
	public function getChilds() { return ['child']; }
	public function getPeers($compact) { return [$compact ? 'short' : 'full']; }
};
$params = new class {
	public $options = [];
	public function get($key, $default = null) { return $this->options[$key] ?? $default; }
};
$src = file_get_contents(__DIR__ . '/../site/views/category/view.html.php');
$start = strpos($src, '$clayout =');
$end = strpos($src, '$items   =', $start);
if ($start === false || !$end) throw new RuntimeException('Category view block missing');
$block = substr($src, $start, $end - $start);
$check = function ($layout, $children, $peers, $options = []) use ($block, $model, $app, $params) {
	$params->options = ['clayout' => $layout] + $options;
	eval($block);
	if ($categories !== ($children ? ['child'] : []) || $peercats !== ($peers ? [$peers] : []))
	{
		throw new RuntimeException('Unexpected category data for ' . $layout);
	}
};
$base = JPATH_SITE . '/templates/example/html/com_flexicontent';
try
{
	mkdir($base . '/category', 0700, true);
	foreach (['grid', 'table', 'items-tabbed'] as $layout)
	{
		$check($layout, false, null);
		$check($layout, true, 'short', ['show_subcategories' => 1, 'show_peercategories' => 1]);
	}
	$check('faq', true, null);
	$check('custom', true, 'full');
	$check('table', true, 'full', ['category_fallback_layout' => 'custom']);
	mkdir($base . '/templates/grid', 0700, true);
	$check('grid', true, 'full');
	$check('table', true, 'full');
}
finally
{
	foreach (['/templates/grid', '/templates', '/category', ''] as $suffix)
	{
		if (is_dir($base . $suffix)) rmdir($base . $suffix);
	}
	foreach ([dirname($base), dirname($base, 2), dirname($base, 3), JPATH_SITE] as $dir)
	{
		if (is_dir($dir)) rmdir($dir);
	}
}
echo "Category list visibility and overrides OK\n";
