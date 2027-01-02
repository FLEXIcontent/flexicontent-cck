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

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

require_once __DIR__ . '/discussion.php';

/**
 * HTML of the 'discussion' field: the counter button, the box with the form and the list, the threads and the comments.
 * The same HTML is rendered in the page (inline placement) and returned to the script (modal window, next pages).
 */
class FlexicontentDiscussionRenderer
{
	/** The rendering context: field, item, user and the values used by every comment */
	protected $ctx;

	/** The page to return to after the login, empty: the current address */
	protected $return_url = '';


	/**
	 * @param   object  $field      The field
	 * @param   object  $item       The displayed item
	 * @param   string  $page_lang  The language of the page, empty: the language of the item or of the visitor
	 */
	public function __construct($field, $item, $page_lang = '')
	{
		$user  = Factory::getApplication()->getIdentity();
		$group = FlexicontentDiscussion::itemGroups(array((int) $item->id), $field)[(int) $item->id];

		// The comments of an archived item are only read (its moderators can still write)
		$closed = (int) ($item->state ?? 1) === 2 && !FlexicontentDiscussion::isModerator((int) $item->id, $user);

		$this->ctx = (object) array(
			'field'        => $field,
			'item'         => $item,
			'user'         => $user,
			'mode'         => FlexicontentDiscussion::mode($field),
			'questions'    => FlexicontentDiscussion::mode($field) === FlexicontentDiscussion::MODE_QUESTIONS,
			'max_depth'    => FlexicontentDiscussion::maxDepth($field),
			'group_ids'    => array_keys($group),
			'page_lang'    => $page_lang !== '' ? $page_lang : FlexicontentDiscussion::pageLanguage($item),
			'closed'       => $closed,
			'can_post'     => !$closed && FlexicontentDiscussion::canPost($field, $user),
			'can_vote'     => !$closed && FlexicontentDiscussion::canVote($field, $user),
			'likes'        => (int) $field->parameters->get('dc_likes', 1),
			'icons'        => $field->parameters->get('dc_likes_style', 'icons') !== 'text',
			'dislikes'     => (bool) (int) $field->parameters->get('dc_dislikes', 1),
			'reactions'    => FlexicontentDiscussion::reactionsOf($field),
			'can_react'    => !$closed && FlexicontentDiscussion::canReact($field, $user),
			'icon_set'     => FlexicontentDiscussion::reactionIconSet($field),
			'shown'        => max(0, min(50, (int) $field->parameters->get('dc_replies_shown', 3))),
			'page_size'    => max(1, min(50, (int) $field->parameters->get('dc_page_size', 10))),
			'page_hidden'  => max(0, min(100, (int) $field->parameters->get('dc_page_hidden', 20))),
			'official'     => FlexicontentDiscussion::officialLabel($field),
			'multilang'    => FlexicontentDiscussion::multilang($field),
			'note'         => (bool) (int) $field->parameters->get('dc_translation_note', 1),
			'my_votes'     => array(),
			'reaction_counts' => array(),
			'my_reactions' => array(),
			'moderators'   => array(),
			'subscribe'    => FlexicontentDiscussionSubscriptions::mode($field),
			'subscribed'   => null,
		);

		$this->ctx->readable = FlexicontentDiscussion::readableLanguage($field, $this->ctx->page_lang);
	}


	public function context()
	{
		return $this->ctx;
	}


	/**
	 * Text of the current mode: the comments mode uses FLEXI_DC_<KEY>, the questions mode FLEXI_DC_Q_<KEY>
	 */
	public function t($key, ...$args)
	{
		$key = ($this->ctx->questions ? 'FLEXI_DC_Q_' : 'FLEXI_DC_') . $key;

		return $args ? Text::sprintf($key, ...$args) : Text::_($key);
	}


	/**
	 * Number of comments / questions: '1 comment', '5 comments'
	 */
	public function countLabel($total)
	{
		return Text::plural(($this->ctx->questions ? 'FLEXI_DC_Q_' : 'FLEXI_DC_') . 'N', (int) $total);
	}


	/**
	 * The button at the top: the icon and the number of comments, or 'Add a comment' / 'Ask a question'.
	 * It opens the modal window, or scrolls to the box in the page
	 *
	 * @param   int     $total   Number of comments
	 * @param   string  $target  The id of the box in the page, empty: the modal window is opened
	 */
	public function trigger($total, $target = '')
	{
		$label = $total ? $this->countLabel($total) : $this->t('ADD');
		$href  = $target !== '' ? '#' . $target : '#';

		return '<a class="fcdc-trigger' . ($total ? '' : ' fcdc-trigger-empty') . '" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"'
			. ' data-fcdc-open="' . ($target !== '' ? 'scroll' : 'modal') . '" data-fcdc-key="' . $this->key() . '">'
			. static::icon($this->ctx->questions ? 'question' : 'bubble')
			. '<span class="fcdc-trigger-label">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>'
			. '</a>';
	}


