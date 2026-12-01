<?php
/** Test the administrator and selector queries on the database configured for database-migration-roundtrip.php. */
namespace Joomla\CMS\MVC\Model {
	class ListModel
	{
		protected $_db;
		private $search;
		public function getState($key) { return $key === 'scope' ? 'ie.search_index' : $this->search; }
		public function searchClause($db, $search)
		{
			$this->_db = $db;
			$this->search = $search;
			return $this->_getTextSearch();
		}
	}
}
namespace Joomla\CMS\Component {
	class ComponentHelper
	{
		public static function getParams($component) { return new \Joomla\Registry\Registry(['add_search_prefix' => 0]); }
	}
}
namespace Joomla\CMS {
	class Factory
	{
		public static $container;
		public static function getContainer() { return self::$container; }
		public static function getApplication()
		{
			return new class {
				public $input;
				public function __construct() { $this->input = new class { public function get($name, $default = null, $filter = 'cmd') { return 'com_flexicontent'; } }; }
				public function getUserState($key, $default = null) { return 3; }
				public function isClient($name) { return false; }
			};
		}
	}
}
namespace {
	define('_JEXEC', 1);
	define('FLEXI_CAT_EXTENSION', 'com_content');
	require getenv('FC_TEST_AUTOLOAD');
	require __DIR__ . '/../site/classes/helpers/db.php';
	require __DIR__ . '/../admin/models/items.php';
	require __DIR__ . '/../admin/models/itemelement.php';

