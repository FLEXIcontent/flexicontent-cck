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
		'FlexicontentViewBaseRecords' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/base/view_records.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

/**
 * HTML View class for the Filemanager View
 */
class FlexicontentViewFilemanager extends FlexicontentViewBaseRecords
{
	var $proxy_option   = null;
	var $title_propname = 'filename';
	var $state_propname = 'published';
	var $db_tbl         = 'flexicontent_files';
	var $name_singular  = 'file';

	public function display($tpl = null)
	{
		/**
		 * Initialise variables
		 */

		global $globalcats;
		$app      = \Joomla\CMS\Factory::getApplication();
		$jinput   = $app->input;
		$document = \Joomla\CMS\Factory::getApplication()->getDocument();
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$cparams  = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();
		$db       = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$option   = $jinput->getCmd('option', '');
		$view     = $jinput->getCmd('view', '');
		$task     = $jinput->getCmd('task', '');
		$layout   = $jinput->getString('layout', 'default');

		$isAdmin  = $app->isClient('administrator');
		$isCtmpl  = $jinput->getCmd('tmpl') === 'component';

		// Some flags & constants
		$useAssocs = flexicontent_db::useAssociations();

		// Load Joomla language files of other extension
		if (!empty($this->proxy_option))
		{
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load($this->proxy_option, JPATH_ADMINISTRATOR, 'en-GB', true);
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load($this->proxy_option, JPATH_ADMINISTRATOR, null, true);
		}

		// Get model
		$model   = $this->getModel();
		$model_s = $this->getModel($this->name_singular);

		// Performance statistics
		if ($print_logging_info = $cparams->get('print_logging_info'))
		{
			global $fc_run_times;
		}

		$langs = FLEXIUtilities::getLanguages('code');
		/*
		$authorparams = flexicontent_db::getUserConfig($user->id);
		$allowed_langs = !$authorparams ? null : $authorparams->get('langs_allowed',null);
		$allowed_langs = !$allowed_langs ? null : FLEXIUtilities::paramToArray($allowed_langs);
		*/
		$allowed_langs = null;
		$display_file_lang_as = $cparams->get('display_file_lang_as', 3);


		// Get user's global permissions
		$perms = FlexicontentHelperPerm::getPerm();

		// Get field id and folder mode
		$fieldid = $view=='fileselement' ? $jinput->get('field', 0, 'int') : null;   // Force no field id for filemanager
		$folder_mode = 0;
		$assign_mode = 0;
		if ($fieldid)
		{
			$_fields = FlexicontentFields::getFieldsByIds(array($fieldid), false);
			if ( !empty($_fields[$fieldid]) )
			{
				$field = $_fields[$fieldid];
				$field->parameters = new \Joomla\Registry\Registry($field->attribs);

				if ( in_array($field->field_type, array('image')) )
				{
				 $folder_mode = $field->parameters->get('image_source')==0 ? 0 : 1;
				 $assign_mode = 1;
				}
				$layout = in_array($field->field_type, array('image', 'minigallery')) ? 'image' : $layout;
			}
			else
			{
				$fieldid = null;
			}
		}

		if (!$fieldid && $view === 'fileselement' && !$jinput->getCmd('isxtdbtn', ''))
		{
			jexit('<div class="alert alert-info">no valid field ID</div>');
		}

		$_view = $view . $fieldid;


		/**
		 * Get filters and ordering
		 */

		$count_filters = 0;

		// Order and order direction
		$filter_order      = $model->getState('filter_order');
		$filter_order_Dir  = $model->getState('filter_order_Dir');

		// Various filters
		$filter_state     = $model->getState('filter_state');
		$filter_access    = $model->getState('filter_access');
		$filter_lang      = $model->getState('filter_lang');
		$filter_url       = $model->getState('filter_url');
		$filter_secure    = $model->getState('filter_secure');
		$filter_stamp     = $model->getState('filter_stamp');

		$filter_ext       = $model->getState('filter_ext');
		$filter_uploader  = $model->getState('filter_uploader');
		$filter_item      = $model->getState('filter_item');

		$target_dir = $layout === 'image' ? 0 : 2;  // 0: Force media, 1: force secure, 2: allow selection
		$optional_cols = array('state', 'access', 'lang', 'hits', 'target', 'stamp', 'usage', 'uploader', 'upload_time', 'file_id', 'custom1', 'custom2');
		$cols = array();


		// Column disabling only applicable for FILESELEMENT view, with field in DB mode (folder_mode==0)
		if (!$folder_mode && $fieldid)
		{
			// Clear secure/media filter if field is not configured to use specific
			$target_dir = $field->parameters->get('target_dir', '');
			$filter_secure = !strlen($target_dir) || $target_dir!=2  ?  ''  :  $filter_secure;

			$filelist_cols = FLEXIUtilities::paramToArray( $field->parameters->get('filelist_cols', array('upload_time', 'hits')) );

		}


		/**
		 * Column selection of optional columns given
		 */

		if (!empty($filelist_cols))
		{
			foreach($filelist_cols as $col)
			{
				$cols[$col] = 1;
			}

			unset($cols['_SAVED_']);
		}

		/*
		 * Column selection of optional columns not given)
		 */

		// Filemanager view, add all columns
		elseif ($view === 'filemanager')
		{
			foreach($optional_cols as $col)
			{
				$cols[$col] = 1;
			}
		}

		// Fileselement view, add none of optional columns
		else ;

		if ($layout !== 'image')
		{
			if (strlen($filter_state)) $count_filters++;
			if (strlen($filter_access)) $count_filters++;
			if (strlen($filter_lang)) $count_filters++;
			if (strlen($filter_url)) $count_filters++;
			if (strlen($filter_stamp)) $count_filters++;
			if (strlen($filter_secure)) $count_filters++;
		}

		// ?? Force unsetting language and target_dir columns if LAYOUT is image file list
		else
		{
			unset($cols['lang']);
			unset($cols['target']);
		}

		// Custom file properties: DB columns (not available in folder mode), each one shown only if it is enabled
		require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/fileeditor.php';
		$custom_headings = $folder_mode ? array() : flexicontent_fileeditor::customListHeadings();
		foreach (array(1, 2) as $n)
		{
			if (!isset($custom_headings[$n])) unset($cols['custom' . $n]);
		}

		// Case of uploader column not applicable or not allowed
		if (!$folder_mode && !$perms->CanViewAllFiles) unset($cols['uploader']);

		if (strlen($filter_ext)) $count_filters++;
		if (strlen($filter_uploader)) $count_filters++;
		if (strlen($filter_item)) $count_filters++;

		$u_item_id = $view === 'fileselement' ? $app->getUserStateFromRequest( $option.'.'.$_view.'.u_item_id', 'u_item_id', 0, 'string' ) : null;


		// Text search
		$scope  = $model->getState('scope');
		$search = $model->getState('search');
		$search = StringHelper::trim(StringHelper::strtolower($search));


		// *** TODO: (enhancement) get recently deleted file(s), and remove their assignments from current form
		$delfilename = $app->getUserState('delfilename', null);
		$app->setUserState('delfilename', null);

		$upload_context = 'fc_upload_history.item_' . $u_item_id . '_field_' . $fieldid;
		$session_files = $session->get($upload_context, array());

		$pending_file_ids = !empty($session_files['ids_pending']) ? $session_files['ids_pending'] : array();
		$pending_file_names = !empty($session_files['names_pending']) ? $session_files['names_pending'] : array();

		$pending_file_names = array_flip($pending_file_names);


		/**
		 * Add css and js to document
		 */

		if ($layout !== 'indexer')
		{
			// Add css to document
			if ($isAdmin)
			{
				!\Joomla\CMS\Factory::getApplication()->getLanguage()->isRtl()
					? $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontentbackend.css', array('version' => FLEXI_VHASH))
					: $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontentbackend_rtl.css', array('version' => FLEXI_VHASH));
				!\Joomla\CMS\Factory::getApplication()->getLanguage()->isRtl()
					? $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/' . (FLEXI_J40GE ? 'j4x.css' : 'j3x.css'), array('version' => FLEXI_VHASH))
					: $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/' . (FLEXI_J40GE ? 'j4x_rtl.css' : 'j3x_rtl.css'), array('version' => FLEXI_VHASH));

				// Modern (multi-column) layout of the filters box, selected in component configuration
				if ((int) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('backend_filters_style', 1) === 1)
				{
					$document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontent_filters_modern.css', array('version' => FLEXI_VHASH));

					// Filter presets (stored in the browser)
					foreach (array('FLEXI_PRESET_SAVE', 'FLEXI_PRESET_SAVE_TITLE', 'FLEXI_PRESET_NAME', 'FLEXI_PRESET_MAX', 'FLEXI_PRESET_DELETE', 'FLEXI_PRESET_DELETE_CONFIRM', 'FLEXI_PRESET_HELP') as $_preset_txt)
					{
						\Joomla\CMS\Language\Text::script($_preset_txt);
					}
					$document->addScript(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/js/filter_presets.js', array('version' => FLEXI_VHASH), array('defer' => true));
				}
			}
			else
			{
				!\Joomla\CMS\Factory::getApplication()->getLanguage()->isRtl()
					? $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontent.css', array('version' => FLEXI_VHASH))
					: $document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/flexicontent_rtl.css', array('version' => FLEXI_VHASH));
			}

			// Fields common CSS
			$document->addStyleSheet(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/css/flexi_form_fields.css', array('version' => FLEXI_VHASH));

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
		}


		/**
		 * Create Submenu & Toolbar
		 */

		// Create Submenu (and also check access to current view)
		if ($view !== 'fileselement')
		{
			FLEXIUtilities::ManagerSideMenu('CanFiles');
		}

		// Create document/toolbar titles
		$doc_title = \Joomla\CMS\Language\Text::_( 'FLEXI_FILEMANAGER' );
		$site_title = $document->getTitle();

		if ($view !== 'fileselement')
		{
			\Joomla\CMS\Toolbar\ToolbarHelper::title( $doc_title, 'files' );
		}

		$document->setTitle($doc_title .' - '. $site_title);

		// Create the toolbar
		$this->setToolbar();


		/**
		 * Get data from the model, note data retrieval must be before
		 * getTotal() and getPagination() because it also calculates total rows
		 */

		// DB mode
		if ( !$folder_mode )
		{
			$rows_pending = $view === 'fileselement'
				? $model->getDataPending()
				: false;

			if (empty($rows_pending))
			{
				$rows = $model->getData();
			}
			$img_folder = '';
		}

		// FOLDER mode
		else
		{
			$rows_pending = $view === 'fileselement'
				? $model->getFilesFromPath($u_item_id, $fieldid, null, true)
				: false;

			if (empty($rows_pending))
			{
				$rows = $model->getFilesFromPath($u_item_id, $fieldid, null, false);
			}
			$img_folder = $model->getFieldFolderPath($u_item_id, $fieldid);
		}


		// Clear pending
		unset($session_files['ids_pending']);
		unset($session_files['names_pending']);
		$session->set($upload_context, $session_files);

		// Create pagination object
		$pagination = $this->get('Pagination');

		$assigned_fields_labels = array('image'=>'image/gallery', 'file'=>'file', /*'minigallery'=>'minigallery'*/);
		$assigned_fields_icons = array('image'=>'picture_link', 'file'=>'page_link', /*'minigallery'=>'film_link'*/);


		// *** BOF FOLDER MODE specific ***


		/**
		 * FILE UPLOAD FORM
		 */

		$ffields = array();

		// Language form field
		$elementid = 'file-lang';
		$fieldname = 'file-lang';

		$ffields['file-lang'] = flexicontent_html::buildlanguageslist(
			$fieldname,
			array(
				'class' => $this->select_class,
			),
			'*',
			$display_file_lang_as,
			$allowed_langs,
			$published_only = false
		);


		// Access level form field
		$elementid = 'file-access';
		$fieldname = 'file-access';

		$options = \Joomla\CMS\HTML\HTMLHelper::_('access.assetgroups');

		$ffields['file-access'] = \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist',
			$options,
			$fieldname,
			array(
				'class' => $this->select_class,
			),
			'value',
			'text',
			null,
			$elementid,
			$translate = true
		);


		/**
		 * Create List Filters
		 */

		$lists = array();


		// Build publication state filter
		//$options = \Joomla\CMS\HTML\HTMLHelper::_('jgrid.publishedOptions');
		$options = array();

		$options[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  '', '-'/*\Joomla\CMS\Language\Text::_( 'FLEXI_SELECT_STATE' )*/ );
		$options[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'P', \Joomla\CMS\Language\Text::_( 'FLEXI_PUBLISHED' ) );
		$options[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'U', \Joomla\CMS\Language\Text::_( 'FLEXI_UNPUBLISHED' ) );
		//$options[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'A', \Joomla\CMS\Language\Text::_( 'FLEXI_ARCHIVED' ) );
		//$options[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'T', \Joomla\CMS\Language\Text::_( 'FLEXI_TRASHED' ) );

		$fieldname = 'filter_state';
		$elementid = 'filter_state';
		$value     = $filter_state;

		$lists[$elementid] = $this->getFilterDisplay(array(
			'label' => \Joomla\CMS\Language\Text::_('FLEXI_STATE'),
			'html' => \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist',
				$options,
				$fieldname,
				array(
					'class' => $this->select_class,
					'size' => '1',
					'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
				),
				'value',
				'text',
				$value,
				$elementid,
				$translate = true
			),
		));


		// Build access level filter
		$options = \Joomla\CMS\HTML\HTMLHelper::_('access.assetgroups');
		array_unshift($options, \Joomla\CMS\HTML\HTMLHelper::_('select.option', '', '-'/*'JOPTION_SELECT_ACCESS'*/));

		$fieldname = 'filter_access';
		$elementid = 'filter_access';
		$value     = $filter_access;

		$lists[$elementid] = $this->getFilterDisplay(array(
			'label' => \Joomla\CMS\Language\Text::_('FLEXI_ACCESS'),
			'html' => \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist',
				$options,
				$fieldname,
				array(
					'class' => $this->select_class,
					'size' => '1',
					'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
				),
				'value',
				'text',
				$value,
				$elementid,
				$translate = true
			),
		));


