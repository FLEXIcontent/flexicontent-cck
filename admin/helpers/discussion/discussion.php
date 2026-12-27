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
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

require_once __DIR__ . '/bbcode.php';
require_once __DIR__ . '/translations.php';
require_once __DIR__ . '/subscriptions.php';

/**
 * Comments and questions of the 'discussion' field: permissions, queries, votes and saving.
 *
 * Every comment belongs to a field, so one item can have a comments field and a questions field. A top level comment
 * starts a thread, replies have a parent. In the questions mode the questions are the top level comments, and the
 * answers are their replies (one level): the answers of the item owner are 'official', displayed first with a badge.
 */
class FlexicontentDiscussion
{
	const MODE_COMMENTS  = 'comments';
	const MODE_QUESTIONS = 'questions';

	/** Most reply levels of the comments mode */
	const MAX_LEVELS = 5;

	/** The most comments of guests from one internet connection in 15 minutes */
	const GUEST_POSTS = 30;

	/** Whose links to other sites are clickable: everyone, logged users, moderators and official authors, nobody */
	const LINKS = array('all', 'registered', 'trusted', 'none');

	/** The reactions that a field can offer (their icons are in images/reactions/<icon set>/ of the plugin) */
	const REACTIONS = array('like', 'love', 'haha', 'wow', 'sad', 'angry', 'fire', 'clap', 'think');

	/** The reactions offered when none is selected: no thumbs up, the like button is next to them */
	const REACTIONS_DEFAULT = array('love', 'haha', 'wow', 'sad', 'fire', 'clap');

	/**
	 * The icon sets of the reactions: folder of images/reactions => file extension. 'system': the emoji of the
	 * device of the visitor (characters, no file), 'hc': monochrome icons drawn in the color of the text
	 */
	const REACTION_ICON_SETS = array('flat' => 'svg', 'color' => 'svg', '3d' => 'png', 'noto' => 'svg', 'hc' => 'svg', 'system' => '');

	/** The emoji characters of the reactions (icon set 'system') */
	const REACTION_CHARS = array(
		'like' => "\u{1F44D}", 'love' => "\u{2764}\u{FE0F}", 'haha' => "\u{1F602}", 'wow' => "\u{1F62E}", 'sad' => "\u{1F622}",
		'angry' => "\u{1F621}", 'fire' => "\u{1F525}", 'clap' => "\u{1F44F}", 'think' => "\u{1F914}",
	);

	/** Reaction names of other extensions (imported reactions) */
	const REACTION_ALIASES = array(
		'heart' => 'love', 'laugh' => 'haha', 'lol' => 'haha', 'funny' => 'haha', 'joy' => 'haha',
		'surprised' => 'wow', 'surprise' => 'wow', 'cry' => 'sad', 'mad' => 'angry', 'thinking' => 'think',
		'thumbsup' => 'like', 'thumbs_up' => 'like', 'clapping' => 'clap', 'applause' => 'clap',
	);


	/**
	 * Get a published discussion field with the configuration of the type of an item
	 *
	 * @param   int     $field_id   The field
	 * @param   object  $item       The item (type_id)
	 *
	 * @return  object|null
	 */
	public static function loadField($field_id, $item)
	{
		$db    = static::db();
		$field = $db->setQuery(
			$db->getQuery(true)
				->select('*')
				->from('#__flexicontent_fields')
				->where('id = ' . (int) $field_id)
				->where('field_type = ' . $db->quote('discussion'))
				->where('published = 1')
		)->loadObject();

		if (!$field)
		{
			return null;
		}

		FlexicontentFields::loadFieldConfig($field, $item);

		return $field;
	}


	/**
	 * Get an item with the properties used by the discussions
	 *
	 * @param   int  $item_id  The item
	 *
	 * @return  object|null  id, title, alias, catid, created_by, language, type_id
	 */
	public static function loadItem($item_id)
	{
		$db = static::db();

		return $db->setQuery(
			$db->getQuery(true)
				->select('c.id, c.title, c.alias, c.catid, c.created_by, c.language, c.state, ie.type_id')
				->from('#__content AS c')
				->join('INNER', '#__flexicontent_items_ext AS ie ON ie.item_id = c.id')
				->where('c.id = ' . (int) $item_id)
		)->loadObject() ?: null;
	}


	public static function mode($field)
	{
		return $field->parameters->get('dc_mode', self::MODE_COMMENTS) === self::MODE_QUESTIONS
			? self::MODE_QUESTIONS
			: self::MODE_COMMENTS;
	}


	/**
	 * Deepest level of the replies: the questions mode has one level (the answers)
	 */
	public static function maxDepth($field)
	{
		if (static::mode($field) === self::MODE_QUESTIONS)
		{
			return 1;
		}

		return max(0, min(self::MAX_LEVELS, (int) $field->parameters->get('dc_reply_levels', 2)));
	}


	/**
	 * Can the user write a new comment / question, or a reply / answer
	 */
	public static function canPost($field, $user)
	{
		switch ((int) $field->parameters->get('dc_submit_by', 2))
		{
			case 1:
				return true;
			case 2:
				return (bool) $user->id;
			case 3:
				return in_array((int) $field->parameters->get('dc_submit_access', 1), $user->getAuthorisedViewLevels());
			default:
				return false;
		}
	}


	/**
	 * Likes: 0 disabled, 1 logged users, 2 anyone (guests are identified by their IP address)
	 */
	public static function canVote($field, $user)
	{
		$mode = (int) $field->parameters->get('dc_likes', 1);

		return $mode === 2 || ($mode === 1 && $user->id);
	}


	/**
	 * Can the user approve / trash the comments of an item
	 */
	public static function isModerator($item_id, $user)
	{
		return $user->id && $user->authorise('core.edit.state', 'com_content.article.' . (int) $item_id);
	}


	/**
	 * Is the user an 'official' author of answers for an item: the owner (author) of the item,
	 * or a member of the configured groups (e.g. the managers of a shop)
	 */
	public static function isOfficial($field, $item, $user)
	{
		if (!$user->id)
		{
			return false;
		}

		if ((int) $user->id === (int) ($item->created_by ?? 0))
		{
			return true;
		}

		$groups = array_map('intval', (array) $field->parameters->get('dc_official_groups', array()));

		return (bool) array_intersect(array_filter($groups), array_map('intval', $user->getAuthorisedGroups()));
	}


	/**
	 * The label of the badge of the official answers, e.g. 'Seller' or 'Author'
	 */
	public static function officialLabel($field)
	{
		$label = trim((string) $field->parameters->get('dc_official_label', ''));

		return $label !== '' ? Text::_($label) : Text::_('FLEXI_DC_BADGE_AUTHOR');
	}


