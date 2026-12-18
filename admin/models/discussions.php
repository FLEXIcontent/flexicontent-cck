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

use Joomla\Utilities\ArrayHelper;

require_once('base/baselist.php');
require_once('discussion.php');
require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';

/**
 * FLEXIcontent Component Discussions Model: the comments / questions / replies of the 'discussion' fields
 */
class FlexicontentModelDiscussions extends FCModelAdminList
{
	var $records_dbtbl  = 'flexicontent_comments';
	var $records_jtable = 'flexicontent_comments';

	/**
	 * Column names
	 */
	var $state_col      = 'state';
	var $name_col       = 'text';
	var $parent_col     = null;
	var $created_by_col = 'user_id';

	protected $listViaAccess = false;
	protected $copyRelations = false;

	/**
	 * Search and ordering columns
	 */
	var $search_cols = array(
		'FLEXI_DC_SEARCH_TEXT'   => 'text',
		'FLEXI_DC_SEARCH_AUTHOR' => 'name',
		'FLEXI_DC_SEARCH_EMAIL'  => 'email',
	);
	var $default_order     = 'a.submit_date';
	var $default_order_dir = 'DESC';
	var $order_cols        = array('a.state', 'a.text', 'a.approved', 'a.is_official', 'a.likes', 'a.dislikes', 'a.user_id', 'a.email',
		'a.language', 'a.field_id', 'a.content_id', 'a.parent_id', 'a.submit_date', 'a.update_date', 'a.id');

	var $hard_filters = array();

	/**
	 * The comments found by the translation filter (it is computed once for the list and for its total)
	 */
	protected $translation_ids = null;

	var $_data = null;
	var $_total = null;
	var $_pagination = null;


	/**
	 * Constructor
	 */
	public function __construct($config = array())
	{
		$app    = \Joomla\CMS\Factory::getApplication();
		$jinput = $app->input;
		$fcform = $jinput->getInt('fcform', 0);

		parent::__construct($config);

		FlexicontentModelDiscussion::loadLanguage();

		$p = $this->ovid;

		// Approved: '' | 1 | 0, official answers: '' | 1 | 0, kind: '' | 'top' | 'reply'
		foreach (array('filter_approved', 'filter_official', 'filter_kind') as $filter_name)
		{
			$value = $fcform ? $jinput->get($filter_name, '', 'cmd') : $app->getUserStateFromRequest($p . $filter_name, $filter_name, '', 'cmd');
			$value = in_array($value, $filter_name === 'filter_kind' ? array('top', 'reply') : array('0', '1'), true) ? $value : '';

			$this->setState($filter_name, $value);
			$app->setUserState($p . $filter_name, $value);
		}

		// Fields, items and authors (arrays of ids, author id 0 means guests)
		foreach (array('filter_field', 'filter_item', 'filter_user') as $filter_name)
		{
			$value = $fcform
				? $jinput->get($filter_name, array(), 'array')
				: $app->getUserStateFromRequest($p . $filter_name, $filter_name, array(), 'array');

			$value = array_values(array_unique(array_map('intval', array_filter((array) $value, 'is_numeric'))));

			if ($filter_name !== 'filter_user')
			{
				$value = array_values(array_filter($value));
			}

			$this->setState($filter_name, $value);
			$app->setUserState($p . $filter_name, $value);
		}

		// Thread: the comment and its replies (link of the 'replies' column)
		// it is not remembered, opening the manager again shows all the comments
		$this->setState('filter_thread', $jinput->getInt('filter_thread', 0));

		// State of the translations into the published languages
		$filter_translation = $fcform ? $jinput->get('filter_translation', '', 'cmd') : $app->getUserStateFromRequest($p . 'filter_translation', 'filter_translation', '', 'cmd');
		$filter_translation = in_array($filter_translation, array('missing', 'outdated', 'ok'), true) ? $filter_translation : '';
		$this->setState('filter_translation', $filter_translation);
		$app->setUserState($p . 'filter_translation', $filter_translation);

		// Display: 'threads' keeps every reply under its comment, 'list' is a flat list sorted by the chosen column
		$filter_view = $fcform ? $jinput->getCmd('filter_view', 'threads') : $app->getUserStateFromRequest($p . 'filter_view', 'filter_view', 'threads', 'cmd');
		$filter_view = $filter_view === 'list' ? 'list' : 'threads';
		$this->setState('filter_view', $filter_view);
		$app->setUserState($p . 'filter_view', $filter_view);

		// Text search in all the columns by default
		if (!strlen((string) $this->getState('scope')))
		{
			$this->setState('scope', '-1');
			$app->setUserState($p . 'scope', '-1');
		}

		$this->canManage = FlexicontentHelperPerm::getPerm()->CanReviews;
	}


