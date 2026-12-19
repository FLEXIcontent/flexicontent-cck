<?php
/**
 * Renders the real favourites icon layout. The elements that show the tooltip have no text, so Bootstrap would copy the tooltip,
 * with its HTML, into their aria-label: they must have a plain text aria-label of their own, and the tooltip must stay as it is.
 */

namespace Joomla\CMS\Language
{
	class Text
	{
		public static $strings = [
			'FLEXI_ADDREMOVE_FAVOURITE' => 'Favourites "A" & B',
			'FLEXI_ADDREMOVE_FAVOURITE_TIP' => 'Add/remove this item from your personal Favourites list.',
			'FLEXI_FAVOURE' => 'Add to favourites',
			'FLEXI_FAVOURE_LOGIN_TIP' => 'You need to login to favour this item.',
			'FLEXI_REMOVE_FAVOURITE' => 'Remove from favourites',
		];
		public static function _($key, $jsSafe = false) { return self::$strings[$key] ?? $key; }
		public static function script($key, $jsSafe = false) {}
	}
}

namespace Joomla\CMS
{
	class Factory
	{
		public static $userId = 0;
		public static function getApplication() { return new \FavTestApp; }
	}
}

namespace Joomla\CMS\Component
{
	class ComponentHelper
	{
		public static function getParams($option) { return new \Joomla\Registry\Registry(['use_font_icons' => 1, 'add_tooltips' => 1]); }
	}
}

namespace Joomla\Registry
{
	class Registry
	{
		private $data;
		public function __construct($data = []) { $this->data = (array) $data; }
		public function get($name, $default = null) { return $this->data[$name] ?? $default; }
	}
}

namespace Joomla\CMS\HTML
{
	class HTMLHelper
	{
		public static function _($name) { return ''; }
		public static function image($file, $alt, $attribs = null) { return '<img src="' . $file . '" alt="' . htmlspecialchars($alt, ENT_COMPAT, 'UTF-8') . '" ' . $attribs . '>'; }
		// As Joomla's HTMLHelper::tooltipText() with $translate and $escape
		public static function tooltipText($title, $content)
		{
			return htmlspecialchars('<strong>' . \Joomla\CMS\Language\Text::_($title) . '</strong><br>' . \Joomla\CMS\Language\Text::_($content), ENT_COMPAT, 'UTF-8');
		}
	}
}

namespace Joomla\CMS\Uri
{
	class Uri
	{
		public static function base($pathonly = false) { return $pathonly ? '' : 'https://example.org/'; }
		public static function root($pathonly = false) { return $pathonly ? '' : 'https://example.org/'; }
	}
}

namespace Joomla\CMS\Router
{
	class Route
	{
		public static function _($url) { return $url; }
	}
}

namespace
{
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	define('JPATH_BASE', __DIR__);
	define('_JEXEC', 1);
	require_once __DIR__ . '/../site/classes/helpers/favs.php';
	define('FLEXI_VHASH', 'test');

	final class FavTestDocument
	{
		public static $scripts = [], $inline = [];
		public function __construct(protected string $_template = '') {}
		public function getBuffer() { return []; }
		public function addScriptDeclaration($js) { self::$inline[] = $js; }
		public function addScript($url, $options = []) { self::$scripts[] = $url; }
		public function getWebAssetManager() { return $this; }
		public function useScript($name) { return $this; }
	}

	final class FavTestApp
	{
		public static $listeners = [];
		public function isClient($name) { return $name === 'site'; }
		public function getInput() { return $this; }
		public function getCmd($key, $default) { return $default; }
		public function getDispatcher() { return $this; }
		public function addListener($name, $callback) { self::$listeners[$name][] = $callback; }
		public function getDocument() { return new FavTestDocument; }
		public function getIdentity() { return (object) ['id' => \Joomla\CMS\Factory::$userId]; }
	}

