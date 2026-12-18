<?php
namespace Joomla\String {
	class StringHelper {
		static function strlen($s) { return mb_strlen($s); }
		static function strtolower($s) { return mb_strtolower($s); }
		static function substr($s, $start, $len) { return mb_substr($s, $start, $len); }
		static function strpos($s, $needle, $offset=0) { return mb_strpos($s, $needle, $offset); }
	}
}
namespace {
	if (PHP_SAPI !== 'cli') exit;
	$src = file_get_contents(dirname(__DIR__).'/site/helpers/search.php');
	$a = strpos($src, 'static function prepareSearchContent(');
	$b = strpos($src, 'static function decideCats(', $a);
	if ($a === false || $b === false) throw new RuntimeException('Missing snippet methods');
	eval('use Joomla\String\StringHelper; class FLEXIadvsearchHelper {' . substr($src, $a, $b - $a) . '}');
	$cases = [
		['', 12, ['test'], [''=>'']],
		['one two three', 3, [], [''=>'one&nbsp;...']],
		['one two three', 3, ['missing','absent'], ['absent'=>'one&nbsp;...']],
		['one two three rest', 3, ['three'], ['three'=>'...&nbsp;three&nbsp;...']],
		['zero 0', 32, ['0'], [0=>'zero 0&nbsp;...']],
		// Since PHP 8.3, the same capital sigma can lowercase differently at the end of a chunk.
		['ΚΟΣΜΟΣ', 3, ['ΚΟΣ'], ['ΚΟΣ'=>'ΚΟΣ&nbsp;...']],
		['a {tag}<script>bad</script> text', 200, ['TEXT'], ['TEXT'=>'a  text&nbsp;...']],
		['small <b>title</b>', 200, ['other'], [''=>'small <b>title</b>']],
		['a bcde fghi more', 3, ['de','a','hi'], ['a'=>'a bcde&nbsp;...', 'hi'=>'...&nbsp;fghi&nbsp;...', 'de'=>'a bcde&nbsp;...']],
		["a b \u{81fa}\u{7063} c d", 3, ["\u{7063}"], ["\u{7063}"=>"...&nbsp;\u{81fa}\u{7063} c&nbsp;..."]],
	];
	foreach ($cases as $i=>[$text,$length,$words,$expected]) {
		$result = FLEXIadvsearchHelper::prepareSearchContent($text,$length,$words);
		if ($expected !== $result) throw new RuntimeException('Case '.$i.' '.json_encode($result));
	}
	$pos = null;
	$direct = FLEXIadvsearchHelper::_smartSubstr('one two three',3,'two',$pos);
	if ($pos !== 0 || $direct !== '...&nbsp;two&nbsp;...') throw new RuntimeException('Public snippet helper');
	echo "Search fallback, duplicate positions, markup, Unicode and direct helper passed\n";
}
