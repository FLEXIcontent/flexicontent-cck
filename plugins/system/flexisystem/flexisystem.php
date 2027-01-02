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

use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\Registry\Registry;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Filesystem\Path;
use Joomla\CMS\Table\Asset;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\User\UserHelper;
use Joomla\CMS\Access\Rules;
use Joomla\CMS\Router\Route;





if (!defined('DS'))  define('DS', DIRECTORY_SEPARATOR);
require_once(JPATH_ADMINISTRATOR . '/components/com_flexicontent/defineconstants.php');
// Lazy autoload (was JLoader::register): loading eagerly is too early during plugin boot
spl_autoload_register(static function ($class) {
	if ($class === 'JHtmlFclayoutbuilder') {
		require_once JPATH_ROOT . '/components/com_flexicontent/helpers/html/fclayoutbuilder.php';
	}
}, true, true);

/**
 * Example system plugin
 */
class plgSystemFlexisystem extends CMSPlugin
{
	var $extension;  // Component name
	var $cparams;    // Component parameters
	var $autoloadLanguage = false;

	private $previousUpdateChannel = null;
	private $previousSiteAssets = null;

	/**
	 * Constructor
	 */
	function __construct(&$subject, $config)
	{
		parent::__construct($subject, $config);

		// The core Articles indexer can run independently of the FLEXIcontent Finder plugin.
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/findervisibility.php';
		$subject->addListener('onPrepareFinderContent', ['FlexicontentFinderVisibility', 'prepare'], \Joomla\Event\Priority::MIN);
		$subject->addListener('onFinderAfterSave', ['FlexicontentFinderVisibility', 'afterSave'], \Joomla\Event\Priority::MIN);
		$subject->addListener('onFinderChangeState', ['FlexicontentFinderVisibility', 'afterState'], \Joomla\Event\Priority::MIN);
		$subject->addListener('onFinderCategoryChangeState', ['FlexicontentFinderVisibility', 'afterState'], \Joomla\Event\Priority::MIN);

		// Joomla's command line application: add FLEXIcontent's console commands when it starts
		if (Factory::getApplication() instanceof \Joomla\CMS\Application\ConsoleApplication)
		{
			$subject->addListener(\Joomla\Application\ApplicationEvents::BEFORE_EXECUTE, array($this, 'registerConsoleCommands'));
		}

		static $language_loaded = null;

		if (!$language_loaded) {
			Factory::getApplication()->isClient('administrator')
				? CMSPlugin::loadLanguage('plg_system_flexisystem_common_be', JPATH_ADMINISTRATOR)
				: CMSPlugin::loadLanguage('plg_system_flexisystem_common_fe', JPATH_ADMINISTRATOR);
		}

		if (!$this->autoloadLanguage && $language_loaded === null) {
			$language_loaded = CMSPlugin::loadLanguage('plg_system_flexisystem', JPATH_ADMINISTRATOR);
		}

		$this->extension = 'com_flexicontent';
		$this->cparams = ComponentHelper::getParams($this->extension);

		// Joomla owns Finder's index and provider plugins. Only suppress its public entry points.
		if (Factory::getApplication()->isClient('site') && !$this->cparams->get('frontend_smart_search', 1))
		{
			$subject->addListener('onAfterCleanModuleList', static function ($event) {
				$event->updateModules(array_values(array_filter($event->getModules(), static function ($module) {
					return $module->module !== 'mod_finder';
				})));
			});
		}

		// Joomla caches a module once for all pages and guests: do not cache the modules that differ per page or per guest
		if (Factory::getApplication()->isClient('site'))
		{
			$subject->addListener('onAfterCleanModuleList', static function ($event) {
				if (!Factory::getApplication()->get('caching')) return;

				foreach ($event->getModules() as $module)
				{
					if (strpos((string) $module->module, 'mod_flexi') !== 0) continue;

					$params = new Registry($module->params);

					if ($params->get('cache') && self::moduleDiffersPerPage($module->module, $params))
					{
						$params->set('cache', 0);
						$module->params = (string) $params;
					}
				}
			});
		}

		if (!$this->cparams->get('bootstrap_ver', null)) {
			$this->cparams->set('bootstrap_ver', (FLEXI_J40GE ? 5 : 2));
		}
	}


	/**
	 * Whether a module shows something else on another page or to another guest
	 *
	 * @param   string    $name    The module type, e.g. mod_flexicontent
	 * @param   Registry  $params  The configuration of the module
	 *
	 * @return  boolean
	 */
	public static function moduleDiffersPerPage($name, $params)
	{
		// The search form repeats the words and filters of the request, the map follows the filters of the category page
		if ($name === 'mod_flexiadvsearch' || $name === 'mod_flexigooglemap') return true;

		// Shown in some views only (7 = all of them), or by a PHP rule
		$views = array_diff(array_filter((array) $params->get('show_in_views', array())), array('__SAVED__'));

		if ($views && count($views) < 7) return true;
		if ($params->get('enable_php_rule') && trim((string) $params->get('php_rule')) !== '') return true;

		// Tags of the current category or of the current type
		if ($name === 'mod_flexitagcloud') return (int) $params->get('method', 1) === 1 || (int) $params->get('method_types', 1) === 1;

		if ($name !== 'mod_flexicontent') return false;

		// Even fixed lists mark the current item and category in their rendered HTML.
		$input = Factory::getApplication()->getInput();
		if (in_array($input->getCmd('option'), array('com_flexicontent', 'com_content'), true)
			&& in_array($input->getCmd('view'), array('item', 'article', 'category'), true)) return true;

		// Items that are selected by the current item, category or author, or by the favourites of the guest
		foreach (array('method_curitem', 'method_curuserfavs', 'behaviour_cat', 'behaviour_types', 'behaviour_auth', 'behaviour_items', 'behaviour_filt', 'currcat_custom_display') as $option)
		{
			if ((int) $params->get($option, 0)) return true;
		}

		if ((int) $params->get('behaviour_dates', 0) && (int) $params->get('date_compare', 0) === 1) return true;

		// Links with the current menu item
		if ((int) $params->get('itemid_force', 0) === 1) return true;

		// The favourites field shows which items the guest has chosen
		return ($params->get('use_fields', 1) && preg_match('/\bfavourites\b/', implode(',', (array) $params->get('fields'))))
			|| ($params->get('use_fields_feat', 1) && preg_match('/\bfavourites\b/', implode(',', (array) $params->get('fields_feat'))));
	}


