<?php
/**
 * @package FLEXIcontent
 * @copyright (C) 2009-2018 Emmanuel Danan, Georgios Papadakis, Yannick Berges
 * @author Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @license GNU/GPL v2
 */

defined( '_JEXEC' ) or die( 'Restricted access' );

// first define the template name
$tmpl = $this->tmpl;
$app  = \Joomla\CMS\Factory::getApplication();
$user = $app->getIdentity();

$btn_class = 'btn';
$tooltip_class = 'hasTooltip';

// MICRODATA 'itemtype' for ALL items in the listing (this is the fallback if the 'itemtype' in content type / item configuration are not set)
$microdata_itemtype_cat = $this->params->get( 'microdata_itemtype_cat', 'Article' );

if ($this->params->get('togglable_table_cols', 1))
{
	flexicontent_html::loadFramework('flexi-lib');
	flexicontent_html::jscode_to_showhide_table(
		'mainChooseColBox',
		'adminListTableFCcategory',
		$start_html = '',
		$end_html = '<div class="icon-arrow-up-2" title="'.\Joomla\CMS\Language\Text::_('FLEXI_HIDE').'" style="cursor: pointer;" onclick="fc_toggle_box_via_btn(\\\'mainChooseColBox\\\', document.getElementById(\\\'fc_mainChooseColBox_btn\\\'), \\\'btn-primary\\\');"><\/div>'
	);
}

// Form for (a) Text search, Field Filters, Alpha-Index, Items Total Statistics, Selectors(e.g. per page, orderby)
// If customizing via CSS rules or JS scripts is not enough, then please copy the following file here to customize the HTML too

ob_start();
file_exists(dirname(__FILE__).DS.'listings_filter_form_html.php')
    ? include(dirname(__FILE__).DS.'listings_filter_form_html.php')
    : include(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'tmpl_common'.DS.'listings_filter_form.php');
$filter_form_html = trim(ob_get_contents());
ob_end_clean();

if ( $filter_form_html )
{
	echo '
	<div class="fcclear"></div>
	<aside class="group">
		' . $filter_form_html . '
	</aside>';
}

// -- Check matching items found
if (!$this->items)
{
	// No items exist
	if ($this->getModel()->getState('limit'))
	{
		// Not creating a category view without items
		echo '
		<div class="fcclear"></div>
		<div class="noitems group">
			' . \Joomla\CMS\Language\Text::_( 'FLEXI_NO_ITEMS_FOUND' ) . '
		</div>';
	}
	return;
}

$items = & $this->items;
$count = count($items);


// routine to determine all used columns for this table
$show_title  = $this->params->get('show_title', 1);
$link_titles = $this->params->get('link_titles', 0);
$table_class = $this->params->get('table_class', 'adminlist table');

$layout = $this->params->get('clayout');
$fbypos = flexicontent_tmpl::getFieldsByPositions($layout, 'category');
$columns = array();
foreach ($items as $item)
{
	if (isset($item->positions['table']))
	{
		foreach ($fbypos['table']->fields as $f)
		{
			// Column (label) already added
			if ( !empty($columns[$f]) )
			{
				continue;
			}

			if ( isset($item->fields[$f]) )
			{
				$columns[$f] = $item->fields[$f]->label;
			}
			elseif (!empty($this->isInfinite))
			{
				$columns[$f] = '';
			}
		}
	}
}

// Calculate common data outside the item loops
$_read_more_about = \Joomla\CMS\Language\Text::_( 'FLEXI_READ_MORE_ABOUT' );
$_comments_container_params = 'class="fc_comments_count_nopad '.$tooltip_class.'" title="'.flexicontent_html::getToolTip('FLEXI_NUM_OF_COMMENTS', 'FLEXI_NUM_OF_COMMENTS_TIP', 1, 1).'"';


// Decide whether to show the edit column
$buttons_exists = false;

if ( $user->id ) :
	
	$show_editbutton = $this->params->get('show_editbutton', 1);
	foreach ($items as $item) :
	
		if ( $show_editbutton ) :
			if ($item->editbutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::editbutton( $item, $this->params ) : '') :
				$buttons_exists = true;
				$item->editbutton = '<div class="fc_edit_link_nopad btn">'.$item->editbutton.'</div>';
			endif;
			if ($item->statebutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::statebutton( $item, $this->params ) : '') :
				$buttons_exists = true;
				$item->statebutton = '<div class="fc_state_toggle_link_nopad">'.$item->statebutton.'</div>';
			endif;
		endif;
		
		if ($item->deletebutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::deletebutton( $item, $this->params ) : '') :
			$buttons_exists = true;
			$item->deletebutton = '<div class="fc_delete_link btn">'.$item->deletebutton.'</div>';
		endif;
		
		if ($item->approvalbutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::approvalbutton( $item, $this->params ) : '') :
			$buttons_exists = true;
			$item->approvalbutton = '<div class="fc_approval_request_link_nopad btn">'.$item->approvalbutton.'</div>';
		endif;
		
	endforeach;
	
endif;

// Decide whether to show the comments column
$comments_non_zero = false;
if ( $this->params->get('show_comments_count', 0) ) :
	if ( isset($this->comments) && count($this->comments) ) :
		$comments_non_zero = true;
	endif;
endif;

