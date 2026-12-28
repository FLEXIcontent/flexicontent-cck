<?php
defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\HTML\HTMLHelper;

$remove = in_array($this->imageIndexStatus, ['installed', 'incompatible'], true);
$task = $remove ? 'removeimageusageindex' : 'installimageusageindex';
?>
<div class="p-3">
	<p><?php echo Text::_('FLEXI_IMAGE_INDEX_INFO'); ?></p>
	<?php if ($this->imageIndexStatus !== 'available') : ?>
		<p><?php echo Text::_('FLEXI_IMAGE_INDEX_' . strtoupper($this->imageIndexStatus)); ?></p>
	<?php endif; ?>
	<?php if ($this->imageIndexStatus === 'available' || $remove) : ?>
		<form method="post" action="index.php?option=com_flexicontent&amp;task=flexicontent.<?php echo $task; ?>&amp;format=raw">
			<p class="alert alert-warning"><?php echo Text::_($remove ? 'FLEXI_IMAGE_INDEX_REMOVE_WARNING' : 'FLEXI_IMAGE_INDEX_AVAILABLE'); ?></p>
			<p>
				<label for="fc-image-index-backup" style="display: inline-block;">
					<input type="checkbox" id="fc-image-index-backup" name="backup_confirmed" value="1" required>
					<?php echo Text::_('FLEXI_DBENGINE_BACKUP_CONFIRM'); ?>
				</label>
			</p>
			<p>
				<button type="submit" class="btn <?php echo $remove ? 'btn-danger' : 'btn-primary'; ?>">
					<?php echo Text::_($remove ? 'FLEXI_IMAGE_INDEX_REMOVE' : 'FLEXI_IMAGE_INDEX_INSTALL'); ?>
				</button>
			</p>
			<?php echo HTMLHelper::_('form.token'); ?>
		</form>
	<?php endif; ?>
	<a class="btn btn-secondary mt-3" href="index.php?option=com_flexicontent&amp;view=filemanager"><?php echo Text::_('JTOOLBAR_BACK'); ?></a>
</div>
