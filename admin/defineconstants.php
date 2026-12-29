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

defined('_JEXEC') or die('Restricted access');

// Make sure that Joomla error reporting is used (some plugin may have turned it OFF)
// Also make some changes e.g. disable E_STRICT for maximum and leave it on only for development
switch ( \Joomla\CMS\Factory::getApplication()->getConfig()->get('error_reporting') )
{
	case 'default':
	case '-1':
		break;
	
	case 'none':
	case '0':
		error_reporting(0);
		break;
	
	case 'simple':
		error_reporting(E_ERROR | E_WARNING | E_PARSE);
		ini_set('display_errors',1);
		break;
	
	case 'maximum':
		error_reporting(E_ALL & ~2048);  // 2048 = E_STRICT, its constant is deprecated in PHP 8.4
		ini_set('display_errors',1);
		break;
	
	case 'development':
		error_reporting(-1);
		ini_set('display_errors',1);
		break;
	
	default:
		error_reporting( \Joomla\CMS\Factory::getApplication()->getConfig()->get('error_reporting') );
		ini_set('display_errors', 1);
		break;
}

// Joomla version variables
if (!defined('FLEXI_J16GE') || !defined('FLEXI_J30GE'))
{
	$jversion = new \Joomla\CMS\Version;
	
	// J3.5.0+ added new CLASS: StringHelper, to fix name conflict with PHP7 String class, we need to define the StringHelper CLASS in the case of J3.4.x
	if ( version_compare( $jversion->getShortVersion(), '3.5.0', 'lt' ) && !class_exists('Joomla\String\StringHelper') )
	{
		require_once('j34x_LE.php');
	}
}
if (!defined('FLEXI_J16GE'))   define('FLEXI_J16GE', true );
if (!defined('FLEXI_J30GE'))   define('FLEXI_J30GE', true );
if (!defined('FLEXI_J37GE'))   define('FLEXI_J37GE', version_compare( $jversion->getShortVersion(), '3.6.99', '>' ) );
if (!defined('FLEXI_J38GE'))   define('FLEXI_J38GE', version_compare( $jversion->getShortVersion(), '3.7.99', '>' ) );
if (!defined('FLEXI_J40GE'))   define('FLEXI_J40GE', version_compare( $jversion->getShortVersion(), '3.99.99', '>' ) );
if (!defined('FLEXI_J50GE'))   define('FLEXI_J50GE', version_compare( $jversion->getShortVersion(), '4.99.99', '>' ) );

if (!defined('DS'))  define('DS',DIRECTORY_SEPARATOR);


// Set a default timezone if web server provider has not done so
// phpversion() should be used instead of PHP_VERSION, if not inside Joomla code
if (ini_get('date.timezone') == '')
{
	date_default_timezone_set('UTC');
}

// Set file manager paths
$params = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

// Request-wide opt-out. Only the site client can define this flag. Never alter Joomla's document or asset registry.
if (!defined('FLEXI_NO_SITE_ASSETS') && (int) $params->get('disable_site_assets', 0) === 1 && \Joomla\CMS\Factory::getApplication()->isClient('site'))
{
	define('FLEXI_NO_SITE_ASSETS', true);
}

if (!defined('COM_FLEXICONTENT_FILEPATH'))	define('COM_FLEXICONTENT_FILEPATH',		\Joomla\Filesystem\Path::clean( JPATH_ROOT.DS.$params->get('file_path', 'components/com_flexicontent/uploads') ) );
if (!defined('COM_FLEXICONTENT_MEDIAPATH'))	define('COM_FLEXICONTENT_MEDIAPATH',	\Joomla\Filesystem\Path::clean( JPATH_ROOT.DS.$params->get('media_path', 'components/com_flexicontent/medias') ) );

// Set the media manager paths definitions
$jinput = \Joomla\CMS\Factory::getApplication()->input;
$view = $jinput->get('view', '', 'cmd');
$popup_upload = $jinput->get('pop_up', null, 'cmd');
$path = "fleximedia_path";
if(substr(strtolower($view),0,6) == "images" || $popup_upload == 1) $path = "image_path";
if (!defined('COM_FLEXIMEDIA_BASE'))		define('COM_FLEXIMEDIA_BASE',		 \Joomla\Filesystem\Path::clean(JPATH_ROOT.DS.$params->get($path, 'images'.DS.'stories')));
if (!defined('COM_FLEXIMEDIA_BASEURL'))	define('COM_FLEXIMEDIA_BASEURL', (php_sapi_name() !== 'cli' ? \Joomla\CMS\Uri\Uri::root() : JPATH_ROOT . '/').$params->get($path, 'images/stories'));

