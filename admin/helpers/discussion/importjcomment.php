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
use Joomla\Database\DatabaseInterface;

/**
 * Import of the comments of JComment (the extension com_jcomment, table #__jcomment) into a 'discussion' field.
 *
 * The import runs in steps (batch() is called until it is done, then finalize() once) and it can be repeated:
 * the comments already imported are skipped (import_source = 'jcomment', import_id = id in JComment).
 *
 * The replies are linked after all the comments are imported (finalize), because a reply can be older than the
 * comment it answers. JComment keeps the replied comment in 'parent' and, for the comments it imported from
 * JComments, sometimes an old id there: the reply is then linked to the comment in 'thread_id' (in JComment the
 * comment that the reply answers), and if none of them is a comment of the same item, the reply becomes a comment.
 */
class FlexicontentDiscussionImportJcomment
{
	const SOURCE = 'jcomment';

	/**
	 * Comments read from JComment by one step
	 */
	const BATCH = 300;


	/**
	 * Is JComment installed (its table exists)
	 */
	public static function available()
	{
		$db = static::db();

		try
		{
			$tables = $db->getTableList();
		}
		catch (\Throwable $e)
		{
			return false;
		}

		return in_array($db->getPrefix() . 'jcomment', $tables, true);
	}


	/**
	 * Numbers shown before the import: comments of FLEXIcontent items in JComment, and those already imported
	 *
	 * @return  array  total, unpublished, replies, items, imported
	 */
	public static function stats()
	{
		$db = static::db();

		$row = $db->setQuery($db->getQuery(true)
			->select('COUNT(*) AS total, SUM(published = 0) AS unpublished, SUM(parent > 0) AS replies, COUNT(DISTINCT object_id) AS items')
			->from('#__jcomment')
			->where('object_group = ' . $db->quote('com_flexicontent'))
			->where('object_id > 0')
		)->loadObject();

		$imported = (int) $db->setQuery($db->getQuery(true)
			->select('COUNT(*)')
			->from('#__flexicontent_comments')
			->where('import_source = ' . $db->quote(self::SOURCE))
		)->loadResult();

		return array(
			'total'       => (int) ($row->total ?? 0),
			'unpublished' => (int) ($row->unpublished ?? 0),
			'replies'     => (int) ($row->replies ?? 0),
			'items'       => (int) ($row->items ?? 0),
			'imported'    => $imported,
		);
	}


