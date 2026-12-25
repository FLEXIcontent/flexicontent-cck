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
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

require_once __DIR__ . '/translator.php';
require_once dirname(__DIR__) . '/reviewtranslations.php';

/**
 * Machine translation of reviews
 */
class FlexicontentReviewTranslator
{
	/**
	 * The language that a review is written in is not translated into itself
	 *
	 * @param   object   $review   The review (language)
	 * @param   array    $tags     Language tags
	 *
	 * @return  array    The languages that the review can be translated into
	 */
	public static function targets($review, array $tags)
	{
		return array_values(array_filter($tags, function ($tag) use ($review) {
			return !FlexicontentReviewTranslations::sameLanguage($review->language, $tag);
		}));
	}


	/**
	 * Get the languages that a review needs a machine translation into: those without a translation or without its text,
	 * and those with an outdated translation, if it was made by a machine or if manual ones may be replaced
	 *
	 * @param   object    $review      The review (id, title, text, language)
	 * @param   array     $tags        The wanted languages
	 * @param   array     $stored      The translations of the review: language tag => record
	 * @param   boolean   $overwrite   Replace outdated manual translations too
	 *
	 * @return  array     Language tags
	 */
	public static function pending($review, array $tags, array $stored, $overwrite = false)
	{
		$pending = array();

		foreach (self::targets($review, $tags) as $tag)
		{
			$translation = $stored[$tag] ?? null;
			$status      = FlexicontentReviewTranslations::status($review, $translation);

			if ($status === FlexicontentReviewTranslations::OK
				|| ($status === FlexicontentReviewTranslations::OUTDATED && !$overwrite && (string) ($translation->engine ?? '') === ''))
			{
				continue;
			}

			$pending[] = $tag;
		}

		return $pending;
	}


	/**
	 * Translate a title and a text
	 *
	 * @param   object   $engine   The translation engine
	 * @param   string   $title    The title
	 * @param   string   $text     The text
	 * @param   string   $source   Their language, empty: detected by the engine
	 * @param   string   $target   The language of the translation
	 *
	 * @return  array    title and text, cleaned like the values of reviews, and engine: the service that translated them
	 */
	public static function translate($engine, $title, $text, $source, $target)
	{
		// Plain text, also when somebody wrote HTML in it
		$translated = $engine->translate(array('title' => (string) $title, 'text' => (string) $text), $source, $target, false);

		return array(
			'title'  => FlexicontentReviewTranslations::filter($translated['title'], 255),
			'text'   => FlexicontentReviewTranslations::filter($translated['text'], FlexicontentReviewTranslations::MAX_TEXT),
			// The service that translated, the rotation can change it
			'engine' => $engine->serviceName(),
		);
	}


	/**
	 * Translate a review into the given languages and store the translations
	 *
	 * @param   object   $engine   The translation engine
	 * @param   object   $review   The review (id, title, text, language)
	 * @param   array    $tags     The languages
	 * @param   int      $count    Incremented for every stored translation (also if a later one fails)
	 *
	 * @return  void
	 *
	 * @throws  FlexicontentTranslationException
	 */
	public static function translateReview($engine, $review, array $tags, &$count = 0)
	{
		foreach ($tags as $tag)
		{
			$translated = self::translate($engine, $review->title, $review->text, $review->language, $tag);

			FlexicontentReviewTranslations::store($review, $tag, $translated['title'], $translated['text'], $translated['engine']);
			$count++;
		}
	}


	/**
	 * Get reviews with the properties needed for translating them
	 *
	 * @param   array   $ids   The ids
	 *
	 * @return  array   The reviews of items, in the order of the ids
	 */
	public static function loadReviews(array $ids)
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

		if (!$ids)
		{
			return array();
		}

		$db    = self::db();
		$query = $db->getQuery(true)
			->select('id, content_id, title, text, language, state, approved')
			->from('#__flexicontent_reviews')
			->where('type = ' . $db->Quote('item'))
			->where('id IN (' . implode(',', $ids) . ')')
			->order('id');

