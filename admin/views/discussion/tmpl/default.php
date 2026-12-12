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
use Joomla\CMS\Language\Text;

$e = function ($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
?>

<div id="flexicontent" class="flexicontent">
<form action="index.php" method="post" name="adminForm" id="adminForm" class="form-validate form-horizontal">

	<?php
	if (Factory::getApplication()->input->getCmd('tmpl') === 'component')
	{
		echo \Joomla\CMS\Toolbar\Toolbar::getInstance('toolbar')->render();
		echo '<div class="fcclear"></div><br><br>';
	}

	$has_translations = !empty($this->translation_languages);
	?>

	<style>
		/* The buttons have their own icon, without the one that the admin template adds to links opening a new tab */
		a.fc-review-link[target="_blank"]::before { content: none !important; }
		.fc-dc-form-quote { margin: 4px 0; padding: 4px 10px; border-inline-start: 3px solid #ccc; color: #555; white-space: pre-line; }
	</style>

	<?php if ($has_translations) : ?>
	<style>
		/* Original at the left, translations at the right (below it on narrow screens) */
		.fc-review-columns { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 24px; }
		.fc-review-column { flex: 1 1 420px; min-width: 0; }
		.fc-review-column input, .fc-review-column textarea { max-width: 100%; }
		.fc-review-translations h3 { margin-top: 0; }
		.fc-review-translations table { width: 100%; }
		.fc-review-translations td.key { width: 1%; white-space: nowrap; }
		.fc-review-translations textarea { width: 100%; }
	</style>
	<?php endif; ?>

	<div class="<?php echo $has_translations ? 'fc-review-columns' : ''; ?>">
	<div class="<?php echo $has_translations ? 'fc-review-column' : ''; ?>">

	<?php foreach ($this->form->getFieldsets() as $name => $fieldSet) : ?>

	<table class="fc-form-tbl">

		<?php foreach ($this->form->getFieldset($name) as $field) : ?>
			<?php
			// Instead of the bare id: who or what it is, with links
			$info = null;

			if ($field->fieldname === 'content_id' && $this->commented_item)
			{
				$item = $this->commented_item;
				$info = (object) array(
					'title'   => $item->title,
					'details' => 'ID ' . $item->id . ($item->language !== '*' ? ', ' . $item->language : ''),
					'quote'   => '',
					'links'   => array(
						array($item->edit_url, 'btn-outline-primary', 'icon-pencil', 'FLEXI_EDIT_ITEM', true),
						array($item->site_url, 'btn-outline-secondary', 'icon-screen', 'FLEXI_REVIEW_VIEW_ON_SITE', true),
					),
				);
			}
			elseif ($field->fieldname === 'field_id' && $this->dc_field)
			{
				$info = (object) array(
					'title'   => $this->dc_field->title,
					'details' => 'ID ' . $this->dc_field->id . ', ' . $this->dc_field->mode,
					'quote'   => '',
					'links'   => array(),
				);
			}
			elseif ($field->fieldname === 'parent_id' && $this->parent_comment)
			{
				$parent = $this->parent_comment;
				$info = (object) array(
					'title'   => $parent->found ? $parent->author : Text::_('FLEXI_DC_FORM_PARENT_NOT_FOUND'),
					'details' => 'ID ' . $parent->id,
					'quote'   => $parent->text,
					// A new reply approves the comment that it answers
					'note'    => !empty($this->reply_to) && empty($parent->approved) ? Text::_('FLEXI_DC_FORM_PARENT_PENDING') : '',
					'links'   => array(
						array($parent->edit_url, 'btn-outline-primary', 'icon-pencil', 'FLEXI_DC_FORM_EDIT_PARENT', false),
					),
				);
			}
			elseif ($field->fieldname === 'user_id' && $this->author)
			{
				$author = $this->author;
				$info = (object) array(
					'title'   => $author->found ? $author->name : Text::_($author->id ? 'FLEXI_REVIEW_USER_NOT_FOUND' : 'FLEXI_GUEST'),
					'details' => $author->id ? 'ID ' . $author->id . ($author->found ? ', ' . $author->username : '') : '',
					'quote'   => '',
					'links'   => array(
						array($author->edit_url, 'btn-outline-primary', 'icon-pencil', 'FLEXI_REVIEW_EDIT_USER', true),
					),
				);
			}

			// The name and the email of a user are those of his account
			if (in_array($field->fieldname, array('name', 'email'), true) && $this->author && $this->author->id)
			{
				continue;
			}
			?>
			<?php if ($field->hidden && !$info): ?>
				<tr style="display:none !important;">
					<td colspan="2"><?php echo $field->input; ?></td>
				</tr>
			<?php else: ?>
			<tr>
				<td class="key">
					<?php echo $field->hidden ? '<label class="fc-prop-lbl">' . $e(Text::_($field->getAttribute('label'))) . '</label>' : $field->label; ?>
				</td>
				<td>
					<?php if ($info) : ?>
						<div>
							<strong><?php echo $e($info->title); ?></strong>
							<small class="text-muted"><?php echo $e($info->details); ?></small>
						</div>
						<?php if ($info->quote !== '') : ?>
						<div class="fc-dc-form-quote"><?php echo $e($info->quote); ?></div>
						<?php endif; ?>
						<?php if (!empty($info->note)) : ?>
						<div class="alert alert-warning" style="margin:6px 0; padding:6px 10px;"><?php echo $e($info->note); ?></div>
						<?php endif; ?>
						<?php if (array_filter(array_column($info->links, 0))) : ?>
						<div style="display:flex; flex-wrap:wrap; gap:8px; margin:6px 0;">
							<?php /* New tabs: the comment form stays open, with its unsaved changes */ ?>
							<?php foreach ($info->links as list($url, $class, $icon, $label, $new_tab)) : ?>
								<?php if ($url) : ?>
							<a class="btn btn-sm fc-review-link <?php echo $class; ?>"<?php echo $new_tab ? ' target="_blank"' : ''; ?> href="<?php echo $e($url); ?>">
								<span class="<?php echo $icon; ?>" style="margin-inline-end:6px;" aria-hidden="true"></span><?php echo Text::_($label); ?>
							</a>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>
						<?php endif; ?>
						<div hidden><?php echo $field->input; ?></div>
					<?php else : ?>
						<?php echo $field->input; ?>
					<?php endif; ?>
				</td>
			</tr>
			<?php endif; ?>
		<?php endforeach; ?>
	</table>

	<?php endforeach; ?>

	</div>

	<?php
	/**
	 * Translations of the text, one block per content language other than the language of the original
	 */
	if ($has_translations) :
		$status_badge = array('ok' => 'bg-success', 'outdated' => 'bg-warning text-dark', 'incomplete' => 'bg-warning text-dark', 'none' => 'bg-secondary');
	?>

	<div class="fc-review-column fc-review-translations">
	<h3><?php echo Text::_('FLEXI_REVIEW_TRANSLATIONS'); ?></h3>
	<p class="text-muted"><?php echo Text::_('FLEXI_DC_FORM_TRANSLATIONS_DESC'); ?></p>
	<p>
		<button type="button" class="btn btn-outline-primary" onclick="fcTranslate.form(); return false;">
			<span class="fa fa-language" style="margin-inline-end:6px;" aria-hidden="true"></span><?php echo Text::_('FLEXI_REVIEW_TRANSLATE_OTHERS'); ?>
		</button>
	</p>

	<?php foreach ($this->translation_languages as $tag => $language) :
		$translation = $this->translations[$tag];
		$tag_esc     = $e($tag);
		$input_id    = 'comment_translation_' . $tag_esc;
		$input_name  = 'comment_translations[' . $tag_esc . ']';
	?>

	<details id="translation-<?php echo $tag_esc; ?>" class="mb-2 fc-translation" data-language="<?php echo $tag_esc; ?>" <?php echo $translation->status !== 'none' ? 'open' : ''; ?>>
		<summary>
			<strong><?php echo $e($language->title); ?></strong>
			<span class="badge <?php echo $status_badge[$translation->status]; ?>"><?php echo Text::_('FLEXI_REVIEW_TRANSLATION_' . strtoupper($translation->status)); ?></span>
			<?php if (!empty($translation->engine)) : ?>
			<span class="badge bg-info fc-translation-engine"><?php echo $e(Text::sprintf('FLEXI_REVIEW_TRANSLATION_MACHINE', FlexicontentTranslator::getLabel($translation->engine))); ?></span>
			<?php endif; ?>
		</summary>

		<?php /* Set by the translate button: the values are a machine translation of the current original */ ?>
		<input type="hidden" name="<?php echo $input_name; ?>[engine]" value="" data-machine="engine" />
		<input type="hidden" name="<?php echo $input_name; ?>[uptodate]" value="" data-machine="uptodate" />
		<input type="hidden" name="<?php echo $input_name; ?>[loaded]" value="<?php echo $translation->loaded; ?>" />

		<table class="fc-form-tbl">
			<tr>
				<td class="key"><label class="fc-prop-lbl" for="<?php echo $input_id; ?>_text"><?php echo Text::_('FLEXI_DC_COL_TEXT'); ?></label></td>
				<td>
					<textarea class="form-control" rows="8" cols="80" lang="<?php echo $tag_esc; ?>" id="<?php echo $input_id; ?>_text" name="<?php echo $input_name; ?>[text]"><?php echo htmlspecialchars($translation->text, ENT_COMPAT, 'UTF-8'); ?></textarea>
					<?php if ($translation->status === 'outdated') : ?>
					<label style="display:block;margin-top:6px;">
						<input type="checkbox" name="<?php echo $input_name; ?>[uptodate]" value="1" />
						<?php echo Text::_('FLEXI_REVIEW_TRANSLATION_CONFIRM'); ?>
					</label>
					<?php endif; ?>
				</td>
			</tr>
		</table>
	</details>

	<?php endforeach; ?>
	</div>
	<?php endif; ?>

	</div>

	<?php echo \Joomla\CMS\HTML\HTMLHelper::_('form.token'); ?>
	<input type="hidden" name="option" value="com_flexicontent" />
	<input type="hidden" name="controller" value="discussions" />
	<input type="hidden" name="view" value="discussion" />
	<input type="hidden" name="task" value="" />
	<input type="hidden" name="tmpl" value="<?php echo $e($this->_tmpl); ?>" />

</form>
</div>
<div style="margin-bottom:24px;"></div>

<script>
// A selected user (author) provides the name and the email (of his account), so these fields are cleared and disabled
(function ()
{
	var userInput = document.querySelector('[name="jform[user_id]"]');
	var email = document.getElementById('jform_email');
	var guestName = document.getElementById('jform_name');

	// Only when creating a comment (otherwise the author is shown as read-only text)
	if (!userInput || !email || userInput.type !== 'hidden') return;

	var last = null;

	function syncAuthor()
	{
		var hasUser = parseInt(userInput.value, 10) > 0;
		if (hasUser === last) return;
		last = hasUser;

		if (hasUser) { email.value = ''; email.disabled = true; if (guestName) { guestName.value = ''; guestName.disabled = true; } }
		else { email.disabled = false; if (guestName) guestName.disabled = false; }
	}

	userInput.addEventListener('change', syncAuthor);
	setInterval(syncAuthor, 300);
	syncAuthor();
})();
</script>

<script>
// A link to a translation (comments list) opens its block
(function ()
{
	var block = /^#translation-[A-Za-z-]+$/.test(location.hash) ? document.querySelector(location.hash) : null;

	if (block)
	{
		block.open = true;
		block.scrollIntoView();
	}
})();
</script>

<?php
// Keep the session alive while editing
\Joomla\CMS\HTML\HTMLHelper::_('behavior.keepalive');
?>
