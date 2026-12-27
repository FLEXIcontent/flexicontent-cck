<?php
/**
 * @package         FLEXIcontent
 * @version         5.1
 *
 * @author          FLEXIcontent team, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright (C) 2025, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

require_once __DIR__ . '/notificationmail.php';

/**
 * Email notifications about the reviews that visitors submit.
 *
 * The recipients and the events are set in the component options (Workflow > Notifications > Review notifications),
 * the emails are Joomla mail templates, the same as the notifications about content items.
 */
class FlexicontentReviewNotifier
{
	/** Template type of a review submitted for the first time. */
	const TYPE_NEW = 'review_new';

	/** Template type of a review that its author has edited. */
	const TYPE_UPDATED = 'review_updated';

	/** Longest review text put into an email, longer texts are cut. */
	const TEXT_LIMIT = 3000;


	/**
	 * Get the tags that the review notification templates supply.
	 *
	 * @return array
	 */
	public static function getTags()
	{
		return array(
			'sitename', 'siteurl',
			'review_id', 'review_title', 'review_text', 'review_title_old', 'review_text_old',
			'review_rating', 'review_status', 'review_language', 'review_date',
			'reviewer_name', 'reviewer_username', 'reviewer_email',
			'item_title', 'item_id', 'item_url',
			'review_url_be', 'reviews_url_be', 'notify_text',
		);
	}


	/**
	 * Get the notification type of a review.
	 *
	 * @param   bool  $isUpdate  True when the author edited a review that had a text already
	 *
	 * @return  string
	 */
	public static function getType($isUpdate)
	{
		return $isUpdate ? self::TYPE_UPDATED : self::TYPE_NEW;
	}


	/**
	 * Check whether a review has to be notified, according to the component options.
	 *
	 * @param   object  $params    Component parameters
	 * @param   bool    $isUpdate  True when the author edited an existing review
	 * @param   bool    $approved  True when the review is published at once (needs no approval)
	 *
	 * @return  bool
	 */
	public static function shouldNotify($params, $isUpdate, $approved)
	{
		if (!$params->get('enable_review_notifications', 0))
		{
			return false;
		}

		if ($isUpdate ? !$params->get('rv_notify_edited', 0) : !$params->get('rv_notify_new', 1))
		{
			return false;
		}

		// Only the reviews that wait for approval
		if ((int) $params->get('rv_notify_scope', 0) === 1 && $approved)
		{
			return false;
		}

		return true;
	}


