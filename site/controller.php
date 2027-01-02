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

// Public handlers may run before the database helper is autoloaded.
require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/security.php';
require_once __DIR__ . '/classes/helpers/categorylanding.php';

use Joomla\Filesystem\Path;
use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\CMS\Mail\MailerFactoryInterface;

// Lazy class loading (was JLoader::register): loaded only if/when used.
spl_autoload_register(static function ($class) {
	if ($class === 'FlexicontentControllerItems' && is_file($f = JPATH_BASE.DS.'components'.DS.'com_flexicontent'.DS.'controllers'.DS.'items.php')) require_once $f;
}, true, true);

#[AllowDynamicProperties] //php8.2 compatibility

/**
 * FLEXIcontent Component Controller
 *
 * @package Joomla
 * @subpackage FLEXIcontent
 * @since 1.0
 */

class FlexicontentController extends \Joomla\CMS\MVC\Controller\BaseController
{
	/**
	 * The error messages that this controller recorded
	 *
	 * @var array
	 */
	protected $_fc_errors = array();


	/**
	 * Record the reason of a refused or failed step, to show it as a message.
	 *
	 * Joomla's controllers no longer have setError() and getError() (Joomla 5 and later), but FLEXIcontent's
	 * controllers use them. Without these two methods a refused save ended in a PHP fatal error.
	 *
	 * @param   string|\Exception  $error  The message
	 *
	 * @return  void
	 */
	public function setError($error)
	{
		$this->_fc_errors[] = $error;
	}


	/**
	 * The most recent error message (or the one with the given index), false when there is none.
	 *
	 * @param   int|null  $i         Index of the message, null for the most recent one
	 * @param   bool      $toString  Return the message of an exception object
	 *
	 * @return  string|\Exception|false
	 */
	public function getError($i = null, $toString = true)
	{
		$error = $i === null ? end($this->_fc_errors) : ($this->_fc_errors[$i] ?? false);

		return $toString && $error instanceof \Throwable ? $error->getMessage() : $error;
	}


	var $records_dbtbl  = 'content';
	var $records_jtable = 'flexicontent_items';

	var $record_name = 'item';
	var $record_name_pl = 'items';

	var $_NAME = 'ITEM';
	var $record_alias = 'alias';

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

		/**
		 * Register task aliases
		 */

		$this->registerTask('apply_type',   'save');
		$this->registerTask('save_a_preview', 'save');

		if (\Joomla\CMS\Factory::getApplication()->isClient('site'))
		{
			$this->registerTask('download_tree',  'download');
			$this->registerTask('download_file',  'download');
			$this->registerTask('download_files',  'download');

			$this->input  = empty($this->input) ? \Joomla\CMS\Factory::getApplication()->input : $this->input;
			$this->option = $this->input->get('option', '', 'cmd');
			$this->task   = $this->input->get('task', '', 'cmd');
			$this->view   = $this->input->get('view', '', 'cmd');
			$this->format = $this->input->get('format', '', 'cmd');

			// Get referer URL from HTTP request and validate it
			$this->refererURL = !empty($_SERVER['HTTP_REFERER']) && flexicontent_html::is_safe_url($_SERVER['HTTP_REFERER'])
				? $_SERVER['HTTP_REFERER']
				: \Joomla\CMS\Uri\Uri::base();

			// Get return URL from HTTP request and validate it
			$this->returnURL = $this->_getReturnUrl();

			// For frontend default return is refererURL
			$this->returnURL = $this->returnURL ?: $this->refererURL;
		}
		else
		{
			$this->registerTask('unfeatured',   'featured');
			$this->registerTask('copy',         'batch');
			$this->registerTask('translate',    'batch');
		}
	}


	/**
	 * Logic to create category SEF urls via AJAX requests
	 *
	 * @access public
	 * @return void
	 * @since 1.0
	 */
	function getsefurl()
	{
		// Initialize variables
		$app  = \Joomla\CMS\Factory::getApplication();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$view = $this->input->get('view', '', 'cmd');
		$cid  = $this->input->get('cid', 0, 'int');

		if ($view=='category' && $cid)
		{
			$query = 'SELECT CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug'
				.' FROM #__categories AS c'
				.' WHERE c.id = '.$cid;
			$db->setQuery( $query );
			$categoryslug = $db->loadResult();
			echo \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getCategoryRoute($categoryslug), false);
		}
		jexit();
	}



	/**
	 * Is the given request variable a tracking name of an advertising, mailing or social service ?
	 * Scripts in the browser read these names, no view of this component reads them
	 *
	 * @param   string  $name  The name of the request variable
	 *
	 * @return  bool
	 */
	private static function isTrackingVar($name)
	{
		static $names = array(
			'gclid' => 1, 'gclsrc' => 1, 'dclid' => 1, 'gbraid' => 1, 'wbraid' => 1, 'gad_source' => 1, 'gad_campaignid' => 1, 'srsltid' => 1,
			'fbclid' => 1, 'msclkid' => 1, 'li_fat_id' => 1, 'ttclid' => 1, 'twclid' => 1, 'yclid' => 1, 'mc_cid' => 1, 'mc_eid' => 1,
		);

		$name = (string) $name;

		return isset($names[$name]) || strncmp($name, 'utm_', 4) === 0;
	}


	/**
	 * Display the view with a read-only use of the view cache: the stored copy of the page is displayed if there is one,
	 * otherwise the page is created and it is NOT stored. Nothing is locked either.
	 * The steps and the cache id are the ones of the display task of the parent class (Joomla's view cache controller makes the id).
	 *
	 * @param   array  $safeurlparams  The request variables that are a part of the cache id
	 *
	 * @return  bool   False if the view cache is not in use, nothing was done. True if the view was displayed
	 */
	private function _displayWithoutStoring($safeurlparams)
	{
		$app      = \Joomla\CMS\Factory::getApplication();
		$document = $app->getDocument();
		$viewType = $document->getType();

		if ($viewType === 'feed' || $app->get('caching') < 1)
		{
			return false;
		}

		$view = $this->getView(
			$this->input->get('view', $this->default_view), $viewType, '',
			array('base_path' => $this->basePath, 'layout' => $this->input->get('layout', 'default', 'string'))
		);

		$this->prepareViewModel($view);

		if ($view instanceof \Joomla\CMS\Document\DocumentAwareInterface)
		{
			$view->setDocument($document);
		}
		else
		{
			$view->document = $document;
		}

		// Register the names of the cache id for the time of the lookup, and for the rest of the request if the stored copy is displayed
		$registered_before = $app->registeredurlparams;
		$registered        = !empty($registered_before) ? clone $registered_before : new \stdClass();

		foreach ($safeurlparams as $_varname => $_type)
		{
			$registered->$_varname = $_type;
		}

		$app->registeredurlparams = $registered;

		try
		{
			$cache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)
				->createCacheController('view', array('defaultgroup' => $this->input->get('option')));

			// The id is made by Joomla's own (protected) method, so that it is always the id that the display task reads and stores
			$makeId = new \ReflectionMethod($cache, '_makeId');
			$data   = $cache->cache->get($makeId->invoke($cache, $view, 'display'));
		}
		catch (\Throwable $e)
		{
			// Sites logging com_flexicontent warnings can diagnose a failed lookup.
			\Joomla\CMS\Log\Log::add('Tracking links: the view cache could not be read, the page is created. ' . $e->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'com_flexicontent');
			$data = false;
		}

		if ($data !== false)
		{
			// The same as a hit of Joomla's view cache controller
			echo \Joomla\CMS\Cache\Cache::getWorkarounds(unserialize(trim($data)));

			return true;
		}

		// No stored copy: create the page as a request without the view cache does
		$app->registeredurlparams = $registered_before;
		$view->display();

		return true;
	}


	/**
	 * Display the view
	 */
	function display($cachable = null, $urlparams = false)
	{
		$CLIENT_CACHEABLE_PUBLIC = 1;
		$CLIENT_CACHEABLE_PRIVATE = 2;

		$userid = \Joomla\CMS\Factory::getApplication()->getIdentity()->get('id');
		$cc     = $this->input->get('cc', null);
		$view   = $this->input->get('view', '', 'cmd');
		$layout = $this->input->get('layout', '', 'cmd');


		if (strtolower($view) === 'search' && !\Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('frontend_text_search', 1))
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('JERROR_PAGE_NOT_FOUND'), 404);
		}

		$landingCategory = 0;
		if ($view === 'category' && in_array($layout, ['', 'default'], true) && $this->input->get('format', 'html', 'cmd') === 'html')
		{
			$categoryId = (int) $this->input->get('cid', 0, 'int');
			$landingId = FlexicontentCategoryLanding::itemId($categoryId);
			if ($landingId)
			{
				// Apply the normal category and ancestor access checks before displaying the item.
				$category = $this->getModel('category')->getCategory($categoryId);
				$app = \Joomla\CMS\Factory::getApplication();
				if (\Joomla\CMS\Language\Multilanguage::isEnabled())
				{
					$language = $app->getLanguage()->getTag();
					$landingId = $category->language === '*' || $category->language === $language
						? FlexicontentCategoryLanding::translatedId($categoryId, $language) : 0;
				}
				FlexicontentCategoryLanding::assertPublished($landingId, $categoryId);
				$landingCategory = $categoryId;
				$app->set('flexicontent.landing_category', $categoryId);
				$categoryInput = ['view' => $view, 'id' => $this->input->get('id'),
					'version' => $this->input->get('version'), 'preview' => $this->input->get('preview')];
				$view = 'item';
				$this->input->set('view', $view);
				$this->input->set('id', $landingId);
				$this->input->set('version', 0);
				$this->input->set('preview', 0);
			}
		}

		// Access checking for --items-- viewing, will be handled by the items model, this is because THIS display() TASK is used by other views too
		// in future it maybe moved here to the controller, e.g. create a special task item_display() for item viewing, or insert some IF bellow


		// ///////////////////////
		// Display case: ITEM FORM
		// ///////////////////////

		// Also a compatibility check: Layout is form and task is not set:  this is new item submit ...
		if ( $this->input->get('layout', false) == "form" && !$this->input->get('task', false))
		{
			$this->input->set('browser_cachable', 0);
			$this->input->set('task', 'add');
			// The 'add' task does not exist, instead it is an alias to 'edit' task
			$this->edit();
			return;
		}



		// //////////////////////////////////////////////////////////////////////////
		// Display case: FLEXIcontent frontend view (category, item, favourites, etc)
		// //////////////////////////////////////////////////////////////////////////


		// *******************
		// Handle SERVER Cache
		// *******************

		// Recheck the review form's permissions on every request, and show recent favourites immediately.
		if ($view === 'review' || $view=='favourites' || ($view=='category' && $layout=='favs')) $cachable = false;

		// AVOID MAKING TOO LARGE (case 1): search view or other view with TEXT search active
		else if ($view=='search' || $this->input->get('filter', '', 'string')) $cachable = false;

		// AVOID MAKING TOO LARGE: (case 2) some field filters are active
		else {
			$cachable = true;
			foreach($_GET as $i => $v) {
				if (substr($i, 0, 7) === "filter_") {   $cachable = false;   break;   }
			}
		}

		// A session edit grant (item editable till logoff, edit coupon) lets its holder view items that others can not,
		// and it is not a part of the cache id: neither store these pages in the cache, nor serve them from it
		if ($cachable)
		{
			$session = \Joomla\CMS\Factory::getApplication()->getSession();

			if ($session->has('rendered_uneditable', 'flexicontent') && $session->get('rendered_uneditable', array(), 'flexicontent'))
			{
				$cachable = false;
			}
		}

		// Guest favourites are personal even on a page with a public cache key.
		if (!$userid && !empty($_COOKIE['fcfavs']) && $_COOKIE['fcfavs'] !== '{}')
		{
			$cachable = false;
		}


		// ********************
		// Handle browser Cache
		// ********************

		if ( $cc !== null ) {
			// Currently our plugin will ignore this and force 'private', because of risk to break 3rd party extensions doing cookie-based content per guest
			$browser_cachable = $userid ? $CLIENT_CACHEABLE_PRIVATE : $CLIENT_CACHEABLE_PUBLIC;
		} else {
			$browser_cachable = 0;
		}


		// A link with tracking names (utm_*, gclid, fbclid, ...) that may display the stored copy of the page, see (3) and the end of this method
		$tracking_link = false;

		// CASE: urlparams were explicitely given
		if (!empty($urlparams)) $safeurlparams = & $urlparams;

		// CASE: urlparams are empty, use the request variables that the views read
		else
		{
			$safeurlparams = array();

			/**
			 * (1) The request variables that decide what a view of this component displays. The list is fixed:
			 * a name chosen by the caller never becomes a part of the cache id, or every new name would store one more copy of the page.
			 * Itemid makes sure that menu items with --different-- parameter values display differently.
			 * The same names are used for SEF and non-SEF URLs, thus both get the same cache id (purpose: save some cache space)
			 */
			$_fc_view_vars = array(
				'option', 'view', 'layout', 'format', 'type', 'tmpl', 'tpl', 'controller', 'task', 'Itemid', 'lang', 'language',
				'id', 'cid', 'catid', 'cids', 'excl_cids', 'rootcat', 'authorid', 'tagid',
				'clayout', 'ilayout',
				'limit', 'limitstart', 'start', 'showall', 'listall',
				'filter', 'filter_order', 'filter_order_Dir', 'orderby', 'orderby_2nd', 'letter',
				'print', 'pop', 'cc',
			);

			foreach($_fc_view_vars as $_varname)
			{
				$safeurlparams[$_varname] = 'STRING';
			}

			// (2) Add the HTTP query variables of the active menu item, these are set into the request during URL routing
			$menu = \Joomla\CMS\Factory::getApplication()->getMenu()->getActive();
			if ($menu && !empty($menu->query) && is_array($menu->query))
			{
				foreach($menu->query as $_varname => $_ignore)
				{
					$safeurlparams[$_varname] = 'STRING';
				}
			}

			/**
			 * (3) Any other variable of the request (URL, form, or one added during URL routing) may change the page too,
			 * but it is not a part of the cache id: display such a request without the cache.
			 * Variables that exist only as cookies do not count, these are not URL variables
			 * (__fc_user_id__ is always replaced below with the id of the current user)
			 *
			 * Exception, only with the component option 'Tracking links: use the stored page' (default: No): a tracking name in the URL.
			 * It is not a part of the cache id either, and what such a request creates is never stored
			 */
			if ($cachable)
			{
				$_cookie_only = array_diff_key($_COOKIE, $_GET, $_POST);

				foreach($_GET + $this->input->getArray() as $_varname => $_ignore)
				{
					if (!isset($safeurlparams[$_varname]) && !isset($_cookie_only[$_varname]) && $_varname !== '__fc_user_id__')
					{
						if (isset($_GET[$_varname]) && !isset($_POST[$_varname]) && self::isTrackingVar($_varname)
							&& \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('cache_tracking_links', 0))
						{
							$tracking_link = true;
							continue;
						}

						$cachable = false;
						break;
					}
				}
			}
		}

		// Fold leading zeros only on numeric paging values. Preserve absent and empty defaults.
		if ($cachable)
		{
			foreach (array('limit', 'limitstart', 'start') as $_varname)
			{
				$value = (string) $this->input->get($_varname, '', 'string');
				if ($value !== '' && preg_match('/^0[0-9]+$/D', $value))
				{
					$this->input->set($_varname, ltrim($value, '0') ?: '0');
				}
			}

			$_cc = $this->input->get('cc', '', 'string');
			if ($_cc !== '' && $_cc !== 'p' && $_cc !== \Joomla\CMS\User\UserHelper::getShortHashedUserAgent())
			{
				$cachable = false;
			}
		}


		// If component is serving different pages to logged users, this will avoid
		// having users seeing same page after login/logout when conservative caching is used
		// This cache discriminator belongs to the authenticated identity, including
		// guests. Never leave a caller-supplied member id in a guest request.
		$this->input->set('__fc_user_id__', (int) $userid);
		$safeurlparams['__fc_user_id__'] = 'INT';

		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );
		$use_mobile_layouts  = $cparams->get('use_mobile_layouts', 0);
		$tabletSameAsDesktop = $cparams->get('force_desktop_layout', 0) == 1;

		// If component is serving different pages for mobile devices, this will avoid
		// having users seeing the same page regardless of being on desktop or mobile
		// The device type is needed only when mobile layouts are served (field init and modules detect on their own)
		$mobileDetector = $use_mobile_layouts ? flexicontent_html::getMobileDetector() : null;
		if ( $use_mobile_layouts && $mobileDetector->isMobile()
			&& (!$mobileDetector->isTablet() || !$tabletSameAsDesktop) )
		{
			$this->input->set('__fc_client__', 'Mobile' );
			$safeurlparams['__fc_client__'] = 'STRING';
		}

		// Moved code for browser's cache control to system plugin to do at the latest possible point
		// =0, NOT user brower CACHEABLE
		// >0, user browser CACHEABLE, ask browser to store and redisplay it, without revalidating
		// *** Intermediary Cache control
		// 1 means CACHEABLE, PUBLIC  content, proxies can cache: 'Cache-Control:public'
		// 2 means CACHEABLE, PRIVATE (logged user) content, proxies must not cache: 'Cache-Control:private'
		// null will let default (Joomla website) HTTP headers, e.g. re-validate
		$this->input->set('browser_cachable', $browser_cachable);

		//echo "cacheable: ".(int)$cachable." - " . print_r($safeurlparams, true) ."<br/>";

		/**
		 * A tracking link asks for the same page as the link without the tracking names: display the stored copy of that page if there is one.
		 * The page that a tracking link creates is never stored, because it may hold the tracking values of one visitor
		 */
		if ($tracking_link)
		{
			if ($cachable && !$landingCategory && $this->_displayWithoutStoring($safeurlparams))
			{
				return;
			}

			$cachable = false;
		}

		if (!$landingCategory)
		{
			parent::display($cachable, $safeurlparams);
			return;
		}

		try
		{
			parent::display(false, $safeurlparams);
		}
		finally
		{
			// Language switchers and modules run after the component and need the original category.
			foreach ($categoryInput as $key => $value)
			{
				$this->input->set($key, $value);
			}
			$app->set('flexicontent.landing_category', 0);
		}
	}


	/**
	 * Method of the voting without AJAX. Exists for compatibility reasons, since it can be called by Joomla's content vote plugin.
	 *
	 * @access public
	 * @since 1.0
	 */
	function vote()
	{
		// Initialize variables
		$app     = \Joomla\CMS\Factory::getApplication();

		// Check for request forgeries (votes of logged users are stored in the DB per user)
		if ($app->getIdentity()->id)
		{
			\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));
		}

		$id   = $this->input->get('id', 0, 'int');
		$cid  = $this->input->get('cid', 0, 'int');
		$url  = $this->input->get('url', '', 'string');

		// Check that the given URL variable is 'safe' (allowed), e.g. not an offsite URL
		if ( ! $url || ! flexicontent_html::is_safe_url($url) )
		{
			if ($url)
			{
				$dolog = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' )->get('print_logging_info');
				if ( $dolog ) \Joomla\CMS\Factory::getApplication()->enqueueMessage( 'refused redirection to possible unsafe URL: '.$url, 'notice' );
			}
			global $globalcats;
			$Itemid = $this->input->get('Itemid', 0, 'int');  // maintain current menu item if this was given
			$url = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($id, $globalcats[$cid]->slug, $Itemid));
		}

		// Finally store the vote
		$this->input->set('no_ajax', 1);
		$this->ajaxvote();

		$this->setRedirect($url);
	}


	/**
	 * Download limits: quota status of download buttons shown on a page (POST, never cached)
	 * Request: pairs = "fieldId:fileId:itemId,..."   Response: {"fieldId:fileId:itemId": {"blocked": bool, "html": string}}
	 *
	 * @access public
	 */
	public function dlstatus()
	{
		$app = \Joomla\CMS\Factory::getApplication();
		$app->allowCache(false);
		$app->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
		$app->setHeader('Content-Type', 'application/json; charset=utf-8', true);

		if ($app->getInput()->getMethod() !== 'POST')
		{
			$app->setHeader('status', 405, true);
			$app->sendHeaders();
			echo '{}';
			$app->close();
		}

		require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/downloadlimit.php';

		$pairs  = array_slice(array_unique(array_filter(explode(',', $this->input->post->getString('pairs', '')))), 0, 200);
		$user   = $app->getIdentity();
		$result = array();
		$cache  = array();
		$infos  = array();
		$states = array();   // quota state per settings hash: it depends on the settings and the visitor only

		foreach ($pairs as $pair)
		{
			if (!preg_match('/^(\d+):(\d+):(\d+)$/D', $pair, $m))
			{
				continue;
			}

			list(, $fieldId, $fileId, $itemId) = $m;
			$ckey = $fieldId . ':' . $itemId;

			if (!isset($cache[$ckey]))
			{
				$settings = flexicontent_downloadlimit::getFieldSettings($fieldId, $itemId);
				$shash    = $settings ? md5(serialize($settings)) : '';

				if ($settings && !isset($states[$shash]))
				{
					$states[$shash] = flexicontent_downloadlimit::getState($settings, $user);
				}

				$cache[$ckey] = array($settings, $settings ? $states[$shash] : null, $shash);
			}

			list($settings, $state, $shash) = $cache[$ckey];

			$result[$pair] = array(
				'blocked' => $settings && !flexicontent_downloadlimit::canDownloadFile($settings, $state, (int) $fileId),
				'html'    => '',
			);

			// Only blocked buttons need the text, with the time until the limit resets filled in
			if ($result[$pair]['blocked'])
			{
				if (!isset($infos[$shash]))
				{
					$infos[$shash] = flexicontent_downloadlimit::getResetInfo($settings, $user);
				}

				$html = trim($settings['modal_html']) !== '' ? $settings['modal_html'] : \Joomla\CMS\Language\Text::_('FLEXI_DL_LIMIT_DEFAULT_MODAL');
				$result[$pair]['html'] = flexicontent_downloadlimit::replacePlaceholders($html, $infos[$shash]);
				$result[$pair]['reset_in'] = (int) $infos[$shash]['reset_in'];  // seconds until a download is possible again
			}
		}

		$app->sendHeaders();
		echo json_encode($result);
		$app->close();
	}


	/**
	 *  Ajax favourites
	 *
	 * @access public
	 * @since 1.0
	 */
	function ajaxfav()
	{
		$app     = \Joomla\CMS\Factory::getApplication();
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Check for request forgeries (favourites of logged users are stored in the DB per user)
		if ($user->id)
		{
			\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));
		}
		//$db      = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		//$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );

		$id   = $this->input->get('id', 0, 'int');
		$type = $this->input->get('type', 'item', 'cmd');

		if ($type !== 'item' && $type !== 'category')
		{
			jexit('Type: ' . $type . ' not supported');
		}

		// Get Favourites field configuration
		$favs_fields = FlexicontentFields::getFieldsByIds(array(12));
		$favs_field = reset($favs_fields);
		if ((int) ($favs_field->published ?? 0) !== 1)
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('JERROR_PAGE_NOT_FOUND'), 404);
		}
		$favs_field->parameters = new \Joomla\Registry\Registry($favs_field->attribs);

		$usercount = (int) $favs_field->parameters->get('display_favoured_usercount', 0);
		$allow_guests_favs = $favs_field->parameters->get('allow_guests_favs', 1);

		// Guest user (and allowing favourites for guests via Cookie data is disabled)
		if (!$user->id && !$allow_guests_favs)
		{
			echo 'login';
		}

		// Guest user does not have DB data, instead use Cookie data
		else
		{
			// Frontend editing can register the administrator item model under the same
			// legacy class name. Use the shared favourites helpers with an explicit ID.
			$favourite_type = $type === 'category' ? 1 : 0;

			if (!$user->id)
			{
				// Output simple response without counter
				/*echo flexicontent_favs::getInstance()->toggleIsFavoured($type, $id, true) < 1
					? 'removed'
					: 'added';*/
				$isfav = flexicontent_favs::getInstance()->toggleIsFavoured($type, $id, true) < 1;
				flexicontent_favs::getInstance()->saveState();
			}

			// Logged user, update DB, adding / removing given id as favoured
			else
			{
				// Toggle favourite
				$isfav = flexicontent_db::getFavoured($favourite_type, $id, $user->id);
				$isfav
					? flexicontent_db::removefav($favourite_type, $id, $user->id)
					: flexicontent_db::addfav($favourite_type, $id, $user->id);
			}

			// Output response for counter (if this has been enabled)
			$favs = flexicontent_db::getFavourites($favourite_type, $id);
			echo $isfav
				? ($favs && $usercount ? '-' . $favs : 'removed')
				: ($favs && $usercount ? '+' . $favs : 'added');
		}

		// Only a logged-in toggle changes the database, and with it the favoured-user counts shown on cached pages.
		// A guest toggle changes only the guest's own cookie.
		if ($user->id)
		{
			$cache = FLEXIUtilities::getCache($group='', 0);
			$cache->clean('com_flexicontent');  // Also clean this (as it contains Joomla frontend view cache)
		}

		jexit();
	}


	/**
	 *  Ajax review form
	 *
	 * @access public
	 * @since 3.0
	 */
	function getreviewform()
	{
		$app  = \Joomla\CMS\Factory::getApplication();
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$html_tagid  = $this->input->get('tagid', '', 'cmd');
		$content_id  = $this->input->get('content_id', 0, 'int');
		$review_type = $this->input->get('review_type', 'item', 'cmd');

		$errors = array();

		$this->loadReviewLanguage();


		/**
		 * Check for validation failures on posted data
		 */

		if (!$content_id)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_CONTENT_ID');
		}

		if ($review_type !== 'item')
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_TYPE_UNSUPPORTED');
		}


		/**
		 * Do voting / reviewing permissions check
		 */

		if (!count($errors))
		{
			$item  = null;
			$field = null;
			$this->reviewPrepare($content_id, $item, $field, $errors, $_checkSubmit = true);
		}

		// Check if an error has been encountered
		if (count($errors))
		{
			$result = (object) array(
				'error' => 0,
				'html' => '
					<div class="fc-mssg fc-warning fc-nobgimage">
						<button type="button" class="close" data-dismiss="alert">&times;</button>
						' . implode('<br>', $errors) . '
					</div>'
			);

			jexit(json_encode($result));
		}

		// Load review of a logged user
		$review = false;

		if ($user->id)
		{
			$query = $db->getQuery(true)
				->select('*')
				->from('#__flexicontent_reviews AS r')
				// It may belong to another language version of the item, if they share their reviews
				->where('r.content_id = ' . flexicontent_html::getUserReviewItemId($content_id, $field))
				->where('r.type = ' . $db->Quote($review_type))
				->where('r.user_id = ' . (int) $user->id);

			// The form edits the original review: ask the Falang database driver to not translate (other drivers ignore the 2nd argument)
			$review = $db->setQuery($query)->loadObject('stdClass', false);

			// A review deleted by the user (trashed) is treated as non-existent
			if ($review && (int) $review->state === -2)
			{
				$review = false;
			}
		}

		// Rating (stars) picker of the review form
		$rating_stars = $this->getReviewStars($field);
		$rating_value = 0;

		if ($review && (int) $review->average_rating > 0)
		{
			$rating_value = (int) round(((int) $review->average_rating) * $rating_stars / 100);
		}

		// No rating stored in a review, use the rating given via the vote stars (of this session)
		elseif (!(int) $field->parameters->get('enable_extra_votes', 0))
		{
			$vote_history = \Joomla\CMS\Factory::getApplication()->getSession()->get('vote_history', array(), 'flexicontent');

			if (!empty($vote_history[$content_id]['main']))
			{
				$rating_value = (int) round($vote_history[$content_id]['main'] * $rating_stars / $this->getReviewResolution($field));
			}
		}

		$rating_value = max(0, min($rating_stars, $rating_value));
		$review_has_text = $review && trim((string) $review->text) !== '';

		$star_svg = '<svg viewBox="0 0 576 512" aria-hidden="true" focusable="false" style="width:1.8em;height:1.8em;display:block;"><path fill="currentColor" d="M316.9 18C311.6 7 300.4 0 288.1 0s-23.4 7-28.8 18L195 150.3 51.4 171.5c-12 1.8-22 10.2-25.7 21.7s-.7 24.2 7.9 32.7L137.8 327 113.2 469.7c-2 12 3 24.2 12.9 31.3s23 8 33.8 2.3l128.3-68.5 128.3 68.5c10.8 5.7 23.9 4.9 33.8-2.3s14.9-19.3 12.9-31.3L438.5 327 542.7 225.9c8.6-8.5 11.7-21.2 7.9-32.7s-13.7-19.9-25.7-21.7L381.2 150.3 316.9 18z"/></svg>';

		$rating_html = '
						<div class="fcvote-form-group">
							<label class="fcvote-form-label">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_RATING') . '</label>
							<div class="fcvote-review-rating" style="display:flex;gap:2px;">
								<input type="hidden" name="rating" value="' . ($rating_value ?: '') . '" />';

		for ($i = 1; $i <= $rating_stars; $i++)
		{
			$rating_html .= '
								<button type="button" class="fcvote-review-star" data-value="' . $i . '"
									aria-label="' . $i . ' / ' . $rating_stars . '" title="' . $i . ' / ' . $rating_stars . '"
									onclick="fcvote_review_set_rating(this); return false;"
									style="background:none;border:0;padding:0;margin:0;cursor:pointer;color:' . ($i <= $rating_value ? '#f5a623' : '#ccc') . ';">' . $star_svg . '</button>';
		}

		$rating_html .= '
							</div>
							<div class="fc-mssg fc-warning fc-nobgimage fcvote-review-rating-error" style="display:none;">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_RATING') . '</div>
						</div>';

		// Composite voting: the overall rating is calculated from the rating characteristics (small stars), the overall stars are read-only
		$rv_chars = flexicontent_html::getVotingCharacteristics($field);

		if ($rv_chars)
		{
			$rv_resolution = $this->getReviewResolution($field);
			$rv_stored     = ($review && trim((string) $review->custom_ratings) !== '') ? (array) json_decode((string) $review->custom_ratings, true) : array();
			$rv_history    = \Joomla\CMS\Factory::getApplication()->getSession()->get('vote_history', array(), 'flexicontent');
			$rv_vals       = array();

			foreach ($rv_chars as $xid => $rv_char)
			{
				$v = 0;

				if (!empty($rv_stored[$xid]))
				{
					$v = (int) round(((int) $rv_stored[$xid]) * $rating_stars / 100);
				}
				elseif (!empty($rv_history[$content_id][$xid]))
				{
					$v = (int) round(((int) $rv_history[$content_id][$xid]) * $rating_stars / $rv_resolution);
				}

				$rv_vals[$xid] = max(0, min($rating_stars, $v));
			}

			$rv_main = !in_array(0, $rv_vals, true) ? max(1, (int) round(array_sum($rv_vals) / count($rv_vals))) : 0;
			$star_svg_small = str_replace('1.8em', '1.25em', $star_svg);

			// Overall rating (read-only, calculated by fcvote.js from the characteristics, and by the server)
			$rating_html = '
						<div class="fcvote-form-group">
							<label class="fcvote-form-label">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_RATING') . '</label>
							<div class="fcvote-review-rating fcvote-review-rating-main" data-main="1" style="display:flex;gap:2px;pointer-events:none;">
								<input type="hidden" name="rating" value="' . ($rv_main ?: '') . '" />';

			for ($i = 1; $i <= $rating_stars; $i++)
			{
				$rating_html .= '
								<span class="fcvote-review-star" data-value="' . $i . '" style="color:' . ($i <= $rv_main ? '#f5a623' : '#ccc') . ';">' . $star_svg . '</span>';
			}

			$rating_html .= '
							</div>
						</div>

						<div class="fcvote-form-group">
							<div class="fcvote-review-chars" style="display:grid;grid-template-columns:repeat(' . (count($rv_chars) % 2 ? 3 : 2) . ',minmax(0,1fr));gap:12px 24px;">';

			foreach ($rv_chars as $xid => $rv_char)
			{
				$rating_html .= '
								<div class="fcvote-review-char">
									<div class="fcvote-form-label fcvote-review-char-title"' . ($rv_char->desc !== '' ? ' data-fcvote-tip="' . htmlspecialchars($rv_char->desc, ENT_QUOTES, 'UTF-8') . '" style="cursor:help;"' : '') . '>' . htmlspecialchars($rv_char->title !== '' ? $rv_char->title : (string) $xid, ENT_QUOTES, 'UTF-8') . '</div>
									<div class="fcvote-review-rating fcvote-review-xrating" style="display:flex;gap:2px;">
										<input type="hidden" name="xrating[' . (int) $xid . ']" value="' . ($rv_vals[$xid] ?: '') . '" />';

				for ($i = 1; $i <= $rating_stars; $i++)
				{
					$rating_html .= '
										<button type="button" class="fcvote-review-star" data-value="' . $i . '"
											aria-label="' . $i . ' / ' . $rating_stars . '" data-fcvote-tip="' . $i . ' / ' . $rating_stars . '"
											onclick="fcvote_review_set_xrating(this); return false;"
											style="background:none;border:0;padding:0;margin:0;cursor:pointer;color:' . ($i <= $rv_vals[$xid] ? '#f5a623' : '#ccc') . ';">' . $star_svg_small . '</button>';
				}

				$rating_html .= '
									</div>
								</div>';
			}

			$rating_html .= '
							</div>
							<div class="fc-mssg fc-warning fc-nobgimage fcvote-review-rating-error" style="display:none;">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_RATING_ALL') . '</div>
						</div>';
		}

		// Delete button (only if the user already has a review)
		$delete_html = $review_has_text
			? ' <input type="button" class="btn btn-danger fcvote_review_form_delete_btn"
					data-confirm="' . htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_DELETE_CONFIRM'), ENT_COMPAT, 'UTF-8') . '"
					onclick="fcvote_delete_review(\'' . $html_tagid . '\', this.form); return false;"
					value="' . htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_DELETE'), ENT_COMPAT, 'UTF-8') . '"
				/>'
			: '';

		$layouts_path = null;

		/**
		 * field: 'Voting' field
		 * item: item or category record
		 * type: 'item' or 'category'
		 * review: review record
		 * html_tagid: HTML tag id of target box
		 * user => user object (of user submiting the review)
		 */

		$review_type = 'item';

		$rv_max  = $this->getReviewMaxLength($field);
		$rv_text = $review ? (string) $review->text : '';

		$title_html = flexicontent_html::reviewsNoTitle($field) ? '' : '
						<div class="fcvote-form-group">
							<label class="fcvote-form-label" for="fcvote_review_form_' . $item->id . '_title">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_TITLE') . '</label>
							<input type="text" name="title"
								value="'.htmlspecialchars( ($review ? $review->title : ''), ENT_COMPAT, 'UTF-8' ).'"
								id="fcvote_review_form_' . $item->id . '_title"
							/>
						</div>