	/**
	 * One step of the import: the next comments of JComment (by id) are added to the field
	 *
	 * @param   object  $field    The field (id, attribs)
	 * @param   int     $after    The last JComment id read by the previous step
	 * @param   array   $options  unpublished (import the unpublished comments as waiting for approval), votes
	 *
	 * @return  array   last, read, imported, skipped (by reason), done
	 */
	public static function batch($field, $after, array $options)
	{
		$db      = static::db();
		$skipped = array('imported' => 0, 'no_item' => 0, 'empty' => 0, 'unpublished' => 0);

		$rows = $db->setQuery($db->getQuery(true)
			->select('*')
			->from('#__jcomment')
			->where('object_group = ' . $db->quote('com_flexicontent'))
			->where('object_id > 0')
			->where('id > ' . (int) $after)
			->order('id ASC')
			->setLimit(self::BATCH)
		)->loadObjectList() ?: array();

		if (!$rows)
		{
			return array('last' => (int) $after, 'read' => 0, 'imported' => 0, 'skipped' => $skipped, 'done' => true);
		}

		$jc_ids   = array_map(function ($row) { return (int) $row->id; }, $rows);
		$item_ids = array_values(array_unique(array_map(function ($row) { return (int) $row->object_id; }, $rows)));
		$user_ids = array_values(array_unique(array_filter(array_map(function ($row) { return (int) $row->userid; }, $rows))));

		// Already imported
		$done = array_flip(array_map('intval', $db->setQuery($db->getQuery(true)
			->select('import_id')
			->from('#__flexicontent_comments')
			->where('import_source = ' . $db->quote(self::SOURCE))
			->where('import_id IN (' . implode(',', $jc_ids) . ')')
		)->loadColumn() ?: array()));

		// The items, and the groups of the authors (answers of the item owner or of the official groups)
		$items = $db->setQuery($db->getQuery(true)
			->select('id, created_by, language')
			->from('#__content')
			->where('id IN (' . implode(',', $item_ids) . ')')
		)->loadObjectList('id') ?: array();

		$groups = array();

		if ($user_ids)
		{
			foreach ($db->setQuery($db->getQuery(true)
				->select('user_id, group_id')
				->from('#__user_usergroup_map')
				->where('user_id IN (' . implode(',', $user_ids) . ')')
			)->loadObjectList() ?: array() as $map)
			{
				$groups[(int) $map->user_id][] = (int) $map->group_id;
			}
		}

		$params   = json_decode((string) ($field->attribs ?? ''), true) ?: array();
		$official = array_filter(array_map('intval', (array) ($params['dc_official_groups'] ?? array())));
		$columns  = array('field_id', 'content_id', 'parent_id', 'thread_id', 'depth', 'user_id', 'name', 'email', 'title', 'text',
			'language', 'state', 'approved', 'verified', 'is_official', 'likes', 'dislikes', 'ip', 'submit_date', 'import_source', 'import_id', 'attribs');
		$values   = array();

		foreach ($rows as $row)
		{
			$item = $items[(int) $row->object_id] ?? null;
			$text = static::convertText((string) $row->comment);

			if (isset($done[(int) $row->id]))
			{
				$skipped['imported']++;
				continue;
			}

			if (!$item)
			{
				$skipped['no_item']++;
				continue;
			}

			if ($text === '')
			{
				$skipped['empty']++;
				continue;
			}

			if (!(int) $row->published && empty($options['unpublished']) && !(int) $row->deleted)
			{
				$skipped['unpublished']++;
				continue;
			}

			$uid         = (int) $row->userid;
			$is_official = $uid && ($uid === (int) $item->created_by || array_intersect($official, $groups[$uid] ?? array()));
			$language    = (string) $row->lang !== '' && $row->lang !== '*' ? (string) $row->lang
				: ((string) $item->language !== '' && $item->language !== '*' ? (string) $item->language : '');

			// The links of JComment are resolved by finalize(), the reactions are kept for the reactions of the field
			$attribs = array('jcomment' => array('parent' => (int) $row->parent, 'thread' => (int) $row->thread_id));
			$reactions = static::reactions($row->reactions_loggedin ?? '', $row->reactions_loggedout ?? '');

			if ($reactions)
			{
				$attribs['reactions'] = $reactions;
			}

			$name = trim((string) $row->name) !== '' ? (string) $row->name : (string) $row->username;
			$date = (string) $row->date !== '' && strpos((string) $row->date, '0000') !== 0 ? (string) $row->date : Factory::getDate()->toSql();

			$values[] = implode(',', array(
				(int) $field->id,
				(int) $item->id,
				0,
				0,
				0,
				$uid,
				$db->quote(mb_substr($name, 0, 255)),
				$db->quote(mb_substr((string) $row->email, 0, 255)),
				$db->quote(mb_substr((string) $row->title, 0, 255)),
				$db->quote($text),
				$db->quote(substr($language, 0, 7)),
				(int) $row->deleted ? -2 : 1,
				(int) $row->published ? 1 : 0,
				1,
				$is_official ? 1 : 0,
				max(0, (int) $row->isgood),
				max(0, (int) $row->ispoor),
				$db->quote(substr((string) $row->ip, 0, 50)),
				$db->quote($date),
				$db->quote(self::SOURCE),
				(int) $row->id,
				$db->quote(json_encode($attribs)),
			));
		}

		if ($values)
		{
			$db->setQuery('INSERT INTO #__flexicontent_comments (' . implode(', ', $columns) . ') VALUES (' . implode('), (', $values) . ')')->execute();

			if (!empty($options['votes']))
			{
				static::importVotes($jc_ids);
			}
		}

		return array(
			'last'     => (int) end($rows)->id,
			'read'     => count($rows),
			'imported' => count($values),
			'skipped'  => $skipped,
			'done'     => count($rows) < self::BATCH,
		);
	}


	/**
	 * Copy the votes of the imported comments (who liked / disliked), the numbers of likes come from the comments
	 */
	protected static function importVotes(array $jc_ids)
	{
		$db = static::db();

		$db->setQuery('INSERT IGNORE INTO #__flexicontent_comments_votes (comment_id, user_id, ip, vote, vote_date)'
			. ' SELECT c.id, v.userid, IF(v.userid > 0, ' . $db->quote('') . ', LEFT(v.ip, 50)), IF(v.value < 0, -1, 1), COALESCE(v.date, c.submit_date)'
			. ' FROM #__jcomment_votes AS v'
			. ' INNER JOIN #__flexicontent_comments AS c ON c.import_source = ' . $db->quote(self::SOURCE) . ' AND c.import_id = v.commentid'
			. ' WHERE v.commentid IN (' . implode(',', array_map('intval', $jc_ids)) . ')'
		)->execute();
	}


