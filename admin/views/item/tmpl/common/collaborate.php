<?php
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
?>
<form action="index.php?option=com_flexicontent&amp;task=items.collaborate&amp;tmpl=component&amp;id=<?php echo (int) $id; ?>" method="post">
	<div class="mb-3">
		<label class="form-label" for="mailto"><?php echo Text::_('FLEXI_COLLABORATE_EMAIL_TO'); ?></label>
		<input type="email" id="mailto" name="mailto" class="form-control" required value="<?php echo flexicontent_html::escape($email); ?>">
	</div>
	<div class="mb-3">
		<label class="form-label" for="subject"><?php echo Text::_('FLEXI_COLLABORATE_EMAIL_SUBJECT'); ?></label>
		<input type="text" id="subject" name="subject" class="form-control" required value="<?php echo flexicontent_html::escape($subject); ?>">
	</div>
	<div class="mb-3">
		<label class="form-label" for="desc"><?php echo Text::_('FLEXI_COLLABORATE_EMAIL_DESCRIPTION'); ?></label>
		<textarea id="desc" name="desc" class="form-control" rows="5"><?php echo flexicontent_html::escape($notes); ?></textarea>
	</div>
	<button type="submit" class="btn btn-success"><?php echo Text::_('FLEXI_COLLABORATE_SEND'); ?></button>
	<?php echo HTMLHelper::_('form.token'); ?>
</form>
