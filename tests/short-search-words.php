<?php
/**
 * Text search: a word that is shorter than the minimum word length of the FULLTEXT index is searched as a whole word,
 * by the same rules in the category text filter and in the search view.
 *
 * Runs the real helpers, the real text search builders of the category model and of the search plugin,
 * and the real word clean-up of the search view, with a stub database.
 *
 *  - "Small / common words searchable" (search prefix): the index holds the short word, it is required without the *.
 *  - Otherwise the word gets a whole-word REGEXP condition. Next to a longer word in "all words" mode the index
 *    finds the rows first. A text of short words only, and "any word", check every row of the list: done for a table
 *    up to flexicontent_db::WHOLE_WORD_SCAN_MAX_BYTES, a larger table searches the start of a word as before.
 *  - A short word is never looked up in the index first, so it is never dropped: "tonight zq" finds nothing.
 */
namespace Joomla\String {
	class StringHelper
	{
		public static function strlen($text) { return mb_strlen((string) $text, 'UTF-8'); }
		public static function strtolower($text) { return mb_strtolower((string) $text, 'UTF-8'); }
	}
}

namespace Joomla\CMS\Language {
	class LanguageHelper
	{
		public static function getLanguagePath() { return __DIR__ . '/no-such-folder'; }
	}
}

namespace Joomla\CMS {
	class Factory
	{
		public static $app;
		public static $db;

		public static function getApplication() { return self::$app; }

		public static function getContainer()
		{
			return new class {
				public function get($name) { return Factory::$db; }
			};
		}
	}
}

namespace {
	define('_JEXEC', 1);
	define('DS', DIRECTORY_SEPARATOR);

	$root = dirname(__DIR__);
	$_SERVER['REQUEST_URI'] = '/index.php/recipe';