	/**
	 * The setting of the field: whose links to other sites are clickable
	 */
	public static function linksMode($field)
	{
		$mode = (string) $field->parameters->get('dc_links', 'registered');

		return in_array($mode, self::LINKS, true) ? $mode : 'registered';
	}


	/**
	 * What a moderator has decided about the links of a comment
	 *
	 * @return  bool|null  null: nothing, the setting of the field applies
	 */
	public static function linksChoice($comment)
	{
		$attribs = json_decode((string) ($comment->attribs ?? ''), true);

		return isset($attribs['links']) ? (bool) $attribs['links'] : null;
	}


	/**
	 * Are the links of a comment clickable
	 *
	 * @param   object  $field    The field
	 * @param   object  $comment  The comment (user_id, content_id, is_official, attribs)
	 */
	public static function linksAllowed($field, $comment)
	{
		$choice = static::linksChoice($comment);

		if ($choice !== null)
		{
			return $choice;
		}

		$user_id = (int) ($comment->user_id ?? 0);

		switch (static::linksMode($field))
		{
			case 'all':
				return true;
			case 'none':
				return false;
			case 'trusted':
				return $user_id && ((int) ($comment->is_official ?? 0) === 1 || static::isModeratorId((int) $comment->content_id, $user_id));
			default:
				return $user_id > 0;
		}
	}


	/**
	 * Is the user with this id a moderator of an item, kept for the other comments of the user in the page
	 */
	protected static function isModeratorId($item_id, $user_id)
	{
		static $cache = array();

		$key = $user_id . ':' . $item_id;

		if (!isset($cache[$key]))
		{
			$user = Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($user_id);

			$cache[$key] = (bool) static::isModerator($item_id, $user);
		}

		return $cache[$key];
	}


	/**
	 * Store the decision about the links of a comment, null: the setting of the field applies again
	 */
	public static function setLinks($comment_id, $allow)
	{
		$db      = static::db();
		$stored  = (string) $db->setQuery('SELECT attribs FROM #__flexicontent_comments WHERE id = ' . (int) $comment_id)->loadResult();
		$attribs = json_decode($stored, true);
		$attribs = is_array($attribs) ? $attribs : array();

		if ($allow === null)
		{
			if (!isset($attribs['links']))
			{
				return;
			}

			unset($attribs['links']);
		}
		else
		{
			$attribs['links'] = $allow ? 1 : 0;
		}

		$db->setQuery(
			'UPDATE #__flexicontent_comments SET attribs = ' . $db->quote($attribs ? json_encode($attribs) : '')
			. ' WHERE id = ' . (int) $comment_id
		)->execute();
	}


	/**
	 * Are the comments shared by the language versions of an item and translated
	 */
	public static function multilang($field)
	{
		return (bool) (int) $field->parameters->get('dc_multilang', 0);
	}


	/**
	 * The language the displayed comments must be readable in: the language of the page, if the comments of
	 * other languages without translation are hidden, otherwise empty (comments of every language are displayed)
	 */
	public static function readableLanguage($field, $language)
	{
		return static::multilang($field) && !(int) $field->parameters->get('dc_show_untranslated', 0)
			? (string) $language
			: '';
	}


	/**
	 * Language versions of items that share their comments (associated items), the same as for the reviews
	 *
	 * @param   array   $item_ids   The items
	 * @param   object  $field      The field
	 *
	 * @return  array   item id => array(content id => language tag), the item itself first
	 */
	public static function itemGroups($item_ids, $field)
	{
		// The association lookup of the reviews, with its cache: it is used when the reviews are multilingual
		$like_reviews = (object) array('parameters' => new Registry(array(
			'allow_reviews'     => 1,
			'reviews_multilang' => static::multilang($field) ? 1 : 0,
		)));

		return flexicontent_html::getReviewItemGroups($item_ids, $like_reviews);
	}


	/**
	 * Language of the page, for an item for all languages: the language of the visitor
	 */
	public static function pageLanguage($item)
	{
		return !empty($item->language) && $item->language !== '*'
			? (string) $item->language
			: Factory::getApplication()->getLanguage()->getTag();
	}


	/**
	 * Language of a new comment: the language of the item, if the item is for all languages the language of the visitor
	 */
	public static function originalLanguage($item)
	{
		return static::pageLanguage($item);
	}


	/**
	 * SQL conditions of the comments that the current user can see
	 *
	 * @param   object  $db         The database
	 * @param   int     $field_id   The field
	 * @param   array   $item_ids   The items whose comments are displayed
	 * @param   string  $readable   Only the comments readable in this language, see readableLanguage()
	 *
	 * @return  array
	 */
	public static function visibleWhere($db, $field_id, $item_ids, $readable = '')
	{
		$user      = Factory::getApplication()->getIdentity();
		$uid       = (int) $user->id;
		$item_ids  = array_values(array_unique(array_map('intval', (array) $item_ids)));
		$visible   = array('c.approved = 1');
		$moderated = array();

		if ($uid)
		{
			$visible[] = 'c.user_id = ' . $uid;

			foreach ($item_ids as $_id)
			{
				if (static::isModerator($_id, $user))
				{
					$moderated[] = $_id;
				}
			}

			if ($moderated)
			{
				$visible[] = 'c.content_id IN (' . implode(',', $moderated) . ')';
			}
		}

		$where = array(
			'c.field_id = ' . (int) $field_id,
			'c.state = 1',
			'c.content_id IN (' . ($item_ids ? implode(',', $item_ids) : '0') . ')',
			'(' . implode(' OR ', $visible) . ')',
		);

		if ((string) $readable !== '')
		{
			$like = $db->quote(explode('-', $readable)[0] . '-%');

			// Written in the language, a comment without language has the language of its item
			$conds = array(
				'c.language LIKE ' . $like,
				'(c.language = ' . $db->quote('') . ' AND c.content_id IN (SELECT ct.id FROM #__content AS ct'
					. ' WHERE ct.language = ' . $db->quote('*') . ' OR ct.language LIKE ' . $like . '))',
			);

			$translated = FlexicontentCommentTranslations::getTranslatedIds($field_id, $item_ids, $readable);

			if ($translated)
			{
				$conds[] = 'c.id IN (' . implode(',', $translated) . ')';
			}

			if ($uid)
			{
				$conds[] = 'c.user_id = ' . $uid;
			}

			if ($moderated)
			{
				$conds[] = '(c.approved = 0 AND c.content_id IN (' . implode(',', $moderated) . '))';
			}

			$where[] = '(' . implode(' OR ', $conds) . ')';
		}

		return $where;
	}


