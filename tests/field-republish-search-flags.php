<?php
/**
 * Unpublishing a field switches its search and filter off. The flags that were on are remembered, and after the field
 * is published again they can be switched back on with one click. Runs the real helper against a small stand-in table.
 *
 *   php tests/field-republish-search-flags.php
 */
namespace Joomla\CMS\Language {
	class Text { public static function _($key) { return $key; } public static function sprintf($key, ...$values) { return $key . ': ' . implode(' | ', $values); } }
}
namespace Joomla\CMS\Session {
	class Session { public static function getFormToken() { return 'tok'; } }
}
namespace {
	error_reporting(E_ALL);
	define('_JEXEC', 1);
	$root = dirname(__DIR__);
	require $root . '/site/classes/helpers/fieldsearch.php';

	/** The fields table: understands the three statements of the helper */
	final class FieldsTable
	{
		public $rows = array(), $sql = '', $affected = 0;
		public function quote($text) { return "'" . str_replace("'", "''", $text) . "'"; }
		public function setQuery($sql) { $this->sql = $sql; return $this; }
		public function getAffectedRows() { return $this->affected; }
		public function loadObjectList($key)
		{
			if (!preg_match('/WHERE id IN \(([\d,]+)\)$/', $this->sql, $m)) throw new RuntimeException('Unexpected: ' . $this->sql);
			$list = array();
			foreach (explode(',', $m[1]) as $id) if (isset($this->rows[$id])) $list[$id] = clone $this->rows[$id];
			return $list;
		}
		public function loadObject()
		{
			if (!preg_match('/^SELECT attribs FROM #__flexicontent_fields WHERE id = (\d+)$/', $this->sql, $m)) throw new RuntimeException('Unexpected: ' . $this->sql);
			return clone $this->rows[$m[1]];
		}
		public function execute()
		{
			if (!preg_match("/^UPDATE #__flexicontent_fields SET attribs = '(.*?)'((?:, \w+ = CASE WHEN \w+ IN \(0, -1\) THEN 2 ELSE \w+ END)*) WHERE id = (\d+)(.*)$/s", $this->sql, $m)) throw new RuntimeException('Unexpected: ' . $this->sql);
			$row = $this->rows[$m[3]]; $this->affected = 0;
			if (strpos($m[4], 'published = 1') !== false && (int) $row->published !== 1) return;
			if (preg_match('/checked_out = (\d+)\)$/', $m[4], $u) && $row->checked_out && $row->checked_out != $u[1]) return;
			$row->attribs = str_replace("''", "'", $m[1]);
			preg_match_all('/, (\w+) = CASE/', $m[2], $flags);
			foreach ($flags[1] as $flag) if (in_array((int) $row->$flag, array(0, -1), true)) $row->$flag = 2;
			$this->affected = 1;
		}
		/** What the list and the form do when a field is unpublished or published */
		public function setState($id, $state)
		{
			$row = $this->rows[$id];
			if ((int) $row->published === (int) $state) return;
			$row->published = $state;
			foreach (flexicontent_fieldsearch::FLAGS as $flag) $row->$flag = $state ? ((int) $row->$flag === 1 ? 2 : $row->$flag) : ((int) $row->$flag === 0 ? 0 : -1);
		}
	}

