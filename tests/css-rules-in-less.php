<?php
/**
 * Style rules that were once only in the compiled CSS, and were lost when it was compiled again from the LESS sources:
 * they have to be in both. Compiles the sources with the LESS compiler of the component.
 *
 * Run: php tests/css-rules-in-less.php
 */
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
define('_JEXEC', 1);
$root = dirname(__DIR__);
require_once $root . '/site/librairies/lessphp/lessc.inc.php';

$normal = static function ($css) {
	return preg_replace(array('~/\*.*?\*/~s', '~\s+~', '~\s*([{};:,>])\s*~', '~;}~'), array('', ' ', '$1', '}'), $css);
};
$rules = array(
	'file buttons beside each other' => array('site/assets', 'flexi_shared', '.fcfile_actions{margin:4px;clear:both;display:inline-flex;flex-wrap:wrap;gap:4px;'),
	'file buttons as wide as their text' => array('site/assets', 'flexi_shared', '.fcfile_actions>button,.fcfile_actions>input,.fcfile_actions>form>input{margin:0;width:fit-content !important;'),
	'check-in button beside the title' => array('admin/assets', 'j4x', '#flexicontent .fcmanlist td.col_title>a.btn.btn-micro{display:inline-flex}'),
	'field picker above the controls' => array('admin/assets', 'flexi_backend', '.container_fcfield-inner .choices.is-open{z-index:1000}'),
	'field picker as wide as its text' => array('admin/assets', 'flexi_backend', 'max-width:min(520px,90vw)}'),
);
$compiled = array();

foreach ($rules as $label => $rule)
{
	foreach (array('', '_rtl') as $rtl)
	{
		$less = "$root/$rule[0]/less/$rule[1]$rtl.less";
		if (!isset($compiled[$less]))
		{
			$compiler = new lessc;
			$compiler->setImportDir(array(dirname($less) . '/', "$root/$rule[0]/less/include/", "$root/site/assets/less/"));
			$compiled[$less] = $normal($compiler->compileFile($less));
		}
		if (strpos($compiled[$less], $rule[2]) === false) throw new RuntimeException("Not in $rule[1]$rtl.less: $label");
		if (strpos($normal(file_get_contents("$root/$rule[0]/css/$rule[1]$rtl.css")), $rule[2]) === false) throw new RuntimeException("Not in $rule[1]$rtl.css: $label");
	}
}

// The files that are loaded by the pages contain the parts
foreach (array('', '_rtl') as $rtl)
{
	$site  = $normal(file_get_contents("$root/site/assets/css/flexicontent$rtl.css"));
	$admin = $normal(file_get_contents("$root/admin/assets/css/flexicontentbackend$rtl.css"));
	foreach ($rules as $label => $rule)
	{
		if ($rule[1] === 'flexi_shared' && strpos($site, $rule[2]) === false) throw new RuntimeException("Not in flexicontent$rtl.css: $label");
		if ($rule[1] !== 'j4x' && strpos($admin, $rule[2]) === false) throw new RuntimeException("Not in flexicontentbackend$rtl.css: $label");
	}
}
echo "CSS rules in LESS passed\n";
