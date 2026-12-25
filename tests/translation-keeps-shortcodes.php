<?php
/**
 * DeepL and Google translate the words in curly brackets, e.g. {loadposition name}. The translation gets the ones of the
 * original back, or is refused. Runs the real translate() with a double of a translation service.
 *
 * Run: php tests/translation-keeps-shortcodes.php
 */
namespace Joomla\CMS\Language {
	class Text {
		public static function _($key) { return $key; }
		public static function sprintf($key, ...$args) { return $key . '|' . implode('|', $args); }
	}
}
namespace Joomla\CMS\Component {
	class ComponentHelper {
		public static function getParams($name) { return new class { public function get($key, $default = null) { return $default; } }; }
	}
}
namespace {
	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', dirname(__DIR__) . '/admin');
	foreach (array('exception', 'splitter', 'engine') as $file) require_once dirname(__DIR__) . "/admin/helpers/translation/$file.php";

	class ServiceDouble extends FlexicontentTranslationEngine
	{
		public $answers = array();
		public function __construct() {}
		public function getName() { return 'Service'; }
		public function currentKey() { return 0; }
		public function countKeys() { return 1; }
		protected function request(array $texts, $source, $target, $html)
		{
			return array_map(function ($text) { return $this->answers[$text] ?? $text; }, $texts);
		}
	}

	$checks = 0;
	$same   = static function ($text, $answer, $expected, $label) use (&$checks) {
		$service = new ServiceDouble;
		$service->answers = array($text => $answer);
		try { $result = $service->translate(array($text), 'en-GB', 'de-DE')[0]; }
		catch (FlexicontentTranslationException $e) { $result = 'refused: ' . $e->getMessage(); }
		if ($result !== $expected) throw new \RuntimeException("$label\nexpected: $expected\nactual:   $result");
		$checks++;
	};

	$refused = 'refused: FLEXI_TRANSLATION_ERR_DAMAGED|Service|FLEXI_TRANSLATION_ERR_ANSWER_SHORTCODES';
	$same('Hello world', 'Hallo Welt', 'Hallo Welt', 'No brackets');
	$same('See {loadposition sidebar} here', 'Siehe {Ladeposition Seitenleiste} hier', 'Siehe {loadposition sidebar} hier', 'A translated name is put back');
	$same('{tab title=One}Text{/tab}', '{Registerkarte Titel=Eins}Text{/tab}', '{tab title=One}Text{/tab}', 'Only the changed one');
	$same('First {a} then {b}', 'Erst {b}, dann {a}', 'Erst {b}, dann {a}', 'Another order of the words');
	$same('{one x} and {two y}', '{eins x} und {zwei y}', $refused, 'Two changed ones that cannot be told apart');
	$same('{loadposition sidebar} and {loadposition footer}', '{Position Fuss} und {Position Seite}', $refused, 'Two changed ones in another order');
	$same('{a x} and {a x}', '{b x} und {b x}', '{a x} und {a x}', 'Two changed ones that were the same');
	$same('{tab title=One}Text{/tab}', '{Karte Titel=Eins}Text{/Karte}', '{tab title=One}Text{/tab}', 'An opening and a closing one');
	$same('{module 12} and {module 34}', '{Modul 34} und {Modul 12}', '{module 34} und {module 12}', 'The numbers tell which one it is');
	$same('See {loadposition sidebar}', 'Siehe Ladeposition', $refused, 'A lost one');
	$same('Hello', 'Hallo {x}', $refused, 'An added one');
	$same('<p>{mp4}film{/mp4}</p>', '<p>{mp4}Film{/ mp4}</p>', '<p>{mp4}Film{/mp4}</p>', 'HTML');
	$same('Costs {$5}', 'Kostet {\\0 $1}', 'Kostet {$5}', 'Characters with a meaning in a replacement');
	echo "Shortcodes in translations passed ($checks checks)\n";
}
