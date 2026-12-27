<?php
/**
 * The button of the window that imports translations of Falang / Joomfish: only with their tables. Runs the real method.
 *
 * Run: php tests/falang-import-button.php
 */
namespace Joomla\Database {
	interface DatabaseInterface {}
}
namespace Joomla\CMS {
	class Factory
	{
		public static $tables = array();
		public static function getContainer() { return new class { public function get($name) { return new class {
			public function getPrefix() { return 'j_'; }
			public function getTableList() { return Factory::$tables; }
		}; } }; }
	}
}
namespace {
	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/views/items/view.html.php'));
	$start  = strpos($source, 'private function hasImportableTranslations(');
	if ($start === false) throw new \RuntimeException('hasImportableTranslations() not found');
	eval('class ItemsButtons { public function run() { return $this->hasImportableTranslations(); } '
		. substr($source, $start, strpos($source, "\n\t}\n", $start) + 3 - $start) . '}');

	foreach (array(
		array(array('j_content'), false),
		array(array('j_content', 'j_falang_content'), true),
		array(array('j_jf_content'), true),
		array(array('jos_jf_content'), true),
		array(array('other_falang_content'), false),  // another site in the same database
	) as $case)
	{
		\Joomla\CMS\Factory::$tables = $case[0];
		if ((new ItemsButtons)->run() !== $case[1]) throw new \RuntimeException('Tables ' . implode(', ', $case[0]));
	}

	$block = substr($source, strpos($source, 'if ($this->hasImportableTranslations())'), 900);
	if (!strpos($block, "\$contrl . 'translate'") || !strpos($block, 'FLEXI_TRANSLATE_MULTIPLE_ITEMS')) throw new \RuntimeException('Button not found');
	echo "Falang import button passed\n";
}
