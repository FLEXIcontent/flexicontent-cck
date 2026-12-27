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

defined('_JEXEC') or die;

use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentControllerBaseAdmin' => JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'base' . DS . 'baseadmin.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

// Manually import models in case used by frontend, then models will not be autoloaded correctly via getModel('name')
require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'models' . DS . 'import.php';

/**
 * FLEXIcontent Import Controller (RAW)
 *
 * NOTE: -Only- if this controller is needed by frontend URLs, then create a derived controller in frontend 'controllers' folder
 *
 * @since 3.3
 */
class FlexicontentControllerImport extends FlexicontentControllerBaseAdmin
{
	/**
	 * Constructor
	 *
	 * @param   array   $config    associative array of configuration settings.
	 *
	 * @since 3.3
	 */
	public function __construct($config = array())
	{
		parent::__construct($config);

		// Register task aliases
	}


	function getlineno()
	{
		if (!FlexicontentHelperPerm::getPerm()->CanImport)
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
		}
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$has_zlib = function_exists("zlib_encode"); // Version_compare(PHP_VERSION, '5.4.0', '>=');

		$conf   = $session->get('csvimport_config', "", 'flexicontent');
		$conf		= unserialize($conf ? ($has_zlib ? zlib_decode(base64_decode($conf)) : base64_decode($conf)) : "");
		$lineno = $session->get('csvimport_lineno', 999999, 'flexicontent');

		if (!empty($conf))
		{
			$parsed_count = $conf['rows_count'] ?? count($conf['contents_parsed'] ?? []);
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/importrows.php';
			try
			{
				$finished = FlexicontentImportRows::finishedRow($session->get('csvimport_job', null, 'flexicontent'));
				if ($finished < (int) $lineno || $finished > $parsed_count) throw new \RuntimeException();
				$lineno = $finished;
			}
			catch (\RuntimeException $e)
			{
				jexit('fail|' . \Joomla\CMS\Language\Text::_($e->getCode() === 409 ? 'FLEXI_CSV_STEP_RUNNING' : 'FLEXI_CSV_CHECKPOINT_ERROR'));
			}
			echo 'success|' . $parsed_count . '|' . $lineno . '|' . \Joomla\CMS\Session\Session::getFormToken();
		}
		else
		{
			$has_raw = $session->get('csvimport_config', '', 'flexicontent');
			echo 'fail|conf_empty:raw_len=' . strlen($has_raw) . '|0';
		}

		jexit();
	}
}
