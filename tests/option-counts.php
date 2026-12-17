<?php
// Small static options must retain item-level DISTINCT semantics and per-filter fallback.
if (PHP_SAPI !== 'cli') exit;
$src = file_get_contents(dirname(__DIR__) . '/site/classes/flexicontent.fields.php');
$a = strpos($src, 'private static function primeFacetCounts(');
$b = strpos($src, 'static function getFilterValues(', $a);
if ($a === false || $b === false) throw new RuntimeException('Missing facet methods');
// Each class has its own per-request limits (16 batches, 32 cached fields).
foreach (['OptionsTest', 'OptionsTestLists', 'OptionsTestStrays'] as $class)
{
	eval('class ' . $class . ' { public static $facetCandidates = [];'
		. str_replace('private static function', 'public static function', substr($src, $a, $b-$a)) . '}');
}
function verifyOptions($ok, $message) {
	if (!$ok) throw new RuntimeException($message);
}
$db = new class {
	public $sql = '', $rows = [];
	function quote($v) { return "'".$v."'"; }
	function setQuery($q) { $this->sql = $q; return $this; }
	public $ranges = [], $probes = 0, $strays = [], $strayQueries = 0, $straySql = '';
	function loadObjectList($key = null) {
		if (str_contains($this->sql, ' AS fc_lo')) {
			++$this->strayQueries;
			$this->straySql = $this->sql;
			if ($this->strays === false) throw new RuntimeException('database error');
			return $this->strays;
		}
		if (str_contains($this->sql, 'DENSE_RANK()')) {
			++$this->probes;
			if ($this->ranges === false) throw new RuntimeException('probe unavailable');
			return $this->ranges;
		}
		if ($this->rows === false) throw new RuntimeException('database error');
		return $this->rows;
	}
};
OptionsTest::$facetCandidates = array_fill(1, 20, 'red::Red%% blue::Blue%% 0::None');
OptionsTest::$facetCandidates[21] = 'other';
$scope = 'SELECT fi.value AS value, fi.value AS text, COUNT(DISTINCT fi.item_id) as found FROM #__flexicontent_fields_item_relations AS fi WHERE 1 AND fi.item_id IN(SELECT id FROM fc_view_iids_0)';
$tail = ' GROUP BY value ';
$key = fn($id) => hash('sha256', $scope.' AND fi.field_id ='.$id.$tail);
$codes = ['red'=>true, 'blue'=>true, 0=>true];
$cache = [];
$db->rows = [
	2=>(object)['other'=>0,'kinds'=>2,'n0'=>3,'n1'=>0,'n2'=>8],
	3=>(object)['other'=>1,'kinds'=>1,'n0'=>1,'n1'=>0,'n2'=>0],
	4=>(object)['other'=>0,'kinds'=>1,'n0'=>1,'n1'=>1,'n2'=>0],
];
OptionsTest::primeFacetCounts($db,$scope,$tail,2,[1=>'active'],$cache,$codes);
verifyOptions(str_contains($db->sql, 'IN (2,3,4,5,6,7,8,9,10,11)') && str_contains($db->sql, 'IN(SELECT id FROM fc_view_iids_0)'), 'same scope, active field excluded');
verifyOptions(str_contains($db->sql,'COUNT(DISTINCT IF(') && !str_contains($db->sql,'GROUP BY fi.field_id, fi.value'), 'distinct IDs without text ordering');
verifyOptions($cache[$key(2)]['red']->found===3 && !isset($cache[$key(2)]['blue']) && $cache[$key(2)][0]->found===8, 'counts including zero key');
verifyOptions(!isset($cache[$key(1)]) && !isset($cache[$key(3)]) && !isset($cache[$key(4)]), 'unrecognised keys and collation collisions fall back');
verifyOptions($cache[$key(5)]===[] && !isset($cache[$key(21)]), 'empty data and unrelated field');
$db->rows = false;
OptionsTest::primeFacetCounts($db,$scope,$tail,14,[1=>'active'],$cache,$codes);
verifyOptions(str_contains($db->sql,'IN (12,13,14,15,16,17,18,19,20)') && !isset($cache[$key(14)]), 'bounded second batch and SQL fallback');
$db->rows = [];
// A list that cannot be compared code by code runs no shared query: each such field keeps its own.
$before = $cache;
$db->sql = '';
OptionsTest::primeFacetCounts($db,$scope.' AND active=1',$tail,2,[],$cache,["a\nb"=>1]);
verifyOptions($db->sql === '' && $cache === $before, 'control characters leave each field to its own query');
OptionsTestLists::$facetCandidates = OptionsTest::$facetCandidates;
OptionsTestStrays::$facetCandidates = OptionsTest::$facetCandidates;
$cache = [];
$db->sql = '';
OptionsTestLists::primeFacetCounts($db,$scope.' AND active=2',$tail,2,[],$cache,[str_repeat('k', 65)=>1]);
verifyOptions($db->sql === '' && $cache === [], 'a code longer than the compared prefix leaves each field to its own query');
$cache = [];
$db->sql = '';
OptionsTestLists::primeFacetCounts($db,$scope.' AND active=3',$tail,2,[],$cache,array_fill_keys(array_map(fn($i) => 'o'.$i, range(1, 33)), 1));
verifyOptions($db->sql === '' && $cache === [], 'more than 32 options leave each field to its own query');
// A long list shown first must not count the short lists of the same form for them:
// a query over unlike fields can name "red" as "Red", and that option would vanish.
$mixed = 'OptionsTestMixed';
eval('class ' . $mixed . ' { public static $facetCandidates = [];'
	. str_replace('private static function', 'public static function', substr($src, $a, $b-$a)) . '}');