	$checks = 0;
	$same = function ($expected, $actual, $what) use (&$checks) {
		if ($expected !== $actual)
		{
			throw new RuntimeException($what . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
		}

		$checks++;
	};

	function methodSource($source, $name, $modifiers = 'public')
	{
		$start = strpos($source, 'function ' . $name . '(');

		if ($start === false)
		{
			throw new RuntimeException('Method ' . $name . '() was not found');
		}

		$method = ''; $depth = 0; $opened = false;

		foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
		{
			if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
			$method .= is_array($token) ? $token[1] : $token;
			if ($token === '{') { ++$depth; $opened = true; }
			if ($token === '}' && --$depth === 0 && $opened) break;
		}

		return $modifiers . ' ' . $method . "\n";
	}

	/**
	 * The stub database. The items table is MyISAM (shortest indexed word: 4 characters), the advanced index is InnoDB
	 * (3 characters). The index holds the words of $indexed, the tables have $data_length bytes of data
	 */
	\Joomla\CMS\Factory::$db = new class {
		public array $indexed = array('tonight', 'dente', 'under', 'unicorn', 'denim', 'dessert', 'sauce', 'vinaigre', 'bol', 'delivery', 'ukraine');
		public array $data_length = array();
		public array $asked = array();
		public int $size_queries = 0;
		private $query;
		public function getPrefix() { return 'jos_'; }
		public function escape($text, $extra = false) { return $extra ? addcslashes(addslashes($text), '%_') : addslashes($text); }
		public function quote($text, $escape = true) { return "'" . ($escape ? addslashes($text) : $text) . "'"; }
		public function setQuery($query, $offset = 0, $limit = 0) { $this->query = $query; return $this; }

		public function loadObject()
		{
			return (object) array('Value' => strpos($this->query, 'innodb_ft_min_token_size') !== false ? 3 : 4);
		}

		// canScanWholeWords(): the size of the table
		public function loadResult()
		{
			// getViewableTextFieldsScope(): is a text-searchable field restricted for the visitor? Not on this stub site
			if (strpos($this->query, 'SELECT 1 FROM #__flexicontent_fields WHERE published = 1 AND issearch IN (1,2) AND access NOT IN (') === 0)
			{
				return null;
			}

			if (!preg_match("/DATA_LENGTH FROM information_schema\.TABLES .* t\.TABLE_NAME = 'jos_(\w+)'$/", $this->query, $m))
			{
				throw new RuntimeException('Unexpected query: ' . $this->query);
			}

			$this->size_queries++;

			return $this->data_length[$m[1]] ?? 1000000;
		}

		public function loadAssocList($key = null, $column = null)
		{
			if (strpos($this->query, 'information_schema') !== false)
			{
				return array('jos_flexicontent_items_ext' => 'myisam', 'jos_flexicontent_items_tmp' => 'myisam', 'jos_flexicontent_advsearch_index' => 'innodb');
			}

			// removeInvalidWords(): is this word, or a word that starts with it, in the index?
			if (!preg_match('/AGAINST \("\+(.*?)(\*?)" IN BOOLEAN MODE\)/u', $this->query, $m))
			{
				throw new RuntimeException('Unexpected query: ' . $this->query);
			}

			$this->asked[] = $m[1];

			foreach ($this->indexed as $word)
			{
				if ($m[2] === '*' ? strpos($word, mb_strtolower($m[1])) === 0 : $word === mb_strtolower($m[1]))
				{
					return array(array('search_index' => $word));
				}
			}

			return array();
		}
	};

	final class AppFixture
	{
		public $input;
		public array $request = array();
		public array $state = array('com_flexicontent.min_word_len' => 4);

		public function __construct()
		{
			$this->input = new class($this) {
				private $app;
				public function __construct($app) { $this->app = $app; }
				public function get($name, $default = null, $filter = 'cmd') { return $this->app->request[$name] ?? $default; }
				public function getString($name, $default = '') { return $this->get($name, $default); }
				public function getCmd($name, $default = '') { return $this->get($name, $default); }
				public function set($name, $value) { $this->app->request[$name] = $value; }
			};
		}

		public function getUserState($key, $default = null) { return $this->state[$key] ?? $default; }
		// Not the site application: the words are looked up in all rows, see tests/third-review-leads.php for the site
		public function isClient($name) { return false; }
		// A visitor of the public level, who may view every text-searchable field of this stub site
		public function getIdentity() { return new class { public function getAuthorisedViewLevels() { return array(1); } }; }
		public function getLanguage() { return new class { public function getTag() { return 'en-GB'; } }; }
	}

	final class ParamsFixture
	{
		public array $values = array();
		public function get($key, $default = null) { return $this->values[$key] ?? $default; }
	}

	final class FlexicontentFields
	{
		public static function getLangHandler($tag, $hasHandlerOnly = false) { return null; }
	}

	require $root . '/site/classes/helpers/db.php';

	$db  = \Joomla\CMS\Factory::$db;
	$app = \Joomla\CMS\Factory::$app = new AppFixture;
	$app->request = array('option' => 'com_flexicontent');

	$large = flexicontent_db::WHOLE_WORD_SCAN_MAX_BYTES + 1;
	$same(33554432, flexicontent_db::WHOLE_WORD_SCAN_MAX_BYTES, 'the largest table that is read for a short word: 32 MB');
	$same(100000, flexicontent_db::WHOLE_WORD_TEXT_MAX_CHARS, 'the start of a text that is read for a short word: MySQL stops a regular expression on a longer text');

	// A letter of a short word stands for itself and its accented forms, with the marks that may follow it (\ doubled by the stub)
	$M = '\\\\p{M}*';
	$U = '[uùúûüũūŭůűųưǔụủứừửữự]';
	$N = '[nñńņňǹ]';
	$D = '[dď]';
	$E = '[eèéêëēĕėęěẹẻẽếềểễệ]';
	$T = '[tţťț]';
	$I = '[iìíîïĩīĭįǐỉị]';
	$O = '[oòóôõöōŏőơǒọỏốồổỗộớờởỡợ]';
	$L = '[lĺļľ]';
	$A = '[aàáâãäåāăąǎạảấầẩẫậắằẳẵặ]';
	$H = '[hĥ]';
	$Z = '[zźżž]';
	$K = '[kķ]';

	foreach (array('U', 'N', 'D', 'E', 'T', 'I', 'O', 'L', 'A', 'H', 'Z', 'K') as $letter)
	{
		$$letter .= $M;
	}

	// The whole-word condition of a pattern, as it is quoted by the stub (\ doubled)
	$whole = function ($pattern, $column = 'ie.search_index') {
		return 'LEFT(' . $column . ", 100000) REGEXP '(?<![[:alnum:]\\\\p{M}_])" . $pattern . "(?![[:alnum:]\\\\p{M}_])'";
	};
	$match = function ($text, $column = 'ie.search_index', $mode = 'IN BOOLEAN MODE') {
		return 'MATCH (' . $column . ") AGAINST ('" . $text . "' " . $mode . ')';
	};
	$between = '[^[:alnum:]\\\\p{M}_]+';

	$un  = $whole($U . $N);
	$de  = $whole($D . $E);
	$zq  = $whole($Z . 'q');
	$vin = $whole('v' . $I . $N);
	$uk  = $whole($U . $K);

	/**
	 * The whole-word condition
	 */
	$col = 'ie.search_index';
	$same($un, flexicontent_db::getWholeWordCondition($col, 'un'), 'whole word');
	$same($uk, flexicontent_db::getWholeWordCondition($col, 'UK'), 'whole word, upper case: "UK" and not "Ukraine"');
	$same($uk, flexicontent_db::getWholeWordCondition($col, 'uk'), 'whole word, lower case');
	$same($whole($E . $T . $E), flexicontent_db::getWholeWordCondition($col, 'ete'), 'a letter also finds its accented forms');
	$same($whole($E . $T . $E), flexicontent_db::getWholeWordCondition($col, 'été'), 'an accented letter also finds the plain letter');
	$same($whole($E . $T . $E), flexicontent_db::getWholeWordCondition($col, 'ÉTÉ'), 'upper case accented letters');
	$same($whole('p' . $H . $O), flexicontent_db::getWholeWordCondition($col, 'phở'), 'Vietnamese letters');
	$same($whole('[αά]' . $M . 'π[οό]' . $M), flexicontent_db::getWholeWordCondition($col, 'από'), 'Greek letters with tonos');
	$same($whole('[σς]' . $M . '[εέ]' . $M), flexicontent_db::getWholeWordCondition($col, 'σε'), 'Greek sigma and final sigma');
	$same($whole('[её]' . $M . 'ж'), flexicontent_db::getWholeWordCondition($col, 'ёж'), 'Cyrillic');
	$same($whole('樂伯'), flexicontent_db::getWholeWordCondition($col, '樂伯'), 'other text is matched as it is');
	$same($whole('x_9', 'ts.search_index'), flexicontent_db::getWholeWordCondition('ts.search_index', 'x_9'), 'digits, underscore and another column');
	$same($whole($U . $N . $between . 'b' . $O . $L), flexicontent_db::getWholeWordCondition($col, array('un', 'bol')), 'the words of a phrase follow each other');

	/**
	 * The helper. [phrase, words, table, search prefix] => [condition, words that were searched as the start of a word,
	 * words that were not searched, words that are missing or too common, number of 0/1 expressions]
	 */
	$ext = 'flexicontent_items_ext';
	$adv = 'flexicontent_advsearch_index';

	$cases = array(
		// All words: "UK delivery" requires the word "UK" itself, an item with "Ukraine delivery" does not have it
		'all: UK delivery'                            => array('all', 'UK delivery', $ext, '', ' (' . $match('+delivery*') . ' AND ' . $uk . ') '),
		'all: delivery UK'                            => array('all', 'delivery UK', $ext, '', ' (' . $match('+delivery*') . ' AND ' . $uk . ') '),
		'all: UK alone'                               => array('all', 'UK', $ext, '', ' ' . $uk . ' '),
		'all: Ukraine delivery, no short word'        => array('all', 'Ukraine delivery', $ext, '', ' ' . $match('+Ukraine* +delivery*') . ' '),
		'all: short words only'                       => array('all', 'un de', $ext, '', ' (' . $un . ' AND ' . $de . ') '),
		'all: one short word'                         => array('all', 'vin', $ext, '', ' ' . $vin . ' '),
		'all: short word next to a longer word'       => array('all', 'tonight un', $ext, '', ' (' . $match('+tonight*') . ' AND ' . $un . ') '),
		'all: short word first'                       => array('all', 'un tonight', $ext, '', ' (' . $match('+tonight*') . ' AND ' . $un . ') '),
		'all: two short words and a longer word'      => array('all', 'tonight un de', $ext, '', ' (' . $match('+tonight*') . ' AND ' . $un . ' AND ' . $de . ') '),
		'all: a repeated short word'                  => array('all', 'un tonight un', $ext, '', ' (' . $match('+tonight*') . ' AND ' . $un . ') '),
		'all: short word that starts no indexed word' => array('all', 'tonight zq', $ext, '', ' (' . $match('+tonight*') . ' AND ' . $zq . ') '),
		'all: only a word that starts no indexed word' => array('all', 'zq', $ext, '', ' ' . $zq . ' '),
		'all: no short word'                          => array('all', 'tonight dente', $ext, '', ' ' . $match('+tonight* +dente*') . ' '),
		'all: accents are counted once'               => array('all', 'tonight été sauce', $ext, '', ' (' . $match('+tonight* +sauce*') . ' AND ' . $whole($E . $T . $E) . ') '),
		'all: stop word'                              => array('all', 'tonight about', $ext, '', ' ' . $match('+tonight*') . ' ', array(), array(), array('about')),
		'all: stop word and short word'               => array('all', 'about un', $ext, '', ' ' . $un . ' ', array(), array(), array('about')),
		'all: only a stop word'                       => array('all', 'about', $ext, '', '', array(), array(), array('about')),
		'all: short text with punctuation is not a plain word' => array('all', 'tonight c++', $ext, '', ' ' . $match('+tonight*') . ' ', array(), array('c++')),
		'all: three letters, InnoDB'                  => array('all', 'tonight bol un', $adv, '', ' (' . $match('+tonight* +bol*', 'ts.search_index') . ' AND ' . $whole($U . $N, 'ts.search_index') . ') '),
		'all: no words'                               => array('all', '', $ext, '', ''),

		// Any word
		'any: UK delivery'                            => array('any', 'UK delivery', $ext, '', ' (' . $uk . ' OR ' . $match('delivery*') . ') ', array(), array(), array(), 2),
		'any: UK alone'                               => array('any', 'UK', $ext, '', ' ' . $uk . ' '),
		'any: short word next to a longer word'       => array('any', 'tonight un', $ext, '', ' (' . $un . ' OR ' . $match('tonight*') . ') ', array(), array(), array(), 2),
		'any: short words only'                       => array('any', 'un de', $ext, '', ' (' . $un . ' OR ' . $de . ') ', array(), array(), array(), 2),
		'any: one short word'                         => array('any', 'vin', $ext, '', ' ' . $vin . ' '),
		'any: two longer words and a short word'      => array('any', 'tonight dente un', $ext, '', ' (' . $un . ' OR ' . $match('tonight* dente*') . ') ', array(), array(), array(), 3),
		'any: no short word'                          => array('any', 'tonight dente', $ext, '', ' ' . $match('tonight* dente*') . ' '),
		'any: stop word and short word'               => array('any', 'about un', $ext, '', ' ' . $un . ' ', array(), array(), array('about')),

		// Exact phrase: the longer words through the index, then the phrase as it was typed
		'exact: UK delivery'                          => array('exact', 'UK delivery', $ext, '', ' ' . $match('+delivery') . ' AND ie.search_index LIKE \'%UK delivery%\''),
		'exact: a longer word'                        => array('exact', 'tonight un', $ext, '', ' ' . $match('+tonight') . ' AND ie.search_index LIKE \'%tonight un%\''),
		'exact: stop word inside the phrase'          => array('exact', 'tonight about', $ext, '', ' ' . $match('+tonight') . ' AND ie.search_index LIKE \'%tonight about%\''),
		'exact: short words only'                     => array('exact', 'un de', $ext, '', ' ' . $whole($U . $N . $between . $D . $E) . ' '),
		'exact: short word and stop word'             => array('exact', 'about un', $ext, '', ' ' . $whole($A . 'b' . $O . $U . $T . $between . $U . $N) . ' '),
		'exact: only a stop word'                     => array('exact', 'about', $ext, '', '', array(), array(), array('about')),

		// Natural language: the database leaves a short word out
		'natural: UK delivery'                        => array('natural', 'UK delivery', $ext, '', ' ' . $match('UK delivery', $col, 'IN NATURAL LANGUAGE MODE') . ' ', array(), array('UK')),
		'natural: short word next to a longer word'   => array('natural', 'tonight un', $ext, '', ' ' . $match('tonight un', $col, 'IN NATURAL LANGUAGE MODE') . ' ', array(), array('un')),
		'natural: short words only'                   => array('natural', 'un de', $ext, '', '', array(), array('un', 'de')),
		'natural expanded'                            => array('natural_expanded', 'tonight un', $ext, '', ' ' . $match('tonight un', $col, 'WITH QUERY EXPANSION') . ' ', array(), array('un')),

		// "Small / common words searchable": the index holds the short word with its prefix
		'prefix, all: UK delivery'                    => array('all', 'vvvUK vvvdelivery', $ext, 'vvv', ' ' . $match('+vvvUK +vvvdelivery*') . ' '),
		'prefix, all: UK alone'                       => array('all', 'vvvUK', $ext, 'vvv', ' ' . $match('+vvvUK') . ' '),
		'prefix, all: short word is required as a whole word' => array('all', 'vvvtonight vvvun', $ext, 'vvv', ' ' . $match('+vvvtonight* +vvvun') . ' '),
		'prefix, all: short words only'               => array('all', 'vvvun vvvde', $ext, 'vvv', ' ' . $match('+vvvun +vvvde') . ' '),
		'prefix, any'                                 => array('any', 'vvvun vvvtonight', $ext, 'vvv', ' ' . $match('vvvun vvvtonight*') . ' ', array(), array(), array(), 2),
		'prefix, any: UK delivery'                    => array('any', 'vvvUK vvvdelivery', $ext, 'vvv', ' ' . $match('vvvUK vvvdelivery*') . ' ', array(), array(), array(), 2),
		'prefix, any: no short word'                  => array('any', 'vvvtonight vvvdente', $ext, 'vvv', ' ' . $match('vvvtonight* vvvdente*') . ' '),
		'prefix, any: one short word'                 => array('any', 'vvvUK', $ext, 'vvv', ' ' . $match('vvvUK') . ' '),
		'prefix, exact'                               => array('exact', 'vvvtonight vvvun', $ext, 'vvv', ' ' . $match('+vvvtonight +vvvun') . ' AND ie.search_index LIKE \'%vvvtonight vvvun%\''),
		'prefix, natural'                             => array('natural', 'vvvtonight vvvun', $ext, 'vvv', ' ' . $match('vvvtonight vvvun', $col, 'IN NATURAL LANGUAGE MODE') . ' '),
	);

	// A table that is too large to be read for a short word: the start of a word as before, and the visitor is told
	$large_cases = array(
		'large, all: UK alone finds the words that start with it' => array('all', 'UK', $ext, '', ' ' . $match('+UK*') . ' ', array('UK')),
		'large, all: UK delivery, the index finds the rows first' => array('all', 'UK delivery', $ext, '', ' (' . $match('+delivery*') . ' AND ' . $uk . ') '),
		'large, any: UK delivery'                     => array('any', 'UK delivery', $ext, '', ' ' . $match('delivery* UK*') . ' ', array('UK')),
		'large, all: short words only'                => array('all', 'un de', $ext, '', ' ' . $match('+un* +de*') . ' ', array('un', 'de')),
		'large, all: one short word'                  => array('all', 'vin', $ext, '', ' ' . $match('+vin*') . ' ', array('vin')),
		'large, all: next to a longer word the index finds the rows' => array('all', 'tonight un', $ext, '', ' (' . $match('+tonight*') . ' AND ' . $un . ') '),
		'large, all: stop word and short word'        => array('all', 'about un', $ext, '', ' ' . $match('+un*') . ' ', array('un'), array(), array('about')),
		'large, any: short word next to a longer word' => array('any', 'tonight un', $ext, '', ' ' . $match('tonight* un*') . ' ', array('un')),
		'large, any: short words only'                => array('any', 'un de', $ext, '', ' ' . $match('un* de*') . ' ', array('un', 'de')),
		'large, any: no short word'                   => array('any', 'tonight dente', $ext, '', ' ' . $match('tonight* dente*') . ' '),
		'large, exact: short words only'              => array('exact', 'un de', $ext, '', '', array(), array('un', 'de')),
		'large, exact: a longer word'                 => array('exact', 'tonight un', $ext, '', ' ' . $match('+tonight') . ' AND ie.search_index LIKE \'%tonight un%\''),
		'large, prefix: the index answers'            => array('all', 'vvvun vvvde', $ext, 'vvv', ' ' . $match('+vvvun +vvvde') . ' '),
	);

	foreach (array(1000000 => $cases, $large => $large_cases) as $data_length => $list)
	{
		$db->data_length = array($ext => $data_length, $adv => $data_length);

		foreach ($list as $what => $case)
		{
			$words  = $case[1] === '' ? array() : explode(' ', $case[1]);
			$column = ($case[2] === $adv ? 'ts' : 'ie') . '.search_index';
			$db->asked = array();
			$db->size_queries = 0;
			$search = flexicontent_db::getFulltextSearch($case[0], $case[1], $words, $column, $case[2], $case[3]);

			$same($case[4], $search['match'], $what . ' (condition)');
			$same($case[5] ?? array(), $search['prefixwords'], $what . ' (searched as the start of a word)');
			$same($case[6] ?? array(), $search['skippedwords'], $what . ' (not searched)');
			$same($case[7] ?? array(), $search['stopwords'], $what . ' (missing or too common)');
			$same($case[8] ?? 0, count($search['hits']), $what . ' (words to count)');
			$same(true, $search['relev'] !== '' || $search['match'] === '', $what . ' (relevance)');

			// A short word is never looked up in the index: it could be dropped there, when no longer word starts with it
			$same(array(), array_values(array_intersect($db->asked, array('un', 'de', 'zq', 'vin', 'été', 'vvvun', 'vvvde', 'UK', 'uk', 'vvvUK'))), $what . ' (short words are not looked up in the index)');
			$same(true, $db->size_queries <= 1, $what . ' (the size of the table is asked once at most)');

			if ($case[3] !== '')
			{
				$same(array(0, array()), array($db->size_queries, $db->asked), $what . ' (the prefixed index needs no other query)');
			}
		}
	}

	$db->data_length = array();

	// Relevance: the index part of the condition. Any word with a short word: one 0/1 expression per searched word
	$search = flexicontent_db::getFulltextSearch('all', 'tonight un', array('tonight', 'un'), $col, $ext);
	$same(' ' . $match('+tonight*') . ' ', $search['relev'], 'all: relevance does not need the short word');
	$search = flexicontent_db::getFulltextSearch('any', 'tonight dente un', array('tonight', 'dente', 'un'), $col, $ext);
	$same(' ' . $match('tonight* dente*') . ' ', $search['relev'], 'any: relevance of the longer words');
	$same(array('(' . $match('tonight*') . ' > 0)', '(' . $match('dente*') . ' > 0)', '(' . $un . ')'), $search['hits'], 'any: the searched words that a row has');
	$search = flexicontent_db::getFulltextSearch('all', 'un de', array('un', 'de'), $col, $ext);
	$same($search['match'], $search['relev'], 'short words only: the condition is the relevance');

	// All words: the same condition as one condition per searched word, for the index that has the text of an item in
	// several rows (one per field). The other phrases have none
	$same(array($un, $de), $search['terms'], 'all, short words only: one condition per word');
	$search = flexicontent_db::getFulltextSearch('all', 'tonight dente un', array('tonight', 'dente', 'un'), $col, $ext);
	$same(' (' . $match('+tonight* +dente*') . ' AND ' . $un . ') ', $search['match'], 'all: the condition on one text');
	$same(array($match('+tonight*'), $match('+dente*'), $un), $search['terms'], 'all: one condition per searched word');
	$search = flexicontent_db::getFulltextSearch('all', 'tonight', array('tonight'), $col, $ext);
	$same(array($match('+tonight*')), $search['terms'], 'all, one word: one condition');

	foreach (array('any', 'exact', 'natural', 'natural_expanded') as $phrase)
	{
		$search = flexicontent_db::getFulltextSearch($phrase, 'tonight dente un', array('tonight', 'dente', 'un'), $col, $ext);
		$same(array(), $search['terms'], $phrase . ': no conditions of single words');
	}

	$search = flexicontent_db::getFulltextSearch('all', 'vvvUK vvvdelivery', array('vvvUK', 'vvvdelivery'), $col, $ext, 'vvv');
	$same(array($match('+vvvUK'), $match('+vvvdelivery*')), $search['terms'], 'all, search prefix: one condition per word, a short word as a whole word');
	$search = flexicontent_db::getFulltextSearch('any', 'vvvUK vvvdelivery', array('vvvUK', 'vvvdelivery'), $col, $ext, 'vvv');
	$same(array(), $search['terms'], 'any, search prefix: no conditions of single words');

	// The advanced index keeps the longer words that it does not find, as before
	$db->asked = array();
	$search = flexicontent_db::getFulltextSearch('all', 'tonight zzzzqqqq un', array('tonight', 'zzzzqqqq', 'un'), 'ts.search_index', $adv, '', false);
	$same(' (' . $match('+tonight* +zzzzqqqq*', 'ts.search_index') . ' AND ' . $whole($U . $N, 'ts.search_index') . ') ', $search['match'], 'advanced index (condition)');
	$same(array(array(), array()), array($search['stopwords'], $db->asked), 'advanced index (no word is looked up)');

	// With the search prefix the words to count are asked from the index, a short word as a whole word
	$search = flexicontent_db::getFulltextSearch('any', 'vvvUK vvvdelivery', array('vvvUK', 'vvvdelivery'), $col, $ext, 'vvv');
	$same(array('(' . $match('vvvUK') . ' > 0)', '(' . $match('vvvdelivery*') . ' > 0)'), $search['hits'], 'any, search prefix: the searched words that a row has');

	/**
	 * The title relevance. The index of the titles does not hold a short word either: as "uk*" it would count the title
	 * "Ukraine delivery" twice and the title "UK delivery" once. A short word counts when the title has the word itself
	 */
	$title_uk = '(' . $whole($U . $K, 'i.title') . ')';
	$title_un = '(' . $whole($U . $N, 'i.title') . ')';
	$same(' (' . $match('delivery*', 'i.title') . ' + ' . $title_uk . ') ', flexicontent_db::getTitleRelevance('any', 'UK delivery', array('UK', 'delivery')), 'title relevance, any word: UK delivery');
	$same(' (' . $match('delivery*', 'i.title') . ' + ' . $title_uk . ') ', flexicontent_db::getTitleRelevance('all', 'delivery UK', array('delivery', 'UK')), 'title relevance, all words: delivery UK');
	$same(' (' . $title_uk . ') ', flexicontent_db::getTitleRelevance('all', 'UK', array('UK')), 'title relevance: UK alone');
	$same(' (' . $match('tonight*', 'i.title') . ' + ' . $title_un . ') ', flexicontent_db::getTitleRelevance('all', 'tonight un', array('tonight', 'un')), 'title relevance, all words');
	$same(' (' . $match('tonight*', 'i.title') . ' + ' . $title_un . ') ', flexicontent_db::getTitleRelevance('any', 'tonight un', array('tonight', 'un')), 'title relevance, any word');
	$same(' ' . $match('Ukraine* delivery*', 'i.title') . ' ', flexicontent_db::getTitleRelevance('any', 'Ukraine delivery', array('Ukraine', 'delivery')), 'title relevance without a short word is not changed');
	$same(' ' . $match('tonight un', 'i.title') . ' ', flexicontent_db::getTitleRelevance('exact', 'tonight un', array('tonight', 'un')), 'title relevance, exact phrase');
	$same(' ' . $match('tonight un', 'i.title', 'IN NATURAL LANGUAGE MODE') . ' ', flexicontent_db::getTitleRelevance('natural', 'tonight un', array('tonight', 'un')), 'title relevance, natural');
	$same(' ' . $match('tonight un', 'i.title', 'WITH QUERY EXPANSION') . ' ', flexicontent_db::getTitleRelevance('natural_expanded', 'tonight un', array('tonight', 'un')), 'title relevance, natural expanded');

	// A search text with a quoted phrase follows the same rules for its short words
	$quoted = function ($text, $phrase, $prefix = '') use ($col, $ext) {
		return flexicontent_db::getQuotedFulltextCondition($col, flexicontent_db::getQuotedSearchTerms($text, $phrase), $phrase, $prefix, $ext);
	};
	$same(' (' . $un . ' AND ' . $match('+\\"tonight\\"') . ') ', $quoted('"tonight" un', 'all'), 'quoted phrase: short word as a whole word');
	$same(' (' . $whole($U . $N . $between . 'b' . $O . $L) . ' AND ' . $match('+tonight*') . ') ', $quoted('"un bol" tonight', 'all'), 'quoted phrase with a short word');
	$same(' (' . $match('+\\"vvvtonight\\" +vvvun +vvvdente*') . ') ', $quoted('"tonight" un dente', 'all', 'vvv'), 'quoted phrase, prefixed index: short word without the *');
	$same(' (' . $whole('26') . ' OR ' . $match('\\"vvvtonight\\" vvvQA') . ') ', $quoted('"tonight" QA-26', 'any', 'vvv'), 'quoted phrase, prefixed index: a short part with the prefix is in the index, one without it is not');

	/**
	 * Both text search builders: the category model and the search plugin build the same condition
	 */
	$sources = array(
		'category' => array(file_get_contents($root . '/site/models/category.php'), array('_buildTextSearch', '_setIgnoredWords')),
		'search'   => array(file_get_contents($root . '/plugins/search/flexiadvsearch/flexiadvsearch.php'), array('_buildTextSearch')),
	);

	// The method keeps its result in a static variable, so every run gets a class of its own
	$build = function ($view, $text, $phrase, array $params = array()) use (&$sources) {
		static $n = 0;
		$class = 'TextSearchFixture' . (++$n);
		$methods = '';

		foreach ($sources[$view][1] as $method)
		{
			$methods .= methodSource($sources[$view][0], $method);
		}

		eval('final class ' . $class . ' { public $_params; public $_active_search = null; public $_ignored_words = null; ' . $methods . ' }');

		$app = \Joomla\CMS\Factory::$app = new AppFixture;
		$app->request = array('option' => 'com_flexicontent', 'filter' => $text, 'q' => $text, 'searchphrase' => $phrase);

		$fixture = new $class;
		$fixture->_params = new ParamsFixture;
		$fixture->_params->values = $params;
		$relevance = array();
		$sql = $view === 'category'
			? $fixture->_buildTextSearch(null, null, 0, $relevance)
			: $fixture->_buildTextSearch($text, $phrase, 0, $relevance);

		return array($sql, $relevance, $app->request);
	};

	// [phrase, text, parameters, the condition, short words reported]
	$view_cases = array(
		'all: UK delivery'           => array('all', 'UK delivery', array(), ' AND  (' . $match('+delivery*') . ' AND ' . $uk . ') ', ''),
		'all: UK'                    => array('all', 'UK', array(), ' AND  ' . $uk . ' ', ''),
		'any: UK delivery'           => array('any', 'UK delivery', array(), ' AND  (' . $uk . ' OR ' . $match('delivery*') . ') ', ''),
		'natural: UK delivery'       => array('natural', 'UK delivery', array(), ' AND  ' . $match('UK delivery', $col, 'IN NATURAL LANGUAGE MODE') . ' ', 'UK'),
		'prefix, all: UK delivery'   => array('all', 'UK delivery', array('add_search_prefix' => 1), ' AND  ' . $match('+vvvUK +vvvdelivery*') . ' ', ''),
		'all: un de'                 => array('all', 'un de', array(), ' AND  (' . $un . ' AND ' . $de . ') ', ''),
		'all: tonight un'            => array('all', 'tonight un', array(), ' AND  (' . $match('+tonight*') . ' AND ' . $un . ') ', ''),
		'all: tonight zq'            => array('all', 'tonight zq', array(), ' AND  (' . $match('+tonight*') . ' AND ' . $zq . ') ', ''),
		'all: vin'                   => array('all', 'vin', array(), ' AND  ' . $vin . ' ', ''),
		'all: tonight about'         => array('all', 'tonight about', array(), ' AND  ' . $match('+tonight*') . ' ', ''),
		'all: about'                 => array('all', 'about', array(), ' AND 0 = 1 ', ''),
		'any: tonight un'            => array('any', 'tonight un', array(), ' AND  (' . $un . ' OR ' . $match('tonight*') . ') ', ''),
		'any: un de'                 => array('any', 'un de', array(), ' AND  (' . $un . ' OR ' . $de . ') ', ''),
		'exact: un de'               => array('exact', 'un de', array(), ' AND  ' . $whole($U . $N . $between . $D . $E) . ' ', ''),
		'exact: tonight un'          => array('exact', 'tonight un', array(), ' AND  ' . $match('+tonight') . ' AND ie.search_index LIKE \'%tonight un%\'', ''),
		'natural: tonight un'        => array('natural', 'tonight un', array(), ' AND  ' . $match('tonight un', $col, 'IN NATURAL LANGUAGE MODE') . ' ', 'un'),
		'natural: un'                => array('natural', 'un', array(), ' AND 0 = 1 ', 'un'),
		'quoted: "tonight" un'       => array('all', '"tonight" un', array(), ' AND  (' . $un . ' AND ' . $match('+\\"tonight\\"') . ') ', ''),
		'prefix, all: tonight un'    => array('all', 'tonight un', array('add_search_prefix' => 1), ' AND  ' . $match('+vvvtonight* +vvvun') . ' ', ''),
		'prefix, all: un de'         => array('all', 'un de', array('add_search_prefix' => 1), ' AND  ' . $match('+vvvun +vvvde') . ' ', ''),
		'prefix, any: tonight un'    => array('any', 'tonight un', array('add_search_prefix' => 1), ' AND  ' . $match('vvvtonight* vvvun') . ' ', ''),
		'no text'                    => array('all', '', array(), '', null),
	);

	$large_view_cases = array(
		'large, all: UK'             => array('all', 'UK', array(), ' AND  ' . $match('+UK*') . ' ', 'UK'),
		'large, all: un de'          => array('all', 'un de', array(), ' AND  ' . $match('+un* +de*') . ' ', 'un de'),
		'large, all: tonight un'     => array('all', 'tonight un', array(), ' AND  (' . $match('+tonight*') . ' AND ' . $un . ') ', ''),
		'large, any: tonight un'     => array('any', 'tonight un', array(), ' AND  ' . $match('tonight* un*') . ' ', 'un'),
		'large, exact: un de'        => array('exact', 'un de', array(), ' AND 0 = 1 ', 'un de'),
	);

	foreach (array(1000000 => $view_cases, $large => $large_view_cases) as $data_length => $list)
	{
		$db->data_length = array($ext => $data_length);

		foreach ($list as $what => $case)
		{
			$sql = array();

			foreach (array('category', 'search') as $view)
			{
				list($sql[$view], $relevance, $request) = $build($view, $case[1], $case[0], $case[2]);
				$same($case[3], $sql[$view], $view . ' view, ' . $what);
				// The short words that were not searched, and those that were searched as the start of a word
				$reported = isset($request['shortwords']) ? trim($request['shortwords'] . ' ' . $request['prefixwords']) : null;
				$same($case[4], $reported, $view . ' view, ' . $what . ' (short words that are reported)');
				$same(array(), $relevance, $view . ' view, ' . $what . ' (no relevance order)');
			}

			$same($sql['category'], $sql['search'], $what . ': the same condition in both views');
		}
	}

	$db->data_length = array();

	// "Most relevant first: Yes", any word with a short word: the items that have more of the searched words come first
	list(, $relevance) = $build('category', 'tonight un', 'any', array('filter_word_relevance_order' => 2));
	$same(array('rel_words', 'rel_title', 'rel_index'), array_keys($relevance), 'category view: order of the relevance columns');
	$same('(' . $match('tonight*') . ' > 0) + (' . $un . ')', $relevance['rel_words'], 'category view: number of searched words');
	$same(' ' . $match('tonight*') . ' ', $relevance['rel_index'], 'category view: index relevance');

	list(, $relevance) = $build('search', 'tonight un', 'any', array('filter_word_relevance_order' => 2));
	$same(array('rel_words', 'rel_title', 'rel_index'), array_keys($relevance), 'search view: order of the relevance columns');
	$same('MAX((' . $match('tonight*') . ' > 0)) + MAX((' . $un . '))', $relevance['rel_words'], 'search view: number of searched words, best row of the item');

	// The same order with "Small / common words searchable": the word count comes first there too
	list(, $relevance) = $build('category', 'UK delivery', 'any', array('filter_word_relevance_order' => 2, 'add_search_prefix' => 1));
	$same(array('rel_words', 'rel_title', 'rel_index'), array_keys($relevance), 'category view, search prefix: order of the relevance columns');
	$same('(' . $match('vvvUK') . ' > 0) + (' . $match('vvvdelivery*') . ' > 0)', $relevance['rel_words'], 'category view, search prefix: number of searched words');
	$same(' (' . $match('delivery*', 'i.title') . ' + ' . $title_uk . ') ', $relevance['rel_title'], 'category view, search prefix: the titles have no prefix');

	list(, $relevance) = $build('search', 'UK delivery', 'any', array('filter_word_relevance_order' => 2, 'add_search_prefix' => 1));
	$same('MAX((' . $match('vvvUK') . ' > 0)) + MAX((' . $match('vvvdelivery*') . ' > 0))', $relevance['rel_words'], 'search view, search prefix: number of searched words');

	foreach (array('category', 'search') as $view)
	{
		// "Most relevant first: Title": the title with the word "UK" itself counts more than the title with "Ukraine"
		list(, $relevance) = $build($view, 'UK delivery', 'any', array('filter_word_relevance_order' => 1));
		$same(array('rel_title' => ' (' . $match('delivery*', 'i.title') . ' + ' . $title_uk . ') '), $relevance, $view . ' view: title relevance of UK delivery');

		list(, $relevance) = $build($view, 'tonight dente', 'any', array('filter_word_relevance_order' => 2, 'add_search_prefix' => 1));
		$same(array('rel_title', 'rel_index'), array_keys($relevance), $view . ' view, search prefix: any word without a short word is not changed');

		list(, $relevance) = $build($view, 'tonight un', 'any', array('filter_word_relevance_order' => 1));
		$same(array('rel_title'), array_keys($relevance), $view . ' view: title relevance only is not changed');
		list(, $relevance) = $build($view, 'tonight un', 'all', array('filter_word_relevance_order' => 2));
		$same(array('rel_title', 'rel_index'), array_keys($relevance), $view . ' view: all words has no word count');
		list(, $relevance) = $build($view, 'tonight dente', 'any', array('filter_word_relevance_order' => 2));
		$same(array('rel_title', 'rel_index'), array_keys($relevance), $view . ' view: any word without a short word is not changed');
	}

	// A Thai page of the search view in "all words" mode is not changed: its words are required without the *
	$thai = str_replace("getTag(), array('th-TH')", "getTag(), array('en-GB')", $sources['search'][0], $replaced);
	$same(1, $replaced, 'the Thai branch of the search plugin');
	$sources['thai'] = array($thai, array('_buildTextSearch'));
	list($sql) = $build('thai', 'tonight under', 'all');
	$same(" AND  (MATCH (ie.search_index) AGAINST ('+tonight +under' IN BOOLEAN MODE) OR i.title LIKE '%tonight under%') ", $sql, 'Thai page');

	/**
	 * The search view does not take the short words out of the text before it searches
	 */
	eval('use Joomla\String\StringHelper; use Joomla\CMS\Language\LanguageHelper; final class SearchHelperFixture { ' . methodSource(file_get_contents($root . '/site/helpers/search.php'), 'santiseSearchWord', 'public static') . ' }');

	foreach (array('all', 'any', 'exact') as $phrase)
	{
		foreach (array('un de', 'tonight un', 'vin', 'a b', 'UK delivery', 'UK') as $text)
		{
			$app = \Joomla\CMS\Factory::$app = new AppFixture;
			$word = $text;
			$same(false, SearchHelperFixture::santiseSearchWord($word, $phrase, 4), 'search view, ' . $phrase . ': "' . $text . '" is not refused');
			$same($text, $word, 'search view, ' . $phrase . ': "' . $text . '" keeps its short words');
			$same('', $app->request['shortwords_sanitize'], 'search view, ' . $phrase . ': "' . $text . '" has no removed word');
		}
	}

	/**
	 * The length of the search text is limited by the "Word Min Length" of the menu item of the search view, not by the index.
	 * 2 when the menu item has none, so that a text such as "UK" is searched. A stored value is used as it is
	 */
	$view = file_get_contents($root . '/site/views/search/view.html.php');
	$same(true, strpos($view, "\$min = (int) \$params->get('minchars', 2);") !== false, 'search view: shortest search text, 2 by default');
	$same(false, strpos($view, "\$min_word_len ? \$min_word_len"), 'search view: the shortest word of the index is not a limit');
	$same(true, strpos(file_get_contents($root . '/site/models/search.php'), "\$minchars = \$params->get('minchars', 2);") !== false, 'search model: the same default');
	$same(1, preg_match('/<field name="minchars" type="text" default="2" /', file_get_contents($root . '/site/views/search/tmpl/default.xml')), 'search menu item: default of "Word Min Length"');
	$same(false, strpos($view . file_get_contents($root . '/site/models/search.php'), "'minchars', 3"), 'no other default is left');

	eval('use Joomla\String\StringHelper; final class SearchLimitFixture { ' . methodSource(file_get_contents($root . '/site/helpers/search.php'), 'limitSearchWord', 'public static') . ' }');

	// [text, "Word Min Length": null when the menu item stores none, refused]
	foreach (array(
		array('UK', null, false), array('uk', null, false), array('UK delivery', null, false), array('U', null, true),
		array('UK', '', false), array('U', '', true),
		array('UK', '2', false), array('UK', '3', true), array('vin', '3', false), array('U', '1', false), array('UK', '0', false),
	) as list($text, $stored, $refused))
	{
		// As the view reads it: Registry::get() gives the default for a value that is not set or empty
		$min  = (int) ($stored === null || $stored === '' ? 2 : $stored);
		$word = $text;
		$what = 'search view: "' . $text . '" with ' . ($stored === null ? 'no stored minimum' : 'the stored minimum "' . $stored . '"');
		$same($refused, SearchLimitFixture::limitSearchWord($word, $min, 200), $what . ($refused ? ' is refused' : ' is searched'));
		$same($refused ? '' : $text, $word, $what . ' (text)');
	}

	echo 'PASS: ' . $checks . " checks, a word too short for the FULLTEXT index is searched as a whole word in both views\n";
}
