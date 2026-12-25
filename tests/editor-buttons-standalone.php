<?php
/** Joomla can load editor buttons even with the FLEXIcontent system plugins disabled. */
namespace Joomla\CMS\Plugin { class CMSPlugin {} }
namespace Joomla\CMS\Session { class Session { public static function getFormToken() { return 'test'; } } }
namespace Joomla\CMS\Object { class CMSObject extends \stdClass {} }
namespace Joomla\CMS\Language { class Text { public static function _($key) { return $key; } } }

namespace {
	define('_JEXEC', 1);
	define('JVERSION', '6.0.0');

	foreach (['fccat', 'fcitem', 'fcfile'] as $name)
	{
		require dirname(__DIR__) . "/plugins/editors-xtd/$name/$name.php";
		$class = 'PlgButton' . $name;
		$button = (new $class)->onDisplay('article');

		if ($button->name !== $name || !str_contains($button->link, 'editor=article'))
		{
			throw new RuntimeException('Unexpected button for ' . $name);
		}
	}

	echo "All three editor buttons work without FLEXIcontent constants\n";
}