$long = implode('%% ', array_map(fn($i) => 'c'.$i.'::C'.$i, range(1, 33)));
$mixed::$facetCandidates = [30=>$long, 31=>'red::Red%% blue::Blue', 32=>'red::Red%% blue::Blue', 33=>''];
$cache = [];
$db->sql = '';
$mixed::primeFacetCounts($db,$scope,$tail,30,[],$cache,array_fill_keys(array_map(fn($i) => 'c'.$i, range(1, 33)), 1));
$mixed::primeFacetCounts($db,$scope,$tail,33,[],$cache,['red'=>1]);
verifyOptions($db->sql === '' && $cache === [], 'a long or database-driven list counts no other field');
$db->rows = [31=>(object)['other'=>0,'kinds'=>1,'n0'=>4,'n1'=>0], 32=>(object)['other'=>0,'kinds'=>2,'n0'=>1,'n1'=>2]];
$mixed::primeFacetCounts($db,$scope,$tail,31,[],$cache,['red'=>1, 'blue'=>1]);
verifyOptions(str_contains($db->sql, 'IN (31,32)') && array_keys($cache) === [$key(31), $key(32)] && $cache[$key(31)]['red']->found === 4,
	'the short lists after it are still counted together, without the long list');
$db->rows = [];
$cache = [];
OptionsTestLists::primeFacetCounts($db,$scope.' AND active=4',$tail,2,[],$cache,array_fill_keys(array_map(fn($i) => 'o'.$i, range(1, 32)), 1));
verifyOptions(str_contains($db->sql, ' AS n31') && !str_contains($db->sql, 'GROUP BY fi.field_id, fi.value'), '32 options are counted without text ordering');
$cache = [];
OptionsTestLists::primeFacetCounts($db,$scope.' AND active=5',$tail,2,[],$cache,['New York'=>1, "caf\u{e9}"=>1, 'x.y'=>1]);
verifyOptions(str_contains($db->sql, "= 'New York'") && str_contains($db->sql, "= 'caf\u{e9}'") && !str_contains($db->sql, 'GROUP BY fi.field_id, fi.value'), 'spaces, dots and accents are compared as bytes');

