<?php
use Joomla\String\StringHelper;

if (!defined('JPATH_BASE'))
{
	define('_JEXEC', 1);
	define('DS', DIRECTORY_SEPARATOR);

	/**
	 * defines.php holds the Joomla folder that the component stored, for installations that link to these files from outside
	 * the Joomla folder. After the site was moved or copied to another folder it still names the old folder, so the stored
	 * folder is used only if it leads to this file. Otherwise the Joomla folder is the one that this file is in
	 */
	$fc_defines = file_exists('defines.php') ? 'defines.php' : realpath(__DIR__) . '/' . 'defines.php';
	$fc_stored  = null;

	// The path that this file has inside the stored folder
	if (is_file($fc_defines) && preg_match('/define\(\s*\'JPATH_BASE\'\s*,\s*\'(.*)\'\s*\)\s*;/', (string) file_get_contents($fc_defines), $fc_match))
	{
		$fc_stored = (string) @realpath(strtr($fc_match[1], array('\\\\' => '\\', '\\\'' => '\'')) . '/components/com_flexicontent/tasks/' . basename(__FILE__));
	}

	if (is_file($fc_defines) && ($fc_stored === null || (DIRECTORY_SEPARATOR === '\\' ? !strcasecmp($fc_stored, realpath(__FILE__)) : $fc_stored === realpath(__FILE__))))
	{
		require_once $fc_defines;
	}

	if (!defined('JPATH_BASE'))
	{
		define('JPATH_BASE', realpath(__DIR__.'/../../..'));
	}

	unset($fc_defines, $fc_stored, $fc_match);
}

require_once JPATH_BASE . '/../components/com_flexicontent/tasks/core.php';