	/**
	 * The comments, with the name of the author of the replied comment and the number of replies
	 */
	protected function getListQuery()
	{
		$query = parent::getListQuery();

		$query->select('p.name AS parent_name, pu.name AS parent_author_name, p.user_id AS parent_user_id')
			->leftJoin('#__flexicontent_comments AS p ON p.id = a.parent_id')
			->leftJoin('#__users AS pu ON pu.id = p.user_id')
			->select('(SELECT COUNT(*) FROM #__flexicontent_comments AS r WHERE r.parent_id = a.id AND r.state <> -2) AS replies')
			->select('f.label AS field_label')
			->leftJoin('#__flexicontent_fields AS f ON f.id = a.field_id')
			->leftJoin('#__flexicontent_comments AS rt ON rt.id = a.thread_id');

		return $query;
	}


	/** Count the filtered IDs without display columns, assignment counts or sorting. */
	protected function _getCountQuery()
	{
		$query = parent::_getCountQuery();
		$query->clear('select')->clear('order')->clear('join')->clear('group')->select('a.id');

		// The inherited author: search uses ua.name and ua.username.
		if (stripos(trim((string) $this->getState('search')), 'author:') === 0)
		{
			$query->leftJoin('#__users AS ua ON ua.id = a.user_id');
		}

		return $query;
	}


	/**
	 * Threads view: the threads are sorted by the chosen column of their first comment, inside a thread
	 * the first comment comes first and the replies follow in the order they were written
	 */
	protected function _buildContentOrderBy($q = false)
	{
		if ($this->getState('filter_view') === 'list')
		{
			return parent::_buildContentOrderBy($q);
		}

		$col = (string) $this->getState('filter_order');
		$dir = strtoupper((string) $this->getState('filter_order_Dir')) === 'ASC' ? 'ASC' : 'DESC';
		$col = preg_match('/^a\.([a-z_]+)$/', $col, $m) ? $m[1] : 'submit_date';

		$order = array(
			'COALESCE(rt.' . $col . ', a.' . $col . ') ' . $dir,
			'COALESCE(NULLIF(a.thread_id, 0), a.id) ' . $dir,
			'(a.parent_id > 0) ASC',
			'a.submit_date ASC',
			'a.id ASC',
		);

		if ($q instanceof \Joomla\Database\DatabaseQuery)
		{
			return $q->order($order);
		}

		return $q ? ' ORDER BY ' . implode(', ', $order) : implode(', ', $order);
	}


	protected function _buildContentWhere($q = false)
	{
		// Comments without language: the inherited language filter matches only existing languages
		$filter_lang = $this->getState('filter_lang');

		if ($filter_lang === 'none')
		{
			$this->setState('filter_lang', '');
		}

		// Inherited filters : filter_state, filter_lang, search
		$where = parent::_buildContentWhere(false);

		if ($filter_lang === 'none')
		{
			$this->setState('filter_lang', $filter_lang);
			$where[] = 'a.language = ' . $this->_db->Quote('');
		}

		foreach (array('filter_approved' => 'a.approved', 'filter_official' => 'a.is_official') as $filter_name => $column)
		{
			$value = (string) $this->getState($filter_name);

			if ($value !== '')
			{
				$where[] = $column . ' = ' . (int) $value;
			}
		}

		switch ((string) $this->getState('filter_kind'))
		{
			case 'top':
				$where[] = 'a.parent_id = 0';
				break;

			case 'reply':
				$where[] = 'a.parent_id > 0';
				break;
		}

		foreach (array('filter_field' => 'a.field_id', 'filter_item' => 'a.content_id', 'filter_user' => 'a.user_id') as $filter_name => $column)
		{
			$ids = (array) $this->getState($filter_name);

			if ($ids)
			{
				$where[] = $column . ' IN (' . implode(',', ArrayHelper::toInteger($ids)) . ')';
			}
		}

		$filter_translation = (string) $this->getState('filter_translation');

		if ($filter_translation !== '')
		{
			if ($this->translation_ids === null)
			{
				$this->translation_ids = FlexicontentCommentTranslations::findIds($filter_translation, FlexicontentCommentTranslations::publishedLanguages());
			}

			$where[] = $this->translation_ids ? 'a.id IN (' . implode(',', $this->translation_ids) . ')' : '1 = 0';
		}

		if ($thread = (int) $this->getState('filter_thread'))
		{
			$where[] = '(a.id = ' . $thread . ' OR a.thread_id = ' . $thread . ')';
		}

		if ($q instanceof \Joomla\Database\DatabaseQuery)
		{
			return $where ? $q->where($where) : $q;
		}

		return $q
			? ' WHERE ' . (count($where) ? implode(' AND ', $where) : ' 1 ')
			: $where;
	}


