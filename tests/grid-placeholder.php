<?php
/** The bundled grid fallback has a known ratio. Other images retain their own dimensions. */
$src = str_replace("\r", '', file_get_contents(__DIR__ . '/../site/templates/grid/category_items.php'));
if (!preg_match('/^\tfunction fc_cat_make_picture\(.*?^\t\}$/ms', $src, $match)) {
	throw new RuntimeException('Missing grid picture renderer');
}
eval($match[0]);
$path = 'components/com_flexicontent/assets/images/image.png';
[$w, $h] = getimagesize(__DIR__ . '/../site/assets/images/image.png');
foreach ([
	[$path, 0, 0, $w, $h],
	['/' . $path, 0, 0, $w, $h],
	[$path, 110, 60, 110, 60],
	['images/custom.png', 0, 0, 0, 0],
	['images/custom.png', 75, 90, 75, 90],
	['//' . $path, 0, 0, 0, 0],
	['https://example.org/' . $path, 0, 0, 0, 0],
] as [$url, $width, $height, $expectW, $expectH]) {
	$html = fc_cat_make_picture('', $url, 'Sample', '', ' loading="lazy"', $width, $height, false);
	$attrs = $expectW ? 'width="' . $expectW . '" height="' . $expectH . '"' : '';
	if (($attrs && strpos($html, $attrs) === false) || (!$attrs && preg_match('/ (width|height)=/', $html))
		|| strpos($html, 'src="' . $url . '"') === false || strpos($html, 'loading="lazy"') === false) {
		throw new RuntimeException('Unexpected grid placeholder markup ' . $html);
	}
}
echo "Grid placeholder checks passed\n";