	/**
	 * Get the email addresses of the recipients: the users listed by id or username and the members of the groups.
	 *
	 * Blocked users and addresses that are not valid are left out.
	 *
	 * @param   object  $params  Component parameters
	 * @param   string  $kind    The notifications: 'review' or 'discussion' (comments / questions), the options of their recipients
	 *
	 * @return  array
	 */
	public static function getRecipients($params, $kind = 'review')
	{
		$db   = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$kind = $kind === 'discussion' ? 'discussion' : 'review';

		$user_ids   = array();
		$user_names = array();
		$list       = $params->get('userlist_notify_' . $kind, '');
		$list       = is_array($list) ? implode(',', $list) : (string) $list;

		foreach (preg_split('/\s*,\s*/', trim($list), -1, PREG_SPLIT_NO_EMPTY) as $entry)
		{
			if (ctype_digit($entry))
			{
				$user_ids[(int) $entry] = (int) $entry;
			}
			else
			{
				$user_names[$entry] = $entry;
			}
		}

		$group_ids = array();
		$groups    = $params->get('usergrps_notify_' . $kind, array());

		// The groups come from stored parameters: use them as integers only
		foreach ((array) $groups as $group_id)
		{
			if (is_scalar($group_id) && (int) $group_id > 0)
			{
				$group_ids[(int) $group_id] = (int) $group_id;
			}
		}

		$emails = array();

		if ($user_ids || $user_names)
		{
			$where = array();

			if ($user_ids)
			{
				$where[] = $db->quoteName('id') . ' IN (' . implode(',', $user_ids) . ')';
			}

			if ($user_names)
			{
				$where[] = $db->quoteName('username') . ' IN (' . implode(',', array_map(array($db, 'quote'), $user_names)) . ')';
			}

			$query = $db->getQuery(true)
				->select('DISTINCT ' . $db->quoteName('email'))
				->from($db->quoteName('#__users'))
				->where($db->quoteName('block') . ' = 0')
				->where('(' . implode(' OR ', $where) . ')');

			$emails = array_merge($emails, (array) $db->setQuery($query)->loadColumn());
		}

		if ($group_ids)
		{
			$query = $db->getQuery(true)
				->select('DISTINCT u.' . $db->quoteName('email'))
				->from($db->quoteName('#__users', 'u'))
				->join('INNER', $db->quoteName('#__user_usergroup_map', 'm') . ' ON m.user_id = u.id AND m.group_id IN (' . implode(',', $group_ids) . ')')
				->where('u.' . $db->quoteName('block') . ' = 0');

			$emails = array_merge($emails, (array) $db->setQuery($query)->loadColumn());
		}

		$valid = array();

		foreach ($emails as $email)
		{
			$email = trim((string) $email);

			if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL))
			{
				$valid[strtolower($email)] = $email;
			}
		}

		return array_values($valid);
	}


	/**
	 * Get the rating of a review as text, e.g. 4/5.
	 *
	 * @param   int  $percent  Rating of the review as percentage
	 * @param   int  $stars    Number of stars of the review form
	 *
	 * @return  string
	 */
	public static function getRatingText($percent, $stars)
	{
		$stars = max(1, (int) $stars);

		if ((int) $percent <= 0)
		{
			return '-';
		}

		$value = round(((int) $percent) * $stars / 100, 1);

		return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . '/' . $stars;
	}


	/**
	 * Cut a text to the limit of the emails.
	 *
	 * @param   string  $text  Text
	 *
	 * @return  string
	 */
	public static function cutText($text)
	{
		$text   = (string) $text;
		$length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);

		if ($length <= self::TEXT_LIMIT)
		{
			return $text;
		}

		return (function_exists('mb_substr') ? mb_substr($text, 0, self::TEXT_LIMIT, 'UTF-8') : substr($text, 0, self::TEXT_LIMIT)) . '...';
	}


	/**
	 * Get the absolute address of the reviewed item.
	 *
	 * @param   object  $item  The reviewed item
	 *
	 * @return  string
	 */
	protected static function getItemUrl($item)
	{
		$root = Uri::getInstance()->toString(array('scheme', 'host', 'port'));

		try
		{
			$db       = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$catalias = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('alias'))
					->from($db->quoteName('#__categories'))
					->where($db->quoteName('id') . ' = ' . (int) $item->catid)
			)->loadResult();

			$slug         = (int) $item->id . ($item->alias !== '' ? ':' . $item->alias : '');
			$categoryslug = (int) $item->catid . ($catalias ? ':' . $catalias : '');

			$url = FlexicontentHelperRoute::getItemRoute($slug, $categoryslug, 0, $item);

			if (!empty($item->language) && $item->language !== '*' && class_exists('FLEXIUtilities'))
			{
				$languages = FLEXIUtilities::getLanguages();

				if (isset($languages->{$item->language}))
				{
					$url .= '&lang=' . $languages->{$item->language}->sef;
				}
			}

			// The address of the site, also if the administrator sends the email
			return $root . Route::link('site', $url, false);
		}
		catch (\Throwable $e)
		{
			return $root . Route::link('site', 'index.php?option=com_flexicontent&view=item&id=' . (int) $item->id, false);
		}
	}


	/**
	 * Format a date as in the notifications about items.
	 *
	 * @param   string  $value  Date in the database format
	 *
	 * @return  string
	 */
	protected static function formatDate($value)
	{
		$value = (string) $value;

		if ($value === '' || strpos($value, '0000-00-00') === 0)
		{
			return '';
		}

		$tz   = new \DateTimeZone(Factory::getApplication()->get('offset', 'UTC'));
		$date = Factory::getDate($value);
		$date->setTimezone($tz);

		return $date->format('D, d M Y H:i:s', true) . ' ' . $tz->getName();
	}


	/**
	 * Get the data of the mail template tags.
	 *
	 * @param   object  $review    The review that was saved
	 * @param   object  $item      The reviewed item
	 * @param   object  $user      The user who saved the review (a guest has no id)
	 * @param   int     $stars     Number of stars of the review form
	 * @param   object  $params    Component parameters
	 *
	 * @return  array
	 */
	public static function getData($review, $item, $user, $stars, $params)
	{
		$app      = Factory::getApplication();
		$approved = (int) $review->approved === 1;

		$notify_text = trim((string) $params->get('text_notify_review', ''));

		// Reviews without title: the start of the text takes the place of the title
		$no_title  = class_exists('flexicontent_html', false) && method_exists('flexicontent_html', 'reviewsNoTitle') && \flexicontent_html::reviewsNoTitle();
		$title     = $no_title ? \flexicontent_html::reviewExcerpt($review->text) : (string) $review->title;
		$title_old = $no_title ? \flexicontent_html::reviewExcerpt($review->text_old ?? '') : (string) ($review->title_old ?? '');

		return array(
			'sitename'          => (string) $app->get('sitename'),
			'siteurl'           => Uri::root(),
			'review_id'         => (string) (int) $review->id,
			// The shared notification mailer escapes HTML values separately from the subject and plain text.
			'review_title'      => $title,
			'review_text'       => static::cutText($review->text),
			'review_title_old'  => $title_old,
			'review_text_old'   => static::cutText($review->text_old ?? ''),
			'review_rating'     => static::getRatingText((int) $review->average_rating, $stars),
			'review_status'     => Text::_($approved ? 'FLEXI_NF_REVIEW_STATUS_APPROVED' : 'FLEXI_NF_REVIEW_STATUS_PENDING'),
			'review_language'   => (string) $review->language,
			'review_date'       => static::formatDate(!empty($review->update_date) ? $review->update_date : $review->submit_date),
			'reviewer_name'     => (int) $user->id ? (string) $user->name : (string) $review->name,
			'reviewer_username' => (int) $user->id ? (string) $user->username : Text::_('FLEXI_NF_BY_GUEST'),
			'reviewer_email'    => (string) $review->email,
			'item_title'        => (string) $item->title,
			'item_id'           => (string) (int) $item->id,
			'item_url'          => static::getItemUrl($item),
			'review_url_be'     => Uri::root() . 'administrator/index.php?option=com_flexicontent&task=review.edit&view=review&id=' . (int) $review->id,
			'reviews_url_be'    => Uri::root() . 'administrator/index.php?option=com_flexicontent&view=reviews',
			'notify_text'       => $notify_text !== '' ? Text::_($notify_text) : '',
		);
	}


	/**
	 * Get the raw context used to evaluate the {if ...} blocks of the templates.
	 *
	 * @param   object  $review  The review
	 * @param   object  $item    The reviewed item
	 * @param   object  $user    The user who saved the review
	 * @param   int     $stars   Number of stars of the review form
	 *
	 * @return  array
	 */
	public static function getConditionContext($review, $item, $user, $stars)
	{
		$stars   = max(1, (int) $stars);
		$percent = (int) $review->average_rating;

		return array(
			'catid'     => (int) $item->catid,
			'lang'      => FlexicontentHelperNotificationMail::getLanguage((string) $item->language),
			'type_id'   => (int) ($item->type_id ?? 0),
			'item_id'   => (int) $item->id,
			'author_id' => (int) ($item->created_by ?? 0),
			'editor_id' => (int) $user->id,
			'rating'    => (int) round($percent * $stars / 100),
			'approved'  => (int) $review->approved === 1 ? 1 : 0,
			'guest'     => (int) $user->id ? 0 : 1,
		);
	}


	/**
	 * Send the notification about a review that a visitor saved.
	 *
	 * It never fails the saving of the review: an error is logged and false is returned.
	 *
	 * @param   object       $review    The review that was saved
	 * @param   object       $item      The reviewed item
	 * @param   object       $user      The user who saved the review
	 * @param   bool         $isUpdate  True when the author edited a review that had a text already
	 * @param   int          $stars     Number of stars of the review form
	 * @param   object|null  $params    Component parameters, the options of the component when empty
	 *
	 * @return  bool|null  True when sent, false when sending failed, null when no email is due
	 */
	public static function notify($review, $item, $user, $isUpdate, $stars, $params = null)
	{
		try
		{
			$params = $params ?: ComponentHelper::getParams('com_flexicontent');

			if (!static::shouldNotify($params, $isUpdate, (int) $review->approved === 1))
			{
				return null;
			}

			if (!FlexicontentHelperNotificationMail::isAvailable())
			{
				return null;
			}

			$recipients = static::getRecipients($params);

			if (!$recipients)
			{
				return null;
			}

			// The subject and the text of the default templates are language keys of the backend language files
			$lang = Factory::getApplication()->getLanguage();
			$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', true);
			$lang->load('com_flexicontent', JPATH_ADMINISTRATOR, null, true);

			$result = FlexicontentHelperNotificationMail::send(
				static::getType($isUpdate),
				$recipients,
				static::getData($review, $item, $user, $stars, $params),
				(string) $item->language,
				(bool) $params->get('rv_nf_send_as_bcc', 1),
				static::getConditionContext($review, $item, $user, $stars)
			);

			if ($result === false)
			{
				Log::add('FLEXIcontent review notification was not sent (review ' . (int) $review->id . ')', Log::WARNING, 'com_flexicontent');
			}

			return $result;
		}
		catch (\Throwable $e)
		{
			Log::add('FLEXIcontent review notification failed: ' . $e->getMessage(), Log::WARNING, 'com_flexicontent');

			return false;
		}
	}
}
