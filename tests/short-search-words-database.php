<?php
/**
 * Run the text search conditions of flexicontent_db::getFulltextSearch() against MySQL or MariaDB:
 * a word that is too short for the FULLTEXT index is found as a whole word, on a MyISAM and on an InnoDB table,
 * with and without the search prefix ("Small / common words searchable").
 *
 * Requires a disposable database named by FC_AUTOCOMPLETE_TEST_DATABASE. Optional connection variables:
 * HOST, PORT, SOCKET, USER, PASSWORD with the same FC_AUTOCOMPLETE_TEST_ prefix (the variables of basic-autocomplete.php).
 * Tables use a random prefix and are removed.
 */
namespace Joomla\String {
	class StringHelper
	{
		public static function strlen($text) { return mb_strlen((string) $text, 'UTF-8'); }
	}
}

namespace Joomla\CMS {
	class Factory
	{
		public static $db;

		// The application that runs (the word lookups of the site ask about viewable items only), and its user
		public static $client = 'administrator';
		public static $user;

		public static function getApplication()
		{
			return new class {
				public $input;
				public function __construct() { $this->input = new class { public function get($name, $default = null, $filter = 'cmd') { return 'com_flexicontent'; } }; }
				public function getUserState($key, $default = null) { return 4; }
				public function isClient($name) { return $name === Factory::$client; }
				public function getIdentity() { return Factory::$user; }
			};
		}

		public static function getDate($when = 'now')
		{
			return new class { public function toSql() { return gmdate('Y-m-d H:i:s'); } };
		}

		public static function getContainer()
		{
			return new class {
				public function get($name) { return Factory::$db; }
			};
		}
	}
}

namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		throw new ErrorException($message, 0, $severity, $file, $line);
	});
	define('_JEXEC', 1);

	$database = getenv('FC_AUTOCOMPLETE_TEST_DATABASE');

	if (!$database)
	{
		throw new RuntimeException('Set FC_AUTOCOMPLETE_TEST_DATABASE to a disposable test database');
	}

	mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
	$link = new mysqli(
		getenv('FC_AUTOCOMPLETE_TEST_HOST') ?: '127.0.0.1',
		getenv('FC_AUTOCOMPLETE_TEST_USER') ?: 'root',
		getenv('FC_AUTOCOMPLETE_TEST_PASSWORD') ?: '',
		$database,
		(int) (getenv('FC_AUTOCOMPLETE_TEST_PORT') ?: 3306),
		getenv('FC_AUTOCOMPLETE_TEST_SOCKET') ?: null
	);
	$link->set_charset('utf8mb4');

	// The part of Joomla's database driver that the helpers use
	$db = \Joomla\CMS\Factory::$db = new class ($link, 'fcsw_' . bin2hex(random_bytes(5)) . '_') {
		public bool $large_tables = false;
		private string $query = '';
		public function __construct(private mysqli $link, private string $prefix) {}
		public function getPrefix() { return $this->prefix; }
		public function getNullDate() { return '0000-00-00 00:00:00'; }
		public function escape($text, $extra = false)
		{
			$text = $this->link->real_escape_string((string) $text);

			return $extra ? addcslashes($text, '%_') : $text;
		}
		public function quote($text, $escape = true) { return "'" . ($escape ? $this->escape($text) : $text) . "'"; }
		public function setQuery($query, $offset = 0, $limit = 0) { $this->query = str_replace('#__', $this->prefix, $query); return $this; }
		public function execute() { return $this->link->query($this->query); }
		public function loadAssocList($key = null, $column = null)
		{
			$rows = array();

			foreach ($this->link->query($this->query)->fetch_all(MYSQLI_ASSOC) as $row)
			{
				$value = $column === null ? $row : $row[$column];
				$key === null ? $rows[] = $value : $rows[$row[$key]] = $value;
			}

			return $rows;
		}
		public function loadObject() { return $this->link->query($this->query)->fetch_object(); }
		public function loadColumn() { return array_column($this->link->query($this->query)->fetch_all(MYSQLI_NUM), 0); }
		public function loadResult()
		{
			// A site with more index text than flexicontent_db::WHOLE_WORD_SCAN_MAX_BYTES
			if ($this->large_tables && strpos($this->query, 'DATA_LENGTH') !== false)
			{
				return 1 << 30;
			}

			$row = $this->link->query($this->query)->fetch_row();

			return $row ? $row[0] : null;
		}
	};

	require __DIR__ . '/../site/classes/helpers/db.php';

	$checks = 0;
	$same = function ($expected, $actual, $what) use (&$checks) {
		if ($expected !== $actual)
		{
			throw new RuntimeException($what . ': ' . json_encode(array('expected' => $expected, 'actual' => $actual), JSON_UNESCAPED_UNICODE));
		}

		$checks++;
	};

	$texts = array(
		1  => 'un bol de pho al-dente tonight',
		2  => 'unicorn denim tonight',
		3  => 'a quiet supper tonight',
		4  => 'coq au vin, crème fraîche, servi en été',
		5  => 'vinaigre balsamique',
		6  => 'brun réunion uné',
		7  => 'UN. (DE)',
		8  => "l'un de nous",
		9  => 'un_x de_y',
		10 => 'ναός και να',
		11 => 'ναός',
		12 => 'क्या है',
		13 => 'क है',
		14 => 'ETE dernier',
		15 => 'tonight tonight tonight supper',
		16 => "e\u{0301}te\u{0301} en mer",
		17 => 'UK delivery of fresh pasta',
		18 => 'Ukraine delivery of fresh pasta',
	);

	// [table, engine, search prefix]: the basic index of a site is MyISAM or InnoDB, the same for the index with prefixed words
	$tables = array(
		'flexicontent_items_ext'         => array('MyISAM', ''),
		'flexicontent_advsearch_index'   => array('InnoDB', ''),
		'flexicontent_basicsearch_index' => array('MyISAM', 'vvv'),
		'flexicontent_items_tmp'         => array('InnoDB', 'vvv'),
	);

	try
	{
		foreach ($tables as $table => list($engine, $prefix))
		{
			$db->setQuery('CREATE TABLE #__' . $table . ' (id INT PRIMARY KEY, search_index MEDIUMTEXT NOT NULL, FULLTEXT KEY search_index (search_index))'
				. ' ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
			$values = array();

			foreach ($texts as $id => $text)
			{
				// As the indexer does it
				$values[] = '(' . $id . ', ' . $db->quote($prefix === '' ? $text : preg_replace('/(\b[^\s,\.]+\b)/u', $prefix . '$0', $text)) . ')';
			}

			$db->setQuery('INSERT INTO #__' . $table . ' VALUES ' . implode(', ', $values))->execute();
		}

		$same(array('myisam', 'innodb'), array(flexicontent_db::getTableEngine('flexicontent_items_ext'), flexicontent_db::getTableEngine('flexicontent_advsearch_index')), 'table engines');
		$min = array('MyISAM' => flexicontent_db::getMinWordLen('flexicontent_items_ext'), 'InnoDB' => flexicontent_db::getMinWordLen('flexicontent_advsearch_index'));
		$same(array('MyISAM' => 4, 'InnoDB' => 3), $min, 'shortest indexed words (server defaults)');

		$search = function ($table, $phrase, $text) use ($db, $tables) {
			$prefix = $tables[$table][1];
			$text   = $prefix === '' ? $text : preg_replace('/(\b[^\s,\.]+\b)/u', $prefix . '$0', $text);

			// The words as both text search builders split them
			$words = flexicontent_db::getBooleanSearchWords(preg_split('/\s\s*/u', $text), $table);

			return flexicontent_db::getFulltextSearch($phrase, $text, $words, 'search_index', $table, $prefix);
		};

		$ids = function ($table, $where, $order = 'id') use ($db) {
			return array_map('intval', $db->setQuery('SELECT id FROM #__' . $table . ' WHERE ' . $where . ' ORDER BY ' . $order)->loadColumn());
		};

		/**
		 * [phrase, text, ids on MyISAM, ids on InnoDB (when a word of 3 letters makes a difference), ids with the search prefix,
		 *  with the prefix on InnoDB]. With the prefix the index answers: it holds "l'un" and "un_x" as one word, as for a longer word
		 */
		$cases = array(
			// "UK delivery": the word "UK" itself (17), not "Ukraine delivery" (18). Any word: both have "delivery"
			array('all', 'UK delivery', array(17), null, array(17)),
			array('all', 'delivery uk', array(17), null, array(17)),
			array('all', 'UK', array(17), null, array(17)),
			array('all', 'uk', array(17), null, array(17)),
			array('all', 'Ukraine delivery', array(18), null, array(18)),
			array('all', 'delivery', array(17, 18), null, array(17, 18)),
			array('any', 'UK delivery', array(17, 18), null, array(17, 18)),
			array('any', 'UK', array(17), null, array(17)),
			array('exact', 'UK delivery', array(17), null, array(17)),
			// All words: both words as whole words. Not "unicorn denim" (2), not "brun réunion uné" (6), not "un_x de_y" (9)
			array('all', 'un de', array(1, 7, 8), null, array(1, 7)),
			array('all', 'de un', array(1, 7, 8), null, array(1, 7)),
			array('all', 'tonight un', array(1), null, array(1)),
			array('all', 'un tonight', array(1), null, array(1)),
			array('all', 'al-dente un', array(1), null, array(1)),
			// A short word that is in no item: nothing is found, whatever longer words the index has
			array('all', 'tonight zq', array(), null, array()),
			array('all', 'zq', array(), null, array()),
			array('all', 'un', array(1, 7, 8), null, array(1, 7)),
			array('all', 'tonight', array(1, 2, 3, 15), null, array(1, 2, 3, 15)),
			// 3 letters: a whole word on MyISAM, long enough for InnoDB, where it is the start of a word as before
			array('all', 'vin', array(4), array(4, 5), array(4), array(4, 5)),
			array('all', 'bol tonight', array(1), null, array(1)),
			// The index ignores accents, so does the whole-word condition, also when the accent is stored as a mark of its own (16)
			array('all', 'ete', array(4, 14, 16), null, array(4, 14, 16)),
			array('all', 'été', array(4, 14, 16), null, array(4, 14, 16)),
			array('all', 'ETE mer', array(16), null, array(16)),
			array('all', 'vin ete', array(4), null, array(4)),
			array('all', 'creme', array(4), null, array(4)),
			// Text that is not Latin: a word ends at a character that is not a letter, a digit or a mark
			array('all', 'να', array(10), null, array(10)),
			array('all', 'क', array(13), null, array(13)),
			// Any word: either word
			array('any', 'tonight un', array(1, 2, 3, 7, 8, 15), null, array(1, 2, 3, 7, 15)),
			array('any', 'un zq', array(1, 7, 8), null, array(1, 7)),
			array('any', 'vin zq', array(4), array(4, 5), array(4), array(4, 5)),
			// Exact phrase of short words: the words follow each other
			array('exact', 'un bol', array(1), null, array(1)),
			// With the prefix the phrase is matched with LIKE as it was typed, as a phrase of longer words is
			array('exact', 'un de', array(7, 8), null, array()),
			array('exact', 'bol de', array(1), null, array(1)),
			array('exact', 'tonight un', array(), null, array()),
			array('exact', 'supper tonight', array(3), null, array(3)),
		);

		foreach ($tables as $table => list($engine, $prefix))
		{
			foreach ($cases as $case)
			{
				$expected = $prefix === ''
					? ($engine === 'InnoDB' && isset($case[3]) ? $case[3] : $case[2])
					: ($engine === 'InnoDB' && isset($case[5]) ? $case[5] : $case[4]);
				$what   = $engine . ($prefix === '' ? '' : ' with prefix') . ', ' . $case[0] . ': ' . $case[1];
				$result = $search($table, $case[0], $case[1]);

				$same($expected, $result['match'] === '' ? array() : $ids($table, $result['match']), $what);
				$same(array(array(), array()), array($result['prefixwords'], $result['skippedwords']), $what . ' (every word was searched as typed)');
			}
		}

		// Any word: the items that have more of the searched words come first, here 1 before 15 (three times "tonight")
		foreach (array('flexicontent_items_ext', 'flexicontent_advsearch_index') as $table)
		{
			$result = $search($table, 'any', 'tonight un');
			$same(2, count($result['hits']), $table . ', any word: the words to count');
			$listed = $ids($table, $result['match'], '(' . implode(' + ', $result['hits']) . ') DESC, ' . $result['relev'] . ' DESC, id');
			$same(1, $listed[0], $table . ', any word: the item with both words is first');
			$same(array(1, 2, 3, 7, 8, 15), array_values(array_intersect(array(1, 2, 3, 7, 8, 15), $listed)), $table . ', any word: every item with one of the words');
		}

		// "UK delivery": the item with both words (17) is listed before the item with "Ukraine delivery" (18), with and
		// without the search prefix. The last sort key would list 18 first
		foreach (array_keys($tables) as $table)
		{
			$result = $search($table, 'any', 'UK delivery');
			$same(2, count($result['hits']), $table . ', any word: the words of UK delivery to count');
			$same(array(17, 18), $ids($table, $result['match'], '(' . implode(' + ', $result['hits']) . ') DESC, id DESC'), $table . ', any word: UK delivery before Ukraine delivery');
		}

		// The relevance of the titles: the title index has no short words, "uk*" there counts "Ukraine"
		$db->setQuery('CREATE TABLE #__flexicontent_titles (id INT PRIMARY KEY, title VARCHAR(255) NOT NULL, FULLTEXT KEY title (title)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
		$db->setQuery("INSERT INTO #__flexicontent_titles VALUES (1, 'Ukraine delivery times'), (2, 'UK delivery times'), (3, 'Opening times'), (4, 'The UK')")->execute();

		foreach (array('any' => array('UK', 'delivery'), 'all' => array('delivery', 'UK')) as $phrase => $words)
		{
			$relevance = flexicontent_db::getTitleRelevance($phrase, implode(' ', $words), $words);
			$listed = array_map('intval', $db->setQuery('SELECT i.id FROM #__flexicontent_titles AS i ORDER BY ' . $relevance . ' DESC, i.id')->loadColumn());
			$same(array(2, 1, 4, 3), $listed, 'title relevance, ' . $phrase . ': the title with UK and delivery, then one of the words, then none');
		}

		// A quoted phrase next to a short word, and a quoted phrase of short words
		foreach ($tables as $table => list($engine, $prefix))
		{
			foreach (array(array('"tonight" un', 'all', array(1)), array('"un bol" tonight', 'all', array(1)), array('"un bol"', 'all', array(1)), array('"tonight" zq', 'all', array())) as list($text, $phrase, $expected))
			{
				$where = flexicontent_db::getQuotedFulltextCondition('search_index', flexicontent_db::getQuotedSearchTerms($text, $phrase), $phrase, $prefix, $table);
				$same($expected, $ids($table, $where), $engine . ($prefix === '' ? '' : ' with prefix') . ', quoted: ' . $text);
			}
		}

		/**
		 * A very long text: MySQL stops a regular expression that works too long on one text with an SQL error
		 * ("Timeout exceeded in regular expression match"), so the word is looked up in the start of the text.
		 * 1: more than a million characters, the word at the start. 2: 300,000 characters in which every word starts
		 * like the searched word, the word at the end. 3: the word after 70,000 characters
		 */
		$db->setQuery('CREATE TABLE #__flexicontent_long_texts (id INT PRIMARY KEY, search_index MEDIUMTEXT NOT NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
		$db->setQuery("INSERT INTO #__flexicontent_long_texts VALUES (1, CONCAT('un ', REPEAT('unicorn denim ', 80000))),"
			. " (2, CONCAT(REPEAT('u ', 150000), 'un')), (3, CONCAT(REPEAT('unicorn denim ', 5000), 'un'))")->execute();
		$same(array(1, 3), $ids('flexicontent_long_texts', flexicontent_db::getWholeWordCondition('search_index', 'un')), 'very long texts: the start of the text is searched, without an SQL error');
		$same(array(), $ids('flexicontent_long_texts', flexicontent_db::getWholeWordCondition('search_index', array('un', 'de'))), 'very long texts: a phrase');

		// Natural language: the database leaves the short word out, and that is reported
		$result = $search('flexicontent_items_ext', 'natural', 'tonight un');
		$same(array(array(1, 2, 3, 15), array('un')), array($ids('flexicontent_items_ext', $result['match']), $result['skippedwords']), 'natural language mode');
		$result = $search('flexicontent_items_ext', 'natural', 'un');
		$same(array('', array('un')), array($result['match'], $result['skippedwords']), 'natural language mode, short word only');

		// A longer word that the index does not hold is left out and reported, as before
		$result = $search('flexicontent_items_ext', 'all', 'tonight zzzzqqqq un');
		$same(array(array(1), array('zzzzqqqq')), array($ids('flexicontent_items_ext', $result['match']), $result['stopwords']), 'a missing longer word');

		/**
		 * A table that is too large to be read for a short word: the start of an indexed word as before,
		 * and the word is reported. Next to a longer word in "all words" mode the index still finds the rows
		 */
		$db->large_tables = true;

		foreach (array(
			array('all', 'UK', array(18), array('UK')),
			array('all', 'UK delivery', array(17), array()),
			array('any', 'UK delivery', array(17, 18), array('UK')),
			array('all', 'un de', array(2, 9), array('un', 'de')),
			array('all', 'tonight un', array(1), array()),
			array('all', 'tonight zq', array(), array()),
			array('any', 'tonight un', array(1, 2, 3, 9, 15), array('un')),
			array('exact', 'un de', array(), array()),
		) as list($phrase, $text, $expected, $prefixwords))
		{
			$result = $search('flexicontent_items_ext', $phrase, $text);
			$same($expected, $result['match'] === '' ? array() : $ids('flexicontent_items_ext', $result['match']), 'large table, ' . $phrase . ': ' . $text);
			$same($prefixwords, $result['prefixwords'], 'large table, ' . $phrase . ': ' . $text . ' (searched as the start of a word)');
		}

		$result = $search('flexicontent_items_ext', 'exact', 'un de');
		$same(array('un', 'de'), $result['skippedwords'], 'large table, exact phrase of short words is not searched');
		$result = $search('flexicontent_basicsearch_index', 'all', 'un de');
		$same(array(array(1, 7), array()), array($ids('flexicontent_basicsearch_index', $result['match']), $result['prefixwords']), 'large table with prefix: the index answers');
		$db->large_tables = false;


		/**
		 * "Does the index hold this word?" on the site: only the items that the visitor may view answer, see
		 * flexicontent_db::getVisibleIndexRowCondition(). A word that only other items have is left out like a word
		 * that no item has, so the search and its notice say nothing about those items.
		 *
		 * Item: 1 viewable, 2 restricted level, 3 unpublished, 4 under an unpublished category, 5 under a restricted
		 * category, 6 not started, 7 ended, 8 of an unpublished type, 9 of a restricted type, 10 without type
		 */
		$item_words = array(1 => 'pasta', 2 => 'merger', 3 => 'salary', 4 => 'budget', 5 => 'lawsuit', 6 => 'launch', 7 => 'closure', 8 => 'recipe', 9 => 'payroll', 10 => 'gnocchi');

		$db->setQuery('CREATE TABLE #__content (id INT PRIMARY KEY, state TINYINT NOT NULL, access INT NOT NULL, catid INT NOT NULL, publish_up DATETIME NULL, publish_down DATETIME NULL)')->execute();
		$db->setQuery("INSERT INTO #__content VALUES (1, 1, 1, 10, NULL, NULL), (2, 1, 5, 10, NULL, NULL), (3, 0, 1, 10, NULL, NULL), (4, 1, 1, 21, NULL, NULL), (5, 1, 1, 31, NULL, NULL),"
			. " (6, 1, 1, 10, '2099-01-01 00:00:00', NULL), (7, 1, 1, 10, NULL, '2000-01-01 00:00:00'), (8, 1, 1, 10, NULL, NULL), (9, 1, 1, 10, NULL, NULL), (10, -5, 1, 10, '2000-01-01 00:00:00', '2099-01-01 00:00:00')")->execute();
		$db->setQuery('CREATE TABLE #__categories (id INT PRIMARY KEY, extension VARCHAR(50) NOT NULL, lft INT NOT NULL, rgt INT NOT NULL, published TINYINT NOT NULL, access INT NOT NULL)')->execute();
		$db->setQuery("INSERT INTO #__categories VALUES (1, 'system', 0, 11, 1, 1), (10, 'com_content', 1, 2, 1, 1), (20, 'com_content', 3, 6, 0, 1), (21, 'com_content', 4, 5, 1, 1),"
			. " (30, 'com_content', 7, 10, 1, 5), (31, 'com_content', 8, 9, 1, 1)")->execute();
		$db->setQuery('CREATE TABLE #__flexicontent_types (id INT PRIMARY KEY, published TINYINT NOT NULL, access INT NOT NULL)')->execute();
		$db->setQuery('INSERT INTO #__flexicontent_types VALUES (1, 1, 1), (2, 0, 1), (3, 1, 5)')->execute();

		// The items table of this test gets the two columns that say which type an item has. Item 10 has no row there
		$db->setQuery('ALTER TABLE #__flexicontent_items_ext ADD COLUMN item_id INT NULL, ADD COLUMN type_id INT NULL')->execute();
		$db->setQuery('UPDATE #__flexicontent_items_ext SET item_id = id, type_id = CASE id WHEN 8 THEN 2 WHEN 9 THEN 3 ELSE 1 END')->execute();
		$db->setQuery('DELETE FROM #__flexicontent_items_ext WHERE id = 10')->execute();

		$visitor = function (array $levels) {
			return new class ($levels) {
				public $id = 0;
				public function __construct(private array $levels) {}
				public function getAuthorisedViewLevels() { return $this->levels; }
			};
		};

		foreach (array('flexicontent_visible_myisam' => 'MyISAM', 'flexicontent_visible_innodb' => 'InnoDB') as $table => $engine)
		{
			$db->setQuery('CREATE TABLE #__' . $table . ' (item_id INT PRIMARY KEY, search_index MEDIUMTEXT NOT NULL, FULLTEXT KEY search_index (search_index))'
				. ' ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
			$values = array();

			foreach ($item_words as $id => $word)
			{
				$values[] = '(' . $id . ', ' . $db->quote('shared words and ' . $word) . ')';
			}

			$db->setQuery('INSERT INTO #__' . $table . ' VALUES ' . implode(', ', $values))->execute();

			$found = function ($client, array $levels) use ($table, $item_words, $visitor) {
				\Joomla\CMS\Factory::$client = $client;
				\Joomla\CMS\Factory::$user   = $visitor($levels);
				$stop = $short = array();
				$kept = flexicontent_db::removeInvalidWords(array_merge(array_values($item_words), array('zzzzqqqq')), $stop, $short, $table, 'search_index', true);
				\Joomla\CMS\Factory::$client = 'administrator';

				return array($kept, $stop);
			};

			$same(array(array('pasta', 'gnocchi'), array('merger', 'salary', 'budget', 'lawsuit', 'launch', 'closure', 'recipe', 'payroll', 'zzzzqqqq')),
				$found('site', array(1)), $engine . ', site, a visitor of the public level: only the words of viewable items are in the index for them');
			$same(array(array('pasta', 'merger', 'lawsuit', 'payroll', 'gnocchi'), array('salary', 'budget', 'launch', 'closure', 'recipe', 'zzzzqqqq')),
				$found('site', array(1, 5)), $engine . ', site, a user of the restricted level: also the words of the items of that level');
			$same(array(array_values($item_words), array('zzzzqqqq')),
				$found('administrator', array(1)), $engine . ', back end: every row answers, as before');
		}

		// The parts of a word with punctuation are looked up the same way, in the InnoDB index of the texts above:
		// "unicorn" is only in the text of item 2 (restricted level), "tonight" also in the text of item 1 (viewable)
		$db->setQuery('ALTER TABLE #__flexicontent_advsearch_index ADD COLUMN item_id INT NULL')->execute();
		$db->setQuery('UPDATE #__flexicontent_advsearch_index SET item_id = id')->execute();
		\Joomla\CMS\Factory::$client = 'site';
		\Joomla\CMS\Factory::$user   = $visitor(array(1));
		$same(array('tonight'), flexicontent_db::getBooleanSearchWords(array('unicorn-tonight'), 'flexicontent_advsearch_index'), 'site: a part of a word that only items out of view have is left out');
		\Joomla\CMS\Factory::$user   = $visitor(array(1, 5));
		$same(array('unicorn', 'tonight'), flexicontent_db::getBooleanSearchWords(array('unicorn-tonight'), 'flexicontent_advsearch_index'), 'site: the part is kept for a user who may view the item');
		\Joomla\CMS\Factory::$client = 'administrator';
		$same(array('unicorn', 'tonight'), flexicontent_db::getBooleanSearchWords(array('unicorn-tonight'), 'flexicontent_advsearch_index'), 'back end: every row answers, as before');

		echo $checks . ' short word search checks passed on ' . $link->server_info . "\n";
	}
	finally
	{
		foreach (array_merge(array_keys($tables), array('flexicontent_long_texts', 'flexicontent_titles', 'flexicontent_visible_myisam', 'flexicontent_visible_innodb',
			'content', 'categories', 'flexicontent_types')) as $table)
		{
			$db->setQuery('DROP TABLE IF EXISTS #__' . $table)->execute();
		}
	}
}
