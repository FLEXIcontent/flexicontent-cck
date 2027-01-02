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
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FCField'                        => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/fcfield/parentfield.php',
		'FlexicontentDiscussion'         => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php',
		'FlexicontentDiscussionRenderer' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/renderer.php',
		'FlexicontentDiscussionSubscriptions' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/subscriptions.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

/**
 * Comments / Questions field: comments of the visitors with replies, likes, multilingual display and automatic
 * translation. In the questions mode the visitors ask about the item, and the answers of the item owner are
 * displayed first with a badge (e.g. 'Seller'). An item can have a comments field and a questions field.
 */
class plgFlexicontent_fieldsDiscussion extends FCField
{
	static $field_types = null; // Automatic, do not remove since needed for proper late static binding

	// Field's methods allowed to be called via AJAX (task=call_extfunc), every one checks its own access
	var $task_callable = array('dcList', 'dcPost', 'dcVote', 'dcReact', 'dcModerate', 'dcUnsubscribe', 'dcConfirm');

	protected static $assets_added = false;


	public function __construct(&$subject, $params)
	{
		parent::__construct($subject, $params);
	}


	/**
	 * The field has no value to edit in the item form
	 */
	public function onDisplayField(&$field, &$item)
	{
		if (!in_array($field->field_type, static::$field_types)) return;

		$field->html = '';
	}


	public function onPrepareItemsDisplay($field, $items, $view)
	{
		if (!$this->rendersInCurrentView($field)) return;

		if ($view === 'item' || !(int) $field->parameters->get('dc_counter_in_lists', 1)
			|| Factory::getApplication()->input->get('print', '', 'cmd')) return;
		$groups = [];
		foreach ($items as $item) $groups[FlexicontentDiscussion::pageLanguage($item)][] = (int) $item->id;
		foreach ($groups as $language => $ids)
		{
			foreach (array_chunk($ids, 500) as $batch) FlexicontentDiscussion::counts($field, $batch, $language);
		}
	}

	/**
	 * The counter button, and the comments box (inline placement) or the modal window (modal placement)
	 */
	public function onDisplayFieldValue(&$field, $item, $values = null, $prop = 'display')
	{
		if (!in_array($field->field_type, static::$field_types)) return;

		$field->label = Text::_($field->label);

		$this->setField($field);
		$this->setItem($item);

		$app  = Factory::getApplication();
		$view = $app->input->getCmd('flexi_callview', ($app->input->getCmd('view', '') ?: 'item'));

		$field->{$prop}       = '';
		$field->display_list  = '';

		if (!$this->checkRenderConds($prop, $view) || $app->input->get('print', '', 'cmd') || empty($item->id))
		{
			return;
		}

		if ($view !== 'item' && !(int) $field->parameters->get('dc_counter_in_lists', 1)) return;

		$renderer = new FlexicontentDiscussionRenderer($field, $item);
		$ctx      = $renderer->context();
		$total    = (int) (FlexicontentDiscussion::counts($field, array((int) $item->id), $ctx->page_lang)[(int) $item->id] ?? 0);

		// Lists (category view, modules): the number of comments only
		if ($view !== 'item')
		{
			if ($total && (int) $field->parameters->get('dc_counter_in_lists', 1))
			{
				static::addAssets();
				$field->{$prop} = $renderer->counter($total);
			}

			return;
		}

		// No comments, and the visitor cannot write one: nothing to display
		if (!$renderer->hasContent($total))
		{
			$field->{$prop} = '';
			$field->display_list = '';

			return;
		}

		static::addAssets();

		$placement = (int) $field->parameters->get('dc_placement', 0);
		$box_id    = 'fcdc_' . (int) $field->id . '_' . (int) $item->id;
		$data      = htmlspecialchars(json_encode($renderer->scriptData()), ENT_QUOTES, 'UTF-8');
		$classes   = 'fcdc fcdc-mode-' . $ctx->mode;

		switch ($placement)
		{
			// Modal window: the counter, the box is in the page (hidden, read by search engines) or loaded when the window is opened
			case 1:
				$preload = (int) $field->parameters->get('dc_modal_preload', 1)
					? '<div class="fcdc-preload" hidden data-total="' . (int) $total . '">' . $renderer->box($total) . '</div>'
					: '';

				$field->{$prop} = '<div class="' . $classes . '" data-fcdc="' . $data . '" data-placement="modal">'
					. $renderer->trigger($total) . $preload . '</div>';
				break;

			// The counter here, the box is displayed by the item template ($item->fields['name']->display_list)
			case 2:
				$field->{$prop} = '<div class="' . $classes . ' fcdc-counter-only">' . $renderer->trigger($total, $box_id) . '</div>';
				$field->display_list = '<div class="' . $classes . '" id="' . $box_id . '" data-fcdc="' . $data . '" data-placement="inline">'
					. $renderer->box($total) . '</div>';
				break;

			// Inline: the counter (optional) and the box
			default:
				$field->{$prop} = '<div class="' . $classes . '" id="' . $box_id . '" data-fcdc="' . $data . '" data-placement="inline">'
					. ((int) $field->parameters->get('dc_counter_top', 1) ? $renderer->trigger($total, $box_id . '_box') : '')
					. '<div id="' . $box_id . '_box">' . $renderer->box($total) . '</div></div>';
				break;
		}
	}


