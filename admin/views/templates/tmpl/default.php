<?php
/**
 * @version 1.5 stable $Id: default.php 1793 2013-10-20 02:22:05Z ggppdk $
 * @package Joomla
 * @subpackage FLEXIcontent
 * @copyright (C) 2009 Emmanuel Danan - www.vistamedia.fr
 * @license GNU/GPL v2
 *
 * FLEXIcontent is a derivative work of the excellent QuickFAQ component
 * @copyright (C) 2008 Christoph Lukes
 * see www.schlu.net for more information
 *
 * FLEXIcontent is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

defined('_JEXEC') or die('Restricted access');
$canWriteTemplates = FlexicontentHelperPerm::canWriteTemplates();
$cparams  = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

$tip_class = FLEXI_J30GE ? ' hasTooltip' : ' hasTip';
$ico_class = 'btn'; //'fc-man-icon-s';
$commentimage = \Joomla\CMS\HTML\HTMLHelper::image ( 'administrator/components/com_flexicontent/assets/images/comments.png', \Joomla\CMS\Language\Text::_( 'FLEXI_COMMENT' ), ' class="fc-man-icon-s" style="vertical-align:top;" ');
$loading_msg = flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_LOADING') .' ... '. \Joomla\CMS\Language\Text::_('FLEXI_PLEASE_WAIT'), 2);

\Joomla\CMS\Language\Text::script("FLEXI_UPDATING_CONTENTS", true);
\Joomla\CMS\Factory::getApplication()->getDocument()->addScriptDeclaration('
	function fc_template_modal_close()
	{
		window.location.reload(false);
		document.body.innerHTML = "<div>" + Joomla.JText._("FLEXI_UPDATING_CONTENTS") + \' <img id="page_loading_img" src="components/com_flexicontent/assets/images/ajax-loader.gif"></div>\';
	}
');

$basetemplates = array('grid','table','faq','items-tabbed');
$ctrl_task = FLEXI_J16GE ? 'task=templates.' : 'controller=templates&task=';
$form_token = \Joomla\CMS\Session\Session::getFormToken();
$js = "
var fc_tmpls_modal;

FlexiForm.ready(function() {
	document.querySelectorAll('span.deletable-template').forEach(el => el.addEventListener('click', async function(event) {
		var answer = await FlexiForm.confirm('".\Joomla\CMS\Language\Text::_( 'FLEXI_TEMPLATE_DELETE_CONFIRM',true )."');
		if (!answer) return;
		if (el.getAttribute('aria-busy') === 'true') return;
		el.setAttribute('aria-busy', 'true');
		try {
			const response = await fetch(\"index.php?option=com_flexicontent&".$ctrl_task."remove&format=raw&dir=\" + encodeURIComponent(el.id.replace('del-','')) + \"&".$form_token."=1\", {credentials:'same-origin'});
			if (!response.ok) throw Error(response.statusText);
			await FlexiForm.insertHTML(el.parentElement, await response.text());
		} catch (error) { FlexiForm.message('error', error.message); }
		finally { el.removeAttribute('aria-busy'); }
	}));
});
";
\Joomla\CMS\Factory::getApplication()->getDocument()->addScriptDeclaration($js);

$edit_layout = htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_EDIT_LAYOUT_N_GLOBAL_PARAMETERS', true), ENT_QUOTES, 'UTF-8');
$edit_icon         = '<span class="icon-edit"></span>';
$editSingle_icon   = $edit_icon . ' <span class="icon-file"></span>';
	//\Joomla\CMS\HTML\HTMLHelper::image ( 'components/com_flexicontent/assets/images/page_single_edit.png', $edit_layout, ' style="min-width:22px;" class="'.$ico_class.' '.$tip_class.'" title="'.$edit_layout.'" ' );
$editMultiple_icon = $edit_icon . ' <span class="icon-stack"></span>';
	//\Joomla\CMS\HTML\HTMLHelper::image ( 'components/com_flexicontent/assets/images/page_multiple_edit.png', $edit_layout, ' style="min-width:22px;" class="'.$ico_class.' '.$tip_class.'" title="'.$edit_layout.'" '  );
$editLayout_icon   = $editSingle_icon;
$noEditLayout_icon = '<span class="icon-edit" title="' . \Joomla\CMS\Language\Text::_( 'FLEXI_NOEDIT_LAYOUT', true ) .'"></span>';
$copyTmpl_icon     = '<span class="icon-copy"></span>';
	//\Joomla\CMS\HTML\HTMLHelper::image ( 'administrator/components/com_flexicontent/assets/images/layout_add.png', \Joomla\CMS\Language\Text::_( 'FLEXI_DUPLICATE', true ), ' style="min-width:16px;" class="'.$ico_class.' '.$tip_class.'" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_DUPLICATE', true ).'" '  );
$delTmpl_icon      = '<span class="icon-delete"></span>';
	//\Joomla\CMS\HTML\HTMLHelper::image ( 'administrator/components/com_flexicontent/assets/images/layout_delete.png', \Joomla\CMS\Language\Text::_( 'FLEXI_REMOVE', true ), ' style="min-width:16px;" class="'.$ico_class.' '.$tip_class.'" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_REMOVE', true ).'" '  );

$document = \Joomla\CMS\Factory::getApplication()->getDocument();

/**
 * Resizable / movable / hideable columns (replaces the old column chooser), settings are stored in the browser
 */

