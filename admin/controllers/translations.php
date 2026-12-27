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
use Joomla\CMS\Session\Session;

require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/reviewtranslator.php';

/**
 * Ajax tasks of the machine translation, all of them respond with JSON
 */
class FlexicontentControllerTranslations extends \Joomla\CMS\MVC\Controller\BaseController
{
	/**
	 * Maximum number of reviews translated by one request of a batch
	 */
	const BATCH_SIZE = 10;


	/**
	 * Configuration page: translate a sample with the engine and the key entered in the form
	 */
	public function test()
	{
		$user = Factory::getApplication()->getIdentity();
		$this->guard($user->authorise('core.admin', 'com_flexicontent') || $user->authorise('core.options', 'com_flexicontent'));

		$engine = $this->input->post->get('engine', '', 'cmd');
		$key    = $this->input->post->get('key', '', 'raw');
		$site   = (string) \Joomla\CMS\Component\ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
		$target = FlexicontentReviewTranslations::sameLanguage($site, 'en-GB') ? 'fr-FR' : $site;

		$phrase = 'The connection works.';

		try
		{
			$service = $this->typedService($engine, $key);
			$sample  = $service->translate(array($phrase), 'en-GB', $target);
		}
		catch (FlexicontentTranslationException $e)
		{
			$this->respond(array('error' => $this->describeFailure($e), 'reason' => $e->reason));
		}

		$label = FlexicontentTranslator::getLabel($engine) . ($service instanceof FlexicontentTranslationLlm ? ' (' . $service->getModel() . ')' : '');

		$this->respond(array('message' => Text::sprintf('FLEXI_TRANSLATION_TEST_OK', $label, 'en-GB', $target, $phrase, $sample[0])));
	}


	/**
	 * Configuration page: check a key without translating anything, so that a wrong key is seen at once
	 */
	public function check()
	{
		$user = Factory::getApplication()->getIdentity();
		$this->guard($user->authorise('core.admin', 'com_flexicontent') || $user->authorise('core.options', 'com_flexicontent'));

		$engine = $this->input->post->get('engine', '', 'cmd');
		$key    = $this->input->post->get('key', '', 'raw');

		try
		{
			$check = FlexicontentTranslator::checkKey($this->typedService($engine, $key));
		}
		catch (FlexicontentTranslationException $e)
		{
			$this->respond(array('state' => $e->reason, 'error' => $this->describeFailure($e)));
		}

		$this->respond($check + array('label' => Text::_($check['state'] === 'ok' ? 'FLEXI_TRANSLATION_KEY_OK' : 'FLEXI_TRANSLATION_KEY_LIMIT')));
	}


	/**
	 * Configuration page and item translation window: the usage that the engine reports for its API key
	 */
	public function usage()
	{
		$user    = Factory::getApplication()->getIdentity();
		$options = $user->authorise('core.admin', 'com_flexicontent') || $user->authorise('core.options', 'com_flexicontent');
		$this->guard($options || $user->authorise('flexicontent.copyitems', 'com_flexicontent'));

		// Only who can change the options can check a key typed there, others get the usage of the configured key
		$key = $options ? trim($this->input->post->get('key', '', 'raw')) : '';

		try
		{
			$engine = FlexicontentTranslator::getService($this->input->post->get('engine', '', 'cmd') ?: null, $key !== '' ? $key : null);

			$this->respond(array('message' => FlexicontentTranslator::describeUsage($engine)));
		}
		catch (FlexicontentTranslationException $e)
		{
			$this->respond(array('error' => $e->getMessage()));
		}
	}


	/**
	 * Review edit form: translate the title and the text of the form (nothing is saved)
	 */
	public function reviewtext()
	{
		$this->guard(FlexicontentHelperPerm::getPerm()->CanReviews);

		$title  = FlexicontentReviewTranslations::filter($this->input->post->get('title', '', 'raw'), 255);
		$text   = FlexicontentReviewTranslations::filter($this->input->post->get('text', '', 'raw'), 10000);
		$source = $this->input->post->get('source', '', 'cmd');

		$translations = array();
		$error        = '';

		if (trim($title . $text) === '')
		{
			$this->respond(array('error' => Text::_('FLEXI_REVIEW_FORM_EMPTY')));
		}

		try
		{
			$engine = FlexicontentTranslator::getEngine();

			foreach (FlexicontentReviewTranslator::targets((object) array('language' => $source), $this->languages()) as $tag)
			{
				$translations[$tag] = FlexicontentReviewTranslator::translate($engine, $title, $text, $source, $tag);
			}
		}
		catch (FlexicontentTranslationException $e)
		{
			$error = $e->getMessage();
		}

		$this->respond(array('translations' => (object) $translations, 'error' => $error));
	}


