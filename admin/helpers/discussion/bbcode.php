<?php
/**
 * @package         FLEXIcontent
 * @version         5.5
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

/**
 * The BBCode of the comments / questions: [b] [i] [u] [s] [quote] [quote=Name] [code] [url] [url=address]text[/url].
 * The lines that start with '> ' are a quote too (what the Quote button writes).
 *
 * The text is split into tags and plain parts, every plain part is escaped: only the tags written here reach the page.
 * A tag that is unknown, not closed, or has no usable address stays as the text that was written.
 */
class FlexicontentDiscussionBBCode
{
	/** Deepest nesting of the tags and of the quoted lines, deeper ones stay as text */
	const MAX_NESTING = 8;

	/** The address in a [url] tag */
	const URL = 'https?://[^\s\x00-\x1F<>"\'\[\]]+';

	/** Are the links to other sites clickable */
	protected $links;

	/** The host of this site, its links are always clickable */
	protected $host;

	/** Plain text instead of HTML */
	protected $plain;

	/** The HTML of the [code] tags, inserted at the end: nothing is changed inside of them */
	protected $code = array();


	protected function __construct($links, $host, $plain)
	{
		$this->links = (bool) $links;
		$this->host  = (string) $host;
		$this->plain = (bool) $plain;
	}


	/**
	 * The HTML of a text
	 *
	 * @param   string  $text   The text
	 * @param   bool    $links  The links to other sites are clickable, otherwise their address is displayed as text
	 * @param   string  $host   The host of this site, e.g. 'example.com'
	 *
	 * @return  string
	 */
	public static function toHtml($text, $links = true, $host = '')
	{
		return (new static($links, $host, false))->parse($text);
	}


	/**
	 * The text without the tags, for emails and the excerpts of the manager
	 */
	public static function plain($text)
	{
		return (new static(true, '', true))->parse($text);
	}


	/**
	 * A written text as it is stored: valid UTF-8 without control characters, and nothing else is changed. It is plain
	 * text, so '<' is a character like any other ("I <3 it", "if a < b", HTML in a [code] tag). It must be escaped
	 * wherever it is displayed: toHtml() does, the result of plain() does not.
	 *
	 * @param   string  $text       The posted text
	 * @param   int     $maxlength  Cut the text to this number of bytes, 0: do not cut it
	 */
	public static function clean($text, $maxlength = 0)
	{
		$text = mb_scrub(is_scalar($text) ? (string) $text : '', 'UTF-8');
		$text = str_replace(array("\r\n", "\r"), "\n", $text);
		$text = (string) preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]~', '', $text);

		$maxlength = (int) $maxlength;

		if ($maxlength <= 0 || strlen($text) <= $maxlength)
		{
			return $text;
		}

		// Never cut inside a character. Not mb_strcut(): Joomla has no replacement for it on servers without mbstring
		while ($maxlength > 0 && (ord($text[$maxlength]) & 0xC0) === 0x80)
		{
			$maxlength--;
		}