	/**
	 * Link the imported replies to the comments they answer, and set their threads and levels. It works on all
	 * the imported comments, so it can be repeated
	 *
	 * @return  array  replies, top (replies that became comments, their comment was not found)
	 */
	public static function finalize()
	{
		$db   = static::db();
		$rows = $db->setQuery($db->getQuery(true)
			->select('id, import_id, content_id, parent_id, thread_id, depth, attribs')
			->from('#__flexicontent_comments')
			->where('import_source = ' . $db->quote(self::SOURCE))
		)->loadObjectList() ?: array();

		$links = array();

		foreach ($rows as $row)
		{
			$attribs = json_decode((string) $row->attribs, true);

			$links[] = array(
				'id'         => (int) $row->id,
				'import_id'  => (int) $row->import_id,
				'content_id' => (int) $row->content_id,
				'jc_parent'  => (int) ($attribs['jcomment']['parent'] ?? 0),
				'jc_thread'  => (int) ($attribs['jcomment']['thread'] ?? 0),
			);
		}

		$tree    = static::resolveTree($links);
		$current = array();
		$replies = 0;
		$top     = 0;

		foreach ($rows as $row)
		{
			$current[(int) $row->id] = array((int) $row->parent_id, (int) $row->thread_id, (int) $row->depth);
		}

		foreach ($links as $link)
		{
			$node = $tree[$link['id']];

			if ($node['parent_id'])
			{
				$replies++;
			}
			elseif ($link['jc_parent'] || $link['jc_thread'])
			{
				$top++;
			}

			if ($current[$link['id']] !== array($node['parent_id'], $node['thread_id'], $node['depth']))
			{
				$db->setQuery('UPDATE #__flexicontent_comments'
					. ' SET parent_id = ' . (int) $node['parent_id'] . ', thread_id = ' . (int) $node['thread_id'] . ', depth = ' . (int) $node['depth']
					. ' WHERE id = ' . (int) $link['id']
				)->execute();
			}
		}

		return array('replies' => $replies, 'top' => $top);
	}


	/**
	 * Remove the imported comments, with their votes and translations (to import again). The replies that were written
	 * on the site after the import stay: a reply to an imported comment becomes a comment, with its own replies
	 *
	 * @return  int  The number of removed comments
	 */
	public static function undo()
	{
		$db  = static::db();
		$ids = array_map('intval', $db->setQuery($db->getQuery(true)
			->select('id')
			->from('#__flexicontent_comments')
			->where('import_source = ' . $db->quote(self::SOURCE))
		)->loadColumn() ?: array());

		static::releaseReplies($db);

		foreach (array_chunk($ids, 1000) as $chunk)
		{
			$list = implode(',', $chunk);
			$db->setQuery('DELETE FROM #__flexicontent_comments_votes WHERE comment_id IN (' . $list . ')')->execute();
			$db->setQuery('DELETE FROM #__flexicontent_comments_reactions WHERE comment_id IN (' . $list . ')')->execute();
			$db->setQuery('DELETE FROM #__flexicontent_comments_translations WHERE comment_id IN (' . $list . ')')->execute();
			$db->setQuery('DELETE FROM #__flexicontent_comments WHERE id IN (' . $list . ')')->execute();
		}

		return count($ids);
	}


	/**
	 * Make comments of the replies that visitors wrote to imported comments, before those are removed
	 */
	protected static function releaseReplies($db)
	{
		$source = $db->quote(self::SOURCE);
		$level  = $db->setQuery('SELECT r.id, r.id AS thread_id FROM #__flexicontent_comments AS r'
			. ' INNER JOIN #__flexicontent_comments AS p ON p.id = r.parent_id'
			. ' WHERE r.import_source <> ' . $source . ' AND p.import_source = ' . $source
		)->loadObjectList() ?: array();
		$depth  = 0;

		// The comments first, then their replies level by level. The number of levels ends a loop of broken data
		while ($level && $depth < 100)
		{
			$threads = array();

			foreach ($level as $row)
			{
				$threads[(int) $row->thread_id][] = (int) $row->id;
			}

			foreach ($threads as $thread_id => $ids)
			{
				$db->setQuery('UPDATE #__flexicontent_comments SET thread_id = ' . $thread_id . ', depth = ' . $depth
					. ($depth ? '' : ', parent_id = 0') . ' WHERE id IN (' . implode(',', $ids) . ')')->execute();
			}

			$level = $db->setQuery('SELECT r.id, p.thread_id FROM #__flexicontent_comments AS r'
				. ' INNER JOIN #__flexicontent_comments AS p ON p.id = r.parent_id'
				. ' WHERE r.import_source <> ' . $source . ' AND r.parent_id IN (' . implode(',', array_merge(...array_values($threads))) . ')'
			)->loadObjectList() ?: array();
			$depth++;
		}
	}


