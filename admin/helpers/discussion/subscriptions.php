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
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/**
 * Subscriptions to the comments of a content: a commenter who ticks "Notify me about replies and new comments"
 * gets an email when somebody replies to the comment and when new comments are written on the content.
 *
 * A subscription is an email address for a content and a field. Its token (secret, in the links of the emails)
 * is all that is needed to stop it.
 */
class FlexicontentDiscussionSubscriptions
{
	/** The most subscribers that are told about one comment (the emails are sent one by one while the visitor waits). */
	const MAX_RECIPIENTS = 100;


	/**
	 * The option of the field: 0 not offered, 1 offered, 2 offered and ticked at first
	 */
	public static function mode($field)
	{
		return max(0, min(2, (int) $field->parameters->get('dc_subscribe', 1)));
	}


	/**
	 * Whether a logged user is subscribed (a guest cannot be known: the page may come from a cache)
	 */
	public static function isSubscribed($field_id, $content_ids, $user)
	{
		$content_ids = array_values(array_filter(array_map('intval', (array) $content_ids)));

		if (!(int) $user->id || !$content_ids)
		{
			return false;
		}

		$db = static::db();

		return (bool) $db->setQuery(
			'SELECT 1 FROM #__flexicontent_comments_subscriptions WHERE field_id = ' . (int) $field_id
			. ' AND content_id IN (' . implode(',', $content_ids) . ') AND user_id = ' . (int) $user->id
		)->loadResult();
	}


	/**
	 * Subscribe an email address to the comments of a content. The same address is subscribed once.
	 *
	 * @return  string  The token of the subscription, an empty string when the address is not valid
	 */
	public static function subscribe($field_id, $content_id, $user_id, $email)
	{
		$email = strtolower(trim((string) $email));

		if ($email === '' || strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL))
		{
			return '';
		}

		$db  = static::db();
		$row = $db->setQuery(
			'SELECT id, token, user_id FROM #__flexicontent_comments_subscriptions WHERE field_id = ' . (int) $field_id
			. ' AND content_id = ' . (int) $content_id . ' AND email = ' . $db->quote($email)
		)->loadObject();

		if ($row)
		{
			// The address of a guest that now logged in
			if ((int) $user_id && !(int) $row->user_id)
			{
				$db->setQuery('UPDATE #__flexicontent_comments_subscriptions SET user_id = ' . (int) $user_id . ' WHERE id = ' . (int) $row->id)->execute();
			}

			return (string) $row->token;
		}

		$row = (object) array(
			'field_id'   => (int) $field_id,
			'content_id' => (int) $content_id,
			'user_id'    => (int) $user_id,
			'email'      => $email,
			'token'      => bin2hex(random_bytes(16)),
			'created'    => Factory::getDate()->toSql(),
		);

		$db->insertObject('#__flexicontent_comments_subscriptions', $row);

		return $row->token;
	}


	/**
	 * Stop the notifications of a logged user (the checkbox is ticked off under the form)
	 */
	public static function unsubscribeUser($field_id, $content_ids, $user_id)
	{
		$content_ids = array_values(array_filter(array_map('intval', (array) $content_ids)));

		if (!(int) $user_id || !$content_ids)
		{
			return;
		}

		static::db()->setQuery(
			'DELETE FROM #__flexicontent_comments_subscriptions WHERE field_id = ' . (int) $field_id
			. ' AND content_id IN (' . implode(',', $content_ids) . ') AND user_id = ' . (int) $user_id
		)->execute();
	}


	/**
	 * The subscription of a token (with the content it is for), null when there is none
	 */
	public static function getByToken($token)
	{
		$token = (string) $token;

		if (!preg_match('/^[0-9a-f]{32}$/', $token))
		{
			return null;
		}

		$db = static::db();

		return $db->setQuery('SELECT * FROM #__flexicontent_comments_subscriptions WHERE token = ' . $db->quote($token))->loadObject() ?: null;
	}


	/**
	 * Stop the notifications of a token
	 *
	 * @return  bool  True when a subscription was removed
	 */
	public static function unsubscribe($token)
	{
		$subscription = static::getByToken($token);

		if (!$subscription)
		{
			return false;
		}

		static::db()->setQuery('DELETE FROM #__flexicontent_comments_subscriptions WHERE id = ' . (int) $subscription->id)->execute();

		return true;
	}


	/**
	 * The subscribers that are told about a new comment: the subscribers of the content (and of its language versions),
	 * not the author of the comment, each address once
	 *
	 * @param   object  $comment    The comment
	 * @param   array   $group_ids  The contents that share the comments (the language versions of the content)
	 *
	 * @return  array  Rows with id, user_id, email, token
	 */
	public static function recipients($comment, array $group_ids)
	{
		$group_ids = array_values(array_filter(array_map('intval', $group_ids)));

		if (!$group_ids)
		{
			return array();
		}

		$db   = static::db();
		$rows = $db->setQuery(
			'SELECT id, user_id, email, token FROM #__flexicontent_comments_subscriptions WHERE field_id = ' . (int) $comment->field_id
			. ' AND content_id IN (' . implode(',', $group_ids) . ') ORDER BY id',
			0,
			static::MAX_RECIPIENTS + 1
		)->loadObjectList() ?: array();

		$author = strtolower(trim((string) ($comment->email ?? '')));
		$seen   = array();
		$out    = array();

		foreach ($rows as $row)
		{
			$email = strtolower(trim((string) $row->email));

			// Nobody is told about their own comment
			if ($email === '' || isset($seen[$email]) || ($author !== '' && $email === $author)
				|| ((int) $comment->user_id && (int) $row->user_id === (int) $comment->user_id))
			{
				continue;
			}

			$seen[$email] = 1;
			$out[]        = $row;
		}

		return array_slice($out, 0, static::MAX_RECIPIENTS);
	}


	/**
	 * Whether a comment is an answer to a subscriber: the parent comment was written by the subscriber
	 */
	public static function answersSubscriber($parent, $subscriber)
	{
		if (!$parent)
		{
			return false;
		}

		if ((int) $parent->user_id && (int) $parent->user_id === (int) $subscriber->user_id)
		{
			return true;
		}

		$email = strtolower(trim((string) ($parent->email ?? '')));

		return $email !== '' && $email === strtolower(trim((string) $subscriber->email));
	}


	/**
	 * The link that stops a subscription. It opens a page that asks to confirm (a mail program that opens the links
	 * of an email to check them must not stop the notifications)
	 */
	public static function unsubscribeUrl($token, $lang = '')
	{
		return Uri::root() . '?option=com_flexicontent&task=call_extfunc&exttype=plugins&extfolder=flexicontent_fields&extname=discussion'
			. '&extfunc=dcUnsubscribe&format=raw&s=' . rawurlencode((string) $token) . ($lang !== '' ? '&lang=' . rawurlencode((string) $lang) : '');
	}


	protected static function db()
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}
}
