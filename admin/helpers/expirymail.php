<?php
/**
 * @package FLEXIcontent
 * @copyright (C) 2009 Emmanuel Danan, FLEXIcontent team
 * @license GNU/GPL v2
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\Database\DatabaseInterface;

final class FlexicontentExpiryMail
{
	private const OWNER = 1;
	private const GROUPS = 2;

	/** Called via the system plugin's 15-minute cache on HTML requests. */
	public static function dispatch($params)
	{
		if (!$params->get('expiration_notifications', 0))
		{
			return false;
		}

		$days = array_filter(array_map('trim', explode(',', $params->get('expiration_notify_days', '30,15,7,2,0,-1'))),
			static function ($value) { return preg_match('/^-?\d+$/D', $value); });
		$groups = array_filter(array_map('intval', (array) $params->get('expiration_notify_groups', [])));
		$owner = (bool) $params->get('expiration_notify_owner', 1);
		if (!$days || (!$owner && !$groups))
		{
			return false;
		}

		$db = Factory::getContainer()->get(DatabaseInterface::class);
		// The site and administrator have separate caches. Only one request may send at a time.
		$lock = $db->quote('fc_expiry_' . md5(Factory::getApplication()->get('db') . $db->getPrefix()));
		if (!$db->setQuery('SELECT GET_LOCK(' . $lock . ', 0)')->loadResult())
		{
			return false;
		}

		try
		{
			$emails = $groups ? $db->setQuery('SELECT DISTINCT u.email FROM #__users AS u'
				. ' INNER JOIN #__user_usergroup_map AS m ON m.user_id = u.id'
				. ' WHERE u.block = 0 AND u.email <> ' . $db->quote('')
				. ' AND m.group_id IN (' . implode(',', $groups) . ')')->loadColumn() : [];

			foreach (array_unique(array_map('intval', $days)) as $day)
			{
				self::notify($db, $params, $day, $owner, $emails);
			}
		}
		finally
		{
			$db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->loadResult();
		}

		return true;
	}

	private static function notify($db, $params, $day, $owner, $emails)
	{
		// Joomla stores publication dates in UTC. Day zero begins at the expiry instant.
		$join = ' ON %1$s.item_id = i.id AND %1$s.publish_down = i.publish_down AND %1$s.notify_days = ' . $day;
		$items = $db->setQuery('SELECT i.id, i.title, i.publish_down, u.email, o.item_id AS owner_sent, g.item_id AS group_sent'
			. ' FROM #__content AS i INNER JOIN #__flexicontent_items_ext AS e ON e.item_id = i.id'
			. ' LEFT JOIN #__users AS u ON u.id = i.created_by AND u.block = 0'
			. ' LEFT JOIN #__flexicontent_expiry_mail AS o' . sprintf($join, 'o') . ' AND o.audience = ' . self::OWNER
			. ' LEFT JOIN #__flexicontent_expiry_mail AS g' . sprintf($join, 'g') . ' AND g.audience = ' . self::GROUPS
			. ' WHERE i.state IN (1,-5) AND i.publish_down > DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . ($day - 1) . ' DAY)'
			. ' AND i.publish_down <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . $day . ' DAY)'
			. ' AND (o.item_id IS NULL OR g.item_id IS NULL)')->loadObjectList();

		if (!$items)
		{
			return;
		}

		Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR);
		$subject = $day === 0 ? Text::_('FLEXI_EXPIRY_NOW')
			: Text::sprintf($day > 0 ? 'FLEXI_EXPIRY_BEFORE' : 'FLEXI_EXPIRY_AFTER', abs($day));
		$digest = [];
		foreach ($items as $item)
		{
			$line = '#' . $item->id . ' ' . $item->title . ' (' . $item->publish_down . ' UTC)';
			if ($owner && $item->email && !$item->owner_sent && self::send($params, [$item->email], $subject, $line))
			{
				self::record($db, $item, $day, self::OWNER);
			}
			if ($emails && !$item->group_sent)
			{
				$digest[$item->id] = $line;
			}
		}

		if ($digest && self::send($params, $emails, $subject, implode("\n", $digest)))
		{
			foreach ($items as $item)
			{
				if (isset($digest[$item->id]))
				{
					self::record($db, $item, $day, self::GROUPS);
				}
			}
		}
	}

	private static function record($db, $item, $day, $audience)
	{
		// A new publish_down on a republished item is eligible for another notification.
		$db->setQuery('REPLACE INTO #__flexicontent_expiry_mail (item_id, publish_down, notify_days, audience)'
			. ' VALUES (' . (int) $item->id . ', ' . $db->quote($item->publish_down) . ', ' . $day . ', ' . $audience . ')')->execute();
	}

	private static function send($params, $emails, $subject, $body)
	{
		try
		{
			$mail = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
			$bcc = count($emails) > 1 && $params->get('expiration_send_as_bcc', 1);
			if ($bcc)
			{
				$to = $params->get('expiration_main_recipient') ?: Factory::getApplication()->get('mailfrom');
				$mail->addRecipient($to);
				$emails = array_diff($emails, [$to]);
			}

			foreach ($emails as $email)
			{
				$bcc ? $mail->addBcc($email) : $mail->addRecipient($email);
			}
			$mail->setSubject($subject);
			$mail->setBody($body);

			return $mail->send() === true;
		}
		catch (\Throwable $e)
		{
			Log::add($e->getMessage(), Log::WARNING, 'com_flexicontent.expiry');
			return false;
		}
	}
}
