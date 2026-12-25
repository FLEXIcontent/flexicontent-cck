<?php
/**
 * Text filter of a category page and search view: the visitor is told what happened to a word that was not
 * searched as it was typed, with the same words in both views.
 *
 * Runs the real text search builders of the category model and of the search plugin on a stub index, the real helper
 * that prints the notice, and the real shared filter box template.
 *
 * - A too short word that is searched as a whole word has no notice: "all words", "any word" and an exact phrase.
 * - "... was searched as the start of a word": a search that would have to read every row of a very large table
 *   searches the start of a word ("+un* +de*") as before.
 * - "... is too short to search here": the natural modes leave the word out, and an exact phrase of short words
 *   in a very large table is not searched.
 * - A longer word that the index does not hold at all (missing, or too common) is left out of every search and is
 *   reported as before.
 * The texts do not name the minimum word length of the database.
 */
namespace Joomla\String {
	class StringHelper
	{
		public static function strlen($text) { return mb_strlen((string) $text, 'UTF-8'); }
	}
}

namespace Joomla\CMS\Language {
	class Text
	{
		public static array $strings = array();
		public static function _($key) { return self::$strings[$key] ?? $key; }
		public static function sprintf($key, ...$args) { return vsprintf(self::_($key), $args); }
	}
}

namespace Joomla\CMS\Uri {
	class Uri
	{
		public static function root($pathonly = false) { return ''; }
		public static function base($pathonly = false) { return ''; }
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
	define('FLEXI_VHASH', 'test');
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

	// The real language strings of the notice
	$keys = array(
		'FLEXI_WORDS_IGNORED_MISSING_COMMON', 'FLEXI_SEARCH_WORD_QUOTED',
		'FLEXI_SEARCH_WORD_SEARCHED_AS_WORD_START', 'FLEXI_SEARCH_WORDS_SEARCHED_AS_WORD_START',
		'FLEXI_SEARCH_WORD_TOO_SHORT_HERE', 'FLEXI_SEARCH_WORDS_TOO_SHORT_HERE',
	);

	foreach (preg_split('/\R/', file_get_contents($root . '/site/language/en-GB/en-GB.com_flexicontent.ini')) as $line)
	{
		if (preg_match('/^([A-Z_]+)="(.*)"$/', $line, $m) && in_array($m[1], $keys, true))
		{
			\Joomla\CMS\Language\Text::$strings[$m[1]] = $m[2];
		}
	}

	$same($keys, array_keys(array_replace(array_flip($keys), \Joomla\CMS\Language\Text::$strings)), 'language strings of the notice');
	$same(count($keys), count(\Joomla\CMS\Language\Text::$strings), 'every language string of the notice is in the en-GB file');

