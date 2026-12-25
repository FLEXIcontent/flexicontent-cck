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

use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\Database\DatabaseInterface;

require_once __DIR__ . '/bbcode.php';

/**
 * Translations of comments: the text of a comment in other content languages, like the translations of reviews.
 * A translation is displayed while its original is unchanged (the signature of the original is stored with it).
 */
class FlexicontentCommentTranslations
{
	const NONE       = 'none';        // There is no translation
	const OK         = 'ok';          // It is displayed
	const OUTDATED   = 'outdated';    // The original was changed after the translation, it is not displayed
	const INCOMPLETE = 'incomplete';  // It has no text, it is not displayed

	/** Maximum number of characters of a translated text (it can be longer than the original) */
	const MAX_TEXT = 30000;


	/**
	 * Get the content languages that comments can be translated into
	 *
	 * @return  array   language tag => language record (published and unpublished content languages)
	 */
	public static function getLanguages()
	{
		return LanguageHelper::getContentLanguages(array(0, 1), true, 'lang_code');
	}


	/**
	 * The tags of the published content languages
	 *
	 * @return  array
	 */
	public static function publishedLanguages()
	{
		$tags = array();

		foreach (static::getLanguages() as $tag => $language)
		{
			if ((int) ($language->published ?? 1) === 1)
			{
				$tags[] = $tag;
			}
		}

		return $tags;
	}


	/**
	 * Is the language the same one, e.g. 'en-GB' and 'en-US'
	 */
	public static function sameLanguage($a, $b)
	{
		return (string) $a !== '' && explode('-', (string) $a)[0] === explode('-', (string) $b)[0];
	}


	/**
	 * Signature of an original comment, a translation is outdated when the signature of its original changes
	 */
	public static function hash($text)
	{
		return md5(static::normalize($text));
	}


	/**
	 * Get the translations of comments
	 *
	 * @param   array   $comment_ids   The ids of the comments
	 *
	 * @return  array   comment id => array(language tag => translation record)
	 */
	public static function load($comment_ids)
	{
		$comment_ids = array_values(array_unique(array_filter(array_map('intval', (array) $comment_ids))));
		$found       = array();

		if (!$comment_ids)
		{
			return $found;
		}

		$db    = static::db();
		$query = $db->getQuery(true)
			->select('*')
			->from('#__flexicontent_comments_translations')
			->where('comment_id IN (' . implode(',', $comment_ids) . ')');

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
		{
			$found[(int) $row->comment_id][$row->language] = $row;
		}

		return $found;
	}


	/**
	 * Get the status of a translation
	 *
	 * @param   object       $comment       The original comment (text)
	 * @param   object|null  $translation   The translation record
	 *
	 * @return  string   One of the status constants
	 */
	public static function status($comment, $translation)
	{
		if (!$translation)
		{
			return static::NONE;
		}

		if (static::normalize($translation->text) === '')
		{
			return static::INCOMPLETE;
		}

		return $translation->original_hash === static::hash($comment->text) ? static::OK : static::OUTDATED;
	}


	/**
	 * Get the comments of a field and of items that have an up to date translation into a language
	 *
	 * @param   int      $field_id   The field
	 * @param   array    $item_ids   The ids of the items
	 * @param   string   $language   The language tag
	 *
	 * @return  array    The ids of the comments
	 */
	public static function getTranslatedIds($field_id, $item_ids, $language)
	{
		$item_ids = array_values(array_unique(array_filter(array_map('intval', (array) $item_ids))));
		$ids      = array();

		if (!$item_ids || (string) $language === '')
		{
			return $ids;
		}

		$db    = static::db();
		$query = $db->getQuery(true)
			->select('c.id, c.text, t.text AS translated_text, t.original_hash')
			->from('#__flexicontent_comments AS c')
			->join('INNER', '#__flexicontent_comments_translations AS t ON t.comment_id = c.id')
			->where('c.field_id = ' . (int) $field_id)
			->where('c.content_id IN (' . implode(',', $item_ids) . ')')
			->where('t.language LIKE ' . $db->quote(explode('-', $language)[0] . '-%'));

		// The 3rd argument asks the Falang database driver to not translate the original, other drivers ignore it
		foreach ($db->setQuery($query)->loadObjectList('', 'stdClass', false) ?: array() as $row)
		{
			$translation = (object) array('text' => $row->translated_text, 'original_hash' => $row->original_hash);

			if (static::status($row, $translation) === static::OK)
			{
				$ids[(int) $row->id] = (int) $row->id;
			}
		}

		return array_values($ids);
	}


