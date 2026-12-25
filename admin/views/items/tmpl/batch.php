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

$isQuicktranslateSingle = $this->task === 'quicktranslate';
$isQuicktranslateAll = $this->task === 'quicktranslateall';
$isQuicktranslateMode = $isQuicktranslateSingle || $isQuicktranslateAll;


$state_names = array(
	 1  => \Joomla\CMS\Language\Text::_('FLEXI_PUBLISHED'),
	-5  => \Joomla\CMS\Language\Text::_('FLEXI_IN_PROGRESS'),
	 0  => \Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISHED'),
	-3  => \Joomla\CMS\Language\Text::_('FLEXI_PENDING'),
	-4  => \Joomla\CMS\Language\Text::_('FLEXI_TO_WRITE'),
	 2  => \Joomla\CMS\Language\Text::_('FLEXI_ARCHIVED'),
	-2  => \Joomla\CMS\Language\Text::_('FLEXI_TRASHED'),
	'u' => \Joomla\CMS\Language\Text::_('FLEXI_UNKNOWN'),
);
$state_icons = array(
	 1  => 'icon-publish',
	-5  => 'icon-checkmark-2',
	 0  => 'icon-unpublish',
	-3  => 'icon-question',
	-4  => 'icon-pencil-2',
	 2  => 'icon-archive',
	-2  => 'icon-trash',
	'u' => 'icon-question-2',
);


/**
 * Warn about associations not enabled
 */
if ($this->behaviour === 'translate' && !flexicontent_db::useAssociations())
{
	\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_LANGUAGE_ASSOCS_IS_OFF_ENABLE_HERE'));
}

$all_langs = FLEXIUtilities::getlanguageslist(true, $_add_all = true);
$langs_indexed = array();
foreach($all_langs as $lang)
{
	$langs_indexed[$lang->code] = $lang;
}


/**
 * Handle special translate of 'quicktranslate' to multiple languages (add multiple associations)
 */
if ($isQuicktranslateMode)
{
	// Helper
	require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/html/fc_service_registry.php';
	flexicontent_register_html_helpers(JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/html');
	$hlpname  = 'fcitems';
}

if ($isQuicktranslateSingle)
{
	// \Joomla\CMS\Table\Table
	$__tblType = $type = 'flexicontent_items';
	$__tblPrefix = $prefix = '';
	$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
	if ($__tblPrefix === 'TagsTable') {
		$record = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
	} elseif ($__tblPrefix === 'JTable') {
		$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
		$record = new $__tblClass($__tblDb);
	} else {
		$__tblClass = $__tblPrefix . ucfirst($__tblType);
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
		$record = new $__tblClass($__tblDb);
	}
	$__tblType = $type = 'flexicontent_categories';
	$__tblPrefix = $prefix = '';
	$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
	if ($__tblPrefix === 'TagsTable') {
		$catRec = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
	} elseif ($__tblPrefix === 'JTable') {
		$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
		$catRec = new $__tblClass($__tblDb);
	} else {
		$__tblClass = $__tblPrefix . ucfirst($__tblType);
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
		$catRec = new $__tblClass($__tblDb);
	}

	$assoc_items_arr = array();
	$assoc_cats_arr  = array();

	// Currently 'quicktranslate' is implemented for 1 row only
	if (count($this->rows) > 1)
	{
		echo '<div class="alert alert-info">Please select only 1 row</div>';
		return;
	}
	else
	{
		$row = reset($this->rows);

		$rowcat_isALL = $row->catid === '*';

		/**
		 * Actually we have only 1 row inside $this->rows, but we do a loop
		 * in case we allow this layout to support multiple row in the future
		 */
		$total = 0;
		foreach($this->rows as $row)
		{
			if ($row->language === '*')
			{
				echo '<div class="alert alert-info">Item: "' . $row->title. '"  has language \'ALL\'. It cannot be associated to other languages</div>';
			}
			$total++;

			// Existing associations of the item
			$associations = \Joomla\CMS\Language\Associations::getAssociations('com_content', '#__content', 'com_content.item', $row->id);
			foreach ($associations as $tag => $association)
			{
				if ($record->load((int) $association->id))
				{
					$assoc_items_arr[$row->id][$tag] = clone($record);
				}
			}

			// Existing associations of the item's category
			if ($catRec->load((int) $row->catid) && $catRec->language !== '*')
			{
				$cat_associations = \Joomla\CMS\Language\Associations::getAssociations('com_content', '#__categories', 'com_categories.item', $row->catid, 'id', 'alias', '');
				foreach ($cat_associations as $tag => $cat_association)
				{
					if ($catRec->load((int) $cat_association->id))
					{
						$assoc_cats_arr[$row->catid][$tag] = clone($catRec);
					}
				}
			}
			else
			{
				$row->hasCatAll = 1;
			}
		}

		// Nothing to do
		if (!$total) return;
	}
}


// We will have either 3 or 2 columns ...
$box_span_classes = !$isQuicktranslateAll && (!$isQuicktranslateMode || count($this->rows) === 1)
	? 'span6 col-6 '
	: 'span4 col-4 ';
?>

<style>
body .form-horizontal .control-group {
  margin-bottom: 0px;
}
#flexicontent .select2-container, .select2-container {
  height: 1.55rem;
  line-height: 1.55rem;
}
.select2-container .select2-choice {
  min-height: 1.55rem !important;
  line-height: 1.55rem !important;
}
#flexicontent .choices, .choices {
  height: 1.55rem;
  line-height: 1.55rem;
}
.choices .choices__inner {
  min-height: 1.55rem !important;
  line-height: 1.55rem !important;
}
/* Multi-selects (tags, secondary categories): grow with the number of selected values instead of clipping them */
#flexicontent .choices[data-type*="select-multiple"], .choices[data-type*="select-multiple"] {
  height: auto !important;
  line-height: normal;
}
</style>


