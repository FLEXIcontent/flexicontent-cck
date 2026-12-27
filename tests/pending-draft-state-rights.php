<?php
/**
 * Pending and Draft: the batch window, the state window and the list of items follow the rule of the item form (the right
 * to configure the component). Runs the real code of the four places.
 *
 *   php tests/pending-draft-state-rights.php
 */
namespace Joomla\CMS\Language { class Text { public static function _($text) { return $text; } } }
namespace Joomla\CMS\HTML {
	class HTMLHelper {
		public static function _($name, ...$args) { return $name === 'select.option' ? (object) array('value' => $args[0], 'text' => $args[1]) : json_encode(array_column($args[0], 'value')); }
	}
}
namespace {
	define('_JEXEC', 1);
	$read = function ($file) { return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $file)); };
	$cut  = function ($file, $name) use ($read) {
		if (!preg_match('~\n\t(?:(?:public|protected|static) )+function ' . $name . '\(.*?\n\t\}\n~s', $read($file), $match)) throw new RuntimeException("$name was not found in $file");
		return $match[0];
	};

	class FlexicontentHelperPerm { public static $perms; public static function getPerm() { return self::$perms; } }
	class RecordList { public function filterByPermission($cid, $action) { return array(); } }

	eval('class ItemForm {' . str_replace('protected function', 'public function', $cut('admin/models/parentclassitem.php', 'canSetFormState')) . '}
	class ItemList extends RecordList {' . $cut('admin/models/items.php', 'filterByPermission') . $cut('admin/models/items.php', 'canSetWorkflowState') . '}
	class States {' . $cut('site/classes/helpers/html.php', 'buildstateslist') . '}');

	// The states that the state window of the list offers
	if (!preg_match('~\t// Automatic workflow states: Pending-Approval, Draft\n(\t+if \(.*?\n\t+\}\n)~s', $read('admin/views/items/view.html.php'), $window)) throw new RuntimeException('The state window was not found');

	$failures = array(); $checks = 0;

	foreach (array(
		'no extra right'  => array(0, 0, 0),
		'archive'         => array(0, 0, 1),
		'configure'       => array(1, 0, 0),
		'configure, archive' => array(1, 0, 1),
		'Super User'      => array(1, 1, 1),
	) as $who => list($configure, $super, $archive))
	{
		$perms = FlexicontentHelperPerm::$perms = (object) array('CanConfig' => (bool) $configure, 'SuperAdmin' => (bool) $super, 'CanArchives' => (bool) $archive);
		$form  = new ItemForm; $list = new ItemList;
		$batch = json_decode(States::buildstateslist('state', '', '', 1, null, true));

		foreach (array(1, 0, -5, -3, -4, 2, -2) as $state)
		{
			$allowed = $form->canSetFormState($state);
			$expected = in_array($state, array(-3, -4), true) ? (bool) $configure : ($state !== 2 || $archive);
			$checks += 3;
			if ($allowed !== (bool) $expected) $failures[] = "$who: item form, state $state";
			if (in_array($state, $batch) !== $allowed) $failures[] = "$who: the batch window " . ($allowed ? 'does not offer' : 'offers') . " state $state";
			if (($list->filterByPermission(array(7), $state) === array()) !== $allowed) $failures[] = "$who: the list " . ($allowed ? 'refuses' : 'accepts') . " state $state";
		}

		$states_applicable = array();
		eval($window[1]);
		$checks++;
		if (array_keys($states_applicable) !== ($configure ? array('PE', 'OQ') : array())) $failures[] = "$who: the state window offers " . json_encode($states_applicable);
	}

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "pending-draft-state-rights: $checks checks passed\n";
}
