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

use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\Database\DatabaseInterface;

/**
 * Translations of reviews: the title and the text of a review in other content languages.
 * They are connected to the original review (like the language associations of content), but they are not reviews:
 * they have no rating, they are not counted and they are not listed.
 */
class FlexicontentReviewTranslations
{
	/**
	 * Statuses of a translation
	 */
	const NONE       = 'none';        // There is no translation
	const OK         = 'ok';          // It is displayed
	const OUTDATED   = 'outdated';    // The original was changed after the translation, it is not displayed
	const INCOMPLETE = 'incomplete';  // It has no text, it is not displayed

	/**
	 * Maximum number of characters of a translated text (it can be longer than the original)
	 */
	const MAX_TEXT = 30000;


	/**
	 * Get the content languages that reviews can be translated into
	 *
	 * @return  array   language tag => language record (published and unpublished content languages)
	 */
	public static function getLanguages()
	{
		return LanguageHelper::getContentLanguages(array(0, 1), true, 'lang_code');
	}


	/**
	 * Is the language the same one, e.g. 'en-GB' and 'en-US'
	 */
	public static function sameLanguage($a, $b)
	{
		return (string) $a !== '' && explode('-', (string) $a)[0] === explode('-', (string) $b)[0];
	}


	/**
	 * Signature of an original review, a translation is outdated when the signature of its original changes
	 */
	public static function hash($title, $text)
	{
		return md5(self::normalize($title) . "\n\n" . self::normalize($text));
	}


	/**
	 * Get the translations of reviews
	 *
	 * @param   array   $review_ids   The ids of the reviews
	 *
	 * @return  array   review id => array(language tag => translation record)
	 */
	public static function load($review_ids)
	{
		$review_ids = array_values(array_unique(array_filter(array_map('intval', (array) $review_ids))));
		$found      = array();

		if (!$review_ids)
		{
			return $found;
		}

		$db = self::db();

		$query = $db->getQuery(true)
			->select('*')
			->from('#__flexicontent_reviews_translations')
			->where('review_id IN (' . implode(',', $review_ids) . ')');

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
		{
			$found[(int) $row->review_id][$row->language] = $row;
		}

		return $found;
	}


	/**
	 * Get the status of a translation
	 *
	 * @param   object       $review        The original review (title, text)
	 * @param   object|null  $translation   The translation record
	 *
	 * @return  string   One of the status constants
	 */
	public static function status($review, $translation)
	{
		if (!$translation)
		{
			return self::NONE;
		}

		if (self::normalize($translation->text) === '')
		{
			return self::INCOMPLETE;
		}

		return $translation->original_hash === self::hash($review->title, $review->text) ? self::OK : self::OUTDATED;
	}


	/**
	 * Get the reviews of items that have an up to date translation into a language
	 *
	 * @param   array    $item_ids   The ids of the reviewed items
	 * @param   string   $language   The language tag
	 *
	 * @return  array    The ids of the reviews
	 */
	public static function getTranslatedReviewIds($item_ids, $language)
	{
		$item_ids = array_values(array_unique(array_filter(array_map('intval', (array) $item_ids))));
		$ids      = array();

		if (!$item_ids || (string) $language === '')
		{
			return $ids;
		}

		$db = self::db();

		$query = $db->getQuery(true)
			->select('r.id, r.title, r.text, t.text AS translated_text, t.original_hash')
			->from('#__flexicontent_reviews AS r')
			->join('INNER', '#__flexicontent_reviews_translations AS t ON t.review_id = r.id')
			->where('r.content_id IN (' . implode(',', $item_ids) . ')')
			->where('r.type = ' . $db->Quote('item'))
			->where('t.language LIKE ' . $db->Quote(explode('-', $language)[0] . '-%'));

		// The 3rd argument asks the Falang database driver to not translate the original, other drivers ignore it
		foreach ($db->setQuery($query)->loadObjectList('', 'stdClass', false) ?: array() as $row)
		{
			$translation = (object) array('text' => $row->translated_text, 'original_hash' => $row->original_hash);

			if (self::status($row, $translation) === self::OK)
			{
				$ids[(int) $row->id] = (int) $row->id;
			}
		}

		return array_values($ids);
	}