// Values that are no longer options are read on their own and merged.
$stray = fn($id, $value, $found, $lo = null, $hi = null, $len = null) => (object) ['fc_field'=>$id, 'fc_lo'=>$lo ?? $value, 'fc_hi'=>$hi ?? $value, 'fc_len'=>$len ?? strlen($value), 'value'=>$value, 'text'=>$value, 'found'=>$found];
$run = function ($rows, $strays, $tag) use ($db, $scope, $tail, $codes) {
	$cache = [];
	$db->rows = $rows; $db->strays = $strays; $db->strayQueries = 0;
	$sc = $scope.' AND tag='.$tag;
	OptionsTestStrays::primeFacetCounts($db,$sc,$tail,2,[1=>'active'],$cache,$codes);
	return [$cache, fn($id) => hash('sha256', $sc.' AND fi.field_id ='.$id.$tail)];
};
$rows = [
	2=>(object)['other'=>1,'kinds'=>3,'n0'=>3,'n1'=>0,'n2'=>8],
	3=>(object)['other'=>0,'kinds'=>1,'n0'=>0,'n1'=>4,'n2'=>0],
	4=>(object)['other'=>1,'kinds'=>4,'n0'=>1,'n1'=>1,'n2'=>0],
	5=>(object)['other'=>1,'kinds'=>2,'n0'=>1,'n1'=>1,'n2'=>0],
	6=>(object)['other'=>1,'kinds'=>60,'n0'=>1,'n1'=>0,'n2'=>0],
];
[$c, $k] = $run($rows, [$stray(2,'old',2), $stray(4,'x y',1), $stray(4,'7',5)], 1);
verifyOptions($db->strayQueries === 1 && str_contains($db->straySql, 'fi.field_id IN (2,4)') && str_contains($db->straySql, "IN ('red','blue','0'), 0, 1) = 1")
	&& str_contains($db->straySql, 'IN(SELECT id FROM fc_view_iids_0)') && str_contains($db->straySql, 'GROUP BY fi.field_id, fi.value'), 'one narrow query for the fields that need it');
verifyOptions(array_keys($c[$k(2)]) === ['red', 0, 'old'] && $c[$k(2)]['old']->found === 2 && $c[$k(2)]['red']->found === 3
	&& array_keys(get_object_vars($c[$k(2)]['old'])) === ['value','text','found'], 'leftover value merged with the option counts');
verifyOptions(array_keys($c[$k(4)]) === ['red', 'blue', 'x y', 7] && $c[$k(4)][7]->found === 5, 'several leftover values, numeric key kept');
verifyOptions($c[$k(3)]['blue']->found === 4 && !isset($c[$k(5)]) && !isset($c[$k(6)]), 'clean field kept, collision and long tail left to the original query');
foreach ([
	'two spellings in one group' => [$stray(2,'old',2,'OLD','old')],
	'value longer than the compared prefix' => [$stray(2,str_repeat('z',65),2)],
	'more groups than expected' => [$stray(2,'old',2), $stray(2,'older',1)],
	'fewer groups than expected' => [],
	'empty value group' => [(object)['fc_field'=>2,'fc_lo'=>null,'fc_hi'=>null,'fc_len'=>null,'value'=>null,'text'=>null,'found'=>1]],
	'value equal to an option key' => [$stray(2,'red',2)],
	'database error' => false,
] as $case => $strays)
{
	[$c, $k] = $run([2=>$rows[2], 3=>$rows[3]], $strays, 'c' . crc32($case));
	verifyOptions(!isset($c[$k(2)]) && isset($c[$k(3)]), 'no partial result: ' . $case);
}
[$c, $k] = $run([2=>$rows[2]], [$stray(9,'old',2)], 3);
verifyOptions(!isset($c[$k(2)]), 'unexpected field discards the attempt');
$db->rows = []; $db->strays = [];
$db->ranges = [(object)['lo'=>'4','hi'=>'6'],(object)['lo'=>'8','hi'=>'8']];
$dense = str_replace('iids_0', 'iids_1', $scope);
$seen = $db->probes;
$probe = OptionsTest::compactFacetScope($db, $dense);
verifyOptions(str_ends_with($probe, ' AND (fi.item_id BETWEEN 4 AND 6 OR fi.item_id BETWEEN 8 AND 8)'), 'preserve hidden item gap');
verifyOptions(str_contains($db->sql, 'LIMIT 17') && str_contains($db->sql, 'FROM fc_view_iids_1'), 'bounded probe');
verifyOptions(OptionsTest::compactFacetScope($db, $dense) === $probe && $db->probes === $seen + 1, 'one probe per scope');
$custom = $dense.' AND fi.item_id <> 5';
verifyOptions(OptionsTest::compactFacetScope($db, $custom) === $custom && $db->probes === $seen + 1, 'extra predicates unchanged');
foreach ([array_fill(0,17,(object)['lo'=>1,'hi'=>2]), false, []] as $i=>$rows) {
	$db->ranges = $rows;
	$test = str_replace('iids_0', 'iids_'.($i+2), $scope);
	verifyOptions(OptionsTest::compactFacetScope($db, $test) === $test, 'fragmentation, failure or empty');
}
echo "Option counts, leftover values, long lists, chunk boundaries, visibility scope and fallbacks passed\n";
