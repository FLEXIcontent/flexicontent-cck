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
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;

require_once dirname(__DIR__) . '/reviewnotifier.php';
require_once __DIR__ . '/subscriptions.php';
require_once __DIR__ . '/bbcode.php';

/**
 * Email notifications about the comments and questions that visitors write in the 'discussion' fields.
 *
 * As the review notifications: the recipients and the events are set in the component options
 * (Workflow > Notifications > Comment and question notifications), the emails are Joomla mail templates.
 */
class FlexicontentDiscussionNotifier extends FlexicontentReviewNotifier
{
	/** Template type of a new comment or question. */
	const TYPE_NEW = 'discussion_new';

	/** Template type of a reply or an answer. */
	const TYPE_REPLY = 'discussion_reply';

	/** Template type of the email to a commenter that somebody replied to. */
	const TYPE_SUBSCRIBER_REPLY = 'discussion_subscriber_reply';

	/** Template type of the email to a commenter about a new comment of the content. */
	const TYPE_SUBSCRIBER_NEW = 'discussion_subscriber_new';

	/** Template type of the email that asks a guest to confirm the notifications. */
	const TYPE_SUBSCRIBER_CONFIRM = 'discussion_subscriber_confirm';


	/**
	 * Get the tags that the comment notification templates supply.
	 *
	 * @return array
	 */
	public static function getTags()
	{
		return array(
			'sitename', 'siteurl',
			'comment_id', 'comment_kind', 'comment_text', 'comment_status', 'comment_language', 'comment_date',
			'author_name', 'author_username', 'author_email',
			'parent_author', 'parent_text',
			'item_title', 'item_id', 'item_url', 'comment_url', 'field_label',
			'comment_url_be', 'comments_url_be', 'notify_text',
		);
	}


	/**
	 * The address of an item (the link of the emails and of the page that stops the notifications)
	 */
	public static function itemUrl($item)
	{
		return static::getItemUrl($item);
	}


	/**
	 * Get the tags that the templates of the emails to the commenters supply.
	 *
	 * @return array
	 */
	public static function getSubscriberTags()
	{
		return array(
			'sitename', 'siteurl',
			'comment_id', 'comment_kind', 'comment_text', 'comment_date', 'comment_language',
			'author_name', 'parent_author', 'parent_text',
			'item_title', 'item_id', 'item_url', 'comment_url', 'field_label', 'unsubscribe_url',
		);
	}


	/**
	 * Get the notification type of a comment.
	 *
	 * @param   bool  $isReply  True for a reply (an answer in the questions mode)
	 *
	 * @return  string
	 */
	public static function getType($isReply)
	{
		return $isReply ? self::TYPE_REPLY : self::TYPE_NEW;
	}


	/**
	 * Check whether a comment has to be notified, according to the component options.
	 *
	 * @param   object  $params    Component parameters
	 * @param   bool    $isReply   True for a reply / an answer
	 * @param   bool    $approved  True when the comment is published at once (needs no approval)
	 *
	 * @return  bool
	 */
	public static function shouldNotify($params, $isReply, $approved)
	{
		if (!$params->get('enable_discussion_notifications', 0))
		{
			return false;
		}

		if ($isReply ? !$params->get('dc_notify_replies', 1) : !$params->get('dc_notify_new', 1))
		{
			return false;
		}

		// Only the comments that wait for approval
		if ((int) $params->get('dc_notify_scope', 0) === 1 && $approved)
		{
			return false;
		}

		return true;
	}


	/**
	 * Get the email addresses of the recipients, without the author of the comment: nobody is told about their own comment.
	 *
	 * @param   object  $params  Component parameters
	 * @param   string  $author  The email of the author of the comment
	 *
	 * @return  array
	 */
	public static function getCommentRecipients($params, $author = '')
	{
		$author = strtolower(trim((string) $author));

		return array_values(array_filter(parent::getRecipients($params, 'discussion'), function ($email) use ($author) {
			return $author === '' || strtolower($email) !== $author;
		}));
	}


	/**
	 * What the comment is, by the mode of its field: a comment or a reply, a question or an answer
	 *
	 * @param   object  $comment    The comment
	 * @param   bool    $questions  The field is in the questions mode
	 *
	 * @return  string
	 */
	public static function getKind($comment, $questions)
	{
		$reply = (int) $comment->parent_id > 0;

		return Text::_($questions
			? ($reply ? 'FLEXI_NF_DC_KIND_ANSWER' : 'FLEXI_NF_DC_KIND_QUESTION')
			: ($reply ? 'FLEXI_NF_DC_KIND_REPLY' : 'FLEXI_NF_DC_KIND_COMMENT'));
	}


