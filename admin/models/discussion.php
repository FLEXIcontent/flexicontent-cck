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

require_once('base/base.php');

// The form filters the text with it
require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/bbcode.php';

/**
 * FLEXIcontent Component Discussion Model: a comment / question / reply of the 'discussion' fields
 */
class FlexicontentModelDiscussion extends FCModelAdmin
{
	/**
	 * Record name, (parent class property), this is used for: naming session data, XML file of class, etc
	 *
	 * @var string
	 */
	protected $name = 'discussion';

	/**
	 * Record database table
	 *
	 * @var string
	 */
	var $records_dbtbl = 'flexicontent_comments';

	/**
	 * Record jtable name
	 *
	 * @var string
	 */
	var $records_jtable = 'flexicontent_comments';

	/**
	 * Column names
	 */
	var $state_col   = 'state';
	var $name_col    = 'text';
	var $parent_col  = null;

	var $_id = null;
	var $_record = null;
	var $events_context = null;
	var $useLastOrdering = false;
	var $plugins_group = null;
	var $extension_proxy = null;
	var $associations_context = false;

	/**
	 * The comments have no 'archived' state
	 */
	var $supported_conditions = array(
		 1 => 'FLEXI_PUBLISHED',
		 0 => 'FLEXI_UNPUBLISHED',
		-2 => 'FLEXI_TRASHED',
	);


	/**
	 * Constructor
	 */
	public function __construct($config = array())
	{
		parent::__construct($config);

		$this->canManage = FlexicontentHelperPerm::getPerm()->CanReviews;

		static::loadLanguage();
	}


	/**
	 * Load the language of the field, the manager uses its texts
	 */
	public static function loadLanguage()
	{
		$language = \Joomla\CMS\Factory::getApplication()->getLanguage();
		$language->load('plg_flexicontent_fields_discussion', JPATH_ADMINISTRATOR, 'en-GB', true);
		$language->load('plg_flexicontent_fields_discussion', JPATH_ADMINISTRATOR, null, true);
	}


	public function canEdit($record = null, $user = null)
	{
		return $this->canManage;
	}


	/**
	 * Initialise a new comment, created by a manager in the edit form
	 */
	protected function _initRecord(&$record = null, $initOnly = false)
	{
		parent::_initRecord($record, $initOnly);

		$record->id               = 0;
		$record->content_id       = (int) $this->getState('content_id');
		$record->field_id         = (int) $this->getState('field_id');
		$record->parent_id        = 0;
		$record->thread_id        = 0;
		$record->depth            = 0;
		$record->name             = '';
		$record->email            = '';
		$record->text             = '';
		$record->state            = 1;
		$record->approved         = 1;
		$record->is_official      = 0;
		$record->checked_out      = 0;
		$record->checked_out_time = '';

		// A reply: it belongs to the discussion of the replied comment
		$parent_id = (int) $this->getState($this->getName() . '.parent_id');
		$parent    = $parent_id ? static::getReplyParent($parent_id) : null;

		if ($parent)
		{
			$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

			$record->content_id  = (int) $parent->content_id;
			$record->field_id    = (int) $parent->field_id;
			$record->parent_id   = (int) $parent->id;

			// Written by the manager, usually in the language of the question, and as the seller / author if he is one
			$record->user_id     = (int) $user->id;
			$record->language    = (string) $parent->language;
			$record->is_official = $parent->field && FlexicontentDiscussion::isOfficial($parent->field, $parent->item, $user) ? 1 : 0;
		}

		$this->_record = $record;

		return true;
	}


	/**
	 * The comment that a new reply answers, with its item and its field
	 *
	 * @param   int  $parent_id  The replied comment
	 *
	 * @return  object|null   The comment (not trashed), its 'item' and its 'field' (null if the field is not published)
	 */
	public static function getReplyParent($parent_id)
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';

		$parent = FlexicontentDiscussion::getComment((int) $parent_id);

		if (!$parent || (int) $parent->state === -2)
		{
			return null;
		}

		$parent->item  = FlexicontentDiscussion::loadItem((int) $parent->content_id);
		$parent->field = $parent->item ? FlexicontentDiscussion::loadField((int) $parent->field_id, $parent->item) : null;