	/**
	 * Identifies the counters and the boxes of a field and an item in the page
	 */
	public function key()
	{
		return (int) $this->ctx->field->id . '_' . (int) $this->ctx->item->id;
	}


	/**
	 * The counter of the lists (category view, modules)
	 */
	public function counter($total)
	{
		return '<span class="fcdc-counter">' . static::icon($this->ctx->questions ? 'question' : 'bubble')
			. '<span>' . htmlspecialchars($this->countLabel($total), ENT_QUOTES, 'UTF-8') . '</span></span>';
	}


	/**
	 * The box: heading with sorting, form, first page of the threads and the 'more' button.
	 *
	 * The page of the item also has the next threads (page_hidden), hidden: search engines read them, the 'more'
	 * button displays them before loading the next ones. A box loaded by the script (modal window) has only the page
	 *
	 * @param   int     $total   Number of comments
	 * @param   string  $sort    The sorting
	 * @param   bool    $hidden  Add the hidden threads
	 */
	public function box($total, $sort = '', $hidden = true)
	{
		$ctx     = $this->ctx;
		$limit   = $ctx->page_size + ($hidden ? $ctx->page_hidden : 0);
		$threads = FlexicontentDiscussion::getThreads($ctx->field, $ctx->group_ids, 0, $limit, $sort, $ctx->readable);
		$sort    = in_array($sort, array('newest', 'oldest', 'popular'), true) ? $sort : (string) $ctx->field->parameters->get('dc_sort', 'newest');

		$sorts = '';

		foreach (array('newest', 'oldest', 'popular') as $_sort)
		{
			$sorts .= '<option value="' . $_sort . '"' . ($_sort === $sort ? ' selected' : '') . '>'
				. htmlspecialchars(Text::_('FLEXI_DC_SORT_' . strtoupper($_sort)), ENT_QUOTES, 'UTF-8') . '</option>';
		}

		$threads_total = $this->threadsTotal();
		$is_empty      = !$total && !$threads;

		// Only who can write is invited to be the first, a guest who has to log in is invited by the login message
		$empty_html = $ctx->can_post
			? '<p class="fcdc-empty"' . ($threads ? ' hidden' : '') . '>' . htmlspecialchars($this->t('EMPTY'), ENT_QUOTES, 'UTF-8') . '</p>'
			: '';

		// The comments and the names in them are typed by visitors
		return flexicontent_html::escapeShortcodes('
			<div class="fcdc-box">
				<div class="fcdc-head">
					<h3 class="fcdc-title">' . htmlspecialchars($this->t('TITLE'), ENT_QUOTES, 'UTF-8')
						. ' <span class="fcdc-total">' . ((int) $total ?: '') . '</span></h3>
					<label class="fcdc-sort"' . ($threads_total > 1 ? '' : ' hidden') . '>
						<span class="fcdc-visually-hidden">' . htmlspecialchars(Text::_('FLEXI_DC_SORT'), ENT_QUOTES, 'UTF-8') . '</span>
						<select class="fcdc-sort-select">' . $sorts . '</select>
					</label>
				</div>
				' . $this->form(false, $is_empty) . '
				<ol class="fcdc-list">' . $this->threads($threads, $ctx->page_size) . '</ol>
				' . $empty_html . '
				<button type="button" class="fcdc-btn fcdc-more"' . ($threads_total > min(count($threads), $ctx->page_size) ? '' : ' hidden')
					. ' data-offset="' . count($threads) . '" data-more="' . ($threads_total > count($threads) ? 1 : 0) . '">' . htmlspecialchars($this->t('MORE'), ENT_QUOTES, 'UTF-8') . '</button>
				<template class="fcdc-reply-tpl">' . $this->form(true) . '</template>
			</div>');
	}


	/**
	 * Number of visible threads (top level comments)
	 */
	public function threadsTotal()
	{
		$db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select('COUNT(*)')
			->from('#__flexicontent_comments AS c')
			->where(FlexicontentDiscussion::visibleWhere($db, (int) $this->ctx->field->id, $this->ctx->group_ids, $this->ctx->readable))
			->where('c.parent_id = 0');

		return (int) $db->setQuery($query)->loadResult();
	}


	/**
	 * Guests are asked to log in, when logged users may write
	 */
	public function loginNeeded()
	{
		return !$this->ctx->can_post && !$this->ctx->closed && !$this->ctx->user->id
			&& (int) $this->ctx->field->parameters->get('dc_submit_by', 2) === 2;
	}


	/**
	 * Is there something to display: comments, the form, or the invitation to log in
	 */
	public function hasContent($total)
	{
		return $total || $this->ctx->can_post || $this->loginNeeded() || $this->threadsTotal();
	}


	/**
	 * Set the page to return to after the login (an AJAX answer: its own address is not a page).
	 * Only an address of this site is accepted, otherwise the address of the item is used
	 */
	public function setReturnUrl($url)
	{
		$url = (string) $url;

		if ($url === '' || !preg_match('#^https?://#i', $url) || !Uri::isInternal($url))
		{
			require_once __DIR__ . '/notifier.php';
			$url = FlexicontentDiscussionNotifier::itemUrl($this->ctx->item);
		}

		$this->return_url = $url;
	}


	/**
	 * The message for a guest who has to log in, with the links to log in and (when the site allows it) to register
	 *
	 * @param   bool  $is_empty  There are no comments yet
	 */
	protected function loginMessage($is_empty)
	{
		$lang     = Multilanguage::isEnabled() && $this->ctx->page_lang !== '' && $this->ctx->page_lang !== '*' ? '&lang=' . $this->ctx->page_lang : '';
		$register = (int) ComponentHelper::getParams('com_users')->get('allowUserRegistration', 0) === 1;

		$login_url = ComponentHelper::getParams('com_flexicontent')->get('login_page', '') ?: 'index.php?option=com_users&view=login';
		$return    = $this->return_url !== '' ? $this->return_url : Uri::getInstance()->toString();
		$login_url .= (strpos($login_url, '?') === false ? '?' : '&') . 'return=' . rawurlencode(base64_encode($return));

		// The language is only for the addresses that Joomla builds
		$login_url .= strpos($login_url, 'index.php?') === 0 ? $lang : '';

		$link = function ($url) {
			return '<a href="' . htmlspecialchars(Route::_($url, false), ENT_QUOTES, 'UTF-8') . '" rel="nofollow">';
		};

		$text = $this->t('LOGIN' . ($register ? '_REGISTER' : '') . ($is_empty ? '_FIRST' : ''));

		return '<p class="fcdc-login">' . strtr(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), array(
			'%1$s' => $link($login_url),
			'%2$s' => '</a>',
			'%3$s' => $register ? $link('index.php?option=com_users&view=registration' . $lang) : '',
		)) . '</p>';
	}


