<?php
define('_JEXEC',1);
require __DIR__ . '/../admin/helpers/findervisibility.php';
use FlexicontentFinderVisibility as Visibility;

function verifyFinder($condition, $message)
{
	if (!$condition) throw new RuntimeException($message);
}

foreach (['type', 'category'] as $scope)
{
	$row = (object) ['id'=>3, 'access'=>1, 'published'=>1, 'parent_id'=>4, 'title'=>'Original'];
	Visibility::rememberVisibility($scope, $row);
	$row->title = 'New';
	$row->description = 'Updated';
	verifyFinder(Visibility::visibilityUnchanged($scope, $row), 'Metadata is not a visibility change');
	verifyFinder(!Visibility::visibilityUnchanged($scope, clone $row), 'No cross-record suppression');
	foreach ($scope === 'type' ? ['id','access','published'] : ['id','access','published','parent_id'] as $field)
	{
		$row->$field++;
		verifyFinder(!Visibility::visibilityUnchanged($scope, $row), 'Missed ' . $field);
		Visibility::rememberVisibility($scope, $row);
	}
	Visibility::forgetVisibility($row);
	verifyFinder(!Visibility::visibilityUnchanged($scope, $row), 'Retry should be possible');
}
Visibility::rememberVisibility('category', $row, true);
verifyFinder(Visibility::visibilityUnchanged('category', $row), 'Repeated FLEXIcontent save');
verifyFinder(!Visibility::visibilityUnchanged('category', $row, true), 'Allow final native ACL correction');

$db = new class {
	public $sql = [], $query;
	function getQuery($new) { return $this; }
	function quote($v) { return "'" . str_replace("'", "''", $v) . "'"; }
	function quoteName($name) { return chr(96).$name.chr(96); }
	function update($table) { $this->query = 'UPDATE '.$table; return $this; }
	function set($s) { $this->query .= ' '.$s; return $this; }
	function where($s) { $this->query .= ' WHERE '.$s; return $this; }
	function setQuery($q) { return $this; }
	function execute() { $this->sql[]=$this->query; }
};
$links=[];
Visibility::writeLinks($db, $links);
for ($i=1;$i<=501;$i++) $links['item-'.$i]=['access'=>$i%3, 'state'=>1, 'publish_start_date'=>$i%2 ? null : '2024-01-01 00:00:00'];
Visibility::writeLinks($db, $links);
verifyFinder(count($db->sql)===2 && !str_contains($db->sql[0], "'item-501'"), '500-link chunks');
verifyFinder(str_contains($db->sql[0], "WHEN 'item-1' THEN NULL") && str_contains($db->sql[0], "WHEN 'item-2' THEN '2024-01-01 00:00:00'"), 'Start date and null handling');
verifyFinder(str_contains($db->sql[1], "WHERE url IN ('item-501')"), 'Keep update scoped to its URL');
echo "Finder visibility changes and write batches passed\n";
