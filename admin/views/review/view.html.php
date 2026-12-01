<?php
/**
 * @package         FLEXIcontent
 * @version         3.3
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2018, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentViewBaseRecord' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/base/view_record.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

/**
 * HTML View class for the Review screen
 */
class FlexicontentViewReview extends FlexicontentViewBaseRecord
{
	var $proxy_option = null;

	/**
	 * Display the view
	 */
	public function display($tpl = null)
	{
		/**
		 * Initialize variables, flags, etc
		 */

		$app        = \Joomla\CMS\Factory::getApplication();
		$jinput     = $app->input;
		$jinput->set('browser_cachable', null);
		$app->allowCache(false);
		$app->setHeader('Cache-Control', 'private, no-store', true);

		$document   = \Joomla\CMS\Factory::getApplication()->getDocument();
		$user       = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db         = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$cparams    = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$perms      = FlexicontentHelperPerm::getPerm();

		// Get url vars and some constants
		$option     = $jinput->get('option', '', 'cmd');
		$view       = $jinput->get('view', '', 'cmd');
		$task       = $jinput->get('task', '', 'cmd');
		$controller = $jinput->get('controller', '', 'cmd');

		$isAdmin  = $app->isClient('administrator');
		$tmpl     =  $jinput->getCmd('tmpl');
		$isCtmpl  = $tmpl === 'component';

		$tip_class = ' hasTooltip';
		$manager_view = 'reviews';
		$ctrl = 'reviews';
		$js = '';


		/**
		 * Common view
		 */

		$this->prepare_common_fcview();


		/**
		 * Get record data, and check if record is already checked out
		 */

		// Get model and load the record data
		$model = $this->getModel();
		$row   = $this->get('Item');

		// Direct display requests must pass the same ACL check as the edit task.
		if (!$row || !$model->canEdit($row))
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
		}

		$isnew = ! $row->id;

		// Get \Joomla\CMS\Form\Form
		$form = $this->get('Form');

		if (!$form)
		{
			$app->enqueueMessage($model->getError(), 'warning');

			if ($jinput->getCmd('tmpl') !== 'component')
			{
				$app->redirect( 'index.php?option=com_flexicontent&view=' . $manager_view );
			}
			return;
		}