	final class flexicontent_html
	{
		public static function loadFramework($name) {}
		public static function getToolTip($title = '', $content = '', $translate = 1, $escape = 1) { return \Joomla\CMS\HTML\HTMLHelper::tooltipText($title, $content); }
		public static function getUserCurrentLang($short = true) { return 'en-GB'; }
		public static function getSiteDefaultLang() { return 'en-GB'; }
	}

	final class FLEXIUtilities
	{
		public static function getLanguages() { return (object) ['en-GB' => (object) ['sef' => 'en']]; }
	}

	final class FlexicontentHelperRoute
	{
		public static function getItemRoute($slug, $catslug, $Itemid = 0, $item = null) { return 'index.php?option=com_flexicontent&view=item&id=' . $slug; }
	}

	$source = file_get_contents(__DIR__ . '/../site/layouts/flexicontent_fields/favourites/favicon.php');

	// Every render compiles the layout again, so that its static variables start empty for each configuration
	$render = static function ($userId, array $fieldParams, $favoured, $defer = false, $published = 1) use ($source) {
		\Joomla\CMS\Factory::$userId = $userId;
		$displayData = [
			'deferAssets' => $defer,
			'field'    => (object) ['id' => 12, 'published' => $published, 'attribs' => $fieldParams],
			'item'     => (object) ['id' => 7, 'title' => 'A & B', 'slug' => '7:a-b', 'categoryslug' => '3:c', 'url' => 'index.php?id=7'],
			'type'     => 'item',
			'favoured' => $favoured,
		];
		ob_start();
		try { eval('?>' . $source); } finally { $html = ob_get_clean(); }
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $html . '</div>', LIBXML_NOERROR);
		return new DOMXPath($dom);
	};

	// The same guest cookie may still exist after a login while the field was unpublished.
	$favs = flexicontent_favs::getInstance();
	$favs->records = (object) ['item' => [7 => 1]];
	\Joomla\CMS\Factory::$userId = 0;
	if (flexicontent_favs::guestItems() !== [7 => 1]) throw new RuntimeException('Guest favourite missing');
	\Joomla\CMS\Factory::$userId = 42;
	if (flexicontent_favs::guestItems() !== []) throw new RuntimeException('Guest cookie overrode account favourites');
	if ($favs->getRecords()->item !== [7 => 1]) throw new RuntimeException('Login import lost guest data');

	// Unpublished direct icons and prepared (but unused) fields add no assets.
	$disabled = $render(42, [], -1, false, 0);
	if ($disabled->query('//label')->length) throw new RuntimeException('Disabled module still offers removal');
	$prepared = $render(42, [], 0, true);
	$render(42, [], 0, true);
	$event = new class {
		public $html = '<article>Only the title</article>';
		public $name = 'onAfterDisplay';
		public function getName() { return $this->name; }
		public function getArgument($key, $default = null) {
			if ($key === 'document') return new FavTestDocument($this->html);
			return $key === 'source' ? $this->html : (object) ['content' => $this->html];
		}
	};
	if (count(FavTestApp::$listeners['onAfterDisplay'] ?? []) !== 1) throw new RuntimeException('Expected one listener');
	foreach (['onAfterDisplay', 'onAfterRenderModule', 'onBeforeCompileHead'] as $name)
	{
		$event->name = $name;
		FavTestApp::$listeners[$name][0]($event);
	}
	if (FavTestDocument::$scripts || FavTestDocument::$inline) throw new RuntimeException('Unused field loaded assets');
	// Only the site template prints the field, as when rendering a raw module.
	$event->html = $prepared->document->saveHTML();
	$event->name = 'onBeforeCompileHead';
	FavTestApp::$listeners['onBeforeCompileHead'][0]($event);
	if (count(FavTestDocument::$scripts) !== 1) throw new RuntimeException('Template heart missing its script');
	$event->name = 'onAfterRenderModule';
	FavTestApp::$listeners['onAfterRenderModule'][0]($event);
	$event->name = 'onAfterDisplay';
	FavTestApp::$listeners['onAfterDisplay'][0]($event);
	if (count(FavTestDocument::$scripts) !== 1 || count(FavTestDocument::$inline) !== 1)
		throw new RuntimeException('Rendered controls need exactly one script and one configuration');

	$tooltips = 0;
	$checkTooltips = static function (DOMXPath $xpath, $tooltip, $name, $what) use (&$tooltips) {
		$nodes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " hasTooltip ")]');
		if ($nodes->length !== 1) throw new RuntimeException($what . ': expected one element with the tooltip, found ' . $nodes->length);
		$node = $nodes->item(0);

		// The visible tooltip is unchanged: Bootstrap shows the title attribute as HTML
		if ($node->getAttribute('title') !== $tooltip) throw new RuntimeException($what . ': the tooltip changed to ' . $node->getAttribute('title'));

		// What Bootstrap's tooltip does to an element without text and without an aria-label
		if (trim($node->textContent) !== '') throw new RuntimeException($what . ': the tooltip element has text now, review this test');
		$label = $node->getAttribute('aria-label') !== '' ? $node->getAttribute('aria-label') : $node->getAttribute('title');
		if (strpos($label, '<') !== false || strpos($label, '&lt;') !== false) throw new RuntimeException($what . ': the aria-label contains markup: ' . $label);
		if ($label !== $name) throw new RuntimeException($what . ': the aria-label is "' . $label . '", expected "' . $name . '"');
		++$tooltips;
		return $node;
	};

	$toggleTip = '<strong>Favourites "A" & B</strong><br>Add/remove this item from your personal Favourites list.';
	$loginTip  = '<strong>Add to favourites</strong><br>You need to login to favour this item.';

	foreach ([1, 2] as $style)
	{
		// The add / remove toggle: a logged-in user, and a guest when guests may have favourites
		foreach ([[42, 0], [42, 1], [0, 1]] as [$userId, $guests])
		{
			foreach ([0, 1] as $favoured)
			{
				$what  = 'style ' . $style . ', user ' . $userId . ', favoured ' . $favoured;
				$xpath = $render($userId, ['toggle_style' => $style, 'allow_guests_favs' => $guests], $favoured);
				$node  = $checkTooltips($xpath, $toggleTip, 'Favourites "A" & B', $what);
				if ($node->nodeName !== 'label' || strpos($node->getAttribute('class'), 'fcfavs-toggle-btn') === false) throw new RuntimeException($what . ': the tooltip is not on the toggle label');

				$inputs = $xpath->query('.//input[@type="checkbox"][contains(@class, "fcfavs-toggle-input")]', $node);
				if ($inputs->length !== 1) throw new RuntimeException($what . ': the toggle has no checkbox');
				if ($inputs->item(0)->getAttribute('aria-label') !== 'Favourites "A" & B') throw new RuntimeException($what . ': the name of the checkbox changed');
				if ($inputs->item(0)->hasAttribute('checked') !== (bool) $favoured) throw new RuntimeException($what . ': wrong state of the checkbox');
			}
		}

		// A guest when guests may not have favourites: an icon that asks to log in
		$what  = 'style ' . $style . ', guest, login icon';
		$xpath = $render(0, ['toggle_style' => $style, 'allow_guests_favs' => 0], 0);
		$node  = $checkTooltips($xpath, $loginTip, 'Add to favourites', $what);
		if ($node->nodeName !== 'span' || $xpath->query('//input')->length) throw new RuntimeException($what . ': not the login icon');

		// The remove button of the favourites list has a plain title and no tooltip
		$what  = 'style ' . $style . ', remove button';
		$xpath = $render(42, ['toggle_style' => $style, 'allow_guests_favs' => 1], -1);
		$label = $xpath->query('//label[contains(@class, "fcfavs-delete-btn")]')->item(0);
		if (!$label || $label->getAttribute('title') !== 'Remove from favourites' || $label->hasAttribute('aria-label')) throw new RuntimeException($what . ': changed');
		if ($xpath->query('//*[contains(@class, "hasTooltip")]')->length) throw new RuntimeException($what . ': has a tooltip now');
	}

	echo "PASS: the favourites toggle has a plain text aria-label and keeps its tooltip ($tooltips tooltip elements)\n";
}