	/**
	 * The form of a new comment, or (template) of a reply
	 *
	 * @param   bool  $reply     The form of a reply
	 * @param   bool  $is_empty  There are no comments yet (for the message to the guests who have to log in)
	 */
	public function form($reply = false, $is_empty = false)
	{
		$ctx = $this->ctx;

		if (!$ctx->can_post)
		{
			return !$reply && $this->loginNeeded() ? $this->loginMessage($is_empty) : '';
		}

		$max   = FlexicontentDiscussion::maxLength($ctx->field);
		$guest = !$ctx->user->id;

		$placeholder = $reply ? $this->t('REPLY_PLACEHOLDER') : $this->t('PLACEHOLDER');
		$submit      = $reply ? $this->t('REPLY_SUBMIT') : $this->t('SUBMIT');

		$guest_html = $guest ? '
					<div class="fcdc-guest">
						<input type="text" name="name" maxlength="100" required autocomplete="name"
							placeholder="' . htmlspecialchars(Text::_('FLEXI_DC_NAME'), ENT_QUOTES, 'UTF-8') . '"
							aria-label="' . htmlspecialchars(Text::_('FLEXI_DC_NAME'), ENT_QUOTES, 'UTF-8') . '" />
						<input type="email" name="email" maxlength="255" autocomplete="email"' . ((int) $ctx->field->parameters->get('dc_guest_email', 1) ? ' required' : '') . '
							placeholder="' . htmlspecialchars(Text::_('FLEXI_DC_EMAIL'), ENT_QUOTES, 'UTF-8') . '"
							aria-label="' . htmlspecialchars(Text::_('FLEXI_DC_EMAIL'), ENT_QUOTES, 'UTF-8') . '" />
					</div>' : '';

		// Notifications to the commenter: a logged user who is subscribed sees the box ticked (the page of a guest can be cached)
		$subscribe_html = '';

		if ($ctx->subscribe)
		{
			if ($ctx->subscribed === null)
			{
				$ctx->subscribed = FlexicontentDiscussionSubscriptions::isSubscribed((int) $ctx->field->id, $ctx->group_ids, $ctx->user);
			}

			$ticked = $ctx->subscribed || $ctx->subscribe === 2;

			$subscribe_html = '
					<label class="fcdc-subscribe">
						<input type="hidden" name="subscribe" value="0" />
						<input type="checkbox" name="subscribe" value="1"' . ($ticked ? ' checked' : '') . ' />
						<span>' . htmlspecialchars($this->t('SUBSCRIBE'), ENT_QUOTES, 'UTF-8') . '</span>
					</label>';
		}

		return '
				<form class="fcdc-form' . ($reply ? ' fcdc-form-reply' : '') . '" novalidate>
					<input type="hidden" name="parent_id" value="0" />
					' . $this->toolbar() . '
					<textarea name="text" rows="' . ($reply ? 2 : 3) . '" required' . ($max ? ' maxlength="' . $max . '"' : '') . '
						placeholder="' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '"
						aria-label="' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '"></textarea>' . $guest_html . $subscribe_html . '
					<div class="fcdc-form-bar">
						' . ($max ? '<span class="fcdc-chars" aria-live="polite" data-max="' . $max . '">0 / ' . $max . '</span>' : '<span></span>') . '
						<span class="fcdc-form-buttons">
							' . ($reply ? '<button type="button" class="fcdc-btn fcdc-btn-link fcdc-cancel">' . htmlspecialchars(Text::_('FLEXI_DC_CANCEL'), ENT_QUOTES, 'UTF-8') . '</button>' : '') . '
							<button type="submit" class="fcdc-btn fcdc-btn-primary">' . htmlspecialchars($submit, ENT_QUOTES, 'UTF-8') . '</button>
						</span>
					</div>
					<div class="fcdc-form-msg" role="alert" hidden></div>
				</form>';
	}


