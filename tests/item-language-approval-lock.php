<?php
/**
 * Item form: the language and the translation links belong to the item, not to a version, so a save that waits for
 * approval cannot change them. The form shows them locked with a note for such a user, and a save that is not approved
 * says that they were not changed instead of dropping the change without a word. Runs the real code of the model.
 *
 *   php tests/item-language-approval-lock.php
 */
namespace Joomla\CMS\Language {
	class Text { public static function _($key) { return $key; } }
}
namespace Joomla\CMS {
	class Factory { public static $app; public static function getApplication() { return self::$app; } }
}
namespace {
	error_reporting(E_ALL);
	define('_JEXEC', 1);
	$root = dirname(__DIR__);
	$read = static function ($file) use ($root) { return str_replace("\r", '', file_get_contents($root . '/' . $file)); };
	$code = $read('admin/models/parentclassitem.php');
	$method = static function ($name) use ($code) {
		if (!preg_match('/^\t(?:public|protected) function ' . $name . '\(.*?^\t\}$/ms', $code, $m)) throw new RuntimeException("Missing $name()");
		return $m[0];
	};
	$from = strpos($code, "\t\t// (c) The language and the translation links belong to the item");
	$to   = strpos($code, "\t\t// Decide new current version for the item", (int) $from);
	if (!$from || !$to) throw new RuntimeException('The check of the save was not found');

	final class flexicontent_db { public static $on = true; public static function useAssociations() { return self::$on; } }
	final class TestDb { public $links = array(); public function qn($n) { return "`$n`"; } public function quote($t) { return "'$t'"; } public function setQuery($q) { return $this; } public function loadAssocList($k, $v) { return $this->links; } }
	final class TestApp { public $may = array(), $messages = array();
		public function getIdentity() { return $this; } public function authorise($action, $asset = null) { return !empty($this->may[$action]); }
		public function enqueueMessage($text, $type) { $this->messages[] = "$type: $text"; } }
	final class Params { public $v = array(); public function get($n, $d = null) { return $this->v[$n] ?? $d; } }

	eval('final class ItemModel { public $_record, $_cparams, $_db, $editState = false;
		public function canEditState($record = null, $user = null) { return $this->editState; }
		' . $method('saveNeedsApproval') . '
		' . $method('postedAssociationsDiffer') . '
		public function save($isNew, $vstate, $stored_language, $data) {
			$app = \Joomla\CMS\Factory::getApplication(); $old_item = (object) array("language" => $stored_language);
			$item = (object) array("id" => 7, "language" => $data["language"] ?? $stored_language); $data["vstate"] = $vstate;
			' . substr($code, $from, $to - $from) . '
			return array($item->language, array_key_exists("language", $data), array_key_exists("associations", $data), $app->messages);
		} }');