<?php
$submit_cids = array();
ob_start(); ?>
<?php if ($this->task === 'quicktranslate'): ?>

			<table class="adminlist table fcmanlist" style="margin-top: 0px; color: black; font-weight: bold">
				<thead>
					<tr>
						<th></th>
						<th><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_LANGUAGE' ); ?></th>
						<th><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TITLE' ); ?></th>
						<th><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_CATEGORY' ); ?></th>
					</tr>
				</thead>
				<tbody>

				<?php
				foreach ($this->rows as $row) :
					if (in_array($row->id, $this->cid)) :
						foreach ($row->catids as $catid) :
							if ($catid == $row->catid) :
								$submit_cids[] = '<input type="hidden" name="cid[]" value="' . $row->id . '" />';
								$maincat = $this->itemCats[$catid]->title; ?>
								<tr>
									<td><?php echo '<span title="' . $state_names[$row->state] . '" class="' . $state_icons[$row->state] . '"></span>'; ?></td>
									<td><?php echo $langs_indexed[$row->language]->name; ?></td>
									<td><?php echo $row->title; ?> <!-- cid[] <?php echo $row->id; ?> --></td>
									<td><?php echo $maincat; ?></td>
								</tr>
								<?php
							endif;
						endforeach;
					endif;
				endforeach;
				?>

				</tbody>
			</table>

<?php else: ?>

			<table class="adminlist table fcmanlist" style="margin-top: 0px;">
				<thead>
					<tr>
						<th><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TITLE' ); ?></th>
						<th><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_CATEGORY' ); ?></th>
						<th><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_LANGUAGE' ); ?></th>
					</tr>
				</thead>
				<tbody>

				<?php
				foreach ($this->rows as $row) :
					if (in_array($row->id, $this->cid)) :
						foreach ($row->catids as $catid) :
							if ($catid == $row->catid) :
								$submit_cids[] = '<input type="hidden" name="cid[]" value="' . $row->id . '" />';
								$maincat = $this->itemCats[$catid]->title; ?>
								<tr>
									<td><?php echo $row->title; ?> <!-- cid[] <?php echo $row->id; ?> --></td>
									<td><?php echo $maincat; ?></td>
									<td><?php echo $langs_indexed[$row->language]->name; ?></td>
								</tr>
								<?php
							endif;
						endforeach;
					endif;
				endforeach;
				?>

				</tbody>
			</table>

<?php endif; ?>
<?php $items_info_html = ob_get_clean(); ?>




<div id="flexicontent" class="flexicontent">
<form action="index.php" method="post"  name="adminForm" id="adminForm" class="form-validate form-horizontal">


<?php if ($isQuicktranslateMode): ?>
	<?php if ($isQuicktranslateAll) : /* A row with the columns of the boxes below it: button, engine, advanced options */ ?>
	<div class="container-fluid row fc-translate-top" style="padding: 0px !important; margin: 0px 0px 16px 0px !important; max-width: 1200px; align-items: center;">
	<div class="<?php echo $box_span_classes; ?> full_width_980">
	<?php endif; ?>

	<input type="submit" id="fc_add_translations_btn" value="<?php echo \Joomla\CMS\Language\Text::_('FLEXI_ADD_TRANSLATIONS') ?>" class="btn btn-success" onclick="this.form.task.value='batchprocess';" />

	<?php if ($isQuicktranslateAll) : ?>
	</div>

	<div class="<?php echo $box_span_classes; ?> full_width_980" id="fc_translate_engine_box">
		<div class="form-check form-switch" style="margin-bottom: 8px;">
			<input type="checkbox" class="form-check-input" role="switch" id="fc_translate_on" checked="checked" />
			<label class="form-check-label" for="fc_translate_on"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_ON'); ?></label>
		</div>
		<p class="text-muted" id="fc_translate_off_note" style="display: none; margin: 0 0 8px 0;"><small><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_OFF_NOTE'); ?></small></p>

		<div id="fc_translate_engine_choice">
		<?php if ($this->translate_problem) : ?>

		<div class="alert alert-warning" style="margin: 0;"><?php echo htmlspecialchars($this->translate_problem, ENT_QUOTES, 'UTF-8'); ?></div>

		<?php elseif (count($this->translate_engines) > 1) : ?>

		<label for="translate_engine" style="font-weight: bold;"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_TRANSLATION_ENGINE'); ?></label>
		<select name="translate_engine" id="translate_engine" class="form-select" style="max-width: 320px;">
			<?php foreach ($this->translate_engines as $engine_name => $engine_label) : ?>
			<option value="<?php echo $engine_name; ?>"><?php echo htmlspecialchars($engine_label, ENT_QUOTES, 'UTF-8'); ?></option>
			<?php endforeach; ?>
		</select>

		<?php else : ?>

		<div style="font-weight: bold;"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_TRANSLATION_ENGINE'); ?></div>
		<?php foreach ($this->translate_engines as $engine_name => $engine_label) : ?>
		<div><?php echo htmlspecialchars($engine_label, ENT_QUOTES, 'UTF-8'); ?></div>
		<input type="hidden" name="translate_engine" value="<?php echo $engine_name; ?>" />
		<?php endforeach; ?>

		<?php endif; ?>

		<?php /* Shown and sent for the chosen service only, the first one is chosen at first */ ?>
		<?php foreach ($this->translate_models as $engine_name => $models) : ?>
		<?php $chosen = $engine_name === key($this->translate_engines); ?>
		<div class="fc-translate-model" data-engine="<?php echo $engine_name; ?>" style="margin-top: 8px;<?php echo $chosen ? '' : ' display: none;'; ?>">
			<label for="translate_model_<?php echo $engine_name; ?>" style="font-weight: bold;"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_MODEL'); ?></label>
			<select name="translate_model" id="translate_model_<?php echo $engine_name; ?>" class="form-select" style="max-width: 320px;"<?php echo $chosen ? '' : ' disabled="disabled"'; ?>>
				<?php foreach ($models as $model) : ?>
				<option value="<?php echo htmlspecialchars($model, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($model, ENT_QUOTES, 'UTF-8'); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<?php endforeach; ?>

		<?php if ($this->translate_rotation) : ?>
		<div class="text-muted" id="fc_translate_rotation_note" data-engines="<?php echo implode(',', $this->translate_rotation); ?>" style="margin-top: 6px;<?php echo in_array(key($this->translate_engines), $this->translate_rotation, true) ? '' : ' display: none;'; ?>"><small><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_ROTATION_NOTE'); ?></small></div>
		<?php endif; ?>

		<div class="text-muted" id="fc_translate_usage" style="margin-top: 6px; white-space: pre-line; font-size: .875em;" aria-live="polite"></div>
		</div>
	</div>

	<div class="<?php echo $box_span_classes; ?> full_width_980">
	<?php else : ?>
	<div class="fcclear"></div>
	<?php endif; ?>

	<div class="toggle_all_values_buttons_box" style="display: inline-block; float: right;">
		<button type="button" id="advanced_ops_hide_vals_btn" class="btn fc-hide-vals-btn" style="display:none;"
		 onclick="fc_toggle_box_via_btn(document.getElementById('advanced_ops_box'), this, '', this.nextElementSibling, 0); return false;"
		 title="<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_ADVANCED_OPTIONS' ); ?> <?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_HIDE' ); ?>"
		>
			<i class="icon-uparrow"></i> <i class="icon-cog"></i>
		</button>
		<button type="button" id="advanced_ops_show_vals_btn" class="btn btn-success fc-show-vals-btn"
		 onclick="fc_toggle_box_via_btn(document.getElementById('advanced_ops_box'), this, '', this.previousElementSibling, 1); return false;"
		 title="<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_ADVANCED_OPTIONS' ); ?> <?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SHOW' ); ?>"
		>
			<i class="icon-downarrow"></i> <i class="icon-cog"></i>
		</button>
	</div>

	<?php if ($isQuicktranslateAll) : ?>
	</div>
	</div>
	<?php endif; ?>