	/**
	 * Why the user cannot vote or react
	 *
	 * @param   string  $action  VOTE or REACT
	 *
	 * @return  string  A language key
	 */
	protected function refusal($action)
	{
		return $this->ctx->closed ? 'FLEXI_DC_ERR_CLOSED'
			: ($this->ctx->user->id ? 'FLEXI_DC_ERR_NOT_AUTHORIZED' : 'FLEXI_DC_ERR_LOGIN_TO_' . $action);
	}


	/**
	 * HTML of threads (top level comments with their replies)
	 *
	 * @param   array  $threads  The top level comments
	 * @param   int    $visible  Number of visible threads, the next ones are hidden (0: all visible)
	 */
	public function threads(array $threads, $visible = 0)
	{
		if (!$threads)
		{
			return '';
		}

		$ctx       = $this->ctx;
		$ids       = array_map(function ($c) { return (int) $c->id; }, $threads);
		$replies   = FlexicontentDiscussion::getReplies($ctx->field, $ctx->group_ids, $ids, $ctx->readable);
		$all       = $threads;

		foreach ($replies as $list)
		{
			$all = array_merge($all, $list);
		}

		$this->prepare($all);

		$html = '';

		foreach (array_values($threads) as $i => $thread)
		{
			$html .= $this->thread($thread, $replies[(int) $thread->id] ?? array(), $visible > 0 && $i >= $visible);
		}

		return $html;
	}


	/**
	 * Load the data used by the comments: votes of the user, translations, moderation rights
	 */
	public function prepare(array $comments)
	{
		$ctx = $this->ctx;
		$ids = array_map(function ($c) { return (int) $c->id; }, $comments);

		if ($ctx->likes)
		{
			$ctx->my_votes = FlexicontentDiscussion::myVotes($ids) + $ctx->my_votes;
		}

		if ($ctx->reactions)
		{
			$ctx->reaction_counts = FlexicontentDiscussion::reactionCounts($comments) + $ctx->reaction_counts;
			$ctx->my_reactions    = FlexicontentDiscussion::myReactions($ids) + $ctx->my_reactions;
		}

		if ($ctx->multilang)
		{
			FlexicontentCommentTranslations::apply($comments, $ctx->page_lang);
		}

		foreach ($comments as $comment)
		{
			$cid = (int) $comment->content_id;

			if (!isset($ctx->moderators[$cid]))
			{
				$ctx->moderators[$cid] = FlexicontentDiscussion::isModerator($cid, $ctx->user);
			}
		}
	}