	/**
	 * Batch translation, step 1: the reviews that have something to translate
	 */
	public function reviewqueue()
	{
		$this->guard(FlexicontentHelperPerm::getPerm()->CanReviews);

		$ids = null;

		if ($this->input->post->get('mode', '', 'cmd') !== 'all')
		{
			$ids = array_map('intval', (array) $this->input->post->get('cid', array(), 'array'));
		}

		list($queue, $no_source) = FlexicontentReviewTranslator::queue($ids, $this->languages(), (bool) $this->input->post->get('overwrite', 0, 'int'));

		$this->respond(array('ids' => $queue, 'nosource' => $no_source, 'size' => 3));
	}


	/**
	 * Batch translation, step 2 (repeated): translate some of the reviews and save the translations
	 */
	public function reviewbatch()
	{
		$this->guard(FlexicontentHelperPerm::getPerm()->CanReviews);

		@set_time_limit(300);

		$ids       = array_slice(array_map('intval', (array) $this->input->post->get('cid', array(), 'array')), 0, self::BATCH_SIZE);
		$tags      = $this->languages();
		$overwrite = (bool) $this->input->post->get('overwrite', 0, 'int');
		$count     = 0;
		$done      = 0;
		$errors    = array();
		$fatal     = false;

		try
		{
			$engine = FlexicontentTranslator::getEngine();
			$stored = FlexicontentReviewTranslations::load($ids);

			foreach (FlexicontentReviewTranslator::loadReviews($ids) as $review)
			{
				if (trim((string) $review->text) !== '' && (string) $review->language !== '')
				{
					try
					{
						$pending = FlexicontentReviewTranslator::pending($review, $tags, $stored[(int) $review->id] ?? array(), $overwrite);
						FlexicontentReviewTranslator::translateReview($engine, $review, $pending, $count);
					}
					catch (FlexicontentTranslationException $e)
					{
						if ($e->fatal)
						{
							throw $e;
						}

						$errors[] = '#' . (int) $review->id . ': ' . $e->getMessage();
					}
				}

				$done++;
			}
		}
		catch (FlexicontentTranslationException $e)
		{
			// The other reviews would fail too
			$errors[] = $e->getMessage();
			$fatal    = true;
		}

		$this->respond(array('done' => $done, 'translated' => $count, 'errors' => $errors, 'fatal' => $fatal));
	}


	/**
	 * Comment edit form: translate the text of the form (nothing is saved)
	 */
	public function commenttext()
	{
		$this->guard(FlexicontentHelperPerm::getPerm()->CanReviews);
		$this->loadDiscussion();

		$text   = FlexicontentCommentTranslations::filter($this->input->post->get('text', '', 'raw'), FlexicontentCommentTranslations::MAX_TEXT);
		$source = $this->input->post->get('source', '', 'cmd');

		$translations = array();
		$error        = '';

		if (trim($text) === '')
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_FORM_EMPTY')));
		}

		try
		{
			$engine = FlexicontentTranslator::getEngine();

			foreach ($this->languages() as $tag)
			{
				// The language of the original is not translated
				if (FlexicontentCommentTranslations::sameLanguage($source, $tag))
				{
					continue;
				}

				// Plain text with BBCode, also when somebody wrote HTML in it
				$translated = $engine->translate(array('text' => $text), $source, $tag, false);

				$translations[$tag] = array(
					'title'  => '',
					'text'   => FlexicontentCommentTranslations::filter($translated['text'], FlexicontentCommentTranslations::MAX_TEXT),
					// The service that translated, the rotation can change it
					'engine' => $engine->serviceName(),
				);
			}
		}
		catch (FlexicontentTranslationException $e)
		{
			$error = $e->getMessage();
		}

