<?php
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\Filesystem\Folder;

/** Layout choices shared by the field editor's file and grouped layout selectors. */
final class FlexicontentFieldLayoutFiles
{
	public static function overrideDirectory($directory)
	{
		$relative = trim(str_replace('\\', '/', $directory), '/');
		if (!preg_match('#^plugins/flexicontent_fields/([\w-]+)/tmpl(?:/([\w-]+))?$#D', $relative, $match))
		{
			return null;
		}

		return flexicontent_html::getSiteTemplate(true) . '/html/flexicontent_fields/' . $match[1]
			. (isset($match[2]) ? '/' . $match[2] : '');
	}

	public static function files($path, $filter, $override)
	{
		$files = is_dir($path) ? Folder::files($path, $filter) : array();
		if ($override && is_dir($override))
		{
			$files = array_unique(array_merge($files, Folder::files($override, $filter)));
		}

		return $files;
	}

	public static function keepStored(array &$options, $value)
	{
		if (!is_string($value) || !preg_match('/^[\w.-]+$/D', $value) || in_array($value, array_column($options, 'value'), true))
		{
			return;
		}

		$options[] = HTMLHelper::_('select.option', $value, Text::sprintf('FLEXI_LAYOUT_NOT_INSTALLED', $value));
	}
}