	/**
	 * HTML of a thread
	 *
	 * @param   object  $thread   The top level comment
	 * @param   array   $replies  Its replies, in display order of their level
	 * @param   bool    $later    Hidden until the 'more' button is clicked (in the page for search engines)
	 */
	public function thread($thread, array $replies, $later = false)
	{
		$ctx = $this->ctx;

		// The replies of every comment
		$children = array();

		foreach ($replies as $reply)
		{
			$children[(int) $reply->parent_id][] = $reply;
		}

		// Display order: depth first, the replies deeper than the deepest level are displayed at that level
		$flat = array();
		$this->flatten((int) $thread->id, 1, $children, $flat, $thread);

		$has_official = false;

		foreach ($flat as $entry)
		{
			$has_official = $has_official || ((int) $entry['comment']->is_official && (int) $entry['comment']->approved);
		}

		$shown  = $ctx->shown;
		$hidden = max(0, count($flat) - $shown);

		$items = '';

		foreach ($flat as $i => $entry)
		{
			$items .= $this->comment($entry['comment'], $entry['level'], $i >= $shown, $entry['mention']);
		}

		$chip = $ctx->questions && $has_official
			? '<span class="fcdc-chip">' . static::icon('check') . htmlspecialchars(Text::sprintf('FLEXI_DC_Q_ANSWERED_BY', $ctx->official), ENT_QUOTES, 'UTF-8') . '</span>'
			: '';

		$replies_count = $flat
			? '<span class="fcdc-replies-count">' . htmlspecialchars(Text::plural(($ctx->questions ? 'FLEXI_DC_Q_' : 'FLEXI_DC_') . 'REPLIES_N', count($flat)), ENT_QUOTES, 'UTF-8') . '</span>'
			: '';

		return '
			<li class="fcdc-thread" data-id="' . (int) $thread->id . '"' . ($later ? ' hidden data-fcdc-later="1"' : '') . '>'
				. $this->comment($thread, 0, false, '', $chip . $replies_count) . '
				<ol class="fcdc-replies"' . ($flat ? '' : ' hidden') . '>' . $items . '</ol>'
				. ($hidden ? '<button type="button" class="fcdc-btn fcdc-btn-link fcdc-show-replies">'
					. htmlspecialchars(Text::plural(($ctx->questions ? 'FLEXI_DC_Q_' : 'FLEXI_DC_') . 'SHOW_MORE_REPLIES', $hidden), ENT_QUOTES, 'UTF-8') . '</button>' : '') . '
			</li>';
	}


	/**
	 * Replies in display order, with their level, deeper replies stay at the deepest level and mention whom they answer
	 */
	protected function flatten($parent_id, $level, array $children, array &$flat, $parent)
	{
		foreach ($children[$parent_id] ?? array() as $child)
		{
			$display_level = min($level, max(1, $this->ctx->max_depth));
			$mention       = $level > $display_level ? (string) $parent->author_name : '';

			$flat[] = array('comment' => $child, 'level' => $display_level, 'mention' => $mention);

			$this->flatten((int) $child->id, $level + 1, $children, $flat, $child);
		}
	}