		$this->respond(array('translations' => (object) $translations, 'error' => $error));
	}


	/**
	 * Batch translation of the comments / questions, step 1: the comments that have something to translate
	 */
	public function commentqueue()
	{
		$this->guard(FlexicontentHelperPerm::getPerm()->CanReviews);
		$this->loadDiscussion();

		$ids = null;

		if ($this->input->post->get('mode', '', 'cmd') !== 'all')
		{
			$ids = array_map('intval', (array) $this->input->post->get('cid', array(), 'array'));
		}

		list($queue, $no_source) = FlexicontentDiscussion::translationQueue($ids, $this->languages(), (bool) $this->input->post->get('overwrite', 0, 'int'));

		$this->respond(array('ids' => $queue, 'nosource' => $no_source, 'size' => 5));
	}


	/**
	 * Batch translation of the comments / questions, step 2 (repeated): translate some of the comments
	 */
	public function commentbatch()
	{
		$this->guard(FlexicontentHelperPerm::getPerm()->CanReviews);
		$this->loadDiscussion();

		@set_time_limit(300);

		$ids       = array_slice(array_map('intval', (array) $this->input->post->get('cid', array(), 'array')), 0, self::BATCH_SIZE);
		$tags      = $this->languages();
		$overwrite = (bool) $this->input->post->get('overwrite', 0, 'int');
		$count     = 0;
		$done      = 0;
		$errors    = array();
		$fatal     = false;

		try
		{
			$engine = FlexicontentTranslator::getEngine();
			$stored = FlexicontentCommentTranslations::load($ids);

			foreach ($ids as $id)
			{
				$comment = FlexicontentDiscussion::getComment($id);

				if ($comment && (int) $comment->state === 1 && (int) $comment->approved)
				{
					try
					{
						$pending = FlexicontentDiscussion::pendingLanguages($comment, $tags, $stored[(int) $comment->id] ?? array(), $overwrite);
						FlexicontentDiscussion::translateComment($engine, $comment, $pending, $count);
					}
					catch (FlexicontentTranslationException $e)
					{
						if ($e->fatal)
						{
							throw $e;
						}

						$errors[] = '#' . (int) $comment->id . ': ' . $e->getMessage();
					}
				}

				$done++;
			}
		}
		catch (FlexicontentTranslationException $e)
		{
			// The other comments would fail too
			$errors[] = $e->getMessage();
			$fatal    = true;
		}

		$this->respond(array('done' => $done, 'translated' => $count, 'errors' => $errors, 'fatal' => $fatal));
	}


	private function loadDiscussion()
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';

		// The texts of the comments manager
		Factory::getApplication()->getLanguage()->load('plg_flexicontent_fields_discussion', JPATH_ADMINISTRATOR, 'en-GB', true);
		Factory::getApplication()->getLanguage()->load('plg_flexicontent_fields_discussion', JPATH_ADMINISTRATOR, null, true);
	}


	/**
	 * A service with the key typed in the configuration page, and with the other settings of its models on the page
	 */
	private function typedService($name, $key)
	{
		$service = FlexicontentTranslator::getService($name, $key);

		if ($service instanceof FlexicontentTranslationLlm)
		{
			$service->setModels($service::parseModels($this->input->post->get('models', '', 'raw')));
			$service->setPrompt($this->input->post->get('prompt', '', 'raw'));
			$service->setReasoning($this->input->post->get('reasoning', '', 'cmd'));

			if (method_exists($service, 'setFallback'))
			{
				$service->setFallback($this->input->post->get('fallback', '1', 'cmd'));
			}
		}

		return $service;
	}


	/**
	 * The message of a failure of a key, a refused key is said to be one
	 */
	private function describeFailure(FlexicontentTranslationException $e)
	{
		return $e->reason === 'key' ? Text::sprintf('FLEXI_TRANSLATION_KEY_REFUSED', $e->getMessage()) : $e->getMessage();
	}


	/**
	 * The posted languages, limited to the content languages
	 */
	private function languages()
	{
		$posted = (array) $this->input->post->get('languages', array(), 'array');

		return array_values(array_intersect(array_keys(FlexicontentReviewTranslations::getLanguages()), $posted));
	}


	/**
	 * Stop requests that are forged or not permitted
	 */
	private function guard($allowed)
	{
		$app = Factory::getApplication();
		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, 'en-GB', true);
		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, null, true);

		if (!Session::checkToken('post'))
		{
			$this->respond(array('error' => Text::_('JINVALID_TOKEN'), 'fatal' => true));
		}

		if (!$allowed)
		{
			$this->respond(array('error' => Text::_('JERROR_ALERTNOAUTHOR'), 'fatal' => true));
		}
	}


	private function respond(array $data)
	{
		header('Content-Type: application/json; charset=utf-8');

		jexit(json_encode($data));
	}
}