	$failed = 0; $count = 0;
	$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
		$count++;
		if ($expected === $actual) return;
		$failed++;
		echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
	};
	$field = static function ($id, $published, $flags, $attribs = '{"size":"30","empty":{},"list":[]}', $checked_out = 0) {
		return (object) array('id' => $id, 'label' => 'Field <' . $id . '>', 'published' => $published, 'attribs' => $attribs, 'checked_out' => $checked_out,
			'issearch' => $flags[0], 'isadvsearch' => $flags[1], 'isadvfilter' => $flags[2]);
	};
	$flags = static function ($row) { return array((int) $row->issearch, (int) $row->isadvsearch, (int) $row->isadvfilter); };
	$fs = 'flexicontent_fieldsearch';

	$db = new FieldsTable;
	$db->rows = array(
		1 => $field(1, 1, array(1, 0, 1)),            // search and filter on
		2 => $field(2, 1, array(0, 0, 0)),            // nothing on
		3 => $field(3, 1, array(2, 1, -1)),           // waiting for the indexer
		4 => $field(4, 1, array(1, 1, 1), '{"size":"30"}', 77),   // being edited by another user
		5 => $field(5, 0, array(0, 0, 0)),            // already unpublished
		6 => $field(6, 1, array(1, 0, 0), ''),        // no configuration yet
	);

	// 1. Unpublish: the flags that are on are remembered, the rest of the configuration is not touched
	$same(4, $fs::rememberBeforeUnpublish(array(1, 2, 3, 4, 5, 6, 99), $db), 'fields with something to remember');
	$same('{"size":"30","empty":{},"list":[],"search_flags_before_unpublish":"issearch,isadvfilter"}', $db->rows[1]->attribs, 'field 1: memory, other settings as they were');
	$same('{"size":"30","empty":{},"list":[]}', $db->rows[2]->attribs, 'field 2: nothing on, nothing remembered');
	$same(array('issearch', 'isadvsearch'), $fs::remembered($db->rows[3]->attribs), 'field 3: on and waiting counts, off and waiting does not');
	$same('{"size":"30","empty":{},"list":[]}', $db->rows[5]->attribs, 'field 5: was not published');
	$same('{"search_flags_before_unpublish":"issearch"}', $db->rows[6]->attribs, 'field 6: empty configuration');
	foreach (array(1, 2, 3, 4, 6) as $id) $db->setState($id, 0);
	$same(array(-1, 0, -1), $flags($db->rows[1]), 'field 1 after unpublishing');
	$same(array(), $fs::fieldsToRestore(array(1, 2, 3, 4, 5, 6), $db), 'nothing is offered while the fields are unpublished');

	// 2. The indexer runs (waiting-off becomes off), then the fields are published again: search and filter stay off
	foreach ($db->rows as $row) foreach ($fs::FLAGS as $flag) if ((int) $row->$flag === -1) $row->$flag = 0;
	foreach (array(1, 2, 3, 4, 6) as $id) $db->setState($id, 1);
	$same(array(0, 0, 0), $flags($db->rows[1]), 'field 1 after publishing: still off');
	$offer = $fs::fieldsToRestore(array(1, 2, 3, 4, 5, 6), $db);
	$same(array(1, 3, 4, 6), array_keys($offer), 'the fields that are offered');
	$same(array('issearch', 'isadvfilter'), $offer[1]->flags, 'field 1: what is offered');

	// 3. The notice names the fields (escaped) and its button carries them and the token
	$notice = $fs::notice(array($offer[1]));
	$same(true, strpos($notice, 'FLEXI_FIELD_SEARCH_STILL_OFF: <b>Field &lt;1&gt;</b>') === 0, 'notice for one field');
	$same(true, strpos($notice, 'href="index.php?option=com_flexicontent&amp;task=fields.restoresearch&amp;cid[]=1&amp;tok=1"') !== false, 'the button: ' . $notice);
	$same(true, strpos($fs::notice($offer), 'FLEXI_FIELDS_SEARCH_STILL_OFF: ') === 0 && substr_count($fs::notice($offer), 'cid[]=') === 4, 'notice for several fields');

	// 4. The button: flags go back on (waiting for the indexer), the memory is gone, a field that another user edits is left alone
	$same(array(1 => 'Field <1>', 3 => 'Field <3>', 6 => 'Field <6>'), $fs::restore(array(1, 2, 3, 4, 5, 6), 5, $db), 'the fields that were switched back on');
	$same(array(2, 0, 2), $flags($db->rows[1]), 'field 1: search and filter are on again');
	$same('{"size":"30","empty":{},"list":[]}', $db->rows[1]->attribs, 'field 1: configuration as at the start');
	$same(array(2, 2, 0), $flags($db->rows[3]), 'field 3');
	$same(array(0, 0, 0), $flags($db->rows[4]), 'field 4: locked by another user, untouched');
	$same(array(4), array_keys($fs::fieldsToRestore(array(1, 2, 3, 4, 5, 6), $db)), 'only the locked field is still offered');
	$same(array(), $fs::restore(array(1, 3, 6), 5, $db), 'a second click changes nothing');

	// 5. Unpublished again without the button: what was on at first stays remembered. Switched on by hand: no offer
	$db->rows[7] = $field(7, 1, array(1, 0, 0));
	$fs::rememberBeforeUnpublish(array(7), $db); $db->setState(7, 0); $db->setState(7, 1);
	$fs::rememberBeforeUnpublish(array(7), $db); $db->setState(7, 0); $db->rows[7]->issearch = 0; $db->setState(7, 1);
	$same(array('issearch'), $fs::fieldsToRestore(array(7), $db)[7]->flags ?? null, 'the first memory is kept');
	$db->rows[7]->issearch = 2;
	$same(array(), $fs::fieldsToRestore(array(7), $db), 'already on: nothing to offer');

	// 6. A memory that is not one of the three flags is ignored
	$same(array(), $fs::remembered('{"search_flags_before_unpublish":"published,attribs = 1"}'), 'only the three flags');
	$same(array(), $fs::remembered('not json'), 'unreadable configuration');

	// 7. The list, the form and the controller use the helper
	$read = static function ($file) use ($root) { return str_replace("\r", '', file_get_contents($root . '/' . $file)); };
	$same(1, substr_count($read('admin/models/fields.php'), 'flexicontent_fieldsearch::rememberBeforeUnpublish('), 'the list remembers before unpublishing');
	$same(1, substr_count($read('admin/models/field.php'), 'flexicontent_fieldsearch::memoryFor($record, $record->attribs ?? \'\')'), 'the form remembers before unpublishing');
	$same(1, substr_count($read('admin/models/field.php'), "\$data['attribs'][flexicontent_fieldsearch::MEMORY] = \$memory;"), 'the form keeps the memory');
	$controller = $read('admin/controllers/fields.php');
	$same(1, substr_count($controller, 'public function restoresearch()'), 'the task of the button');
	$task = substr($controller, strpos($controller, 'public function restoresearch()'), 1200);
	$same(true, strpos($task, "Session::checkToken('request')") !== false && strpos($task, "authorise('flexicontent.publishfield'") !== false && strpos($task, '!$this->canManage') !== false, 'the task checks the token and the permissions');
	$same(true, strpos($read('site/classes/flexicontent.helper.php'), "'flexicontent_fieldsearch' =>") !== false, 'the helper is loaded when used');
	$ini = parse_ini_file($root . '/admin/language/en-GB/en-GB.com_flexicontent.ini', false, INI_SCANNER_RAW);
	foreach (array('FLEXI_FIELD_SEARCH_STILL_OFF', 'FLEXI_FIELDS_SEARCH_STILL_OFF', 'FLEXI_FIELD_SEARCH_SWITCH_BACK_ON', 'FLEXI_FIELD_SEARCH_SWITCHED_BACK_ON', 'FLEXI_FIELD_SEARCH_NOTHING_TO_SWITCH_ON') as $key) $same(true, !empty($ini[$key]), "text $key");

	echo $failed ? "$failed of $count checks failed\n" : "field-republish-search-flags: $count checks passed\n";
	exit($failed ? 1 : 0);
}