	/**
	 * HTML of a comment
	 *
	 * @param   object   $comment  The comment
	 * @param   int      $level    0: top level, the replies 1 ...
	 * @param   bool     $hidden   Hidden until 'show more replies' is clicked
	 * @param   string   $mention  The author it replies to (replies deeper than the deepest level)
	 * @param   string   $extra    HTML added to the footer (thread: chip, number of replies)
	 */
	public function comment($comment, $level = 0, $hidden = false, $mention = '', $extra = '')
	{
		$ctx       = $this->ctx;
		$id        = (int) $comment->id;
		$pending   = !(int) $comment->approved;
		$official  = (int) $comment->is_official === 1;
		$own       = $ctx->user->id && (int) $comment->user_id === (int) $ctx->user->id;
		$moderator = !empty($ctx->moderators[(int) $comment->content_id]);

		$author = trim((string) $comment->author_name) !== '' ? (string) $comment->author_name : Text::_('FLEXI_DC_GUEST');
		$date   = static::validDate($comment->submit_date)
			? HTMLHelper::_('date', $comment->submit_date, Text::_('FLEXI_DC_DATE_FORMAT'))
			: '';

		$classes = array('fcdc-comment');
		$pending  && $classes[] = 'is-pending';
		$official && $classes[] = 'is-official';
		$own      && $classes[] = 'is-own';

		$links = FlexicontentDiscussion::linksAllowed($ctx->field, $comment);
		$text  = '<div class="fcdc-text">' . static::textHtml($comment->text, $links) . '</div>';

		// A translated comment: the original can be displayed
		$translated = '';

		if (!empty($comment->translated))
		{
			// The note tells that the text is a translation (machine or by the site), without it only the toggle is shown
			$note = $ctx->note
				? htmlspecialchars(Text::_((string) ($comment->translation_engine ?? '') !== '' ? 'FLEXI_DC_TRANSLATED' : 'FLEXI_DC_TRANSLATED_MANUAL'), ENT_QUOTES, 'UTF-8') . ' '
				: '';

			$translated = '<div class="fcdc-original" hidden>' . static::textHtml($comment->original_text, $links) . '</div>'
				. '<p class="fcdc-translated">' . $note
				. '<button type="button" class="fcdc-btn-link fcdc-toggle-original" data-alt="'
				. htmlspecialchars(Text::_('FLEXI_DC_SHOW_TRANSLATION'), ENT_QUOTES, 'UTF-8') . '">'
				. htmlspecialchars(Text::_('FLEXI_DC_SHOW_ORIGINAL'), ENT_QUOTES, 'UTF-8') . '</button></p>';
		}
		elseif ($ctx->multilang && $comment->language !== '' && !FlexicontentCommentTranslations::sameLanguage($comment->language, $ctx->page_lang))
		{
			$translated = '<p class="fcdc-translated">' . htmlspecialchars(Text::sprintf('FLEXI_DC_WRITTEN_IN', static::languageName($comment->language)), ENT_QUOTES, 'UTF-8') . '</p>';
		}

		// Likes
		$votes = '';

		if ($ctx->likes && !$pending)
		{
			$my       = $ctx->my_votes[$id] ?? 0;
			// A button that cannot be used says why when clicked (own message, guests, no access)
			$reason = $own ? 'FLEXI_DC_ERR_OWN_VOTE'
				: (!$ctx->can_vote ? $this->refusal('VOTE') : '');
			$reason = $reason !== '' ? Text::_($reason) : '';

			$votes = $this->voteButton($id, 1, (int) $comment->likes, $my === 1, $reason)
				. ($ctx->dislikes ? $this->voteButton($id, -1, (int) $comment->dislikes, $my === -1, $reason) : '');
		}

		// Reactions: the reactions given (pills under the text) and the button that adds one
		$reactions = '';
		$react     = '';

		if ($ctx->reactions && !$pending)
		{
			$reactions = $this->reactions($id, $ctx->reaction_counts[$id] ?? array(), $ctx->my_reactions[$id] ?? array(), $own);

			// No button on the own comments, a guest who cannot react is told why when clicking it
			if (!$own)
			{
				$reason = !$ctx->can_react ? Text::_($this->refusal('REACT')) : '';
				$label  = Text::_('FLEXI_DC_ADD_REACTION');

				$react = '<button type="button" class="fcdc-react-add" aria-haspopup="true" aria-expanded="false"'
					. ' title="' . htmlspecialchars($reason !== '' ? $reason : $label, ENT_QUOTES, 'UTF-8') . '"'
					. ($reason !== '' ? ' aria-disabled="true" data-fcdc-reason="' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '"' : '') . '>'
					. static::icon('mood-plus') . '<span class="fcdc-visually-hidden">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span></button>';
			}
		}

		// Reply / answer: to approved comments, the questions mode answers the question (not an answer)
		$reply = '';

		if ($ctx->can_post && !$pending && $ctx->max_depth > 0)
		{
			$reply = '<button type="button" class="fcdc-btn fcdc-btn-link fcdc-reply">' . static::icon('reply')
				. '<span>' . htmlspecialchars($this->t('REPLY'), ENT_QUOTES, 'UTF-8') . '</span></button>';
		}

		// Moderation
		$moderate = '';

		if ($moderator)
		{
			$moderate = '<span class="fcdc-moderate">'
				. ($pending ? '<button type="button" class="fcdc-btn fcdc-btn-small fcdc-approve" data-action="approve">' . static::icon('check')
					. '<span>' . htmlspecialchars(Text::_('FLEXI_DC_APPROVE'), ENT_QUOTES, 'UTF-8') . '</span></button>' : '')
				. $this->linksButton($comment)
				. '<button type="button" class="fcdc-btn fcdc-btn-small fcdc-trash" data-action="trash" data-confirm="'
				. htmlspecialchars(Text::_('FLEXI_DC_TRASH_CONFIRM'), ENT_QUOTES, 'UTF-8') . '">' . static::icon('trash')
				. '<span>' . htmlspecialchars(Text::_('FLEXI_DC_TRASH'), ENT_QUOTES, 'UTF-8') . '</span></button>'
				. '</span>';
		}

		$badge = $official ? '<span class="fcdc-badge">' . htmlspecialchars($ctx->official, ENT_QUOTES, 'UTF-8') . '</span>' : '';
		$state = $pending ? '<span class="fcdc-pending">' . htmlspecialchars(Text::_('FLEXI_DC_PENDING'), ENT_QUOTES, 'UTF-8') . '</span>' : '';

		$mention_html = $mention !== ''
			? '<span class="fcdc-mention">' . static::icon('reply') . htmlspecialchars($mention, ENT_QUOTES, 'UTF-8') . '</span>'
			: '';

		$article = '
				<article class="' . implode(' ', $classes) . '" id="fcdc-c-' . $id . '" data-id="' . $id . '">
					<header class="fcdc-meta">
						' . static::avatar($author) . '
						<span class="fcdc-author">' . htmlspecialchars($author, ENT_QUOTES, 'UTF-8') . '</span>' . $badge . $mention_html . '
						' . ($date !== '' ? '<time class="fcdc-date" datetime="' . htmlspecialchars((string) $comment->submit_date, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($date, ENT_QUOTES, 'UTF-8') . '</time>' : '') . $state . '
					</header>
					' . $text . $translated . $reactions . '
					<footer class="fcdc-actions">' . $votes . $react . $reply . $extra . $moderate . '</footer>
				</article>';

		if ($level === 0)
		{
			return $article;
		}

		return '
				<li class="fcdc-reply-item fcdc-level-' . (int) $level . '"' . ($hidden ? ' hidden data-fcdc-collapsed="1"' : '') . '>' . $article . '</li>';
	}


