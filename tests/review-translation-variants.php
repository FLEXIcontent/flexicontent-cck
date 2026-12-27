<?php
/**
 * The translation of a review into a variant of its own language, e.g. zh-CN to zh-TW. Runs the real apply().
 *
 * Run: php tests/review-translation-variants.php
 */
namespace Joomla\CMS\Language {
	class LanguageHelper {}
	class Text { public static function _($key) { return $key; } }
}
namespace {
	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/helpers/reviewtranslations.php'));
	$code   = '';
	foreach (array('sameLanguage', 'hash', 'status', 'apply', 'normalize') as $name)
	{
		if (!preg_match('/\n\t(?:public|private|protected) static function ' . $name . '\(.*?\n\t}\n/s', $source, $match)) throw new \RuntimeException("$name() not found");
		$code .= $match[0];
	}
	eval('class Translations { const NONE = "none", OK = "ok", OUTDATED = "outdated", INCOMPLETE = "incomplete"; public static $rows = array();'
		. 'public static function load($ids) { return array_intersect_key(self::$rows, array_flip($ids)); }' . $code . '}');

	$row = static function ($text, $original = 'original') {
		return (object) array('title' => '', 'text' => $text, 'original_hash' => Translations::hash('', $original));
	};
	$checks = 0;
	$show   = static function ($written, $page, $rows, $expected, $label) use (&$checks) {
		$review = (object) array('id' => 1, 'title' => '', 'text' => 'original', 'language' => $written);
		Translations::$rows = array(1 => $rows);
		Translations::apply(array($review), $page);
		if ($review->text !== $expected) throw new \RuntimeException("$label: $review->text");
		$checks++;
	};

	$show('zh-CN', 'zh-TW', array('zh-TW' => $row('traditional')), 'traditional', 'The translation into the exact language of the page');
	$show('zh-CN', 'zh-TW', array('zh-HK' => $row('hong kong')), 'original', 'Not a translation into a third variant');
	$show('zh-CN', 'zh-TW', array('zh-TW' => $row('traditional', 'earlier text')), 'original', 'Not an outdated one');
	$show('zh-CN', 'zh-CN', array('zh-CN' => $row('wrong')), 'original', 'The language of the original');
	$show('en-GB', 'en-US', array(), 'original', 'No translation');
	$show('de-DE', 'en-US', array('en-GB' => $row('british')), 'british', 'A variant for another language, as before');
	$show('de-DE', 'en-US', array('en-GB' => $row('british'), 'en-US' => $row('american')), 'american', 'The exact language first');
	$show('', 'en-GB', array('en-GB' => $row('english')), 'english', 'A review without a language, as before');
	echo "Review translations into variants passed ($checks checks)\n";
}
