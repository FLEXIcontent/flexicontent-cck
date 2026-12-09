<?php
/**
 * @package         FLEXIcontent
 * @version         5.3
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

/**
 * Splits a text that is too long for one request of a translation service.
 *
 * Plain text is cut between paragraphs, otherwise between lines, sentences or words.
 * HTML is cut between elements, so every part is well formed: the tags of an element that is too long itself
 * are not sent to the service, they are kept and only its content is translated.
 *
 * Joining the parts always gives the original text.
 */
class FlexicontentTranslationSplitter
{
	/**
	 * Elements without content
	 */
	const VOID_TAGS = array('area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr');

	/**
	 * Elements that can be left open, the next one closes them
	 */
	const AUTO_CLOSED_TAGS = array('p', 'li', 'dt', 'dd', 'tr', 'td', 'th', 'option');

	/**
	 * Elements that are not translated if they are too long to be sent whole (code)
	 */
	const CODE_TAGS = array('pre', 'code', 'textarea', 'svg');

	/**
	 * Places where plain text can be cut, from the best to the worst: paragraphs, lines, sentences, words
	 */
	const BOUNDARIES = array('~(?<=\n\n)|(?<=\n\r\n)~', '~(?<=\n)~', '~(?<=[.!?…])(?=\s)|(?<=[。！？])~u', '~(?<=\s)(?=\S)~');

	private $limit;
	private $size;
	private $parts  = array();
	private $buffer = '';
	private $bytes  = 0;


	private function __construct($limit, callable $size)
	{
		$this->limit = (int) $limit;
		$this->size  = $size;
	}


	/**
	 * Split a text
	 *
	 * @param   string     $text    The text
	 * @param   boolean    $html    It is HTML
	 * @param   int        $limit   Maximum size of a part
	 * @param   callable   $size    function($string): the size that a string has in a request
	 *
	 * @return  array      The parts in their order: array(boolean to be translated, string). Parts that are not translated
	 *                     are the tags of split elements and the white space around the other parts
	 */
	public static function split($text, $html, $limit, callable $size)
	{
		$splitter = new self($limit, $size);

		if (!$html)
		{
			$splitter->addText((string) $text);
		}
		else
		{
			$nodes = self::parse((string) $text);

			// The markup could not be read: it is not cut, the service decides about the whole of it
			if ($nodes === null)
			{
				return array(array(true, (string) $text));
			}

			$splitter->addNodes($nodes);
		}

		$splitter->flush();

		return $splitter->parts;
	}


	private function fits($string)
	{
		return call_user_func($this->size, $string) <= $this->limit;
	}


	/**
	 * Add a string that fits in a part to the current part, or start a new one with it
	 */
	private function add($string)
	{
		$bytes = call_user_func($this->size, $string);

		if ($this->bytes + $bytes > $this->limit)
		{
			$this->flush();
		}

		$this->buffer .= $string;
		$this->bytes  += $bytes;
	}


	/**
	 * Finish the current part. The white space around it is not sent: services may remove it
	 */
	private function flush()
	{
		$buffer       = $this->buffer;
		$this->buffer = '';
		$this->bytes  = 0;

		$core  = trim($buffer);
		$start = strlen($buffer) - strlen(ltrim($buffer));

		if ($core === '')
		{
			$this->keep($buffer);
			return;
		}

		$this->keep(substr($buffer, 0, $start));
		$this->parts[] = array(true, $core);
		$this->keep((string) substr($buffer, $start + strlen($core)));
	}


	private function keep($string)
	{
		if ($string !== '')
		{
			$this->parts[] = array(false, $string);
		}
	}


	private function addText($text, $level = 0)
	{
		if ($this->fits($text))
		{
			$this->add($text);
		}
		elseif ($level < count(self::BOUNDARIES))
		{
			foreach (preg_split(self::BOUNDARIES[$level], $text, -1, PREG_SPLIT_NO_EMPTY) ?: array($text) as $piece)
			{
				$this->addText($piece, $level + 1);
			}
		}

		// A very long word: it is cut anywhere, a character takes at most 6 bytes in a request
		else
		{
			foreach (mb_str_split($text, max(1, intdiv($this->limit, 6)), 'UTF-8') as $piece)
			{
				$this->add($piece);
			}
		}
	}


	/**
	 * Add sibling nodes of an HTML tree
	 */
	private function addNodes(array $nodes)
	{
		foreach ($nodes as $node)
		{
			// Text
			if (is_string($node))
			{
				$this->addText($node);
				continue;
			}

			// A single tag, a comment, a script or a style
			if (is_array($node))
			{
				$whole = $node[0];
				$cut   = false;
			}
			else
			{
				$whole = self::render($node);
				$cut   = !in_array($node->name, self::CODE_TAGS, true);
			}

			if ($this->fits($whole))
			{
				$this->add($whole);
			}
			elseif ($cut)
			{
				$this->flush();
				$this->keep($node->open);
				$this->addNodes($node->children);
				$this->flush();
				$this->keep($node->close);
			}
			else
			{
				$this->flush();
				$this->keep($whole);
			}
		}
	}


	/**
	 * Read HTML into a tree: strings are text, arrays are single pieces of markup, objects are elements
	 *
	 * @return  array|null   The nodes, null on failure
	 */
	private static function parse($html)
	{
		$attributes = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';
		$pattern    = '~(<!--[^-]*+(?:-(?!->)[^-]*+)*+-->'
			. '|<(?:script|style)\b' . $attributes . '>(?s:.*?)</(?:script|style)\s*>'
			. '|</?[a-z]' . $attributes . '>'
			. '|<![^>]*+>)~i';

		$tokens = preg_split($pattern, $html, -1, PREG_SPLIT_DELIM_CAPTURE);

		if ($tokens === false)
		{
			return null;
		}

		$root  = (object) array('name' => '', 'open' => '', 'children' => array(), 'close' => '');
		$stack = array($root);

		foreach ($tokens as $n => $token)
		{
			if ($token === '')
			{
				continue;
			}

			// Text and markup alternate
			if ($n % 2 === 0)
			{
				end($stack)->children[] = $token;
				continue;
			}

			if (!preg_match('~^<(/?)([a-z][^\s/>]*)~i', $token, $tag) || preg_match('~^<(?:script|style)\b~i', $token))
			{
				end($stack)->children[] = array($token);
				continue;
			}

			$name = strtolower($tag[2]);

			if ($tag[1] === '/')
			{
				// Close the last open element of this name, and the elements left open inside it
				for ($i = count($stack) - 1; $i > 0 && $stack[$i]->name !== $name; $i--);

				if ($i > 0)
				{
					$stack[$i]->close = $token;
					array_splice($stack, $i);
				}
				else
				{
					end($stack)->children[] = array($token);
				}
			}
			elseif (in_array($name, self::VOID_TAGS, true) || substr($token, -2) === '/>')
			{
				end($stack)->children[] = array($token);
			}
			else
			{
				if (in_array($name, self::AUTO_CLOSED_TAGS, true) && end($stack)->name === $name)
				{
					array_pop($stack);
				}

				$element = (object) array('name' => $name, 'open' => $token, 'children' => array(), 'close' => '');
				end($stack)->children[] = $element;
				$stack[] = $element;
			}
		}

		return $root->children;
	}


	private static function render($node)
	{
		$html = $node->open;

		foreach ($node->children as $child)
		{
			$html .= is_string($child) ? $child : (is_array($child) ? $child[0] : self::render($child));
		}

		return $html . $node->close;
	}
}
