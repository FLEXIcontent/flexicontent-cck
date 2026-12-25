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
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/**
 * Subscriptions to the comments of a content: a commenter who ticks "Notify me about replies and new comments"
 * gets an email when somebody replies to the comment and when new comments are written on the content.
 *
 * A subscription is an email address for a content and a field. Its token (secret, in the links of the emails)
 * is all that is needed to stop it.
 *
 * Anybody can write the address of somebody else into the form of a guest. The subscription of a guest therefore starts
 * only after the owner of the address has opened the link of a confirmation email, until then no other email is sent.
 */
class FlexicontentDiscussionSubscriptions
{
	/** The most subscribers that are told about one comment (the emails are sent one by one while the visitor waits). */
	const MAX_RECIPIENTS = 100;

	/** The most confirmation emails that are sent to one address in a day, whatever happened to the requests before */
	const MAX_CONFIRMATIONS = 3;

	/** The days that a guest has to confirm */
	const CONFIRM_DAYS = 7;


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
	 * Subscribe a logged user to the comments of a content. The same address is subscribed once.
	 * For the address of a guest use request().
	 *
	 * @return  string  The token of the subscription, an empty string when the address is not valid
	 */
	public static function subscribe($field_id, $content_id, $user_id, $email)
	{
		$email = static::address($email);

		if ($email === '')
		{
			return '';
		}

		$db  = static::db();
		$row = static::find($field_id, $content_id, $email);

		if ($row)
		{
			// The address of a guest that now logged in, it is the address of the account: nothing is left to confirm
			if ((int) $user_id && !(int) $row->user_id)
			{
				$db->setQuery('UPDATE #__flexicontent_comments_subscriptions SET user_id = ' . (int) $user_id . ', confirmed = 1 WHERE id = ' . (int) $row->id)->execute();
			}

			return (string) $row->token;
		}

		return static::add($field_id, $content_id, $user_id, $email, 1);
	}


	/**
	 * A guest asks to be told about the comments of a content: the subscription is stored, but it is not used before it
	 * is confirmed
	 *
	 * @return  string  The token for a confirmation email. An empty string when none must be sent: the address is not
	 *                  valid or already confirmed, or it got an email about this content in the last 24 hours
	 */
	public static function request($field_id, $content_id, $email)
	{
		$email = static::address($email);

		if ($email === '')
		{
			return '';
		}

		$db = static::db();
		$db->setQuery('DELETE FROM #__flexicontent_comments_subscriptions WHERE confirmed = 0 AND created < '
			. $db->quote(static::confirmStart()))->execute();

		$row = static::find($field_id, $content_id, $email);

		if ($row && ((int) $row->confirmed || (string) $row->created > Factory::getDate('-1 day')->toSql()))
		{
			return '';
		}

		if ($row)
		{
			$db->setQuery('UPDATE #__flexicontent_comments_subscriptions SET created = ' . $db->quote(Factory::getDate()->toSql())
				. ' WHERE id = ' . (int) $row->id)->execute();

			return (string) $row->token;
		}

		return static::add($field_id, $content_id, 0, $email, 0);
	}


	/**
	 * Start the subscription of a guest: the owner of the address has opened the link of the confirmation email
	 *
	 * @return  bool  False when there is no subscription with this token, or the time to confirm it is over
	 */
	public static function confirm($token)
	{
		$subscription = static::getByToken($token);

		if (!$subscription || static::isExpired($subscription))
		{
			return false;
		}

		static::db()->setQuery('UPDATE #__flexicontent_comments_subscriptions SET confirmed = 1 WHERE id = ' . (int) $subscription->id)->execute();

		return true;
	}


	/**
	 * The time to confirm a request is over. Old requests are deleted only with the next request of a guest
	 */
	public static function isExpired($subscription)
	{
		return !(int) $subscription->confirmed && (string) $subscription->created < static::confirmStart();
	}


	/**
	 * Requests from before this time cannot be confirmed any more
	 */
	protected static function confirmStart()
	{
		return Factory::getDate('-' . static::CONFIRM_DAYS . ' days')->toSql();
	}


	/**
	 * The address as it is stored, an empty string when it is not valid
	 */
	protected static function address($email)
	{
		$email = strtolower(trim((string) $email));

		return strlen($email) <= 191 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
	}


