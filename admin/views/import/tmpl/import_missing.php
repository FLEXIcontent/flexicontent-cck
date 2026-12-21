<?php
defined('_JEXEC') or die;
?>
<form action="index.php" method="post" name="adminForm" id="adminForm">
	<div class="alert alert-danger" role="alert">
		<?php echo \Joomla\CMS\Language\Text::sprintf('FLEXI_CSV_ROWS_MISSING', (int) $this->lineno); ?>
	</div>
	<input type="hidden" name="option" value="com_flexicontent" />
	<input type="hidden" name="controller" value="import" />
	<input type="hidden" name="view" value="import" />
	<input type="hidden" name="task" value="" />
	<?php echo \Joomla\CMS\HTML\HTMLHelper::_('form.token'); ?>
</form>