// Check to enable show title if not other columns were configured
if (!$show_title && !count($columns)) :
	echo '<span style="font-weight:bold; color:red;">'.\Joomla\CMS\Language\Text::_('FLEXI_TPL_NO_COLUMNS_SELECT_FORCING_DISPLAY_ITEM_TITLE').'</span>';
	$this->params->set('show_title', 1);
endif;
?>


<?php if (!defined('FLEXI_NO_SITE_ASSETS') && $this->params->get('togglable_table_cols', 1)) : ?>
	<div class="btn-group" style="margin: 2px 32px 6px -3px; display:inline-block;">
		<input type="button" id="fc_mainChooseColBox_btn" class="<?php echo $btn_class; ?>" onclick="fc_toggle_box_via_btn('mainChooseColBox', this, 'btn-primary');" value="<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TMPL_DEFAULT_COLUMNS_FE' ); ?>" />
	</div>
	<div id="mainChooseColBox" class="well well-small" style="display:none;"></div>
<?php endif; ?>

<table id="adminListTableFCcategory" class="<?php echo $table_class; ?> ">
	
	<?php if ($this->params->get('show_field_labels_row', 1) || $this->params->get('togglable_table_cols', 1)) : ?>
	<thead style="<?php echo $this->params->get('show_field_labels_row', 1) ? '' : 'display:none;' ?>">
		<tr>
		<?php if ( $buttons_exists) : ?>
			<th id="flexi_edit">

			</th>
			<?php endif; ?>
			<?php if ($comments_non_zero || $show_title || count($item->css_markups) ) : ?>
				<th id="flexi_title" class="hideOnDemandClass">
				
					<?php echo \Joomla\CMS\Language\Text::_(
						$this->params->get('customize_titlecol_header') && $this->params->get('titlecol_header_text') ?
							$this->params->get('titlecol_header_text') : ($show_title ? 'FLEXI_TITLE' : '')
						); ?>
					
				</th>
			<?php endif; ?>
			
			<?php foreach ($columns as $name => $label) : ?>
				<th id="field_<?php echo $name; ?>" class="hideOnDemandClass">
					<?php echo $label; ?>
				</th>
			<?php endforeach; ?>
		</tr>
	</thead>
	<?php endif; ?>
	
	<tbody>

	<?php foreach ($items as $i => $item) : ?>
		<?php
		$fc_item_classes = 'sectiontableentry';
		
		$markup_tags = '<span class="fc_mublock">';
		foreach($item->css_markups as $grp => $css_markups) {
			if ( empty($css_markups) )  continue;
			$fc_item_classes .= ' fc'.implode(' fc', $css_markups);
			
			$ecss_markups  = $item->ecss_markups[$grp];
			$title_markups = $item->title_markups[$grp];
			foreach($css_markups as $mui => $css_markup) {
				$markup_tags .= '<span class="fc_markup mu' . $css_markups[$mui] . $ecss_markups[$mui] .'">' .$title_markups[$mui]. '</span>';
			}
		}
		$markup_tags .= '</span>';
		
		// MICRODATA document type (itemtype) for each item
		// -- NOTE: category's microdata itemtype is fallback if the microdata itemtype of the CONTENT TYPE / ITEM are not set
		$microdata_itemtype = $item->params->get( 'microdata_itemtype') ? $item->params->get( 'microdata_itemtype') : $microdata_itemtype_cat;
		$microdata_itemtype_code = 'itemscope itemtype="http://schema.org/'.$microdata_itemtype.'"';
		?>

		<tr id="tablelist_item_<?php echo $i; ?>" class="<?php echo $fc_item_classes.' row'.($i%2 ? 1 : 0); ?>" <?php echo $microdata_itemtype_code; ?>>
		
		<?php if ( $buttons_exists) : ?>
			<td class="fc_edit_col">
				<div class="button-editor">
					<?php echo @ $item->editbutton; ?>
					<?php echo @ $item->statebutton; ?>
					<?php echo @ $item->deletebutton; ?>
					<?php echo @ $item->approvalbutton; ?>
				</div>
			</td>
			<?php endif; ?>
			<?php if ($comments_non_zero || $show_title || count($item->css_markups) ) : ?>
			<td class="fc_title_col">
			<?php if ($this->params->get('show_comments_count')) : ?>
				<?php if ( isset($this->comments[ $item->id ]->total) ) : ?>
				<div <?php echo $_comments_container_params; ?> >
					<?php echo $this->comments[ $item->id ]->total; ?>
				</div>
				<?php endif; ?>
			<?php endif; ?>
			
			<div class="fcclear fc_afterbutton"></div>
			
			<?php if ($show_title) : ?>
				<!-- BOF item title -->
				<span class="fc_item_title" itemprop="name">
				<?php if ($link_titles) : ?>
					<a href="<?php echo \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item)); ?>" itemprop="url"><?php echo htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'); ?></a>
   			<?php else : ?>
					<?php echo htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'); ?>
				<?php endif; ?>
				</span>
				<!-- EOF item title -->
			<?php endif; ?>
			
			<div class="fcclear fc_beforemarkups"></div>
			<?php echo $markup_tags; ?>
			
			</td>
		<?php endif; ?>
	
	
		<!-- BOF item fields -->
		<?php foreach ($columns as $name => $label) : ?>
			<td><?php echo isset($item->positions['table']->{$name}->display) ? $item->positions['table']->{$name}->display : ''; ?></td>
		<?php endforeach; ?>
		<!-- EOF item fields -->
				
		</tr>

	<?php endforeach; ?>
			
	</tbody>
</table>
