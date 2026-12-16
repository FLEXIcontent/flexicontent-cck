<?php
class FlexicontentFields
{
    public static $bodies = [];
    public static function getItemFields($items, $vars)
    {
        $row = $items[0];
        self::$bodies[] = $row->introtext . (!empty($row->force_full) ? $row->fulltext : '');
    }
}

$source = file_get_contents(dirname(__DIR__) . '/admin/views/itemcompare/view.html.php');
$start = strpos($source, '$rows[$version]->version_id');
$end = strpos($source, '$model->getVersionList()', $start);
$version = 4;
$rows = [
    0 => (object) ['introtext' => 'Intro ', 'fulltext' => 'current'],
    4 => (object) ['introtext' => 'Intro ', 'fulltext' => 'previous'],
];
eval(substr($source, $start, strrpos(substr($source, 0, $end), ';') - $start + 1));
if (FlexicontentFields::$bodies !== ['Intro current', 'Intro previous']) {
    throw new RuntimeException('Both field loads must include the text after Read More');
}
