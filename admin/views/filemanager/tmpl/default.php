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

require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/fileeditor.php';

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Filesystem\Path;
use Joomla\String\StringHelper;
require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/html/fc_service_registry.php';
flexicontent_register_html_helpers(JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/html');

global $globalcats;
$app      = Factory::getApplication();
$jinput   = $app->input;
$config   = Factory::getApplication()->getConfig();
$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
$session  = Factory::getApplication()->getSession();
$document = \Joomla\CMS\Factory::getApplication()->getDocument();
$cparams  = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
$ctrl     = 'filemanager.';
$hlpname  = 'fcfilemanager';
$isAdmin  = $app->isClient('administrator');
$useAssocs= false;

$media_params     = ComponentHelper::getParams('com_media');
$file_path        = $media_params->get('file_path', 'images');
$image_path       = $media_params->get('image_path', 'images');

$ctrl_task  = 'task=filemanager.';
$ctrl_task_authors = 'task=users.';
$action_url = Uri::base(true) . '/index.php?option=com_flexicontent&amp;' . \Joomla\CMS\Session\Session::getFormToken() . '=1&amp;' . $ctrl_task;

//$this->folder_mode = 1; // test
//$this->CanViewAllFiles = 0; // test
$isFilesElement = $this->view == 'fileselement';

$uri      = Uri::getInstance();
$base     = $uri->toString( array('scheme', 'host', 'port'));

$editor   = $jinput->getCmd('editor', '');
$isXtdBtn = $jinput->getCmd('isxtdbtn', '');
$function = $jinput->getCmd('function', 'jSelectFcfile');
$onclick  = $this->escape($function);
$libraryPicker = $isFilesElement && !$isXtdBtn;
$show_items_col = !$isFilesElement || ($libraryPicker && !$this->folder_mode);  // Number of items using the file
if ($libraryPicker)
{
	$assets = Uri::root() . 'components/com_flexicontent/assets/';
	HTMLHelper::_('stylesheet', $assets . 'css/file-picker.css', ['version' => 'auto']);
	HTMLHelper::_('script', $assets . 'js/file-picker.js', ['version' => 'auto'], ['defer' => true]);
}


if (!empty($editor))
{
	// This view is used also in com_menus. Load the xtd script only if the editor is set!
	\Joomla\CMS\Factory::getApplication()->getDocument()->addScriptOptions('xtd-fcfiles', array('editor' => $editor));
	$onclick = "jSelectFcfile";
}

if (version_compare(\Joomla\CMS\Version::MAJOR_VERSION, '4', 'ge'))
{
	$wa  = \Joomla\CMS\Factory::getApplication()->getDocument()->getWebAssetManager();
	// The file is in the administrator component; this layout is also used by the site's file picker
	$wa->registerAndUseScript('clipboard_js', Uri::root() . 'administrator/components/com_flexicontent/assets/js/clipboard_v2.0.11.min.js');
}
else
{
	HTMLHelper::_('script', Uri::root() . 'administrator/components/com_flexicontent/assets/js/clipboard_v2.0.11.min.js', ['version' => 'auto', 'relative' => false]);
}
HTMLHelper::_('bootstrap.modal', 'modal');

/**
 * COMMON CSS classes and COMMON repeated texts
 */

$btn_class = 'btn';
$ico_class = 'fc-man-icon-s';
$out_class = FLEXI_J40GE ? 'btn btn-outline-dark' : 'btn';

$hint_image = '<i class="icon-info"></i>';//HTMLHelper::image ( 'administrator/components/com_flexicontent/assets/images/comments.png', Text::_( 'FLEXI_NOTES' ), 'style="vertical-align:top;"' );
$warn_image = '<i class="icon-warning"></i>';//HTMLHelper::image ( 'administrator/components/com_flexicontent/assets/images/note.gif', Text::_( 'FLEXI_NOTES' ), 'style="vertical-align:top;"' );
$conf_image = '<i class="icon-cog"></i>';

$secure_folder_tip  = '<i data-placement="bottom" class="icon-info fc-man-icon-s '.$this->tooltip_class.'" title="'.flexicontent_html::getToolTip('FLEXI_URL_SECURE', 'FLEXI_URL_SECURE_DESC', 1, 1).'"></i>';
$stamp_folder_tip  = '<i data-placement="bottom" class="icon-info fc-man-icon-s '.$this->tooltip_class.'" title="'.flexicontent_html::getToolTip('FLEXI_DOWNLOAD_STAMPING', 'FLEXI_FILE_DOWNLOAD_STAMPING_CONF_FILE_FIELD_DESC', 1, 1).'"></i>';

// Common language strings
$edit_entry = Text::_('FLEXI_EDIT_FILE', true);
$view_entry = Text::_('FLEXI_VIEW', true);
$insert_entry = Text::_('FLEXI_INSERT', true);
$usage_in_str = Text::_('FLEXI_USAGE_IN', true);
$fields_str = Text::_('FLEXI_FIELDS', true);

$fcfilter_attrs_row  = ' class="input-prepend fc-xpended-row" ';

$close_btn = FLEXI_J30GE ? '<a class="close" data-dismiss="alert">&#215;</a>' : '<a class="fc-close" onclick="this.parentNode.parentNode.removeChild(this.parentNode);">&#215;</a>';
$alert_box = FLEXI_J30GE ? '<div %s class="alert alert-%s %s">'.$close_btn.'%s</div>' : '<div %s class="fc-mssg fc-%s %s">'.$close_btn.'%s</div>';

// Load JS tabber lib
$document->addScript(Uri::root(true).'/components/com_flexicontent/assets/js/tabber-minimized.js', array('version' => FLEXI_VHASH));
$document->addStyleSheet(Uri::root(true).'/components/com_flexicontent/assets/css/tabber.css', array('version' => FLEXI_VHASH));
$document->addScriptDeclaration(' document.write(\'<style type="text/css">.fctabber{display:none;}<\/style>\'); ');  // temporarily hide the tabbers until javascript runs


$use_jmedia_man = !$isFilesElement || ($this->fieldid && in_array((int) $this->field->parameters->get('use_myfiles', 0), [2,3,4]));
$use_links      = !$isFilesElement || ($this->fieldid && in_array((int) $this->field->parameters->get('use_myfiles', 0), [2,3]));
$use_fc_uploads = !$isFilesElement || ($this->fieldid && in_array((int) $this->field->parameters->get('use_myfiles', 0), [0,1,2,5]));

if ($use_jmedia_man)
{
	// Filemanager view
	if (!$isFilesElement)	{
		$jmedia_filetypes = array('folders', 'images', 'docs', 'videos', 'audios');
		$jmedia_topdir    = $file_path;
		$jmedia_subpath   = '';
	}
	// Files element view
	else {
		$jmedia_filetypes = $this->layout === 'image'
			? $this->field->parameters->get('jmedia_filetypes',array('folders', 'images'))
			: $this->field->parameters->get('jmedia_filetypes', array('folders', 'images', 'docs', 'videos', 'audios'));
		$jmedia_topdir    = $this->layout === 'image'
			? $this->field->parameters->get('jmedia_topdir', $image_path)
			: $this->field->parameters->get('jmedia_topdir', $file_path);
		$jmedia_subpath   = $this->field->parameters->get('jmedia_subpath', '');
	}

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
}


// Calculated configuration values
$isAdmin  = $app->isClient('administrator');
$dbFolder = !strlen($this->target_dir) || $this->target_dir==2  ?  ''  :  ($this->target_dir==0 ? 'M' : 'S');
$_tmpl = $isFilesElement ? 'component' : '';


$enable_multi_uploader = 1;
$can_upload = $use_fc_uploads && ($this->CanUpload || ($isFilesElement && $this->layout === 'image'));
$picker_dashboard = $isFilesElement && $enable_multi_uploader && $can_upload && !$this->require_ftp;
$has_link_tab = $this->layout !== 'image' && ($use_links || $use_jmedia_man);
$nonimg_message = $this->layout === 'image' ? '\'\'' : '-1';
$uploader_tag_id = 'fc_filesman_uploader';
$up_sfx_n = $this->fieldid ?: '_';


/**
 * Resizable / movable / hideable columns (replaces the old column chooser), settings are stored in the browser
 */

if (!$libraryPicker)
{
	$fc_document = Factory::getApplication()->getDocument();
	$fc_document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/fc_table_tools.css', array('version' => FLEXI_VHASH));
	$fc_document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/fc_type_tabs.css', array('version' => FLEXI_VHASH));
	$fc_document->addScript(Uri::base(true) . '/components/com_flexicontent/assets/js/fc-table-tools.js', array('version' => FLEXI_VHASH));

	foreach (array('FLEXI_TBL_MOVE_COL', 'FLEXI_TBL_HIDE_COL', 'FLEXI_TBL_SHOW_COL', 'FLEXI_TBL_FIT_COL', 'FLEXI_TBL_RESET_WIDTHS', 'FLEXI_TBL_RESET_COLS') as $fc_txt)
	{
		Text::script($fc_txt);
	}
}



/**
 * Get cookie-based preferences of current user
 */

// Get all managers preferences
$fc_man_name = 'fc_' . $this->getModel()->view_id;
$FcMansConf = $this->getUserStatePrefs($fc_man_name);

// Get specific manager data
$tools_state = isset($FcMansConf->$fc_man_name)
	? $FcMansConf->$fc_man_name
	: (object) array(
		'filters_box' => 0,
		'addfiles_box' => 1,
	);

$show_addfiles = !$picker_dashboard && !empty($tools_state->addfiles_box);



/**
 * ICONS and reusable variables
 */



/**
 * Order stuff and table related variables
 */

$list_total_cols = $isFilesElement ? 17 : 17;  // fileselement view has 1 more column the direct delete button column, and 1 ... less column the number of assigned items


// Optional columns of DB-mode
if ($this->folder_mode || !$this->CanViewAllFiles)
{
	unset($this->cols['uploader']);
}
if ($this->folder_mode)
{
	unset($this->cols['file_id']);
}

if (count($this->optional_cols) - count($this->cols) > 0)
{
	$list_total_cols -= (count($this->optional_cols) - count($this->cols));
}

if (empty($this->cols['usage']))  // This is 2 columns so remove 1 more
{
	$list_total_cols--;
}


/**
 * Add inline JS
 */

$js = '';

$js .= (!$isXtdBtn ? "" : "
(function() {
	\"use strict\";
	/**
	 * Javascript to insert the link
	 * View element calls jSelectFcfile when a fcfile is clicked
	 * jSelectFcfile creates the link tag, sends it to the editor,
	 * and closes the select frame.
	 **/
	window.jSelectFcfile = function(id, title, contentid, object, link, lang)
	{
		return window.jSelectFcfiles([{title: title, link: link, lang: lang}]);
	};

	/**
	 * Insert one download link per file, then close the select frame.
	 * Used by a click on a file name (one file) and by the Insert button (all ticked files).
	 **/
	window.jSelectFcfiles = function(files)
	{
		var closeFrame = function() {
			if (window.parent.Joomla.Modal) window.parent.Joomla.Modal.getCurrent().close();
			else if (window.parent.jModalClose) window.parent.jModalClose();
		};

		if (!Joomla.getOptions('xtd-fcfiles')) {
			// Something went wrong!
			closeFrame();
			return false;
		}

		var editor = Joomla.getOptions('xtd-fcfiles').editor;
		var api = window.parent.Joomla.editors.instances[editor];

		// The text selected in the editor becomes the link text, when a single file is inserted
		var selection = files.length === 1 && api ? api.getSelection() || '' : '';
		var selectedText = selection.trim();
		// Add no spaces around the link, only keep the ones that were selected together with the text
		var before = selectedText ? selection.slice(0, selection.indexOf(selectedText)) : '';
		var after = selectedText ? selection.slice(before.length + selectedText.length) : '';
		var links = [];

		files.forEach(function(file) {
			// This is file path just get filename to use if no text is selected in the editor
			var title = String(file.title).replace(/^.*[\\/]/, '').trim()
				.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
			var hreflang = file.lang !== '' && file.lang != null ? ' hreflang=\"' + file.lang + '\"' : '';
			links.push('<a' + hreflang + ' href=\"' + file.link + '\">' + (selectedText || title) + '</a>');
		});

		// Several links are separated by a space
		var insertedHtml = before + links.join(' ') + after;

		/** Use the API, if editor supports it **/
		if (api) api.replaceSelection(insertedHtml);
		else window.parent.jInsertEditorText(insertedHtml, editor);

		closeFrame();
		return false;
	};

	document.addEventListener('DOMContentLoaded', function(){
		// Get the elements
		var elements = document.querySelectorAll('.select-link');

		for(var i = 0, l = elements.length; l>i; i++) {
			// Listen for click event
			elements[i].addEventListener('click', function (event) {
				event.preventDefault();
				var functionName = event.target.getAttribute('data-function');

				if (functionName === 'jSelectFcfile') {
					// Used in xtd_fcfiles
					window[functionName](event.target.getAttribute('data-id'), event.target.getAttribute('data-title'), event.target.getAttribute('data-content-id'), null, event.target.getAttribute('data-uri'), event.target.getAttribute('data-language'));
				} else {
					// Used in com_menus
					window.parent[functionName](
						event.target.getAttribute('data-id'),
						event.target.getAttribute('data-title'),
						event.target.getAttribute('data-content-id'),
						null,
						event.target.getAttribute('data-uri'),
						event.target.getAttribute('data-language')
					);
				}
			})
		}
	});
})();

");


if ($use_jmedia_man)
{
	$js .= "
	function fman_toggle_link_type(v)
	{
		if (v=='2')
		{
			document.getElementById('file-url-data-row').style.display = 'none';
			document.getElementById('file-url-data').disabled = true;
			document.getElementById('file-jmedia-data-row').style.display = '';
			document.getElementById('file-jmedia-data').disabled = false;
		}
		else
		{
			document.getElementById('file-jmedia-data-row').style.display = 'none';
			document.getElementById('file-jmedia-data').disabled = true;
			document.getElementById('file-url-data-row').style.display = '';
			document.getElementById('file-url-data').disabled = false;
		}

		return true;
	}
	";
}


$js .= "

// Clear list filters through their original form controls.
function delFilter(name)
{
	const filter = document.getElementById(name);
	if (!filter) return;
	if (filter.type === 'checkbox') filter.checked = false;
	else filter.value = '';
	if (filter.hasAttribute('data-alt-value')) filter.setAttribute('data-alt-value', '');
	filter.fc_choices_instance?.refresh();
}

function delAllFilters()
{
	['search', 'filter_uploader', 'filter_state', 'filter_access', 'filter_lang', 'filter_url',
		'filter_stamp', 'filter_secure', 'filter_ext', 'item_id', 'filter_order', 'filter_order_Dir'].forEach(delFilter);
}

function disabledEventPropagation(event)
{
	event.stopPropagation();
}

function fman_zoom_thumb(event, control)
{
	event.stopPropagation();
	const box = control.closest('.fc-fileman-grid-thumb-box');
	const image = box?.querySelector('img.fc-fileman-thumb');
	const button = box?.querySelector('.fc-fileman-preview-btn');
	if (!image) return;

	const overlay = document.getElementById('fc-fileman-overlay');
	if (image.classList.contains('fc_zoomed'))
	{
		button?.classList.remove('active', 'btn-info');
		image.classList.remove('fc_zoomed');
		setTimeout(() => {
			image.classList.remove('fc_zooming');
			FlexiForm.show(overlay, false);
		}, 320);
	}
	else if (!image.classList.contains('fc_zooming'))
	{
		FlexiForm.show(overlay);
		image.classList.add('fc_zooming');
		requestAnimationFrame(() => requestAnimationFrame(() => {
			image.classList.add('fc_zoomed');
			button?.classList.add('active', 'btn-info');
		}));
	}
}

document.addEventListener('keydown', event => {
	if (event.defaultPrevented || event.key !== 'Escape') return;
	const image = document.querySelector('img.fc-fileman-thumb.fc_zoomed');
	if (!image) return;
	event.preventDefault();
	const button = image.closest('.fc-fileman-grid-thumb-box')?.querySelector('.fc-fileman-preview-btn');
	button?.focus();
	fman_zoom_thumb(event, image);
});

function fman_toggle_thumb_selection(box, selected)
{
	if (!box) return;
	box.classList.toggle('selected', selected);
	box.querySelector('.fc-fileman-selection-mark')?.classList.toggle('selected', selected);
}

function fman_sync_cid(id, fromCheckbox)
{
	const input = document.getElementById('cb' + id);
	const box = document.getElementById('_cb' + id)?.closest('.fc-fileman-grid-thumb-box');
	if (!input) return;
	if (!fromCheckbox) input.click();
	fman_toggle_thumb_selection(box, input.checked);
}

function fman_set_cids(input)
{
	const selected = input.checked;
	input.closest('.btn')?.classList.toggle('".$this->btn_iv_class."', selected);
	document.querySelectorAll('.adminthumbs.fcmanthumbs > .fc-fileman-grid-thumb-box').forEach(box => {
		fman_toggle_thumb_selection(box, selected);
	});
}

function fman_toggle_add_files(button)
{
	const panel = document.getElementById('fc-fileman-addfiles-col');
	const shown = !FlexiForm.visible(panel);
	const list = document.getElementById('fc-fileman-fileslist-col');
	list.classList.toggle('span6', shown);
	list.classList.toggle('col-md-6', shown);
	fc_config_store(FCMAN_conf, 'addfiles_box', shown ? 1 : 0);
	fc_toggle_box_via_btn(panel, button, '', shown ? button.nextElementSibling : button.previousElementSibling, shown ? 1 : 0);
	return false;
}

function fman_switch_view(button, thumbnails)
{
	fc_toggle_view_mode(button);
	const chooser = document.getElementById('fc_mainChooseColBox_btn');
	if (thumbnails && chooser.classList.contains('btn-primary')) chooser.click();
	chooser.classList.toggle('disabled', thumbnails);
	chooser.style.pointerEvents = thumbnails ? 'none' : '';
}

var _file_data = new Array();
";

// Output file data JSON encoded so that they are available to JS code
// but exclude parameters and other array data from encoding since we will not need them
foreach ($this->rows as $i => $row)
{
	$data = new stdClass();
	foreach($row as $j => $d) {
		if (!is_array($d) && !is_object($d)) $data->$j = mb_convert_encoding($d ?? '' , 'UTF-8');
	}
	if ($isFilesElement && !$this->folder_mode && ($this->field->field_type ?? '') === 'file')
	{
		$data->pdf_preview = flexicontent_security::pdfThumbnailUrl($row, (bool) $this->field->parameters->get('limit_by_uploader', 0));
	}
	$js .= '  _file_data[' . $i . '] = ' . json_encode($data) . ";\n";
}

if ($js)
{
	$document->addScriptDeclaration($js);
}
$js = '';



// ***
// *** Slider for files list view
// ***

flexicontent_html::loadFramework('nouislider');

$cfg = new stdClass();
$cfg->slider_name = 'fc-fileman-list-thumb-size';
$cfg->element_selector = 'div.fc-fileman-list-thumb-box';
$cfg->element_class_prefix = 'thumb_';
$cfg->values = array(40, 60, 90, 120, 150);

$thumb_size['fm-list'] = $jinput->cookie->get($cfg->slider_name . '-val', 40, 'int');
$cfg->initial_pos = (int) array_search($thumb_size['fm-list'], $cfg->values);
if ($cfg->initial_pos === false)
{
	$cfg->initial_pos = 0;
}
$thumb_size['fm-list'] = $cfg->values[$cfg->initial_pos];
$jinput->cookie->set($cfg->slider_name . '-val', $thumb_size['fm-list']);

$cfg->labels = array();
foreach($cfg->values as $value) $cfg->labels[] = $value .'x'. $value;
//include(dirname(__FILE__). '/../../filemanager/tmpl/layouts/single_slider.php');

$element_classes = array();
foreach($cfg->values as $value) $element_classes[] = $cfg->element_class_prefix . $value;

$element_class_list = implode(' ', $element_classes);
$step_values = '[' . implode(', ', $cfg->values) . ']';
$step_labels = '["' . implode('", "', $cfg->labels) . '"]';

$js .= "
	fc_attachSingleSlider({
		'name': '".$cfg->slider_name."',
		'step_values': ".$step_values.",
		'step_labels': ".$step_labels.",
		'initial_pos': ".$cfg->initial_pos.",
		'start_hidden': false,
		'element_selector': '".$cfg->element_selector."',
		'element_class_list': '".$element_class_list."',
		'element_class_prefix': '".$cfg->element_class_prefix."',
		'elem_container_selector': '',
		'elem_container_class': '',
		'elem_container_prefix': '',
	});
";



// ***
// *** Slider for files grid view
// ***

$cfg = new stdClass();
$cfg->slider_name = "fc-fileman-grid-thumb-size";
$cfg->element_selector = "div.fc-fileman-grid-thumb-box";
$cfg->element_class_prefix = "thumb_";
$cfg->values = array(90, 120, 150, 200, 250);
$cfg->labels = array();

$thumb_size['fm-grid'] = $jinput->cookie->get($cfg->slider_name . '-val', 90, 'int');
$cfg->initial_pos = (int) array_search($thumb_size['fm-grid'], $cfg->values);
if ($cfg->initial_pos === false)
{
	$cfg->initial_pos = 0;
}
$thumb_size['fm-grid'] = $cfg->values[$cfg->initial_pos];
$jinput->cookie->set($cfg->slider_name . '-val', $thumb_size['fm-grid']);

foreach($cfg->values as $value) $cfg->labels[] = $value .'x'. $value;
//include(dirname(__FILE__). '/../../filemanager/tmpl/layouts/single_slider.php');

$element_classes = array();
foreach($cfg->values as $value) $element_classes[] = $cfg->element_class_prefix . $value;

$element_class_list = implode(' ', $element_classes);
$step_values = '[' . implode(', ', $cfg->values) . ']';
$step_labels = '["' . implode('", "', $cfg->labels) . '"]';

$js .= "
	fc_attachSingleSlider({
		'name': '".$cfg->slider_name."',
		'step_values': ".$step_values.",
		'step_labels': ".$step_labels.",
		'initial_pos': ".$cfg->initial_pos.",
		'start_hidden': true,
		'element_selector': '".$cfg->element_selector."',
		'element_class_list': '".$element_class_list."',
		'element_class_prefix': '".$cfg->element_class_prefix."',
		'elem_container_selector': '',
		'elem_container_class': '',
		'elem_container_prefix': '',
	});
";



if ($enable_multi_uploader && $can_upload)
{
	// ***
	// *** Create slider for resizing thumbnails in uploader
	// ***

	$cfg = new stdClass();
	$cfg->slider_name = 'fc-uploader-grid-thumb-size';
	$cfg->elem_container_selector = '#'.$uploader_tag_id . $up_sfx_n;
	$cfg->element_selector = '#'.$uploader_tag_id . $up_sfx_n .' .fc-native-upload-list > li';
	$cfg->element_class_prefix = 'thumb_';
	$cfg->values = array(90, 120, 150, 200, 250);
	$cfg->labels = array();

	$thumb_size['up-grid'] = $jinput->cookie->get($cfg->slider_name . '-val', 90, 'int');
	$cfg->initial_pos = (int) array_search($thumb_size['up-grid'], $cfg->values);
	if ($cfg->initial_pos === false)
	{
		$cfg->initial_pos = 1;
	}
	$thumb_size['up-grid'] = $cfg->values[$cfg->initial_pos];
	$jinput->cookie->set($cfg->slider_name . '-val', $thumb_size['up-grid']);

	foreach($cfg->values as $value) $cfg->labels[] = $value .'x'. $value;

	$element_classes = array();
	foreach($cfg->values as $value) $element_classes[] = $cfg->element_class_prefix . $value;

	$element_class_list = implode(' ', $element_classes);
	$step_values = '[' . implode(', ', $cfg->values) . ']';
	$step_labels = '["' . implode('", "', $cfg->labels) . '"]';

	$upload_options = array(
		'action' => Uri::base(true) . '/index.php?option=com_flexicontent&task=filemanager.uploads'
			. '&language=' . rawurlencode($app->getLanguage()->getTag())
			. '&view='.$this->view
			. '&history=' . ($isFilesElement ? 1 : 0)
			. '&fieldid='.$this->fieldid . '&u_item_id='.$this->u_item_id
			. '&'.\Joomla\CMS\Session\Session::getFormToken().'=1',
		'upload_maxcount' => 0,
		'layout' => $this->layout,
		'edit_properties' => true,
		'add_size_slider' => true,
		'refresh_on_complete' => true,
		'height_spare' => ($isFilesElement ? 350 : 430),
		'thumb_size_slider_cfg' => "{
			name: '".$cfg->slider_name."',
			step_values: ".$step_values.",
			step_labels: ".$step_labels.",
			initial_pos: ".$cfg->initial_pos.",
			element_selector: '".$cfg->element_selector."',
			element_class_list: '',
			element_class_prefix: '',
			elem_container_selector: '".$cfg->elem_container_selector."',
			elem_container_class: '".$element_class_list."',
			elem_container_prefix: '".$cfg->element_class_prefix."'
		}"
	);

	require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/html/fc_service_registry.php';
	flexicontent_register_html_helpers(JPATH_SITE . '/components/com_flexicontent/helpers/html');
	$upConf = HTMLHelper::_('fcuploader.getUploadConf', $this->field);
	$uploader_html = HTMLHelper::_('fcuploader.getUploader', $this->field, $this->u_item_id, $uploader_tag_id, $up_sfx_n, $upload_options);

	if (!$picker_dashboard)
	{
		$js .= '
			setTimeout(function(){
				// Show outer container of uploader
				FlexiForm.show(document.getElementById("fc-fileman-formbox-2"));
				document.getElementById("'.$uploader_tag_id . $up_sfx_n.'").style.minHeight = "180px";

				// Show uploader
				'.$uploader_tag_id.'.toggleUploader("'.$up_sfx_n.'");

				// Also set filelist height
				'.$uploader_tag_id.'.autoResize("'.$up_sfx_n.'");

				fctabber["fc-fileman-addfiles"]?.tabShow(0);

				// Hide basic uploader form if using multi-uploader script
				FlexiForm.show(document.getElementById("fc-fileman-formbox-1"), false);
			}, 20);
		';
	}
}

if ($use_jmedia_man && $use_links)
{
	$js .= '
	//document.getElementById("file-jmedia-data").disabled = true;
	';
}

if ($js)
{
	$document->addScriptDeclaration('
		FlexiForm.ready(function()
		{
			' . $js . '
			document.getElementById("adminForm")?.addEventListener("change", event => {
				const checkbox = event.target;
				if (checkbox.type === "checkbox" && checkbox.name === "cid[]" && /^cb\d+$/.test(checkbox.id)) {
					fman_sync_cid(checkbox.id.slice(2), true);
				}
			});
		});
	');
}


?>

	<div id="fc-fileman-overlay" onclick="document.querySelectorAll('img.fc_zoomed').forEach(image => image.click());"></div>


	<div id="flexicontent" class="flexicontent<?php echo $libraryPicker ? ' fc-file-library' : ''; ?>">

		<div class="<?php echo FLEXI_J40GE ? 'row' : 'row-fluid'; ?>" id="fileman">

			<?php if (!empty( $this->sidebar) && FLEXI_J40GE == false) : ?>

			<div id="j-sidebar-container" class="span2 col-md-2">

				<?php echo str_replace('type="button"', '', $this->sidebar); ?>

			</div>

			<div id="j-main-container" class="span10 col-md-10">

				<?php else : ?>

				<div id="j-main-container" class="span12 col-md-12">

					<?php endif;?>


					<?php if ($isFilesElement): ?>
						<div class="alert alert-info" style="display: none; width: 300px;">
							<?php echo Text::_('FLEXI_ASSIGNING') . ' ... ' . Text::_('FLEXI_PLEASE_WAIT'); ?>
						</div>
					<?php endif; ?>


					<?php /* echo HTMLHelper::_('tabs.start'); */ ?>
					<!--<div class="fctabber" id="fc-fileman-addfiles">-->
					<div class="<?php echo FLEXI_J40GE ? 'row' : 'row-fluid'; ?> fc-fm-row">

						<!-- File listing -->

						<?php /* echo HTMLHelper::_('tabs.panel', Text::_( 'FLEXI_FILEMAN_LIST' ), 'filelist' ); */ ?>
						<!--
	<div class="tabbertab" id="filelist_tab" data-icon-class="icon-list">
		<h3 class="tabberheading hasTooltip" data-placement="bottom" title="<?php echo Text::_('FLEXI_FILES_REGISTRY_DESC'); ?>"> <?php echo Text::_('FLEXI_FILES_REGISTRY'); ?> </h3>
	-->
						<div class="<?php echo $show_addfiles ? 'span6 col-md-6' : ''; ?> fullwidth_1270" id="fc-fileman-fileslist-col" data-icon-class="icon-list">
							<fieldset class="fc-formbox" id="fc-fileman-formbox-0">

								<form action="index.php?option=<?php echo $this->option; ?>&amp;view=<?php echo $this->view; ?>&amp;layout=<?php echo $this->layout; ?>&amp;field=<?php echo $this->fieldid?>&amp;language=<?php echo rawurlencode($app->getLanguage()->getTag()); ?>" method="post" name="adminForm" id="adminForm">

									<?php if ($libraryPicker) : ?>
										<?php require __DIR__ . '/picker_toolbar.php'; ?>
									<?php else : ?>
									<div id="fc-managers-header" class="fc-mh-items fc-mh-solo fc-mh-fm">

										<?php if (!$this->folder_mode) : ?>

											<?php if (!empty($this->lists['scope_tip'])) : ?>
												<div class="fc-filter-head-box filter-search nowrap_box" style="margin: 0;">
													<?php echo $this->lists['scope_tip']; ?>
												</div>
											<?php endif; ?>

											<div class="fc-filter-head-box filter-search nowrap_box">
												<div class="btn-group <?php echo $this->ina_grp_class; ?>">
													<?php
													echo !empty($this->lists['scope']) ? $this->lists['scope'] : '';
													?>
													<input type="text" name="search" id="search" placeholder="<?php echo !empty($this->scope_title) ? $this->scope_title : Text::_('FLEXI_SEARCH'); ?>" value="<?php echo htmlspecialchars($this->lists['search'], ENT_QUOTES, 'UTF-8'); ?>" class="fcfield_textval" />
													<button title="" data-original-title="<?php echo Text::_('FLEXI_SEARCH'); ?>" class="<?php echo $btn_class . (FLEXI_J40GE ? ' btn-outline-dark ' : ' ') . $this->tooltip_class; ?>" onclick="if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();"><?php echo FLEXI_J30GE ? '<i class="icon-search"></i>' : Text::_('FLEXI_GO'); ?></button>

													<button type="button" id="fc_filters_box_btn" aria-label="<?php echo htmlspecialchars(Text::_('FLEXI_FILTERS'), ENT_QUOTES, 'UTF-8'); ?>" data-original-title="<?php echo Text::_('FLEXI_FILTERS'); ?>" class="<?php echo $this->tooltip_class . ' ' . ($this->count_filters ? 'btn ' . $this->btn_iv_class : $out_class); ?>" onclick="fc_toggle_box_via_btn('fc-filters-box', this, 'btn-primary', false, undefined, 1);">
														<?php echo '<i class="icon-filter"></i>' . ($isFilesElement && $this->count_filters ? Text::_('FLEXI_FILTERS') : ''); ?>
														<?php echo ($this->count_filters  ? ' <sup>' . $this->count_filters . '</sup>' : ''); ?>
													</button>

													<?php
													// Modern style of the filters box, selected in component configuration (Items Manager > Appearance)
													$filters_modern = (int) ComponentHelper::getParams('com_flexicontent')->get('backend_filters_style', 1) === 1;
													$filters_apply_btn = $filters_modern && (int) ComponentHelper::getParams('com_flexicontent')->get('backend_filters_apply', 1) === 1;
													?>
													<div id="fc-filters-box" <?php if (!$this->count_filters || empty($tools_state->filters_box)) echo 'style="display:none;"'; ?> class="fcman-abs<?php echo $filters_modern ? ' fc-filters-modern fc-filters-modern-fm' : ''; ?>">
														<?php
														/**
														 * When layout == image then some filters are not applicable
														 */
														if ($this->layout !== 'image')
														{
															echo !empty($this->cols['state']) ? $this->lists['filter_state'] : '';
															echo !empty($this->cols['access']) ? $this->lists['filter_access'] : '';
															echo !empty($this->cols['lang']) ? $this->lists['filter_lang'] : '';
															echo $this->lists['filter_url'];
															echo !empty($this->cols['stamp']) ? $this->lists['filter_stamp'] : '';
															echo !empty($this->cols['target']) && ! $dbFolder ? $this->lists['filter_secure'] : '';
														}

														echo $this->lists['filter_uploader'];
														echo $this->lists['filter_ext'];
														echo $this->lists['item_id'];
														?>

														<?php if ($filters_apply_btn) : ?>
														<div class="fc-filters-actions">
															<button type="button" class="btn btn-primary fc-filters-apply" onclick="if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();">
																<span class="icon-filter"></span> <?php echo Text::_('FLEXI_APPLY'); ?>
															</button>
														</div>
														<?php endif; ?>

														<button type="button" id="fc-filters-slide-btn" class="icon-arrow-up-2 btn btn-outline-secondary" title="<?php echo Text::_('FLEXI_HIDE'); ?>" style="cursor: pointer;" onclick="fc_toggle_box_via_btn('fc-filters-box', document.getElementById('fc_filters_box_btn'), 'btn-primary');"></button>
													</div>

													<?php if ($filters_apply_btn) : ?>
													<script>
														/* Apply-button mode: changing a filter inside the box does not reload the list immediately.
														   The filters are applied by the Apply button or by clicking outside of the box. */
														(function() {
															var box = document.getElementById('fc-filters-box');
															if (!box) return;
															var dirty = false;
															var els = box.querySelectorAll('[onchange*="submitform"]');
															for (var i = 0; i < els.length; i++) {
																els[i].removeAttribute('onchange');
																els[i].onchange = null;
															}
															var markDirty = function() { dirty = true; };
															box.addEventListener('change', markDirty, true);
															document.addEventListener('mousedown', function(e) {
																if (!dirty || box.contains(e.target)) return;
																dirty = false;
																if (!!document.adminForm.limitstart) document.adminForm.limitstart.value = 0;
																Joomla.submitform();
															}, true);
														})();
													</script>
													<?php endif; ?>

													<button title="" data-original-title="<?php echo Text::_('FLEXI_RESET_FILTERS'); ?>" class="<?php echo $btn_class . (FLEXI_J40GE ? ' btn-outline-dark ' : ' ') . $this->tooltip_class; ?>" onclick="if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; delAllFilters(); Joomla.submitform();"><?php echo FLEXI_J30GE ? '<i class="icon-cancel"></i>' : Text::_('FLEXI_CLEAR'); ?></button>
												</div>

											</div>

										<?php endif; ?>


										<?php if (!$this->folder_mode) : ?>

											<div class="fc-filter-head-box nowrap_box">
												<div class="limit nowrap_box">
													<?php
													$pagination_footer = $this->pagination->getListFooter();
													if (strpos($pagination_footer, '"limit"') === false) echo $this->pagination->getLimitBox();
													?>
												</div>

												<span class="fc_item_total_data nowrap_box fc-mssg-inline fc-info fc-nobgimage hidden-phone hidden-tablet">
						<?php echo @$this->resultsCounter ? $this->resultsCounter : $this->pagination->getResultsCounter(); // custom Results Counter ?>
					</span>

												<?php if (($getPagesCounter = $this->pagination->getPagesCounter())): ?>
													<span class="fc_pages_counter nowrap_box fc-mssg-inline fc-info fc-nobgimage">
						<?php echo $getPagesCounter; ?>
					</span>
												<?php endif; ?>
											</div>

										<?php endif; ?>

										<div class="fcclear"></div>

										<div class="nowrap_box fc-fm-toolbar">
											<div class="<?php echo $this->btn_sm_class . ' ' . $this->tooltip_class; ?>" style="padding: 0 0 0 4px;"
											     data-title="<?php echo flexicontent_html::getToolTip('', 'JGLOBAL_CHECK_ALL', 1, 1); ?>" data-placement="bottom"
											>
												<div class="group-fcset" style="display: inline-block; vertical-align: middle;">
													<input type="checkbox" name="checkall-toggle" id="checkall-toggle" value=""
													       onclick="Joomla.checkAll(this); fman_set_cids(this);" style="display: none;" />
													<label for="checkall-toggle" class="green single" style="color: inherit;">
														&nbsp;<?php echo Text::_('FLEXI_ALL'); ?>
													</label>&nbsp;
												</div>
											</div>

											<?php if ($enable_multi_uploader && $can_upload && !$this->require_ftp && ($uploader_html->allowed ?? true)) : ?>
												<button type="button" class="btn btn-primary" data-fc-upload-dashboard
													onclick="<?php echo $uploader_tag_id; ?>.openDashboard('<?php echo $up_sfx_n; ?>', this)">
													<span class="icon-upload" aria-hidden="true"></span>
													<?php echo Text::_('FLEXI_UPLOAD_FILES'); ?>
												</button>
											<?php elseif ($enable_multi_uploader && $can_upload && !$this->require_ftp) : ?>
												<?php /* The site refuses this user's uploads: say why instead of offering them */ ?>
												<?php echo $uploader_html->container; ?>
											<?php endif; ?>
											<?php if ($picker_dashboard && $has_link_tab) : ?>
												<button type="button" class="btn btn-outline-secondary" onclick="fc_showAsDialog(document.getElementById('fc-fileman-addfiles'), 0, 0, null, {title: this.textContent.trim(), visibleOnClose: 0});">
													<span class="icon-link" aria-hidden="true"></span> <?php echo Text::_($use_jmedia_man ? 'FLEXI_ADD_LINK' : 'FLEXI_ADD_URL'); ?>
												</button>
											<?php elseif (!$picker_dashboard) : ?>
											<?php echo '
						<button type="button" style="cursor: pointer;" class="fc_shown_1271 ' . $this->btn_sm_class . ' btn-success ' . $this->tooltip_class . '"
							onclick="var box = document.getElementById(\'fc-fileman-addfiles\'); fc_fm_add_handle = fc_showAsDialog(box, 0, 0, null, { title: \'' . Text::_('FLEXI_ADD_FILE',  true) . '\', visibleOnClose: 1, paddingW: 10, paddingH: 10}); return false;"
							data-title="' . flexicontent_html::getToolTip('', 'FLEXI_ADD_FILE', 1, 1) . '" data-placement="bottom"
						>
							<span class="icon-upload"></span>
						</button>
					'; ?>
											<?php echo '
						<button type="button" style="' . ($show_addfiles ? 'display: none;' : '') . '" class="fc_hidden_1270 btn-success fc_noeffect ' . $this->btn_sm_class . ' ' . $this->tooltip_class . '"
							onclick="return fman_toggle_add_files(this);"
							data-title="' . flexicontent_html::getToolTip('', 'FLEXI_ADD_FILE', 1, 1) . '" data-placement="bottom"
						>
							<span class="icon-upload"></span>
						</button>
					'; ?>
											<?php echo '
						<button type="button" style="' . (!$show_addfiles ? 'display: none;' : '') . '" class="fc_hidden_1270 fc_noeffect ' . $this->btn_sm_class . ' ' . $this->tooltip_class . '"
							onclick="return fman_toggle_add_files(this);"
							data-title="' . flexicontent_html::getToolTip('', 'FLEXI_EXPAND', 1, 1) . '" data-placement="bottom"
						>
							<span class="icon-expand-2"></span>
						</button>
					'; ?>
											<?php endif; ?>

											<?php if ($isFilesElement): ?>
												<div class="fc-iblock nowrap_box" style="position: relative; vertical-align: middle;">
							<button type="button" class="btn btn-primary <?php echo $this->btn_sm_class . ' ' . $this->tooltip_class; ?>" id="insert_selected_btn" onclick="fc_fileselement_assign_files();"
							      data-title="<?php echo flexicontent_html::getToolTip('', 'FLEXI_FILEMAN_INSERT_SELECTED', 1, 1); ?>" data-placement="bottom">
								<span class="icon-plus"></span> <?php echo Text::_('FLEXI_INSERT'); ?>
							</button>
													<button type="button" class="<?php echo $this->btn_sm_class . ' ' . $this->tooltip_class; ?>" onclick="fc_fileselement_delete_files()" data-title="<?php echo flexicontent_html::getToolTip('', 'FLEXI_DELETE', 1, 1); ?>" data-placement="bottom">
								<span class="icon-remove" style="color: darkred;"></span>
							</button>
												</div>
											<?php endif; ?>


											<div class="btn-group" style="margin: 0 12px;">
												<button type="button" class="<?php echo $this->btn_sm_class; ?> list-view <?php echo $this->tooltip_class; ?> active" id="btn-fman-list-view"
												        onclick="fman_switch_view(this, false);" data-toggle_selector=".fman_list_element" style="min-width: 40px;"
												        data-title="<?php echo flexicontent_html::getToolTip('', 'FLEXI_FILEMAN_DETAILS', 1, 1); ?>" data-placement="bottom"
												>
													<i class="icon-list-view"></i>
												</button>
												<button type="button" class="<?php echo $this->btn_sm_class; ?> grid-view <?php echo $this->tooltip_class; ?>" id="btn-fman-grid-view"
												        onclick="fman_switch_view(this, true);" data-toggle_selector=".fman_grid_element" style="min-width: 40px;"
												        data-title="<?php echo flexicontent_html::getToolTip('', 'FLEXI_FILEMAN_GRID', 1, 1); ?>" data-placement="bottom"
												>
													<i class="icon-grid-view"></i>
												</button>
											</div>

											<div class="fc-iblock nowrap_box" style="position: relative; vertical-align: middle;">
												<button type="button" id="fc_mainChooseColBox_btn" aria-label="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_COLUMNS'), ENT_QUOTES, 'UTF-8'); ?>" class="<?php echo $this->tooltip_class . ' ' . $this->btn_sm_class . ' ' . $out_class; ?> hidden-phone" onclick="fc_toggle_box_via_btn('mainChooseColBox', this, 'btn-primary');" data-title="<?php echo flexicontent_html::getToolTip('FLEXI_COLUMNS', 'FLEXI_ABOUT_AUTO_HIDDEN_COLUMNS', 1, 1); ?>" data-placement="bottom">
													<span class="icon-contract"></span><sup id="columnchoose_totals"></sup>
												</button>

												<div id="mainChooseColBox" class="group-fcset fcman-abs" style="display:none;"></div>
											</div>

											<?php if (!empty($this->minihelp) && FlexicontentHelperPerm::getPerm()->CanConfig): ?>
											<button type="button" id="fc-mini-help_btn" class="<?php echo $this->btn_sm_class . ' ' . $out_class; ?>" onclick="fc_toggle_box_via_btn('fc-mini-help', this, 'btn-primary');" >
											<span class="icon-help"></span>
											<?php echo $this->minihelp; ?>
										</button>
									<?php endif; ?>

										<div class="fc-iblock fc-fm-thumbsize">
										<select id="fc-fileman-list-thumb-size-sel" name="fc-fileman-list-thumb-size-sel" style="display: none;"></select>
										<div id="fc-fileman-list-thumb-size_nouislider" class="fman_list_element" style="display: none; max-width: 180px;"></div>
										<div class="fc_slider_input_box">
											<input id="fc-fileman-list-thumb-size-val" name="fc-fileman-list-thumb-size-val" type="text" size="12" value="140" />
										</div>

										<select id="fc-fileman-grid-thumb-size-sel" name="fc-fileman-grid-thumb-size-sel" style="display: none;"></select>
										<div id="fc-fileman-grid-thumb-size_nouislider" class="fman_grid_element" style="display: none; max-width: 180px;"></div>
										<div class="fc_slider_input_box">
											<input id="fc-fileman-grid-thumb-size-val" name="fc-fileman-grid-thumb-size-val" type="text" size="12" value="140" />
										</div>

									</div>
									</div>

						</div>

									<?php endif; ?>

						<?php if ($libraryPicker) : ?><div class="fc-picker-table"><?php endif; ?>
						<table id="adminListTableFC<?php echo $this->getModel()->view_id; ?>" class="adminlist table fcmanlist fman_list_element">
							<thead>
							<tr>
								<th class="center hidden-phone" data-col="num"><?php echo Text::_( 'FLEXI_NUM' ); ?></th>

								<th data-col="cb">
									<?php if ($libraryPicker) : /* Selects all files of the current page */ ?>
										<div class="group-fcset">
											<input type="checkbox" id="checkall-toggle-head" data-picker-checkall onclick="Joomla.checkAll(this); fman_set_cids(this);">
											<label for="checkall-toggle-head" class="green single" title="<?php echo $this->escape(Text::_('JGLOBAL_CHECK_ALL')); ?>">
												<span class="sr-only"><?php echo Text::_('JGLOBAL_CHECK_ALL'); ?></span>
											</label>
										</div>
									<?php else : ?>
										&nbsp;
									<?php endif; ?>
								</th>

								<?php if (!empty($this->cols['file_id'])) : ?>
									<th class="center hideOnDemandClass col_id hidden-phone hidden-tablet" data-col="id">
										<?php echo HTMLHelper::_('grid.sort', 'FLEXI_ID', 'a.id', $this->lists['order_Dir'], $this->lists['order']); ?>
									</th>
								<?php endif; ?>

								<th class="center hideOnDemandClass" data-col="thumb"><?php echo Text::_( 'FLEXI_THUMB' ); ?></th>
								<th class="left" data-col="title">
									<?php if (!$this->folder_mode) : ?>
										<?php echo HTMLHelper::_('grid.sort', 'FLEXI_FILENAME', 'a.filename_displayed', $this->lists['order_Dir'], $this->lists['order'] ); ?>
										&nbsp; -- &nbsp;
										<?php echo HTMLHelper::_('grid.sort', 'FLEXI_FILE_DISPLAY_TITLE', 'a.altname', $this->lists['order_Dir'], $this->lists['order'] ); ?>
									<?php else: ?>
										<?php echo Text::_('FLEXI_FILENAME'); ?>
									<?php endif; ?>
								</th>

								<?php foreach (array(1, 2) as $n) : ?>
									<?php if (!empty($this->cols['custom' . $n])) : ?>
										<th class="left hideOnDemandClass hidden-phone" data-col="custom<?php echo $n; ?>" data-col-label="<?php echo htmlspecialchars($this->custom_headings[$n]['label'], ENT_QUOTES, 'UTF-8'); ?>">
											<?php echo HTMLHelper::_('grid.sort', htmlspecialchars($this->custom_headings[$n]['label'], ENT_QUOTES, 'UTF-8'), 'a.custom' . $n, $this->lists['order_Dir'], $this->lists['order'] ); ?>
											<?php if ($this->custom_headings[$n]['tip'] !== '') : ?>
												<span class="icon-info-circle" tabindex="0" title="<?php echo htmlspecialchars($this->custom_headings[$n]['tip'], ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($this->custom_headings[$n]['tip'], ENT_QUOTES, 'UTF-8'); ?>"></span>
											<?php endif; ?>
										</th>
									<?php endif; ?>
								<?php endforeach; ?>

								<?php if (!empty($this->cols['state'])) : ?>
									<th class="center hideOnDemandClass" data-col="state">
										<?php echo HTMLHelper::_('grid.sort', 'FLEXI_PUBLISHED', 'a.published', $this->lists['order_Dir'], $this->lists['order'] ); ?>
									</th>
								<?php endif; ?>
								<?php if (!empty($this->cols['access'])) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="access">
										<?php echo HTMLHelper::_('grid.sort', 'FLEXI_ACCESS', 'a.access', $this->lists['order_Dir'], $this->lists['order'] ); ?>
									</th>
								<?php endif; ?>
								<?php if (!empty($this->cols['lang'])) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="lang">
										<?php echo HTMLHelper::_('grid.sort', 'FLEXI_LANGUAGE', 'a.language', $this->lists['order_Dir'], $this->lists['order'] ); ?>
									</th>
								<?php endif; ?>

								<?php if ($this->folder_mode) : ?>
									<th class="center hideOnDemandClass" data-col="size"><?php echo Text::_('FLEXI_SIZE'); ?></th>
								<?php else : ?>
									<th class="center hideOnDemandClass" data-col="size"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_SIZE', 'a.size', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if (!empty($this->cols['hits'])) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="hits"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_HITS', 'a.hits', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if (!empty($this->cols['target'])) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="target" data-col-label="<?php echo Text::_('FLEXI_URL_SECURE', true); ?>"><?php echo $secure_folder_tip; ?><?php echo HTMLHelper::_('grid.sort', 'FLEXI_URL_SECURE', 'a.secure', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if (!empty($this->cols['stamp'])) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="stamp" data-col-label="<?php echo Text::_('FLEXI_DOWNLOAD_STAMPING', true); ?>"><?php echo $stamp_folder_tip; ?><?php echo HTMLHelper::_('grid.sort', 'FLEXI_DOWNLOAD_STAMPING', 'a.stamp', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if (!empty($this->cols['usage'])) : ?>
									<th class="left hideOnDemandClass hidden-phone" data-col="usage" colspan="2"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_USAGE', 'a.assignments', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if ($show_items_col) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="items"><?php echo Text::_( 'FLEXI_FILE_NUM_ITEMS' ); ?> </th>
								<?php endif; ?>

								<?php if (!empty($this->cols['uploader'])) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="uploader"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_UPLOADER', 'uploader', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if (!empty($this->cols['upload_time'])) : ?>
									<th class="center hideOnDemandClass hidden-phone hidden-tablet" data-col="time"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_UPLOAD_TIME', 'a.uploaded', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if (!$isFilesElement) : ?>
									<th class="center hideOnDemandClass hidden-phone" data-col="estorage"><?php echo HTMLHelper::_('grid.sort', 'E-storage', 'estorage', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
								<?php endif; ?>

								<?php if ($isFilesElement) : /* Direct delete button for fileselement view */ ?>
									<th data-col="del" data-col-label="<?php echo Text::_('FLEXI_REMOVE', true); ?>">&nbsp;</th>
								<?php endif; ?>

							</tr>
							</thead>

							<tbody>
							<?php
							$canCheckinRecords = $user->authorise('core.admin', 'com_checkin');
							$canManage = FlexicontentHelperPerm::getPerm()->CanFiles;

							// Component level ACL we do not have per file ACL
							$canedit       = $user->authorise('flexicontent.editfile', 'com_flexicontent');
							$caneditown    = $user->authorise('flexicontent.editownfile', 'com_flexicontent');
							$candelete     = $user->authorise('flexicontent.deletefile', 'com_flexicontent');
							$candeleteown  = $user->authorise('flexicontent.deleteownfile', 'com_flexicontent');
							$canpublish    = $user->authorise('flexicontent.publishfile', 'com_flexicontent');
							$canpublishown = $user->authorise('flexicontent.publishownfile', 'com_flexicontent');

							$file_is_selected = false;

							$imagesExt = array('png', 'gif', 'jpeg', 'jpg', 'webp', 'wbmp', 'bmp', 'ico');
							$index = $jinput->get('index', 0, 'INT');

							// In the case we skip rows, we need a reliable incrementing counter with no holes, used for e.g. even / odd row class
							$k = 0;

							foreach ($this->rows as $i => $row)
							{
								$row->checked_out = $this->folder_mode ? 0 : $row->checked_out;
								$isOwner = $user->id && !empty($row->uploaded_by) && $row->uploaded_by == $user->id;

								// Permissions
								$row->canCheckin   = empty($row->checked_out) || $row->checked_out == $user->id || $canCheckinRecords;
								$row->canEdit      = $canedit || ($caneditown && $isOwner);
								$row->canEditState = $canpublish || ($canpublishown && $isOwner);
								$row->canDelete    = $candelete || ($candeleteown && $isOwner);

								unset($thumb_or_icon);
								$filename = str_replace( array("'", "\""), array("\\'", ""), $row->filename );
								$filename_original = str_replace( array("'", "\""), array("\\'", ""), $row->filename_original );
								$filename_original = $filename_original ? $filename_original : $filename;

								$fileid = $this->folder_mode ? '' : $row->id;

								// Check if file is NOT an known / allowed image, and skip it if LAYOUT is 'image' otherwise display a 'type' icon
								$ext = strtolower($row->ext);
								$is_img = in_array($ext, $imagesExt);

								if (!$is_img && $this->layout === 'image')
								{
									continue;
								}

								if (!$is_img)
								{
									$thumb_or_icon = empty($row->icon) ? '' : HTMLHelper::image($row->icon, $filename);
								}

								if ($this->folder_mode)
								{
									$file_abspath = $this->img_folder . DS . $filename;
								}

								elseif (!$row->url)
								{
									$path = !empty($row->secure) ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH;  // JPATH_ROOT . DS . <media_path | file_path>
									$file_abspath = $path . DS . $filename;
								}
								else
								{
									// URL or media manager link
									$file_abspath = $row->url == 2
										? JPATH_ROOT . '/' . $filename
										: $filename;

									$thumb_or_icon = $row->url == 1 ? 'URL' : (!$is_img ? HTMLHelper::image($row->icon, $filename) : '');
								}

								// Clean the file path
								$file_abspath = Path::clean($file_abspath);

								// Source for phpThumb: a path relative to the site root when the file is inside it (no server
								// paths in URLs), otherwise the absolute path as it is (phpThumb decides whether it is allowed)
								$file_src   = str_replace('\\', '/', $file_abspath);
								$site_root  = rtrim(str_replace('\\', '/', JPATH_SITE), '/') . '/';
								$file_inroot = stripos($file_src, $site_root) === 0;
								$file_src   = $file_inroot ? substr($file_src, strlen($site_root)) : $file_src;

								// Use the same format for output if possible
								$file_format = flexicontent_images::phpThumbFormat($file_src);

								if (empty($thumb_or_icon))
								{
									$thumb_or_icon = file_exists($file_abspath)
										? '<img class="fc-fileman-thumb" onclick="if (this.classList.contains(\'fc_zoomed\')) { fman_zoom_thumb(event, this); return false; }" src="' . flexicontent_images::phpThumbURL(array('src' => $file_src, 'w' => 800, 'h' => 800, 'zc' => 1, 'q' => 95, 'f' => 'jpeg', 'ar' => 'x'), true, true, !$file_inroot) . '" alt="'.$filename_original.'" />'
										: '<span class="badge badge-box badge-important">'.Text::_('FLEXI_FILE_NOT_FOUND').'</span>';
								}

								$row->thumb_or_icon = $thumb_or_icon;

								if (!$this->folder_mode && !$this->is_pending)
								{
									$row->count_assigned = 0;

									foreach ($this->assigned_fields_labels as $field_type => $ignore)
									{
										$row->count_assigned += $row->{'assigned_'.$field_type};
									}

									if ($row->count_assigned)
									{
										$row->assigned = array();

										foreach ($this->assigned_fields_labels as $field_type => $field_label)
										{
											if ($row->{'assigned_' . $field_type})
											{
												$icon_name = $this->assigned_fields_icons[$field_type];
												$tip = $row->{'assigned_'.$field_type} . ' ' . $field_label;
												$image = HTMLHelper::image('administrator/components/com_flexicontent/assets/images/'.$icon_name.'.png', $tip, array('title' => htmlspecialchars($usage_in_str.' '.$field_type.' '.$fields_str, ENT_COMPAT, 'UTF-8')) );
												$row->assigned[] = $row->{'assigned_'.$field_type} . ' ' . $image;
											}
										}

										$row->assigned = implode('&nbsp;&nbsp;| ', $row->assigned);
									}
									else
									{
										$row->assigned = Text::_( 'FLEXI_NOT_ASSIGNED' );
									}
								}

								// Displayed filename calculated for DB-mode only
								else
								{
									$row->filename_displayed = $row->filename_original ? $row->filename_original : $row->filename;
								}

								// For media manager links, display only the filename as EDIT link
								if ($row->url == 2) {
									$row->filename_displayed = basename($row->filename_displayed);
								}


								if ($isFilesElement)
								{
									// File preview icon for content form
									$file_is_selected = isset($this->pending_file_names[$row->filename]);
									$file_preview = !in_array($ext, $imagesExt) ? '' : flexicontent_images::phpThumbURL(array('src' => $file_src, 'w' => $this->thumb_w, 'h' => $this->thumb_h, 'zc' => 1, 'q' => 95, 'ar' => 'x', 'f' => $file_format), true, true, !$file_inroot);

									// Link to assign file value into the content form. This is plain JS (the edit link helper encodes it for the attribute),
									// so names are printed as JavaScript string literals, and the preview URL without its HTML entities
									$fc_js_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE;
									$file_preview_js = json_encode(str_replace('&amp;', '&', $file_preview), $fc_js_flags);
									$row->file_assign_link = $this->assign_mode ?
										"window.parent.fcfield_assignImage" . $this->fieldid . "(fcfiles_targetid, " . json_encode((string) $row->filename, $fc_js_flags) . ", " . $file_preview_js . ", fcfiles_keep_modal, " . json_encode((string) ($row->filename_original ? $row->filename_original : $row->filename), $fc_js_flags) . "); document.getElementById('file" . $row->id . "').className='striketext';" :
										"fc_fileselement_assign_file(fcfiles_targetid, _file_data['" . $i . "'], " . $file_preview_js . ");";
								}

								// Link to items using the file (backend only)
								$item_link = !$isAdmin || !$show_items_col ? '' : 'index.php?option=com_flexicontent&amp;view=items&amp;filter_catsinstate=99&amp;filter_fileid='. $row->id.'&amp;fcform=1&amp;filter_state=ALL';
								?>
								<tr class="<?php echo 'row' . ($k % 2); ?>">
									<td class="center hidden-phone" data-col="num">
										<?php echo $this->pagination->getRowOffset($i); ?>
									</td>

									<td class="center <?php echo ($file_is_selected ? ' is-pending-file' : ''); ?>" data-col="cb">
										<!--div class="adminlist-table-row"></div-->
										<?php echo HTMLHelper::_($hlpname . '.grid_id', $i,
											!$this->folder_mode ? $row->id : rawurlencode($filename),
											false, 'cid', 'cb', '', 'fman_sync_cid(' . $i . ', 1);'
										);
										?>
									</td>

									<?php if (!empty($this->cols['file_id'])) : ?>
										<td class="center col_id hidden-phone hidden-tablet" data-col="id">
											<?php
											echo $row->id;
											$urlvars = ['id' => $row->id]; // ['id' => $row->id, 'cid' => 0, 'fid' => 0];  // cid : content item id, fid : field id, id : file id
											$link = flexicontent_html::getSefUrl(FlexicontentHelperRoute::getTaskRoute($row->id, 'download_file', 0, $urlvars), $xhtml = true, $ssl = null);
											$link = trim(Uri::root(), '/') . str_replace(Uri::root(true), '', $link);

											echo '
											<a href="javascript:;" onclick="document.querySelector(\'#copyUrlModal .linkbox\').textContent = \''.$link.'\'"
												class="toolbar btn btn-info btn-copy-url" data-clipboard-text="'.$link.'"
												data-toggle="modal" data-target="#copyUrlModal" data-bs-toggle="modal" data-bs-target="#copyUrlModal">'
												. '<span class="icon-link"></span>
											</a>
											';
											?>
										</td>
									<?php endif; ?>

									<td class="center" data-col="thumb">
										<div class="fc-fileman-list-thumb-box thumb_<?php echo $thumb_size['fm-list'] ; ?>" onclick="fman_sync_cid(<?php echo $i; ?>, 0);">
											<?php echo $thumb_or_icon; ?>
										</div>
									</td>

									<td class="col_title smaller" data-col="title">
										<?php
										if (!$isFilesElement)
										{
											/**
											 * Display an edit pencil or a check-in button if: either (a) current user has Global
											 * Checkin privilege OR (b) record checked out by current user, otherwise display a lock
											 */
											echo HTMLHelper::_($hlpname . '.checkedout', $row, $user, $i);

											/**
											 * Display title with edit link ... (row editable and not checked out)
											 * Display title with no edit link ... if row is not-editable for any reason (no ACL or checked-out by other user)
											 */
											echo HTMLHelper::_($hlpname . '.edit_link', $row, $i, $row->canEdit);

											// Note we will pass true to canEdit parameter because we want to create an assign link
											// Check if file has an audio / video extension

											// Check if file is NOT an known / allowed image, and skip it if LAYOUT is 'image' otherwise display a 'type' icon
											$mediaExt = array('mp3', 'ogg', 'wav', 'wma', 'm4a', 'flac', 'aac', 'mp4', 'm4v', 'mov', 'wmv', 'avi', 'mpg', 'mpeg', 'flv', 'webm', 'mkv', '3gp', '3g2', 'ogv', 'm3u8', 'ts', 'm3u', 'pls', 'asx', 'wpl', 'xspf', 'm3u8', 'm3u', 'pls', 'asx', 'wpl', 'xspf');
											$ext = strtolower($row->ext);
											$isMediaFile = in_array($ext, $mediaExt);
											if ($isMediaFile) echo HTMLHelper::_($hlpname . '.edit_link', $row, $i, true, array(
												'option'   => 'com_flexicontent',
												'ctrl'     => 'mediadatas',
												'view'     => 'mediadata',
												'url_data' => '&file_id=' . $row->id,
												'keyname'  => 'mm_id',
												'noTitle'  => true,
												'linkedPrefix' => '<span class="icon-music"></span>',
												'attribs' => array(
													'class'       => $this->btn_sm_class,
													'title'       => Text::_('FLEXI_MEDIADATA_EDIT'),
												),
												'useModal' => (object) array(
													'title'       => 'FLEXI_MEDIADATA_EDIT',
													'onloadfunc'  => 'fc_edit_mmdata_modal_load',
													'onclosefunc' => 'fc_edit_mmdata_modal_close',
												),
											));
										}
										else
										{
											if ($isXtdBtn)
											{
												$urlvars = ['id' => $row->id]; // ['id' => $row->id, 'cid' => 0, 'fid' => 0];  // cid : content item id, fid : field id, id : file id
												$link = flexicontent_html::getSefUrl(FlexicontentHelperRoute::getTaskRoute($row->id, 'download_file', 0, $urlvars), $xhtml = true, $ssl = null);

												$attribs = 'data-function="' . $this->escape($onclick) . '"'
													. ' data-id="' . $this->escape($row->id) . '"'
													. ' data-title="' . $this->escape($row->filename) . '"'
													. ' data-content-id="' . 0 . '"'
													. ' data-uri="' . $this->escape($link) . '"'
													. ' data-language="' . $this->escape($row->language) . '"';
												?>
												<a class="select-link" href="javascript:void(0)" <?php echo $attribs; ?>>
													<?php echo $row->filename; ?>
												</a>
												<?php
											}
											else
											{
												// Note we will pass true to canEdit parameter because we want to create an assign link
												echo HTMLHelper::_($hlpname . '.edit_link', $row, $i, true, array(
													'linkedPrefix' => '<span class="icon-checkbox"></span><span class="icon-new"></span>',
													'onclick' => 'if (this.classList.contains(\'striketext\')) return; ' . $row->file_assign_link,
													'attribs' => array(
														'id' => 'file' . $row->id,
														'class' => 'fc_set_file_assignment fc-iblock text-dark ' . $this->btn_sm_class . ' ' . $this->tooltip_class,
														'title' => $insert_entry,
														'data-fileid' => $fileid,
														'data-filename' => $filename,
													)
												));
											}
										}

										if (!$this->folder_mode && $row->altname != $row->filename_displayed)
										{
											echo StringHelper::strlen($row->altname) > 100 ?
												'<br/><small><span class="badge" style="border-radius: 3px; padding: 2px 4px; margin: 6px 0 0 0;">Title</span> '.StringHelper::substr( htmlspecialchars($row->altname, ENT_QUOTES, 'UTF-8'), 0 , 100).'... </small>' :
												'<br/><small><span class="badge" style="border-radius: 3px; padding: 2px 4px; margin: 6px 0 0 0;">Title</span> '.htmlspecialchars($row->altname, ENT_QUOTES, 'UTF-8').'</small>' ;
										}
										if (!$this->folder_mode && $row->filename != $row->filename_displayed)
										{
											echo StringHelper::strlen($row->filename) > 100 ?
												'<br/><small><span class="badge" style="border-radius: 3px; padding: 2px 4px; margin: 6px 0 0 0;">Real-name</span> '.StringHelper::substr( htmlspecialchars($row->filename, ENT_QUOTES, 'UTF-8'), 0 , 100).'... </small>' :
												'<br/><small><span class="badge" style="border-radius: 3px; padding: 2px 4px; margin: 6px 0 0 0;">Real-name</span> '.htmlspecialchars($row->filename, ENT_QUOTES, 'UTF-8').'</small>' ;
										}
										?>
									</td>

									<?php foreach (array(1, 2) as $n) : ?>
										<?php if (!empty($this->cols['custom' . $n])) : ?>
											<?php
											// Stored value is HTML, the list shows it as shortened plain text
											$custom_text = html_entity_decode(strip_tags((string) ($row->{'custom' . $n} ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
											$custom_text = trim(preg_replace('/\s+/u', ' ', $custom_text) ?? $custom_text);
											$custom_short = StringHelper::strlen($custom_text) > 100 ? StringHelper::substr($custom_text, 0, 100) . '...' : $custom_text;
											?>
											<td class="left smaller hidden-phone" data-col="custom<?php echo $n; ?>" title="<?php echo htmlspecialchars($custom_text, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($custom_short, ENT_QUOTES, 'UTF-8'); ?></td>
										<?php endif; ?>
									<?php endforeach; ?>

									<?php if (!empty($this->cols['state'])) : ?>
										<td class="center" data-col="state">
											<?php echo HTMLHelper::_('jgrid.published', $row->published, $i, $ctrl); ?>
										</td>
									<?php endif; ?>

									<?php if (!empty($this->cols['access'])) : ?>
										<td class="center hidden-phone" data-col="access">
											<?php
											echo $user->authorise('flexicontent.editfileproperties', 'com_flexicontent') && $this->CanFiles && $row->canEdit && ($this->CanViewAllFiles || $user->id == $row->uploaded_by)
												? flexicontent_html::userlevel('access['.$row->id.']', $row->access ?? 1, 'class="fcfield_selectval" onchange="return setAccessLevel(this, '.$row->id.');"')
												: (strlen($row->access_level ?? '') ? $this->escape($row->access_level) : '-');
											?>
										</td>
									<?php endif; ?>

									<?php $row->language = empty($row->language) ? '' : $row->language; /* Set language ALL when language is empty */ ?>

									<?php if (!empty($this->cols['lang'])) : ?>
										<td class="col_lang hidden-phone" data-col="lang">
											<?php
											/**
											 * Display language
											 */
											echo HTMLHelper::_($hlpname . '.lang_display', $row, $i, $this->langs, $use_icon = 2, ''); ?>
										</td>
									<?php endif; ?>

									<td class="center" data-col="size"><?php echo $row->url != 1 ? (file_exists($file_abspath) ? $row->size : '<span class="badge badge-box badge-important">'.Text::_('FLEXI_FILE_NOT_FOUND').'</span>') : $row->size; ?></td>

									<?php if (!empty($this->cols['hits'])) : ?>
										<td class="center hidden-phone" data-col="hits"><span class="badge"><?php echo empty($row->hits) ? 0 : $row->hits; ?></span></td>
									<?php endif; ?>

									<?php if (!empty($this->cols['target'])) : ?>
										<td class="center hidden-phone" data-col="target"><?php echo $row->secure ? '<span class="badge bg-info badge-info">' . Text::_('FLEXI_YES') : '<span class="badge">' . Text::_('FLEXI_NO'); ?></span></td>
									<?php endif; ?>

									<?php if (!empty($this->cols['stamp'])) : ?>
										<td class="center hidden-phone" data-col="stamp"><?php echo $row->stamp ? '<span class="badge bg-info badge-info">' . Text::_('FLEXI_YES') : '<span class="badge">' . Text::_('FLEXI_NO'); ?></span></td>
									<?php endif; ?>

									<?php if (!empty($this->cols['usage'])) : ?>
										<td class="center hidden-phone" data-col="usage">
											<span class="badge"><?php echo $row->assignments; ?></span>
										</td>
										<td class="center hidden-phone" data-col="usage">
											<span class="nowrap_box"><?php echo $row->assigned; ?></span>
										</td>
									<?php endif; ?>

									<?php if ($show_items_col) : ?>
										<td class="center hidden-phone" data-col="items">
											<?php
											if (!$isFilesElement)
											{
												echo '<a class="' . $this->btn_sm_class . '" href="'.$item_link.'" title="'.$view_entry.'">'.count($row->itemids).'</a>';
											}
											// Field picker: usage of the pending (just uploaded) files is not counted. The items are
											// listed in a new tab, the picker and the item form stay as they are
											elseif (!isset($row->itemids))
											{
												echo '-';
											}
											elseif ($item_link && count($row->itemids))
											{
												echo '<a class="fc-picker-items" href="'.$item_link.'" title="'.$view_entry.'" target="_blank" rel="noopener">'.count($row->itemids).'</a>';
											}
											else
											{
												echo count($row->itemids);
											}
											?>
										</td>
									<?php endif; ?>

									<?php if ($this->CanViewAllFiles && !empty($this->cols['uploader'])) : ?>
										<td class="center hidden-phone" data-col="uploader">
											<?php if (!$isFilesElement && $this->perms->CanAuthors) :?>
												<a target="_blank" href="index.php?option=com_flexicontent&amp;<?php echo $ctrl_task_authors; ?>edit&amp;hidemainmenu=1&amp;cid=<?php echo $row->uploaded_by; ?>">
													<?php echo $row->uploader; ?>
												</a>
											<?php else :?>
												<?php echo $row->uploader; ?>
											<?php endif; ?>
										</td>
									<?php endif; ?>

									<?php if (!empty($this->cols['upload_time'])) : ?>
										<td class="center hidden-phone hidden-tablet" data-col="time">
											<?php echo HTMLHelper::Date( $row->uploaded, Text::_( 'DATE_FORMAT_LC3' )." H:i" ); ?>
										</td>
									<?php endif; ?>

									<?php if (!$isFilesElement) : ?>
										<td class="center col_estorage hidden-phone hidden-tablet" data-col="estorage">
											<?php echo !$row->estorage_fieldid ? Text::_('FLEXI_NO') : ($row->estorage_fieldid > 0 ? Text::_('Pending') :  Text::_('Uploading')); ?>
										</td>
									<?php endif; ?>

									<?php if ($isFilesElement) : /* Direct delete button for fileselement view */ ?>
										<td data-col="del">
											<?php if ($libraryPicker) require __DIR__ . '/picker_row_actions.php'; ?>
											<a class="btn btn-mini ntxt" href="javascript:;" onclick="FlexiForm.confirm('<?php echo Text::_('FLEXI_SURE_TO_DELETE_FILE', true); ?>').then(accepted => { if (accepted) Joomla.listItemTask('cb<?php echo $i; ?>','filemanager.remove'); }); return false;">
												<span class="icon-remove" title="<?php echo Text::_('FLEXI_REMOVE'); ?>"></span>
											</a>
										</td>
									<?php endif; ?>

								</tr>
								<?php
								$k++;
							}
							?>
							</tbody>

							

						</table>
						<?php if ($libraryPicker) : ?></div><?php else : ?>
						<script>window.fcTableTools && fcTableTools.init('adminListTableFC<?php echo $this->getModel()->view_id; ?>');</script>
						<?php endif; ?>

						<?php if (!$this->folder_mode && !$this->is_pending) :
								$field_legend = array();
								$this->assigned_fields_labels;
								foreach($this->assigned_fields_labels as $field_type => $field_label)
								{
									$icon_name = $this->assigned_fields_icons[$field_type];
									$tip = $field_label;
									$image = HTMLHelper::image('administrator/components/com_flexicontent/assets/images/'.$icon_name.'.png', $tip);
									$field_legend[$field_type] = $image. " ".$field_label;
								}
								?>

								<div class="fc-table-legend fman_list_element">
										<span class="label fc_legend_box <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_USAGE_LEGEND', 'FLEXI_FILE_USAGE_LEGEND_TIP', 1, 1); ?> " ><?php echo Text::_('FLEXI_FILE_USAGE_LEGEND'); ?></span> &nbsp;
										<?php echo implode(' &nbsp; &nbsp; | &nbsp; &nbsp; ', $field_legend); ?>
									</div>

							<?php endif; ?>

						<div id="adminListThumbsFCfiles<?php echo $this->layout.$this->fieldid; ?>" class="adminthumbs fcmanthumbs fman_grid_element" style="display: none;">
							<?php
							$imagesExt = array('png', 'gif', 'jpeg', 'jpg', 'webp', 'wbmp', 'bmp', 'ico');
							$index = $jinput->get('index', 0, 'INT');

							// In the case we skip rows, we need a reliable incrementing counter with no holes, used for e.g. even / odd row class
							$k = 0;

							foreach ($this->rows as $i => $row)
							{
								$row->checked_out = $this->folder_mode ? 0 : $row->checked_out;
								$isOwner = $user->id && !empty($row->uploaded_by) && $row->uploaded_by == $user->id;

								// Permissions
								$row->canCheckin   = empty($row->checked_out) || $row->checked_out == $user->id || $canCheckinRecords;
								$row->canEdit      = $canedit || ($caneditown && $isOwner);
								$row->canEditState = $canpublish || ($canpublishown && $isOwner);
								$row->canDelete    = $candelete || ($candeleteown && $isOwner);

								unset($thumb_or_icon);
								$filename = str_replace( array("'", "\""), array("\\'", ""), $row->filename );
								$filename_original = str_replace( array("'", "\""), array("\\'", ""), $row->filename_original );
								$filename_original = $filename_original ? $filename_original : $filename;

								$fileid = $this->folder_mode ? '' : $row->id;

								// Check if file is NOT an known / allowed image, and skip it if LAYOUT is 'image' otherwise display a 'type' icon
								$ext = strtolower($row->ext);
								$is_img = in_array($ext, $imagesExt);

								if (!$is_img && $this->layout === 'image')
								{
									continue;
								}

								$thumb_or_icon = $row->thumb_or_icon;

								if (!$this->folder_mode)
								{
									$row->count_assigned = 0;
									foreach($this->assigned_fields_labels as $field_type => $ignore)
									{
										$row->count_assigned += $row->{'assigned_'.$field_type};
									}
									if ($row->count_assigned)
									{
										$row->assigned = array();
										foreach($this->assigned_fields_labels as $field_type => $field_label)
										{
											if ( $row->{'assigned_'.$field_type} )
											{
												$icon_name = $this->assigned_fields_icons[$field_type];
												$tip = $row->{'assigned_'.$field_type} . ' ' . $field_label;
												$image = HTMLHelper::image('administrator/components/com_flexicontent/assets/images/'.$icon_name.'.png', $tip, array('title' => htmlspecialchars($usage_in_str.' '.$field_type.' '.$fields_str, ENT_COMPAT, 'UTF-8')) );
												$row->assigned[] = $row->{'assigned_'.$field_type} . ' ' . $image;
											}
										}
										$row->assigned = implode('&nbsp;&nbsp;| ', $row->assigned);
									}
									else {
										$row->assigned = Text::_( 'FLEXI_NOT_ASSIGNED' );
									}
								}
								?>

								<div class="fc-fileman-grid-thumb-box thumb_<?php echo $thumb_size['fm-grid'] ; ?>" onclick="fman_sync_cid(<?php echo $i; ?>, 0);">
									<?php
									echo $thumb_or_icon;
									echo !$is_img ? '' : '
					<button type="button" class="btn fc-fileman-preview-btn icon-search" aria-label="' . htmlspecialchars(Text::_('FLEXI_PREVIEW'), ENT_QUOTES, 'UTF-8') . '" onclick="fman_zoom_thumb(event, this); return false;"></button>
					'; ?>
									<span class="btn fc-fileman-selection-mark icon-checkmark" id="_cb<?php echo $i; ?>" ></span>
									<button type="button" class="btn fc-fileman-delete-btn icon-remove" aria-label="<?php echo htmlspecialchars(Text::_('FLEXI_DELETE'), ENT_QUOTES, 'UTF-8'); ?>" onclick="event.stopPropagation(); FlexiForm.confirm('<?php echo Text::_('FLEXI_SURE_TO_DELETE_FILE', true); ?>').then(accepted => { if (accepted) { document.adminForm.filename.value='<?php echo rawurlencode($row->filename);?>'; Joomla.listItemTask('cb<?php echo $i; ?>','filemanager.remove'); } }); return false;"></button>
									<?php /* title_cut is set by the edit link of the list above, which the editor-button file picker (isxtdbtn) does not print */ ?>
									<span class="fc-fileman-filename-box"><?php echo $row->title_cut ?? htmlspecialchars(StringHelper::substr($row->filename_displayed ?? ($row->filename_original ?: $row->filename), 0, 100), ENT_QUOTES, 'UTF-8'); ?></span>
								</div>
								<?php
								$k++;
							}
							?>

						</div>

						<?php if ($libraryPicker && !$this->rows) : ?>
							<p class="fc-picker-empty"><?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></p>
						<?php elseif (!$this->folder_mode) : ?>
							<?php echo $pagination_footer; ?>
						<?php endif; ?>

						<input type="hidden" name="editor" value="<?php echo $editor; ?>" />
						<input type="hidden" name="isxtdbtn" value="<?php echo $isXtdBtn; ?>" />
						<input type="hidden" name="function" value="<?php echo $function; ?>" />

						<input type="hidden" name="boxchecked" value="0" />
						<input type="hidden" name="view" value="<?php echo $this->view; ?>" />
						<input type="hidden" name="controller" value="filemanager" />
						<input type="hidden" name="task" value="" />
						<?php echo $_tmpl ? '<input type="hidden" name="tmpl" value="'.$_tmpl.'" />' : ''; ?>
						<input type="hidden" id="filter_order" name="filter_order" value="<?php echo $this->lists['order']; ?>" />
						<input type="hidden" id="filter_order_Dir" name="filter_order_Dir" value="<?php echo $this->lists['order_Dir']; ?>" />
						<input type="hidden" name="fcform" value="1" />

						<?php echo HTMLHelper::_('form.token'); ?>
						<input type="hidden" name="fieldid" value="<?php echo $this->fieldid; ?>" />
						<input type="hidden" name="u_item_id" value="<?php echo $this->u_item_id; ?>" />
						<input type="hidden" name="folder_mode" value="<?php echo $this->folder_mode; ?>" />
						<input type="hidden" name="filename" value="" />

						<?php /* NOTE: return URL should use & and not &amp; for variable separation as these will be re-encoded on redirect */ ?>
						<input type="hidden" name="return" value="<?php echo base64_encode('index.php?option=com_flexicontent&view='.$this->view.($_tmpl ? '&tmpl='.$_tmpl : '').'&field='.$this->fieldid.'&layout='.$this->layout.'&'.\Joomla\CMS\Session\Session::getFormToken().'=1'.'&folder_mode='.$this->folder_mode); ?>" />
						</form>

						</fieldset>

					</div>


					<?php if ($picker_dashboard) : ?>
						<div hidden>
							<?php echo $uploader_html->container; ?>
							<?php echo $this->ffields['file-access']; ?>
							<?php echo $this->ffields['file-lang']; ?>
						</div>
					<?php endif; ?>

					<?php if (!$picker_dashboard || $has_link_tab) : ?>
					<!-- Other file sources and the standalone manager tools -->
					<div class="span6 col-md-6" id="fc-fileman-addfiles-col" <?php echo !$show_addfiles ? ' style="display: none;" ' : ''; ?> >

						<?php /*echo HTMLHelper::_('tabs.panel', Text::_( 'FLEXI_UPLOAD_FILES' ), 'fileupload' );*/ ?>
						<?php /* echo HTMLHelper::_('tabs.start'); */ ?>

						<div class="fctabber<?php echo $picker_dashboard ? '' : ' fc_hidden_1270'; ?>" id="fc-fileman-addfiles">

							<?php if ($use_fc_uploads && !$picker_dashboard) : ?>

								<div class="tabbertab" id="local_tab" data-icon2-class="icon-upload fc-icon-orange" data-icon-class="fc-icon-green">
									<h3 class="tabberheading hasTooltip" data-placement="bottom" title="<?php echo Text::_( 'FLEXI_UPLOAD_FILES_DESC' ); ?>"> <?php echo Text::_( 'FLEXI_UPLOAD_FILES' ); ?> </h3>

									<?php if (!$this->CanUpload && ($this->layout != 'image' || !$isFilesElement)) : /* image layout of fileselement view is not subject to upload check */ ?>
										<?php echo sprintf( $alert_box, '', 'note', '', Text::_('FLEXI_YOUR_ACCOUNT_CANNOT_UPLOAD') ); ?>
									<?php else : ?>

										<?php if ($this->require_ftp) : ?>
											<form action="<?php echo $action_url . 'ftpValidate'; ?>" name="ftpForm" id="ftpForm" method="post">
												<fieldset title="<?php echo Text::_( 'FLEXI_FTP_LOGIN_DETAILS' ); ?>">
													<legend><?php echo Text::_( 'FLEXI_FTP_LOGIN_DETAILS' ); ?></legend>
													<table class="fc-form-tbl fcinner">
														<tbody>
														<tr>
															<td class="key">
																<label class="fc-prop-lbl" for="username"><?php echo Text::_( 'FLEXI_USERNAME' ); ?></label>
															</td>
															<td>
																<input type="text" id="username" name="username" class="input-xxlarge" size="70" value="" />
															</td>
															<td class="key">
																<label class="fc-prop-lbl" for="password"><?php echo Text::_( 'FLEXI_PASSWORD' ); ?></label>
															</td>
															<td>
																<input type="password" id="password" name="password" class="input-xxlarge" size="70" value="" />
															</td>
														</tr>
														</tbody>
													</table>
												</fieldset>
											</form>
										<?php endif; ?>

										<!-- File Upload Form -->
										<fieldset class="fc-fileman-tab" >
											<?php
											// Configuration
											$phpUploadLimit = flexicontent_upload::getPHPuploadLimit();

											$server_limit_exceeded = $phpUploadLimit['value'] < $upConf['upload_maxsize'];
											$server_limit_active = $server_limit_exceeded && ! $enable_multi_uploader;

											$conf_limit_class = $server_limit_active ? 'badge badge-box' : '';
											$conf_limit_style = $server_limit_active ? 'text-decoration: line-through;' : '';
											$conf_lim_image   = $server_limit_active ? $warn_image.$hint_image : $hint_image;
											$sys_limit_class  = $server_limit_active ? 'badge badge-box badge-important' : '';

											$has_field_upload_maxsize   = !empty($this->field) && strlen($this->field->parameters->get('upload_maxsize', ''));
											$has_field_resize_on_upload = !empty($this->field) && strlen($this->field->parameters->get('resize_on_upload', ''));

											$limit_typename = $has_field_upload_maxsize ? 'FLEXI_FIELD_CONF_UPLOAD_MAX_LIMIT' : 'FLEXI_CONF_UPLOAD_MAX_LIMIT';
											$show_server_limit = $server_limit_exceeded && ! $enable_multi_uploader;  // plupload JS overcomes server limitations so we will not display it, if using plupload

											echo '
					<button type="button" id="fc_dispInfoBox_btn" class="' . $this->btn_sm_class . '" onclick="fc_toggle_box_via_btn(\'upload_info_box\', this, \'btn-primary\');"><i class="icon-info"></i>'. Text::_( 'FLEXI_FILES_INFO_UPLOAD' ).'</button>
					'.
												($enable_multi_uploader ? '
						<button type="button" class="' . $this->btn_sm_class . ' ' . $this->tooltip_class.'" onclick="for (const id of [\'fc-fileman-formbox-1\', \'fc-fileman-formbox-2\']) { const panel = document.getElementById(id); FlexiForm.show(panel, !FlexiForm.visible(panel)); } setTimeout(function(){ '.$uploader_tag_id.'.autoResize(\''.$up_sfx_n.'\'); }, 100);"
							id="single_multi_uploader" data-title="' . flexicontent_html::getToolTip('', 'FLEXI_TOGGLE_BASIC_UPLOADER_DESC', 1, 1) . '" style="float: ' . (\Joomla\CMS\Factory::getApplication()->getLanguage()->isRTL() ? 'left;' : 'right;') . '"
						data-placement="'. (\Joomla\CMS\Factory::getApplication()->getLanguage()->isRTL() ? 'right' : 'left') . '">
							'.Text::_( 'FLEXI_TOGGLE_BASIC_UPLOADER' ).'
						</button>
					' : '') . '

				<div class="fcclear"></div>

				<div id="upload_info_box" style="display:none; margin: 16px 0 0 0;">
					<!--span class="label" style="font-size: 11px; margin-right:12px;" >'.Text::_( 'FLEXI_UPLOAD_LIMITS' ).'</span-->
					<div class="fc-fileman-upload-limits-box" style="font-size: 14px !important;">
					<table class="fc_uploader_header_tbl">
						<tr class="fc-about-size-limits">
							<td>
								<div class="fc-mssg fc-info fc-nobgimage fc-about-box '.$this->tooltip_class.'" title="'.flexicontent_html::getToolTip('FLEXI_UPLOAD_FILESIZE_MAX_DESC', '', 1, 1).'" data-placement="top">'.Text::_( 'FLEXI_UPLOAD_FILESIZE_MAX' ).'</div>
							</td>
							<td>
								<span class="fc-sys-upload-limit-box fc-about-conf-size-limit">
									<span class="icon-database"></span>
									<span class="'.$conf_limit_class.'" style="margin-right: 4px; '.$conf_limit_style.'">'.round($upConf['upload_maxsize'] / (1024*1024), 2).'</span> <span class="fc_hidden_580">MBytes</span>
								</span>
								'.($this->perms->SuperAdmin ?
													'<span class="icon-info '.$this->tooltip_class.'" style="padding: 2px 4px 0px 2px;" title="'.flexicontent_html::getToolTip($limit_typename, $limit_typename.'_DESC', 1, 1).'" data-placement="top"></span>
								' : '').'
								'.($server_limit_active ? /* plupload JS overcomes server limitations so we will not display it, if using plupload*/
													'
									<span class="fc-php-upload-limit-box fc-about-server-size-limit">
										<span class="icon-database"></span>
										<span class="'.$sys_limit_class.' '.$this->tooltip_class.'" style="margin-right: 4px;" title="'.flexicontent_html::getToolTip(Text::_('FLEXI_SERVER_UPLOAD_MAX_LIMIT'), Text::sprintf('FLEXI_SERVER_UPLOAD_MAX_LIMIT_DESC', $phpUploadLimit['name']), 0, 1).'">'.round($phpUploadLimit['value'] / (1024*1024), 2).'</span> MBytes
									</span>
								' : '').'
							</td>
						</tr>

						'.($upConf['resize_on_upload'] ? '
						<tr class="fc-about-dim-limits">
							<td>
								<div class="fc-mssg fc-info fc-nobgimage fc-about-box '.$this->tooltip_class.'" title="'.Text::_('FLEXI_UPLOAD_IMAGE_LIMITATION').'">
									'.Text::_( 'FLEXI_UPLOAD_DIMENSIONS_MAX' ).'
									<span class="icon-image pull-right" style="margin:2px -4px 0px 8px"></span>
								</div>
							</td>
							<td>
								<span class="fc-php-upload-limit-box">
									<span class="icon-contract-2"></span>
									<span class="'.$sys_limit_class.'" style="margin-right: 4px;">'.$upConf['upload_max_w'].'x'.$upConf['upload_max_h'].'</span> <span class="fc_hidden_580">Pixels</span>
									<span class="icon-info '.$this->tooltip_class.'" style="padding: 2px 4px 0px 2px;" title="'.htmlspecialchars(Text::_('FLEXI_UPLOAD_DIMENSIONS_MAX_DESC'), ENT_QUOTES, 'UTF-8').'" data-placement="top"></span>
								</span>
							</td>
						</tr>

						<tr class="fc-about-crop-quality-limits">
							<td>
								<div class="fc-mssg fc-info fc-nobgimage fc-about-box '.$this->tooltip_class.'" title="'.Text::_('FLEXI_UPLOAD_IMAGE_LIMITATION').'">
									'.Text::_( 'FLEXI_UPLOAD_FIT_METHOD' ).'
									<span class="icon-image pull-right" style="margin:2px -4px 0px 8px"></span>
								</div>
							</td>
							<td>
								<span class="fc-php-upload-limit-box">
									<span class="icon-scissors" style="margin-right: 4px;'.($upConf['upload_method'] ? '' : 'opacity: 0.3;').'"></span>
									<span style="margin-right: 4px;">'.Text::_($upConf['upload_method'] ? 'FLEXI_CROP' : 'FLEXI_SCALE').' , '.$upConf['upload_quality'].'% <span class="fc_hidden_580">'.Text::_('FLEXI_QUALITY', true).'</span></span>
									<span class="icon-info '.$this->tooltip_class.'" style="padding: 2px 4px 0px 2px;" title="'.htmlspecialchars(Text::_('FLEXI_UPLOAD_FIT_METHOD_DESC'), ENT_QUOTES, 'UTF-8').'" data-placement="top"></span>
								</span>
							</td>
						</tr>
						' : '').'

					</table>
					</div>

					<div class="fc-mssg-inline fc-nobgimage fc-success" style="margin: 8px 0;">
						<span class="icon-info"></span>
						' . Text::_('FLEXI_FILES_CLICK_TO_EDIT_PROPERTIES') . '
					</div>

				</div>
				<div style="margin: 16px 0 0 0;"></div>
					';
											?>

											<div class="fcclear"></div>

											<div id="filePropsForm_box_outer" style="display:none;">
												<fieldset class="fc-formbox flexicontent" id="filePropsForm_box">
													<form action="<?php echo $action_url . 'saveprops'; ?>&amp;format=raw" name="filePropsForm" id="filePropsForm" method="get" enctype="multipart/form-data">

														<!--span class="fcsep_level0" style="margin: 16px 0 12px 0; "><?php echo Text::_('FLEXI_FILE_PROPERTIES'); ?></span-->
														<table class="fc-form-tbl fcinner fcfullwidth" id="file-props-form-container">

															<tr>
																<td id="file-props-name-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_FILENAME', 'FLEXI_FILE_DOWNLOAD_FILENAME_DESC', 1, 1); ?>">
																	<label class="fc-prop-lbl" id="file-props-name-lbl" for="file-props-name">
																		<?php echo Text::_( 'FLEXI_FILE_FILENAME' ); ?>
																	</label>
																</td>
																<td id="file-props-name-container">
																	<input type="text" id="file-props-name" class="required input-xlarge" name="file-props-name" /> .
																	<input type="text" id="file-props-name-ext" class="required input-small" name="file-props-name-ext" readonly="readonly" size="6" />
																</td>
															</tr>

															<?php if (!$this->folder_mode) : ?>
																<tr>
																	<td id="file-props-title-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_DISPLAY_TITLE', 'FLEXI_FILE_DISPLAY_TITLE_DESC', 1, 1); ?>">
																		<label class="fc-prop-lbl" id="file-props-title-lbl" for="file-props-title">
																			<?php echo Text::_( 'FLEXI_FILE_DISPLAY_TITLE' ); ?>
																		</label>
																	</td>
																	<td id="file-props-title-container">
																		<input type="text" id="file-props-title" size="44" class="required input-xlarge" name="file-props-title" />
																	</td>
																</tr>

																<tr>
																	<td id="file-props-desc-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_DESCRIPTION', 'FLEXI_FILE_DESCRIPTION_DESC', 1, 1); ?>">
																		<label class="fc-prop-lbl" id="file-props-desc-lbl" for="file-props-desc_uploadFileForm">
																			<?php echo Text::_( 'FLEXI_DESCRIPTION' ); ?>
																		</label>
																	</td>
																	<td id="file-props-desc-container" style="vertical-align: top;">
																		<textarea name="file-props-desc" cols="24" rows="3" id="file-props-desc_uploadFileForm" class="input-xlarge"></textarea>
																	</td>
																</tr>

																<tr>
																	<td id="file-props-lang-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_LANGUAGE', 'FLEXI_FILE_LANGUAGE_DESC', 1, 1); ?>">
																		<label class="fc-prop-lbl" id="file-props-lang-lbl" for="file-props-lang">
																			<?php echo Text::_( 'FLEXI_LANGUAGE' ); ?>
																		</label>
																	</td>
																	<td id="file-props-lang-container">
																		<?php echo str_replace('file-lang', 'file-props-lang', $this->ffields['file-lang']); ?>
																	</td>
																</tr>

																<tr>
																	<td id="file-props-access-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_ACCESS', 'FLEXI_FILE_ACCESS_DESC', 1, 1); ?>">
																		<label class="fc-prop-lbl" id="file-props-access-lbl" for="file-props-access">
																			<?php echo Text::_( 'FLEXI_ACCESS' ); ?>
																		</label>
																	</td>
																	<td id="file-props-access-container">
																		<?php echo str_replace('file-access', 'file-props-access', $this->ffields['file-access']); ?>
																	</td>
																</tr>

																<?php if ($this->target_dir==2) : ?>
																	<tr>
																		<td id="file-props-secure-lbl-container" class="key <?php echo $this->tooltip_class; ?>" data-placement="bottom" title="<?php echo flexicontent_html::getToolTip('FLEXI_CHOOSE_DIRECTORY', 'FLEXI_CHOOSE_DIRECTORY_DESC', 1, 1); ?>">
																			<label class="fc-prop-lbl" id="file-props-secure-lbl">
																				<?php echo Text::_( 'FLEXI_URL_SECURE' ); ?>
																			</label>
																		</td>
																		<td id="file-props-secure-container">
																			<div class="group-fcset radio">
																				<?php
																				//echo HTMLHelper::_('select.booleanlist', 'secure', 'class="inputbox"', 1, Text::_( 'FLEXI_SECURE' ), Text::_( 'FLEXI_MEDIA' ), 'secure_filePropsForm' );
																				$_options = array();
																				$_options['0'] = Text::_( 'FLEXI_MEDIA' );
																				$_options['1'] = Text::_( 'FLEXI_SECURE' );
																				echo flexicontent_html::buildradiochecklist($_options, 'secure', /*selected*/1, /*type*/0, /*attribs*/'', /*tagid*/'secure_filePropsForm');
																				?>
																			</div>
																		</td>
																	</tr>
																<?php endif; ?>
															<?php endif; ?>

															<tr>
																<td style="text-align:right; padding: 12px 4px;">
																	<input type="button" id="file-props-apply" class="btn btn-success" onclick="FlexiUploader.submitProperties(this, '<?php echo $uploader_tag_id . $up_sfx_n; ?>'); return false;" value="<?php echo Text::_( 'FLEXI_APPLY' ); ?>"/>
																</td>
																<td style="text-align:left; padding: 12px 4px;">
																	<input type="button" id="file-props-close" class="btn" onclick="fc_file_props_handle.dialog('close'); return false;" value="<?php echo Text::_( 'FLEXI_CANCEL' ); ?>"/>
																</td>
															</tr>
														</table>

														<?php echo HTMLHelper::_('form.token'); ?>
														<input type="hidden" name="fieldid" value="<?php echo $this->fieldid; ?>" />
														<input type="hidden" name="u_item_id" value="<?php echo $this->u_item_id; ?>" />
														<input type="hidden" name="folder_mode" value="<?php echo $this->folder_mode; ?>" />
														<input type="hidden" name="file_row_id" value="" />

														<?php /* NOTE: this AJAX submitted, return URL is not needed / not applicable */?>
													</form>

												</fieldset>
											</div>


											<fieldset class="fc-formbox" id="fc-fileman-formbox-1">
												<form action="<?php echo $action_url . 'upload'; ?>" name="uploadFileForm" id="uploadFileForm" method="post" enctype="multipart/form-data">

							<span class="fcsep_level0" style="margin: 0 0 12px 0; background-color: #444; border-radius: 0; font-weight: normal;">
								<span class="icon-plus" style="font-size: 36px; width: 1em; height: 1em; line-height: 1em; box-sizing: content-box; vertical-align: top;"></span>
								<span style="display: inline-block;">
									<span style="font-size: 16px;"><?php echo Text::_('FLEXI_BASIC_UPLOADER'); ?></span>
									<br>
									<span style="font-size: 12px;"><?php echo Text::_('FLEXI_TOGGLE_BASIC_UPLOADER_DESC'); ?></span>
								</span>
							</span>
													<table class="fc-form-tbl fcinner" id="file-upload-form-container">

														<tr>
															<td id="file-upload-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_CHOOSE_FILE', 'FLEXI_CHOOSE_FILE_DESC', 1, 1); ?>">
																<label class="fc-prop-lbl" id="file-upload-lbl" for="file-upload">
																	<?php echo Text::_( 'FLEXI_CHOOSE_FILE' ); ?>
																</label>
															</td>
															<td id="file-upload-container">
																<div id="img_preview_msg" style="float:left;"></div>
																<img id="img_preview" src="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=" alt="Preview image placeholder" style="float:left; display:none;" />
																<input type="file" id="file-upload" name="Filedata" onchange="fc_loadImagePreview(this.id,'img_preview', 'img_preview_msg', 100, 0, <?php echo $nonimg_message; ?>);" />
															</td>
														</tr>

														<?php if (!$this->folder_mode) : ?>
															<tr>
																<td id="file-title-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_DISPLAY_TITLE', 'FLEXI_FILE_DISPLAY_TITLE_DESC', 1, 1); ?>">
																	<label class="fc-prop-lbl" id="file-title-lbl" for="file-title">
																		<?php echo Text::_( 'FLEXI_FILE_DISPLAY_TITLE' ); ?>
																	</label>
																</td>
																<td id="file-title-container">
																	<input type="text" id="file-title" size="44" class="required input-xxlarge" name="file-title" />
																</td>
															</tr>

															<tr>
																<td id="file-desc-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_DESCRIPTION', 'FLEXI_FILE_DESCRIPTION_DESC', 1, 1); ?>">
																	<label class="fc-prop-lbl" id="file-desc-lbl" for="file-desc_uploadFileForm">
																		<?php echo Text::_( 'FLEXI_DESCRIPTION' ); ?>
																	</label>
																</td>
																<td id="file-desc-container" style="vertical-align: top;">
																	<textarea name="file-desc" cols="24" rows="3" id="file-desc_uploadFileForm" class="input-xxlarge"></textarea>
																</td>
															</tr>

<?php echo flexicontent_fileeditor::renderCustomRows((object) array('id' => 0, 'custom1' => '', 'custom2' => ''), '', 3); ?>

															<tr>
																<td id="file-lang-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_LANGUAGE', 'FLEXI_FILE_LANGUAGE_DESC', 1, 1); ?>">
																	<label class="fc-prop-lbl" id="file-lang-lbl" for="file-lang">
																		<?php echo Text::_( 'FLEXI_LANGUAGE' ); ?>
																	</label>
																</td>
																<td id="file-lang-container">
																	<?php echo $this->ffields['file-lang']; ?>
																</td>
															</tr>

															<tr>
																<td id="file-access-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_ACCESS', 'FLEXI_FILE_ACCESS_DESC', 1, 1); ?>">
																	<label class="fc-prop-lbl" id="file-access-lbl" for="file-access">
																		<?php echo Text::_( 'FLEXI_ACCESS' ); ?>
																	</label>
																</td>
																<td id="file-access-container">
																	<?php echo $this->ffields['file-access']; ?>
																</td>
															</tr>

															<?php if ($this->target_dir==2) : ?>
																<tr>
																	<td id="secure-lbl-container" class="key <?php echo $this->tooltip_class; ?>" data-placement="bottom" title="<?php echo flexicontent_html::getToolTip('FLEXI_CHOOSE_DIRECTORY', 'FLEXI_CHOOSE_DIRECTORY_DESC', 1, 1); ?>">
																		<label class="fc-prop-lbl" id="secure-lbl">
																			<?php echo Text::_( 'FLEXI_URL_SECURE' ); ?>
																		</label>
																	</td>
																	<td id="secure-container">
																		<div class="group-fcset radio">
																			<?php
																			//echo HTMLHelper::_('select.booleanlist', 'secure', 'class="inputbox"', 1, Text::_( 'FLEXI_SECURE' ), Text::_( 'FLEXI_MEDIA' ), 'secure_uploadFileForm' );
																			$_options = array();
																			$_options['0'] = Text::_( 'FLEXI_MEDIA' );
																			$_options['1'] = Text::_( 'FLEXI_SECURE' );
																			echo flexicontent_html::buildradiochecklist($_options, 'secure', /*selected*/1, /*type*/0, /*attribs*/'', /*tagid*/'secure_uploadFileForm');
																			?>
																		</div>
																	</td>
																</tr>
															<?php endif; ?>
														<?php endif; ?>

													</table>

													<input type="submit" id="file-upload-submit" class="btn btn-success" value="<?php echo Text::_( 'FLEXI_START_UPLOAD' ); ?>" style="margin: 16px 48px 0 48px;" />

													<?php echo HTMLHelper::_('form.token'); ?>
													<input type="hidden" name="fieldid" value="<?php echo $this->fieldid; ?>" />
													<input type="hidden" name="u_item_id" value="<?php echo $this->u_item_id; ?>" />
													<input type="hidden" name="folder_mode" value="<?php echo $this->folder_mode; ?>" />

													<?php /* NOTE: return URL should use & and not &amp; for variable separation as these will be re-encoded on redirect */ ?>
													<input type="hidden" name="return" value="<?php echo base64_encode('index.php?option=com_flexicontent&view='.$this->view.($_tmpl ? '&tmpl='.$_tmpl : '').'&field='.$this->fieldid.'&layout='.$this->layout.'&'.\Joomla\CMS\Session\Session::getFormToken().'=1'.'&folder_mode='.$this->folder_mode); ?>" />
												</form>

											</fieldset>

											<fieldset class="fc-formbox" id="fc-fileman-formbox-2" style="display:none;">
												<?php echo $uploader_html->container; ?>
											</fieldset>

										</fieldset>

									<?php endif; /*CanUpload*/ ?>

								</div>
							<?php endif; /* $use_fc_uploads */ ?>


							<!-- File URL by Form -->
							<?php if ($has_link_tab) : ?>

								<?php /*echo HTMLHelper::_('tabs.panel', Text::_( 'FLEXI_ADD_URL' ), 'filebyurl' );*/ ?>
								<?php
								$tab_title = $use_jmedia_man ? 'FLEXI_ADD_LINK' : 'FLEXI_ADD_URL';
								?>
								<div class="tabbertab" id="fileurl_tab" data-icon2-class="icon-link fc-icon-gray" data-icon-class="fc-icon-green">
									<h3 class="tabberheading hasTooltip" data-placement="bottom" title="<?php echo Text::_($tab_title . '_DESC'); ?>"> <?php echo Text::_($tab_title); ?> </h3>

									<div class="fc_loading_msg alert alert-info" style="display:none;"> &nbsp; &nbsp; <?php echo Text::_('FLEXI_LOADING') .' ... '. Text::_('FLEXI_PLEASE_WAIT'); ?></div>
									<form action="<?php echo $action_url . 'addurl'; ?>" class="form-validate form-horizontal" name="addUrlForm" id="addUrlForm" method="post" onsubmit="this.style.display='none'; FlexiForm.show(this.previousElementSibling); return true;">
										<fieldset class="fc-fileman-tab" >
											<fieldset class="fc-formbox" id="fc-fileman-formbox-3">


												<?php if ($use_jmedia_man && $use_links) : ?>
												<table class="fc-form-tbl fcinner" id="file-url-form-container">
													<tr>
														<td id="file-link-type-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_URL_LINK', 'FLEXI_URL_LINK_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl" for="file-url-data">
																<?php echo Text::_( 'Link type' ); ?>
															</label>
														</td>
														<td id="file-link-type-container">
															<?php
															//echo HTMLHelper::_('select.booleanlist', 'keep', 'class="inputbox"', 1, Text::_( 'FLEXI_YES' ), Text::_( 'FLEXI_NO' ) );
															$_options = array();
															$_options['1'] = Text::_( 'FLEXI_URL_LINK' );
															$_options['2'] = Text::_( 'FLEXI_JMEDIA_LINK' );
															echo flexicontent_html::buildradiochecklist($_options, 'file-link-type', /*selected*/1, /*type*/1, /*attribs*/'onchange="return fman_toggle_link_type(this.value);"', /*tagid*/'file-link-type');
															?>
														</td>
													</tr>
													<?php else: ?>
												<input type="hidden" name="file-link-type" value="<?php echo $use_links ? '1' : '2'; ?>" />
													<table class="fc-form-tbl fcinner" id="file-url-form-container">
														<?php endif; ?>


														<?php if ($use_links): ?>
															<tr id="file-url-data-row">
																<td id="file-url-data-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_URL_LINK', 'FLEXI_URL_LINK_DESC', 1, 1); ?>">
																	<label class="fc-prop-lbl" for="file-url-data">
																		<b><?php echo Text::_( 'FLEXI_URL_LINK' ); ?></b>
																	</label>
																</td>
																<td id="file-url-data-container">
																	<input type="text" id="file-url-data" size="44" class="required input-xxlarge" name="file-url-data" style="padding-top: 3px; padding-bottom: 3px;" />
																</td>
															</tr>
														<?php endif; ?>


														<?php if ($use_jmedia_man) : ?>
															<tr id="file-jmedia-data-row" style="<?php echo $use_links ? 'display:none;' : '' ?>">
																<td id="file-jmedia-data-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_URL', 'FLEXI_FILE_URL_DESC', 1, 1); ?>">
																	<label class="fc-prop-lbl" for="file-jmedia-data">
																		<b><?php echo Text::_( 'FLEXI_JMEDIA_LINK' ); ?></b>
																	</label>
																</td>
																<td id="file-jmedia-data-container">
																	<?php
																	// Currently for quantum, specifying subpath only works properly if subpath is inside 'images'
																	$use_quantum = ComponentHelper::isEnabled('com_quantummanager') &&
																		($jmedia_topdir === 'images' && $jmedia_subpath === '');

																	if ($use_quantum)
																	{
																		$modal_url   = "index.php?option=com_ajax&view=default&tmpl=component&asset=com_content&author=&plugin=quantummanagermedia&format=html";
																		$modal_url  .= $jmedia_subpath ? "&folder=".$jmedia_subpath : '';
																		$modal_title = 'Select file'; $width = 0; $height = 0;
																		$onclick_js  = "var url = this.dataset.href; "
																			. " var the_dialog = fc_showDialog(url, 'fc_modal_popup_container', 0, {$width}, {$height}, null, "
																			. " {title:'{$modal_title}', loadFunc: null}); return false;";
																		$select_file_btn =
																			'<a class="form-control btn btn-info customform-btn fit-contents"
													onclick="'.$onclick_js.'" href="javascript:" data-href="'.$modal_url.'"
												><i class="icon-search"></i></a>';  // &nbsp; Select
																		$juri_root = \Joomla\CMS\Uri\Uri::root(true);
																		$file_placeholder_text = 'No file selected';
																		$file_placeholder_src  = $juri_root . '/' .'administrator/components/com_events/assets/images/person_placeholder.jpg';
																		$file_clear_value_js   = "this.parentElement.querySelector('input[type=text]').value = ''; this.parentElement.parentElement.querySelector('.inline-preview-img').src = '".$file_placeholder_src."'; ";

																		echo <<<HTML
										<div class="control-group">
											<div class="controls">
												<div style="display:flex; align-items:center; width:100%; flex-direction: column;">
													<img alt="File selected" src="{$file_placeholder_src}" data-juri-root="{$juri_root}" class="inline-preview-img" style="max-width:300px"/>
												</div>
												<div class="input-group">
													<input class="form-control input-group-prepend" type="text" readonly="" style="flex-grow:20; min-width:unset; width: unset;" value="" id="file-jmedia-data" name="file-jmedia-data" placeholder="{$file_placeholder_text}" />
													{$select_file_btn}
													<button type="button" href="#" title="Clear" class="form-control btn input-group-append fit-contents" onclick="{$file_clear_value_js}"><i class="icon-cancel"></i></button>
												</div>
											</div>
										</div>
HTML;
																	} else {

																		/*
																		// Creation of modal URL in J3 LAYOUT
																		$url    = ($readonly ? ''
																			: ($link ?: 'index.php?option=com_media&amp;view=images&amp;tmpl=component&amp;asset='
																				. $asset . '&amp;author=' . $authorId)
																			. '&amp;fieldid={field-media-id}&amp;ismoo=0&amp;folder=' . $folder);

																		// Creation of modal URL in J4+ LAYOUT
																		$url = ($readonly ? ''
																			: ($link ?: 'index.php?option=com_media&view=media&tmpl=component&mediatypes=' . $mediaTypes
																				. '&asset=' . $asset . '&author=' . $authorId)
																			. '&fieldid={field-media-id}&path=' . $folder);
																		*/

																		$modal_url = version_compare(\Joomla\CMS\Version::MAJOR_VERSION, '4', 'lt')
																			? 'index.php?option=com_media&amp;view=media&amp;tmpl=component&amp;asset=com_flexicontent&amp;filetypes=' . $fileTypes . '&amp;author='
																			: 'index.php?option=com_media&amp;view=media&amp;tmpl=component&amp;asset=com_flexicontent&amp;mediatypes=' . $mediaTypes . '&amp;author=';

																		$media_params = ComponentHelper::getParams('com_media');
																		$imagesExt    = in_array('images', $jmedia_filetypes)
																			? array_map('trim', explode(',', $media_params->get('image_extensions', 'bmp,gif,jpg,jpeg,png,webp')))
																			: [];
																		$videosExt    = in_array('videos', $jmedia_filetypes)
																			? array_map('trim', explode(',', $media_params->get('video_extensions', 'mp4,mp4v,mpeg,mov,webm')))
																			: [];
																		$audiosExt    = in_array('audios', $jmedia_filetypes)
																			? array_map('trim', explode(',', $media_params->get('audio_extensions', 'mp3,m4a,mp4a,ogg')))
																			: [];
																		$documentsExt = in_array('docs', $jmedia_filetypes)
																			? array_map('trim', explode(',', $media_params->get('doc_extensions', 'doc,odg,odp,ods,odt,pdf,ppt,txt,xcf,xls,csv')))
																			: [];

																		// SEE top of file: layouts/joomla/form/field/media.php
																		$jMedia_file_displayData = [
    'disabled' => false,
    'preview' => 'tooltip',
    'readonly' => false,
    'class' => '',
    'link' => $modal_url,
    'asset' => 'com_flexicontent',
    'authorId' => '',
    'previewWidth' => 480,
    'previewHeight' => 180,
    'name' => 'file-jmedia-data',
    'id' => 'file-jmedia-data',
    'value' => '',
    // Folder the picker opens: J3 sub-path inside JPATH_ROOT/images, J4+ adapter path 'local-<top-level directory>:/<sub-path>'
    'folder' => version_compare(\Joomla\CMS\Version::MAJOR_VERSION, '4', 'lt')
        ? $jmedia_subpath
        : 'local-' . $jmedia_topdir . ':/' . $jmedia_subpath,
];

if (version_compare(\Joomla\CMS\Version::MAJOR_VERSION, '4', 'ge')) {
    $jMedia_file_displayData += [
        'dataAttribute' => '',
        'mediatypes' => is_array($mediaTypes) ? $mediaTypes : explode(',', (string) $mediaTypes),
        'imagesExt' => is_array($imagesExt) ? $imagesExt : (empty($imagesExt) ? [] : explode(',', $imagesExt)),
        'audiosExt' => is_array($audiosExt) ? $audiosExt : (empty($audiosExt) ? [] : explode(',', $audiosExt)),
        'videosExt' => is_array($videosExt) ? $videosExt : (empty($videosExt) ? [] : explode(',', $videosExt)),
        'documentsExt' => is_array($documentsExt) ? $documentsExt : (empty($documentsExt) ? [] : explode(',', $documentsExt)),
    ];

    // Extensions the picker accepts per media type (media.php prints them in supported-extensions),
    // the lists above are already empty for the types that are not allowed
    foreach (array('images', 'audios', 'videos', 'documents') as $jmedia_type) {
        $jMedia_file_displayData[$jmedia_type . 'AllowedExt'] = $jMedia_file_displayData[$jmedia_type . 'Ext'];
    }
} else {
    $jMedia_file_displayData += [
        'filetypes' => is_array($fileTypes) ? $fileTypes : (empty($fileTypes) ? [] : explode(',', $fileTypes)),
    ];
}

// Names of the supported media types, an array as Joomla's MediaField passes it (media.php implodes it)
$jMedia_file_displayData['mediaTypeNames'] = array_values(array_intersect_key(
    array('images' => 'images', 'audios' => 'audios', 'videos' => 'videos', 'docs' => 'documents'),
    array_flip((array) $jmedia_filetypes)
));

		$media_field = \Joomla\CMS\Layout\LayoutHelper::render('joomla.form.field.media', $jMedia_file_displayData, $layouts_path ?? '');
		$media_field_html = str_replace('{field-media-id}', 'field-media-data', $media_field);

																		echo $media_field_html;
																	}

																	?>
																</td>
															</tr>
														<?php endif; ?>

														<tr>
															<td colspan="2">&nbsp;</td>
														</tr>

														<tr>
															<td id="file-url-title-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_DISPLAY_TITLE', 'FLEXI_FILE_DISPLAY_TITLE_DESC', 1, 1); ?>">
																<label class="fc-prop-lbl" for="file-url-title">
																	<?php echo Text::_( 'FLEXI_FILE_DISPLAY_TITLE' ); ?>
																</label>
															</td>
															<td id="file-url-title-container">
																<input type="text" id="file-url-title" size="44" class="required input-xxlarge" name="file-url-title" />
															</td>
														</tr>

														<tr>
															<td id="file-url-desc-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_DESCRIPTION', 'FLEXI_FILE_DESCRIPTION_DESC', 1, 1); ?>">
																<label class="fc-prop-lbl" for="file-url-desc">
																	<?php echo Text::_( 'FLEXI_DESCRIPTION' ); ?>
																</label>
															</td>
															<td id="file-url-desc-container">
																<textarea name="file-url-desc" cols="24" rows="3" id="file-url-desc" class="input-xxlarge"></textarea>
															</td>
														</tr>

<?php echo flexicontent_fileeditor::renderCustomRows((object) array('id' => 0, 'custom1' => '', 'custom2' => ''), '', 3); ?>

														<tr>
															<td></td><td><input style="margin-top: 64px;" type="button" class="btn btn-primary" value="Advanced properties" onclick="document.querySelectorAll('.advanced-file-props').forEach(row => FlexiForm.show(row, !FlexiForm.visible(row)));"/></td>
														</tr>

														<tr class="advanced-file-props" style="display: none;">
															<td id="file-url-lang-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_LANGUAGE', 'FLEXI_FILE_LANGUAGE_DESC', 1, 1); ?>">
																<label class="fc-prop-lbl" id="file-url-lang-lbl" for="file-url-lang">
																	<?php echo Text::_( 'FLEXI_LANGUAGE' ); ?>
																</label>
															</td>
															<td id="file-url-lang-container">
																<?php echo str_replace('file-lang', 'file-url-lang', $this->ffields['file-lang']); ?>
															</td>
														</tr>

														<tr class="advanced-file-props" style="display: none;">
															<td id="file-url-access-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_ACCESS', 'FLEXI_FILE_ACCESS_DESC', 1, 1); ?>">
																<label class="fc-prop-lbl" id="file-url-access-lbl" for="file-url-access">
																	<?php echo Text::_( 'FLEXI_ACCESS' ); ?>
																</label>
															</td>
															<td id="file-url-access-container">
																<?php echo str_replace('file-access', 'file-url-access', $this->ffields['file-access']); ?>
															</td>
														</tr>

														<tr class="advanced-file-props" style="display: none;">
															<td id="file-url-ext-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILEEXT_MIME', 'FLEXI_FILEEXT_MIME_DESC', 1, 1); ?>">
																<label class="fc-prop-lbl" for="file-url-ext">
																	<?php echo Text::_( 'FLEXI_FILEEXT_MIME' ); ?>
																</label>
															</td>
															<td id="file-url-ext-container">
																<input type="text" id="file-url-ext" size="5" class="input-xxlarge" name="file-url-ext" />
															</td>
														</tr>

														<tr class="advanced-file-props" style="display: none;">
															<td id="file-url-size-lbl-container" class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_SIZE', '', 1, 1); ?>">
																<label class="fc-prop-lbl" for="file-url-size">
																	<?php echo Text::_( 'FLEXI_SIZE' ); ?>
																</label>
															</td>
															<td id="file-url-size-container">
																<input type="text" id="file-url-size" size="44" class="input-xxlarge" name="file-url-size" />
																<select id="size_unit" name="size_unit" class="use_select2_lib">
																	<option value="KBs" selected="selected">KBs</option>
																	<option value="MBs">MBs</option>
																	<option value="GBs">GBs</option>
																</select>
																<span class="hasTooltip" title="<?php echo flexicontent_html::getToolTip('FLEXI_SIZE', 'FLEXI_SIZE_IN_FORM', 1, 1); ?>"><i class="icon-info"></i></span>
															</td>
														</tr>

													</table>

													<input type="submit" id="file-url-submit" class="btn btn-success validate" value="<?php echo Text::_( 'FLEXI_ADD_FILE' ); ?>" style="margin: 16px 48px 0 48px;" />

													<?php echo HTMLHelper::_('form.token'); ?>
													<input type="hidden" name="fieldid" value="<?php echo $this->fieldid; ?>" />

											</fieldset>
										</fieldset>

										<?php /* NOTE: return URL should use & and not &amp; for variable separation as these will be re-encoded on redirect */ ?>
										<input type="hidden" name="return" value="<?php echo base64_encode('index.php?option=com_flexicontent&view='.$this->view.($_tmpl ? '&tmpl='.$_tmpl : '').'&field='.$this->fieldid.'&layout='.$this->layout.'&'.\Joomla\CMS\Session\Session::getFormToken().'=1'); ?>" />
									</form>

								</div>

							<?php endif; /* End of TAB for File via URL form */ ?>


							<!-- File(s) from server Form -->
							<?php if (!$isFilesElement) : ?>

								<?php /*echo HTMLHelper::_('tabs.panel', Text::_( 'FLEXI_ADD_FILE_FROM_SERVER' ), 'filefromserver' );*/ ?>
								<div class="tabbertab" id="server_tab" data-icon2-class="icon-stack fc-icon-gray" data-icon-class="fc-icon-green">
									<h3 class="tabberheading hasTooltip" data-placement="bottom" title="<?php echo Text::_( 'FLEXI_BATCH_ADD_FILES_DESC' ); ?>"> <?php echo Text::_( 'FLEXI_BATCH_ADD_FILES' ); ?> </h3>

									<form action="index.php?option=com_flexicontent&amp;<?php echo $ctrl_task; ?>addlocal&amp;<?php echo \Joomla\CMS\Session\Session::getFormToken() . '=1'; ?>" class="form-validate form-horizontal" name="addFileForm" id="addFileForm" method="post">
										<fieldset class="fc-fileman-tab" >
											<fieldset class="fc-formbox" id="fc-fileman-formbox-4">

												<table class="fc-form-tbl fcinner" id="add-files-form-container">

													<tr>
														<td class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_CHOOSE_SRC_DIR', 'FLEXI_CHOOSE_SRC_DIR_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl" for="file-dir-path">
																<?php echo Text::_( 'FLEXI_SRC_DIR' ); ?>
															</label>
														</td>
														<td>
															<input type="text" id="file-dir-path" size="50" value="/tmp" class="required input-xxlarge" name="file-dir-path" />
														</td>
													</tr>

													<tr>
														<td class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_LANGUAGE', 'FLEXI_FILE_LANGUAGE_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl" id="_file-lang-lbl" for="_file-lang">
																<?php echo Text::_( 'FLEXI_LANGUAGE' ); ?>
															</label>
														</td>
														<td>
															<?php echo
															str_replace('id="file-lang', 'id="_file-lang',
																str_replace('id="file-lang', 'id="_file-lang', $this->ffields['file-lang'])
															); ?>
														</td>
													</tr>

													<tr>
														<td class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_FILTER_EXT', 'FLEXI_FILE_FILTER_EXT_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl" for="file-filter-ext">
																<?php echo Text::_( 'FLEXI_FILE_FILTER_EXT' ); ?>
															</label>
														</td>
														<td>
															<input type="text" id="file-filter-ext" size="50" value="" class="input-xxlarge" name="file-filter-ext" />
														</td>
													</tr>

													<tr>
														<td class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_DESCRIPTION', 'FLEXI_FILE_DESCRIPTION_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl" for="file-desc_addFileForm">
																<?php echo Text::_( 'FLEXI_DESCRIPTION' ); ?>
															</label>
														</td>
														<td>
															<textarea name="file-desc" cols="24" rows="6" id="file-desc_addFileForm" class="input-xxlarge"></textarea>
														</td>
													</tr>

<?php echo flexicontent_fileeditor::renderCustomRows((object) array('id' => 0, 'custom1' => '', 'custom2' => ''), '', 3); ?>

													<tr>
														<td class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_FILE_FILTER_REGEX', 'FLEXI_FILE_FILTER_REGEX_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl" for="file-filter-re">
																<?php echo Text::_( 'FLEXI_FILE_FILTER_REGEX' ); ?>
															</label>
														</td>
														<td>
															<input type="text" id="file-filter-re" size="50" value="" class="input-xxlarge" name="file-filter-re" />
														</td>
													</tr>

													<tr>
														<td class="key <?php echo $this->tooltip_class; ?>" title="<?php echo flexicontent_html::getToolTip('FLEXI_KEEP_ORIGINAL_FILE', 'FLEXI_KEEP_ORIGINAL_FILE_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl">
																<?php echo Text::_( 'FLEXI_KEEP_ORIGINAL_FILE' ); ?>
															</label>
														</td>
														<td>
															<div class="group-fcset radio">
																<?php
																//echo HTMLHelper::_('select.booleanlist', 'keep', 'class="inputbox"', 1, Text::_( 'FLEXI_YES' ), Text::_( 'FLEXI_NO' ) );
																$_options = array();
																$_options['0'] = Text::_( 'FLEXI_NO' );
																$_options['1'] = Text::_( 'FLEXI_YES' );
																echo flexicontent_html::buildradiochecklist($_options, 'keep', /*selected*/1, /*type*/0, /*attribs*/'', /*tagid*/'keep_addFileForm');
																?>
															</div>
														</td>
													</tr>

													<tr>
														<td class="key <?php echo $this->tooltip_class; ?>" data-placement="top" title="<?php echo flexicontent_html::getToolTip('FLEXI_CHOOSE_DIRECTORY', 'FLEXI_CHOOSE_DIRECTORY_DESC', 1, 1); ?>">
															<label class="fc-prop-lbl">
																<?php echo Text::_( 'FLEXI_TARGET_DIRECTORY' ); ?>
															</label>
														</td>
														<td>
															<div class="group-fcset radio">
																<?php
																//echo HTMLHelper::_('select.booleanlist', 'secure', 'class="inputbox"', 1, Text::_( 'FLEXI_SECURE' ), Text::_( 'FLEXI_MEDIA' ), 'secure_addFileForm' );
																$_options = array();
																$_options['0'] = Text::_( 'FLEXI_MEDIA' );
																$_options['1'] = Text::_( 'FLEXI_SECURE' );
																echo flexicontent_html::buildradiochecklist($_options, 'secure', /*selected*/1, /*type*/0, /*attribs*/'', /*tagid*/'secure_addFileForm');
																?>
															</div>
														</td>
													</tr>

												</table>

												<input type="submit" id="file-dir-submit" class="btn btn-success validate" value="<?php echo Text::_( 'FLEXI_ADD_DIR' ); ?>" style="margin: 16px 48px 0 16px;" />

											</fieldset>
										</fieldset>
										<?php /* NOTE: return URL should use & and not &amp; for variable seperation as these will be re-encoded on redirect */ ?>
										<input type="hidden" name="return" value="<?php echo base64_encode('index.php?option=com_flexicontent&view=filemanager'); ?>" />
									</form>

								</div>


								<?php /*echo HTMLHelper::_('tabs.panel', Text::_( 'FLEXI_FILEMAN_INFO' ), 'fileinfo' );*/ ?>
								<div class="tabbertab" id="fileman_info_tab" data-icon-class="icon-info fc-icon-gray">
									<h3 class="tabberheading hasTooltip" data-placement="bottom" title="<?php echo Text::_( 'FLEXI_FILEMAN_INFO_DESC' ); ?>"> <?php echo Text::_( 'FLEXI_FILEMAN_INFO' ); ?> </h3>
									<div id="why_box" class="info-box">
										<?php echo Text::_( 'FLEXI_FILES_INFO_ABOUT_FILES_IN_DB' ); ?>
									</div>
								</div>

							<?php endif; ?>

							<?php /* echo HTMLHelper::_('tabs.end'); */ ?>
						</div><!-- .fctabber end -->
					</div><!-- .span6 end -->
					<?php endif; ?>

					<!-- fc_perf -->
				</div>  <!-- row / row-fluid -->
			</div>  <!-- j-main-container -->
		</div>  <!-- #fileman  -->

	</div><!-- #flexicontent end -->

	<style>
    .flexicontent .field-media-wrapper .field-media-input {
      width: unset;
      min-width: 60% !important;
      max-width: unset;
    }
	</style>

	<script>
	  FlexiForm.ready(function() {
		  if (document.querySelector('a.btn-copy-url')) {
			  var clipboard = new ClipboardJS('a.btn-copy-url');
		  }
	  });
	</script>

	<!-- Modal -->
	<div class="modal fade" id="copyUrlModal" tabindex="-1" role="dialog" aria-labelledby="copyUrlModalLabel" aria-hidden="true">
		<div class="modal-dialog modal-lg" role="document">
			<div class="modal-content">
				<div class="modal-header">
					<h3 class="modal-title" id="copyUrlModalLabel">
						The following URL has been copied to the clipboard.
					</h3>
					<button type="button" class="btn-close novalidate" data-bs-dismiss="modal"
					        aria-label="Close"></button>
				</div>
				<div class="modal-body p-3">
					<div class="linkbox">The link</div>
					<br><br>
					Please note that access level of the file will be checked. <br>
					E.g. Add download links of "Public" access files to "Public" content items.
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
				</div>
			</div>
		</div>
	</div>

<script>
		/* Submit task access for given row_id and selected level */
	async function setAccessLevel(input, id)
	{
		const url = new URL("index.php?option=com_flexicontent&task=filemanager.access&<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>=1", document.baseURI);
		const selected = input.value;
		const previous = input.dataset.savedAccess || [...input.options].find(option => option.defaultSelected)?.value;
		const params = new URLSearchParams({cid: id, isAjax: '1', format: 'html'});
		params.set('access[' + id + ']', selected);
		for (const [name, value] of params) url.searchParams.set(name, value);
		input.disabled = true;
		try
		{
			const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store'});
			const payload = await response.json();
			if (!response.ok || payload.error || payload.success === false) throw Error(payload.message || response.statusText);
			input.dataset.savedAccess = selected;
		}
		catch (error)
		{
			if (previous !== undefined) input.value = previous;
			input.fc_choices_instance?.refresh();
			Joomla.renderMessages({error: [error.message]});
		}
		finally
		{
			input.disabled = false;
		}
	}
</script>


<?php
\Joomla\CMS\Factory::getApplication()->getDocument()->addScriptDeclaration('
	function fc_edit_mmdata_modal_load( container )
	{
		if ( FlexiForm.element(container)?.querySelector("iframe")?.contentWindow.location.href.includes("view=mediadatas") )
		{
			fc_closeDialog("fc_modal_popup_container");
		}
	}
	function fc_edit_mmdata_modal_close()
	{
		window.location.reload(false);
		document.body.innerHTML = "<div>" + Joomla.JText._("FLEXI_UPDATING_CONTENTS") + \' <img id="page_loading_img" src="components/com_flexicontent/assets/images/ajax-loader.gif"></div>\';
	}

	function jInsertFieldValue(value, id) {
		const input = document.getElementById(id);
		if (!input) return;
		input.value = value;
		const preview = input.parentElement.parentElement.querySelector("img.inline-preview-img");
		if (preview) preview.src = preview.dataset.juriRoot + "/" + value;
		fc_closeDialog("fc_modal_popup_container");
	}

');