	/**
	 * Get the data of the mail template tags.
	 *
	 * @param   object       $comment    The comment that was saved
	 * @param   object|null  $parent     The comment that it answers
	 * @param   object       $item       The item
	 * @param   object       $user       The user who wrote the comment (a guest has no id)
	 * @param   string       $field_label  The label of the field
	 * @param   bool         $questions  The field is in the questions mode
	 * @param   object       $params     Component parameters
	 *
	 * @return  array
	 */
	public static function getCommentData($comment, $parent, $item, $user, $field_label, $questions, $params)
	{
		$app         = Factory::getApplication();
		$approved    = (int) $comment->approved === 1;
		$notify_text = trim((string) $params->get('text_notify_discussion', ''));
		$item_url    = static::getItemUrl($item);
		$backend     = Uri::root() . 'administrator/index.php?option=com_flexicontent';

		return array(
			'sitename'         => (string) $app->get('sitename'),
			'siteurl'          => Uri::root(),
			'comment_id'       => (string) (int) $comment->id,
			'comment_kind'     => static::getKind($comment, $questions),
			'comment_text'     => static::cutText(FlexicontentDiscussionBBCode::plain($comment->text)),
			'comment_status'   => Text::_($approved ? 'FLEXI_NF_REVIEW_STATUS_APPROVED' : 'FLEXI_NF_REVIEW_STATUS_PENDING'),
			'comment_language' => (string) $comment->language,
			'comment_date'     => static::formatDate($comment->submit_date),
			'author_name'      => (int) $user->id ? (string) $user->name : (string) $comment->name,
			'author_username'  => (int) $user->id ? (string) $user->username : Text::_('FLEXI_NF_BY_GUEST'),
			'author_email'     => (string) $comment->email,
			'parent_author'    => $parent ? (string) ($parent->author_name ?? $parent->name ?? '') : '',
			// A short quote on one line: the email is about the reply, the replied comment is only its context
			'parent_text'      => $parent ? static::quoteText(FlexicontentDiscussionBBCode::plain($parent->text)) : '',
			'item_title'       => (string) $item->title,
			'item_id'          => (string) (int) $item->id,
			'item_url'         => $item_url,
			'comment_url'      => $item_url . '#fcdc-c-' . (int) $comment->id,
			'field_label'      => (string) $field_label,
			'comment_url_be'   => $backend . '&task=discussions.edit&view=discussion&id=' . (int) $comment->id,
			'comments_url_be'  => $backend . '&view=discussions&fcform=1' . ($approved ? '' : '&filter_approved=0'),
			'notify_text'      => $notify_text !== '' ? Text::_($notify_text) : '',
		);
	}


	/**
	 * A short quote of a text: on one line, cut at a word, with an ellipsis
	 *
	 * @param   string  $text   The text
	 * @param   int     $limit  Most characters
	 *
	 * @return  string
	 */
	public static function quoteText($text, $limit = 90)
	{
		$text = trim(preg_replace('/\s+/u', ' ', (string) $text));

		if (mb_strlen($text, 'UTF-8') <= $limit)
		{
			return $text;
		}

		$cut   = mb_substr($text, 0, $limit, 'UTF-8');
		$space = mb_strrpos($cut, ' ', 0, 'UTF-8');

		// Cut at the last word if it does not lose too much of the text
		if ($space !== false && $space > $limit * 0.6)
		{
			$cut = mb_substr($cut, 0, $space, 'UTF-8');
		}

		return rtrim($cut, " \t.,;:!?-") . '…';
	}


	/**
	 * Get the raw context used to evaluate the {if ...} blocks of the templates.
	 *
	 * @return  array
	 */
	public static function getCommentConditionContext($comment, $item, $user, $field_id, $questions)
	{
		return array(
			'catid'     => (int) $item->catid,
			'lang'      => FlexicontentHelperNotificationMail::getLanguage((string) $item->language),
			'type_id'   => (int) ($item->type_id ?? 0),
			'item_id'   => (int) $item->id,
			'author_id' => (int) ($item->created_by ?? 0),
			'editor_id' => (int) $user->id,
			'field_id'  => (int) $field_id,
			'approved'  => (int) $comment->approved === 1 ? 1 : 0,
			'guest'     => (int) $user->id ? 0 : 1,
			'reply'     => (int) $comment->parent_id > 0 ? 1 : 0,
			'questions' => $questions ? 1 : 0,
			'official'  => (int) $comment->is_official === 1 ? 1 : 0,
		);
	}


