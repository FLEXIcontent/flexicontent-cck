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
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\String\StringHelper;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentViewBaseRecords' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/base/view_records.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

/**
 * HTML View class of the manager of the comments / questions ('discussion' fields)
 */
class FlexicontentViewDiscussions extends FlexicontentViewBaseRecords
{
	/**
	 * Columns are shown / hidden / moved in the browser (fc-table-tools.js)
	 */
	public function hideCol($colposition)
	{
		return '';
	}

	var $proxy_option   = null;
	var $title_propname = 'text';
	var $state_propname = 'state';
	var $db_tbl         = 'flexicontent_comments';
	var $name_singular  = 'discussion';

	public function display($tpl = null)
	{
		$app      = Factory::getApplication();
		$document = $app->getDocument();
		$cparams  = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$option   = $app->input->getCmd('option', '');
		$view     = $app->input->getCmd('view', '');

		$model   = $this->getModel();
		$model_s = $this->getModel($this->name_singular);

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/importjcomment.php';

		// Import from JComment
		if ($this->getLayout() === 'import')
		{
			return $this->displayImport($tpl);
		}


		/**
		 * Filters and ordering
		 */

		$filter_order     = $model->getState('filter_order');
		$filter_order_Dir = $model->getState('filter_order_Dir');

		$filter_state    = (string) $model->getState('filter_state');
		$filter_approved = (string) $model->getState('filter_approved');
		$filter_official = (string) $model->getState('filter_official');
		$filter_kind     = (string) $model->getState('filter_kind');
		$filter_translation = (string) $model->getState('filter_translation');
		$filter_lang     = (string) $model->getState('filter_lang');
		$filter_field    = (array) $model->getState('filter_field');
		$filter_item     = (array) $model->getState('filter_item');
		$filter_user     = (array) $model->getState('filter_user');
		$filter_thread   = (int) $model->getState('filter_thread');

		$count_filters = 0;

		foreach (array($filter_state, $filter_approved, $filter_official, $filter_kind, $filter_lang, $filter_translation) as $value)
		{
			$value !== '' && $count_filters++;
		}

		foreach (array($filter_field, $filter_item, $filter_user) as $value)
		{
			$value && $count_filters++;
		}


		$scope  = $model->getState('scope');
		$search = StringHelper::trim(StringHelper::strtolower((string) $model->getState('search')));


		/**
		 * CSS and JS
		 */

		$document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontentbackend.css', array('version' => FLEXI_VHASH));
		$document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/j4x.css', array('version' => FLEXI_VHASH));

		if ((int) $cparams->get('backend_filters_style', 1) === 1)
		{
			$document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontent_filters_modern.css', array('version' => FLEXI_VHASH));
		}

		flexicontent_html::loadFramework('select2');
		HTMLHelper::_('bootstrap.tooltip');

		$document->addScript(Uri::root(true) . '/components/com_flexicontent/assets/js/admin.js', array('version' => FLEXI_VHASH));
		$document->addScript(Uri::root(true) . '/components/com_flexicontent/assets/js/validate.js', array('version' => FLEXI_VHASH));


		/**
		 * Submenu and toolbar
		 */

		FLEXIUtilities::ManagerSideMenu('CanReviews');

		$doc_title = Text::_('FLEXI_DISCUSSIONS');
		\Joomla\CMS\Toolbar\ToolbarHelper::title($doc_title, 'comments');
		$document->setTitle($doc_title . ' - ' . $document->getTitle());

		$this->setToolbar();


		/**
		 * Data
		 */

		$filter_view = (string) $model->getState('filter_view');
		$rows        = $model->getItems();
		$rows        = $filter_view === 'list' ? $rows : static::threadOrder($rows ?: array());
		$contentRows = $model->getContentRows($rows);
		$pagination  = $this->get('Pagination');


		/**
		 * Filters
		 */

		$lists    = array();
		$onchange = 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();';

		$select = function ($label, $options, $name, $id, $value, $multiple = false, $active = false) use ($onchange) {
			$attribs = array('class' => $this->select_class, 'onchange' => $onchange);

			if ($multiple)
			{
				$attribs['multiple'] = 'multiple';
				$attribs['size']     = '3';
			}

			return $this->getFilterDisplay(array(
				'label' => $label,
				'label_extra_class' => $active ? ' fc-lbl-inverted' : '',
				'html' => HTMLHelper::_('select.genericlist', $options, $name, $attribs, 'value', 'text', $value, $id, false),
			));
		};

		$opt = function ($value, $text) {
			return HTMLHelper::_('select.option', $value, $text);
		};

		// Publication state
		$options = array($opt('', '-'));

		foreach ($model_s->supported_conditions as $value => $label)
		{
			$options[] = $opt($value, Text::_($label));
		}

		$lists['filter_state'] = $select(Text::_('FLEXI_STATE'), $options, 'filter_state', 'filter_state', $filter_state);

		// Approval
		$lists['filter_approved'] = $select(Text::_('FLEXI_DC_COL_APPROVED'),
			array($opt('', '-'), $opt('1', Text::_('JYES')), $opt('0', Text::_('FLEXI_DC_PENDING'))),
			'filter_approved', 'filter_approved', $filter_approved, false, $filter_approved !== '');

		// Answers of the item owner / official groups
		$lists['filter_official'] = $select(Text::_('FLEXI_DC_COL_OFFICIAL'),
			array($opt('', '-'), $opt('1', Text::_('JYES')), $opt('0', Text::_('JNO'))),
			'filter_official', 'filter_official', $filter_official, false, $filter_official !== '');

		// Comments / replies
		$lists['filter_kind'] = $select(Text::_('FLEXI_DC_FILTER_KIND'),
			array($opt('', '-'), $opt('top', Text::_('FLEXI_DC_FILTER_KIND_TOP')), $opt('reply', Text::_('FLEXI_DC_FILTER_KIND_REPLY'))),
			'filter_kind', 'filter_kind', $filter_kind, false, $filter_kind !== '');

		// State of the translations (texts of the reviews translations), when a field has multilingual comments
		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, 'en-GB', true);
		$app->getLanguage()->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, null, true);

		$lists['filter_translation'] = !static::anyMultilang() ? '' : $select(Text::_('FLEXI_REVIEW_FILTER_TRANSLATION'),
			array($opt('', '-'), $opt('missing', Text::_('FLEXI_REVIEW_FILTER_TRANSLATION_MISSING')),
				$opt('outdated', Text::_('FLEXI_REVIEW_FILTER_TRANSLATION_OUTDATED')), $opt('ok', Text::_('FLEXI_REVIEW_FILTER_TRANSLATION_OK'))),
			'filter_translation', 'filter_translation', $filter_translation, false, $filter_translation !== '');

		// Language
		$languages = FlexicontentCommentTranslations::getLanguages();
		$options   = array($opt('', '-'));

		foreach ($languages as $tag => $language)
		{
			$options[] = $opt($tag, $language->title);
		}

		$options[] = $opt('none', Text::_('FLEXI_DC_NO_LANGUAGE'));
		$lists['filter_lang'] = $select(Text::_('FLEXI_LANGUAGE'), $options, 'filter_lang', 'filter_lang', $filter_lang, false, $filter_lang !== '');

		// Fields
		$options = array();

		foreach ($model->getDiscussionFields() as $field)
		{
			$options[] = $opt($field->id, Text::_($field->label) . ' (' . $field->name . ')');
		}

		$lists['filter_field'] = $select(Text::_('FLEXI_FIELD'), $options, 'filter_field[]', 'filter_field', $filter_field, true, (bool) $filter_field);

		// Items
		$options = array();

		foreach ($model->getDiscussedItems() as $discussed)
		{
			$options[] = $opt($discussed->id, $discussed->title ?: Text::_('FLEXI_ID') . ': ' . $discussed->id);
		}

		$lists['filter_item'] = $select(Text::_('FLEXI_ITEM'), $options, 'filter_item[]', 'filter_item', $filter_item, true, (bool) $filter_item);

		// Authors
		$options = array();

		foreach ($model->getAuthors() as $author)
		{
			$options[] = $opt($author->id, $author->id ? ($author->name ?: Text::_('FLEXI_ID') . ': ' . $author->id) : Text::_('FLEXI_DC_GUEST'));
		}

		$lists['filter_user'] = $select(Text::_('FLEXI_USER'), $options, 'filter_user[]', 'filter_user', $filter_user, true, (bool) $filter_user);

		// Text search
		$scopes = null;
		$lists['scope']  = $this->getScopeSelectorDisplay($scopes, $scope);
		$lists['search'] = $search;

		$lists['order_Dir'] = $filter_order_Dir;
		$lists['order']     = $filter_order;


		/**
		 * Template data
		 */

		$this->count_filters = $count_filters;
		$this->filter_thread = $filter_thread;
		$this->filter_view   = $filter_view;
		$this->langs         = FLEXIUtilities::getLanguages('code');
		$this->languages     = $languages;
		$this->lists         = $lists;
		$this->rows          = $rows;
		$this->contentRows   = $contentRows;
		$this->pagination    = $pagination;
		$this->perms         = FlexicontentHelperPerm::getPerm();
		$this->option        = $option;
		$this->view          = $view;
		$this->state         = $this->get('State');
		$this->sidebar       = null;

		// Translations of the listed comments
		$this->multilang_fields = static::multilangFields();
		$this->reply_fields     = static::replyFields();
		$this->translations = FlexicontentCommentTranslations::load(array_map(function ($row) { return (int) $row->id; }, $rows ?: array()));

		parent::display($tpl);
	}


	/**
	 * Has a field multilingual comments (setting of the field, a type can change it but this is enough to offer the batch)
	 */
	protected static function anyMultilang()
	{
		return (bool) static::multilangFields();
	}


	/**
	 * The ids of the fields that have multilingual comments
	 */
	protected static function multilangFields()
	{
		static $ids = null;

		if ($ids !== null)
		{
			return $ids;
		}

		$ids  = array();
		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$rows = $db->setQuery('SELECT id, attribs FROM #__flexicontent_fields WHERE field_type = ' . $db->Quote('discussion'))->loadObjectList() ?: array();

		foreach ($rows as $row)
		{
			$params = json_decode((string) $row->attribs, true);

			if (is_array($params) && (int) ($params['dc_multilang'] ?? 0))
			{
				$ids[] = (int) $row->id;
			}
		}

		return $ids;
	}


	/**
	 * The ids of the published fields that have replies (the reply button of the list, the edit form checks it again)
	 */
	protected static function replyFields()
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/discussion.php';

		$ids  = array();
		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$rows = $db->setQuery('SELECT id, attribs FROM #__flexicontent_fields WHERE published = 1 AND field_type = ' . $db->Quote('discussion'))->loadObjectList() ?: array();

		foreach ($rows as $row)
		{
			$params = json_decode((string) $row->attribs, true);
			$params = is_array($params) ? $params : array();

			// The questions mode has one level of replies (the answers), the comments mode as many as configured
			if (($params['dc_mode'] ?? '') === FlexicontentDiscussion::MODE_QUESTIONS || (int) ($params['dc_reply_levels'] ?? 2) > 0)
			{
				$ids[] = (int) $row->id;
			}
		}

		return $ids;
	}


	/**
	 * Threads view: the rows of a thread come together (sorted by the model), put each reply right after
	 * the comment it answers, a reply whose comment is on another page stays where it is
	 */
	protected static function threadOrder(array $rows)
	{
		$ordered = array();
		$count   = count($rows);

		for ($i = 0; $i < $count; )
		{
			// The rows of one thread
			$thread = (int) $rows[$i]->thread_id ?: (int) $rows[$i]->id;
			$group  = array();

			while ($i < $count && ((int) $rows[$i]->thread_id ?: (int) $rows[$i]->id) === $thread)
			{
				$group[] = $rows[$i++];
			}

			$ids      = array();
			$children = array();
			$roots    = array();

			foreach ($group as $row)
			{
				$ids[(int) $row->id] = true;
			}

			foreach ($group as $row)
			{
				$parent = (int) $row->parent_id;

				$row->fc_parent_shown = $parent && isset($ids[$parent]);

				if ($row->fc_parent_shown)
				{
					$children[$parent][] = $row;
				}
				else
				{
					$roots[] = $row;
				}
			}

			$walk = function ($row) use (&$walk, &$ordered, $children)
			{
				$ordered[] = $row;

				foreach ($children[(int) $row->id] ?? array() as $child)
				{
					$walk($child);
				}
			};

			foreach ($roots as $n => $row)
			{
				$row->fc_thread_start = $n === 0;
				$walk($row);
			}
		}

		return $ordered;
	}


	/**
	 * The toolbar: approve, unapprove, state buttons, delete (trashed comments)
	 */
	function setToolbar()
	{
		$perms   = FlexicontentHelperPerm::getPerm();
		$model   = $this->getModel();
		$model_s = $this->getModel($this->name_singular);
		$contrl  = $this->ctrl . '.';

		$canManage = $perms->CanReviews;

		if ($canManage)
		{
			// A new comment, e.g. an answer of the seller written in the administration
			\Joomla\CMS\Toolbar\ToolbarHelper::addNew($contrl . 'add');

			\Joomla\CMS\Toolbar\ToolbarHelper::custom($contrl . 'approved', 'checkmark', '', 'FLEXI_DC_APPROVE', true);
			\Joomla\CMS\Toolbar\ToolbarHelper::custom($contrl . 'unapproved', 'cancel', '', 'FLEXI_DC_UNAPPROVE', true);

			$states_applicable = $model_s->supported_conditions;
			unset($states_applicable[-2]);

			if ((string) $model->getState('filter_state') === '-2')
			{
				\Joomla\CMS\Toolbar\ToolbarHelper::deleteList(Text::_('FLEXI_DC_DELETE_CONFIRM'), $contrl . 'remove');
			}
			else
			{
				$states_applicable['T'] = 0;
			}

			$this->addStateButtons($this->getStateButtons($states_applicable));
		}

		// Batch translation, when a field has multilingual comments
		if ($canManage && static::anyMultilang())
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/reviewtranslator.php';
			FlexicontentReviewTranslator::loadScript('comment');

			$btn_arr = array();

			foreach (array('all' => 'FLEXI_DC_BATCH_UNTRANSLATED', 'selected' => 'FLEXI_DC_BATCH_SELECTED') as $mode => $label)
			{
				$btn_arr[] = flexicontent_html::addToolBarButton(
					$label, 'translate_' . $mode, $full_js = "fcTranslate.batch('" . $mode . "')",
					$msg_alert = '', $msg_confirm = '',
					'', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
					$this->btn_sm_class . ' btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ ' . $this->btn_iv_class : '') . ' ' . $this->tooltip_class, $btn_icon = 'fa fa-language',
					'data-placement="right" title="' . flexicontent_html::encodeHTML(Text::_($label . '_DESC'), 2) . '"', $auto_add = 0, $tag_type = 'button'
				);
			}

			array_unshift($btn_arr, '
				<button type="button" id="toolbar-batch-translate" class="' . $this->btn_sm_class . ' dropdown-toggle btn-fcaction" data-toggle="dropdown" data-bs-toggle="dropdown">
					<span title="' . Text::_('FLEXI_DC_BATCH') . '" class="fa fa-language"></span>
					' . Text::_('FLEXI_DC_BATCH') . '
					<span class="caret"></span>
				</button>');
			flexicontent_html::addToolBarDropMenu($btn_arr, 'translate-btns-group', ' ');
		}

		if ($perms->CanConfig)
		{
			\Joomla\CMS\Toolbar\ToolbarHelper::preferences('com_flexicontent', 550, 940, 'Configuration');
		}

		/**
		 * Maintenance button (as in the reviews manager): the import of the comments of JComment, a tool that is used once,
		 * it is offered while JComment is installed and it can be run again (the comments already imported are skipped)
		 */
		$btn_arr = array();

		if ($canManage && FlexicontentDiscussionImportJcomment::available())
		{
			$btn_arr[] = flexicontent_html::addToolBarButton(
				'FLEXI_DC_IMPORT_JCOMMENT', 'import_jcomment',
				$full_js = "window.location.href='index.php?option=com_flexicontent&view=discussions&layout=import';",
				$msg_alert = '', $msg_confirm = '',
				'', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
				$this->btn_sm_class . ' btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ ' . $this->btn_iv_class : '') . ' ' . $this->tooltip_class, $btn_icon = 'icon-upload',
				'data-placement="right" title="' . flexicontent_html::encodeHTML(Text::_('FLEXI_DC_IMPORT_INTRO'), 2) . '"', $auto_add = 0, $tag_type = 'button'
			);
		}

		if ($btn_arr)
		{
			array_unshift($btn_arr, '
				<button type="button" id="toolbar-maintenance" class="' . $this->btn_sm_class . ' dropdown-toggle btn-fcaction" data-toggle="dropdown" data-bs-toggle="dropdown">
					<span title="' . Text::_('FLEXI_MAINTENANCE') . '" class="icon-tools"></span>
					' . Text::_('FLEXI_MAINTENANCE') . '
					<span class="caret"></span>
				</button>');
			flexicontent_html::addToolBarDropMenu($btn_arr, 'maintenance-btns-group', ' ');
		}
	}


	/**
	 * The page of the import from JComment
	 */
	protected function displayImport($tpl)
	{
		$app   = Factory::getApplication();
		$perms = FlexicontentHelperPerm::getPerm();

		if (!$perms->CanReviews)
		{
			$app->enqueueMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');
			$app->redirect('index.php?option=com_flexicontent');
		}

		FLEXIUtilities::ManagerSideMenu('CanReviews');

		$title = Text::_('FLEXI_DC_IMPORT_JCOMMENT');
		\Joomla\CMS\Toolbar\ToolbarHelper::title($title, 'upload');
		$app->getDocument()->setTitle($title . ' - ' . $app->getDocument()->getTitle());
		\Joomla\CMS\Toolbar\Toolbar::getInstance('toolbar')->appendButton('Link', 'arrow-left', Text::_('JTOOLBAR_BACK'), 'index.php?option=com_flexicontent&view=discussions');

		$app->getDocument()->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontentbackend.css', array('version' => FLEXI_VHASH));
		$app->getDocument()->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/j4x.css', array('version' => FLEXI_VHASH));

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$this->available = FlexicontentDiscussionImportJcomment::available();
		$this->stats     = $this->available ? FlexicontentDiscussionImportJcomment::stats() : array();
		$this->fields    = $db->setQuery('SELECT id, label, attribs FROM #__flexicontent_fields WHERE field_type = ' . $db->quote('discussion') . ' ORDER BY label')->loadObjectList() ?: array();
		$this->sidebar   = null;

		parent::display($tpl);
	}
}