if (!defined('FLEXI_SECTION'))				define('FLEXI_SECTION', 0);

if (!defined('FLEXI_CAT_EXTENSION'))
{
	define('FLEXI_CAT_EXTENSION', $params->get('flexi_cat_extension','com_content'));
	$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
	$query = "SELECT lft,rgt FROM #__categories WHERE id=1 ";
	$db->setQuery($query);
	$obj = $db->loadObject();
	if (!defined('FLEXI_LFT_CATEGORY'))	define('FLEXI_LFT_CATEGORY', $obj->lft);
	if (!defined('FLEXI_RGT_CATEGORY'))	define('FLEXI_RGT_CATEGORY', $obj->rgt);
}

if (FLEXI_J40GE)
{
	class JEventDispatcher extends Joomla\Event\Dispatcher
	{
		protected static $instance = null;
		public static function getInstance()
		{
			return self::$instance ?: (self::$instance = new static);
		}
	}
}

// J3 backwards compatibility fixes.
if(FLEXI_J50GE)
{
    // make sure no other component has redefined these classes
	if(!class_exists('JFormFieldSpacer'))
	{
	     class JFormFieldSpacer extends \Joomla\CMS\Form\Field\SpacerField{}
	}

	if(!class_exists('JFormFieldGroupedList'))
	{
		class JFormFieldGroupedList extends \Joomla\CMS\Form\Field\GroupedlistField {}
	}

	if(!class_exists('JFormFieldRadio'))
	{
		class JFormFieldRadio extends \Joomla\CMS\Form\Field\RadioField {}
	}

	if(!class_exists('JFormFieldList'))
	{
		class JFormFieldList extends \Joomla\CMS\Form\Field\ListField {}
	}

	if(!class_exists('JHTMLSelect'))
	{
		class JHTMLSelect extends \Joomla\CMS\HTML\Helpers\Select {}
	}
}

// Define configuration constants
if (!defined('FLEXI_ACCESS'))  define('FLEXI_ACCESS'	, 0);  // TO BE REMOVED
if (!defined('FLEXI_CACHE'))   define('FLEXI_CACHE'		, $params->get('advcache', 1));
// Joomla cache lifetimes are in minutes.
if (!defined('FLEXI_CACHE_TIME'))	define('FLEXI_CACHE_TIME'	, $params->get('advcache_time', 3600));
if (!defined('FLEXI_FALANG'))     define('FLEXI_FALANG'		, (\Joomla\CMS\Plugin\PluginHelper::isEnabled('system', 'falangdriver') ? 1 : 0));
if (!defined('FLEXI_FISH'))       define('FLEXI_FISH'		  , ($params->get('flexi_fish', 0) && FLEXI_FALANG ? 1 : 0));
if (!defined('FLEXI_ONDEMAND'))		define('FLEXI_ONDEMAND'	, 1 );
if (!defined('FLEXI_ITEMVIEW'))		define('FLEXI_ITEMVIEW'	, FLEXI_J16GE ? 'item' : 'items' );
if (!defined('FLEXI_ICONPATH'))		define('FLEXI_ICONPATH'	, FLEXI_J16GE ? 'media/system/images/' : 'images/M_images/' );

// Version constants
define('FLEXI_PHP_NEEDED',	'8.2.0');
define('FLEXI_PHP_RECOMMENDED',	'8.4.0');
define('FLEXI_VERSION', '5.5');
define('FLEXI_RELEASE',	'');
// FLEXI_VHASH is used as cache-buster (version arg) for assets ;
// include mtimes of the JS/CSS files most edited during development so
// browsers don't serve stale cached versions after a file change.
if (defined('JPATH_SITE')) {
	define('FLEXI_VHASH',	md5(filemtime(__FILE__) . filectime(__FILE__) . FLEXI_VERSION
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/js/flexi-lib.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/js/flexi-lib-form.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/js/form-utils.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/js/admin.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/js/validate.js')
		. @filemtime(JPATH_SITE . '/administrator/components/com_flexicontent/assets/js/batchprocess.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/js/fc-uploader.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/js/fc-upload-transport.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/css/fc-uploader.css')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/librairies/choicesjs/choices.min.js')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/css/flexi_filters.css')
		. @filemtime(JPATH_SITE . '/components/com_flexicontent/assets/css/flexi_choices.css')));    
} else {
	define('FLEXI_VHASH',	md5(filemtime(__FILE__) . filectime(__FILE__) . FLEXI_VERSION));
}
define('FLEXI_PHP_54GE', version_compare(PHP_VERSION, '5.4.0', '>='));