	/**
	 * Number of displayed comments (threads and replies) of items, with one query for all the items of a page. The visible
	 * replies of a comment that is not visible are not displayed: the comments are read only where some are hidden
	 *
	 * @param   object  $field      The field
	 * @param   array   $item_ids   The items
	 * @param   string  $language   The language of the page
	 *
	 * @return  array   item id => number of comments
	 */
	public static function counts($field, $item_ids, $language = '')
	{
		static $cache = array();

		$item_ids = array_values(array_unique(array_filter(array_map('intval', (array) $item_ids))));
		$groups   = static::itemGroups($item_ids, $field);
		$all_ids  = $item_ids;

		foreach ($groups as $group)
		{
			$all_ids = array_merge($all_ids, array_keys($group));
		}

		$all_ids  = array_values(array_unique($all_ids));
		$readable = static::readableLanguage($field, $language);
		$key      = (int) $field->id . '|' . $readable;
		$missing  = array_values(array_diff($all_ids, array_keys($cache[$key] ?? array())));

		if ($missing)
		{
			$db    = static::db();
			$query = $db->getQuery(true)
				->select('c.content_id, COUNT(*) AS all_comments')
				->select('SUM(CASE WHEN ' . implode(' AND ', static::visibleWhere($db, (int) $field->id, $missing, $readable)) . ' THEN 1 ELSE 0 END) AS total')
				->from('#__flexicontent_comments AS c')
				->where('c.field_id = ' . (int) $field->id)
				->where('c.content_id IN (' . implode(',', $missing) . ')')
				->group('c.content_id');

			$found   = array_fill_keys($missing, 0);
			$partial = array();

			foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
			{
				$found[(int) $row->content_id] = (int) $row->total;

				if ((int) $row->total && (int) $row->total < (int) $row->all_comments)
				{
					$partial[] = (int) $row->content_id;
				}
			}

			$found = ($partial ? static::displayedCounts($field, $partial, $readable) : array()) + $found;

			foreach ($missing as $_id)
			{
				$cache[$key][$_id] = $found[$_id];
			}
		}

		$totals = array();

		foreach ($item_ids as $_id)
		{
			$totals[$_id] = array_sum(array_intersect_key($cache[$key] ?? array(), $groups[$_id] ?? array($_id => '')));
		}

		return $totals;
	}


	/**
	 * Number of the visible comments of items whose parents are all visible too
	 *
	 * @return  array   item id => number of comments
	 */
	protected static function displayedCounts($field, array $item_ids, $readable)
	{
		$db     = static::db();
		$counts = array_fill_keys($item_ids, 0);
		$rows   = array();
		$shown  = array(0 => true);

		$query = $db->getQuery(true)
			->select('c.id, c.parent_id, c.content_id')
			->from('#__flexicontent_comments AS c')
			->where(static::visibleWhere($db, (int) $field->id, $item_ids, $readable));

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
		{
			$rows[(int) $row->id] = $row;
		}

		foreach ($rows as $id => $row)
		{
			// Up to a comment that is decided already. The comments on the way are not displayed until the top is reached
			$path = array();

			while (!isset($shown[$id]))
			{
				$shown[$id] = false;
				$path[]     = $id;
				$id         = isset($rows[$id]) ? (int) $rows[$id]->parent_id : $id;
			}

			foreach ($path as $_id)
			{
				$shown[$_id] = $shown[$id];
			}

			$counts[(int) $row->content_id] += $shown[(int) $row->id] ? 1 : 0;
		}

		return $counts;
	}


	/**
	 * SQL order of the threads: newest, oldest or popular (likes minus dislikes), empty: the default of the field
	 */
	public static function sortOrder($field, $sort)
	{
		$sort = in_array($sort, array('newest', 'oldest', 'popular'), true)
			? $sort
			: (string) $field->parameters->get('dc_sort', 'newest');

		switch ($sort)
		{
			case 'oldest':
				return 'c.submit_date ASC, c.id ASC';
			case 'popular':
				return '(c.likes - c.dislikes) DESC, c.submit_date DESC, c.id DESC';
			default:
				return 'c.submit_date DESC, c.id DESC';
		}
	}


	/**
	 * Get a page of the threads (top level comments / questions) of an item
	 *
	 * @param   object  $field      The field
	 * @param   array   $item_ids   The item and the items that share its comments, the item first
	 * @param   int     $offset     Threads to skip
	 * @param   int     $limit      Threads to return
	 * @param   string  $sort       newest, oldest or popular, empty: the default of the field
	 * @param   string  $readable   See readableLanguage()
	 *
	 * @return  array   The comments
	 */
	public static function getThreads($field, $item_ids, $offset, $limit, $sort = '', $readable = '')
	{
		$db    = static::db();
		$query = static::baseQuery($db)
			->where(static::visibleWhere($db, (int) $field->id, $item_ids, $readable))
			->where('c.parent_id = 0')
			->order(static::sortOrder($field, $sort));

		return $db->setQuery($query, max(0, (int) $offset), max(1, (int) $limit))->loadObjectList() ?: array();
	}


	/**
	 * Get the next threads for a page that has some already. The page tells which ones: a position in the list is not enough,
	 * it moves when anybody writes or removes a thread, or votes
	 *
	 * @param   object  $field      The field
	 * @param   array   $item_ids   The item and the items that share its comments, the item first
	 * @param   array   $known      The ids of the threads in the page
	 * @param   int     $limit      Threads to return
	 * @param   string  $sort       newest, oldest or popular, empty: the default of the field
	 * @param   string  $readable   See readableLanguage()
	 * @param   bool    $more       Gets if there are others after these
	 *
	 * @return  array   The comments
	 */
	public static function getNextThreads($field, $item_ids, array $known, $limit, $sort, $readable, &$more = false)
	{
		$db    = static::db();
		$order = static::sortOrder($field, $sort);
		$ids   = array_map('intval', $db->setQuery($db->getQuery(true)
			->select('c.id')
			->from('#__flexicontent_comments AS c')
			->where(static::visibleWhere($db, (int) $field->id, $item_ids, $readable))
			->where('c.parent_id = 0')
			->order($order))->loadColumn() ?: array());

		// The newest first: the ones above the first thread of the page were written after it was opened, they do not belong below it
		if ($order === static::sortOrder($field, 'newest'))
		{
			$first = array_key_first(array_intersect($ids, $known));
			$ids   = $first ? array_slice($ids, $first) : $ids;
		}

		$ids  = array_values(array_diff($ids, $known));
		$more = count($ids) > $limit;
		$ids  = array_slice($ids, 0, max(1, (int) $limit));

		return $ids ? $db->setQuery(static::baseQuery($db)->where('c.id IN (' . implode(',', $ids) . ')')->order($order))->loadObjectList() ?: array() : array();
	}