	protected function voteButton($id, $vote, $count, $active, $reason = '')
	{
		$ctx   = $this->ctx;
		$like  = $vote > 0;
		$label = Text::_($like ? 'FLEXI_DC_LIKE' : 'FLEXI_DC_DISLIKE');

		$content = $ctx->icons
			? static::icon($like ? 'thumb-up' : 'thumb-down') . '<span class="fcdc-visually-hidden">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>'
			: '<span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';

		return '<button type="button" class="fcdc-vote fcdc-vote-' . ($like ? 'up' : 'down') . ($active ? ' is-active' : '') . '"'
			. ' data-vote="' . ($like ? 1 : -1) . '" aria-pressed="' . ($active ? 'true' : 'false') . '"'
			. ' title="' . htmlspecialchars($reason !== '' ? $reason : $label, ENT_QUOTES, 'UTF-8') . '"'
			. ($reason !== '' ? ' aria-disabled="true" data-fcdc-reason="' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '"' : '') . '>'
			. $content . '<span class="fcdc-vote-count">' . ($count ?: '') . '</span></button>';
	}


	/**
	 * The reactions given to a comment: a pill (icon and number) per reaction, clicking it adds / removes the
	 * reaction of the user. Always output (empty when there is no reaction), the script replaces it
	 *
	 * @param   int    $id      The comment
	 * @param   array  $counts  reaction => count
	 * @param   array  $mine    The reactions of the user
	 * @param   bool   $own     The comment of the user: the pills only show the numbers
	 */
	public function reactions($id, array $counts, array $mine, $own = false)
	{
		$ctx    = $this->ctx;
		$reason = $own ? 'FLEXI_DC_ERR_OWN_REACTION'
			: (!$ctx->can_react ? $this->refusal('REACT') : '');
		$reason = $reason !== '' ? Text::_($reason) : '';
		$pills  = '';

		foreach ($ctx->reactions as $name)
		{
			$count = (int) ($counts[$name] ?? 0);

			if ($count < 1)
			{
				continue;
			}

			$active = in_array($name, $mine, true);
			$label  = Text::_('FLEXI_DC_REACTION_' . strtoupper($name));
			$title  = $reason !== '' ? $label . ' · ' . $reason : $label;

			$pills .= '<button type="button" class="fcdc-reaction' . ($active ? ' is-active' : '') . '" data-reaction="' . $name . '"'
				. ' aria-pressed="' . ($active ? 'true' : 'false') . '" title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"'
				. ($reason !== '' ? ' aria-disabled="true" data-fcdc-reason="' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '"' : '') . '>'
				. FlexicontentDiscussion::reactionIcon($ctx->icon_set, $name, 16) . '<span class="fcdc-visually-hidden">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>'
				. '<span class="fcdc-reaction-count">' . $count . '</span></button>';
		}

		return '<div class="fcdc-reactions" data-comment="' . (int) $id . '">' . $pills . '</div>';
	}


	/**
	 * The text of a comment: escaped, line breaks kept, BBCode and quoted lines ('> ') formatted
	 *
	 * @param   string  $text   The text
	 * @param   bool    $links  The links to other sites are clickable (the links of this site always are)
	 */
	public static function textHtml($text, $links = true)
	{
		return FlexicontentDiscussionBBCode::toHtml($text, $links, static::siteHost());
	}


	protected static function siteHost()
	{
		return (string) parse_url((string) Uri::root(), PHP_URL_HOST);
	}


	/**
	 * The button of a moderator that allows or disables the links of a comment, empty if it has no link to another site
	 */
	public function linksButton($comment)
	{
		$host = static::siteHost();

		if (!FlexicontentDiscussionBBCode::hasLinks($comment->text, $host)
			&& !FlexicontentDiscussionBBCode::hasLinks($comment->original_text ?? '', $host))
		{
			return '';
		}

		$active = FlexicontentDiscussion::linksAllowed($this->ctx->field, $comment);

		return '<button type="button" class="fcdc-btn fcdc-btn-small fcdc-links" data-action="' . ($active ? 'links_off' : 'links_on') . '">'
			. static::icon('link') . '<span>' . htmlspecialchars(Text::_($active ? 'FLEXI_DC_LINKS_DISABLE' : 'FLEXI_DC_LINKS_ALLOW'), ENT_QUOTES, 'UTF-8') . '</span></button>';
	}