		return substr($text, 0, $maxlength);
	}


	/**
	 * Has the text links that can be allowed or not: links to other sites, outside of [code]
	 */
	public static function hasLinks($text, $host = '')
	{
		$text = preg_replace('~\[code\].*?\[/code\]~is', ' ', (string) $text);

		if (!preg_match_all('~\bhttps?://[^\s<>"\'\[]+~i', (string) $text, $found))
		{
			return false;
		}

		foreach ($found[0] as $url)
		{
			if (!static::isOwnLink(rtrim($url, '.,;:!?)'), $host))
			{
				return true;
			}
		}

		return false;
	}


	/**
	 * Is the address on this site. The host must be written right after the '//' and be followed by the path (or by
	 * nothing): addresses like https://this.site@other.site are not of this site
	 */
	public static function isOwnLink($url, $host)
	{
		$host = preg_replace('~^www\.~', '', strtolower((string) $host));

		return $host !== '' && preg_match('~^https?://(?:www\.)?' . preg_quote($host, '~') . '(?::\d+)?(?:[/?#]|$)~i', (string) $url) === 1;
	}


	protected function parse($text)
	{
		$text = str_replace(array("\r\n", "\r"), "\n", (string) $text);

		// Control characters are used below as marks
		$text = (string) preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F]~', '', $text);

		// Plain text keeps the '>' of the quoted lines
		if (!$this->plain)
		{
			$text = static::markQuotes($text);
		}

		$tokens = preg_split(
			'~(\[code\][^\x01\x02]*?\[/code\]|\[url\]\s*' . self::URL . '\s*\[/url\]|\[/?(?:b|i|u|s)\]|\[url=[^\]\n]*\]|\[/url\]'
			. '|\[quote(?:(?:=|[ \t]+name=)[^\]\n]*)?\]|\[/quote\]|\x01|\x02)~i',
			$text, -1, PREG_SPLIT_DELIM_CAPTURE
		);

		if ($tokens === false)
		{
			$tokens = array(str_replace(array("\x01", "\x02"), '', $text));
		}

		// The open tags, the first one is the whole text
		$stack = array(array('tag' => '', 'raw' => '', 'arg' => '', 'out' => ''));

		foreach ($tokens as $i => $token)
		{
			if ($i % 2 === 0)
			{
				$this->add($stack, $this->text($token, !$this->isInside($stack, array('url'))));
			}
			else
			{
				$this->tag($stack, $token);
			}
		}

		while (count($stack) > 1)
		{
			$this->unclosed($stack);
		}

		$out = $stack[0]['out'];

		if ($this->plain)
		{
			return $out;
		}

		// The line breaks around a quote and a block of code are not empty lines
		$out = preg_replace('~\n{0,2}(<blockquote class="fcdc-quote">|</blockquote>|\x04\d+\x04)\n{0,2}~', '$1', $out);
		$out = nl2br($out, false);

		return preg_replace_callback('~[\x03\x04](\d+)[\x03\x04]~', function ($m) {
			return $this->code[(int) $m[1]] ?? '';
		}, $out);
	}


	/**
	 * Put marks around the lines that start with '>', without the '>'
	 */
	protected static function markQuotes($text, $level = 0)
	{
		$lines  = explode("\n", $text);
		$out    = array();
		$quoted = array();
		$code   = false;

		// The last line that closes a block of code
		$last_close = -1;

		foreach ($lines as $n => $line)
		{
			if (stripos($line, '[/code]') !== false)
			{
				$last_close = $n;
			}
		}

		foreach ($lines as $n => $line)
		{
			if (!$code && $level < self::MAX_NESTING && isset($line[0]) && $line[0] === '>')
			{
				$quoted[] = (string) substr($line, isset($line[1]) && ($line[1] === ' ' || $line[1] === "\t") ? 2 : 1);
				continue;
			}

			if ($quoted)
			{
				$out[]  = "\x01" . static::markQuotes(implode("\n", $quoted), $level + 1) . "\x02";
				$quoted = array();
			}

			$out[] = $line;

			// A [code] still open at the end of the line and closed below: the '>' lines inside are code
			if (preg_match_all('~\[(/?)code\]~i', $line, $m))
			{
				$code = end($m[1]) === '' && $n < $last_close;
			}
		}

		if ($quoted)
		{
			$out[] = "\x01" . static::markQuotes(implode("\n", $quoted), $level + 1) . "\x02";
		}

		return implode("\n", $out);
	}


	/**
	 * A tag (or a mark of the quoted lines) found in the text
	 */
	protected function tag(array &$stack, $token)
	{
		if ($token === "\x01")
		{
			$stack[] = array('tag' => 'lines', 'raw' => '', 'arg' => '', 'out' => '');

			return;
		}

		if ($token === "\x02")
		{
			$this->close($stack, 'lines');

			return;
		}

		$lower = strtolower($token);

		if (strpos($lower, '[code]') === 0)
		{
			$this->add($stack, $this->code(substr($token, 6, -7)));

			return;
		}

		// [url]address[/url]
		if (strpos($lower, '[url]') === 0)
		{
			$url = trim(substr($token, 5, -6));

			$this->add($stack, $this->isInside($stack, array('url'))
				? $this->text($token, false)
				: ($this->plain ? $url : $this->link($url, $this->escape($url))));

			return;
		}

		if (strpos($lower, '[/') === 0)
		{
			if (!$this->close($stack, substr($lower, 2, -1)))
			{
				$this->add($stack, $this->text($token, false));
			}

			return;
		}

		$arg = '';

		if (strpos($lower, '[url=') === 0)
		{
			$tag   = 'url';
			$arg   = trim(substr($token, 5, -1), " \t\"'");
			$valid = preg_match('~^' . self::URL . '$~i', $arg) && !$this->isInside($stack, array('url'));
		}
		elseif (strpos($lower, '[quote') === 0)
		{
			$tag   = 'quote';
			$arg   = preg_match('~^\[quote(?:=|[ \t]+name=)(.*)\]$~i', $token, $m) ? trim($m[1], " \t\"'") : '';
			$valid = !$this->isInside($stack, array('b', 'i', 'u', 's', 'url'));
		}
		else
		{
			$tag   = substr($lower, 1, -1);
			$valid = true;
		}

		if (!$valid || count($stack) > self::MAX_NESTING)
		{
			$this->add($stack, $this->text($token, false));

			return;
		}

		$stack[] = array('tag' => $tag, 'raw' => $token, 'arg' => $arg, 'out' => '');
	}


	/**
	 * Close the last open tag of a kind, the tags opened after it and not closed stay as text
	 *
	 * @return  bool  False if there is none. A tag opened outside of quoted lines cannot be closed inside of them
	 */
	protected function close(array &$stack, $tag)
	{
		for ($i = count($stack) - 1; $i > 0; $i--)
		{
			if ($stack[$i]['tag'] === $tag)
			{
				while (count($stack) - 1 > $i)
				{
					$this->unclosed($stack);
				}

				$this->add($stack, $this->element(array_pop($stack)));

				return true;
			}

			if ($stack[$i]['tag'] === 'lines')
			{
				break;
			}
		}

		return false;
	}


	protected function unclosed(array &$stack)
	{
		$frame = array_pop($stack);

		$this->add($stack, $this->text($frame['raw'], false) . $frame['out']);
	}


	protected function add(array &$stack, $output)
	{
		$stack[count($stack) - 1]['out'] .= $output;
	}


	protected function isInside(array $stack, array $tags)
	{
		foreach ($stack as $frame)
		{
			if (in_array($frame['tag'], $tags, true))
			{
				return true;
			}
		}

		return false;
	}


	/**
	 * A closed tag with its content
	 */
	protected function element(array $frame)
	{
		$inner = $frame['out'];
		$arg   = $frame['arg'];

		switch ($frame['tag'])
		{
			case 'url':
				if ($this->plain)
				{
					return $inner === '' || $inner === $arg ? $arg : $inner . ' (' . $arg . ')';
				}

				return $this->link($arg, $inner);

			case 'quote':
			case 'lines':
				if ($this->plain)
				{
					return ($arg !== '' ? $arg . ': ' : '') . $inner;
				}

				return '<blockquote class="fcdc-quote">'
					. ($arg !== '' ? '<cite class="fcdc-cite">' . $this->escape($arg) . ':</cite>' : '')
					. trim($inner, "\n") . '</blockquote>';

			default:
				if ($this->plain)
				{
					return $inner;
				}

				$html = array('b' => 'strong', 'i' => 'em', 'u' => 'u', 's' => 's')[$frame['tag']];

				return '<' . $html . '>' . $inner . '</' . $html . '>';
		}
	}


	/**
	 * The content of a [code] tag: displayed as written, its addresses are never links
	 */
	protected function code($content)
	{
		if ($this->plain)
		{
			return $content;
		}

		$block = strpos($content, "\n") !== false;
		$html  = '<code class="fcdc-code">' . $this->escape($block ? trim($content, "\n") : $content) . '</code>';

		$this->code[] = $block ? '<pre class="fcdc-pre">' . $html . '</pre>' : $html;

		$mark = $block ? "\x04" : "\x03";

		return $mark . (count($this->code) - 1) . $mark;
	}


	/**
	 * A plain part of the text
	 *
	 * @param   string  $text     The part
	 * @param   bool    $linkify  Make links of the addresses
	 */
	protected function text($text, $linkify)
	{
		if ($this->plain)
		{
			return $text;
		}

		if (!$linkify)
		{
			return $this->escape($text);
		}

		$out = '';

		foreach (preg_split('~(\bhttps?://[^\s\x00-\x1F<>"\']+)~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part)
		{
			if ($i % 2 === 0)
			{
				$out .= $this->escape($part);
				continue;
			}

			// The punctuation after an address is not part of it
			$url  = rtrim($part, '.,;:!?)');
			$out .= $this->link($url, $this->escape($url)) . $this->escape(substr($part, strlen($url)));
		}

		return $out;
	}


	/**
	 * A link, or when it is not allowed its text followed by the address
	 *
	 * @param   string  $url    The address
	 * @param   string  $label  The HTML of the text of the link
	 */
	protected function link($url, $label)
	{
		$address = $this->escape($url);
		$label   = $label !== '' ? $label : $address;

		if (!$this->links && !static::isOwnLink($url, $this->host))
		{
			return $label === $address ? $address : $label . ' (' . $address . ')';
		}

		return '<a href="' . $address . '" rel="nofollow ugc noopener" target="_blank">' . $label . '</a>';
	}


	protected function escape($text)
	{
		return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
	}
}