		// Build language filter
		$lists['filter_lang'] = $this->getFilterDisplay(array(
			'label' => \Joomla\CMS\Language\Text::_('FLEXI_LANGUAGE'),
			'html' => flexicontent_html::buildlanguageslist(
				'filter_lang',
				array(
					'class' => $this->select_class,
					'size' => '1',
					'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
				),
				$filter_lang,
				'-'
			)
		));


		if ($layout !== 'image' || $view !== 'fileselement')
		{
			// Build url/file filter
			$url 	= array();
			$url[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  '', '-'/*\Joomla\CMS\Language\Text::_( 'FLEXI_ALL_FILES' )*/ );
			$url[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'F', \Joomla\CMS\Language\Text::_( 'FLEXI_FILE' ) );
			$url[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'U', \Joomla\CMS\Language\Text::_( 'FLEXI_URL' ) );

			$lists['filter_url'] = $this->getFilterDisplay(array(
				'label' => \Joomla\CMS\Language\Text::_('FLEXI_ALL_FILES'),
				'html' => \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist',
					$url,
					'filter_url',
					array(
						'class' => $this->select_class,
						'size' => '1',
						'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
					),
					'value',
					'text',
					$filter_url
				)
			));


			// Build stamp filter
			$stamp 	= array();
			$stamp[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  '', '-'/*\Joomla\CMS\Language\Text::_( 'FLEXI_ALL_FILES' )*/ );
			$stamp[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'N', \Joomla\CMS\Language\Text::_( 'FLEXI_NO' ) );
			$stamp[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'Y', \Joomla\CMS\Language\Text::_( 'FLEXI_YES' ) );