	/**
	 * Get the visible replies / answers of threads
	 *
	 * @param   object  $field       The field
	 * @param   array   $item_ids    The items
	 * @param   array   $thread_ids  The threads
	 * @param   string  $readable    See readableLanguage()
	 *
	 * @return  array   thread id => replies, oldest first (official answers first in the questions mode)
	 */
	public static function getReplies($field, $item_ids, $thread_ids, $readable = '')
	{
		$thread_ids = array_values(array_unique(array_filter(array_map('intval', (array) $thread_ids))));
		$replies    = array();

		if (!$thread_ids)
		{
			return $replies;
		}

		$db    = static::db();
		$order = static::mode($field) === self::MODE_QUESTIONS
			? 'c.is_official DESC, (c.likes - c.dislikes) DESC, c.submit_date ASC, c.id ASC'
			: 'c.submit_date ASC, c.id ASC';

		$query = static::baseQuery($db)
			->where(static::visibleWhere($db, (int) $field->id, $item_ids, $readable))
			->where('c.parent_id > 0')
			->where('c.thread_id IN (' . implode(',', $thread_ids) . ')')
			->order($order);

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $reply)
		{
			$replies[(int) $reply->thread_id][] = $reply;
		}

		return $replies;
	}


	/**
	 * Get a comment with its author name
	 */
	public static function getComment($id)
	{
		$db = static::db();

		return $db->setQuery(static::baseQuery($db)->where('c.id = ' . (int) $id))->loadObject() ?: null;
	}


	protected static function baseQuery($db)
	{
		return $db->getQuery(true)
			->select('c.*')
			->select('CASE WHEN u.id IS NOT NULL THEN u.name ELSE c.name END AS author_name')
			->from('#__flexicontent_comments AS c')
			->join('LEFT', '#__users AS u ON u.id = c.user_id');
	}


	/**
	 * Identify a voter: logged users by user id, guests by IP address
	 *
	 * @return  array   array(user id, ip), the ip is empty for logged users
	 */
	public static function voterKey()
	{
		$uid = (int) Factory::getApplication()->getIdentity()->id;

		return array($uid, $uid ? '' : substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 50));
	}


	/**
	 * Get the votes of the current user (or guest IP) for comments
	 *
	 * @return  array   comment id => 1 (like) or -1 (dislike)
	 */
	public static function myVotes($comment_ids)
	{
		$comment_ids = array_values(array_unique(array_filter(array_map('intval', (array) $comment_ids))));

		list($uid, $ip) = static::voterKey();

		if (!$comment_ids || (!$uid && $ip === ''))
		{
			return array();
		}

		$db    = static::db();
		$query = $db->getQuery(true)
			->select('comment_id, vote')
			->from('#__flexicontent_comments_votes')
			->where('comment_id IN (' . implode(',', $comment_ids) . ')')
			->where('user_id = ' . $uid)
			->where('ip = ' . $db->quote($ip));

		return array_map('intval', $db->setQuery($query)->loadAssocList('comment_id', 'vote') ?: array());
	}


	/**
	 * Like or dislike a comment, the same vote again removes it, the other vote replaces it
	 *
	 * @param   int  $comment_id  The comment
	 * @param   int  $vote        1: like, -1: dislike
	 *
	 * @return  array  likes, dislikes, my (the vote of the user now, 0: none)
	 */
	public static function vote($comment_id, $vote)
	{
		$comment_id = (int) $comment_id;
		$vote       = (int) $vote > 0 ? 1 : -1;
		$db         = static::db();

		list($uid, $ip) = static::voterKey();

		$old = static::myVotes(array($comment_id))[$comment_id] ?? 0;

		$db->setQuery(
			$db->getQuery(true)
				->delete('#__flexicontent_comments_votes')
				->where('comment_id = ' . $comment_id)
				->where('user_id = ' . $uid)
				->where('ip = ' . $db->quote($ip))
		)->execute();

		$my = $old === $vote ? 0 : $vote;

		if ($my)
		{
			// insertObject() takes the row by reference: a variable, not an expression
			$row = (object) array(
				'comment_id' => $comment_id,
				'user_id'    => $uid,
				'ip'         => $ip,
				'vote'       => $my,
				'vote_date'  => Factory::getDate()->toSql(),
			);
			$db->insertObject('#__flexicontent_comments_votes', $row);
		}

		// The counters change by the vote of the user (removed, added or replaced): they are not recalculated from the
		// votes, because a counter can have more likes than the stored votes (imported likes of JComment whose voters
		// are unknown, a number edited by an administrator)
		$add_likes    = ($my === 1 ? 1 : 0) - ($old === 1 ? 1 : 0);
		$add_dislikes = ($my === -1 ? 1 : 0) - ($old === -1 ? 1 : 0);

		if ($add_likes || $add_dislikes)
		{
			$db->setQuery(
				'UPDATE #__flexicontent_comments'
				. ' SET likes = GREATEST(0, likes + ' . $add_likes . '), dislikes = GREATEST(0, dislikes + ' . $add_dislikes . ')'
				. ' WHERE id = ' . $comment_id
			)->execute();
		}

		$counts = $db->setQuery('SELECT likes, dislikes FROM #__flexicontent_comments WHERE id = ' . $comment_id)->loadObject();

		$likes    = (int) ($counts->likes ?? 0);
		$dislikes = (int) ($counts->dislikes ?? 0);

		return array('likes' => $likes, 'dislikes' => $dislikes, 'my' => $my);
	}


	/**
	 * Reactions: 0 disabled, 1 logged users, 2 anyone (guests are identified by their IP address)
	 */
	public static function canReact($field, $user)
	{
		$mode = (int) $field->parameters->get('dc_reactions', 1);

		return $mode === 2 || ($mode === 1 && $user->id);
	}


	/**
	 * The reactions offered by a field, in the order of REACTIONS
	 *
	 * @return  array  The reaction names, empty: the reactions are disabled
	 */
	public static function reactionsOf($field)
	{
		if (!(int) $field->parameters->get('dc_reactions', 1))
		{
			return array();
		}

		$set = $field->parameters->get('dc_reactions_set', '');
		$set = is_array($set) ? $set : preg_split('/[\s|,]+/', (string) $set, -1, PREG_SPLIT_NO_EMPTY);
		$set = array_values(array_intersect(self::REACTIONS, $set));

		return $set ?: self::REACTIONS_DEFAULT;
	}


	/**
	 * The icon set of the reactions of a field, unknown: the default one (Fluent Flat)
	 */
	public static function reactionIconSet($field)
	{
		$set = (string) $field->parameters->get('dc_reactions_icons', 'flat');

		return isset(self::REACTION_ICON_SETS[$set]) ? $set : 'flat';
	}


	/**
	 * The address of the icon of a reaction in an icon set, empty for the emoji of the system
	 */
	public static function reactionUrl($set, $name)
	{
		$ext = self::REACTION_ICON_SETS[$set] ?? 'svg';

		return $ext === '' ? '' : Uri::root(true) . '/plugins/flexicontent_fields/discussion/images/reactions/' . rawurlencode((string) $set) . '/' . rawurlencode((string) $name) . '.' . $ext;
	}


	/**
	 * The HTML of the icon of a reaction: an image, a mask in the color of the text (monochrome set)
	 * or the emoji character (system set). Decorative: the label of the reaction is next to it
	 *
	 * @param   string  $set   The icon set
	 * @param   string  $name  The reaction
	 * @param   int     $size  Size in pixels
	 */
	public static function reactionIcon($set, $name, $size = 18)
	{
		$size = (int) $size;

		if ($set === 'system')
		{
			return '<span class="fcdc-emoji fcdc-emoji-char" style="font-size:' . round($size * 0.9) . 'px;width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true">'
				. (self::REACTION_CHARS[$name] ?? '') . '</span>';
		}

		$url = htmlspecialchars(static::reactionUrl($set, $name), ENT_QUOTES, 'UTF-8');

		if ($set === 'hc')
		{
			return '<span class="fcdc-emoji fcdc-emoji-mask" style="width:' . $size . 'px;height:' . $size . 'px;--fcdc-emoji:url(' . $url . ')" aria-hidden="true"></span>';
		}

		return '<img class="fcdc-emoji" src="' . $url . '" width="' . $size . '" height="' . $size . '" alt="" loading="lazy" decoding="async">';
	}


	/**
	 * The reaction of the field for a reaction name of another extension (imported reactions), empty: none
	 */
	public static function reactionName($name)
	{
		$name = strtolower(trim((string) $name));

		if (in_array($name, self::REACTIONS, true))
		{
			return $name;
		}

		return self::REACTION_ALIASES[$name] ?? '';
	}


	/**
	 * The numbers of the reactions of comments: the reactions of the visitors and the imported ones (attribs)
	 *
	 * @param   array  $comments  The comments (id, attribs)
	 *
	 * @return  array  comment id => array(reaction => count), only the reactions with a count
	 */
	public static function reactionCounts(array $comments)
	{
		$counts = array();

		foreach ($comments as $comment)
		{
			$id          = (int) $comment->id;
			$counts[$id] = array();
			$attribs     = json_decode((string) ($comment->attribs ?? ''), true);

			foreach ((array) ($attribs['reactions'] ?? array()) as $name => $count)
			{
				$name = static::reactionName($name);

				if ($name !== '' && (int) $count > 0)
				{
					$counts[$id][$name] = ($counts[$id][$name] ?? 0) + (int) $count;
				}
			}
		}

		if (!$counts)
		{
			return array();
		}

		$db   = static::db();
		$rows = $db->setQuery(
			'SELECT comment_id, reaction, COUNT(*) AS n FROM #__flexicontent_comments_reactions'
			. ' WHERE comment_id IN (' . implode(',', array_keys($counts)) . ') GROUP BY comment_id, reaction'
		)->loadObjectList() ?: array();

		foreach ($rows as $row)
		{
			$id   = (int) ($row->comment_id ?? 0);
			$name = (string) ($row->reaction ?? '');

			if (isset($counts[$id]) && in_array($name, self::REACTIONS, true))
			{
				$counts[$id][$name] = ($counts[$id][$name] ?? 0) + (int) ($row->n ?? 0);
			}
		}

		return $counts;
	}


	/**
	 * The reactions of the current user (or guest IP) to comments
	 *
	 * @return  array  comment id => array of reaction names
	 */
	public static function myReactions($comment_ids)
	{
		$comment_ids = array_values(array_unique(array_filter(array_map('intval', (array) $comment_ids))));

		list($uid, $ip) = static::voterKey();

		if (!$comment_ids || (!$uid && $ip === ''))
		{
			return array();
		}

		$db    = static::db();
		$query = $db->getQuery(true)
			->select('comment_id, reaction')
			->from('#__flexicontent_comments_reactions')
			->where('comment_id IN (' . implode(',', $comment_ids) . ')')
			->where('user_id = ' . $uid)
			->where('ip = ' . $db->quote($ip));

		$mine = array();

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
		{
			$mine[(int) $row->comment_id][] = (string) $row->reaction;
		}

		return $mine;
	}


	/**
	 * Give a reaction to a comment: one reaction per user, like the likes. Another reaction replaces the reaction
	 * of the user, the same reaction again removes it
	 *
	 * @param   object  $comment   The comment (id, attribs)
	 * @param   string  $reaction  One of REACTIONS
	 *
	 * @return  array  counts (reaction => count), my (the reaction of the user now: none or one)
	 */
	public static function react($comment, $reaction)
	{
		$comment_id = (int) $comment->id;
		$db         = static::db();

		list($uid, $ip) = static::voterKey();

		$mine = static::myReactions(array($comment_id))[$comment_id] ?? array();

		// The reaction of the user is removed (also several ones, given when several were allowed)
		if ($mine)
		{
			$db->setQuery(
				$db->getQuery(true)
					->delete('#__flexicontent_comments_reactions')
					->where('comment_id = ' . $comment_id)
					->where('user_id = ' . $uid)
					->where('ip = ' . $db->quote($ip))
			)->execute();
		}

		// The same reaction again: removed, another one: replaces it
		if ($mine === array($reaction))
		{
			$mine = array();
		}
		else
		{
			// insertObject() takes the row by reference: a variable, not an expression
			$row = (object) array(
				'comment_id' => $comment_id,
				'user_id'    => $uid,
				'ip'         => $ip,
				'reaction'   => $reaction,
				'react_date' => Factory::getDate()->toSql(),
			);
			$db->insertObject('#__flexicontent_comments_reactions', $row);

			$mine = array($reaction);
		}

		return array('counts' => static::reactionCounts(array($comment))[$comment_id] ?? array(), 'my' => $mine);
	}


	/**
	 * Maximum length of a comment, 0: no limit
	 */
	public static function maxLength($field)
	{
		return max(0, (int) $field->parameters->get('dc_max_length', 1000));
	}


	/**
	 * Does a new comment of the user need approval: never for moderators and official authors,
	 * otherwise according to the field (0: no, 1: guests only, 2: everybody)
	 */
	public static function needsApproval($field, $item, $user)
	{
		if (static::isModerator($item->id, $user) || static::isOfficial($field, $item, $user))
		{
			return false;
		}

		switch ((int) $field->parameters->get('dc_approval', 1))
		{
			case 0:
				return false;
			case 1:
				return !$user->id;
			default:
				return true;
		}
	}


	/**
	 * A limit for the comments of guests from one internet connection. It is high enough for a conversation, and for the
	 * visitors of an office who share a connection
	 */
	protected static function guestMayPost()
	{
		try
		{
			static::loadSecurity();
			\flexicontent_security::consumeMailAttempt('discussion-post', static::GUEST_POSTS);
		}
		catch (\RuntimeException $e)
		{
			if ((int) $e->getCode() === 429)
			{
				return false;
			}

			// The counter cannot be stored, e.g. the temporary folder is not writable: the comments still work
			Log::add('FLEXIcontent comments of guests are not limited: ' . $e->getMessage(), Log::WARNING, 'com_flexicontent');
		}

		return true;
	}


	/**
	 * A guest ticked the notifications: ask the owner of the email address to confirm them
	 */
	protected static function requestGuestSubscription($field, $item, $content_id, $email)
	{
		$token = FlexicontentDiscussionSubscriptions::request((int) $field->id, (int) $content_id, $email);

		if ($token === '')
		{
			return;
		}

		require_once __DIR__ . '/notifier.php';

		try
		{
			static::loadSecurity();
			\flexicontent_security::consumeMailQuota('discussion-confirm');
			// Counted by address, also when the earlier requests were confirmed, stopped or deleted meanwhile
			\flexicontent_security::consumeAddressQuota('discussion-confirm', $email, FlexicontentDiscussionSubscriptions::MAX_CONFIRMATIONS, 86400);
			$sent = FlexicontentDiscussionNotifier::sendConfirmation($email, $token, $field, $item);
		}
		catch (\Throwable $e)
		{
			Log::add('FLEXIcontent comment subscription was not confirmed by email: ' . $e->getMessage(), Log::WARNING, 'com_flexicontent');
			$sent = false;
		}

		// Without the email nobody can confirm: the visitor can ask again with the next comment
		if (!$sent)
		{
			FlexicontentDiscussionSubscriptions::unsubscribe($token);
		}
	}


	public static function loadSecurity()
	{
		class_exists('flexicontent_security') || require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/security.php';
	}


	/**
	 * Validate and store a new comment, question, reply or answer
	 *
	 * @param   object  $field   The field
	 * @param   object  $item    The item (the one that holds the comments of its language versions)
	 * @param   object  $user    The current user
	 * @param   array   $data    text, parent_id, name, email, subscribe (1: notify the commenter about replies and new comments, 0: stop)
	 * @param   array   $errors  The error messages
	 *
	 * @return  object|null   The stored comment
	 */
	public static function post($field, $item, $user, array $data, array &$errors)
	{
		// A posted text far over any limit is not cleaned as a whole
		$raw  = (string) ($data['text'] ?? '');
		$raw  = function_exists('mb_substr') ? mb_substr($raw, 0, 60000, 'UTF-8') : substr($raw, 0, 60000);
		$text = trim(FlexicontentDiscussionBBCode::clean($raw));
		$text = preg_replace("/\n{3,}/", "\n\n", $text);

		// 100 characters: the limit of dataFilter() counts bytes and can cut a character in half
		$name  = $user->id ? '' : trim((string) flexicontent_html::dataFilter((string) ($data['name'] ?? ''), 0, 'STRING', 0));
		$name  = function_exists('mb_substr') ? mb_substr($name, 0, 100, 'UTF-8') : (preg_match('/^.{0,100}/su', $name, $start) ? $start[0] : '');
		$email = $user->id ? (string) $user->email : (string) flexicontent_html::dataFilter((string) ($data['email'] ?? ''), 255, 'EMAIL', 0);

		if (!static::canPost($field, $user))
		{
			$errors[] = Text::_($user->id ? 'FLEXI_DC_ERR_NOT_AUTHORIZED' : 'FLEXI_DC_ERR_LOGIN_REQUIRED');

			return null;
		}

		if ($text === '')
		{
			$errors[] = Text::_('FLEXI_DC_ERR_TEXT');
		}

		$max    = static::maxLength($field);
		$length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);

		if ($max && $length > $max)
		{
			$errors[] = Text::sprintf('FLEXI_DC_ERR_TOO_LONG', $max);
		}

		if (!$user->id)
		{
			if ($name === '')
			{
				$errors[] = Text::_('FLEXI_DC_ERR_NAME');
			}

			if ((int) $field->parameters->get('dc_guest_email', 1) && !$email)
			{
				$errors[] = Text::_('FLEXI_DC_ERR_EMAIL');
			}

			// The address of an account: its owner must log in to write with it
			if ($email)
			{
				$db = static::db();

				if ((int) $db->setQuery('SELECT id FROM #__users WHERE email = ' . $db->quote($email))->loadResult())
				{
					$errors[] = Text::_('FLEXI_DC_ERR_PLEASE_LOGIN');
				}
			}
		}

		// Notifications to the commenter: a guest needs an email address
		$subscribe = FlexicontentDiscussionSubscriptions::mode($field) && !empty($data['subscribe']);

		if ($subscribe && $email === '')
		{
			$errors[] = Text::_('FLEXI_DC_ERR_SUBSCRIBE_EMAIL');
		}

		// The parent must be a visible comment of the same field and of an item of the same language group
		$parent    = null;
		$parent_id = (int) ($data['parent_id'] ?? 0);
		$group_ids = array_keys(static::itemGroups(array((int) $item->id), $field)[(int) $item->id]);

		if ($parent_id)
		{
			if (static::maxDepth($field) < 1)
			{
				$errors[] = Text::_('FLEXI_DC_ERR_NO_REPLIES');
			}
			else
			{
				$db     = static::db();
				$parent = $db->setQuery(
					$db->getQuery(true)
						->select('c.*')
						->from('#__flexicontent_comments AS c')
						->where(static::visibleWhere($db, (int) $field->id, $group_ids))
						->where('c.id = ' . $parent_id)
				)->loadObject();

				if (!$parent || !(int) $parent->approved)
				{
					$errors[] = Text::_('FLEXI_DC_ERR_PARENT');
				}
			}
		}

		if ($errors)
		{
			return null;
		}

		if (!$user->id && !static::guestMayPost())
		{
			$errors[] = Text::_('FLEXI_DC_ERR_TOO_MANY');

			return null;
		}

		$table = static::table();
		$table->reset();
		$table->id = null;

		$depth = $parent ? min(static::maxDepth($field), (int) $parent->depth + 1) : 0;

		$table->field_id      = (int) $field->id;
		$table->content_id    = $parent ? (int) $parent->content_id : (int) $item->id;
		$table->parent_id     = $parent ? (int) $parent->id : 0;
		$table->thread_id     = $parent ? (int) $parent->thread_id : 0;
		$table->depth         = $depth;
		$table->user_id       = (int) $user->id;
		$table->name          = $name;
		$table->email         = $email;
		$table->title         = '';
		$table->text          = $text;
		$table->language      = static::originalLanguage($item);
		$table->state         = 1;
		$table->approved      = static::needsApproval($field, $item, $user) ? 0 : 1;
		$table->verified      = 1;
		$table->is_official   = static::isOfficial($field, $item, $user) ? 1 : 0;
		$table->likes         = 0;
		$table->dislikes      = 0;
		$table->ip            = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 50);
		$table->submit_date   = Factory::getDate()->toSql();
		$table->import_source = '';
		$table->import_id     = 0;
		$table->check();

		try
		{
			$stored = $table->store();
			$reason = $stored ? '' : (string) $table->getError();
		}
		catch (\Throwable $e)
		{
			$stored = false;
			$reason = $e->getMessage();
		}

		// The message of the database is for the log, not for the visitor
		if (!$stored)
		{
			Log::add('FLEXIcontent comment was not saved: ' . $reason, Log::WARNING, 'com_flexicontent');
			$errors[] = Text::_('FLEXI_DC_ERR_REQUEST');

			return null;
		}

		$comment = static::getComment((int) $table->id);

		// The commenter ticked (or ticked off) the notifications of this content
		if (FlexicontentDiscussionSubscriptions::mode($field) && array_key_exists('subscribe', $data))
		{
			try
			{
				if ($subscribe && !$user->id)
				{
					// The same for every address: the form must not tell if somebody else is already subscribed
					if ($comment) $comment->confirm_email = true;

					static::requestGuestSubscription($field, $item, (int) $table->content_id, $email);
				}
				elseif ($subscribe)
				{
					FlexicontentDiscussionSubscriptions::subscribe((int) $field->id, (int) $table->content_id, (int) $user->id, $email);
				}
				elseif ($user->id)
				{
					FlexicontentDiscussionSubscriptions::unsubscribeUser((int) $field->id, $group_ids, (int) $user->id);
				}
			}
			catch (\Throwable $e)
			{
				Log::add('FLEXIcontent comment subscription failed: ' . $e->getMessage(), Log::WARNING, 'com_flexicontent');
			}
		}

		// Tell the configured recipients, before the translation that may take long (never fails the saving)
		if ($comment)
		{
			static::notify($comment, $field, $item, $user);
		}

		// The subscribers are told about a comment that is published at once (the others when they are approved)
		if ($comment && (int) $comment->approved)
		{
			require_once __DIR__ . '/notifier.php';
			FlexicontentDiscussionNotifier::notifySubscribers($comment, $field, $item);
			static::autoTranslate($field, array((int) $comment->id));
		}

		return $comment;
	}


	/**
	 * Email notification about a new comment (component options: Workflow > Notifications)
	 */
	protected static function notify($comment, $field, $item, $user)
	{
		require_once __DIR__ . '/notifier.php';

		return FlexicontentDiscussionNotifier::notifyComment($comment, $field, $item, $user);
	}


	/**
	 * Approve or trash a comment, allow or disable its links (moderators), a trashed comment takes its replies with it
	 *
	 * @return  bool
	 */
	public static function moderate($field, $comment, $action)
	{
		$db = static::db();

		if ($action === 'approve')
		{
			$db->setQuery('UPDATE #__flexicontent_comments SET approved = 1 WHERE id = ' . (int) $comment->id)->execute();

			if (!(int) $comment->approved)
			{
				static::notifyApproved(array((int) $comment->id));
			}

			static::autoTranslate($field, array((int) $comment->id));

			return true;
		}

		if ($action === 'links_on' || $action === 'links_off')
		{
			static::setLinks((int) $comment->id, $action === 'links_on');

			return true;
		}

		if ($action === 'trash')
		{
			$ids = static::subtreeIds((int) $comment->id);
			$db->setQuery('UPDATE #__flexicontent_comments SET state = -2 WHERE id IN (' . implode(',', $ids) . ')')->execute();

			return true;
		}

		return false;
	}


	/**
	 * Is a comment displayed to everybody who can read the content: it and all the comments above it are published and
	 * approved. The replies of a hidden comment are not displayed
	 */
	public static function isDisplayed($comment)
	{
		$seen = array();

		while ($comment && (int) $comment->state === 1 && (int) $comment->approved === 1)
		{
			$parent_id = (int) $comment->parent_id;

			if (!$parent_id)
			{
				return true;
			}

			if (isset($seen[$parent_id]))
			{
				return false;
			}

			$seen[$parent_id] = 1;
			$comment = static::getComment($parent_id);
		}

		return false;
	}


	/**
	 * Tell the subscribers of the contents about comments that were just approved (a moderator on the site, the
	 * administrator). A comment that is not published and approved is skipped. It never fails the caller.
	 *
	 * @param   array  $ids  The comments
	 */
	public static function notifyApproved(array $ids)
	{
		require_once __DIR__ . '/notifier.php';

		foreach ($ids as $id)
		{
			try
			{
				$comment = static::getComment((int) $id);
				$item    = $comment ? static::loadItem((int) $comment->content_id) : null;
				$field   = $item ? static::loadField((int) $comment->field_id, $item) : null;

				if ($comment && $item && $field && (int) $comment->approved === 1 && (int) $comment->state === 1)
				{
					FlexicontentDiscussionNotifier::notifySubscribers($comment, $field, $item);
				}
			}
			catch (\Throwable $e)
			{
				Log::add('FLEXIcontent comment notification to the subscribers failed: ' . $e->getMessage(), Log::WARNING, 'com_flexicontent');
			}
		}
	}


	/**
	 * The ids of a comment and of all its replies
	 */
	public static function subtreeIds($comment_id)
	{
		$db    = static::db();
		$ids   = array((int) $comment_id);
		$front = array((int) $comment_id);

		while ($front)
		{
			$front = array_map('intval', $db->setQuery(
				'SELECT id FROM #__flexicontent_comments WHERE parent_id IN (' . implode(',', $front) . ')'
			)->loadColumn() ?: array());

			$front = array_values(array_diff($front, $ids));
			$ids   = array_merge($ids, $front);
		}

		return $ids;
	}


	/**
	 * Remove the comments and the subscriptions of items or of fields that are deleted
	 *
	 * @param   string  $column  content_id or field_id
	 * @param   array   $ids     The deleted items or fields
	 */
	public static function deleteOf($column, array $ids)
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

		if (!$ids || !in_array($column, array('content_id', 'field_id'), true))
		{
			return;
		}

		$db       = static::db();
		$where    = ' WHERE ' . $column . ' IN (' . implode(',', $ids) . ')';
		$comments = array_map('intval', $db->setQuery('SELECT id FROM #__flexicontent_comments' . $where)->loadColumn() ?: array());

		foreach (array_chunk($comments, 1000) as $chunk)
		{
			foreach (array('votes', 'reactions', 'translations') as $table)
			{
				$db->setQuery('DELETE FROM #__flexicontent_comments_' . $table . ' WHERE comment_id IN (' . implode(',', $chunk) . ')')->execute();
			}
		}

		$db->setQuery('DELETE FROM #__flexicontent_comments' . $where)->execute();
		$db->setQuery('DELETE FROM #__flexicontent_comments_subscriptions' . $where)->execute();
	}


	/**
	 * Translate published comments automatically, if it is enabled in the field: the missing translations are added
	 * and the outdated machine translations are updated. A failure never stops saving the comment, it is logged
	 *
	 * @return  int  The number of translations made
	 */
	public static function autoTranslate($field, array $ids, array $skip = array())
	{
		$count = 0;

		if (!static::multilang($field) || !(int) $field->parameters->get('dc_auto_translate', 0))
		{
			return $count;
		}

		try
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/translator.php';

			// Messages of a failure, this runs on the frontend
			Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', false);

			$engine = null;
			$tags   = FlexicontentCommentTranslations::publishedLanguages();
			$stored = FlexicontentCommentTranslations::load($ids);

			foreach ($ids as $id)
			{
				$comment = static::getComment($id);

				if (!$comment || (int) $comment->state !== 1 || !(int) $comment->approved)
				{
					continue;
				}

				// Translations that a manager has just deleted are not made again
				$pending = array_diff(static::pendingLanguages($comment, $tags, $stored[(int) $comment->id] ?? array()), $skip);

				if (!$pending)
				{
					continue;
				}

				if (!$engine)
				{
					$engine = FlexicontentTranslator::getEngine();
					@set_time_limit(180);
				}

				static::translateComment($engine, $comment, $pending, $count);
			}
		}
		catch (\Throwable $e)
		{
			try
			{
				Log::add(Text::sprintf('FLEXI_DC_AUTO_TRANSLATE_FAILED', $e->getMessage()), Log::WARNING, 'com_flexicontent');
			}
			catch (\Throwable $ignored)
			{
			}
		}

		return $count;
	}


	/**
	 * The languages a comment needs a translation into: no translation yet, or an outdated machine translation
	 * (an outdated manual translation is replaced only when asked)
	 *
	 * @param   object   $comment    The comment
	 * @param   array    $tags       The wanted languages
	 * @param   array    $stored     The translations of the comment, by language
	 * @param   boolean  $overwrite  Replace the outdated manual translations too
	 *
	 * @return  array
	 */
	public static function pendingLanguages($comment, array $tags, array $stored, $overwrite = false)
	{
		if ((string) $comment->language === '' || trim((string) $comment->text) === '')
		{
			return array();
		}

		$pending = array();

		foreach ($tags as $tag)
		{
			if (FlexicontentCommentTranslations::sameLanguage($comment->language, $tag))
			{
				continue;
			}

			$translation = $stored[$tag] ?? null;
			$status      = FlexicontentCommentTranslations::status($comment, $translation);

			if ($status === FlexicontentCommentTranslations::OK
				|| (!$overwrite && $status === FlexicontentCommentTranslations::OUTDATED && (string) ($translation->engine ?? '') === ''))
			{
				continue;
			}

			$pending[] = $tag;
		}

		return $pending;
	}


	/**
	 * Translate a comment into some languages and store the translations, a failure of the engine is thrown
	 */
	public static function translateComment($engine, $comment, array $tags, &$count = 0)
	{
		foreach ($tags as $tag)
		{
			$translated = $engine->translate(array('text' => (string) $comment->text), $comment->language, $tag, false);

			FlexicontentCommentTranslations::store($comment, $tag, $translated['text'], $engine->serviceName());
			$count++;
		}
	}


	/**
	 * Batch translation of the manager: the comments that have something to translate. Only the comments
	 * of the fields with multilingual comments are translated
	 *
	 * @param   array|null  $ids        The selected comments, null: all the published and approved comments
	 * @param   array       $tags       The wanted languages
	 * @param   boolean     $overwrite  Replace the outdated manual translations too
	 *
	 * @return  array  array(ids of the comments, number of comments skipped because their language is not set)
	 */
	public static function translationQueue($ids, array $tags, $overwrite = false)
	{
		$db    = static::db();
		$query = $db->getQuery(true)
			->select('id, field_id, content_id')
			->from('#__flexicontent_comments')
			->where('state = 1')
			->where('approved = 1')
			->where('CHAR_LENGTH(TRIM(text)) > 0')
			->order('id');

		if ($ids !== null)
		{
			$ids = array_values(array_filter(array_map('intval', (array) $ids)));

			if (!$ids)
			{
				return array(array(), 0);
			}

			$query->where('id IN (' . implode(',', $ids) . ')');
		}

		$rows      = $db->setQuery($query)->loadObjectList() ?: array();
		$fields    = array();
		$queue     = array();
		$no_source = 0;

		foreach (array_chunk($rows, 200) as $chunk)
		{
			$stored = FlexicontentCommentTranslations::load(array_map(function ($row) { return (int) $row->id; }, $chunk));

			foreach ($chunk as $row)
			{
				// Multilingual comments are a setting of the field, it can depend on the type of the item
				$key = (int) $row->field_id . ':' . (int) $row->content_id;

				if (!isset($fields[$key]))
				{
					$item         = static::loadItem((int) $row->content_id);
					$field         = $item ? static::loadField((int) $row->field_id, $item) : null;
					$fields[$key] = $field && static::multilang($field);
				}

				if (!$fields[$key])
				{
					continue;
				}

				$comment = static::getComment((int) $row->id);

				if (!$comment)
				{
					continue;
				}

				if ((string) $comment->language === '')
				{
					$no_source++;
				}
				elseif (static::pendingLanguages($comment, $tags, $stored[(int) $comment->id] ?? array(), $overwrite))
				{
					$queue[] = (int) $comment->id;
				}
			}
		}

		return array($queue, $no_source);
	}


	/**
	 * Get a table instance
	 */
	public static function table()
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_comments.php';

		$db = static::db();
		return new flexicontent_comments($db);
	}


	protected static function db()
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}
}
