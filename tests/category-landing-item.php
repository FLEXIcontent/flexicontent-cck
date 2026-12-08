<?php
/** Exercise the category selection and child-alias queries without a Joomla installation. */
namespace Joomla\CMS {
	class Factory {
		public static $db;
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
		public static function getDate() { return new class { public function toSql() { return '2020-06-01 00:00:00'; } }; }
	}
}
namespace Joomla\CMS\Language {
	class Associations {
		public static function getAssociations($component, $table, $context, $id) {
			if ([$component, $table, $context, $id] !== ['com_content', '#__content', 'com_content.item', 3]) {
				throw new \RuntimeException('Unexpected association lookup');
			}
			return [
				'zh-TW' => (object) ['id' => '4:overview', 'catid' => '12:services'],
				'de-DE' => (object) ['id' => '5:overview', 'catid' => '99:another-category'],
			];
		}
	}
	class Text { public static function _($key) { return $key; } }
}
namespace {
	define('_JEXEC', 1);
	require __DIR__ . '/../site/classes/helpers/categorylanding.php';
	$db = new class('sqlite::memory:') extends \PDO {
		private $queryText;
		public function setQuery($sql, $offset = 0, $limit = 0) {
			$this->queryText = str_replace('#__', '', $sql) . ($limit ? ' LIMIT ' . (int) $limit : '');
			return $this;
		}
		public function loadResult() { return $this->query($this->queryText)->fetchColumn(); }
		public function getNullDate() { return '0000-00-00 00:00:00'; }
	};
	\Joomla\CMS\Factory::$db = $db;
	$db->exec('CREATE TABLE categories (id INTEGER, extension TEXT, params TEXT);
		CREATE TABLE content (id INTEGER, catid INTEGER, alias TEXT, language TEXT, state INTEGER DEFAULT 1, publish_up TEXT, publish_down TEXT)');
	$category = $db->prepare('INSERT INTO categories VALUES (?, ?, ?)');
	foreach ([10 => 1, 11 => 2, 12 => 3, 13 => 6, 14 => 0] as $cat => $selection) {
		$category->execute([$cat, 'com_content', json_encode(['landing_item_id' => $selection])]);
	}
	$item = $db->prepare('INSERT INTO content (id,catid,alias,language) VALUES (?,?,?,?)');
	foreach ([[1,10,'overview','en-GB'],[2,11,'overview','zh-TW'],[3,12,'overview-en','en-GB'],[4,12,'overview-zh','zh-TW'],
		[5,99,'overview','de-DE'],[6,13,'common','*'],[7,12,'service','*'],[8,12,'service','zh-TW']] as $values) {
		$item->execute($values);
	}

	function expect($actual, $expected, $case) {
		if ($actual !== $expected) throw new \RuntimeException($case . ': ' . var_export($actual, true));
	}
	expect(FlexicontentCategoryLanding::itemId(14), 0, 'cleared selection');
	expect(FlexicontentCategoryLanding::translatedId(10, 'en-GB'), 1, 'English category');
	expect(FlexicontentCategoryLanding::translatedId(11, 'zh-TW'), 2, 'Chinese category with the same item alias');
	expect(FlexicontentCategoryLanding::translatedId(12, 'en-GB'), 3, 'selected language');
	expect(FlexicontentCategoryLanding::translatedId(12, 'zh-TW'), 4, 'associated translation in shared category');
	expect(FlexicontentCategoryLanding::translatedId(12, 'fr-FR'), 0, 'missing translation');
	expect(FlexicontentCategoryLanding::translatedId(12, 'de-DE'), 0, 'association in another main category');
	expect(FlexicontentCategoryLanding::translatedId(13, 'zh-TW'), 6, 'All Languages item');
	expect(FlexicontentCategoryLanding::childId(12, 'service', 'zh-TW'), 8, 'exact language precedes wildcard');
	expect(FlexicontentCategoryLanding::childId(12, 'service', 'en-GB'), 7, 'wildcard child');
	expect(FlexicontentCategoryLanding::childId(10, 'overview', 'zh-TW'), 0, 'wrong-language alias');
	FlexicontentCategoryLanding::assertPublished(4, 12);
	foreach (["state=0", "publish_up='2020-07-01'", "publish_down='2020-01-01'"] as $change) {
		$db->exec("UPDATE content SET state=1,publish_up=NULL,publish_down=NULL WHERE id=4");
		$db->exec("UPDATE content SET $change WHERE id=4");
		try {
			FlexicontentCategoryLanding::assertPublished(4, 12);
			throw new \LogicException('Unavailable landing item displayed for ' . $change);
		} catch (\RuntimeException $e) {
			expect($e->getCode(), 404, $change);
		}
	}
	echo "Category landing item checks passed\n";
}
