<?php
/**
 * @version 1.5 stable $Id: flexicontent.helper.php 1966 2014-09-21 17:33:27Z ggppdk $
 * @package Joomla
 * @subpackage FLEXIcontent
 * @copyright (C) 2009 Emmanuel Danan - www.vistamedia.fr
 * @license GNU/GPL v2
 *
 * FLEXIcontent is a derivative work of the excellent QuickFAQ component
 * @copyright (C) 2008 Christoph Lukes
 * see www.schlu.net for more information
 *
 * FLEXIcontent is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

defined( '_JEXEC' ) or die( 'Restricted access' );

use Joomla\String\StringHelper;

if (!defined('DS'))  define('DS',DIRECTORY_SEPARATOR);
require_once (JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent'.DS.'defineconstants.php');

// Try re-appling Joomla configuration of error reporting (some installed plugins may disable it)
switch ( \Joomla\CMS\Factory::getApplication()->getConfig()->get('error_reporting') )  // Set the error_reporting
{
	case 'default': case '-1':
		break;
		
	case 'none': case '0':
		error_reporting(0);
		break;
		
	case 'simple':
		error_reporting(E_ERROR | E_WARNING | E_PARSE);
		ini_set('display_errors', 1);
		break;
		
	case 'maximum':
		error_reporting(E_ALL);
		ini_set('display_errors', 1);
		break;
		
	case 'development':
		error_reporting(-1);
		ini_set('display_errors', 1);
		break;
		
	default:
		error_reporting( \Joomla\CMS\Factory::getApplication()->getConfig()->get('error_reporting') );
		ini_set('display_errors', 1);
		break;
}

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	static $map = null;
	// Built once per request (it was rebuilt for every class PHP looked up while this loader is registered)
	$map = $map ?? array(
		'flexicontent_html'     => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'html.php',
		'flexicontent_upload'   => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'upload.php',
		'flexicontent_tmpl'     => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'tmpl.php',
		'flexicontent_security' => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'security.php',
		'flexicontent_fieldsearch' => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'fieldsearch.php',
		'flexicontent_downloadlimit' => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'downloadlimit.php',
		'flexicontent_db'       => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'db.php',
		'flexicontent_ajax'     => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'ajax.php',
		'flexicontent_favs'     => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'favs.php',
		'flexicontent_images'   => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'images.php',
		'flexicontent_zip'      => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'zip.php',
		'flexicontent_csvmedia' => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'csvmedia.php',
		'flexicontent_remote'   => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'remote.php',
		'FLEXIUtilities'        => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'flexiutilities.php',
		'flexicontent_FPDI'     => JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'FPDI.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