$document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/fc_table_tools.css', array('version' => FLEXI_VHASH));
$document->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/fc_type_tabs.css', array('version' => FLEXI_VHASH));
$document->addScript(\Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/js/fc-table-tools.js', array('version' => FLEXI_VHASH));

foreach (array('FLEXI_TBL_MOVE_COL', 'FLEXI_TBL_HIDE_COL', 'FLEXI_TBL_SHOW_COL', 'FLEXI_TBL_FIT_COL', 'FLEXI_TBL_RESET_WIDTHS', 'FLEXI_TBL_RESET_COLS') as $fc_txt)
{
	\Joomla\CMS\Language\Text::script($fc_txt);
}

?>


<div id="flexicontent" class="flexicontent">

<form action="index.php" method="post" name="adminForm" id="adminForm">

<div class="<?php echo FLEXI_J40GE ? 'row' : 'row-fluid'; ?>">

<?php if (!empty( $this->sidebar) && FLEXI_J40GE == false) : ?>

	<div id="j-sidebar-container" class="span2 col-md-2">

		<?php echo str_replace('type="button"', '', $this->sidebar); ?>

	</div>
	
	<div id="j-main-container" class="span10 col-md-10">

	<?php else : ?>

		<div id="j-main-container" class="span12 col-md-12">

<?php endif;?>


<div id="outer_templates">

	<div id="fc-managers-header" class="fc-mh-items fc-mh-solo">
		<div class="fc-filter-head-box nowrap_box">
			<div class="btn-group">
				<div id="fc_mainChooseColBox_btn" class="hasTooltip btn btn-outline-dark hidden-phone" onclick="fc_toggle_box_via_btn('mainChooseColBox', this, 'btn-primary');" title="<?php echo flexicontent_html::getToolTip('FLEXI_COLUMNS', 'FLEXI_ABOUT_AUTO_HIDDEN_COLUMNS', 1, 1); ?>">
					<span class="icon-contract"></span><sup id="columnchoose_totals"></sup>
				</div>
			</div>
			<div id="mainChooseColBox" class="group-fcset fcman-abs" style="display:none;"></div>
		</div>
	</div>

	<div class="fcclear"></div>
	
	<!--
	<?php $_class = FLEXI_J30GE ? ' btn' : ' fc_button fcsimple fcsmall'; ?>
	<div class="btn-group" style="margin: 2px 32px 6px -3px; display:inline-block;">
		<input type="button" id="fc_howto_box_btn" class="<?php echo $_class; ?> btn-warning" onclick="fc_toggle_box_via_btn('howto_box', this, 'btn-primary');" value="<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_HOW_TO' ); ?>" />
	</div>
	-->
	
	<table id="adminListTableFCtemplates" class="adminlist table fcmanlist" style="width: 100% !important;">
	
	<thead>
		<tr>
			<th data-col="num"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_NUM' ); ?></th>
			<th class="left" data-col="cb">
				<input type="checkbox" name="checkall-toggle" id="checkall-toggle" value="" title="<?php echo \Joomla\CMS\Language\Text::_('JGLOBAL_CHECK_ALL'); ?>" onclick="Joomla.checkAll(this)" />
				<label for="checkall-toggle" class="green single"></label>
			</th>
			<th data-col="actions" data-col-label="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_ACTIONS'), ENT_QUOTES, 'UTF-8'); ?>"></th>
			<th class="title" style="text-align:left;" data-col="title"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TEMPLATE_NAME' ); ?></th>
			<th colspan="2" style="text-align: left" data-col="item" data-col-label="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_SINGLE_CONTENT'), ENT_QUOTES, 'UTF-8'); ?>">
				<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SINGLE_CONTENT' ); ?>
				<span class="badge text-white bg-info ms-2">ITEM Layout</span>
			</th>
			<th colspan="2" style="text-align: left" data-col="cat" data-col-label="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_CONTENT_LISTS'), ENT_QUOTES, 'UTF-8'); ?>">
				<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_CONTENT_LISTS' ); ?>
				<span class="badge text-white bg-info ms-2">CATEGORY Layout</span>
			</th>
		</tr>
	</thead>

	<tbody>
		<?php
		$k = 0;
		$i = 0;
		// Get cached texts to avoid reloading all language files
		$item_texts = flexicontent_tmpl::getLayoutTexts('items');
		$cats_texts = flexicontent_tmpl::getLayoutTexts('category');
		foreach ($this->rows as $row) :
			$copylink 	= 'index.php?option=com_flexicontent&amp;view=templates&amp;layout=duplicate&amp;tmpl=component&amp;source='. $row->name;
			$itemlink	= 'index.php?option=com_flexicontent&amp;view=template&amp;type=items&amp;folder=' . $row->name . '&amp;' . \Joomla\CMS\Session\Session::getFormToken() . '=1';
			$catlink	= 'index.php?option=com_flexicontent&amp;view=template&amp;type=category&amp;folder=' . $row->name . '&amp;' . \Joomla\CMS\Session\Session::getFormToken() . '=1';
			
			$defaulttitle_item = !empty($row->items)    ? @ $item_texts->{$row->name}->title    : '';
			$defaulttitle_cat  = !empty($row->category) ? @ $cats_texts->{$row->name}->title : '';
			
			$description_item = !empty($row->items)    ? @ $item_texts->{$row->name}->description    : '';
			$description_cat  = !empty($row->category) ? @ $cats_texts->{$row->name}->description : '';
			
			$row->id = $row->name;
			$checked	= \Joomla\CMS\HTML\HTMLHelper::_('grid.checkedout', $row, $i );
			?>
		<tr class="<?php echo "row$k"; ?>" id="<?php echo 'up-'.$row->name ?>">
			<td data-col="num">
				<?php echo $i+1; ?>
			</td>
			<td data-col="cb">
				<!--div class="adminlist-table-row"></div-->
				<?php echo \Joomla\CMS\HTML\HTMLHelper::_('grid.id', $i, $row->id); ?>
				<label for="cb<?php echo $i; ?>" class="green single"></label>
			</td>
			<td class="right" data-col="actions">
				<?php if ($canWriteTemplates) : ?>
				<?php if (!in_array($row->name, $basetemplates)) :?>
					<span class="<?php echo $this->btn_sm_class; ?> hasTooltip deletable-template" title="<?php echo \Joomla\CMS\Language\Text::_('FLEXI_REMOVE_TEMPLATE', true); ?>" id="<?php echo 'del-' . $row->name ?>">
						<?php echo $delTmpl_icon; ?>
					</span>
			 	<?php endif; ?>
				<?php /*<a class="modal" onclick="javascript:;" rel="{handler: 'iframe', size: {x: 390, y: 210}}" href="<?php echo $copylink; ?>"><?php echo $copyTmpl_icon; ?></a>*/ ?>
				<button type="button" class="<?php echo $this->btn_sm_class; ?> hasTooltip" title="<?php echo \Joomla\CMS\Language\Text::_('FLEXI_DUPLICATE_TEMPLATE', true); ?>" onclick="var url = this.getAttribute('data-href'); fc_tmpls_modal = fc_showDialog(url, 'fc_modal_popup_container', 0, 440, 300, fc_template_modal_close); return false;" data-href="<?php echo $copylink; ?>">
					<?php echo $copyTmpl_icon; ?>
				</button>
				<?php endif; ?>
			</td>
			<td data-col="title">
				<?php echo htmlspecialchars($row->name, ENT_QUOTES, 'UTF-8'); ?>
				<?php if (in_array($row->name, $basetemplates)) :?>
					<!--<span class="icon-lock"></span>-->
				<?php else: ?>
					<span class="icon-user"></span><span class="badge bg-dark text-white"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_USER').' - '.\Joomla\CMS\Language\Text::_('FLEXI_CREATED'); ?></span>
				<?php endif; ?>
			</td>
			<td data-col="item">
				<?php echo !empty($row->items)
					? '<a class="' . $this->btn_sm_class . ' hasTooltip" href="'.$itemlink.'" title="'.$edit_layout.'">'.$editSingle_icon.'</a>'
					: '<span class="' . $this->btn_sm_class . ' disabled">'.$noEditLayout_icon.'</span>'; ?>
			</td>
			<td style="text-align: left;" data-col="item">
				<?php if ($defaulttitle_item): ?>
					<span data-placement="top" class="<?php echo $tip_class; ?>" title="<?php echo flexicontent_html::getToolTip('', $description_item, 0, 1); ?>" >
						<i class="icon-info"></i>
					</span>&nbsp;
					<?php echo $defaulttitle_item; ?>
				<?php endif; ?>
			</td>
			<td data-col="cat">
				<?php echo !empty($row->category)
					? '<a class="' . $this->btn_sm_class . ' hasTooltip" href="'.$catlink.'" title="'.$edit_layout.'">'.$editMultiple_icon.'</a>'
					: '<span class="' . $this->btn_sm_class . ' disabled">'.$noEditLayout_icon.'</span>'; ?>
			</td>
			<td style="text-align: left;" data-col="cat">
				<?php if ($defaulttitle_cat): ?>
					<span data-placement="top" class="<?php echo $tip_class; ?>" title="<?php echo flexicontent_html::getToolTip('', $description_cat, 0, 1); ?>" >
						<i class="icon-info"></i>
					</span>&nbsp;
					<?php echo $defaulttitle_cat; ?>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		$k = 1 - $k;
		$i++;
		endforeach;
		?>
	</tbody>


	</table>
	<script>window.fcTableTools && fcTableTools.init('adminListTableFCtemplates');</script>

	<div class="fc-table-legend">
		<table class="admintable" style="margin: 0 auto !important;">
					<tr>
						<td>
						<?php echo '<span style="font-size: 14px;">'.$copyTmpl_icon.'</span>'; ?>
						</td>
						<td>
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_DUPLICATE_TEMPLATE' ); ?>
						</td>
						<td>
						<?php echo '<span style="font-size: 14px;">'.$edit_icon.'</span>'; ?>
						</td>
						<td>
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_EDIT_LAYOUT_N_GLOBAL_PARAMETERS' ); ?>
						</td>
					</tr>
					<tr>
						<td>
						<?php echo '<span style="font-size: 14px;">'.$delTmpl_icon.'</span>'; ?>
						</td>
						<td>
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_REMOVE_TEMPLATE' ); ?>
						</td>
						<td>
						<?php echo '<span  style="font-size: 14px;" class="disabled">'.$noEditLayout_icon.'</span>'; ?>
						</td>
						<td>
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_NOEDIT_LAYOUT' ); ?>
						</td>
					</tr>
				</table>
	</div>
</div>

<div id="howto_box" >
		<table class="adminlist table fcmanlist" >
			<tr>
				<th>Configure display of your fields <span class="badge text-white bg-dark">item</span> view and <span class="badge text-white bg-dark">multi-item</span> views</th>
			</tr>
			<tr>
				<td><span class="badge text-white bg-info">ITEM Layout</span> Select this in configuration of <span class="badge text-white bg-dark">types</span> and (optionally) in  <span class="badge text-white bg-dark">items</span></td>
			</tr>
			<tr>
				<td><span class="badge text-white bg-info">CATEGORY Layout</span> Select this in configuration of <span class="badge text-white bg-dark">categories / content lists</span> except for <b>search view</b></td>
			</tr>
		</table>
	</div>

	<div class="fcclear"></div>
	
	<!-- Common management form fields -->
	<input type="hidden" name="option" value="com_flexicontent" />
	<input type="hidden" name="controller" value="templates" />
	<input type="hidden" name="view" value="templates" />
	<input type="hidden" name="task" value="" />
	<input type="hidden" name="fcform" value="1" />
	<?php echo \Joomla\CMS\HTML\HTMLHelper::_('form.token'); ?>

	<!-- fc_perf -->

	</div>  <!-- j-main-container -->
</div>  <!-- row / row-fluid-->

</form>
</div><!-- #flexicontent end -->