	/**
	 * Find the reviews of items that have a text, by the state of their translations
	 *
	 * @param   string   $filter   'missing': a language has no translation, or one without text,
	 *                             'outdated': a translation is older than its original,
	 *                             'ok': every language has an up to date translation
	 * @param   array    $tags     The languages that reviews should be translated into
	 *
	 * @return  array    The ids of the reviews
	 */
	public static function findIds($filter, array $tags)
	{
		$db    = self::db();
		$query = $db->getQuery(true)
			->select('id')
			->from('#__flexicontent_reviews')
			->where('type = ' . $db->Quote('item'))
			->where('CHAR_LENGTH(TRIM(text)) > 0')
			->order('id');

		$found = array();

		foreach (array_chunk($db->setQuery($query)->loadColumn() ?: array(), 500) as $chunk)
		{
			$query = $db->getQuery(true)
				->select('id, title, text, language')
				->from('#__flexicontent_reviews')
				->where('id IN (' . implode(',', array_map('intval', $chunk)) . ')')
				->order('id');

			// The 3rd argument asks the Falang database driver to not translate the originals, other drivers ignore it
			$reviews = $db->setQuery($query)->loadObjectList('', 'stdClass', false) ?: array();
			$stored  = self::load($chunk);

			foreach ($reviews as $review)
			{
				// The query trims only spaces, a text of empty lines has nothing to translate
				if (self::normalize($review->text) === '')
				{
					continue;
				}

				$statuses = array();

				foreach ($tags as $tag)
				{
					if (!self::sameLanguage($review->language, $tag))
					{
						$statuses[] = self::status($review, $stored[(int) $review->id][$tag] ?? null);
					}
				}

				if (!$statuses)
				{
					continue;
				}

				if (($filter === 'missing' && array_intersect($statuses, array(self::NONE, self::INCOMPLETE)))
					|| ($filter === 'outdated' && in_array(self::OUTDATED, $statuses, true))
					|| ($filter === 'ok' && !array_diff($statuses, array(self::OK))))
				{
					$found[] = (int) $review->id;
				}
			}
		}

		return $found;
	}


	/**
	 * Replace the title and the text of reviews with their translation into the given language,
	 * reviews that are written in this language or that have no up to date translation are not changed.
	 * A review in a variant of the language (e.g. zh-CN on a zh-TW page) is replaced only by a translation into the exact language
	 *
	 * @param   array    $reviews    The reviews (id, title, text, language), the objects are modified,
	 *                               a translated one gets the property 'translated' (the language of the translation)
	 * @param   string   $language   The language tag of the page
	 *
	 * @return  void
	 */
	public static function apply($reviews, $language)
	{
		$foreign = array();

		foreach ($reviews as $review)
		{
			if ($review && (string) ($review->language ?? '') !== (string) $language)
			{
				$foreign[(int) $review->id] = $review;
			}
		}

		if (!$foreign || (string) $language === '')
		{
			return;
		}

		$translations = self::load(array_keys($foreign));

		foreach ($translations as $review_id => $rows)
		{
			$review = $foreign[$review_id];

			// The translation of the exact language, otherwise of a variant of the language
			if (isset($rows[$language]))
			{
				$rows = array($language => $rows[$language]) + $rows;
			}

			$variant = self::sameLanguage($review->language ?? '', $language);

			foreach ($rows as $tag => $row)
			{
				if (($variant ? $tag === $language : self::sameLanguage($tag, $language)) && self::status($review, $row) === self::OK)
				{
					$review->title      = $row->title;
					$review->text       = $row->text;
					$review->translated = $tag;
					break;
				}
			}
		}
	}


	/**
	 * Save the translations of a review, as posted by the edit form
	 *
	 * @param   object   $review   The stored original review (id, title, text, language)
	 * @param   array    $posted   language tag => array('title', 'text', 'uptodate', 'engine', 'loaded'), a translation without title and text
	 *                             is deleted. 'loaded': signature of the values that the form displayed, unchanged values are ignored
	 *                             (the translation may have been changed meanwhile, e.g. translated automatically)
	 *
	 * @return  void
	 */
	public static function save($review, $posted)
	{
		$review_id = (int) $review->id;

		if (!$review_id || !is_array($posted))
		{
			return;
		}

		$languages = self::getLanguages();
		$stored    = self::load($review_id)[$review_id] ?? array();
		$hash      = self::hash($review->title, $review->text);

		foreach ($posted as $tag => $values)
		{
			// The language of the original has no translation (an existing one is kept, in case the language is changed back)
			if (!isset($languages[$tag]) || !is_array($values) || $tag === (string) $review->language)
			{
				continue;
			}

			$title = self::filter($values['title'] ?? '', 255);
			$text  = self::filter($values['text'] ?? '', self::MAX_TEXT);
			$old   = $stored[$tag] ?? null;
			$empty = self::normalize($title) === '' && self::normalize($text) === '';

			if (isset($values['loaded']) && empty($values['uptodate']) && $values['loaded'] === self::hash($title, $text))
			{
				continue;
			}

			$changed = !$old || self::normalize($old->title) !== self::normalize($title) || self::normalize($old->text) !== self::normalize($text);

			// An unchanged translation keeps the signature of the original that was translated, unless it is confirmed
			if (!$empty && !$changed && empty($values['uptodate']))
			{
				continue;
			}

			if ($empty)
			{
				if ($old)
				{
					self::remove($review_id, $tag);
				}

				continue;
			}

			// A machine translation (made in the form) keeps the name of its engine, until it is edited
			$engine = (string) ($values['engine'] ?? '');
			$engine = preg_match('/^[a-z]{1,20}$/', $engine) ? $engine : ($changed ? '' : (string) ($old->engine ?? ''));

			self::write($review_id, $tag, $title, $text, $hash, $engine);
		}
	}