	/**
	 * The text of a JComment comment: JComment stores HTML entities, <br /> and BBCode. The tags that the comments
	 * of the field know ([b] [i] [u] [s] [code] [url]) are kept, quotes become lines that start with '> '
	 *
	 * @param   string  $html  The stored comment
	 *
	 * @return  string
	 */
	public static function convertText($html)
	{
		$text = str_replace(array("\r\n", "\r"), "\n", (string) $html);
		$text = preg_replace('~<br\s*/?>~i', "\n", $text);

		// Quotes: a line with the name of the quoted author, the quoted lines start with '> '
		$text = preg_replace_callback('~\[quote(?:\s+name\s*=\s*"([^"]*)"|\s*=\s*"?([^"\]]*)"?)?\s*\](.*?)\[/quote\]~is', function ($m) {
			$name   = trim(($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? ''));
			$quoted = array_map(function ($line) { return '> ' . $line; }, explode("\n", trim($m[3])));

			return "\n" . ($name !== '' ? $name . ":\n" : '') . implode("\n", $quoted) . "\n";
		}, $text);

		// A link without a web address (e.g. relative) becomes its text followed by the address
		$text = preg_replace_callback('~\[url=([^\]]+)\](.*?)\[/url\]~is', function ($m) {
			$url = trim($m[1], " \t\"'");
			$url = stripos($url, 'www.') === 0 ? 'http://' . $url : $url;

			return preg_match('~^https?://~i', $url) ? '[url=' . $url . ']' . $m[2] . '[/url]' : $m[2] . ' (' . $url . ')';
		}, $text);

		// Images and emails: the address stays
		$text = preg_replace('~\[(img|email)(?:=[^\]]*)?\](.*?)\[/\1\]~is', '$2', $text);
		$text = preg_replace('~\[url\]((?!https?://).*?)\[/url\]~is', '$1', $text);

		// [code=php] is [code]
		$text = preg_replace('~\[code=[^\]]*\]~i', '[code]', $text);

		// The tags that are not known are removed, their text stays
		$text = preg_replace('~\[/?(?:hide|size|color|font|list|\*)(?:=[^\]]*)?\]~i', '', $text);

		$text = strip_tags($text);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace("~[ \t]+\n~", "\n", $text);
		$text = preg_replace("~\n{3,}~", "\n\n", $text);

		return trim($text);
	}


	/**
	 * The reactions of a comment (JSON of the reactions of logged users and of guests), added together
	 *
	 * @return  array  reaction => count, only the reactions with a count
	 */
	public static function reactions($loggedin, $loggedout)
	{
		$all = array();

		foreach (array($loggedin, $loggedout) as $json)
		{
			$list = json_decode((string) $json, true);

			foreach (is_array($list) ? $list : array() as $name => $count)
			{
				if (is_string($name) && preg_match('/^[a-z0-9_-]{1,30}$/i', $name) && (int) $count > 0)
				{
					$all[$name] = ($all[$name] ?? 0) + (int) $count;
				}
			}
		}

		return $all;
	}


	/**
	 * Link the imported comments: the comment that a reply answers, the first comment of its thread and its level
	 *
	 * @param   array  $rows  id, import_id, content_id, jc_parent, jc_thread (ids of JComment)
	 *
	 * @return  array  id => array(parent_id, thread_id, depth)
	 */
	public static function resolveTree(array $rows)
	{
		$by_import = array();
		$parent    = array();

		foreach ($rows as $row)
		{
			$by_import[$row['import_id']] = $row;
		}

		// The replied comment: 'parent', else 'thread_id', a comment of the same item and not the reply itself
		foreach ($rows as $row)
		{
			$parent[$row['id']] = 0;

			foreach (array($row['jc_parent'], $row['jc_thread']) as $jc_id)
			{
				$target = $jc_id ? ($by_import[$jc_id] ?? null) : null;

				if ($target && $target['id'] !== $row['id'] && $target['content_id'] === $row['content_id'])
				{
					$parent[$row['id']] = $target['id'];
					break;
				}
			}
		}

		// A loop of replies (broken data) is cut: the reply where it is found becomes a comment
		$tree = array();

		foreach ($rows as $row)
		{
			$path = array($row['id'] => true);
			$id   = $row['id'];

			while ($parent[$id] && !isset($path[$parent[$id]]))
			{
				$id        = $parent[$id];
				$path[$id] = true;
			}

			if ($parent[$id])
			{
				$parent[$id] = 0;
			}
		}

		foreach ($rows as $row)
		{
			$depth = 0;
			$id    = $row['id'];

			while ($parent[$id])
			{
				$id = $parent[$id];
				$depth++;
			}

			$tree[$row['id']] = array(
				'parent_id' => $parent[$row['id']],
				'thread_id' => $id,
				'depth'     => min(100, $depth),
			);
		}

		return $tree;
	}


	protected static function db()
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}
}
