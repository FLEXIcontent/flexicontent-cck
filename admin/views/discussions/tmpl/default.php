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

require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/html/fc_service_registry.php';
require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/translator.php';
require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/bbcode.php';
flexicontent_register_html_helpers(JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/html');

$app      = Factory::getApplication();
$user     = $app->getIdentity();
$document = $app->getDocument();
$hlpname  = 'fcdiscussions';
$out_class = 'btn btn-outline-dark';

$document->addStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/fc_table_tools.css', array('version' => FLEXI_VHASH));
$document->addScript(Uri::base(true) . '/components/com_flexicontent/assets/js/fc-table-tools.js', array('version' => FLEXI_VHASH));

foreach (array('FLEXI_TBL_MOVE_COL', 'FLEXI_TBL_HIDE_COL', 'FLEXI_TBL_SHOW_COL', 'FLEXI_TBL_FIT_COL', 'FLEXI_TBL_RESET_WIDTHS', 'FLEXI_TBL_RESET_COLS') as $fc_txt)
{
	Text::script($fc_txt);
}

$list_total_cols = 13 + ($this->multilang_fields ? 1 : 0);

// Icon of the likes column (as the icons of the reviews manager)
$dc_icon_likes = '<svg viewBox="0 0 512 512" aria-hidden="true" focusable="false" style="width:16px;height:16px;vertical-align:-2px;"><path fill="currentColor" d="M313.4 32.9c26 5.2 42.9 30.5 37.7 56.5l-2.3 11.4c-5.3 26.7-15.1 52.1-28.8 75.2H464c26.5 0 48 21.5 48 48c0 18.5-10.5 34.6-25.9 42.6C497 275.4 504 288.9 504 304c0 23.4-16.8 42.9-38.9 47.1c4.4 7.3 6.9 15.8 6.9 24.9c0 21.3-13.9 39.4-33.1 45.6c.7 3.3 1.1 6.8 1.1 10.4c0 26.5-21.5 48-48 48H294.5c-19 0-37.5-5.6-53.3-16.1l-38.5-25.7C176 420.4 160 390.4 160 358.3V320 272 247.1c0-29.2 13.3-56.7 36-75l7.4-5.9c26.5-21.2 44.6-51 51.2-84.2l2.3-11.4c5.2-26 30.5-42.9 56.5-37.7zM32 192H96c17.7 0 32 14.3 32 32V448c0 17.7-14.3 32-32 32H32c-17.7 0-32-14.3-32-32V224c0-17.7 14.3-32 32-32z"/></svg>';
$date_format     = Text::_('FLEXI_DATE_FORMAT_FLEXI_ITEMS_J16GE');
$canManage       = $this->perms->CanReviews;
$canCheckinRecords = $user->authorise('core.admin', 'com_checkin');

$e = function ($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};

$document->addScriptDeclaration("
function delFilter(name)
{
	const filter = document.getElementById(name);
	if (!filter) return;
	if (filter.type === 'checkbox') filter.checked = false;
	else if (filter.tagName === 'SELECT') FlexiForm.clearSelect(filter);
	else filter.value = '';
}

function delAllFilters()
{
	['search', 'filter_state', 'filter_approved', 'filter_official', 'filter_kind', 'filter_lang', 'filter_translation', 'filter_field', 'filter_item', 'filter_user', 'filter_thread', 'filter_order', 'filter_order_Dir'].forEach(delFilter);
}

// The comment and its replies, or the comments of an item
function fcDiscussionShow(name, id)
{
	var form = document.adminForm;
	delAllFilters();

	if (name === 'thread') {
		form.elements['filter_thread'].value = id;
	} else {
		var sel = form.elements['filter_item[]'];
		var found = false;
		for (var i = 0; i < sel.options.length; i++) {
			sel.options[i].selected = parseInt(sel.options[i].value, 10) === id;
			found = found || sel.options[i].selected;
		}
		if (!found) sel.options[sel.options.length] = new Option(String(id), String(id), true, true);
	}

	if (!!form.limitstart) form.limitstart.value = 0;
	Joomla.submitform();
	return false;
}

/**
 * Quick view: the text of a comment (and its translations) in a row under the comment, as in the reviews manager
 */
function fcDiscussionPeek(btn, open)
{
	var row  = btn.closest('tr');
	var next = row.nextElementSibling;
	var peek = next && next.classList.contains('fc-review-peek-row') ? next : null;

	if (open === undefined) open = !peek;

	if (open && !peek)
	{
		var cell = document.createElement('td');
		cell.appendChild(btn.parentNode.querySelector('template').content.cloneNode(true));

		peek = document.createElement('tr');
		peek.className = 'fc-review-peek-row';
		peek.appendChild(cell);
		row.parentNode.insertBefore(peek, row.nextSibling);
		fcDiscussionPeekSpan(peek);

		// The translation language chosen before
		try { fcDiscussionPeekShow(peek, window.localStorage.getItem('fcDiscussionPeekLanguage')); } catch (e) {}
	}
	else if (!open && peek)
	{
		peek.remove();
	}

	btn.setAttribute('aria-expanded', open ? 'true' : 'false');
	btn.classList.toggle('active', open);
	return false;
}

// Open all, or close all if all of them are open
function fcDiscussionPeekAll(btn)
{
	var buttons = Array.prototype.slice.call(btn.closest('table').querySelectorAll('tbody .fc-review-peek-btn'));
	var open    = buttons.some(function(b) { return b.getAttribute('aria-expanded') !== 'true'; });

	buttons.forEach(function(b) { fcDiscussionPeek(b, open); });
	return false;
}

// Display the translation of a language, if the comment has it
function fcDiscussionPeekShow(peek, language)
{
	var versions = Array.prototype.slice.call(peek.querySelectorAll('.fc-review-peek-version[data-language]'));
	if (!versions.some(function(v) { return v.getAttribute('data-language') === language; })) return;

	versions.forEach(function(v) { v.hidden = v.getAttribute('data-language') !== language; });

	Array.prototype.forEach.call(peek.querySelectorAll('.fc-review-peek-lang'), function(b) {
		b.setAttribute('aria-pressed', b.getAttribute('data-language') === language ? 'true' : 'false');
	});
}

// The chosen language applies to all open comments, and to those opened later
function fcDiscussionPeekLanguage(btn)
{
	var language = btn.getAttribute('data-language');
	var top      = btn.getBoundingClientRect().top;

	try { window.localStorage.setItem('fcDiscussionPeekLanguage', language); } catch (e) {}

	Array.prototype.forEach.call(btn.closest('table').querySelectorAll('.fc-review-peek-row'), function(peek) { fcDiscussionPeekShow(peek, language); });

	// Rows above may change their height, the clicked button stays in its place
	window.scrollBy(0, btn.getBoundingClientRect().top - top);
	return false;
}

// The row spans the displayed columns (columns can be hidden)
function fcDiscussionPeekSpan(peek)
{
	var cells = Array.prototype.filter.call(peek.previousElementSibling.children, function(c) { return window.getComputedStyle(c).display !== 'none'; });
	peek.firstChild.colSpan = cells.length || 1;
}

document.addEventListener('DOMContentLoaded', function()
{
	var table = document.querySelector('#adminForm table.fcmanlist');
	if (!table || !table.tHead) return;

	new MutationObserver(function() {
		Array.prototype.forEach.call(table.querySelectorAll('.fc-review-peek-row'), fcDiscussionPeekSpan);
	}).observe(table.tHead, { subtree: true, attributes: true, attributeFilter: ['class'] });
});
");

$document->addStyleDeclaration('
	.fc-dc-text { max-width: 560px; white-space: normal; overflow-wrap: anywhere; }
	.fc-review-title { display:flex; align-items:center; gap:8px; }
	.fc-review-title-icon, .fc-review-title-peek { flex:none; }
	.fc-review-title-icon > a.btn { display:inline-flex; }
	.fc-review-title-text { flex:1 1 auto; min-width:0; }
	.fc-review-title-peek { margin-inline-start:auto; }
	.fc-dc-reply-btn + .fc-review-title-peek { margin-inline-start:0; }
	.fc-dc-reply-btn a.fc-review-peek-btn { display:inline-block; text-decoration:none; }
	.fc-review-peek-btn { background:none; border:1px solid transparent; border-radius:4px; padding:0 5px; color:#457d9e; cursor:pointer; }
	.fc-review-peek-btn:hover, .fc-review-peek-btn.active { border-color:currentColor; }
	table.fcmanlist tr.fc-review-peek-row > td { white-space:normal !important; overflow:visible !important; background:#f4f8fb; text-align:start; }
	.fc-review-peek { display:flex; flex-wrap:wrap; gap:16px; max-width:min(1100px, 85vw); position:sticky; inset-inline-start:16px; padding:6px 0; }
	.fc-review-peek > div { flex:1 1 320px; min-width:0; overflow-wrap:anywhere; }
	.fc-review-peek-head { margin-bottom:4px; }
	.fc-review-peek-langs { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:8px; }
	.fc-review-peek-lang { border:0; margin:0; cursor:pointer; opacity:.55; }
	.fc-review-peek-lang:hover { opacity:.85; }
	.fc-review-peek-lang[aria-pressed="true"] { opacity:1; outline:2px solid #1d3557; outline-offset:1px; }
	.fc-dc-reply-to { color: #6b7280; font-size: 0.85em; }
	.fc-dc-official { background: #0f766e; }
	.fc-dc-meta { color: #6b7280; font-size: 0.85em; }
	table.fc-dc-threads tr.fc-dc-thread-start > td { border-top: 2px solid #c9d3df; }
	table.fc-dc-threads tr.fc-dc-is-reply > td { background: #f8fafc; }
	table.fc-dc-threads tr.fc-dc-is-reply .fc-dc-text { margin-left: calc(var(--fc-dc-depth, 1) * 22px); padding-left: 10px; border-left: 3px solid #c7d2fe; }
	table.fc-dc-threads tr.fc-dc-is-reply .fc-dc-reply-to { display: none; }
	table.fc-dc-threads tr.fc-dc-is-reply.fc-dc-orphan .fc-dc-reply-to { display: block; }
');
?>

<div id="flexicontent" class="flexicontent">

<form action="index.php?option=<?php echo $this->option; ?>&amp;view=<?php echo $this->view; ?>" method="post" name="adminForm" id="adminForm">

<div class="row">
	<div id="j-main-container" class="span12 col-md-12">

	<div id="fc-managers-header" class="fc-mh-items fc-mh-solo">

		<div class="fc-filter-head-box filter-search nowrap_box">
			<div class="btn-group <?php echo $this->ina_grp_class; ?>">
				<?php echo $this->lists['scope']; ?>
				<input type="text" name="search" id="search" placeholder="<?php echo $e(!empty($this->scope_title) ? $this->scope_title : Text::_('FLEXI_SEARCH')); ?>" value="<?php echo $e($this->lists['search']); ?>" class="fcfield_textval" />
				<button class="btn btn-outline-dark <?php echo $this->tooltip_class; ?>" title="<?php echo $e(Text::_('FLEXI_SEARCH')); ?>" onclick="if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();"><i class="icon-search"></i></button>

				<button type="button" id="fc_filters_box_btn" aria-label="<?php echo $e(Text::_('FLEXI_FILTERS')); ?>" class="<?php echo $this->tooltip_class . ' ' . ($this->count_filters ? 'btn ' . $this->btn_iv_class : $out_class); ?>" onclick="fc_toggle_box_via_btn('fc-filters-box', this, 'btn-primary', false, undefined, 1);">
					<i class="icon-filter"></i><?php echo $this->count_filters ? ' <sup>' . $this->count_filters . '</sup>' : ''; ?>
				</button>

				<?php /* Closed when the page is loaded, as in the other managers: the active filters are counted on the button */ ?>
				<div id="fc-filters-box" style="display:none;" class="fcman-abs fc-filters-modern">
					<?php
					echo $this->lists['filter_field'];
					echo $this->lists['filter_item'];
					echo $this->lists['filter_user'];
					echo $this->lists['filter_state'];
					echo $this->lists['filter_approved'];
					echo $this->lists['filter_official'];
					echo $this->lists['filter_kind'];
					echo $this->lists['filter_lang'];
					echo $this->lists['filter_translation'];
					?>
					<button type="button" id="fc-filters-slide-btn" class="icon-arrow-up-2 btn btn-outline-secondary" title="<?php echo $e(Text::_('FLEXI_HIDE')); ?>" onclick="fc_toggle_box_via_btn('fc-filters-box', document.getElementById('fc_filters_box_btn'), 'btn-primary');"></button>
				</div>

				<button class="btn btn-outline-dark <?php echo $this->tooltip_class; ?>" title="<?php echo $e(Text::_('FLEXI_RESET_FILTERS')); ?>" onclick="if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; delAllFilters(); Joomla.submitform();"><i class="icon-cancel"></i></button>
			</div>
		</div>

		<div class="fc-filter-head-box nowrap_box">
			<div class="btn-group" role="group" aria-label="<?php echo $e(Text::_('FLEXI_DC_VIEW')); ?>">
				<?php foreach (array('threads' => array('FLEXI_DC_VIEW_THREADS', 'icon-tree-2'), 'list' => array('FLEXI_DC_VIEW_LIST', 'icon-list')) as $view_name => $view_def) : ?>
				<button type="button" class="btn <?php echo $this->filter_view === $view_name ? 'btn-primary' : 'btn-outline-dark'; ?>" aria-pressed="<?php echo $this->filter_view === $view_name ? 'true' : 'false'; ?>"
					onclick="document.adminForm.filter_view.value='<?php echo $view_name; ?>'; if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();">
					<span class="<?php echo $view_def[1]; ?>" aria-hidden="true"></span> <?php echo $e(Text::_($view_def[0])); ?>
				</button>
				<?php endforeach; ?>
			</div>
		</div>

		<?php if ($this->filter_thread) : ?>
		<div class="fc-filter-head-box nowrap_box">
			<span class="badge bg-info"><?php echo $e(Text::sprintf('FLEXI_DC_FILTER_THREAD', $this->filter_thread)); ?>
				<button type="button" class="btn-close btn-close-white ms-1" style="font-size: 0.6em; vertical-align: middle;" aria-label="<?php echo $e(Text::_('FLEXI_RESET_FILTERS')); ?>"
					onclick="document.adminForm.filter_thread.value=''; if (!!document.adminForm.limitstart) document.adminForm.limitstart.value=0; Joomla.submitform();"></button>
			</span>
		</div>
		<?php endif; ?>

		<div class="fc-filter-head-box nowrap_box">
			<div class="btn-group">
				<button type="button" id="fc_mainChooseColBox_btn" aria-label="<?php echo $e(Text::_('FLEXI_COLUMNS')); ?>" class="<?php echo $this->tooltip_class . ' ' . $out_class; ?> hidden-phone" onclick="fc_toggle_box_via_btn('mainChooseColBox', this, 'btn-primary');">
					<span class="icon-contract"></span><sup id="columnchoose_totals"></sup>
				</button>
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
				<?php echo $this->pagination->getResultsCounter(); ?>
			</span>
		</div>
	</div>

	<div class="fcclear"></div>

	<table id="adminListTableFC<?php echo $this->view; ?>" class="adminlist table fcmanlist<?php echo $this->filter_view === 'threads' ? ' fc-dc-threads' : ''; ?>">
	<thead>
		<tr>
			<th class="col_cb left" data-col="cb">
				<div class="group-fcset">
					<input type="checkbox" name="checkall-toggle" id="checkall-toggle" value="" title="<?php echo $e(Text::_('JGLOBAL_CHECK_ALL')); ?>" onclick="Joomla.checkAll(this)" />
					<label for="checkall-toggle" class="green single"></label>
				</div>
			</th>
			<th class="hideOnDemandClass left" data-col="status"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_STATUS', 'a.state', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<th class="hideOnDemandClass title" data-col="text">
				<?php $peek_all = $e(Text::_('FLEXI_DC_PEEK_ALL')); ?>
				<div class="fc-review-title">
					<span class="fc-review-title-text"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_DC_COL_TEXT', 'a.text', $this->lists['order_Dir'], $this->lists['order']); ?></span>
					<span class="fc-review-title-peek"><button type="button" class="fc-review-peek-btn" title="<?php echo $peek_all; ?>" aria-label="<?php echo $peek_all; ?>" onclick="return fcDiscussionPeekAll(this);"><span class="fa fa-eye" aria-hidden="true"></span></button></span>
				</div>
			</th>
			<th class="hideOnDemandClass left" data-col="item"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_ITEM', 'a.content_id', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<th class="hideOnDemandClass left" data-col="field"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_FIELD', 'a.field_id', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<th class="hideOnDemandClass center" data-col="replies"><?php echo Text::_('FLEXI_DC_COL_REPLIES'); ?></th>
			<th class="hideOnDemandClass center" data-col="approved"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_DC_COL_APPROVED', 'a.approved', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<th class="hideOnDemandClass center" data-col="likes">
				<span class="column_toggle_lbl" style="display:none;"><small class="badge bg-info badge-info"><?php echo $e(Text::_('FLEXI_DC_COL_LIKES')); ?></small></span>
				<span class="<?php echo $this->tooltip_class; ?>" title="<?php echo $e(Text::_('FLEXI_DC_COL_LIKES_DISLIKES')); ?>" data-placement="top"><?php echo $dc_icon_likes; ?></span>
			</th>
			<th class="hideOnDemandClass center" data-col="author"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_DC_COL_AUTHOR', 'a.user_id', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<th class="hideOnDemandClass center hidden-phone" data-col="email"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_DC_COL_EMAIL', 'a.email', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<th class="col_lang hideOnDemandClass nowrap" data-col="lang"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_LANGUAGE', 'a.language', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<?php if ($this->multilang_fields) : ?>
			<th class="hideOnDemandClass center" data-col="translations"><?php echo Text::_('FLEXI_REVIEW_TRANSLATIONS'); ?></th>
			<?php endif; ?>
			<th class="hideOnDemandClass center hidden-phone" data-col="created"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_CREATED', 'a.submit_date', $this->lists['order_Dir'], $this->lists['order']); ?></th>
			<th class="hideOnDemandClass col_id center hidden-phone" data-col="id"><?php echo HTMLHelper::_('grid.sort', 'FLEXI_ID', 'a.id', $this->lists['order_Dir'], $this->lists['order']); ?></th>
		</tr>
	</thead>

	<tbody>
		<?php if (!count($this->rows)) : ?>
			<tr class="collapsed_row"><td colspan="<?php echo $list_total_cols; ?>"></td></tr>
		<?php endif; ?>

		<?php foreach ($this->rows as $i => $row) :
			$row->canCheckin   = empty($row->checked_out) || $row->checked_out == $user->id || $canCheckinRecords;
			$row->canEdit      = $canManage;
			$row->canEditState = $canManage;
			$row->canDelete    = $canManage;

			$content = $this->contentRows[$row->content_id] ?? null;
			$text    = trim((string) $row->text);
			$author  = $row->author_name ?: $row->name;
			$parent  = (int) $row->parent_id ? ($row->parent_author_name ?: $row->parent_name ?: Text::_('FLEXI_DC_GUEST')) : '';
			$translations = $this->translations[(int) $row->id] ?? array();

			// Threads view: a reply is indented under its comment, a thread starts with a separator
			$row_class = 'row' . ($i % 2);

			if ($this->filter_view === 'threads')
			{
				$row_class .= !empty($row->fc_thread_start) ? ' fc-dc-thread-start' : '';
				$row_class .= (int) $row->parent_id ? ' fc-dc-is-reply' : '';
				$row_class .= (int) $row->parent_id && empty($row->fc_parent_shown) ? ' fc-dc-orphan' : '';
			}
			?>
		<tr class="<?php echo $row_class; ?>" style="--fc-dc-depth: <?php echo max(1, min(6, (int) $row->depth)); ?>">
			<td class="col_cb" data-col="cb"><?php echo HTMLHelper::_($hlpname . '.grid_id', $i, $row->id); ?></td>

			<td class="col_status" data-col="status">
				<div class="btn-group fc-group">
					<?php
					echo HTMLHelper::_($hlpname . '.statebutton', $row, $i);
					echo HTMLHelper::_($hlpname . '.preview', $content, '_blank', $i, '#fcdc-c-' . (int) $row->id);
					?>
				</div>
			</td>

			<td class="col_title smaller" data-col="text">
				<div class="fc-dc-text">
					<?php if ($parent !== '') : ?>
					<div class="fc-dc-reply-to"><span class="icon-undo-2" aria-hidden="true"></span> <?php echo $e(Text::sprintf('FLEXI_DC_REPLY_TO', $parent)); ?></div>
					<?php endif; ?>
					<?php if ((int) $row->is_official) : ?>
					<span class="badge fc-dc-official"><?php echo $e(Text::_('FLEXI_DC_COL_OFFICIAL')); ?></span>
					<?php endif; ?>
					<div class="fc-review-title">
					<?php
					/**
					 * An edit pencil or a check-in button, and the text with an edit link (as the titles of the reviews)
					 */
					echo '<span class="fc-review-title-icon">' . HTMLHelper::_($hlpname . '.checkedout', $row, $user, $i) . '</span>';
					// The start of the text, without its BBCode
				$title_row       = clone $row;
				$title_row->text = FlexicontentDiscussionBBCode::plain($row->text);
				echo '<span class="fc-review-title-text">' . HTMLHelper::_($hlpname . '.edit_link', $title_row, $i, $row->canEdit) . '</span>';

					// Reply: the edit form of a new reply to the comment
					if ($row->canEdit && (int) $row->state !== -2 && in_array((int) $row->field_id, $this->reply_fields, true)) :
						$reply_label = $e(Text::_('FLEXI_DC_REPLY'));
					?>
					<span class="fc-review-title-peek fc-dc-reply-btn">
						<a href="index.php?option=com_flexicontent&amp;task=discussions.add&amp;parent_id=<?php echo (int) $row->id; ?>" class="fc-review-peek-btn" title="<?php echo $reply_label; ?>" aria-label="<?php echo $reply_label; ?>"><span class="fa fa-reply" aria-hidden="true"></span></a>
					</span>
					<?php
					endif;

					/**
					 * Quick view of the text, without opening the edit form: the original, followed by its translations
					 */
					if ($text !== '') :
						$peek_versions = array(array('language' => (string) $row->language, 'text' => $text, 'status' => '', 'engine' => ''));
						$multilang     = in_array((int) $row->field_id, $this->multilang_fields, true);

						foreach ($multilang ? $this->languages : array() as $tag => $language)
						{
							$translation = $translations[$tag] ?? null;

							if ($translation && !FlexicontentCommentTranslations::sameLanguage((string) $row->language, $tag))
							{
								$peek_versions[] = array('language' => $tag, 'text' => (string) $translation->text,
									'status' => FlexicontentCommentTranslations::status($row, $translation), 'engine' => (string) ($translation->engine ?? ''));
							}
						}

						$peek_label = $e(Text::_('FLEXI_DC_PEEK'));
					?>
					<span class="fc-review-title-peek">
						<button type="button" class="fc-review-peek-btn" aria-expanded="false" title="<?php echo $peek_label; ?>" aria-label="<?php echo $peek_label; ?>" onclick="return fcDiscussionPeek(this);"><span class="fa fa-eye" aria-hidden="true"></span></button>
						<template>
							<div class="fc-review-peek">
							<?php foreach ($peek_versions as $n => $version) : ?>
								<?php
								// The original is on the left, on the right one translation at a time is displayed, chosen by its language
								if ($n === 1) : ?>
								<div class="fc-review-peek-translations">
									<?php if (count($peek_versions) > 2) : ?>
									<div class="fc-review-peek-langs" role="group" aria-label="<?php echo $e(Text::_('FLEXI_REVIEW_TRANSLATIONS')); ?>">
										<?php foreach (array_slice($peek_versions, 1) as $m => $choice) :
											$choice_language = $this->languages[$choice['language']];
										?>
										<button type="button" class="fc-review-peek-lang badge <?php echo $choice['status'] === 'ok' ? 'bg-success' : 'bg-warning text-dark'; ?>" data-language="<?php echo $e($choice['language']); ?>"
											aria-pressed="<?php echo $m ? 'false' : 'true'; ?>" title="<?php echo $e($choice_language->title . ': ' . Text::_('FLEXI_REVIEW_TRANSLATION_' . strtoupper($choice['status']))); ?>" onclick="return fcDiscussionPeekLanguage(this);"><?php echo $e(strtoupper($choice_language->sef)); ?></button>
										<?php endforeach; ?>
									</div>
									<?php endif; ?>
								<?php endif; ?>
								<div class="fc-review-peek-version"<?php echo $n ? ' data-language="' . $e($version['language']) . '"' : ''; ?><?php echo $n > 1 ? ' hidden' : ''; ?>>
									<?php if ($multilang) : ?>
									<div class="fc-review-peek-head">
										<strong><?php echo $e(isset($this->languages[$version['language']]) ? $this->languages[$version['language']]->title : Text::_('FLEXI_REVIEW_FILTER_NO_LANGUAGE')); ?></strong>
										<?php if ($version['status'] !== '') : ?>
										<span class="badge <?php echo $version['status'] === 'ok' ? 'bg-success' : 'bg-warning text-dark'; ?>"><?php echo Text::_('FLEXI_REVIEW_TRANSLATION_' . strtoupper($version['status'])); ?></span>
										<?php endif; ?>
										<?php if ($version['engine'] !== '') : ?>
										<span class="badge bg-primary"><?php echo $e(Text::sprintf('FLEXI_REVIEW_TRANSLATION_MACHINE', FlexicontentTranslator::getLabel($version['engine']))); ?></span>
										<?php endif; ?>
									</div>
									<?php endif; ?>
									<div<?php echo $version['language'] !== '' ? ' lang="' . $e($version['language']) . '"' : ''; ?>><?php echo nl2br($e($version['text'])); ?></div>
								</div>
							<?php endforeach; ?>
							<?php if (count($peek_versions) > 1) : ?>
								</div>
							<?php endif; ?>
							</div>
						</template>
					</span>
					<?php endif; ?>
					</div>
				</div>
			</td>

			<td class="left" data-col="item">
				<?php if ($content) :
					// As in the reviews manager: a pencil that opens the item form (if the item can be edited), the title shows the comments of the item
					$canEditItem = $user->authorise('core.edit', 'com_content.article.' . (int) $content->id)
						|| ($user->authorise('core.edit.own', 'com_content.article.' . (int) $content->id) && (int) $content->created_by === (int) $user->id);
				?>
					<div class="fc-review-title">
						<?php if ($canEditItem) : ?>
						<span class="fc-review-title-icon"><a href="index.php?option=com_flexicontent&amp;task=items.edit&amp;view=item&amp;id=<?php echo (int) $content->id; ?>" class="<?php echo $this->tooltip_class; ?>" title="<?php echo $e(Text::_('FLEXI_EDIT_ITEM')); ?>" aria-label="<?php echo $e(Text::_('FLEXI_EDIT_ITEM')); ?>"><span class="icon-pencil" aria-hidden="true"></span></a></span>
						<?php endif; ?>
						<span class="fc-review-title-text"><a href="#" onclick="return fcDiscussionShow('item', <?php echo (int) $row->content_id; ?>);" class="<?php echo $this->tooltip_class; ?>" title="<?php echo $e(Text::_('FLEXI_DC_SHOW_ITEM_COMMENTS')); ?>"><?php echo $e($content->title); ?></a></span>
					</div>
				<?php else : ?>
					<?php echo (int) $row->content_id ?: '-'; ?>
				<?php endif; ?>
			</td>

			<td class="left small" data-col="field"><?php echo $e($row->field_label !== null ? Text::_($row->field_label) : $row->field_id); ?></td>

			<td class="center" data-col="replies">
				<?php $thread = (int) $row->thread_id ?: (int) $row->id; ?>
				<a href="#" onclick="return fcDiscussionShow('thread', <?php echo $thread; ?>);" class="badge bg-secondary <?php echo $this->tooltip_class; ?>" title="<?php echo $e(Text::_('FLEXI_DC_SHOW_THREAD')); ?>"><?php echo (int) $row->replies; ?></a>
			</td>

			<td class="center" data-col="approved"><?php echo HTMLHelper::_($hlpname . '.approved', $row, $i); ?></td>

			<td class="center nowrap" data-col="likes">
				<?php
				// Likes / dislikes of the comment, as the 'helpful' votes of the reviews manager (nothing is displayed if there are no votes)
				if ((int) $row->likes || (int) $row->dislikes)
				{
					echo '<span class="badge ' . $this->tooltip_class . '" style="color:white; margin: 0;" title="'
						. $e(Text::sprintf('FLEXI_DC_LIKES_TIP', (int) $row->likes, (int) $row->dislikes)) . '">'
						. (int) $row->likes . '/' . (int) $row->dislikes . '</span>';
				}
				?>
			</td>

			<td class="center" data-col="author">
				<?php
				echo $e($author !== '' ? $author : Text::_('FLEXI_DC_GUEST'));
				echo !(int) $row->user_id ? ' <span class="badge bg-secondary">' . $e(Text::_('FLEXI_DC_GUEST')) . '</span>' : '';
				echo $row->ip !== '' ? '<div class="fc-dc-meta">' . $e($row->ip) . '</div>' : '';
				?>
			</td>

			<td class="center hidden-phone" data-col="email"><?php echo $e($row->email); ?></td>

			<td class="col_lang small nowrap" data-col="lang">
				<?php echo $row->language !== '' ? HTMLHelper::_($hlpname . '.lang_display', $row, $i, $this->langs, $use_icon = 2) : '-'; ?>
			</td>

			<?php if ($this->multilang_fields) : ?>
			<td class="center" data-col="translations">
				<?php
				/**
				 * One badge per other language (as in the reviews manager): up to date, outdated / incomplete, or missing translation,
				 * it opens the translation in the edit form. Fields without multilingual comments: -
				 */
				if (!in_array((int) $row->field_id, $this->multilang_fields, true) || trim((string) $row->text) === '')
				{
					echo '-';
				}
				else
				{
					$badge = array(
						'ok'         => 'bg-success',
						'outdated'   => 'bg-warning text-dark',
						'incomplete' => 'bg-warning text-dark',
						'none'       => 'bg-light text-muted border',
					);

					foreach ($this->languages as $tag => $language)
					{
						if (FlexicontentCommentTranslations::sameLanguage($tag, (string) $row->language))
						{
							continue;
						}

						$status = FlexicontentCommentTranslations::status($row, $translations[$tag] ?? null);

						$class = 'badge ' . $badge[$status] . ' ' . $this->tooltip_class;
						$title = $e($language->title . ': ' . Text::_('FLEXI_REVIEW_TRANSLATION_' . strtoupper($status)));
						$label = $e(strtoupper($language->sef));

						// As in the reviews manager: it opens the translation in the edit form
						echo $row->canEdit && $row->canCheckin
							? '<a class="' . $class . '" style="margin: 1px;" title="' . $title . '" href="index.php?option=com_flexicontent&amp;task=discussions.edit&amp;view=discussion&amp;id=' . (int) $row->id . '#translation-' . $e($tag) . '">' . $label . '</a>'
							: '<span class="' . $class . '" style="margin: 1px;" title="' . $title . '">' . $label . '</span>';
					}
				}
				?>
			</td>
			<?php endif; ?>

			<td class="center hidden-phone" data-col="created">
				<?php echo $row->submit_date && strpos($row->submit_date, '0000') !== 0 && strpos($row->submit_date, '1000') !== 0
					? HTMLHelper::_('date', $row->submit_date, $date_format) : '-'; ?>
			</td>

			<td class="col_id center hidden-phone" data-col="id"><?php echo (int) $row->id; ?></td>
		</tr>
		<?php endforeach; ?>
	</tbody>
	</table>
	<script>window.fcTableTools && fcTableTools.init('adminListTableFC<?php echo $this->view; ?>');</script>

	<div><?php echo $pagination_footer; ?></div>

	<input type="hidden" name="newstate" id="newstate" value="" />
	<input type="hidden" name="boxchecked" value="0" />
	<input type="hidden" name="option" value="<?php echo $this->option; ?>" />
	<input type="hidden" name="controller" value="<?php echo $this->view; ?>" />
	<input type="hidden" name="view" value="<?php echo $this->view; ?>" />
	<input type="hidden" name="task" value="" />
	<input type="hidden" id="filter_view" name="filter_view" value="<?php echo $e($this->filter_view); ?>" />
	<input type="hidden" id="filter_thread" name="filter_thread" value="<?php echo (int) $this->filter_thread ?: ''; ?>" />
	<input type="hidden" id="filter_order" name="filter_order" value="<?php echo $e($this->lists['order']); ?>" />
	<input type="hidden" id="filter_order_Dir" name="filter_order_Dir" value="<?php echo $e($this->lists['order_Dir']); ?>" />
	<input type="hidden" name="fcform" value="1" />
	<?php echo HTMLHelper::_('form.token'); ?>

	</div>
</div>

</form>
</div>
