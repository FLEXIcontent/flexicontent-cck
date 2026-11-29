<?php
/**
 * "All words" text search: a word that is shorter than the minimum word length of the FULLTEXT index
 * is not required in the boolean expression, it is matched with REGEXP at the start of a word.
 * Runs the helper and the real "all words" code of the category model and of the search plugin, with a stub database.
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
		public static string $tag = 'en-GB';
		public static $db;

		public static function getApplication()
		{
			return new class {
				public function getLanguage()
				{
					return new class {
						public function getTag() { return Factory::$tag; }
					};
				}
			};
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
	define('_JEXEC', 1);

	// The items table is MyISAM (shortest indexed word: 4 characters), the advanced index is InnoDB (3 characters)
	\Joomla\CMS\Factory::$db = new class {
		private $query;
		public function getPrefix() { return 'jos_'; }
		public function escape($text, $extra = false) { return $extra ? addcslashes(addslashes($text), '%_') : addslashes($text); }
		public function quote($text, $escape = true) { return "'" . ($escape ? addslashes($text) : $text) . "'"; }
		public function setQuery($query) { $this->query = $query; return $this; }
		public function loadAssocList($key = null, $column = null)
		{
			return array('jos_flexicontent_items_ext' => 'myisam', 'jos_flexicontent_advsearch_index' => 'innodb');
		}
		public function loadObject()
		{
			return (object) array('Value' => strpos($this->query, 'innodb_ft_min_token_size') !== false ? 3 : 4);
		}
	};

	require __DIR__ . '/../site/classes/helpers/db.php';

	$checks = 0;
	$same = function ($expected, $actual, $what) use (&$checks) {
		if ($expected !== $actual)
		{
			throw new RuntimeException($what . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
		}

		$checks++;
	};

	$col = 'ie.search_index';
	$re  = function ($word, $column = 'ie.search_index') { return $column . " REGEXP '(^|[^[:alnum:]_])" . $word . "'"; };

	// A short word: the start of an indexed word (as before, ignores accents) or the start of any word of the column
	$short = function ($word, $column = 'ie.search_index') use ($re) {
		return '(MATCH (' . $column . ") AGAINST ('+" . $word . "*' IN BOOLEAN MODE) OR " . $re($word, $column) . ')';
	};

	// The helper: [words, table, words left for the boolean expression, words matched with REGEXP]
	$cases = array(
		'short word after a hyphenated word' => array(array('al-dente', 'un'), 'flexicontent_items_ext', array('al-dente'), array('un')),
		'short word first'                   => array(array('un', 'al-dente'), 'flexicontent_items_ext', array('al-dente'), array('un')),
		'two short words'                    => array(array('tonight', 'un', 'de'), 'flexicontent_items_ext', array('tonight'), array('un', 'de')),
		'a repeated short word'              => array(array('un', 'tonight', 'un'), 'flexicontent_items_ext', array('tonight'), array('un')),
		'three letters, MyISAM'              => array(array('tonight', 'bol'), 'flexicontent_items_ext', array('tonight'), array('bol')),
		'three letters, InnoDB'              => array(array('tonight', 'bol'), 'flexicontent_advsearch_index', array('tonight', 'bol'), array()),
		'two letters, InnoDB'                => array(array('tonight', 'un'), 'flexicontent_advsearch_index', array('tonight'), array('un')),
		'accented letters are counted once'  => array(array('tonight', 'été', 'café'), 'flexicontent_items_ext', array('tonight', 'café'), array('été')),
		'no short word'                      => array(array('tonight', 'dente'), 'flexicontent_items_ext', array('tonight', 'dente'), array()),
		'only short words: left as they are' => array(array('un', 'de'), 'flexicontent_items_ext', array('un', 'de'), array()),
		'one short word: left as it is'      => array(array('un'), 'flexicontent_items_ext', array('un'), array()),
		'short text with punctuation stays'  => array(array('tonight', 'c++', "l'a", 'a-b'), 'flexicontent_items_ext', array('tonight', 'c++', "l'a", 'a-b'), array()),
		'prefixed words are long enough'     => array(array('vvvtonight', 'vvvun'), 'flexicontent_items_ext', array('vvvtonight', 'vvvun'), array()),
		'no words'                           => array(array(), 'flexicontent_items_ext', array(), array()),
	);

	foreach ($cases as $what => $case)
	{
		$words = $case[0];
		$conds = flexicontent_db::getShortWordConditions($words, $col, $case[1]);
		$same($case[2], $words, $what . ' (words left)');
		$same(array_map($short, $case[3]), $conds, $what . ' (conditions)');
	}

	// A search text with a quoted phrase builds the same condition for a short word
	$quoted = flexicontent_db::getQuotedFulltextCondition($col, flexicontent_db::getQuotedSearchTerms('"tonight" un', 'all'), 'all');
	$same($re('un'), flexicontent_db::getWordStartCondition($col, 'un'), 'start of a word');
	$same(true, strpos($quoted, $re('un')) !== false, 'same word start condition as a search with a quoted phrase');

	// The real "all words" code of both text search builders
	$all_words_code = function ($file) {
		$code = file_get_contents(__DIR__ . '/../' . $file);

		if (!preg_match('/^(\t+)case \'all\':\R(.*?)^\1\tbreak;\R/ms', $code, $m))
		{
			throw new RuntimeException('The "all words" case was not found in ' . $file);
		}

		return $m[2];
	};

	$run = function ($code, array $words, $si_tbl, $ts) {
		$db = \Joomla\CMS\Factory::$db;
		$words_np = $words;
		$original_text = implode(' ', $words);
		eval($code);

		return array($_index_match, $_index_relev, $_title_relev);
	};

	$match = function ($text, $column = 'ie.search_index') { return ' MATCH (' . $column . ") AGAINST ('" . $text . "' IN BOOLEAN MODE) "; };

	foreach (array('site/models/category.php', 'plugins/search/flexiadvsearch/flexiadvsearch.php') as $file)
	{
		$code = $all_words_code($file);

		list($index_match, $index_relev, $title_relev) = $run($code, array('al-dente', 'un'), 'flexicontent_items_ext', 'ie');
		$same(' (' . $match('+al-dente*') . ' AND ' . $short('un') . ') ', $index_match, $file . ': short word has a condition of its own');
		$same($match('+al-dente*'), $index_relev, $file . ': relevance does not require the short word');
		$same($match('al-dente* un*', 'i.title'), $title_relev, $file . ': title relevance is not changed');

		list($index_match) = $run($code, array('tonight', 'un', 'de'), 'flexicontent_items_ext', 'ie');
		$same(' (' . $match('+tonight*') . ' AND ' . $short('un') . ' AND ' . $short('de') . ') ', $index_match, $file . ': every short word is required');

		list($index_match, $index_relev) = $run($code, array('tonight', 'dente'), 'flexicontent_items_ext', 'ie');
		$same($match('+tonight* +dente*'), $index_match, $file . ': no short word, nothing changes');
		$same($match('+tonight* +dente*'), $index_relev, $file . ': no short word, relevance not changed');

		list($index_match) = $run($code, array('un', 'de'), 'flexicontent_items_ext', 'ie');
		$same($match('+un* +de*'), $index_match, $file . ': only short words, nothing changes');

		// The advanced index (InnoDB here) has its own minimum word length and table alias
		list($index_match) = $run($code, array('tonight', 'bol', 'un'), 'flexicontent_advsearch_index', 'ts');
		$same(' (' . $match('+tonight* +bol*', 'ts.search_index') . ' AND ' . $short('un', 'ts.search_index') . ') ', $index_match, $file . ': advanced index');
	}

	// Thai page of the search view: its words are required without the * and are left as they are
	\Joomla\CMS\Factory::$tag = 'th-TH';
	list($index_match) = $run($all_words_code('plugins/search/flexiadvsearch/flexiadvsearch.php'), array('tonight', 'un'), 'flexicontent_items_ext', 'ie');
	$same(true, strpos($index_match, "AGAINST ('+tonight +un' IN BOOLEAN MODE)") !== false && strpos($index_match, 'REGEXP') === false, 'Thai page is not changed');

	echo 'PASS: ' . $checks . " checks, an all-words search matches a word too short for the FULLTEXT index at the start of a word\n";
}
