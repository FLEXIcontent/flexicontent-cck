<?php
/** The list query of the relation fields: a visitor of the site gets only items that he may open, unless the field option allows the other ones. */
class DatabaseInterface {}
class Registry
{
	public function __construct(private array $data = array()) {}
	public function get($key, $default = null) { return $this->data[$key] ?? $default; }
}
class Factory
{
	public static $client = 'site';
	public static function getApplication() { return new self; }
	public static function getContainer() { return new self; }
	public function get($class) { return $this; }
	public function getIdentity() { return (object) array('id' => 0); }
	public function isClient($name) { return self::$client === $name; }
	public function getLanguage() { return $this; }
	public function getTag() { return 'en-GB'; }
	public function Quote($text) { return "'" . $text . "'"; }
	public function getNullDate() { return '0000-00-00 00:00:00'; }
}
class_alias(Factory::class, 'Joomla\CMS\Factory');
class flexicontent_security
{
	public static function viewableItemConditions($user, $item = 'i', $type = 'ty')
	{
		return array($item . '.access IN (0,1)', '(' . $type . '.id IS NULL OR ' . $type . '.access IN (0,1))', $item . '.catid IN (5)');
	}
}
class flexicontent_db
{
	public static function buildItemOrderBy($params, &$order) { $order = array(1 => 'date', 2 => ''); return ' ORDER BY i.created DESC'; }
}

$source = file_get_contents(__DIR__ . '/../site/classes/flexicontent.fields.php');
$start = strpos($source, 'static function createItemsListSQL(');
$end = strpos($source, 'static function createItemsListHTML(', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing list query method');
eval('class FlexicontentFields { ' . substr($source, $start, $end - $start) . ' }');

$item = (object) array('id' => 7, 'language' => '*', 'created_by' => 3);
$ids = array(11 => true, 12 => true);
$sql = static function ($client, array $params, array $options = array()) use ($item, $ids) {
	Factory::$client = $client;
	$opt = (object) $options;
	$main = FlexicontentFields::createItemsListSQL(new Registry($params), $ids, (object) array('id' => 1), $item, $opt);
	return array($main, $opt->count_query ?? '');
};
$limited = static fn($query) => strpos($query, 'i.access IN (0,1)') !== false && strpos($query, 'i.catid IN (5)') !== false
	&& strpos($query, 'LEFT JOIN #__flexicontent_types AS ty ON ty.id = ext.type_id') !== false && strpos($query, 'ty.access IN (0,1)') !== false;

[$main, $count] = $sql('site', array('itemcount' => 5));
if (!$limited($main) || !$limited($count)) throw new RuntimeException('The site list and its total must be limited to viewable items');
[$total] = $sql('site', array(), array('return_items_array' => 3));
if (!$limited($total)) throw new RuntimeException('The count-only query must be limited too');
[$main, $count] = $sql('site', array('relitem_show_noauth' => 1, 'itemcount' => 5));
if (strpos($main, ' AND  i.access IN') !== false || strpos($count, 'i.access IN') !== false) throw new RuntimeException('The field option must list every related item');
if (strpos($main, ', MAX(CASE WHEN i.access IN (0,1) AND (ty.id IS NULL OR ty.access IN (0,1)) AND i.catid IN (5) THEN 0 ELSE 1 END) AS fc_noaccess') === false)
	throw new RuntimeException('With the field option the items that the visitor may not open must be marked');
[$main] = $sql('administrator', array());
if (strpos($main, 'i.access IN') !== false) throw new RuntimeException('The backend list is not limited by view levels');
[$main] = $sql('site', array(), array('isform' => 1));
if (strpos($main, 'i.access IN') !== false) throw new RuntimeException('The item form keeps its own rules');

foreach (array('relation/relation.xml', 'relation_reverse/relation_reverse.xml') as $xml)
{
	if (strpos(file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/' . $xml), 'name="relitem_show_noauth" type="radio" default="0"') === false)
	{
		throw new RuntimeException("$xml: the option is missing or not off by default");
	}
}
$ini = parse_ini_file(__DIR__ . '/../plugins/flexicontent_fields/relation/en-GB.plg_flexicontent_fields_relation.ini', false, INI_SCANNER_RAW);
if (empty($ini['FLEXI_RIFLD_SHOW_NOAUTH_ITEMS']) || empty($ini['FLEXI_RIFLD_SHOW_NOAUTH_ITEMS_DESC'])) throw new RuntimeException('The option has no text');

// Rendering: a marked (teaser) row gets its escaped title and link only, the other rows keep the configured HTML
$fields = file_get_contents(__DIR__ . '/../site/classes/flexicontent.fields.php');
foreach (array(
	'empty($row->fc_noaccess) ? $row : self::teaserListItem($row)' => 'restricted rows must be reduced when they are loaded',
	"array('id', 'title', 'alias', 'catid', 'language', 'type_id', 'state', 'access', 'catidlist', 'cataliaslist', 'fc_noaccess')" => 'a teaser row keeps a fixed list of properties',
	'if ($full_list) FlexicontentFields::getFieldDisplay($full_list,' => 'fields are rendered only for items that the visitor may open',
) as $code => $why)
{
	if (strpos($fields, $code) === false) throw new RuntimeException("List rendering: $why");
}
$teaser = strpos($fields, 'if (!empty($result->fc_noaccess))', strpos($fields, 'static function createItemsListHTML('));
$replace = strpos($fields, 'FlexicontentFields::doQueryReplacements($curr_relitem_html', $teaser ?: 0);
if (!$teaser || !$replace || strpos(substr($fields, $teaser, $replace - $teaser), 'continue;') === false) throw new RuntimeException('A teaser row must skip the replacements of item properties and fields');
$relation = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/relation/relation.php');
if (strpos($relation, '$this->parseRelatedItems($values, 0, $itemids_sets)') === false) throw new RuntimeException('The display limit must be applied by the list query, after the access rules');
echo "Related items access rules passed\n";
