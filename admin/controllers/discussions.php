<?php
/**
 * @package         FLEXIcontent
 * @version         5.5
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\Utilities\ArrayHelper;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentControllerBaseAdmin' => JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'base' . DS . 'baseadmin.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'models' . DS . 'discussion.php';
require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'models' . DS . 'discussions.php';

/**
 * FLEXIcontent Discussions Controller: management of the comments / questions of the 'discussion' fields
 */
class FlexicontentControllerDiscussions extends FlexicontentControllerBaseAdmin
{
	var $records_dbtbl  = 'flexicontent_comments';
	var $records_jtable = 'flexicontent_comments';

	var $record_name    = 'discussion';
	var $record_name_pl = 'discussions';

	var $_NAME = 'DISCUSSION';
	var $record_alias = 'not_applicable';

	var $runMode = 'standalone';

	var $exitHttpHead = null;
	var $exitMessages = array();
	var $exitLogTexts = array();
	var $exitSuccess  = true;


	public function __construct($config = array())
	{
		parent::__construct($config);

		FlexicontentModelDiscussion::loadLanguage();

		$this->registerTask('unapproved', 'approved');

		// Save the comment, then write a reply to it
		$this->registerTask('save2reply', 'save');

		// The comments are managed by the managers of the reviews
		$this->canManage = FlexicontentHelperPerm::getPerm()->CanReviews;
	}


	/**
	 * Change the state of comments: the replies of trashed comments are trashed with them. A comment that is taken out of the
	 * trash comes alone (some replies may have been trashed before it), a message tells about its replies
	 */
	public function changestate($state = null)
	{
		$newstate = strlen((string) $state) ? (string) $state : $this->input->get('newstate', '', 'string');

		if ($newstate === 'T' || $newstate === '-2')
		{
			$this->addReplies();
		}
		elseif ($this->canManage && Session::checkToken('request'))
		{
			$this->reportTrashedReplies();
		}

		return parent::changestate($state);
	}


	/**
	 * Tell how many replies stay in the trash when their comments leave it
	 */
	protected function reportTrashedReplies()
	{
		$cid = ArrayHelper::toInteger($this->input->get('cid', array(), 'array'));

		if (!$cid)
		{
			return;
		}

		$list  = implode(',', $cid);
		$db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$count = (int) $db->setQuery('SELECT COUNT(*) FROM #__flexicontent_comments AS r'
			. ' INNER JOIN #__flexicontent_comments AS p ON p.id = r.parent_id'
			. ' WHERE p.id IN (' . $list . ') AND p.state = -2 AND r.state = -2 AND r.id NOT IN (' . $list . ')')->loadResult();

		if ($count)
		{
			Factory::getApplication()->enqueueMessage(Text::plural('FLEXI_DC_N_REPLIES_IN_TRASH', $count), 'notice');
		}
	}


	/**
	 * Delete comments: their replies are deleted with them
	 */
	public function remove()
	{
		if ($this->canManage && Session::checkToken('request'))
		{
			$ids = $this->addReplies();

			// The replies are moved to the trash with the deleted comments (only records in the trash are deleted)
			if ($ids)
			{
				$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$db->setQuery('UPDATE #__flexicontent_comments SET state = -2 WHERE id IN (' . implode(',', $ids) . ')')->execute();
			}
		}

		return parent::remove();
	}


	/**
	 * Add the replies of the selected comments to the selected records
	 *
	 * @return  array  The ids of the added replies
	 */
	protected function addReplies()
	{
		$cid = ArrayHelper::toInteger($this->input->get('cid', array(), 'array'));

		if (!$cid)
		{
			return array();
		}

		$all     = $this->getModel($this->record_name_pl)->withReplies($cid);
		$replies = array_values(array_diff($all, $cid));

		$this->input->set('cid', $all);

		return $replies;
	}


	/**
	 * Approve / unapprove comments
	 */
	public function approved()
	{
		Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

		$app = Factory::getApplication();
		$cid = ArrayHelper::toInteger($this->input->get('cid', array(), 'array'));

		if (!$this->canManage)
		{
			$app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_EDITSTATE_NOT_PERMITTED'), 'error');
			$this->setRedirect($this->returnURL);

			return;
		}

		if (!$cid)
		{
			$app->enqueueMessage(Text::_('FLEXI_NO_ITEMS_SELECTED'), 'error');
			$this->setRedirect($this->returnURL);

			return;
		}

		$value = $this->task === 'unapproved' ? 0 : 1;
		$count = $this->getModel($this->record_name)->approved($cid, $value);

		$this->setRedirect($this->returnURL, Text::plural($value ? 'FLEXI_DC_N_APPROVED' : 'FLEXI_DC_N_UNAPPROVED', $count));
	}


