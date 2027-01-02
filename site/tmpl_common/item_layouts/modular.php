<?php
/**
 * @package FLEXIcontent
 * @copyright (C) 2009-2018 Emmanuel Danan, Georgios Papadakis, Yannick Berges
 * @author Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @license GNU/GPL v2
 */

defined( '_JEXEC' ) or die( 'Restricted access' );

use Joomla\String\StringHelper;

// first define the template name
$tmpl = $this->tmpl;
$item = $this->item;
$menu = \Joomla\CMS\Factory::getApplication()->getMenu()->getActive();

/** tooltip in front */
$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );
// Load tooltips JS
if (!defined('FLEXI_NO_SITE_ASSETS') && $cparams->get('add_tooltips', 1)) \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.popover', '.hasTooltip', array('trigger' => 'click hover'));
$useTabs = (bool) $cparams->get('load_tabber_always', 1);
if (!$useTabs)
{
	$tabMarkup = array($item->text ?? '', $item->fields['text']->display ?? '', $item->event->afterDisplayTitle ?? '',
		$item->event->beforeDisplayContent ?? '', $item->event->afterDisplayContent ?? '');
	foreach (($item->positions ?? array()) as $position => $placedFields)
	{
		if (preg_match('/^(subtitle|bottom)_tab([1-9]|1[0-2])$/D', $position))
		{
			$useTabs = true;
			break;
		}
		foreach ($placedFields as $placedField) $tabMarkup[] = $placedField->display ?? '';
	}
	foreach ($tabMarkup as $markup)
	{
		if (is_string($markup) && stripos($markup, 'fctabber') !== false)
		{
			$useTabs = true;
			break;
		}
	}
}
if (!defined('FLEXI_NO_SITE_ASSETS') && $useTabs)
{
	\Joomla\CMS\Factory::getApplication()->getDocument()->addScript(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/js/tabber-minimized.js', array('version' => FLEXI_VHASH));
	\Joomla\CMS\Factory::getApplication()->getDocument()->addStyleSheet(\Joomla\CMS\Uri\Uri::base(true).'/components/com_flexicontent/assets/css/tabber.css', array('version' => FLEXI_VHASH));
	\Joomla\CMS\Factory::getApplication()->getDocument()->addScriptDeclaration(' document.write(\'<style type="text/css">.fctabber{display:none;}<\/style>\'); ');  // temporarily hide the tabbers until javascript runs
}

// Prepend toc (Table of contents) before item's description (toc will usually float right)
// By prepend toc to description we make sure that it get's displayed at an appropriate place
if (isset($item->toc))
{
	$item->fields['text']->display = $item->toc . $item->fields['text']->display;
}


/**
 * Custom Classes for containers
 */

$box_class_subtitle1 = $this->params->get('box_class_subtitle1', 'flexi lineinfo subtitle1');
$box_class_subtitle2 = $this->params->get('box_class_subtitle2', 'flexi lineinfo subtitle2');
$box_class_subtitle3 = $this->params->get('box_class_subtitle3', 'flexi lineinfo subtitle3');

$box_class_image  = $this->params->get('box_class_image', 'flexi image');
$box_class_top    = $this->params->get('box_class_top', 'flexi infoblock');
$box_class_descr  = $this->params->get('box_class_descr', 'flexi description');
$box_class_bottom = $this->params->get('box_class_bottom', 'flexi bottomblock infoblock');


/**
 * Decide Tags for containers
 */

$page_heading_shown =
	$this->params->get( 'show_page_heading', 1 ) &&
	$this->params->get('page_heading') != $item->title &&
	$this->params->get('show_title', 1);

// Custom <h1> replaces the title (also a hidden one), a page heading then steps down to <h2>
$custom_h1 = (string) ($item->custom_h1 ?? '');

// Main container
$mainAreaTag = $page_heading_shown
	? 'section'
	: 'article';

// SEO, header level of title tag
$itemTitleHeaderLevel = ($page_heading_shown && $custom_h1 === '') ? '2' : '1';

// SEO, header level of tab title tag
$tabsHeaderLevel = $itemTitleHeaderLevel == '2'  ?  '3' : '2';

$page_classes  = 'flexicontent  ';
$page_classes .= $this->pageclass_sfx ? ' page'.$this->pageclass_sfx : '';
$page_classes .= ' fcitems fcitem'.$item->id;
$page_classes .= ' fctype'.$item->type_id;
$page_classes .= ' fcmaincat'.$item->catid;
if ($menu) $page_classes .= ' menuitem'.$menu->id;

// SEO
$microdata_itemtype = $this->params->get( 'microdata_itemtype', 'Article');
$microdata_itemtype_code = 'itemscope itemtype="http://schema.org/'.$microdata_itemtype.'"';
?>

<?php echo '<'.$mainAreaTag; ?> id="flexicontent" class="<?php echo $page_classes; ?>" <?php echo $microdata_itemtype_code; ?>>

	<?php echo ( ($mainAreaTag == 'section') ? '<header>' : ''); ?>

  <?php if ($item->event->beforeDisplayContent) : ?>
		<!-- BOF beforeDisplayContent -->
		<aside class="fc_beforeDisplayContent  ">
			<?php echo $item->event->beforeDisplayContent; ?>
		</aside>
		<!-- EOF beforeDisplayContent -->
	<?php endif; ?>

	<?php if (\Joomla\CMS\Factory::getApplication()->input->getInt('print', 0)) : ?>
		<!-- BOF Print handling -->
		<?php if ($this->params->get('print_behaviour', 'auto') == 'auto') : ?>
			<?php if (!defined('FLEXI_NO_SITE_ASSETS')) : ?><script>window.addEventListener('load', () => window.print(), {once: true});</script><?php endif; ?>
		<?php	elseif ($this->params->get('print_behaviour') == 'button') : ?>
			<input type='button' id='printBtn' name='printBtn' value='<?php echo \Joomla\CMS\Language\Text::_('Print');?>' class='btn btn-info' onclick='this.style.display="none"; window.print(); return false;'>
		<?php endif; ?>
		<!-- EOF Print handling -->

	<?php else : ?>

		<?php
		// Compatibility with the item_actions field plugin: if the field was placed in a template
		// position and already rendered the action buttons, do not render the legacy hardcoded block.
		$fc_actions_rendered_elsewhere = !empty($item->_fc_actions_buttons_rendered);
		$pdfbutton = $fc_actions_rendered_elsewhere ? '' : flexicontent_html::pdfbutton( $item, $this->params );
		$mailbutton = $fc_actions_rendered_elsewhere ? '' : flexicontent_html::mailbutton( FLEXI_ITEMVIEW, $this->params, $item->categoryslug, $item->slug, 0, $item );
		$printbutton = $fc_actions_rendered_elsewhere ? '' : flexicontent_html::printbutton( $this->print_link, $this->params );
		$editbutton = $fc_actions_rendered_elsewhere ? '' : flexicontent_html::editbutton( $item, $this->params );
		$statebutton = $fc_actions_rendered_elsewhere ? '' : flexicontent_html::statebutton( $item, $this->params );
		$deletebutton = $fc_actions_rendered_elsewhere ? '' : flexicontent_html::deletebutton( $item, $this->params );
		$approvalbutton = $fc_actions_rendered_elsewhere ? '' : flexicontent_html::approvalbutton( $item, $this->params );
		?>

		<?php if ($pdfbutton || $mailbutton || $printbutton || $editbutton || $deletebutton || $statebutton || $approvalbutton) : ?>

			<!-- BOF buttons -->
			<?php if (!defined('FLEXI_NO_SITE_ASSETS') && $this->params->get('btn_grp_dropdown')) : ?>

			<div class="buttons btn- ">
			  <button type="button" class="btn dropdown-toggle" data-toggle="dropdown">
			    <span class="<?php echo $this->params->get('btn_grp_dropdown_class', 'icon-options'); ?>"></span>
			  </button>
			  <ul class="dropdown-menu" role="menu">
			    <?php echo $pdfbutton    ? '<li>'.$pdfbutton.'</li>' : ''; ?>
			    <?php echo $mailbutton   ? '<li>'.$mailbutton.'</li>' : ''; ?>
			    <?php echo $printbutton  ? '<li>'.$printbutton.'</li>' : ''; ?>
			    <?php echo $editbutton   ? '<li>'.$editbutton.'</li>' : ''; ?>
			    <?php echo $deletebutton   ? '<li>'.$deletebutton.'</li>' : ''; ?>
			    <?php echo $approvalbutton  ? '<li>'.$approvalbutton.'</li>' : ''; ?>
			  </ul>
		    <?php echo $statebutton; ?>
			</div>

			<?php else : ?>
			<div class="buttons">
				<?php echo $pdfbutton; ?>
				<?php echo $mailbutton; ?>
				<?php echo $printbutton; ?>
				<?php echo $editbutton; ?>
				<?php echo $deletebutton; ?>
				<?php echo $statebutton; ?>
				<?php echo $approvalbutton; ?>
			</div>
			<?php endif; ?>
			<!-- EOF buttons -->

		<?php endif; ?>
	<?php endif; ?>

	<?php if ( $page_heading_shown ) : ?>
		<!-- BOF page heading -->
		<<?php echo $custom_h1 !== '' ? 'h2' : 'h1'; ?> class="componentheading">
			<?php echo $this->params->get('page_heading'); ?>
		</<?php echo $custom_h1 !== '' ? 'h2' : 'h1'; ?>>
		<!-- EOF page heading -->
	<?php endif; ?>

	<?php echo ( ($mainAreaTag == 'section') ? '</header>' : ''); ?>

	<?php echo ( ($mainAreaTag == 'section') ? '<article>' : ''); ?>

	<?php
		$header_shown =
			$this->params->get('show_title', 1) || $custom_h1 !== '' || $item->event->afterDisplayTitle ||
			isset($item->positions['subtitle1']) || isset($item->positions['subtitle2']) || isset($item->positions['subtitle3']);
	?>

	<?php if ( $header_shown ) : ?>
	<header class=" ">
	<?php endif; ?>

	<?php if ($this->params->get('show_title', 1) || $custom_h1 !== '') : ?>
		<!-- BOF item title -->
		<?php echo '<h'.$itemTitleHeaderLevel; ?> class="contentheading">
			<span class="fc_item_title" itemprop="name">
			<?php
				$heading = ( StringHelper::strlen($item->title) > (int) $this->params->get('title_cut_text',200) ) ?
					StringHelper::substr($item->title, 0, (int) $this->params->get('title_cut_text',200)) . ' ...'  :  $item->title;
				// The custom heading is already safe HTML
				echo $custom_h1 !== '' ? $custom_h1 : htmlspecialchars((string) $heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			?>
			</span>
		<?php echo '</h'.$itemTitleHeaderLevel; ?>>
		<!-- EOF item title -->
	<?php endif; ?>


  <?php if ($item->event->afterDisplayTitle) : ?>
		<!-- BOF afterDisplayTitle -->
		<div class="fc_afterDisplayTitle  ">
			<?php echo $item->event->afterDisplayTitle; ?>
		</div>
		<!-- EOF afterDisplayTitle -->
	<?php endif; ?>


	<?php if (isset($item->positions['subtitle1'])) : ?>
		<!-- BOF subtitle1 block -->
		<div class="<?php echo $box_class_subtitle1; ?>">
			<?php foreach ($item->positions['subtitle1'] as $field) : ?>
			<div class="flexi element field_<?php echo $field->name; ?>">
				<?php if ($field->label) : ?>
				<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
				<?php endif; ?>
				<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
			</div>
			<?php endforeach; ?>
		</div>
		<!-- EOF subtitle1 block -->
	<?php endif; ?>


	<?php if (isset($item->positions['subtitle2'])) : ?>
		<!-- BOF subtitle2 block -->
		<div class="<?php echo $box_class_subtitle2; ?>">
			<?php foreach ($item->positions['subtitle2'] as $field) : ?>
			<div class="flexi element field_<?php echo $field->name; ?>">
				<?php if ($field->label) : ?>
				<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
				<?php endif; ?>
				<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
			</div>
			<?php endforeach; ?>
		</div>
		<!-- EOF subtitle2 block -->
	<?php endif; ?>


	<?php if (isset($item->positions['subtitle3'])) : ?>
		<!-- BOF subtitle3 block -->
		<div class="<?php echo $box_class_subtitle3; ?>">
			<?php foreach ($item->positions['subtitle3'] as $field) : ?>
			<div class="flexi element field_<?php echo $field->name; ?>">
				<?php if ($field->label) : ?>
				<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
				<?php endif; ?>
				<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
			</div>
			<?php endforeach; ?>
		</div>
		<!-- EOF subtitle3 block -->
	<?php endif; ?>

	<?php if ( $header_shown ) : ?>
	</header>
	<?php endif; ?>


	<div class="fcclear"></div>

	<?php
		// Find if at least one tabbed position is used
		$tabcount = 12; $createtabs = false;
		for ($tc=1; $tc<=$tabcount; $tc++) {
			$createtabs = @$createtabs ||  isset($item->positions['subtitle_tab'.$tc]);
		}
	?>

	<?php if ($createtabs) :?>
	<section>
		<!-- tabber start -->
		<div id="fc_subtitle_tabset" class="fctabber  ">

		<?php for ($tc=1; $tc<=$tabcount; $tc++) : ?>
			<?php
			$tabpos_name  = 'subtitle_tab'.$tc;
			$tabpos_label = \Joomla\CMS\Language\Text::_($this->params->get('subtitle_tab'.$tc.'_label', $tabpos_name));
			$box_class    = $this->params->get('box_class_subtitle_tab'.$tc, 'flexi lineinfo');
			$tab_id = 'fc_'.$tabpos_name;
			?>

			<?php if (isset($item->positions[$tabpos_name])): ?>
			<!-- tab start -->
			<div id="<?php echo $tab_id; ?>" class="tabbertab">
				<h3 class="tabberheading"><?php echo $tabpos_label; ?></h3><!-- tab title -->
				<div class="<?php echo $box_class; ?>">
					<?php foreach ($item->positions[$tabpos_name] as $field) : ?>
					<div class="flexi element field_<?php echo $field->name; ?>">
						<?php if ($field->label) : ?>
						<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
						<?php endif; ?>
						<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
					</div>
					<?php endforeach; ?>
				</div>
			</div>
			<!-- tab end -->

			<?php endif; ?>

		<?php endfor; ?>

		</div>
		<!-- tabber end -->
	<section>
	<?php endif; ?>


	<div class="fcclear"></div>


	<?php if ((isset($item->positions['image'])) || (isset($item->positions['top']))) : ?>
		<?php
			$top_col_width = $this->params->get('top_col_width', '30%');
			$top_col_gap   = $this->params->get('top_col_gap', '2rem');
			$topblock_flex_style = 'display:flex; flex-wrap:nowrap; gap:' . htmlspecialchars($top_col_gap) . ';';
		?>
		<!-- BOF image/top  -->
		<div class="flexi topblock" style="<?php echo $topblock_flex_style; ?>">

          <?php if (isset($item->positions['image'])) : ?>
		<!-- BOF image block -->
		<div class="<?php echo $box_class_image; ?>" style="flex:1; min-width:0;">
			<?php foreach ($item->positions['image'] as $field) : ?>
			<div class="flexi element field_<?php echo $field->name; ?>">
				<?php if ($field->label) : ?>
				<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
				<?php endif; ?>
				<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
			</div>
			<?php endforeach; ?>
		</div>
		<!-- EOF image block -->
	<?php endif; ?>

			<?php if (isset($item->positions['top'])) : ?>
				<!-- BOF top block -->
				<?php
					$top_cols = $this->params->get('top_cols', 'two');
					$topblock_top_style = 'flex:0 0 ' . htmlspecialchars($top_col_width) . '; min-width:0;';
				?>
				<div class="<?php echo $box_class_top; ?> <?php echo $top_cols; ?>cols" style="<?php echo $topblock_top_style; ?>">
					<ul class="flexi ">
						<?php foreach ($item->positions['top'] as $field) : ?>
						<li class="flexi lvbox <?php echo 'field_' . $field->name; ?>">
							<div>
								<?php if ($field->label) : ?>
								<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
								<?php endif; ?>
								<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
							</div>
						</li>
						<?php endforeach; ?>
					</ul>
				</div>
				<!-- EOF top block -->
			<?php endif; ?>

		</div>
		<?php if (!defined('FLEXI_NO_SITE_ASSETS')) : ?><style>#flexicontent .flexi.topblock{overflow:hidden;width:100%;margin-bottom:10px}#flexicontent .topblock .flexi.image{display:flex;flex-direction:column}@media(max-width:768px){#flexicontent .flexi.topblock{flex-direction:column !important}#flexicontent .flexi.topblock > *{flex:1 1 100% !important}}</style><?php endif; ?>
		<!-- EOF image/top  -->
	<?php endif; ?>


	<div class="fcclear"></div>


	<?php if (isset($item->positions['description'])) : ?>
		<!-- BOF description -->
		<div class="<?php echo $box_class_descr; ?>">
			<?php foreach ($item->positions['description'] as $field) : ?>
				<?php if ($field->label) : ?>
			<div class="desc-title label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></div>
				<?php endif; ?>
			<div class="desc-content field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
			<?php endforeach; ?>
		</div>
		<!-- EOF description -->
	<?php endif; ?>


	<div class="fcclear"></div>


	<?php
		// Find if at least one tabbed position is used
		$tabcount = 12; $createtabs = false;
		for ($tc=1; $tc<=$tabcount; $tc++) {
			$createtabs = @$createtabs ||  isset($item->positions['bottom_tab'.$tc]);
		}
	?>

	<?php if ($createtabs) :?>
	<section>
		<!-- tabber start -->
		<div id="fc_bottom_tabset" class="fctabber  ">

		<?php for ($tc=1; $tc<=$tabcount; $tc++) : ?>
			<?php
			$tabpos_name  = 'bottom_tab'.$tc;
			$tabpos_label = \Joomla\CMS\Language\Text::_($this->params->get('bottom_tab'.$tc.'_label', $tabpos_name));
			$box_class    = $this->params->get('box_class_bottom_tab'.$tc, 'flexi lineinfo');
			$tab_id = 'fc_'.$tabpos_name;
			?>

			<?php if (isset($item->positions[$tabpos_name])): ?>
			<!-- tab start -->
			<div id="<?php echo $tab_id; ?>" class="tabbertab">
				<h3 class="tabberheading"><?php echo $tabpos_label; ?></h3><!-- tab title -->
				<div class="<?php echo $box_class; ?>">
					<?php foreach ($item->positions[$tabpos_name] as $field) : ?>
					<div class="flexi element field_<?php echo $field->name; ?>">
						<?php if ($field->label) : ?>
						<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
						<?php endif; ?>
						<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
					</div>
					<?php endforeach; ?>
				</div>
			</div>
			<!-- tab end -->
			<?php endif; ?>

		<?php endfor; ?>

		</div>
		<!-- tabber end -->
	</section>
	<?php endif; ?>


	<div class="fcclear"></div>


	<?php
		$footer_shown =
			isset($item->positions['bottom']) || $item->event->afterDisplayContent;
	?>

	<?php if ( $footer_shown ) : ?>
	<footer class="bottomblock">
	<?php endif; ?>

	<?php if (isset($item->positions['bottom'])) : ?>
		<!-- BOF bottom block -->
		<?php
			$bottom_cols = $this->params->get('bottom_cols', 'two');
			$span_class = $bottom_cols == 'one' ? 'span12' : 'span6'; // bootstrap span
		?>
		<div class="<?php echo $box_class_bottom; ?> <?php echo $bottom_cols; ?>cols  ">
			<ul class="flexi ">
				<?php foreach ($item->positions['bottom'] as $field) : ?>
				<li class="flexi lvbox <?php echo 'field_' . $field->name . ' ' . $span_class; ?>">
					<div>
						<?php if ($field->label) : ?>
						<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
						<?php endif; ?>
						<div class="flexi value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
					</div>
				</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<!-- EOF bottom block -->
	<?php endif; ?>




	<?php if ($item->event->afterDisplayContent) : ?>
		<!-- BOF afterDisplayContent -->
		<aside class="fc_afterDisplayContent  ">
			<?php echo $item->event->afterDisplayContent; ?>
		</aside>
		<!-- EOF afterDisplayContent -->
	<?php endif; ?>

	<?php if ( $footer_shown) : ?>
	</footer>
	<?php endif; ?>

	<?php
	/**
	 * Reviews list of the 'voting' field, used when the field parameter 'Reviews list placement' is set to 'Inline',
	 * the stars and the reviews button are displayed where the field was placed, and the list is displayed here
	 * (the 'voting' field must be in a field position or in the 'renderonly' position of the template)
	 */
	if (!empty($item->fields['voting']->display_reviews)) : ?>
		<!-- BOF reviews list -->
		<section class="fc_reviews_list">
			<?php echo $item->fields['voting']->display_reviews; ?>
		</section>
		<!-- EOF reviews list -->
	<?php endif; ?>

	<?php
	/**
	 * Lists of the 'discussion' fields (comments / questions), used when the field parameter 'Placement' is set to
	 * 'Counter + template': the counter is displayed where the field was placed, and the list is displayed here
	 */
	foreach ($item->fields ?? array() as $_dc_field) :
		if ($_dc_field->field_type === 'discussion' && !empty($_dc_field->display_list)) : ?>
		<!-- BOF discussion list -->
		<section class="fc_discussion_list">
			<?php echo $_dc_field->display_list; ?>
		</section>
		<!-- EOF discussion list -->
	<?php endif;
	endforeach; ?>

	<?php echo $mainAreaTag == 'section' ? '</article>' : ''; ?>

	<?php if ($this->params->get('comments') && !\Joomla\CMS\Factory::getApplication()->input->getInt('print', 0)) : ?>
		<!-- BOF comments -->
		<section class="comments  ">
		<?php
			if ($this->params->get('comments') == 1) :
				if (file_exists(JPATH_SITE.DS.'components'.DS.'com_jcomments'.DS.'jcomments.php')) :
					require_once(JPATH_SITE.DS.'components'.DS.'com_jcomments'.DS.'jcomments.php');
					echo JComments::showComments($item->id, 'com_flexicontent', $this->escape($item->title));
				endif;
			endif;

			if ($this->params->get('comments') == 2) :
				if (file_exists(JPATH_SITE.DS.'plugins'.DS.'content'.DS.'jom_comment_bot.php')) :
					require_once(JPATH_SITE.DS.'plugins'.DS.'content'.DS.'jom_comment_bot.php');
					echo jomcomment($item->id, 'com_flexicontent');
				endif;
			endif;
		?>
		</section>
		<!-- EOF comments -->
	<?php endif; ?>

<?php echo '</'.$mainAreaTag.'>'; ?>