';

		$result = (object) array(
			'html' => '
				<form id="fcvote_review_form_' . $item->id . '" name="fcvote_review_form_' . $item->id . '" action="javascript:;">

					<input type="hidden" name="review_id"  value="'. ($review ? $review->id : '').'" form="fcvote_review_form_' . $item->id . '" />
					<input type="hidden" name="content_id"  value="' . $item->id . '" />
					<input type="hidden" name="review_type" value="' . $review_type . '" />
					<input type="hidden" name="' . \Joomla\CMS\Session\Session::getFormToken() . '" value="1" />

					<div class="fcvote-form-fields">' . $rating_html . $title_html . '

						<div class="fcvote-form-group">
							<label class="fcvote-form-label" for="fcvote_review_form_' . $item->id . '_name">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_NAME') . '</label>
							' . ($user->id ? '<div class="fcvote-form-name" style="padding:0.4em 0;">' . htmlspecialchars($user->name, ENT_COMPAT, 'UTF-8') . '</div>' : '
							<input required type="text" name="name" maxlength="100"
								value="'.htmlspecialchars( ($review ? $review->name : ''), ENT_COMPAT, 'UTF-8' ).'"
								id="fcvote_review_form_' . $item->id . '_name"
							/>') . '
						</div>

						<div class="fcvote-form-group">
							<label class="fcvote-form-label" for="fcvote_review_form_' . $item->id . '_email">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_EMAIL') . '</label>
							' . ($user->id ? '<div class="fcvote-form-email" style="padding:0.4em 0;">' . htmlspecialchars($user->email, ENT_COMPAT, 'UTF-8') . '</div>' : '
							<input required type="text" name="email"
								value="'.htmlspecialchars( ($review ? $review->email : ''), ENT_COMPAT, 'UTF-8' ).'"
								id="fcvote_review_form_' . $item->id . '_email"
							/>') . '
						</div>

						<div class="fcvote-form-group">
							<label class="fcvote-form-label" for="fcvote_review_form_' . $item->id . '_text">'.\Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_TEXT').'</label>
							<textarea required name="text" rows="4" id="fcvote_review_form_' . $item->id . '_text"' . ($rv_max ? ' maxlength="' . $rv_max . '" data-fcvote-max="' . $rv_max . '"' : '') . ' >' . htmlspecialchars($rv_text, ENT_COMPAT, 'UTF-8') . '</textarea>
							' . ($rv_max ? '<div class="fcvote-counter">' . (function_exists('mb_strlen') ? mb_strlen($rv_text, 'UTF-8') : strlen($rv_text)) . '/' . $rv_max . '</div>' : '') . '
						</div>

						<div class="fcvote-form-group fcvote-form-submit">
							<input type="button" class="btn btn-success fcvote_review_form_submit_btn"
								onclick="fcvote_submit_review_form(\'' . $html_tagid . '\', this.form); return false;"
								value="' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_SUMBIT') . '"
							/>' . $delete_html . '
						</div>

					</div>

				</form>
		');

		jexit(json_encode($result));
	}


	function storereviewform()
	{
		// Check for request forgeries
		$this->checkReviewToken();

		$app  = \Joomla\CMS\Factory::getApplication();
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$content_id  = $this->input->get('content_id', 0, 'int');
		$review_type = $this->input->get('review_type', 'item', 'cmd');

		$errors = array();

		$this->loadReviewLanguage();

		// Validate title
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/reviewtranslations.php';
		$title = FlexicontentReviewTranslations::filter($this->input->get('title', '', 'raw'), 255);  // Plain text, escaped when displayed

		// Validate name: required for guests, logged users are identified by their account (their name is not stored in the review)
		$name = $user->id ? '' : trim(flexicontent_html::dataFilter($this->input->get('name', '', 'string'), $maxlength=100, 'STRING', 0));  // Decode entities, and strip HTML

		// Validate email
		$email = $user->id ? $user->email : flexicontent_html::dataFilter($this->input->get('email', '', 'string'), $maxlength=255, 'EMAIL', 0);  // Validate email

		// Validate text
		$text = FlexicontentReviewTranslations::filter($this->input->get('text', '', 'raw'), 10000);  // Plain text, escaped when displayed

		// Rating (number of stars), it is validated against the field's configuration below
		$rating = $this->input->get('rating', 0, 'int');


		/**
		 * Check for validation failures on posted data
		 */

		if (!$content_id)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_CONTENT_ID');
		}

		if (!$user->id && $name === '')
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NAME');
		}

		if (!$email)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_EMAIL');
		}
		elseif (!$user->id)
		{
			$query = 'SELECT id FROM #__users WHERE email = ' . $db->Quote($email);
			$reviewer = $db->setQuery($query)->loadObject();

			if ($reviewer)
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_PLEASE_LOGIN');
			}
		}

		if (!$text)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_TEXT');
		}

		if ($review_type !== 'item')
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_TYPE_UNSUPPORTED');
		}


		/**
		 * Do voting / reviewing permissions check
		 */

		if (!count($errors))
		{
			$item  = null;
			$field = null;
			$this->reviewPrepare($content_id, $item, $field, $errors, $_checkSubmit = true);
		}

		// Language versions that share their reviews: a user has a single review for all of them, it is updated in the item that holds it
		if (!count($errors))
		{
			$review_item_id = flexicontent_html::getUserReviewItemId($content_id, $field);

			if ($review_item_id !== (int) $content_id)
			{
				$content_id = $review_item_id;
				$item  = null;
				$field = null;
				$this->reviewPrepare($content_id, $item, $field, $errors, $_checkSubmit = true);
			}
		}

		$char_votes = array();
		$char_percents = array();

		// Validate rating
		if (!count($errors))
		{
			$rating_stars = $this->getReviewStars($field);

			// Composite voting: the rating of every characteristic is required, the overall rating is calculated from them
			$rv_chars = flexicontent_html::getVotingCharacteristics($field);
			$char_votes = array();
			$char_percents = array();

			if ($rv_chars)
			{
				$posted = (array) $this->input->get('xrating', array(), 'array');
				$resolution = $this->getReviewResolution($field);

				foreach ($rv_chars as $xid => $rv_char)
				{
					$r = isset($posted[$xid]) ? (int) $posted[$xid] : 0;

					if ($r < 1 || $r > $rating_stars)
					{
						$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_RATING_ALL');
						break;
					}

					$char_votes[$xid]    = max(1, (int) round($r * $resolution / $rating_stars));
					$char_percents[$xid] = (int) round(100 * $char_votes[$xid] / $resolution);
				}
			}
			elseif ($rating < 1 || $rating > $rating_stars)
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_RATING');
			}
		}

		// Guests cannot be identified, so we allow only 1 review per email (logged users update their own review)
		if (!count($errors) && !$user->id)
		{
			$query = $db->getQuery(true)
				->select('COUNT(*)')
				->from('#__flexicontent_reviews')
				->where('content_id IN (' . implode(',', array_keys(flexicontent_html::getReviewItemGroups($content_id, $field)[(int) $content_id])) . ')')
				->where('type = ' . $db->Quote($review_type))
				->where('email = ' . $db->Quote($email));

			if ((int) $db->setQuery($query)->loadResult())
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_ALREADY');
			}
		}

		// Maximum length of the review text
		if (!count($errors))
		{
			$max_length = $this->getReviewMaxLength($field);
			$text_length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);

			if ($max_length && $text_length > $max_length)
			{
				$errors[] = \Joomla\CMS\Language\Text::sprintf('FLEXI_VOTE_REVIEW_ERR_TOO_LONG', $max_length);
			}
		}

		// A rating without review that the user gave to another language version is replaced by the rating of this review
		if (!count($errors) && !(int) $field->parameters->get('enable_extra_votes', 0))
		{
			$other_ids = array_diff(array_keys(flexicontent_html::getReviewItemGroups($content_id, $field)[(int) $content_id]), array((int) $content_id));

			// Logged users: ratings stored as records without text
			foreach (flexicontent_html::getUserRatingOnlyRecords($other_ids) as $rating_record)
			{
				$this->revertReviewVote($field, (int) $rating_record->content_id, (int) $rating_record->average_rating, $is_own = true);
				$db->setQuery('DELETE FROM #__flexicontent_reviews WHERE id = ' . (int) $rating_record->id)->execute();
			}

			// Votes (stars) of the current session, that are not stored in a record (the reverted ones are no longer in the session)
			$vote_history = \Joomla\CMS\Factory::getApplication()->getSession()->get('vote_history', array(), 'flexicontent');

			foreach ($other_ids as $other_id)
			{
				if (!empty($vote_history[$other_id]['main']))
				{
					$other_percent = (int) round(100 * $vote_history[$other_id]['main'] / $this->getReviewResolution($field));
					$this->revertReviewVote($field, (int) $other_id, $other_percent, $is_own = true);
				}
			}
		}

		// The rating of the review is also the rating (vote) of the item (not when using composite voting)
		$rating_percent = null;

		// False: the rating is not added to the votes of the item (same visitor has already voted), the review keeps it but it is not a vote
		$vote_counted = true;

		// Composite voting: true if the votes of all characteristics are stored by this save, null if they are not voted now
		$chars_stored = null;

		// The vote that this session remembers for the item may be the vote of a review that the session saved before.
		// A live review of this user has its rating in the DB, and that one is used. Otherwise the earlier review was
		// removed, which removed its vote, or it is the review of another e-mail address: there is no old vote to change.
		// Counting this rating as a change of it would mark the review as counted without adding a vote, and removing
		// the review would then take away the vote of another voter
		if (!count($errors))
		{
			$this->forgetReviewSessionVote($content_id);
		}

		if (!count($errors) && $char_votes)
		{
			// Composite voting: the overall rating is the average of the characteristics (as the voting does), every characteristic is a vote
			$resolution = $this->getReviewResolution($field);
			$vote_value = max(1, (int) round(array_sum($char_votes) / count($char_votes)));
			$rating_percent = (int) round(100 * $vote_value / $resolution);

			// Lazy class loading (was JLoader::register): loaded only if/when used.
			spl_autoload_register(static function ($class) {
				if ($class === 'FlexicontentControllerReviews' && is_file($f = JPATH_BASE . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'reviews.php')) require_once $f;
			}, true, true);

			// An existing review with counted ratings is the vote record of its author: its votes are changed, voting again
			// would either be refused (same visitor) or be counted twice. Without the access level for voting, the voting refuses
			$own_review = null;

			if ($user->id && in_array((int) $field->parameters->get('submit_acclvl', 1), $user->getAuthorisedViewLevels()))
			{
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_reviews.php';
				$own_review = new flexicontent_reviews($db);

				if (!$own_review->load(array('content_id' => $content_id, 'user_id' => (int) $user->id, 'type' => $review_type))
					|| (int) $own_review->state === -2
					|| trim((string) $own_review->custom_ratings) === ''
					|| !flexicontent_reviews::isVoteCounted(isset($own_review->attribs) ? $own_review->attribs : null)
				)
				{
					$own_review = null;
				}
			}

			try
			{
				if ($own_review)
				{
					$rman = new FlexicontentControllerReviews();
					$rman->setVoteInternal(true);
					$rman->changeReviewVotes(
						$content_id,
						(array) json_decode((string) $own_review->custom_ratings, true),
						$char_percents,
						$field,
						!flexicontent_reviews::hasCharVotes(isset($own_review->attribs) ? $own_review->attribs : null)
					);

					// The votes kept in the session are the old ratings of a later vote via the stars
					$session = \Joomla\CMS\Factory::getApplication()->getSession();
					$vote_history = $session->get('vote_history', array(), 'flexicontent');
					$vote_history[$content_id] = $char_votes + array('main' => $vote_value);
					$session->set('vote_history', $vote_history, 'flexicontent');
					$vote_marks = (array) $session->get('vote_marks', array(), 'flexicontent');
					$vote_marks[$content_id] = 1;
					$session->set('vote_marks', $vote_marks, 'flexicontent');
				}
				else
				{
					$vote = null;

					foreach ($char_votes as $xid => $char_vote)
					{
						$this->input->set('user_rating', $char_vote);
						$this->input->set('cid', $content_id);
						$this->input->set('xid', (int) $xid);
						$this->input->set('no_ajax', 0);

						$rman = new FlexicontentControllerReviews();
						$rman->setVoteInternal(true);
						$vote = $rman->ajaxvote();
					}

					// The votes are stored when the last one is accepted, and only if none of them was refused
					$vote_counted = $vote !== null && !empty($vote->vote_complete);
					$chars_stored = $vote_counted;
				}
			}
			catch (\Exception $e)
			{
				$errors[] = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
			}
		}

		elseif (!count($errors))
		{
			$resolution = $this->getReviewResolution($field);
			$vote_value = max(1, (int) round($rating * $resolution / $rating_stars));
			$rating_percent = (int) round(100 * $vote_value / $resolution);

			if (!(int) $field->parameters->get('enable_extra_votes', 0))
			{
				// Lazy class loading (was JLoader::register): loaded only if/when used.
				spl_autoload_register(static function ($class) {
					if ($class === 'FlexicontentControllerReviews' && is_file($f = JPATH_BASE . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'reviews.php')) require_once $f;
				}, true, true);

				$this->input->set('user_rating', $vote_value);
				$this->input->set('cid', $content_id);
				$this->input->set('xid', 'main');
				$this->input->set('no_ajax', 0);

				try
				{
					$rman = new FlexicontentControllerReviews();
					$rman->setVoteInternal(true);

					// Null: the vote was refused without an error (same visitor has already voted)
					$vote_counted = $rman->ajaxvote() !== null;
				}
				catch (\Exception $e)
				{
					$errors[] = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
				}
			}

			// Composite voting without characteristics: there is no voting
			else
			{
				$vote_counted = false;
			}
		}

		if (!count($errors))
		{
			// Get a 'flexicontent_reviews' \Joomla\CMS\Table\Table instance
			$__tblType = $type = 'flexicontent_reviews';
			$__tblPrefix = $prefix = '';
			$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			if ($__tblPrefix === 'TagsTable') {
				$review = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
			} elseif ($__tblPrefix === 'JTable') {
				$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
				$review = new $__tblClass($__tblDb);
			} else {
				$__tblClass = $__tblPrefix . ucfirst($__tblType);
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
				$review = new $__tblClass($__tblDb);
			}
			$review_id = 0;

			// Logged-in users may update only the review found by their server-side
			// identity. Guest submissions always create a new review; accepting a
			// caller-supplied ID would let one guest overwrite another guest's review.
			if ($user->id)
			{
				$review_props = array(
					'content_id' => $content_id,
					'user_id'    => (int) $user->id,
					'type'       => $review_type,
				);

				if ($review->load($review_props))
				{
					$review_id = (int) $review->id;
				}
				else
				{
					$review->reset();
				}
			}
			else
			{
				$review->reset();
			}

			// Moderation configuration of the voting (reviews) field
			$do_approval = (int) $field->parameters->get('do_approval', 1);
			$verify_email_ownership = (int) $field->parameters->get('verify_email_ownership', 1);

			// A review that was deleted by the user (trashed) is re-created, same for a record that has no text (rating only record, created by voting)
			$was_trashed = $review_id && (int) $review->state === -2;
			$had_text = $review_id && !$was_trashed && trim((string) $review->text) !== '';

			// Modification of an existing review that is currently approved: keep the old data
			if ($had_text && $review->approved)
			{
				$review->title_old = $review->title;
				$review->text_old  = $review->text;
			}

			// Language of the original text: set when the text is written for the first time, editing the review keeps it
			if (!$had_text)
			{
				$review->language = flexicontent_reviews::getOriginalLanguage($content_id);
			}

			$review->content_id = $content_id;
			$review->type  = $review_type;

			// Reviews without title: a stored title is left as it is, a new review has none
			if (!flexicontent_html::reviewsNoTitle($field))
			{
				$review->title = $title;
			}
			elseif (!$had_text)
			{
				$review->title = '';
			}

			$review->name  = $name;
			$review->email = $email;
			$review->user_id = $user->id;
			$review->text  = $text;
			$review->average_rating = $rating_percent;
			flexicontent_reviews::setVoteCounted($review, $vote_counted);

			if ($chars_stored !== null)
			{
				flexicontent_reviews::setCharVotes($review, $chars_stored);
			}

			// Composite voting: the ratings of the characteristics (percent)
			if ($char_percents)
			{
				$review->custom_ratings = json_encode($char_percents);
			}

			// New or modified reviews need approval (if configured), the same as in the backend controller
			$review->approved = $do_approval ? 0 : 1;

			if (!$review_id || $was_trashed)
			{
				// New reviews are published, visibility is controlled by approval
				$review->state = 1;

				// Email of logged users is owned by them, for guests it needs verification (if configured)
				$review->verified = ($user->id || !$verify_email_ownership) ? 1 : 0;
			}

			// Set the submit / update dates
			$review->check();

			// Save review into DB
			if (!$review->store())
			{
				$errors[] = \Joomla\CMS\Language\Text::sprintf('FLEXI_VOTE_REVIEW_ERR_STORE', htmlspecialchars((string) $review->getError(), ENT_QUOTES, 'UTF-8'));
			}

			// Notify the configured recipients, before the translation that may take long (never fails the saving)
			else
			{
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/reviewnotifier.php';
				FlexicontentReviewNotifier::notify($review, $item, $user, (bool) $had_text, $rating_stars);

				// A review published without approval is translated now (if enabled in the voting field)
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/reviewtranslator.php';
				FlexicontentReviewTranslator::autoTranslate(array($review->id));

				// Cached pages have the old list of reviews
				$this->cleanReviewCache();
			}
		}

		// The vote that this session remembers for the item is now the vote of the saved review
		if (!count($errors) && $vote_counted)
		{
			$session = \Joomla\CMS\Factory::getApplication()->getSession();
			$review_votes = (array) $session->get('review_votes', array(), 'flexicontent');
			$review_votes[$content_id] = 1;
			$session->set('review_votes', $review_votes, 'flexicontent');
		}

		// Create success response
		if (!count($errors))
		{
			$mssg = \Joomla\CMS\Language\Text::_(
				'FLEXI_VOTE_REVIEW_MSG_' . ($had_text ? 'UPDATED' : 'SAVED') . ($review->approved ? '' : '_PENDING')
			);

			$result = (object) array(
				'error' => 0,
				'html' => '
					<div class="fc-mssg fc-success fc-nobgimage">
						<button type="button" class="close" data-dismiss="alert">&times;</button>
						' . $mssg . '
					</div>'
			);
		}

		// Create error response
		else
		{
			$result = (object) array(
				'error' => 1,
				'html' => '
					<div class="fc-mssg fc-warning fc-nobgimage">
						<button type="button" class="close" data-dismiss="alert">&times;</button>
						' . implode('<br>', $errors) . '
					</div>'
			);
		}

		// Send response to client
		jexit(json_encode($result));
	}



	/**
	 * Ajax task to delete the review of the current (logged) user
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function deletereviewform()
	{
		// Check for request forgeries
		$this->checkReviewToken();

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$content_id  = $this->input->get('content_id', 0, 'int');
		$review_type = $this->input->get('review_type', 'item', 'cmd');

		$errors = array();

		$this->loadReviewLanguage();

		if (!$content_id)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_CONTENT_ID');
		}

		if ($review_type !== 'item')
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_TYPE_UNSUPPORTED');
		}

		// Only logged users can delete their own review
		if (!count($errors) && !$user->id)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_LOGIN_REQUIRED');
		}

		// Check that reviews are enabled and the content exists (submission permission is not needed for deleting)
		if (!count($errors))
		{
			$item  = null;
			$field = null;
			$this->reviewPrepare($content_id, $item, $field, $errors, $_checkSubmit = false);
		}

		if (!count($errors))
		{
			$__tblType = $type = 'flexicontent_reviews';
			$__tblPrefix = $prefix = '';
			$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			if ($__tblPrefix === 'TagsTable') {
				$review = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
			} elseif ($__tblPrefix === 'JTable') {
				$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
				$review = new $__tblClass($__tblDb);
			} else {
				$__tblClass = $__tblPrefix . ucfirst($__tblType);
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
				$review = new $__tblClass($__tblDb);
			}

			// The review may belong to another language version of the item, if they share their reviews
			$content_id = flexicontent_html::getUserReviewItemId($content_id, $field);

			$review_props = array(
				'content_id' => $content_id,
				'user_id'    => (int) $user->id,
				'type'       => $review_type,
			);

			if (!$review->load($review_props) || (int) $review->state === -2)
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_FOUND');
			}
			else
			{
				$old_percent = (int) $review->average_rating;
				$old_attribs = isset($review->attribs) ? $review->attribs : null;
				$vote_counted = flexicontent_reviews::isVoteCounted($old_attribs);

				// Two requests that arrive together both read the review as not trashed. Only the one that moves it to the
				// trash goes on and takes its vote away: this statement changes the row for one of them only
				$__tblDb->setQuery('UPDATE #__flexicontent_reviews SET state = -2 WHERE id = ' . (int) $review->id . ' AND state <> -2')->execute();
				$trashed_now = (int) $__tblDb->getAffectedRows() === 1;

				// The review is moved to the trash (it can be seen / restored in the backend), its rating is removed
				$review->state = -2;
				$review->average_rating = 0;
				flexicontent_reviews::setVoteCounted($review, true);
				flexicontent_reviews::setCharVotes($review, false);

				if (!$trashed_now)
				{
					$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_FOUND');
				}

				elseif (!$review->store())
				{
					$errors[] = \Joomla\CMS\Language\Text::sprintf('FLEXI_VOTE_REVIEW_ERR_STORE', htmlspecialchars((string) $review->getError(), ENT_QUOTES, 'UTF-8'));
				}

				// The rating of the review is also the user's vote, remove it from the item's rating (if it was added to it)
				elseif ($vote_counted)
				{
					$this->revertReviewVote($field, $content_id, $old_percent, $is_own = true, $review->custom_ratings, $old_attribs);
				}

				// Cached pages have the old list of reviews
				if (!count($errors))
				{
					$this->cleanReviewCache();
				}
			}
		}

		$result = (object) array(
			'error' => count($errors) ? 1 : 0,
			'html'  => '
				<div class="fc-mssg ' . (count($errors) ? 'fc-warning' : 'fc-success') . ' fc-nobgimage">
					<button type="button" class="close" data-dismiss="alert">&times;</button>
					' . (count($errors) ? implode('<br>', $errors) : \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_MSG_DELETED')) . '
				</div>'
		);

		jexit(json_encode($result));
	}


	/**
	 * Renders the reviews list (or a single review) using the layout of the voting field, in 'list-only' mode ($prop = 'display_reviews')
	 *
	 * @param   object  $item                  The item record
	 * @param   object  $field                 The voting field (with its parameters)
	 * @param   int     $rv_chunk_offset       0: the whole list (rating, buttons, own review, first reviews), > 0: only the next reviews
	 * @param   int     $rv_single_review_id   If set, only this review is rendered (e.g. after the quick edit by a moderator)
	 * @param   int     $rv_star_filter        Only the reviews with this rating (number of stars), 0: all reviews
	 * @param   bool    $rv_inline_box         The list is displayed in the page ('All reviews' button), not in the modal window (next reviews loaded by scrolling)
	 * @param   bool    $rv_full               Full mode: the display of the field (stars, counter / button) and the reviews card of the item view, used to refresh the page without reloading it
	 *
	 * @return  string|array  The HTML, in the full mode an array: field => display of the field, card => reviews card
	 */
	private function renderReviewsTemplate($item, $field, $rv_chunk_offset = 0, $rv_single_review_id = 0, $rv_star_filter = 0, $rv_inline_box = false, $rv_full = false)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// Variables expected by the layout of the voting field
		$vote = $db->setQuery(
			$db->getQuery(true)
				->select('rating_sum, rating_count')
				->from('#__content_rating')
				->where('content_id = ' . (int) $item->id)
		)->loadObject();

		$field->item_id    = (int) $item->id;
		$field->item_title = (string) $item->title;

		$prop              = $rv_full ? 'display' : 'display_reviews';
		$allow_reviews     = 1;
		$reviews_placement = 0;
		$view              = 'item';
		$pretext = $posttext = '';

		// Full mode: same variables as the display of the field in the item view (voting field of the core plugin)
		if ($rv_full)
		{
			$allow_reviews     = (int) $field->parameters->get('allow_reviews', 0);
			$reviews_placement = (int) $field->parameters->get('reviews_placement', 0);

			$vote_submit_inview = FLEXIUtilities::paramToArray($field->parameters->get('vote_submit_inview', array('item')));

			if (!in_array('item', $vote_submit_inview))
			{
				$vote = $vote ?: new stdClass;
				$vote->allow_vote = false;
			}

			// Text before / after the field
			foreach (array('pretext', 'posttext') as $_pt)
			{
				$_pt_value = $field->parameters->get($_pt, '');

				if ($_pt_value !== '')
				{
					$_cacheable = false;
					$$_pt = (string) FlexicontentFields::replaceFieldValue($field, $item, $_pt_value, $_pt, $_cacheable);
				}
			}
		}

		include(JPATH_PLUGINS . '/flexicontent_fields/core/tmpl/voting/value_default.php');

		if ($rv_full)
		{
			return array(
				'field' => (string) $field->display,
				'card'  => (string) $field->display_reviews,
			);
		}

		return (string) $field->display_reviews;
	}


	/**
	 * Ajax task: get the HTML of the reviews list of an item (loaded on demand, e.g. when the 'N Reviews' button is clicked)
	 * The list is created by the layout of the voting field, in 'list-only' mode ($prop = 'display_reviews')
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function getreviewslist()
	{
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$content_id = $this->input->get('content_id', 0, 'int');

		$errors = array();
		$html   = '';

		$this->loadReviewLanguage();

		if (!$content_id)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_CONTENT_ID');
		}
		else
		{
			// Check that reviews are enabled and the content exists (submission permission is not needed for displaying)
			$item  = null;
			$field = null;
			$this->reviewPrepare($content_id, $item, $field, $errors, $_checkSubmit = false);
		}

		// The user must be able to view the item
		if (!count($errors) && !flexicontent_security::canViewReviewedItem($item->id, $user, $reading = true))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR');
		}

		if (!count($errors))
		{
			// Offset of the first review to return, 0: the whole list (rating, buttons, own review, first reviews), > 0: only the next reviews
			// Filter by rating (number of stars, 0: all reviews), 'inline': the list is displayed in the page (not in the modal window)
			$html = $this->renderReviewsTemplate(
				$item, $field,
				max(0, $this->input->get('offset', 0, 'int')),
				0,
				max(0, $this->input->get('star', 0, 'int')),
				(bool) $this->input->get('inline', 0, 'int')
			);
		}

		jexit(json_encode((object) array(
			'error' => count($errors) ? 1 : 0,
			'html'  => count($errors)
				? '<div class="fc-mssg fc-warning fc-nobgimage">' . implode('<br>', $errors) . '</div>'
				: $html
		)));
	}


	/**
	 * Ajax task: get the original title and text of a review, that is displayed translated
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function getreviewtext()
	{
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$review_id = $this->input->get('review_id', 0, 'int');
		$errors    = array();

		$this->loadReviewLanguage();

		// The 2nd argument asks the Falang database driver to not translate the original, other drivers ignore it
		$review = $review_id
			? $db->setQuery(
				$db->getQuery(true)
					->select('id, content_id, title, text, language')
					->from('#__flexicontent_reviews')
					->where('id = ' . (int) $review_id)
					->where('type = ' . $db->Quote('item'))
			)->loadObject('stdClass', false)
			: null;

		$item  = null;
		$field = null;

		if (!$review)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_FOUND');
		}
		else
		{
			$this->reviewPrepare((int) $review->content_id, $item, $field, $errors, $_checkSubmit = false);
		}

		// The user must be able to view the item
		if (!count($errors) && !flexicontent_security::canViewReviewedItem((int) $item->id, $user))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR');
		}

		// And the review: the same conditions as in the reviews list
		if (!count($errors))
		{
			$query = $db->getQuery(true)
				->select('COUNT(*)')
				->from('#__flexicontent_reviews AS r')
				->where(flexicontent_html::reviewsVisibleWhere($db, array((int) $review->content_id)))
				->where('r.id = ' . (int) $review->id);

			if (!flexicontent_html::reviewsMultilang($field) || !(int) $db->setQuery($query)->loadResult())
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_FOUND');
			}
		}

		// The texts are sent as HTML, like they are displayed in the list
		jexit(json_encode(count($errors)
			? array('error' => 1, 'msg' => strip_tags(implode(' ', $errors)))
			: array(
				'error'    => 0,
				'title'    => flexicontent_html::reviewsNoTitle($field) ? '' : htmlspecialchars((string) $review->title, ENT_QUOTES, 'UTF-8'),
				'text'     => nl2br(htmlspecialchars((string) $review->text, ENT_QUOTES, 'UTF-8')),
				'language' => (string) $review->language,
			)
		));
	}


	/**
	 * Ajax task: get the current HTML of the voting field of an item (stars, reviews counter / button) and of its reviews card,
	 * used to refresh the item page after the reviews changed, without reloading the page
	 * The HTML is created by the layout of the voting field, as in the item view
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function getreviewsrefresh()
	{
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$content_id = $this->input->get('content_id', 0, 'int');

		$errors = array();
		$result = (object) array('error' => 0);

		$this->loadReviewLanguage();

		if (!$content_id)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_CONTENT_ID');
		}
		else
		{
			$item  = null;
			$field = null;
			$this->reviewPrepare($content_id, $item, $field, $errors, $_checkSubmit = false);
		}

		// The user must be able to view the item
		if (!count($errors) && !flexicontent_security::canViewReviewedItem($item->id, $user, $reading = true))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR');
		}

		// Composite voting (extra votes) is not supported by the refresh, the page must be reloaded
		if (!count($errors) && (int) $field->parameters->get('enable_extra_votes', 0))
		{
			$errors[] = 'Composite voting';
		}

		if (!count($errors))
		{
			// Same state as in the item view (e.g. the aggregate rating markup)
			$this->input->set('flexi_callview', 'item');

			$rendered = $this->renderReviewsTemplate($item, $field, 0, 0, 0, true, $rv_full = true);

			$result->field = $rendered['field'];
			$result->card  = $rendered['card'];
		}
		else
		{
			$result->error = 1;
			$result->msg   = implode(' ', $errors);
		}

		jexit(json_encode($result));
	}


	/**
	 * Ajax task: the current user (or guest) marks a review as useful / not useful ('Was this helpful?')
	 * Voting again with the same answer removes the vote, voting with the other answer changes the vote
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function votereviewuseful()
	{
		// Check for request forgeries
		$this->checkReviewToken();

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$review_id = $this->input->get('review_id', 0, 'int');
		$answer    = $this->input->get('vote', '', 'cmd');

		$errors = array();
		$result = (object) array('error' => 0);

		$this->loadReviewLanguage();

		// The review must be visible: published, approved and with text
		$review = $review_id
			? $db->setQuery(
				$db->getQuery(true)
					->select('id, content_id, user_id, useful_yes, useful_no')
					->from('#__flexicontent_reviews')
					->where('id = ' . (int) $review_id)
					->where('type = ' . $db->Quote('item'))
					->where('state = 1')
					->where('approved = 1')
					->where('CHAR_LENGTH(TRIM(text)) > 0')
			)->loadObject()
			: null;

		if (!$review || !in_array($answer, array('yes', 'no'), true))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_FOUND');
		}

		if (!count($errors))
		{
			// Check that reviews are enabled and get the configuration of the field
			$item  = null;
			$field = null;
			$this->reviewPrepare((int) $review->content_id, $item, $field, $errors, $_checkSubmit = false);
		}

		// The user must be able to view the item
		if (!count($errors) && !flexicontent_security::canViewReviewedItem($item->id, $user))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR');
		}

		if (!count($errors))
		{
			// 0: disabled, 1: logged users, 2: anyone (guests are identified by IP address)
			$useful_mode = (int) $field->parameters->get('reviews_useful', 1);

			if (!$useful_mode)
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_USEFUL_DISABLED');
			}
			elseif ($useful_mode === 1 && !$user->id)
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_LOGIN_REQUIRED');
			}
			elseif ($user->id && (int) $review->user_id === (int) $user->id)
			{
				$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_USEFUL_OWN');
			}
		}

		if (!count($errors))
		{
			list($uid, $ip) = flexicontent_html::getReviewVoterKey();

			$where_voter = 'review_id = ' . (int) $review->id . ' AND user_id = ' . (int) $uid . ' AND ip = ' . $db->Quote($ip);
			$previous    = $db->setQuery('SELECT vote FROM #__flexicontent_reviews_useful WHERE ' . $where_voter)->loadResult();
			$new         = $answer === 'yes' ? 1 : 0;
			$col         = array(1 => 'useful_yes', 0 => 'useful_no');

			if ($previous !== null && (int) $previous === $new)
			{
				// Same answer again: remove the vote
				$db->setQuery('DELETE FROM #__flexicontent_reviews_useful WHERE ' . $where_voter)->execute();
				$db->setQuery('UPDATE #__flexicontent_reviews SET ' . $col[$new] . ' = GREATEST(' . $col[$new] . ' - 1, 0) WHERE id = ' . (int) $review->id)->execute();
				$my_vote = '';
			}
			elseif ($previous !== null)
			{
				// Other answer: change the vote
				$db->setQuery('UPDATE #__flexicontent_reviews_useful SET vote = ' . $new . ', vote_date = ' . $db->Quote(\Joomla\CMS\Factory::getDate()->toSql()) . ' WHERE ' . $where_voter)->execute();
				$db->setQuery('UPDATE #__flexicontent_reviews SET ' . $col[$new] . ' = ' . $col[$new] . ' + 1, ' . $col[1 - $new] . ' = GREATEST(' . $col[1 - $new] . ' - 1, 0) WHERE id = ' . (int) $review->id)->execute();
				$my_vote = $answer;
			}
			else
			{
				// New vote
				$db->setQuery(
					'INSERT INTO #__flexicontent_reviews_useful (review_id, user_id, ip, vote, vote_date) VALUES ('
					. (int) $review->id . ', ' . (int) $uid . ', ' . $db->Quote($ip) . ', ' . $new . ', ' . $db->Quote(\Joomla\CMS\Factory::getDate()->toSql()) . ')'
				)->execute();
				$db->setQuery('UPDATE #__flexicontent_reviews SET ' . $col[$new] . ' = ' . $col[$new] . ' + 1 WHERE id = ' . (int) $review->id)->execute();
				$my_vote = $answer;
			}

			$counts = $db->setQuery('SELECT useful_yes, useful_no FROM #__flexicontent_reviews WHERE id = ' . (int) $review->id)->loadObject();

			$result->my_vote     = $my_vote;
			$result->useful_yes  = (int) $counts->useful_yes;
			$result->useful_no   = (int) $counts->useful_no;
			$result->count_text  = $result->useful_yes
				? \Joomla\CMS\Language\Text::plural('FLEXI_VOTE_REVIEW_USEFUL_N', $result->useful_yes)
				: '';
		}

		if (count($errors))
		{
			$result->error = 1;
			$result->msg   = implode("\n", $errors);
		}

		jexit(json_encode($result));
	}


	/**
	 * Loads a review that a moderator wants to edit, and checks the permissions
	 *
	 * @param   int     $review_id   The review id
	 * @param   array   $errors      Array of error messages (to be extended)
	 *
	 * @return  \Joomla\CMS\Table\Table|null   The review (Table object), null on error
	 */
	private function loadReviewForModerator($review_id, & $errors)
	{
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$__tblType = $type = 'flexicontent_reviews';
		$__tblPrefix = $prefix = '';
		$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if ($__tblPrefix === 'TagsTable') {
			$review = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
		} elseif ($__tblPrefix === 'JTable') {
			$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
			$review = new $__tblClass($__tblDb);
		} else {
			$__tblClass = $__tblPrefix . ucfirst($__tblType);
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
			$review = new $__tblClass($__tblDb);
		}

		if (!$review_id || !$review->load($review_id) || (int) $review->state === -2 || $review->type !== 'item')
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_FOUND');
			return null;
		}

		if (!$user->authorise('core.edit.state', 'com_content.article.' . (int) $review->content_id))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NO_PERMISSION');
			return null;
		}

		// Check that reviews are enabled and the content exists
		$item  = null;
		$field = null;
		$this->reviewPrepare((int) $review->content_id, $item, $field, $errors, $_checkSubmit = false);

		return count($errors) ? null : $review;
	}


	/**
	 * Ajax task: the form for the quick edit of a review by a moderator (fix typos, approve)
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function getreviewedit()
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$review_id = $this->input->get('review_id', 0, 'int');
		$errors    = array();

		$this->loadReviewLanguage();

		$review = $this->loadReviewForModerator($review_id, $errors);

		if ($review)
		{
			$author = $review->user_id
				? $db->setQuery('SELECT name FROM #__users WHERE id = ' . (int) $review->user_id)->loadResult()
				: '';
			$author = $author ?: (trim((string) $review->name) !== '' ? $review->name : \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_GUEST'));

			$form_id = 'fcvote_review_edit_form_' . (int) $review->id;

			$item  = null;
			$field = null;
			$this->reviewPrepare((int) $review->content_id, $item, $field, $errors, $_checkSubmit = false);

			$title_html = flexicontent_html::reviewsNoTitle($field) ? '' : '
						<div class="fcvote-form-group">
							<label class="fcvote-form-label" for="' . $form_id . '_title">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_TITLE') . '</label>
							<input type="text" name="title" id="' . $form_id . '_title" maxlength="255"
								value="' . htmlspecialchars((string) $review->title, ENT_COMPAT, 'UTF-8') . '" />
						</div>
';

			// Composite voting: ratings of the characteristics (read-only, as the overall rating)
			$rv_extra_html = '';
			$rv_chars      = flexicontent_html::getVotingCharacteristics(flexicontent_html::getVotingFieldConfig());

			if ($rv_chars && trim((string) $review->custom_ratings) !== '')
			{
				$rv_extra = (array) json_decode((string) $review->custom_ratings, true);

				foreach ($rv_chars as $rv_xid => $rv_char)
				{
					if (!isset($rv_extra[$rv_xid]))
					{
						continue;
					}

					$rv_extra_html .= '<span class="fcvote-review-extra-item">'
						. '<span class="fcvote-review-extra-title">' . htmlspecialchars($rv_char->title !== '' ? $rv_char->title : (string) $rv_xid, ENT_QUOTES, 'UTF-8') . '</span> '
						. flexicontent_html::reviewStars((int) $rv_extra[$rv_xid], flexicontent_html::reviewStarsCount(), '0.8em')
						. '</span>';
				}

				$rv_extra_html = $rv_extra_html !== '' ? '<div class="fcvote-review-extra">' . $rv_extra_html . '</div>' : '';
			}

			$html = '
				<form id="' . $form_id . '" name="' . $form_id . '" action="javascript:;">

					<input type="hidden" name="review_id" value="' . (int) $review->id . '" />
					<input type="hidden" name="' . \Joomla\CMS\Session\Session::getFormToken() . '" value="1" />

					<div class="fcvote-form-fields">

						<div class="fcvote-form-group">
							<span class="fcvote-review-author">' . htmlspecialchars((string) $author, ENT_QUOTES, 'UTF-8') . '</span>
							' . ((int) $review->average_rating > 0 ? '<div>' . flexicontent_html::reviewStars($review->average_rating, flexicontent_html::reviewStarsCount(), '1em') . '</div>' : '') . $rv_extra_html . '
						</div>
' . $title_html . '
						<div class="fcvote-form-group">
							<label class="fcvote-form-label" for="' . $form_id . '_text">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_TEXT') . '</label>
							<textarea required name="text" rows="6" id="' . $form_id . '_text">' . htmlspecialchars((string) $review->text, ENT_COMPAT, 'UTF-8') . '</textarea>
						</div>

						<div class="fcvote-form-group">
							<label class="fcvote-switch">
								<input type="checkbox" name="approved" value="1"' . ((int) $review->approved ? ' checked="checked"' : '') . ' />
								<span class="fcvote-switch-slider"></span>
								<span class="fcvote-switch-label">' . \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_APPROVED') . '</span>
							</label>
						</div>

						<div class="fcvote-form-group fcvote-form-submit">
							<input type="button" class="btn btn-success fcvote_review_form_submit_btn"
								onclick="fcvote_review_edit_save(this.form); return false;"
								value="' . htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_SAVE'), ENT_COMPAT, 'UTF-8') . '" />
						</div>

					</div>

				</form>';
		}

		jexit(json_encode((object) array(
			'error' => count($errors) ? 1 : 0,
			'html'  => count($errors)
				? '<div class="fc-mssg fc-warning fc-nobgimage">' . implode('<br>', $errors) . '</div>'
				: $html
		)));
	}


	/**
	 * Ajax task: save the quick edit of a review by a moderator (title, text, approved), the rating and the author are not changed
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function savereviewedit()
	{
		// Check for request forgeries
		$this->checkReviewToken();

		$review_id = $this->input->get('review_id', 0, 'int');
		$errors    = array();

		$this->loadReviewLanguage();

		// Plain text, escaped when displayed
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/reviewtranslations.php';
		$title    = FlexicontentReviewTranslations::filter($this->input->get('title', '', 'raw'), 255);
		$text     = FlexicontentReviewTranslations::filter($this->input->get('text', '', 'raw'), 10000);
		$approved = $this->input->get('approved', 0, 'int') ? 1 : 0;

		$review = $this->loadReviewForModerator($review_id, $errors);

		if ($review && trim($text) === '')
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_TEXT');
		}

		if (!count($errors))
		{
			$item  = null;
			$field = null;
			$this->reviewPrepare((int) $review->content_id, $item, $field, $errors, $_checkSubmit = false);

			// Reviews without title: the form has none, the stored title is left as it is
			if (flexicontent_html::reviewsNoTitle($field))
			{
				$title = (string) $review->title;
			}
		}

		if (!count($errors))
		{
			// Keep the old data, if the title / text changed
			if ((string) $review->title !== $title || (string) $review->text !== $text)
			{
				$review->title_old = $review->title;
				$review->text_old  = $review->text;
			}

			$review->title    = $title;
			$review->text     = $text;
			$review->approved = $approved;

			if (!$review->store())
			{
				$errors[] = \Joomla\CMS\Language\Text::sprintf('FLEXI_VOTE_REVIEW_ERR_STORE', htmlspecialchars((string) $review->getError(), ENT_QUOTES, 'UTF-8'));
			}
			else
			{
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/reviewtranslator.php';
				FlexicontentReviewTranslator::autoTranslate(array($review->id));

				// Cached pages have the old list of reviews
				$this->cleanReviewCache();
			}
		}

		// The updated review, rendered like in the list (the list is updated without reloading the page)
		$item_html = '';

		if (!count($errors))
		{
			$item  = null;
			$field = null;
			$this->reviewPrepare((int) $review->content_id, $item, $field, $errors, $_checkSubmit = false);

			if (!count($errors))
			{
				$item_html = $this->renderReviewsTemplate($item, $field, 0, (int) $review->id);
			}
		}

		jexit(json_encode((object) array(
			'error'     => count($errors) ? 1 : 0,
			'item_html' => $item_html,
			'html'      => '
				<div class="fc-mssg ' . (count($errors) ? 'fc-warning' : 'fc-success') . ' fc-nobgimage">
					' . (count($errors) ? implode('<br>', $errors) : \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_MSG_EDIT_SAVED')) . '
				</div>'
		)));
	}


	/**
	 * Ajax task: a moderator approves a pending review
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function approvereview()
	{
		$this->moderateReview('approve');
	}


	/**
	 * Ajax task: a moderator moves a review to the trash
	 *
	 * @access public
	 * @since 3.3.0
	 */
	function trashreview()
	{
		$this->moderateReview('trash');
	}


	/**
	 * Method to approve / trash a review, by a user that can change the state of the reviewed content
	 *
	 * @param   string   $action   Either 'approve' or 'trash'
	 *
	 * @return  void   It sends a JSON response and exits
	 *
	 * @since   3.3.0
	 */
	private function moderateReview($action)
	{
		// Check for request forgeries
		$this->checkReviewToken();

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$review_id = $this->input->get('review_id', 0, 'int');
		$errors = array();

		$this->loadReviewLanguage();

		$__tblType = $type = 'flexicontent_reviews';
		$__tblPrefix = $prefix = '';
		$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if ($__tblPrefix === 'TagsTable') {
			$review = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
		} elseif ($__tblPrefix === 'JTable') {
			$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
			$review = new $__tblClass($__tblDb);
		} else {
			$__tblClass = $__tblPrefix . ucfirst($__tblType);
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
			$review = new $__tblClass($__tblDb);
		}

		if (!$review_id || !$review->load($review_id) || (int) $review->state === -2 || $review->type !== 'item')
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_FOUND');
		}
		elseif (!$user->authorise('core.edit.state', 'com_content.article.' . (int) $review->content_id))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NO_PERMISSION');
		}
		else
		{
			// Check that reviews are enabled and the content exists
			$item  = null;
			$field = null;
			$this->reviewPrepare((int) $review->content_id, $item, $field, $errors, $_checkSubmit = false);
		}

		if (!count($errors))
		{
			$old_percent = (int) $review->average_rating;
			$old_attribs = isset($review->attribs) ? $review->attribs : null;
			$vote_counted = flexicontent_reviews::isVoteCounted($old_attribs);

			if ($action === 'approve')
			{
				$review->approved = 1;
			}
			else
			{
				// Moved to the trash (it can be seen / restored in the backend), its rating is removed
				$review->state = -2;
				$review->average_rating = 0;
				flexicontent_reviews::setVoteCounted($review, true);
				flexicontent_reviews::setCharVotes($review, false);
			}

			if (!$review->store())
			{
				$errors[] = \Joomla\CMS\Language\Text::sprintf('FLEXI_VOTE_REVIEW_ERR_STORE', htmlspecialchars((string) $review->getError(), ENT_QUOTES, 'UTF-8'));
			}
			elseif ($action === 'approve')
			{
				// Automatic translation of the published review (if enabled in the voting field)
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/reviewtranslator.php';
				FlexicontentReviewTranslator::autoTranslate(array($review->id));
			}
			elseif ($action === 'trash' && $vote_counted)
			{
				// The rating of the review is also a vote, remove it from the item's rating (if it was added to it)
				$this->revertReviewVote($field, (int) $review->content_id, $old_percent, $is_own = ((int) $review->user_id === (int) $user->id), $review->custom_ratings, $old_attribs);
			}

			// Cached pages have the old list of reviews
			if (!count($errors))
			{
				$this->cleanReviewCache();
			}
		}

		$msg = count($errors)
			? implode(' ', $errors)
			: \Joomla\CMS\Language\Text::_($action === 'approve' ? 'FLEXI_VOTE_REVIEW_MSG_APPROVED' : 'FLEXI_VOTE_REVIEW_MSG_TRASHED');

		jexit(json_encode(array(
			'error'  => count($errors) ? 1 : 0,
			'msg'    => strip_tags($msg),
			'action' => $action,
			'id'     => (int) $review_id,
		)));
	}


	/**
	 * A review can appear on several routes and translations. Joomla caches complete
	 * guest pages under URL-based keys, separate from the component view cache.
	 */
	private function cleanReviewCache()
	{
		$cache = FLEXIUtilities::getCache('', 0);
		$cache->clean('com_flexicontent');
		$cache->clean('page');
	}


	/**
	 * Method to remove the vote of a review (that is deleted / trashed) from the rating of the reviewed item
	 *
	 * @param   object   $field        The voting field
	 * @param   int      $content_id   The reviewed item
	 * @param   int      $old_percent  The rating of the review as percentage
	 * @param   boolean  $is_own       True if the review is of the current user (then session data of the vote are also cleared)
	 * @param   string   $custom_ratings  Composite voting: the ratings of the voting characteristics of the review (JSON)
	 * @param   mixed    $attribs         Composite voting: the attributes of the review before it was trashed
	 *
	 * @return  void
	 *
	 * @since   3.3.0
	 */
	private function revertReviewVote($field, $content_id, $old_percent, $is_own = false, $custom_ratings = '', $attribs = null)
	{
		if ($old_percent < 1)
		{
			return;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// Composite voting: the ratings of the characteristics and their average are the votes, remove what the backend removes when it deletes the review
		if ((int) $field->parameters->get('enable_extra_votes', 0))
		{
			$old_percents = trim((string) $custom_ratings) !== '' ? (array) json_decode((string) $custom_ratings, true) : array();

			if (!$old_percents)
			{
				return;
			}

			// Lazy class loading (was JLoader::register): loaded only if/when used.
			spl_autoload_register(static function ($class) {
				if ($class === 'FlexicontentControllerReviews' && is_file($f = JPATH_BASE . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'reviews.php')) require_once $f;
			}, true, true);

			$rman = new FlexicontentControllerReviews();
			$rman->setVoteInternal(true);
			$rman->changeReviewVotes($content_id, $old_percents, array(), $field, !flexicontent_reviews::hasCharVotes($attribs));

			// The votes of the user were removed, so the address of the user is no longer the last voter
			if ($is_own)
			{
				foreach (array('#__content_rating', '#__flexicontent_items_extravote') as $votes_tbl)
				{
					$db->setQuery(
						'UPDATE ' . $votes_tbl . ' SET lastip = ' . $db->Quote('')
						. ' WHERE content_id = ' . (int) $content_id . ' AND lastip = ' . $db->Quote($_SERVER['REMOTE_ADDR'])
					)->execute();
				}
			}
		}
		else
		{
			$old_vote = max(1, (int) round($old_percent * $this->getReviewResolution($field) / 100));

			$db->setQuery(
				'UPDATE #__content_rating'
				. ' SET rating_sum = GREATEST(CAST(rating_sum AS SIGNED) - ' . (int) $old_vote . ', 0),'
				. '     rating_count = GREATEST(CAST(rating_count AS SIGNED) - 1, 0)'
				. ($is_own ? ', lastip = IF(lastip = ' . $db->Quote($_SERVER['REMOTE_ADDR']) . ', ' . $db->Quote('') . ', lastip)' : '')
				. ' WHERE content_id = ' . (int) $content_id
			)->execute();
		}

		if ($is_own)
		{
			// Forget the vote in the user's session, otherwise a new vote would be counted as a change of the old vote
			$session = \Joomla\CMS\Factory::getApplication()->getSession();
			$vote_history = $session->get('vote_history', array(), 'flexicontent');
			unset($vote_history[$content_id]);
			$session->set('vote_history', $vote_history, 'flexicontent');

			$review_votes = (array) $session->get('review_votes', array(), 'flexicontent');
			unset($review_votes[$content_id]);
			$session->set('review_votes', $review_votes, 'flexicontent');

			$vote_marks = (array) $session->get('vote_marks', array(), 'flexicontent');
			unset($vote_marks[$content_id]);
			$session->set('vote_marks', $vote_marks, 'flexicontent');
		}

		FLEXIUtilities::getCache($group = '', 0)->clean('com_flexicontent');
	}


	/**
	 * Forget the vote that the session remembers for an item, if it was stored as the vote of a review of this session,
	 * or without the mark that the voting stores with it (a session that began under a version without the mark: such
	 * a vote may be the vote of a review that was removed since)
	 *
	 * @param   int  $content_id  The id of the item
	 *
	 * @return  void
	 */
	protected function forgetReviewSessionVote($content_id)
	{
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$review_votes = (array) $session->get('review_votes', array(), 'flexicontent');
		$vote_marks   = (array) $session->get('vote_marks', array(), 'flexicontent');

		if (empty($review_votes[$content_id]) && !empty($vote_marks[$content_id]))
		{
			return;
		}

		$vote_history = (array) $session->get('vote_history', array(), 'flexicontent');

		if (!isset($vote_history[$content_id]) && empty($review_votes[$content_id]))
		{
			return;
		}

		unset($vote_history[$content_id], $review_votes[$content_id], $vote_marks[$content_id]);
		$session->set('vote_history', $vote_history, 'flexicontent');
		$session->set('review_votes', $review_votes, 'flexicontent');
		$session->set('vote_marks', $vote_marks, 'flexicontent');
	}


	/**
	 * Method to get the rating resolution of the voting field (the maximum vote value)
	 *
	 * @param   object   $field   The voting field
	 *
	 * @return  int      The resolution (5 to 100)
	 *
	 * @since   3.3.0
	 */
	private function getReviewResolution($field)
	{
		return max(5, min(100, (int) $field->parameters->get('rating_resolution', 5)));
	}


	/**
	 * Method to get the number of rating stars used by the review form (same as the voting field stars)
	 *
	 * @param   object   $field   The voting field
	 *
	 * @return  int      Number of stars (1 to 10)
	 *
	 * @since   3.3.0
	 */
	private function getReviewStars($field)
	{
		$resolution = $this->getReviewResolution($field);

		$stars = (int) $field->parameters->get('rating_stars', 5);
		$stars = $stars > 0 ? min($stars, $resolution) : $resolution;

		return max(1, min(10, $stars));
	}


	/**
	 * Method to load the language strings used by the review forms
	 *
	 * @return  void
	 *
	 * @since   3.3.0
	 */

	/**
	 * Check the form token of an AJAX request of the reviews. The page of a guest can come from the page cache with
	 * the token of another visitor: the answer is then a JSON with the current token of the session, and the script
	 * of the page repeats the request once with it (instead of a text that the script cannot read)
	 *
	 * @return  void  It exits when the token is not valid
	 *
	 * @since   5.5
	 */
	private function checkReviewToken()
	{
		if (flexicontent_security::hasFormToken($this->input))
		{
			return;
		}

		$msg = \Joomla\CMS\Language\Text::_('JINVALID_TOKEN');

		jexit(json_encode(array(
			'error' => 1,
			'msg'   => $msg,
			'html'  => '<div class="fc-mssg fc-warning fc-nobgimage"><button type="button" class="close" data-dismiss="alert">&times;</button>' . $msg . '</div>',
			'token' => \Joomla\CMS\Session\Session::getFormToken(),
		)));
	}

	/**
	 * Maximum number of characters of a review text (field parameter), 0: no limit
	 */
	private function getReviewMaxLength($field)
	{
		$max = $field ? (int) $field->parameters->get('reviews_max_length', 500) : 500;

		return max(0, $max);
	}


	private function loadReviewLanguage()
	{
		$lang = \Joomla\CMS\Factory::getApplication()->getLanguage();
		$lang->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, 'en-GB', true);
		$lang->load('plg_flexicontent_fields_core', JPATH_ADMINISTRATOR, null, true);
	}


	/**
	 * Method to do prechecks for loading / saving review forms
	 *
	 * @param   object    $item       by reference variable to return the reviewed item
	 * @param   object    $field      by reference variable to return the voting (reviews) field
	 * @param   array     $errors     The array of error messages that have occured
	 *
	 * @return  void
	 *
	 * @since   3.3.0
	 */
	private function reviewPrepare($content_id, & $item = null, & $field = null, & $errors = null, $checkSubmit = true)
	{
		$app  = \Joomla\CMS\Factory::getApplication();
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);


		/**
		 * Load content item related to the review
		 */

		$__tblType = $type = 'flexicontent_items';
		$__tblPrefix = $prefix = '';
		$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if ($__tblPrefix === 'TagsTable') {
			$item = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
		} elseif ($__tblPrefix === 'JTable') {
			$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
			$item = new $__tblClass($__tblDb);
		} else {
			$__tblClass = $__tblPrefix . ucfirst($__tblType);
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
			$item = new $__tblClass($__tblDb);
		}

		if (!$item->load($content_id))
		{
			$errors[] = 'ID: ' . $content_id . ': ' . $item->getError();
			return;
		}


		/**
		 * Do voting / reviewing permissions check
		 */

		if ($checkSubmit && !flexicontent_security::canViewReviewedItem($content_id, $user))
		{
			$errors[] = \Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR');
			return;
		}

		// Get voting field
		$query = 'SELECT * FROM #__flexicontent_fields WHERE field_type = ' . $db->Quote('voting');
		$field = $db->setQuery($query)->loadObject();

		// Load field's configuration together with type-specific field customization
		FlexicontentFields::loadFieldConfig($field, $item);

		// Load field's language files
		$this->loadReviewLanguage();

		// Get needed parameters
		$allow_reviews = (int) $field->parameters->get('allow_reviews', 0);

		// Check reviews are allowed
		if (!$allow_reviews)
		{
			$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_DISABLED');
		}

		// Check if the user is allowed to submit reviews, according to the field's reviews configuration
		elseif ($checkSubmit)
		{
			switch ((int) $field->parameters->get('allow_submit_review_by', 0))
			{
				// New review submissions are disabled
				case 0:
					$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_SUBMISSION_DISABLED');
					break;

				// Anyone (guest or logged) is allowed to submit
				case 1:
					break;

				// Only logged users are allowed to submit
				case 2:
					if (!$user->id)
					{
						$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_LOGIN_REQUIRED');
					}
					break;

				// Only users having the configured access level are allowed to submit
				case 3:
					$acclvl = (int) $field->parameters->get('review_submit_access', 1);

					if (!in_array($acclvl, $user->getAuthorisedViewLevels()))
					{
						$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_AUTHORIZED');
					}
					break;

				default:
					$errors[] = \Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_ERR_NOT_AUTHORIZED');
					break;
			}
		}
	}


	/**
	 *  Method for voting (ajax)
	 *
	 * @TODO move the query part to the item model
	 * @access public
	 * @since 1.5
	 */
	public function ajaxvote()
	{
		// Lazy class loading (was JLoader::register): loaded only if/when used.
		spl_autoload_register(static function ($class) {
			if ($class === 'FlexicontentControllerReviews' && is_file($f = JPATH_BASE.DS.'components'.DS.'com_flexicontent'.DS.'controllers'.DS.'reviews.php')) require_once $f;
		}, true, true);

		$rman = new FlexicontentControllerReviews();
		$rman->ajaxvote();
	}


	/**
	 *  Add new Tag from item screen
	 *
	 */
	function addtag()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$name = $this->input->get('name', null, 'string');
		// The site router may populate the main input's id with the active menu's article id.
		$cid  = $this->input->post->get('id', $this->input->get->get('id', array(0), 'array'), 'array');
		$cid  = ArrayHelper::toInteger($cid, array(0));
		$cid  = (int) $cid[0];

		// Check if tag exists (id exists or name exists)
		// Lazy class loading (was JLoader::register): loaded only if/when used.
		spl_autoload_register(static function ($class) {
			if ($class === 'FlexicontentModelTag' && is_file($f = JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent'.DS.'models'.DS.'tag.php')) require_once $f;
		}, true, true);
		// Save must not pick up the routed article id through the model state either.
		$model = new FlexicontentModelTag(['ignore_request' => true]);
		$model->setId($cid);
		$tag = $model->getTag($name);

		if ($tag && $tag->id)
		{
			// Since tag was found just output the loaded tag
			$id   = $model->get('id');
			$name = $model->get('name');
			echo $id."|".$name;
			jexit();
		}

		if ($cid)
		{
			echo "0|Tag not found";
			jexit();
		}

		if (!FlexicontentHelperPerm::getPerm()->CanCreateTags)
		{
			echo "0|".\Joomla\CMS\Language\Text::_('FLEXI_NO_AUTH_CREATE_NEW_TAGS');
			jexit();
		}

		// Add the new tag and output it so that it gets loaded by the form
		try {
			$obj = new stdClass();
			$obj->name = $name;
			$obj->published	= 1;
			$result = $model->store($obj);
			echo $result
				? $model->get('id') . '|' . $model->get('name')
				: '0|New tag was not created';
		}
		catch (Exception $e) {
			echo "0|New tag creation failed";
		}
		jexit();
	}


	/**
	 * Logic to change the state of an item
	 *
	 * @access public
	 * @return void
	 * @since 1.0
	 */
	function setitemstate()
	{
		// Helper method also checks access, according to user ACL
		flexicontent_html::setitemstate($this, 'json');
	}


	function call_extfunc()
	{
		// Helper method also checks access, since each plugin needs to explicitely declare URL callable methods, which methods also implement access checks
		flexicontent_ajax::call_extfunc();
	}


	/**
	 * Download logic
	 *
	 * @access public
	 * @since 1.0
	 */
	public function download()
	{
		// Import and Initialize some joomla API variables

		$app   = \Joomla\CMS\Factory::getApplication();
		$db    = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );


		$task   = $this->input->get('task', 'download', 'cmd');
		$method = $this->input->get('method', 'download', 'cmd');

		// Sanity check
		if ($method !== 'view' && $method !== 'download')
		{
			die('unknown download method:' . $method);
		}

		// Get a target path for the creating the zip file for tasks that require it (the random part makes its name not guessable)
		$tmp_ffname = 'fcmd_uid_'.$user->id.'_'.date('Y-m-d__H-i-s').'_'.bin2hex(random_bytes(8));
		$targetpath = \Joomla\Filesystem\Path::clean($app->get('tmp_path') .DS. $tmp_ffname);

		/**
		 * Single file download (via HTTP request) or multi-file downloaded (via a folder structure in session or in DB table)
		 */

		if ($task === 'download_tree')
		{
			// TODO: maybe move this part in module
			$cart_id = $this->input->get('cart_id', 0, 'int');
			if (!$cart_id)
			{
				// Get zTree data and parse JSON string
				$tree_var = $this->input->get('tree_var', '', 'string');
				$treeJson = $tree_var !== '' ? $session->get($tree_var, null, 'flexicontent') : null;
				$nodes = is_string($treeJson) ? json_decode($treeJson) : null;
			}

			else
			{
				$cart_token = $this->input->get('cart_token', '', 'cmd');

				$query = ' SELECT * FROM #__flexicontent_downloads_cart WHERE id='. $cart_id;
				$cart = $db->setQuery($query)->loadObject();

				if (!$cart)
				{
					jexit('Cart with ID: ' . $cart_id . ', was not found');
				}

				// A match means that no access is checked, so it needs a real token on both sides
				$cart_token_matches = is_string($cart_token) && isset($cart->token) && is_string($cart->token)
					&& strlen($cart->token) >= 16 && hash_equals($cart->token, $cart_token);
				$nodes = json_decode($cart->json);
			}


			try
			{
				$tree_files = $this->_traverseFileTree($nodes, $targetpath);
			}
			catch (\InvalidArgumentException $e)
			{
				$app->enqueueMessage("Tree structure is empty or invalid", 'notice');
				$this->setRedirect('index.php', '');
				return;
			}

			if ( empty($tree_files) )
			{
				$app->enqueueMessage("No files selected for download", 'notice');
				$this->setRedirect('index.php', '');
				return;
			}
		}

		else // $task === 'download' || $task === 'download_file' || $task === 'download_files'
		{
			$file_node = new stdClass();
			$file_node->fieldid   = $this->input->get('fid', 0, 'int');
			$file_node->contentid = $this->input->get('cid', 0, 'int');

			$coupon_id    = $this->input->get('conid', 0, 'int');
			$coupon_token = $this->input->get('contok', '', 'string');

			if ($coupon_id)
			{
				// The expiration date of a coupon is written with NOW() (file and media file fields), so it is compared
				// with the same clock: CURRENT_TIMESTAMP is the standard name of NOW(), not the UTC time
				$_nowDate = 'CURRENT_TIMESTAMP';
				$_nullDate = $db->Quote($db->getNullDate());
				$query = ' SELECT *'
					.', CASE WHEN '
					.'   expire_on = '.$_nullDate.'   OR   expire_on > '.$_nowDate
					.'  THEN 0 ELSE 1 END AS has_expired'
					.', CASE WHEN '
					.'   hits_limit = -1   OR   hits < hits_limit'
					.'  THEN 0 ELSE 1 END AS has_reached_limit'
					.' FROM #__flexicontent_download_coupons'
					.' WHERE id = ' . $coupon_id . ' AND token = ' . $db->Quote($coupon_token)
					;
				$coupon = $db->setQuery($query)->loadObject();

				if ($coupon)
				{
					$slink_valid_coupon = !$coupon->has_reached_limit && !$coupon->has_expired ;
					if ( !$slink_valid_coupon )
					{
						$query = ' DELETE FROM #__flexicontent_download_coupons WHERE id='. $coupon->id;
						$db->setQuery($query)->execute();
					}
				}

				// Set to false to indicate not found, since null (not set) will mean not given
				$file_node->coupon = !empty($coupon) ? $coupon : false;
			}

			// Check for multi file download or single file download
			$tree_files = [];
			if ($task === 'download_files')
			{
				$fileids = $this->input->get('id', '', 'string');
				$fileids = explode(',', $fileids);
				$fileids = array_unique(array_filter(array_map('intval', $fileids)));
				$maxFiles = (int) $cparams->get('multi_download_max_files', 0);
				if ($maxFiles > 0 && count($fileids) > $maxFiles)
				{
					throw new \RuntimeException(\Joomla\CMS\Language\Text::sprintf('FLEXI_MULTI_DOWNLOAD_LIMIT', $maxFiles), 400);
				}
				foreach ($fileids as $fileid)
				{
					if (!$fileid) continue;
					$file_node->fileid = $fileid;
					$tree_files[] = clone $file_node;
				}
			}
			else
			{
				$file_node->fileid = $this->input->get('id', 0, 'int');
				$tree_files[] = $file_node;
			}
		}
		// A coupon grants access only to its own file, never arbitrary IDs or a batch.
		if (!empty($slink_valid_coupon))
		{
			if (count($tree_files) !== 1 || !flexicontent_security::couponMatchesFile($coupon, $tree_files[0]->fileid))
			{
				throw new \RuntimeException('Download coupon does not authorize this file', 403);
			}
		}
		//echo '<pre>'; print_r($tree_files); jexit();


		/**
		 * Create and Execute SQL query to retrieve file info
		 */

		// Create SELECT OR JOIN / AND clauses for checking Access
		$access_clauses['select'] = '';
		$access_clauses['join']   = '';
		$access_clauses['and']    = '';
		$using_access = empty($cart_token_matches) && empty($slink_valid_coupon);

		if ( $using_access )
		{
			// note CURRENTLY multi-download feature does not use coupons
			$access_clauses = $this->_createFieldItemAccessClause(
				$get_select_access = true,
				$include_file = ($task === 'download_file' || $task === 'download_files' ? 'fileaccess_only' : true)
			);
		}


		/**
		 * Get file data for all files
		 */

		$fields_props = array();
		$fields_conf  = array();
		$valid_files  = array();
		$email_recipients = array();

		$used_names = [];
		foreach ($tree_files as $file_node)
		{
			// Get file variable shortcuts (reforce being int)
			$field_id   = (int) $file_node->fieldid;
			$content_id = (int) $file_node->contentid;
			$file_id    = (int) $file_node->fileid;

			/**
			 * The download settings (limits, PDF stamping, notifications) are those of a field that holds the file,
			 * a request must not choose them by naming another field. $dl_rebind: replace the named field (done below)
			 */
			$dl_rebind     = false;
			$dl_assignment = null;

			// No access checks (coupon, download cart): use the field and the item that the file is assigned to
			if (!$using_access)
			{
				$dl_assignment = $this->_getFileAssignment($file_id, $field_id, $content_id);

				if ($dl_assignment)
				{
					list($field_id, $content_id) = $dl_assignment;
					$file_node->fieldid   = $field_id;
					$file_node->contentid = $content_id;
				}
				else
				{
					$dl_rebind = true;
				}
			}

			// Try to load field configuration if a field id was given
			if ($field_id && !isset($fields_conf[$field_id]))
			{
				$q = 'SELECT attribs, name, field_type FROM #__flexicontent_fields WHERE id = '.(int) $field_id;
				$db->setQuery($q);
				$fld = $db->loadObject();
				$fields_conf[$field_id] = new \Joomla\Registry\Registry($fld->attribs);
				$fields_props[$field_id] = $fld;
			}
			$field_type = $field_id ? $fields_props[$field_id]->field_type : '';

			$query  = 'SELECT DISTINCT f.id, f.filename, f.filename_original, f.altname, f.secure, f.url, f.hits, f.stamp, f.size, f.uploaded_by'
					.($task !== 'download_file' && $task !== 'download_files'
						? ', u.email as item_owner_email' .
							', i.title as item_title, i.introtext as item_introtext, i.fulltext as item_fulltext' .
							', i.language as item_language, ie.type_id as item_type_id, i.access as item_access' .
							', i.state as item_state, i.created_by as item_created_by' .
							// item and current category slugs (for URL in notifications)
							', CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(\':\', i.id, i.alias) ELSE i.id END as itemslug' .
							', CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as catslug'
						: '')
					. ', dh.id as history_id'  // download history
					. $access_clauses['select']  // has access

					.' FROM #__flexicontent_files AS f '
					.($field_type=='file' || $field_type=='mediafile' ? ($using_access && $task !== 'download_file' && $task !== 'download_files' ? ' INNER JOIN' : ' LEFT JOIN') . ' #__flexicontent_fields_item_relations AS rel ON '
						. ' rel.field_id = '. $field_id . ' AND rel.value = ' . (int) $file_id . ' AND rel.item_id = ' . (int) $content_id
						: '')  // Only check value usage for 'file' field
					.($task !== 'download_file' && $task !== 'download_files' ? ' LEFT JOIN #__flexicontent_fields AS fi ON fi.id = '. $field_id : '')
					.($task !== 'download_file' && $task !== 'download_files' ? ' LEFT JOIN #__content AS i ON i.id = '. $content_id : '')
					.($task !== 'download_file' && $task !== 'download_files' ? ' LEFT JOIN #__categories AS c ON c.id = i.catid' : '')
					.($task !== 'download_file' && $task !== 'download_files' ? ' LEFT JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id' : '')
					.($task !== 'download_file' && $task !== 'download_files' ? ' LEFT JOIN #__flexicontent_types AS ty ON ie.type_id = ty.id' : '')
					.($task !== 'download_file' && $task !== 'download_files' ? ' LEFT JOIN #__users AS u ON u.id = i.created_by' : '')
					.' LEFT JOIN #__flexicontent_download_history AS dh ON dh.file_id = f.id AND dh.user_id = '. (int)$user->id
					. $access_clauses['join']
					.' WHERE 1'
					.($task !== 'download_file' && $task !== 'download_files' ? ' AND i.id = ' . $content_id : '')
					.($task !== 'download_file' && $task !== 'download_files' ? ' AND fi.id = ' . $field_id : '')
					.' AND f.id = ' . $file_id
					.' AND f.published= 1'
					. $access_clauses['and']
					;
			$file = $db->setQuery($query)->loadObject();

			/**
			 * Complete the access checks that are not done via the SQL query
			 * - direct file downloads (no content item / field in the URL): the file must be reachable via content that the user can view
			 * - downloads via a content item: the item must be in a viewable state, unless user can edit it
			 */
			if (!empty($file) && $using_access)
			{
				// Not requested via the file field that holds it: the settings of the assignment that gives access to the file will apply
				$dl_rebind = $task === 'download_file' || $task === 'download_files' || !in_array($field_type, array('file', 'mediafile'), true);

				if ($task === 'download_file' || $task === 'download_files')
				{
					$file->has_content_access = $this->_checkDirectFileAccess($file, $user, $dl_assignment) ? 1 : 0;
				}
				elseif (!in_array($field_type, array('file', 'mediafile'), true) && !$this->_checkDirectFileAccess($file, $user, $dl_assignment))
				{
					// A different field kind cannot lend its item's ACL to an
					// unrelated file. Use the ordinary direct-file policy instead.
					$file->has_content_access = 0;
				}
				elseif ($file->has_content_access && !$this->_canViewItemState($content_id, $file->item_state, $file->item_created_by, $user))
				{
					$file->has_content_access = 0;
				}
			}

			// Add target path (with target filename) for case we were not provide a custom name like when using download_tree task
			if ($task !== 'download_tree' && !empty($file))
			{
				$file_node->targetpath = $targetpath . DS . $this->_archiveEntryName(basename($file->filename), (int) $file->id, $used_names);
			}
			//echo "<pre>". print_r($file, true) ."</pre>"; exit;


			/**
			 * Check if file was found AND IF user has required Access Levels
			 */

			if ( empty($file) || ($using_access && (!$file->has_content_access || !$file->has_field_access || !$file->has_file_access)) )
			{
				if (empty($file))
				{
					$msg = \Joomla\CMS\Language\Text::_('FLEXI_FDC_FAILED_TO_FIND_DATA');     // Failed to match DB data to the download URL data
				}

				else
				{
					$msg = \Joomla\CMS\Language\Text::_( 'FLEXI_ALERTNOTAUTH' );

					if (!empty($file_node->coupon))
					{
						if ( $file_node->coupon->has_expired )              $msg .= \Joomla\CMS\Language\Text::_('FLEXI_FDC_COUPON_HAS_EXPIRED');         // No access and given coupon has expired
						else if ( $file_node->coupon->has_reached_limit )   $msg .= \Joomla\CMS\Language\Text::_('FLEXI_FDC_COUPON_REACHED_USAGE_LIMIT'); // No access and given coupon has reached download limit
						else $msg = "unreachable code in download coupon handling";
					}

					else
					{
						if (isset($file_node->coupon))
						{
							$msg .= "<br/> <small>".\Joomla\CMS\Language\Text::_('FLEXI_FDC_COUPON_NO_LONGER_USABLE')."</small>";
						}

						// Redirect unlogged user to login
						if ($user->guest)
						{
							$uri    = \Joomla\CMS\Uri\Uri::getInstance();
							$return	= $uri->toString();
							$url    = $cparams->get('login_page', 'index.php?option=com_users&view=login');
							$return = strtr(base64_encode($return), '+/=', '-_,');
							$url   .= '&return='.$return; // '&return='.base64_encode($return);
							$url   .= '&isfcurl=1';

							$app->setHeader('status', 403, true);
							$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_LOGIN_TO_ACCESS', $url), 'error');
							$app->redirect($url);
						}

						// Use custom unauthorized page for already logged user
						elseif ($cparams->get('unauthorized_page', ''))
						{
							$app->setHeader('status', 403, true);
							$app->redirect($cparams->get('unauthorized_page'));
						}

						// JDEBUG is OFF, output a simple not authorized message
						elseif(!JDEBUG)
						{
							$app->setHeader('status', 403, true);
							$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_VIEW'), 'error');
							$app->redirect('index.php');
						}

						// JDEBUG is ON, output a detailed message
						$msg .= ''
							.(!$file->has_content_access ? "<br/><br/> ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_NO_ACCESS_TO')
								." -- ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_CONTENT_CONTAINS')." ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_WEBLINK')
								."<br/><small>(".\Joomla\CMS\Language\Text::_('FLEXI_FDC_CONTENT_EXPLANATION').")</small>"
								: '')
							.(!$file->has_field_access ? "<br/><br/> ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_NO_ACCESS_TO')
								." -- ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_FIELD_CONTAINS')." ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_WEBLINK')
								: '')
							.(!$file->has_file_access ? "<br/><br/> ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_NO_ACCESS_TO') ." -- ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_FILE')." " : '')
						;
						$msg .= "<br/><br/> ". \Joomla\CMS\Language\Text::sprintf('FLEXI_FDC_FILE_DATA', $file_id, $content_id, $field_id);
					}

					// Enqueue the final created message
					$app->enqueueMessage($msg, 'warning');
				}

				// Abort further execution for single file download, for multi-file downloads skip the file
				if ($task !== 'download_tree' && $task !== 'download_files')
				{
					$this->setRedirect('index.php', '');
					return;
				}

				continue;
			}


			/**
			 * (for non-URL) Create file path and check file exists
			 */

			if (!$file->url)
			{
				$basePath = $file->secure ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH;
				$file->abspath = $this->_getSafeDownloadPath($basePath, $file->filename);

				if ($file->abspath === false || !is_file($file->abspath))
				{
					$msg = \Joomla\CMS\Language\Text::_( 'FLEXI_REQUESTED_FILE_DOES_NOT_EXIST_ANYMORE' );
					$app->enqueueMessage($msg, 'notice');

					// Abort for single file download, for multi-file downloads skip the file
					if ($task !== 'download_tree' && $task !== 'download_files')
					{
						$this->setRedirect('index.php', '');
						return;
					}

					continue;
				}
			}
			else
			{
				/**
				 * We may need absolute URL path later use \Joomla\CMS\Uri\Uri::root() !! for media manager Links
				 * we may use readfile(Absolute URL) to force download of a URL link !!
				 */
				$file->abspath = $file->url == 2
					? $this->_getSafeJMediaDownloadPath($file->filename)
					: $file->filename;

				if ($file->url == 2 && ($file->abspath === false || !is_file($file->abspath)))
				{
					$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_REQUESTED_FILE_DOES_NOT_EXIST_ANYMORE'), 'notice');

					if ($task !== 'download_tree' && $task !== 'download_files')
					{
						$this->setRedirect('index.php', '');
						return;
					}

					continue;
				}
			}


			/**
			 * Replace the field named in the request with the field (and item) that the file is assigned to,
			 * none means that only the component's download settings apply
			 */

			if ($dl_rebind)
			{
				list($field_id, $content_id) = $dl_assignment ?: array(0, 0);
				$file_node->fieldid   = $field_id;
				$file_node->contentid = $content_id;

				if ($field_id && !isset($fields_conf[$field_id]))
				{
					$q = 'SELECT attribs, name, field_type FROM #__flexicontent_fields WHERE id = '.(int) $field_id;
					$db->setQuery($q);
					$fld = $db->loadObject();
					$fields_conf[$field_id] = new \Joomla\Registry\Registry($fld->attribs);
					$fields_props[$field_id] = $fld;
				}
			}


			/**
			 * Get item and field \Joomla\CMS\Table\Table records, and then load field's configuration
			 */

			$__tblType = $type = 'flexicontent_items';
			$__tblPrefix = $prefix = '';
			$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			if ($__tblPrefix === 'TagsTable') {
				$item = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
			} elseif ($__tblPrefix === 'JTable') {
				$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
				$item = new $__tblClass($__tblDb);
			} else {
				$__tblClass = $__tblPrefix . ucfirst($__tblType);
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
				$item = new $__tblClass($__tblDb);
			}
			$__tblType = $type = 'flexicontent_fields';
			$__tblPrefix = $prefix = '';
			$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			if ($__tblPrefix === 'TagsTable') {
				$field = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
			} elseif ($__tblPrefix === 'JTable') {
				$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
				$field = new $__tblClass($__tblDb);
			} else {
				$__tblClass = $__tblPrefix . ucfirst($__tblType);
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
				$field = new $__tblClass($__tblDb);
			}
			$item->load($file_node->contentid);
			$field->load($file_node->fieldid);
			FlexicontentFields::loadFieldConfig($field, $item);


			/**
			 * Download limits (per user group quota), only for real downloads, not for viewing
			 */

			if ($method === 'download')
			{
				$dl_counted = true;
			}
			else
			{
				// Viewing is not counted only where the field that holds the file offers it (view button), an archive of files is always a download
				$dl_counted = $task === 'download_tree' || $task === 'download_files' || !(int) $field->parameters->get('allowview', 0);
			}

			if ($dl_counted)
			{
				require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/downloadlimit.php';
				$dl_settings = flexicontent_downloadlimit::getSettings($field->parameters);
				$dl_special  = !$using_access;  // coupon or cart token: access levels were bypassed

				if ($dl_settings && (!$dl_special || $dl_settings['count_special']) && !flexicontent_downloadlimit::consume($dl_settings, $file_id, $file_node->fieldid, $user))
				{
					$dl_info = flexicontent_downloadlimit::getResetInfo($dl_settings, $user);
					$dl_msg = \Joomla\CMS\Language\Text::sprintf(
						'FLEXI_DL_LIMIT_REACHED',
						$dl_info['limit'],
						flexicontent_downloadlimit::formatWindow($dl_info['window']),
						flexicontent_downloadlimit::formatDuration($dl_info['reset_in'])
					);

					// Multi-file downloads skip the file, single file download is refused
					if ($task !== 'download_tree' && $task !== 'download_files')
					{
						throw new \RuntimeException($dl_msg, 403);
					}

					$app->enqueueMessage($dl_msg, 'warning');
					continue;
				}
			}


			/**
			 * Trigger pluging event 'onFieldValueAction_FC'
			 * Import all system plugins, and all FC field plugins
			 */

			ob_start();
			\Joomla\CMS\Plugin\PluginHelper::importPlugin('system');
			\Joomla\CMS\Plugin\PluginHelper::importPlugin('flexicontent_fields');
			$text = ob_get_contents();
			ob_end_clean();

			// Die on plugin output but ... ignore bogus plugin code adding white characters to output
			if (trim($text))
			{
				die('Aborting, plugin output detected: ' . $text);
			}


			$value_order = null;
			$config = array(
				'fileid' => $file_id,
				'task' => $task,  // (string) 'download', 'download_tree', 'download_files', 'download_file'
				'method' => $method,  // (string) 'view', 'download'
				'coupon_id' => $coupon_id ?? null,
				'coupon_token' => $coupon_token ?? null
			);

			$result = FLEXI_J40GE
				? $app->triggerEvent('onFieldValueAction_FC', array(&$field, &$item, $value_order, &$config))
				: JEventDispatcher::getInstance()->trigger('onFieldValueAction_FC', array(&$field, &$item, $value_order, &$config));

			// Abort on pluging event code returning value -- false --
			if (in_array(false, (array) $result, true))
			{
				// Event should have set the warning / error message ... set none here
				$this->setRedirect($this->refererURL);
				return;
			}


			/**
			 * Count the download on the download coupon that gave access. The coupon was valid when it was read above, but its
			 * limit is checked again in the statement that counts: of several requests that arrive together only as many are
			 * served as the coupon has downloads left. (A coupon that had expired or was used up was deleted above)
			 */

			if (!empty($file_node->coupon) && !$file_node->coupon->has_reached_limit && !$file_node->coupon->has_expired
				&& !flexicontent_security::claimDownloadCouponHit($db, $file_node->coupon->id))
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH') . \Joomla\CMS\Language\Text::_('FLEXI_FDC_COUPON_REACHED_USAGE_LIMIT'), 'warning');

				// Abort for single file download, for multi-file downloads skip the file
				if ($task !== 'download_tree' && $task !== 'download_files')
				{
					$this->setRedirect('index.php', '');
					return;
				}

				continue;
			}


			/**
			 * Increment hits counter of file, and hits counter of file-user history
			 */

			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_files.php';
			$__fcTableDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$filetable = new flexicontent_files($__fcTableDb);
			$filetable->hit($file_id);
			if ( empty($file->history_id) )
			{
				$query = ' INSERT #__flexicontent_download_history '
					. ' SET user_id = ' . (int)$user->id
					. '  , file_id = ' . $file_id
					. '  , last_hit_on = NOW()'
					. '  , hits = 1'
					;
			}
			else
			{
				$query = ' UPDATE #__flexicontent_download_history '
					. ' SET last_hit_on = NOW()'
					. '  , hits = hits + 1'
					. ' WHERE id = '. (int)$file->history_id
					;
			}
			$db->setQuery($query)->execute();


			/**
			 * Special case file is a URL
			 */

			if ($file->url)
			{
				// Check and prefix URL Media manager links too
				$url = $file->url == 2
					? \Joomla\CMS\Uri\Uri::root(true) . '/' . $file->filename
					: $file->filename;
				$abs_path = $file->abspath;

				// For media manager links, check if the file exists
				if ($file->url == 2 && !file_exists($abs_path))
				{
					$msg = 'File does not exist: ' . $file->filename;
					if ($task === 'download_tree' || $task === 'download_files') {
						continue;
					}
					else {
						$app->enqueueMessage($msg, 'error');
						return false;
					}
				}

				$extension_source = $file->url == 1 ? (string) parse_url($url, PHP_URL_PATH) : $url;
				$ext = strtolower(flexicontent_upload::getExt($extension_source));

				// Check for empty URL
				if (empty($url))
				{
					$msg = "File URL is empty: ".$file->url;
					if ($task === 'download_tree' || $task === 'download_files') {
						continue;
					}
					else {
						$app->enqueueMessage($msg, 'error');
						return false;
					}
				}

				// skip url-based file if downloading multiple files
				if ($file->url == 1 && ($task === 'download_tree' || $task === 'download_files'))
				{
					$msg = "Skipped URL based file: ".$url;
					$app->enqueueMessage($msg, 'notice');
					continue;
				}
				elseif ($file->url == 1)
				{
					$force_url_download           = $field_id ? (int) $fields_conf[$field_id]->get('force_url_download', 0) : 0;
					$force_url_download_exts_defs = 'bmp,wbmp,gif,jpg,jpeg,png,webp,ico,wav,mp3,aiff';
					$force_url_download_exts      = strtolower($field_id ? $fields_conf[$field_id]->get('force_url_download_exts', $force_url_download_exts_defs) : $force_url_download_exts_defs);
					$force_url_download_exts      = preg_split("/[\s]*,[\s]*/", $force_url_download_exts);
					$force_url_download_exts      = array_flip($force_url_download_exts);
					$force_url_download_max_kbs   = $field_id ? (int) $fields_conf[$field_id]->get('force_url_download_max_kbs', 100000) : 100000;

					if ($force_url_download && isset($force_url_download_exts[$ext]))
					{
						$proxy_limit = max(0, $force_url_download_max_kbs) * 1024;
						$proxy_limit = $proxy_limit ? min($proxy_limit, 100 * (1024 * 1024)) : 0;
						$remote_error = '';
						$remote_download = $proxy_limit
							? flexicontent_remote::prepareDownload($url, $proxy_limit, $remote_error)
							: false;

						if ($remote_download && $remote_download['size'] >= 0)
						{
							$file->size = $remote_download['size'];
						}

						$file->remote_download = $remote_download;
					}

					/**
					 * Just redirect to the file URL. If force URL download is disabled, or does not match criteria.
					 * Also do not force is file size is suspiciously small, propably it was calculated correctly !!
					 */
					if (
						!$force_url_download
						|| !isset($force_url_download_exts[$ext])
						|| empty($file->remote_download)
						|| $file->size < 2048
						|| $file->size > ($force_url_download_max_kbs * 1024)
					)
					{
						// Redirect to the file download link
						@header("Location: ".$url."","target=blank");
						$app->close();
					}
				}
			}

			/**
			 * Set file (tree) node and assign file into valid files for downloading
			 */
			$file->node = $file_node;
			$valid_files[$file_id] = $file;

			/**
			 * Increment hits counter of file, and send notifications email about file download
			 */
			if ($field_id)
			{
				$file->hits++;
				$per_downloads = max(1, (int) $fields_conf[$field_id]->get('notifications_step', 20));

				// Create current date string according to configuration
				$current_date = flexicontent_html::getDateFieldDisplay($fields_conf[$field_id], $_date_ = '', 'stamp_');

				$file->header_text = $fields_conf[$field_id]->get('pdf_header_text', '');
				$file->footer_text = $fields_conf[$field_id]->get('pdf_footer_text', '');

				$result = preg_match_all("/\%\%([^%]+)\%\%/", $file->header_text, $translate_matches);
				if (!empty($translate_matches[1])) foreach ($translate_matches[1] as $translate_string)
				{
					$file->header_text = str_replace('%%'.$translate_string.'%%', \Joomla\CMS\Language\Text::_($translate_string), $file->header_text);
				}
				$file->header_text = str_replace('{{current_date}}', $current_date, $file->header_text);

				$result = preg_match_all("/\%\%([^%]+)\%\%/", $file->footer_text, $translate_matches);
				if (!empty($translate_matches[1])) foreach ($translate_matches[1] as $translate_string)
				{
					$file->footer_text = str_replace('%%'.$translate_string.'%%', \Joomla\CMS\Language\Text::_($translate_string), $file->footer_text);
				}
				$file->footer_text = str_replace('{{current_date}}', $current_date, $file->footer_text);

				/**
				 * Send notifications email about file download if file was download via a field that has these notifications enabled
				 */
				
				if ($task !== 'download_file' && $task !== 'download_files' && !$dl_rebind && $fields_conf[$field_id]->get('send_notifications') && ($file->hits % $per_downloads == 0) )
				{
					// Calculate (once per file) some text used for notifications
					$file->__file_title__ = $file->altname && $file->altname != $file->filename
						? $file->altname . ' ['.$file->filename.']'
						: $file->filename;

					$item = new stdClass();
					$item->access = $file->item_access;
					$item->type_id = $file->item_type_id;
					$item->language = $file->item_language;
					// The link is for a plain text mail: with the address of the site and without &amp;
					$file->__item_url__ = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($file->itemslug, $file->catslug, 0, $item), false, \Joomla\CMS\Router\Route::TLS_IGNORE, true);

					// Parse and identify language strings and then make language replacements
					$notification_tmpl = $fields_conf[$field_id]->get('notification_tmpl');
					if ( empty($notification_tmpl) )
					{
						$notification_tmpl = \Joomla\CMS\Language\Text::_('FLEXI_HITS') .": ".$file->hits;
						$notification_tmpl .= '%%FLEXI_FDN_FILE_NO%% __file_id__:  "__file_title__" '."\n";
						$notification_tmpl .= '%%FLEXI_FDN_FILE_IN_ITEM%% "__item_title__":' ."\n";
						$notification_tmpl .= '__item_url__';
					}

					$result = preg_match_all("/\%\%([^%]+)\%\%/", $notification_tmpl, $translate_matches);
					$translate_strings = $result ? $translate_matches[1] : array();
					foreach ($translate_strings as $translate_string)
					{
						$notification_tmpl = str_replace('%%'.$translate_string.'%%', \Joomla\CMS\Language\Text::_($translate_string), $notification_tmpl);
					}
					$file->notification_tmpl = $notification_tmpl;

					// Send to hard-coded email list
					$send_all_to_email = $fields_conf[$field_id]->get('send_all_to_email');
					if ($send_all_to_email)
					{
						$emails = preg_split("/[\s]*[;,][\s]*/", $send_all_to_email);
						foreach($emails as $email)
						{
							$email_recipients[trim($email)][] = $file;
						}
					}

					// Send to item owner
					$send_to_current_item_owner = (int) $fields_conf[$field_id]->get('send_to_current_item_owner');
					if ($send_to_current_item_owner)
					{
						$email_recipients[$file->item_owner_email][] = $file;
					}

					// Send to email assigned to email field in same content item
					$send_to_email_field = (int) $fields_conf[$field_id]->get('send_to_email_field');
					if ($send_to_email_field) {

						$q  = 'SELECT value '
							.' FROM #__flexicontent_fields_item_relations '
							.' WHERE field_id = ' . $send_to_email_field .' AND item_id='.$content_id;
						$db->setQuery($q);
						$email_values = $db->loadColumn();

						foreach ($email_values as $email_value) {
							$unserialized = flexicontent_db::unserialize($email_value);
							$addr = is_array($unserialized) && isset($unserialized['addr'])
								? $unserialized['addr']
								: $email_value;

							if (!is_scalar($addr))
							{
								continue;
							}

							$addr = trim((string) $addr);

							if ($addr && \Joomla\CMS\Mail\MailHelper::isEmailAddress($addr))
							{
								$email_recipients[$addr][] = $file;
							}
						}
					}
				}
			}

		}
		//echo "<pre>". print_r($valid_files, true) ."</pre>"; exit;
		//echo "<pre>". print_r($email_recipients, true) ."</pre>";
		//jexit();


		if (!empty($email_recipients))
		{
			ob_start();
			$sendermail	= $app->get('mailfrom');
			$sendermail	= \Joomla\CMS\Mail\MailHelper::cleanAddress($sendermail);
			$sendername	= $app->get('sitename');
			$subject    = \Joomla\CMS\Language\Text::_('FLEXI_FDN_FILE_DOWNLOAD_REPORT');
			$message_header = \Joomla\CMS\Language\Text::_('FLEXI_FDN_FILE_DOWNLOAD_REPORT_BY') .': '. $user->name .' ['.$user->username .']';


			/**
			 * Send email notifications about file being downloaded
			 */

			// Personalized email per subscribers
			foreach ($email_recipients as $email_addr => $files_arr)
			{
				$to = \Joomla\CMS\Mail\MailHelper::cleanAddress($email_addr);
				if (!\Joomla\CMS\Mail\MailHelper::isEmailAddress($to))
				{
					continue;
				}
				$_message = $message_header;

				foreach($files_arr as $filedata)
				{
					$_mssg_file = $filedata->notification_tmpl;
					$_mssg_file = str_ireplace('__file_id__', $filedata->id, $_mssg_file);
					$_mssg_file = str_ireplace('__file_title__', $filedata->__file_title__, $_mssg_file);
					$_mssg_file = str_ireplace('__item_title__', $filedata->item_title, $_mssg_file);
					//$_mssg_file = str_ireplace('__item_title_linked__', $filedata->password, $_mssg_file);
					$_mssg_file = str_ireplace('__item_url__', $filedata->__item_url__, $_mssg_file);
					$count = 0;
					$_mssg_file = str_ireplace('__file_hits__', $filedata->hits, $_mssg_file, $count);
					if ($count == 0) $_mssg_file = \Joomla\CMS\Language\Text::_('FLEXI_HITS') .": ".$file->hits ."\n". $_mssg_file;
					$_message .= "\n\n" . $_mssg_file;
				}
				//echo "<pre>". $_message ."</pre>";

				$from = $sendermail;
				$fromname = $sendername;
				$recipient = array($to);
				$html_mode=false; $cc=null; $bcc=null;
				$attachment=null; $replyto=null; $replytoname=null;

				// An exhausted notification budget must not prevent delivery of the file.
				try
				{
					flexicontent_security::consumeMailSendQuota('download-notification');
				}
				catch (\RuntimeException $e)
				{
					\Joomla\CMS\Log\Log::add($e->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'com_flexicontent');
					break;
				}

				$send_result = \Joomla\CMS\Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer()->sendMail( $from, $fromname, $recipient, $subject, $_message, $html_mode, $cc, $bcc, $attachment, $replyto, $replytoname );
			}
			ob_end_clean();
		}


		// * Required for IE, otherwise Content-disposition is ignored
		if (ini_get('zlib.output_compression'))
		{
			ini_set('zlib.output_compression', 'Off');
		}

		// *** Single file download
		if ($task !== 'download_tree' && $task !== 'download_files')
		{
			$dlfile = reset($valid_files);
		}

		/* Multi-file download, create a compressed archive (e.g. ZIP) to contain them,
		 * also adding a text file with name and descriptions
		 * URLs for download-tree should have been skipped above */
		else
		{
			// Create target (top level) folder
			if (!mkdir($targetpath, 0700))
			{
				throw new \RuntimeException('Unable to create archive directory');
			}
			$archive_root = realpath($targetpath);
			register_shutdown_function(static function () use ($targetpath, $archive_root)
			{
				if ($archive_root !== false && is_dir($targetpath) && !is_link($targetpath) && realpath($targetpath) === $archive_root)
				{
					\Joomla\Filesystem\Folder::delete($targetpath);
				}
			});
			foreach ($valid_files as $file)
			{
				$destination = $file->node->targetpath;
				if (!flexicontent_security::isContainedPath($destination, $targetpath))
				{
					throw new \RuntimeException('Invalid archive destination');
				}
				$parent = dirname($destination);
				if (!is_dir($parent) && !mkdir($parent, 0700, true))
				{
					throw new \RuntimeException('Unable to create archive subdirectory');
				}
				$directory = realpath($parent);
				if (!$archive_root || !$directory || ($directory !== $archive_root && !flexicontent_security::isContainedPath($directory, $archive_root))
					|| is_link($destination))
				{
					throw new \RuntimeException('Invalid archive destination');
				}
				if (!\Joomla\Filesystem\File::copy($file->abspath, $destination))
				{
					throw new \RuntimeException('Unable to copy file into archive');
				}
			}

			// Create text/html file with ITEM title / descriptions
			// TODO replace this with a TEMPLATE file ...
			if ($task === 'download_tree')
			{
				$desc_filename = $targetpath .DS. "_descriptions";
				$handle_txt = fopen($desc_filename.".txt", "w");
				$handle_htm = fopen($desc_filename.".htm", "w");
				fprintf($handle_htm, '
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" xml:lang="en-gb" lang="en-gb" dir="ltr" >
<head>
  <meta http-equiv="content-type" content="text/html; charset=utf-8" />
</head>
<body>
'
				);
				foreach ($valid_files as $file) {
					fprintf($handle_txt, "%s", $file->item_title."\n\n");
					fprintf($handle_txt, "%s", flexicontent_html::striptagsandcut($file->item_introtext) ."\n\n" );
					if ( strlen($file->item_fulltext) ) fprintf($handle_txt, "%s", flexicontent_html::striptagsandcut($file->item_fulltext)."\n\n" );

					fprintf($handle_htm, "%s", "<h2>".$file->item_title."</h2>");
					fprintf($handle_htm, "%s", "<blockquote>".$file->item_introtext."</blockquote><br/>");
					if ( strlen($file->item_fulltext) ) fprintf($handle_htm, "%s", "<blockquote>".$file->item_fulltext."</blockquote><br/>");
					fprintf($handle_htm, "<hr/><br/>");
				}
				fclose($handle_txt);
				fclose($handle_htm);
			}

			// Get file list recursively, and calculate archive filename
			$fileslist   = \Joomla\Filesystem\Folder::files($targetpath, '.', $recurse=true, $fullpath=true);
			$archivename = $tmp_ffname . '.zip';
			$archivepath = \Joomla\Filesystem\Path::clean( $app->get('tmp_path').DS.$archivename );


			/**
			 * Create the archive
			 */

			$za = new flexicontent_zip();
			$zip_result = $za->open($archivepath, ZipArchive::CREATE);
			if ($zip_result !== true)
			{
				$msg = \Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED'). ": compressed archive could not be created";
				$app->enqueueMessage($msg, 'notice');
				$this->setRedirect('index.php', '');
				return;
			}
			$za->addDir($targetpath, "");
			$za->close();

			// The archive is a copy of access-controlled files: remove it when the request ends, also if the client aborts the download
			register_shutdown_function(static function () use ($archivepath)
			{
				if (is_file($archivepath))
				{
					@unlink($archivepath);
				}
			});


			/**
			 * Remove temporary folder structure
			 */

			if (!\Joomla\Filesystem\Folder::delete(($targetpath)) )
			{
				$msg = "Temporary folder ". $targetpath ." could not be deleted";
				$app->enqueueMessage($msg, 'notice');
			}

			// Delete old files (they can not be deleted during download time ...)
			$tmp_path = \Joomla\Filesystem\Path::clean($app->get('tmp_path'));
			$matched_files = \Joomla\Filesystem\Folder::files($tmp_path, 'fcmd_uid_.*', $recurse=false, $fullpath=true);

			foreach ($matched_files as $archive_file)
			{
				//echo "Seconds passed:". (time() - filemtime($tmp_folder)) ."<br>". "$filename was last modified: " . date ("F d Y H:i:s.", filemtime($tmp_folder)) . "<br>";
				if (time() - filemtime($archive_file) > 3600) \Joomla\Filesystem\File::delete($archive_file);
			}

			// Delete old tmp folder (in case that the some archiving procedures were interrupted thus their tmp folder were not deleted)
			$matched_folders = \Joomla\Filesystem\Folder::folders($tmp_path, 'fcmd_uid_.*', $recurse=false, $fullpath=true);
			foreach ($matched_folders as $tmp_folder) {
				//echo "Seconds passed:". (time() - filemtime($tmp_folder)) ."<br>". "$filename was last modified: " . date ("F d Y H:i:s.", filemtime($tmp_folder)) . "<br>";
				if (time() - filemtime($tmp_folder) > 3600) \Joomla\Filesystem\Folder::delete($tmp_folder);
			}

			$dlfile = new stdClass();
			$dlfile->url = 0;

			$archive_file_title = $app->input->getString('item_title', 'files_'.date('m-d-Y_H-i-s')) . '.zip';
			$archive_file_title = Path::clean($archive_file_title);

			$dlfile->filename_original = $archive_file_title;
			$dlfile->filename = $archive_file_title;
			$dlfile->abspath  = $archivepath;
		}

		// Get file filesize and extension
		$dlfile->size = !$dlfile->url ? filesize($dlfile->abspath) : $dlfile->size;
		$dlfile->ext  = strtolower(flexicontent_upload::getExt($dlfile->filename));

		// Set content type of file (that is an archive for multi-download)
		$ctypes = array(
			"pdf" => "application/pdf", "exe" => "application/octet-stream", "rar" => "application/zip", "zip" => "application/zip",
			"txt" => "text/plain", "doc" => "application/msword", "xls" => "application/vnd.ms-excel", "ppt" => "application/vnd.ms-powerpoint",
			"gif" => "image/gif", "png" => "image/png", "jpeg" => "image/jpg", "jpg" => "image/jpg", "mp3" => "audio/mpeg"
		);
		$dlfile->ctype = isset($ctypes[$dlfile->ext]) ? $ctypes[$dlfile->ext] : "application/force-download";

		if (!$dlfile->url)
		{
			$dlfile->download_filename = strlen($dlfile->filename_original) ? $dlfile->filename_original : $dlfile->filename;
		}
		else
		{
			$_url = strlen($dlfile->filename_original) ? $dlfile->filename_original : $dlfile->filename;
			$dlfile->download_filename = strrpos($_url, '/') !== false
				? substr($_url, strrpos($_url, '/') + 1)
				: $_url;
		}


		/**
		 * Handle PDF time-stamping
		 */

		$pdf = false;
		$dlfile->abspath_tmp = false;
		$dlfile->size_tmp = false;

		// Do not try to stamp URLs
		if (!$dlfile->url && $dlfile->ext == 'pdf' && !empty($field_id) && $fields_conf[$field_id]->get('stamp_pdfs', 0) && $dlfile->stamp)
		{
			// Create new PDF document (initiate FPDI)
			$TCPDF_path = JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'librairies'.DS.'TCPDF'.DS.'vendor'.DS.'autoload.php';
			if (file_exists($TCPDF_path))
			{
				$pdf = new flexicontent_FPDI();
				$pdf->setAllPagesHeaderText($file->header_text);
				$pdf->setAllPagesFooterText($file->footer_text);
				$pdf->setHeaderConf(array(
					'ffamily' => $fields_conf[$field_id]->get('pdf_header_ffamily', 'Helvetica'),
					'fstyle' => $fields_conf[$field_id]->get('pdf_header_fstyle', ''),
					'fsize' => $fields_conf[$field_id]->get('pdf_header_fsize', '12'),
					'border_type' => $fields_conf[$field_id]->get('pdf_header_border_type', '0'),
					'border_width' => 2,
					'border_color' => array(0,0,0),
					'text_align' => $fields_conf[$field_id]->get('pdf_header_align', 'C')
				));
				$pdf->setFooterConf(array(
					'ffamily' => $fields_conf[$field_id]->get('pdf_footer_ffamily', 'Helvetica'),
					'fstyle' => $fields_conf[$field_id]->get('pdf_footer_fstyle', ''),
					'fsize' => $fields_conf[$field_id]->get('pdf_footer_fsize', '12'),
					'border_type' => $fields_conf[$field_id]->get('pdf_footer_border_type', '0'),
					'border_width' => 2,
					'border_color' => array(0,0,0),
					'text_align' => $fields_conf[$field_id]->get('pdf_footer_align', 'C')
				));

				// Set the source file
				try
				{
					$pageCount = $pdf->setSourceFile($dlfile->abspath);
					//echo '<span>Converting file: <span style="color: darkgreen; font-weight: bold;">'.$dlfile->abspath . '</span></span><br/>';
				}
				catch (Exception $e)
				{
					$pdf = false;
					//die('<blockquote>Cannot convert file: <span style="color: darkred; font-weight: bold;">'.$dlfile->abspath.'</span> Error: '. $e->getMessage() . '</blockquote>');
				}
			}
		}

		// IF $pdf is non-empty, then it was created above
		if ($pdf)
		{
			// Loop through all pages
			for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++)
			{
				// Read next page from source file
				$tplIdx = $pdf->importPage($pageNo);

				// Create new empty page, and add it to it the imported page, formating it according to our templage
				$pdf->AddPage();
				$pdf->useTemplate($tplIdx, null, null, 0, 0, true);
			}

			// Output formatted PDF data into a new file
			$tmpDir = ini_get("upload_tmp_dir")  ?  ini_get("upload_tmp_dir")  :  sys_get_temp_dir();
			$tmpDir .= DIRECTORY_SEPARATOR . "fc_pdf_downloads";

			if (!file_exists($tmpDir))
			{
				if (@ !mkdir($tmpDir) ) die('Can not create temporary folder for handling PDF file');
			}

			$pdf_filename = basename($dlfile->abspath);
			$dlfile->abspath_tmp = $tmpDir . DIRECTORY_SEPARATOR . date('Y_m_d_').uniqid() . '_' . $pdf_filename;
			$pdf->Output($dlfile->abspath_tmp, "F");
			$dlfile->size_tmp = filesize($dlfile->abspath_tmp);

			// Output formatted PDF data to stdout (this browser if running via web-server, we would probably want to set HTTP headers first)
			//$pdf->Output();

			//die('is PDF: ' . $dlfile->abspath);
		}
		//echo '<pre>'; print_r($dlfile); exit;


		/**
		 * Remote (URL) files are only fetched through the validated, pinned remote client (flexicontent_remote),
		 * which also applies the trusted hosts policy and a size limit. If the file cannot or must not be proxied,
		 * redirect the browser to the URL instead (no server-side request is made in that case)
		 */
		$remote_download = !empty($dlfile->remote_download) ? $dlfile->remote_download : false;

		if ($dlfile->url == 1)
		{
			if (!$remote_download)
			{
				@header("Location: " . $dlfile->filename, true);
				$app->close();
			}
		}

		// *****************************************
		// Output an appropriate Content-Type header
		// *****************************************
		header("Pragma: public"); // required
		header("Expires: 0");
		//header("HTTP/1.1 200 OK");
		header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
		header("Cache-Control: private", false); // required for certain browsers
		header("Content-Type: ".$dlfile->ctype);

		// Set desired filename when downloading, quoting it to allow spaces in filenames
		$method == 'view'
			? header("Content-Disposition: inline; filename=\"".$dlfile->download_filename."\";" )
			: header("Content-Disposition: attachment; filename=\"".$dlfile->download_filename."\";" );

		header("Content-Transfer-Encoding: binary");
		if (($dlfile->size_tmp ?: $dlfile->size) > 0)
		{
			header("Content-Length: " . ($dlfile->size_tmp ?: $dlfile->size));
		}


		// *******************************
		// Finally read file and output it
		// *******************************

		if ( !FLEXIUtilities::funcIsDisabled('set_time_limit') ) @set_time_limit(0);

		$chunksize = 1 * (1024 * 1024); // 1MB, highest possible for fread should be 8MB
		$filesize  = $dlfile->size_tmp ?: $dlfile->size;

		// The component output buffer would otherwise accumulate every chunk.
		// This is a terminal response, after access, quotas, events and any PDF stamping.
		if ($remote_download || $filesize > $chunksize)
		{
			$this->releaseDownloadBuffers();
		}

		// Remote (URL) file: stream it through the validated, pinned remote client (the HTTP headers were already sent)
		if ($remote_download)
		{
			flexicontent_remote::streamDownload($remote_download);
		}
		elseif ($filesize > $chunksize)
		{
			$handle = @fopen($dlfile->abspath_tmp ?: $dlfile->abspath, 'rb');

			if (!$handle)
			{
				$app->close();
			}

			while(!feof($handle))
			{
				print(@fread($handle, $chunksize));
				flush();
			}
			fclose($handle);
		}

		else
		{
			// A small local response fits within one chunk.
			if (ob_get_level() && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_CLEANABLE))
			{
				ob_clean();
			}
			flush();
			readfile($dlfile->abspath_tmp ?: $dlfile->abspath);
		}


		// ****************************************************
		// In case of multi-download clear the session variable
		// ****************************************************
		//if ($task=='download_tree') $session->set($tree_var, false,'flexicontent');

		// Done ... terminate execution
		$app->close();
	}


	/** Discard component buffers before sending a terminal file response. */
	protected function releaseDownloadBuffers()
	{
		while (ob_get_level() && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE))
		{
			if (!ob_end_clean())
			{
				break;
			}
		}
	}


	/**
	 * External link logic
	 *
	 * @access public
	 * @since 1.5
	 */
	function weblink()
	{
		// Import and Initialize some joomla API variables
		$app     = \Joomla\CMS\Factory::getApplication();
		$db      = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );

		// Get HTTP REQUEST variables
		$field_id    = $this->input->get('fid', 0, 'int');
		$content_id  = $this->input->get('cid', 0, 'int');
		$value_order = $this->input->get('ord', 0, 'int');


		/**
		 * Create and Execute SQL query to retrieve file info
		 */

		// Create SELECT OR JOIN / AND clauses for checking Access
		$access_clauses['select'] = '';
		$access_clauses['join']   = '';
		$access_clauses['and']    = '';
		$access_clauses = $this->_createFieldItemAccessClause( $get_select_access = true, $include_file = false );

		$query  = 'SELECT value'
				. $access_clauses['select']
				.' FROM #__flexicontent_fields_item_relations AS rel'
				.' LEFT JOIN #__flexicontent_fields AS fi ON fi.id = rel.field_id'
				.' LEFT JOIN #__content AS i ON i.id = rel.item_id'
				.' LEFT JOIN #__categories AS c ON c.id = i.catid'
				.' LEFT JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id'
				.' LEFT JOIN #__flexicontent_types AS ty ON ie.type_id = ty.id'
				. $access_clauses['join']
				.' WHERE rel.item_id = ' . $content_id
				.' AND rel.field_id = ' . $field_id
				.' AND rel.valueorder = ' . $value_order
				.' AND fi.field_type = ' . $db->Quote('weblink')
				.' AND fi.published = 1'
				. $access_clauses['and']
				;
		$link_data = $db->setQuery($query)->loadObject();

		// The item must also be in a viewable state and inside a published and accessible category (unless user can edit it), as for file downloads
		if (!empty($link_data) && $link_data->has_content_access && !$this->_canViewAssignedItem($content_id, 0, $user))
		{
			$link_data->has_content_access = 0;
		}


		/**
		 * Check if web link value was found AND IF user has required Access Levels
		 */

		if ( empty($link_data) || (!$link_data->has_content_access || !$link_data->has_field_access) )
		{
			if (empty($link_data))
			{
				$msg = \Joomla\CMS\Language\Text::_('FLEXI_FDC_FAILED_TO_FIND_DATA');     // Failed to match DB data to the download URL data
			}

			else
			{
				// Redirect unlogged user to login
				if ($user->guest)
				{
					$uri    = \Joomla\CMS\Uri\Uri::getInstance();
					$return	= $uri->toString();
					$url    = $cparams->get('login_page', 'index.php?option=com_users&view=login');
					$return = strtr(base64_encode($return), '+/=', '-_,');
					$url   .= '&return='.$return; // '&return='.base64_encode($return);
					$url   .= '&isfcurl=1';

					$app->setHeader('status', 403, true);
					$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_LOGIN_TO_ACCESS', $url), 'error');
					$app->redirect($url);
				}

				// Use custom unauthorized page for already logged user
				elseif ($cparams->get('unauthorized_page', ''))
				{
					$app->setHeader('status', 403, true);
					$app->redirect($cparams->get('unauthorized_page'));
				}

				// JDEBUG is OFF, output a simple not authorized message
				elseif(!JDEBUG)
				{
					$app->setHeader('status', 403, true);
					$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_VIEW'), 'error');
					$app->redirect('index.php');
				}

				// JDEBUG is ON, output a detailed message
				$msg  = \Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH');
				$msg .= ""
					.(!$link_data->has_content_access ? "<br/><br/> ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_NO_ACCESS_TO')
							." -- ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_CONTENT_CONTAINS')." ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_WEBLINK')
							."<br/><small>(".\Joomla\CMS\Language\Text::_('FLEXI_FDC_CONTENT_EXPLANATION').")</small>"
						: '')
					.(!$link_data->has_field_access ? "<br/><br/> ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_NO_ACCESS_TO')
							." -- ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_FIELD_CONTAINS')." ".\Joomla\CMS\Language\Text::_('FLEXI_FDC_WEBLINK')
						: '')
				;
				$msg .= "<br/><br/> ". \Joomla\CMS\Language\Text::sprintf('FLEXI_FDC_WEBLINK_DATA', $value_order, $content_id, $field_id);
			}

			// Enqueue the final created message
			$app->enqueueMessage($msg, 'warning');

			// Abort further execution, and redirect to home
			$this->setRedirect('index.php', '');
			return;
		}


		/**
		 * Get item and field \Joomla\CMS\Table\Table records, and then load field's configuration
		 */

		$__tblType = $type = 'flexicontent_items';
		$__tblPrefix = $prefix = '';
		$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if ($__tblPrefix === 'TagsTable') {
			$item = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
		} elseif ($__tblPrefix === 'JTable') {
			$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
			$item = new $__tblClass($__tblDb);
		} else {
			$__tblClass = $__tblPrefix . ucfirst($__tblType);
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
			$item = new $__tblClass($__tblDb);
		}
		$__tblType = $type = 'flexicontent_fields';
		$__tblPrefix = $prefix = '';
		$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if ($__tblPrefix === 'TagsTable') {
			$field = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
		} elseif ($__tblPrefix === 'JTable') {
			$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
			$field = new $__tblClass($__tblDb);
		} else {
			$__tblClass = $__tblPrefix . ucfirst($__tblType);
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
			$field = new $__tblClass($__tblDb);
		}
		$item->load($content_id);
		$field->load($field_id);
		FlexicontentFields::loadFieldConfig($field, $item);


		/**
		 * Trigger pluging event 'onFieldValueAction_FC'
		 * Import all system plugins, and all FC field plugins
		 */

		ob_start();
		\Joomla\CMS\Plugin\PluginHelper::importPlugin('system');
		\Joomla\CMS\Plugin\PluginHelper::importPlugin('flexicontent_fields');
		$text = ob_get_contents();
		ob_end_clean();

		// Die on plugin output but ... ignore bogus plugin code adding white characters to output
		if (trim($text))
		{
			die('Aborting, plugin output detected: ' . $text);
		}

		$config = array(
			'task' => 'default'
		);

		$result = FLEXI_J40GE
			? $app->triggerEvent('onFieldValueAction_FC', array(&$field, &$item, $value_order, &$config))
			: JEventDispatcher::getInstance()->trigger('onFieldValueAction_FC', array(&$field, &$item, $value_order, &$config));

		// Abort on pluging event code returning value -- false --
		if (in_array(false, (array) $result, true))
		{
			// Event should have set the warning / error message ... set none here
			$this->setRedirect($this->refererURL);
			return;
		}


		/*
		 * Increment hits counter
		 */

		// Recover the link array (url|title|hits), never allow object instantiation from the stored value
		$link = flexicontent_db::unserialize($link_data->value);

		if (!is_array($link) || empty($link['link']) || !is_string($link['link']))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_FDC_FAILED_TO_FIND_DATA'), 'warning');
			$this->setRedirect($this->refererURL);
			return;
		}

		// Force an absolute URL, if relative URL prepend Joomla root uri
		$url = flexicontent_html::make_absolute_url($link['link']);

		// Update the hit count
		$link['hits'] = (int) $link['hits'] + 1;
		$value = serialize($link);

		// Update the array in the DB
		$query 	= 'UPDATE #__flexicontent_fields_item_relations'
				.' SET value = ' . $db->Quote($value)
				.' WHERE item_id = ' . $content_id
				.' AND field_id = ' . $field_id
				.' AND valueorder = ' . $value_order
				;
		$db->setQuery($query)->execute();


		/**
		 * Finally redirect to the URL
		 */

		@header("Location: ".$url."","target=blank");
		$app->close();
	}


	/**
	 * Method to fetch the tags for selecting in item form
	 *
	 * @since 1.5
	 */
	function viewtags()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app    = \Joomla\CMS\Factory::getApplication();
		$perms  = FlexicontentHelperPerm::getPerm();

		@ob_end_clean();

		//header('Content-type: application/json; charset=utf-8');
		header('Content-type: application/json');
		header("Expires: Mon, 26 Jul 1997 05:00:00 GMT");
		header("Cache-Control: no-cache");
		header("Pragma: no-cache");

		$array = array();

		if (!$perms->CanUseTags)
		{
			$array[] = (object) array(
				'id' => '0',
				'name' => \Joomla\CMS\Language\Text::_('FLEXI_FIELD_NO_ACCESS')
			);
		}
		else
		{
			$q = $this->input->getString('q', '');
			$q = $q !== parse_url(@$_SERVER["REQUEST_URI"], PHP_URL_PATH) ? $q : '';

			$model = $this->getModel($this->record_name);
			$tagobjs = $model->gettags($q);

			if ($tagobjs)
			{
				foreach ($tagobjs as $tag)
				{
					$array[] = (object) array(
						'id' => $tag->id,
						'name' => $tag->name
					);
				}
			}

			if (empty($array))
			{
				$array[] = (object) array(
					'id' => '0',
					'name' => \Joomla\CMS\Language\Text::_($perms->CanCreateTags ? 'FLEXI_NEW_TAG_ENTER_TO_CREATE' : 'FLEXI_NO_TAGS_FOUND')
				);
			}
		}

		jexit(json_encode($array/*, JSON_UNESCAPED_UNICODE*/));
	}


	function search()
	{
		$app = \Joomla\CMS\Factory::getApplication();

		// Strip characters that will cause errors
		$badchars = array('#','>','<','\\');

		$q = $this->input->getString('q', '');
		$q = $q !== parse_url(@$_SERVER["REQUEST_URI"], PHP_URL_PATH) ? $q : '';

		$searchword = $this->input->getString('searchword', $q);
		$searchword = trim( str_replace($badchars, '', $searchword) );

		// If searchword is enclosed in double quotes, then strip quotes and do exact phrase matching
		if (substr($searchword,0,1) == '"' && substr($searchword, -1) == '"')
		{
			$searchword = substr($searchword,1,-1);
			$this->input->set('p', 'exact');
			$this->input->set('searchphrase', 'exact');
			$this->input->set('q', $searchword);
			$this->input->set('searchword', $searchword);
		}

		// If no current menu itemid, then set it using the first menu item that points to the search view
		$Itemid = $this->input->get('Itemid', 0, 'int');
		if (!$Itemid)
		{
			$menus = \Joomla\CMS\Factory::getApplication()->getMenu();
			$items = $menus->getItems('link', 'index.php?option=com_flexicontent&view=search');

			if(isset($items[0]))
			{
				$this->input->set('Itemid', $items[0]->id);
			}
		}

		// Go through display task of this controller instead of parent class, so that cacheable and safeurlparams can be decided properly
		$this->input->set('view', 'search');
		$this->display();
	}



	// **************
	// Helper methods
	// **************


	/**
	 * Method to create join + and-where SQL CLAUSEs, for checking access of field - item pair(s), IN FUTURE maybe moved
	 *
	 * @access private
	 * @since 1.0
	 */
	protected function _createFieldItemAccessClause($get_select_access = false, $include_file = false )
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$select_access = $joinacc = $andacc = '';
		$aid_arr = $user->getAuthorisedViewLevels();
		$aid_list = implode(',', $aid_arr);

		// Access Flags for: content item and field
		if ($get_select_access)
		{
			if ($include_file)
			{
				$select_access .= ', CASE WHEN'.
				'   f.access IN (0,'.$aid_list.')  THEN 1 ELSE 0 END AS has_file_access';
			}
			if ($include_file === 'fileaccess_only')
			{
				$select_access .= ', 1 AS has_field_access, 1 AS has_content_access';
			}
			else
			{
				$select_access .= ', CASE WHEN'.
					'  fi.access IN (0,'.$aid_list.')  THEN 1 ELSE 0 END AS has_field_access';
				$select_access .= ', CASE WHEN'.
					'  ty.access IN (0,'.$aid_list.') AND '.
					'   c.access IN (0,'.$aid_list.') AND '.
					'   i.access IN (0,'.$aid_list.')'.
					' THEN 1 ELSE 0 END AS has_content_access';
			}
		}

		else
		{
			if ($include_file)
			{
				$andacc .= ' AND  f.access IN (0,'.$aid_list.')';  // AND file access
			}
			if ($include_file !== 'fileaccess_only')
			{
				$andacc   .= ' AND fi.access IN (0,'.$aid_list.')';  // AND field access
				$andacc   .= ' AND ty.access IN (0,'.$aid_list.')  AND  c.access IN (0,'.$aid_list.')  AND  i.access IN (0,'.$aid_list.')';  // AND content access
			}
		}

		$clauses['select'] = $select_access;
		$clauses['join']   = $joinacc;
		$clauses['and']    = $andacc;
		return $clauses;
	}


	/**
	 * Resolve a relative download path below an allowed root and reject path or
	 * symlink escapes (including legacy database rows).
	 *
	 * @return  string|boolean
	 */
	protected function _getSafeDownloadPath($root, $filename)
	{
		$filename = str_replace('\\', '/', (string) $filename);

		if (
			$filename === ''
			|| strpos($filename, "\0") !== false
			|| $filename[0] === '/'
			|| preg_match('#^[a-zA-Z]:/#', $filename)
			|| preg_match('#(^|/)\.\.(/|$)#', $filename)
		)
		{
			return false;
		}

		$root_real = realpath($root);

		if ($root_real === false)
		{
			return false;
		}

		$candidate = Path::clean($root_real . DS . str_replace('/', DS, $filename));

		if (!$this->_isDownloadPathInside($candidate, $root_real))
		{
			return false;
		}

		if (file_exists($candidate) || is_link($candidate))
		{
			$resolved = realpath($candidate);

			if ($resolved === false || !$this->_isDownloadPathInside($resolved, $root_real))
			{
				return false;
			}
		}

		return str_replace(DS, '/', $candidate);
	}


	/**
	 * Resolve a Joomla Media path below com_media's configured roots.
	 *
	 * @return  string|boolean
	 */
	protected function _getSafeJMediaDownloadPath($filename)
	{
		$filename = ltrim(str_replace('\\', '/', (string) $filename), '/');
		$media_params = \Joomla\CMS\Component\ComponentHelper::getParams('com_media');
		$media_roots = array_unique(array_filter(array(
			trim((string) $media_params->get('file_path', 'images'), '/\\'),
			trim((string) $media_params->get('image_path', 'images'), '/\\'),
		)));

		foreach ($media_roots as $relative_root)
		{
			$relative_root = str_replace('\\', '/', $relative_root);

			if ($filename !== $relative_root && strpos($filename, $relative_root . '/') !== 0)
			{
				continue;
			}

			$relative_file = ltrim(substr($filename, strlen($relative_root)), '/');
			$resolved = $this->_getSafeDownloadPath(JPATH_ROOT . DS . str_replace('/', DS, $relative_root), $relative_file);

			if ($resolved !== false)
			{
				return $resolved;
			}
		}

		return false;
	}


	protected function _isDownloadPathInside($path, $root)
	{
		$path = rtrim(Path::clean($path), '/\\');
		$root = rtrim(Path::clean($root), '/\\');

		if (DS === '\\')
		{
			$path = strtolower($path);
			$root = strtolower($root);
		}

		return $path === $root || strpos($path, $root . DS) === 0;
	}


	/**
	 * Name of a file inside a multi-file archive. A name that is already taken (letter case ignored) gets the file id
	 * in front: "<id>_<name>", then "<id>_2_<name>", and so on. Such a name is shortened to what a file system accepts
	 * (255 bytes): the end of the name before the extension is cut, on a character boundary.
	 *
	 * @param   string  $basename    The file name, without a folder
	 * @param   int     $id          The file id
	 * @param   array   $used_names  The names given out so far, in lower case, as keys. The new name is added.
	 *
	 * @return  string
	 */
	protected function _archiveEntryName($basename, $id, array &$used_names)
	{
		$name   = $basename;
		$number = 0;

		while (isset($used_names[strtolower($name)]))
		{
			$prefix = $id . '_' . ($number++ ? $number . '_' : '');
			$name   = $prefix . $basename;

			if (strlen($name) > 255)
			{
				// Keep a usual extension, cut the rest
				$dot  = strrpos($basename, '.');
				$ext  = $dot && strlen($basename) - $dot <= 32 ? substr($basename, $dot) : '';
				$stem = substr($basename, 0, strlen($basename) - strlen($ext));
				$utf8 = (bool) preg_match('//u', $stem);
				$stem = substr($stem, 0, 255 - strlen($prefix) - strlen($ext));

				// Do not leave a part of a multi-byte character at the end
				while ($utf8 && $stem !== '' && !preg_match('//u', $stem))
				{
					$stem = substr($stem, 0, -1);
				}
				$name = $prefix . $stem . $ext;
			}
		}
		$used_names[strtolower($name)] = true;

		return $name;
	}


	/**
	 * Check that a directly downloaded file (no content item / field given in the URL) is reachable by the given user
	 *
	 * A file is reachable if:
	 *  - user is a file manager (can view all files) or is the uploader of the file, or
	 *  - the file is not assigned to any content item (direct-link file), or
	 *  - the file is assigned to at least one content item that the user can view (item, category, type and field access
	 *    levels, and item being in a viewable state)
	 *
	 * @param   object  $file  The file record (needs properties: id, uploaded_by)
	 * @param   object  $user  The user object
	 * @param   array   $assignment  Returns array(field id, item id) if the file is reachable via a file / mediafile field of a viewable item, otherwise null
	 *
	 * @return  boolean
	 */
	protected function _checkDirectFileAccess($file, $user, &$assignment = null)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$assignment = null;

		// File managers and the uploader of the file always have access
		if ($user->authorise('core.admin', 'com_flexicontent')
			|| $user->authorise('flexicontent.viewallfiles', 'com_flexicontent')
			|| ($user->id && (int) $file->uploaded_by === (int) $user->id)
		)
		{
			return true;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$escaped_filename = $db->escape((string) $file->filename, true);
		$quoted_filename  = $db->Quote($escaped_filename, false);

		// Cover every supported assignment mechanism. Image fields store the file
		// name inside a serialized multi-property value, while editor-button links
		// are tracked in #__flexicontent_file_usage.
		$image_match = '('
			. 'rel.value LIKE CONCAT(' . $db->Quote('%"originalname";s:%:"') . ', ' . $quoted_filename . ', ' . $db->Quote('"%') . ')'
			. ' OR rel.value LIKE CONCAT(' . $db->Quote('%"existingname";s:%:"') . ', ' . $quoted_filename . ', ' . $db->Quote('"%') . ')'
			. ')';

		$query = 'SELECT rel.item_id, fi.access AS field_access, rel.field_id, fi.field_type'
			. ' FROM #__flexicontent_fields_item_relations AS rel'
			. ' JOIN #__flexicontent_fields AS fi ON fi.id = rel.field_id'
			. ' WHERE ('
			. '   (fi.field_type IN (' . $db->Quote('file') . ', ' . $db->Quote('mediafile') . ') AND rel.value = ' . $db->Quote((string) (int) $file->id) . ')'
			. '   OR (fi.field_type = ' . $db->Quote('image') . ' AND fi.attribs LIKE ' . $db->Quote('%"image_source":"0"%') . ' AND ' . $image_match . ')'
			. ' )'
			. ' UNION ALL'
			. ' SELECT usage_row.id AS item_id, 0 AS field_access, 0 AS field_id, ' . $db->Quote('') . ' AS field_type'
			. ' FROM #__flexicontent_file_usage AS usage_row'
			. ' WHERE usage_row.file_id = ' . (int) $file->id
			. ' AND usage_row.context = ' . $db->Quote('com_content.article');
		$items = $db->setQuery($query)->loadObjectList();

		// File is not assigned to any content item, thus file level access (already checked) is the only requirement
		if (!$items)
		{
			return true;
		}

		$allowed = false;

		foreach ($items as $item)
		{
			if ($this->_canViewAssignedItem($item->item_id, $item->field_access, $user))
			{
				$allowed = true;

				// Keep looking for an assignment via a file field: its download settings apply to the file
				if (in_array($item->field_type, array('file', 'mediafile'), true))
				{
					$assignment = array((int) $item->field_id, (int) $item->item_id);
					break;
				}
			}
		}

		return $allowed;
	}


	/**
	 * Get a file / mediafile field and a content item that the given file is assigned to
	 *
	 * @param   integer  $file_id     The file id
	 * @param   integer  $field_id    A field id, this field is preferred if the file is assigned to it
	 * @param   integer  $content_id  An item id, this item is preferred if the file is assigned to it
	 *
	 * @return  array|boolean  array(field id, item id), false if the file is not assigned via such a field
	 */
	protected function _getFileAssignment($file_id, $field_id, $content_id)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$query = 'SELECT rel.field_id, rel.item_id'
			. ' FROM #__flexicontent_fields_item_relations AS rel'
			. ' JOIN #__flexicontent_fields AS fi ON fi.id = rel.field_id'
			. ' WHERE fi.field_type IN (' . $db->Quote('file') . ', ' . $db->Quote('mediafile') . ')'
			. ' AND rel.value = ' . $db->Quote((string) (int) $file_id)
			. ' ORDER BY (rel.field_id = ' . (int) $field_id . ') DESC, (rel.item_id = ' . (int) $content_id . ') DESC, rel.field_id, rel.item_id';
		$row = $db->setQuery($query, 0, 1)->loadObject();

		return $row ? array((int) $row->field_id, (int) $row->item_id) : false;
	}


	/**
	 * Check that a content item is in a state that is viewable by the given user
	 *
	 * Published (1), in-progress (-5) and archived (2) items are viewable by everyone,
	 * items in other states only by their owner or by users that can edit them / change their state
	 *
	 * @param   integer  $item_id     The item id
	 * @param   integer  $state       The item state
	 * @param   integer  $created_by  The item owner
	 * @param   object   $user        The user object
	 *
	 * @return  boolean
	 */
	protected function _canViewItemState($item_id, $state, $created_by, $user)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		return $this->_canViewAssignedItem($item_id, 0, $user);
	}


	/**
	 * Check item, type, field and complete category-chain access and publication
	 * for a file assignment.
	 */
	protected function _canViewAssignedItem($item_id, $field_access, $user)
	{
		$item_id = (int) $item_id;

		if (!$item_id)
		{
			return false;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$view_levels = array_values(array_unique(array_map('intval', $user->getAuthorisedViewLevels())));
		$allowed_levels = array_flip(array_merge(array(0), $view_levels));

		if (!isset($allowed_levels[(int) $field_access]))
		{
			return false;
		}

		$query = 'SELECT i.id, i.state, i.created_by, i.access, i.catid, i.publish_up, i.publish_down, ty.access AS type_access'
			. ' FROM #__content AS i'
			. ' LEFT JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id'
			. ' LEFT JOIN #__flexicontent_types AS ty ON ty.id = ie.type_id'
			. ' WHERE i.id = ' . $item_id;
		$item = $db->setQuery($query)->loadObject();

		if (!$item || !isset($item->type_access) || !isset($allowed_levels[(int) $item->access]) || !isset($allowed_levels[(int) $item->type_access]))
		{
			return false;
		}

		$category_ids = $db->setQuery(
			'SELECT catid FROM #__flexicontent_cats_item_relations WHERE itemid = ' . $item_id
		)->loadColumn();
		$category_ids[] = (int) $item->catid;
		$category_ids = array_values(array_unique(array_filter(array_map('intval', $category_ids))));

		if (!$category_ids)
		{
			return false;
		}

		$aid_list = implode(',', array_keys($allowed_levels));
		$query = 'SELECT c.id'
			. ', SUM(CASE WHEN parent.id IS NOT NULL AND parent.access NOT IN (' . $aid_list . ') THEN 1 ELSE 0 END) AS blocked_access'
			. ', SUM(CASE WHEN parent.id IS NOT NULL AND parent.published <> 1 THEN 1 ELSE 0 END) AS blocked_publication'
			. ' FROM #__categories AS c'
			. ' LEFT JOIN #__categories AS parent ON parent.lft <= c.lft AND parent.rgt >= c.rgt AND parent.extension = c.extension'
			. ' WHERE c.id IN (' . implode(',', $category_ids) . ')'
			. ' GROUP BY c.id';
		$categories = $db->setQuery($query)->loadObjectList();
		$has_accessible_category = false;
		$has_published_category = false;

		foreach ($categories as $category)
		{
			if ((int) $category->id === (int) $item->catid && (int) $category->blocked_access === 0)
			{
				$has_accessible_category = true;

				if ((int) $category->blocked_publication === 0)
				{
					$has_published_category = true;
				}
			}
		}

		if (!$has_accessible_category)
		{
			return false;
		}

		$asset = 'com_content.article.' . $item_id;
		$ignore_publication = $user->id && (
			(int) $item->created_by === (int) $user->id
			|| $user->authorise('core.edit', $asset)
			|| $user->authorise('core.edit.state', $asset)
		);

		if ($ignore_publication)
		{
			return true;
		}

		$now = \Joomla\CMS\Factory::getDate('now')->toSql();
		$null_date = $db->getNullDate();
		$publish_up = (string) $item->publish_up;
		$publish_down = (string) $item->publish_down;
		$is_scheduled = $publish_up && $publish_up !== $null_date && $publish_up > $now;
		$is_expired = $publish_down && $publish_down !== $null_date && $publish_down < $now;
		$is_published = in_array((int) $item->state, array(1, -5, 2), true);

		return $is_published && !$is_scheduled && !$is_expired && $has_published_category;
	}


	/**
	 * Traverse Tree to create folder structure and get/prepare file objects
	 *
	 * @access private
	 * @since 1.0
	 */
	protected function _traverseFileTree($nodes, $targetpath)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		if (!is_array($nodes))
		{
			throw new \InvalidArgumentException('Invalid archive structure', 400);
		}

		$all_files = array();

		foreach ($nodes as $node)
		{
			// Archive entries are individual names. Only this method supplies path separators.
			$name = $node->name ?? null;
			if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
				|| rtrim($name, ' .') !== $name || preg_match('~[\\\\/:\x00-\x1f\x7f]~', $name)
				|| preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/iD', $name))
			{
				throw new \InvalidArgumentException('Invalid archive entry name', 400);
			}

			// Folder (Parent node)
			if (!empty($node->isParent))
			{
				$targetpath_node = \Joomla\Filesystem\Path::clean($targetpath.DS.$node->name);

				// Folder has sub-contents
				if (!empty($node->children))
				{
					$node_files = $this->_traverseFileTree($node->children, $targetpath_node);
					foreach ($node_files as $nodeID => $file)  $all_files[$nodeID] = $file;
				}
			}

			// File (Leaf node)
			else
			{
				if (!is_string($node->id ?? null) && !is_int($node->id ?? null))
				{
					throw new \InvalidArgumentException('Invalid archive file', 400);
				}

				foreach (array('fileid', 'fieldid', 'contentid') as $key)
				{
					$value = $node->$key ?? ($key === 'fileid' ? null : 0);
					if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value))
					{
						throw new \InvalidArgumentException('Invalid archive file reference', 400);
					}
				}

				$file = new stdClass();
				$nodeID = $node->id;
				$file->fieldid    = (int) ($node->fieldid ?? 0);
				$file->contentid  = (int) ($node->contentid ?? 0);
				$file->fileid     = (int) $node->fileid; // sql security ...
				$file->filename   = $node->name;
				// (of course) for each file the target path includes the filename,
				// which can be different than original filename (user may have renamed it)
				$file->targetpath = $targetpath.DS.$file->filename;
				$all_files[$nodeID] = $file;
			}
		}

		return $all_files;
	}


	/**
	 * Get return URL via a client request variable, checking if it is safe (otherwise home page will be used)
	 *
	 * @return  string  A validated URL to be used typical as redirect URL when a task completes
	 *
	 * @since 3.3
	 */
	protected function _getReturnUrl()
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		// Get HTTP request variable 'return' (base64 encoded)
		$return = $this->input->get('return', null, 'base64');

		// Base64 decode the return URL
		if ($return)
		{
			$return = base64_decode($return);
		}

		// Also try 'referer' (form posted, encode with htmlspecialchars)
		else
		{
			$referer = $this->input->getString('referer', null);
			$return = $referer ? htmlspecialchars_decode($referer) : null;
		}

		// Check return URL if empty or not safe and set a default one
		if (empty($return) || !flexicontent_html::is_safe_url($return))
		{
			$app = \Joomla\CMS\Factory::getApplication();

			if ($app->isClient('administrator') && ($this->view === $this->record_name || $this->view === $this->record_name_pl))
			{
				$return = 'index.php?option=com_flexicontent&view=' . $this->record_name_pl;
			}
			else
			{
				$return = $app->isClient('administrator') ? 'index.php?option=com_flexicontent' : \Joomla\CMS\Uri\Uri::base();
			}
		}

		return $return;
	}


	/**
	 * Method to create a query object for getting record data (specific columns) of multiple records
	 *
	 * @param   array     $cid    an array record ids
	 * @param   array     $cid    an array columns names
	 *
	 * @return  object    return a Joomla Database Query object
	 *
	 * @since 3.3.0
	 */
	protected function _getRecordsQuery($cid, $cols)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$cid = ArrayHelper::toInteger($cid);
		$cols_list = implode(',', array_filter($cols, array($db, 'quoteName')));

		$query = $db->getQuery(true)
			->select($cols_list)
			->from('#__' . $this->records_dbtbl)
			->where('id IN (' . implode(',', $cid) . ')');

		return $query;
	}


	/**
	 * START OF CONTROLLER SPECIFIC METHODS
	 */

	/**
	 * Returns the size of a remote file without downloading it, or -1 if the file size could not be determined
	 *
	 * All remote requests go through flexicontent_remote (validated URL, pinned connection, no automatic redirects)
	 *
	 * @param   string   $url    The URL of the remote file
	 * @param   boolean  $retry  Unused, kept for backwards compatibility
	 *
	 * @return  integer  The size of the file, -1 if it could not be determined, -999 on error (see getError())
	 */
	private function _get_file_size_from_url($url, $retry = true)
	{
		$error = '';
		$size  = flexicontent_remote::headSize($url, $error);

		if ($size === -999)
		{
			$this->setError($error ?: 'Error retrieving headers of URL');
		}

		return $size;
	}
}