	/**
	 * Add the script, the style and the texts of the script, once per page
	 */
	protected static function addAssets()
	{
		if (defined('FLEXI_NO_SITE_ASSETS') || static::$assets_added)
		{
			return;
		}

		static::$assets_added = true;

		$document = Factory::getApplication()->getDocument();
		$wam      = $document->getWebAssetManager();

		\flexicontent_html::addDeferrableStyle('plugins/flexicontent_fields/discussion/css/discussion.css', array('version' => FLEXI_VHASH), 'plg_flexicontent_fields_discussion');
		$wam->registerAndUseScript('plg_flexicontent_fields_discussion', 'plugins/flexicontent_fields/discussion/js/discussion.js', array('version' => FLEXI_VHASH), array('defer' => true));

		$text = array();

		foreach (array('CLOSE', 'ERR_REQUEST', 'ERR_TEXT', 'ERR_NAME', 'ERR_EMAIL', 'SENDING', 'LOADING', 'SHOW_ORIGINAL', 'SHOW_TRANSLATION', 'QUOTE', 'ERR_SUBSCRIBE_EMAIL', 'BB_LINK_TEXT') as $key)
		{
			$text[$key] = Text::_('FLEXI_DC_' . $key);
		}

		$document->addScriptOptions('flexicontent.discussion', array(
			// Without 'index.php': some sites redirect it to '/', a redirect turns a POST request into GET and drops
			// its data (the likes, the reactions and the comments would fail)
			'url'  => Uri::root(true) . '/?option=com_flexicontent&task=call_extfunc&exttype=plugins&extfolder=flexicontent_fields&extname=discussion&format=raw',
			'text' => $text,
		));
	}


	/* ***
	 * AJAX methods (task=call_extfunc), they answer with JSON
	 * ***/


	/**
	 * A page of threads, or the whole box (modal window): field_id, item_id, lang, offset, sort, box
	 */
	public function dcList()
	{
		$input  = Factory::getApplication()->input;
		$errors = array();
		$state  = $this->ajaxPrepare($errors, false);

		if (!$state)
		{
			$this->respond(array('error' => implode(' ', $errors)));
		}

		list($field, $item, $renderer) = $state;

		$ctx    = $renderer->context();
		$sort   = $input->getCmd('sort', '');
		$offset = max(0, $input->getInt('offset', 0));

		if ($input->getInt('box', 0))
		{
			$total = (int) (FlexicontentDiscussion::counts($field, array((int) $item->id), $ctx->page_lang)[(int) $item->id] ?? 0);

			// The login link of the guests returns to the page, not to the address of this request
			$renderer->setReturnUrl($input->getString('page_url', ''));

			// Loaded when the window is opened: only the page, search engines do not read it
			$this->respond(array('html' => $renderer->box($total, $sort, false), 'total' => $total));
		}

		// The next ones for a page that names its threads
		if ($known = array_filter(array_map('intval', explode(',', $input->getString('known', '')))))
		{
			$threads = FlexicontentDiscussion::getNextThreads($field, $ctx->group_ids, $known, $ctx->page_size, $sort, $ctx->readable, $more);

			$this->respond(array(
				'html'   => $renderer->threads($threads),
				'offset' => count($known) + count($threads),
				'more'   => $more,
			));
		}

		$threads = FlexicontentDiscussion::getThreads($field, $ctx->group_ids, $offset, $ctx->page_size, $sort, $ctx->readable);
		$next    = $offset + count($threads);

		$this->respond(array(
			'html'   => $renderer->threads($threads),
			'offset' => $next,
			'more'   => $renderer->threadsTotal() > $next,
		));
	}