	/**
	 * Send the notification about a comment that a visitor wrote.
	 *
	 * It never fails the saving of the comment: an error is logged and false is returned.
	 *
	 * @param   object       $comment  The comment that was saved
	 * @param   object       $field    The field (its label and its mode)
	 * @param   object       $item     The item
	 * @param   object       $user     The user who wrote the comment
	 * @param   object|null  $params   Component parameters, the options of the component when empty
	 *
	 * @return  bool|null  True when sent, false when sending failed, null when no email is due
	 */
	public static function notifyComment($comment, $field, $item, $user, $params = null)
	{
		try
		{
			$params  = $params ?: ComponentHelper::getParams('com_flexicontent');
			$isReply = (int) $comment->parent_id > 0;

			if (!static::shouldNotify($params, $isReply, (int) $comment->approved === 1))
			{
				return null;
			}

			if (!FlexicontentHelperNotificationMail::isAvailable())
			{
				return null;
			}

			$recipients = static::getCommentRecipients($params, (string) $comment->email);

			if (!$recipients)
			{
				return null;
			}

			// The subject and the text of the default templates are language keys of the backend language files
			$lang = Factory::getApplication()->getLanguage();
			$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', true);
			$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, null, true);

			$questions = FlexicontentDiscussion::mode($field) === FlexicontentDiscussion::MODE_QUESTIONS;
			$parent    = $isReply ? FlexicontentDiscussion::getComment((int) $comment->parent_id) : null;

			$result = FlexicontentHelperNotificationMail::send(
				static::getType($isReply),
				$recipients,
				static::getCommentData($comment, $parent, $item, $user, Text::_((string) $field->label), $questions, $params),
				(string) $item->language,
				(bool) $params->get('dc_nf_send_as_bcc', 1),
				static::getCommentConditionContext($comment, $item, $user, (int) $field->id, $questions)
			);

			if ($result === false)
			{
				Log::add('FLEXIcontent comment notification was not sent (comment ' . (int) $comment->id . ')', Log::WARNING, 'com_flexicontent');
			}

			return $result;
		}
		catch (\Throwable $e)
		{
			Log::add('FLEXIcontent comment notification failed: ' . $e->getMessage(), Log::WARNING, 'com_flexicontent');

			return false;
		}
	}


	/**
	 * Tell the subscribers of a content about a comment that is now published: the commenters who ticked
	 * "Notify me about replies and new comments". A subscriber whose comment is answered gets the email about
	 * the reply, the others the email about a new comment. It never fails the caller: errors are logged.
	 *
	 * @param   object  $comment  The comment (published and approved)
	 * @param   object  $field    The field
	 * @param   object  $item     The item the comment was written on
	 *
	 * @return  int  The number of emails that were sent
	 */
	public static function notifySubscribers($comment, $field, $item)
	{
		try
		{
			if (!FlexicontentDiscussionSubscriptions::mode($field) || !static::mailAvailable() || !FlexicontentDiscussion::isDisplayed($comment))
			{
				return 0;
			}

			$group = array_keys(FlexicontentDiscussion::itemGroups(array((int) $comment->content_id), $field)[(int) $comment->content_id] ?? array());
			$group = $group ?: array((int) $comment->content_id);

			$parent = (int) $comment->parent_id > 0 ? FlexicontentDiscussion::getComment((int) $comment->parent_id) : null;

			$subscribers = FlexicontentDiscussionSubscriptions::recipients($comment, $group, $parent, function ($subscriber) use ($item, $field) {
				return static::canRead((int) $subscriber->user_id, $item, $field);
			});

			if (!$subscribers)
			{
				return 0;
			}

			$lang = Factory::getApplication()->getLanguage();
			$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', true);
			$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, null, true);

			$questions = FlexicontentDiscussion::mode($field) === FlexicontentDiscussion::MODE_QUESTIONS;
			$item_url  = static::getItemUrl($item);
			$author    = (string) ($comment->author_name ?? $comment->name ?? '');
			$sent      = 0;

			$data = array(
				'sitename'         => (string) Factory::getApplication()->get('sitename'),
				'siteurl'          => Uri::root(),
				'comment_id'       => (string) (int) $comment->id,
				'comment_kind'     => static::getKind($comment, $questions),
				'comment_text'     => static::cutText(FlexicontentDiscussionBBCode::plain($comment->text)),
				'comment_date'     => static::formatDate($comment->submit_date),
				'comment_language' => (string) $comment->language,
				'author_name'      => $author,
				'parent_author'    => $parent ? (string) ($parent->author_name ?? $parent->name ?? '') : '',
				'parent_text'      => $parent ? static::quoteText(FlexicontentDiscussionBBCode::plain($parent->text)) : '',
				'item_title'       => (string) $item->title,
				'item_id'          => (string) (int) $item->id,
				'item_url'         => $item_url,
				'comment_url'      => $item_url . '#fcdc-c-' . (int) $comment->id,
				'field_label'      => Text::_((string) $field->label),
			);

			$context = static::getCommentConditionContext($comment, $item, (object) array('id' => (int) $comment->user_id), (int) $field->id, $questions);

			foreach ($subscribers as $subscriber)
			{
				$answered = FlexicontentDiscussionSubscriptions::answersSubscriber($parent, $subscriber);

				$result = static::sendMail(
					$answered ? self::TYPE_SUBSCRIBER_REPLY : self::TYPE_SUBSCRIBER_NEW,
					(string) $subscriber->email,
					$data + array('unsubscribe_url' => FlexicontentDiscussionSubscriptions::unsubscribeUrl($subscriber->token, (string) $comment->language)),
					(string) $item->language,
					$context
				);

				if ($result === true)
				{
					$sent++;
				}
			}

			return $sent;
		}
		catch (\Throwable $e)
		{
			Log::add('FLEXIcontent comment notification to the subscribers failed: ' . $e->getMessage(), Log::WARNING, 'com_flexicontent');

			return 0;
		}
	}


	/**
	 * Get the tags that the template of the confirmation email supplies. Nothing that the visitor wrote is in it: it goes
	 * to an address that is not confirmed yet, the form must not send texts of a visitor to other people.
	 *
	 * @return array
	 */
	public static function getConfirmTags()
	{
		return array('sitename', 'siteurl', 'item_title', 'item_id', 'item_url', 'field_label', 'confirm_url');
	}


	/**
	 * Ask the owner of the email address that a guest wrote to confirm the notifications
	 *
	 * @param   string  $email  The email address
	 * @param   string  $token  The token of the subscription
	 * @param   object  $field  The field
	 * @param   object  $item   The item the comment was written on
	 *
	 * @return  bool  True when the email was sent
	 */
	public static function sendConfirmation($email, $token, $field, $item)
	{
		if (!static::mailAvailable())
		{
			return false;
		}

		$lang = Factory::getApplication()->getLanguage();
		$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', true);
		$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, null, true);

		return static::sendMail(self::TYPE_SUBSCRIBER_CONFIRM, (string) $email, array(
			'sitename'    => (string) Factory::getApplication()->get('sitename'),
			'siteurl'     => Uri::root(),
			'item_title'  => (string) $item->title,
			'item_id'     => (string) (int) $item->id,
			'item_url'    => static::getItemUrl($item),
			'field_label' => Text::_((string) $field->label),
			'confirm_url' => FlexicontentDiscussionSubscriptions::confirmUrl($token, $item->language !== '*' ? (string) $item->language : ''),
		), (string) $item->language, array()) === true;
	}


	/**
	 * Whether a subscriber can (still) open the item and see its comments: the email has the text of the comment.
	 * An account that was removed or blocked gets nothing, a guest what the visitors can see
	 *
	 * @param   int  $user_id  The account of the subscriber, 0: a guest
	 */
	protected static function canRead($user_id, $item, $field)
	{
		static $known = array();

		$key = $user_id . ':' . (int) $item->id . ':' . (int) $field->id;

		if (!isset($known[$key]))
		{
			FlexicontentDiscussion::loadSecurity();

			$user = Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($user_id);

			$known[$key] = (int) $user->id === (int) $user_id && !(int) $user->block
				&& in_array((int) $field->access, array_map('intval', $user->getAuthorisedViewLevels()), true)
				&& \flexicontent_security::canViewReviewedItem((int) $item->id, $user);
		}

		return $known[$key];
	}


	/**
	 * Whether the emails can be sent (the mail templates of Joomla exist)
	 */
	protected static function mailAvailable()
	{
		return FlexicontentHelperNotificationMail::isAvailable();
	}


	/**
	 * Send an email of a mail template to one address
	 *
	 * @return  bool|null  True on success, false on failure, null when the template system is unavailable
	 */
	protected static function sendMail($type, $email, array $data, $language, array $context)
	{
		return FlexicontentHelperNotificationMail::send($type, array($email), $data, $language, false, $context);
	}
}
