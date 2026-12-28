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

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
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
$cparams  = ComponentHelper::getParams('com_flexicontent');
$ctrl     = 'fields.';
$hlpname  = 'fcfields';
$isAdmin  = $app->isClient('administrator');
$useAssocs= flexicontent_db::useAssociations();

$media_params     = ComponentHelper::getParams('com_media');
$file_path        = $media_params->get('file_path', 'images');
$image_path       = $media_params->get('image_path', 'images');

/**
 * COMMON CSS classes and COMMON repeated texts
 */

$btn_class = 'btn';
$ico_class = 'fc-man-icon-s';
$out_class = FLEXI_J40GE ? 'btn btn-outline-dark' : 'btn';

$edit_entry      = Text::_('FLEXI_EDIT_FIELD', true);
$flexi_yes       = Text::_('FLEXI_YES');
$flexi_no        = Text::_('FLEXI_NO');
$flexi_nosupport = Text::_('FLEXI_PROPERTY_NOT_SUPPORTED', true);
$flexi_rebuild   = Text::_('FLEXI_REBUILD_SEARCH_INDEX', true);
$flexi_toggle    = Text::_('FLEXI_CLICK_TO_TOGGLE', true);



/**
 * JS for Columns chooser box and Filters box
 */

// Resizable / movable / hideable columns (replaces the old column chooser), settings are stored in the browser
$document = \Joomla\CMS\Factory::getApplication()->getDocument();
$document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/fc_table_tools.css', array('version' => FLEXI_VHASH));
$document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/fc_type_tabs.css', array('version' => FLEXI_VHASH));
$document->addScript(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/js/fc-table-tools.js', array('version' => FLEXI_VHASH));

foreach (array('FLEXI_TBL_MOVE_COL', 'FLEXI_TBL_HIDE_COL', 'FLEXI_TBL_SHOW_COL', 'FLEXI_TBL_FIT_COL', 'FLEXI_TBL_RESET_WIDTHS', 'FLEXI_TBL_RESET_COLS') as $fc_txt)
{
	Text::script($fc_txt);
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
	);



/**
 * ICONS and reusable variables
 */



/**
 * Order stuff and table related variables
 */

$canOrder = $this->perms->CanOrderFields;
$list_total_cols = 13;

$ordering_draggable = $cparams->get('draggable_reordering', 1);

if ($this->reOrderingActive)
{
	$_title = Text::_(!$this->filter_type ? 'FLEXI_GLOBAL_ORDER' : 'FLEXI_TYPE_ORDER', true);

	$ordering_tip_title = flexicontent_html::getToolTip('FLEXI_REORDERING', 'FLEXI_REORDERING_ENABLED_DESC', 1, 1)  . '<br><br>' . $_title;
	$drag_handle_box = '<div class="fc_drag_handle%s" title="' . Text::_('FLEXI_ORDER_SAVE_WHEN_DONE', true) . '"></div>';
}
else
{
	$ordering_tip_title = flexicontent_html::getToolTip('FLEXI_REORDERING', 'FLEXI_REORDERING_DISABLED_DESC', 1, 1);
	$drag_handle_box = '<div class="fc_drag_handle%s" title="' . Text::_('FLEXI_ORDER_COLUMN_FIRST', true) . '" ></div>';
	$image_saveorder    = '';
}
$common_properties_tip = '<span class="icon-info ' . $this->tooltip_class . '" data-placement="bottom" title="'.flexicontent_html::getToolTip(
	'(Viewing) Display Label <br> (Form) Required, Multiple<br>Translations differ or shared', '', 1, 1).'"></span>';

$showin_clients_tip = '<span class="icon-info ' . $this->tooltip_class . '" data-placement="bottom" title="'.flexicontent_html::getToolTip(
	'Show in clients: Desktops, Tablets, Phones', '', 1, 1).'"></span>';

$showin_views_tip = '<span class="icon-info ' . $this->tooltip_class . '" data-placement="bottom" title="'.flexicontent_html::getToolTip(
	'Show in views: Items, Categories, Modules', '', 1, 1).'"></span>';

$drag_handle_html['disabled'] = sprintf($drag_handle_box, ' fc_drag_handle_disabled');
$drag_handle_html['both']     = sprintf($drag_handle_box, ' fc_drag_handle_both');
$drag_handle_html['uponly']   = sprintf($drag_handle_box, ' fc_drag_handle_uponly');
$drag_handle_html['downonly'] = sprintf($drag_handle_box, ' fc_drag_handle_downonly');
$drag_handle_html['none']     = sprintf($drag_handle_box, '_none');

$ord_col = !$this->filter_type
	? 'ordering'
	: 'typeordering';
$ord_grp = 1;

//Factory::getLanguage()->load('plg_flexicontent_fields_text', JPATH_ADMINISTRATOR);
$inputmask_txts = array(
	//'' => 'FLEXI_NO_MASK',
	'__regex__' => 'REGULAR EXPRESSION',
	'__custom__' => 'CUSTOM MASK',
	'__custom_eg1' => 'CUSTOM MASK (Example 1)',
	'__custom_eg2' => 'CUSTOM MASK (Example 2)',
	'url' => 'URL',
	'email' => 'Email',
	'ip' => 'IP (i.i.i.i)',
	'mac' => 'MAC address (#:#:#:#:#:#)',
	'currency' => 'Currency ($)',
	'currency_euro' => 'Currency (€)',
	'decimal' => 'Decimal (radix: .)',
	'decimal_comma' => 'Decimal (radix: ,)',
	'percentage' => 'Percentage (0.00% - 100%)',
	'percentage_zero_nolimit' => 'Percentage (0.00% - no limit)',
	'percentage_nolimit_nolimit' => 'Percentage (no limits)',
	'integer' => 'Integer',
	'unsigned' => 'Integer Unsigned (positive)',
	'mobile' => 'Mobile (9999 999 999)',
	'phone10digit' =>'Telephone (9999 999 999)',
	'__custom_phone' => 'Phone (Custom)',
	'dd/mm/yyyy' => 'Date (dd/mm/yyyy)',
	'mm/dd/yyyy' => 'Date (mm/dd/yyyy)',
	'yyyy/mm/dd' => 'Date (yyyy/mm/dd)',
	'dd.mm.yyyy' => 'Date (dd.mm.yyyy)',
	'dd-mm-yyyy' => 'Date (dd-mm-yyyy)',
	'mm.dd.yyyy' => 'Date (mm.dd.yyyy)',
	'mm-dd-yyyy' => 'Date (mm-dd-yyyy)',
	'yyyy.mm.dd' => 'Date (yyyy.mm.dd)',
	'yyyy-mm-dd' => 'Date (yyyy-mm-dd)',
	'datetime' => 'Date Time 24h (dd/mm/yyyy hh:mm)',
	'datetime12' => 'Date Time 12h (dd/mm/yyyy hh:mm xm)',
	'hh:mm t' => 'Time (hh:mm t)',
	'h:s t' => 'Time (h:s t)',
	'hh:mm:ss' => 'Time (hh:mm:ss)',
	'hh:mm' => 'Time (hh:mm)',
	'mm/yyyy' => 'Month/Year (mm/yyyy)',
);

\Joomla\CMS\Factory::getApplication()->getLanguage()->load('plg_flexicontent_fields_image', JPATH_ADMINISTRATOR);
$image_source_txts = array(
	'-2' => 'Joomla media manager',
	'-1' => 'Joomla article images: (intro + full)',
	'0' => Text::_('FLEXI_FIELD_REUSABLE_DB_MODE'),
	'1' => Text::_('FLEXI_FIELD_ITEM_SPECIFIC_FOLDER_MODE'),
);

$file_source_txts = array(
	'0' => 'Inline uploads, No My files reuse modal',
	'1' => 'Inline uploads & My Files reuse modal (with: Secure Uploads + URL links)',
	'2' => 'Inline uploads & My Files reuse modal (with: Secure Uploads + URL links + Joomla Media manager)',
	'3' => 'Inline uploads & My Files reuse modal (with: URL links + Joomla Media manager)',
	'4' => 'Joomla Media manager',
	'5' => 'Inline uploads & My Files reuse modal (with: Secure Uploads)',
);

$current_type = $this->filter_type ? $this->types[$this->filter_type] : false;
if ($current_type)
{
	$current_type->config = new \Joomla\Registry\Registry($current_type->attribs);
}


/**
 * Add inline JS
 */

$js = '';

$js .= "

// Delete a specific list filter
function delFilter(name)
{
    const field = document.getElementById(name);
    if (!field) return;
    if (field.type === 'checkbox') field.checked = false;
    else if (field.tagName === 'SELECT') FlexiForm.clearSelect(field);
    else field.value = '';
    if (field.hasAttribute('data-alt-value')) field.setAttribute('data-alt-value', '');
}

function delAllFilters()
{
	delFilter('search');
	delFilter('filter_type');
	delFilter('filter_assigned');
	delFilter('filter_fieldtype');
	delFilter('filter_state');
	delFilter('filter_access');
	delFilter('filter_order');
	delFilter('filter_order_Dir');
}

";

if ($js)
{
	$document->addScriptDeclaration($js);
}
?>


<div id="flexicontent" class="flexicontent">


<form action="index.php?option=<?php echo $this->option; ?>&amp;view=<?php echo $this->view; ?>" method="post" name="adminForm" id="adminForm">


<div class="<?php echo FLEXI_J40GE ? 'row' : 'row-fluid'; ?>">

<?php if (!empty( $this->sidebar) && FLEXI_J40GE == false) : ?>

	<div id="j-sidebar-container" class="span2 col-md-2">

		<?php echo str_replace('type="button"', '', $this->sidebar); ?>

	</div>
	
	<div id="j-main-container" class="span10 col-md-10">

	<?php else : ?>

		<div id="j-main-container" class="span12 col-md-12">

<?php endif;?>


	<div id="fc-managers-header" class="fc-mh-items fc-mh-solo">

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
					<?php echo FLEXI_J30GE ? '<i class="icon-filter"></i>' : Text::_('FLEXI_FILTERS'); ?>
					<?php echo ($this->count_filters  ? ' <sup>' . $this->count_filters . '</sup>' : ''); ?>
				</button>

				<?php
				$filters_modern = (int) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('backend_filters_style', 1) === 1;
				$filters_apply_btn = $filters_modern && (int) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('backend_filters_apply', 1) === 1;
				?>
				<div id="fc-filters-box" <?php if (!$this->count_filters || empty($tools_state->filters_box)) echo 'style="display:none;"'; ?> class="fcman-abs<?php echo $filters_modern ? ' fc-filters-modern fc-filters-modern-md' : ''; ?>">
					<?php
					if (!$this->reOrderingActive)
					{
						echo $this->lists['filter_type'];
						echo $this->lists['filter_fieldtype'];
					}
					echo $this->lists['filter_assigned'];
					echo $this->lists['filter_state'];
					echo $this->lists['filter_access'];
					?>

					<?php if ($filters_apply_btn) : ?>
					<div class="fc-filters-actions">
						<button type="button" class="btn btn-primary fc-filters-apply" onclick="if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();">
							<span class="icon-filter"></span> <?php echo \Joomla\CMS\Language\Text::_('FLEXI_APPLY'); ?>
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
						if (window.jQuery) jQuery(box).on('change', markDirty);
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


		<div class="fc-filter-head-box nowrap_box">

			<div class="btn-group">
				<button type="button" id="fc_mainChooseColBox_btn" aria-label="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_COLUMNS'), ENT_QUOTES, 'UTF-8'); ?>" class="<?php echo $this->tooltip_class . ' ' . $out_class; ?> hidden-phone" onclick="fc_toggle_box_via_btn('mainChooseColBox', this, 'btn-primary');" title="<?php echo flexicontent_html::getToolTip('FLEXI_COLUMNS', 'FLEXI_ABOUT_AUTO_HIDDEN_COLUMNS', 1, 1); ?>">
					<span class="icon-contract"></span><sup id="columnchoose_totals"></sup>
				</button>

				<?php if (!empty($this->minihelp) && FlexicontentHelperPerm::getPerm()->CanConfig): ?>
				<button type="button" id="fc-mini-help_btn" class="<?php echo $out_class; ?>" onclick="fc_toggle_box_via_btn('fc-mini-help', this, 'btn-primary');" >
					<span class="icon-help"></span>
					<?php echo $this->minihelp; ?>
				</button>
				<?php endif; ?>
			</div>
			<div id="mainChooseColBox" class="group-fcset fcman-abs" style="display:none;"></div>

		</div>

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
	</div>


	<div class="fcclear"></div>

	<?php if ($this->reOrderingActive): ?>

		<?php
		$order_msg = '';
		$msg_icon  = '';
		$msg_style = 'padding-top: 4px; padding-bottom: 4px; margin: 12px 0 6px 0;';

		if (!$this->filter_type)
		{
			//$ico_text  = Text::_('FLEXI_GLOBAL_ORDER');
			//$msg_icon  = '<span class="icon-question ' . $this->popover_class . '" data-content="'.flexicontent_html::getToolTip(null, $msg_text, 0, 1) . '"></span>';
			$msg_class = '';//'fc-mssg-inline fc-nobgimage fc-success';
		}
		else
		{
			if (!$this->getModel()->getState('filter_type'))
			{
				$ico_text  = Text::_('FLEXI_TYPE_ORDER_DESC');
				$msg_icon  = '<span class="icon-notification ' . $this->popover_class . '" data-content="'.flexicontent_html::getToolTip(null, $ico_text, 0, 1) . '"></span>';
				$msg_class = '';//'fc-mssg-inline fc-nobgimage fc-info';
			}
			else
			{
				//$ico_text  = Text::_('FLEXI_TYPE_ORDER');
				//$msg_icon  = '<span class="icon-question ' . $this->popover_class . '" data-content="'.flexicontent_html::getToolTip(null, $ico_text, 0, 1) . '"></span>';
				$msg_class = '';//'fc-mssg-inline fc-nobgimage fc-success';
			}
		}
		?>

		<div class="clear"></div>

		<div id="fcorder_notes_box" class="hidden-phone fc-order-fields">
			<?php echo $order_msg;?>
			<div id="order_type_selector" class="fc-iblock">
				<?php echo $this->lists['filter_type']; ?>
			</div>
			<div id="fc_fieldtype_filter_box" class="fc-iblock">
				<?php echo $this->lists['filter_fieldtype']; ?>
			</div>
		</div>

		<div class="fcclear"></div>

		<div class="fc-reorder-panel">
			<div class="fc-reorder-help">
				<span><?php echo Text::_($canOrder ? 'FLEXI_REORDER_HELP_FIELDS' : 'FLEXI_FCORDER_ONLY_VIEW'); ?></span>
			</div>
			<div class="fc-reorder-actions">
				<?php if ($canOrder): ?>
					<?php echo HTMLHelper::_($hlpname . '.manualorder_btn', $this->rows, (object) array('custom_txt' => 'FLEXI_REORDER_MANUAL')); ?>
					<?php echo HTMLHelper::_($hlpname . '.saveorder_btn', $this->rows, (object) array('custom_txt' => 'FLEXI_REORDER_SAVE')); ?>
				<?php endif; ?>
				<button type="button" class="btn btn-sm btn-outline-secondary"
					onclick="document.getElementById('filter_order').value='a.id'; document.getElementById('filter_order_Dir').value='DESC'; if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();"
				><?php echo Text::_('FLEXI_REORDER_EXIT'); ?></button>
			</div>
		</div>

	<?php endif; ?>

	<div class="fcclear"></div>

	<table id="adminListTableFC<?php echo $this->view; ?>" class="adminlist table fcmanlist" itemscope itemtype="http://schema.org/WebPage">
	<thead>
		<tr>

			<!--th class="left hidden-phone">
				<?php echo Text::_( 'FLEXI_NUM' ); ?>
			</th-->

			<th class="col_order center hidden-phone" data-col="order">
				<?php
				$order_sort_html = str_replace('_FLEXI_ORDER_',
					''/*Text::_('FLEXI_ORDER', true)*/,
					str_replace('_FLEXI_ORDER_</a>', '<span class="icon-menu-2 btn btn-micro"></span></a>',
					HTMLHelper::_('grid.sort', '_FLEXI_ORDER_', (!$this->filter_type ? 'a.ordering' : 'typeordering'), $this->lists['order_Dir'], $this->lists['order']))
				);

				// The reordering info is shown as the tooltip of the sort button (it used to be a separate "i" icon, making the header taller)
				if ($canOrder)
				{
					$tip_attr = $ordering_tip_title;
					$tip_cls  = $this->tooltip_class;

					$order_sort_html = preg_match('/<a\b[^>]*\btitle="/', $order_sort_html)
						? preg_replace_callback('/(<a\b[^>]*\b)title="[^"]*"/', function ($m) use ($tip_attr) { return $m[1] . 'title="' . $tip_attr . '"'; }, $order_sort_html, 1)
						: preg_replace_callback('/<a\b/', function ($m) use ($tip_attr) { return '<a title="' . $tip_attr . '"'; }, $order_sort_html, 1);

					$order_sort_html = preg_match('/<a\b[^>]*\bclass="/', $order_sort_html)
						? preg_replace_callback('/(<a\b[^>]*\bclass=")/', function ($m) use ($tip_cls) { return $m[1] . $tip_cls . ' '; }, $order_sort_html, 1)
						: preg_replace_callback('/<a\b/', function ($m) use ($tip_cls) { return '<a class="' . $tip_cls . '"'; }, $order_sort_html, 1);
				}

				echo $order_sort_html;
				?>
				<span class="column_toggle_lbl" style="display:none;"><?php echo Text::_( 'FLEXI_ORDER' ); ?></span>
			</th>

			<th class="col_cb left" data-col="cb">
				<div class="group-fcset">
					<input type="checkbox" name="checkall-toggle" id="checkall-toggle" value="" title="<?php echo Text::_('JGLOBAL_CHECK_ALL'); ?>" onclick="Joomla.checkAll(this)" />
					<label for="checkall-toggle" class="green single"></label>
				</div>
			</th>

			<th class="col_status hideOnDemandClass left" data-col="status">
				<?php echo HTMLHelper::_('grid.sort', 'FLEXI_STATUS', 'a.' . $this->state_propname, $this->lists['order_Dir'], $this->lists['order'] ); ?>
			</th>

			<?php /*<th style="padding:0px;"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_FIELD_DESCRIPTION', 'a.description', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>*/ ?>

			<th class="col_title hideOnDemandClass title" data-col="title" colspan="2" style="text-align:left; padding-left:18px; padding-right:18px;">
				<?php echo HTMLHelper::_('grid.sort', 'FLEXI_FIELD_LABEL', 'a.label', $this->lists['order_Dir'], $this->lists['order'] ); ?>
			</th>

			<th class="col_alias hideOnDemandClass hidden-phone hidden-tablet" data-col="alias">
				<?php echo HTMLHelper::_('grid.sort', 'FLEXI_FIELD_NAME', 'a.name', $this->lists['order_Dir'], $this->lists['order'] ); ?>
				<small>(<?php echo Text::_('FLEXI_ALIAS'); ?>)</small>
			</th>

			<th class="col_fieldtype hideOnDemandClass hidden-phone" data-col="fieldtype" colspan="2">
				<?php echo HTMLHelper::_('grid.sort', 'FLEXI_FIELD_TYPE', 'a.field_type', $this->lists['order_Dir'], $this->lists['order'] ); ?>
			</th>

			<th class="hideOnDemandClass center nowrap hidden-phone hidden-tablet" data-col="lists" colspan="2">
				<?php echo '<small class="label" style="padding: 2px 4px; border-radius: 4px;">'.Text::_( 'Content Lists' ).'</small>'; ?><br/>
				<small>
					<?php echo HTMLHelper::_('grid.sort', 'FLEXI_SEARCH', 'a.issearch', $this->lists['order_Dir'], $this->lists['order'] ); ?> /
					<?php echo HTMLHelper::_('grid.sort', 'FLEXI_FILTER', 'a.isfilter', $this->lists['order_Dir'], $this->lists['order'] ); ?>
				</small>
				<span class="column_toggle_lbl" style="display:none;"><?php echo '<small class="badge">'.Text::_( 'Content Lists' ).'</small>'; ?></span>
			</th>

			<th class="hideOnDemandClass center nowrap hidden-phone hidden-tablet" data-col="searchview" colspan="2">
				<?php echo '<small class="label" style="padding: 2px 4px; border-radius: 4px;">'.Text::_( 'Search view' ).'</small>'; ?><br/>
				<small>
					<?php echo HTMLHelper::_('grid.sort', 'FLEXI_SEARCH', 'a.isadvsearch', $this->lists['order_Dir'], $this->lists['order'] ); ?> /
					<?php echo HTMLHelper::_('grid.sort', 'FLEXI_FILTER', 'a.isadvfilter', $this->lists['order_Dir'], $this->lists['order'] ); ?>
				</small>
				<span class="column_toggle_lbl" style="display:none;"><?php echo '<small class="badge">'.Text::_( 'Search view' ).'</small>'; ?></span>
			</th>

			<th class="col_ntypes hideOnDemandClass left hidden-phone" data-col="ntypes" colspan="2">
				<?php echo HTMLHelper::_('grid.sort', 'FLEXI_ASSIGNED_TYPES', 'nrassigned', $this->lists['order_Dir'], $this->lists['order'] ); ?>
			</th>

			<th class="col_common_props hideOnDemandClass left hidden-phone hidden-tablet" data-col="props">
				<?php echo $common_properties_tip . Text::_('FLEXI_PROPERTIES'); ?>
			</th>

			<th class="col_showin_clients hideOnDemandClass left hidden-phone hidden-tablet" data-col="clients">
				<?php echo $showin_clients_tip . Text::_('FLEXI_CLIENTS'); ?>
			</th>

			<th class="col_showin_views hideOnDemandClass left hidden-phone hidden-tablet" data-col="views">
				<?php echo $showin_views_tip . Text::_('FLEXI_VIEWS'); ?>
			</th>

			<th class="col_access hideOnDemandClass left hidden-phone hidden-tablet" data-col="access">
				<?php echo HTMLHelper::_('grid.sort', 'FLEXI_ACCESS', 'a.access', $this->lists['order_Dir'], $this->lists['order'] ); ?>
			</th>

			<th class="hideOnDemandClass col_id center hidden-phone hidden-tablet" data-col="id">
				<?php echo HTMLHelper::_('grid.sort', 'FLEXI_ID', 'a.id', $this->lists['order_Dir'], $this->lists['order']); ?>
			</th>

		</tr>
	</thead>

	<tbody <?php echo $ordering_draggable && $canOrder && $this->reOrderingActive ? 'id="sortable_fcitems"' : ''; ?> >
		<?php
		$canCheckinRecords = $user->authorise('core.admin', 'com_checkin');

		$padcount = 0;
		$padspacer_next = '';

		$total_rows = count($this->rows);

		// Add 1 collapsed row to the empty table to allow border styling to apply
		if (!count($this->rows))
		{
			echo '<tr class="collapsed_row"><td colspan="'.$list_total_cols.'"></td></tr>';
		}

		foreach ($this->rows as $i => $row)
		{
			$row_css = '';
			$repeat = $padcount;
			$padspacer = $padspacer_next;

			// Create coloring and padding for custom_form_html fields if filtering by specific type is enabled
			if ($this->filter_type && $row->field_type === 'custom_form_html')
			{
				switch ($row->parameters->get('marker_type'))
				{
					case 'tabset_start':
					case 'tabset_end':
						$row_css = 'color:black;';
						break;

					case 'tab_open':
					case 'fieldset_open':
						$row_css = 'color:darkgreen;';
						$repeat = $padcount++;
						break;

					case 'tab_close':
					case 'fieldset_close':
						$row_css = 'color:darkred;';
						$repeat = $padcount ? --$padcount : 0;

						// Use new padspacer instead of previous one
						$padspacer = str_repeat('&nbsp;|_&nbsp;', $padcount);
						break;
				}
			}

			// Calculate padding for next row
			$padspacer_next = str_repeat('&nbsp;|_&nbsp;', $padcount);

			$rights = FlexicontentHelperPerm::checkAllItemAccess($user->id, 'field', $row->id);
			$row->canCheckin   = $canCheckinRecords;
			$row->canEdit      = in_array('editfield', $rights);
			$row->canEditState = in_array('publishfield', $rights);
			$row->canDelete    = in_array('deletefield', $rights);

			$search_filter_icons = HTMLHelper::_($hlpname . '.search_filter_icons', $row, $i);

			$orphan_warning	= '
				<span class="icon-warning fc-icon-orange ' . $this->tooltip_class . '" title="'. flexicontent_html::getToolTip('FLEXI_WARNING', 'FLEXI_NO_TYPES_ASSIGNED', 1, 1) .'"></span>';
			?>

		<tr class="<?php echo 'row' . ($i % 2); ?>" style="<?php echo $row_css; ?>">

			<!--td class="left col_rowcount hidden-phone">
				<?php echo $this->pagination->getRowOffset($i); ?>
			</td-->

		<?php if ($canOrder) : ?>

			<td class="col_order nowrap center hidden-phone" data-col="order">
				<?php
					$show_orderUp   = $i > 0;
					$show_orderDown = $i < $total_rows-1;
				?>
				<?php if (!$this->reOrderingActive): echo '<span class="icon-move" style="color: #d0d0d0"></span>'; //$drag_handle_html['disabled']; ?>
				<?php elseif ($ordering_draggable): ?>
					<?php
						if ($show_orderUp && $show_orderDown) echo $drag_handle_html['both'];
						else if ($show_orderUp) echo $drag_handle_html['uponly'];
						else if ($show_orderDown) echo $drag_handle_html['downonly'];
						else echo $drag_handle_html['none'];
					?>
				<?php else: ?>
					<span><?php echo $this->pagination->orderUpIcon( $i, $show_orderUp, $ctrl.'orderup', 'Move Up', $this->reOrderingActive ); ?></span>
					<span><?php echo $this->pagination->orderDownIcon( $i, count($this->rows), $show_orderDown, $ctrl.'orderdown', 'Move Down', $this->reOrderingActive );?></span>
				<?php endif; ?>

				<?php if ($this->reOrderingActive): ?>
					<input class="fcitem_order_no" type="text" name="order[]" size="5" value="<?php echo $row->$ord_col; ?>" style="display: none;" />
					<input type="hidden" name="ord_grp[]" value="<?php echo $show_orderDown ? $ord_grp : $ord_grp++; ?>" />
				<?php endif; ?>
			</td>

		<?php else : ?>

			<td class="center hidden-phone" data-col="order">
				<?php
				echo !$this->reOrderingActive
					? '<span class="icon-move" style="color: #d0d0d0"></span>'
					: '';
				?>
			</td>

		<?php endif; ?>

			<td class="col_cb" data-col="cb">
				<!--div class="adminlist-table-row"></div-->
				<?php echo HTMLHelper::_($hlpname . '.grid_id', $i, $row->id); ?>
			</td>

			<td class="col_status" data-col="status">
				<div class="btn-group fc-group fc-fields">
					<?php
					/**
					 * State changer button
					 */
					echo HTMLHelper::_($hlpname . '.statebutton', $row, $i, $row->id < 7);

					/**
					 * Create an icon having information of field participating in a group
					 */
					echo HTMLHelper::_($hlpname . '.in_group', $row, $i);

					/**
					 * Create an icon having information about master field (if current field cascading after it)
					 */
					echo HTMLHelper::_($hlpname . '.cascade_after', $row, $i);
					?>
				</div>
			</td>

			<td class="col_title_info" data-col="title">
				<?php echo HTMLHelper::_($hlpname . '.info_text', $row, $i, 'description', 'FLEXI_FIELD_DESCRIPTION'); ?>
			</td>

			<td class="col_title" data-col="title">
				<?php
				echo $padspacer;

				$row->custom_title = $row->iscore && $current_type
					? $current_type->config->get($row->field_type . '_label', '')
					: '';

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
				?>
			</td>

			<td class="col_alias hidden-phone hidden-tablet" data-col="alias">
				<?php echo $row->name; ?>
			</td>

			<td class="col_fieldtype_info hidden-phone" data-col="fieldtype">
				<?php
					$ctype_title = '';
					$ctype_desc = '';
					
					if ((int)$row->parameters->get('auto_value'))
					{
						echo '<span class="' . $this->tooltip_class . '" title="Auto created value (custom PHP code)"><span class="icon icon-cogs" style="font-size: 1.2em;"></span></span>';
					}
					if ($row->field_type === 'text' || $row->field_type === 'textselect')
					{
						// A field without an input mask gives null, and PHP 8.5 deprecates null as an array key
						$inputmask = (string) $row->parameters->get('inputmask');
						$ctype_desc = isset($inputmask_txts[$inputmask]) ? $inputmask_txts[$inputmask] : '';
						echo $ctype_desc
							? '<span class="' . $this->tooltip_class . '" title="Custom validation"><span class="icon icon-lock" style="font-size: 1.2em;"></span></span>'
							: '';
						$row->custom_desc = $ctype_desc;
					}
					elseif ($row->field_type === 'file' || $row->field_type === 'mediafile' || $row->field_type === 'image')
					{
						if ($row->field_type === 'image') {
							$image_source = $row->parameters->get('image_source', 1);
							$ctype_desc = isset($image_source_txts[$image_source]) ? $image_source_txts[$image_source] : '';
							echo $ctype_desc
								? '<span class="' . $this->tooltip_class . '" title="Custom image source"><span class="icon icon-images" style="font-size: 1.2em;"></span></span>'
								: '';
						}
						else {
							$file_source = $row->parameters->get('use_myfiles', 1);
							$ctype_desc  = $file_source_txts[$file_source] ?? '';
							echo $ctype_desc
								? '<span class="' . $this->tooltip_class . '" title="Custom file source"><span class="icon icon-download" style="font-size: 1.2em;"></span></span>'
								: '';
						}

						$jmedia_topdir    = $row->parameters->get('jmedia_topdir', $row->field_type === 'file' ? $file_path : $image_path);
						$jmedia_subpath   = $row->parameters->get('jmedia_subpath', '');
						$custom_path       = '';
						$allowed_filetypes = '';

						if ( ($row->field_type === 'image' && in_array($image_source, [-2])) || ($row->field_type !== 'image' && in_array($file_source, [2, 3, 4])))
						{
							$custom_path  = '<span class="' . $this->tooltip_class . '" title="Custom file path"><span class="icon icon-folder-open" style="font-size: 1.2em;"></span></span> ';
							$custom_path .= $jmedia_topdir !== 'images' || $jmedia_subpath
								? $jmedia_topdir .'/'. $jmedia_subpath
								: '('.\Joomla\CMS\Language\Text::_('JDEFAULT') . '): ' . $jmedia_topdir;
							$custom_path  = '<div style="color: #777;">'. $custom_path . '</div>';

							$jmedia_filetypes  = $row->parameters->get('jmedia_filetypes', array('folders', 'images', 'docs', 'videos', 'audios'));
							unset($jmedia_filetypes['__SAVED__']); unset($jmedia_filetypes['folders']);
							$allowed_filetypes = implode(',', $jmedia_filetypes);
							$allowed_filetypes = /*Text::_('Selectable') . ': ' .*/ ('images,docs,videos,audios' ? 'All file Types' : $allowed_filetypes);
							$allowed_filetypes = '<div style="color: #777;">'
								. '<span class="' . $this->tooltip_class . '" title="Allowed file types"><span class="icon icon-checkbox" style="font-size: 1.2em;"></span></span> &nbsp;'
								. $allowed_filetypes .
								'</div>';
						}

						$row->custom_desc = $ctype_desc . $custom_path . $allowed_filetypes;
					}
					elseif ($row->iscore)
					{
						echo '<span class="icon icon-home-2 ' . $this->tooltip_class . '" title="Common (Core) field" style="font-size: 1.2em;"></span>';
					}
				?>
			</td>

			<td class="col_fieldtype  hidden-phone" data-col="fieldtype">
				<?php echo HTMLHelper::_($hlpname . '.fieldtype_info', $row, $i); ?>
			</td>

			<td class="right hidden-phone hidden-tablet" data-col="lists">
				<?php echo $search_filter_icons['search']; ?>
			</td>

			<td class="left hidden-phone hidden-tablet" data-col="lists">
				<?php echo $search_filter_icons['filter']; ?>
			</td>

			<td class="right hidden-phone hidden-tablet" data-col="searchview">
				<?php echo $search_filter_icons['advsearch']; ?>
			</td>

			<td class="left hidden-phone hidden-tablet" data-col="searchview">
				<?php echo $search_filter_icons['advfilter']; ?>
			</td>

			<td class="col_ntypes_count center hidden-phone" data-col="ntypes">
				<?php echo $row->nrassigned ? '<span class="badge bg-info badge-info hasTooltip">'.$row->nrassigned.'</span>' : $orphan_warning; ?>
			</td>

			<td class="col_ntypes_list hidden-phone" data-col="ntypes">
				<?php
				if (!count($row->content_types))
				{
					echo '<span class="badge bg-warning badge-warning">'.Text::_('FLEXI_NONE').'</span>';
				}
				else
				{
					$row_types  = array();
					$type_names = array();
					foreach($row->content_types as $type_id)
					{
						$row_types[] = '
						<span class="itemtype">
							'.$this->types[$type_id]->jname.'
						</span>';
						$type_names[] = $this->types[$type_id]->jname;
					}
					echo count($row_types) > 3 ? '
						<button type="button" class="btn btn-mini hasTooltip nowrap_box" onclick="fc_toggle_box_via_btn(this.nextElementSibling, this);" title="' . flexicontent_html::getToolTip(Text::_('FLEXI_ASSIGNED_TYPES', true), '<ul class="fc_plain"><li>'.implode('</li><li>', $type_names).'</li></ul>', 0, 1) . '">
							'.count($row_types).' <i class="icon-briefcase"></i>
						</button>
						<div class="fc_assignments_box fc_types">' : '';
					echo count($row_types) > 8
						? implode(', ', $row_types)
						: (count($row_types) ? '<ul class="fc_plain"><li>' . implode('</li><li>', $row_types) . '</li></ul>' : '');
					echo count($row_types) > 3 ? '</div>' : '';
				}
				?>
			</td>

			<td class="col_common_props hidden-phone hidden-tablet" data-col="props">
				<?php
				echo $row->parameters->get('display_label')
					? '<span class="icon-info" title="'.Text::_('FLEXI_FIELD_DISPLAY_LABEL').'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-info" title="'.Text::_('FLEXI_FIELD_DISPLAY_LABEL').'" style="color:lightgray; font-size: 16px;"></span>';
				echo $row->parameters->get('required')
					? '<span class="icon-lock" title="'.Text::_('FLEXI_REQUIRED').'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-lock" title="'.Text::_('FLEXI_REQUIRED').'" style="color:lightgray; font-size: 16px;"></span>';
				echo $row->parameters->get('allow_multiple')
					? '<span class="icon-items" title="'.Text::_('FLEXI_MULTIPLE').'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-items" title="'.Text::_('FLEXI_MULTIPLE').'" style="color:lightgray; font-size: 16px;"></span>';
				echo !$row->untranslatable
					? '<span class="icon-flag" title="'.Text::_('FLEXI_FIELD_TRANSLATION_DIFFERS') .'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-link" title="'.Text::_('FLEXI_FIELD_TRANSLATION_SHARED') .'" style="color:darkred; font-size: 16px;"></span>';
				?>
			</td>

			<td class="col_showin_clients hidden-phone hidden-tablet" data-col="clients">
				<?php
				$show_in_clients = FLEXIUtilities::paramToArray($row->parameters->get('show_in_clients', array('desktop', 'tablet', 'mobile')));
				echo ' ';
				echo in_array('desktop', $show_in_clients)
					? '<span class="icon-screen" title="'.Text::_('FLEXI_DESKTOP') .'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-screen" title="'.Text::_('FLEXI_DESKTOP') .'" style="color:lightgray; font-size: 16px;"></span>';
				echo in_array('tablet', $show_in_clients)
					? '<span class="icon-tablet" title="'.Text::_('FLEXI_TABLET') .'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-tablet" title="'.Text::_('FLEXI_TABLET') .'" style="color:lightgray; font-size: 16px;"></span>';
				echo in_array('mobile', $show_in_clients)
					? '<span class="icon-mobile" title="'.Text::_('FLEXI_PHONE') .'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-mobile" title="'.Text::_('FLEXI_PHONE') .'" style="color:lightgray; font-size: 16px;"></span>';
				?>
			</td>

			<td class="col_showin_views hidden-phone hidden-tablet" data-col="views">
				<?php
				$show_in_views = FLEXIUtilities::paramToArray($row->parameters->get('show_in_views', array('item', 'category', 'module', 'backend')));
				echo ' ';
				echo in_array('item', $show_in_views)
					? '<span class="icon-file" title="'.Text::_('FLEXI_ITEM') .'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-file" title="'.Text::_('FLEXI_ITEM') .'" style="color:lightgray; font-size: 16px;"></span>';
				echo in_array('category', $show_in_views)
					? '<span class="icon-menu-3" title="'.Text::_('FLEXI_CATEGORY') .'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-menu-3" title="'.Text::_('FLEXI_CATEGORY') .'" style="color:lightgray; font-size: 16px;"></span>';
				echo in_array('module', $show_in_views)
					? '<span class="icon-grid-view" title="'.Text::_('FLEXI_MODULE') .'" style="color:black; font-size: 16px;"></span>'
					: '<span class="icon-grid-view" title="'.Text::_('FLEXI_MODULE') .'" style="color:lightgray; font-size: 16px;"></span>';
				?>
			</td>	

			<td class="col_access hidden-phone hidden-tablet" data-col="access">
				<?php echo $row->canEdit
					? flexicontent_html::userlevel('access['.$row->id.']', $row->access, 'class="fcfield_selectval" onchange="return Joomla.listItemTask(\'cb'.$i.'\',\''.$ctrl.'access\')"')
					: $this->escape($row->access_level);
				?>
			</td>

			<td class="col_id center hidden-phone hidden-tablet" data-col="id">
				<?php echo $row->id; ?>
			</td>

		</tr>
		<?php
		}
		?>
	</tbody>

	</table>
	<script>window.fcTableTools && fcTableTools.init('adminListTableFC<?php echo $this->view; ?>');</script>


	<div>
		<?php echo $pagination_footer; ?>
	</div>

	<div style="margin-top: 48px;">
		<div class="fc-iblock" style="width: 140px; min-height:2em; vertical-align: top; padding: 6px;"><span class="icon-publish" style="font-size: 16px;"></span> <?php echo Text::_( 'FLEXI_PUBLISHED' ); ?></div>
		<div class="fc-iblock" style="width: 140px; min-height:2em; vertical-align: top; padding: 6px;"><span class="icon-unpublish" style="font-size: 16px;"></span> <?php echo Text::_( 'FLEXI_UNPUBLISHED' ); ?></div>
		<div class="fc-iblock" style="width: 140px; min-height:2em; vertical-align: top; padding: 6px;"><span class="icon-archive" style="font-size: 16px;"></span> <?php echo Text::_( 'FLEXI_ARCHIVED' ); ?></div>
		<div class="fc-iblock" style="width: 140px; min-height:2em; vertical-align: top; padding: 6px;"><span class="icon-trash" style="font-size: 16px;"></span>	<?php echo Text::_( 'FLEXI_TRASHED' ); ?></div>
	</div>

	<!-- This manager form fields -->
	<input type="hidden" name="propname" value="" />

	<!-- Common management form fields -->
	<input type="hidden" name="newstate" id="newstate" value="" />
	<input type="hidden" name="boxchecked" value="0" />
	<input type="hidden" name="option" value="<?php echo $this->option; ?>" />
	<input type="hidden" name="controller" value="<?php echo $this->view; ?>" />
	<input type="hidden" name="view" value="<?php echo $this->view; ?>" />
	<input type="hidden" name="task" value="" />
	<input type="hidden" id="filter_order" name="filter_order" value="<?php echo $this->lists['order']; ?>" />
	<input type="hidden" id="filter_order_Dir" name="filter_order_Dir" value="<?php echo $this->lists['order_Dir']; ?>" />
	<input type="hidden" name="fcform" value="1" />
	<?php echo HTMLHelper::_('form.token'); ?>

	<!-- fc_perf -->

	</div>  <!-- j-main-container -->
</div>  <!-- row / row-fluid-->

</form>
</div><!-- #flexicontent end -->

<?php
\Joomla\CMS\Factory::getApplication()->getDocument()->addScriptDeclaration('
	function fc_edit_fcfield_modal_load( container )
	{
		if ( FlexiForm.element(container).querySelector("iframe").contentWindow.location.href.indexOf("view=fields") != -1 )
		{
			fc_closeDialog(FlexiForm.element(container).id);
		}
	}
	function fc_edit_fcfield_modal_close()
	{
		//window.location.reload(false);
		window.location.href = \'index.php?option=com_flexicontent&view=fields\';
		document.body.innerHTML = "<div>" + Joomla.JText._("FLEXI_UPDATING_CONTENTS") + \' <img id="page_loading_img" src="components/com_flexicontent/assets/images/ajax-loader.gif"></div>\';
	}
');
