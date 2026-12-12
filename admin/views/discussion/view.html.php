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
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\String\StringHelper;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentViewBaseRecord' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/base/view_record.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

/**
 * HTML View class of the edit form of a comment / question ('discussion' fields), as the edit form of the reviews
 */
class FlexicontentViewDiscussion extends FlexicontentViewBaseRecord
{
	var $proxy_option = null;

	/**
	 * Display the view
	 */
	public function display($tpl = null)
	{
		$app      = Factory::getApplication();
		$jinput   = $app->input;
		$jinput->set('browser_cachable', null);
		$app->allowCache(false);
		$app->setHeader('Cache-Control', 'private, no-store', true);

		$document = $app->getDocument();
		$user     = $app->getIdentity();
		$cparams  = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$perms    = FlexicontentHelperPerm::getPerm();

		$view       = $jinput->get('view', '', 'cmd');
		$controller = $jinput->get('controller', '', 'cmd');
		$tmpl       = $jinput->getCmd('tmpl');
		$isCtmpl    = $tmpl === 'component';

		$manager_view = 'discussions';
		$ctrl         = 'discussions';

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/translator.php';

		// Texts of the reviews (language of item, translations) that the form shares
		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, 'en-GB', true);
		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, null, true);


		/**
		 * Common view
		 */

		$this->prepare_common_fcview();


		/**
		 * Get record data, and check if record is already checked out
		 */

		$model = $this->getModel();
		$row   = $this->get('Item');

		// Direct display requests must pass the same ACL check as the edit task
		if (!$row || !$model->canEdit($row))
		{
			throw new \RuntimeException(Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
		}

		$isnew = !$row->id;
		$form  = $this->get('Form');

		if (!$form)
		{
			$app->enqueueMessage($model->getError(), 'warning');

			if (!$isCtmpl)
			{
				$app->redirect('index.php?option=com_flexicontent&view=' . $manager_view);
			}

			return;
		}

		// Fail if an existing record is checked out by someone else
		if ($row->id && $model->isCheckedOut($user->get('id')))
		{
			$app->enqueueMessage(Text::_('FLEXI_EDITED_BY_ANOTHER_ADMIN'), 'warning');

			if (!$isCtmpl)
			{
				$app->redirect('index.php?option=com_flexicontent&view=' . $manager_view);
			}

			return;
		}


		/**
		 * Include needed files and add needed js / css files
		 */

		!$app->getLanguage()->isRtl()
			? $document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontentbackend.css', array('version' => FLEXI_VHASH))
			: $document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontentbackend_rtl.css', array('version' => FLEXI_VHASH));
		!$app->getLanguage()->isRtl()
			? $document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/' . (FLEXI_J40GE ? 'j4x.css' : 'j3x.css'), array('version' => FLEXI_VHASH))
			: $document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/' . (FLEXI_J40GE ? 'j4x_rtl.css' : 'j3x_rtl.css'), array('version' => FLEXI_VHASH));

		flexicontent_html::loadFramework('select2');
		flexicontent_html::loadFramework('flexi-lib');
		flexicontent_html::loadFramework('flexi-lib-form');

		\Joomla\CMS\HTML\HTMLHelper::_('behavior.formvalidator');
		\Joomla\CMS\HTML\HTMLHelper::_('bootstrap.tooltip');

		$document->addScript(Uri::root(true) . '/components/com_flexicontent/assets/js/admin.js', array('version' => FLEXI_VHASH));
		$document->addScript(Uri::root(true) . '/components/com_flexicontent/assets/js/validate.js', array('version' => FLEXI_VHASH));


		/**
		 * Create the toolbar
		 */

		$toolbar = Toolbar::getInstance('toolbar');

		// A new reply: the comment that it answers (also after a failed save, from the posted data)
		$reply_to = $isnew ? (int) $form->getValue('parent_id') : 0;

		ToolbarHelper::title(Text::_(!$isnew ? 'FLEXI_DC_EDIT_COMMENT' : ($reply_to ? 'FLEXI_DC_NEW_REPLY' : 'FLEXI_DC_NEW_COMMENT')), 'comments-2');

		// Apply buttons
		$btn_arr = array();

		if (!$isnew)
		{
			$btn_arr['apply_ajax'] = flexicontent_html::addToolBarButton(
				'FLEXI_APPLY', 'apply_ajax', $full_js = "Joomla.submitbutton('" . $ctrl . ".apply_ajax')", $msg_alert = '', $msg_confirm = '',
				$ctrl . '.apply_ajax', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
				$btn_class = (FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon = 'icon-loop',
				'data-placement="bottom" title="' . Text::_('FLEXI_FAST_SAVE_INFO', true) . '"', $auto_add = 0);
		}

		if (!$isCtmpl)
		{
			$btn_arr['apply'] = flexicontent_html::addToolBarButton(
				!$isnew ? 'FLEXI_APPLY_N_RELOAD' : 'FLEXI_ADD', 'apply', $full_js = "Joomla.submitbutton('" . $ctrl . ".apply')", $msg_alert = '', $msg_confirm = '',
				$ctrl . '.apply', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
				$btn_class = (FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon = 'icon-save',
				'data-placement="right" title=""', $auto_add = 0);
		}

		flexicontent_html::addToolBarDropMenu($btn_arr, 'apply_btns_group', null, array('drop_class_extra' => (FLEXI_J40GE ? 'btn-success' : '')));

		// Save buttons (no 'save as copy': a copy of a comment would have no likes and no replies, it is a new comment)
		$btn_arr = array();

		$btn_arr['save'] = flexicontent_html::addToolBarButton(
			'JSAVE', 'save', $full_js = "Joomla.submitbutton('" . $ctrl . ".save')", $msg_alert = '', $msg_confirm = '',
			$ctrl . '.save', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
			$btn_class = (FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon = 'icon-save',
			'data-placement="bottom" title=""', $auto_add = 0);

		if (!$isCtmpl)
		{
			$btn_arr['save2new'] = flexicontent_html::addToolBarButton(
				'FLEXI_SAVE_AND_NEW', 'save2new', $full_js = "Joomla.submitbutton('" . $ctrl . ".save2new')", $msg_alert = '', $msg_confirm = '',
				$ctrl . '.save2new', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
				$btn_class = (FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon = 'icon-save-new',
				'data-placement="right" title="' . Text::_('FLEXI_SAVE_AND_NEW_INFO', true) . '"', $auto_add = 0);
		}

		// Save, then write a reply (if the field of the comment has replies)
		if (!$isnew && !$isCtmpl && FlexicontentModelDiscussion::replyError(FlexicontentModelDiscussion::getReplyParent((int) $row->id)) === '')
		{
			$btn_arr['save2reply'] = flexicontent_html::addToolBarButton(
				'FLEXI_DC_SAVE_AND_REPLY', 'save2reply', $full_js = "Joomla.submitbutton('" . $ctrl . ".save2reply')", $msg_alert = '', $msg_confirm = '',
				$ctrl . '.save2reply', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
				$btn_class = (FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon = 'fa fa-reply',
				'data-placement="right" title="' . Text::_('FLEXI_DC_SAVE_AND_REPLY_INFO', true) . '"', $auto_add = 0);
		}

		flexicontent_html::addToolBarDropMenu($btn_arr, 'save_btns_group', null, array('drop_class_extra' => (FLEXI_J40GE ? 'btn-success' : '')));

		$isnew
			? ToolbarHelper::cancel($ctrl . '.cancel', 'JTOOLBAR_CANCEL')
			: ToolbarHelper::cancel($ctrl . '.cancel', 'JTOOLBAR_CLOSE');

		// The item, the field, the replied comment and the author: who or what they are, with links
		$context = $row;

		if ($reply_to)
		{
			// A new reply: the item and the field of the replied comment, its page is shown at that comment
			$parent  = FlexicontentModelDiscussion::getReplyParent($reply_to);
			$context = (object) array(
				'id'         => $reply_to,
				'parent_id'  => $reply_to,
				'content_id' => $parent ? (int) $parent->content_id : 0,
				'field_id'   => $parent ? (int) $parent->field_id : 0,
			);
		}

		$this->commented_item = !$isnew || $reply_to ? $this->getCommentedItem($context) : null;
		$this->dc_field       = !$isnew || $reply_to ? $this->getField($context) : null;
		$this->parent_comment = !$isnew || $reply_to ? $this->getParentComment($context) : null;
		$this->author         = $isnew ? null : $this->getAuthor($row);
		$this->reply_to       = $reply_to;

		// Preview button: the comment on the page of the item
		if ($this->commented_item && !$isnew)
		{
			$previewlink = htmlspecialchars(json_encode($this->commented_item->site_url), ENT_QUOTES, 'UTF-8');
			$toolbar->appendButton('Custom', '
				<button class="preview btn btn-small btn-fcaction btn-info spaced-btn" onclick="window.open(' . $previewlink . '); return false;">
					<span title="' . Text::_('FLEXI_PREVIEW') . '" class="icon-screen"></span>
					' . Text::_('FLEXI_PREVIEW') . '
				</button>', 'preview'
			);
		}


		/**
		 * Assign variables to view
		 */

		$this->document   = $document;
		$this->row        = $row;
		$this->form       = $form;
		$this->perms      = $perms;
		$this->cparams    = $cparams;
		$this->view       = $view;
		$this->controller = $controller;
		$this->_tmpl      = $tmpl;

		$this->prepareTranslations($row, $model);

		parent::display($tpl);
	}


	/**
	 * The item of a comment
	 *
	 * @return  object|null   id, title, language, edit_url (empty if the item cannot be edited here), site_url (the page of the item, at the comment)
	 */
	protected function getCommentedItem($row)
	{
		if (!(int) $row->content_id)
		{
			return null;
		}

		$db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select('i.*')
			->select('CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug')
			->from('#__content AS i')
			->leftJoin('#__categories AS c ON i.catid = c.id')
			->where('i.id = ' . (int) $row->content_id);
		$item = $db->setQuery($query)->loadObject();

		if (!$item)
		{
			return null;
		}

		// The page of the item in its own language
		$url       = FlexicontentHelperRoute::getItemRoute($item->id . ':' . $item->alias, $item->categoryslug, 0, $item);
		$languages = FLEXIUtilities::getLanguages();

		if ($item->language !== '*' && isset($languages->{$item->language}))
		{
			$url .= '&lang=' . $languages->{$item->language}->sef;
		}

		$app      = Factory::getApplication();
		$user     = $app->getIdentity();
		$can_edit = $user->authorise('core.edit', 'com_content.article.' . (int) $item->id)
			|| ($user->authorise('core.edit.own', 'com_content.article.' . (int) $item->id) && (int) $item->created_by === (int) $user->id);

		return (object) array(
			'id'       => (int) $item->id,
			'title'    => (string) $item->title,
			'language' => (string) $item->language,
			'edit_url' => $can_edit ? 'index.php?option=com_flexicontent&task=items.edit&view=item&id=' . (int) $item->id : '',
			'site_url' => flexicontent_html::getSefUrl($url . '&preview=2') . '#fcdc-c-' . (int) $row->id,
		);
	}


	/**
	 * The field of a comment: its label and its mode (comments or questions)
	 */
	protected function getField($row)
	{
		$db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$field = $db->setQuery('SELECT id, label, attribs FROM #__flexicontent_fields WHERE id = ' . (int) $row->field_id)->loadObject();

		if (!$field)
		{
			return null;
		}

		$params = json_decode((string) $field->attribs, true);
		$mode   = is_array($params) && ($params['dc_mode'] ?? '') === FlexicontentDiscussion::MODE_QUESTIONS ? 'QUESTIONS' : 'COMMENTS';

		return (object) array(
			'id'    => (int) $field->id,
			'title' => Text::_($field->label),
			'mode'  => Text::_('FLEXI_DC_CFG_MODE_' . $mode),
		);
	}


	/**
	 * The comment that a reply answers: its author and the start of its text, with a link to edit it
	 */
	protected function getParentComment($row)
	{
		if (!(int) $row->parent_id)
		{
			return null;
		}

		$parent = FlexicontentDiscussion::getComment((int) $row->parent_id);

		if (!$parent)
		{
			return (object) array('id' => (int) $row->parent_id, 'found' => false, 'approved' => true, 'author' => '', 'text' => '', 'edit_url' => '');
		}

		$text = trim(FlexicontentDiscussionBBCode::plain($parent->text));

		return (object) array(
			'id'       => (int) $parent->id,
			'found'    => true,
			'approved' => (bool) (int) $parent->approved,
			'author'   => (string) ($parent->author_name ?: Text::_('FLEXI_DC_GUEST')),
			'text'     => StringHelper::strlen($text) > 120 ? StringHelper::substr($text, 0, 120) . '...' : $text,
			'edit_url' => 'index.php?option=com_flexicontent&task=discussions.edit&view=discussion&id=' . (int) $parent->id,
		);
	}


	/**
	 * The user account of a comment
	 *
	 * @return  object   id (0: a guest), found (the account exists), name, username, edit_url (empty if the account cannot be edited here)
	 */
	protected function getAuthor($row)
	{
		$author = (object) array('id' => (int) ($row->user_id ?? 0), 'found' => false, 'name' => '', 'username' => '', 'edit_url' => '');

		if (!$author->id)
		{
			return $author;
		}

		$db      = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$account = $db->setQuery('SELECT name, username FROM #__users WHERE id = ' . $author->id)->loadObject();

		if (!$account)
		{
			return $author;
		}

		$author->found    = true;
		$author->name     = (string) $account->name;
		$author->username = (string) $account->username;

		$app  = Factory::getApplication();
		$user = $app->getIdentity();

		// Like the users manager of Joomla: only a Super User can edit the account of a Super User
		if ($user->authorise('core.manage', 'com_users') && $user->authorise('core.edit', 'com_users')
			&& ($user->authorise('core.admin')
				|| !Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($author->id)->authorise('core.admin')))
		{
			$author->edit_url = 'index.php?option=com_users&task=user.edit&id=' . $author->id;
		}

		return $author;
	}


	/**
	 * Data of the translations blocks of the form: the field of the comment must have multilingual comments
	 */
	protected function prepareTranslations($row, $model)
	{
		$this->translation_languages = array();
		$this->translations          = array();

		if (!$row->id || !$model->canManage)
		{
			return;
		}

		$item  = FlexicontentDiscussion::loadItem((int) $row->content_id);
		$field = $item ? FlexicontentDiscussion::loadField((int) $row->field_id, $item) : null;

		if (!$field || !FlexicontentDiscussion::multilang($field))
		{
			return;
		}

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/reviewtranslator.php';

		$app    = Factory::getApplication();
		$stored = FlexicontentCommentTranslations::load($row->id)[(int) $row->id] ?? array();

		// Values that could not be saved, they are displayed again
		$posted = $app->getUserState('com_flexicontent.edit.discussion.translations');
		$posted = $posted && $posted['id'] === (int) $row->id ? $posted['values'] : array();
		$app->setUserState('com_flexicontent.edit.discussion.translations', null);

		foreach (FlexicontentCommentTranslations::getLanguages() as $tag => $language)
		{
			// The language of the original is not a translation
			if (FlexicontentCommentTranslations::sameLanguage((string) $row->language, $tag))
			{
				continue;
			}

			$translation = $stored[$tag] ?? null;

			$this->translation_languages[$tag] = $language;
			$this->translations[$tag] = (object) array(
				'status' => FlexicontentCommentTranslations::status($row, $translation),
				'text'   => (string) ($posted[$tag]['text'] ?? ($translation->text ?? '')),
				'engine' => (string) ($translation->engine ?? ''),
				'loaded' => FlexicontentCommentTranslations::hash($translation->text ?? ''),
			);
		}

		if ($this->translations)
		{
			FlexicontentReviewTranslator::loadScript('comment');
		}
	}
}
