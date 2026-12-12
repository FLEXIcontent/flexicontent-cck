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
use Joomla\CMS\Session\Session;

$e = function ($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};

$stats = $this->stats;

$texts = array();

foreach (array('IMPORT_RUNNING', 'IMPORT_PROGRESS', 'IMPORT_LINKING', 'IMPORT_DONE', 'IMPORT_SKIPPED', 'IMPORT_FAILED', 'IMPORT_UNDO_CONFIRM', 'IMPORT_UNDONE',
	'IMPORT_SKIP_IMPORTED', 'IMPORT_SKIP_NO_ITEM', 'IMPORT_SKIP_EMPTY', 'IMPORT_SKIP_UNPUBLISHED') as $key)
{
	$texts[$key] = Text::_('FLEXI_DC_' . $key);
}

Factory::getApplication()->getDocument()->addScriptOptions('flexicontent.dcimport', array(
	'url'   => 'index.php?option=com_flexicontent&task=discussions.',
	'token' => Session::getFormToken(),
	'text'  => $texts,
));
?>

<div id="flexicontent" class="flexicontent">
<div class="row">
<div class="col-md-12" style="max-width: 900px;">

	<p><?php echo $e(Text::_('FLEXI_DC_IMPORT_INTRO')); ?></p>

	<?php if (!$this->available) : ?>
		<div class="alert alert-warning"><?php echo $e(Text::_('FLEXI_DC_IMPORT_NO_JCOMMENT')); ?></div>
	<?php elseif (!$this->fields) : ?>
		<div class="alert alert-warning"><?php echo $e(Text::_('FLEXI_DC_IMPORT_NO_FIELD')); ?></div>
	<?php else : ?>

	<table class="table table-sm" style="max-width: 520px;">
		<tbody>
			<tr><th scope="row"><?php echo $e(Text::_('FLEXI_DC_IMPORT_STAT_TOTAL')); ?></th><td><?php echo (int) $stats['total']; ?></td></tr>
			<tr><th scope="row"><?php echo $e(Text::_('FLEXI_DC_IMPORT_STAT_ITEMS')); ?></th><td><?php echo (int) $stats['items']; ?></td></tr>
			<tr><th scope="row"><?php echo $e(Text::_('FLEXI_DC_IMPORT_STAT_REPLIES')); ?></th><td><?php echo (int) $stats['replies']; ?></td></tr>
			<tr><th scope="row"><?php echo $e(Text::_('FLEXI_DC_IMPORT_STAT_UNPUBLISHED')); ?></th><td><?php echo (int) $stats['unpublished']; ?></td></tr>
			<tr><th scope="row"><?php echo $e(Text::_('FLEXI_DC_IMPORT_STAT_IMPORTED')); ?></th><td id="fcdc-import-imported"><?php echo (int) $stats['imported']; ?></td></tr>
		</tbody>
	</table>

	<form id="fcdc-import-form" onsubmit="return false;">
		<div class="mb-3" style="max-width: 520px;">
			<label class="form-label" for="fcdc-import-field"><?php echo $e(Text::_('FLEXI_DC_IMPORT_FIELD')); ?></label>
			<select id="fcdc-import-field" class="form-select">
				<?php foreach ($this->fields as $field) :
					$params = json_decode((string) $field->attribs, true) ?: array();
					$mode   = ($params['dc_mode'] ?? 'comments') === 'questions' ? 'FLEXI_DC_CFG_MODE_QUESTIONS' : 'FLEXI_DC_CFG_MODE_COMMENTS';
					?>
					<option value="<?php echo (int) $field->id; ?>"><?php echo $e(Text::_($field->label) . ' (' . Text::_($mode) . ', #' . (int) $field->id . ')'); ?></option>
				<?php endforeach; ?>
			</select>
			<div class="form-text"><?php echo $e(Text::_('FLEXI_DC_IMPORT_FIELD_DESC')); ?></div>
		</div>

		<div class="form-check mb-2">
			<input class="form-check-input" type="checkbox" id="fcdc-import-unpublished" checked>
			<label class="form-check-label" for="fcdc-import-unpublished"><?php echo $e(Text::_('FLEXI_DC_IMPORT_UNPUBLISHED')); ?></label>
		</div>
		<div class="form-check mb-3">
			<input class="form-check-input" type="checkbox" id="fcdc-import-votes" checked>
			<label class="form-check-label" for="fcdc-import-votes"><?php echo $e(Text::_('FLEXI_DC_IMPORT_VOTES')); ?></label>
		</div>

		<button type="button" class="btn btn-primary" id="fcdc-import-start"><span class="icon-upload" aria-hidden="true"></span> <?php echo $e(Text::_('FLEXI_DC_IMPORT_START')); ?></button>
		<button type="button" class="btn btn-outline-danger" id="fcdc-import-undo"<?php echo (int) $stats['imported'] ? '' : ' hidden'; ?>><span class="icon-trash" aria-hidden="true"></span> <?php echo $e(Text::_('FLEXI_DC_IMPORT_UNDO')); ?></button>
	</form>

	<div id="fcdc-import-status" class="mt-3" role="status" aria-live="polite"></div>

	<p class="text-muted small mt-3"><?php echo $e(Text::_('FLEXI_DC_IMPORT_NOTES')); ?></p>

	<script>
	(function () {
		var opts = Joomla.getOptions('flexicontent.dcimport');
		var status = document.getElementById('fcdc-import-status');
		var startBtn = document.getElementById('fcdc-import-start');
		var undoBtn = document.getElementById('fcdc-import-undo');
		var t = function (key) { return opts.text[key] || key; };

		function post(task, values) {
			var body = new FormData();
			body.append(opts.token, '1');
			Object.keys(values || {}).forEach(function (key) { body.append(key, values[key]); });
			return fetch(opts.url + task, { method: 'POST', body: body, credentials: 'same-origin' })
				.then(function (response) { return response.json(); })
				.then(function (data) { if (data.error) throw new Error(data.error); return data; });
		}

		function show(text, type) {
			status.className = 'mt-3 alert alert-' + type;
			status.textContent = text;
		}

		function busy(on) {
			startBtn.disabled = on;
			undoBtn.disabled = on;
		}

		startBtn.addEventListener('click', function () {
			var values = {
				field_id: document.getElementById('fcdc-import-field').value,
				unpublished: document.getElementById('fcdc-import-unpublished').checked ? 1 : 0,
				votes: document.getElementById('fcdc-import-votes').checked ? 1 : 0,
				after: 0
			};
			var read = 0, imported = 0, skipped = { imported: 0, no_item: 0, empty: 0, unpublished: 0 };

			busy(true);
			show(t('IMPORT_RUNNING'), 'info');

			function step() {
				return post('importjc', values).then(function (data) {
					read += data.read;
					imported += data.imported;
					Object.keys(skipped).forEach(function (key) { skipped[key] += (data.skipped || {})[key] || 0; });
					values.after = data.last;
					show(t('IMPORT_PROGRESS').replace('%1', read).replace('%2', imported), 'info');

					return data.done ? null : step();
				});
			}

			step().then(function () {
				show(t('IMPORT_LINKING'), 'info');
				return post('importjcfinalize');
			}).then(function (links) {
				var lines = [t('IMPORT_DONE').replace('%1', imported).replace('%2', links.replies).replace('%3', links.top)];
				var reasons = { imported: 'IMPORT_SKIP_IMPORTED', no_item: 'IMPORT_SKIP_NO_ITEM', empty: 'IMPORT_SKIP_EMPTY', unpublished: 'IMPORT_SKIP_UNPUBLISHED' };

				Object.keys(reasons).forEach(function (key) {
					if (skipped[key]) lines.push(t(reasons[key]).replace('%1', skipped[key]));
				});

				show(lines.join('\n'), 'success');
				status.style.whiteSpace = 'pre-line';
				var counter = document.getElementById('fcdc-import-imported');
				counter.textContent = parseInt(counter.textContent, 10) + imported;
				undoBtn.hidden = !parseInt(counter.textContent, 10);
			}).catch(function (error) {
				show(t('IMPORT_FAILED').replace('%1', error.message), 'danger');
			}).finally(function () {
				busy(false);
			});
		});

		undoBtn.addEventListener('click', function () {
			if (!window.confirm(t('IMPORT_UNDO_CONFIRM'))) return;

			busy(true);
			post('importjcundo').then(function (data) {
				show(t('IMPORT_UNDONE').replace('%1', data.removed), 'success');
				document.getElementById('fcdc-import-imported').textContent = '0';
				undoBtn.hidden = true;
			}).catch(function (error) {
				show(t('IMPORT_FAILED').replace('%1', error.message), 'danger');
			}).finally(function () {
				busy(false);
			});
		});
	})();
	</script>

	<?php endif; ?>

</div>
</div>
</div>
