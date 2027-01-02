<?php
/**
 * @package         FLEXIcontent
 * @version         3.4
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2020, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Path;
use Joomla\Filesystem\Folder;

defined( '_JEXEC' ) or die( 'Restricted access' );
// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FCField'                           => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/fcfield/parentfield.php',
		'FlexicontentControllerFilemanager' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/controllers/filemanager.php',
		'FlexicontentModelFilemanager'      => JPATH_ADMINISTRATOR . '/components/com_flexicontent/models/filemanager.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

if (!defined('_FC_CONTINUE_'))  define('_FC_CONTINUE_', 1);
if (!defined('_FC_BREAK_'))  define('_FC_BREAK_', 2);
if (!defined('_FC_RETURN_'))  define('_FC_RETURN_', 3);

class plgFlexicontent_fieldsImage extends FCField
{
	static $field_types = null; // Automatic, do not remove since needed for proper late static binding, define explicitely when a field can render other field types
	var $task_callable = null;  // Field's methods allowed to be called via AJAX

	static $default_widths  = array('l' => 800,'m' => 400,'s' => 120,'b' => 40);
	static $default_heights = array('l' => 600,'m' => 300,'s' => 90,'b' => 30);

	// Tailles pour lesquelles une variante .webp est générée (pas 'b' = backend)
	static $webp_sizes = array('l', 'm', 's');

	// Set by the display code right before it calls rebuildThumbs(): that one call follows the 'thumb_refresh_limit' of the component
	private static $limit_next_refresh = false;

	// Seconds that this request has spent, under that limit, on thumbnails that were only older than their original
	private static $refresh_spent = 0.0;

	static $display_to_thumb_size = array(
		'display_backend_src' => 'b', 'display_small_src' => 's', 'display_medium_src' => 'm', 'display_large_src' => 'l', 'display_original_src' => 'o',
		'display_backend_thumb' => 'b', 'display_small_thumb' => 's', 'display_medium_thumb' => 'm', 'display_large_thumb' => 'l', 'display_original_thumb' => 'o',
	);
	static $index_to_thumb_size = array(-1 => 'b', 1 => 's', 2 => 'm', 3 => 'l', 4 => 'o');

	static $thumb_only_displays = array('display_backend_thumb' => 0, 'display_small_thumb' => 1, 'display_medium_thumb' => 2, 'display_large_thumb' => 3, 'display_original_thumb' => 4);
	static $value_only_displays = array('display_backend_src' => 0, 'display_small_src' => 1, 'display_medium_src' => 2, 'display_large_src' => 3, 'display_original_src' => 4);
	static $single_displays = array('display_single' => 0, 'display_single_total' => 1, 'display_single_link' => 2, 'display_single_total_link' => 3);
	static $js_added = array();

	// CSV importable format: tag name => value property, e.g. filename.webp{Alt}...{/Alt}{Title}...{/Title}
	static $csv_tags = array('Alt' => 'alt', 'Title' => 'title', 'Desc' => 'desc', 'Cust1' => 'cust1', 'Cust2' => 'cust2', 'Link' => 'urllink', 'MediaURL' => 'mediaurl');

	// ***
	// *** CONSTRUCTOR
	// ***

	public function __construct( &$subject, $params )
	{
		parent::__construct( $subject, $params );
	}



	// ***
	// *** DISPLAY methods, item form & frontend views
	// ***

	// Method to create field's HTML display for item form
	public function onDisplayField(&$field, &$item)
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;

		$field->label = $field->parameters->get('label_form') ? \Joomla\CMS\Language\Text::_($field->parameters->get('label_form')) : \Joomla\CMS\Language\Text::_($field->label);

		$use_ingroup = $field->parameters->get('use_ingroup', 0);
		if (!isset($field->formhidden_grp)) $field->formhidden_grp = $field->formhidden;
		if ($use_ingroup) $field->formhidden = 3;
		if ($use_ingroup && empty($field->ingroup)) return;
		$is_ingroup  = !empty($field->ingroup);

		// Initialize framework objects and other variables
		$document = Factory::getApplication()->getDocument();
		$cparams  = ComponentHelper::getParams( 'com_flexicontent' );
		$app  = Factory::getApplication();
		$user = Factory::getApplication()->getIdentity();

		// Execute once
		static $initialized = null;
		if ( !$initialized )
		{
			$initialized = 1;
			$this->_load_phpthumb();
		}

		$tooltip_class = 'hasTooltip';
		$add_on_class    = $cparams->get('bootstrap_ver', 2)==2  ?  'add-on' : 'input-group-addon';
		$input_grp_class = $cparams->get('bootstrap_ver', 2)==2  ?  'input-append input-prepend' : 'input-group';
		$btn_item_class  = $cparams->get('bootstrap_ver', 2)==2  ?  'btn' : 'btn btn-outline-secondary';
		$btn_group_class = $cparams->get('bootstrap_ver', 2)==2  ?  'btn-group' : 'btn-group';
		$form_font_icons = $cparams->get('form_font_icons', 1);
		$font_icon_class = $form_font_icons ? ' fcfont-icon' : '';
		$font_icon_class .= FLEXI_J40GE ? ' icon icon- ' : '';

		// Get a unique id to use as item id if current item is new
		$u_item_id = $item->id ? $item->id : substr(Factory::getApplication()->input->get('unique_tmp_itemid', '', 'string'), 0, 1000);

		// Check if using folder of original content being translated
		$of_usage = $field->untranslatable ? 1 : $field->parameters->get('of_usage', 0);
		$u_item_id = ($of_usage && $item->lang_parent_id && $item->lang_parent_id != $item->id)  ?  $item->lang_parent_id  :  $u_item_id;



		/**
		 * Number of values
		 */

		$multiple     = $use_ingroup || (int) $field->parameters->get('allow_multiple', 0);
		$max_values   = $use_ingroup ? 0 : (int) $field->parameters->get('max_values', 0);
		$required     = (int) $field->parameters->get('required', 0);
		$add_position = (int) $field->parameters->get('add_position', 3);

		// Classes for marking field required
		$required_class = $required ? ' required' : '';

		// If we are multi-value and not inside fieldgroup then add the control buttons (move, delete, add before/after)
		$add_ctrl_btns = !$use_ingroup && $multiple;
		$fields_box_placing = (int) $field->parameters->get('fields_box_placing', 1);

		$target_dir   = (int) $field->parameters->get('target_dir', 1);

		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;

		$jmedia_topdir    = self::mediaTopDirectory($field);
		$jmedia_subpath   = $field->parameters->get('jmedia_subpath', '');
		$jmedia_filetypes = $field->parameters->get('jmedia_filetypes', array('folders', 'images'));

		if (version_compare(\Joomla\CMS\Version::MAJOR_VERSION, '4', 'ge'))
		{
			// 0: images, 1: audios, 2: videos, 3: documents * 'folders' is always included in J4
			$mediaTypes = [];
			if (in_array('images', $jmedia_filetypes)) $mediaTypes[] = '0';
			if (in_array('audios', $jmedia_filetypes)) $mediaTypes[] = '1';
			if (in_array('videos', $jmedia_filetypes)) $mediaTypes[] = '2';
			if (in_array('docs',   $jmedia_filetypes)) $mediaTypes[] = '3';
			$mediaTypes = implode(',', $mediaTypes);  // * 'folders' is always included in J4
		}
		else {
			$fileTypes = implode(',', $jmedia_filetypes); // Supported values: 'folders,images,docs,videos' * audios will be ignored in J3
		}

		$all_media    = $field->parameters->get('list_all_media_files', 0);
		$unique_thumb_method = $field->parameters->get('unique_thumb_method', 0);
		$dir     = $field->parameters->get('dir');
		$dir_url = str_replace('\\', '/', $dir ?? '');


		// FLAG to indicate if images are shared across fields, has the effect of adding field id to image thumbnails
		$multiple_image_usages = $image_source === 0 && $all_media && $unique_thumb_method == 0;
		$extra_prefix = $multiple_image_usages  ?  'fld' . $field->id . '_'  :  '';

		$autoassign = (int) $field->parameters->get( 'autoassign', 1 );

		$thumb_size_resizer = (int) $field->parameters->get('thumb_size_resizer', 0);
		$thumb_size_default = (int) $field->parameters->get('thumb_size_default', 250);
		$thumb_method       = (int) $field->parameters->get('thumb_method', 1);
		$preview_thumb_w    = $preview_thumb_h = 600;

		// Optional properies configuration
		$linkto_url = (int) $field->parameters->get('linkto_url', 0);

		$usemediaurl = (int) $field->parameters->get('use_mediaurl', 0);
		$usealt      = (int) $field->parameters->get('use_alt', 0);
		$usetitle    = (int) $field->parameters->get('use_title', 0);
		$usedesc     = (int) $field->parameters->get('use_desc', 1);
		$usecust1    = (int) $field->parameters->get('use_cust1', 0);
		$usecust2    = (int) $field->parameters->get('use_cust2', 0);

		$mediaurl_usage = (int) $field->parameters->get('mediaurl_usage', 0);
		$alt_usage      = (int) $field->parameters->get('alt_usage', 0);
		$title_usage    = (int) $field->parameters->get('title_usage', 0);
		$desc_usage     = (int) $field->parameters->get('desc_usage', 0);
		$cust1_usage    = (int) $field->parameters->get('cust1_usage', 0);
		$cust2_usage    = (int) $field->parameters->get('cust2_usage', 0);

		$default_mediaurl = ($item->version == 0 || $mediaurl_usage > 0) ? $field->parameters->get( 'default_mediaurl', '' ) : '';
		$default_alt      = ($item->version == 0 || $alt_usage > 0) ? $field->parameters->get( 'default_alt', '' ) : '';
		$default_title    = ($item->version == 0 || $title_usage > 0) ? \Joomla\CMS\Language\Text::_($field->parameters->get( 'default_title', '' )) : '';
		$default_desc     = ($item->version == 0 || $desc_usage > 0) ? $field->parameters->get( 'default_desc', '' ) : '';
		$default_cust1    = ($item->version == 0 || $cust1_usage > 0) ? $field->parameters->get( 'default_cust1', '' ) : '';
		$default_cust2    = ($item->version == 0 || $cust2_usage > 0) ? $field->parameters->get( 'default_cust2', '' ) : '';

		// Only template overrides of the form layout copied from older versions read this flag: it keeps them on the Joomla media field
		$use_jformfields = true;

		// *** Calculate some configuration flags

		// Display properties box
		$none_props = !$linkto_url && !$usemediaurl && !$usealt && !$usetitle && !$usedesc && !$usecust1 && !$usecust2;

		// Inline uploaders flags
		$use_inline_uploaders = $image_source >= 0;
		$file_btns_position = (int) $field->parameters->get('file_btns_position', 0);


		// Intro / Full mode
		if ($image_source === -1)
		{
			$field->html = $use_ingroup ?
				array('<div class="alert alert-warning fc-small fc-iblock">Field is configured to use intro/full images, please disable use in group</div>') :
				'_INTRO_FULL_IMAGES_HTML_';
			return;
		}


		// Add JS /CSS for Media manager mode
		static $mm_mode_common_js_added = false;

		if ($image_source === -2 && !$mm_mode_common_js_added)
		{
			\Joomla\CMS\Form\FormHelper::loadFieldClass('media');   // \Joomla\CMS\Form\Field\MediaField

			$mm_mode_common_js_added = true;
		}


		// ***
		// *** Slider for files grid view
		// ***

		if ($use_inline_uploaders && $thumb_size_resizer)
		{
			flexicontent_html::loadFramework('nouislider');

			$resize_cfg = new stdClass();
			$resize_cfg->slider_name = 'fcfield-'.$field->id.'-uploader-thumb-size';
			$resize_cfg->element_selector = 'div.fcfield-'.$field->id.'-uploader-thumb-box';

			$resize_cfg->elem_container_selector = '.fcfieldval_container_'.$field->id.' .fc-image-card';
			$resize_cfg->element_selector = '.fcfieldval_container_'.$field->id.' div.fc_file_uploader ul.plupload_filelist > li';

			$resize_cfg->element_class_prefix = 'thumb_';
			$resize_cfg->values = array(90, 120, 150, 200, 250);
			$resize_cfg->labels = array();

			$thumb_size_default = $app->input->cookie->get($resize_cfg->slider_name . '-val', $thumb_size_default, 'int');
			$resize_cfg->initial_pos = (int) array_search($thumb_size_default, $resize_cfg->values);
			if ($resize_cfg->initial_pos === false)
			{
				$resize_cfg->initial_pos = 1;
			}
			$thumb_size_default = $resize_cfg->values[$resize_cfg->initial_pos];
			$app->input->cookie->set($resize_cfg->slider_name . '-val', $thumb_size_default);

			foreach($resize_cfg->values as $value) $resize_cfg->labels[] = $value .'x'. $value;

			$element_classes = array();
			foreach($resize_cfg->values as $value) $element_classes[] = $resize_cfg->element_class_prefix . $value;

			$element_class_list = implode(' ', $element_classes);
			$step_values = '[' . implode(', ', $resize_cfg->values) . ']';
			$step_labels = '["' . implode('", "', $resize_cfg->labels) . '"]';

			$thumb_size_slider_cfg = "{
					name: '".$resize_cfg->slider_name."',
					step_values: ".$step_values.",
					step_labels: ".$step_labels.",
					initial_pos: ".$resize_cfg->initial_pos.",
					start_hidden: false,
					element_selector: '".$resize_cfg->element_selector."',
					element_class_list: '',
					element_class_prefix: '',
					elem_container_selector: '".$resize_cfg->elem_container_selector."',
					elem_container_class: '".$element_class_list."',
					elem_container_prefix: '".$resize_cfg->element_class_prefix."'
				}";

			if (!defined('FLEXI_NO_SITE_ASSETS')) $document->getWebAssetManager()->addInlineScript("
			FlexiForm.ready(function()
			{
				fc_attachSingleSlider(".$thumb_size_slider_cfg.", ".$thumb_size_resizer.");
			});
			");
		}

		// Flag that indicates if field has values
		$has_values = count($field->value);

		// Initialise property with default value
		if (!$field->value || (count($field->value) === 1 && reset($field->value) === null))
		{
			$field->value = array();
			$field->value[0]['originalname'] = '';
			$field->value[0] = serialize($field->value[0]);
		}

		// CSS classes of value container
		$value_classes_base     = 'fcfieldval_container valuebox fcfieldval_container_'.$field->id;
		$value_classes_single   = $value_classes_base . ' fc-expanded' ;
		$value_classes_multiple = $value_classes_base . ($fields_box_placing ? ' floated' : '');

		// Field name and HTML TAG id
		$fieldname = 'custom['.$field->name.']';
		$elementid = 'custom_'.$field->name;

		// JS safe Field name
		$field_name_js = str_replace('-', '_', $field->name);


		// URL for modal fileselement view
		$filesElementURL =
			\Joomla\CMS\Uri\Uri::base(true).'/index.php?option=com_flexicontent&amp;view=fileselement&amp;tmpl=component&amp;layout=image'
			. '&amp;language=' . rawurlencode($app->getLanguage()->getTag())
			.'&amp;field='.$field->id.'&amp;u_item_id='.$u_item_id.'&amp;targetid=%s_existingname&amp;thumb_w='.$preview_thumb_w.'&amp;thumb_h='.$preview_thumb_h.'&amp;autoassign='.$autoassign
			.'&amp;'.\Joomla\CMS\Session\Session::getFormToken().'=1';

		$js = '
		var fc_field_dialog_handle_'.$field->id.';

		fcfield_image.debugToConsole["'.$field_name_js.'"] = 0;
		fcfield_image.use_native_apis["'.$field_name_js.'"] = 0;
		';
		$css = '';

		// Handle multiple records
		//if ($multiple)
		if (1)  // This if contains more than multile record handlings, TODO: split it
		{
			$config = array(
				'kind' => 'image', 'fieldKey' => $field_name_js,
				'defaults' => array('mediaurl' => $default_mediaurl ?? '', 'alt' => $default_alt ?? '', 'title' => $default_title ?? '', 'desc' => $default_desc ?? '', 'cust1' => $default_cust1 ?? '', 'cust2' => $default_cust2 ?? ''),
			);
			if (!defined('FLEXI_NO_SITE_ASSETS')) $document->addScript(\Joomla\CMS\Uri\Uri::root(true) . '/components/com_flexicontent/assets/js/media-repeater.js', array('version' => FLEXI_VHASH));
			$js .= $this->buildValueRepeater($field, $elementid, $fieldname, $max_values, $add_ctrl_btns, $config, 'fcfield_media_rows');

			$remove_button = '<button type="button" class="' . $btn_item_class . ' fcfield-delvalue ' . $font_icon_class . '" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_REMOVE_VALUE' ).'" onclick="deleteField'.$field->id.'(this);"></button>';
			$move2         = '<span class="' . $btn_item_class . ' fcfield-drag-handle ' . $font_icon_class . '" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_CLICK_TO_DRAG' ).'"></span>';
			$add_here = '';
			$add_here .= $add_position==2 || $add_position==3 ? '<button type="button" class="' . $btn_item_class . ' fcfield-insertvalue fc_before ' . $font_icon_class . '" onclick="addField'.$field->id.'(null, this.closest(\'ul\'), this.closest(\'li\'), {insert_before: 1});" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_ADD_BEFORE' ).'"></button> ' : '';
			$add_here .= $add_position==1 || $add_position==3 ? '<button type="button" class="' . $btn_item_class . ' fcfield-insertvalue fc_after ' . $font_icon_class . '"  onclick="addField'.$field->id.'(null, this.closest(\'ul\'), this.closest(\'li\'), {insert_before: 0});" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_ADD_AFTER' ).'"></button> ' : '';
		}

		// Field not multi-value
		if (!$multiple)
		{
			$remove_button = '';
			$move2         = '';
			$add_here = '';
			$js .= '';
			$css .= '';
		}


		// Add field's custom CSS / JS
		$js .= "
			/**
			 * Method Wrappers to class methods (used for compatibility)
			 */

			function fcfield_assignImage".$field->id."(tagid, file, preview_url, keep_modal, preview_caption)
			{
				fcfield_image.assignImage(tagid, file, preview_url, keep_modal, preview_caption, '".$field_name_js."');
			}

			/* Method used as callbacks of AJAX uploader */

			function fcfield_FileFiltered_".$field->id."(uploader, file)
			{
				fcfield_image.fileFiltered(uploader, file, '".$field_name_js."');
			}
			function fcfield_FileUploaded_".$field->id."(uploader, file, result)
			{
				fcfield_image.fileUploaded(uploader, file, result, '".$field_name_js."');
			}
		";
		$css .='';


		/**
		 * Load form JS
		 */

		// Add needed JS/CSS
		static $js_added = null;
		if ( $js_added === null )
		{
			$js_added = true;

			if (!defined('FLEXI_NO_SITE_ASSETS'))
			{
				\Joomla\CMS\Language\Text::script("FLEXI_FIELD_IMAGE_CLEAR_MEDIA_URL_FIRST", true);
				\Joomla\CMS\Language\Text::script("FLEXI_FIELD_IMAGE_ENTER_MEDIA_URL", true);
				\Joomla\CMS\Language\Text::script("FLEXI_FIELD_MEDIA_URL", true);
				\Joomla\CMS\Language\Text::script("FLEXI_ERROR", true);
			}

			flexicontent_html::loadFramework('flexi-lib');
			require_once JPATH_SITE . '/components/com_flexicontent/helpers/html/fcuploader.php';
			if (!\Joomla\CMS\HTML\HTMLHelper::getServiceRegistry()->hasService('fcuploader')) {
				\Joomla\CMS\HTML\HTMLHelper::getServiceRegistry()->register('fcuploader', 'JHtmlFcuploader');
			}
			flexicontent_html::loadFramework('media-field-controls');
			flexicontent_html::loadFramework('media-metadata');
			if (!defined('FLEXI_NO_SITE_ASSETS')) $document->getWebAssetManager()->registerAndUseScript('plg_flexicontent_fields_image.form', 'plugins/flexicontent_fields/image/js/form.js', array('version' => FLEXI_VHASH));
		}

		// Add field's CSS / JS
		if (!defined('FLEXI_NO_SITE_ASSETS'))
		{
			if ($js)  $document->getWebAssetManager()->addInlineScript($js);
			if ($css) $document->getWebAssetManager()->addInlineStyle($css);
		}


		/**
		 * Create field's HTML display for item form
		 */

		$field->html = array();
		$uploader_html_arr = array();

		$formlayout = $field->parameters->get('formlayout', '');
		$formlayout = $formlayout ? 'field_'.$formlayout : 'field_InlineBoxes';

		//$this->setField($field);
		//$this->setItem($item);
		//$this->displayField( $formlayout );

		include(self::getFormPath($this->fieldtypes[0], $formlayout));


		// Do not convert the array to string if field is in a group
		if ($use_ingroup);

		// Handle multiple records
		elseif ($multiple)
		{
			$field->html = !count($field->html) ? '' :
				'<li class="' . $value_classes_multiple . '">'.
				implode('</li><li class="' . $value_classes_multiple . '">', $field->html).
				'</li>';
			$field->html = '<ul class="fcfield-sortables" id="sortables_'.$field->id.'">' .$field->html. '</ul>';
			if (!$add_position) $field->html .= '
				<div class="'.$btn_group_class.' fc-xpended-btns">
					<button type="button" class="fcfield-addvalue ' . $font_icon_class . ' ' . $btn_item_class . '" onclick="addField'.$field->id.'(this.closest(\'.fc-xpended-btns\'));" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_ADD_TO_BOTTOM' ).'">
						'.\Joomla\CMS\Language\Text::_( 'FLEXI_ADD_VALUE' ).'
					</button>
				</div>';
		}

		// Handle single values
		else
		{
			// Because of JS seeking the parent containers, use UL/LI instead of DIV
			$field->html = !count($field->html) ? '' :
				'<li class="' . $value_classes_single . '">'.
				implode('</li><li class="' . $value_classes_single . '">', $field->html).
				'</li>';
			$field->html = '<ul class="fcfield-sortables" id="sortables_'.$field->id.'">' .$field->html. '</ul>';
		}


		// This is field HTML that is created regardless of values
		$non_value_html = '<input id="custom_'.$field_name_js.'" class="fc_hidden_value '.($use_ingroup ? '' : $required_class).'" type="text" name="__fcfld_valcnt__['.$field->name.']" value="'.($count_vals ? $count_vals : '').'" />';
		if ($use_ingroup)
		{
			$field->html[-1] = $non_value_html;
			if ($use_inline_uploaders && $uploader_html->thumbResizer)
			{
				$field->html[-1] = '<div class="label" style="float: left">' . $field->label . '</div>' . $uploader_html->thumbResizer . ' ' . $field->html[-1] . '<div class="clear"></div>';
			}
		}
		else
		{
			$field->html .= $non_value_html;
			if ($use_inline_uploaders && $uploader_html->thumbResizer)
			{
				$field->html = $uploader_html->thumbResizer . ' ' . $field->html;
			}
		}

		if ( !empty($skipped_vals) )
		{
			$app->enqueueMessage( \Joomla\CMS\Language\Text::sprintf('FLEXI_FIELD_IMAGE_EDIT_VALUES_SKIPPED', $field->label, implode(',',$skipped_vals)), 'notice' );
		}
	}


	// Method to create field's HTML display for frontend views
	public function onDisplayFieldValue(&$field, $item, $values = null, $prop = 'display')
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;

		$field->label = \Joomla\CMS\Language\Text::_($field->label);

		// Set field and item objects
		$this->setField($field);
		$this->setItem($item);


		/**
		 * One time initialization
		 */

		static $initialized = null;
		static $app, $document, $option, $format, $realview;

		if ($initialized === null)
		{
			$initialized = 1;

			$app       = Factory::getApplication();
			$document  = Factory::getApplication()->getDocument();
			$option    = $app->input->getCmd('option', '');
			$format    = $app->input->getCmd('format', 'html');
			$realview  = $app->input->getCmd('view', '');
		}

		// For legacy layouts
		$isItemsManager = static::$isItemsManager;
		$isHtmlViewFE   = static::$isHtmlViewFE;

		// Current view variable
		$view = $app->input->getCmd('flexi_callview', ($realview ?: 'item'));
		$sfx = $view === 'item' ? '' : '_cat';

		// Check if field should be rendered according to configuration
		if (!$this->checkRenderConds($prop, $view))
		{
			return;
		}

		// The current view is a full item view of the item
		$isMatchedItemView = static::$itemViewId === (int) $item->id;

		// Some variables
		$is_ingroup  = !empty($field->ingroup);
		$use_ingroup = $field->parameters->get('use_ingroup', 0);
		$multiple    = $use_ingroup || (int) $field->parameters->get( 'allow_multiple', 0 ) ;

		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;
		$target_dir   = (int) $field->parameters->get('target_dir', 1);

		// JS safe Field name
		$field_name_js = str_replace('-', '_', $field->name);


		$all_media    = $field->parameters->get('list_all_media_files', 0);
		$unique_thumb_method = $field->parameters->get('unique_thumb_method', 0);
		$dir          = $field->parameters->get('dir');
		$dir_url      = str_replace('\\', '/', $dir ?? '');

		// Check if using folder of original content being translated
		$of_usage = $field->untranslatable ? 1 : $field->parameters->get('of_usage', 0);
		$u_item_id = ($of_usage && $item->lang_parent_id && $item->lang_parent_id != $item->id)  ?  $item->lang_parent_id  :  $item->id;

		// FLAG to indicate if images are shared across fields, has the effect of adding field id to image thumbnails
		$multiple_image_usages = $image_source === 0 && $all_media && $unique_thumb_method == 0;
		$extra_prefix = $multiple_image_usages  ?  'fld' . $field->id . '_'  :  '';

		$usemediaurl      = (int) $field->parameters->get('use_mediaurl', 0);
		$mediaurl_usage   = (int) $field->parameters->get('mediaurl_usage', 0);
		$default_mediaurl = ($mediaurl_usage == 2) ? $field->parameters->get('default_mediaurl', '') : '';

		$usealt        = (int) $field->parameters->get('use_alt', 0);
		$alt_usage     = (int) $field->parameters->get('alt_usage', 0);
		$default_alt   = ($alt_usage == 2) ? $field->parameters->get('default_alt', '') : '';

		$usetitle      = (int) $field->parameters->get('use_title', 0);
		$title_usage   = (int) $field->parameters->get('title_usage', 0);
		$default_title = ($title_usage == 2) ? \Joomla\CMS\Language\Text::_($field->parameters->get('default_title', '')) : '';

		$usedesc       = (int) $field->parameters->get('use_desc', 1);
		$desc_usage    = (int) $field->parameters->get('desc_usage', 0);
		$default_desc  = ($desc_usage == 2) ? $field->parameters->get('default_desc', '') : '';

		$usecust1      = (int) $field->parameters->get('use_cust1', 0);
		$cust1_usage   = (int) $field->parameters->get('cust1_usage', 0);
		$default_cust1 = ($cust1_usage == 2) ? \Joomla\CMS\Language\Text::_($field->parameters->get('default_cust1', '')) : '';

		$usecust2      = (int) $field->parameters->get('use_cust2', 0);
		$cust2_usage   = (int) $field->parameters->get('cust2_usage', 0);
		$default_cust2 = ($cust2_usage == 2) ? \Joomla\CMS\Language\Text::_($field->parameters->get('default_cust2', '')) : '';


		/**
		 * Get common parameters like: itemprop, value's prefix (pretext), suffix (posttext), separator, value list open/close text (opentag, closetag)
		 * This will replace other field values and item properties, if such are found inside the parameter texts
		 */
		$common_params_array = $this->getCommonParams();
		extract($common_params_array);


		// ***
		// *** SETUP VALUES: retrieve, verify, load defaults, etc
		// ***

		$values = $values ? $values : $field->value;

		// Intro-full mode get their values from item's parameters
		if ($image_source === -1)
		{
			$values = array();

			// Use 'intro' image in multi-item listings
			switch ($view)
			{
				case 'item':
					$_image_name = $field->parameters->get('img-if-for-itemlist', '2') === '1' ? 'intro' : 'fulltext';
					break;

				case 'category':
					$_image_name = $field->parameters->get('img-if-for-catlist', '1') === '1' ? 'intro' : 'fulltext';
					break;

				case 'module':
				case 'sublist':
				default:
					$_image_name = $field->parameters->get('img-if-for-modlist', '1') === '1' ? 'intro' : 'fulltext';
					break;
			}

			if ($item->images)
			{
				if (!is_object($item->images))
				{
					try
					{
						$item->images = new \Joomla\Registry\Registry($item->images);
					}
					catch (Exception $e)
					{
						$item->images = flexicontent_db::check_fix_JSON_column('images', 'content', 'id', $item->id);
					}
				}

				$_image_path = $item->images->get('image_' . $_image_name, '');
				$_image_path = explode('#', $_image_path);
				$_image_path = $_image_path[0];

				// Use 'fulltext' image if 'intro' image is empty
				if (!$_image_path && $_image_name === 'intro')
				{
					$_image_name = 'fulltext';
					$_image_path = $item->images->get('image_' . $_image_name, '');
				}

				$image_IF = array();
				// field attributes (mode-specific)
				$image_IF['image_size']  = $_image_name;
				$image_IF['image_path']  = $_image_path;
				// field attributes (value)
				$image_IF['originalname'] = basename($_image_path);
				$image_IF['alt']   = $item->images->get('image_' . $_image_name.'_alt', '');
				$image_IF['title'] = $item->images->get('image_' . $_image_name.'_title', '');
				$image_IF['desc']  = $item->images->get('image_' . $_image_name.'_caption', '');
				$image_IF['cust1'] = '';
				$image_IF['cust2'] = '';
				$image_IF['urllink'] = '';
				$values = array(serialize($image_IF));
				//echo "<pre>"; print_r($image_IF); echo "</pre>"; exit;
			}
		}


		// CSV export in a format that the batch import tool can read back (see onBeforeSaveField)
		// Only the filename is exported, the image files are expected inside the root of the import media folder
		if ($prop === 'csv_export' && $field->parameters->get('csv_export_format', 'html') === 'importable')
		{
			$field->{$prop} = array();

			// Handle file-ids as values (DB-mode legacy values)
			$v = $values ? reset($values) : null;
			$files_data = $v && (string)(int)$v == $v ? $this->getFileData($values, $published = false) : array();

			foreach ((array) $values as $value)
			{
				if ((string)(int)$value == $value)
				{
					$value = array('originalname' => isset($files_data[$value]) ? $files_data[$value]->filename : '');
				}
				else
				{
					$array = $this->unserialize_array($value, $force_array=false, $force_value=false);
					$value = $array ?: array('originalname' => $value);
				}

				unset($value['default_image'], $value['image_path'], $value['image_size']);
				$csv_value = is_string($value['originalname'] ?? null) ? basename($value['originalname']) : '';

				// Add original image file to the ZIP file of the CSV export (if enabled), this may rename the file
				if (strlen($csv_value) && $image_source !== -1)
				{
					$csv_value = flexicontent_csvmedia::add('fcimport_media', $this->getThumbPaths($field, $item, $value)[0], $csv_value);
				}

				foreach (static::$csv_tags as $tag => $propname)
				{
					if (isset($value[$propname]) && strlen((string) $value[$propname]))
					{
						$csv_value .= '{' . $tag . '}' . $value[$propname] . '{/' . $tag . '}';
					}
				}

				if (strlen($csv_value) || $is_ingroup)
				{
					$field->{$prop}[] = $csv_value;
				}
			}

			if (!$is_ingroup)
			{
				$field->{$prop} = implode(ComponentHelper::getParams('com_flexicontent')->get('csv_export_field_multivalue_sep', '%%'), $field->{$prop});
			}

			return;
		}

		// Check for deleted image files or image files that cannot be thumbnailed,
		// rebuilding thumbnails as needed, and then assigning checked values to a new array
		$usable_values = array();

		if ($values)
		{
			// Handle file-ids as values
			$v = reset($values);
			if ((string)(int)$v == $v)
			{
				$files_data = $this->getFileData( $values, $published=false );
			}

			/**
			 * Iterate passing A REFERENCE of THE VALUE to rebuildThumbs() and other methods so that value can be modifled, and data like real image width, height can be added
			 */
			foreach ($values as $index => $value)
			{
				// Non-serialized values, e.g file ids as values (minigallery legacy field)
				if ((string)(int)$value == $value)
				{
					if (isset($files_data[$value]))
					{
						$value = array('originalname' => $files_data[$value]->filename);
					}
					else
					{
						$value = array('originalname' => null);
					}
					$values[$index] = serialize($value);
				}

				// Serialized value
				else
				{
					$array = $this->unserialize_array($value, $force_array=false, $force_value=false);
					$value = $array ?: array(
						'originalname' => $value
					);
				}

				if ($image_source !== -1)
				{
					unset($value['default_image'], $value['image_path'], $value['image_size']);
				}

				// Try to check / rebuild thumbnails
				self::$limit_next_refresh = true;
				if (plgFlexicontent_fieldsImage::rebuildThumbs($field, $value, $item))
				{
					$usable_values[$index] = serialize($value);
				}

				// In case of failed thumbnailing, add empty value if in fieldgroup
				else if ($is_ingroup)
				{
					$usable_values[$index] = array('originalname' => null);
				}
			}
		}
		$values = & $usable_values;


		// Allow for thumbnailing of the default image
		$field->using_default_value = false;

		/**
		 * Create default image to be used if  (a) no image assigned  OR  (b) images assigned have been deleted
		 */
		if ( !count($values))
		{
			//echo 'no values: '.$item->id.'<br>';
			$image_DF = array();

			// Holds complete relative path and indicates that it is default image for field
			$default_image = '';
			$default_image_custom = $field->parameters->get('default_image_custom', 0);
			if ($default_image_custom)
			{
				$default_image = $this->_get_custom_text($field, $item, 'default_image_custom');
			}

			if (!$default_image)
			{
				$_parts = explode('#', $field->parameters->get('default_image', ''));
				$default_image = $_parts[0];
			}

			if ($default_image)
			{
				$image_DF['default_image'] = $default_image;
				$image_DF['originalname']  = basename($default_image);

				// Also default image can (possibly) be used across multiple fields, so set flag to add field id to filenames of thumbnails
				$multiple_image_usages      = true;
				$extra_prefix               = 'fld' . $field->id . '_';
				$field->using_default_value = true;
				// field attributes (value)
				$image_DF['alt']          = $default_alt;
				$image_DF['title']        = $default_title;
				$image_DF['desc']         = $default_desc;
				$image_DF['cust1']        = $default_cust1;
				$image_DF['cust2']        = $default_cust2;
				$image_DF['urllink']      = '';

				// Create thumbnails for default image
				self::$limit_next_refresh = true;
				if ($this->rebuildThumbs($field, $image_DF, $item, true))
				{
					$values = array(serialize($image_DF));
				}
			}
			//print_r($values); echo '<br>';
		}


		// ***
		// *** Check for no values and no default value, and return empty display
		// ***

		if (empty($values))
		{
			$field->{$prop} = $is_ingroup ? array() : '';
			return;
		}

		// Assign (possibly) altered value array to back to the field
		$field->value = $values;  // This is not done for onDisplayFieldValue, TODO check if this is needed


		// ***
		// *** Default display method depends on view
		// ***

		if ($prop=='display' && ($view=='item' || $view=='category'))
		{
			$_method = $view === 'item'
				? $field->parameters->get('default_method_item', 'display')
				: $field->parameters->get('default_method_cat', 'display_single_total');
		}
		else
		{
			$_method = $prop;
		}
		$cat_link_single_to = $field->parameters->get( 'cat_link_single_to', 1) ;

		// Calculate some flags, SINGLE image display and Link-to-Item FLAG
		$isSingle = isset(self::$single_displays[$_method]);
		$linkto_item = $_method == 'display_link' || $_method == 'display_single_link' || $_method == 'display_single_total_link' || ($view!='item' && $cat_link_single_to && $isSingle);


		// ***
		// *** JS gallery configuration
		// ***

		$usepopup   = (int) $field->parameters->get( 'usepopup',  1 ) ; // use JS gallery
		$popuptype  = $field->parameters->get( 'popuptype', 1 ) ; // JS gallery type

		if (is_numeric($popuptype))
		{
			$popuptype = (int) $popuptype;
		}

		// Different for mobile clients
		$popuptype_mobile = $field->parameters->get( 'popuptype_mobile', $popuptype ) ;  // this defaults to desktop when empty

		if (is_numeric($popuptype_mobile))
		{
			$popuptype_mobile = (int) $popuptype_mobile;
		}

		$PPFX_ = static::$useMobile ? 'popuptype_mobile_' : 'popuptype_';
		$popuptype = static::$useMobile
			? $popuptype_mobile
			: $popuptype;

		// Enable/Disable GALLERY JS according to current view and according to other parameters
		$popupinview = FLEXIUtilities::paramToArray($field->parameters->get('popupinview', array('item', 'category',  'module', 'backend')));

		if (
			($view=='item' && !in_array('item', $popupinview)) ||
			($view=='category' && !in_array('category', $popupinview)) ||
			($view=='module' && !in_array('module', $popupinview)) ||
			(static::$isItemsManager && !in_array('backend', $popupinview)) ||
			$linkto_item ||
			$prop=='display_large' ||
			$prop=='display_original' ||
			$format !== 'html' ||
			$realview=='itemcompare'
		)
		{
			$usepopup = 0;
		}


		/**
		 * If using a non allowed gallery JS, then force fancybox
		 */

		// Only allow multibox, fancybox, glightbox in items manager
		$iManager_containers = array(1,4,11);

		// Display types that need special container are not allowed when field in a group
		$no_container_needed = array(1,2,3,4,6,11);

		if (
			(static::$isItemsManager && !in_array($popuptype, $iManager_containers)) ||
			($is_ingroup && is_numeric($popuptype) && !in_array($popuptype, $no_container_needed))
		)
		{
			$popuptype = 4;
		}


		// Optionally group images from all image fields of current item ... or of all items in view too
		$grouptype  = $field->parameters->get( 'grouptype', 1 ) ;

		// Needed by some js galleries
		$thumb_w_s = $field->parameters->get( 'w_s', 120);
		$thumb_h_s = $field->parameters->get( 'h_s',  90);
		$wl = $field->parameters->get( 'w_l', 800 );
		$hl = $field->parameters->get( 'h_l', 600 );


		// ***
		// *** Hovering ToolTip configuration
		// ***

		$uselegend = $field->parameters->get( 'uselegend', 1 ) ;
		$tooltip_class = 'hasTooltip';

		// Enable/disable according to current view
		$legendinview = FLEXIUtilities::paramToArray($field->parameters->get('legendinview', array('item', 'category')));

		if (
			($view=='item' && !in_array('item', $legendinview)) ||
			($view=='category' && !in_array('category', $legendinview)) ||
			(static::$isItemsManager && !in_array('backend', $legendinview))
		)
		{
			$uselegend = 0;
		}

		// Check only once per field, if tooltip JS is both needed and has been loaded
		static $tooltips_loaded = false;
		static $tooltips_checked = array();
		if ( !$tooltips_loaded && !isset($tooltips_checked[$field->id]) )
		{
			if ($uselegend)
			{
				$add_tooltips = ComponentHelper::getParams( 'com_flexicontent' )->get('add_tooltips', 1);
				if ($add_tooltips)
				{
					if (!defined('FLEXI_NO_SITE_ASSETS')) HTMLHelper::_('bootstrap.tooltip');
					$tooltips_loaded = true;
				}
			}
			$tooltips_checked[$field->id] = true;
		}


		// ***
		// *** Title/Description in inline thumbnails
		// ***

		$showtitle = $field->parameters->get('showtitle', 0);
		$showdesc  = $field->parameters->get('showdesc', 0);


		// ***
		// *** Link to URL configuration
		// ***

		$linkto_url	= (int) $field->parameters->get('linkto_url', 0);

		if ($linkto_url && $realview !== 'itemcompare')
		{
			$url_target = $field->parameters->get('url_target','_self');
			$isLinkToPopup = $format === 'html' && ($url_target=='multibox' || $url_target=='fancybox');

			// Force opening in new window in backend, if URL target is _self
			if (static::$isItemsManager && $url_target=='_self')
			{
				$url_target = "_blank";
			}

			// Linking to URL in popup, enable gallery JS and select appropriate gallery type
			if ($isLinkToPopup)
			{
				$usepopup = 1;
				if ($url_target === 'multibox') $popuptype = 1;
				if ($url_target === 'fancybox') $popuptype = 4;
			}

			// Not linking in popup, disable adding gallery JS
			else
			{
				$usepopup = 0;
			}
		}

		// Force Fancybox if using Media embeding, until we add support for more galleries ...
		// (glightbox = popuptype 11 supports media URLs / videos natively, so it is NOT forced)
		// (swiper    = popuptype 12 opens media URLs / videos through GLightbox natively, so it is NOT forced)
		elseif ($usemediaurl && !in_array($popuptype, array(11, 12)))
		{
			$popuptype = 4;
		}


		// ***
		// *** Social website sharing configuration
		// ***

		$useogp = (int) $field->parameters->get('useogp', 0);
		$ogpthumbsize = (int) $field->parameters->get('ogpthumbsize', 2);
		$ogplimit     = (int) $field->parameters->get('ogplimit', 1);


		// ***
		// *** Create thumb paths and thumb base URL
		// ***

		// *** Extra thumbnails sub-folder for various

		// Default value
		if ($field->using_default_value)
		{
			$extra_folder = '';
		}

		// Intro-full image mode
		elseif ($image_source === -1)
		{
			$extra_folder = flexicontent_images::thumbSubfolder('intro_full', $field->id, $image_IF['image_path']);
		}

		// Media manager mode, the sub-folder is calculated later inside value loop
		elseif ($image_source === -2)
		{
			$extra_folder = '';
		}

		// Various Folder-mode(s) ... TODO: $image_source > 1
		elseif ($image_source >= 1)
		{
			$extra_folder = 'item_'.$u_item_id.'_field_'.$field->id;  // Folder-mode 1
		}

		// DB-mode
		else
		{
			$extra_folder = '';
		}

		// Create thumbs/image Folder and URL paths
		$thumb_folder  = JPATH_SITE .DS. Path::clean( $dir .($extra_folder ? DS.$extra_folder : '') );
		$thumb_urlpath = $dir_url .($extra_folder ? '/'. $extra_folder : '');

		if ($field->using_default_value)
		{
			// default image of this field, these are relative paths up to site root
			$orig_urlpath  = str_replace('\\', '/', dirname($image_DF['default_image']));
		}

		// Intro-full image mode, image names are relative paths up to the site root
		elseif ($image_source === -1)
		{
			$orig_urlpath  = str_replace('\\', '/', dirname($image_IF['image_path']));
		}

		// Media manager mode, image names are paths relative to the site root
		elseif ($image_source === -2)
		{
			$orig_urlpath = array();  // calculate later inside value loop
		}

		// Various Folder-mode(s) ... TODO: $image_source > 1
		elseif ($image_source >= 1)
		{
			$orig_urlpath  = $thumb_urlpath . '/original';  // Folder-mode 1
		}

		// DB-mode
		else
		{
			$target_dir    = (int) $field->parameters->get('target_dir', 1);
			$orig_filepath = $target_dir
				? static::$cparams->get('file_path', 'components/com_flexicontent/uploads')
				: static::$cparams->get('media_path', 'components/com_flexicontent/medias');
			$orig_urlpath  = str_replace('\\', '/', $orig_filepath);
		}


		// ***
		// *** Initialize value handling arrays and loop's common variables
		// ***

		$field->thumbs_src['backend'] = array();
		$field->thumbs_src['small']   = array();
		$field->thumbs_src['medium']  = array();
		$field->thumbs_src['large']   = array();
		$field->thumbs_src['original']= array();
		$field->{"display_backend_src"} = array();
		$field->{"display_small_src"}   = array();
		$field->{"display_medium_src"}  = array();
		$field->{"display_large_src"}   = array();
		$field->{"display_original_src"}= array();

		$cust1_label = \Joomla\CMS\Language\Text::_('FLEXI_FIELD_IMG_CUST1');
		$cust2_label = \Joomla\CMS\Language\Text::_('FLEXI_FIELD_IMG_CUST2');

		// Decide thumbnail to use
		$thumb_size = 0;

		if (static::$isItemsManager)
		{
			$thumb_size = -1;
		}
		elseif ($view === 'category')
		{
			$thumb_size = $field->parameters->get('thumbincatview',1);
		}
		elseif ($view === 'item')
		{
			$thumb_size = $field->parameters->get('thumbinitemview',2);
		}

		// Cutoff title to a max length
		$alt_image_prefix = flexicontent_html::striptagsandcut($item->title, 60) . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_IMAGE') . ' ';



		// ***
		// *** Get layout name
		// ***

		// CASE 0: Add single image display information (e.g. image count)
		if ( $linkto_item )
		{
			$viewlayout = 'value_link_to_item';
		}

		// CASE 1: Handle linking to a URL instead of image zooming popup
		elseif ( $linkto_url )
		{
			$viewlayout = 'value_link_to_url';
		}

		// CASE 2: // No gallery JS ... just append inline info and apply pretext, posttext
		elseif ( !$usepopup )
		{
			$viewlayout = 'value_thumbnail_basic';
		}

		// CASE 3: // Built-in JS gallery
		elseif ( is_numeric($popuptype) )
		{
			$built_in_gallery_names = array(
				// Inline slideshow galleries
				5 => 'galleriffic',
				7 => 'elastislide',

				// Popup galleries
				1 => 'multibox',
				2 => 'rokbox',
				3 => 'jce_mediabox',
				4 => 'fancybox',
				6 => 'widgetkit',
				8 => 'photoswipe',
				9 => 'pannellum',
				10 => 'juxtapose',
				11 => 'glightbox',
				12 => 'swiper',
			);

			$viewlayout = isset($built_in_gallery_names[$popuptype])
				? 'value_gallery_' . $built_in_gallery_names[$popuptype]
				: 'value_thumbnail_basic';
		}

		// CASE 4: // Custom layout
		else
		{
			$viewlayout = 'value_' . $popuptype;
		}

		// Create field's viewing HTML, using layout file
		$field->{$prop} = array();
		include(self::getViewPath($field->field_type, $viewlayout));
	}



	// ***
	// *** METHODS HANDLING before & after saving / deleting field events
	// ***

	// Method to handle field's values before they are saved into the DB
	public function onBeforeSaveField( &$field, &$post, &$file, &$item )
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;

		$use_ingroup = $field->parameters->get('use_ingroup', 0);
		if ( !is_array($post) && !strlen($post) && !$use_ingroup ) return;

		// Get configuration
		$app = Factory::getApplication();

		$is_importcsv        = $app->input->get('task', '', 'cmd') === 'importcsv';
		$import_media_folder = $app->input->get('import_media_folder', '', 'string');
		$id_col              = $app->input->get('id_col', 0, 'int');

		$unique_tmp_itemid = $app->input->get('unique_tmp_itemid', '', 'string');
		$unique_tmp_itemid = substr($unique_tmp_itemid, 0, 1000);

		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;
		$target_dir   = (int) $field->parameters->get('target_dir', 1);

		/**
		 * CSV import that updates an item, and the file has no column for this field: the import posts the values that the item has.
		 * They are no files to import, keep them as they are and do not look for their names in the import folder
		 */
		$import_columns = $is_importcsv ? $app->input->get('import_columns', array(), 'array') : array();

		if ($import_columns && !in_array($field->name, $import_columns, true))
		{
			$post = is_array($post) ? $post : array($post);

			foreach ($post as $i => $v)
			{
				$post[$i] = is_array($v) ? serialize($v) : $v;
			}

			return;
		}


		// Set a warning message for overriden/changed files: form.php (frontend) or default.php (backend)
		if (!$is_importcsv && empty($unique_tmp_itemid))
		{
			$app->enqueueMessage('Field: ' . $field->label . ' requires variable -unique_tmp_itemid- please update your ' . ($app->isClient('site') ? 'form.php' : 'default.php'), 'warning');
		}

		// Execute once
		static $initialized = null;
		static $srcpath_original = '';
		if ( !$initialized )
		{
			$initialized = 1;
			if ( $is_importcsv )
			{
				$srcpath_original = Path::clean( JPATH_SITE .DS. $import_media_folder .DS );
			}
		}


		// Optional properies configuration
		$linkto_url = (int) $field->parameters->get('linkto_url', 0);

		$usemediaurl  = (int) $field->parameters->get('use_mediaurl', 0);
		$usealt       = (int) $field->parameters->get('use_alt', 0);
		$usetitle     = (int) $field->parameters->get('use_title', 0);
		$usedesc      = (int) $field->parameters->get('use_desc', 1);
		$usecust1     = (int) $field->parameters->get('use_cust1', 0);
		$usecust2     = (int) $field->parameters->get('use_cust2', 0);


		// ***
		// *** Special steps for image field in Folder-mode(s)
		// ***

		if ($image_source >= 1)
		{
			$dir = $field->parameters->get('dir');
			$unique_tmp_itemid = substr(Factory::getApplication()->input->get('unique_tmp_itemid', '', 'string'), 0, 1000);

			$dest_path = Path::clean( JPATH_SITE .DS. $dir . DS. 'item_'.$item->id . '_field_'.$field->id .DS );
			//if ( $image_source > 1 ) ; // TODO

			/**
			 * Create original images folder if doing CSV import and folder does not exist, and there are images (values) for this field
			 */
			if ($is_importcsv)
			{
				if ($post)
				{
					$dest_path_original = $dest_path. 'original' .DS;

					if (!file_exists($dest_path_original) && !Folder::create($dest_path_original))
					{
						// Cancel item creation
						$app->enqueueMessage('Field: ' . $field->label . ' : Unable to create folder: ' . $dest_path_original, 'error');
						return false;
					}
				}
			}

			/**
			 * New items have no item id during submission, thus we need to
			 * either rename the temporary name of the images upload folder (NEW ITEM SAVED)
			 * or copy the images upload folder (SAVE AS COPY)
			 */
			elseif ($unique_tmp_itemid && $item->id != $unique_tmp_itemid)
			{
				try
				{
					// Only issued temporary IDs or an authorized existing source item are accepted.
					$save_as_copy = ctype_digit((string) $unique_tmp_itemid);
					$user = Factory::getApplication()->getIdentity();
					if ($save_as_copy)
					{
						$sourceId = (int) $unique_tmp_itemid;
						$sourceOwner = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class)->setQuery('SELECT created_by FROM #__content WHERE id = ' . $sourceId)->loadResult();
						$sourceAsset = 'com_content.article.' . $sourceId;
						$authorized = $sourceOwner !== null && $sourceOwner !== false && ($user->authorise('core.edit', $sourceAsset)
							|| ((int) $sourceOwner === (int) $user->id && !$user->guest && $user->authorise('core.edit.own', $sourceAsset)));
					}
					else
					{
						$option = $app->input->getCmd('option', 'com_flexicontent');
						$authorized = flexicontent_security::isIssuedTemporaryItemId($app, $unique_tmp_itemid, $option);
					}
					if (!$authorized) throw new \RuntimeException('The image upload session has expired or the source is not editable. Please reselect the images and try again.', 403);
					$base = realpath(JPATH_SITE . DS . $dir);
					if ($base === false)
					{
						// A new folder-mode field may not have received any uploads yet.
						if (!Folder::create(JPATH_SITE . DS . $dir) || ($base = realpath(JPATH_SITE . DS . $dir)) === false)
						{
							throw new \RuntimeException('The configured image directory could not be created', 400);
						}
					}
					$temppath = $base . DS . 'item_' . $unique_tmp_itemid . '_field_' . (int) $field->id;
					$resolved = realpath($temppath);
					if ($resolved !== false && (!flexicontent_security::isContainedPath($resolved, $base) || is_link($temppath)))
					{
						throw new \RuntimeException('Image source is outside its directory', 403);
					}
					if (is_link(rtrim($dest_path, '/\\'))) throw new \RuntimeException('Invalid image destination', 403);

					if (file_exists($temppath))
					{
						$folder_saved = $save_as_copy
							? Folder::copy($temppath, $dest_path)
							: Folder::move($temppath, $dest_path);
						if (!$folder_saved) throw new \RuntimeException('The image folder could not be saved', 400);

						// Another field can still refuse the save, see onRefusedNewItem()
						$field->new_item_folder = array('path' => $dest_path, 'moved_from' => $save_as_copy ? '' : $temppath);
					}
				}
				catch (\Exception $error)
				{
					// Return through the normal validation path so posted form data is retained.
					$app->enqueueMessage(htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8'), 'error');
					return false;
				}
			}
		}


		// ***
		// *** Special steps for image field in MM-mode
		// ***

		if ($image_source === -2)
		{
			$media_top = self::mediaTopDirectory($field);
			if ($media_top === '')
			{
				throw new \InvalidArgumentException('Invalid configured media directory', 400);
			}
			$dest_path_media = $media_top . '/';
			$dest_path_media_full = Path::clean(JPATH_SITE . DS . $dest_path_media);
		}


		// ***
		// *** Reformat the posted data & handle uploading / removing / deleting / replacing image files
		// ***

		// Make sure posted data is an array
		$post = !is_array($post) ? array($post) : $post;

		$new_filenames = array();
		$stored_filenames = null;  // The names that the field has in the item now, loaded when first needed
		$import_missing = false;  // The import names an image that could not be imported
		$newpost = array();
		$new = 0;
		foreach ($post as $n => $v)
		{
			if (empty($v))
			{
				// skip empty value, but allow empty (null) placeholder value if in fieldgroup
				if ($use_ingroup) $newpost[$new++] = null;
				continue;
			}

			// Support for serialized user data, e.g. basic CSV import / export. (Safety concern: objects code will abort unserialization!)
			if ( /*$is_importcsv &&*/ !is_array($v) && $v )
			{
				$array = $this->unserialize_array($v, $force_array=false, $force_value=false);

				// CSV importable format (see onDisplayFieldValue 'csv_export'): filename{Alt}...{/Alt}{Title}...{/Title}...
				if (!$array && preg_match('#\{(' . implode('|', array_keys(static::$csv_tags)) . ')\}#', $v))
				{
					$array = array('originalname' => trim(preg_split('#\{(?:' . implode('|', array_keys(static::$csv_tags)) . ')\}#', $v, 2)[0]));

					foreach (static::$csv_tags as $tag => $propname)
					{
						if (preg_match('#\{' . $tag . '\}(.*?)\{/' . $tag . '\}#s', $v, $_m))
						{
							$array[$propname] = trim($_m[1]);
						}
					}
				}

				$v = $array ?: array(
					'originalname' => $v
				);
			}


			// Stored rows must not control the paths used for configured default or core images.
			unset($v['default_image'], $v['image_path'], $v['image_size']);
			$original = $v['originalname'] ?? '';
			$storedMediaThumbnail = false;
			if (!$is_importcsv && $usemediaurl && is_string($original) && preg_match('~^https?://~i', $original)
				&& flexicontent_security::safeUrl($original, false) === $original)
			{
				$stored_filenames ??= array_flip($this->getStoredFilenames($field, $item));
				$storedMediaThumbnail = isset($stored_filenames[$original]);
			}
			if (!$storedMediaThumbnail && $original !== '' && !self::isSafeImagePath($original, $is_importcsv && $import_media_folder ? true : ($image_source === -2 ? $dest_path_media : false)))
			{
				throw new \InvalidArgumentException('Invalid original image path', 400);
			}

			// Handle copying original files from a server folder during CSV import
			// (the item form has no file input for this field: its uploader sends the files in requests of their own)
			if ($is_importcsv && $import_media_folder )
			{
				$filename = basename($original);
				$sub_folder = dirname($original);
				$sub_folder = $sub_folder && $sub_folder!='.' ? DS.$sub_folder : '';

				if ($image_source >= 1)
				{
					$src_file_path = realpath($srcpath_original . $original);
					$import_root = realpath($srcpath_original);
					$dest_file_path = Path::clean( $dest_path_original . $filename );
					$result = false;
					if ($src_file_path && $import_root
						&& flexicontent_security::isContainedPath($src_file_path, $import_root)
						&& self::isRasterImage($filename) && is_file($src_file_path) && @getimagesize($src_file_path))
					{
						$result = File::copy( $src_file_path,  $dest_file_path );
						if ( $result && Path::canChmod($dest_file_path) )
						{
							chmod($dest_file_path, 0644);
						}
					}
					elseif ( file_exists($dest_file_path) )
					{
						$result = true;
					}
					$v['originalname'] = $result
						? $filename  // make sure filename is WITHOUT subfolder
						: '';
				}

				elseif ($image_source == -2)
				{
					$src_file_path = realpath($srcpath_original . $original);
					$import_root = realpath($srcpath_original);
					$dest_file_path = Path::clean( $dest_path_media_full . $filename );
					$result = false;
					$stored_name = '';
					if ($src_file_path && $import_root
						&& flexicontent_security::isContainedPath($src_file_path, $import_root)
						&& self::isRasterImage($filename) && is_file($src_file_path) && @getimagesize($src_file_path))
					{
						$result = File::copy( $src_file_path,  $dest_file_path );
						if ( $result && Path::canChmod($dest_file_path) )
						{
							chmod($dest_file_path, 0644);
						}
					}
					else
					{
						// Not in the import folder: an image that the item has already is kept, with its own subfolder
						$stored_filenames ??= array_flip($this->getStoredFilenames($field, $item));
						$stored_name = isset($stored_filenames[$original]) && self::resolveMediaImage($original, $media_top) ? $original : '';
						$result = file_exists($dest_file_path);
					}
					$v['originalname'] = $stored_name ?: ($result
						? $dest_path_media . $filename  // make sure filename is WITH subfolder
						: '');
				}

				elseif ($image_source === 0)
				{
					if ($v['originalname'] == (int) $v['originalname'] && $id_col >= 2)
					{
						// Keep existing value
					}
					else
					{
						$fman = new FlexicontentControllerFilemanager();
						$fman->runMode = 'interactive';

						$app->input->set('return', null);
						$app->input->set('file-dir-path', DS.$import_media_folder . $sub_folder);
						$app->input->set('file-filter-re', '^' . preg_quote($filename, '/') . '$');  // Whole name, e.g. photo.jpg must not match 2025-photo.jpg
						$app->input->set('secure', $target_dir ? 1 : 0);
						$app->input->set('keep', 1);

						$upload_err = null;
						$file_ids = $fman->addlocal(null, $upload_err);
						reset($file_ids);  // Reset array to point to first element
						$v['originalname'] = key($file_ids);  // The (first) key of file_ids array is the cleaned up filename

						// Not in the import folder: an image that the item has already is kept
						if ($v['originalname'] === null)
						{
							$stored_filenames ??= array_flip($this->getStoredFilenames($field, $item));
							$v['originalname'] = isset($stored_filenames[$original]) ? $original : null;
							$import_missing = $import_missing || $v['originalname'] === null;
						}
					}
				}
				else
				{
					// keep value only cleaning it
					$v['originalname'] = Path::clean( $v['originalname'] );
				}
			}


			// Default values for unset required properties of values
			$v['originalname'] = isset($v['originalname']) ? $v['originalname'] : '';
			$v['existingname'] = isset($v['existingname']) ? $v['existingname'] : '';

			if ( $v['originalname'] || $v['existingname'] )
			{
				// Handle replacing image with a new existing image
				if ( $v['existingname'] )
				{
					if (!is_string($v['existingname']))
					{
						throw new \InvalidArgumentException('Invalid existing image path', 400);
					}
					// Handle value containing more than just the filepath
					if ($image_source == -2)
					{
						$_tmp = explode('#', $v['existingname']);
						$v['existingname'] = $_tmp[0];
					}
					$v['originalname'] = $v['existingname'];
					$v['existingname'] = '';
				}
			}

			else
			{
				// No new file posted and no existing selected: Skip current image row, but allow empty (null) placeholder value if in fieldgroup
				$v = $use_ingroup ? null : false; //$use_ingroup ? array('originalname'=>'') : null;
			}

			// Add image entry to a new array skipping empty image entries
			if ($v !== false)
			{
				if ($v)
				{
					// A replacement must pass the normal file checks even if it replaces a stored external thumbnail.
					$keepMediaThumbnail = $storedMediaThumbnail && $v['originalname'] === $original;
					if (!$keepMediaThumbnail && $v['originalname'] !== '' && !self::isSafeImagePath($v['originalname'], $image_source === -2 ? $dest_path_media : false))
					{
						throw new \InvalidArgumentException('Invalid image path', 400);
					}
					if (!$keepMediaThumbnail && $image_source === -2 && !self::resolveMediaImage($v['originalname'], $media_top))
					{
						throw new \InvalidArgumentException('Image is outside the configured media directory or no longer exists', 400);
					}

					/**
					 * DB-mode: a name that is not already a value of this field in this item must be an image of the file manager
					 * that the user may use here, see canAssignImageToField(). A name alone would give thumbnails of any image of the folder.
					 * (An import is done by users who manage imports, it takes the names as they are)
					 */
					if ($image_source === 0 && !$is_importcsv)
					{
						$v['originalname'] = (string) $v['originalname'];

						if ($stored_filenames === null)
						{
							$stored_filenames = array_flip($this->getStoredFilenames($field, $item));
						}

						if (!isset($stored_filenames[$v['originalname']]) && !flexicontent_security::canAssignImageToField($field, $v['originalname'], null, (int) ($item->id ?? 0)))
						{
							$app->enqueueMessage('Field: ' . $field->label . ' : ' . htmlspecialchars($v['originalname'], ENT_QUOTES, 'UTF-8') . ' is not an image that you can select for this field', 'warning');

							// Skip the value, but allow empty (null) placeholder value if in fieldgroup
							if ($use_ingroup) $newpost[$new++] = null;
							continue;
						}
					}

					$new_filenames[$v['originalname']] = 1;

					// Validate other value properties (a CSV import value has only the properties that it gives)
					$v += array('urllink' => '', 'mediaurl' => '', 'alt' => '', 'title' => '', 'desc' => '', 'cust1' => '', 'cust2' => '');

					// Store only the known value properties. Thumbnail sizes are measured on display, never taken from the request.
					$v = array_intersect_key($v, array_flip(array('originalname', 'existingname', 'urllink', 'mediaurl', 'alt', 'title', 'desc', 'cust1', 'cust2')));

					// Links may only be http(s) URLs or site-relative references.
					$v['urllink'] = $linkto_url ? self::safeLinkUrl(flexicontent_html::dataFilter($v['urllink'], 4000, 'URL', 0)) : null;
					$v['mediaurl'] = $usemediaurl ? self::safeLinkUrl(flexicontent_html::dataFilter($v['mediaurl'], 4000, 'URL', 0)) : null;
					if ($usemediaurl === 1 && strpos($v['mediaurl'], 'youtube') === false && strpos($v['mediaurl'], 'vimeo') === false)
					{
						$v['mediaurl'] = '';
					}
					$v['alt'] = $usealt ? flexicontent_html::dataFilter($v['alt'], 400, 'STRING', 0) : null;
					$v['title'] = $usetitle ? flexicontent_html::dataFilter($v['title'], 400, 'STRING', 0) : null;
					$v['desc'] = $usedesc ? flexicontent_html::dataFilter($v['desc'], 4000, 'STRING', 0) : null;
					$v['cust1'] = $usecust1 ? flexicontent_html::dataFilter($v['cust1'], 4000, 'STRING', 0) : null;
					$v['cust2'] = $usecust2 ? flexicontent_html::dataFilter($v['cust2'], 4000, 'STRING', 0) : null;

					foreach($v as $propname => $propval)
					{
						if ($propval === null)
						{
							unset($v[$propname]);
						}
					}
				}

				$newpost[$new] = $v;
				$new++;
			}
		}
		$post = $newpost;


		// Remove no longer used files, if limiting existing image list to current field, or if existing image list is hidden/disabled
		if ($image_source === 0 && !$import_missing && ($field->parameters->get('auto_delete_unused', 1) || !$field->parameters->get('list_all_media_files', 0)))
		{
			// The files that the item no longer names are checked and removed after the values are stored, see onAfterSaveField()
			foreach ($stored_filenames !== null ? array_keys($stored_filenames) : $this->getStoredFilenames($field, $item) as $filename)
			{
				$filename = (string) $filename;

				if (!isset($new_filenames[$filename]) && !preg_match('~^https?://~i', $filename))
				{
					$field->delete_filenames[] = $filename;
				}
			}
		}

		// Serialize multi-property data before storing them into the DB,
		// null indicates to increment valueorder without adding a value
		foreach($post as $i => $v)
		{
			if ($v !== null)
			{
				$post[$i] = serialize($v);
			}
		}
	}


	// Method to take any actions/cleanups needed after field's values are saved into the DB
	public function onAfterSaveField( &$field, &$post, &$file, &$item )
	{
		/**
		 * DB-mode: remove the files that the item no longer names (see onBeforeSaveField). This is done here, after the values
		 * of the item are stored: a save that was aborted removes nothing, and an image that the item still uses
		 * (other field, version that was not approved) counts as used
		 */
		$filenames = !empty($field->delete_filenames) ? array_unique($field->delete_filenames) : array();
		unset($field->delete_filenames);

		foreach ($filenames as $filename)
		{
			if ($this->canDeleteImage($field, $filename, $item))
			{
				$this->removeOriginalFile($field, $filename);
			}
		}

		if ( empty($post) ) return;

		$app    = Factory::getApplication();
		$is_importcsv = $app->input->get('task', '', 'cmd') == 'importcsv';

		if ( !$is_importcsv ) return;

		$values = array();
		foreach($post as $i => $v)
		{
			if ( !is_array($v) )
			{
				$array = $this->unserialize_array($v, $force_array=false, $force_value=false);
				$v = $array ?: array(
					'originalname' => $v
				);
			}

			$values[$i] = $v;
			plgFlexicontent_fieldsImage::rebuildThumbs($field, $values[$i], $item);
		}
		//echo "<b>{$field->field_type}</b>: <br/> <pre>".print_r($values, true)."</pre>\n";
	}


	/**
	 * Method called when the save of a new item is refused after onBeforeSaveField(): the item gets another id at the next
	 * save of the form, so the uploaded images go back to the temporary folder. A folder that was copied is removed
	 */
	public function onRefusedNewItem(&$field, &$item)
	{
		if (empty($field->new_item_folder))
		{
			return;
		}

		$folder = $field->new_item_folder;
		unset($field->new_item_folder);

		if (is_dir($folder['path']))
		{
			$folder['moved_from'] !== ''
				? Folder::move($folder['path'], $folder['moved_from'])
				: Folder::delete($folder['path']);
		}
	}


	/** Called only after the article has gone. The model captured its translations before deletion. */
	public function onAfterDeleteField(&$field, &$item, array $translations)
	{
		$app = Factory::getApplication();
		$dir = $field->parameters->get('dir');

		if ((int) $field->parameters->get('image_source', 0) >= 1)
		{
			$dest_path = Path::clean(JPATH_SITE . DS . $dir . DS . 'item_' . (int) $item->id . '_field_' . (int) $field->id . DS);
			if (!is_dir($dest_path)) return;

			$keepOriginal = false;
			foreach ($translations as $translation_id)
			{
				$translation_path = Path::clean( JPATH_SITE .DS. $dir . DS. 'item_'.(int) $translation_id . '_field_'.$field->id);

				try
				{
					$copied = Folder::copy(rtrim($dest_path, '/\\'), $translation_path, '', true);
				}
				catch (\Exception $e)
				{
					$copied = false;
				}

				if (!$copied)
				{
					// Still try the remaining translations. Keep the source for manual recovery.
					$keepOriginal = true;
					$app->enqueueMessage('Field: ' . $field->label . ': Unable to copy images to item ' . (int) $translation_id . '. Kept folder: ' . $dest_path, 'warning');
				}
			}

			if ($keepOriginal) return false;

			try
			{
				$removed = Folder::delete($dest_path);
			}
			catch (\Exception $e)
			{
				// A filesystem failure must not prevent cleanup of a deleted article's database records.
				$removed = false;
			}

			if (!$removed)
			{
				$app->enqueueMessage('Field: ' . $field->label . ': Notice: Unable to delete folder: ' . $dest_path, 'warning');
				return false;
			}
		}
	}


	/**
	 * Give a copied item its own copy of the images folder. The copied field values have the file names only
	 *
	 * @param   object  $field   The field
	 * @param   object  $source  The copied item: id, language
	 * @param   object  $copy    The new item: id, language, is_translation (it will be associated with the copied item)
	 *
	 * @return  boolean  False if the images could not be copied
	 */
	public function onCopyItemField(&$field, &$source, &$copy)
	{
		if (!in_array($field->field_type, static::$field_types) || (int) $field->parameters->get('image_source', 0) < 1)
		{
			return true;
		}

		$base      = Path::clean(JPATH_SITE . DS . $field->parameters->get('dir') . DS);
		$source_id = (int) $source->id;

		// Translations use the folder of the item in the default language
		if ($field->untranslatable || $field->parameters->get('of_usage', 0))
		{
			$default_lang = flexicontent_html::getSiteDefaultLang();
			$original     = (object) array('id' => $source_id);
			flexicontent_db::getOriginalContentItemids(array($original));
			$source_id    = (int) $original->lang_parent_id;

			if ($copy->is_translation && $copy->language !== $default_lang && ($source_id !== (int) $source->id || $source->language === $default_lang))
			{
				return true;
			}
		}

		$from = $base . 'item_' . $source_id . '_field_' . (int) $field->id;
		$to   = $base . 'item_' . (int) $copy->id . '_field_' . (int) $field->id;

		if (!is_dir($from))
		{
			return true;
		}

		try
		{
			$copied = !is_link($from) && Folder::copy($from, $to);
		}
		catch (\Exception $e)
		{
			$copied = false;
		}

		if (!$copied)
		{
			Factory::getApplication()->enqueueMessage('Field: ' . htmlspecialchars($field->label, ENT_QUOTES, 'UTF-8') . ': Unable to copy folder: ' . $from, 'warning');
		}

		return $copied;
	}


	/**
	 * Method to do extra handling of field's values after all fields have validated their posted data, and are ready to be saved
	 * OVERRIDE Default implementation
	 *
	 * $item->fields['fieldname']->postdata contains values of other fields
	 * $item->fields['fieldname']->filedata contains files of other fields (normally this is empty due to using AJAX for file uploading)
	 */
	function onAllFieldsPostDataValidated( &$field, &$item )
	{
		$auto_intro_full = (int) $field->parameters->get('auto_intro_full', 0);

		if ($auto_intro_full === 1)
		{
			try
			{
				if (is_string($item->images))
				{
					$item->images = json_decode($item->images ?: '{}');
				}
			}
			catch (Exception $e)
			{
				$item->images = json_decode('{}');
			}
			//Factory::getApplication()->enqueueMessage('<pre>' . print_r($item->images, true) . '</pre>' , 'notice');

			$p = $item->fields[$field->name]->postdata;
			//Factory::getApplication()->enqueueMessage('<pre>Field: ' . $field->name . '<br>' . print_r($p, true) . '</pre>' , 'notice');

			if ($p && reset($p))
			{
				$value = flexicontent_db::unserialize(reset($p));
				//Factory::getApplication()->enqueueMessage(print_r($value, true), 'notice');
				list($file_path, $src_path, $dest_path, $field_index, $extra_prefix) = $this->getThumbPaths($field, $item, $value, $relative = true);
				// The thumbnails carry the name of the file only: in media manager mode the value is a path (images/folder/file.jpg)
				// The article stores them as URL paths, also on a server that uses the other slash for folders
				$dest_path = str_replace('\\', '/', $dest_path);
				$thumb_M = $dest_path . 'm_' . $extra_prefix . basename($value['originalname']);
				$thumb_L = $dest_path . 'l_' . $extra_prefix . basename($value['originalname']);
				/*Factory::getApplication()->enqueueMessage('<pre>Field: '
					. $field->name . '<br>'
					. $file_path . "\n"
					. $dest_path . "\n"
					. $field_index . "\n"
					. $thumb_M . "\n"
					. $thumb_L . "\n"
					. '</pre>'
					, 'notice');*/
				$item->images->image_intro = $thumb_M;
				$item->images->image_fulltext = $thumb_L;
			}

			$item->images = json_encode($item->images);
		}
	}


	// ***
	// *** CATEGORY/SEARCH FILTERING METHODS
	// ***

	// Method to display a search filter for the advanced search view
	public function onAdvSearchDisplayFilter(&$filter, $value = '', $formName = 'searchForm')
	{
		if ( !in_array($filter->field_type, static::$field_types) ) return;

		$filter->parameters->set( 'display_filter_as_s', 1 );  // Only supports a basic filter of single text search input
		FlexicontentFields::createFilter($filter, $value, $formName);
	}


	// Method to get the active filter result (an array of item ids matching field filter, or subquery returning item ids)
	// This is for search view
	public function getFilteredSearch(&$filter, $value, $return_sql = true)
	{
		if ( !in_array($filter->field_type, static::$field_types) ) return;

		$filter->parameters->set( 'display_filter_as_s', 1 );  // Only supports a basic filter of single text search input
		return FlexicontentFields::getFilteredSearch($filter, $value, $return_sql);
	}



	// ***
	// *** SEARCH INDEX METHODS
	// ***

	// Method to create (insert) advanced search index DB records for the field values
	public function onIndexAdvSearch(&$field, &$post, &$item)
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;
		if ( !$field->isadvsearch && !$field->isadvfilter ) return;

		// a. Each of the values of $values array will be added to the advanced search index as searchable text (column value)
		// b. Each of the indexes of $values will be added to the column 'value_id',
		//    and it is meant for fields that we want to be filterable via a drop-down select
		// c. If $values is null then only the column 'value' will be added to the search index after retrieving
		//    the column value from table 'flexicontent_fields_item_relations' for current field / item pair will be used
		// 'required_properties' is meant for multi-property fields, do not add to search index if any of these is empty
		// 'search_properties'   contains property fields that should be added as text
		// 'properties_spacer'  is the spacer for the 'search_properties' text
		// 'filter_func' is the filtering function to apply to the final text

		/*if ($post !== null)
		{
			$v = reset($post);
			if ((string)(int)$v == $v)
			{
				$files_data = $this->getFileData( $post, $published=false );
			}
			foreach ($post as $index => $value)
			{
				// Compatibility for non-serialized values, e.g file ids as values (minigallery legacy field)
				if ((string)(int)$value == $value)
				{
					if (isset($files_data[$value]))
					{
						$value = array('originalname' => $files_data[$value]->filename);
					}
					else $value = array('originalname' => null);
					$post[$index] = serialize($value);
				}
				else
				{
					$array = $this->unserialize_array($value, $force_array=false, $force_value=false);
					$value = $array ?: array(
						'originalname' => $value
					);
				}
				$post[$index] = $value;
			}
		}*/
		FlexicontentFields::onIndexAdvSearch($field, $post, $item, $required_properties=array('originalname'), $search_properties=array('title','desc'), $properties_spacer=' ', $filter_func=null);
		return true;
	}


	// Method to create basic search index (added as the property field->search)
	public function onIndexSearch(&$field, &$post, &$item)
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;
		if ( !$field->issearch ) return;

		// a. Each of the values of $values array will be added to the basic search index (one record per item)
		// b. If $values is null then the column value from table 'flexicontent_fields_item_relations' for current field / item pair will be used
		// 'required_properties' is meant for multi-property fields, do not add to search index if any of these is empty
		// 'search_properties'   contains property fields that should be added as text
		// 'properties_spacer'  is the spacer for the 'search_properties' text
		// 'filter_func' is the filtering function to apply to the final text
		/*if ($post !== null)
		{
			$v = reset($post);
			if ((string)(int)$v == $v)
			{
				$files_data = $this->getFileData( $post, $published=false );
			}
			foreach ($post as $index => $value)
			{
				// Compatibility for non-serialized values, e.g file ids as values (minigallery legacy field)
				if ((string)(int)$value == $value)
				{
					if (isset($files_data[$value]))
					{
						$value = array('originalname' => $files_data[$value]->filename);
					}
					else $value = array('originalname' => null);
					$post[$index] = serialize($value);
				}
				else
				{
					$array = $this->unserialize_array($value, $force_array=false, $force_value=false);
					$value = $array ?: array(
						'originalname' => $value
					);
				}
				$post[$index] = $value;
			}
		}*/
		FlexicontentFields::onIndexSearch($field, $post, $item, $required_properties=array('originalname'), $search_properties=array('title','desc'), $properties_spacer=' ', $filter_func=null);
		return true;
	}



	// ***
	// *** VARIOUS HELPER METHODS
	// ***


	/**
	 * Decide parameters for calling phpThumb library to create a thumbnail according to configuration
	 */

	function create_thumb( &$field, $filename, $size, $src_path='', $dest_path='', $copy_original=0, $extra_prefix='' )
	{
		$app = Factory::getApplication();

		static $dest_paths_arr = array();

		// Execute once
		static $initialized = null;

		if (!$initialized)
		{
			$initialized = 1;
		}

		// (DB/Folder/Other) Mode of image field
		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;
		$target_dir   = (int) $field->parameters->get('target_dir', 1);

		// Image file paths
		$dir = $field->parameters->get('dir');
		$src_path = $src_path ? $src_path : Path::clean(($target_dir ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH).DS);
		$dest_path = $dest_path ? $dest_path : Path::clean( JPATH_SITE .DS. $dir .DS );
		$prefix		= $size . '_' . $extra_prefix;
		$filepath = $dest_path.$prefix.$filename;

		// Parameters for phpthumb
		$ext = strtolower(flexicontent_upload::getExt($filename));
		$w			= $field->parameters->get('w_' . $size, self::$default_widths[$size]);
		$h			= $field->parameters->get('h_' . $size, self::$default_heights[$size]);
		$crop		= $field->parameters->get('method_' . $size);
		$quality= $field->parameters->get('quality');
		$usewm	= $field->parameters->get('use_watermark_' . $size);
		$wmfile	= Path::clean(JPATH_SITE . DS . $field->parameters->get('wm_' . $size));
		$wmop		= $field->parameters->get('wm_opacity');
		$wmpos	= $field->parameters->get('wm_position');

		// Create destination folder if it does not exist
		if (!file_exists($dest_path) && !Folder::create($dest_path))
		{
			$app->enqueueMessage('Field: ' . $field->label . ' : ' . \Joomla\CMS\Language\Text::_('Error. Unable to create folders'), 'error');
			return false;
		}

		// Make sure folder is writtable by phpthumb
		if (!isset($dest_paths_arr[$dest_path]) && Path::canChmod($dest_path))
		{
			/**
			 * Path::setPermissions() is VERY SLOW, because it does chmod() on all folder / subfolder files
			 */
			//Path::setPermissions($dest_path, '0644', '0755');
			chmod($dest_path, 0755);
		}

		// Avoid trying to set folder permission multiple times
		$dest_paths_arr[$dest_path] = 1;

		// EITHER copy original image file as current thumbnail (FLAG 'copy_original' is set)
		if ($copy_original)
		{
			$result = File::copy( $src_path.$filename,  $filepath );
		}

		// OR Create the thumnail by calling phpthumb
		else
		{
			$result = $this->imagePhpThumb(
				$src_path, $dest_path,
				$prefix, $filename, $ext,
				$w, $h, $quality, $size, $crop,
				$usewm, $wmfile, $wmop, $wmpos
			);
		}

		// Make sure the created thumbnail has correct permissions
		if ($result && Path::canChmod($filepath))
		{
			chmod($filepath, 0644);
		}

		// --- Génération WebP (option 1 : lazy) après création du thumbnail classique ---
		if ($result && (int) $field->parameters->get('generate_webp', 0) && in_array($size, static::$webp_sizes))
		{
			$webp_quality = max(1, min(100, (int) $field->parameters->get('webp_quality', 80)));
			$dest_no_ext  = $dest_path . $prefix . preg_replace('/\.[^.]+$/', '', $filename);
			$this->generateWebpVariant($filepath, $dest_no_ext, $webp_quality);
		}

		return $result;
	}


	/**
	 * Load phpThumb if not already loaded
	 */
	private function _load_phpthumb()
	{
		static $loaded = null;

		if ($loaded === null)
		{
			$loaded = 1;
			require_once ( JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'librairies'.DS.'phpthumb'.DS.'phpthumb.class.php' );
			// Load the configuration AFTER the class, via the helper so that it is loaded only once
			// (a second include would reset it to the shipped defaults, losing the signing key)
			flexicontent_images::phpThumbConfig();
		}
	}


	/**
	 * Génère une variante .webp d'un thumbnail déjà créé.
	 * Utilise GD en priorité (PHP natif), puis ImageMagick via exec() en fallback.
	 *
	 * @param  string  $src_path     Chemin absolu du fichier source (jpg/png/gif)
	 * @param  string  $dest_no_ext  Chemin absolu de destination SANS extension
	 * @param  int     $quality      Qualité WebP 1-100
	 * @return bool    true si le fichier WebP a été créé ou était déjà à jour
	 */
	protected function generateWebpVariant($src_path, $dest_no_ext, $quality = 80)
	{
		$webp_path = $dest_no_ext . '.webp';
		$quality   = max(1, min(100, (int) $quality));

		// The dimensions can be readable even when the encoder stopped partway through the RIFF payload.
		$isCompleteWebp = static function ($path)
		{
			$header = @file_get_contents($path, false, null, 0, 64);
			if ($header === false || strlen($header) < 12) return false;
			$size = @getimagesizefromstring($header);
			return $size && $size[2] === IMAGETYPE_WEBP
				&& @filesize($path) >= 8 + unpack('V', $header, 4)[1];
		};

		// Ne pas régénérer si le webp est déjà à jour par rapport à la source
		if (file_exists($webp_path) && filemtime($webp_path) >= filemtime($src_path) && $isCompleteWebp($webp_path))
		{
			return true;
		}

		// --- Méthode 1 : GD natif (PHP >= 5.5 compilé avec --with-webp) ---
		static $failed = array(), $canConvert;
		$key = serialize(array($src_path, @filemtime($src_path), $webp_path, $quality));
		if (isset($failed[$key])) return false;

		// Publish only a complete image. Readers may still be using the previous WebP.
		$temp = $dest_no_ext . '.' . bin2hex(random_bytes(8)) . '.webp';
		$ok = false;
		try
		{
			if (strtolower(pathinfo($src_path, PATHINFO_EXTENSION)) === 'webp')
			{
				$ok = @copy($src_path, $temp);
				if ($ok && !$isCompleteWebp($temp))
				{
					$failed[$key] = true;
					return false;
				}
			}
			elseif (function_exists('imagewebp'))
			{
				$ext = strtolower(pathinfo($src_path, PATHINFO_EXTENSION));
				$img = null;

				switch ($ext)
				{
					case 'jpg':
					case 'jpeg':
						$img = @imagecreatefromjpeg($src_path);
						break;
					case 'png':
						$img = @imagecreatefrompng($src_path);
						if ($img)
						{
							imagealphablending($img, false);
							imagesavealpha($img, true);
						}
						break;
					case 'gif':
						$img = @imagecreatefromgif($src_path);
						break;
				}
				if ($img)
				{
					if (!imageistruecolor($img)) imagepalettetotruecolor($img);
					$ok = @imagewebp($img, $temp, $quality) && $isCompleteWebp($temp);
				}
			}

			if (!$ok && $canConvert === null)
			{
				$canConvert = false;
				if (function_exists('exec'))
				{
					exec('convert -version 2>&1', $output, $status);
					$canConvert = !$status && stripos(implode(' ', $output), 'ImageMagick') !== false;
				}
			}
			if (!$ok && $canConvert)
			{
				exec('convert ' . escapeshellarg($src_path) . ' -quality ' . $quality . ' ' . escapeshellarg($temp) . ' 2>&1', $output, $status);
				clearstatcache(true, $temp);
				$ok = !$status && $isCompleteWebp($temp);
			}
			if ($ok)
			{
				@chmod($temp, 0644);
				if (@rename($temp, $webp_path)) return true;
			}
			$failed[$key] = true;
			return false;
		}
		finally
		{
			if (is_file($temp)) @unlink($temp);
		}
	}


	/**
	 * Call phpThumb library to create a thumbnail according to configuration
	 */
	function imagePhpThumb( $src_path, $dest_path, $prefix, $filename, $ext, $width, $height, $quality, $size, $crop, $usewm, $wmfile, $wmop, $wmpos )
	{
		static $initialized = null;

		if ($initialized === null)
		{
			$initialized = 1;
			$this->_load_phpthumb();
		}

		unset ($phpThumb);
		$phpThumb = new phpThumb();

		// Needed for file paths in windows
		$filepath = str_replace('\\', '/', $src_path . $filename);

		$phpThumb->setSourceFilename($filepath);
		$phpThumb->setParameter('config_output_format', "$ext");
		$phpThumb->setParameter('w', $width);
		$phpThumb->setParameter('h', $height);
		$phpThumb->setParameter('ar', 'x');

		if ($usewm == 1)
		{
			$phpThumb->setParameter('fltr', 'wmi|'.$wmfile.'|'.$wmpos.'|'.$wmop);
		}

		$phpThumb->setParameter('q', $quality);

		if ($crop == 1)
		{
			$phpThumb->setParameter('zc', 1);
		}

		$ext = strtolower(flexicontent_upload::getExt($filename));

		/**
		 * Maintain image format for output file for specific file extensions
		 * this is needed to keep features like transparency support,
		 * for other formats use default (unless changed this is jpg)
		 */
		if ( in_array( $ext, array('png', 'gif', 'ico', 'webp') ) )
		{
			$phpThumb->setParameter('f', $ext);
		}

		$output_filename = $dest_path . $prefix . $filename ;

		// Keep the current thumbnail readable until a complete replacement is ready.
		if (!$phpThumb->GenerateThumbnail())
		{
			return false;
		}

		$directory = dirname($output_filename);
		$temporary = @tempnam($directory, '.fc-thumb-');
		if ($temporary === false)
		{
			return false;
		}

		try
		{
			// tempnam can fall back to the system temp directory. Rename must stay on one filesystem.
			if (realpath(dirname($temporary)) !== realpath($directory)
				|| !$phpThumb->RenderToFile($temporary) || !@getimagesize($temporary))
			{
				return false;
			}

			return @rename($temporary, $output_filename);
		}
		finally
		{
			if (is_file($temporary))
			{
				@unlink($temporary);
			}
		}
	}



	/**
	 * Removes an orignal image file and its thumbnails
	 */

	public function removeOriginalFile($field, $filename)
	{
		$app = Factory::getApplication();
		$db  = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);


		// Only a plain filename is accepted, refuse directory separators, parent-folder references and NULL bytes
		$filename = (string) $filename;

		if ($filename === '' || $filename !== basename($filename) || strpos($filename, '..') !== false || preg_match('#[/\\\\\x00]#', $filename))
		{
			$app->enqueueMessage('Field: ' . $field->label . ' : ' . \Joomla\CMS\Language\Text::_('FLEXI_FIELD_UNABLE_TO_DELETE_FILE') . ': invalid filename', 'warning');

			return false;
		}

		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;
		$target_dir   = (int) $field->parameters->get('target_dir', 1);

		// Folder-mode 1
		if ($image_source >= 1)
		{
			$thumbfolder = Path::clean(JPATH_SITE .DS. $field->parameters->get('dir') .DS. 'item_'.$field->item_id . '_field_'.$field->id);
			$origfolder  = $thumbfolder .DS. 'original' .DS;
		}

		// DB-mode
		elseif ($image_source === 0)
		{
			// Only a file of the file manager is removed: without a record of this name in the folder of the field, nothing is touched
			$file_ids = array();
			foreach ($this->getImageFileRecords($field, $filename) as $file_record)
			{
				$file_ids[] = (int) $file_record->id;
			}

			if (!$file_ids)
			{
				return false;
			}

			$thumbfolder = Path::clean( JPATH_SITE .DS. $field->parameters->get('dir') );
			$origfolder  = Path::clean( ($target_dir ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH) );
		}

		// Negative, intro-full mode, this should be unreachable, because
		else
		{
			echo '<div class="alert alert-warning">image field id: ' . $field->id . ' is in intro-full mode, removeOriginalFile() should not have been called</div>';

			return false;
		}

		// a. Delete the thumbnails (and associated WebP variants)
		$errors = array();
		$sizes  = array('l','m','s','b');

		foreach ($sizes as $size)
		{
			$dest_path = $thumbfolder . DS . $size . '_' . $filename;

			if (file_exists($dest_path) && !File::delete($dest_path))
			{
				$app->enqueueMessage('Field: ' . $field->label . ' : ' . \Joomla\CMS\Language\Text::_('FLEXI_FIELD_UNABLE_TO_DELETE_FILE') .": ". $dest_path, 'warning');
			}

			// Supprimer le .webp associé si il existe
			$webp_dest = $thumbfolder . DS . $size . '_' . preg_replace('/\.[^.]+$/', '', $filename) . '.webp';
			if (file_exists($webp_dest))
			{
				File::delete($webp_dest);
			}
		}

		// b. Delete the original image from file manager
		$src_path = Path::clean($origfolder.DS.$filename);

		if (file_exists($src_path) && !File::delete($src_path))
		{
			$app->enqueueMessage('Field: ' . $field->label . ' : ' . \Joomla\CMS\Language\Text::_('FLEXI_FIELD_UNABLE_TO_DELETE_FILE') . ': ' . $src_path, 'warning');
		}

		// For DB-mode, also delete file from database: the records found above (same name, same folder), not every record of that name
		if ($image_source === 0)
		{
			$query = 'DELETE FROM #__flexicontent_files  WHERE ' . $db->quoteName('id') . ' IN (' . implode(',', $file_ids) . ')';
			$db->setQuery($query)->execute();
		}

		return true;
	}



	/**
	 * Smart image thumbnail size check and rebuilding
	 */

	private static function mediaTopDirectory($field)
	{
		$directory = trim((string) $field->parameters->get('jmedia_topdir', ''));
		if ($directory === '')
		{
			$directory = (string) ComponentHelper::getParams('com_media')->get('image_path', 'images');
		}

		$directory = rtrim($directory, '/');
		return self::isSafeImagePath($directory, true) ? $directory : '';
	}

	private static function resolveMediaImage($path, $directory)
	{
		if ($directory === '' || !self::isSafeImagePath($path, $directory . '/')
			|| flexicontent_images::phpThumbProtectedSource(urldecode($path))) return false;

		$root = realpath(JPATH_SITE . '/' . urldecode($directory));
		$file = realpath(JPATH_SITE . '/' . urldecode($path));
		return $root && $file && is_file($file) && flexicontent_security::isContainedPath($file, $root) ? $file : false;
	}

	private static function isSafeImagePath($path, $subdirectories = false)
	{
		if (is_int($path)) $path = (string) $path; // Legacy CSV file IDs.
		if (!is_string($path) || $path === '') return false;

		foreach (array($path, urldecode($path)) as $candidate)
		{
			if (preg_match('/[\x00-\x1f\x7f\\\\:<>|?*"]/', $candidate)) return false;
			if (!$subdirectories && strpos($candidate, '/') !== false) return false;
			if (is_string($subdirectories) && strpos($candidate, $subdirectories) !== 0) return false;
			foreach (explode('/', $candidate) as $part)
			{
				if ($part === '' || $part[0] === '.' || rtrim($part, ' .') !== $part) return false;
			}
		}

		// Encoded separators in a filename must never become filesystem separators.
		return substr_count($path, '/') === substr_count(urldecode($path), '/');
	}


	/**
	 * Return a link value only if it is an http(s) URL or a site-relative reference, otherwise an empty string.
	 *
	 * Used when saving and again when displaying, so that values stored before the save-side check are covered too.
	 * HTML character references are decoded until none remain, so the returned text cannot turn into another URL
	 * when a browser decodes an attribute. Callers must still escape the value for the context they print it in.
	 */
	public static function safeLinkUrl($url)
	{
		if (!is_string($url)) return '';

		for ($i = 0; $i < 5; $i++)
		{
			$decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if ($decoded === $url) break;
			$url = $decoded;
		}
		if (html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $url) return '';

		$url = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $url));
		$url = str_replace(array(' ', '"', "'", '<', '>', '`'), array('%20', '%22', '%27', '%3C', '%3E', '%60'), $url);

		return flexicontent_security::safeUrl($url);
	}


	private static function isRasterImage($filename)
	{
		$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		return in_array($ext, array('jpg', 'jpeg', 'jpe', 'jfif', 'png', 'gif', 'bmp', 'wbmp',
			'ico', 'webp', 'avif', 'tif', 'tiff', 'j2k', 'jp2'), true)
			&& !preg_match('/\.(?:php[a-z0-9]*|phtml|phar|pht|cgi|pl|asp[a-z]*)(?:\.|$)/i', $filename);
	}


	function rebuildThumbs(&$field, &$value, &$item, $useDefaultImage = false)
	{
		static $images_processed = array();
		static $images_waiting = array();

		// A page view may leave thumbnails that are only older than their original to a later view. Every other caller renews them at once
		$limited = self::$limit_next_refresh;
		self::$limit_next_refresh = false;
		$renewing = null;

		// Execute once
		static $initialized = null;
		if ( !$initialized )
		{
			$initialized = 1;
		}

		// Unseriaze value if not already done
		if ( !is_array($value) )
		{
			$array = $this->unserialize_array($value, $force_array=false, $force_value=false);
			$value = $array ?: array(
				'originalname' => $value
			);
		}

		// Only the display code can opt in to a configured default image.
		if (!$useDefaultImage) unset($value['default_image']);

		// Check for empty filename
		$value['originalname'] = is_string($value['originalname'] ?? null) ? trim($value['originalname']) : '';

		if (!$value['originalname'])
		{
			return;
		}

		// Do not thumbnail URLs (we only check for absolute URLs)
		if (preg_match("#^(?:[a-z]+:)?//#", $value['originalname']))
		{
			return flexicontent_security::safeUrl($value['originalname']) !== '';
		}

		$filename = urldecode(basename($value['originalname']));
		if (!self::isRasterImage($filename)) return false;


		// Extra thumbnails sub-folder
		list($file_path, $src_path, $dest_path, $field_index, $extra_prefix) = $this->getThumbPaths($field, $item, $value);

		if ($file_path === '') return false;

		// Return cached data, avoiding rechecking/recreating image thumbnails multiple times
		if (isset($images_processed[$field_index][$file_path]) && ($limited || !isset($images_waiting[$field_index][$file_path])))
		{
			return $images_processed[$field_index][$file_path];
		}

		// Check for original file have been deleted or is not being a file
		$filesize = @getimagesize($file_path);
		if (!$filesize)
		{
			return ($images_processed[$field_index][$file_path] = false);
		}


		/**
		 * Enforce protection of original image files for any type of Folder-mode
		 * But do not try to protect folder of default image
		 */
		if (empty($value['default_image']))
		{
			$this->protectImagePath($field, $src_path);
		}


		/**
		 * Check dimension of thumbs and rebuild as needed
		 */

		$origsize_h = $filesize[1];
		$origsize_w = $filesize[0];

		$sizes = array('l', 'm', 's', 'b');

		// Always create an unprefixed small thumb, it is needed when assigning preview
		if ($extra_prefix)
		{
			$sizes[] = '_s';
		}

		$thumbres = true;

		// A thumbnail that is older than the original was made from a previous image of the same name.
		// (A time in the future is not used: every view would make the thumbnails again)
		clearstatcache(true, $file_path);
		$original_time = (int) @filemtime($file_path);
		$original_time = $original_time <= time() ? $original_time : 0;

		foreach ($sizes as $size)
		{
			$check_small = $size=='_s';
			$size = $check_small ? 's' : $size;
			$thumbname = $size . '_' . ($check_small ? '' : $extra_prefix) . $filename;
			$path	= Path::clean($dest_path .DS. $thumbname);

			$filesize = @getimagesize($path);
			if ($filesize)
			{
				$filesize_w = $filesize[0];
				$filesize_h = $filesize[1];
				$thumbnail_exists = true;

				// Set real sizes for using the with SRCSET
				if (!$check_small)
				{
					$value['size_w_' . $size] = $filesize_w;
					$value['size_h_' . $size] = $filesize_h;
				}
			}
			else
			{
				$thumbnail_exists = false;
			}

			$outdated = $thumbnail_exists && self::isThumbnailOutdated($path, $original_time);

			$param_w = $field->parameters->get('w_' . $size, self::$default_widths[$size]);
			$param_h = $field->parameters->get('h_' . $size, self::$default_heights[$size]);
			$crop = $field->parameters->get('method_' . $size);
			$usewm = $field->parameters->get('use_watermark_' . $size);
			$copyorg = $field->parameters->get('copy_original_' . $size, 1);
			$copy_original = ($copyorg==2) || ($origsize_w == $param_w && $origsize_h == $param_h && !$usewm && $copyorg==1);

			$geometry = [$crop, $origsize_w, $origsize_h, $param_w, $param_h];
			$fits = self::thumbnailFits($filesize, $geometry);

			// The thumbnail has the right size and is only older than its original: a page view renews such thumbnails until the
			// time limit of the component is used up, such sizes of an image together or not at all. A later view continues with the rest
			$waiting = false;
			if ($outdated && $fits && $limited)
			{
				if ($renewing === null)
				{
					$refresh_limit = (float) ComponentHelper::getParams('com_flexicontent')->get('thumb_refresh_limit', 0);
					$renewing = $refresh_limit <= 0 || self::$refresh_spent < $refresh_limit;
				}
				// A WebP variant that the field asks for and that is missing is made at once, like a missing thumbnail: its thumbnail does not wait
				$webp_missing = !$renewing && !$check_small && (int) $field->parameters->get('generate_webp', 0) && in_array($size, static::$webp_sizes)
					&& !is_file(Path::clean($dest_path . DS . $size . '_' . $extra_prefix . preg_replace('/\.[^.]+$/', '', $filename)) . '.webp');
				if (!$renewing && !$webp_missing)
				{
					// The thumbnail is shown as it is. Its WebP variant waits with it: it is not made again from the old picture
					$waiting = true;
					$outdated = false;
					$images_waiting[$field_index][$file_path] = true;
				}
			}

			if ($thumbnail_exists && $check_small && !$outdated)
			{
				continue;
			}

			// --- Option 1 (lazy) : thumbnail classique existe, WebP peut-être absent → générer à la volée ---
			// On ne tente la génération WebP que si :
			// 1. le thumbnail classique est déjà présent sur disque (sinon create_thumb s'en chargera)
			// 2. generate_webp est activé dans les paramètres du champ
			// 3. la taille fait partie des tailles WebP gérées (s, m, l)
			if ($thumbnail_exists && !$check_small && !$outdated && !$waiting
				&& (int) $field->parameters->get('generate_webp', 0)
				&& in_array($size, static::$webp_sizes))
			{
				$webp_quality = max(1, min(100, (int) $field->parameters->get('webp_quality', 80)));
				$thumb_prefix = $size . '_' . $extra_prefix;
				$dest_no_ext  = Path::clean($dest_path . DS . $thumb_prefix . preg_replace('/\.[^.]+$/', '', $filename));
				$this->generateWebpVariant($path, $dest_no_ext, $webp_quality);
			}

			if (!$fits || $outdated)
			{
				$started = $renewing && $fits ? microtime(true) : 0;
				$build = function () use (&$field, $filename, $size, $src_path, $dest_path, $copy_original, $check_small, $extra_prefix) {
					return $this->create_thumb($field, $filename, $size, $src_path, $dest_path, $copy_original,
						$check_small ? '' : $extra_prefix);
				};
				// Original copies have their own size rules. Only coordinate generated thumbnails.
				$was_thumbed = $copy_original ? $build() : self::generateThumbnailOnce(
					$path, Factory::getApplication()->get('tmp_path'), $geometry, $build, $original_time
				);
				$thumbres = $thumbres && ($was_thumbed || $fits);  // An outdated thumbnail is better than no image

				if ($outdated && $was_thumbed && !$check_small && ($filesize = @getimagesize($path)))
				{
					$value['size_w_' . $size] = $filesize[0];
					$value['size_h_' . $size] = $filesize[1];
				}

				// A renewal that failed is tried again by every view: its time is not counted, or it would keep the images after it waiting for ever
				if ($started && $was_thumbed)
				{
					self::$refresh_spent += microtime(true) - $started;
				}
			}
		}

		if (!$limited)
		{
			unset($images_waiting[$field_index][$file_path]);
		}

		return ($images_processed[$field_index][$file_path] = $thumbres);
	}

	private static function thumbnailFits($size, $geometry)
	{
		if (!$size) return false;
		[$crop, $sourceW, $sourceH, $w, $h] = $geometry;
		if ($crop == 0)
		{
			return abs($size[0] - min($w, $sourceW)) <= 1 || abs($size[1] - min($h, $sourceH)) <= 1;
		}
		if ($crop == 1)
		{
			return ($w > $sourceW || abs($size[0] - $w) <= 1) && ($h > $sourceH || abs($size[1] - $h) <= 1);
		}
		return true;
	}

	private static function isThumbnailOutdated($path, $original_time)
	{
		$time = $original_time ? @filemtime($path) : false;
		return $time !== false && $time < $original_time && is_writable($path) && is_writable(dirname($path));
	}

	/** Recheck a concurrently published file before repeating the expensive encoder. */
	private static function generateThumbnailOnce($path, $directory, $geometry, $build, $original_time = 0)
	{
		if (!$directory || !is_dir($directory)) return $build();
		// A bounded set of persistent lock files avoids unlink/reopen races.
		$lock = @fopen($directory . '/fc-thumb-' . substr(hash('sha256', $path), 0, 2) . '.lock', 'c');
		if (!$lock) return $build();

		try
		{
			$deadline = microtime(true) + 1;
			while (!@flock($lock, LOCK_EX | LOCK_NB, $busy))
			{
				// Keep rendering possible on storage without locks and after a timeout.
				if (!$busy || microtime(true) >= $deadline) break;
				usleep(15000);
			}
			clearstatcache(true, $path);
			return (self::thumbnailFits(@getimagesize($path), $geometry) && !self::isThumbnailOutdated($path, $original_time)) || $build();
		}
		finally
		{
			fclose($lock);
		}
	}



	/**
	 * Returns an array of images that can be deleted
	 * e.g. of a specific field, or a specific uploader
	 */

	function canDeleteImage( &$field, $record, &$item )
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// Without a file record there is nothing that this field may delete
		$files = $this->getImageFileRecords($field, $record);
		if (!$files)  return false;

		// The right of the file manager: delete any file, or delete own files for the uploader
		$file_ids = array();
		foreach ($files as $file)
		{
			if (!flexicontent_security::canDeleteFileRecord($file))  return false;
			$file_ids[] = (int) $file->id;
		}

		// A value that is the file name alone (not serialized) is a use too, the usage check below does not see it
		$query = 'SELECT rel.value'
			. ' FROM #__flexicontent_fields_item_relations AS rel'
			. ' JOIN #__flexicontent_fields AS fi ON fi.id = rel.field_id AND fi.field_type = ' . $db->Quote('image')
			. ' WHERE rel.value = ' . $db->Quote($record)
		;
		if (in_array($record, (array) $db->setQuery($query)->loadColumn(), true))  return false;

		// No item is left out of the usage check: the item was saved, so what it still uses is counted too
		$fm = new FlexicontentModelFilemanager();
		return $fm->candelete( $file_ids );
	}


	/**
	 * The file manager records of an image of a field in DB-mode: same name and same folder (secure or media) as the field uses.
	 * The database compares names without regard to case, the file system may not, so only the exact name is returned
	 */
	protected function getImageFileRecords($field, $filename)
	{
		$filename = (string) $filename;
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'SELECT id, filename, uploaded_by'
			. ' FROM #__flexicontent_files'
			. ' WHERE filename = ' . $db->Quote($filename)
			. '  AND secure = ' . ((int) $field->parameters->get('target_dir', 1) ? 1 : 0)
			. '  AND url = 0'
		;
		$files = array();
		foreach ((array) $db->setQuery($query)->loadObjectList() as $file)
		{
			if ($file->filename === $filename)  $files[] = $file;
		}

		return $files;
	}


	/**
	 * The original file names that the values of the field have in the item now (database, not the posted form)
	 */
	protected function getStoredFilenames($field, $item)
	{
		if (empty($item->id))  return array();

		$fieldvalues = $item->fieldvalues ?? null;
		if ($fieldvalues === null)
		{
			$stored = FlexicontentFields::getFieldValsById(array($field->id), array($item->id));
			$fieldvalues = $stored[$item->id] ?? array();
		}
		$db_values = $fieldvalues[$field->id] ?? array();

		$filenames = array();
		foreach ($db_values as $v)
		{
			$array = $this->unserialize_array($v, $force_array=false, $force_value=false);
			$v = $array ?: array(
				'originalname' => $v
			);

			if (isset($v['originalname']) && is_scalar($v['originalname']) && (string) $v['originalname'] !== '')
			{
				$filenames[] = (string) $v['originalname'];
			}
		}

		return $filenames;
	}



	/**
	 * Create a string that concatenates various image information
	 * (Function is not called anywhere, used only for debugging)
	 */

	function listImageUses($field, $record)
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'SELECT value, item_id'
			. ' FROM #__flexicontent_fields_item_relations'
			. ' WHERE field_id = '. (int) $field->id
		;
		$db->setQuery($query);
		$db_data = $db->loadObjectList();

		$itemids = array();

		// Remove unused files
		foreach($db_data as $i => $data)
		{
			$array = $this->unserialize_array($data->value, $force_array=false, $force_value=false);
			$data->value = $array ?: array(
				'originalname' => $data->value
			);

			$filename = isset($data->value['originalname']) ? $data->value['originalname'] : false;
			if ($filename && $filename == $record)
			{
				$itemids[] = $data->item_id;
			}
		}

		return implode(',' , $itemids);
	}



	/**
	 * Get message about upload information & upload limitations
	 * (Function is not called anywhere, used only for debugging)
	 */

	function getUploadLimitsTxt($field, $enable_multi_uploader = true)
	{
		$tooltip_class = 'hasTooltip';
		$hint_image = \Joomla\CMS\HTML\HTMLHelper::image ( 'components/com_flexicontent/assets/images/comments.png', \Joomla\CMS\Language\Text::_( 'FLEXI_NOTES' ), '' );
		$warn_image = \Joomla\CMS\HTML\HTMLHelper::image ( 'components/com_flexicontent/assets/images/warning.png', \Joomla\CMS\Language\Text::_( 'FLEXI_NOTES' ), '' );

		require_once JPATH_SITE . '/components/com_flexicontent/helpers/html/fcuploader.php';
		if (!\Joomla\CMS\HTML\HTMLHelper::getServiceRegistry()->hasService('fcuploader')) {
			\Joomla\CMS\HTML\HTMLHelper::getServiceRegistry()->register('fcuploader', 'JHtmlFcuploader');
		}
		$upConf = \Joomla\CMS\HTML\HTMLHelper::_('fcuploader.getUploadConf', $field);
		$phpUploadLimit = flexicontent_upload::getPHPuploadLimit();

		$server_limit_exceeded = $phpUploadLimit['value'] < $upConf['upload_maxsize'];
		$server_limit_active = $server_limit_exceeded && ! $enable_multi_uploader;

		$conf_limit_class = $server_limit_active ? 'badge badge-box' : '';
		$conf_limit_style = $server_limit_active ? 'text-decoration: line-through;' : '';
		$conf_lim_image   = $server_limit_active ? $warn_image.$hint_image : $hint_image;
		$sys_limit_class  = $server_limit_active ? 'badge badge-box badge-warning' : '';

		return '
		<span class="fc-img-field-upload-limits-box">
			<span class="label text-white bg-info label-info fc-upload-box-lbl">'.\Joomla\CMS\Language\Text::_( $server_limit_exceeded ? 'FLEXI_UPLOAD_LIMITS' : 'FLEXI_UPLOAD_LIMIT' ).'</span>
			<span class="fc-php-upload-limit-box">
				<span class="'.$tooltip_class.'" style="margin-left:24px;" title="'.flexicontent_html::getToolTip('FLEXI_FIELD_CONF_UPLOAD_MAX_LIMIT', 'FLEXI_FIELD_CONF_UPLOAD_MAX_LIMIT_DESC', 1, 1).'">'.$conf_lim_image.'</span>
				<span class="badge '.$conf_limit_class.'" style="'.$conf_limit_style.'">'.round($upConf['upload_maxsize'] / (1024*1024), 2).' M </span>
			</span>
			'.($server_limit_exceeded ? '
			<span class="fc-sys-upload-limit-box">
				<span class="'.$tooltip_class.'" style="margin-left:24px;" title="'.flexicontent_html::getToolTip(\Joomla\CMS\Language\Text::_('FLEXI_SERVER_UPLOAD_MAX_LIMIT'), \Joomla\CMS\Language\Text::sprintf('FLEXI_SERVER_UPLOAD_MAX_LIMIT_DESC', $phpUploadLimit['name']), 0, 1).'">'.$hint_image.'</span>
				<span class="badge '.$sys_limit_class.'">'.round($phpUploadLimit['value'] / (1024*1024), 2).' M </span>
			</span>' : '').'
		</span>
		';
	}



	/**
	 * Register a message about internal bug of not-implemented image source mode
	 */

	function nonImplementedMode($image_source, &$field)
	{
		$field->parameters->set('image_source', 1);

		static $fc_folder_mode_err;

		if (isset($fc_folder_mode_err[$field->id]))
		{
			return 1;
		}

		Factory::getApplication()->enqueueMessage("Error source-mode: ".$image_source." not implemented please change image-source mode in image/gallery field with id: ".$field->id, 'warning' );
		$fc_folder_mode_err[$field->id] = 1;

		return 1;
	}



	/**
	 * Get DB data for the given file IDs
	 */

	function getFileData($fid, $published = 1, $extra_select = '')
	{
		// Find which file data are already cached, and if no new file ids to query, then return cached only data
		static $cached_data = array();
		$return_data = array();
		$new_ids = array();
		$file_ids = (array) $fid;
		foreach ($file_ids as $file_id)
		{
			$f = (int)$file_id;
			if ( !isset($cached_data[$f]) && $f)
				$new_ids[] = $f;
		}

		// Get file data not retrieved already
		if ( count($new_ids) )
		{
			// Only query files that are not already cached
			$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$query = 'SELECT * '. $extra_select //filename, filename_original, altname, description, ext, id'
				. ' FROM #__flexicontent_files'
				. ' WHERE id IN ('. implode(',', $new_ids) . ')'
				. ($published ? '  AND published = 1' : '')
			;
			$db->setQuery($query);
			$new_data = $db->loadObjectList('id');

			if ($new_data) foreach($new_data as $file_id => $file_data)
			{
				$cached_data[$file_id] = $file_data;
			}
		}

		// Finally get file data in correct order
		foreach($file_ids as $file_id)
		{
			$f = (int)$file_id;
			if ( isset($cached_data[$f]) && $f)
			{
				$return_data[$file_id] = $cached_data[$f];
			}
		}

		return !is_array($fid) ? @$return_data[(int)$fid] : $return_data;
	}



	/**
	 * Get folder path used by image thubmnails
	 */

	function getThumbPaths($field, $item, $value, $rel = false)
	{
		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;
		$target_dir   = (int) $field->parameters->get('target_dir', 1);
		$dir = $field->parameters->get('dir');

		// Check if using folder of original content being translated
		$of_usage = $field->untranslatable ? 1 : $field->parameters->get('of_usage', 0);
		$u_item_id = ($of_usage && $item->lang_parent_id && $item->lang_parent_id != $item->id)  ?  $item->lang_parent_id  :  $item->id;

		$special_path = $value['default_image'] ?? ($image_source === -1 ? ($value['image_path'] ?? '') : '');
		$media_manager = $image_source === -2 && $special_path === '';
		$original = $value['originalname'] ?? '';
		$media_top = $media_manager ? self::mediaTopDirectory($field) : '';
		if ($media_manager ? !self::resolveMediaImage($original, $media_top) : !self::isSafeImagePath($original))
		{
			return array('', '', '', '', '');
		}
		if (($special_path !== '' || $image_source === -1) && !self::isSafeImagePath($special_path, true))
		{
			return array('', '', '', '', '');
		}

		if (empty($value['default_image']) && $image_source === -1
			&& flexicontent_images::phpThumbProtectedSource(urldecode(dirname($special_path) . '/' . $original)))
		{
			return array('', '', '', '', '');
		}

		// Extract sub-folder pathfrom the (filepath) value (if it exists)
		$subpath  = dirname($value['originalname']);
		$subpath  = $subpath !== '.' ? $subpath . DS  : '';
		$filename = basename($value['originalname']);


		/**
		 * Find extra thumbnails sub-folder
		 * Find original folder path
		 */

		// Default value, ('default_image' is a FILE path)
		if (!empty($value['default_image']))
		{
			$extra_folder = '';
			$src_path = Path::clean( (!$rel ? JPATH_SITE . DS : '') . dirname($value['default_image']) .DS );
		}

		// Intro-full image mode, ('image_path' is a FILE path of an intro / full image)
		elseif ($image_source === -1)
		{
			$extra_folder = flexicontent_images::thumbSubfolder('intro_full', $field->id, $value['image_path']);
			$src_path = Path::clean( (!$rel ? JPATH_SITE . DS : '') . dirname($value['image_path']) .DS );
		}

		// Media manager mode
		elseif ($image_source === -2)
		{
			$extra_folder = flexicontent_images::thumbSubfolder('mediaman', $field->id, $value['originalname']);
			$src_path = Path::clean( JPATH_SITE .DS );
		}

		// Folder-mode 1
		elseif ($image_source >= 1)
		{
			$extra_folder = 'item_'.$u_item_id . '_field_'.$field->id;
			$src_path = Path::clean( (!$rel ? JPATH_SITE . DS : '') . $dir .DS. $extra_folder .DS. 'original' .DS );
		}

		// DB-mode
		else
		{
			$extra_folder = '';
			$src_path = Path::clean( ($target_dir ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH).DS );
		}

		// Add value-extracted subpath to original folder
		$src_path = Path::clean( $src_path . ($subpath ? $subpath . DS : '')  );

		// Full path of original file  - and - Destination folder
		$file_path = Path::clean( $src_path . $filename );
		$dest_path = Path::clean( (!$rel ? JPATH_SITE . DS : '') . $dir .DS. ($extra_folder ? $extra_folder .DS : '') );


		/**
		 * Create an index that differentiatiates same file in different fields
		 */

		// Folder-mode 1
		if ($image_source >= 1)
		{
			// TODO other folder modes
			$field_index = 'item_'.$u_item_id . '_field_'.$field->id;
		}

		// DB-mode or intro-full mode
		else
		{
			$field_index = 'field_'.$field->id;
		}

		// Configuration
		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;

		$all_media    = $field->parameters->get('list_all_media_files', 0);
		$unique_thumb_method = $field->parameters->get('unique_thumb_method', 0);

		// *** FLAG to indicate if images are shared across fields, has the effect of adding field id to image thumbnails
		$multiple_image_usages = $image_source == 0 && $all_media && $unique_thumb_method == 0;
		$multiple_image_usages = $multiple_image_usages || !empty($value['default_image']);
		$extra_prefix = $multiple_image_usages  ?  'fld' . $field->id . '_'  :  '';

		$file_path = urldecode($file_path);
		$src_path = urldecode($src_path);
		$dest_path = urldecode($dest_path);

		if (!$rel)
		{
			$base = $media_manager ? JPATH_SITE . '/' . urldecode($media_top) : ($special_path !== '' ? JPATH_SITE : $src_path);
			$resolved = realpath($file_path);
			$base = realpath($base);
			if (is_link(rtrim($dest_path, '/\\'))
				|| ($image_source >= 1 && $special_path === '' && is_link(rtrim($src_path, '/\\')))
				|| ($resolved && (!$base || !flexicontent_security::isContainedPath($resolved, $base))))
			{
				return array('', '', '', '', '');
			}
		}

		// echo 'file_path: ' . $file_path ."<br/>" . 'dest_path: ' . $dest_path ."<br/><br/>";

		return array($file_path, $src_path, $dest_path, $field_index, $extra_prefix);
	}



	/**
	 * Enforce protection of original image files any Folder-mode
	 */

	protected function protectImagePath($field, $src_path)
	{
		$image_source = (int) $field->parameters->get('image_source', 0);
		$image_source = $image_source > 1 ? $this->nonImplementedMode($image_source, $field) : $image_source;

		if ($image_source < 1) return;

		$field_root = realpath(JPATH_SITE . DS . $field->parameters->get('dir'));
		$original_folder = realpath($src_path);
		if (!$field_root || !$original_folder || !is_dir($original_folder)
			|| basename($original_folder) !== 'original'
			|| !flexicontent_security::isContainedPath($original_folder, $field_root))
		{
			return;
		}

		$htaccess_file = $original_folder . DS . '.htaccess';
		if (is_link($htaccess_file)) return;

		$protect_original = $field->parameters->get('protect_original', 1);
		$file_contents = $protect_original
			?
			'# do not allow direct access and also deny scripts'."\n".
			'<FilesMatch ".*">'."\n".
			'  Order Allow,Deny'."\n".
			'  Deny from all'."\n".
			'</FilesMatch>'."\n".
			'OPTIONS -Indexes -ExecCGI'."\n"
			:
			'# allow direct access but deny script'."\n".
			'<FilesMatch ".*">'."\n".
			'  Order Allow,Deny'."\n".
			'  Allow from all'."\n".
			'</FilesMatch>'."\n".
			'OPTIONS -Indexes -ExecCGI'."\n";

		// write .htaccess file
		// A folder may have been re-created at the same path during this request.
		if (@file_get_contents($htaccess_file) === $file_contents) return;

		$fh = @ fopen($htaccess_file, 'w');
		if (!$fh)
		{
			Factory::getApplication()->enqueueMessage( 'Cannot create/write file:'.$htaccess_file, 'notice' );
		}
		else
		{
			fwrite($fh, $file_contents);
			fclose($fh);
		}
	}

	/**
	 * TODO move this method to parent field class or to helper class
	 */
	private function _get_custom_text($field, $item, $paramName, $paramNameCode = null)
	{
		// Check if using 'auto_value_code', clear 'auto_value', if function not set
		$custom_text = (int) $field->parameters->get($paramName, 0);
		if ($custom_text === 2)
		{
			$paramNameCode = $paramNameCode ?: $paramName . '_code';
			$custom_text_code = $field->parameters->get($paramNameCode, '');
			$custom_text_code = preg_replace('/^<\?php(.*)(\?>)?$/s', '$1', $custom_text_code);
		}
		$custom_text = $custom_text === 2 && !$custom_text_code ? 0 : $custom_text;

		if (!$custom_text)
		{
			return;
		}

		$return = array();

		switch($custom_text)
		{
			case 2:     // AUTOMATIC value, via function
				try {
					ob_start();

					$old_error_reporting = error_reporting(E_ALL & ~E_DEPRECATED & ~2048);  // 2048 = E_STRICT, its constant is deprecated in PHP 8.4
					$old_error_handler = set_error_handler(array($this, '_custom_error_handler'));

					$return = eval($custom_text_code);

					error_reporting($old_error_reporting);
					set_error_handler($old_error_handler);

					$errors = trim(ob_get_contents());
					ob_clean();

					if ($errors) Factory::getApplication()->enqueueMessage( 'Field \'<b>' . $field->label . '</b>\' : <br/> <pre>' . $errors . '</pre>', 'notice');
				}
				catch (ParseError $e) {
					Factory::getApplication()->enqueueMessage( "Automatic value custom code, failed with: <pre>" . $e->getMessage() . '</pre>', 'warning');
				}
				break;
		}
		return $return;
	}

	private function _custom_error_handler($errno, $errstr, $errfile, $errline)
	{
		if (!(error_reporting() & $errno))
		{
			// This error code is not included in error_reporting, so let it fall through to the standard PHP error handler
			return false;
		}

		switch ($errno) {
			case E_NOTICE:
			case E_USER_NOTICE:
			case E_DEPRECATED:
			case E_USER_DEPRECATED:
			case 2048:  // E_STRICT, only raised before PHP 8
				echo("NOTICE: $errstr at line: $errline \n");
				break;

			case E_WARNING:
			case E_USER_WARNING:
				echo("WARNING: $errstr at line: $errline \n");
				break;

			case E_ERROR:
			case E_USER_ERROR:
			case E_RECOVERABLE_ERROR:
				echo("ERROR: $errstr at line: $errline \n");

			default:
				echo("UNKNOWN ERROR at line: $errline \n");
		}
	}


	/**
	 * Option 2 — Régénération en lot de tous les WebP manquants.
	 *
	 * Parcourt tous les thumbnails classiques (l_, m_, s_) déjà présents sur disque
	 * et génère le .webp correspondant s'il est absent ou plus ancien que la source.
	 *
	 * Utilisation via CLI (depuis la racine Joomla) :
	 *   php cli/rebuild_webp.php
	 *   php cli/rebuild_webp.php --field=12   (limiter à un champ)
	 *   php cli/rebuild_webp.php --quality=85
	 *   php cli/rebuild_webp.php --dry-run    (simulation sans écriture)
	 *   php cli/rebuild_webp.php --force      (régénérer même si webp existe)
	 *
	 * Utilisation programmatique (back-office) :
	 *   $field_plugin = new plgFlexicontent_fieldsImage(...);
	 *   $result = $field_plugin->rebuildAllWebp($field, array('quality' => 85));
	 *
	 * @param  object  $field    Objet champ FLEXIcontent (paramètres lus si null)
	 * @param  array   $options  dry_run, force, quality, verbose
	 * @return array   Statistiques : generated, skipped, errors, dirs_scanned
	 */
	public function rebuildAllWebp($field = null, array $options = array())
	{
		$dry_run = !empty($options['dry_run']);
		$force   = !empty($options['force']);
		$verbose = !empty($options['verbose']);
		$quality = isset($options['quality']) ? max(1, min(100, (int) $options['quality'])) : 80;

		// Si un champ est fourni, lire la qualité depuis ses paramètres
		if ($field && !isset($options['quality']))
		{
			$quality = max(1, min(100, (int) $field->parameters->get('webp_quality', 80)));
		}

		$stats = array('generated' => 0, 'skipped' => 0, 'errors' => 0, 'dirs_scanned' => 0);

		// Déterminer le(s) dossier(s) à scanner
		if ($field)
		{
			$dirs = array(Path::clean(JPATH_SITE . DS . $field->parameters->get('dir')));
		}
		else
		{
			// Sans champ spécifique : scanner le dossier racine des médias FLEXIcontent
			$dirs = array(
				Path::clean(COM_FLEXICONTENT_FILEPATH),
				Path::clean(COM_FLEXICONTENT_MEDIAPATH),
			);
			// Ajouter les dossiers images si défini
			$fc_dir = Path::clean(JPATH_SITE . DS . 'images' . DS . 'flexicontent');
			if (is_dir($fc_dir)) $dirs[] = $fc_dir;
		}

		// Extensions sources acceptées
		$valid_exts = array('jpg', 'jpeg', 'png', 'gif');

		// Préfixes des thumbnails générés par FLEXIcontent (l_, m_, s_)
		$thumb_prefixes = static::$webp_sizes; // array('l', 'm', 's')

		foreach ($dirs as $base_dir)
		{
			if (!is_dir($base_dir)) continue;

			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($base_dir, RecursiveDirectoryIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ($iterator as $file_obj)
			{
				if (!$file_obj->isFile()) continue;

				$ext = strtolower($file_obj->getExtension());
				if (!in_array($ext, $valid_exts)) continue;

				$basename = $file_obj->getBasename('.' . $ext); // nom sans extension
				$src_path = $file_obj->getRealPath();

				// Vérifier que le fichier est bien un thumbnail FLEXIcontent (préfixe l_, m_ ou s_)
				$is_thumb = false;
				foreach ($thumb_prefixes as $pref)
				{
					if (strpos($file_obj->getFilename(), $pref . '_') === 0)
					{
						$is_thumb = true;
						break;
					}
				}
				if (!$is_thumb) continue;

				$stats['dirs_scanned']++;

				$dest_no_ext = $file_obj->getPath() . DS . $basename;
				$webp_path   = $dest_no_ext . '.webp';

				// Sauter si webp déjà à jour et pas de --force
				if (!$force && file_exists($webp_path) && filemtime($webp_path) >= filemtime($src_path))
				{
					$stats['skipped']++;
					if ($verbose) echo "SKIP : " . $src_path . "\n";
					continue;
				}

				if ($dry_run)
				{
					$stats['generated']++;
					if ($verbose) echo "DRY  : " . $src_path . " -> " . $webp_path . "\n";
					continue;
				}

				$ok = $this->generateWebpVariant($src_path, $dest_no_ext, $quality);

				if ($ok)
				{
					$stats['generated']++;
					if ($verbose) echo "OK   : " . $webp_path . "\n";
				}
				else
				{
					$stats['errors']++;
					if ($verbose) echo "ERR  : " . $src_path . "\n";
				}
			}
		}

		return $stats;
	}

}