		return $parent->item ? $parent : null;
	}


	/**
	 * Why a reply to a comment cannot be written, e.g. the field allows no replies
	 *
	 * @param   object|null  $parent  The replied comment, see getReplyParent()
	 *
	 * @return  string  The error message, empty if a reply can be written
	 */
	public static function replyError($parent)
	{
		if (!$parent)
		{
			return \Joomla\CMS\Language\Text::_('FLEXI_DC_ERR_PARENT');
		}

		if (!$parent->field || FlexicontentDiscussion::maxDepth($parent->field) < 1)
		{
			return \Joomla\CMS\Language\Text::_('FLEXI_DC_ERR_REPLY_FIELD');
		}

		return '';
	}


	/**
	 * Save a comment: a published reply of a manager also approves the comments that it answers,
	 * as answering a question that waits for approval means that it is accepted.
	 * The subscribers are told about the comments that this makes public, not about changes of a public comment
	 */
	public function store($data)
	{
		$isNew     = empty($data['id']);
		$parent_id = (int) ($data['parent_id'] ?? 0);
		$wasPublic = !$isNew && (int) $this->_db->setQuery('SELECT COUNT(*) FROM #__flexicontent_comments'
			. ' WHERE state = 1 AND approved = 1 AND id = ' . (int) $data['id'])->loadResult();

		if (!parent::store($data))
		{
			return false;
		}

		$record   = $this->_record;
		$isPublic = $record && (int) $record->state === 1 && (int) $record->approved;
		$approved = array();

		if ($isNew && $parent_id && $isPublic)
		{
			$approved = $this->approveAncestors((int) $record->id);

			if ($approved)
			{
				\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::plural('FLEXI_DC_N_PARENTS_APPROVED', count($approved)), 'message');
			}
		}

		// The answered comments first, then the comment itself
		$published = array_reverse($approved);

		if ($isPublic && !$wasPublic)
		{
			$published[] = (int) $record->id;
		}

		if ($published)
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';
			FlexicontentDiscussion::notifyApproved($published);
		}

		return true;
	}


	/**
	 * Approve the comments that a reply answers (its parent, the parent of its parent ...)
	 *
	 * @param   int  $id  The reply
	 *
	 * @return  array  The ids of the comments that were approved
	 */
	public function approveAncestors($id)
	{
		$approve = array();
		$seen    = array((int) $id => true);
		$current = (int) $this->_db->setQuery('SELECT parent_id FROM #__flexicontent_comments WHERE id = ' . (int) $id)->loadResult();

		while ($current && !isset($seen[$current]))
		{
			$seen[$current] = true;
			$row = $this->_db->setQuery('SELECT id, parent_id, approved FROM #__flexicontent_comments WHERE id = ' . $current)->loadObject();

			if (!$row)
			{
				break;
			}

			if (!(int) $row->approved)
			{
				$approve[] = (int) $row->id;
			}

			$current = (int) $row->parent_id;
		}

		if ($approve)
		{
			$this->_db->setQuery('UPDATE #__flexicontent_comments SET approved = 1 WHERE id IN (' . implode(',', $approve) . ')')->execute();
			static::autoTranslate($approve);
		}

		return $approve;
	}


	/**
	 * The item, the field and the author of a comment are chosen when it is created, they are not changed later:
	 * the comment belongs to the discussion of that item, and its likes and replies to it
	 */
	protected function preprocessForm(\Joomla\CMS\Form\Form $form, $data, $plugins_group = null)
	{
		if (!empty($this->_record->id))
		{
			foreach (array('content_id', 'field_id', 'user_id') as $fieldname)
			{
				$form->setFieldAttribute($fieldname, 'type', 'text');
				$form->setFieldAttribute($fieldname, 'class', 'readonly');
				$form->setFieldAttribute($fieldname, 'readonly', 'true');
				$form->setFieldAttribute($fieldname, 'filter', 'unset');
			}

			$form->setFieldAttribute('parent_id', 'filter', 'unset');
		}
		else
		{
			// A new comment has no likes, no IP address and no dates yet
			foreach (array('likes', 'dislikes', 'ip', 'submit_date', 'update_date') as $fieldname)
			{
				$form->removeField($fieldname);
			}
		}

		parent::preprocessForm($form, $data, $plugins_group ?: $this->plugins_group);
	}


	/**
	 * 'links' is not a column: the edit form reads it from the attributes of the comment
	 */
	protected function loadFormData()
	{
		$data = parent::loadFormData();

		if (is_object($data) && !isset($data->links) && !empty($data->id))
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';

			$comment     = FlexicontentDiscussion::getComment((int) $data->id);
			$choice      = $comment ? FlexicontentDiscussion::linksChoice($comment) : null;
			$data->links = $choice === null ? '' : ($choice ? '1' : '0');
		}

		return $data;
	}


	/**
	 * Save the links choice and the translations posted by the edit form, then translate the comment automatically
	 * (if enabled in its field)
	 */
	protected function _afterStore($record, & $data)
	{
		parent::_afterStore($record, $data);

		if (isset($data['links']) && $this->canManage)
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';
			FlexicontentDiscussion::setLinks((int) $record->id, $data['links'] === '' ? null : (bool) (int) $data['links']);
		}

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';

		$app          = \Joomla\CMS\Factory::getApplication();
		$translations = $app->input->post->get('comment_translations', null, 'array');

		$removed      = array();

		if ($translations !== null && $this->canManage)
		{
			$id     = (int) $record->id;
			$before = FlexicontentCommentTranslations::load($id)[$id] ?? array();

			FlexicontentCommentTranslations::save($record, $translations);

			// Translations deleted by the manager are not translated again by the automatic translation below
			$removed = array_keys(array_diff_key($before, FlexicontentCommentTranslations::load($id)[$id] ?? array()));

			// Saved, the edit form does not need the posted values anymore
			$app->setUserState('com_flexicontent.edit.discussion.translations', null);
		}

		if ((int) $record->state === 1 && (int) $record->approved)
		{
			static::autoTranslate(array((int) $record->id), $removed);
		}
	}


	public function canEditState($record = null, $user = null)
	{
		return $this->canManage;
	}


	public function canDelete($record = null)
	{
		return $this->canManage;
	}


	/**
	 * Change the state of a comment, published comments are translated automatically (if enabled in the field).
	 * The replies of a trashed comment are trashed with it, as with the button of the toolbar
	 */
	public function setitemstate($id, $state = 1, $cleanCache = true)
	{
		if ($id && (int) $state === -2)
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';
			$ids = array();

			foreach ((array) $id as $_id)
			{
				$ids = array_merge($ids, FlexicontentDiscussion::subtreeIds((int) $_id));
			}

			$id = array_values(array_unique($ids));
		}

		$result = parent::setitemstate($id, $state, $cleanCache);

		if ($result !== false && (int) $state === 1)
		{
			static::autoTranslate(array((int) $id));
		}

		return $result;
	}


	/**
	 * Set the approved flag of comments
	 *
	 * @param   array  $cid    The comments
	 * @param   int    $value  1: approved, 0: waiting for approval
	 *
	 * @return  int  The number of changed comments
	 */
	public function approved($cid = array(), $value = 0, $cleanCache = true)
	{
		$cid = ArrayHelper::toInteger((array) $cid);

		if (!$cid)
		{
			return 0;
		}

		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$query = $this->_db->getQuery(true)
			->update('#__' . $this->records_dbtbl)
			->set('approved = ' . ((int) $value ? 1 : 0))
			->where('id IN (' . implode(',', $cid) . ')')
			->where('(checked_out = 0 OR checked_out IS NULL OR checked_out = ' . (int) $user->id . ')');

		// The comments that are approved now (the subscribers are told about them)
		$pending = $value ? array_map('intval', $this->_db->setQuery(
			'SELECT id FROM #__' . $this->records_dbtbl . ' WHERE id IN (' . implode(',', $cid) . ') AND approved = 0 AND state = 1'
		)->loadColumn() ?: array()) : array();

		$this->_db->setQuery($query)->execute();
		$affected = $this->_db->getAffectedRows();

		if ($value)
		{
			if ($pending)
			{
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';
				FlexicontentDiscussion::notifyApproved($pending);
			}

			static::autoTranslate($cid);
		}

		if ($cleanCache)
		{
			$this->cleanCache(null, 0);
			$this->cleanCache(null, 1);
		}

		return $affected;
	}


	/**
	 * Machine translation of comments, by the configuration of their fields
	 *
	 * @param   array  $cid  The comments
	 */
	public static function autoTranslate(array $cid, array $skip = array())
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';

		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$cid  = ArrayHelper::toInteger($cid);
		$rows = $cid
			? $db->setQuery('SELECT id, field_id, content_id FROM #__flexicontent_comments WHERE id IN (' . implode(',', $cid) . ')')->loadObjectList()
			: array();

		// The comments of every field (and item type, the field configuration can depend on it)
		$groups = array();

		foreach ($rows as $row)
		{
			$groups[(int) $row->field_id . ':' . (int) $row->content_id][] = (int) $row->id;
		}

		foreach ($groups as $key => $ids)
		{
			list($field_id, $content_id) = array_map('intval', explode(':', $key));

			$item  = FlexicontentDiscussion::loadItem($content_id);
			$field = $item ? FlexicontentDiscussion::loadField($field_id, $item) : null;

			if ($field)
			{
				FlexicontentDiscussion::autoTranslate($field, $ids, $skip);
			}
		}
	}
}