		// Fail if an existing record is checked out by someone else
		if ($row->id && $model->isCheckedOut($user->get('id')))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_( 'FLEXI_EDITED_BY_ANOTHER_ADMIN' ), 'warning');

			if ($jinput->getCmd('tmpl') !== 'component')
			{
				$app->redirect( 'index.php?option=com_flexicontent&view=' . $manager_view );
			}
			return;
		}


		/**
		 * Include needed files and add needed js / css files
		 */

		// Add css to document
		if ($isAdmin)
		{
			!\Joomla\CMS\Factory::getApplication()->getLanguage()->isRtl()
				? $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontentbackend.css', array('version' => FLEXI_VHASH))
				: $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontentbackend_rtl.css', array('version' => FLEXI_VHASH));
			!\Joomla\CMS\Factory::getApplication()->getLanguage()->isRtl()
				? $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/' . (FLEXI_J40GE ? 'j4x.css' : 'j3x.css'), array('version' => FLEXI_VHASH))
				: $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/' . (FLEXI_J40GE ? 'j4x_rtl.css' : 'j3x_rtl.css'), array('version' => FLEXI_VHASH));
		}
		else
		{
			!\Joomla\CMS\Factory::getApplication()->getLanguage()->isRtl()
				? $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontent.css', array('version' => FLEXI_VHASH))
				: $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontent_rtl.css', array('version' => FLEXI_VHASH));
		}

		// Add JS frameworks
		flexicontent_html::loadFramework('select2');
		flexicontent_html::loadFramework('flexi-lib');
		flexicontent_html::loadFramework('flexi-lib-form');

		// Load custom behaviours: form validation, popup tooltips
		\Joomla\CMS\HTML\HTMLHelper::_('behavior.formvalidator');
		\Joomla\CMS\HTML\HTMLHelper::_('bootstrap.tooltip');

		// Add js function to overload the joomla submitform validation
		$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/admin.js', array('version' => FLEXI_VHASH));
		$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/validate.js', array('version' => FLEXI_VHASH));


		/**
		 * Create the toolbar
		 */

		$toolbar = \Joomla\CMS\Toolbar\Toolbar::getInstance('toolbar');

		// Creation flag used to decide if adding save and new / save as copy buttons are allowed
		$cancreate = true;

		// SET toolbar title
		!$isnew
			? \Joomla\CMS\Toolbar\ToolbarHelper::title(\Joomla\CMS\Language\Text::_('FLEXI_EDIT_REVIEW'), 'reviewedit')
			: \Joomla\CMS\Toolbar\ToolbarHelper::title(\Joomla\CMS\Language\Text::_('FLEXI_NEW_REVIEW'), 'reviewadd');


		/**
		 * Apply buttons
		 */

		// Apply button
		$btn_arr = array();

		// Add ajax apply only for existing records
		if (!$isnew && $isAdmin)
		{
			$btn_name = 'apply_ajax';
			$btn_task = $ctrl.'.apply_ajax';

			$btn_arr[$btn_name] = flexicontent_html::addToolBarButton(
				'FLEXI_APPLY', $btn_name, $full_js="Joomla.submitbutton('".$ctrl.".apply_ajax')", $msg_alert='', $msg_confirm='',
				$btn_task, $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
				$btn_class=(FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon="icon-loop",
				'data-placement="bottom" title="'.\Joomla\CMS\Language\Text::_('FLEXI_FAST_SAVE_INFO', true).'"', $auto_add = 0);
		}

		// Apply & Reload button   ***   (Apply Type, is a special case of new that has not loaded custom fieds yet, due to type not defined on initial form load)
		if ($isAdmin && !$isCtmpl)
		{
			$btn_name = 'apply';
			$btn_task = $ctrl.'.apply';
			$btn_title = !$isnew ? 'FLEXI_APPLY_N_RELOAD' : 'FLEXI_ADD';

			//\Joomla\CMS\Toolbar\ToolbarHelper::apply($btn_task, $btn_title, false);

			$btn_arr[$btn_name] = flexicontent_html::addToolBarButton(
				$btn_title, $btn_name, $full_js="Joomla.submitbutton('".$btn_task."')", $msg_alert='', $msg_confirm='',
				$btn_task, $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
				$btn_class=(FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon="icon-save",
				'data-placement="right" title=""', $auto_add = 0);
		}

		flexicontent_html::addToolBarDropMenu(
			$btn_arr,
			'apply_btns_group',
			null,
			array('drop_class_extra' => (FLEXI_J40GE ? 'btn-success' : ''))
		);


		/**
		 * Save buttons
		 */

		$btn_arr = array();
		if (1)
		{
			$btn_name = 'save';
			$btn_task = $ctrl.'.save';

			//\Joomla\CMS\Toolbar\ToolbarHelper::save($btn_task);  //\Joomla\CMS\Toolbar\ToolbarHelper::custom( $btn_task, 'save.png', 'save.png', 'JSAVE', false );

			$btn_arr[$btn_name] = flexicontent_html::addToolBarButton(
				'JSAVE', $btn_name, $full_js="Joomla.submitbutton('".$ctrl.".save')", $msg_alert='', $msg_confirm='',
				$btn_task, $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
				$btn_class=(FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon="icon-save",
				'data-placement="bottom" title=""', $auto_add = 0);
			}


		// Add a save and new button, if user can create new records
		if (!$isCtmpl && $cancreate)
		{
			$btn_name = 'save2new';
			$btn_task = $ctrl.'.save2new';

			//\Joomla\CMS\Toolbar\ToolbarHelper::save2new($btn_task);  //\Joomla\CMS\Toolbar\ToolbarHelper::custom( $btn_task, 'savenew.png', 'savenew.png', 'FLEXI_SAVE_AND_NEW', false );

			$btn_arr[$btn_name] = flexicontent_html::addToolBarButton(
				'FLEXI_SAVE_AND_NEW', $btn_name, $full_js="Joomla.submitbutton('".$ctrl.".save2new')", $msg_alert='', $msg_confirm='',
				$btn_task, $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
				$btn_class= (FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon="icon-save-new",
				'data-placement="right" title="'.\Joomla\CMS\Language\Text::_('FLEXI_SAVE_AND_NEW_INFO', true).'"', $auto_add = 0);

			// Also if an existing item, can save to a copy
			if (!$isnew)
			{
				$btn_name = 'save2copy';
				$btn_task = $ctrl.'.save2copy';

				//\Joomla\CMS\Toolbar\ToolbarHelper::save2copy($btn_task);  //\Joomla\CMS\Toolbar\ToolbarHelper::custom( $btn_task, 'save2copy.png', 'save2copy.png', 'FLEXI_SAVE_AS_COPY', false );

				$btn_arr[$btn_name] = flexicontent_html::addToolBarButton(
					'FLEXI_SAVE_AS_COPY', $btn_name, $full_js="Joomla.submitbutton('".$ctrl.".save2copy')", $msg_alert='', $msg_confirm='',
					$btn_task, $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
					$btn_class= (FLEXI_J40GE ? ' _DDI_class_ btn-success ' : '') . ' ' . $this->tooltip_class, $btn_icon="icon-save-copy",
					'data-placement="right" title="'.\Joomla\CMS\Language\Text::_('FLEXI_SAVE_AS_COPY_INFO', true).'"', $auto_add = 0);
			}
		}

		flexicontent_html::addToolBarDropMenu(
			$btn_arr,
			'save_btns_group',
			null,
			array('drop_class_extra' => (FLEXI_J40GE ? 'btn-success' : ''))
		);


		// Cancel button, TODO frontend modal close
		$isnew
			? \Joomla\CMS\Toolbar\ToolbarHelper::cancel($ctrl.'.cancel', $isAdmin ? 'JTOOLBAR_CANCEL' : 'FLEXI_CANCEL')
			: \Joomla\CMS\Toolbar\ToolbarHelper::cancel($ctrl.'.cancel', $isAdmin ? 'JTOOLBAR_CLOSE' : 'FLEXI_CLOSE_FORM');

		// The reviewed item: its title, and the links to edit it and to view the review on the site
		$this->reviewed_item = $isnew ? null : $this->getReviewedItem($row);

		// The reviewer: a user account (name, link to edit it) or a guest
		$this->reviewer = $isnew ? null : $this->getReviewer($row);

		// Preview button
		if ($this->reviewed_item)
		{
			$previewlink = htmlspecialchars(json_encode($this->reviewed_item->site_url), ENT_QUOTES, 'UTF-8');
			$toolbar->appendButton( 'Custom', '
				<button class="preview btn btn-small btn-fcaction btn-info spaced-btn" onclick="window.open('.$previewlink.'); return false;">
					<span title="'.\Joomla\CMS\Language\Text::_('FLEXI_PREVIEW').'" class="icon-screen"></span>
					'.\Joomla\CMS\Language\Text::_('FLEXI_PREVIEW').'
				</button>', 'preview'
			);
		}


		/**
		 * Add inline js to head
		 */

		if ($js)
		{
			$document->addScriptDeclaration('FlexiForm.ready(function(){'
				.$js.
			'});');
		}


		/**
		 * Encode (UTF-8 charset) HTML entities form data so that they can be set as form field values
		 * NOTE: we will use \Joomla\CMS\Form\Form to output fields so this is redundant
		 */

		//\Joomla\CMS\Filter\OutputFilter::objectHTMLSafe( $row, ENT_QUOTES, $exclude_keys = '' );


		/**
		 * Assign variables to view
		 */

		$this->document = $document;
		$this->row      = $row;
		$this->form     = $form;
		$this->perms    = $perms;
		$this->cparams  = $cparams;
		$this->view     = $view;
		$this->controller = $controller;
		$this->_tmpl    = $tmpl;

		$this->prepareTranslations($row, $model);

		parent::display($tpl);
	}


	/**
	 * The item of a review
	 *
	 * @param   object   $row   The review
	 *
	 * @return  object|null   id, title, language, edit_url (empty if the item cannot be edited here), site_url (the page of the item, at the review)
	 */
	protected function getReviewedItem($row)
	{
		if (($row->type ?? 'item') !== 'item' || !(int) $row->content_id)
		{
			return null;
		}

		$db    = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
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

		// The page of the item in its own language (not the associated item of the default language of the site)
		$url       = FlexicontentHelperRoute::getItemRoute($item->id . ':' . $item->alias, $item->categoryslug, 0, $item);
		$languages = FLEXIUtilities::getLanguages();

		if ($item->language !== '*' && isset($languages->{$item->language}))
		{
			$url .= '&lang=' . $languages->{$item->language}->sef;
		}

		$app      = \Joomla\CMS\Factory::getApplication();
		$user     = $app->getIdentity();
		$can_edit = $app->isClient('administrator') && ($user->authorise('core.edit', 'com_content.article.' . (int) $item->id)
			|| ($user->authorise('core.edit.own', 'com_content.article.' . (int) $item->id) && (int) $item->created_by === (int) $user->id));

		return (object) array(
			'id'       => (int) $item->id,
			'title'    => (string) $item->title,
			'language' => (string) $item->language,
			'edit_url' => $can_edit ? 'index.php?option=com_flexicontent&task=items.edit&view=item&id=' . (int) $item->id : '',
			'site_url' => flexicontent_html::getSefUrl($url . '&preview=2') . '#review_' . (int) $row->id,
		);
	}


	/**
	 * The user account of a review
	 *
	 * @param   object   $row   The review
	 *
	 * @return  object   id (0: a guest), found (the account exists), name, username, edit_url (empty if the account cannot be edited here)
	 */
	protected function getReviewer($row)
	{
		$reviewer = (object) array('id' => (int) ($row->user_id ?? 0), 'found' => false, 'name' => '', 'username' => '', 'edit_url' => '');

		if (!$reviewer->id)
		{
			return $reviewer;
		}

		$db    = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select('name, username')
			->from('#__users')
			->where('id = ' . $reviewer->id);
		$account = $db->setQuery($query)->loadObject();

		if (!$account)
		{
			return $reviewer;
		}

		$reviewer->found    = true;
		$reviewer->name     = (string) $account->name;
		$reviewer->username = (string) $account->username;

		$app  = \Joomla\CMS\Factory::getApplication();
		$user = $app->getIdentity();

		// Like the users manager of Joomla: only a Super User can edit the account of a Super User
		if ($app->isClient('administrator') && $user->authorise('core.manage', 'com_users') && $user->authorise('core.edit', 'com_users')
			&& ($user->authorise('core.admin')
				|| !\Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($reviewer->id)->authorise('core.admin')))
		{
			$reviewer->edit_url = 'index.php?option=com_users&task=user.edit&id=' . $reviewer->id;
		}

		return $reviewer;
	}


	/**
	 * Data of the translations blocks of the form, for reviews managers
	 *
	 * @param   object   $row     The review
	 * @param   object   $model   The review model
	 *
	 * @return  void
	 */
	protected function prepareTranslations($row, $model)
	{
		$this->translation_languages = array();
		$this->translations          = array();

		// Multilingual reviews are configured in the voting field, which can be customized per item type
		$db      = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$type_id = (int) $db->setQuery('SELECT type_id FROM #__flexicontent_items_ext WHERE item_id = ' . (int) ($row->content_id ?? 0))->loadResult();

		if (!flexicontent_html::reviewsMultilang($model->getVotingReviewsField((object) array('type_id' => $type_id))))
		{
			$this->form->removeField('language');
			return;
		}

		if (!$model->canManage)
		{
			return;
		}

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/reviewtranslations.php';
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/reviewtranslator.php';

		$app    = \Joomla\CMS\Factory::getApplication();
		$stored = $row->id ? (FlexicontentReviewTranslations::load($row->id)[$row->id] ?? array()) : array();

		// Values that could not be saved, they are displayed again
		$posted = $app->getUserState('com_flexicontent.edit.review.translations');
		$posted = $posted && $posted['id'] === (int) $row->id ? $posted['values'] : array();
		$app->setUserState('com_flexicontent.edit.review.translations', null);

		foreach (FlexicontentReviewTranslations::getLanguages() as $tag => $language)
		{
			// The language of the original is not a translation
			if ($tag === (string) ($row->language ?? ''))
			{
				continue;
			}

			$translation = $stored[$tag] ?? null;

			$this->translation_languages[$tag] = $language;
			$this->translations[$tag] = (object) array(
				'status' => FlexicontentReviewTranslations::status($row, $translation),
				'title'  => (string) ($posted[$tag]['title'] ?? ($translation->title ?? '')),
				'text'   => (string) ($posted[$tag]['text'] ?? ($translation->text ?? '')),
				'engine' => (string) ($translation->engine ?? ''),
				'loaded' => FlexicontentReviewTranslations::hash($translation->title ?? '', $translation->text ?? ''),
			);
		}

		if ($this->translations)
		{
			FlexicontentReviewTranslator::loadScript();
		}
	}
}