<?php endif; ?>


<div class="container-fluid row" style="padding: 0px !important; margin: 0px !important; max-width: 1200px;">



<?php if ($isQuicktranslateSingle):?>

	<div class="<?php echo $box_span_classes; ?> full_width_980" style="margin-bottom: 16px !important;">
		<fieldset>

			<?php
				global $globalcats;

				foreach($this->rows as $row):
					$assoc_items = isset($assoc_items_arr[$row->id]) ? $assoc_items_arr[$row->id] : array();
					$assoc_cats  = isset($assoc_cats_arr[$row->catid]) ? $assoc_cats_arr[$row->catid] : array();
					$catLangAll  = $globalcats[$row->catid]->language === '*';
					$i = 1;
			?>
					<table class="adminlist table fcmanlist">
						<thead>
							<tr>
								<th class="col_cb left">
									<div class="group-fcset">
										<input type="checkbox" name="checkall-toggle" id="checkall-toggle" value="" title="<?php echo \Joomla\CMS\Language\Text::_('JGLOBAL_CHECK_ALL'); ?>" onclick="Joomla.checkAll(this)" />
										<label for="checkall-toggle" class="green single"></label>
									</div>
								</th>
								<th><?php echo \Joomla\CMS\Language\Text::_('FLEXI_LANGUAGE'); ?></th>
								<th><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM'); ?></th>
								<th class="center">&nbsp;&nbsp; <?php echo '<span class="icon-flag"></span>'; ?></th>
								<th><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_CATEGORY' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($all_langs as $lang): ?>
							<?php
								if ($lang->code === '*') continue;
								$is_current = $row->language === $lang->code;
								$item = $is_current
									? $row
									: (isset($assoc_items[$lang->code]) ? $assoc_items[$lang->code] : false);
								$cat  = $item ? $globalcats[$item->catid]
									:	(isset($assoc_cats[$lang->code])
										? $assoc_cats[$lang->code]
										: ($catLangAll ? $globalcats[$row->catid] : false)
										);
							$td_css = $is_current ? ' class="text-white bg-dark _ALIGN_" ' : ' class="text-dark _ALIGN_" ';
							?>
							<tr>
								<td <?php echo $td_css; ?>>
								<?php if ($cat)
								{
									echo $item
										? '<span title="' . $state_names[$item->state] . '" class="' . $state_icons[$item->state] . '"></span>'
										: \Joomla\CMS\HTML\HTMLHelper::_($hlpname . '.grid_id', $i++, $lang->code, $_checkedOut = false, $_name = 'languages');
								} ?>
								</td>
								<td <?php echo str_replace('_ALIGN_', '', $td_css); ?>><?php echo $lang->name; ?></td>
								<td <?php echo str_replace('_ALIGN_', '', $td_css); ?>><?php echo $item ? $item->title : '-'; ?></td>
								<td <?php echo str_replace('_ALIGN_', 'center', $td_css); ?>><?php echo $cat ? ($cat->language !== '*' ? $cat->language : \Joomla\CMS\Language\Text::_('FLEXI_ALL')) : '-'; ?></td>
								<td <?php echo str_replace('_ALIGN_', '', $td_css); ?>><?php echo $cat ? $cat->title : '<small class="text-muted">'. \Joomla\CMS\Language\Text::_('FLEXI_NO_ASSOCIATED_CATEGORY') . '</small>'; ?></td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

				<?php endforeach; ?>

		</fieldset>
	</div>

	<?php elseif ($isQuicktranslateAll): ?>

	<div class="<?php echo $box_span_classes; ?> full_width_980" style="margin-bottom: 16px !important;">
		<fieldset>
			<legend><?php echo \Joomla\CMS\Language\Text::_('FLEXI_LANGUAGES'); ?></legend>

			<table class="adminlist table fcmanlist" style="margin-top: 0px;">
				<thead>
					<tr>
						<th class="col_cb left">
							<div class="group-fcset">
								<input type="checkbox" name="checkall-toggle" id="checkall-toggle" value="" title="<?php echo \Joomla\CMS\Language\Text::_('JGLOBAL_CHECK_ALL'); ?>" onclick="Joomla.checkAll(this)" />
								<label for="checkall-toggle" class="green single"></label>
							</div>
						</th>
						<th><?php echo \Joomla\CMS\Language\Text::_('FLEXI_LANGUAGE'); ?></th>
						<th><?php echo \Joomla\CMS\Language\Text::_('FLEXI_CODE'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php $i = 1; ?>
					<?php foreach ($all_langs as $lang): ?>
						<?php if ($lang->code === '*') continue; ?>
						<tr>
							<td>
								<?php echo \Joomla\CMS\HTML\HTMLHelper::_($hlpname . '.grid_id', $i++, $lang->code, $_checkedOut = false, $_name = 'languages'); ?>
							</td>
							<td><?php echo $lang->name; ?></td>
							<td><?php echo $lang->code; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</fieldset>
	</div>

	<?php endif; ?>


	<?php if ($isQuicktranslateAll): ?>

	<div class="<?php echo $box_span_classes; ?> full_width_980" style="margin-bottom: 16px !important;">
		<fieldset id="fc_translate_box">
			<legend><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_WHAT'); ?></legend>

			<?php /* Sent also when the translation is turned off: existing translations are skipped then too */ ?>
			<input type="hidden" name="fc_translation" value="1" />

			<div class="fc-translate-choices">

			<?php foreach (array('title' => 'FLEXI_TITLE', 'description' => 'FLEXI_DESCRIPTION', 'seo' => 'FLEXI_ITEM_TRANSLATE_SEO', 'alias' => 'FLEXI_ITEM_TRANSLATE_ALIAS') as $part => $label) : ?>
			<label class="fc-translate-choice">
				<input type="checkbox" name="translate_parts[]" value="<?php echo $part; ?>" />
				<?php echo \Joomla\CMS\Language\Text::_($label); ?>
			</label>
			<?php endforeach; ?>

			<?php if ($this->translate_fields) : ?>
			<div class="fc-translate-fields-title"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_FIELDS'); ?></div>
			<?php foreach ($this->translate_fields as $translate_field) : ?>
			<label class="fc-translate-choice">
				<input type="checkbox" name="translate_fields[]" value="<?php echo (int) $translate_field->id; ?>" />
				<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_($translate_field->label), ENT_QUOTES, 'UTF-8'); ?>
				<small class="text-muted"><?php echo htmlspecialchars($translate_field->name, ENT_QUOTES, 'UTF-8'); ?></small>
			</label>
			<?php endforeach; ?>
			<?php endif; ?>
			</div>

			<div class="form-check form-switch fc-translate-remember">
				<input type="checkbox" class="form-check-input" role="switch" id="fc_translate_remember" />
				<label class="form-check-label" for="fc_translate_remember"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_REMEMBER'); ?></label>
			</div>

			<p class="text-muted"><small><?php echo \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_NOTE'); ?></small></p>
		</fieldset>
	</div>

	<style>
	#fc_translate_box .fc-translate-choice { display: block; margin: 0 0 6px 0; cursor: pointer; }
	#fc_translate_box .fc-translate-choice input { margin-inline-end: 8px; }
	#fc_translate_box .fc-translate-fields-title { margin: 14px 0 8px 0; font-weight: bold; }
	#fc_translate_box .fc-translate-remember { margin: 16px 0 10px 0; border-top: 1px solid #d5dce6; padding-top: 12px; }
	#fc_translate_engine_choice.fc-translate-off, #fc_translate_box.fc-translate-off legend, #fc_translate_box.fc-translate-off .fc-translate-choices { opacity: .45; }
	#fc_translate_box.fc-translate-off .fc-translate-choice { cursor: default; }
	</style>

	<script>
	/* The usage that the chosen engine reports for its API key, read again after a translation */
	(function () {
		var target = document.getElementById('fc_translate_usage');
		var number = 0;

		window.fcTranslateUsage = function () {
			var engine  = document.querySelector('[name="translate_engine"]');
			var current = ++number;

			target.textContent = '';
			if (!engine || !window.fetch) return;

			var data = new FormData();
			data.append(<?php echo json_encode(\Joomla\CMS\Session\Session::getFormToken()); ?>, '1');
			data.append('engine', engine.value);

			fetch('index.php?option=com_flexicontent&task=translations.usage', { method: 'POST', body: data, credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (reply) {
					// A later request replaces the answer of this one
					if (current === number) target.textContent = reply.error || reply.message || '';
				})
				.catch(function () {});
		};

		// The engine is chosen again by the script below, when its choice is remembered
		window.addEventListener('DOMContentLoaded', window.fcTranslateUsage);
		if (document.readyState !== 'loading') window.fcTranslateUsage();

		var select = document.getElementById('translate_engine');
		if (select) select.addEventListener('change', window.fcTranslateUsage);
	})();

	/* The choices are remembered in this browser only when asked to, otherwise nothing is checked */
	(function () {
		var box      = document.getElementById('fc_translate_box');
		var remember = document.getElementById('fc_translate_remember');
		var engine   = document.getElementById('translate_engine');   // Only when there is more than one engine
		var on       = document.getElementById('fc_translate_on');
		var key      = 'fcItemTranslateChoice';

		function choices() {
			return Array.prototype.slice.call(box.querySelectorAll('input[name="translate_parts[]"], input[name="translate_fields[]"]'));
		}

		function id(input) { return input.name + '=' + input.value; }

		// The model selects of the language model services, and how their choices are remembered
		var models = Array.prototype.slice.call(document.querySelectorAll('.fc-translate-model'));

		function modelId(block) { return 'translate_model:' + block.getAttribute('data-engine') + '=' + block.querySelector('select').value; }

		// Show what belongs to the chosen service
		function showService() {
			var field  = document.querySelector('[name="translate_engine"]');
			var chosen = field ? field.value : '';
			var note   = document.getElementById('fc_translate_rotation_note');

			models.forEach(function (block) {
				var shown = block.getAttribute('data-engine') === chosen;

				block.style.display = shown ? '' : 'none';
				block.querySelector('select').disabled = !shown || !on.checked;
			});

			if (note) note.style.display = note.getAttribute('data-engines').split(',').indexOf(chosen) === -1 ? 'none' : '';
		}

		function read() {
			try { return JSON.parse(window.localStorage.getItem(key)); } catch (e) { return null; }
		}

		// Turned off, the choices are kept but disabled: they are not sent, so nothing is translated
		function apply() {
			var off = !on.checked;

			choices().forEach(function (input) { input.disabled = off; });
			if (engine) engine.disabled = off;
			showService();

			box.classList.toggle('fc-translate-off', off);
			document.getElementById('fc_translate_engine_choice').classList.toggle('fc-translate-off', off);
			document.getElementById('fc_translate_off_note').style.display = off ? '' : 'none';
		}

		// Choices that are not offered now (fields of other item types, the engine when there is a single one) are kept
		function store() {
			try {
				if (!remember.checked) return window.localStorage.removeItem(key);

				var listed = choices().map(id);
				var kept   = (read() || []).filter(function (value) {
					var offered = models.some(function (block) { return value.indexOf('translate_model:' + block.getAttribute('data-engine') + '=') === 0; });

					return !offered && listed.indexOf(value) === -1 && value !== 'translate=off' && !(engine && value.indexOf('translate_engine=') === 0);
				});
				var chosen = choices().filter(function (input) { return input.checked; }).map(id).concat(models.map(modelId));

				if (engine) chosen.push(id(engine));
				if (!on.checked) chosen.push('translate=off');

				window.localStorage.setItem(key, JSON.stringify(kept.concat(chosen)));
			} catch (e) {}
		}

		var saved = read();

		if (Array.isArray(saved)) {
			remember.checked = true;
			on.checked = saved.indexOf('translate=off') === -1;
			choices().forEach(function (input) { input.checked = saved.indexOf(id(input)) !== -1; });

			if (engine) {
				Array.prototype.forEach.call(engine.options, function (option) {
					if (saved.indexOf('translate_engine=' + option.value) !== -1) engine.value = option.value;
				});
			}

			models.forEach(function (block) {
				var select = block.querySelector('select');

				Array.prototype.forEach.call(select.options, function (option) {
					if (saved.indexOf('translate_model:' + block.getAttribute('data-engine') + '=' + option.value) !== -1) select.value = option.value;
				});
			});
		}

		apply();

		box.addEventListener('change', store);
		if (engine) engine.addEventListener('change', function () { showService(); store(); });
		models.forEach(function (block) { block.querySelector('select').addEventListener('change', store); });
		on.addEventListener('change', function () { apply(); store(); });
	})();
	</script>

	<?php endif; ?>


	<div class="<?php echo $box_span_classes; ?> full_width_980" style="margin-bottom: 16px !important;">

		<fieldset id="advanced_ops_box" style="<?php echo $isQuicktranslateMode ? 'display: none;' : ''; ?>">

			<legend><?php echo \Joomla\CMS\Language\Text::_( $this->behaviour == 'translate' ? 'FLEXI_TRANSLATE_OPTIONS' : 'FLEXI_BATCH_OPTIONS' ); ?></legend>

			<div class="control-group" id="row_method" style="margin: 0;">

				<div class="control-label" style="display: none;">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_METHOD' ); ?>
					</label>
				</div>

				<div class="controls" style="margin: 0px 24px;">

					<?php if ($isQuicktranslateAll) : /* What is translated is chosen in its own box */ ?>

						<input type="hidden" name="method" value="99" />
						<input type="hidden" name="initial_behaviour" value="copymove" />
						<input type="hidden" name="translate_method" value="1" />

					<?php elseif ($this->behaviour == 'translate') : ?>

						<input type="hidden" name="method" value="99" /> <!-- METHOD number for traslate -->
						<input type="hidden" name="initial_behaviour" value="copymove" /> <!-- a hidden field to give info to JS initialization code -->

						<fieldset class="fc-cleared group-fcset fc_input_set">
							<div>
								<input id="method-duplicateoriginal" type="radio" name="translate_method" value="1" onclick="copymove();" checked="checked" />
								<label for="method-duplicateoriginal"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_DUPLICATEORIGINAL' ); ?></label>
							</div>

							<div>
								<input id="method-useempty" type="radio" name="translate_method" value="5" onclick="copymove();" />
								<label for="method-useempty"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_EMPTY' ); ?></label>
							</div>

							<?php if (!$isQuicktranslateMode) : ?>

								<div>
									<input id="method-usejoomfish" type="radio" name="translate_method" value="2" onclick="copymove();" />
									<label for="method-usejoomfish"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_USE_JF_FL_DATA' ); ?> *</label>
								</div>

								<?php if ( file_exists(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'helpers'.DS.'translator.php') ) :
								/* if automatic translator installed ... */ ?>

									<div>
										<input id="method-autotranslation" type="radio" name="translate_method" value="3" onclick="copymove();" />
										<label for="method-autotranslation"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_AUTO_TRANSLATION' ); ?></label>
									</div>

									<div>
										<input id="method-firstjf-thenauto" type="radio" name="translate_method" value="4" onclick="copyonly();" />
										<label for="method-firstjf-thenauto"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_FIRST_JF_FL_THEN_AUTO' ); ?> *</label>
									</div>

								<?php endif; ?>

							<?php endif; ?>

						</fieldset>

						<div class="fcclear"></div>
						<div id="falang-import-info" class="fc-mssg fc-note" style="display:none; margin-top: 4px;">
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_USE_JF_FL_DATA_INFO' ); ?>
						</div>

					<?php else : ?>
						<input type="hidden" name="initial_behaviour" value="copyonly" /> <!-- a hidden field to give info to JS initialization code -->

						<fieldset class="radio btn-group btn-group-yesno">
							<input id="menus-copy" type="radio" name="method" value="1" onclick="copyonly();" checked="checked" />
							<label for="menus-copy" class="btn" >
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_COPY' ); ?>
							</label>

							<input id="method-move" type="radio" name="method" value="2" onclick="moveonly();" />
							<label for="method-move" class="btn"  >
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_UPDATE' ); ?>
							</label>

							<input id="method-copymove" type="radio" name="method" value="3" onclick="copymove();" />
							<label for="method-copymove" class="btn" >
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_COPYUPDATE' ); ?>
							</label>
						</fieldset>

					<?php endif; ?>

				</div>
			</div>


			<fieldset class="panelform" id="row_copy_options">
				<br/><span class="alert alert-info fc-iblock" style="margin-bottom: 4px;"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_COPY_OPTIONS'); ?></span>
			</fieldset>


			<div class="control-group" id="row_prefix">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_ADD_PREFIX' ); ?>
					</label>
				</div>
				<div class="controls">
					<?php $defprefix = \Joomla\CMS\Language\Text::_( $this->behaviour == 'translate'
						? '[_lang_code_]' //'FLEXI_DEFAULT_TRANSLATE_PREFIX'
						: 'FLEXI_DEFAULT_PREFIX' );
					?>
					<input type="text" id="prefix" name="prefix" value="" placeholder="<?php echo htmlspecialchars($defprefix, ENT_QUOTES, 'UTF-8'); ?>" size="15" />
				</div>
			</div>


			<div class="control-group" id="row_suffix">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_ADD_SUFFIX' ); ?>
					</label>
				</div>
				<div class="controls">
					<input type="text" id="suffix" name="suffix" value="" size="15" />
				</div>
			</div>

			<?php if ($this->behaviour !== 'translate') : ?>

				<div class="control-group" id="row_copynr">
					<div class="control-label">
						<label class="label-fcinner">
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_COPIES_NR' ); ?>
						</label>
					</div>
					<div class="controls">
						<input type="text" id="copynr" name="copynr" value="1" size="3" />
					</div>
				</div>

			<?php endif; ?>


			<fieldset class="panelform">
				<br/><span class="alert alert-info fc-iblock" style="margin-bottom: 4px;"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_COPY_UPDATE_OPTIONS'); ?></span>
			</fieldset>


			<?php if (!$isQuicktranslateMode) : ?>

				<div class="control-group" id="row_language">
					<div class="control-label">
						<label class="label-fcinner" for="language">
							<?php echo ($this->behaviour == 'translate' ? \Joomla\CMS\Language\Text::_( 'NEW' ) . ' ' : '') . \Joomla\CMS\Language\Text::_( 'FLEXI_LANGUAGE' ); ?>
						</label>
					</div>
					<div class="controls">
						<?php echo $this->lists['language']; ?>
					</div>
				</div>

			<?php endif; ?>


			<div class="control-group" id="row_state">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_STATE' ); ?>
					</label>
				</div>
				<div class="controls">
					<?php echo $this->lists['state']; ?>
				</div>
			</div>


			<?php if ($this->behaviour !== 'translate') : ?>

				<div class="control-group" id="row_type_id">
					<div class="control-label">
						<label class="label-fcinner">
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TYPE' ); ?>
						</label>
					</div>
					<div class="controls">
						<?php echo $this->lists['type_id']; ?>
						<div id="fc-change-warning" class="fc-mssg fc-warning" style="display:none; float:left;">
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TAKE_CARE_CHANGING_FIELD_TYPE' ); ?>
						</div>
					</div>
				</div>

			<?php endif; ?>


			<div class="control-group" id="row_access">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_ACCESS' ); ?>
					</label>
				</div>
				<div class="controls">
					<?php echo $this->lists['access']; ?>
				</div>
			</div>


			<fieldset class="panelform">
				<br/><span class="alert alert-info fc-iblock" style="margin-bottom: 4px;"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_ASSIGNMENTS'); ?></span>
			</fieldset>


			<div class="control-group" id="row_keeptags">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TAGS_ACTION' ); ?>
					</label>
				</div>
				<div class="controls">
					<div class="group-fcset fc_input_set">
						<input id="keeptags0" type="radio" name="keeptags" value="0" onclick="tags_update();" />
						<label for="keeptags0"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TAGS_REMOVE_ONLY' ); ?></label>

						<input id="keeptags1" type="radio" name="keeptags" value="1" onclick="tags_update();" />
						<label for="keeptags1"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TAGS_REPLACE' ); ?></label>

						<input id="keeptags2" type="radio" name="keeptags" value="2" checked="checked" onclick="tags_update();" />
						<label for="keeptags2"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TAGS_ADD_NO_DUPLICATES' ); ?></label>
					</div>
				</div>
			</div>

			<div class="control-group" id="row_tags">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_TAGS' ); ?>
					</label>
				</div>
				<div class="controls">
					<?php echo $this->lists['tags']; ?>
				</div>
			</div>


			<div class="control-group" id="row_maincat">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_MAIN_CATEGORY' ); ?>
					</label>
				</div>
				<div class="controls">
					<?php echo $this->lists['maincat']; ?>
				</div>
			</div>


			<div class="control-group" id="row_keepseccats">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_KEEP_SEC_CATS' ); ?>
					</label>
				</div>
				<div class="controls">
					<div class="group-fcset fc_input_set">
						<input id="keepseccats0" type="radio" name="keepseccats" value="0" onclick="seccats_on();" />
						<label for="keepseccats0"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_NO' ); ?></label>

						<input id="keepseccats1" type="radio" name="keepseccats" value="1" onclick="seccats_off();" />
						<label for="keepseccats1"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_YES' ); ?></label>
					</div>
				</div>
			</div>


			<div class="control-group" id="row_seccats">
				<div class="control-label">
					<label class="label-fcinner">
						<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SECONDARY_CATEGORIES' ); ?>
					</label>
				</div>
				<div class="controls">
					<?php echo $this->lists['seccats']; ?>
				</div>
			</div>


			<?php if ($this->behaviour !== 'translate' && !empty($this->batch_fields)) :
				$batch_types = flexicontent_html::getTypesList();
				$batch_field_url = 'index.php?option=com_flexicontent&task=items.batchfieldform&format=raw&' . \Joomla\CMS\Session\Session::getFormToken() . '=1';
				$batch_modes = array(
					'add'     => 'FLEXI_BATCH_FIELD_MODE_ADD',
					'replace' => 'FLEXI_BATCH_FIELD_MODE_REPLACE',
					'fill'    => 'FLEXI_BATCH_FIELD_MODE_FILL',
					'clear'   => 'FLEXI_BATCH_FIELD_MODE_CLEAR',
				);
			?>

				<style>
					#batch_field_cards { margin: 12px 0 0 0; }
					#batch_field_cards .batch-field-card { border: 1px solid #c4cdd9; border-radius: 4px; background: rgba(255,255,255,0.55); padding: 10px 14px 12px; margin: 0 0 12px 0; }
					#batch_field_cards .batch-field-head { display: flex; flex-wrap: nowrap; align-items: center; gap: 12px; padding-bottom: 8px; margin-bottom: 10px; border-bottom: 1px solid #d5dce6; }
					#batch_field_cards .batch-field-label { flex: 1 1 auto; min-width: 0; font-size: 1.05em; }
					#batch_field_cards .batch-field-mode { flex: 0 0 auto; width: auto; min-width: 190px; margin: 0; }
					#batch_field_cards .batch-field-remove { flex: 0 0 auto; margin: 0; line-height: 1; }
					#batch_field_cards .batch-field-body { min-width: 0; display: flow-root; }
					#batch_field_cards .batch-field-body .choices,
					#batch_field_cards .batch-field-body .select2-container { width: 100% !important; max-width: 100%; }
					#batch_field_cards .batch-field-body input[type=text],
					#batch_field_cards .batch-field-body textarea { max-width: 100%; }
					#batch_field_cards .batch-field-card.fc-loading .batch-field-body { min-height: 36px; opacity: .5; }
				</style>

				<fieldset class="panelform" id="row_batch_fields_title">
					<br/><span class="alert alert-info fc-iblock" style="margin-bottom: 4px;"><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_BATCH_CUSTOM_FIELDS'); ?></span>
				</fieldset>

				<div class="control-group" id="row_batch_fields">
					<div class="control-label">
						<label class="label-fcinner" for="batch_field_picker">
							<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_BATCH_ADD_FIELD' ); ?>
						</label>
					</div>
					<div class="controls">
						<select id="batch_field_picker" class="use_select2_lib" data-placeholder="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_SELECT_FIELD'), ENT_QUOTES, 'UTF-8'); ?>">
							<option value=""></option>
							<?php foreach ($this->batch_fields as $batch_field) :
								$type_names = array();
								foreach ($batch_field->type_ids as $tid)
								{
									if (isset($batch_types[$tid])) $type_names[] = \Joomla\CMS\Language\Text::_($batch_types[$tid]->name);
								}
							?>
								<option value="<?php echo (int) $batch_field->id; ?>" data-types="<?php echo implode(',', $batch_field->type_ids); ?>" data-multiple="<?php echo (int) $batch_field->multiple; ?>">
									<?php echo htmlspecialchars($batch_field->label . ($type_names ? '  (' . implode(', ', $type_names) . ')' : ''), ENT_QUOTES, 'UTF-8'); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<div class="fc-small" style="margin-top: 4px;"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_BATCH_FIELDS_INFO'); ?></div>
					</div>
				</div>

				<div id="batch_field_cards" data-url="<?php echo htmlspecialchars($batch_field_url, ENT_QUOTES, 'UTF-8'); ?>">
					<template id="batch_field_card_tmpl">
						<div class="batch-field-card" data-field-id="">
							<div class="batch-field-head">
								<strong class="batch-field-label"></strong>
								<select class="batch-field-mode" disabled="disabled">
									<?php foreach ($batch_modes as $mode => $mode_lbl) : ?>
										<option value="<?php echo $mode; ?>"><?php echo \Joomla\CMS\Language\Text::_($mode_lbl); ?></option>
									<?php endforeach; ?>
								</select>
								<button type="button" class="btn btn-small batch-field-remove" title="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('JACTION_DELETE'), ENT_QUOTES, 'UTF-8'); ?>">&times;</button>
							</div>
							<div class="batch-field-body"></div>
						</div>
					</template>
				</div>

			<?php endif; ?>

		</fieldset>

	</div>



	<?php if (!$isQuicktranslateSingle || count($this->rows) > 1): ?>
	<div class="<?php echo $box_span_classes; ?> full_width_980" style="margin-bottom: 16px !important;">

		<fieldset>
			<legend><?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_ITEMS' ); ?></legend>
			<?php echo $items_info_html; ?>
		</fieldset>

	</div>
	<?php endif; ?>



</div>

<?php echo implode("\n", $submit_cids); ?>
<?php if ($this->behaviour === 'translate'): ?>
<style>
#fc_batch_progress { display: none; position: fixed; z-index: 99999; left: 0; top: 0; right: 0; bottom: 0; background: rgba(255,255,255,.9); overflow: auto; }
#fc_batch_progress.fc-active { display: block; }
#fc_batch_progress .fc-batch-progress-box { max-width: 640px; margin: 24px auto; padding: 0 16px; }
#fc_batch_progress .fc-batch-progress-head { margin-bottom: 16px; }
#fc_batch_progress #fc_bp_bar { width: 302px; height: 17px; border: 1px solid #000; padding: 0; margin: 0 10px 0 0; float: left; clear: left; background: #fff; }
#fc_batch_progress #fc_bp_inside { width: 0; height: 15px; margin: 1px; padding: 0; background-color: #000; transition: width .2s; }
#fc_batch_progress #fc_bp_percent { clear: right; }
#fc_batch_progress #fc_bp_status { clear: both; color: darkgreen; padding-top: 24px; }
#fc_batch_progress #fc_bp_errors { color: #b00; margin-top: 12px; }
#fc_batch_progress #fc_bp_close { display: none; margin-top: 20px; }
</style>
<div id="fc_batch_progress" role="alert" aria-live="polite">
	<div class="fc-batch-progress-box">
		<div class="fc-batch-progress-head" id="fc_bp_head"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_TASK_RUNNING'); ?> ...</div>
		<div id="fc_bp_bar"><div id="fc_bp_inside"></div></div>
		<div id="fc_bp_percent">0 %</div>
		<div id="fc_bp_status"></div>
		<div id="fc_bp_errors"></div>
		<button type="button" class="btn btn-success" id="fc_bp_close"><?php echo \Joomla\CMS\Language\Text::_('JTOOLBAR_CLOSE'); ?></button>
	</div>
</div>
<script>
/**
 * Make one request per item and language, so that a stop keeps the copies that are already made (and their translations).
 * For users with a limit, the server first checks the size of the whole batch.
 */
(function () {
	var form = document.getElementById('adminForm');
	if (!form || !window.fetch || !window.FormData || !window.Joomla) return;

	var itemTitles = <?php
		$_fc_titles = array();
		foreach ($this->rows as $_fc_row) $_fc_titles[(int) $_fc_row->id] = $_fc_row->title;
		echo json_encode($_fc_titles, JSON_FORCE_OBJECT);
	?>;
	var txt = {
		done:  <?php echo json_encode(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_TRANSLATING_DONE')); ?>,
		items: <?php echo json_encode(\Joomla\CMS\Language\Text::_('FLEXI_ITEMS')); ?>,
		created: <?php echo json_encode(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_TRANSLATING_CREATED')); ?>,
		time:  <?php echo json_encode(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_TOTAL_TASK_TIME')); ?>,
		back:  <?php echo json_encode(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_BACK_TO_ITEMS')); ?>,
		nothing: <?php echo json_encode(\Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_NOTHING_CHOSEN')); ?>,
		close: <?php echo json_encode(\Joomla\CMS\Language\Text::_('JTOOLBAR_CLOSE')); ?>
	};
	var quick = <?php echo json_encode((bool) $isQuicktranslateMode); ?>;   // Modal: item(s) to multiple languages. Otherwise: items to the single chosen language
	var capped = !<?php echo json_encode(\Joomla\CMS\Factory::getApplication()->getIdentity()->authorise('core.admin')); ?>;
	var returnUrl = 'index.php?option=com_flexicontent&view=items';
	var running = false;
	var initialHeading = document.getElementById('fc_bp_head').textContent;

	function $(id) { return document.getElementById(id); }
	function esc(str) { var d = document.createElement('div'); d.textContent = str; return d.innerHTML; }

	// Returns false when there is nothing to do (let the normal form submit / validation handle it)
	function start() {
		var cids  = Array.prototype.map.call(form.querySelectorAll('input[name="cid[]"]'), function (el) { return el.value; });
		var langs;

		if (quick) {
			langs = Array.prototype.map.call(form.querySelectorAll('input[name="languages[]"]:checked'), function (el) { return el.value; });
		} else {
			var langEl = form.querySelector('input[name="language"]:checked') || form.querySelector('select[name="language"]');
			langs = langEl && langEl.value && langEl.value !== '*' ? [langEl.value] : [];
		}

		if (!langs.length || !cids.length) return false;
		if (running) return true;

		// Nothing is checked: the new items would be copies of the originals (no question when the translation is turned off)
		var box = $('fc_translate_box');
		if (box && $('fc_translate_on').checked && !box.querySelector('input[name="translate_parts[]"]:not([value="alias"]):checked, input[name="translate_fields[]"]:checked')
			&& !window.confirm(txt.nothing)) return true;

		running = true;

		var btn = $('fc_add_translations_btn');
		if (btn) btn.disabled = true;

		var jobs = [];
		cids.forEach(function (id) { langs.forEach(function (lang) { jobs.push({ id: id, lang: lang }); }); });

		var total = jobs.length, done = 0, created = 0, rejected = false, errors = [], skipped = [], stopped = false, t0 = Date.now();
		$('fc_bp_head').textContent = initialHeading;
		$('fc_bp_close').style.display = 'none';
		$('fc_batch_progress').classList.add('fc-active');

		function render(current) {
			var percent = total ? (done / total * 100) : 100;
			$('fc_bp_inside').style.width = Math.min(300, percent * 3) + 'px';
			$('fc_bp_percent').textContent = ' ' + percent.toFixed(2) + ' %';
			$('fc_bp_status').innerHTML = done + ' / ' + total + ' ' + esc(txt.created)
				+ (current ? '<br/><br/>' + current : '')
				+ '<br/><br/>' + esc(txt.time) + ': ' + ((Date.now() - t0) / 1000).toFixed(2) + ' secs';
			$('fc_bp_errors').innerHTML = errors.map(esc).join('<br/>')
				+ (skipped.length ? '<div class="text-muted">' + skipped.map(esc).join('<br/>') + '</div>' : '');
		}

		function finish() {
			$('fc_bp_head').innerHTML = '<strong>' + esc(txt.done.replace('%s', created)) + '</strong>';
			render('');
			var closeBtn = $('fc_bp_close');
			var canRetry = rejected && !created;
			closeBtn.style.display = 'inline-block';
			closeBtn.onclick = quick || canRetry
				? function () { $('fc_batch_progress').classList.remove('fc-active'); }
				: function () { window.location.href = returnUrl; };
			closeBtn.textContent = quick || canRetry ? txt.close : txt.back;
			if (btn && canRetry) btn.disabled = false;
			running = false;
			if (window.fcTranslateUsage) window.fcTranslateUsage();
		}

		function next() {
			if (done >= total || stopped) return finish();

			var job = jobs[done], title = itemTitles[job.id] || ('#' + job.id);
			var fd = new FormData(form);
			fd.delete('cid[]');
			fd.append('cid[]', job.id);
			if (quick) {
				fd.delete('languages[]');
				fd.append('languages[]', job.lang);
			}
			render(esc(title) + ' &rarr; ' + esc(job.lang));
			send(fd, title + ' (' + job.lang + '): ').then(function () {
				done++;
				setTimeout(next, 20);
			});
		}

		// Send a request and add its result to the report. Resolves to true if the server accepted it
		function send(fd, label) {
			var ok = false;
			fd.set('task', 'batchprocess');
			fd.set('fc_ajax', '1');

			return fetch(form.getAttribute('action') || 'index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
				.then(function (r) { return r.text(); })
				.then(function (body) {
					var data = null;
					try { data = JSON.parse(body); } catch (ex) {}

					if (data) {
						ok = !!data.ok;
						created += parseInt(data.created, 10) || 0;
						rejected = data.rejected === true;
						if (data.skipped) skipped.push(label + data.skipped);
						if (!data.ok)
						{
							errors.push(label + ((data.errors || []).join(' ') || data.message || 'no translation created'));
							// The other requests would fail too
							if (data.fatal) stopped = true;
						}
					} else {
						var tmp = document.createElement('div');
						tmp.innerHTML = body;
						errors.push(label + ((tmp.textContent || '').trim().replace(/\s+/g, ' ') || 'HTTP error').substring(0, 300));
					}
				})
				.catch(function (err) {
					errors.push(label + err);
				})
				.then(function () { return ok; });
		}

		if (capped) {
			var check = new FormData(form);
			check.set('fc_check', '1');
			render('');
			send(check, '').then(function (ok) { return ok ? next() : finish(); });
		} else {
			next();
		}
		return true;
	}

	// Hook the form submit (both the toolbar 'Save' button, via Joomla.submitform() that clicks a hidden submit button, and the modal's own button).
	// stopImmediatePropagation(): other submit handlers (AJAX / 'form is being submitted' blocker added by admin.js) must not run for our stepped requests
	form.addEventListener('submit', function (e) {
		var task = form.task && typeof form.task.value !== 'undefined' ? form.task.value : '';
		if (!/(^|\.)batchprocess$/.test(task)) return;

		if (start()) {
			e.preventDefault();
			e.stopImmediatePropagation();
		}
	});
})();
</script>
<?php endif; ?>
<input type="hidden" name="option" value="com_flexicontent" />
<input type="hidden" name="boxchecked" value="0" />
<input type="hidden" name="controller" value="items" />
<input type="hidden" name="view" value="items" />
<input type="hidden" name="task" value="" />
<?php echo \Joomla\CMS\HTML\HTMLHelper::_( 'form.token' ); ?>
</form>
</div>