			$lists['filter_stamp'] = $this->getFilterDisplay(array(
				'label' => \Joomla\CMS\Language\Text::_('FLEXI_DOWNLOAD_STAMPING'),
				'html' => \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist',
					$stamp,
					'filter_stamp',
					array(
						'class' => $this->select_class,
						'size' => '1',
						'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
					),
					'value',
					'text',
					$filter_stamp
				)
			));
		}


		// Build content item id filter
		$lists['item_id'] = $this->getFilterDisplay(array(
			'label' => \Joomla\CMS\Language\Text::_('Item id'),
			'html' => '<input type="text" name="item_id" size="1" class="inputbox" onchange="if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform()" value="'.$filter_item.'" />',
		));


		// Build target folder (secure / media) filter
		$_secure_info = '<i data-placement="bottom" class="icon-info hasTooltip" title="'.flexicontent_html::getToolTip('FLEXI_URL_SECURE', 'FLEXI_URL_SECURE_DESC', 1, 1).'"></i>';

		if ($target_dir==2)
		{
			$secure 	= array();
			$secure[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  '', '-'/*\Joomla\CMS\Language\Text::_( 'FLEXI_ALL_DIRECTORIES' )*/ );
			$secure[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'S', \Joomla\CMS\Language\Text::_( 'FLEXI_SECURE_DIR' ) );
			$secure[] 	= \Joomla\CMS\HTML\HTMLHelper::_('select.option',  'M', \Joomla\CMS\Language\Text::_( 'FLEXI_MEDIA_DIR' ) );

			$lists['filter_secure'] = $this->getFilterDisplay(array(
				'label' => $_secure_info . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_URL_SECURE'),
				'html' => \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist',
					$secure,
					'filter_secure',
					array(
						'class' => $this->select_class,
						'size' => '1',
						'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
					),
					'value',
					'text',
					$filter_secure
				)
			));
		}
		else
		{
			$lists['filter_secure'] = $this->getFilterDisplay(array(
				'label' => $_secure_info . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_URL_SECURE'),
				'html' => '<span class="badge bg-info badge-info">' . \Joomla\CMS\Language\Text::_($target_dir == 0 ? 'FLEXI_MEDIA_DIR' : 'FLEXI_SECURE_DIR') . '</span>',
			));
		}


		// Build extension filter
		$lists['filter_ext'] = $this->getFilterDisplay(array(
			'label' => \Joomla\CMS\Language\Text::_('FLEXI_ALL_EXT'),
			'html' => flexicontent_html::buildfilesextlist(
				'filter_ext',
				array(
					'class' => $this->select_class,
					'size' => '1',
					'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
				),
				$filter_ext,
				'-'
			)
		));


		// Build uploader filter
		if ($perms->CanViewAllFiles)
		{
			$lists['filter_uploader'] = $this->getFilterDisplay(array(
				'label' => \Joomla\CMS\Language\Text::_('FLEXI_ALL_UPLOADERS'),
				'html' => flexicontent_html::builduploaderlist(
					'filter_uploader',
					array(
						'class' => $this->select_class,
						'size' => '1',
						'onchange' => 'if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();',
					),
					$filter_uploader,
					'-'
				)
			));
		}


		// Build text search scope
		$scopes = !$folder_mode ? null : array(
			'a.filename' => \Joomla\CMS\Language\Text::_('FLEXI_FILENAME'),
		);

		$lists['scope_tip'] = '';
		$lists['scope'] = $this->getScopeSelectorDisplay($scopes, $scope);
		$this->scope_title = isset($scopes[$scope]) ? $scopes[$scope] : reset($scopes);


		// Text search filter value
		$lists['search'] = $search;


		// Table ordering
		$lists['order_Dir'] = $filter_order_Dir;
		$lists['order']     = $filter_order;

		// Uploadstuff

		$require_ftp = !\Joomla\CMS\Client\ClientHelper::hasCredentials('ftp');


		/**
		 * Assign data to template
		 */

		$this->target_dir = $target_dir;
		$this->optional_cols = $optional_cols;
		$this->cols = $cols;
		$this->custom_headings = $custom_headings;
		$this->count_filters = $count_filters;

		$this->params      = $cparams;
		$this->ffields     = $ffields;
		$this->lists       = $lists;
		$this->rows        = $rows_pending ?: $rows;
		$this->is_pending  = $rows_pending ? true : false;
		$this->langs       = $langs;

		$this->folder_mode = $folder_mode;
		$this->assign_mode = $assign_mode;
		$this->pagination  = $pagination;

		$this->perms  = FlexicontentHelperPerm::getPerm();

		$this->CanFiles   = $perms->CanFiles;
		$this->CanUpload  = $perms->CanUpload;
		$this->CanViewAllFiles = $perms->CanViewAllFiles;

		$this->assigned_fields_labels = $assigned_fields_labels;
		$this->assigned_fields_icons  = $assigned_fields_icons;

		$this->require_ftp = $require_ftp;
		$this->layout  = $layout;
		$this->field   = !empty($field) ? $field : null;
		$this->fieldid = $fieldid;
		$this->u_item_id  = $u_item_id;
		$this->pending_file_names = $pending_file_names;

		$this->option = $option;
		$this->view   = $view;
		$this->state  = $this->get('State');

		if ($view === 'fileselement')
		{
			$this->img_folder = $img_folder;
			$this->thumb_w    = $thumb_w;
			$this->thumb_h    = $thumb_h;
			$this->targetid   = $targetid;
		}
		elseif (!$jinput->getCmd('nosidebar'))
		{
			$this->sidebar = null;

			if(FLEXI_J40GE) $this->sidebar = \Joomla\CMS\HTML\Helpers\Sidebar::render();
		}

		/**
		 * Render view's template
		 */

		if ( $print_logging_info ) { global $fc_run_times; $start_microtime = microtime(true); }

		if ($jinput->getString('fc_confirm_unlink'))
		{
			// Use the same confirmation in the manager, modal and template overrides.
			require JPATH_ADMINISTRATOR . '/components/com_flexicontent/views/filemanager/tmpl/unlink_confirmation.php';
			return;
		}
		parent::display($tpl);

		if ( $print_logging_info ) @$fc_run_times['template_render'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
	}



	/**
	 * Method to configure the toolbar for this view.
	 *
	 * @access	public
	 * @return	void
	 */
	function setToolbar()
	{
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$document = \Joomla\CMS\Factory::getApplication()->getDocument();
		$toolbar  = \Joomla\CMS\Toolbar\Toolbar::getInstance('toolbar');
		$perms    = FlexicontentHelperPerm::getPerm();
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();
		$useAssocs= flexicontent_db::useAssociations();

		$js = '';

		$contrl = $this->ctrl . '.';
		$contrl_s = $this->name_singular . '.';

		$loading_msg = flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_LOADING') .' ... '. \Joomla\CMS\Language\Text::_('FLEXI_PLEASE_WAIT'), 2);

		// Get if state filter is active
		$model   = $this->getModel();
		$model_s = $this->getModel($this->name_singular);
		$filter_state = $model->getState('filter_state');

		$hasCreate    = $perms->CanFiles;
		$hasEdit      = $perms->CanFiles;
		$hasEditState = $perms->CanFiles;
		$hasDelete    = $perms->CanFiles;
		$hasCopy      = $perms->CanFiles;


		if ($hasCreate)
		{
			// TODO add links to specific tabs
			//\Joomla\CMS\Toolbar\ToolbarHelper::addNew($contrl.'add');
		}

		if (0 && $hasEdit)
		{
			\Joomla\CMS\Toolbar\ToolbarHelper::editList($contrl.'edit');
		}

		//\Joomla\CMS\Toolbar\ToolbarHelper::deleteList(\Joomla\CMS\Language\Text::_('FLEXI_ARE_YOU_SURE'), 'filemanager.remove');

		/**
		 * Batch actions for the selected files: Change State, Access, Delete (dropdowns, like in the other managers)
		 */

		$mk_btn = function ($text, $name, $full_js, $task, $icon, $desc = '', $btn_class = 'btn-info') use ($contrl)
		{
			return flexicontent_html::addToolBarButton(
				$text, $name, $full_js,
				$msg_alert = \Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), $msg_confirm = '',
				$task, $extra_js = '', $btn_list = true, $btn_menu = true, $btn_confirm = false,
				$this->btn_sm_class . ' btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ ' . $btn_class : '') . ' ' . $this->tooltip_class, $icon,
				'data-placement="right" title="' . flexicontent_html::encodeHTML($desc, 2) . '"', $auto_add = 0, $tag_type = 'button'
			);
		};

		$mk_drop = function ($id, $icon, $text, $btn_arr, $group)
		{
			if (!count($btn_arr))
			{
				return;
			}

			$drop_btn = '
				<button id="' . $id . '" class="' . $this->btn_sm_class . ' dropdown-toggle btn-fcaction" data-toggle="dropdown" data-bs-toggle="dropdown">
					<span title="' . \Joomla\CMS\Language\Text::_($text) . '" class="' . $icon . '"></span>
					' . \Joomla\CMS\Language\Text::_($text) . '
					<span class="caret"></span>
				</button>';
			array_unshift($btn_arr, $drop_btn);
			flexicontent_html::addToolBarDropMenu($btn_arr, $group, ' ');
		};

		if ($hasEditState)
		{
			// Change state
			$btn_arr = array();
			$btn_arr[] = $mk_btn('FLEXI_PUBLISHED', 'publish', "Joomla.submitbutton('" . $contrl . "publish', 'adminForm', false); return false;", '', 'icon-publish', \Joomla\CMS\Language\Text::_('FLEXI_FILEMAN_BATCH_PUBLISH'));
			$btn_arr[] = $mk_btn('FLEXI_UNPUBLISHED', 'unpublish', "Joomla.submitbutton('" . $contrl . "unpublish', 'adminForm', false); return false;", '', 'icon-unpublish', \Joomla\CMS\Language\Text::_('FLEXI_FILEMAN_BATCH_UNPUBLISH'));
			$mk_drop('toolbar-changestate', 'icon-checkmark', 'FLEXI_CHANGE_STATE', $btn_arr, 'files_state_btns_group');

			if (\Joomla\CMS\Factory::getApplication()->getIdentity()->authorise('flexicontent.editfileproperties', 'com_flexicontent'))
			{
				// Access level
				$btn_arr = array();

				foreach (\Joomla\CMS\HTML\HTMLHelper::_('access.assetgroups') as $_level)
				{
					$set_js = "var f = document.getElementById('adminForm'); var access = f.elements.namedItem('batch_access');"
						. " if (!access) { access = document.createElement('input'); access.type = 'hidden'; access.name = 'batch_access'; f.append(access); } access.value = " . (int) $_level->value . ";"
						. " Joomla.submitbutton('" . $contrl . "access', 'adminForm', false); return false;";

					$btn_arr[] = $mk_btn(
						htmlspecialchars($_level->text, ENT_QUOTES, 'UTF-8'), 'access_' . (int) $_level->value, $set_js, '', 'icon-eye',
						\Joomla\CMS\Language\Text::_('FLEXI_FILEMAN_BATCH_ACCESS') . ': ' . $_level->text
					);
				}

				$mk_drop('toolbar-batchaccess', 'icon-eye', 'FLEXI_ACCESS', $btn_arr, 'files_access_btns_group');
			}

		}

		if ($hasDelete)
		{
			$btn_arr = array();
			$confirm_js = function ($msg_key) use ($contrl)
			{
				return "if (await FlexiForm.confirm('" . flexicontent_html::escapeJsText(\Joomla\CMS\Language\Text::_($msg_key), 'd') . "')) { Joomla.submitbutton('%s', 'adminForm', false); } return false;";
			};

			$btn_arr[] = $mk_btn(
				'FLEXI_DELETE', 'delete', sprintf($confirm_js('FLEXI_ARE_YOU_SURE'), $contrl . 'remove'), '', 'icon-remove',
				\Joomla\CMS\Language\Text::_('FLEXI_FILEMAN_DELETE_UNUSED_DESC'), 'btn-warning'
			);
			if ($user->authorise('flexicontent.deletefile', 'com_flexicontent') && $user->authorise('core.edit', 'com_content'))
			{
				$btn_arr[] = $mk_btn(
					'FLEXI_FILEMAN_REMOVE_ASSOC_DELETE', 'delete_unlink', sprintf($confirm_js('FLEXI_FILEMAN_REMOVE_ASSOC_DELETE_CONFIRM'), $contrl . 'removeunlink'), '', 'icon-unlink',
					\Joomla\CMS\Language\Text::_('FLEXI_FILEMAN_REMOVE_ASSOC_DELETE_DESC'), 'btn-danger'
				);
			}
			$mk_drop('toolbar-delete', 'icon-delete', 'FLEXI_DELETE', $btn_arr, 'files_delete_btns_group');
		}


		/**
		 * Maintenance button (Check-in, Verify Tag mappings, Assignments + Record)
		 */

		$btn_arr = array();

		//\Joomla\CMS\Toolbar\ToolbarHelper::checkin($contrl . 'checkin');
		$btn_task  = $contrl . 'checkin';
		$btn_arr[] = flexicontent_html::addToolBarButton(
			'JTOOLBAR_CHECKIN', $btn_name = 'checkin', $full_js = '',
			$msg_alert = '', $msg_confirm = '',
			$btn_task, $extra_js = '', $btn_list=true, $btn_menu=true, $btn_confirm=false,
			$this->btn_sm_class . ' btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ ' . $this->btn_iv_class : '') . ' ' . $this->popover_class, $btn_icon='icon-checkin',
			'data-placement="right" data-content="' . flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_MAINTENANCE_CHECKIN_DESC'), 2) . '"', $auto_add = 0, $tag_type='button'
		);

		if (\Joomla\CMS\Factory::getApplication()->isClient('administrator') && $user->authorise('core.admin', 'com_flexicontent'))
		{
			$btn_arr[] = flexicontent_html::addToolBarButton(
				'FLEXI_IMAGE_INDEX_TITLE', 'image_usage_index', "window.location.href='index.php?option=com_flexicontent&view=flexicontent&layout=imageindex'; return false;",
				'', '', '', '', false, true, false, 'btn btn-fcaction _DDI_class_', 'icon-database', '', 0, 'button'
			);
		}

		if ($perms->CanConfig)
		{
			$popup_load_url = \Joomla\CMS\Uri\Uri::base(true) . '/index.php?option=com_flexicontent&amp;view=filemanager&amp;layout=indexer&amp;tmpl=component&amp;indexer=filemanager_stats';
			$btn_text = \Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS') . ' (' . \Joomla\CMS\Language\Text::_('FLEXI_SIZE') . ', ' . \Joomla\CMS\Language\Text::_('FLEXI_USAGE') . ' )';
			$btn_name = 'index_files_stats';
			$full_js="if (!(await FlexiForm.confirm('" . str_replace('<br>', '\n', flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS_DESC'), 'd')) . "'))) return false; var url = this.dataset.taskurl; fc_showDialog(url, 'fc_modal_popup_container', 0, 550, 350, function(){document.body.innerHTML='<span class=\"fc_loading_msg\">"
						.$loading_msg."<\/span>'; window.location.reload(false)}, {'title': '".flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS'), 'd')."'}); return false;";
			$btn_arr[] = flexicontent_html::addToolBarButton(
				$btn_text, $btn_name, $full_js,
				$msg_alert = \Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), $msg_confirm = '',
				$btn_task='', $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
				'btn btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ ' : '') . $this->tooltip_class, 'icon-loop',
				'data-placement="right" data-taskurl="' . $popup_load_url .'" title="' . flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS_DESC'), 'd') . '"', $auto_add = 0, $tag_type='button')
				;

			$popup_load_url = \Joomla\CMS\Uri\Uri::base(true) . '/index.php?option=com_flexicontent&amp;view=filemanager&amp;layout=indexer&amp;tmpl=component&amp;indexer=filemanager_stats&amp;index_urls=1';
			$btn_text = \Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS') . ' (' . \Joomla\CMS\Language\Text::_('FLEXI_SIZE') . ', ' . \Joomla\CMS\Language\Text::_('FLEXI_USAGE') . ', ' . \Joomla\CMS\Language\Text::_('FLEXI_URL') . ' )';
			$btn_name = 'index_files_urls_stats';
			$full_js="if (!(await FlexiForm.confirm('" . str_replace('<br>', '\n', flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS_DESC'), 'd')) . "'))) return false; var url = this.dataset.taskurl; fc_showDialog(url, 'fc_modal_popup_container', 0, 550, 350, function(){document.body.innerHTML='<span class=\"fc_loading_msg\">"
						.$loading_msg."<\/span>'; window.location.reload(false)}, {'title': '".flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS'), 'd')."'}); return false;";
			$btn_arr[] = flexicontent_html::addToolBarButton(
				$btn_text, $btn_name, $full_js,
				$msg_alert = \Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), $msg_confirm = '',
				$btn_task='', $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
				'btn btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ ' : '') . $this->tooltip_class, 'icon-loop',
				'data-placement="right" data-taskurl="' . $popup_load_url .'" title="' . flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_INDEX_FILE_STATISTICS_DESC'), 'd') . '"', $auto_add = 0, $tag_type='button')
				;

			$popup_load_url = \Joomla\CMS\Uri\Uri::base(true) . '/index.php?option=com_flexicontent&amp;view=filemanager&amp;layout=indexer&amp;tmpl=component&amp;indexer=filemanager_stats&amp;index_urls=1';
			$btn_text = \Joomla\CMS\Language\Text::_('FLEXI_RECALCULATE_SIZES_SELECTED');
			$btn_name = 'recalc_sizes_selected';
			$no_selection_msg = flexicontent_html::escapeJsText(\Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), 'd');
			$confirm_msg      = flexicontent_html::escapeJsText(\Joomla\CMS\Language\Text::_('FLEXI_RECALCULATE_SIZES_SELECTED_DESC'), 'd');
			$dialog_title     = flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_RECALCULATE_SIZES_SELECTED'), 'd');
			$full_js = "var cid = Array.from(document.querySelectorAll('[name=\"cid[]\"]:checked'), input => input.value);"
				. " if (!cid.length) { FlexiForm.alert('" . $no_selection_msg . "'); return false; }"
				. " if (!(await FlexiForm.confirm('" . $confirm_msg . "'))) return false;"
				. " var url = this.dataset.taskurl + '&selected_ids=' + cid.join(',');"
				. " fc_showDialog(url, 'fc_modal_popup_container', 0, 550, 350, function(){document.body.innerHTML='<span class=\"fc_loading_msg\">" . $loading_msg . "<\\/span>'; window.location.reload(false)}, {'title': '" . $dialog_title . "'});"
				. " return false;";
			$btn_arr[] = flexicontent_html::addToolBarButton(
				$btn_text, $btn_name, $full_js,
				$msg_alert = '', $msg_confirm = '',
				$btn_task='', $extra_js='', $btn_list=false, $btn_menu=true, $btn_confirm=false,
				'btn btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ ' : '') . $this->tooltip_class, 'icon-loop',
				'data-placement="right" data-taskurl="' . $popup_load_url . '" title="' . flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_RECALCULATE_SIZES_SELECTED_DESC'), 'd') . '"', $auto_add = 0, $tag_type='button')
				;
		}

		if ($perms->CanConfig && \Joomla\CMS\Factory::getApplication()->getIdentity()->authorise('flexicontent.deletefile', 'com_flexicontent'))
		{
			$popup_load_url = \Joomla\CMS\Uri\Uri::base(true) . '/index.php?option=com_flexicontent&amp;view=filemanager&amp;layout=indexer&amp;tmpl=component&amp;indexer=orphans';
			$btn_name = 'delete_orphans';
			$full_js = "var url = this.dataset.taskurl; fc_showDialog(url, 'fc_modal_popup_container', 0, 650, 450, function(){document.body.innerHTML='<span class=\"fc_loading_msg\">"
						. $loading_msg . "<\/span>'; window.location.reload(false)}, {'title': '" . flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_ORPHANS_TITLE'), 'd') . "'}); return false;";
			$btn_arr[] = flexicontent_html::addToolBarButton(
				\Joomla\CMS\Language\Text::_('FLEXI_ORPHANS_TITLE'), $btn_name, $full_js,
				$msg_alert = '', $msg_confirm = '',
				$btn_task = '', $extra_js = '', $btn_list = false, $btn_menu = true, $btn_confirm = false,
				'btn btn-fcaction ' . (FLEXI_J40GE ? '_DDI_class_ btn-danger ' : '') . $this->tooltip_class, 'icon-trash',
				'data-placement="right" data-taskurl="' . $popup_load_url . '" title="' . flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_ORPHANS_DESC'), 'd') . '"', $auto_add = 0, $tag_type = 'button'
			);
		}

		if (count($btn_arr))
		{
			$drop_btn = '
				<button id="toolbar-maintenance" class="' . $this->btn_sm_class . ' dropdown-toggle btn-fcaction" data-toggle="dropdown" data-bs-toggle="dropdown">
					<span title="'.\Joomla\CMS\Language\Text::_('FLEXI_MAINTENANCE').'" class="icon-tools"></span>
					'.\Joomla\CMS\Language\Text::_('FLEXI_MAINTENANCE').'
					<span class="caret"></span>
				</button>';

			array_unshift($btn_arr, $drop_btn);
			flexicontent_html::addToolBarDropMenu($btn_arr, 'maintenance-btns-group', ' ');
		}


		/*$stats_indexer_errors = $session->get('filemanager.stats_indexer_errors', null, 'flexicontent');
		if ($stats_indexer_errors !== null)
		{
			foreach($stats_indexer_errors as $error_message)
			{
				\Joomla\CMS\Factory::getApplication()->enqueueMessage($error_message, 'warning');
			}
			$session->set('filemanager.stats_indexer_errors', null, 'flexicontent');
		}*/

		$error_count = $session->get('filemanager.stats_indexer.error_count', 0, 'flexicontent');
		if ($error_count)
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage('Could not calculate file stats for: ' . $error_count . ' cases (e.g. bad URLs)', 'warning');
			$session->set('filemanager.stats_indexer.error_count', null, 'flexicontent');

			if ($log_filename = $session->get('filemanager_stats_log_filename', null, 'flexicontent'))
			{
				\Joomla\CMS\Factory::getApplication()->enqueueMessage('You may see log file : <b>' . \Joomla\Filesystem\Path::clean(\Joomla\CMS\Factory::getApplication()->getConfig()->get('log_path') . DS . $log_filename) . '</b> for messages and errors', 'warning');
			}
		}
		$session->set('filemanager_stats_log_filename', null, 'flexicontent');


		$error_count = $session->get('mediadata.stats_indexer.error_count', 0, 'flexicontent');
		$file_count = $session->get('mediadata.stats_indexer.file_count', 0, 'flexicontent');
		if ($error_count || $file_count)
		{
			if ($error_count)
			{
				\Joomla\CMS\Factory::getApplication()->enqueueMessage('Please see mediadata logfile. Could not reprocess all preview files. Processed : ' . $error_count . ' / ' . $file_count .' files', 'warning');
			}
			$session->set('mediadata.stats_indexer.error_count', null, 'flexicontent');
			$session->set('mediadata.stats_indexer.file_count', null, 'flexicontent');

			if ($log_filename = $session->get('mediadata_stats_log_filename', null, 'flexicontent'))
			{
				\Joomla\CMS\Factory::getApplication()->enqueueMessage(
					($error_count ? '' : 'Please see mediadata logfile. Processed all ' . $file_count . '  preview files') .
					' You may see log file : <b>' . \Joomla\Filesystem\Path::clean(\Joomla\CMS\Factory::getApplication()->getConfig()->get('log_path') . DS . $log_filename) . '</b>' .
					($error_count ? ' for messages and errors' : ' for more information'),
					$error_count ? 'warning' : 'message'
				);
			}
		}
		$session->set('mediadata_stats_log_filename', null, 'flexicontent');


		if ($perms->CanConfig)
		{
			$fc_screen_width = (int) $session->get('fc_screen_width', 0, 'flexicontent');
			$_width  = ($fc_screen_width && $fc_screen_width-84 > 940 ) ? ($fc_screen_width-84 > 1400 ? 1400 : $fc_screen_width-84 ) : 940;
			$fc_screen_height = (int) $session->get('fc_screen_height', 0, 'flexicontent');
			$_height = ($fc_screen_height && $fc_screen_height-128 > 550 ) ? ($fc_screen_height-128 > 1000 ? 1000 : $fc_screen_height-128 ) : 550;
			\Joomla\CMS\Toolbar\ToolbarHelper::preferences('com_flexicontent', $_height, $_width, 'Configuration');
		}


		if ($js)
		{
			$document->addScriptDeclaration('
				FlexiForm.ready(function(){
					' . $js . '
				});
			');
		}
	}
}
