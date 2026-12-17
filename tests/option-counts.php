<?php
// Small static options must retain item-level DISTINCT semantics and per-filter fallback.
if (PHP_SAPI !== 'cli') exit;
$src = file_get_contents(dirname(__DIR__) . '/site/classes/flexicontent.fields.php');
$a = strpos($src, 'private static function primeFacetCounts(');
$b = strpos($src, 'static function getFilterValues(', $a);
if ($a === false || $b === false) throw new RuntimeException('Missing facet methods');
eval('class OptionsTest { public static $facetCandidates = [];'
	. str_replace('private static function', 'public static function', substr($src, $a, $b-$a)) . '}');
function verifyOptions($ok, $message) {
	if (!$ok) throw new RuntimeException($message);
}
$db = new class {
	public $sql = '', $rows = [];
	function quote($v) { return "'".$v."'"; }
	function setQuery($q) { $this->sql = $q; return $this; }
	public $ranges = [], $probes = 0;
	function loadObjectList($key = null) {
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
	3=>(object)['other'=>1,'kinds'=>1,'n0'=>1],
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
OptionsTest::primeFacetCounts($db,$scope.' AND active=1',$tail,2,[],$cache,["a'b"=>1]);
verifyOptions(!str_contains($db->sql,"a'b") && str_contains($db->sql, 'GROUP BY fi.field_id, fi.value'), 'complex options use regular grouping');
$db->ranges = [(object)['lo'=>'4','hi'=>'6'],(object)['lo'=>'8','hi'=>'8']];
$dense = str_replace('iids_0', 'iids_1', $scope);
$probe = OptionsTest::compactFacetScope($db, $dense);
verifyOptions(str_ends_with($probe, ' AND (fi.item_id BETWEEN 4 AND 6 OR fi.item_id BETWEEN 8 AND 8)'), 'preserve hidden item gap');
verifyOptions(str_contains($db->sql, 'LIMIT 17') && str_contains($db->sql, 'FROM fc_view_iids_1'), 'bounded probe');
verifyOptions(OptionsTest::compactFacetScope($db, $dense) === $probe && $db->probes === 2, 'one probe per scope');
$custom = $dense.' AND fi.item_id <> 5';
verifyOptions(OptionsTest::compactFacetScope($db, $custom) === $custom && $db->probes === 2, 'extra predicates unchanged');
foreach ([array_fill(0,17,(object)['lo'=>1,'hi'=>2]), false, []] as $i=>$rows) {
	$db->ranges = $rows;
	$test = str_replace('iids_0', 'iids_'.($i+2), $scope);
	verifyOptions(OptionsTest::compactFacetScope($db, $test) === $test, 'fragmentation, failure or empty');
}
echo "Option counts, chunk boundaries, visibility scope and fallbacks passed\n";
