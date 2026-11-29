<?php
/**
 * Text filter of a category page: the visitor is told which words were not searched, as the search view does.
 *
 * Runs the real text search builder of the category model on a stub index, the real helpers that work out
 * and print the words, and the real shared filter box template.
 *
 * - A too short word is searched as a whole word (REGEXP), so it is not reported: "all words", "any word" and
 *   an exact phrase of short words.
 * - It is reported when it was not searched as a whole word: the natural modes leave it out, and a search that would
 *   have to read every row of a very large table searches the start of a word ("+un* +de*") as before.
 * - "Exact phrase": the whole text is matched, nothing is reported unless no word of it can be searched.
 * - A longer word that the index does not hold at all (missing, or too common) is left out of every search and is reported.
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
	foreach (preg_split('/\R/', file_get_contents($root . '/site/language/en-GB/en-GB.com_flexicontent.ini')) as $line)
	{
		if (preg_match('/^(FLEXI_WORDS_IGNORED_[A-Z_]+)="(.*)"$/', $line, $m))
		{
			\Joomla\CMS\Language\Text::$strings[$m[1]] = $m[2];
		}
	}

	$same(2, count(\Joomla\CMS\Language\Text::$strings), 'language strings of the notice');

	/**
	 * The stub index: a MyISAM table (shortest indexed word: 4 characters) with these words.
	 * The items also have the words "un", "de" (too short for the index) and "about" (a stop word of MyISAM)
	 */
	\Joomla\CMS\Factory::$db = new class {
		public array $indexed = array('tonight', 'dente', 'under', 'dessert', 'sauce');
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
		public static function getLangHandler($tag, $hasHandlerOnly = false) { return null; }
	}

	require $root . '/site/classes/helpers/db.php';

	$model = file_get_contents($root . '/site/models/category.php');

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

		// The model's constructor does this: the shortest searchable word, 1 with "Small / common words searchable"
		$app->state['com_flexicontent.min_word_len'] = empty($params['add_search_prefix']) ? 4 : 1;

		$fixture = new $class;
		$fixture->_params = new ParamsFixture;
		$fixture->_params->values = $params;
		$sql = $fixture->_buildTextSearch();

		return array($sql, $fixture->getIgnoredWords(), $app->request);
	};

	// The whole-word condition of a short word, flexicontent_db::getWholeWordCondition()
	$whole = function ($pattern) { return "REGEXP '(?<![[:alnum:]\\\\p{M}_])" . $pattern . "(?![[:alnum:]\\\\p{M}_])'"; };
	$u_n = '[uùúûüũūŭůűųưǔụủứừửữự]\\\\p{M}*[nñńņňǹ]\\\\p{M}*';
	$d_e = '[dď]\\\\p{M}*[eèéêëēĕėęěẹẻẽếềểễệ]\\\\p{M}*';
	$un = $whole($u_n);
	$de = $whole($d_e);
	$zq = $whole('[zźżž]\\\\p{M}*q');
	$un_de = $whole($u_n . '[^[:alnum:]\\\\p{M}_]+' . $d_e);

	// [text, search phrase, words reported as missing or too common, words reported as too short, a part of the SQL]
	$cases = array(
		'all: short word next to a longer word is searched' => array('tonight un', 'all', array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND ie.search_index " . $un),
		'all: short word first'                             => array('un tonight', 'all', array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND ie.search_index " . $un),
		'all: only short words are searched'                => array('un de', 'all', array(), array(), '(ie.search_index ' . $un . ' AND ie.search_index ' . $de . ')'),
		'all: one short word is searched'                   => array('un', 'all', array(), array(), ' AND  ie.search_index ' . $un),
		'all: a repeated short word is searched once'       => array('un un', 'all', array(), array(), ' AND  ie.search_index ' . $un . ' '),
		'all: short word that starts no indexed word is required' => array('tonight zq', 'all', array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND ie.search_index " . $zq),
		'all: only a short word that starts no indexed word' => array('zq', 'all', array(), array(), ' AND  ie.search_index ' . $zq),
		'all: stop word'                                    => array('tonight about', 'all', array('about'), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE)"),
		'all: only a stop word'                             => array('about', 'all', array('about'), array(), ' AND 0 = 1 '),
		'all: missing word and short word'                  => array('zzzzqqqq zq tonight', 'all', array('zzzzqqqq'), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND ie.search_index " . $zq),
		'all: every word is searched'                       => array('tonight dente', 'all', array(), array(), "AGAINST ('+tonight* +dente*' IN BOOLEAN MODE)"),
		'all: quoted phrase with a short word'              => array('"tonight" un', 'all', array(), array(), 'ie.search_index ' . $un . ' AND MATCH'),
		'any: short word is searched'                       => array('tonight un', 'any', array(), array(), '(ie.search_index ' . $un . " OR MATCH (ie.search_index) AGAINST ('tonight*' IN BOOLEAN MODE))"),
		'any: only short words are searched'                => array('un de', 'any', array(), array(), '(ie.search_index ' . $un . ' OR ie.search_index ' . $de . ')'),
		'any: stop word'                                    => array('tonight about', 'any', array('about'), array(), "AGAINST ('tonight*' IN BOOLEAN MODE)"),
		'any: every word is searched'                       => array('tonight dente', 'any', array(), array(), "AGAINST ('tonight* dente*' IN BOOLEAN MODE)"),
		'exact: the phrase is matched as a whole'           => array('tonight un', 'exact', array(), array(), "LIKE '%tonight un%'"),
		'exact: stop word inside the phrase'                => array('tonight about', 'exact', array(), array(), "LIKE '%tonight about%'"),
		'exact: only short words are searched'              => array('un de', 'exact', array(), array(), ' AND  ie.search_index ' . $un_de),
		'exact: only a stop word'                           => array('about', 'exact', array('about'), array(), ' AND 0 = 1 '),
		'natural: the database leaves short words out'      => array('tonight un', 'natural', array(), array('un'), 'IN NATURAL LANGUAGE MODE'),
		'natural: only a short word'                        => array('un', 'natural', array(), array('un'), ' AND 0 = 1 '),
		'no text'                                           => array('', 'all', array(), array(), ''),
	);

	// A table that is too large to be read for a short word: the start of a word as before, the words are reported
	$large_cases = array(
		'large, all: only short words'                      => array('un de', 'all', array(), array('un', 'de'), "AGAINST ('+un* +de*' IN BOOLEAN MODE)"),
		'large, all: a repeated short word is reported once' => array('un un', 'all', array(), array('un'), "AGAINST ('+un*' IN BOOLEAN MODE)"),
		'large, all: next to a longer word it is searched'  => array('tonight un', 'all', array(), array(), "AGAINST ('+tonight*' IN BOOLEAN MODE) AND ie.search_index " . $un),
		'large, any: short word only finds longer words'    => array('tonight un', 'any', array(), array('un'), "AGAINST ('tonight* un*' IN BOOLEAN MODE)"),
		'large, exact: only short words'                    => array('un de', 'exact', array(), array('un', 'de'), ' AND 0 = 1 '),
		'large, natural'                                    => array('tonight un', 'natural', array(), array('un'), 'IN NATURAL LANGUAGE MODE'),
	);

	foreach (array(1000000 => $cases, flexicontent_db::WHOLE_WORD_SCAN_MAX_BYTES + 1 => $large_cases) as $data_length => $list)
	{
		\Joomla\CMS\Factory::$db->data_length = $data_length;

		foreach ($list as $what => $case)
		{
			list($sql, $ignored, $request) = $search($case[0], $case[1]);

			$same($case[2], $ignored['stopwords'], $what . ' (missing or too common)');
			$same($case[3], $ignored['shortwords'], $what . ' (too short)');
			$same(true, $case[4] === '' ? $sql === '' : strpos($sql, $case[4]) !== false, $what . ' (SQL): ' . $sql);

			if ($case[0] !== '')
			{
				$same(4, $ignored['min_word_len'], $what . ' (minimum length)');
				$same(implode(' ', $case[2]), $request['ignoredwords'], $what . ' (request value of the stop words)');
				$same(implode(' ', $case[3]), $request['shortwords'], $what . ' (request value of the short words)');
			}
		}
	}

	\Joomla\CMS\Factory::$db->data_length = 1000000;

	// "Small / common words searchable": every word has the prefix and is in the index, a short word as a whole word
	list($sql, $ignored) = $search('un de', 'all', array('add_search_prefix' => 1));
	$same(array(array(), array()), array($ignored['stopwords'], $ignored['shortwords']), 'prefixed words are searched');
	$same(true, strpos($sql, "AGAINST ('+vvvun +vvvde' IN BOOLEAN MODE)") !== false, 'prefixed words (SQL): ' . $sql);

	/**
	 * The notice: the same language strings as the search view, the words escaped
	 */
	$html_helper = file_get_contents($root . '/site/classes/helpers/html.php');

	eval('final class flexicontent_html {
		' . methodSource($html_helper, 'ignoredWordsNotice', 'public static') . '
		public static function searchphrase_selector(&$params, $formname = "adminForm") { return "<select name=\"p\"></select>"; }
	}');

	$same('', flexicontent_html::ignoredWordsNotice(array(), array(), 4), 'no notice without words');
	$same('', flexicontent_html::ignoredWordsNotice('', ' ', 4), 'no notice without words (text)');
	$same('Words ignored (too short, minimum length: 4): <b>un de</b>', flexicontent_html::ignoredWordsNotice(array(), array('un', 'de'), 4), 'short words');
	$same('Words ignored (missing or too common): <b>about</b>', flexicontent_html::ignoredWordsNotice('about', '', 4), 'stop words');
	$same(
		'Words ignored (missing or too common): <b>about</b> <br/> Words ignored (too short, minimum length: 3): <b>un</b>',
		flexicontent_html::ignoredWordsNotice(array('about'), ' un', 3),
		'both'
	);
	$same(
		'Words ignored (too short, minimum length: 4): <b>&lt;i&gt; &quot;a&quot; b&amp;c &#039;d</b>',
		flexicontent_html::ignoredWordsNotice(array(), array('<i>', '"a"', 'b&c', "'d"), 4),
		'the words are escaped'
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

	$notice = flexicontent_html::ignoredWordsNotice(array(), array('un', 'de'), 4);
	$html   = $render(array('text_search_notice' => $notice));
	$same(1, preg_match('/<div class="fc_filter_html fc_text_search">.*?name="filter".*?<span class="fc-mssg fc-note fc_ignored_words">' . preg_quote($notice, '/') . '<\/span>\s*<\/div>/s', $html), 'filter box with the notice');
	$same(false, strpos($render(array('text_search_notice' => '')), 'fc_ignored_words'), 'filter box without ignored words');
	$same(false, strpos($render(array()), 'fc_ignored_words'), 'filter box of the filter module (no notice given)');

	// The category view hands the notice of its model to the filter form, the search view prints its words with the same helper
	$wiring = array(
		'site/views/category/view.html.php'             => '$lists[\'filter_notice\'] = flexicontent_html::ignoredWordsNotice($ignored_words[\'stopwords\'], $ignored_words[\'shortwords\'], $ignored_words[\'min_word_len\']);',
		'site/tmpl_common/listings_filter_form_body.php' => '$text_search_notice = isset($this->lists[\'filter_notice\']) ? $this->lists[\'filter_notice\'] : \'\';',
		'site/views/search/tmpl/default_form.php'       => '$msg = flexicontent_html::ignoredWordsNotice($ignoredwords, $shortwords, $min_word_len);',
	);

	foreach ($wiring as $file => $line)
	{
		$same(true, strpos(file_get_contents($root . '/' . $file), $line) !== false, $file . ' uses the notice');
	}

	// Every category template takes its filter form from the shared files
	foreach (glob($root . '/site/templates/*/category_items.php') as $file)
	{
		$same(1, preg_match('/tmpl_common\'\.DS\.\'listings_filter_form\.php\'/', file_get_contents($file)), basename(dirname($file)) . ' template uses the shared filter form');
	}

	echo 'PASS: ' . $checks . " checks, the category text filter reports the words that were not searched\n";
}