		// The 3rd argument asks the Falang database driver to not translate the originals, other drivers ignore it
		return $db->setQuery($query)->loadObjectList('', 'stdClass', false) ?: array();
	}


	/**
	 * The voting field with the configuration of the type of an item
	 *
	 * @param   int   $content_id   The item
	 *
	 * @return  object|null
	 */
	public static function getField($content_id)
	{
		static $fields = array();

		$db      = self::db();
		$type_id = (int) $db->setQuery('SELECT type_id FROM #__flexicontent_items_ext WHERE item_id = ' . (int) $content_id)->loadResult();

		if (!array_key_exists($type_id, $fields))
		{
			$field = $db->setQuery('SELECT * FROM #__flexicontent_fields WHERE field_type = ' . $db->Quote('voting'))->loadObject();

			if ($field)
			{
				$item = (object) array('type_id' => $type_id);
				FlexicontentFields::loadFieldConfig($field, $item);
			}

			$fields[$type_id] = $field;
		}

		return $fields[$type_id];
	}


	/**
	 * Find the reviews that a batch translation has something to translate in
	 *
	 * @param   array|null   $ids         The selected reviews, null: all published and approved reviews
	 * @param   array        $tags        The wanted languages
	 * @param   boolean      $overwrite   Replace outdated manual translations too
	 *
	 * @return  array        array(ids of the reviews, number of reviews skipped because their language is not set)
	 */
	public static function queue($ids, array $tags, $overwrite = false)
	{
		if ($ids === null)
		{
			$db    = self::db();
			$query = $db->getQuery(true)
				->select('id')
				->from('#__flexicontent_reviews')
				->where('type = ' . $db->Quote('item'))
				->where('state = 1')
				->where('approved = 1')
				->where('CHAR_LENGTH(TRIM(text)) > 0')
				->order('id');
			$ids = $db->setQuery($query)->loadColumn() ?: array();
		}

		$queue     = array();
		$no_source = 0;

		foreach (array_chunk($ids, 200) as $chunk)
		{
			$reviews = self::loadReviews($chunk);
			$stored  = FlexicontentReviewTranslations::load($chunk);

			foreach ($reviews as $review)
			{
				// Reviews with only a rating have nothing to translate
				if (trim((string) $review->text) === '' || !flexicontent_html::reviewsMultilang(self::getField($review->content_id)))
				{
					continue;
				}

				if ((string) $review->language === '')
				{
					$no_source++;
				}
				elseif (self::pending($review, $tags, $stored[(int) $review->id] ?? array(), $overwrite))
				{
					$queue[] = (int) $review->id;
				}
			}
		}

		return array($queue, $no_source);
	}


	/**
	 * Translate published reviews automatically, if it is enabled in the voting field: the missing translations are added
	 * and the outdated machine translations are updated. A failure does not stop saving the review, it is logged
	 * (and shown in the administration)
	 *
	 * @param   array   $ids    The reviews that were published, approved or changed
	 * @param   array   $skip   Languages not to translate into
	 *
	 * @return  int     The number of translations made
	 */
	public static function autoTranslate(array $ids, array $skip = array())
	{
		$count = 0;

		try
		{
			$engine = null;

			// Messages of a failure, this can run on the frontend
			Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', false);

			foreach (self::loadReviews($ids) as $review)
			{
				if ((int) $review->state !== 1 || !(int) $review->approved || trim((string) $review->text) === '' || (string) $review->language === '')
				{
					continue;
				}

				$field = self::getField($review->content_id);

				if (!flexicontent_html::reviewsMultilang($field) || !(int) $field->parameters->get('reviews_auto_translate', 0))
				{
					continue;
				}

				$tags = array_values(array_diff(self::publishedLanguages(), $skip));
				$tags = self::pending($review, $tags, FlexicontentReviewTranslations::load($review->id)[(int) $review->id] ?? array());

				if (!$tags)
				{
					continue;
				}

				if (!$engine)
				{
					$engine = FlexicontentTranslator::getEngine();

					// The requests to the engine take time, do not stop in the middle of saving the review
					@set_time_limit(180);
				}

				self::translateReview($engine, $review, $tags, $count);
			}
		}
		catch (\Throwable $e)
		{
			self::warn($e);
		}

		return $count;
	}


	/**
	 * The tags of the published content languages
	 */
	public static function publishedLanguages()
	{
		$tags = array();

		foreach (FlexicontentReviewTranslations::getLanguages() as $tag => $language)
		{
			if ((int) ($language->published ?? 1) === 1)
			{
				$tags[] = $tag;
			}
		}

		return $tags;
	}


	/**
	 * Add the script of the translation buttons to the page, with its data
	 *
	 * @param   string  $kind  'review', or 'comment' for the comments / questions manager: its batch uses the tasks
	 *                         comment*, and its texts FLEXI_DC_* where the text of the reviews names the reviews
	 *
	 * @return  void
	 */
	public static function loadScript($kind = 'review')
	{
		$kind = $kind === 'comment' ? 'comment' : 'review';

		$app      = Factory::getApplication();
		$document = $app->getDocument();

		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, 'en-GB', true);
		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, null, true);

		$published = array_flip(self::publishedLanguages());
		$languages = array();

		foreach (FlexicontentReviewTranslations::getLanguages() as $tag => $language)
		{
			$languages[] = array('tag' => $tag, 'title' => $language->title, 'published' => isset($published[$tag]));
		}

		$text = array();

		foreach (array(
			'BATCH_UNTRANSLATED', 'BATCH_SELECTED', 'BATCH_UNTRANSLATED_DESC', 'BATCH_SELECTED_DESC', 'BATCH_NONE_SELECTED',
			'BATCH_LANGUAGES', 'BATCH_OVERWRITE', 'BATCH_NO_LANGUAGE_SELECTED', 'BATCH_START', 'BATCH_CANCEL', 'BATCH_STOP', 'BATCH_CLOSE',
			'BATCH_SEARCHING', 'BATCH_NOTHING', 'BATCH_PROGRESS', 'BATCH_DONE', 'BATCH_STOPPED', 'BATCH_NO_SOURCE',
			'FORM_EMPTY', 'FORM_REPLACES', 'FORM_DONE', 'TRANSLATING', 'TRANSLATE_OTHERS',
		) as $key)
		{
			$text[$key] = $kind === 'comment' && Factory::getApplication()->getLanguage()->hasKey('FLEXI_DC_' . $key)
				? Text::_('FLEXI_DC_' . $key)
				: Text::_('FLEXI_REVIEW_' . $key);
		}

		try
		{
			FlexicontentTranslator::getEngine();
			$problem = '';
		}
		catch (FlexicontentTranslationException $e)
		{
			$problem = $e->getMessage();
		}

		$document->addScriptOptions('flexicontent.translate', array(
			'kind'      => $kind,
			'token'     => Session::getFormToken(),
			'languages' => $languages,
			'problem'   => $problem,
			'text'      => $text,
		));
		$document->addScript(Uri::root(true) . '/administrator/components/com_flexicontent/assets/js/fc-translate.js', array('version' => FLEXI_VHASH), array('defer' => true));
	}


	/**
	 * Report a failure of an automatic translation: logged, and displayed in the administration
	 */
	private static function warn(\Throwable $e)
	{
		$message = Text::sprintf('FLEXI_REVIEW_AUTO_TRANSLATE_FAILED', $e->getMessage());

		try
		{
			Log::add($message, Log::WARNING, 'com_flexicontent');

			$app = Factory::getApplication();

			if ($app->isClient('administrator'))
			{
				$app->enqueueMessage(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), 'warning');
			}
		}
		catch (\Throwable $ignored)
		{
		}
	}


	private static function db()
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}
}
