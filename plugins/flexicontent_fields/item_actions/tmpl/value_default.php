<?php
// Item action buttons layout (print/email/pdf/edit/state/delete/approval)
// Rendered by plgFlexicontent_fieldsItem_actions as a field value (place in a template position).

$pdfbutton       = $pdfbutton ?? '';
$mailbutton      = $mailbutton ?? '';
$printbutton     = $printbutton ?? '';
$editbutton      = $editbutton ?? '';
$statebutton     = $statebutton ?? '';
$deletebutton    = $deletebutton ?? '';
$approvalbutton  = $approvalbutton ?? '';
$btn_grp_dropdown= !empty($btn_grp_dropdown);
$btn_grp_class   = !empty($btn_grp_class) ? $btn_grp_class : 'icon-options';
$container_class = !empty($container_class) ? ' ' . htmlspecialchars($container_class, ENT_QUOTES, 'UTF-8') : '';

if (!$pdfbutton && !$mailbutton && !$printbutton && !$editbutton && !$deletebutton && !$statebutton && !$approvalbutton)
{
	return;
}

$field->{$prop} = $field->{$prop} ?? array();

// The dropdown needs working JS: Bootstrap's dropdown script is not loaded on every site
// (Joomla 4/5 loads popover/collapse only) and legacy templates rely on data-toggle (Bs2/3).
// Add a small self-contained fallback once per page, while letting Bootstrap handle it when present.
if ($btn_grp_dropdown && empty($GLOBALS['__fc_item_actions_dropdown_assets']))
{
	$GLOBALS['__fc_item_actions_dropdown_assets'] = 1;

	if (!defined('FLEXI_NO_SITE_ASSETS')) $document->addStyleDeclaration('
		.buttons.fc-item-actions .dropdown-menu {
			display: none;
			top: 100% !important;
			bottom: auto !important;
			left: 0 !important;
			right: auto !important;
		}
		.buttons.fc-item-actions.show > .dropdown-menu,
		.buttons.fc-item-actions.open > .dropdown-menu { display: block; }
	');

	if (!defined('FLEXI_NO_SITE_ASSETS')) $document->addScriptDeclaration("
		(function () {
			if (window.bootstrap && window.bootstrap.Dropdown) return;

			function closeAll(except) {
				document.querySelectorAll('.buttons.fc-item-actions').forEach(function (container) {
					if (container === except) return;
					container.classList.remove('show', 'open');
					var toggle = container.querySelector('.dropdown-toggle');
					if (toggle) toggle.setAttribute('aria-expanded', 'false');
				});
			}

			document.addEventListener('click', function (e) {
				var toggle = e.target.closest ? e.target.closest('.buttons.fc-item-actions > .dropdown-toggle') : null;
				if (toggle) {
					e.preventDefault();
					e.stopPropagation();
					var container = toggle.parentElement;
					var isOpen = container.classList.contains('show') || container.classList.contains('open');
					closeAll(container);
					container.classList.toggle('show', !isOpen);
					container.classList.toggle('open', !isOpen);
					toggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
					return;
				}
				if (!e.target.closest('.buttons.fc-item-actions')) closeAll(null);
			});
		})();
	");
}

ob_start();

if ($btn_grp_dropdown) : ?>
	<div class="buttons btn-group fc-item-actions<?php echo $container_class; ?>">
		<button type="button" class="btn dropdown-toggle" data-bs-toggle="dropdown" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
			<span class="<?php echo htmlspecialchars($btn_grp_class, ENT_QUOTES, 'UTF-8'); ?>"></span>
		</button>
		<ul class="dropdown-menu" data-bs-popper="static" role="menu">
			<?php echo $pdfbutton      ? '<li>' . $pdfbutton . '</li>' : ''; ?>
			<?php echo $mailbutton     ? '<li>' . $mailbutton . '</li>' : ''; ?>
			<?php echo $printbutton    ? '<li>' . $printbutton . '</li>' : ''; ?>
			<?php echo $editbutton     ? '<li>' . $editbutton . '</li>' : ''; ?>
			<?php echo $deletebutton   ? '<li>' . $deletebutton . '</li>' : ''; ?>
			<?php echo $approvalbutton ? '<li>' . $approvalbutton . '</li>' : ''; ?>
		</ul>
		<?php echo $statebutton; ?>
	</div>
<?php else : ?>
	<div class="buttons<?php echo $container_class; ?>">
		<?php echo $pdfbutton; ?>
		<?php echo $mailbutton; ?>
		<?php echo $printbutton; ?>
		<?php echo $editbutton; ?>
		<?php echo $deletebutton; ?>
		<?php echo $statebutton; ?>
		<?php echo $approvalbutton; ?>
	</div>
<?php endif;

$field->{$prop}[0] = ob_get_clean();
