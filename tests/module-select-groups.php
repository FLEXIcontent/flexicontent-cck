<?php
/**
 * Renders the real "select" layout of the items module. Its group titles used 'select.optgroup', a helper that Joomla has not had
 * since version 4, so the whole page stopped with an error. The titles must be real option groups, and the rest must stay as it was.
 */
namespace Joomla\CMS\HTML
{
	/** The two helpers the layout may use, as in Joomla 5 and 6. Any other name fails, as it does in Joomla */
	class HTMLHelper
	{
		public static function _($key, ...$args)
		{
			if ($key === 'select.option') return (object) ['value' => $args[0], 'text' => $args[1] ?? ''];
			if ($key !== 'select.groupedlist') throw new \InvalidArgumentException($key . ' not found.');

			[$data, $name, $options] = $args + [2 => []];
			$encode = static function ($text) { return htmlspecialchars($text, ENT_COMPAT, 'UTF-8'); };
			$html = '<select id="' . $name . '" name="' . $name . '"';
			foreach ($options['list.attr'] as $attr => $value) $html .= ' ' . $attr . '="' . $value . '"';
			$html .= '>';

			foreach ($data as $key => $group)
			{
				$label = $group['text'] ?? (is_int($key) ? null : $key);
				if ($label !== null) $html .= '<optgroup label="' . $encode($label) . '">';
				foreach ($group['items'] as $option)
				{
					$html .= '<option value="' . $encode($option->value) . '"' . ((string) $option->value === (string) ($options['list.select'] ?? null) ? ' selected="selected"' : '') . '>'
						. $encode(html_entity_decode($option->text, ENT_COMPAT, 'UTF-8')) . '</option>';
				}
				if ($label !== null) $html .= '</optgroup>';
			}
			return $html . '</select>';
		}
	}
}

namespace Joomla\CMS\Language
{
	class Text
	{
		public static $strings = [
			'FLEXI_PLEASE_SELECT' => 'Please select', 'FLEXI_UMOD_ALPHABETICAL' => 'Alphabetical', 'FLEXI_UMOD_RECENTLY_ADDED' => 'New &amp; &quot;fresh&quot;',
			'FLEXI_UMOD_CUSTOM_FIELD' => 'Items (order by: %s)',
		];
		public static function _($key) { return self::$strings[$key] ?? $key; }
		public static function sprintf($key, ...$args) { return vsprintf(self::_($key), $args); }
	}
}

namespace
{
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) { throw new ErrorException($message, 0, $severity, $file, $line); });
	define('_JEXEC', 1);
	define('JPATH_SITE', dirname(__DIR__));
	define('DS', DIRECTORY_SEPARATOR);

	class flexicontent_html { public static function loadFramework($name) {} }

	/** The drop-down that the layout prints for these orderings and items */
	$render = static function (array $ordering, array $list, $ordering_addtitle) {
		$module = (object) ['id' => 7, 'module' => 'mod_flexicontent'];
		$params = new class { public function get($name, $default = null) { return $default; } };
		$orderby_custom_field = (object) ['label' => 'Size & "Weight" <i>x</i>'];
		$moduleclass_sfx = ''; $catdata = false; $catdata_arr = [0 => false]; $list_totals = null; $show_more = 0;
		ob_start();
		try { include JPATH_SITE . '/modules/mod_flexicontent/tmpl/select.php'; } finally { $html = ob_get_clean(); }
		if (preg_match_all('~<select.*?</select>~s', $html, $matches) !== 1) throw new RuntimeException('The layout must print one drop-down');
		return $matches[0][0];
	};
	$same = static function ($actual, $expected, $message) {
		if ($actual !== $expected) throw new RuntimeException($message . "\nexpected: " . $expected . "\nactual:   " . $actual);
	};

	$item   = static function ($n) { return (object) ['link' => '/item/' . $n, 'title' => 'Item ' . $n]; };
	$option = static function (...$ids) { return implode('', array_map(static function ($n) { return '<option value="/item/' . $n . '">Item ' . $n . '</option>'; }, $ids)); };
	$group  = static function ($label, $options) { return '<optgroup label="' . $label . '">' . $options . '</optgroup>'; };

	// Name, id, class and script of the drop-down, and its first and selected choice, which belongs to no group
	$start = '<select id="select_list_7" name="select_list_7" class="use_select2_lib" onchange="window.location=this.form.select_list_7.value;">'
		. '<option value="" selected="selected">Please select</option>';
	$end   = '</select>';
	$list  = [
		'alpha' => ['featured' => [$item(3)], 'standard' => [$item(1), $item(2)]],
		'added' => ['standard' => [$item(2), $item(1)]],
		'field' => ['standard' => [$item(1)]],
		'other' => ['featured' => [$item(4)]],
	];

	$same($render(['alpha', 'added'], $list, 1), $start . $group('Alphabetical', $option(3, 1, 2)) . $group('New &amp; &quot;fresh&quot;', $option(2, 1)) . $end, 'Two groups, featured items first');
	$same($render(['alpha'], $list, 1), $start . $group('Alphabetical', $option(3, 1, 2)) . $end, 'One group');
	$same($render(['alpha'], $list, 1), $render(['alpha'], $list, 1), 'A second module on the page prints the same groups');
	$same($render(['alpha', 'added'], $list, 0), $start . $option(3, 1, 2, 2, 1) . $end, 'Group titles switched off');
	$same($render(['field', 'other'], $list, 1), $start . $group('Items (order by: Size &amp; &quot;Weight&quot; &lt;i&gt;x&lt;/i&gt;)', $option(1)) . $group('other', $option(4)) . $end, 'Encoded field label, and an ordering without a title of its own');
	$same($render(['random', 'alpha'], $list, 1), $start . $group('FLEXI_UMOD_RANDOM_ITEMS', '') . $group('Alphabetical', $option(3, 1, 2)) . $end, 'A group without items');

	// No other file may call the removed helper
	foreach (['admin', 'site', 'modules', 'plugins'] as $folder)
	{
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(JPATH_SITE . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file)
		{
			if ($file->getExtension() === 'php' && stripos(file_get_contents($file->getPathname()), 'select.optgroup') !== false) throw new RuntimeException('Removed Joomla helper select.optgroup used in ' . $file->getPathname());
		}
	}

	echo "PASS: the select layout of the items module groups its items without the removed Joomla helper, and no other file uses it\n";
}