	$failed = 0; $count = 0;
	$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
		$count++;
		if ($expected === $actual) return;
		$failed++;
		echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
	};
	$model = new ItemModel; $model->_cparams = new Params; $model->_db = new TestDb;
	$fresh = static function () { return \Joomla\CMS\Factory::$app = new TestApp; };
	$item  = static function ($state, $id = 7) { return (object) array('id' => $id, 'state' => $state); };

	// 1. Who gets the locked form
	$app = $fresh();
	$same(true, $model->saveNeedsApproval($item(1)), 'published item, user who may not publish');
	$same(true, $model->saveNeedsApproval($item(0)), 'unpublished item');
	$same(false, $model->saveNeedsApproval($item(-4)), 'a draft is saved directly');
	$same(false, $model->saveNeedsApproval($item(-3)), 'so is a pending item');
	$same(false, $model->saveNeedsApproval($item(1, 0)), 'a new item');
	$model->editState = true;
	$same(false, $model->saveNeedsApproval($item(1)), 'user who may publish');
	$model->editState = false; $app->may['flexicontent.autoapprovechanges'] = true;
	$same(false, $model->saveNeedsApproval($item(1)), 'user whose changes are approved automatically');
	$app->may = array(); $model->_cparams->v['use_versioning'] = 0;
	$same(false, $model->saveNeedsApproval($item(1)), 'versioning off: every save is the item');
	$model->_cparams->v = array();

	// 2. A save that is not approved: nothing of the two is saved, and a change is reported
	$warning = array('warning: FLEXI_LANG_ASSOC_NOT_SAVED_NEED_APPROVAL');
	$fresh(); $same(array('en-GB', false, false, $warning), $model->save(false, 1, 'en-GB', array('language' => 'de-DE')), 'language posted changed');
	$fresh(); $same(array('en-GB', false, false, array()), $model->save(false, 1, 'en-GB', array('language' => 'en-GB')), 'language posted as it is');
	$fresh(); $same(array('en-GB', false, false, array()), $model->save(false, 1, 'en-GB', array()), 'locked form: nothing posted');
	$fresh(); $same(array('en-GB', false, false, $warning), $model->save(false, 1, 'en-GB', array('associations' => array('de-DE' => '12'))), 'a new translation link');
	$model->_db->links = array('de-DE' => '12', 'fr-FR' => '13');
	$fresh(); $same(array('en-GB', false, false, array()), $model->save(false, 1, 'en-GB', array('associations' => array('fr-FR' => 13, 'de-DE' => '12', 'it-IT' => '', 'en-GB' => 7))), 'the links as they are stored');
	$fresh(); $same(array('en-GB', false, false, $warning), $model->save(false, 1, 'en-GB', array('associations' => array('de-DE' => '12'))), 'a link taken away');
	$fresh(); $same(array('en-GB', false, false, $warning), $model->save(false, 1, 'en-GB', array('associations' => array('de-DE' => '12', 'fr-FR' => '99'))), 'a link changed');
	flexicontent_db::$on = false;
	$fresh(); $same(array('en-GB', false, false, array()), $model->save(false, 1, 'en-GB', array('associations' => array('de-DE' => '55'))), 'associations are off: no word about them');
	flexicontent_db::$on = true;

	// 3. An approved save and a new item are as before
	$fresh(); $same(array('de-DE', true, true, array()), $model->save(false, 2, 'en-GB', array('language' => 'de-DE', 'associations' => array('fr-FR' => '99'))), 'approved save');
	$fresh(); $same(array('de-DE', true, false, array()), $model->save(true, 1, 'en-GB', array('language' => 'de-DE')), 'new item');

	// 4. The form
	$view = $read('admin/views/item/view.html.php'); $form = $read('admin/views/item/tmpl/common/render_fields.php');
	$same(1, substr_count($view, '$this->lang_assoc_locked = $model->saveNeedsApproval($item);'), 'the view asks the model');
	$same(1, substr_count($form, "in_array(\$uselang, array(1,3)) && empty(\$this->lang_assoc_locked)\n"), 'no language selector when locked');
	$same(1, substr_count($form, "&& \$uselang === 1 && empty(\$this->lang_assoc_locked);"), 'no translation links box when locked');
	$same(1, substr_count($form, "id=\"fc_lang_assoc_locked\"><?php echo Text::_('FLEXI_LANG_ASSOC_NEED_APPROVAL'); ?>"), 'the note');
	foreach (array('admin', 'site') as $side)
	{
		$ini = parse_ini_file("$root/$side/language/en-GB/en-GB.com_flexicontent.ini", false, INI_SCANNER_RAW);
		$same('Language and translation links cannot be changed here, because your changes need approval first. Ask someone who can publish to change them.', $ini['FLEXI_LANG_ASSOC_NEED_APPROVAL'] ?? null, "$side: text of the note");
		$same(true, !empty($ini['FLEXI_LANG_ASSOC_NOT_SAVED_NEED_APPROVAL']), "$side: text of the warning");
	}

	echo $failed ? "$failed of $count checks failed\n" : "item-language-approval-lock: $count checks passed\n";
	exit($failed ? 1 : 0);
}