	/**
	 * The comments have no assignments
	 */
	public function filterByAssignments($cid = array(), $action = -2)
	{
		return array();
	}


	/**
	 * Only the managers of reviews (and comments) change the state of comments or delete them via the list tasks,
	 * item moderators use the moderation buttons of the field
	 */
	public function filterByPermission($cid, $action)
	{
		$cid = ArrayHelper::toInteger($cid);

		if (!$this->canManage)
		{
			return $cid;
		}

		return parent::filterByPermission($cid, $action);
	}


	/**
	 * Published comments are translated automatically (if enabled in their field).
	 * Note: the controller adds the replies of trashed comments to the changed records
	 */
	public function changestate($cid, $state = 1)
	{
		$cid    = ArrayHelper::toInteger((array) $cid);
		$result = parent::changestate($cid, $state);

		if ($result !== false && (int) $state === 1)
		{
			FlexicontentModelDiscussion::autoTranslate($cid);
		}

		return $result;
	}


	/**
	 * The votes and the translations of the deleted comments (their replies are deleted with them, see the controller)
	 */
	public function delete_relations($cid)
	{
		$cid = ArrayHelper::toInteger((array) $cid);

		if (!$cid)
		{
			return true;
		}

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';
		FlexicontentCommentTranslations::delete($cid);

		$this->_db->setQuery('DELETE FROM #__flexicontent_comments_votes WHERE comment_id IN (' . implode(',', $cid) . ')')->execute();
		$this->_db->setQuery('DELETE FROM #__flexicontent_comments_reactions WHERE comment_id IN (' . implode(',', $cid) . ')')->execute();

		return true;
	}


	/**
	 * The comments and all their replies
	 *
	 * @param   array  $cid  The comments
	 *
	 * @return  array  The ids
	 */
	public function withReplies(array $cid)
	{
		$ids   = ArrayHelper::toInteger($cid);
		$front = $ids;

		while ($front)
		{
			$front = array_values(array_diff(array_map('intval', $this->_db->setQuery(
				'SELECT id FROM #__flexicontent_comments WHERE parent_id IN (' . implode(',', $front) . ')'
			)->loadColumn() ?: array()), $ids));

			$ids = array_merge($ids, $front);
		}

		return array_values(array_unique($ids));
	}


	/**
	 * The items of the listed comments
	 *
	 * @return  array  content_id => item row
	 */
	public function getContentRows($rows)
	{
		$ids = array();

		foreach ($rows ?: array() as $row)
		{
			$row->content_id && $ids[] = (int) $row->content_id;
		}

		if (!$ids)
		{
			return array();
		}

		$query = $this->_db->getQuery(true)
			->select('i.*')
			->select('ie.type_id')
			->select('CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug')
			->from('#__content i')
			->leftJoin('#__flexicontent_items_ext AS ie ON ie.item_id = i.id')
			->leftJoin('#__categories AS c ON i.catid = c.id')
			->where('i.id IN (' . implode(',', array_unique($ids)) . ')');

		return $this->_db->setQuery($query)->loadObjectList('id');
	}


	/**
	 * Options of the field filter: the discussion fields
	 */
	public function getDiscussionFields()
	{
		return $this->_db->setQuery(
			'SELECT id, label, name FROM #__flexicontent_fields WHERE field_type = ' . $this->_db->Quote('discussion') . ' ORDER BY label'
		)->loadObjectList();
	}


	/**
	 * Options of the item filter: the items that have comments
	 */
	public function getDiscussedItems()
	{
		return $this->_db->setQuery(
			'SELECT c.id, c.title FROM #__content AS c'
			. ' WHERE c.id IN (SELECT DISTINCT d.content_id FROM #__flexicontent_comments AS d)'
			. ' ORDER BY c.title'
		)->loadObjectList();
	}


	/**
	 * Options of the user filter: the users that wrote comments, guests have id 0
	 */
	public function getAuthors()
	{
		$query = $this->_db->getQuery(true)
			->select('d.user_id AS id, MAX(u.name) AS name')
			->from('#__flexicontent_comments AS d')
			->leftJoin('#__users AS u ON u.id = d.user_id')
			->group('d.user_id')
			->order('name ASC');

		return $this->_db->setQuery($query)->loadObjectList();
	}
}
