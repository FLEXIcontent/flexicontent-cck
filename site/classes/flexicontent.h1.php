<?php
/**
 * @package         FLEXIcontent
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPLv2 only
 */

defined('_JEXEC') or die;

/**
 * Builder of the custom <h1> heading, from a text like:
 *   Real text LANG_STRING real text <span class="name">{field_name}</span>
 *
 * The result is safe HTML: the only markup that gets through is <span class="..."> written in the
 * text itself, everything else (also field values and language strings) is escaped
 */
class FlexicontentCustomH1
{
	/**
	 * @param   string       $text  The template: plain text, span tags, language string keys and {field_name} placeholders
	 * @param   object|null  $item  The item whose field values are used, null: {field_name} is not replaced (categories)
	 *
	 * @return  string  Safe HTML, empty if no text is left to print
	 */
	public static function build($text, $item = null)
	{
		$html  = '';
		$depth = 0;

		// Odd parts are span tags and field placeholders, even parts are the text between them
		$parts = preg_split('#(<span(?:\s+class\s*=\s*(?:"[\w -]*"|\'[\w -]*\'))?\s*>|</span\s*>|\{[a-zA-Z0-9_-]+\})#i', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE);

		foreach ($parts as $i => $part)
		{
			if (!($i % 2))
			{
				$html .= self::escape(self::translate($part));
			}
			elseif ($part[0] === '{')
			{
				$html .= self::escape($item ? self::fieldText($item, substr($part, 1, -1)) : $part);
			}
			elseif ($part[1] !== '/')
			{
				// Written anew, so that nothing but the class names is taken from the text
				$html .= preg_match('/["\']([^"\']*)["\']/', $part, $class) ? '<span class="' . $class[1] . '">' : '<span>';
				$depth++;
			}
			elseif ($depth)
			{
				$html .= '</span>';
				$depth--;
			}
		}

		// Close what was left open, so that the heading can not swallow the page
		$html .= str_repeat('</span>', $depth);

		// A span of an empty field
		do
		{
			$html = preg_replace('#<span[^>]*>\s*</span>#', ' ', $html, -1, $count);
		}
		while ($count);

		$html = trim(preg_replace('/\s+/u', ' ', $html));

		return trim(strip_tags($html)) === '' ? '' : $html;
	}


	protected static function escape($text)
	{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}


	// Upper case words with an underscore are language string keys, if the language has such a string
	public static function translate($text)
	{
		$language = \Joomla\CMS\Factory::getApplication()->getLanguage();

		return preg_replace_callback('/\b[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+\b/', static function ($match) use ($language) {
			return $language->hasKey($match[0]) ? \Joomla\CMS\Language\Text::_($match[0]) : $match[0];
		}, $text);
	}


	/**
	 * Render a copy of the field, so that its display on the page stays as configured.
	 * The heading lists multiple values with commas, without the opening / closing texts of the field
	 */
	protected static function fieldHtml($item, $name)
	{
		if (!isset($item->fields[$name]))
		{
			return '';
		}

		$field = clone $item->fields[$name];
		unset($field->display, $field->value);
		FlexicontentFields::loadFieldConfig($field, $item);

		$field->parameters = clone $field->parameters;
		$field->parameters->set('separatorf', 3);  // Comma
		$field->parameters->set('opentag', '');
		$field->parameters->set('closetag', '');
		$field->parameters->set('show_acc_msg', 0);  // No "no access" message inside the heading

		$values = null;
		FlexicontentFields::renderField($item, $field, $values, 'display', FLEXI_ITEMVIEW, true, false, $reload_field_params = false);

		return isset($field->display) ? implode(', ', (array) $field->display) : '';
	}


	// The displayed value of a field as plain text, empty for unknown fields and fields without access
	protected static function fieldText($item, $name)
	{
		if ($name === 'title')
		{
			return (string) $item->title;
		}

		$html = self::fieldHtml($item, $name);
		$html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', (string) $html);

		// Tags separate the words of block markup, inline markup must not split them
		$html = preg_replace('#<(br|hr|/?(p|div|li|ul|ol|tr|td|h[1-6]))\b[^>]*>#i', ' ', $html);

		return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}
}
