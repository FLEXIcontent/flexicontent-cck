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

$form = $this->form;
?>

<div id="flexicontent" class="flexicontent">
<form action="index.php" method="post" name="adminForm" id="adminForm" class="form-validate form-horizontal">

	<?php
	if (!\Joomla\CMS\Factory::getApplication()->isClient('administrator') || \Joomla\CMS\Factory::getApplication()->input->getCmd('tmpl') === 'component')
	{
		echo \Joomla\CMS\Toolbar\Toolbar::getInstance('toolbar')->render();
		echo '<div class="fcclear"></div><br><br>';
	}

	$has_translations = !empty($this->translation_languages);
	$no_title         = flexicontent_html::reviewsNoTitle();
	?>

	<style>
		/* The buttons have their own icon, without the one that the admin template adds to links opening a new tab */
		a.fc-review-link[target="_blank"]::before { content: none !important; }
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
		.fc-review-translations input[type="text"], .fc-review-translations textarea { width: 100%; }
	</style>
	<?php endif; ?>

	<div class="<?php echo $has_translations ? 'fc-review-columns' : ''; ?>">
	<div class="<?php echo $has_translations ? 'fc-review-column' : ''; ?>">

	<?php
	$fieldSets = $this->form->getFieldsets();
	foreach ($fieldSets as $name => $fieldSet) :

		//$label = !empty($fieldSet->label) ? $fieldSet->label : 'COM_FLEXICONTENT_'.$name.'_FIELDSET_LABEL';
		//echo '<h2>' . \Joomla\CMS\Language\Text::_($label) . '</h2>';
	?>

	<table class="fc-form-tbl">

		<?php foreach ($this->form->getFieldset($name) as $field) : ?>
			<?php if ($field->hidden): ?>
				<tr style="display:none !important;">
					<td colspan="2"><?php echo $field->input; ?></td>
				</tr>
			<?php else: ?>
			<tr>
				<td class="key">
					<?php echo $field->label; ?>
				</td>
				<td>
					<?php
					// Instead of the bare id: who or what it is, with links
					$info = null;

					if ($field->fieldname === 'content_id' && $this->reviewed_item)
					{
						$item = $this->reviewed_item;
						$info = (object) array(
							'title'   => $item->title,
							'details' => 'ID ' . $item->id . ($item->language !== '*' ? ', ' . $item->language : ''),
							'links'   => array(
								array($item->edit_url, 'btn-outline-primary', 'icon-pencil', 'FLEXI_EDIT_ITEM'),
								array($item->site_url, 'btn-outline-secondary', 'icon-screen', 'FLEXI_REVIEW_VIEW_ON_SITE'),
							),
						);
					}
					elseif ($field->fieldname === 'user_id' && $this->reviewer)
					{
						$reviewer = $this->reviewer;
						$info = (object) array(
							'title'   => $reviewer->found ? $reviewer->name : \Joomla\CMS\Language\Text::_($reviewer->id ? 'FLEXI_REVIEW_USER_NOT_FOUND' : 'FLEXI_GUEST'),
							'details' => $reviewer->id ? 'ID ' . $reviewer->id . ($reviewer->found ? ', ' . $reviewer->username : '') : '',
							'links'   => array(
								array($reviewer->edit_url, 'btn-outline-primary', 'icon-pencil', 'FLEXI_REVIEW_EDIT_USER'),
							),
						);
					}
					?>
					<?php if ($info) : ?>
						<div>
							<strong><?php echo htmlspecialchars($info->title, ENT_QUOTES, 'UTF-8'); ?></strong>
							<small class="text-muted"><?php echo htmlspecialchars($info->details, ENT_QUOTES, 'UTF-8'); ?></small>
						</div>
						<div style="display:flex; flex-wrap:wrap; gap:8px; margin:6px 0;">
							<?php /* New tabs: the review form stays open, with its unsaved changes */ ?>
							<?php foreach ($info->links as list($url, $class, $icon, $label)) : ?>
								<?php if ($url) : ?>
							<a class="btn btn-sm fc-review-link <?php echo $class; ?>" target="_blank" href="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>">
								<span class="<?php echo $icon; ?>" style="margin-inline-end:6px;" aria-hidden="true"></span><?php echo \Joomla\CMS\Language\Text::_($label); ?>
							</a>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>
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
	 * Translations of the title and the text, one block per content language other than the language of the original
	 */
	if ($has_translations) :
		$status_badge = array('ok' => 'bg-success', 'outdated' => 'bg-warning text-dark', 'incomplete' => 'bg-warning text-dark', 'none' => 'bg-secondary');
	?>

	<div class="fc-review-column fc-review-translations">
	<h3><?php echo \Joomla\CMS\Language\Text::_('FLEXI_REVIEW_TRANSLATIONS'); ?></h3>
	<p class="text-muted"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_REVIEW_TRANSLATIONS_DESC'); ?></p>
	<p>
		<button type="button" class="btn btn-outline-primary" onclick="fcTranslate.form(); return false;">
			<span class="fa fa-language" style="margin-inline-end:6px;" aria-hidden="true"></span><?php echo \Joomla\CMS\Language\Text::_('FLEXI_REVIEW_TRANSLATE_OTHERS'); ?>
		</button>
	</p>

	<?php foreach ($this->translation_languages as $tag => $language) :
		$translation = $this->translations[$tag];
		$tag_esc     = htmlspecialchars($tag, ENT_QUOTES, 'UTF-8');
		$input_id    = 'review_translation_' . $tag_esc;
		$input_name  = 'review_translations[' . $tag_esc . ']';
	?>

	<details id="translation-<?php echo $tag_esc; ?>" class="mb-2 fc-translation" data-language="<?php echo $tag_esc; ?>" <?php echo $translation->status !== 'none' ? 'open' : ''; ?>>
		<summary>
			<strong><?php echo htmlspecialchars($language->title, ENT_QUOTES, 'UTF-8'); ?></strong>
			<span class="badge <?php echo $status_badge[$translation->status]; ?>"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_REVIEW_TRANSLATION_' . strtoupper($translation->status)); ?></span>
			<?php if (!empty($translation->engine)) : ?>
			<span class="badge bg-info fc-translation-engine"><?php echo htmlspecialchars(\Joomla\CMS\Language\Text::sprintf('FLEXI_REVIEW_TRANSLATION_MACHINE', FlexicontentTranslator::getLabel($translation->engine)), ENT_QUOTES, 'UTF-8'); ?></span>
			<?php endif; ?>
		</summary>

		<?php /* Set by the translate button: the values are a machine translation of the current original */ ?>
		<input type="hidden" name="<?php echo $input_name; ?>[engine]" value="" data-machine="engine" />
		<input type="hidden" name="<?php echo $input_name; ?>[uptodate]" value="" data-machine="uptodate" />
		<input type="hidden" name="<?php echo $input_name; ?>[loaded]" value="<?php echo $translation->loaded; ?>" />

		<?php /* Reviews without title: the stored title of the translation is kept */ ?>
		<?php if ($no_title) : ?>
		<input type="hidden" name="<?php echo $input_name; ?>[title]" value="<?php echo htmlspecialchars($translation->title, ENT_COMPAT, 'UTF-8'); ?>" />
		<?php endif; ?>

		<table class="fc-form-tbl">
			<?php if (!$no_title) : ?>
			<tr>
				<td class="key"><label class="fc-prop-lbl" for="<?php echo $input_id; ?>_title"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_REVIEW_TITLE'); ?></label></td>
				<td>
					<input type="text" class="form-control" maxlength="255" lang="<?php echo $tag_esc; ?>" id="<?php echo $input_id; ?>_title" name="<?php echo $input_name; ?>[title]"
						value="<?php echo htmlspecialchars($translation->title, ENT_COMPAT, 'UTF-8'); ?>" />
				</td>
			</tr>
			<?php endif; ?>
			<tr>
				<td class="key"><label class="fc-prop-lbl" for="<?php echo $input_id; ?>_text"><?php echo \Joomla\CMS\Language\Text::_('FLEXI_REVIEW_TEXT'); ?></label></td>
				<td>
					<textarea class="form-control" rows="8" cols="80" lang="<?php echo $tag_esc; ?>" id="<?php echo $input_id; ?>_text" name="<?php echo $input_name; ?>[text]"><?php echo htmlspecialchars($translation->text, ENT_COMPAT, 'UTF-8'); ?></textarea>
					<?php if ($translation->status === 'outdated') : ?>
					<label style="display:block;margin-top:6px;">
						<input type="checkbox" name="<?php echo $input_name; ?>[uptodate]" value="1" />
						<?php echo \Joomla\CMS\Language\Text::_('FLEXI_REVIEW_TRANSLATION_CONFIRM'); ?>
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

	<?php echo \Joomla\CMS\HTML\HTMLHelper::_( 'form.token' ); ?>
	<input type="hidden" name="option" value="com_flexicontent" />
	<input type="hidden" name="controller" value="reviews" />
	<input type="hidden" name="view" value="review" />
	<input type="hidden" name="task" value="" />
	<input type="hidden" name="tmpl" value="<?php echo $this->_tmpl; ?>" />

</form>
</div>
<div style="margin-bottom:24px;"></div>

<script>
// A selected user (reviewer) provides the email (his account email), so the email field is cleared and disabled
(function ()
{
	var userInput = document.querySelector('[name="jform[user_id]"]');
	var email = document.getElementById('jform_email');
	var guestName = document.getElementById('jform_name');

	// Only when creating a review (otherwise the reviewer is shown as read-only text)
	if (!userInput || !email || userInput.type !== 'hidden') return;

	var last = null;

	function syncEmail()
	{
		var hasUser = parseInt(userInput.value, 10) > 0;
		if (hasUser === last) return;
		last = hasUser;

		if (hasUser) { email.value = ''; email.disabled = true; if (guestName) { guestName.value = ''; guestName.disabled = true; } }
		else { email.disabled = false; if (guestName) guestName.disabled = false; }
	}

	userInput.addEventListener('change', syncEmail);
	setInterval(syncEmail, 300);
	syncEmail();
})();
</script>

<script>
// A link to a translation (reviews list) opens its block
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
//keep session alive while editing
\Joomla\CMS\HTML\HTMLHelper::_('behavior.keepalive');
?>