	/**
	 * The buttons above the text of the form, they put the BBCode around the selected text
	 */
	protected function toolbar()
	{
		$buttons = '';

		foreach (array('b' => 'BOLD', 'i' => 'ITALIC', 'u' => 'UNDERLINE', 's' => 'STRIKE', 'url' => 'LINK', 'quote' => 'QUOTE', 'code' => 'CODE') as $tag => $key)
		{
			$label = htmlspecialchars(Text::_('FLEXI_DC_BB_' . $key), ENT_QUOTES, 'UTF-8');
			$face  = strlen($tag) === 1 ? '<span class="fcdc-bb-' . $tag . '" aria-hidden="true">' . strtoupper($tag) . '</span>'
				: static::icon($tag === 'url' ? 'link' : $tag);

			$buttons .= '<button type="button" class="fcdc-bb" data-bb="' . $tag . '" title="' . $label . '" aria-label="' . $label . '">' . $face . '</button>';
		}

		return '<div class="fcdc-toolbar" role="toolbar" aria-label="' . htmlspecialchars(Text::_('FLEXI_DC_BB_TOOLBAR'), ENT_QUOTES, 'UTF-8') . '">' . $buttons . '</div>';
	}


	/**
	 * A round avatar with the initial of the name
	 */
	public static function avatar($name)
	{
		$name    = trim((string) $name);
		$initial = function_exists('mb_substr') ? mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr($name, 0, 1));
		$hue     = hexdec(substr(md5($name), 0, 4)) % 360;

		return '<span class="fcdc-avatar" aria-hidden="true" style="--fcdc-hue:' . $hue . '">' . htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') . '</span>';
	}


	public static function languageName($tag)
	{
		$languages = FlexicontentCommentTranslations::getLanguages();

		return isset($languages[$tag]) ? (string) $languages[$tag]->title : (string) $tag;
	}


	public static function validDate($date)
	{
		$date = (string) $date;

		return $date !== '' && strpos($date, '0000') !== 0 && strpos($date, '1000') !== 0;
	}


	/**
	 * Inline SVG icons (they take the color of the text)
	 */
	public static function icon($name)
	{
		static $paths = array(
			'bubble'     => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
			'question'   => '<circle cx="12" cy="12" r="9.5"/><path d="M9.2 9.2a2.9 2.9 0 0 1 5.6 1c0 1.9-2.8 2.6-2.8 4.2"/><path d="M12 17.6h.01"/>',
			'thumb-up'   => '<path d="M7 10v11H4a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1h3zm0 0 4-7a2.5 2.5 0 0 1 2.5 2.9L13 9h5.6a2 2 0 0 1 2 2.3l-1.3 8A2 2 0 0 1 17.3 21H7"/>',
			'thumb-down' => '<path d="M17 14V3h3a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-3zm0 0-4 7a2.5 2.5 0 0 1-2.5-2.9L11 15H5.4a2 2 0 0 1-2-2.3l1.3-8A2 2 0 0 1 6.7 3H17"/>',
			'reply'      => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
			'check'      => '<path d="M4 12.5l5 5L20 6.5"/>',
			'trash'      => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/>',
			'close'      => '<path d="M6 6l12 12M18 6 6 18"/>',
			'link'       => '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
			'quote'      => '<path d="M10 7H6a1 1 0 0 0-1 1v4a1 1 0 0 0 1 1h4zm0 6c0 2-1 3.5-3 4"/><path d="M19 7h-4a1 1 0 0 0-1 1v4a1 1 0 0 0 1 1h4zm0 6c0 2-1 3.5-3 4"/>',
			'code'       => '<path d="m8 7-5 5 5 5M16 7l5 5-5 5"/>',
			'mood-plus'  => '<path d="M20.985 12.528a9 9 0 1 0-8.45 8.456"/><path d="M16 19h6M19 16v6"/><path d="M9 10h.01M15 10h.01"/><path d="M9.5 15a3.5 3.5 0 0 0 5 0"/>',
		);

		return '<svg class="fcdc-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false" fill="none" stroke="currentColor"'
			. ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . ($paths[$name] ?? '') . '</svg>';
	}


	/**
	 * The options of the script of a box
	 */
	public function scriptData()
	{
		$ctx = $this->ctx;

		return array(
			'key'    => $this->key(),
			'field'  => (int) $ctx->field->id,
			'item'   => (int) $ctx->item->id,
			'lang'   => $ctx->page_lang,
			'token'  => Session::getFormToken(),
			'title'  => $this->t('TITLE'),
			'page'   => $ctx->page_size,
			// The reactions offered by the window of the add reaction button, with their icons
			'reactions' => array_map(function ($name) use ($ctx) {
				return array(
					'name'  => $name,
					'label' => Text::_('FLEXI_DC_REACTION_' . strtoupper($name)),
					'icon'  => FlexicontentDiscussion::reactionIcon($ctx->icon_set, $name, 24),
				);
			}, $ctx->can_react ? $ctx->reactions : array()),
		);
	}
}