	/**
	 * Replace the text of comments with their translation into the given language, comments that are written in
	 * this language or that have no up to date translation are not changed. A translated comment gets the
	 * properties 'translated' (the language of the translation) and 'original_text'
	 *
	 * @param   array    $comments   The comments (id, text, language), the objects are modified
	 * @param   string   $language   The language tag of the page
	 *
	 * @return  void
	 */
	public static function apply($comments, $language)
	{
		$foreign = array();

		foreach ($comments as $comment)
		{
			if ($comment && !static::sameLanguage($comment->language ?? '', $language))
			{
				$foreign[(int) $comment->id] = $comment;
			}
		}

		if (!$foreign || (string) $language === '')
		{
			return;
		}

		foreach (static::load(array_keys($foreign)) as $comment_id => $rows)
		{
			$comment = $foreign[$comment_id];

			// The translation of the exact language, otherwise of a variant of the language
			if (isset($rows[$language]))
			{
				$rows = array($language => $rows[$language]) + $rows;
			}

			foreach ($rows as $tag => $row)
			{
				if (static::sameLanguage($tag, $language) && static::status($comment, $row) === static::OK)
				{
					$comment->original_text = $comment->text;
					$comment->text          = $row->text;
					$comment->translated    = $tag;
					$comment->translation_engine = (string) ($row->engine ?? '');
					break;
				}
			}
		}
	}


	/**
	 * Store a translation of a comment
	 *
	 * @param   object   $comment   The original comment (id, text), the version that was translated
	 * @param   string   $tag       The language of the translation
	 * @param   string   $text      The translated text
	 * @param   string   $engine    The name of the translation engine, empty for a manual translation
	 *
	 * @return  void
	 */
	public static function store($comment, $tag, $text, $engine = '')
	{
		$db  = static::db();
		$row = (object) array(
			'comment_id'    => (int) $comment->id,
			'language'      => (string) $tag,
			'text'          => static::filter($text, static::MAX_TEXT),
			'original_hash' => static::hash($comment->text),
			'engine'        => preg_match('/^[a-z]{1,20}$/', (string) $engine) ? (string) $engine : '',
			'modified'      => Factory::getDate()->toSql(),
			'modified_by'   => (int) Factory::getApplication()->getIdentity()->id,
		);

		static::remove((int) $comment->id, $tag);
		$db->insertObject('#__flexicontent_comments_translations', $row);
	}


	/**
	 * Save the translations posted by the edit form of the manager (as the translations of the reviews)
	 *
	 * @param   object   $comment   The saved comment (id, text, language)
	 * @param   array    $posted    language tag => array(text, engine, uptodate, loaded)
	 *
	 * @return  void
	 */
	public static function save($comment, $posted)
	{
		$comment_id = (int) $comment->id;

		if (!$comment_id || !is_array($posted))
		{
			return;
		}

		$languages = static::getLanguages();
		$stored    = static::load($comment_id)[$comment_id] ?? array();

		foreach ($posted as $tag => $values)
		{
			// The language of the original has no translation (an existing one is kept, in case the language is changed back)
			if (!isset($languages[$tag]) || !is_array($values) || static::sameLanguage((string) $comment->language, $tag))
			{
				continue;
			}

			$text  = static::filter($values['text'] ?? '', static::MAX_TEXT);
			$old   = $stored[$tag] ?? null;
			$empty = static::normalize($text) === '';

			// Not changed in the form, and not confirmed or machine translated there: it keeps its status
			if (isset($values['loaded']) && empty($values['uptodate']) && $values['loaded'] === static::hash($text))
			{
				continue;
			}

			$changed = !$old || static::normalize($old->text) !== static::normalize($text);

			// An unchanged translation keeps the signature of the original that was translated, unless it is confirmed
			if (!$empty && !$changed && empty($values['uptodate']))
			{
				continue;
			}

			if ($empty)
			{
				if ($old)
				{
					static::remove($comment_id, $tag);
				}

				continue;
			}

			// A machine translation (made in the form) keeps the name of its engine, until it is edited
			$engine = (string) ($values['engine'] ?? '');
			$engine = preg_match('/^[a-z]{1,20}$/', $engine) ? $engine : ($changed ? '' : (string) ($old->engine ?? ''));

			static::store($comment, $tag, $text, $engine);
		}
	}