	foreach (array_slice($keys, 2) as $key)
	{
		$same(0, preg_match('/\d|minimum|%d/i', \Joomla\CMS\Language\Text::$strings[$key]), $key . ' does not name a minimum length');
	}
	/**
	 * The stub index: a MyISAM table (shortest indexed word: 4 characters) with these words.
	 * The items also have the words "un", "de" (too short for the index) and "about" (a stop word of MyISAM)
	 */
	\Joomla\CMS\Factory::$db = new class {
		public array $indexed = array('tonight', 'dente', 'under', 'dessert', 'sauce', 'delivery', 'ukraine');
		public int $data_length = 1000000;
		private $query;
		public function getPrefix() { return 'jos_'; }
		public function escape($text, $extra = false) { return $extra ? addcslashes(addslashes($text), '%_') : addslashes($text); }
		public function quote($text, $escape = true) { return "'" . ($escape ? addslashes($text) : $text) . "'"; }
		public function setQuery($query, $offset = 0, $limit = 0) { $this->query = $query; return $this; }
		public function loadObject() { return (object) array('Value' => 4); }

		// flexicontent_db::canScanWholeWords(): the size of the searched table
		public function loadResult()
		{
			// getViewableTextFieldsScope(): is a text-searchable field restricted for the visitor? Not on this stub site
			if (strpos($this->query, 'SELECT 1 FROM #__flexicontent_fields WHERE published = 1 AND issearch IN (1,2) AND access NOT IN (') === 0)
			{
				return null;
			}

			if (strpos($this->query, 'SELECT t.DATA_LENGTH FROM information_schema.TABLES') !== 0)
			{
				throw new RuntimeException('Unexpected query: ' . $this->query);
			}

			return $this->data_length;
		}

		public function loadAssocList($key = null, $column = null)
		{
			if (strpos($this->query, 'information_schema') !== false)
			{
				return array('jos_flexicontent_items_ext' => 'myisam', 'jos_flexicontent_items_tmp' => 'myisam');
			}

			// removeInvalidWords(): is this word, or a word that starts with it, in the index?
			if (!preg_match('/AGAINST \("\+(.*?)(\*?)" IN BOOLEAN MODE\)/u', $this->query, $m))
			{
				throw new RuntimeException('Unexpected query: ' . $this->query);
			}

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
		public array $state = array();

		public function __construct()
		{
			$this->input = new class($this) {
				private $app;
				public function __construct($app) { $this->app = $app; }
				public function get($name, $default = null, $filter = 'cmd') { return $this->app->request[$name] ?? $default; }
				public function getString($name, $default = '') { return $this->get($name, $default); }
				public function getCmd($name, $default = '') { return $this->get($name, $default); }
				public function getWord($name, $default = '') { return $this->get($name, $default); }
				public function set($name, $value) { $this->app->request[$name] = $value; }
			};
		}

		public function getUserState($key, $default = null) { return $this->state[$key] ?? $default; }
		// Not the site application: the words are looked up in all rows, see tests/third-review-leads.php for the site
		public function isClient($name) { return false; }
		// A visitor of the public level, who may view every text-searchable field of this stub site
		public function getIdentity() { return new class { public function getAuthorisedViewLevels() { return array(1); } }; }
		public function getLanguage() { return new class { public function getTag() { return 'en-GB'; } }; }

		public function getDocument()
		{
			return new class {
				public function getWebAssetManager() { return new class { public function addInline($type, $content) { return $this; } }; }
				public function addStyleSheet($url, $options = array()) {}
				public function addScript($url, $options = array()) {}
			};
		}
	}

	final class ParamsFixture
	{
		public array $values = array();
		public function get($key, $default = null) { return $this->values[$key] ?? $default; }
	}

	final class FlexicontentFields
	{
		public static $languageCalls = 0;
		public static $requestedFilters = array();

		public static function getFilters($name, $usage, $params, $checkAccess)
		{
			self::$requestedFilters[] = $name;
			$id = $name === 'persistent_filters' ? 44 : 45;

			return array((object) array('id' => $id, 'parameters' => new ParamsFixture));
		}

		public static function getLangHandler($tag, $hasHandlerOnly = false) { ++self::$languageCalls; return null; }
	}

	require $root . '/site/classes/helpers/db.php';

	$model  = file_get_contents($root . '/site/models/category.php');
	$plugin = file_get_contents($root . '/plugins/search/flexiadvsearch/flexiadvsearch.php');

	/**
	 * Run the text search builder of the category model for one request.
	 * The method keeps its result in a static variable, so every run gets a class of its own
	 */
	$search = function ($text, $phrase, array $params = array()) use ($model) {
		static $n = 0;
		$class = 'CategoryTextSearchFixture' . (++$n);

		eval('final class ' . $class . ' {
			public $_params; public $_active_search = null; public $_ignored_words = null;
			' . methodSource($model, '_buildTextSearch') . methodSource($model, '_setIgnoredWords') . methodSource($model, 'getIgnoredWords') . '
		}');

		$app = \Joomla\CMS\Factory::$app = new AppFixture;
		$app->request = array('option' => 'com_flexicontent', 'filter' => $text, 'searchphrase' => $phrase);

		$fixture = new $class;
		$fixture->_params = new ParamsFixture;
		$fixture->_params->values = $params;
		$sql = $fixture->_buildTextSearch();

		return array($sql, $fixture->getIgnoredWords(), $app->request);
	};

	// No text and disabled text both skip word processing. A literal zero is a real query.
	$same('', $search('  ', 'all')[0], 'blank text has no condition');
	$same('', $search('delivery', 'all', array('frontend_text_search' => 0))[0], 'disabled text has no condition');
	$same(0, FlexicontentFields::$languageCalls, 'no language work for blank or disabled searches');
	$search('0', 'all');
	$same(1, FlexicontentFields::$languageCalls, 'zero still goes through search');

	// The module may supply a field even when the category form is hidden. Locked filters always apply.
	eval('final class CategoryFieldFiltersFixture {
		public $_params, $_db, $_active_filts;
		public function getState($name) { return "com_flexicontent"; }
		public function _getFiltered($filter, $values, $mode) { return $values; }
		' . methodSource($model, '_buildFiltersWhere') . '
	}');
	$fields = new CategoryFieldFiltersFixture;
	$fields->_params = new ParamsFixture;
	$fields->_params->values = array('use_filters' => 0);
	\Joomla\CMS\Factory::$app->request = array('filter_44' => array('locked'), 'filter_45' => array('visitor'));
	$same(array(45 => array('visitor'), 44 => array('locked')), $fields->_buildFiltersWhere(), 'module and locked filters by default');
	$fields->_params->values['frontend_field_filters'] = 0;
	FlexicontentFields::$requestedFilters = array();
	$same(array(44 => array('locked')), $fields->_buildFiltersWhere(), 'visitor filters disabled');
	$same(array('persistent_filters'), FlexicontentFields::$requestedFilters, 'no visitor filter lookup');

	// The same for the text search builder of the search plugin: it hands its words to the search form in the request
	$search_view = function ($text, $phrase, array $params = array()) use ($plugin) {
		static $n = 0;
		$class = 'SearchTextSearchFixture' . (++$n);

		eval('final class ' . $class . ' { public $_params; public $_active_search = null; ' . methodSource($plugin, '_buildTextSearch') . ' }');

		$app = \Joomla\CMS\Factory::$app = new AppFixture;
		$app->request = array('option' => 'com_flexicontent', 'q' => $text, 'p' => $phrase);
		$app->state['com_flexicontent.min_word_len'] = empty($params['add_search_prefix']) ? 4 : 1;

		$fixture = new $class;
		$fixture->_params = new ParamsFixture;
		$fixture->_params->values = $params;
		$relevance = array();
		$sql = $fixture->_buildTextSearch($text, $phrase, 0, $relevance);

		return array($sql, $app->request);
	};
	// The whole-word condition of a short word, flexicontent_db::getWholeWordCondition()
	$whole = function ($pattern) { return "LEFT(ie.search_index, 100000) REGEXP '(?<![[:alnum:]\\\\p{M}_])" . $pattern . "(?![[:alnum:]\\\\p{M}_])'"; };
	$u_n = '[uùúûüũūŭůűųưǔụủứừửữự]\\\\p{M}*[nñńņňǹ]\\\\p{M}*';
	$d_e = '[dď]\\\\p{M}*[eèéêëēĕėęěẹẻẽếềểễệ]\\\\p{M}*';
	$un = $whole($u_n);
	$de = $whole($d_e);
	$zq = $whole('[zźżž]\\\\p{M}*q');
	$uk = $whole('[uùúûüũūŭůűųưǔụủứừửữự]\\\\p{M}*[kķ]\\\\p{M}*');
	$un_de = $whole($u_n . '[^[:alnum:]\\\\p{M}_]+' . $d_e);

	$html_helper = file_get_contents($root . '/site/classes/helpers/html.php');

	eval('final class flexicontent_html {
		' . methodSource($html_helper, 'searchWordsNotice', 'public static') . methodSource($html_helper, 'escapeShortcodes', 'public static') . '
		public static function searchphrase_selector(&$params, $formname = "adminForm") { return "<select name=\"p\"></select>"; }
	}');

	// [text, search phrase, words that are missing or too common, short words that were not searched,
	//  short words that were searched as the start of a word, a part of the SQL]
	$cases = array(
		'all: UK delivery, the word UK is searched'         => array('UK delivery', 'all', array(), array(), array(), "AGAINST ('+delivery*' IN BOOLEAN MODE) AND " . $uk),
		'all: UK alone is searched'                         => array('UK', 'all', array(), array(), array(), ' AND  ' . $uk),
		'any: UK delivery'                                  => array('UK delivery', 'any', array(), array(), array(), '(' . $uk . " OR MATCH (ie.search_index) AGAINST ('delivery*' IN BOOLEAN MODE))"),
		'natural: UK delivery'                              => array('UK delivery', 'natural', array(), array('UK'), array(), 'IN NATURAL LANGUAGE MODE'),
		'all: short word next to a longer word is searched' => array('tonight un', 'all', array(), array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND " . $un),
		'all: short word first'                             => array('un tonight', 'all', array(), array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND " . $un),
		'all: only short words are searched'                => array('un de', 'all', array(), array(), array(), '(' . $un . ' AND ' . $de . ')'),
		'all: one short word is searched'                   => array('un', 'all', array(), array(), array(), ' AND  ' . $un),
		'all: a repeated short word is searched once'       => array('un un', 'all', array(), array(), array(), ' AND  ' . $un . ' '),
		'all: short word that starts no indexed word is required' => array('tonight zq', 'all', array(), array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND " . $zq),
		'all: only a short word that starts no indexed word' => array('zq', 'all', array(), array(), array(), ' AND  ' . $zq),
		'all: stop word'                                    => array('tonight about', 'all', array('about'), array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE)"),
		'all: only a stop word'                             => array('about', 'all', array('about'), array(), array(), ' AND 0 = 1 '),
		'all: missing word and short word'                  => array('zzzzqqqq zq tonight', 'all', array('zzzzqqqq'), array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND " . $zq),
		'all: every word is searched'                       => array('tonight dente', 'all', array(), array(), array(), "AGAINST ('+tonight* +dente*' IN BOOLEAN MODE)"),
		'all: quoted phrase with a short word'              => array('"tonight" un', 'all', array(), array(), array(), '' . $un . ' AND MATCH'),
		'any: short word is searched'                       => array('tonight un', 'any', array(), array(), array(), '(' . $un . " OR MATCH (ie.search_index) AGAINST ('tonight*' IN BOOLEAN MODE))"),
		'any: only short words are searched'                => array('un de', 'any', array(), array(), array(), '(' . $un . ' OR ' . $de . ')'),
		'any: stop word'                                    => array('tonight about', 'any', array('about'), array(), array(), "AGAINST ('tonight*' IN BOOLEAN MODE)"),
		'any: every word is searched'                       => array('tonight dente', 'any', array(), array(), array(), "AGAINST ('tonight* dente*' IN BOOLEAN MODE)"),
		'exact: the phrase is matched as a whole'           => array('tonight un', 'exact', array(), array(), array(), "LIKE '%tonight un%'"),
		'exact: stop word inside the phrase'                => array('tonight about', 'exact', array(), array(), array(), "LIKE '%tonight about%'"),
		'exact: only short words are searched'              => array('un de', 'exact', array(), array(), array(), ' AND  ' . $un_de),
		'exact: only a stop word'                           => array('about', 'exact', array('about'), array(), array(), ' AND 0 = 1 '),
		'natural: the database leaves short words out'      => array('tonight un', 'natural', array(), array('un'), array(), 'IN NATURAL LANGUAGE MODE'),
		'natural: only a short word'                        => array('un', 'natural', array(), array('un'), array(), ' AND 0 = 1 '),
		'natural: stop word and short word'                 => array('tonight about un', 'natural', array('about'), array('un'), array(), 'IN NATURAL LANGUAGE MODE'),
		'no text'                                           => array('', 'all', array(), array(), array(), ''),
	);

	// A table that is too large to be read for a short word: the start of a word as before, and the visitor is told so
	$large_cases = array(
		'large, all: only short words'                      => array('un de', 'all', array(), array(), array('un', 'de'), "AGAINST ('+un* +de*' IN BOOLEAN MODE)"),
		'large, all: one short word'                        => array('vin', 'all', array(), array(), array('vin'), "AGAINST ('+vin*' IN BOOLEAN MODE)"),
		'large, all: UK alone'                              => array('UK', 'all', array(), array(), array('UK'), "AGAINST ('+UK*' IN BOOLEAN MODE)"),
		'large, all: UK delivery is searched'               => array('UK delivery', 'all', array(), array(), array(), "AGAINST ('+delivery*' IN BOOLEAN MODE) AND " . $uk),
		'large, all: a repeated short word is reported once' => array('un un', 'all', array(), array(), array('un'), "AGAINST ('+un*' IN BOOLEAN MODE)"),
		'large, all: next to a longer word it is searched'  => array('tonight un', 'all', array(), array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND " . $un),
		'large, any: short word only finds longer words'    => array('tonight un', 'any', array(), array(), array('un'), "AGAINST ('tonight* un*' IN BOOLEAN MODE)"),
		'large, exact: only short words'                    => array('un de', 'exact', array(), array('un', 'de'), array(), ' AND 0 = 1 '),
		'large, natural'                                    => array('tonight un', 'natural', array(), array('un'), array(), 'IN NATURAL LANGUAGE MODE'),
	);

	// The notice that each case shows, as plain text
	$notices = array(
		'natural: the database leaves short words out' => '‘un’ is too short to search here. Try a longer word.',
		'natural: only a short word'                   => '‘un’ is too short to search here. Try a longer word.',
		'natural: stop word and short word'            => '‘un’ is too short to search here. Try a longer word. Words ignored (missing or too common): about',
		'all: stop word'                               => 'Words ignored (missing or too common): about',
		'all: only a stop word'                        => 'Words ignored (missing or too common): about',
		'all: missing word and short word'             => 'Words ignored (missing or too common): zzzzqqqq',
		'any: stop word'                               => 'Words ignored (missing or too common): about',
		'exact: only a stop word'                      => 'Words ignored (missing or too common): about',
		'large, all: only short words'                 => '‘un’, ‘de’ were searched as the start of a word.',
		'large, all: one short word'                   => '‘vin’ was searched as the start of a word.',
		'large, all: UK alone'                         => '‘UK’ was searched as the start of a word.',
		'natural: UK delivery'                         => '‘UK’ is too short to search here. Try a longer word.',
		'large, all: a repeated short word is reported once' => '‘un’ was searched as the start of a word.',
		'large, any: short word only finds longer words' => '‘un’ was searched as the start of a word.',
		'large, exact: only short words'               => '‘un’, ‘de’ are too short to search here. Try longer words.',
		'large, natural'                               => '‘un’ is too short to search here. Try a longer word.',
	);

	$plain = function ($html) { return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'))); };

	foreach (array(1000000 => $cases, flexicontent_db::WHOLE_WORD_SCAN_MAX_BYTES + 1 => $large_cases) as $data_length => $list)
	{
		\Joomla\CMS\Factory::$db->data_length = $data_length;

		foreach ($list as $what => $case)
		{
			list($sql, $ignored, $request) = $search($case[0], $case[1]);

			$same($case[2], $ignored['stopwords'], $what . ' (missing or too common)');
			$same($case[3], $ignored['skippedwords'], $what . ' (not searched)');
			$same($case[4], $ignored['prefixwords'], $what . ' (searched as the start of a word)');
			$same(true, $case[5] === '' ? $sql === '' : strpos($sql, $case[5]) !== false, $what . ' (SQL): ' . $sql);

			// The category view prints the words of its model
			$notice = flexicontent_html::searchWordsNotice($ignored['stopwords'], $ignored['skippedwords'], $ignored['prefixwords']);
			$same($notices[$what] ?? '', $plain($notice), $what . ' (notice of the category view)');

			if ($case[0] === '')
			{
				continue;
			}

			$same(implode(' ', $case[2]), $request['ignoredwords'], $what . ' (request value of the stop words)');
			$same(implode(' ', $case[3]), $request['shortwords'], $what . ' (request value of the words that were not searched)');
			$same(implode(' ', $case[4]), $request['prefixwords'], $what . ' (request value of the words searched as the start of a word)');

			// The search view: the same condition, and its form prints the request values of the search plugin with the same helper
			list($search_sql, $search_request) = $search_view($case[0], $case[1]);
			$same($sql, $search_sql, $what . ' (the search view builds the same condition)');
			$same(
				$notice,
				flexicontent_html::searchWordsNotice($search_request['ignoredwords'] . ' ', $search_request['shortwords'], $search_request['prefixwords']),
				$what . ' (the search view shows the same notice)'
			);
		}
	}

	\Joomla\CMS\Factory::$db->data_length = 1000000;

	// "Small / common words searchable": every word has the prefix and is in the index, a short word as a whole word
	list($sql, $ignored) = $search('un de', 'all', array('add_search_prefix' => 1));
	$same(array('stopwords' => array(), 'skippedwords' => array(), 'prefixwords' => array()), $ignored, 'prefixed words are searched');
	$same(true, strpos($sql, "AGAINST ('+vvvun +vvvde' IN BOOLEAN MODE)") !== false, 'prefixed words (SQL): ' . $sql);

	/**
	 * The notice: what happened to a word, every word once, the words escaped
	 */
	$same('', flexicontent_html::searchWordsNotice(array(), array(), array()), 'no notice without words');
	$same('', flexicontent_html::searchWordsNotice('', ' ', ''), 'no notice without words (text)');
	$same('<b>‘vin’</b> was searched as the start of a word.', flexicontent_html::searchWordsNotice(array(), array(), array('vin')), 'searched as the start of a word');
	$same('<b>‘un’</b>, <b>‘de’</b> were searched as the start of a word.', flexicontent_html::searchWordsNotice(array(), array(), array('un', 'de')), 'two words searched as the start of a word');
	$same('<b>‘un’</b> is too short to search here. Try a longer word.', flexicontent_html::searchWordsNotice(array(), array('un')), 'a word that was not searched');
	$same('<b>‘un’</b>, <b>‘de’</b> are too short to search here. Try longer words.', flexicontent_html::searchWordsNotice('', 'un de'), 'two words that were not searched (text with spaces)');
	$same('Words ignored (missing or too common): <b>about</b>', flexicontent_html::searchWordsNotice('about', ''), 'stop words');
	$same(
		'<b>‘vin’</b> was searched as the start of a word. <br/> <b>‘un’</b> is too short to search here. Try a longer word. <br/> Words ignored (missing or too common): <b>about with</b>',
		flexicontent_html::searchWordsNotice(array('about', 'with'), ' un', array('vin')),
		'all three'
	);
	$same(
		'<b>‘un’</b>, <b>‘vin’</b> were searched as the start of a word. <br/> <b>‘de’</b> is too short to search here. Try a longer word. <br/> Words ignored (missing or too common): <b>about</b>',
		flexicontent_html::searchWordsNotice('about about ABOUT', array('un', 'de', 'Un', 'de'), 'un vin un'),
		'every word is listed once'
	);
	$same(
		'<b>‘&lt;i&gt;’</b>, <b>‘&quot;a&quot;’</b>, <b>‘b&amp;c’</b>, <b>‘&#039;d’</b> are too short to search here. Try longer words.',
		flexicontent_html::searchWordsNotice(array(), array('<i>', '"a"', 'b&c', "'d")),
		'the words are escaped'
	);
	$same(
		'<b>‘&lt;b&gt;x’</b> was searched as the start of a word. <br/> Words ignored (missing or too common): <b>&lt;script&gt;</b>',
		flexicontent_html::searchWordsNotice('<script>', '', array('<b>x')),
		'every list is escaped'
	);

	/**
	 * The shared filter box of the category templates prints the notice next to the text filter
	 */
	$render = function (array $vars) use ($root) {
		\Joomla\CMS\Factory::$app = new AppFixture;
		extract($vars);
		$params = new ParamsFixture;
		$form_id = $form_name = 'adminForm';
		$filters = array();
		$text_search_val = 'un de';
		ob_start();
		include $root . '/site/tmpl_common/filters.php';

		return ob_get_clean();
	};

	$notice = flexicontent_html::searchWordsNotice(array(), array(), array('un', 'de'));
	$html   = $render(array('text_search_notice' => $notice));
	$same(1, preg_match('/<div class="fc_filter_html fc_text_search">.*?name="filter".*?<span class="fc-mssg fc-note fc_ignored_words">' . preg_quote($notice, '/') . '<\/span>\s*<\/div>/s', $html), 'filter box with the notice');
	$same(false, strpos($render(array('text_search_notice' => '')), 'fc_ignored_words'), 'filter box without a notice');
	$same(false, strpos($render(array()), 'fc_ignored_words'), 'filter box of the filter module (no notice given)');

	// The category view hands the notice of its model to the filter form, the search view prints its words with the same helper
	$wiring = array(
		'site/views/category/view.html.php'             => '$lists[\'filter_notice\'] = flexicontent_html::searchWordsNotice($ignored_words[\'stopwords\'], $ignored_words[\'skippedwords\'], $ignored_words[\'prefixwords\']);',
		'site/tmpl_common/listings_filter_form_body.php' => '$text_search_notice = isset($this->lists[\'filter_notice\']) ? $this->lists[\'filter_notice\'] : \'\';',
		'site/views/search/tmpl/default_form.php'       => '$msg = flexicontent_html::searchWordsNotice($ignoredwords, $shortwords, $prefixwords);',
	);

	foreach ($wiring as $file => $line)
	{
		$same(true, strpos(file_get_contents($root . '/' . $file), $line) !== false, $file . ' uses the notice');
	}

	// The old notice helper and its text with the minimum word length of the database are not used any more
	foreach (array('site/classes/helpers/html.php', 'site/views/category/view.html.php', 'site/views/search/tmpl/default_form.php', 'site/tmpl_common/filters.php') as $file)
	{
		$source = file_get_contents($root . '/' . $file);
		$same(false, strpos($source, 'ignoredWordsNotice') !== false || strpos($source, 'FLEXI_WORDS_IGNORED_TOO_SHORT') !== false, $file . ' does not use the old notice');
	}

	// Every category template takes its filter form from the shared files
	foreach (glob($root . '/site/templates/*/category_items.php') as $file)
	{
		$same(1, preg_match('/tmpl_common\'\.DS\.\'listings_filter_form\.php\'/', file_get_contents($file)), basename(dirname($file)) . ' template uses the shared filter form');
	}

	echo 'PASS: ' . $checks . " checks, the category text filter and the search view report what happened to the words that were not searched as typed\n";
}