	/**
	 * Edit a comment, or write a new one: a reply if 'parent_id' is given (the reply buttons of the list and of the edit form)
	 */
	public function edit()
	{
		$parent_id = $this->input->getInt('parent_id', 0);

		if ($parent_id && !$this->input->getInt('id', 0))
		{
			$error = FlexicontentModelDiscussion::replyError(FlexicontentModelDiscussion::getReplyParent($parent_id));

			if ($error !== '')
			{
				Factory::getApplication()->enqueueMessage($error, 'error');
				$this->setRedirect($this->returnURL);

				return;
			}
		}

		return parent::edit();
	}


	/**
	 * Save a comment of the edit form
	 */
	public function save()
	{
		$jform = $this->input->get('jform', array(), 'array');
		$id    = (int) ($jform['id'] ?? 0);
		$task  = $this->task;

		// If saving fails, the edit form is reloaded with the posted translations (as with the other posted data)
		$translations = $this->input->post->get('comment_translations', null, 'array');

		Factory::getApplication()->setUserState('com_flexicontent.edit.discussion.translations', $translations === null ? null : array(
			'id'     => $id,
			'values' => $translations,
		));

		$result = parent::save();

		// Saved: the form of a reply to the comment
		if ($result !== false && $task === 'save2reply' && $id)
		{
			$this->setRedirect('index.php?option=com_flexicontent&task=' . $this->record_name_pl . '.add&parent_id=' . $id);
		}

		return $result;
	}


	/**
	 * A new comment needs an item and a comments field, and an author: a user or a guest with a name
	 */
	protected function _afterModelValidation(& $validated_data, & $data, $model)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		if (!parent::_afterModelValidation($validated_data, $data, $model))
		{
			return false;
		}

		if (!$validated_data || $model->get('id'))
		{
			return true;
		}

		// A reply belongs to the item and to the field of the comment that it answers
		$parent_id = (int) ($validated_data['parent_id'] ?? 0);

		if ($parent_id)
		{
			$parent = FlexicontentModelDiscussion::getReplyParent($parent_id);
			$error  = FlexicontentModelDiscussion::replyError($parent);

			if ($error !== '')
			{
				$model->setError($error);
				return false;
			}

			$validated_data['content_id'] = (int) $parent->content_id;
			$validated_data['field_id']   = (int) $parent->field_id;
			$validated_data['thread_id']  = (int) $parent->thread_id ?: (int) $parent->id;

			// Deeper than the deepest level of the field: at that level (as the replies of the site)
			$validated_data['depth'] = min(FlexicontentDiscussion::maxDepth($parent->field), (int) $parent->depth + 1);
		}
		else
		{
			$validated_data['parent_id'] = 0;
			$validated_data['thread_id'] = 0;
			$validated_data['depth']     = 0;
		}

		$db         = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$content_id = (int) ($validated_data['content_id'] ?? 0);
		$field_id   = (int) ($validated_data['field_id'] ?? 0);

		if (!$content_id || !(int) $db->setQuery('SELECT COUNT(*) FROM #__content WHERE id = ' . $content_id)->loadResult())
		{
			$model->setError(Text::_('FLEXI_DC_ERR_SELECT_ITEM'));
			return false;
		}

		if (!$field_id || !(int) $db->setQuery('SELECT COUNT(*) FROM #__flexicontent_fields WHERE id = ' . $field_id
			. ' AND field_type = ' . $db->quote('discussion'))->loadResult())
		{
			$model->setError(Text::_('FLEXI_DC_ERR_SELECT_FIELD'));
			return false;
		}

		$user_id = (int) ($validated_data['user_id'] ?? 0);