	$db = (new \Joomla\Database\DatabaseFactory)->getDriver('mysqli', [
		'host' => getenv('FC_TEST_HOST'), 'user' => getenv('FC_TEST_USER'), 'password' => getenv('FC_TEST_PASSWORD'),
		'database' => getenv('FC_TEST_DATABASE'), 'prefix' => 'ft' . bin2hex(random_bytes(5)) . '_'
	]);
	\Joomla\CMS\Factory::$container = new class($db) {
		public function __construct(private $db) {}
		public function get($key) { return $this->db; }
	};
	$table = '#__flexicontent_items_ext';
	$db->setQuery("CREATE TABLE $table (id INT PRIMARY KEY, search_index TEXT, FULLTEXT (search_index)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")->execute();
	try
	{
		$db->setQuery("INSERT INTO $table VALUES (1, 'blue_widget café'), (2, 'blue widget')")->execute();
		foreach ([FlexicontentModelItems::class, FlexicontentModelItemelement::class] as $class)
		{
			$model = (new ReflectionClass($class))->newInstanceWithoutConstructor();
			foreach (['blue_widget' => [1], 'café' => [1], '*' => [], '+++' => [], 'absent' => []] as $term => $expected)
			{
				$where = implode(' OR ', $model->searchClause($db, $term));
				$actual = array_map('intval', $db->setQuery("SELECT ie.id FROM $table ie WHERE $where ORDER BY ie.id")->loadColumn());
				if ($actual !== $expected)
				{
					throw new RuntimeException($class . ' ' . $term . ': ' . json_encode($actual));
				}
			}
		}
		$db->setQuery("INSERT INTO $table VALUES (3,'coffee table'),(4,'table for coffee'),(5,'marble bench'),(6,'vvvcoffee vvvtable'),(7,'QA-2026 café quotes'),(8,'vvvQA-2026 vvvcafé vvvquotes')")->execute();
		foreach (['InnoDB', 'MyISAM'] as $engine)
		{
			if ($engine === 'MyISAM') $db->setQuery("ALTER TABLE $table ENGINE=MyISAM")->execute();
			foreach ([
				['"coffee table"', 'all', '', [3]],
				['"coffee table" "marble bench"', 'any', '', [3, 5]],
				['"coffee table" marble', 'all', '', []],
				['"coffee table" cof', 'all', '', [3]],
				['"coffee table"', 'any', 'vvv', [6]],
				// A hyphenated word and a token shorter than the minimum word length, next to a quoted word
				['QA-2026 café "quotes"', 'all', '', [7]],
				['QA-2026 café "quotes"', 'all', 'vvv', [8]],
				['QA-2026 café "absent"', 'all', '', []],
			] as [$query, $mode, $prefix, $expected])
			{
				$terms = flexicontent_db::getQuotedSearchTerms($query, $mode);
				$where = flexicontent_db::getQuotedFulltextCondition('search_index', $terms, $mode, $prefix);
				$ids = array_map('intval', $db->setQuery("SELECT id FROM $table WHERE $where ORDER BY id")->loadColumn());
				if ($ids !== $expected) throw new RuntimeException("$engine $query returned " . json_encode($ids));
			}
			// Without quotes: a word shorter than the minimum word length is matched as a whole word, also its accented forms.
			// Not the longer words that start with it (10, 13), and it is required whatever longer words the index holds
			if ($engine === 'InnoDB') $db->setQuery("INSERT INTO $table VALUES (9,'un bol de pho al-dente tonight'),(10,'under a moon tonight'),(11,'tonight alone'),(12,'étoile tonight'),(13,'unicorn denim tonight'),(14,'où tonight')")->execute();
			foreach ([
				['all', 'tonight un', [9]],
				['all', 'un tonight', [9]],
				['all', 'tonight un de', [9]],
				['all', 'un de', [9]],
				['all', 'tonight bo', []],
				['all', 'tonight zz', []],
				['all', 'tonight et', []],
				['all', 'tonight ou', [14]],
				['all', 'OÙ tonight', [14]],
				['all', 'tonight', [9, 10, 11, 12, 13, 14]],
				['any', 'tonight un', [9, 10, 11, 12, 13, 14]],
				['any', 'zz un', [9]],
				['any', 'zz', []],
				['exact', 'un bol', [9]],
				['exact', 'un de', []],
			] as [$mode, $query, $expected])
			{
				$words  = flexicontent_db::getBooleanSearchWords(preg_split('/\s\s*/u', $query));
				$search = flexicontent_db::getFulltextSearch($mode, $query, $words, 'search_index');
				$ids = $search['match'] === '' ? [] : array_map('intval', $db->setQuery("SELECT id FROM $table WHERE " . $search['match'] . " ORDER BY id")->loadColumn());
				if ($ids !== $expected) throw new RuntimeException("$engine $mode: $query returned " . json_encode($ids));
				if ($search['prefixwords'] || $search['skippedwords']) throw new RuntimeException("$engine $mode: $query did not search " . json_encode([$search['prefixwords'], $search['skippedwords']]));
			}
			// "Small / common words searchable": the index holds the short word with its prefix, it is required without the *
			if ($engine === 'InnoDB') $db->setQuery("INSERT INTO $table VALUES (20,'vvvun vvvbol vvvde vvvpho vvvtonight'),(21,'vvvunicorn vvvdenim vvvtonight'),(22,'vvvtonight vvvalone')")->execute();
			foreach ([
				['all', 'vvvtonight vvvun', [20]],
				['all', 'vvvun vvvde', [20]],
				['all', 'vvvtonight vvvzz', []],
				['any', 'vvvzz vvvun', [20]],
				['all', 'vvvtonight vvvuni', [21]],
			] as [$mode, $query, $expected])
			{
				$search = flexicontent_db::getFulltextSearch($mode, $query, explode(' ', $query), 'search_index', 'flexicontent_items_ext', 'vvv');
				$ids = array_map('intval', $db->setQuery("SELECT id FROM $table WHERE " . $search['match'] . " ORDER BY id")->loadColumn());
				if ($ids !== $expected) throw new RuntimeException("$engine with prefix, $mode: $query returned " . json_encode($ids));
			}
		}
		echo "FULLTEXT list and selector regressions passed\n";
	}
	finally
	{
		$db->setQuery("DROP TABLE $table")->execute();
	}
}