	/**
	 * Store a comment / question / reply / answer: field_id, item_id, lang, parent_id, text, name, email
	 */
	public function dcPost()
	{
		$input  = Factory::getApplication()->input;
		$errors = array();
		$state  = $this->ajaxPrepare($errors, true);

		if (!$state)
		{
			$this->respond(array('error' => implode(' ', $errors)));
		}

		list($field, $item, $renderer) = $state;

		$ctx     = $renderer->context();
		$comment = FlexicontentDiscussion::post($field, $item, $ctx->user, array(
			'text'      => $input->post->get('text', '', 'raw'),
			'parent_id' => $input->post->getInt('parent_id', 0),
			'name'      => $input->post->get('name', '', 'string'),
			'email'     => $input->post->get('email', '', 'string'),
		) + ($input->post->exists('subscribe') ? array('subscribe' => $input->post->getInt('subscribe', 0)) : array()), $errors);

		if (!$comment)
		{
			$this->respond(array('error' => implode(' ', $errors)));
		}

		$renderer->prepare(array($comment));

		if ((int) $comment->parent_id)
		{
			$parent = FlexicontentDiscussion::getComment((int) $comment->parent_id);
			$level  = max(1, min((int) $comment->depth, $ctx->max_depth));

			// Deeper than the deepest level: displayed at that level, it mentions whom it answers
			$mention = $parent && (int) $parent->depth >= $ctx->max_depth ? (string) $parent->author_name : '';
			$html    = $renderer->comment($comment, $level, false, $mention);
		}
		else
		{
			$html = $renderer->thread($comment, array());
		}

		$pending = !(int) $comment->approved;
		$total   = (int) (FlexicontentDiscussion::counts($field, array((int) $item->id), $ctx->page_lang)[(int) $item->id] ?? 0);

		$this->respond(array(
			'html'    => $html,
			'id'      => (int) $comment->id,
			'parent'  => (int) $comment->parent_id,
			'pending' => $pending,
			'total'   => $total,
			'label'   => $total ? $renderer->countLabel($total) : $renderer->t('ADD'),
			'message' => $renderer->t($pending ? 'MSG_PENDING' : 'MSG_SAVED')
				. (!empty($comment->confirm_email) ? ' ' . Text::_('FLEXI_DC_MSG_CONFIRM_EMAIL') : ''),
		));
	}


	/**
	 * Like / dislike: field_id, item_id, comment_id, vote (1 or -1)
	 */
	public function dcVote()
	{
		$input  = Factory::getApplication()->input;
		$errors = array();
		$state  = $this->ajaxPrepare($errors, true);

		if (!$state)
		{
			$this->respond(array('error' => implode(' ', $errors)));
		}

		list($field, $item, $renderer) = $state;

		$ctx     = $renderer->context();
		$comment = $this->visibleComment($field, $ctx, $input->post->getInt('comment_id', 0));

		if (!$comment || !(int) $comment->approved)
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_ERR_NOT_FOUND')));
		}

		if (!$ctx->can_vote)
		{
			$this->respond(array('error' => Text::_($ctx->user->id ? 'FLEXI_DC_ERR_NOT_AUTHORIZED' : 'FLEXI_DC_ERR_LOGIN_TO_VOTE')));
		}