	/**
	 * Store the machine translation of a review
	 *
	 * @param   object   $review   The original review (id, title, text), the version that was translated
	 * @param   string   $tag      The language of the translation
	 * @param   string   $title    The translated title
	 * @param   string   $text     The translated text
	 * @param   string   $engine   The name of the translation engine
	 *
	 * @return  void
	 */
	public static function store($review, $tag, $title, $text, $engine)
	{
		self::write((int) $review->id, $tag, self::filter($title, 255), self::filter($text, self::MAX_TEXT),
			self::hash($review->title, $review->text), $engine);
	}


	/**
	 * Clean the title or the text of a review or of its translation: invalid UTF-8 and control characters are removed,
	 * nothing else is changed. It is plain text, '<' is a character like any other ("I <3 it", "smaller than <500 mm"),
	 * so it must be escaped wherever it is displayed.
	 *
	 * @param   string   $value       The written text
	 * @param   int      $maxlength   Maximum number of characters, 0: any
	 *
	 * @return  string
	 */
	public static function filter($value, $maxlength = 0)
	{
		$value = mb_scrub(is_scalar($value) ? (string) $value : '', 'UTF-8');
		$value = (string) preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]~', '', $value);

		return $maxlength ? mb_substr($value, 0, (int) $maxlength, 'UTF-8') : $value;
	}


	private static function write($review_id, $tag, $title, $text, $hash, $engine)
	{
		$db  = self::db();
		$row = (object) array(
			'review_id'     => (int) $review_id,
			'language'      => $tag,
			'title'         => $title,
			'text'          => $text,
			'original_hash' => $hash,
			'engine'        => $engine,
			'modified'      => Factory::getDate()->toSql(),
			'modified_by'   => (int) Factory::getApplication()->getIdentity()->id,
		);

		self::remove($review_id, $tag);
		$db->insertObject('#__flexicontent_reviews_translations', $row);
	}


	private static function remove($review_id, $tag)
	{
		$db    = self::db();
		$query = $db->getQuery(true)
			->delete('#__flexicontent_reviews_translations')
			->where('review_id = ' . (int) $review_id)
			->where('language = ' . $db->Quote($tag));
		$db->setQuery($query)->execute();
	}


	/**
	 * Delete the translations of reviews
	 */
	public static function delete($review_ids)
	{
		$review_ids = array_values(array_unique(array_filter(array_map('intval', (array) $review_ids))));

		if ($review_ids)
		{
			$db    = self::db();
			$query = $db->getQuery(true)
				->delete('#__flexicontent_reviews_translations')
				->where('review_id IN (' . implode(',', $review_ids) . ')');
			$db->setQuery($query)->execute();
		}
	}


	/**
	 * Copy the translations of reviews to their copies
	 *
	 * @param   array   $ids_map   old review id => new review id
	 */
	public static function copy($ids_map)
	{
		$db = self::db();

		foreach (self::load(array_keys($ids_map)) as $review_id => $rows)
		{
			foreach ($rows as $row)
			{
				$row->review_id = (int) $ids_map[$review_id];
				$db->insertObject('#__flexicontent_reviews_translations', $row);
			}
		}
	}


	/**
	 * Text for comparisons: the line endings of forms and of the database may differ
	 */
	private static function normalize($value)
	{
		return trim(str_replace(array("\r\n", "\r"), "\n", (string) $value));
	}


	private static function db()
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}
}