		if ($user_id)
		{
			$author = Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($user_id);

			if (!$author->id)
			{
				$model->setError(Text::_('FLEXI_REVIEW_ERR_USER_NOT_FOUND'));
				return false;
			}

			// The name and the email of a user are those of his account
			$validated_data['name']  = '';
			$validated_data['email'] = $author->email;
		}
		else
		{
			$validated_data['user_id'] = 0;
			$validated_data['name']    = trim((string) ($validated_data['name'] ?? ''));

			if ($validated_data['name'] === '')
			{
				$model->setError(Text::_('FLEXI_DC_ERR_GUEST_NAME'));
				return false;
			}
		}

		// Created by a manager: no email to verify
		$validated_data['verified'] = 1;

		return true;
	}


	/**
	 * The language of a comment is by default the language of its item, a changed text has a modification date
	 */
	protected function _beforeModelStore(& $validated_data, & $data, $model)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$db         = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$content_id = $model->get('id') ? (int) $model->get('content_id') : (int) ($validated_data['content_id'] ?? 0);

		if (isset($validated_data['language']) && (string) $validated_data['language'] === '')
		{
			$item_language = (string) $db->setQuery('SELECT language FROM #__content WHERE id = ' . $content_id)->loadResult();
			$validated_data['language'] = $item_language !== '*' ? $item_language : '';
		}

		if ($model->get('id') && isset($validated_data['text']) && trim((string) $validated_data['text']) !== trim((string) $model->get('text')))
		{
			$validated_data['update_date'] = Factory::getDate()->toSql();
		}

		return true;
	}


	/**
	 * Import from JComment, one step: the next comments (JSON). Posted: field_id, after (last JComment id), unpublished, votes
	 */
	public function importjc()
	{
		$this->importGuard();

		$field_id = $this->input->post->getInt('field_id', 0);
		$db       = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$field    = $db->setQuery('SELECT id, attribs FROM #__flexicontent_fields WHERE field_type = ' . $db->quote('discussion') . ' AND id = ' . $field_id)->loadObject();

		if (!$field)
		{
			$this->importRespond(array('error' => Text::_('FLEXI_DC_IMPORT_NO_FIELD')));
		}

		@set_time_limit(300);

		try
		{
			$result = FlexicontentDiscussionImportJcomment::batch($field, $this->input->post->getInt('after', 0), array(
				'unpublished' => $this->input->post->getInt('unpublished', 1),
				'votes'       => $this->input->post->getInt('votes', 1),
			));
		}
		catch (\Throwable $e)
		{
			$this->importRespond(array('error' => $e->getMessage()));
		}

		$this->importRespond($result);
	}


	/**
	 * Import from JComment, last step: link the replies (JSON)
	 */
	public function importjcfinalize()
	{
		$this->importGuard();
		@set_time_limit(300);

		try
		{
			$result = FlexicontentDiscussionImportJcomment::finalize();
		}
		catch (\Throwable $e)
		{
			$this->importRespond(array('error' => $e->getMessage()));
		}

		$this->_cleanCache();
		$this->importRespond($result);
	}


	/**
	 * Remove the comments imported from JComment (JSON)
	 */
	public function importjcundo()
	{
		$this->importGuard();

		try
		{
			$removed = FlexicontentDiscussionImportJcomment::undo();
		}
		catch (\Throwable $e)
		{
			$this->importRespond(array('error' => $e->getMessage()));
		}

		$this->_cleanCache();
		$this->importRespond(array('removed' => $removed));
	}


	protected function importGuard()
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/importjcomment.php';

		if (!Session::checkToken('post'))
		{
			$this->importRespond(array('error' => Text::_('JINVALID_TOKEN')));
		}

		if (!$this->canManage)
		{
			$this->importRespond(array('error' => Text::_('JERROR_ALERTNOAUTHOR')));
		}

		if (!FlexicontentDiscussionImportJcomment::available())
		{
			$this->importRespond(array('error' => Text::_('FLEXI_DC_IMPORT_NO_JCOMMENT')));
		}
	}


	protected function importRespond(array $data)
	{
		header('Content-Type: application/json; charset=utf-8');

		jexit(json_encode($data));
	}


	protected function _cleanCache()
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		parent::_cleanCache();

		$cache_site = FLEXIUtilities::getCache($group = '', $client = 0);
		$cache_site->clean('com_flexicontent_items');
		$cache_site->clean('com_flexicontent');

		$cache_admin = FLEXIUtilities::getCache($group = '', $client = 1);
		$cache_admin->clean('com_flexicontent_items');
	}
}