		if ($ctx->user->id && (int) $comment->user_id === (int) $ctx->user->id)
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_ERR_OWN_VOTE')));
		}

		$this->respond(FlexicontentDiscussion::vote((int) $comment->id, $input->post->getInt('vote', 1)));
	}


	/**
	 * Add or remove a reaction: field_id, item_id, comment_id, reaction (one of the reactions of the field)
	 */
	public function dcReact()
	{
		$input  = Factory::getApplication()->input;
		$errors = array();
		$state  = $this->ajaxPrepare($errors, true);

		if (!$state)
		{
			$this->respond(array('error' => implode(' ', $errors)));
		}

		list($field, $item, $renderer) = $state;

		$ctx      = $renderer->context();
		$comment  = $this->visibleComment($field, $ctx, $input->post->getInt('comment_id', 0));
		$reaction = $input->post->getCmd('reaction', '');

		if (!$comment || !(int) $comment->approved || !in_array($reaction, $ctx->reactions, true))
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_ERR_NOT_FOUND')));
		}

		if (!$ctx->can_react)
		{
			$this->respond(array('error' => Text::_($ctx->user->id ? 'FLEXI_DC_ERR_NOT_AUTHORIZED' : 'FLEXI_DC_ERR_LOGIN_TO_REACT')));
		}

		if ($ctx->user->id && (int) $comment->user_id === (int) $ctx->user->id)
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_ERR_OWN_REACTION')));
		}

		$result = FlexicontentDiscussion::react($comment, $reaction);

		$this->respond(array('html' => $renderer->reactions((int) $comment->id, $result['counts'], $result['my'])));
	}


	/**
	 * Approve or trash a comment, allow or disable its links (moderators of the item): field_id, item_id, comment_id, action
	 */
	public function dcModerate()
	{
		$input  = Factory::getApplication()->input;
		$errors = array();
		$state  = $this->ajaxPrepare($errors, true);

		if (!$state)
		{
			$this->respond(array('error' => implode(' ', $errors)));
		}

		list($field, $item, $renderer) = $state;

		$ctx     = $renderer->context();
		$action  = $input->post->getCmd('action', '');
		$comment = $this->visibleComment($field, $ctx, $input->post->getInt('comment_id', 0));

		if (!$comment || !FlexicontentDiscussion::isModerator((int) $comment->content_id, $ctx->user))
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_ERR_NOT_AUTHORIZED')));
		}

		// The replies are trashed with the comment
		$ids = $action === 'trash' ? FlexicontentDiscussion::subtreeIds((int) $comment->id) : array((int) $comment->id);

		if (!FlexicontentDiscussion::moderate($field, $comment, $action))
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_ERR_REQUEST')));
		}

		// The links of a comment: the answer has its new text and button
		if ($action === 'links_on' || $action === 'links_off')
		{
			$comment = FlexicontentDiscussion::getComment((int) $comment->id);
			$renderer->prepare(array($comment));
			$links = FlexicontentDiscussion::linksAllowed($field, $comment);

			$this->respond(array(
				'action'   => $action,
				'id'       => (int) $comment->id,
				'text'     => $renderer::textHtml($comment->text, $links),
				'original' => !empty($comment->translated) ? $renderer::textHtml($comment->original_text, $links) : '',
				'button'   => $renderer->linksButton($comment),
			));
		}

		$total = (int) (FlexicontentDiscussion::counts($field, array((int) $item->id), $ctx->page_lang)[(int) $item->id] ?? 0);

		$this->respond(array(
			'action' => $action,
			'id'     => (int) $comment->id,
			'ids'    => $ids,
			'total'  => $total,
			'label'  => $total ? $renderer->countLabel($total) : $renderer->t('ADD'),
		));
	}


	/**
	 * Check a request and load the field, the item and the renderer
	 *
	 * @param   array  $errors  The error messages
	 * @param   bool   $write   The request changes data: it needs the form token
	 *
	 * @return  array|null  array(field, item, renderer)
	 */
	protected function ajaxPrepare(array &$errors, $write)
	{
		$app   = Factory::getApplication();
		$input = $app->input;
		$user  = $app->getIdentity();

		// The answer is in the language of the page, also its error messages
		static::useLanguage($input->getString('lang', ''));

		// A page served from a cache (page cache of guests) has the form token of another session: the answer gives
		// the token of this session, the script sends the request again with it (once)
		if ($write && !flexicontent_security::hasFormToken($input))
		{
			$this->respond(array('error' => Text::_('FLEXI_DC_ERR_TOKEN'), 'token' => Session::getFormToken()));
		}

		$item = FlexicontentDiscussion::loadItem($input->getInt('item_id', 0));

		if (!$item || !flexicontent_security::canViewReviewedItem((int) $item->id, $user, !$write))
		{
			$errors[] = Text::_('FLEXI_DC_ERR_NOT_FOUND');

			return null;
		}

		$field = FlexicontentDiscussion::loadField($input->getInt('field_id', 0), $item);

		// The field must be one of the fields of the type of the item, and viewable by the user
		if (!$field || !in_array((int) $field->access, array_map('intval', $user->getAuthorisedViewLevels()))
			|| !static::fieldOfType((int) $field->id, (int) $item->type_id))
		{
			$errors[] = Text::_('FLEXI_DC_ERR_NOT_FOUND');

			return null;
		}

		// The language of the page (an item for all languages is displayed in the language of the visitor)
		$lang      = $input->getString('lang', '');
		$languages = FlexicontentCommentTranslations::getLanguages();
		$lang      = isset($languages[$lang]) ? $lang : '';

		return array($field, $item, new FlexicontentDiscussionRenderer($field, $item, $lang));
	}


	/**
	 * Use the language of the page for the texts of an AJAX answer.
	 *
	 * The AJAX address has no language (no prefix of the language filter), so Joomla answers in the default
	 * language of the site: the texts, the messages and the dates would be in another language than the page.
	 *
	 * @param   string  $tag  The language of the page, e.g. 'uk-UA' (a published content language)
	 *
	 * @return  bool  True if the language was changed
	 */
	public static function useLanguage($tag)
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';

		$app       = Factory::getApplication();
		$current   = $app->getLanguage();
		$languages = FlexicontentCommentTranslations::getLanguages();

		if ($tag === '' || !isset($languages[$tag]) || $current->getTag() === $tag
			|| !\Joomla\CMS\Language\LanguageHelper::exists($tag, JPATH_SITE))
		{
			return false;
		}

		$language = Factory::getContainer()->get(\Joomla\CMS\Language\LanguageFactoryInterface::class)
			->createLanguage($tag, (bool) $app->get('debug_lang'));

		// Joomla (dates), the component, and the field (English first: a translation may miss texts)
		$language->load('joomla', JPATH_SITE);
		$language->load('com_flexicontent', JPATH_SITE);
		$language->load('plg_flexicontent_fields_discussion', JPATH_ADMINISTRATOR, 'en-GB', true);
		$language->load('plg_flexicontent_fields_discussion', JPATH_ADMINISTRATOR, $tag, true);

		$app->loadLanguage($language);
		Factory::$language = $language;

		return true;
	}


	/**
	 * Is the field assigned to the type
	 */
	protected static function fieldOfType($field_id, $type_id)
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		return (bool) $db->setQuery(
			'SELECT COUNT(*) FROM #__flexicontent_fields_type_relations WHERE field_id = ' . (int) $field_id . ' AND type_id = ' . (int) $type_id
		)->loadResult();
	}


	/**
	 * A comment of the field that the user can see, among the comments of the item and of its language versions
	 */
	protected function visibleComment($field, $ctx, $comment_id)
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$id = (int) $db->setQuery(
			$db->getQuery(true)
				->select('c.id')
				->from('#__flexicontent_comments AS c')
				->where(FlexicontentDiscussion::visibleWhere($db, (int) $field->id, $ctx->group_ids))
				->where('c.id = ' . (int) $comment_id)
		)->loadResult();

		return $id ? FlexicontentDiscussion::getComment($id) : null;
	}


	/**
	 * The link of the emails to the commenters: stops the notifications of a subscription (token s). The link opens a
	 * page that asks to confirm, the button of the page (a POST request) stops them: a mail program that opens the
	 * links of an email to check them does not stop the notifications.
	 */
	public function dcUnsubscribe()
	{
		$this->subscriptionPage('unsubscribe', 'UNSUB');
	}


	/**
	 * The link of the confirmation email to a guest: starts the notifications of a subscription (token s), with a button
	 * for the same reason
	 */
	public function dcConfirm()
	{
		$this->subscriptionPage('confirm', 'CONFIRM');
	}


	/**
	 * A page about a subscription that asks, and does it when its button is clicked
	 *
	 * @param   string  $action  The method of FlexicontentDiscussionSubscriptions that the button calls with the token
	 * @param   string  $texts   The language strings of the page: FLEXI_DC_(UNSUB|CONFIRM)_...
	 */
	protected function subscriptionPage($action, $texts)
	{
		$app   = Factory::getApplication();
		$input = $app->input;

		static::useLanguage($input->getString('lang', ''));

		$token        = $input->getAlnum('s', '');
		$subscription = FlexicontentDiscussionSubscriptions::getByToken($token);
		$subscription = $subscription && $action === 'confirm' && FlexicontentDiscussionSubscriptions::isExpired($subscription) ? null : $subscription;
		$item         = $subscription ? FlexicontentDiscussion::loadItem((int) $subscription->content_id) : null;
		$title        = $item ? htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8') : '';
		$home         = htmlspecialchars(Uri::root(), ENT_QUOTES, 'UTF-8');
		$back         = $home;

		if ($item)
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/notifier.php';
			$back = htmlspecialchars(FlexicontentDiscussionNotifier::itemUrl($item), ENT_QUOTES, 'UTF-8');
		}

		if (!$subscription)
		{
			$message = Text::_('FLEXI_DC_' . $texts . '_NOT_FOUND');
			$form    = '';
		}
		elseif ($input->getMethod() === 'POST')
		{
			FlexicontentDiscussionSubscriptions::$action($token);
			$message = Text::sprintf('FLEXI_DC_' . $texts . '_DONE', $title);
			$form    = '';
		}
		else
		{
			$message = Text::sprintf('FLEXI_DC_' . $texts . '_ASK', $title);
			$form    = '<form method="post" action=""><button type="submit">' . htmlspecialchars(Text::_('FLEXI_DC_' . $texts . '_BUTTON'), ENT_QUOTES, 'UTF-8') . '</button></form>';
		}

		$app->setHeader('Content-Type', 'text/html; charset=utf-8', true);
		$app->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
		$app->sendHeaders();

		echo '<!DOCTYPE html><html lang="' . htmlspecialchars((string) $app->getLanguage()->getTag(), ENT_QUOTES, 'UTF-8') . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
			. '<title>' . htmlspecialchars(Text::_('FLEXI_DC_UNSUB_TITLE'), ENT_QUOTES, 'UTF-8') . '</title>'
			. '<style>body{font:16px/1.5 system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1rem;color:#1f2937}'
			. 'button{padding:.5rem 1.1rem;border:0;border-radius:8px;background:#2563eb;color:#fff;font:inherit;cursor:pointer}a{color:#2563eb}</style>'
			. '</head><body><h1 style="font-size:1.3rem">' . htmlspecialchars(Text::_('FLEXI_DC_UNSUB_TITLE'), ENT_QUOTES, 'UTF-8') . '</h1>'
			. '<p>' . $message . '</p>' . $form
			. '<p><a href="' . $back . '">' . htmlspecialchars(Text::_('FLEXI_DC_UNSUB_BACK'), ENT_QUOTES, 'UTF-8') . '</a></p></body></html>';

		jexit();
	}


	/**
	 * Send a JSON answer and stop
	 */
	protected function respond(array $data)
	{
		$app = Factory::getApplication();
		$app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
		$app->setHeader('X-Robots-Tag', 'noindex', true);
		$app->sendHeaders();

		echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

		jexit();
	}
}