	/**
	 * The subscription of an address to the comments of a content
	 */
	protected static function find($field_id, $content_id, $email)
	{
		$db = static::db();

		return $db->setQuery(
			'SELECT id, token, user_id, confirmed, created FROM #__flexicontent_comments_subscriptions WHERE field_id = ' . (int) $field_id
			. ' AND content_id = ' . (int) $content_id . ' AND email = ' . $db->quote($email)
		)->loadObject();
	}


	/**
	 * Store a new subscription
	 *
	 * @return  string  Its token
	 */
	protected static function add($field_id, $content_id, $user_id, $email, $confirmed)
	{
		$row = (object) array(
			'field_id'   => (int) $field_id,
			'content_id' => (int) $content_id,
			'user_id'    => (int) $user_id,
			'email'      => $email,
			'token'      => bin2hex(random_bytes(16)),
			'confirmed'  => (int) $confirmed,
			'created'    => Factory::getDate()->toSql(),
		);

		static::db()->insertObject('#__flexicontent_comments_subscriptions', $row);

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
	 * not the author of the comment, each address once, and no guest who has not confirmed the address. The author of the
	 * comment that is answered comes first: with many subscribers the others are cut
	 *
	 * @param   object         $comment    The comment
	 * @param   array          $group_ids  The contents that share the comments (the language versions of the content)
	 * @param   object|null    $parent     The comment that is answered
	 * @param   callable|null  $allowed    Gets a row, false: this subscriber is not told
	 *
	 * @return  array  Rows with id, user_id, email, token
	 */
	public static function recipients($comment, array $group_ids, $parent = null, ?callable $allowed = null)
	{
		$group_ids = array_values(array_filter(array_map('intval', $group_ids)));

		if (!$group_ids)
		{
			return array();
		}

		$db       = static::db();
		$answered = array();

		if ($parent && (int) $parent->user_id)
		{
			$answered[] = 'user_id = ' . (int) $parent->user_id;
		}

		if ($parent && trim((string) ($parent->email ?? '')) !== '')
		{
			$answered[] = 'email = ' . $db->quote(strtolower(trim((string) $parent->email)));
		}

		$query  = 'SELECT id, user_id, email, token FROM #__flexicontent_comments_subscriptions WHERE field_id = ' . (int) $comment->field_id
			. ' AND content_id IN (' . implode(',', $group_ids) . ') AND confirmed = 1 ORDER BY '
			. ($answered ? 'CASE WHEN ' . implode(' OR ', $answered) . ' THEN 0 ELSE 1 END, ' : '') . 'id';
		$author = strtolower(trim((string) ($comment->email ?? '')));
		$step   = static::MAX_RECIPIENTS * 10;
		$start  = 0;
		$seen   = array();
		$out    = array();

		// Some of them are left out: read on until there are enough
		do
		{
			$rows   = $db->setQuery($query, $start, $step)->loadObjectList() ?: array();
			$start += $step;

			foreach ($rows as $row)
			{
				$email = strtolower(trim((string) $row->email));

				// Nobody is told about their own comment. An address can have another subscription, e.g. of another language
				// version or of an account, that is allowed when this one is not
				if ($email === '' || isset($seen[$email]) || ($author !== '' && $email === $author)
					|| ((int) $comment->user_id && (int) $row->user_id === (int) $comment->user_id)
					|| ($allowed && !$allowed($row)))
				{
					continue;
				}

				if (count($out) >= static::MAX_RECIPIENTS)
				{
					Log::add('FLEXIcontent comment ' . (int) ($comment->id ?? 0) . ': only the first ' . static::MAX_RECIPIENTS
						. ' subscribers were told', Log::WARNING, 'com_flexicontent');

					return $out;
				}

				$seen[$email] = 1;
				$out[]        = $row;
			}
		}
		while (count($rows) === $step);

		return $out;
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
		return static::pageUrl('dcUnsubscribe', $token, $lang);
	}


	/**
	 * The link of the confirmation email. It opens a page with a button too: opening it is not enough to confirm
	 */
	public static function confirmUrl($token, $lang = '')
	{
		return static::pageUrl('dcConfirm', $token, $lang);
	}


	protected static function pageUrl($page, $token, $lang)
	{
		return Uri::root() . '?option=com_flexicontent&task=call_extfunc&exttype=plugins&extfolder=flexicontent_fields&extname=discussion'
			. '&extfunc=' . $page . '&format=raw&s=' . rawurlencode((string) $token) . ($lang !== '' ? '&lang=' . rawurlencode((string) $lang) : '');
	}


	protected static function db()
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}
}