	/**
	 * Clean a translated value like the text of comments
	 */
	public static function filter($value, $maxlength)
	{
		return FlexicontentDiscussionBBCode::clean($value, $maxlength);
	}


	/**
	 * Delete the translations of comments
	 */
	public static function delete($comment_ids)
	{
		$comment_ids = array_values(array_unique(array_filter(array_map('intval', (array) $comment_ids))));

		if ($comment_ids)
		{
			$db = static::db();
			$db->setQuery(
				$db->getQuery(true)
					->delete('#__flexicontent_comments_translations')
					->where('comment_id IN (' . implode(',', $comment_ids) . ')')
			)->execute();
		}
	}


	protected static function remove($comment_id, $tag)
	{
		$db = static::db();
		$db->setQuery(
			$db->getQuery(true)
				->delete('#__flexicontent_comments_translations')
				->where('comment_id = ' . (int) $comment_id)
				->where('language = ' . $db->quote($tag))
		)->execute();
	}


	/**
	 * The comments with the given state of their translations into the given languages (filter of the manager)
	 *
	 * @param   string  $filter  'missing': some translation is missing, 'outdated': some is outdated, 'ok': all are up to date
	 * @param   array   $tags    The languages
	 *
	 * @return  array   The ids of the comments
	 */
	public static function findIds($filter, array $tags)
	{
		$db    = static::db();
		$found = array();
		$ids   = $db->setQuery($db->getQuery(true)
			->select('id')
			->from('#__flexicontent_comments')
			->where('CHAR_LENGTH(TRIM(text)) > 0')
			->order('id')
		)->loadColumn() ?: array();

		foreach (array_chunk($ids, 500) as $chunk)
		{
			$query = $db->getQuery(true)
				->select('id, text, language')
				->from('#__flexicontent_comments')
				->where('id IN (' . implode(',', array_map('intval', $chunk)) . ')');

			$stored = static::load($chunk);

			foreach ($db->setQuery($query)->loadObjectList() ?: array() as $comment)
			{
				if (static::normalize($comment->text) === '' || (string) $comment->language === '')
				{
					continue;
				}

				$statuses = array();

				foreach ($tags as $tag)
				{
					if (!static::sameLanguage($comment->language, $tag))
					{
						$statuses[] = static::status($comment, $stored[(int) $comment->id][$tag] ?? null);
					}
				}

				if (!$statuses)
				{
					continue;
				}

				if (($filter === 'missing' && array_intersect($statuses, array(static::NONE, static::INCOMPLETE)))
					|| ($filter === 'outdated' && in_array(static::OUTDATED, $statuses, true))
					|| ($filter === 'ok' && !array_diff($statuses, array(static::OK))))
				{
					$found[] = (int) $comment->id;
				}
			}
		}

		return $found;
	}


	/**
	 * Text for comparisons: the line endings of forms and of the database may differ
	 */
	protected static function normalize($value)
	{
		return trim(str_replace(array("\r\n", "\r"), "\n", (string) $value));
	}


	protected static function db()
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}
}
