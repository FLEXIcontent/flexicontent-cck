<?php
defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\HTML\HTMLHelper;
?>
<div class="p-3">
	<p><?php echo Text::_('FLEXI_IMAGE_INDEX_INFO'); ?></p>
	<?php if ($this->imageIndexStatus === 'available') : ?>
		<form method="post" action="index.php?option=com_flexicontent&amp;task=flexicontent.installimageusageindex&amp;format=raw">
			<p class="alert alert-warning"><?php echo Text::_('FLEXI_IMAGE_INDEX_AVAILABLE'); ?></p>
			<label><input type="checkbox" name="backup_confirmed" value="1" required>
				<?php echo Text::_('FLEXI_DBENGINE_BACKUP_CONFIRM'); ?>
			</label>
			<button type="submit" class="btn btn-primary"><?php echo Text::_('FLEXI_IMAGE_INDEX_INSTALL'); ?></button>
			<?php echo HTMLHelper::_('form.token'); ?>
		</form>
	<?php else : ?>
		<p><?php echo Text::_('FLEXI_IMAGE_INDEX_' . strtoupper($this->imageIndexStatus)); ?></p>
	<?php endif; ?>
	<a class="btn btn-secondary mt-3" href="index.php?option=com_flexicontent&amp;view=filemanager"><?php echo Text::_('JBACK'); ?></a>
</div>
