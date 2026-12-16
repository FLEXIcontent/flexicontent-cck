<?php
/**
 * Inline FaLang language tabs (#383): the inputs of a tab fill their box in the LESS sources and in every shipped
 * stylesheet, left-to-right and right-to-left, site and administrator. The item form caps its text inputs at 600px
 * (#flexicontent form input.fcfield_textval, the same specificity), so the tab rule lifts that cap as well.
 * Static check only; the geometry needs a browser. Set FC_TEST_VERBOSE=1 to list every check.
 */
$root = dirname(__DIR__);
$checks = 0;
$failures = array();
$verbose = (bool) getenv('FC_TEST_VERBOSE');
$check = function ($condition, $message, $detail = '') use (&$checks, &$failures, $verbose) {
	$checks++;
	if (!$condition) $failures[] = $message . ($detail !== '' ? ' [' . $detail . ']' : '');
	if ($verbose) echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
};

/** The declarations of a rule body, trimmed, in order */
function declarations($body) {
	return array_values(array_filter(array_map(static function ($line) { return preg_replace('/\s+/', ' ', trim($line)); }, explode(';', preg_replace('#/\*.*?\*/#s', '', $body))), 'strlen'));
}

/** The tab box rule and its input rule: selector prefix and declarations, from LESS (nested) or CSS (flat) */
function tabRules($text, $less) {
	if ($less) {
		if (!preg_match('/(?:^|[\n}])\s*([^\n{}]*?)\.fc-tabbed-field-box\s*\{([^{}]*?)textarea,\s*>\s*input\s*\{([^{}]*)\}\s*\}/s', $text, $m)) return null;
		return array('scope' => trim($m[1]), 'box' => declarations($m[2]), 'input' => declarations($m[3]));
	}
	if (!preg_match('/(?:^|[\n}])\s*([^\n{},]*?)\.fc-tabbed-field-box\s*\{([^{}]*)\}/s', $text, $box)) return null;
	$scope = preg_quote(trim($box[1]), '/');
	if (!preg_match('/(?:^|[\n}])\s*' . $scope . '\s*\.fc-tabbed-field-box textarea,\s*' . $scope . '\s*\.fc-tabbed-field-box > input\s*\{([^{}]*)\}/s', $text, $input)) return null;
	return array('scope' => trim($box[1]), 'box' => declarations($box[2]), 'input' => declarations($input[1]));
}

$sources = array(
	'site/assets/less/flexi_shared.less' => array('site/assets/css/flexi_shared.css', 'site/assets/css/flexicontent.css', 'admin/assets/css/flexicontentbackend.css'),
	'site/assets/less/flexi_shared_rtl.less' => array('site/assets/css/flexi_shared_rtl.css', 'site/assets/css/flexicontent_rtl.css', 'admin/assets/css/flexicontentbackend_rtl.css'),
);
foreach ($sources as $lessFile => $cssFiles) {
	$lessRules = null;
	foreach (array_merge(array($lessFile), $cssFiles) as $file) {
		$text = @file_get_contents($root . '/' . $file);
		if ($text === false) throw new RuntimeException('Missing ' . $file);
		$isLess = substr($file, -5) === '.less';
		$rules = tabRules($text, $isLess);
		if ($isLess) $lessRules = $rules;
		$input = $rules['input'] ?? array();
		$has = static function ($pattern) use ($input) { return (bool) preg_grep($pattern, $input); };

		$check($rules !== null, "$file: the tab box rule and its textarea / > input rule are found");
		$check(!preg_match('/fc-tabbed-field-box[^{]*\{[^}]*width:\s*96%/s', $text), "$file: no tab input is 96% wide any more");
		$check(($rules['scope'] ?? '') === '#flexicontent form', "$file: the tab rules are scoped to #flexicontent form", $rules['scope'] ?? 'no rule');
		$check(!preg_match('/(?:^|[},]\s*)\.fc-tabbed-field-box\s*(?:\{|textarea|> input)/m', $text), "$file: no unscoped .fc-tabbed-field-box rule is left");
		$check($has('/^width: 100% !important$/'), "$file: the tab inputs are 100% wide", implode('; ', $input));
		$check($has('/^box-sizing: border-box( !important)?$/'), "$file: the tab inputs use border-box sizing, so their padding stays inside the box", implode('; ', $input));
		$check($has('/^max-width: none !important$/'), "$file: the tab inputs lift the item form's 600px max-width", implode('; ', $input));
		if (!$isLess) {
			$check($rules !== null && $lessRules !== null && $rules['box'] === $lessRules['box'] && $rules['input'] === $lessRules['input'],
				"$file: has the same tab declarations as $lessFile", json_encode(array('less' => $lessRules, 'css' => $rules)));
		}
	}
}

if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
echo $checks . " FaLang tab stylesheet checks passed\n";