	/**
	 * Joomla's command line application is about to run: add FLEXIcontent's console commands to it
	 *
	 *   php cli/joomla.php flexicontent:database:innodb
	 */
	public function registerConsoleCommands()
	{
		$app = Factory::getApplication();

		if (file_exists($command = JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/dbenginecommand.php'))
		{
			require_once $command;
			$app->addCommand(new FlexicontentDbEngineCommand);
		}
	}


	/**
	 * The asset that keeps the rules of a record, given the asset name that Joomla's permissions field posts for it
	 *
	 * The field builds the name from the URL of the form: (extension or option).(view).(id). In the category form of
	 * FLEXIcontent that is 'com_flexicontent.category.N', but a category is a com_content category and its asset is
	 * 'com_content.category.N'. With the posted name Joomla creates a second, unused asset, stores the rule in it and
	 * answers "success", while the category keeps its old rules
	 *
	 * The form of a content type, a field or an item names the asset of its record itself, in the URL that the field
	 * posts to (see the form field 'fcrules'), because the URL of such a form does not always give the right name:
	 * without 'view' in the URL the posted name is 'not', and the asset of an item is 'com_content.article.N'.
	 * A new record is named '(...).false', as in Joomla's own forms: Joomla stores nothing for it
	 *
	 * @param   string  $name   The posted asset name
	 * @param   string  $named  The asset name given by the form of the record, if any
	 *
	 * @return  string  The asset name to store the rule in
	 */
	public static function getRecordAssetName($name, $named = '')
	{
		if (preg_match('/^(?:com_flexicontent\.(?:type|field)|com_content\.article)\.(?:[1-9][0-9]*|false)$/D', (string) $named))
		{
			return (string) $named;
		}

		return preg_replace('/^com_flexicontent\.category\.([1-9][0-9]*)$/D', 'com_content.category.$1', (string) $name);
	}


	/**
	 * Joomla initialized, but component has not been decided yet, this is good place to some actions regardless of component
	 * OR to make early redirections OR to alter variables used to do routing (deciding the component that will be executed)
	 *
	 * @access public
	 * @return boolean
	 */
	function onAfterInitialise()
	{
		if (Factory::getApplication()->isClient('administrator')) $this->handleSerialized();

		$app  = Factory::getApplication();
		$task = $app->input->get('task', '', 'string');  // NOTE during this event 'task' is (controller.task), thus we use filtering 'string'

		/**
		 * Call joomla configuration model to update to sync the permission between com_flexicontent and com_content
		 */

		// Joomla 3 only: the com_config classes used below do not exist in Joomla 4+
		if (!FLEXI_J40GE && $task === 'config.store') {
			$comp = $app->input->get('comp', '', 'cmd');
			$comp = str_replace('com_flexicontent.category.', 'com_content.category.', $comp);
			$comp = str_replace('com_flexicontent.item.', 'com_content.article.', $comp);
			$app->input->set('comp', $comp);

			if ($comp === 'com_content' || $comp === 'com_flexicontent') {
				$skip_arr = array('core.admin' => 1, 'core.options' => 1, 'core.manage' => 1);
				$action = $app->input->get('action');

				if (substr($action, 0, 5) == 'core.' && !isset($skip_arr[$action])) {
					$comp_other = $comp == 'com_content'  ?  'com_flexicontent'  :  'com_content';
					$permissions = array(
						'component' => $comp_other,
						'action'    => $app->input->get('action', '', 'cmd'),
						'rule'      => $app->input->get('rule', '', 'cmd'),
						'value'     => $app->input->get('value', '', 'cmd'),
						'title'     => $app->input->get('title', '', 'string')
					);

					require_once JPATH_ADMINISTRATOR . '/components/com_config/model/application.php';
					require_once JPATH_SITE . '/components/com_config/model/form.php';
					require_once JPATH_SITE . '/components/com_config/model/cms.php';

					if (!(substr($permissions['component'], -6) === '.false')) {
						// Load Permissions from Session and send to Model
						$model    = new ConfigModelApplication;
						$response = $model->storePermissions($permissions);
						//echo new \Joomla\CMS\Response\JsonResponse(json_encode($response));
					}
				}
			}
		}

		// Joomla 4+: the permissions field stores every changed rule at once (com_config, task 'application.store')
		// and names the asset after the URL of the form that shows it, so make it the asset that the record really uses
		if (FLEXI_J40GE && $task === 'application.store' && $app->input->get('option', '', 'cmd') === 'com_config')
		{
			$posted = $app->input->json;
			$asset  = (string) $posted->get('comp', '', 'cmd');
			$real   = self::getRecordAssetName($asset, $app->input->get('fcasset', '', 'cmd'));

			if ($real !== $asset)
			{
				$posted->set('comp', $real);
			}
		}


		// Fix for return urls with unicode aliases
		$return   = $app->input->get('return', null);
		$isfcurl  = $app->input->get('isfcurl', null);
		$fcreturn = $app->input->get('fcreturn', null);
		if ($return && ($isfcurl || $fcreturn)) $app->input->set('return', strtr($return, '-_,', '+/='));

		$option   = $app->input->get('option', null);
		$session = Factory::getApplication()->getSession();


		// A paused CSV import can outlive the cleanup interval while its session is active.
		if ($app->isClient('administrator'))
		{
			$rowsId = $session->get('csvimport_rows', null, 'flexicontent');
			$jobId = $session->get('csvimport_job', null, 'flexicontent');
			if ($rowsId || $jobId)
			{
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/importrows.php';
				FlexicontentImportRows::keepAlive($rowsId, $jobId);
			}
		}

		// Clear categories cache if previous page has saved FC component configuration
		if ($session->get('clear_cats_cache', 0, 'flexicontent')) {
			$session->set('clear_cats_cache', 0, 'flexicontent');

			// Clean cache
			$cache = $this->getCache($group = '', 0);
			$cache->clean('com_flexicontent');

			$cache = $this->getCache($group = '', 1);
			$cache->clean('com_flexicontent');

			$cache = $this->getCache($group = '', 0);
			$cache->clean('com_flexicontent_cats');
			$cache->clean('com_flexicontent_tree');

			$cache = $this->getCache($group = '', 1);
			$cache->clean('com_flexicontent_cats');
			$cache->clean('com_flexicontent_tree');

			//Factory::getApplication()->enqueueMessage( "Cleaned CACHE groups: <b>com_flexicontent</b>, <b>com_flexicontent_cats</b>", 'message');
		}

		if (FLEXI_SECTION || FLEXI_CAT_EXTENSION) {
			global $globalcats;
			$globalcats = self::loadCategoriesTree();
		}

		// REMEMBER last value of the fcdebug parameter, and use it to enable statistics display
		if ($option == $this->extension && $this->cparams->get('print_logging_info') == 1) {
			// Try request variable first then session variable
			$fcdebug = $app->input->get('fcdebug', '', 'cmd');
			$fcdebug = strlen($fcdebug) ? (int)$fcdebug : $session->get('fcdebug', 0, 'flexicontent');

			// Enable/Disable debugging
			$session->set('fcdebug', ($fcdebug ? 1 : 0), 'flexicontent');
			$this->cparams->set('print_logging_info', ($fcdebug ? 2 : 0));
		}

		$print_logging_info = $this->cparams->get('print_logging_info');
		if ($print_logging_info) {
			global $fc_run_times;
			$start_microtime = microtime(true);
		}

		// (a.1) (Auto) Check-in DB table records according to time limits set
		$this->checkinRecords();

		// (a.2) (Auto) Clear the stored pages if the publication of an item or module has started or ended.
		// Do this before (a.3), which may remove the end date
		$this->handleScheduledItems();

		// (a.3) (Auto) Change item state, e.g. archive expired items (publish_down date exceeded)
		$this->handleExpiredItems();

		// (a.4) (Auto) Transfer files to external servers
		$this->handleFileTranfers();

		if ($print_logging_info) $fc_run_times['auto_checkin_auto_state'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;

		// (b) Route PDF format to HTML format for J1.6+
		$redirect_pdf_format = $this->params->get('redirect_pdf_format', 1);
		if ($redirect_pdf_format && $app->input->get('format', 'html', 'cmd') == 'pdf') {
			$app->input->set('format', 'html');
			if ($redirect_pdf_format == 2) {
				Factory::getApplication()->enqueueMessage('PDF generation is not supported, the HTML version is displayed instead', 'notice');
			}
		}

		return;
	}


	/**
	 * Joomla initialized, and component has been decided, and component's optional request (URL) variables have been set (e.g. those set via the menu item)
	 * this is good place to make redirections needing the component's optional request variables, and to calculate data that are globally needed
	 *
	 * @access public
	 * @return boolean
	 */
	function onAfterRoute()
	{
		$app = Factory::getApplication();
		if ($app->isClient('site') && !$this->cparams->get('frontend_smart_search', 1)
			&& strtolower($app->input->getCmd('option')) === 'com_finder')
		{
			throw new \RuntimeException(Text::_('JERROR_PAGE_NOT_FOUND'), 404);
		}

		// Detect saving component configuration, e.g. set a flag to indicate cleaning categories cache on next page load
		// We place this above format check, because maybe, saving will be AJAX based (? format=raw ?)
		$this->trackSaveConf();

		// Users with core.admin on templates ARE ALREADY ABLE TO EDIT PHP FILES
		// these are typically administrators and super admins roles
		// The permissions matter only for a request that carries the PHP rule of a form. Asking them only then keeps the
		// asset rules unread on requests that ask no other permission, e.g. pages answered by Joomla's Page Cache plugin
		$hasPhpRule = isset($_POST['jform']['params']['php_rule']) || isset($_REQUEST['jform']['params']['php_rule']);

		if (!Factory::getApplication()->isClient('administrator')) {
			if ($hasPhpRule && !Factory::getApplication()->getIdentity()->authorise('core.admin')) {
				Factory::getApplication()->enqueueMessage('You can not edit this in frontend. Please login as a super admin', 'warning');
				Factory::getApplication()->redirect(Route::_('index.php'));
			}
		} else if ($hasPhpRule) {
			if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_templates')) {
				Factory::getApplication()->enqueueMessage(
					'In order to avoid configuration loss, form was not saved.' .
						' Templates privilege is need to save php code of the form',
					'warning'
				);
				Factory::getApplication()->redirect(Route::_('index.php'));
			}
		}

		$format = Factory::getApplication()->input->get('format', 'html', 'cmd');
		if ($format != 'html') return;

		$session  = $app->getSession();
		$document = $app->getDocument();

		$option = $app->input->get('option', '', 'cmd');
		$view   = $app->input->get('view', '', 'cmd');
		$controller = $app->input->get('controller', '', 'cmd');
		$component  = $app->input->get('component', '', 'cmd');

		$layout = $app->input->get('layout', '', 'string');
		$tmpl   = $app->input->get('tmpl', '', 'string');
		$task   = $app->input->get('task', '', 'string');  // NOTE during this event 'task' is (controller.task), thus we use filtering 'string'

		$fcdebug = $this->cparams->get('print_logging_info') == 2  ?  2  :  $session->get('fcdebug', 0, 'flexicontent');
		$isAdmin = Factory::getApplication()->isClient('administrator');

		$isFC_Config = $isAdmin ? ($option == 'com_config' && ($view == 'component' || $controller == 'component') && $component == 'com_flexicontent')  :  false;
		$isBE_Module_Edit = $isAdmin ? (($option == 'com_modules' || $option == 'com_advancedmodules') && $view == 'module')  :  false;
		$isBE_Menu_Edit   = $isAdmin ? ($option == 'com_menus' && $view == 'item' && $layout == 'edit')  :  false;

		$js = '';

		if ($isBE_Module_Edit || $isBE_Menu_Edit) {
			$app->getLanguage()->load($this->extension, JPATH_ADMINISTRATOR, 'en-GB', $_force_reload = false);
			$app->getLanguage()->load($this->extension, JPATH_ADMINISTRATOR, null, $_force_reload = false);
		}

		if (
			$isAdmin && ($isFC_Config || $isBE_Module_Edit) || (!defined('FLEXI_NO_SITE_ASSETS') && $option == 'com_flexicontent' && ($isAdmin || $task == 'edit'))  // frontend task does not include 'controller.'
		) {
			// WORKAROUNDs for slow chosen JS in component configuration form
			if ($isFC_Config) {
				// Make sure chosen JS file is loaded before our code, but do not attach it to any elements (YET)
				if (!FLEXI_J40GE) {
					// Do not run this in J4 , \Joomla\CMS\Document\Document not yet available, but chosen JS was replaced
					HTMLHelper::_('formbehavior.chosen', '#_some_iiidddd_');
				}
				//$js .= "\n"."jQuery.fn.chosen = function(){};"."\n";  // Suppress chosen function completely, (commented out ... we will allow it)
			}

			// Add information for PHP 5.3.9+ 'max_input_vars' limit
			$max_input_vars = ini_get('max_input_vars');
			if (extension_loaded('suhosin')) {
				$suhosin_lim = ini_get('suhosin.post.max_vars');
				if ($suhosin_lim < $max_input_vars) $max_input_vars = $suhosin_lim;
				$suhosin_lim = ini_get('suhosin.request.max_vars');
				if ($suhosin_lim < $max_input_vars) $max_input_vars = $suhosin_lim;
			}

$app = Factory::getApplication();
$document = $app->getDocument();

// Guard compatible J4/J5/J6 : getDocument() peut retourner null
// hors contexte web (CLI, API, tâches planifiées, etc.)
if ($document !== null && method_exists($document, 'getWebAssetManager')) {
    $wa = $document->getWebAssetManager();
    if ($js !== '') {
        $wa->addInlineScript($js);
    }
}


			$js .= "
				document.addEventListener('DOMContentLoaded', function() {
					Joomla.fc_max_input_vars = " . $max_input_vars . ";
					" . ((JDEBUG || $fcdebug) ? 'Joomla.fc_debug = 1;' : '') . "
					document.forms['adminForm']?.setAttribute('data-fc_doserialized_submit', '1');
					" . /*(($option=='com_flexicontent' && $view='category') ? "jQuery(document.forms['adminForm']).attr('data-fc_force_apply_ajax', '1');" : "") .*/ "
				});
			";
		}

		// Hide Joomla administration menus in FC modals
		if (
			$isAdmin && (
				($option == 'com_users' && ($view == 'user'))
			)
		) {
			if (Factory::getApplication()->getDocument() !== null) {
				// The helper classes of the component are not loaded yet on a page of another component
				require_once(JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.helper.php');
				flexicontent_html::loadFramework('form-utils');
			}
			$js .= "
				FlexiForm.ready(function() {
					var el = parent.document.getElementById('fc_modal_popup_container');
					if (el) {
						document.querySelectorAll('.navbar').forEach(node => node.hidden = true);
						document.body.style.paddingTop = '0';
					}
				});
			";
		}
		if (!defined('FLEXI_NO_SITE_ASSETS') && $js && $document !== null) {
			$document->getWebAssetManager()->addInlineScript($js);
		}


		// Detect resolution we will do this regardless of ... using mobile layouts
		if (!defined('FLEXI_NO_SITE_ASSETS') && ($this->cparams->get('use_mobile_layouts') || $app->isClient('administrator'))) {
			$this->detectClientResolution($this->cparams);
		}

		// Redirect backend article / category management, and frontend article view
		$app->isClient('administrator')
			? $this->redirectAdminComContent()
			: $this->redirectSiteComContent();
	}


	/**
	 * Utility Function:
	 * Force backend specific redirestions like joomla category management and joomla article management to the
	 * respective managers of FLEXIcontent. Some configured exclusions and special case exceptions are checked here
	 *
	 * @access public
	 * @return void
	 */
	function redirectAdminComContent()
	{
		$app   = Factory::getApplication();
		$user  = $app->getIdentity();
		$option = $app->input->get('option', '', 'cmd');

		// Skip other components
		if (empty($option) || ($option !== 'com_content'  && $option !== 'com_categories')) {
			return;
		}

		// Get request variables used to determine whether to apply redirection
		$view   = $app->input->get('view', '', 'cmd');
		$task   = $app->input->get('task', '', 'string');  // NOTE during this event 'task' is (controller.task), thus we use filtering 'string'
		$layout = $app->input->get('layout', '', 'cmd');

		/**
		 * Exclude 'pagebreak' outputing dialog and Joomla article / category selection from a modal e.g. from a menu item, or from an editor
		 */
		if ($layout === 'pagebreak' || $layout === 'modal') {
			return;
		}

		// Split the task into 'controller' and task
		$_ct = explode('.', $task);
		$task = $_ct[count($_ct) - 1];
		if (count($_ct) > 1) $controller = $_ct[0];

		// Get user groups of current user
		$usergroups = $user->getAuthorisedGroups();

		// Get user groups excluded from redirection
		$exclude_cats = $this->params->get('exclude_redirect_cats', array());
		$exclude_arts = $this->params->get('exclude_redirect_articles', array());

		// Get URLs excluded from redirection
		$excluded_urls = $this->params->get('excluded_redirect_urls', '');
		$excluded_urls = preg_split("/[\s]*%%[\s]*/", $excluded_urls);

		if (empty($excluded_urls[count($excluded_urls) - 1])) {
			unset($excluded_urls[count($excluded_urls) - 1]);
		}

		// Get current URL
		$uri = Uri::getInstance();


		// First check excluded urls
		foreach ($excluded_urls as $excluded_url) {
			$quoted = preg_quote($excluded_url, "#");
			if (preg_match("#$quoted#", $uri)) {
				return;
			}
		}


		// if try to access com_content you get redirected to Flexicontent items
		if ($option === 'com_content') {
			// Check if a user group is groups, that are excluded from article redirection
			if (count(array_intersect($usergroups, $exclude_arts))) return;

			// *** Specific Redirect Exclusions ***

			//--. JA jatypo (editor-xtd plugin button for text style selecting)
			if ($app->input->get('jatypo', '', 'cmd') && $layout == "edit") return;

			// Joomla 6 redirects the old Featured view to a filtered Articles list.
			if ($view === 'featured') return;
			if ($view === 'articles' && !$task && version_compare(JVERSION, '6.0', '>=')) {
				$filters = $app->input->get('filter', [], 'array');
				if (in_array($filters['featured'] ?? null, [1, '1'], true)) return;
			}

			switch ($task) {
				case 'add':
					$redirectURL = 'index.php?option=' . $this->extension . '&task=items.add&cid=0';
					break;
				case 'edit':
					$cid = $app->input->get('id', $app->input->get('cid', 0));
					$redirectURL = 'index.php?option=' . $this->extension . '&task=items.edit&cid=' . intval(is_array($cid) ? $cid[0] : $cid);
					break;
				case 'element':
					$redirectURL = 'index.php?option=' . $this->extension . '&view=itemelement&tmpl=component&object=' . $app->input->get('object', '');
					break;
				default:
					if (!$task) {
						$redirectURL = 'index.php?option=' . $this->extension . '&view=items';
					}
					break;
			}
		} elseif ($option === 'com_categories') {
			// Check if a user group is groups, that are excluded from category redirection
			if (count(array_intersect($usergroups, $exclude_cats))) return;

			// Get request variables used to determine whether to apply redirection
			$category_scope = $app->input->get('extension', '', 'cmd');

			// Apply redirection only if in com_categories is in content scope
			if ($category_scope !== 'com_content') return;

			switch ($task) {
				case 'add':
					$redirectURL = 'index.php?option=' . $this->extension . '&task=category.add&extension=' . $this->extension;
					break;
				case 'edit':
					$cid = $app->input->get('id', $app->input->get('cid', 0));
					$redirectURL = 'index.php?option=' . $this->extension . '&task=category.edit&id=' . intval(is_array($cid) ? $cid[0] : $cid);
					break;
				default:
					if (!$task) {
						$redirectURL = 'index.php?option=' . $this->extension . '&view=categories';
					}
					break;
			}
		}

		// Apply redirection
		if (!empty($redirectURL)) {
			$app->redirect($redirectURL);
		}
	}


	/**
	 * Utility Function:
	 * Force frontend specific redirestions most notably redirecting the joomla ARTICLE VIEW to the FLEXIcontent ITEM VIEW
	 * Some special cases are handled e.g. redirecting the joomla article form to FLEXIcontent item form
	 *
	 * @access public
	 * @return void
	 */
	function redirectSiteComContent()
	{
		$app    = Factory::getApplication();
		$db     = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$option = $app->input->get('option', '', 'cmd');
		$view   = $app->input->get('view', '', 'cmd');
		$task   = $app->input->get('task', '', 'cmd');


		//***
		//*** Let's Redirect/Reroute Joomla's article view & form to FLEXIcontent item view & form respectively !!
		//*** NOTE: we do not redirect / reroute Joomla's category views (blog, list, featured etc), thus site administrator can still utilize them
		//***

		$check_redirect = $option === 'com_content' && !$task && (
			$view === 'article'  ||  // a. CASE :  com_content ARTICLE VIEW
			$view === 'item'     ||  // b. CASE :  com_flexicontent ITEM VIEW / ITEM FORM link with com_content active menu item
			$view === 'form'         // c. CASE :  com_content ARTICLE FORM
		);

		if (!$check_redirect) {
			return;
		}


		//***
		//*** Get article / category IDs
		//***

		// In case of form we need to use a_id instead of id, this will also be set in HTTP Request too and \Joomla\CMS\Router\Router too
		$id = $app->input->get('id', 0, 'int');
		$id = ($view == 'form') ? $app->input->get('a_id', 0, 'int') : $id;


		// Allow new article form if so configured
		if (!$id && $view !== 'item') {
			if ($this->cparams->get('jarticle_allow_new_form', 1)) {
				return;
			}
		}

		// Get article category id, if it is not already in url
		$catid = $app->input->get('catid', 0, 'int');


		//***
		//*** First Check if within 'FLEXIcontent' category subtree
		//***

		if ($catid) {
			$db->setQuery('SELECT lft, rgt FROM #__categories WHERE id = ' . $catid);
			$cat_info = $db->loadObject();

			if ($cat_info) {
				$cat_lft = $cat_info->lft;
				$cat_rgt = $cat_info->rgt;
			} elseif ($id) {
				$db->setQuery('SELECT catid FROM #__content WHERE id = ' . $id);
				$main_catid = $db->loadResult();

				$db->setQuery('SELECT lft, rgt FROM #__categories WHERE id = ' . $main_catid);
				$cat_info = $db->loadObject();

				if ($cat_info) {
					$cat_lft = $cat_info->lft;
					$cat_rgt = $cat_info->rgt;
					$catid = $main_catid;
				} else {
					$catid = 0;
				}
			}
		}

		$in_limits = !$catid || ($cat_lft >= FLEXI_LFT_CATEGORY && $cat_rgt <= FLEXI_RGT_CATEGORY);


		// ***
		// *** Allow Joomla article view for non-bound items or for specific content types (also
		// ***

		if ($in_limits) {
			$db->setQuery('SELECT attribs'
				. ' FROM #__flexicontent_types AS ty '
				. ' JOIN #__flexicontent_items_ext AS ie ON ie.type_id = ty.id '
				. ' WHERE ie.item_id = ' . $id);
			$type_params = $db->loadResult();

			// If not found then article is not bound to a FLEXIcontent type yet
			if ($type_params) {
				$type_params = new Registry($type_params);
			}
		}

		// Allow viewing by Joomla article view, if so configured
		// CASES--  0: Reroute, 1: Allow, 2: Redirect
		$allow_jview = $view === 'item' || empty($type_params)   // NOTE case: view === 'item' (flexicontent view with com_content MENU item)
			? 0  // Force reroute
			: (int) $type_params->get('allow_jview', 0);


		// ***
		// *** Joomla article view / form allowed
		// ***

		if ($allow_jview === 1) {
			return;
		}


		// ***
		// *** Do re-routing (no page reloading)
		// ***

		elseif ($allow_jview === 0) {
			// Set new request variables
			// NOTE: we only need to set HTTP request variable that must be changed, but setting any other variables to same value will not hurt
			switch ($view) {
				case 'article':  // a. CASE :  com_content ARTICLE link that is rerouted to its corresponding flexicontent link
				case 'item':     // b. CASE :  com_flexicontent ITEM VIEW / ITEM FORM link with com_content active menu item
					$newRequest = array('option' => $this->extension, 'view' => 'item', 'Itemid' => $app->input->get('Itemid', null, 'int'), 'lang' => $app->input->get('lang', null, 'cmd'));
					break;
				case 'form':     // c. CASE :  com_content link to article edit form
					$newRequest = array('option' => $this->extension, 'view' => 'item', 'task' => 'edit', 'layout' => 'form', 'id' => $id, 'Itemid' => $app->input->get('Itemid', null, 'int'), 'lang' => $app->input->get('lang', null, 'cmd'));
					break;
				default:
					// Unknown CASE ?? unreachable ?
					return;
			}
			//$app->enqueueMessage( "Set com_flexicontent item view instead of com_content article view", 'message');

			// Set variables in the HTTP request
			foreach ($newRequest as $k => $v) {
				$app->input->set($k, $v);
			}

			// Set variables in the router too
			$app->getRouter()->setVars($newRequest, false);
		}


		// ***
		// *** Do redirection (using page reloading)
		// ***

		else  // $allow_jview === 2
		{
			if ($view === 'form') {
				$urlItem = 'index.php?option=' . $this->extension . '&view=item&id=' . $id . '&task=edit';
			} else {
				// Include the route helper files
				FLEXI_J40GE
					? require_once(JPATH_SITE . '/components/com_content/src/Helper/RouteHelper.php')
					: require_once(JPATH_SITE . '/components/com_content/helpers/route.php');
				require_once(JPATH_SITE . '/components/com_flexicontent/helpers/route.php');

				$itemslug	= $app->input->get('id', '', 'string');
				$catslug	= $app->input->get('catid', '', 'string');

				// Warning current menu item id must not be passed to the routing functions since it points to com_content, and thus it will break FC SEF URLs
				$urlItem 	= $catslug ? FlexicontentHelperRoute::getItemRoute($itemslug, $catslug) : FlexicontentHelperRoute::getItemRoute($itemslug);
				$urlItem 	= Route::_($urlItem);
			}
			//$app->enqueueMessage( "Redirected to com_flexicontent item view instead of com_content article view", 'message');

			// Do the redirection
			$app->redirect($urlItem);
		}
	}



	private static function categoryTreeCache()
	{
		return Factory::getContainer()->get(CacheControllerFactoryInterface::class)
			->createCacheController('callback', [
				'defaultgroup' => 'com_flexicontent_tree',
				'caching'      => true,
				'lifetime'     => FLEXI_CACHE_TIME,
			]);
	}

	/**
	 * Share the global tree between the system plugin and the module fallback.
	 * The configured lifetime is an upper bound. Publication dates can change
	 * the counts sooner, without a save event to invalidate the cache.
	 */
	public static function loadCategoriesTree()
	{
		if (!defined('FLEXI_CACHE') || !FLEXI_CACHE) {
			return self::getCategoriesTree();
		}

		$cache = self::categoryTreeCache();

		// Keep separate trees for different category extensions and root boundaries.
		$id = 'globalcats.v2.' . FLEXI_CAT_EXTENSION . '.' . FLEXI_LFT_CATEGORY . '.' . FLEXI_RGT_CATEGORY;
		$build = static function () {
			return self::buildCategoriesTree(true);
		};
		$entry = $cache->get($build, [], $id);

		if ($entry['nextChange'] !== null && time() >= $entry['nextChange']) {
			if (!$cache->remove($id)) {
				return self::getCategoriesTree();
			}

			$entry = $cache->get($build, [], $id);
		}

		return $entry['tree'];
	}

	/**
	 * Build a fresh tree for callers that explicitly bypass the cache.
	 */
	public static function getCategoriesTree()
	{
		return self::buildCategoriesTree(false)['tree'];
	}

	private static function buildCategoriesTree($trackSchedule)
	{
		global $globalcats;
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$ROOT_CATEGORY_ID = 1;
		$_nowDate = 'UTC_TIMESTAMP()';
		$nullDate	= $db->getNullDate();

		// Get the category tree
		$query	= 'SELECT c.id, c.parent_id, c.published, c.access, c.title, c.level, c.lft, c.rgt, c.language,'
			. '  CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END AS slug, 0 AS numitems'
			. ' FROM #__categories as c'
			. ' WHERE c.extension=' . $db->Quote(FLEXI_CAT_EXTENSION) . ' AND c.lft > ' . $db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt < ' . $db->Quote(FLEXI_RGT_CATEGORY)
			. ' ORDER BY c.parent_id, c.lft';
		$cats = $db->setQuery($query)->loadObjectList('id');

		// When caching, keep future rows in the aggregate to find the next change
		// in the same query. Only items that have started contribute to numitems.
		$started = '( i.publish_up IS NULL OR i.publish_up = ' . $db->Quote($nullDate) . ' OR i.publish_up <= ' . $_nowDate . ' )';
		$totals = 'COUNT(rel.itemid) AS numitems';
		$nextChange = null;

		if ($trackSchedule) {
			// publish_down is inclusive. Compute UTC seconds without the SQL session time zone.
			$totals = 'COUNT(CASE WHEN ' . $started . ' THEN rel.itemid END) AS numitems,'
				. ' MIN(CASE WHEN i.publish_up > ' . $_nowDate
				. " THEN TIMESTAMPDIFF(SECOND, '1970-01-01', i.publish_up)"
				. ' WHEN i.publish_down >= ' . $_nowDate
				. " THEN TIMESTAMPDIFF(SECOND, '1970-01-01', i.publish_down) + 1 END) AS next_change";
		}

		$query	= 'SELECT c.id, ' . $totals
			. ' FROM #__categories as c'
			. ' JOIN #__flexicontent_cats_item_relations AS rel ON c.id=rel.catid'
			. ' JOIN #__content AS i ON rel.itemid=i.id '
			. '  AND i.state IN (1,-5) '
			. ($trackSchedule ? '' : '  AND ' . $started)
			. '  AND ( i.publish_down IS NULL OR i.publish_down = ' . $db->Quote($nullDate) . ' OR i.publish_down >= ' . $_nowDate . ' )'
			. ' WHERE c.extension=' . $db->Quote(FLEXI_CAT_EXTENSION) . ' AND c.lft > ' . $db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt < ' . $db->Quote(FLEXI_RGT_CATEGORY)
			. ' GROUP BY c.id';
		$cat_totals = $db->setQuery($query)->loadObjectList('id');
		foreach ($cat_totals as $cat_id => $cat_total) {
			$cats[$cat_id]->numitems = $cat_total->numitems;

			if (isset($cat_total->next_change) && ($nextChange === null || $cat_total->next_change < $nextChange)) {
				$nextChange = (int) $cat_total->next_change;
			}
		}

		//establish the hierarchy of the categories
		$children = array();

		//set depth limit
		$levellimit = 30;

		foreach ($cats as $child) {
			$children[$child->parent_id][] = $child;
		}

		// Append to one list throughout the recursion instead of copying the growing tree.
		$globalcats = array();
		self::_getCatAncestors($ROOT_CATEGORY_ID, '', $globalcats, $children, true, max(0, $levellimit - 1));

		foreach ($globalcats as $cat) {
			$cat->ancestorsonlyarray = $cat->ancestors;
			$cat->ancestorsonly      = implode(',', $cat->ancestors);
			$cat->ancestors[]        = $cat->id;
			$cat->ancestorsarray     = $cat->ancestors;
			$cat->ancestors          = implode(',', $cat->ancestors);
			$cat->descendantsarray   = self::_getDescendants($cat, $totalItems);
			$cat->totalitems         = $totalItems;
			$cat->descendants        = implode(',', $cat->descendantsarray);
			$cat->language           = isset($cat->language) ? $cat->language : '';
		}

		return ['tree' => $globalcats, 'nextChange' => $nextChange];
	}



	/**
	 * Utility Function:
	 * Sorts and pads (indents) given categories according to their parent, thus creating a category tree by using recursion.
	 * The sorting of categories is done by:
	 * a. looping through all categories  v  in given children array padding all of category v with same padding
	 * b. but for every category v that has a children array, it calling itself (recursion) in order to inject the children categories just bellow category v
	 *
	 * This function is based on the joomla 1.0 treerecurse
	 *
	 * @access private
	 * @return void
	 */
	static private function _getCatAncestors($parent_id, $indent, &$list, &$children, $title, $maxlevel = 9999, $level = 0, $type = 1, $ancestors = null)
	{
		$ROOT_CATEGORY_ID = 1;
		if (!$ancestors) $ancestors = array();

		if (!empty($children[$parent_id]) && $level <= $maxlevel) {
			foreach ($children[$parent_id] as $v) {
				$id = $v->id;

				if ((!in_array($v->parent_id, $ancestors)) && $v->parent_id != $ROOT_CATEGORY_ID) {
					$ancestors[] = $v->parent_id;
				}

				// Top level category (a child of ROOT)
				if ($v->parent_id == 1) {
					$pre    = '';
					$spacer = ' . ';
				} elseif ($type) {
					$pre    = '<sup>|_</sup> ';
					$spacer = ' . ';
				} else {
					$pre    = '- ';
					$spacer = ' . ';
				}

				if ($title) {
					$txt = $v->parent_id == $ROOT_CATEGORY_ID
						? '' . $v->title
						: $pre . $v->title;
				} else {
					$txt = $v->parent_id == $ROOT_CATEGORY_ID
						? ''
						: $pre;
				}

				$pt = $v->parent_id;
				$list[$id] = $v;
				$list[$id]->treename  = "$indent$txt";
				$list[$id]->title     = $v->title;
				$list[$id]->slug      = $v->slug;
				$list[$id]->access    = $v->access;
				$list[$id]->ancestors = $ancestors;
				$list[$id]->level     = $level + 1;
				$list[$id]->children  = !empty($children[$id]) ? count($children[$id]) : 0;
				$list[$id]->childrenarray = !empty($children[$id]) ? $children[$id] : null;

				$parent_id = $id;
				self::_getCatAncestors(
					$parent_id,
					$indent . $spacer,
					$list,
					$children,
					$title,
					$maxlevel,
					$level + 1,
					$type,
					$ancestors
				);
			}
		}
	}



	/**
	 * Utility Function:
	 * Collect descendant IDs and their active item counts in the same traversal.
	 *
	 * @access private
	 * @return array
	 */
	static private function _getDescendants($cat, &$totalItems)
	{
		$totalItems = 0;
		$descendants = array();
		$stack = array();
		$stack[] = $cat;

		while (count($stack)) {
			$v = array_pop($stack);
			$descendants[] = $v->id;
			$totalItems += $v->numitems;

			if (empty($v->childrenarray)) {
				continue;
			}
			foreach (array_reverse($v->childrenarray) as $child) {
				$stack[] = $child;
			}
		}

		return $descendants;
	}



	/**
	 * Utility Function:
	 * to detect if configuration of flexicontent component was saved
	 * and perform some needed operations like cleaning cached data,
	 * this is useful for non-FLEXIcontent views where such code can be directly executed
	 *
	 * @access public
	 * @return void
	 */
	function trackSaveConf()
	{
		$app     = Factory::getApplication();
		$session = Factory::getApplication()->getSession();

		$option    = $app->input->get('option', '', 'cmd');
		$component = $app->input->get('component', '', 'cmd');
		$task      = $app->input->get('task', '', 'cmd');

		if (
			$option == 'com_config' && $component == $this->extension &&
			($task == 'apply' || $task == 'save' || $task == 'component.apply' || $task == 'component.save' || $task == 'config.save.component.apply' || $task == 'config.save.component.save')
		) {
			// Indicate that next page load will clean categories cache so that cache configuration will be recalculated
			// (we will not do this at this step, because new component configuration has not been saved yet)
			$session->set('clear_cats_cache', 1, 'flexicontent');
		}
	}


	function handleSerialized()
	{
		//echo "<pre>"; print_r($_POST); exit;
		//echo "<pre>"; print_r($_REQUEST); exit;
		//echo count($_REQUEST, COUNT_RECURSIVE); exit;

		// Workaround for max_input_vars limitation (PHP 5.3.9+)
		if (!empty($_POST['fcdata_serialized'])) {
			$app     = Factory::getApplication();

			//parse_str($_POST['fcdata_serialized'], $form_data);  // Combined with "jQuery.serialize()", but cannot be used to overcome 'max_input_vars'

			$total_vars = null;
			$form_data = $this->parse_json_decode($_POST['fcdata_serialized'], $total_vars);

			//echo "<pre>"; print_r( $this->array_diff_recursive($form_data_e, $form_data) );  echo "</pre>"; exit;

			foreach ($form_data as $n => $v) {
				$_POST[$n] = $v;
				$_REQUEST[$n] = $v;
				$app->input->post->set($n, $v);
				$app->input->set($n, $v);
			}

			/*foreach($_GET as $var => $val) {
				if ( !isset($_POST[$var]) ) Factory::getApplication()->enqueueMessage( "GET variable: ".$var . " is not set in the POST ARRAY", 'message');
			}*/

			if (JDEBUG) Factory::getApplication()->enqueueMessage(
				"Form data were serialized, " .
					'<b class="label">PHP max_input_vars</b> <span class="badge bg-info badge-info">' . ini_get('max_input_vars') . '</span> ' .
					'<b class="label">Estimated / Actual FORM variables</b>' .
					'<span class="badge bg-warning badge-warning">' . $_POST['fcdata_serialized_count'] . '</span> / <span class="badge">' . $total_vars . '</span> ',
				'message'
			);
		}
	}



	/**
	 * After component has created its output, this is good place to make global replacements
	 *
	 * @access public
	 * @return boolean
	 */
	public function onAfterRender()
	{
		$this->set_cache_control();  // Avoid expiration messages by the browser when browser's back/forward buttons are clicked

		$app     = Factory::getApplication();
		$session = Factory::getApplication()->getSession();
		$format  = $app->input->getCmd('format', 'html');

		if ($app->isClient('site') && $format === 'html') {
			// Count an item or category hit if appropriate
			$this->countHit();

			if ($this->params->get('body_classes', 1)) {
				$start_microtime = microtime(true);
				$this->addBodyClasses($app, $app->input->getCmd('view'));
				$body_css_time = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}
		}

		/**
		 * Sign phpThumb URLs that were not built via flexicontent_images::phpThumbURL() (custom templates, module
		 * layouts, content), so that they keep working while phpThumb.php refuses unsigned URLs (high security mode)
		 */
		if ($app->isClient('site') && ComponentHelper::getParams('com_flexicontent')->get('phpthumb_sign_legacy_urls', 1)) {
			$this->signLegacyPhpThumbURLs($app);
		}

		// If this is reached we now that the code for setting screen cookie has been added
		if ($session->get('screenSizeCookieToBeAdded', 0, 'flexicontent')) {
			$session->set('screenSizeCookieTried', 1, 'flexicontent');
			$session->set('screenSizeCookieToBeAdded', 0, 'flexicontent');
		}

		// Add performance message at document's end
		global $fc_performance_msg;

		if ($fc_performance_msg && $format === 'html') {
			$html = $app->getBody();

			$_replace_ = strpos($html, '<!-- fc_perf -->') ? '<!-- fc_perf -->' : '</body>';

			$html = str_replace(
				$_replace_,
				'<div id="fc_perf_box" class="fc-mssg fc-info">' .
					(!empty($body_css_time) ? sprintf('<div class="fc-perf-plugin-time">** [Flexisystem PLG: Adding css classes to BODY: %.3f s]</div>', $body_css_time / 1000000) : '') .
					$fc_performance_msg .
					'</div>' . "\n" . $_replace_,
				$html
			);

			$app->setBody($html);
		}

		return true;
	}


	/**
	 * Keep template selectors available without rewriting unrelated HTML pages.
	 */
	private function addBodyClasses($app, $view)
	{
		$css = array();

		if ($view === 'item') {
			if ($id = $app->input->get('id', 0, 'int'))            $css[] = "item-id-" . $id;  // Item's id
			if ($cid = $app->input->get('cid', 0, 'int'))          $css[] = "item-catid-" . $cid;  // Item's category id
			if ($id) {
				$type = $app->input->getCmd('option') === 'com_flexicontent'
					? $app->get('flexicontent.body_type')
					: null;

				// A template override or a version preview may not supply the current item's type.
				if (!$type || $type->item_id !== (int) $id) {
					$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
					$query 	= 'SELECT t.id, t.alias'
						. ' FROM #__flexicontent_items_ext AS e'
						. ' JOIN #__flexicontent_types AS t ON e.type_id = t.id'
						. ' WHERE e.item_id=' . (int) $id;
					$type = $db->setQuery($query)->loadObject();
				}
				if ($type) {
					$css[] = "type-id-" . $type->id;        // Type's id
					$css[] = "type-alias-" . $type->alias;  // Type's alias
				}
			}
		} elseif ($view === 'category') {
			// Category id
			if ($cid = $app->input->get('cid', 0, 'int')) {
				$cid = is_array($cid) ? (int) reset($cid) : (int) $cid;

				if ($cid) {
					$css[] = 'catid-' . $cid;
				}
			} elseif ($cids = $app->input->get('cids', array(), 'array')) {
				$catids = !is_array($cids)
					? preg_split("/[\s]*,[\s]*/", $cids)
					: $cids;
				$catids = ArrayHelper::toInteger($catids);

				$css[] = 'mcats-' . implode(' mcats-', $catids);
			}

			if ($authorid = $app->input->get('authorid', 0, 'int'))  $css[] = "authorid-" . $authorid; // Author id
			if ($tagid = $app->input->get('tagid', 0, 'int'))        $css[] = "tagid-" . $tagid;  // Tag id
			if ($layout = $app->input->get('layout', '', 'cmd'))     $css[] = "cat-layout-" . $layout;   // Category 'layout': tags, favs, author, myitems, mcats
		}

		if (!$css) {
			return;
		}

		$html = $app->getBody();
		$html = preg_replace('#<body([^>]*)class="#', '<body\1class="' . implode(' ', $css) . ' ', $html, 1);
		$app->setBody($html);
	}


	/**
	 * Add the signature to unsigned phpThumb URLs of the rendered page when phpThumb high security mode is on
	 *
	 * @param   \Joomla\CMS\Application\CMSApplication  $app
	 * @return  void
	 */
	private function signLegacyPhpThumbURLs($app)
	{
		$body = $app->getBody();

		if (!is_string($body) || strpos($body, 'phpThumb.php?') === false) {
			return;
		}

		require_once(JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.helper.php');

		// Only needed when unsigned URLs are refused, otherwise the (unsigned) URLs work as they are
		if (!flexicontent_images::phpThumbEnforced()) {
			return;
		}

		$signed = flexicontent_images::phpThumbSignHtml($body);

		if ($signed !== $body) {
			$app->setBody($signed);
		}
	}


	/** Omit the Reviews menu item before Joomla renders any administrator menu. */
	public function onPreprocessMenuItems(\Joomla\Event\EventInterface $event)
	{
		if ($event->getArgument('context') !== 'com_menus.administrator.module') return;

		foreach ($event->getArgument('subject', array()) as $entry)
		{
			$link = (string) ($entry->link ?? '');
			if (strpos($link, 'com_flexicontent') === false || strpos($link, 'review') === false) continue;

			parse_str((string) parse_url(html_entity_decode($link), PHP_URL_QUERY), $query);
			if (($query['option'] ?? '') !== 'com_flexicontent'
				|| !in_array($query['view'] ?? '', array('reviews', 'review'), true)) continue;

			require_once JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.fields.php';
			require_once JPATH_SITE . '/components/com_flexicontent/helpers/permission.php';
			if (!FlexicontentFields::optionalCoreFields()['reviews'] || !FlexicontentHelperPerm::getPerm()->CanReviews)
			{
				$entry->getParams()->set('menu_show', 0);
			}
		}
	}


	/**
	 * Before header HTML is created but after modules and component HTML has been created, this is a good place to call any code that needs to add CSS/JS files
	 *
	 * @access public
	 * @return boolean
	 */
	public function onBeforeCompileHead()
	{
		$app = Factory::getApplication();
		$format = $app->input->get('format', 'html', 'cmd');

		if ($format === 'html' && ($app->isClient('site') || $app->isClient('administrator'))
			&& $this->cparams->get('expiration_notifications', 0))
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/expirymail.php';
			try
			{
				$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)
					->createCacheController('callback', ['defaultgroup' => 'com_flexicontent_expiry', 'lifetime' => 15, 'caching' => true]);
				$cache->get([FlexicontentExpiryMail::class, 'dispatch'], [$this->cparams], 'expiry');
			}
			catch (\Throwable $e)
			{
				Log::add($e->getMessage(), Log::WARNING, 'com_flexicontent.expiry');
			}
		}

		if (defined('FLEXI_NO_SITE_ASSETS')) return;

		// A module can opt back into the stylesheet in the head or in its own HTML.
		// Updating these variables must not consume a pending core LESS rebuild.
		if ($format === 'html' && ($app->isClient('site') || $app->isClient('administrator')))
		{
			$document = $app->getDocument();
			$assets = $document && method_exists($document, 'getWebAssetManager') ? $document->getWebAssetManager() : null;
			if ($assets && (
				$app->isClient('administrator') || !$this->cparams->get('disablecss', 0)
				|| ($assets->assetExists('style', 'flexicontent.core') && $assets->isAssetActive('style', 'flexicontent.core'))
				|| (class_exists('flexicontent_html', false)
					&& isset(flexicontent_html::$inline_links[Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontent.css']))
			))
			{
				$sizes = array();
				foreach (array('form', 'ctrls', 'filts', 'fcman') as $prefix)
				{
					$key = $prefix . '-inp-height';
					$value = $this->cparams->get($key);
					if (is_numeric($value))
					{
						$sizes[] = '--' . $key . ':' . max(20, min(80, (int) $value)) . 'px';
					}
				}
				if ($sizes)
				{
					$selector = $app->input->getCmd('option') === 'com_flexicontent'
						? 'html:root'
						: '.fcfilter_form_outer, .fc_filter_box, .mod_flexifilter_wrap';
					$assets->addInlineStyle($selector . '{' . implode(';', $sizes) . '}');
				}
			}
		}

		if (!$app->isClient('administrator') || !$app->getIdentity()->id || $format !== 'html') {
			return;
		}

		require_once(JPATH_SITE . '/components/com_flexicontent/helpers/permission.php');
		$perms = FlexicontentHelperPerm::getPerm();

		$wa = $app->getDocument() !== null ? $app->getDocument()->getWebAssetManager() : null;
		if ($wa !== null) {
			$wa->addInlineScript("
			document.addEventListener('DOMContentLoaded', function(){
				" . (!$perms->CanCats    ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=categories"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanTypes   ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=types"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanFields  ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=fields"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanTags    ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=tags"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanTemplates ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=templates"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanAuthors ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=users"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanGroups  ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=groups"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanFiles   ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=filemanager"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanImport  ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=import"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanStats   ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_flexicontent&view=stats"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
				" . (!$perms->CanConfig  ? 'document.querySelectorAll(\'#menu a[href="index.php?option=com_config&view=component&component=com_flexicontent"]\').forEach(function(element) { element.parentNode.remove(); });' : '') . "
			});
			");
		}
	}


	public function set_cache_control()
	{
		$app = Factory::getApplication();

		$option = $app->input->get('option', '', 'cmd');
		$browser_cachable = $app->input->get('browser_cachable', null);

		if ($option == $this->extension && $browser_cachable !== null) {
			// Use 1/4 of Joomla cache time for the browser caching
			$cachetime = (int) Factory::getApplication()->getConfig()->get('cachetime', 15);
			$cachetime = $cachetime > 60 ? 60 : ($cachetime < 15 ? 15 : $cachetime);
			$cachetime = $cachetime * 60;

			// Try to avoid browser warning message "Page has expired or similar"
			// This should turning off the 'must-revalidate' directive in the 'Cache-Control' header
			$app->allowCache($browser_cachable ? true : false);
			$app->setHeader('Pragma', $browser_cachable ? '' : 'no-cache');

			// CONTROL INTERMEDIARY CACHES (PROXY, ETC)
			// 1:  public content (unlogged user),   2:  private content (logged user)
			// BUT WE FORCE 'private' to avoid problems with 3rd party plugins and modules, that do cookie-based per visitor content for guests (unlogged users)
			$cacheControl  = 'private';  // $browser_cachable == 1 ? 'public' : 'private';

			// SET MAX-AGE, to allow modern browsers to cache the page, despite expires header in the past
			$cacheControl .= ', max-age=300';
			$app->setHeader('Cache-Control', $cacheControl);

			// Make sure no legacy proxies any caching !
			$app->setHeader('Expires', 'Fri, 01 Jan 1990 00:00:00 GMT');
		}
	}


	/**
	 * Utility function to detect client's screen resolution, and set it into the session
	 *
	 * @return 	void
	 * @since 1.5
	 */
	function detectClientResolution()
	{
		$app      = Factory::getApplication();
		$session  = Factory::getApplication()->getSession();
		$debug_mobile = $this->cparams->get('debug_mobile');

		// Get session variables
		$fc_screen_resolution  = $session->get('fc_screen_resolution', null, 'flexicontent');
		if ($fc_screen_resolution !== null) return;


		// Screen resolution is known after second reload or when user revisits our website

		if (isset($_COOKIE["fc_screen_resolution"]) && is_string($_COOKIE["fc_screen_resolution"])
			&& preg_match('/^[0-9]{1,6}x[0-9]{1,6}$/D', $_COOKIE["fc_screen_resolution"])) {
			$fc_screen_resolution = $_COOKIE["fc_screen_resolution"];
			list($fc_screen_width, $fc_screen_height) = explode("x", $fc_screen_resolution);
			$session->set('fc_screen_resolution', $fc_screen_resolution, 'flexicontent');
			$session->set('fc_screen_width', $fc_screen_width, 'flexicontent');
			$session->set('fc_screen_height', $fc_screen_height, 'flexicontent');
			if ($debug_mobile) {
				$msg = "FC DEBUG_MOBILE: Detected resolution: " . $fc_screen_width . "x" . $fc_screen_height;
				$app->enqueueMessage($msg, 'message');
			}
			return;
		}

		// Calculate "low screen resolution" if needed

		else if ($session->has('screenSizeCookieTried', 'flexicontent')) {
			$session->set('fc_screen_resolution', false, 'flexicontent');
			$session->set('fc_screen_width', 0, 'flexicontent');
			$session->set('fc_screen_height', 0, 'flexicontent');
			if ($debug_mobile) {
				$app->enqueueMessage("FC DEBUG_MOBILE: Detecting resolution failed, session variable 'fc_screen_resolution' was set to false", 'message');
			}
		}

		// Add JS code to detect Screen Size if not within limits (this will be known to us on next reload)

		else {
			if ($debug_mobile) {
				$app->enqueueMessage("FC DEBUG_MOBILE: Added JS code to detect and set screen resolution cookie", 'message');
			}
			$this->setScreenSizeCookie();
			$session->set('screenSizeCookieToBeAdded', 1, 'flexicontent');
		}
	}


	/**
	 * Utility function:
	 * Adds JS code for detecting screen resolution and setting appropriate browser cookie
	 *
	 * @return 	void
	 * @since 1.5
	 */
	function setScreenSizeCookie()
	{
		static $screenSizeCookieAdded = false;
		if ($screenSizeCookieAdded) return;

		$debug_mobile = $this->cparams->get('debug_mobile');

		$document = Factory::getApplication()->getDocument();
		$js = '
			function fc_getScreenWidth()
			{
				xWidth = null;
				if(window.screen != null)
					xWidth = window.screen.availWidth;

				if(window.innerWidth != null)
					xWidth = window.innerWidth;

				if(document.body != null)
					xWidth = document.body.clientWidth;

				return xWidth;
			}
			function fc_getScreenHeight() {
				xHeight = null;
				if(window.screen != null)
					xHeight = window.screen.availHeight;

				if(window.innerHeight != null)
					xHeight =   window.innerHeight;

				if(document.body != null)
					xHeight = document.body.clientHeight;

				return xHeight;
			}

			function fc_setCookie(cookieName, cookieValue, nDays, samesite="lax") {
				var today = new Date();
				var expire = new Date();
				var path = "' . Uri::base(true) . '";
				if (nDays==null || nDays<0) nDays=0;
				if (nDays) {
					expire.setTime(today.getTime() + 3600000*24*nDays);
					document.cookie = cookieName+"="+escape(cookieValue) + ";samesite=" + samesite + ";path=" + path + ";expires=" + expire.toGMTString();
				} else {
					document.cookie = cookieName+"="+escape(cookieValue) + ";samesite=" + samesite + ";path=" + path;
				}
				//alert(cookieName+"="+escape(cookieValue) + ";path=" + path);
			}

			fc_screen_width  = fc_getScreenWidth();
			fc_screen_height = fc_getScreenHeight();
			var fc_screen_resolution = "" + fc_screen_width + "x" + fc_screen_height;
			fc_setCookie("fc_screen_resolution", fc_screen_resolution, 0);

			' . /*($debug_mobile ? 'alert("Detected screen resolution: " + fc_screen_resolution + " this info will be used on next load");' : '') .*/ '
			' . /*'window.location="'.$_SERVER["REQUEST_URI"].'"; ' .*/ '
		';
		if ($document !== null) {
			$document->getWebAssetManager()->addInlineScript($js);
		}
		$screenSizeCookieAdded = true;
	}


	/**
	 * Utility function:
	 * Checks-IN DB table records when some conditions (e.g. time) are applicable
	 *
	 * @return 	void
	 * @since 1.5
	 */
	function checkinRecords()
	{
		$limit_checkout_hours   = $this->params->get('limit_checkout_hours', 1);
		$checkin_on_session_end = $this->params->get('checkin_on_session_end', 1);
		if (!$limit_checkout_hours && !$checkin_on_session_end) return true;

		// Get last execution time from cache
		$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)
			->createCacheController('callback', ['defaultgroup' => 'plg_' . $this->_name . '_' . __FUNCTION__]);
		$cache->setCaching(1);      // Force cache ON
		$cache->setLifeTime(3600);  // Set expire time (default is 1 hour)
		$last_check_time = $cache->get(array($this, '_getLastCheckTime'), array(__FUNCTION__));

		// Execute every 15 minutes
		$elapsed_time = time() - $last_check_time;  //Factory::getApplication()->enqueueMessage('plg_'.$this->_name.'::'.__FUNCTION__.'() elapsed_time: ' . $elapsed_time . '<br/>');
		if ($elapsed_time < 15 * 60) return;  //Factory::getApplication()->enqueueMessage('EXECUTING: '.'plg_'.$this->_name.'::'.__FUNCTION__.'()<br/>');

		// Clear cache and call method again to restart the counter
		$cache->clean('plg_' . $this->_name . '_' . __FUNCTION__);
		$last_check_time = $cache->get(array($this, '_getLastCheckTime'), array(__FUNCTION__));

		$db  = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// Read all seven tables in one round trip. IDs are only unique within their own table.
		$tables = ['content', 'categories', 'modules', 'menu', 'flexicontent_files', 'flexicontent_fields', 'flexicontent_types'];
		$queries = [];
		foreach ($tables as $index => $table) {
			$queries[] = 'SELECT ' . $index . ' AS table_id, id, checked_out, checked_out_time'
				. ' FROM #__' . $table . ' WHERE checked_out > 0';
		}
		$records = $db->setQuery(implode(' UNION ALL ', $queries))->loadObjectList();
		if (!$records) return;

		if ($checkin_on_session_end) {
			$logged = array_flip($db->setQuery('SELECT DISTINCT userid FROM #__session WHERE guest=0')->loadColumn());
		}

		$cutoff = time() - $this->params->get('max_checkout_hours', 24) * 3600;
		$checkins = [];
		foreach ($records as $record) {
			$expired = $checkin_on_session_end && !isset($logged[$record->checked_out]);
			if (!$expired && $limit_checkout_hours) {
				$expired = Factory::getDate($record->checked_out_time ?? 'now')->toUnix() <= $cutoff;
			}
			if (!$expired) continue;

			// The editor may have changed, or renewed this checkout, since the SELECT.
			// Compare as text so MySQL strict mode also accepts legacy zero dates.
			$timestamp = $record->checked_out_time === null
				? 'checked_out_time IS NULL'
				: 'CAST(checked_out_time AS CHAR) = ' . $db->quote($record->checked_out_time);
			$checkins[$record->table_id][] = '(id = ' . (int) $record->id
				. ' AND checked_out = ' . (int) $record->checked_out . ' AND ' . $timestamp . ')';
		}

		foreach ($checkins as $index => $conditions) {
			// Bound the size of each UPDATE when a large number of checkouts expire together.
			foreach (array_chunk($conditions, 100) as $batch) {
				$db->setQuery('UPDATE #__' . $tables[$index] . ' SET checked_out = 0 WHERE ' . implode(' OR ', $batch))->execute();
			}
		}
	}


	private $pageCacheVersion;


	/**
	 * Joomla uses the same key to read a page and to store it after rendering. A request
	 * already rendering at the time of a change can only write to the previous version.
	 */
	public function onPageCacheGetKey()
	{
		return $this->pageCacheVersion;
	}


	/**
	 * Check publication boundaries before Joomla serves a cached page. Saves and
	 * automatic archiving also enter here, without waiting for the next check.
	 */
	function handleScheduledItems($changed = false)
	{
		$app = Factory::getApplication();
		if (!$changed && !$app->isClient('site')) return;
		if (!$app->get('caching') && !PluginHelper::isEnabled('system', 'cache')) return;

		// One timer for all languages, clients and devices. Its lifetime is independent
		// of page expiry and within Memcached's limit for relative expiration times.
		$group = 'plg_' . $this->_name . '_' . __FUNCTION__;
		$timer = Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('output', [
			'defaultgroup' => $group, 'caching' => true, 'language' => '*', 'lifetime' => 30 * 24 * 60,
			// Do not derive the timer key from client-specific paths to configuration.php.
			'application' => md5($app->get('db') . ':' . $app->get('dbprefix'))
		]);
		$platform = $app->get('cache_platformprefix');
		if ($platform) $app->set('cache_platformprefix', false);

		try {
			$state = $timer->get('last_check');
			$this->pageCacheVersion = $state[2] ?? null;
			$now = time();
			if (!$changed && $this->pageCacheVersion && $now >= $state[0] && $now - $state[0] < 300) return;

			// A competing check can wait. A save must publish a fresh key and a
			// pending retry even if the current check outlasts the lock wait.
			$checkGroup = $group . '_checks';
			$lock = $timer->lock('writer', $group . '_lock', 60);
			if (!$lock->locked && !$changed) return;

			try {
				// Saves cancel all active checks, even while the timer is being replaced.
				// Give each check its own key so concurrent readers cannot cancel each other.
				if (!$changed) {
					$checkId = bin2hex(random_bytes(12));
					// If the check cannot be protected, refresh conservatively.
					if (!$timer->store(true, $checkId, $checkGroup)) $changed = true;
				}

				$state = $timer->get('last_check');
				$now = time();
				list($last, $again, $version) = (is_array($state) ? $state : []) + [0, true, null];
				// A timer that disappeared while we waited may be halfway through a save.
				if (!$version && $this->pageCacheVersion) $changed = true;
				$this->pageCacheVersion = $version;
				if (!$changed && $version && $now >= $last && $now - $last < 300) return;

				// A missing timer may also mean a failed write or a lost retry. Rebuild
				// once, even if the original change is older than the page lifetime.
				if (!$version || $last > $now) {
					$again = true;
				} elseif (!$changed) {
					$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
					$from = $db->quote(Factory::getDate($last)->toSql());
					$to   = $db->quote(Factory::getDate($now)->toSql());
					$window = '((publish_up > ' . $from . ' AND publish_up <= ' . $to . ')'
						. ' OR (publish_down >= ' . $from . ' AND publish_down < ' . $to . '))';

					$changed = $db->setQuery('SELECT id FROM #__content WHERE ' . $window, 0, 1)->loadResult()
						|| $db->setQuery('SELECT id FROM #__modules WHERE client_id = 0 AND published = 1 AND ' . $window, 0, 1)->loadResult();
				}

				// Repeat once for in-flight module and view writes. A failed pass
				// stays pending until every group has been cleared successfully.
				if ($changed || $again) {
					$this->pageCacheVersion = bin2hex(random_bytes(12));
					$cleared = $this->_clearStoredPages();
					$again = $changed || !$cleared;
				}

				$store = function ($again) use ($timer, $group, $app, $now, $changed, $checkGroup, $version) {
					// Joomla's Memcached driver appends an index entry even on overwrite.
					$ready = $app->get('cache_handler') !== 'memcached' || $timer->clean($group);
					$next = [$now, $again, $this->pageCacheVersion];
					$stored = $ready && $timer->store($next, 'last_check');

					// Cancel checks after publishing the new key. A check registering
					// between cancellation and publication could restore the old key.
					if ($changed) $timer->clean($checkGroup);
					if (!$stored) return false;

					// Another writer may already have published a fresh key with a retry.
					$current = $timer->get('last_check');
					return $current === $next || (!empty($current[1]) && !empty($current[2]) && $current[2] !== $version);
				};

				// Check both sides of the write. A save during either the queries or
				// the write must leave a fresh page key and a pending follow-up.
				if ($changed || (($timer->get('last_check')[2] ?? null) === $version
					&& $timer->get($checkId, $checkGroup))) {
					if ($store($again) && ($changed || $timer->get($checkId, $checkGroup))) return;
				}

				$this->pageCacheVersion = bin2hex(random_bytes(12));
				if (!$store(true)) $timer->remove('last_check');
			} finally {
				if ($lock->locked) $timer->unlock('writer', $group . '_lock');
				if (isset($checkId)) $timer->remove($checkId, $checkGroup);
			}
		} catch (\Joomla\CMS\Cache\Exception\CacheExceptionInterface $e) {
			// An exception must not turn a failed write into a successful check.
			// A missing timer forces recovery as soon as storage is available.
			if ($changed && !isset($cleared)) $this->_clearStoredPages();
			try {
				$timer->remove('last_check');
			} catch (\Joomla\CMS\Cache\Exception\CacheExceptionInterface $unavailable) {
				// Storage is still unavailable. Leave the previous check time intact.
			}
		} finally {
			if ($platform) $app->set('cache_platformprefix', $platform);
		}
	}


	/**
	 * Clear the page last so it cannot be rebuilt from stale module or view data.
	 * A failure in one group must not prevent clearing the remaining groups.
	 */
	private function _clearStoredPages()
	{
		$db      = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$modules = $db->setQuery('SELECT DISTINCT module FROM #__modules WHERE client_id = 0')->loadColumn();
		$cache   = Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('callback');
		$cleared = true;

		foreach (array_merge($modules, array('com_modules', 'com_flexicontent_items', 'com_flexicontent_filters', 'com_flexicontent', 'com_content', 'page')) as $group) {
			try {
				if (!$cache->clean($group)) $cleared = false;
			} catch (\Joomla\CMS\Cache\Exception\CacheExceptionInterface $e) {
				$cleared = false;
			}
		}

		return $cleared;
	}


	/**
	 * Utility function:
	 * Changes state of items, e.g archives content items when some conditions (e.g. time) are applicable
	 *
	 * @return 	void
	 * @since 1.5
	 */
	function handleExpiredItems()
	{
		$archive_on_publish_down = $this->params->get('archive_on_publish_down', 0);
		if (!$archive_on_publish_down) return true;

		// Get last execution time from cache
		$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)
			->createCacheController('callback', ['defaultgroup' => 'plg_' . $this->_name . '_' . __FUNCTION__]);
		$cache->setCaching(1);      // Force cache ON
		$cache->setLifeTime(3600);  // Set expire time (default is 1 hour)
		$last_check_time = $cache->get(array($this, '_getLastCheckTime'), array(__FUNCTION__));

		// Execute every 15 minutes
		$elapsed_time = time() - $last_check_time;  //Factory::getApplication()->enqueueMessage('plg_'.$this->_name.'::'.__FUNCTION__.'() elapsed_time: ' . $elapsed_time . '<br/>');
		if ($elapsed_time < 15 * 60) return;  //Factory::getApplication()->enqueueMessage('EXECUTING: '.'plg_'.$this->_name.'::'.__FUNCTION__.'()<br/>');

		// Clear cache and call method again to restart the counter
		$cache->clean('plg_' . $this->_name . '_' . __FUNCTION__);
		$last_check_time = $cache->get(array($this, '_getLastCheckTime'), array(__FUNCTION__));

		$db  = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$app = Factory::getApplication();

		// Get current seconds
		$date = Factory::getDate('now');
		$tz	= new DateTimeZone(Factory::getApplication()->getConfig()->get('offset'));
		$date->setTimezone($tz);
		$current_time_secs = $date->toUnix();
		//echo $date->toFormat()." <br>";

		$clear_publish_down_date = $this->params->get('clear_publish_down_date', 1);
		$new_state = $archive_on_publish_down == 1 ? 2 : 0;

		// Keep the date range searchable. Compare legacy zero dates as text for MySQL NO_ZERO_DATE.
		$expired = ' WHERE publish_down <= UTC_TIMESTAMP() AND CAST(publish_down AS CHAR) <> ' . $db->quote($db->getNullDate());

		// Published items only: an archived item is public, a trashed, unpublished, draft or pending one must not become it
		$expired .= ' AND state IN (1, -5)';
		$update = ' SET state = ' . $new_state . ($clear_publish_down_date ? ', publish_down = NULL' : '') . $expired;

		$db->setQuery('UPDATE #__content' . $update)->execute();
		$changed = $db->getAffectedRows();
		$db->setQuery('UPDATE #__flexicontent_items_tmp' . $update)->execute();

		if ($changed) $this->handleScheduledItems(true);
	}



	/**
	 * Utility function:
	 * (Auto) Transfer files to external servers
	 *
	 * @return 	void
	 * @since 1.5
	 */
	function handleFileTranfers()
	{
		// A disabled function is undefined in PHP 8, calling it would break the page.
		if (!is_callable('shell_exec') || stripos(ini_get('disable_functions'), 'shell_exec') !== false
			|| !is_callable('escapeshellarg') || !is_callable('is_executable')) {
			return;
		}

		// All languages share the same file queue and must share its timer too.
		$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)
			->createCacheController('output', [
				'defaultgroup' => 'plg_' . $this->_name . '_' . __FUNCTION__,
				'language' => '*',
			]);
		$cache->setCaching(1);
		$cache->setLifeTime(3600);
		$last = $cache->get('last_check');
		if ($last === false) {
			$cache->store(time(), 'last_check');
			return;
		}
		if (time() - $last < 60) return;

		// Match the worker's first query. Negative field IDs are already in progress.
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		try {
			$pending = $db->setQuery('SELECT 1 FROM #__flexicontent_files WHERE estorage_fieldid > 0', 0, 1)->loadResult();
		} catch (\RuntimeException $e) {
			$cache->store(time(), 'last_check');
			$this->logFileTransfer('eStorage could not check the transfer queue: ' . $e->getMessage(), Log::ERROR);
			return;
		}
		if (!$pending) {
			$cache->store(time(), 'last_check');
			return;
		}

		// Site and administrator requests can see the same pending work. Never wait for another transfer.
		$lock = $db->quote('fc_estorage_' . md5(Factory::getApplication()->get('db') . ':' . $db->getPrefix()));
		try {
			$acquired = $db->setQuery('SELECT GET_LOCK(' . $lock . ', 0)')->loadResult();
		} catch (\RuntimeException $e) {
			$acquired = null;
		}
		if ((string) $acquired === '0') {
			// A long transfer is still running. Defer the next queue and lock check.
			$cache->store(time(), 'last_check');
			return;
		}

		try {
			// A busy request can refresh last_check before the lock holder gets here.
			// Check the last launch attempt separately so that the lock holder can still run.
			$now = time();
			if ($now - (int) $cache->get('last_launch') < 60) return;
			$cache->store($now, 'last_launch');
			$cache->store($now, 'last_check');

			if (!$acquired) {
				// Some hosts restrict named locks. Keep the existing timer and transfer behaviour.
				$this->logFileTransfer('eStorage database lock unavailable. Using the 60-second timer only.', Log::WARNING);
			}

			// PHP_BINDIR may hold several versions and its plain 'php' may be an older one than the site's,
			// so try the CLI named after the site's version first, and check the version of every candidate
			$bin      = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
			$ext      = DIRECTORY_SEPARATOR === '\\' ? '.exe' : '';
			$matching = $bin . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . $ext;
			$minimum  = defined('JOOMLA_MINIMUM_PHP') ? JOOMLA_MINIMUM_PHP : '8.1.0';

			$output = 'eStorage skipped. No PHP CLI meeting the minimum version ' . $minimum . ' was found.';

			foreach ([$matching, $bin . $ext, 'php'] as $candidate) {
				if ($candidate !== 'php' && !@is_executable($candidate)) {
					continue;
				}

				$php     = escapeshellarg($candidate);
				$version = trim((string) shell_exec($php . ' -n -r ' . escapeshellarg('echo PHP_VERSION;') . ' 2>&1'));

				// Not anchored at the end, some builds add a suffix to the version
				if (!preg_match('/^\d+\.\d+\.\d+/', $version) || version_compare($version, $minimum, '<')) {
					continue;
				}

				$output = shell_exec($php . ' ' . escapeshellarg(JPATH_ROOT . '/components/com_flexicontent/tasks/estorage.php') . ' 2>&1');
				break;
			}

			if ($output) {
				$this->logFileTransfer($output, Log::INFO);
			}
		} finally {
			if ($acquired) {
				try {
					$db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->loadResult();
				} catch (\RuntimeException $e) {
					$this->logFileTransfer('eStorage could not release the database lock: ' . $e->getMessage(), Log::WARNING);
				}
			}
		}
	}


	private function logFileTransfer($message, $priority)
	{
		Log::addLogger(
			['text_file' => 'cron_estorage.php', 'text_entry_format' => '{DATE} {TIME} {PRIORITY} {MESSAGE}'],
			Log::ALL,
			['com_flexicontent.estorage']
		);
		Log::add($message, $priority, 'com_flexicontent.estorage');
	}


	/* Increment item / category hits counters, according to configuration */
	function countHit()
	{
		$app    = Factory::getApplication();
		$option = $app->input->get('option', '', 'cmd');
		$view   = $app->input->get('view', '', 'cmd');

		// Article tracking is independent of field visibility and of category hits.
		if ((($option === $this->extension && $view === 'item') || ($option === 'com_content' && $view === 'article'))
			&& !ComponentHelper::getParams('com_content')->get('record_hits', 1))
		{
			return;
		}

		if ($option == $this->extension && $view == 'item') {
			$item_id = $app->input->get('id', 0, 'int');
			if ($item_id && $this->count_new_hit($item_id)) {
				$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$db->setQuery('UPDATE #__content SET hits=hits+1 WHERE id = ' . $item_id);
				$db->execute();
				$db->setQuery('UPDATE #__flexicontent_items_tmp SET hits=hits+1 WHERE id = ' . $item_id);
				$db->execute();
			}
		} else if ($option == 'com_content' && $view == 'article') {
			// Mirror the total already updated by com_content.
			$item_id = $app->input->get('id', 0, 'int');
			if ($item_id) {
				$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$db->setQuery(
					'
					UPDATE #__flexicontent_items_tmp AS t
					JOIN #__content AS i ON i.id=t.id
					SET t.hits=i.hits
					WHERE t.id = ' . $item_id
				);
				$db->execute();
			}
		} else if ($option == $this->extension && $view == 'category') {
			if (!$this->cparams->get('record_category_hits', 1)) {
				return;
			}

			$cat_id = $app->input->get('cid', 0, 'int');
			$layout = $app->input->get('layout', '', 'cmd');

			if ($cat_id && empty($layout)) {
				$hit_accounted = false;
				$hit_arr = array();
				$session = Factory::getApplication()->getSession();

				if ($session->has('cats_hit', 'flexicontent')) {
					$hit_arr = $session->get('cats_hit', array(), 'flexicontent');
					$hit_accounted = isset($hit_arr[$cat_id]);
				}

				// Add hit to session hit array
				if (!$hit_accounted) {
					$hit_arr[$cat_id] = $timestamp = time();  // Current time as seconds since Unix epoc;
					$session->set('cats_hit', $hit_arr, 'flexicontent');
					$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
					$db->setQuery('UPDATE #__categories SET hits=hits+1 WHERE id = ' . $cat_id);
					$db->execute();
				}
			}
		}
	}


	/* Decide about incrementing item / category hits counter according to configuration */
	function count_new_hit($item_id) // If needed to modify params then clone them !! ??
	{
		if (!$this->cparams->get('hits_count_unique', 0)) return 1; // Counting unique hits not enabled

		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$visitorip = $_SERVER['REMOTE_ADDR'];  // Visitor IP
		$current_secs = time();  // Current time as seconds since Unix epoch
		if ($item_id == 0) {
			Factory::getApplication()->enqueueMessage(nl2br("Invalid item id or item id is not set in http request"), 'error');
			return 1; // Invalid item id ?? (do not try to decrement hits in content table)
		}


		// CHECK RULE 1: Skip if visitor is from the specified ips
		$hits_skip_ips = $this->cparams->get('hits_skip_ips', 1);   // Skip ips enabled
		$hits_ips_list = $this->cparams->get('hits_ips_list', '127.0.0.1');  // List of ips, by default localhost
		if ($hits_skip_ips) {
			// consider as blocked ip , if remote address is not set (is this correct behavior?)
			if (!isset($_SERVER['REMOTE_ADDR'])) return 0;

			$remoteaddr = $_SERVER['REMOTE_ADDR'];
			$ips_array = explode(",", $hits_ips_list);
			foreach ($ips_array as $blockedip) {
				if (preg_match('/' . trim($blockedip) . '/i', $remoteaddr)) return 0;  // found blocked ip, do not count new hit
			}
		}


		// CHECK RULE 2: Skip if visitor is a bot
		$hits_skip_bots = $this->cparams->get('hits_skip_bots', 1);  // Skip bots enabled
		$hits_bots_list = $this->cparams->get('hits_bots_list', 'bot,spider,crawler,search,libwww,archive,slurp,teoma');   // List of bots
		if ($hits_skip_bots) {
			// consider as bot , if user agent name is not set (is this correct behavior?)
			if (!isset($_SERVER['HTTP_USER_AGENT'])) return 0;

			$useragent = $_SERVER['HTTP_USER_AGENT'];
			$bots_array = explode(",", $hits_bots_list);
			foreach ($bots_array as $botname) {
				if (preg_match('/' . trim($botname) . '/i', $useragent)) return 0;  // found bot, do not count new hit
			}
		}

		// CHECK RULE 3: item hit does not exist in current session
		$hit_method = 'use_session';  // 'use_db_table', 'use_session'
		if ($hit_method == 'use_session') {
			$session 	= Factory::getApplication()->getSession();
			$hit_accounted = false;
			$hit_arr = array();
			if ($session->has('hit', 'flexicontent')) {
				$hit_arr 	= $session->get('hit', array(), 'flexicontent');
				$hit_accounted = isset($hit_arr[$item_id]);
			}
			if (!$hit_accounted) {
				//add hit to session hit array
				$hit_arr[$item_id] = $timestamp = time();  // Current time as seconds since Unix epoc;
				$session->set('hit', $hit_arr, 'flexicontent');
				return 1;
			}
		} else {  // ALTERNATIVE METHOD (above is better, this will be removed?), by using db table to account hits, instead of user session

			// CHECK RULE 3: minimum time to consider as unique visitor aka count hit
			$secs_between_unique_hit = 60 * $this->cparams->get('hits_mins_to_unique', 10);  // Seconds between counting unique hits from an IP

			// Try to find matching records for visitor's IP, that is within time limit of unique hit
			$query = "SELECT COUNT(*) FROM #__flexicontent_hits_log WHERE ip=" . $db->quote($visitorip) . " AND (timestamp + " . $db->quote($secs_between_unique_hit) . ") > " . $db->quote($current_secs) . " AND item_id=" . $item_id;

			try {
				$result = $db->setQuery($query)->execute();
			} catch (Exception $e) {
				$query_create = "CREATE TABLE #__flexicontent_hits_log (item_id INT PRIMARY KEY, timestamp INT NOT NULL, ip VARCHAR(16) NOT NULL DEFAULT '0.0.0.0')";
				$result = $db->setQuery($query_create)->execute();

				// On select error , aka missing table created, count a new hit
				return 1;
			}

			$count = $db->loadResult();

			// Log the visit into the hits logging db table
			if (empty($count)) {
				$query = "INSERT INTO #__flexicontent_hits_log (item_id, timestamp, ip) "
					. "  VALUES (" . $db->quote($item_id) . ", " . $db->quote($current_secs) . ", " . $db->quote($visitorip) . ")"
					. " ON DUPLICATE KEY UPDATE timestamp=" . $db->quote($current_secs) . ", ip=" . $db->quote($visitorip);
				$result = $db->setQuery($query)->execute();

				// Last visit not found or is beyond time limit, count a new hit
				return 1;
			}
		}

		// Last visit within time limit, do not count new hit
		return 0;
	}


	/*
	 * Function to restore serialized form data with:  JSON.stringify( jform.serializeArray() )
	 */
	private function parse_json_decode($string, &$count)
	{
		$name_cnt = array();  // Empty index counters
		$parsed = array();    // Decompressed data to be returned

		$pairs = json_decode($string, true);
		$count = count($pairs);
		//echo "<pre>"; print_r($pairs); echo "</pre>";

		foreach ($pairs as $pair) {
			$name = $pair['name'];
			$value = $pair['value'];

			$name_cnt[$name] = isset($name_cnt[$name]) ? $name_cnt[$name] + 1 : 0;
			$indexes = preg_split('/[\[]+/', $name);

			$point = &$parsed;
			foreach ($indexes as $n => &$index) {
				$index = trim($index, ']');
				$index = $index === '' ? (string) $name_cnt[$name] : $index;

				if ($n + 1 == count($indexes)) {
					break;
				}

				if (!isset($point[$index]) || !is_array($point[$index])) {
					$point[$index] = array();
				}

				$point = &$point[$index];
			}

			// Assign value and ... !! UNSET ARRAY REFERENCE, BEWARE !!
			//if ($value=='__SAVED__') $value .= 'test';
			$point[$index] = $value;
			unset($index);
		}

		//echo "<pre>"; print_r($parsed);  echo "</pre>"; exit;
		return $parsed;
	}



	function array_diff_recursive($arr1, $arr2)
	{
		$diff = array();

		foreach ($arr1 as $i => $v) {
			if (array_key_exists($i, $arr2)) {
				if (is_array($v)) {
					$diff_rec = $this->array_diff_recursive($v, $arr2[$i]);
					if (count($diff_rec)) $diff[$i] = $diff_rec;
				} else if ($v != $arr2[$i]) {
					$diff[$i] = $v;
				}
			} else {
				$diff[$i] = $v;
			}
		}

		return $diff;
	}




	// ***
	// *** Utility methods
	// ***

	// Function by decide type of user, currently unused since we used user access level instead of this function
	function getUserType()
	{
		// Joomla default user groups
		$author_grp = 3;
		$editor_grp = 4;
		$publisher_grp = 5;
		$manager_grp = 6;
		$admin_grp = 7;
		$super_admin_grp = 8;

		$user = Factory::getApplication()->getIdentity();
		$coreUserGroups = $user->getAuthorisedGroups();
		// $coreViewLevels = $user->getAuthorisedViewLevels();
		$aid = max($user->getAuthorisedViewLevels());

		$access = '';
		if ($aid == 1)
			$access = 'public'; // public
		if ($aid == 2 || $aid > 3)
			$access = 'registered'; // registered user or member of custom joomla group
		if (
			$aid == 3
			|| in_array($author_grp, $coreUserGroups)  	|| in_array($editor_grp, $coreUserGroups)
			|| in_array($publisher_grp, $coreUserGroups)	|| in_array($manager_grp, $coreUserGroups)
			|| max($coreUserGroups) > 8
		)
			$access = 'special'; // special user
		if (in_array($admin_grp, $coreUserGroups))
			$access = 'admin'; // is admin user
		if (in_array($super_admin_grp, $coreUserGroups))
			$access = 'superadmin'; // is super admin user

		return $access;
	}


	function getCache($group = '', $client = 0)
	{
		$conf = Factory::getApplication()->getConfig();
		//$client = 0;//0 is site, 1 is admin
		$options = array(
			'defaultgroup'	=> $group,
			'storage' 		=> $conf->get('cache_handler', ''),
			'caching'		=> true,
			'cachebase'		=> ($client == 1) ? JPATH_ADMINISTRATOR . '/cache' : $conf->get('cache_path', JPATH_SITE . '/cache')
		);

		return Factory::getContainer()->get(CacheControllerFactoryInterface::class)
			->createCacheController('callback', $options);
	}


	/**
	 * A parameter that is written into a .less file becomes LESS source text, so it is limited to a plain number
	 * (inside the range of a number field), a length, a hex colour or a keyword
	 *
	 * @param   mixed   $value  The stored value
	 * @param   object  $field  The form field of the parameter
	 *
	 * @return  string|null  The value to write, null to leave the parameter out
	 */
	private function _cleanLessValue($value, $field)
	{
		$pattern = '/^(?:#[0-9a-fA-F]{3,8}|-?[0-9]+(?:\.[0-9]+)?(?:px|em|rem|%|pt|vh|vw)?|[a-zA-Z][a-zA-Z0-9-]{0,39})$/D';
		$numeric = strtolower((string) $field->getAttribute('type')) === 'number';

		foreach (array($value, $field->getAttribute('default')) as $v)
		{
			$v = is_scalar($v) ? trim((string) $v) : '';

			if ($v === '' || ($numeric ? !is_numeric($v) : !preg_match($pattern, $v)))
			{
				continue;
			}

			if ($numeric)
			{
				$v   = $v + 0;
				$min = $field->getAttribute('min');
				$max = $field->getAttribute('max');
				$v   = is_numeric($min) ? max($v, $min + 0) : $v;
				$v   = is_numeric($max) ? min($v, $max + 0) : $v;
			}

			return (string) $v;
		}

		return null;
	}


	private function _storeLessConf($table)
	{
		$xml_path  = \Joomla\Filesystem\Path::clean(JPATH_ADMINISTRATOR . '/components/com_flexicontent/config.xml');
		$less_path = \Joomla\Filesystem\Path::clean(JPATH_ROOT . '/components/com_flexicontent/assets/less/include/mixins.less');


		/**
		 * Load the XML file into a \Joomla\CMS\Form\Form object
		 */
		$_options = array('control' => 'jform', 'load_data' => false);
		$jform = \Joomla\CMS\Form\Form::getInstance(
			'com_config.component', // Exception name, if an error occurs.
			'config',               // The name of an XML file or string to load as the form definition.
			$_options,              // An array of form options.
			$_replace = false,      // Flag to toggle whether form fields should be replaced if a field already exists with the same group/name.
			$_xpath = '/config'     // An optional xpath to search for the fields.
		);
		$jform->load(file_get_contents($xml_path));


		/**
		 * Iterate though the form elements and only use parameters with cssprep="less"
		 *
		 * Only look into some fieldsets, for all use:  $fieldSetNames = array_keys( $jform->getFieldsets());
		 */
		$fieldSetNames = array('component');
		$less_data = "/* This is created automatically, do NOT edit this manually! \nModify these in component configuration. */\n\n";

		foreach ($fieldSetNames as $fsname) {
			foreach ($jform->getFieldset($fsname) as $field) {
				if ($field->getAttribute('cssprep') != 'less') continue;  // Only add parameters meant to be less variables
				$v = $table->params->get($field->fieldname);
				if (is_array($v) || is_object($v)) continue;  // array parameters not supported
				$v = $this->_cleanLessValue($v, $field);
				if ($v === null) continue;  // do not add empty or unusable parameters
				$table->params->set($field->fieldname, $v);
				$less_data .= '@' . $field->fieldname . ': ' . $v . ";\n";
			}
		}


		/**
		 * Write the less file with the CSS variable using the found cssprep parameters ...
		 */
		file_put_contents($less_path, $less_data);

		return true;
	}


	/**
	 * Event method onExtensionBeforeSave
	 *
	 * @param   string  $context  Current context
	 * @param   Table   $table    Table instance
	 * @param   bool    $isNew    Flag to determine whether this is a new extension
	 *
	 * @return void|false  False to stop the record from being stored
	 */
	public function onExtensionBeforeSave($context, $table, $isNew)
	{
		$this->_rememberStoredFileLinks($context, $table, $isNew);

		$app   = Factory::getApplication();
		$user  = $app->getIdentity();
		$db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$option = $app->input->get('component', '', 'cmd');

		/**
		 * Handle saving the parameters of 2 (1 frontend, 1 backend) item form default layouts
		 */

		if ($context === 'com_config.component' && $table->type === 'component' && $table->element === 'com_flexicontent') {
			// Compare with the persisted choice before Joomla writes the new component options.
			$storedParams = $db->setQuery($db->getQuery(true)
				->select($db->qn('params'))->from($db->qn('#__extensions'))
				->where($db->qn('extension_id') . ' = ' . (int) $table->extension_id)
			)->loadResult();
			$previous = new Registry($storedParams);
			$this->previousUpdateChannel = $previous->get('update_channel', 'stable');
			$this->previousSiteAssets = (int) $previous->get('disable_site_assets', 0);

			// This option affects the whole site, including content managed outside FLEXIcontent.
			if ((bool) $previous->get('frontend_smart_search', 1) !== (bool) (new Registry($table->params))->get('frontend_smart_search', 1)
				&& !$user->authorise('core.options', 'com_finder') && !$user->authorise('core.admin', 'com_finder'))
			{
				// Joomla's component options controller may omit the table error from its message.
				$app->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR);
				$message = Text::_('FLEXI_FRONTEND_SMART_SEARCH_DENIED');
				$table->setError($message);
				$app->enqueueMessage($message, 'error');
				return false;
			}

			if (Factory::getApplication()->isClient('administrator')) {
				$raw_data = Factory::getApplication()->input->post->get('jform', array(), 'array');

				$table->params = new Registry($table->params);
				$iflayout_params = !empty($raw_data['iflayout']) && is_array($raw_data['iflayout']) ? $raw_data['iflayout'] : array();

				// These are the parameters of the item form layouts. They are posted unfiltered, so they may not replace
				// an option of the component itself, which the configuration form has filtered
				$config_fields = array();
				$config_xml    = @simplexml_load_file(JPATH_ADMINISTRATOR . '/components/com_flexicontent/config.xml');

				foreach ($config_xml ? $config_xml->xpath('//field[@name]') : array() as $config_field) {
					$config_fields[(string) $config_field['name']] = 1;
				}

				foreach ($iflayout_params as $i => $v) {
					// The name is a plain parameter name. The registry reads a dot in a name as a path, so "name." or
					// ".name" would be written to the option "name" although it is not equal to it
					if (!$config_xml || !preg_match('/^[A-Za-z0-9_]+$/D', (string) $i) || isset($config_fields[(string) $i])) {
						continue;
					}
					$table->params[$i] = $v;
				}

				$this->_storeLessConf($table);
				$table->params = $table->params->toString();
			}
		}


		/**
		 * Handle syncing permissions between com_content and com_flexicontent assets
		 */

		if ($context === 'com_config.component' && ($option === 'com_content' || $option === 'com_flexicontent')) {
			$rules_arr = @$_POST['jform']['rules'];
			$option_other = $option == 'com_content'  ?  'com_flexicontent'  :  'com_content';

			// Only save permissions rules, if user is allowed to edit them
			// and if rules exists (in J3.5+ they are saved via AJAX thus code would normally be triggered only in J3.2 - J3.4)
			if ($rules_arr != null && $user->authorise('core.admin', $option)) {
				// Get asset of the other component
				$asset = new Asset($db);
				if (!$asset->loadByName($option_other)) {
					$root = new Asset($db);
					$root->loadByName('root.1');
					$asset->name = $option_other;
					$asset->title = $option_other;
					$asset->setLocation($root->id, 'last-child');
				}

				// Get existing asset rules as an array
				$asset_rules = json_decode($asset->rules, true);

				// Rules about a component itself (configure it, change its options, open it in the back end) are never copied:
				// a group that may open FLEXIcontent must not get access to the Articles manager because of that, and vice versa
				$component_rules = array('core.admin' => 1, 'core.options' => 1, 'core.manage' => 1);

				// Copy rules, clearing empty ones
				foreach ($rules_arr as $rule_name => $rule_data) {
					if (isset($component_rules[$rule_name])) {
						continue;
					}
					// Only copy shared content actions into FLEXIcontent. Workflow and field permissions belong to Joomla.
					if ($option_other === 'com_flexicontent' && !in_array($rule_name, array(
						'core.create', 'core.delete', 'core.delete.own', 'core.edit', 'core.edit.own', 'core.edit.state', 'core.edit.state.own'
					), true)) {
						continue;
					}
					if ($option_other == 'com_content' && substr($rule_name, 0, 5) != 'core.') {
						continue;
					}
					foreach ($rule_data as $grp_id => $v) {
						if (!strlen($v)) unset($rules_arr[$rule_name][$grp_id]);
					}
					$asset_rules[$rule_name] = $rules_arr[$rule_name];
				}

				// If com_content configuration was saved then restore cleared *.own rules, and re-save com_content asset
				if ($option == 'com_content') {
					$com_content_asset = new Asset($db);
					if ($com_content_asset->loadByName('com_content')) {
						$com_content_rules = json_decode($com_content_asset->rules, true);
						$com_content_rules['core.delete.own'] = isset($asset_rules['core.delete.own']) ? $asset_rules['core.delete.own'] : '';
						$com_content_rules['core.edit.state.own'] = isset($asset_rules['core.edit.state.own']) ? $asset_rules['core.edit.state.own'] : '';
						$rules = new Rules($com_content_rules);
						$com_content_asset->rules = (string) $rules;
						if (!$com_content_asset->check() || !$com_content_asset->store()) {
							throw new RuntimeException($com_content_asset->getError());
						}
					}
				}

				// Save asset rules of the other component
				$rules = new Rules($asset_rules);
				$asset->rules = (string) $rules;

				if (!$asset->check() || !$asset->store()) {
					throw new RuntimeException($asset->getError());
				}
			}
		}


		// The PHP rule of a module is executed when the module is rendered. The check in onAfterRoute only
		// sees posted forms, here the record about to be stored is checked, whichever way it was submitted
		if (($context === 'com_modules.module' || $context === 'com_advancedmodules.module') && !$this->_canSaveModulePhpRule($table, $isNew)) {
			$table->setError('Module was not saved. Changing the PHP rule of a module needs the Templates administration privilege (in frontend or via the API: a Super User)');

			return false;
		}


		// ***
		// *** Add custom LAYOUT parameters to non-FC components (cleared during their validation)
		// *** DONE modules, TODO: add support to menus,
		// *** NOTE: We do validate (filter) submitted values according to XML files of the layout file
		// ***

		// Check for com_modules context
		if ($context === 'com_modules.module' || $context === 'com_advancedmodules.module' || substr($context, 0, 10) === 'com_falang') {
			// Check for non-empty layout parameter
			$layout = isset($_POST['jform']['params']['layout']) ? $_POST['jform']['params']['layout'] : '';
			if (empty($layout)) return;

			// A layout is a file name, optionally with a template name in front, it is used to build the path of an XML file
			if (!is_string($layout) || !preg_match('/^(?:[A-Za-z0-9_-]+:)?[A-Za-z0-9_-]+$/D', $layout)) return;

			// Check for currently supported cases, !!! TODO add case of MENUS
			if (empty($table->module)) return;

			$layout_names = explode(':', $layout);
			// Check if layout XML parameter file exists
			$client = ApplicationHelper::getClientInfo($table->client_id);
			$layoutpath = '';
			if (count($layout_names) > 1)
				$layoutpath = Path::clean($client->path . '/templates/' . $layout_names[0] . '/html/' . $table->module . '/' . $layout_names[1] . '.xml');
			else if (count($layout_names) == 1)
				$layoutpath = Path::clean($client->path . '/modules/' . $table->module . '/tmpl/' . $layout . '.xml');
			if (!$layoutpath || !file_exists($layoutpath)) {
				$layoutpath = Path::clean($client->path . '/modules/' . $table->module . '/tmpl/_fallback/_fallback.xml');
				if (!file_exists($layoutpath)) return;
			}

			// Attempt to parse the XML file
			$xml = simplexml_load_file($layoutpath);
			if (!$xml) {
				Factory::getApplication()->enqueueMessage('Error parsing layout file of "' . $layoutpath . '". Layout parameters were not saved', 'warning');
				return;
			}

			// Create form object loading the , (form name seems not to cause any problem)
			$jform = new Form('com_flexicontent.layout', array('control' => 'jform', 'load_data' => false));
			$tmpl_params = $xml->asXML();
			$jform->load($tmpl_params);

			// Set cleared layout parameters
			$fset = 'params';
			$layout_post = array();
			$layout_post[$fset] = &$_POST['jform'][$fset];

			//foreach ($jform->getGroup($fset) as $field) { if ( !empty($field->getAttribute('filter')) ) echo $field->fieldname . $field->getAttribute('filter') . "<br/>"; } exit;

			// Filter and validate the resulting data
			$layout_post = $jform->filter($layout_post);   //echo "<pre>"; print_r($layout_post); echo "</pre>"; exit();
			$isValid = $jform->validate($layout_post, $fset);

			if (!$isValid) {
				Factory::getApplication()->enqueueMessage('Error validating layout posted parameters. Layout parameters were not saved', 'error');
				return;
			}

			$params = new Registry($table->params);
			foreach ($jform->getGroup($fset) as $field) {
				$fieldname = $field->fieldname;
				if (substr($fieldname, 0, 2) == "__") continue;   // Skip field that start with __
				$value = isset($layout_post[$fset][$fieldname]) ? $layout_post[$fset][$fieldname] : null;
				$params->set($fieldname, $value);
			}

			// Set parameters back to module's DB table object
			$table->params = $params->toString();

			// The layout parameters were merged after the PHP rule check above, check the record that will be stored
			if (($context === 'com_modules.module' || $context === 'com_advancedmodules.module') && !$this->_canSaveModulePhpRule($table, $isNew)) {
				$table->setError('Module was not saved. Changing the PHP rule of a module needs the Templates administration privilege (in frontend or via the API: a Super User)');

				return false;
			}
		}
	}


	/**
	 * Check that the current user may store the PHP rule settings (enable_php_rule, php_rule) of a module record
	 *
	 * @param   Table  $table  The module record that is about to be stored
	 * @param   bool   $isNew  Flag to determine whether this is a new module
	 *
	 * @return  bool   False if the settings are being changed by a user that may not save PHP code
	 */
	private function _canSaveModulePhpRule($table, $isNew)
	{
		$app  = Factory::getApplication();
		$user = $app->getIdentity();

		// Same privilege as in onAfterRoute: templates administrators in backend, super users everywhere else
		if ($user && ($app->isClient('administrator') ? $user->authorise('core.admin', 'com_templates') : $user->authorise('core.admin'))) {
			return true;
		}

		$old_params = null;

		if (!$isNew && !empty($table->id)) {
			$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$old_params = $db->setQuery('SELECT params FROM #__modules WHERE id = ' . (int) $table->id)->loadResult();
		}

		$old = new Registry($old_params);
		$new = new Registry($table->params);

		return (bool) $old->get('enable_php_rule', 0) === (bool) $new->get('enable_php_rule', 0)
			&& $old->get('php_rule', '') === $new->get('php_rule', '');
	}


	/**
	 * Event method onExtensionAfterSave
	 *
	 * @param   string  $context  Current context
	 * @param   Table   $table    Table instance
	 * @param   bool    $isNew    Flag to determine whether this is a new extension
	 *
	 * @return void
	 */
	public function onExtensionAfterSave($context, $table, $isNew)
	{
		//Factory::getApplication()->enqueueMessage("onExtensionAfterSave -- context: $context -- table: <pre>" . print_r($table, true) . '</pre>');

		/**
		 * Various tables. Update usage of Files in download links created via the XTD-editor file button
		 */
		$this->_updateFileUsage_FcFileBtn_DownloadLinks($context, $table, $isNew, $table);

		/**
		 * Switcher du canal de mise à jour (stable / beta)
		 * Déclenché quand la configuration de com_flexicontent est sauvegardée
		 */
		if (
			$context === 'com_config.component'
			&& isset($table->type) && $table->type === 'component'
			&& isset($table->element) && $table->element === 'com_flexicontent'
		) {
			$this->_switchUpdateChannel($table);

			// Cached HTML and its document assets must agree with the saved switch in both directions.
			if ($this->previousSiteAssets !== null && $this->previousSiteAssets !== (int) (new Registry($table->params))->get('disable_site_assets', 0))
			{
				$cache = $this->getCache('', 0);
				foreach (array('page', 'com_flexicontent', 'com_modules', 'mod_flexicontent', 'mod_flexiadvsearch',
					'mod_flexicategories', 'mod_flexifilter', 'mod_flexigooglemap', 'mod_flexitagcloud') as $group)
				{
					$cache->clean($group);
				}
			}

			// Reflect the 'phpthumb_high_security' setting into the phpThumb configuration file managed by FLEXIcontent
			$this->_syncPhpThumbConfig($table);
		}
	}


	/**
	 * Joomla cleared the cache of its module list: a module or menu item was saved, published, moved, deleted ...
	 * The stored pages contain the output of the modules, so they must be cleared too
	 *
	 * @param   string  $group  The cache group that was cleared
	 *
	 * @return  void
	 */
	public function onContentCleanCache($group = '')
	{
		if ($group !== 'com_modules') return;

		$this->handleScheduledItems(true);
	}


	/**
	 * Rewrite phpThumb.config_FLEXI.php (signing key, high security flag) after the component configuration was saved,
	 * the just saved parameters are read from the table because ComponentHelper still holds the previous values
	 *
	 * @param   Table  $table  Table instance of the saved extension
	 * @return  void
	 */
	private function _syncPhpThumbConfig($table)
	{
		try {
			$params = $table->params instanceof \Joomla\Registry\Registry
				? $table->params
				: new \Joomla\Registry\Registry($table->params);

			require_once(JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.helper.php');

			$result = flexicontent_images::phpThumbSyncConfig(false, (bool) $params->get('phpthumb_high_security', 0), $params);

			if ($result === false) {
				Factory::getApplication()->enqueueMessage(Text::sprintf('FLEXI_PHPTHUMB_KEY_FILE_NOT_WRITABLE', flexicontent_images::phpThumbManagedFile()), 'warning');
			} else {
				// Protection and legacy rewriting settings affect cached image URLs too.
				flexicontent_images::phpThumbClearCaches();
			}
		} catch (\Throwable $e) {
			Factory::getApplication()->enqueueMessage('phpThumb configuration: ' . $e->getMessage(), 'warning');
		}
	}


	/**
	 * Met à jour l'URL de l'update server Joomla selon le canal choisi (stable/beta)
	 * et purge le cache des updates pour forcer un rechargement immédiat.
	 *
	 * @param   Table  $table  Table instance de l'extension sauvegardée
	 * @return  void
	 */
	private function _switchUpdateChannel($table)
	{
		try {
			$params = $table->params instanceof \Joomla\Registry\Registry
				? $table->params
				: new \Joomla\Registry\Registry($table->params);

			$channel = $params->get('update_channel');
			if ($this->previousUpdateChannel === null || $channel === $this->previousUpdateChannel
				|| !in_array($channel, array('stable', 'beta'), true)) {
				return;
			}

			$urls = [
				'stable' => 'https://flexicontent.org/updates/update.php?channel=stable',
				'beta'   => 'https://flexicontent.org/updates/update.php?channel=beta',
			];
			$newUrl = $urls[$channel];

			$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

			$db->setQuery(
				$db->getQuery(true)
					->update($db->qn('#__update_sites'))
					->set($db->qn('location') . ' = ' . $db->q($newUrl))
					->set($db->qn('last_check_timestamp') . ' = 0')
					->where($db->qn('name') . ' = ' . $db->q('FLEXIcontent CCK update'))
					->where($db->qn('location') . ' <> ' . $db->q($newUrl))
			)->execute();
			if (!$db->getAffectedRows()) {
				return;
			}

			// Purger les updates en cache pour com_flexicontent
			$db->setQuery(
				$db->getQuery(true)
					->delete($db->qn('#__updates'))
					->where($db->qn('element') . ' = ' . $db->q('com_flexicontent'))
			)->execute();

			// Message de confirmation en debug
			if (JDEBUG) {
				Factory::getApplication()->enqueueMessage(
					'FLEXIcontent update channel switched to: <strong>' . $channel . '</strong> → ' . $newUrl,
					'message'
				);
			}

		} catch (\Exception $e) {
			// Ne pas planter le backend pour une erreur de switcher
			if (JDEBUG) {
				Factory::getApplication()->enqueueMessage(
					'FLEXIcontent _switchUpdateChannel error: ' . $e->getMessage(), 'error'
				);
			}
		}
	}


	/**
	 * Prepare form.
	 *
	 * @param   Form   $form  The form to be altered.
	 * @param   mixed  $data  The associated data for the form.
	 *
	 * @return  boolean
	 *
	 * @since	2.5
	 */
	public function onContentPrepareForm($form, $data)
	{
		// Check we have a form.
		if (!($form instanceof Form)) {
			$this->_subject->setError('JERROR_NOT_A_FORM');

			return false;
		}

		$app        = Factory::getApplication();
		$document   = $app->getDocument();
		$user       = $app->getIdentity();

		// Check we are loading the com_content article form
		if ($form->getName() !== 'com_content.article' || Factory::getApplication()->input->get('option', '', 'CMD') !== 'com_content') {
			return true;
		}

		// The fields of the item are added to the article form that the site and the back end show. Other applications
		// (Web Services) load this form only to validate the data that they save, they have no page to show the fields in
		if (!$app->isClient('site') && !$app->isClient('administrator')) {
			return true;
		}

		// Leave Joomla's frontend form intact. Omit the entire field wrapper, including
		// unique_tmp_itemid, so onContentAfterSave preserves unsubmitted field values.
		if ($app->isClient('site') && defined('FLEXI_NO_SITE_ASSETS')) {
			return true;
		}

		// Check for empty data, create empty object
		if (!$data) {
			$data = new stdClass();
			$data->id = 0;
			$data->catid = 0;
		}

		// Check for array data, convert to object
		if (is_array($data)) {
			$data = (object) $data;
		}

		// "a_id" is the record id of the frontend form of com_content only, in the backend it is not a record id
		if (Factory::getApplication()->isClient('site') && Factory::getApplication()->input->getInt('a_id', 0)) {
			$_id = Factory::getApplication()->input->getInt('a_id', 0);
			$data->id = $_id;
			Factory::getApplication()->input->set('id', $_id);
		}

		$this->_loadFcHelpersAndLanguage();

		// Field plugins build upload URLs before the wrapper itself renders.
		// Establish the same verified ID before any field HTML uses it.
		$upload_item_id = !empty($data->id)
			? (int) $data->id
			: flexicontent_security::getOrCreateTemporaryItemId($app, 'com_content');
		$app->input->set('unique_tmp_itemid', $upload_item_id);


		// ***
		// *** Load item and its fields and its type parameters
		// ***

		$cparams = ComponentHelper::getParams('com_flexicontent');
		$default_type_id = $cparams->get('jarticle_form_typeid', 1);

		// Get current type_id of the item
		if ($data->id) {
			$record = new \flexicontent_items(Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
			$record->load($data->id);
		}
		$data->type_id = !empty($record) && $record->type_id ? $record->type_id : 0;

		// Get model and set default type if type not set already (new item or existing item with no type)
		$model = new FlexicontentModelItem();

		if (empty($data->type_id)) {
			$types = flexicontent_html::getTypesList($type_ids = false, $check_perms = true, $published = true);
			$default_type = isset($types[$default_type_id])
				? $types[$default_type_id]
				: reset($types);
			$data->type_id = $default_type->id;
			$model->setId($data->id, $data->catid, $data->type_id);
		}

		// Get the item, clone it to avoid setting to it extra Registry / Array properties
		// like fields, parameters that will slow down or cause recursion during (J)Form operations like bind
		$fcform_item = clone($model->getItem($data->id, $check_view_access = false));

		// Get the item's fields
		$fcform_item->fields = $model->getExtrafields();

		// Get type parameters
		$fcform_item->tparams = new Registry($model->getTypeparams());

		// Set component + type as item parameters
		$fcform_item->parameters = $model->getComponentTypeParams();


		// ***
		// *** Load CSS files
		// ***

		$wa = $document !== null ? $document->getWebAssetManager() : null;
		if ($wa !== null) {
			$isRtl = $app->getLanguage()->isRtl();
			$cssBase = 'components/com_flexicontent/assets/css/';
			$wa->registerAndUseStyle('plg_system_flexisystem.form', $cssBase . ($isRtl ? 'flexi_form_rtl.css' : 'flexi_form.css'), array('version' => FLEXI_VHASH));
			$wa->registerAndUseStyle('plg_system_flexisystem.containers', $cssBase . ($isRtl ? 'flexi_containers_rtl.css' : 'flexi_containers.css'), array('version' => FLEXI_VHASH));
			$wa->registerAndUseStyle('plg_system_flexisystem.shared', $cssBase . ($isRtl ? 'flexi_shared_rtl.css' : 'flexi_shared.css'), array('version' => FLEXI_VHASH));
			// Fields common CSS
			$wa->registerAndUseStyle('plg_system_flexisystem.form_fields', $cssBase . 'flexi_form_fields.css', array('version' => FLEXI_VHASH));
		}


		// ***
		// *** Load JS libraries
		// ***

		flexicontent_html::loadFramework('select2');
		flexicontent_html::loadFramework('prettyCheckable');
		flexicontent_html::loadFramework('flexi-lib');
		flexicontent_html::loadFramework('flexi-lib-form');

		// Add js function to overload the joomla submitform validation
		HTMLHelper::_('behavior.formvalidator');  // load default validation JS to make sure it is overriden
		if ($wa !== null) {
			$jsBase = 'components/com_flexicontent/assets/js/';
			$wa->registerAndUseScript('plg_system_flexisystem.admin', $jsBase . 'admin.js', array('version' => FLEXI_VHASH));
			$wa->registerAndUseScript('plg_system_flexisystem.validate', $jsBase . 'validate.js', array('version' => FLEXI_VHASH), array('defer' => true));
			// Add js function for custom code used by FLEXIcontent item form
			$wa->registerAndUseScript('plg_system_flexisystem.itemscreen', $jsBase . 'itemscreen.js', array('version' => FLEXI_VHASH));
		}


		// ***
		// *** Load field values from session (typically during a form reload after a servers-side form validation failure)
		// *** NOTE: Because of fieldgroup rendering other fields, this step must be done in seperate loop, placed before FIELD HTML creation
		// ***

		$jcustom = $app->getUserState('com_flexicontent.edit.item.custom');
		foreach ($fcform_item->fields as $field) {
			if (!$field->iscore) {
				if (isset($jcustom[$field->name])) {
					$field->value_from_request = true;
					$field->value = array();
					foreach ($jcustom[$field->name] as $i => $_val)  $field->value[$i] = $_val;
				}
			}
		}


		// ***
		// *** (a) Apply Content Type Customization to CORE fields (label, description, etc)
		// *** (b) Create the edit html of the CUSTOM fields by triggering 'onDisplayField'
		// ***

		foreach ($fcform_item->fields as $field) {
			FlexicontentFields::getFieldFormDisplay($field, $fcform_item, $user);
		}

		// Set item for rendering flexicontent fields
		require_once(Path::clean(JPATH_ROOT . '/administrator/components/com_flexicontent/models/fields/fcfieldwrapper.php'));
		\JFormFieldFCFieldWrapper::$fcform_item = $fcform_item;

		// Get flexicontent fields
		$form->load('
			<form>
				<fields name="attribs">
					<fieldset
						name="fcfields"
						label="' . ($fcform_item->typename
			? Text::_('FLEXI_TYPE_NAME') . ' : ' . Text::_($fcform_item->typename)
			: Text::_('FLEXI_TYPE_NOT_DEFINED')
		) . '"
						description=""
						addfieldpath="/administrator/components/com_flexicontent/models/fields"
					>
						<field
							name="fcfields"
							type="fcfieldwrapper"
							description="' . htmlspecialchars('TEST desc', ENT_COMPAT, 'UTF-8') . '"
							translate_description="false"
							label="fcfields"
							translate_label="false"
							filter="cmd"
							item_id="' . (int) $data->id . '"
						/>
					</fieldset>
				</fields>
			</form>
		');

		return true;
	}


	function renderFields($context, &$row, &$params, $page = 0, $eventName = '')
	{
		// This is meant for Joomla article view
		if ($context != 'com_content.article') return;

		$app = Factory::getApplication();
		if (
			$app->input->get('option', '', 'CMD') != 'com_content' ||
			$app->input->get('view', '', 'CMD') != 'article' ||
			$this->_isInternalEvent()
		) return;


		static $fields_added = array();
		static $items = array();
		if (!empty($fields_added[$row->id])) {
			return;
		}


		$this->_loadFcHelpersAndLanguage();

		if (!isset($items[$row->id])) {
			$model = new FlexicontentModelItem();
			$items[$row->id] = $model->getItem($row->id, $check_view_access = false);
		}

		// Get a copy of the item
		$item = $items[$row->id]
			? clone($items[$row->id])
			: false;

		// Item retrieval failed avoid fatal error
		if (!$item) {
			return;
		}


		// Check placement and abort adding the fields
		$placements_arr = array(
			1 => 'beforeContent',
			2 => 'afterContent'
		);
		$allow_jview = $item->parameters->get('allow_jview', 0);
		$placement = $item->parameters->get('jview_fields_placement', 1);

		if ($allow_jview != 1 || !$placement || !isset($placements_arr[$placement])) return;   //Disabled
		if ($placements_arr[$placement] != $eventName) return;  // Not current event

		$fields_added[$row->id] = true; // Only add once
		$view = 'com_content.article' ? 'item' : 'category';
		FlexicontentFields::getFields($item, $view, $_item_params = null, $aid = null, $use_tmpl = false);  // $_item_params == null means only retrieve fields

		// Only Render custom fields
		$displayed_fields = array();
		foreach ($item->fields as $field) {
			// Prevent rendering of core fields
			if ($field->iscore) continue;
			// Prevent rendering of fields meant for form placement
			if (substr($field->name, 0, 5) === 'form_') continue;

			$displayed_fields[$field->name] = $field;
			$values = isset($item->fieldvalues[$field->id]) ? $item->fieldvalues[$field->id] : array();
			FlexicontentFields::renderField($item, $field, $values, $method = 'display', $view, false, $row);
		}

		if (!count($displayed_fields)) return null;

		// Render the list of groups
		$field_html = array();
		foreach ($displayed_fields as $field_name => $field) {
			$_values = null;
			if (!isset($field->display)) continue;
			$field_html[] = '
				<div class="fc-field-box">
					' . ($field->parameters->get('display_label') ? '
					<span class="flexi label">' . $field->label . '</span>' : '') . '
					<div class="flexi value">' . $field->display . '</div>
				</div>
				';
		}
		$_display = '<div class="fc-custom-fields-box">' . implode('', $field_html) . '</div>';

		return $_display;
	}



	function onContentBeforeDisplay($context, &$row, &$params, $page = 0)
	{
		return $this->renderFields($context, $row, $params, $page, 'beforeContent');
	}

	function onContentAfterDisplay($context, &$row, &$params, $page = 0)
	{
		return $this->renderFields($context, $row, $params, $page, 'afterContent');
	}



	// AFTER LOGIN
	public function onUserAfterLogin($options)
	{
		$app = Factory::getApplication();
		$jcookie = $app->input->cookie;

		// Set id for client-side (browser) caching via unique URLs (logged users)
		$jcookie->set('fc_uid', UserHelper::getShortHashedUserAgent(), 0);

		// Most logins have nothing to import. Leave saved data and cookies alone while unpublished.
		$cookie = $jcookie->get('fcfavs', '', 'string');
		if (!$cookie || $cookie === '{}' || $cookie === '[]') return;

		require_once JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.fields.php';
		if (!FlexicontentFields::optionalCoreFields()['favourites']) return;

		require_once JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.helper.php';
		$user = $app->getIdentity();
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$fcfavs = flexicontent_favs::getInstance()->getRecords();

		$types = array('item' => 0, 'category' => 1);
		foreach ($types as $type => $type_id) {
			if (empty($fcfavs->$type)) continue;
			$favs = $fcfavs->$type;

			// Favourites via DB
			$query 	= 'SELECT DISTINCT itemid, 1 AS fav'
				. ' FROM #__flexicontent_favourites'
				. ' WHERE type = ' . $type_id . ' AND userid = ' . ((int)$user->id);
			$db->setQuery($query);
			$favoured = $db->loadObjectList('itemid');

			// Collect ids favoured via Cookie but not already added as favoured via DB
			$item_ids = array();
			// Cookie keys are record IDs. The value is always the favourite flag.
			foreach ($favs as $item_id => $flag) {
				if ($item_id > 0 && !isset($favoured[$item_id])) {
					$item_ids[] = $item_id;
				}
			}

			// Add to DB
			$this->_addfavs($type_id, $item_ids, $user->id);
		}

		// Clear cookie
		$jcookie->set('fcfavs', '{}', 0);
	}



	// AFTER LOGOUT
	public function onUserAfterLogout($options)
	{
		$jcookie = Factory::getApplication()->input->cookie;
		$jcookie->set('fc_uid', 'p', 0);
	}


	/**
	 * Mirror only a featured change that Joomla has completed successfully.
	 * The before-change event may abort the operation (for example, a workflow).
	 */
	public function onContentAfterChangeFeatured(\Joomla\Event\EventInterface $event)
	{
		if ($event->getArgument('extension') !== 'com_content.article')
		{
			return true;
		}

		$this->_loadFcHelpersAndLanguage();
		$itemmodel = new FlexicontentModelItem();

		return $itemmodel->mirrorFeatured($event->getArgument('pks'), $event->getArgument('value'));
	}


	/**
	 * Change the state in core_content if the state in a table is changed
	 *
	 * @param   string   $context  The context for the content passed to the plugin.
	 * @param   array    $pks      A list of primary key ids of the content that has changed state.
	 * @param   integer  $value    The value of the state that the content has been changed to.
	 *
	 * @return  boolean
	 *
	 * @since   3.2.1.9
	 */
	public function onContentChangeState($context, $pks, $value)
	{
		if ($context === 'com_content.category' && is_callable(array('flexicontent_cats', 'resetTreeCache')))
		{
			flexicontent_cats::resetTreeCache();
		}

		if ($context != 'com_content.article' || $this->_isInternalEvent()) {
			return true;
		}

		$this->_loadFcHelpersAndLanguage();

		//***
		//*** Call backend 'flexicontent' items model to update flexicontent temporary data
		//***

		// All records that changed state are given by the event, the request may list other ids or none at all
		$rows = array();

		foreach (ArrayHelper::toInteger((array) $pks) as $pk) {
			if ($pk > 0) {
				$rows[] = (object) array('id' => $pk);
			}
		}

		// An empty list would make the model re-insert the data of all items
		if (!$rows) {
			return true;
		}

		// Update temporary date by calling model's respective method
		// NOTE 1: since using controller task to trigger temporary data updating will not work because the DB tables have not been updated yet
		// NOTE 2: we will skip the change state event triggering since com_content 'articles' model will do this

		// Load backend 'flexicontent' items model and use it to update flexicontent temporary data (only the ids of the records are needed)
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/models/items.php';
		$items_model = new FlexicontentModelItems();
		$items_model->updateItemCountingData($rows);

		return true;
	}


	/** Request-local snapshot. Joomla can remove association rows before the after event. */
	private $articleImagePlans = array();

	public function onContentBeforeDelete($context, $item)
	{
		if ($context !== 'com_content.article' || empty($item->id) || $this->_isInternalEvent()) return true;

		$this->_loadFcHelpersAndLanguage();
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/models/items.php';
		$id = (int) $item->id;
		$this->articleImagePlans[$id] = (new FlexicontentModelItems())->captureImageDeletion(array($id));

		return true;
	}


	/**
	 * An article was deleted in Joomla's own Articles manager or by its Web Services: remove what FLEXIcontent stored about it.
	 * FLEXIcontent's own item manager does that itself
	 *
	 * @param   string  $context  The context for the content passed to the plugin.
	 * @param   object  $item     The deleted article
	 *
	 * @return  void
	 */
	public function onContentAfterDelete($context, $item)
	{
		if ($context !== 'com_content.article' || empty($item->id) || $this->_isInternalEvent())
		{
			return;
		}

		$this->_loadFcHelpersAndLanguage();

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/models/items.php';
		$items_model = new FlexicontentModelItems();
		$id = (int) $item->id;
		$plan = $this->articleImagePlans[$id] ?? array();
		unset($this->articleImagePlans[$id]);
		$deleted = $items_model->finishImageDeletion(array($id), $plan);
		if (!$deleted) return;

		$items_model->deleteItemData($deleted);

		if (defined('FLEXI_CACHE') && FLEXI_CACHE)
		{
			self::categoryTreeCache()->clean();
		}
	}


	/**
	 * Before save event.
	 *
	 * @param   string   $context  The context
	 * @param   Table    $item     The table
	 * @param   boolean  $isNew    Is new item
	 * @param   array    $data     The validated data
	 *
	 * @return  boolean
	 *
	 * @since   3.2.0
	 */
	public function onContentBeforeSave($context, $item, $isNew, $data = array())
	{
		// Workaround for wrong event triggering bug in Advanced module manager 7.x (up to at least version 7.9.2)
		if ($context === 'com_advancedmodules.module') {
			return $this->onExtensionBeforeSave($context, $item, $isNew);
		}

		$this->_rememberStoredFileLinks($context, $item, $isNew);

		if (($context !== 'com_content.article' && $context !== 'com_content.form') || $this->_isInternalEvent()) {
			return true;
		}

		// The frontend form of com_content names the record id "a_id". It is copied to "id" for the code that follows, only
		// when it is the id of the record that com_content loaded and authorised: the record is never pointed at another id
		$_id = Factory::getApplication()->input->getInt('a_id', 0);

		if ($_id && Factory::getApplication()->isClient('site') && !empty($item->id) && (int) $item->id === $_id) {
			Factory::getApplication()->input->set('id', $_id);

			if (is_object($data)) {
				$data->id = $_id;
			} elseif (is_array($data)) {
				$data['id'] = $_id;
			}
		}

		$this->_loadFcHelpersAndLanguage();

		// Joomla's ACL has allowed this save. The rules that FLEXIcontent adds in its own item form apply to it as well
		$refusal = $this->_articleSaveRefusal($item, $isNew);

		if ($refusal !== '') {
			method_exists($item, 'setError')
				? $item->setError($refusal)
				: Factory::getApplication()->enqueueMessage($refusal, 'error');

			return false;
		}

		//***
		//*** Maintain flexicontent-specific article parameters
		//***

		$model = new FlexicontentModelItem();

		$record = new \flexicontent_items(Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
		$record->load($item->id);

		$mergeProperties = array('attribs', 'metadata');
		$mergeOptions = array(
			'params_fset'  => 'attribs',
			'layout_type'  => 'item',
			'model_names'  => array('com_flexicontent' => 'item', 'com_content' => 'article'),
			'cssprep_save' => false,
		);
		$model->mergeAttributes($record, $data, $mergeProperties, $mergeOptions);

		$item_data = array();
		foreach ($mergeProperties as $prop) {
			$item_data[$prop] = isset($record->$prop) ? $record->$prop : null;
		}
		Factory::getApplication()->getSession()->set('flexicontent.item.data', $item_data, 'flexicontent');

		return true;
	}


	private $batchArticleTable;
	private $categoryBeforeStore = array();

	/**
	 * Before batch event of Joomla's models. A batch task stores the record without the before save event, so for an
	 * article the rules of onContentBeforeSave are applied here: the ones of a new article to a batch copy, the ones of
	 * an existing article to a batch change (access level, language). The event has no result, a refused record ends
	 * the batch with an error: the records that the batch handled before it are done
	 *
	 * @param   \Joomla\Event\EventInterface  $event  The event, with the record as 'src' and the batch task as 'type'
	 *
	 * @return  void
	 *
	 * @throws  \RuntimeException  When the rules do not allow the record to be stored
	 */
	public function onBeforeBatch(\Joomla\Event\EventInterface $event)
	{
		$src = $event->getArgument('src');

		if (!is_object($src) || !method_exists($src, 'getTableName') || $src->getTableName() !== '#__content' || $this->_isInternalEvent()) {
			return;
		}

		$this->_loadFcHelpersAndLanguage();

		$refusal = $this->_articleSaveRefusal($src, $event->getArgument('type') === 'copy' || empty($src->id));

		if ($refusal !== '') {
			throw new \RuntimeException($refusal, 403);
		}
		if (in_array($event->getArgument('type'), ['access', 'language'], true))
		{
			$this->batchArticleTable = $src;
		}
	}

	/** Nested tables emit this before they move the node or write its new access level. */
	public function onTableBeforeStore(\Joomla\Event\EventInterface $event)
	{
		$table = $event->getArgument('subject');
		if ($table->getTableName() !== '#__categories' || ($table->extension ?? '') !== 'com_content' || empty($table->id)) return;

		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		FlexicontentFinderVisibility::forgetVisibility($table);
		$this->categoryBeforeStore[$table->id] = $db->setQuery('SELECT parent_id, access, published FROM #__categories WHERE id = '
			. (int) $table->id)->loadObject();
	}

	/** Joomla's category manager can publish a whole subtree without storing individual rows. */
	public function onCategoryChangeState(\Joomla\Event\EventInterface $event)
	{
		if (is_callable(array('flexicontent_cats', 'resetTreeCache')))
		{
			flexicontent_cats::resetTreeCache();
		}
	}

	public function onTableAfterDelete(\Joomla\Event\EventInterface $event)
	{
		if ($event->getArgument('subject')->getTableName() === '#__categories' && is_callable(array('flexicontent_cats', 'resetTreeCache')))
		{
			flexicontent_cats::resetTreeCache();
		}
	}

	/** Batch operations can store tables without emitting the corresponding model save event. */
	public function onTableAfterStore(\Joomla\Event\EventInterface $event)
	{
		$table = $event->getArgument('subject');
		if ($table->getTableName() === '#__categories' && is_callable(array('flexicontent_cats', 'resetTreeCache')))
		{
			flexicontent_cats::resetTreeCache();
		}
		if ($table->getTableName() === '#__categories' && isset($this->categoryBeforeStore[$table->id]))
		{
			$previous = $this->categoryBeforeStore[$table->id];
			unset($this->categoryBeforeStore[$table->id]);
			if (!$event->getArgument('result')) return;

			$changed = (int) $previous->parent_id !== (int) $table->parent_id
				|| (int) $previous->access !== (int) $table->access
				|| (int) $previous->published !== (int) $table->published;

			// Batch stores have no later save event. A failed notification must
			// leave the model event free to retry the visibility update.
			if (!$changed || FlexicontentFinderVisibility::notify('onFinderAfterSave', array('com_categories.category', $table, false)))
			{
				FlexicontentFinderVisibility::rememberVisibility('category', $table, $changed);
			}
			return;
		}
		if (!$this->batchArticleTable || $table !== $this->batchArticleTable)
		{
			return;
		}
		$this->batchArticleTable = null;
		if (!$event->getArgument('result')) return;

		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$db->setQuery('UPDATE #__flexicontent_items_tmp AS t JOIN #__content AS c ON c.id = t.id'
			. ' SET t.access = c.access, t.language = c.language, t.modified = c.modified, t.modified_by = c.modified_by WHERE t.id = ' . (int) $table->id)->execute();
		$db->setQuery('UPDATE #__flexicontent_items_ext AS e JOIN #__content AS c ON c.id = e.item_id'
			. ' SET e.language = c.language WHERE e.item_id = ' . (int) $table->id)->execute();

		FlexicontentFinderVisibility::notify('onFinderAfterSave', array('com_content.article', $table, false));
	}


	/** Joomla's Articles manager can renumber other rows in the same category after storing the dragged articles. */
	public function onTableAfterReorder(\Joomla\Event\EventInterface $event)
	{
		$table = $event->getArgument('subject');
		if ($table->getTableName() === '#__categories' && is_callable(array('flexicontent_cats', 'resetTreeCache')))
		{
			flexicontent_cats::resetTreeCache();
		}
		if ($table->getTableName() !== '#__content' || empty($table->catid) || $this->_isInternalEvent())
		{
			return;
		}

		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$db->setQuery('UPDATE #__flexicontent_items_tmp AS t JOIN #__content AS c ON c.id = t.id'
			. ' SET t.ordering = c.ordering, t.modified = c.modified, t.modified_by = c.modified_by WHERE c.catid = ' . (int) $table->catid
			. ' AND (t.ordering <> c.ordering OR NOT (t.modified <=> c.modified) OR NOT (t.modified_by <=> c.modified_by))')->execute();
	}


	/**
	 * True while FLEXIcontent code triggers the content events itself: its own item save, state change and item view.
	 * The flag is set by FLEXIcontent code only, the request variable 'isflexicontent' is not read for it
	 *
	 * @return  bool
	 */
	private function _isInternalEvent()
	{
		return class_exists('FCModelAdmin', false) && FCModelAdmin::internalContentEvents();
	}


	/**
	 * Check a save of an article that is made through Joomla's own article form, Web Services or a batch task, and that
	 * Joomla's ACL has allowed, against the rules that the FLEXIcontent item form adds: creatable type and author quota for
	 * a new article, edit permission of the item, approval of changes and the right to change the owner for an existing one
	 *
	 * @param   Table  $item   The article record that is about to be stored
	 * @param   bool   $isNew  True for a new article
	 *
	 * @return  string  The reason why the save is refused, an empty string if it is allowed
	 */
	private function _articleSaveRefusal($item, $isNew)
	{
		$app  = Factory::getApplication();
		$user = $app->getIdentity();

		$this->_releaseAuthorQuotaLock();

		// Saves made by code without a user (command line) and by Super Users are not restricted
		if ($app->isClient('cli') || !$user || $user->authorise('core.admin')) {
			return '';
		}

		$model   = new FlexicontentModelItem();
		$user_id = (int) $user->id;
		$canEditCreator = $user->authorise('flexicontent.editcreator', 'com_flexicontent');

		if ($isNew) {
			// onContentAfterSave assigns the type of the article form, or else the first type that the user may create
			if (!$model->canCreateType()) {
				return Text::sprintf('FLEXI_NO_ACCESS_CREATE_CONTENT_OF_TYPE', Text::_('FLEXI_ANY'));
			}

			if (!$canEditCreator && !empty($item->created_by) && (int) $item->created_by !== $user_id) {
				return 'Article was not saved. Setting another user as its author needs the FLEXIcontent privilege to edit the creator';
			}

			if ($refusal = $this->_articleLanguageRefusal($user_id, isset($item->language) ? $item->language : '')) {
				return $refusal;
			}

			return $this->_authorQuotaRefusal($user_id);
		}

		// The record as it is stored now, with its FLEXIcontent type
		$record = new \flexicontent_items(Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
		$record->load((int) $item->id);

		if (!$model->canEdit($record, $user)) {
			return Text::_('FLEXI_NO_ACCESS_EDIT');
		}

		if (!$canEditCreator && (int) $item->created_by !== (int) $record->created_by) {
			return 'Article was not saved. Changing its author needs the FLEXIcontent privilege to edit the creator';
		}

		// As in the item form: the languages that the author may use (the language that the article has can be kept), and
		// the right to create items in a new main category
		if ($refusal = $this->_articleLanguageRefusal($user_id, isset($item->language) ? $item->language : '', isset($record->language) ? (string) $record->language : '')) {
			return $refusal;
		}

		if ((int) $item->catid !== (int) $record->catid && !$user->authorise('core.create', 'com_content.category.' . (int) $item->catid)) {
			return 'Article was not saved. Moving it to another category needs the right to create articles in that category';
		}

		// As in the item model: the right to edit the state is calculated for the owner and the category that will be stored
		$stored_state = (int) $record->state;
		$record->created_by = $item->created_by;
		$record->catid      = $item->catid;

		if ($model->canEditState($record, $user) || $user->authorise('flexicontent.autoapprovechanges', 'com_flexicontent')) {
			return '';
		}

		// Without that right the item form stores the changes as a new version that waits for approval, and the current version
		// stays. Joomla's form has stored the article itself by the time FLEXIcontent sees the save, so it is refused here.
		// No approval is needed with versioning off or while the item is not visible yet (draft, pending approval)
		$model->setId((int) $item->id);

		if ((int) $model->getComponentTypeParams()->get('use_versioning', 1) && $stored_state !== -3 && $stored_state !== -4) {
			return 'Article was not saved. Your changes to this article need approval, please submit them with the FLEXIcontent item form';
		}

		return '';
	}


	/**
	 * The "Languages allowed" setting of the author, for an article that is saved outside the FLEXIcontent item form
	 *
	 * @param   int          $user_id   The id of the saving user
	 * @param   string       $language  The language that is being saved
	 * @param   string|null  $stored    The language that the article has now, null for a new article
	 *
	 * @return  string  The reason why the save is refused, an empty string if it is allowed
	 */
	private function _articleLanguageRefusal($user_id, $language, $stored = null)
	{
		$language = (string) $language;
		$allowed  = $user_id > 0 ? flexicontent_db::getUserConfig($user_id)->get('langs_allowed', null) : null;
		$allowed  = !$allowed ? array() : FLEXIUtilities::paramToArray($allowed);

		if (!$allowed || $language === '' || ($stored !== null && $language === (string) $stored) || in_array($language, $allowed)) {
			return '';
		}

		return 'Article was not saved. You are not allowed to assign the language ' . htmlspecialchars($language, ENT_QUOTES, 'UTF-8') . ' to content items';
	}


	/**
	 * Author quota (maximum number of authored items) for a new article. As in the item controller, the check and the
	 * insert are kept together for concurrent saves of the same author: the lock is released in onContentAfterSave
	 *
	 * @param   int  $user_id  The id of the saving user
	 *
	 * @return  string  The reason why the save is refused, an empty string if it is allowed
	 */
	private function _authorQuotaRefusal($user_id)
	{
		$limit = $user_id > 0 ? (int) flexicontent_db::getUserConfig($user_id)->get('max_auth_limit', 0) : 0;

		if ($limit <= 0) {
			return '';
		}

		$db       = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$database = (string) $db->setQuery('SELECT DATABASE()')->loadResult();
		$lock     = $db->quote('fc_item_quota_' . substr(hash('sha256', $database . ':' . $db->getPrefix() . ':' . $user_id), 0, 40));

		if (!$db->setQuery('SELECT GET_LOCK(' . $lock . ', 5)')->loadResult()) {
			return 'Another item save is in progress. Please try again.';
		}

		$this->_author_quota_lock = $lock;

		if ((int) $db->setQuery('SELECT COUNT(id) FROM #__content WHERE created_by = ' . $user_id)->loadResult() >= $limit) {
			$this->_releaseAuthorQuotaLock();

			return Text::sprintf('FLEXI_ALERTNOTAUTH_CREATE_MORE', $limit);
		}

		return '';
	}


	/**
	 * The quoted name of the database lock that the author quota check holds until the new article is stored
	 *
	 * @var string|null
	 */
	private $_author_quota_lock = null;


	/**
	 * Release the lock of the author quota check, if this request holds it
	 */
	private function _releaseAuthorQuotaLock()
	{
		if ($this->_author_quota_lock !== null) {
			$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$db->setQuery('SELECT RELEASE_LOCK(' . $this->_author_quota_lock . ')')->loadResult();
			$this->_author_quota_lock = null;
		}
	}


	/**
	 * The stored values of the custom fields of an item, in the form of the posted "custom" array: field name => values
	 *
	 * @param   object  $model    The item model
	 * @param   int     $item_id  The id of the item
	 *
	 * @return  array
	 */
	private function _storedCustomFieldValues($model, $item_id)
	{
		$values = $model->getCustomFieldsValues((int) $item_id, 0);

		if (!$values) {
			return array();
		}

		$db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select($db->qn(array('id', 'name')))
			->from($db->qn('#__flexicontent_fields'))
			->where($db->qn('iscore') . ' = 0')
			->where($db->qn('id') . ' IN (' . implode(',', ArrayHelper::toInteger(array_keys($values))) . ')');
		$custom = array();

		foreach ($db->setQuery($query)->loadObjectList() as $field) {
			$custom[$field->name] = $values[$field->id];
		}

		return $custom;
	}



	/**
	 * Various tables. Update usage of Files in download links created via the XTD-editor file button
	 */
	private function _updateFileUsage_FcFileBtn_DownloadLinks($context, $item, $isNew, $propValues, $path = '', $depth = 0, $recorded_ids = array())
	{
		$db   = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// Do not know how to handle this case
		if (!isset($item->id)) return;

		//Factory::getApplication()->enqueueMessage("context: $context");
		if ($depth === 0) {
			$key = $context . ':' . $item->id;
			$storedLinks = $this->_stored_file_links[$key] ?? null;
			$owner = (int) ($item->created_by ?? 0);

			// A partial article save can omit the description. Rebuild its references from the saved table.
			if (in_array($context, array('com_content.article', 'com_content.form'), true))
			{
				$propValues = (array) $propValues;
				$description = $item;
				if (!isset($item->introtext, $item->fulltext))
				{
					$description = $db->setQuery('SELECT c.introtext, c.fulltext, c.created_by FROM #__content AS c WHERE c.id = ' . (int) $item->id)->loadObject() ?: $item;
				}
				// Batch moves and copies send only an after-save event. Inherited links
				// need the article owner's permission even when a file manager runs the batch.
				if ($storedLinks === null)
				{
					$newArticle = $isNew && ($this->_new_file_link_records[$item] ?? null) === $context;
					$storedLinks = $newArticle ? [] : $this->_downloadLinkFileIds([
						$description->introtext ?? '', $description->fulltext ?? '', $propValues['com_fields'] ?? [],
					]);
				}
				if (isset($this->_new_file_link_records[$item])) unset($this->_new_file_link_records[$item]);
				$owner = (int) ($description->created_by ?? $owner);
				foreach (array('introtext', 'fulltext') as $property)
				{
					if (isset($description->$property)) $propValues[$property] = $description->$property;
				}
			}
			// Links that are already recorded for this record are kept, whoever saves it
			$query = $db->getQuery(true)
				->select($db->qn('file_id'))
				->from($db->qn('#__flexicontent_file_usage'))
				->where($db->qn('id') . ' = ' . $db->q($item->id))
				->where($db->qn('context') . ' = ' . $db->q($context));
			$recorded_ids = array_map('intval', $db->setQuery($query)->loadColumn() ?: array());

			// First delete existing usage
			$query = $db->getQuery(true)
				->delete($db->qn('#__flexicontent_file_usage'))
				->where($db->qn('id') . ' = ' . $db->q($item->id))
				->where($db->qn('context') . ' = ' . $db->q($context));
			$db->setQuery($query)->execute();
			//Factory::getApplication()->enqueueMessage($query);

			$this->_file_link_rule = array(
				'stored' => $storedLinks,
				'owner'  => $owner,
			);
			unset($this->_stored_file_links[$key]);
		}

		if ($propValues) foreach ($propValues as $prop => $value) {
			// Do not know how to handle / cannot handle these cases
			if (!isset($item->id) || !is_string($prop)) {
				continue;
			}
			//Factory::getApplication()->enqueueMessage($path . $prop . '<br>');

			// Do not search text property, instead we will search text and introtext
			if ($context === 'com_content.article' && $prop === 'text') {
				continue;
			}

			if (!is_string($value)) {
				if (is_array($value) && $depth <= 3) {
					$this->_updateFileUsage_FcFileBtn_DownloadLinks($context, $item, $isNew, $value, $path . $prop . '.', $depth + 1, $recorded_ids);
				}
				continue;
			}

			$matches = array();
			$regexp_PHP_NONSEF = "[ \t\n\r]+href=\"((http:\/\/|https:\/\/)?([^\"]*)index.php\?([^\"]*))\"";
			preg_match_all('/' . $regexp_PHP_NONSEF . '/', $value, $matches);

			$cnt = $matches ? count($matches[0]) : 0;
			if ($cnt) {
				//Factory::getApplication()->enqueueMessage('<pre>'.htmlspecialchars(print_r($matches, true), ENT_COMPAT, 'UTF-8').'</pre>');

				for ($i = 0; $i < $cnt; $i++) {
					parse_str(html_entity_decode($matches[4][$i]), $vars);

					if (
						!empty($vars['option']) && !empty($vars['task']) && !empty($vars['id']) &&
						$vars['option'] === 'com_flexicontent' && $vars['task'] === 'download_file'
					) {
						// A usage row lets the viewers of this record download the file, so a new one
						// is added only for a file that the saving user may already use in the file manager
						$file_id = is_scalar($vars['id']) ? (int) $vars['id'] : 0;

						if ($file_id <= 0 || (!in_array($file_id, $recorded_ids, true) && !$this->_mayRecordFileLink($file_id))) {
							continue;
						}

						//Factory::getApplication()->enqueueMessage('FOUND');
						$query = $db->getQuery(true)
							->insert($db->qn('#__flexicontent_file_usage'))
							->columns(array(
								$db->qn('id'),
								$db->qn('context'),
								$db->qn('file_id'),
								$db->qn('prop'),
							))
							->values(
								$db->q($item->id) . ', ' .
									$db->q($context) . ', ' .
									$db->q($file_id) . ', ' .
									$db->q($path . $prop)
							);

						try {
							$db->setQuery($query)->execute();
						} catch (Exception $e) {
							continue;
						}
					}
					//Factory::getApplication()->enqueueMessage('<pre>'.htmlspecialchars(print_r($vars, true), ENT_COMPAT, 'UTF-8').'</pre>');
				}
			}
		}
	}


	/**
	 * File ids linked in the stored copy of a record, taken just before the record is saved
	 *
	 * @var array  context:id => int[]
	 */
	private $_stored_file_links = array();

	/** New articles have no id at before-save time. Match the same table object after it is stored. */
	private $_new_file_link_records;

	/**
	 * The stored links and the owner of the record whose saved values are being walked
	 *
	 * @var array
	 */
	private $_file_link_rule = array('stored' => null, 'owner' => 0);


	/**
	 * Find the file ids of the download links inside a value, strings are searched, arrays and objects are walked
	 *
	 * @param   mixed  $value  The value
	 * @param   int    $depth  The current depth
	 *
	 * @return  int[]
	 */
	private function _downloadLinkFileIds($value, $depth = 0)
	{
		$ids = array();

		if (is_array($value) || is_object($value)) {
			if ($depth <= 4) {
				foreach ((array) $value as $v) {
					$ids = array_merge($ids, $this->_downloadLinkFileIds($v, $depth + 1));
				}
			}

			return $ids;
		}

		if (!is_string($value) || $value === '') {
			return $ids;
		}

		// Parameters of a registry column are stored as JSON, in which the quotes and slashes of a link are escaped
		$decoded = $depth <= 4 && ($value[0] === '{' || $value[0] === '[') ? json_decode($value, true) : null;

		if (is_array($decoded)) {
			return $this->_downloadLinkFileIds($decoded, $depth + 1);
		}

		$matches = array();
		preg_match_all('/[ \t\n\r]+href="((http:\/\/|https:\/\/)?([^"]*)index.php\?([^"]*))"/', $value, $matches);

		foreach ($matches[4] as $query_string) {
			parse_str(html_entity_decode($query_string), $vars);

			if (
				!empty($vars['option']) && !empty($vars['task']) && !empty($vars['id']) &&
				$vars['option'] === 'com_flexicontent' && $vars['task'] === 'download_file' && is_scalar($vars['id']) && (int) $vars['id'] > 0
			) {
				$ids[] = (int) $vars['id'];
			}
		}

		return $ids;
	}


	/**
	 * Remember which files the stored copy of a record links to, before the record is saved
	 *
	 * @param   string   $context  The context
	 * @param   object   $item     The record that is about to be saved
	 * @param   boolean  $isNew    Is new record
	 *
	 * @return  void
	 */
	private function _rememberStoredFileLinks($context, $item, $isNew)
	{
		if ($isNew && in_array($context, ['com_content.article', 'com_content.form'], true) && $item instanceof \Joomla\CMS\Table\Table) {
			$this->_new_file_link_records ??= new \WeakMap();
			$this->_new_file_link_records[$item] = $context;
		}
		if ($isNew || !is_string($context) || !($item instanceof \Joomla\CMS\Table\Table) || empty($item->id) || !is_scalar($item->id)) {
			return;
		}

		try {
			$stored = clone $item;

			if (!$stored->load($item->id)) {
				return;
			}

			// Only the columns of the table: the copy still carries any other value that was bound to the record for this save
			$values  = get_object_vars($stored);
			$columns = method_exists($stored, 'getFields') ? (array) $stored->getFields() : array();
			$ids     = $this->_downloadLinkFileIds($columns ? array_intersect_key($values, $columns) : $values);

			// Read both field systems before Joomla writes the submitted custom values.
			if ($context === 'com_content.article' || $context === 'com_content.form') {
				$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$query = $db->getQuery(true)
					->select($db->qn('value'))
					->from($db->qn('#__flexicontent_fields_item_relations'))
					->where($db->qn('item_id') . ' = ' . (int) $item->id);
				$ids = array_merge($ids, $this->_downloadLinkFileIds($db->setQuery($query)->loadColumn() ?: array()));
				$query = 'SELECT v.value FROM #__fields_values AS v JOIN #__fields AS f ON f.id = v.field_id'
					. ' WHERE f.context = ' . $db->quote('com_content.article') . ' AND v.item_id = ' . $db->quote((string) $item->id);
				$ids = array_merge($ids, $this->_downloadLinkFileIds($db->setQuery($query)->loadColumn() ?: array()));

				// A link that waits in a version which is not approved yet was written by the author of that version.
				// The user who approves the version posts the same text, and that does not make it a link of that user
				$query = 'SELECT v.value FROM #__flexicontent_items_versions AS v WHERE v.item_id = ' . (int) $item->id
					. ' AND v.version > ' . (isset($stored->version) && is_scalar($stored->version) ? (int) $stored->version : 0);
				$ids = array_merge($ids, $this->_downloadLinkFileIds($db->setQuery($query)->loadColumn() ?: array()));
			}
		} catch (\Throwable $e) {
			return;
		}

		$this->_stored_file_links[$context . ':' . $item->id] = array_values(array_unique($ids));
	}


	/**
	 * Check that a download link without a usage row may get one in the save that is running
	 *
	 * @param   int  $file_id  The id of the file
	 *
	 * @return  bool
	 */
	private function _mayRecordFileLink($file_id)
	{
		if (!$this->_canLinkFile($file_id)) {
			return false;
		}

		// The link is added by this save, or the stored copy of the record is not known
		if (!is_array($this->_file_link_rule['stored']) || !in_array((int) $file_id, $this->_file_link_rule['stored'], true)) {
			return true;
		}

		// The link was stored earlier and has no usage row: it was refused when it was added. Another user saving the record
		// does not grant it, unless the owner of the record may link the file too
		$owner = $this->_file_link_rule['owner'] > 0 ? $this->_getUserById($this->_file_link_rule['owner']) : null;

		return $owner && !empty($owner->id) && $this->_canLinkFile($file_id, $owner);
	}


	/**
	 * Load a user
	 *
	 * @param   int  $id  The id of the user
	 *
	 * @return  \Joomla\CMS\User\User|null
	 */
	private function _getUserById($id)
	{
		try {
			return Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById((int) $id);
		} catch (\Throwable $e) {
			return null;
		}
	}


	/**
	 * Check that the current user may add a download link of a file to a record,
	 * these are the users for which the direct download of the file is always allowed: file managers and the uploader of the file
	 *
	 * @param   int  $file_id  The id of the file
	 *
	 * @return  bool
	 */
	private function _canLinkFile($file_id, $user = null)
	{
		$user = $user ?: Factory::getApplication()->getIdentity();

		if (!$user || !$user->id) {
			return false;
		}

		if ($user->authorise('core.admin', 'com_flexicontent') || $user->authorise('flexicontent.viewallfiles', 'com_flexicontent')) {
			return true;
		}

		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select($db->qn('uploaded_by'))
			->from($db->qn('#__flexicontent_files'))
			->where($db->qn('id') . ' = ' . (int) $file_id);
		$uploaded_by = $db->setQuery($query)->loadResult();

		return $uploaded_by !== null && (int) $uploaded_by === (int) $user->id;
	}


	/**
	 * An article got another category in Joomla (article form, batch move, Web Services): replace the category of before
	 * in the category assignments of the item. Its other categories stay
	 *
	 * @param   int  $id     The id of the article
	 * @param   int  $catid  The category that is stored now
	 *
	 * @return  void
	 */
	private function _replaceMainCategory($id, $catid)
	{
		$db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$id    = (int) $id;
		$catid = (int) $catid;

		// The temporary item data are updated after this, they still have the category of before
		$old_catid = (int) $db->setQuery('SELECT catid FROM #__flexicontent_items_tmp WHERE id = ' . $id)->loadResult();

		if (!$old_catid || !$catid || $old_catid === $catid) {
			return;
		}

		$assignments = '#__flexicontent_cats_item_relations';

		if (!$db->setQuery('SELECT COUNT(*) FROM ' . $assignments . ' WHERE itemid = ' . $id . ' AND catid = ' . $catid)->loadResult()) {
			$db->setQuery('INSERT INTO ' . $assignments . ' (catid, itemid) VALUES (' . $catid . ', ' . $id . ')')->execute();
		}

		$db->setQuery('DELETE FROM ' . $assignments . ' WHERE itemid = ' . $id . ' AND catid = ' . $old_catid)->execute();
	}


	/**
	 * After save event.
	 *
	 * @param   string   $context  The context
	 * @param   Table    $item     The table
	 * @param   boolean  $isNew    Is new item
	 * @param   array    $data     The validated data
	 *
	 * @return  boolean
	 *
	 * @since   3.2.0
	 */
	public function onContentAfterSave($context, $item, $isNew, $data = array())
	{
		// Workaround for wrong event triggering bug in Advanced module manager 7.x (up to at least version 7.9.2)
		if ($context === 'com_advancedmodules.module') {
			return $this->onExtensionAfterSave($context, $item, $isNew);
		}


		/**
		 * Various tables. Update usage of Files in download links created via the XTD-editor file button
		 */
		$this->_updateFileUsage_FcFileBtn_DownloadLinks($context, $item, $isNew, $data);

		if ($context !== 'com_content.article' && $context !== 'com_content.form') {
			return true;
		}

		// An article save can add, move or clear a publication date after the tree was cached.
		// Clear just the tree group across languages, including for FLEXIcontent saves.
		if (defined('FLEXI_CACHE') && FLEXI_CACHE) {
			self::categoryTreeCache()->clean();
		}

		if ($this->_isInternalEvent()) {
			return true;
		}

		// The new article is stored, the author quota check of onContentBeforeSave is complete
		$this->_releaseAuthorQuotaLock();

		/**
		 * Call 'flexicontent' items model to update flexicontent item data: fields, version data, temporary data
		 */

		$this->_loadFcHelpersAndLanguage();

		$app  = Factory::getApplication();

		if (!$isNew) {
			$this->_replaceMainCategory($item->id, $item->catid);
		}

		// Joomla's batch copy and batch move fire this event themselves: without the before save event, and with the values
		// of Joomla's custom fields as its data instead of the article. There is no article data to give to the item model
		// then, and the article parameters that an earlier save has left in the session are not the ones of this record.
		// Only the temporary item data of the article's category are updated, as after every save
		if (!$isNew && empty($data['id'])) {
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/models/items.php';
			$items_model = new FlexicontentModelItems();
			$items_model->updateItemCountingData(false, $item->catid);

			return true;
		}

		// Needed for new items, since now an item has been created
		$data['id'] = $isNew ? $item->id : $data['id'];

		// Joomla resolved form defaults before firing this event. Reuse the saved values.
		foreach (array('created_by', 'created') as $column) {
			if (isset($item->$column)) {
				$data[$column] = $item->$column;
			}
		}

		// Approve new version by default, Note: this is just the default value , ACL will decide real value
		$data['vstate'] = 2;

		// RAW (flexicontent) Custom fields data, validation will be done by each field
		$data['custom'] = $app->input->post->get('custom', null, 'array');

		// The FLEXIcontent box of the article form posts the field values as "custom" and always posts "unique_tmp_itemid".
		// A save that posted neither (Web Services, a form without that box) did not submit any field values
		$custom_posted = $data['custom'] !== null || $app->input->post->get('unique_tmp_itemid', null, 'cmd') !== null;
		$data['custom'] = is_array($data['custom']) ? $data['custom'] : array();


		// ***
		// *** Load item and its fields and its type parameters
		// ***

		$cparams = ComponentHelper::getParams('com_flexicontent');
		$default_type_id = $cparams->get('jarticle_form_typeid', 1);

		// Get current type_id of the item
		if (!$isNew) {
			$record = new \flexicontent_items(Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
			$record->load($data['id']);
			$data['type_id'] = $record->type_id;
		}

		// Get model and set default type if type not set already (new item or existing item with no type)
		$model = new FlexicontentModelItem();

		if (empty($data['type_id'])) {
			$types = flexicontent_html::getTypesList($type_ids = false, $check_perms = true, $published = true);
			$default_type = isset($types[$default_type_id])
				? $types[$default_type_id]
				: reset($types);
			$data['type_id'] = $default_type->id;
			$model->setId($data['id'], $data['catid'], $data['type_id']);
		}

		// These are joomla tag ids, and not fc tag ids, so unset them, until we get a more complete solution
		$tags_tmp = isset($data['tags']) ? $data['tags'] : null;
		unset($data['tags']);

		// No field values were submitted: the stored values are given to the model, like it does itself for the fields that
		// a form does not show. An empty list would make it clear every field that the user may edit
		if (!$isNew && !$custom_posted) {
			$data['custom'] = $this->_storedCustomFieldValues($model, $data['id']);
			$model->changedCustomFields = array();
		}

		// Save FLEXIcontent item, using the provided data. The model marks its own save as internal:
		// that mark must not last longer, a following save of this request is checked and synchronised too
		$was_internal = FCModelAdmin::internalContentEvents();

		try {
			$model->store($data);
		} finally {
			FCModelAdmin::internalContentEvents($was_internal);
		}

		// Replace FC tag assignments with Joomla tag assignments
		$model->mergeJTagsAssignments($_item = null, $_jtags = null, $_replaceTags = true);

		// Revert changes to data
		unset($data['vstate']);
		unset($data['custom']);
		unset($data['type_id']);
		$data['id'] = $isNew ? 0 : $data['id'];  // restore ID to zero for new items
		$data['tags'] = $tags_tmp;   // restore joomla tag ids

		//***
		//*** Call backend 'flexicontent' items model to update flexicontent temporary data
		//***

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/models/items.php';
		$items_model = new FlexicontentModelItems();
		$items_model->updateItemCountingData(false, $item->catid);


		//***
		//*** Maintain flexicontent-specific article parameters
		//***

		$item_params = Factory::getApplication()->getSession()->get('flexicontent.item.data', null, 'flexicontent');

		if ($item_params) {
			$record = new \flexicontent_items(Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
			$record->load($item->id);
			$record->bind($item_params);
			$record->store();
		}

		return true;
	}



	// ***
	// *** UTILITY FUNCTIONS
	// ***

	public function _getLastCheckTime($workname = '')
	{
		return time();
	}


	private function _loadFcHelpersAndLanguage()
	{
		Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR);
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_items.php';

		require_once(JPATH_ADMINISTRATOR . '/components/com_flexicontent/defineconstants.php');
		require_once(JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.fields.php');
		require_once(JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.helper.php');
		require_once(JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.categories.php');
		require_once(JPATH_SITE . '/components/com_flexicontent/helpers/permission.php');

		// The site and the back end have their own item model. Web Services have no FLEXIcontent files (JPATH_BASE is the
		// "api" folder there): they save articles with Joomla's back-end article model, the back-end item model goes with it
		$base = Factory::getApplication()->isClient('api') ? JPATH_ADMINISTRATOR : JPATH_BASE;

		require_once $base . '/components/com_flexicontent/models/item.php';
	}


	private function _addfavs($type, $item_ids, $user_id)
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		if (!is_array($item_ids)) {
			$obj = new stdClass();
			$obj->itemid = (int)$item_ids;
			$obj->userid = (int)$user_id;
			$obj->type   = (int)$type;

			return $db->insertObject('#__flexicontent_favourites', $obj);
		} elseif (!empty($item_ids)) {
			$vals = array();
			foreach ($item_ids as $item_id) $vals[] = ''
				. '('
				. ((int)$item_id)  . ', '
				. ((int)$user_id)  . ', '
				. ((int)$type)
				. ')';
			$query = 'INSERT INTO #__flexicontent_favourites'
				. ' (itemid, userid, type) VALUES ' . implode(',', $vals);
			$db->setQuery($query)->execute();
		}
	}


	// Method to execute a task when an action on a value is performed
	public function onFieldValueAction_FC(&$field, $item, $value_order, $config)
	{
		$handled_types = array('file', 'weblink');

		if (!in_array($field->field_type, $handled_types)) {
			return;
		}

		//echo '<pre>' . get_class($this) . '::' . __FUNCTION__ . "()\n\n"; print_r($config); echo '</pre>'; die('TEST code reached exiting');

		/**
		 * false is failure, indicates abort further actions
		 * true is success
		 * null is no work done
		 */
		return null;
	}


	private function _setExecConfig()
	{
		// Display fatal errors, warnings, notices
		error_reporting(E_ERROR || E_WARNING || E_NOTICE);
		ini_set('display_errors', 1);

		// Try to increment some limits
		@set_time_limit(3600);   // try to set execution time 60 minutes
		ignore_user_abort(true); // continue execution if client disconnects

		// Try to increment memory limits
		$memory_limit	= trim(@ini_get('memory_limit'));
		if ($memory_limit) {
			switch (strtolower(substr($memory_limit, -1))) {
				case 'm':
					$memory_limit = (int)substr($memory_limit, 0, -1) * 1048576;
					break;
				case 'k':
					$memory_limit = (int)substr($memory_limit, 0, -1) * 1024;
					break;
				case 'g':
					$memory_limit = (int)substr($memory_limit, 0, -1) * 1073741824;
					break;
				case 'b':
					switch (strtolower(substr($memory_limit, -2, 1))) {
						case 'm':
							$memory_limit = (int)substr($memory_limit, 0, -2) * 1048576;
							break;
						case 'k':
							$memory_limit = (int)substr($memory_limit, 0, -2) * 1024;
							break;
						case 'g':
							$memory_limit = (int)substr($memory_limit, 0, -2) * 1073741824;
							break;
						default:
							break;
					}
					break;
				default:
					break;
			}
			if ($memory_limit < 16 * 1024 * 1024) @ini_set('memory_limit', '16M');
			if ($memory_limit < 32 * 1024 * 1024) @ini_set('memory_limit', '32M');
			if ($memory_limit < 64 * 1024 * 1024) @ini_set('memory_limit', '64M');
			if ($memory_limit < 128 * 1024 * 1024) @ini_set('memory_limit', '128M');
			if ($memory_limit < 256 * 1024 * 1024) @ini_set('memory_limit', '256M');
		}
	}
}
