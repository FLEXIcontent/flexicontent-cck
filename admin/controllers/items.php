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

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailHelper;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentControllerBaseAdmin' => JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'base' . DS . 'baseadmin.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

/**
 * FLEXIcontent Items Controller
 *
 * NOTE: -Only- if this controller is needed by frontend URLs, then create a derived controller in frontend 'controllers' folder
 *
 * @since 3.3
 */
class FlexicontentControllerItems extends FlexicontentControllerBaseAdmin
{
	private const BATCH_COPY_LIMIT = 20;

	var $records_dbtbl  = 'content';
	var $records_jtable = 'flexicontent_items';

	var $record_name = 'item';
	var $record_name_pl = 'items';

	var $_NAME = 'ITEM';
	var $record_alias = 'alias';

	var $runMode = 'standalone';

	var $exitHttpHead = null;
	var $exitMessages = array();
	var $exitLogTexts = array();
	var $exitSuccess  = true;

	// Only allow specific tasks in frontend. That have been reviewed for being both VALID and SAFE in frontend
	var $FE_tasks_proxied = array(
		'add', 'edit', 'save', 'cancel',
		'remove', 'approval',
		'apply_type', 'apply', 'apply_ajax',
		'download', 'download_file', 'download_files', 'download_tree', 'weblink',
		'save2new', 'save2copy', 'save_a_preview',
		'field_set_value',
		'getversionlist',
		'setversionkeep',
	);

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

		if (\Joomla\CMS\Factory::getApplication()->isClient('site'))
		{
			$task = $this->input->get('task', '', 'cmd');

			if (!in_array($task, $this->FE_tasks_proxied))
			{
				throw new Exception('Direct usage of this controller is not allowed in frontend. Task: ' . $task, 403);
			}

			// Since we are in frontend we need to manually load the backend language files, (english and then  override with current language)
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', true);
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, null, true);
		}

		/**
		 * Register task aliases
		 */
		$this->registerTask('apply_type',   'save');
		$this->registerTask('save_a_preview', 'save');

		if (\Joomla\CMS\Factory::getApplication()->isClient('site'))
		{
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

		// Note: canManage, is not applicable for items manager, more specific ACL should be used
		$this->canManage = false;
	}

	/** Offer an edit link. The recipient must still sign in and have permission to edit. */
	public function collaborate()
	{
		$app = Factory::getApplication();
		$user = $app->getIdentity();
		if (!$app->isClient('administrator') || !$user->id
			|| !ComponentHelper::getParams('com_flexicontent')->get('enable_collaboration_email', 0))
		{
			throw new \RuntimeException(Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
		}

		$id = $this->input->getInt('id');
		$model = $this->getModel($this->record_name);
		$item = $id ? $model->getRecord($id) : null;
		if (!$item || (int) $item->id !== $id || !$model->canEdit($item))
		{
			throw new \RuntimeException(Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
		}

		$session = $app->getSession();
		$key = 'com_flexicontent.collaborate.' . $id;
		$email = $notes = '';
		$subject = Text::sprintf('FLEXI_COLLABORATE_SUBJECT', $item->title);
		if ($this->input->getMethod() === 'POST')
		{
			if (!Session::checkToken('post'))
			{
				throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
			}

			$post = $this->input->post;
			$email = trim($post->getString('mailto'));
			$subject = trim($post->getString('subject'));
			$notes = $post->getString('desc');
			$opened = (int) $session->get($key, 0);
			$session->remove($key);

			if (!$opened || time() - $opened < 2 || !MailHelper::isEmailAddress($email)
				|| $subject === '' || preg_match('/[\r\n]/', $email . $subject))
			{
				$app->enqueueMessage(Text::_('FLEXI_COLLABORATE_CHECK_INPUT'), 'warning');
			}
			else
			{
				$link = Uri::base() . 'index.php?option=com_flexicontent&view=item&task=items.edit&id=' . $id;
				$body = Text::sprintf('FLEXI_COLLABORATE_EMAIL_MSG', $user->name, $app->get('sitename'), $link) . "\n\n" . $notes;
				try
				{
					$mail = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
					$mail->addRecipient($email);
					$mail->addReplyTo($user->email, $user->name);
					$mail->setSubject($subject);
					$mail->setBody($body);
					$sent = $mail->send();
				}
				catch (\Throwable $e)
				{
					$sent = false;
				}

				if ($sent === true)
				{
					echo '<p class="alert alert-success">' . Text::_('FLEXI_COLLABORATE_EMAIL_SENT') . '</p>';
					return;
				}

				$app->enqueueMessage(Text::_('FLEXI_COLLABORATE_EMAIL_NOT_SENT'), 'warning');
			}
		}

		$session->set($key, time());
		require dirname(__DIR__) . '/views/item/tmpl/common/collaborate.php';
	}



	/**
	 * Logic to set a record as up-to-date
	 *
	 * @return void
	 *
	 * @since 4.1
	 */
	public function set_uptodate()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$app     = \Joomla\CMS\Factory::getApplication();
		$db      = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$cid = $this->input->get('cid', array(), 'array');
		$cid = ArrayHelper::toInteger($cid);

		// Check access: only items that the user can edit
		$record_model = $this->getModel($this->record_name);
		$cid_noauth = array();

		foreach ($cid as $i => $_id)
		{
			$record = $_id ? $record_model->getRecord($_id) : null;

			if (!$record || (int) $record->id !== (int) $_id || !$record_model->canEdit($record))
			{
				$cid_noauth[] = $_id;
				unset($cid[$i]);
			}
		}

		if (count($cid_noauth))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK') . ': ' . implode(',', $cid_noauth), 'warning');
		}

		if (!count($cid))
		{
			$app->setHeader('status', '403 Forbidden', true);
			$this->setRedirect($this->returnURL);

			return;
		}

		$values = array('set_uptodate' => 1, 'clear_uptodate' => 0);
		$value  = ArrayHelper::getValue($values, $this->task, 0, 'int');

		$query = $db->getQuery(true)
			->update('#__flexicontent_items_ext')
			->set($db->qn('is_uptodate') . ' = ' . (int) $value)
			->where($db->qn('item_id') . ' IN (' . implode(',', $cid) . ')');
		$db->setQuery($query)->execute();

		$message = $value == 1
			? \Joomla\CMS\Language\Text::_('FLEXI_N_ITEMS_SET_UPTODATE', count($cid))
			: \Joomla\CMS\Language\Text::_('FLEXI_N_ITEMS_CLEAR_UPTODATE', count($cid));
		$this->setRedirect($this->returnURL, $message);
	}

	/**
	 * Logic to save a record
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function save()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$app     = \Joomla\CMS\Factory::getApplication();
		$db      = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$config  = \Joomla\CMS\Factory::getApplication()->getConfig();
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$perms   = FlexicontentHelperPerm::getPerm();
		$isSite  = $app->isClient('site');

		$CFGsfx  = $isSite ? '_fe' : '_be';

		$ctrl_task = $isSite
			? 'task='
			: 'task=' . $this->record_name_pl . '.';
		$original_task = $this->task;

		// Retrieve form data these are subject to basic filtering
		$data   = $this->input->post->get('jform', array(), 'array');  // Unfiltered data, (Core Fields) validation will follow via jform
		$custom = $this->input->post->get('custom', array(), 'array');  // Unfiltered data, (Custom Fields) validation will be done onBeforeSaveField() of every field
		$jfdata = $this->input->post->get('jfdata', array(), 'array');  // Unfiltered data, (Core Fields) validation can be done via same jform as main data

		// Set into model: id (needed for loading correct item), and type id (e.g. needed for getting correct type parameters for new items)
		$data['id'] = (int) $data['id'];
		$isnew = $data['id'] == 0;
		$form_id = $data['id'];  // The item that the form was opened for, also when a copy of it is saved

		// Extra steps before creating the model
		if ($isnew)
		{
			// Nothing needed
		}

		// Get the model
		$model = $this->getModel($this->record_name);

		// Make sure is is correct and then populate state
		$model->setId($data['id'], null, $isnew && !empty($data['type_id']) ? (int) $data['type_id'] : null);
		$model->getState();

		// Load the record
		$record = $model->getItem($data['id'], $check_view_access = false, $no_cache = true, $force_version = 0);

		// The posted form replaces the data that an earlier, refused save may have left in the session
		$model->clearFormData();


		/**
		 * Check if user can change item type, and other fields. Get component + type parameters
		 * ignoring modified type for existing and only using it for new items
		 * Note: Providing $force_type_id is not really needed, as the model should do it anyway
		 */
		$force_type_id = !$isnew ? $model->get('type_id') : (int) $data['type_id'];
		$params = new \Joomla\Registry\Registry( $model->getComponentTypeParams($force_type_id) );

		if (! (int) $params->get('usetitle' . $CFGsfx, 1) && (int) $params->get('auto_title', 0))
			unset($data['title']);

		if (! (int) $params->get('usealias' . $CFGsfx, 1))
			unset($data['alias']);

		if (! in_array((int) $params->get('uselang' . $CFGsfx, 1), array(1,2)))
			unset($data['language']);

		if (! (int) $params->get('useaccess' . $CFGsfx, 1))
			unset($data['access']);

		if (! (int) $params->get('usefeatured' . $CFGsfx, ($isSite ? 0 : 1)))   // Below, We will clear this flag, If user can-not set featured categories
			unset($data['featured']);

		if (! (int) $params->get('usestate' . $CFGsfx, 1))
			unset($data['state']);


		/**
		 * Note: unsetting 'type_id' for new items is always off because it is meaningless
		 * Unsetting type_id has an effect for existing items only
		 * For new items model will use $data['type_id'] as default value if this is posted
		 * and if default category is not configured for this type then a validation error will occur bellow
		 */
		if (!$isnew && ! (int) $params->get('usetype' . $CFGsfx, ($isSite ? 0 : 1)))
			unset($data['type_id']);

		/**
		 * Note: unsetting 'catid' for new items will cause a validation error will occur below
		 * this will happen if a default category is not configured for current item type
		 */
		if (! (int) $params->get('usemaincat' . $CFGsfx, 1))
			unset($data['catid']);

		/**
		 * Due to legacy configuration, hidding main description text is done via a single parameter instead of 2 like the others above
		 */
		$hide = (int) $params->get('hide_maintext', 0);
		if ($hide === 1 || ($hide === 2 && $isSite) || ($hide === 3 && !$isSite))
			unset($data['text']);


		/**
		 * Make sure type is set into the given data,
		 * And if type was not given, use the type from model
		 * Then get AGAIN the component + type parameters
		 */
		$data['type_id'] = empty($data['type_id']) ? $model->get('type_id') : (int) $data['type_id'];
		$params = new \Joomla\Registry\Registry( $model->getComponentTypeParams($data['type_id']) );


		/**
		 * Task save2copy needs to be handled slightly differently.
		 */
		if ($this->task === 'save2copy')
		{
			// Check-in the original row.
			if ($model->checkin($data['id']) === false)
			{
				// Check-in failed
				$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('JLIB_APPLICATION_ERROR_CHECKIN_FAILED', $model->getError()), 'error');

				// Set the POSTed form data into the session, so that they get reloaded
				$this->_keepFormData($form_id, $data, $custom, $jfdata, substr($this->input->get('unique_tmp_itemid', '', 'string'), 0, 1000));

				// Skip redirection back to return url if inside a component-area-only view, showing error using current page, since usually we are inside a iframe modal
				if ($this->input->getCmd('tmpl') !== 'component')
				{
					$this->setRedirect($this->returnURL);
				}

				if ($this->input->get('fc_doajax_submit'))
				{
					jexit(flexicontent_html::get_system_messages_html(false, false));
				}
				else
				{
					return false;
				}
			}

			// Reset the ID, the multilingual associations and then treat the request as for Apply.
			$isnew = 1;
			$model->copiedFieldValues = $model->getCustomFieldsValues((int) $data['id'], 0);  // For the fields that are not in the form
			$data['id'] = 0;
			$data['language'] = isset($data['language']) ? $data['language'] : $model->get('language');
			$data['associations'] = array();
			$this->task = 'apply';

			// Keep existing model data (only clear ID)
			$model->set('id', 0);
			$model->setProperty('_id', 0);
			$model->setState('item.id', 0);
		}

		// The apply_ajax task is treat same as apply (also same redirection in case that AJAX submit is skipped)
		elseif ($this->task === 'apply_ajax')
		{
			$this->task = 'apply';
		}


		// For frontend merge the active menu parameters
		if ($isSite)
		{
			$menu = $app->getMenu()->getActive();

			if ($menu)
			{
				$params->merge($menu->getParams());
			}

			// Get some needed parameters
			$submit_redirect_url_fe = $params->get('submit_redirect_url_fe', '');
			$dolog = $params->get('print_logging_info');

			// We use some strings from administrator part, load english language file
			// for 'com_flexicontent' component then override with current language file
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', true);
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, null, true);
		}

		// Get some flags this will also trigger item loading if not already loaded
		$isOwner = $model->get('created_by') == $user->get('id');

		// Unique id for new items, needed by some fields for temporary data
		$unique_tmp_itemid = $this->input->get('unique_tmp_itemid', '', 'string');
		$unique_tmp_itemid = substr($unique_tmp_itemid, 0, 1000);


		/**
		 * Some default values (further checks for these will be done later)
		 */

		// Auto title for some content types, set it to pass validation. NOTE real value will be created via onBeforeSaveField event
		if ($params->get('auto_title', 0))
		{
			$data['title'] = (int) $data['id'];  // Item id or ZERO for new items
		}

		// Check of empty tags, (later we will check if these are allowed to be changed or they were not shown !)
		if (!isset($data['tag']))
		{
			$data['tag'] = array();
		}

		// Check of empty categories, (later we will check if these are allowed to be changed or they were not shown !)
		if (!isset($data['cid']))
		{
			$data['cid'] = array();
		}


		/**
		 * Check for zero tags posted (also considering if tags editing is permitted to current user)
		 */

		// Only an editable tag picker can clear assignments. The model accepts both keys.
		$tags_editable = (int) $params->get($isSite ? 'usetags_fe' : 'usetags_be', 1) === 1;

		if (!$perms->CanUseTags || !$tags_editable)
		{
			unset($data['tag'], $data['tags']);
		}


		/**
		 * ENFORCE can change category ACL perms
		 */

		// Per content type change category permissions
		$current_type_id  = $isnew ? (int) $data['type_id'] : (int) $model->get('type_id');
		$CanChangeFeatCat = $user->authorise('flexicontent.change.cat.feat', 'com_flexicontent.type.' . $current_type_id);
		$CanChangeSecCat  = $user->authorise('flexicontent.change.cat.sec', 'com_flexicontent.type.' . $current_type_id);
		$CanChangeCat     = $user->authorise('flexicontent.change.cat', 'com_flexicontent.type.' . $current_type_id);

		$AutoApproveChanges = $perms->AutoApproveChanges;

		$canchange_featcat = $perms->MultiCat && $CanChangeFeatCat;
		$canchange_seccat  = $perms->MultiCat && $CanChangeSecCat;

		// Clear featured flag
		if (!$CanChangeFeatCat) unset($data['featured']);

		$featured_parent = (int) $params->get('featured_cats_parent', 0);
		$existing_cats = $isnew ? array() : (array) $model->get('categories');
		$can_select_featured = $canchange_featcat && (int) $params->get('show_featcats' . $CFGsfx, 2) !== 0;
		$wanted = $can_select_featured ? (array) ($data['featured_cid'] ?? array()) : $existing_cats;
		$featured_tree = array();
		$data['featured_cid'] = array();
		if ($featured_parent && isset($GLOBALS['globalcats'][$featured_parent]))
		{
			$featured_tree = flexicontent_cats::getCategoriesTree(0, $featured_parent, 0);
			$featured_ids = array_keys($featured_tree);
			if ($params->get('featured_cats_parent_disable', 1) && !in_array($featured_parent, $existing_cats))
			{
				$featured_ids = array_diff($featured_ids, array($featured_parent));
			}
			$data['featured_cid'] = array_values(array_intersect(ArrayHelper::toInteger($wanted), $featured_ids));
		}

		/**
		 * Enforce maintaining secondary categories if user is not allowed to change / set secondary cats
		 * NOTE: This DOES NOT ENFORCE SUBMIT MENU category configuration, this is done later by the model store()
		 */

		$show_seccats = (int) $params->get('show_seccats' . $CFGsfx, 2);

		if (!$canchange_seccat || $show_seccats === 0)
		{
			unset($data['cid']);

			// For new item use default secondary categories from type configuration
			if ($isnew)
			{
				$data['cid'] = $params->get('cid_default');
			}

			// Filter featured cats out of secondary cats
			else
			{
				$sec_cid = array();

				// User cannot change secondary categories, reset them, excluding featured cats and existing (possibly changed) main category
				foreach ($model->get('cats') as $item_cat)
				{
					if (!isset($featured_tree[$item_cat]) && $item_cat != $model->get('catid'))
					{
						$sec_cid[] = $item_cat;
					}
				}

				$data['cid'] = $sec_cid;
			}
		}
		elseif ($featured_tree)
		{
			// The regular selector excludes the featured subtree in the item form.
			$data['cid'] = array_values(array_diff(ArrayHelper::toInteger((array) $data['cid']), array_keys($featured_tree)));
		}
		unset($data['categories']);


		/**
		 * Enforce maintaining main category if user is not allowed to change / set main category
		 * NOTE: This DOES NOT ENFORCE SUBMIT MENU category configuration, this is done later by the model store()
		 * NOTE: data['catid'] has already been unset above in case that field is set to be hidden
		 */

		$submit_conf = array();
		$submit_menu = null;
		if ($isnew && $isSite && $original_task !== 'save2copy')
		{
			$submit_menu = flexicontent_security::getItemSubmissionMenu($app, $current_type_id);
			$submit_conf = flexicontent_security::getItemSubmitConfiguration($app, $submit_menu, $current_type_id, $data['submit_conf'] ?? null);
		}

		// The form omits a locked selector. Validate the category from its issued menu settings.
		if (!empty($submit_conf['overridecatperms']) && (int) ($submit_conf['maincat_show'] ?? 0) === 1
			&& !empty($submit_conf['maincatid']) && flexicontent_security::canUseSubmissionCategoryOverride($submit_menu, $user))
		{
			$data['catid'] = (int) $submit_conf['maincatid'];
		}
		elseif (!$CanChangeCat || empty($data['catid']))
		{
			// For new item use default main category from type configuration
			if ($isnew && $params->get('catid_default'))
			{
				$data['catid'] = $params->get('catid_default');
			}

			// Use already assigned main category (existing item)
			elseif ($model->get('catid'))
			{
				$data['catid'] = $model->get('catid');
			}
		}

		// These need to be an array during validation
		$rules_posted = isset($data['rules']) && is_array($data['rules']);

		if (!$rules_posted)
		{
			$data['rules'] = array();
		}


		/**
		 * Basic Form data validation
		 */

		// Get the \Joomla\CMS\Form\Form object, but do not pass any data we only want the form object,
		// in order to validate the data and not create a filled-in form
		$form = $model->getForm();


		/**
		 * Check custom-injected (non-\Joomla\CMS\Form\Form field) (frontend) captcha field
		 */
		if ($isSite)
		{
			$use_captcha    = $params->get('use_captcha', 1);     // 1 for guests, 2 for any user
			$captcha_formop = $params->get('captcha_formop', 0);  // 0 for submit, 1 for submit/edit (aka always)
			$is_submitop = ((int) $data['id']) == 0;
			$display_captcha = $use_captcha >= 2 || ( $use_captcha == 1 &&  $user->guest );
			$display_captcha = $display_captcha && ( $is_submitop || $captcha_formop);  // for submit operation we do not need to check 'captcha_formop' ...
			if ($display_captcha)
			{
				$c_plugin = $params->get('captcha', $app->get('captcha')); // TODO add param to override default
				if ($c_plugin)
				{
					$c_name = 'captcha_response_field';
					$c_value = $this->input->get($c_name, '', 'string');
					$c_id = $c_plugin=='recaptcha' ? 'dynamic_recaptcha_1' : 'fc_dynamic_captcha';
					$c_namespace = 'fc_item_form';

					$captcha_obj = \Joomla\CMS\Captcha\Captcha::getInstance($c_plugin, array('namespace' => $c_namespace));
					if (!$captcha_obj->checkAnswer($c_value))
					{
						// Get the captch validation message and push it out to the user
						//$error = $captcha_obj->getError();
						//$app->enqueueMessage($error instanceof Exception ? $error->getMessage() : $error, 'error');
						$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CAPTCHA_FAILED') .' '. \Joomla\CMS\Language\Text::_('FLEXI_MUST_REFILL_SOME_FIELDS'), 'error');

						// Set the POSTed form data into the session, so that they get reloaded
						$this->_keepFormData($form_id, $data, $custom, $jfdata, $unique_tmp_itemid);

						// Captcha error, reload edit form using referer URL
						$this->setRedirect($this->refererURL);

						if ($this->input->get('fc_doajax_submit'))
						{
							jexit(flexicontent_html::get_system_messages_html(false, false));
						}
						else
						{
							return false;
						}
					}
				}
			}
		}

		// Existing item: a posted change of a property that the form shows disabled to this user is not applied, say so
		$refused_props = $isnew ? array() : $this->_removeProtectedValues($form, $data, $record);

		if ($refused_props)
		{
			// Some of these labels are language strings of com_content
			$app->getLanguage()->load('com_content', JPATH_ADMINISTRATOR, 'en-GB', true);
			$app->getLanguage()->load('com_content', JPATH_ADMINISTRATOR, null, true);

			$app->enqueueMessage(
				\Joomla\CMS\Language\Text::sprintf('FLEXI_NOT_ALLOWED_TO_CHANGE_PROPERTIES', implode(', ', array_map(array('\Joomla\CMS\Language\Text', '_'), $refused_props))),
				'warning'
			);
		}

		// Validate Form data (record properties and parameters specified in XML file)
		$validated_data = $model->validate($form, $data);


		/**
		 * Perform validation / manipulation of the already validated data,
		 * run this even if validation failed, in case we want to handle this case too
		 */
		$extraChecks = $this->_afterModelValidation($validated_data, $data, $model);


		/**
		 * Redirect on validation errors or on other checks failing
		 */
		if (!$validated_data || !$extraChecks)
		{
			// Check for validation errors
			if (!$validated_data)
			{
				// Get the validation messages and push up to three validation messages out to the user
				$errors	= $form->getErrors();

				for ($i = 0, $n = count($errors); $i < $n && $i < 3; $i++)
				{
					$app->enqueueMessage($errors[$i] instanceof Exception ? $errors[$i]->getMessage() : $errors[$i], 'error');
				}
			}

			// Check for errors in after-validation handler
			if (!$extraChecks)
			{
				$app->enqueueMessage($model->getError() ?: \Joomla\CMS\Language\Text::_('FLEXI_ERROR_SAVING_' . $this->_NAME), 'error');
			}

			// Set the POSTed form data into the session, so that they get reloaded
			$this->_keepFormData($form_id, $data, $custom, $jfdata, $unique_tmp_itemid);

			// Validation error, reload edit form using referer URL
			$this->setRedirect($this->refererURL);

			if ($this->input->get('fc_doajax_submit'))
			{
				jexit(flexicontent_html::get_system_messages_html(false, false));
			}
			else
			{
				return false;
			}
		}

		// The form did not have the permissions, e.g. their panel is hidden by configuration: keep the ones of the item
		if (!$rules_posted && !$isnew)
		{
			unset($validated_data['rules']);
		}

		// Validate jfdata using same \Joomla\CMS\Form\Form
		$validated_jf = array();

		foreach ($jfdata as $lang_index => $lang_data)
		{
			foreach ($lang_data as $i => $v)
			{
				$validated_jf[$lang_index][$i] = flexicontent_html::dataFilter($v, ($i != 'text' ? 4000 : 0), 2, 0);
			}
		}

		// Some values need to be assigned after validation
		$validated_data['custom']  = & $custom;          // Assign array of custom field values, they are in the 'custom' form array instead of jform (validation will follow at each field)
		$validated_data['jfdata']  = & $validated_jf;    // Assign array of Joomfish field values, they are in the 'jfdata' form array instead of jform (validated above)

		/**
		 * Assign template parameters of the select ilayout as an sub-array (the DB model will handle the merging of parameters)
		 * Usually this will be set in backend, but usually not in frontend, if frontend template editing is not shown
		 */
		$ilayout = isset($data['attribs']['ilayout']) ? $data['attribs']['ilayout'] : null;

		// Give UNVALIDATED data for the case of LAYOUTS to the MODEL. Model will load the
		// XML file of the layout into a \Joomla\CMS\Form\Form object and do validation before merging them
		if ($ilayout && !empty($data['layouts'][$ilayout]))
		{
			$validated_data['attribs']['layouts'] = $data['layouts'];
		}

		// USEFULL FOR DEBUGING (do not remove commented code)
		// $diff_arr = array_diff_assoc ( $data, $validated_data);
		// echo "<pre>"; print_r($diff_arr); jexit();


		/**
		 * PERFORM ACCESS CHECKS, NOTE: we need to check access again, despite having
		 * checked them on edit form load, because user may have tampered with the form ...
		 */

		$itemAccess = $model->getItemAccess();
		$canAdd  = $itemAccess->get('access-create');  // Includes check of creating in at least one category
		$canEdit = $itemAccess->get('access-edit');    // includes privileges edit and edit-own

		$type_id = (int) $validated_data['type_id'];
		$types   = null;

		// Existing item with Type not being ALTERED, content type can be maintained regardless of privilege
		if (!$isnew && $model->get('type_id') == $type_id)
		{
			$canCreateType = true;
		}

		// New item or existing item with Type is being ALTERED, check privilege to create items of this type
		else
		{
			$canCreateType = $model->canCreateType(array($type_id), true, $types);
		}


		/**
		 * Calculate user's CREATE / EDIT privileges on current content item
		 */

		$hasCoupon = false;  // Normally used in frontend only

		if (!$isnew)
		{
			if (!$canEdit)
			{
				// No edit privilege, check if item is editable till logoff
				if ($session->has('rendered_uneditable', 'flexicontent'))
				{
					$rendered_uneditable = $session->get('rendered_uneditable', array(), 'flexicontent');
					$canEdit = isset($rendered_uneditable[$model->get('id')]) && $rendered_uneditable[$model->get('id')];
					$hasCoupon = isset($rendered_uneditable[$model->get('id')]) && $rendered_uneditable[$model->get('id')] == 2;  // Editable via coupon
				}
			}
		}

		// Only the type validated for this submission can use the menu override.
		if ($current_type_id !== (int) $type_id) $submit_conf = array();
		if ($submit_conf)
		{
			$canCreateType = $canCreateType || (isset($types[$type_id])
				&& flexicontent_security::canOverrideItemSubmissionType($submit_menu, $user));
			$canAdd = $canAdd || (!empty($submit_conf['overridecatperms'])
				&& flexicontent_security::canUseSubmissionCategoryOverride($submit_menu, $user));
		}
		if (!$submit_conf)
		{
			unset($validated_data['submit_conf']);
		}

		// New item: check if user can create in at least one category
		if ($isnew && !$canAdd)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ACCESS_CREATE'), 'error');
			$app->setHeader('status', 403, true);
			$this->setRedirect($this->returnURL);

			if ($this->input->get('fc_doajax_submit'))
			{
				jexit(flexicontent_html::get_system_messages_html(false, false));
			}
			else
			{
				return false;
			}
		}

		// Existing item: Check if user can edit current item
		if (!$isnew && !$canEdit)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ACCESS_EDIT'), 'error');
			$app->setHeader('status', 403, true);
			$this->setRedirect($this->returnURL);

			if ($this->input->get('fc_doajax_submit'))
			{
				jexit(flexicontent_html::get_system_messages_html(false, false));
			}
			else
			{
				return false;
			}
		}

		if (!$canCreateType)
		{
			$msg = isset($types[$type_id])
				? \Joomla\CMS\Language\Text::sprintf('FLEXI_NO_ACCESS_CREATE_CONTENT_OF_TYPE', \Joomla\CMS\Language\Text::_($types[$type_id]->name))
				: ' Content Type ' . $type_id . ' was not found OR is not published';

			$app->enqueueMessage($msg, 'error');
			$app->setHeader('status', 403, true);
			$this->setRedirect($this->returnURL);

			if ($this->input->get('fc_doajax_submit'))
			{
				jexit(flexicontent_html::get_system_messages_html(false, false));
			}
			else
			{
				return false;
			}
		}

		// Get "BEFORE SAVE" categories for information mail
		$before_cats = array();

		if (!$isnew)
		{
			$query 	= 'SELECT DISTINCT c.id, c.title FROM #__categories AS c'
				. ' JOIN #__flexicontent_cats_item_relations AS rel ON rel.catid = c.id'
				. ' WHERE rel.itemid = ' . (int) $model->get('id');
			$before_cats = $db->setQuery($query)->loadObjectList('id');
			$before_maincat = $model->get('catid');
		}


		/**
		 * Try to store the form data into the item
		 */

		// The item form is being saved: a required custom field that is left empty refuses the save
		$model->checkRequiredFields = true;

		// If saving fails, do any needed cleanup, and then redirect back to record form
		$stored = $isnew
			? $this->storeNewItem($model, $validated_data, $db, $user)
			: $model->store($validated_data);
		if (!$stored)
		{
			// Show the form again with the posted data, as it is done when a core field (e.g. the title) fails validation
			$backToForm = empty($model->abort_redirect_url);

			if (empty($model->abort_redirect_url))
			{
				// Set the POSTed form data into the session, so that they get reloaded
				$this->_keepFormData($form_id, $data, $custom, $jfdata, $unique_tmp_itemid);
			}

			// Set error message and the redirect URL (back to the record form)
			if (!$backToForm)
			{
				$app->setHeader('status', '500 Internal Server Error', true);
			}
			$app->enqueueMessage($model->getError() ?: \Joomla\CMS\Language\Text::_('FLEXI_ERROR_SAVING_' . $this->_NAME), 'error');

			// Validation error, reload edit form using referer URL
			if ($backToForm)
			{
				$this->setRedirect($this->refererURL);
			}

			// Skip redirection back to return url if inside a component-area-only view, showing error using current page, since usually we are inside a iframe modal
			elseif ($this->input->getCmd('tmpl') !== 'component')
			{
				$this->setRedirect(!empty($model->abort_redirect_url) ? $model->abort_redirect_url: $this->returnURL);
			}

			// Try to check-in the record, but ignore any new errors (the record stays checked-out when its form is shown again)
			try
			{
				!$isnew && !$backToForm ? $model->checkin() : true;
			}
			catch (Exception $e)
			{
			}

			if ($this->input->get('fc_doajax_submit'))
			{
				jexit(flexicontent_html::get_system_messages_html(false, false));
			}
			else
			{
				return false;
			}
		}

		// Clear dependent cache data
		$this->_cleanCache();

		// Check in the record and get record id in case of new item
		$model->checkin();
		$validated_data['id'] = $isnew ? (int) $model->get('id') : $validated_data['id'];

		// Get items marked as newly submitted
		$newly_submitted = $session->get('newly_submitted', array(), 'flexicontent');

		if ($isnew)
		{
			// Mark item as newly submitted, to allow to a proper "THANKS" message after final save & close operation (since user may have clicked add instead of add & close)
			$newly_submitted[$model->get('id')] = 1;
			$session->set('newly_submitted', $newly_submitted, 'flexicontent');
		}

		$newly_submitted_item = @ $newly_submitted[$model->get('id')];


		/**
		 * Get newly saved -latest- version (store task gets latest) of the item, and also calculate publish privelege
		 */
		$item = $model->getItem($validated_data['id'], $check_view_access = false, $no_cache = true, $force_version = -1);
		$canPublish = $model->canEditState($item) || $hasCoupon;


		/**
		 * Get categories added / removed from the item
		 */
		$query 	= 'SELECT DISTINCT c.id, c.title FROM #__categories AS c'
			. ' JOIN #__flexicontent_cats_item_relations AS rel ON rel.catid = c.id'
			. ' WHERE rel.itemid = ' . (int) $model->get('id');
		$after_cats = $db->setQuery($query)->loadObjectList('id');

		if (!$isnew)
		{
			$cats_added_ids = array_diff(array_keys($after_cats), array_keys($before_cats));

			foreach ($cats_added_ids as $cats_added_id)
			{
				$cats_added_titles[] = $after_cats[$cats_added_id]->title;
			}

			$cats_removed_ids = array_diff(array_keys($before_cats), array_keys($after_cats));

			foreach ($cats_removed_ids as $cats_removed_id)
			{
				$cats_removed_titles[] = $before_cats[$cats_removed_id]->title;
			}

			$cats_altered = count($cats_added_ids) + count($cats_removed_ids);
			$after_maincat = $model->get('catid');
		}

		/**
		 * Track category changes and nullify return URL
		 */
		if ($isSite)
		{
			$cats_changed = $session->get('cats_changed', array(), 'flexicontent');

			if (!empty($cats_altered))
			{
				$cats_changed[$this->record_name][$model->get('id')] = -1;
				$session->set('cats_changed', $cats_changed, 'flexicontent');
			}
		}


		/**
		 * We need to get emails to notify, from Global/item's Content Type parameters -AND- from item's categories parameters
		 *
		 * Notifications are evaluated on every save. The "Debug notifications" option only displays
		 * debugging information after saving, it does not control whether emails are sent.
		 */
		$notify_emails = array();

		// Get needed flags regarding the saved items
		$approve_version = 2;
		$pending_approval_state = -3;
		$draft_state = -4;

		$current_version = FLEXIUtilities::getCurrentVersions($item->id, true); // Get current item version
		$last_version    = FLEXIUtilities::getLastVersions($item->id, true);    // Get last version (=latest one saved, highest version id),

		// $validated_data variables vstate & state may have been (a) tampered in the form, and/or (b) altered by save procedure so better not use them
		$needs_version_reviewal     = !$isnew && ($last_version > $current_version) && !$canPublish && !$AutoApproveChanges;
		$needs_publication_approval = $isnew && ($item->state == $pending_approval_state) && !$canPublish;

		$draft_from_non_publisher = $item->state == $draft_state && !$canPublish;

		if ($draft_from_non_publisher)
		{
			// Suppress notifications for draft-state items (new or existing ones), for these each author will publication approval manually via a button
			$nConf = false;
		}
		else
		{
			// Get notifications configuration and select appropriate emails for current saving case
			$nConf = $model->getNotificationsConf($params);  // echo "<pre>"; print_r($nConf); "</pre>";
		}

		if ($nConf)
		{
			$states_notify_new = $params->get('states_notify_new', array(1, 0, 2, -3, -4, -5));

			if (empty($states_notify_new))
			{
				$states_notify_new = array();
			}

			elseif (! is_array($states_notify_new))
			{
				$states_notify_new = !FLEXI_J16GE ? array($states_notify_new) : explode("|", $states_notify_new);
			}

			$states_notify_existing = $params->get('states_notify_existing', array(1, 0, 2, -3, -4, -5));

			if (empty($states_notify_existing))
			{
				$states_notify_existing = array();
			}

			elseif (! is_array($states_notify_existing))
			{
				$states_notify_existing = !FLEXI_J16GE ? array($states_notify_existing) : explode("|", $states_notify_existing);
			}

			$n_state_ok = in_array($item->state, $states_notify_new);
			$e_state_ok = in_array($item->state, $states_notify_existing);

			if ($needs_publication_approval)
			{
				$notify_emails = $nConf->emails->notify_new_pending;
			}
			elseif ($isnew && $n_state_ok)
			{
				$notify_emails = $nConf->emails->notify_new;
			}
			elseif ($isnew)
			{
				$notify_emails = array();
			}
			elseif ($needs_version_reviewal)
			{
				$notify_emails = $nConf->emails->notify_existing_reviewal;
			}
			elseif (!$isnew && $e_state_ok)
			{
				$notify_emails = $nConf->emails->notify_existing;
			}
			elseif (!$isnew)
			{
				$notify_emails = array();
			}

			if ($needs_publication_approval)
			{
				$notify_text = $params->get('text_notify_new_pending');
			}
			elseif ($isnew)
			{
				$notify_text = $params->get('text_notify_new');
			}
			elseif ($needs_version_reviewal)
			{
				$notify_text = $params->get('text_notify_existing_reviewal');
			}
			elseif (!$isnew)
			{
				$notify_text = $params->get('text_notify_existing');
			}

			// print_r($notify_emails); jexit();
		}


		/**
		 * If there are emails to notify for current saving case, then send the notifications emails, but
		 */

		if (!empty($notify_emails))
		{
			$notify_vars = new stdClass;
			$notify_vars->needs_version_reviewal     = $needs_version_reviewal;
			$notify_vars->needs_publication_approval = $needs_publication_approval;
			$notify_vars->isnew         = $isnew;
			$notify_vars->notify_emails = $notify_emails;
			$notify_vars->notify_text   = $notify_text;
			$notify_vars->before_cats   = $before_cats;
			$notify_vars->after_cats    = $after_cats;
			$notify_vars->original_item = $record;

			$model->sendNotificationEmails($notify_vars, $params, $manual_approval_request = 0);
		}


		/**
		 * Recalculate EDIT PRIVILEGE of new item. Reason for needing to do this is because we can have create permission in a category
		 * and thus being able to set this category as item's main category, but then have no edit/editown permission for this category
		 */

		// This will clear JAcesse cache by calling: Access::clearStatics(), but it will also clear caches inside relevant inside \Joomla\CMS\User\User
		$user->clearAccessRights();

		// Now we can recalculate
		$asset   = 'com_content.article.' . $model->get('id');
		$canEdit = $user->authorise('core.edit', $asset) || ($user->authorise('core.edit.own', $asset) && $isOwner);


		/**
		 * Check if user can not edit item further (due to changed main category, without edit/editown permission)
		 */

		if (!$canEdit)
		{
			// APPLY TASK: Temporarily set item to be editable till closing it and not through all session
			// (we will/should clear this flag when item is closed, since we have another flag to indicate new items
			if (in_array($this->task, array('apply', 'apply_type')))
			{
				$rendered_uneditable = $session->get('rendered_uneditable', array(), 'flexicontent');
				$rendered_uneditable[$model->get('id')] = -1;
				$session->set('rendered_uneditable', $rendered_uneditable, 'flexicontent');
				$canEdit = 1;
			}

			// NEW ITEM: Do not use editable till logoff behaviour
			// ALSO: Clear editable FLAG set in the case that 'apply' button was used during new item creation
			elseif ($newly_submitted_item)
			{
				if (!$params->get('items_session_editable', 1))
				{
					$rendered_uneditable = $session->get('rendered_uneditable', array(), 'flexicontent');

					if (isset($rendered_uneditable[$model->get('id')]))
					{
						unset($rendered_uneditable[$model->get('id')]);
						$session->set('rendered_uneditable', $rendered_uneditable, 'flexicontent');
					}
				}
			}

			// EXISTING ITEM: (if enabled) Use the editable till logoff behaviour
			else
			{
				if ($params->get('items_session_editable', 1))
				{
					// Set notice for existing item being editable till logoff
					$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CANNOT_EDIT_AFTER_LOGOFF'), 'notice');

					// Allow item to be editable till logoff
					$rendered_uneditable = $session->get('rendered_uneditable', array(), 'flexicontent');
					$rendered_uneditable[$model->get('id')]  = 1;
					$session->set('rendered_uneditable', $rendered_uneditable, 'flexicontent');
					$canEdit = 1;
				}
			}

			// Set notice about saving an item that cannot be changed further
			if (!$canEdit)
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CANNOT_MAKE_FURTHER_CHANGES_TO_CONTENT'), 'notice');
			}
		}


		/**
		 * Check for new Content Item is being closed, and clear some flags
		 */

		if (!in_array($this->task, array('apply', 'apply_type')) && $newly_submitted_item)
		{
			// Clear item from being marked as newly submitted
			unset($newly_submitted[$model->get('id')]);
			$session->set('newly_submitted', $newly_submitted, 'flexicontent');

			// The 'apply' task may set 'editable till logoff' FLAG ...
			// CLEAR IT, since NEW content this is meant to be used temporarily
			if (!$params->get('items_session_editable', 1))
			{
				$rendered_uneditable = $session->get('rendered_uneditable', array(), 'flexicontent');

				if (isset($rendered_uneditable[$model->get('id')]))
				{
					unset($rendered_uneditable[$model->get('id')]);
					$session->set('rendered_uneditable', $rendered_uneditable, 'flexicontent');
				}
			}
		}


		/**
		 * Check if Content Item is being closed, and clear some flags, like cats_changed
		 */
		if ($isSite)
		{
			if (!in_array($this->task, array('apply', 'apply_type')))
			{
				$cats_changed = $session->get('cats_changed', array(), 'flexicontent');
				//echo '<pre>'; print_r($cats_changed); exit;

				if (!empty($cats_changed[$this->record_name][$model->get('id')]))
				{
					unset($cats_changed[$this->record_name][$model->get('id')]);
					$session->set('cats_changed', $cats_changed, 'flexicontent');

					$this->returnURL = null;
				}
			}
		}


		/**
		 * Saving is done, decide where to redirect
		 */

		$msg  = \Joomla\CMS\Language\Text::_('FLEXI_' . $this->_NAME . '_SAVED');
		$tmpl = $this->input->getCmd('tmpl');

		switch ($this->task)
		{
			// REDIRECT CASE FOR APPLY / SAVE AS COPY: Save and reload the edit form
			case 'apply':
			case 'apply_type':
				if ($app->isClient('administrator'))
				{
					$link = 'index.php?option=com_flexicontent&' . $ctrl_task . 'edit&view=' . $this->record_name . '&id=' . (int) $model->get('id') . ($tmpl ? '&tmpl=' . $tmpl : '');
				}
				
				// Only redirect to edit page if user can edit it
				elseif ($canEdit)
				{
					// Create the URL, maintain current menu item if this was given
					$Itemid = $this->input->get('Itemid', 0, 'int');
					$item_url = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, $Itemid));

					// Set task to 'edit', and pass original referer back to avoid making the form itself the referer, but also check that it is safe enough
					$link = $item_url
						. ( strstr($item_url, '?') ? '&' : '?' ) . 'task=edit'
						. '&return='.base64_encode($this->returnURL ?: $item_url)
						. ($tmpl ? '&tmpl=' . $tmpl : '');
				}

				// User can not edit: Redirect (if this is available) to a custom page after creating a new item (e.g. a thanks page)
				elseif ($newly_submitted_item && $submit_redirect_url_fe)
				{
					$link = $submit_redirect_url_fe;
				}

				// If no custom redirect url was given, then redirect to home
				else
				{
					$link =  \Joomla\CMS\Router\Route::_('', false);
				}
				break;

			// REDIRECT CASE FOR SAVE and NEW: Save and load new record form
			case 'save2new':
				if ($app->isClient('administrator'))
				{
					$link = 'index.php?option=com_flexicontent&view=' . $this->record_name
						. '&typeid=' . $model->get('type_id')
						. '&catid=' . (int) $model->get('catid')
						. ($tmpl ? '&tmpl=' . $tmpl : '');
				}
				else
				{
					// Create the URL, maintain current menu item if this was given
					$Itemid = $this->input->get('Itemid', 0, 'int');
					$item_url = 'index.php?option=com_flexicontent&view=item&task=add'
						. '&typeid=' . $model->get('type_id')
						. '&maincat=' . $model->get('catid')
						. '&Itemid=' . $Itemid
						. '&return='.base64_encode($this->returnURL ?: '')
						. ($tmpl ? '&tmpl=' . $tmpl : '');

					// Set task to 'edit', and pass original referer back to avoid making the form itself the referer, but also check that it is safe enough
					$link = \Joomla\CMS\Router\Route::_($item_url, false);
				}
				break;

			// REDIRECT CASES FOR SAVING
			default:

				// REDIRECT CASE: Save and preview the latest version
				if ($this->task === 'save_a_preview')
				{
					// Do not use SLUG !!! since we maybe previewing a non-current version !!
					$item_url = FlexicontentHelperRoute::getItemRoute($model->get('id') . ':' . $model->get('alias'), $model->get('catid'), 0, $item);
					$link = \Joomla\CMS\Router\Route::_($item_url . ($tmpl ? '&tmpl=' . $tmpl : '') . '&preview=1', false);
				}

				elseif ($app->isClient('administrator'))
				{
					$link = $this->returnURL;
				}

				// REDIRECT CASE: Return to a custom page after creating a new item (e.g. a thanks page)
				elseif ($newly_submitted_item && $submit_redirect_url_fe)
				{
					$link = $submit_redirect_url_fe;
				}

				// REDIRECT CASE: Return to the form 's original referer after item saving
				else
				{
					$msg = $newly_submitted_item
						? \Joomla\CMS\Language\Text::_('FLEXI_THANKS_SUBMISSION')
						: \Joomla\CMS\Language\Text::_('FLEXI_ITEM_SAVED');

					$item_url = FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item);
					$link = $this->returnURL ?: \Joomla\CMS\Router\Route::_($item_url . ($tmpl ? '&tmpl=' . $tmpl : ''), false);
				}
				break;
		}

		$app->enqueueMessage($msg, 'message');
		$this->setRedirect($link);

		// return;  // comment above and decomment this one to profile the saving operation

		if ($this->input->get('fc_doajax_submit'))
		{
			jexit(flexicontent_html::get_system_messages_html(false, true));
		}
	}


	/** Keep the quota check and insert together for concurrent saves by the same author. */
	protected function storeNewItem($model, $data, $db, $user)
	{
		return $this->storeWithinAuthorQuotas($db, array((int) $user->id => 1), static function () use ($model, $data)
		{
			return $model->store($data);
		});
	}

	/** Hold each applicable author lock from the quota check through the insert, see flexicontent_db::storeWithinAuthorQuotas() */
	protected function storeWithinAuthorQuotas($db, array $newItemsByAuthor, callable $store)
	{
		return flexicontent_db::storeWithinAuthorQuotas($db, $newItemsByAuthor, $store);
	}


	/**
	 * Logic to create the view for record editing
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function edit()
	{
		$app      = \Joomla\CMS\Factory::getApplication();
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();
		$document = \Joomla\CMS\Factory::getApplication()->getDocument();
		$isAdmin  = $app->isClient('administrator');

		$this->input->set('view', $this->record_name);
		$this->input->set('hidemainmenu', 1);

		// Get/Create the view
		$viewType   = $document->getType();
		$viewName   = $this->input->get('view', $this->default_view, 'cmd');
		$viewLayout = $this->input->get('layout', $app->isClient('administrator') ? 'default' : 'form', 'string');
		$view = $this->getView($viewName, $viewType, '', array('base_path' => $this->basePath, 'layout' => $viewLayout));

		// Get/Create the model
		$model = $this->getModel($this->record_name);

		// Indicate to model that current view IS item form
		$model->isForm = true;

		// Indicate to model to merge menu parameters if menu matches
		$model->mergeMenuParams = true;

		// Try to load record by attributes in HTTP Request
		if (0)
		{
			$record = $model->getRecord(array(
				$this->record_alias => '',
			));
		}

		// Try to load by unique ID or NAME
		else
		{
			// Force model to load versioned data (URL specified version or latest version (last saved))
			$version = $isAdmin
				? $this->input->get('version', 0, 'int')   // Load specific item version (non-zero), 0 version: is unversioned data, -1 version: is latest version (=default for edit form)
				: 0;
			$record  = $model->getItem(null, $check_view_access = false, $no_cache = true, $force_version = ($version != 0 ? $version : -1));  // -1 version means latest
		}

		// Set error message for models that do not throw exception
		if (!$record)
		{
			$app->setHeader('status', '404', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError(), 'error');

			if ($this->input->getCmd('tmpl') !== 'component')
			{
				$this->setRedirect($this->returnURL);
			}

			return;
		}

		$model->isForm = true;
		$isnew = !$model->getId();

		// Push the model into the view (as default), later we will call the view display method instead of calling parent's display task, because it will create a 2nd model instance !!
		$view->setModel($model, true);
		$view->document = $document;


		/**
		 * ACL checks only for BACKEND,
		 * since for FRONTEND we allow ACL override via menu
		 * and this checks for ACL and ACL override via menu
		 * are currently inside the frontent VIEW code
		 * Also FRONTEND VIEW will do the record CHECKOUT
		 */
		if ($isAdmin)
		{
			// Calculate access
			$canAdd  = $model->getItemAccess()->get('access-create');
			$canEdit = $model->getItemAccess()->get('access-edit');

			if (!$canEdit)
			{
				// No edit privilege, check if item is editable till logoff
				if ($session->has('rendered_uneditable', 'flexicontent'))
				{
					$rendered_uneditable = $session->get('rendered_uneditable', array(), 'flexicontent');
					$canEdit = isset($rendered_uneditable[$model->get('id')]) && $rendered_uneditable[$model->get('id')];
				}
			}

			// New item: check if user can create in at least one category
			if ($isnew)
			{
				// A. Check create privilege
				if (!$canAdd)
				{
					$app->setHeader('status', '403 Forbidden', true);
					$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_NO_ACCESS_CREATE'), 'error');

					$model->enqueueMessages($_exclude = array('showAfterLoad' => 1));

					return;
				}

				// Get User Group / Author parameters
				$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$authorparams = flexicontent_db::getUserConfig($user->id);
				$max_auth_limit = intval($authorparams->get('max_auth_limit', 0));  // Maximum number of content items the user can create

				// B. Check if max authored content limit reached
				if ($max_auth_limit)
				{
					$db->setQuery('SELECT COUNT(id) FROM #__content WHERE created_by = ' . $user->id);
					$authored_count = $db->loadResult();

					if ($authored_count >= $max_auth_limit)
					{
						$app->setHeader('status', '403 Forbidden', true);
						$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::sprintf('FLEXI_ALERTNOTAUTH_CREATE_MORE', $max_auth_limit), 'warning');

						$model->enqueueMessages($_exclude = array('showAfterLoad' => 1));

						return;
					}
				}

				// C. Check if Content Type can be created by current user
				$typeid = $this->input->get('typeid', 0, 'int');
				$types = null;
				$canCreateType = $typeid
					? $model->canCreateType(array($typeid), true, $types)  // Can create given Content Type
					: $model->canCreateType();  // Can create at least one Content Type

				if (!$canCreateType)
				{
					// Check if Content Type exists
					if ($typeid && !isset($types[$typeid]))
					{
						$status = '400 Bad Request';
						$msg = 'Type ID: '.$typeid.' not found';
					}
					else
					{
						$status    = '403 Forbidden';
						$type_name = isset($types[$typeid])
							? '"' . \Joomla\CMS\Language\Text::_($types[$typeid]->name) . '"'
							: \Joomla\CMS\Language\Text::_('FLEXI_ANY');
						$msg = \Joomla\CMS\Language\Text::sprintf('FLEXI_NO_ACCESS_CREATE_CONTENT_OF_TYPE', $type_name);
					}

					$app->setHeader('status', $status, true);
					$this->setRedirect($this->returnURL, $msg, 'error');

					$model->enqueueMessages($_exclude = array('showAfterLoad' => 1));

					return;
				}
			}

			// Existing item: Check if user can edit current item
			else
			{
				if (!$canEdit)
				{
					$app->setHeader('status', '403 Forbidden', true);
					$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_NO_ACCESS_EDIT'), 'error');

					$model->enqueueMessages($_exclude = array('showAfterLoad' => 1));

					return;
				}

				// Check if record is checked out by other editor
				if ($model->isCheckedOut($user->get('id')))
				{
					$app->setHeader('status', '400 Bad Request', true);
					$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_EDITED_BY_ANOTHER_ADMIN'), 'warning');

					if ($this->input->getCmd('tmpl') !== 'component')
					{
						$this->setRedirect($this->returnURL);
					}

					// Do not add messages meant only if form load succeeds
					$model->enqueueMessages($_exclude = array('showAfterLoad' => 1));

					return;
				}

				// Checkout the record and proceed to edit form
				if (!$model->checkout())
				{
					$app->setHeader('status', '400 Bad Request', true);
					$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError(), 'error');

					if ($this->input->getCmd('tmpl') !== 'component')
					{
						$this->setRedirect($this->returnURL);
					}

					// Do not add messages meant only if form load succeeds
					$model->enqueueMessages($_exclude = array('showAfterLoad' => 1));

					return;
				}
			}
		}


		// We succeeded, enqueue all minor model messages / notices
		$model->enqueueMessages();

		// Call display method of the view, instead of calling parent's display task, because it will create a 2nd model instance !!
		$view->display();
	}


	/**
	 * Method for clearing cache of data depending on records type
	 *
	 * @return void
	 *
	 * @since 3.2.0
	 */
	protected function _cleanCache()
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		parent::_cleanCache();

		$cache_site = FLEXIUtilities::getCache($group = '', $client = 0);
		$cache_site->clean('com_flexicontent_items');
		$cache_site->clean('com_flexicontent_filters');

		$cache_admin = FLEXIUtilities::getCache($group = '', $client = 1);
		$cache_admin->clean('com_flexicontent_items');
		$cache_admin->clean('com_flexicontent_filters');

		// Also clean this as it contains Joomla frontend view cache of the component)
		$cache_site->clean('com_flexicontent');
	}


	/**
	 * Method for extra form validation after \Joomla\CMS\Form\Form validation is executed
	 *
	 * @param   array     $validated_data  The already jform-validated data of the record
	 * @param   object    $model            The Model object of current controller instance
	 * @param   array     $data            The original posted data of the record
	 *
	 * @return  boolean   true on success, false on failure
	 *
	 * @since 3.3
	 */
	protected function _afterModelValidation(& $validated_data, & $data, $model)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		return true;
	}


	/**
	 * Remove posted values of the record properties that the item form shows disabled to the current user
	 * (state, access, publish dates, featured, creator, creation date), and name those that differ from the stored value
	 *
	 * A browser does not post a disabled input, so the form of a user who may not change these properties posts none of them,
	 * except for the state, which the form posts unchanged in a hidden input. A different value comes from a changed form.
	 * Joomla's form drops such a value without saying so, and throws an exception for a posted (disabled) date.
	 * The save continues without these values, and the caller tells the user which changes were refused
	 *
	 * @param   \Joomla\CMS\Form\Form  $form    The form of the record, as it is shown to the current user
	 * @param   array                  $data    The posted data of the record
	 * @param   object                 $record  The stored record
	 *
	 * @return  array  The form labels (language strings) of the properties whose change was refused
	 *
	 * @since 3.4
	 */
	protected function _removeProtectedValues($form, array & $data, $record)
	{
		$dates   = array('publish_up' => 1, 'publish_down' => 1, 'created' => 1);
		$texts   = array('created_by_alias' => 1);
		$refused = array();

		foreach (array('state', 'access', 'publish_up', 'publish_down', 'featured', 'created', 'created_by', 'created_by_alias') as $name)
		{
			$disabled = (string) $form->getFieldAttribute($name, 'disabled');

			if (!array_key_exists($name, $data) || ($disabled !== 'true' && $disabled !== 'disabled'))
			{
				continue;
			}

			$posted = is_scalar($data[$name]) ? trim((string) $data[$name]) : null;
			$stored = isset($record->$name) && is_scalar($record->$name) ? trim((string) $record->$name) : '';

			if (isset($dates[$name]))
			{
				// An empty date, the database's null date and a text that is not a date (e.g. "Never") are all "no date"
				$changed = $posted === null || max((int) strtotime($posted), 0) !== max((int) strtotime($stored), 0);
			}
			elseif (isset($texts[$name]))
			{
				$changed = $posted !== $stored;
			}
			else
			{
				$changed = $posted === null || !is_numeric($posted) || (int) $posted !== (int) $stored;
			}

			if ($changed)
			{
				$refused[] = (string) $form->getFieldAttribute($name, 'label');
			}

			unset($data[$name]);
		}

		return $refused;
	}


	/**
	 * Method for doing some record type specific work before calling model store
	 *
	 * @return  boolean   true on success, false on failure
	 *
	 * @since 3.3
	 */
	protected function _beforeModelStore(& $validated_data, & $data, $model)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		return true;
	}


	/**
	 * Logic to order up/down a record
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function reorder($dir = null)
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app   = \Joomla\CMS\Factory::getApplication();
		$model = $this->getModel($this->record_name_pl);
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Calculate ACL access
		$is_authorised = $user->authorise('flexicontent.orderitems', 'com_flexicontent');

		// Check access
		if (!$is_authorised)
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$app->redirect($this->returnURL);
		}

		// Get record id and ordering group
		$cid         = $this->input->get('cid', array(0), 'array');
		$filter_cats = $this->input->get('filter_cats', array(0), 'array');

		$cid = ArrayHelper::toInteger($cid);
		$filter_cats = ArrayHelper::toInteger($filter_cats);

		// Make sure direction is set
		$dir = $dir ?: ($this->task === 'orderup' ? -1 : 1);

		if (!$model->move($dir, reset($filter_cats)))
		{
			$app->setHeader('status', '500 Internal Server Error', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ERROR_SAVING_ORDER') . ': ' . $model->getError(), 'error');
			$app->redirect($this->returnURL);
		}

		$this->_cleanCache();

		// Note we no longer set the somewhat redundant message: \Joomla\CMS\Language\Text::_('FLEXI_NEW_ORDERING_SAVED')
		$this->setRedirect($this->returnURL);
	}


	/**
	 * Logic to orderup a record, wrapper for reorder method
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function orderup()
	{
		$this->reorder($dir = -1);
	}


	/**
	 * Logic to orderdown a record, wrapper for reorder method
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function orderdown()
	{
		$this->reorder($dir = 1);
	}


	/**
	 * Logic to mass order records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function saveorder()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app   = \Joomla\CMS\Factory::getApplication();
		$model = $this->getModel($this->record_name_pl);
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Calculate ACL access
		$is_authorised = $user->authorise('flexicontent.orderitems', 'com_flexicontent');

		// Check access
		if (!$is_authorised)
		{
			$app->setHeader('status', 403);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$app->redirect($this->returnURL);
		}

		// Get record ids, new orderings and the ordering group
		$cid         = $this->input->get('cid', array(0), 'array');
		$order       = $this->input->get('order', array(0), 'array');
		$filter_cats = $this->input->get('filter_cats', array(0), 'array');

		$cid = ArrayHelper::toInteger($cid);
		$order = ArrayHelper::toInteger($order);
		$filter_cats = ArrayHelper::toInteger($filter_cats);

		if (!$model->saveorder($cid, $order, reset($filter_cats)))
		{
			$app->setHeader('status', 500);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ERROR_SAVING_ORDER') . ': ' . $model->getError(), 'error');
			$app->redirect($this->returnURL);
		}

		$this->_cleanCache();

		// Note we no longer set the somewhat redundant message: \Joomla\CMS\Language\Text::_('FLEXI_NEW_ORDERING_SAVED')
		$this->setRedirect($this->returnURL);
	}


	/**
	 * Logic to handle batch actions on records: copy / move / update
	 *
	 * @return void
	 *
	 * @since 1.5
	 */
	public function batchprocess()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app   = \Joomla\CMS\Factory::getApplication();
		$model = $this->getModel($this->record_name_pl);
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$cid = $this->input->get('cid', array(), 'array');
		$cid = array_values(array_unique(array_filter(ArrayHelper::toInteger($cid), static function ($id) { return $id > 0; })));

		// Check at least one item was selected
		if (!count($cid))
		{
			$app->setHeader('status', '500', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), 'error');
			$this->setRedirect($this->returnURL);

			return;
		}

		/**
		 * Language CASE 1: Either Copy/moving/translating multiple items to a single language, use 'language' REQUEST variable
		 */
		$lang    = $this->input->get('language', '_not_posted_', 'string');

		/**
		 * Language CASE 2: Translation task that translates single item to multiple languages. Get target languages
		 */
		$lang_arr = $this->input->get('languages', array(), 'array');
		$lang_arr = array_flip($lang_arr);
		$lang_tmp = array();

		$site_languages = FLEXIUtilities::getlanguageslist();
		foreach($site_languages as $site_lang)
		{
			if (isset($lang_arr[$site_lang->code]))
			{
				$lang_tmp[] = $site_lang->code;
			}
		}

		$lang_arr = $lang_tmp;

		// Calculate access of copyitems task
		$canCopy = $user->authorise('flexicontent.copyitems', 'com_flexicontent');

		// Check access
		if (!$canCopy)
		{
			$app->setHeader('status', 403);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$this->setRedirect($this->returnURL);

			return false;
		}

		$method   = $this->input->get('method', 1, 'int');
		if (!in_array($method, array(1, 2, 3, 99), true))
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('JGLOBAL_VALIDATION_FORM_FAILED'), 400);
		}

		$keeptags = $this->input->get('keeptags', 2, 'int');
		$prefix   = $this->input->get('prefix', 1, 'string');
		$suffix   = $this->input->get('suffix', 1, 'string');
		$copynr   = $this->input->get('copynr', 1, 'int');
		$maincat  = $this->input->get('maincat', 0, 'int');
		$seccats  = $this->input->get('seccats', array(), 'array');
		$seccats  = array_values(array_filter(ArrayHelper::toInteger($seccats), static function ($id) { return $id > 0; }));
		$tags     = $this->input->get('tags', array(), 'array');
		$keepseccats = $this->input->get('keepseccats', 0, 'int');

		$record_model = $this->getModel($this->record_name);
		$state = $this->input->get('state', '', 'string');
		if ($state !== '' && (!preg_match('/^-?\d+$/D', $state) || !isset($record_model->supported_conditions[(int) $state])))
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('JGLOBAL_VALIDATION_FORM_FAILED'), 400);
		}
		$state = $state === '' ? null : (int) $state;

		$type_id = $this->input->get('type_id', 0, 'int');

		$access  = $this->input->get('access', '', 'string');
		$access  = strlen($access) ? (int) $access : null;

		// Set $seccats to --null-- to indicate that we will maintain secondary categories
		$seccats = $keepseccats ? null : $seccats;
		$tags    = ArrayHelper::toInteger($tags);

		if ($method === 99 && !$lang_arr && $lang === '_not_posted_')
		{
			jexit('<div class="alert alert-warning">Nothing to do, please select target languages</div>');
		}

		$languages = $method === 1 ? $lang : ($lang_arr ?: $lang);
		$allowed_cats = FlexicontentHelperPerm::getAllowedCats($user, array('core.create'));
		$targets = $model->getBatchTargets($record_model, $cid, $method, $languages, $state, $maincat, $seccats, $type_id, $access, $allowed_cats);
		$auth_cid = array_keys($targets);
		$non_auth_cid = array_diff($cid, $auth_cid);

		if ($non_auth_cid)
		{
			$msg_noauth = \Joomla\CMS\Language\Text::sprintf('FLEXI_SKIPPED_N_ROWS_UNAUTHORISED', count($non_auth_cid), \Joomla\CMS\Language\Text::_('FLEXI_ITEMS'))
				. ' (' . implode(', ', $non_auth_cid) . ')';
			$app->enqueueMessage($msg_noauth, 'warning');

			if (!$auth_cid)
			{
				$app->setHeader('status', 403, true);
				if ($this->input->getInt('fc_ajax', 0))
				{
					header('Content-Type: application/json; charset=utf-8');
					jexit(json_encode(array('ok' => false, 'created' => 0, 'message' => '', 'errors' => array($msg_noauth))));
				}

				$this->setRedirect($this->returnURL);

				return false;
			}
		}

		$clean_cache_flag = false;


		// Translation window of many items into many languages: the chosen texts are translated by a machine
		if ($method == 99 && $this->input->getInt('fc_translation', 0) && $this->input->getInt('fc_ajax', 0))
		{
			$this->_prepareItemTranslation($model, $targets, $copynr, $user);
		}

		// The window without machine translation asks if the whole batch is allowed, before it sends one request per copy
		elseif ($method == 99 && $this->input->getInt('fc_check', 0) && $this->input->getInt('fc_ajax', 0))
		{
			$this->_checkBatchCopies($targets, $copynr, $user);
			$this->_replyJson(array('ok' => true));
		}


		/**
		 * Execute batch
		 */
		switch ($method)
		{
			// Update CASE (optionally moving)
			case 2:
				$updated = array();

				foreach ($targets as $itemid => $target)
				{
					if ($model->moveitem($itemid, $target->catid, $target->categories, $lang, $target->state, $target->type_id, $target->access, $tags, $keeptags, $allowed_cats, $cid))
					{
						$updated[] = $itemid;
					}
					else
					{
						$app->setHeader('status', 500);
						$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ERROR_MOVE_ITEMS') . " " . $model->getError(), 'error');
					}
				}

				$total_cnt = count($updated);
				$clean_cache_flag = $total_cnt > 0;
				$msg = $total_cnt ? \Joomla\CMS\Language\Text::sprintf('FLEXI_ITEMS_MOVE_SUCCESS', $total_cnt) : '';
				break;

			// Copy, optionally changing the destination or translating.
			case 1:
			case 3:
			case 99:
				try
				{
					$total_cnt = $this->storeBatchCopies($targets, $copynr, $user, static function () use ($model, $targets, $keeptags, $prefix, $suffix, $copynr, $languages, $method, $tags)
					{
						return $model->copyitems($targets, $keeptags, $prefix, $suffix, $copynr, $languages, $method, $tags);
					});
				}
				catch (\DomainException $error)
				{
					$app->setHeader('status', $error->getCode(), true);
					$message = $error->getMessage();
					if ($this->input->getInt('fc_ajax', 0))
					{
						header('Content-Type: application/json; charset=utf-8');
						jexit(json_encode(array('ok' => false, 'created' => 0, 'rejected' => true, 'message' => '', 'errors' => array($message))));
					}
					if ($lang_arr)
					{
						jexit('<div class="alert alert-danger">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>');
					}
					$this->setRedirect($this->returnURL, $message, 'error');
					return false;
				}
				if ($total_cnt)
				{
					$key = $method === 1 ? 'FLEXI_ITEMS_COPY_SUCCESS' : 'FLEXI_ITEMS_COPYMOVE_SUCCESS';
					$msg = \Joomla\CMS\Language\Text::sprintf($key, $total_cnt);
					$clean_cache_flag = true;
				}
				else
				{
					$app->setHeader('status', 500);
					$key = $method === 1 ? 'FLEXI_ERROR_COPY_ITEMS' : 'FLEXI_ERROR_COPYMOVE_ITEMS';
					$app->enqueueMessage(\Joomla\CMS\Language\Text::_($key) . " " . $model->getError(), 'error');
					$msg = '';
				}
				break;

		}

		// Set custom field values (updated items, or the new items created by copying)
		if (in_array($method, array(1, 2, 3)))
		{
			$batch_cid = $method === 2 ? $updated : $model->copiedIds;
			$field_msg = $this->_batchSetFields(
				$batch_cid,
				$this->input->get('batch_fields', array(), 'array'),
				$this->input->get('custom', array(), 'array'),
				$method === 2 ? array_diff($cid, $updated) : $non_auth_cid
			);

			if ($field_msg)
			{
				$msg = trim($msg . ' ' . $field_msg);
				$clean_cache_flag = true;
			}
		}

		// Reply to the batch progress UI with JSON instead of HTML or a redirect.
		if ($this->input->getInt('fc_ajax', 0))
		{
			$errors = array();

			foreach ($app->getMessageQueue(true) as $queued)
			{
				if (in_array($queued['type'], array('error', 'warning'), true))
				{
					$errors[] = trim(strip_tags($queued['message']));
				}
			}

			if ($clean_cache_flag)
			{
				$this->_cleanCache();
			}

			// The items that the translation step skipped, or could not translate
			$errors = array_merge($this->translationNotes['errors'], $errors);

			header('Content-Type: application/json; charset=utf-8');
			jexit(json_encode(array(
				'ok'      => !$errors && $total_cnt > 0,
				'created' => (int) $total_cnt,
				'message' => trim(strip_tags($msg)),
				'errors'  => $errors,
				'skipped' => implode(' ', $this->translationNotes['skipped']),
			)));
		}

		// CHECK CASE OF TRANSLATING SINGLE ITEM TO MULTIPLE LANGUAGES and terminate with success message, because this is inside a modal window
		if ($lang_arr)
		{
			$msg = \Joomla\CMS\Language\Text::sprintf('FLEXI_N_ITEMS_CREATED', $total_cnt);
			jexit('<div class="alert alert-info">' . $msg . '</div>');
		}

		$link = 'index.php?option=com_flexicontent&view=items';

		// CLEAN THE CACHE so that our changes appear realtime
		if ($clean_cache_flag)
		{
			$this->_cleanCache();
		}

		$this->setRedirect($link, $msg);
	}

	/** Count all authorized copy destinations before any item is created. */
	protected function storeBatchCopies(array $targets, int $copiesPerTarget, $user, callable $store)
	{
		if ($copiesPerTarget < 1)
		{
			throw new \DomainException(\Joomla\CMS\Language\Text::_('JGLOBAL_VALIDATION_FORM_FAILED'), 400);
		}

		$destinations = array_sum(array_map('count', $targets));
		if (!$user->authorise('core.admin') && $destinations > intdiv(self::BATCH_COPY_LIMIT, $copiesPerTarget))
		{
			throw new \DomainException(\Joomla\CMS\Language\Text::sprintf('FLEXI_BATCH_COPY_LIMIT', self::BATCH_COPY_LIMIT), 400);
		}

		$newItemsByAuthor = array();
		foreach ($targets as $copies)
		{
			foreach ($copies as $target)
			{
				$authorId = (int) $target->created_by;
				$newItemsByAuthor[$authorId] = ($newItemsByAuthor[$authorId] ?? 0) + $copiesPerTarget;
			}
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		return $this->storeWithinAuthorQuotas($db, $newItemsByAuthor, $store);
	}

	/** Refuse an AJAX batch that passes the copy limit or the item limit of an author, nothing is stored. */
	protected function _checkBatchCopies(array $targets, int $copiesPerTarget, $user)
	{
		try
		{
			$this->storeBatchCopies($targets, $copiesPerTarget, $user, static function () { return 0; });
		}
		catch (\DomainException $error)
		{
			\Joomla\CMS\Factory::getApplication()->setHeader('status', $error->getCode(), true);
			$this->_replyJson(array('rejected' => true, 'message' => '', 'errors' => array($error->getMessage())));
		}
	}

	/** End the request with a JSON reply for the window of the batch copy. */
	protected function _replyJson(array $data)
	{
		header('Content-Type: application/json; charset=utf-8');
		jexit(json_encode($data + array('ok' => false, 'created' => 0)));
	}

	/**
	 * The messages of the translation step that the reply of the request adds: skipped items, items that failed
	 *
	 * @var array
	 */
	protected $translationNotes = array('skipped' => array(), 'errors' => array());

	/**
	 * Before items are copied into languages: skip what must not be copied, and translate the chosen texts.
	 * A skipped item, or one that cannot be translated, is removed from the targets, nothing is saved for it.
	 * It replies (JSON) and ends the request if no target is left, or if the translation is not possible at all.
	 * The limits of the user are checked before a text is sent to the translation service, as the service may cost money
	 *
	 * @param   object   $model            The items model, it receives the translations
	 * @param   array    $targets          The copies that the request makes: item id => language => target
	 * @param   integer  $copiesPerTarget  The number of copies of every target
	 * @param   object   $user             The user that makes the copies
	 *
	 * @return  void
	 *
	 * @since   5.3
	 */
	protected function _prepareItemTranslation($model, array &$targets, int $copiesPerTarget, $user)
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/translation/itemtranslator.php';

		$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$pairs  = array_sum(array_map('count', $targets));
		$parts  = array_values(array_intersect(FlexicontentItemTranslator::PARTS, (array) $this->input->post->get('translate_parts', array(), 'array')));
		$chosen = ArrayHelper::toInteger((array) $this->input->post->get('translate_fields', array(), 'array'));

		$translations = array();
		$skipped      = array();
		$errors       = array();
		$engine       = null;
		$items        = array();

		// A request of one item and one language is told by the progress window, a larger one is told here
		$getLabel = static function ($id, $target) use ($pairs) {
			return $pairs > 1 ? '#' . (int) $id . ' (' . $target . '): ' : '';
		};

		// First pass: find the copies that are not made
		foreach ($targets as $id => $copies)
		{
			foreach (array_keys($copies) as $target)
			{
				$label = $getLabel($id, $target);

				// The 3rd argument asks the Falang database driver to not translate the original, other drivers ignore it
				$item = $db->setQuery('SELECT c.id, c.title, c.introtext, c.' . $db->quoteName('fulltext') . ', c.metadesc, c.metakey, c.attribs, c.language, e.type_id'
					. ' FROM #__content AS c LEFT JOIN #__flexicontent_items_ext AS e ON e.item_id = c.id'
					. ' WHERE c.id = ' . (int) $id)->loadObject('stdClass', false);

				$skip = null;

				if (!$item)
				{
					$errors[] = $label . \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_NOT_FOUND');
					$skip     = false;
				}
				elseif ($item->language === '*')
				{
					$skip = \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_SKIP_ALL_LANGUAGES');
				}
				elseif ($item->language === $target)
				{
					$skip = \Joomla\CMS\Language\Text::_('FLEXI_ITEM_TRANSLATE_SKIP_OWN_LANGUAGE');
				}
				elseif (flexicontent_db::useAssociations())
				{
					$associations = \Joomla\CMS\Language\Associations::getAssociations('com_content', '#__content', 'com_content.item', (int) $id);

					if (isset($associations[$target]))
					{
						$skip = \Joomla\CMS\Language\Text::sprintf('FLEXI_ITEM_TRANSLATE_SKIP_EXISTS', (int) $associations[$target]->id);
					}
				}

				if ($skip !== null)
				{
					if ($skip !== false)
					{
						$skipped[] = $label . $skip;
					}

					unset($targets[$id][$target]);

					continue;
				}

				$items[$id] = $item;
			}

			if (empty($targets[$id]))
			{
				unset($targets[$id]);
			}
		}

		if ($targets)
		{
			$this->_checkBatchCopies($targets, $copiesPerTarget, $user);
		}

		// The window only asks if the whole batch is allowed, its next requests make one copy each
		if ($this->input->getInt('fc_check', 0))
		{
			$this->_replyJson(array('ok' => true));
		}

		// Second pass: translate
		foreach ($targets as $id => $copies)
		{
			$item = $items[$id];

			foreach (array_keys($copies) as $target)
			{
				$label  = $getLabel($id, $target);
				$fields = array_values(array_intersect(array_keys(FlexicontentItemTranslator::getTranslatableFields(array($item->type_id))), $chosen));

				// Nothing to translate: the new item is a copy
				if (!array_diff($parts, array('alias')) && !$fields)
				{
					continue;
				}

				$values = $fields
					? $db->setQuery('SELECT field_id, valueorder, suborder, value FROM #__flexicontent_fields_item_relations'
						. ' WHERE item_id = ' . (int) $id . ' AND field_id IN (' . implode(',', $fields) . ')')->loadObjectList('', 'stdClass', false)
					: array();

				try
				{
					// Every translation takes time, a request can have several
					@set_time_limit(max(300, 120 * $pairs));

					// The engine chosen in the window, otherwise the one selected in the configuration
					$engine = $engine ?: FlexicontentTranslator::getEngine($this->input->post->getCmd('translate_engine', '') ?: null, null,
						$this->input->post->getString('translate_model', '') ?: null);

					$translations[(int) $id][$target] = FlexicontentItemTranslator::translate($engine, $item, $values ?: array(), $parts, $fields, $item->language, $target);
				}
				catch (FlexicontentTranslationException $e)
				{
					// The other items would fail too, nothing is saved
					if ($e->fatal)
					{
						$this->_replyJson(array('errors' => array($label . $e->getMessage()), 'fatal' => true));
					}

					$errors[] = $label . $e->getMessage();

					unset($targets[$id][$target]);
				}
			}

			if (empty($targets[$id]))
			{
				unset($targets[$id]);
			}
		}

		// Nothing is left to copy
		if (!$targets)
		{
			$this->_replyJson(array('ok' => !$errors, 'skipped' => implode(' ', $skipped), 'errors' => $errors, 'fatal' => false));
		}

		$model->itemTranslation  = $translations ?: null;
		$this->translationNotes = array('skipped' => $skipped, 'errors' => $errors);
	}


	/**
	 * Set custom field values of the given items, as requested by the batch tool
	 *
	 * Modes (per field):
	 *   add      Add the given values to the existing values (skipping duplicates)
	 *   replace  Replace the existing values with the given values
	 *   fill     Set the given values only if the field has no value
	 *   clear    Remove all values of the field
	 *
	 * Values are saved via the item model, so field plugins validate / filter them as in the item form
	 *
	 * @param   int[]   $cid           Ids of the items to update
	 * @param   array   $batch_fields  Field ids => array('mode' => ...)
	 * @param   array   $custom        Posted values: field name => values
	 * @param   int[]   $excluded_ids  Selected items skipped by the batch
	 *
	 * @return  string  Result message, empty if no fields were requested
	 *
	 * @since   3.3
	 */
	protected function _batchSetFields(array $cid, array $batch_fields, array $custom, array $excluded_ids = array())
	{
		$cid = array_values(array_filter(ArrayHelper::toInteger($cid)));

		if (!$cid || !$batch_fields)
		{
			return '';
		}

		$app = \Joomla\CMS\Factory::getApplication();
		$db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$items_model  = $this->getModel($this->record_name_pl);
		$record_model = $this->getModel($this->record_name);

		/**
		 * Build the operations, keeping only the fields that can be batch-edited
		 */
		$types_list = flexicontent_html::getTypesList();
		$allowed    = $items_model->getBatchFields(array_keys($types_list));
		$modes      = array('add', 'replace', 'fill', 'clear');
		$ops        = array();

		foreach ($batch_fields as $field_id => $conf)
		{
			$field_id = (int) $field_id;

			if (!isset($allowed[$field_id]))
			{
				continue;
			}

			$mode   = isset($conf['mode']) && in_array($conf['mode'], $modes) ? $conf['mode'] : 'add';
			$name   = $allowed[$field_id]->name;
			$is_arr = (bool) $allowed[$field_id]->value_is_arr;
			$values = $this->_batchCleanValues(isset($custom[$name]) ? (array) $custom[$name] : array());

			// Fields whose value is a set of options: work with the flat list of options
			if ($is_arr)
			{
				$flat   = $this->_batchFlatten($values);
				$values = $flat ? array($flat) : array();
			}

			// Single value fields: there is nothing to add to, so only set the value if the field is empty
			if (!$allowed[$field_id]->multiple && $mode === 'add')
			{
				$mode = 'fill';
			}

			// Respect the maximum number of values of the field
			$max_values = (int) $allowed[$field_id]->max_values;
			if ($max_values > 0 && !$is_arr)
			{
				$values = array_slice($values, 0, $max_values);
			}

			// Nothing to set, avoid wiping values by accident
			if ($mode !== 'clear' && !$values)
			{
				continue;
			}

			$ops[$field_id] = (object) array('name' => $name, 'label' => $allowed[$field_id]->label, 'mode' => $mode, 'values' => $values, 'max_values' => $max_values, 'is_arr' => $is_arr, 'multiple' => (bool) $allowed[$field_id]->multiple, 'groups' => (bool) $allowed[$field_id]->allow_multiple, 'type_ids' => $allowed[$field_id]->type_ids);
		}

		if (!$ops)
		{
			return '';
		}

		/**
		 * Apply the operations on every item
		 */
		$updated = array();
		$skipped = array();
		$failed  = array();    // item id => reason
		$noperm  = array();
		$locked  = array();    // item id => name of the user that has the item checked out
		$nochange  = array();
		$propagated = array();  // associated items (outside the selection) that got values of non-translatable fields

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$can_checkin_others = $user->authorise('core.manage', 'com_checkin');

		/**
		 * Non-translatable fields are shared among the items of a language association, the item of the site's default language is the source of their values
		 */
		$useAssocs     = flexicontent_db::useAssociations();
		$site_default  = substr(flexicontent_html::getSiteDefaultLang(), 0, 2);
		$untranslatable_names = $useAssocs
			? $db->setQuery('SELECT name FROM #__flexicontent_fields WHERE untranslatable = 1 AND iscore = 0 AND published = 1')->loadColumn()
			: array();

		foreach ($cid as $item_id)
		{
			$record = $record_model->getRecord($item_id);

			if (!$record || (int) $record->id !== (int) $item_id)
			{
				$failed[$item_id] = 'not found';
				continue;
			}

			if (!$record_model->canEdit($record))
			{
				$noperm[] = $item_id;
				continue;
			}

			// Do not change items that are checked out by another user (unless user can check them in)
			if (!empty($record->checked_out) && $record->checked_out != $user->id && !$can_checkin_others)
			{
				$locked[$item_id] = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById((int) $record->checked_out)->name;
				continue;
			}

			// Language associations of the item, and the item of the default language (the source of values of non-translatable fields)
			$assoc_ids = array();
			$orig_id   = 0;

			if ($useAssocs && $record->language !== '*')
			{
				$associations = \Joomla\CMS\Language\Associations::getAssociations('com_content', '#__content', 'com_content.item', $item_id);

				foreach ($associations as $tag => $association)
				{
					if ((int) $association->id === (int) $item_id)
					{
						continue;
					}

					if (!in_array((int) $association->id, $excluded_ids, true))
					{
						$assoc_ids[] = (int) $association->id;
					}

					if (substr($tag, 0, 2) === $site_default && substr($record->language, 0, 2) !== $site_default)
					{
						$orig_id = (int) $association->id;
					}
				}
			}

			// Values of the original item
			$orig_values = null;

			if ($orig_id && $untranslatable_names)
			{
				if ($orig_item = $record_model->getItem($orig_id, $check_view_access = false, $no_cache = true, $force_version = 0))
				{
					$orig_items  = array($orig_item);
					$orig_all    = FlexicontentFields::getCustomFieldValues($orig_items, 'item');
					$orig_values = (array) reset($orig_all);
				}
			}

			$item = $record_model->getItem($item_id, $check_view_access = false, $no_cache = true, $force_version = 0);

			if (!$item)
			{
				$failed[$item_id] = 'not found';
				continue;
			}

			// Existing values of the custom fields
			$items               = array($item);
			$items_custom_values = FlexicontentFields::getCustomFieldValues($items, 'item');
			$current             = (array) reset($items_custom_values);

			// Like the item form does, use values of the original item for non-translatable fields, so that saving does not overwrite them with stale copies
			if ($orig_values !== null)
			{
				foreach ($untranslatable_names as $n)
				{
					$current[$n] = isset($orig_values[$n]) ? $orig_values[$n] : array();
				}
			}

			$data = array('id' => $item_id, 'vstate' => 2, 'custom' => $current);
			$changed = false;
			$changed_names = array();

			foreach ($ops as $field_id => $op)
			{
				// Field is not assigned to the type of the item
				if (!in_array((int) $item->type_id, $op->type_ids))
				{
					$skipped[$field_id] = isset($skipped[$field_id]) ? $skipped[$field_id] + 1 : 1;
					continue;
				}

				$existing = $this->_batchCleanValues(isset($current[$op->name]) ? (array) $current[$op->name] : array());

				// Fields whose value is a set of options
				if ($op->is_arr)
				{
					// Existing options, as groups (one group per value)
					$groups = array();
					foreach ($existing as $e)
					{
						if ($g = $this->_batchFlatten(array($e)))
						{
							$groups[] = $g;
						}
					}
					$existing_flat = $this->_batchFlatten($groups);
					$op_flat       = $op->values ? reset($op->values) : array();

					switch ($op->mode)
					{
						case 'replace':
							$new = $op->values;
							break;

						case 'fill':
							$new = $groups ?: $op->values;
							break;

						case 'clear':
							$new = array();
							break;

						default:  // add
							$added = array_values(array_diff($op_flat, $existing_flat));
							// Separate groups of options only if the field allows several values, otherwise the plugin keeps only the first group
							$new   = !$added ? $groups : ($op->groups ? array_merge($groups, array($added)) : array(array_merge($existing_flat, $added)));
					}

					if (json_encode($new) === json_encode($groups))
					{
						continue;
					}

					$data['custom'][$op->name] = $new;
					$changed_names[] = $op->name;
					$changed = true;
					continue;
				}

				switch ($op->mode)
				{
					case 'replace':
						$new = $op->values;
						break;

					case 'fill':
						$new = $existing ?: $op->values;
						break;

					case 'clear':
						$new = array();
						break;

					default:  // add
						$known = array_map('json_encode', $existing);
						$new   = $existing;

						foreach ($op->values as $v)
						{
							if ($op->max_values > 0 && count($new) >= $op->max_values)
							{
								break;
							}

							if (!in_array(json_encode($v), $known))
							{
								$new[]   = $v;
								$known[] = json_encode($v);
							}
						}
				}

				if ($new === $existing)
				{
					continue;
				}

				$data['custom'][$op->name] = $new;
				$changed_names[] = $op->name;
				$changed = true;
			}

			if (!$changed)
			{
				$nochange[] = $item_id;
				continue;
			}

			$app->input->set('unique_tmp_itemid', $item_id);
			$record_model->changedCustomFields = $changed_names;
			$result = $record_model->store($data, true, $excluded_ids);
			$app->input->set('unique_tmp_itemid', null);

			if ($result)
			{
				$updated[] = $item_id;

				// Saving an item, also sets the values of its non-translatable fields to the items it is associated with
				foreach ($ops as $op)
				{
					if (in_array($op->name, $untranslatable_names) && isset($data['custom'][$op->name]))
					{
						foreach ($assoc_ids as $assoc_id)
						{
							if (!in_array($assoc_id, $cid))
							{
								$propagated[$assoc_id] = $assoc_id;
							}
						}
					}
				}
			}
			else
			{
				$failed[$item_id] = $record_model->getError() ?: 'unknown error';
				\Joomla\CMS\Log\Log::add('Batch set fields, failed to store item ' . $item_id . ': ' . $failed[$item_id], \Joomla\CMS\Log\Log::WARNING);
			}
		}

		foreach ($skipped as $field_id => $count)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_BATCH_FIELD_SKIPPED_N_ITEMS', $ops[$field_id]->label, $count), 'warning');
		}

		if ($noperm)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_FIELDS_NO_PERMISSION') . ': ' . implode(',', $noperm), 'warning');
		}

		if ($locked)
		{
			$list = array();
			foreach ($locked as $id => $name)
			{
				$list[] = $id . ' (' . $name . ')';
			}
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_FIELDS_CHECKED_OUT') . ': ' . implode(', ', $list), 'warning');
		}

		foreach ($failed as $id => $reason)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_BATCH_FIELDS_FAILED_ITEM') . ' ' . $id . ': ' . $reason, 'warning');
		}

		if ($nochange)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_BATCH_FIELDS_NO_CHANGE', count($nochange), implode(',', $nochange)), 'notice');
		}

		if ($propagated)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_BATCH_FIELDS_TRANSLATIONS_ALSO', count($propagated), implode(',', $propagated)), 'notice');
		}

		return \Joomla\CMS\Language\Text::sprintf('FLEXI_BATCH_FIELDS_UPDATED', count($ops), count($updated));
	}


	/**
	 * Flatten (nested / serialized) field values into a list of unique non-empty strings
	 *
	 * @param   array  $values  Field values
	 *
	 * @return  string[]
	 */
	protected function _batchFlatten(array $values)
	{
		$flat = array();

		foreach ($values as $v)
		{
			$v = flexicontent_db::unserialize_array($v, $force_array = false, $force_value = true);

			if (is_array($v))
			{
				$flat = array_merge($flat, $this->_batchFlatten($v));
			}
			elseif (strlen(trim((string) $v)))
			{
				$flat[] = (string) $v;
			}
		}

		return array_values(array_unique($flat));
	}


	/**
	 * Normalize field values: unserialize them, and remove empty ones
	 *
	 * @param   array  $values  Field values
	 *
	 * @return  array  Re-indexed, non-empty values
	 */
	protected function _batchCleanValues(array $values)
	{
		$clean = array();

		foreach ($values as $v)
		{
			$v = flexicontent_db::unserialize_array($v, $force_array = false, $force_value = true);

			if (is_array($v))
			{
				$v = array_map(function ($x) { return is_string($x) ? trim($x) : $x; }, $v);

				if (!array_filter($v, function ($x) { return is_array($x) ? !empty($x) : strlen((string) $x); }))
				{
					continue;
				}
			}
			elseif (!strlen(trim((string) $v)))
			{
				continue;
			}

			$clean[] = $v;
		}

		return $clean;
	}


	/**
	 * Check in a record
	 *
	 * @since	3.3
	 */
	public function checkin()
	{
		parent::checkin();
	}


	/**
	 * Cancel the edit, check in the record and return to the records manager
	 *
	 * @return bool
	 *
	 * @since 3.3
	 */
	public function cancel()
	{
		$result = parent::cancel();

		// The data of a refused save are given up too
		$this->getModel($this->record_name)->clearFormData();

		return $result;
	}


	/**
	 * Keep the posted data of a refused save in the session, the form of the same item will show them again
	 *
	 * @param   int     $form_id            The item that the form was opened for, 0 for a new one
	 * @param   array   $data               The posted item properties
	 * @param   array   $custom             The posted custom fields
	 * @param   array   $jfdata             The posted translations
	 * @param   string  $unique_tmp_itemid  The temporary id of the uploads of a new item
	 */
	private function _keepFormData($form_id, $data, $custom, $jfdata, $unique_tmp_itemid)
	{
		$app = \Joomla\CMS\Factory::getApplication();
		$key = $this->option . '.edit.' . $this->record_name . '.';

		$app->setUserState($key . 'data', array('form_id' => (int) $form_id) + $data);
		$app->setUserState($key . 'custom', $custom);
		$app->setUserState($key . 'jfdata', $jfdata);
		$app->setUserState($key . 'unique_tmp_itemid', $unique_tmp_itemid);
	}


	/**
	 * Logic to publish records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function publish()
	{
		parent::publish();
	}


	/**
	 * Logic to unpublish records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function unpublish()
	{
		parent::unpublish();
	}


	/**
	 * Method to toggle the featured setting of a list of records
	 *
	 * @return  void
	 *
	 * @since   3.2
	 */
	public function featured()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken() or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app   = \Joomla\CMS\Factory::getApplication();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$cid    = $this->input->get('cid', array(), 'array');
		$values = array('featured' => 1, 'unfeatured' => 0);
		$value  = ArrayHelper::getValue($values, $this->task, 0, 'int');

		// Access checks.
		foreach ($cid as $i => $id)
		{
			if (!$user->authorise('core.edit.state', 'com_content.article.' . (int) $id))
			{
				// Prune items that you can't change.
				unset($cid[$i]);
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ITEM') . ': ' . $id . ' - ' . \Joomla\CMS\Language\Text::_('JLIB_APPLICATION_ERROR_EDITSTATE_NOT_PERMITTED'), 'warning');
			}
		}

		if (empty($cid))
		{
			$app->setHeader('status', '500', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), 'error');
			$this->setRedirect($this->returnURL);

			return;
		}

		// Get the model.
		$record_model = $this->getModel($this->record_name);

		// Update featured flag (model will also handle cache cleaning)
		if (!$record_model->featured($cid, $value))
		{
			$app->enqueueMessage($record_model->getError(), 'error');
			$app->redirect($this->returnURL);
		}

		$message = $value == 1
			? \Joomla\CMS\Language\Text::plural('COM_CONTENT_N_ITEMS_FEATURED', count($cid))
			: \Joomla\CMS\Language\Text::plural('COM_CONTENT_N_ITEMS_UNFEATURED', count($cid));
		$this->setRedirect($this->returnURL, $message);
	}


	/**
	 * Logic to modify the state of records, other state modifications tasks are wrappers to this task
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function changestate($state = null)
	{
		return parent::changestate($state);
	}


	/**
	 * Logic to submit item to approval
	 *
	 * @access public
	 * @return void
	 *
	 * @since 1.5
	 */
	function approval()
	{
		$app    = \Joomla\CMS\Factory::getApplication();
		$isSite = $app->isClient('site');
		$tokarr = $app->isClient('site') ? 'request' : 'post';

		// Check for request forgeries, use REQUEST in the case of FRONTEND (which may uses GET urls)
		\Joomla\CMS\Session\Session::checkToken($tokarr) or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// FRONTEND: get item ID via 'id' URL variable, instead of 'cid' (BACKEND)
		$cid_name = $isSite ? 'id' : 'cid';
		$cid = $this->input->get($cid_name, array(), 'array');
		$cid = ArrayHelper::toInteger($cid);

		if (!count($cid))
		{
			$app->setHeader('status', '500 Internal Server Error', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_APPROVAL_SELECT_ITEM_SUBMIT'), 'warning');
			$app->redirect($this->returnURL);
		}

		// Approve item(s) (model will also handle cache cleaning)
		$record_model = $this->getModel($this->record_name);
		$msg = $record_model->approval($cid);

		$this->setRedirect($this->returnURL, $msg, 'message');
	}


	/**
	 * Logic to delete records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function remove()
	{
		$app    = \Joomla\CMS\Factory::getApplication();
		$isSite = $app->isClient('site');
		$tokarr = $app->isClient('site') ? 'request' : 'post';

		// Check for request forgeries, use REQUEST (frontend uses GET urls)
		\Joomla\CMS\Session\Session::checkToken($tokarr) or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Frontend may use GET request, before calling parent task method, set token to POST too
		if ($isSite && !\Joomla\CMS\Session\Session::checkToken('post'))
		{
			$this->input->post->set(\Joomla\CMS\Session\Session::getFormToken(), '1');
		}

		// FRONTEND: Get extra variables
		if ($isSite)
		{
			// These are needed in case we are in item view and we need to redirect to a different URL after deletion (to deleted item's category)
			$catid = $this->input->getInt('cid');
			$isitemview = $this->input->getInt('isitemview');
			$returnURL = $this->input->getString('returnURL', '');

			// Get item ID from 'id' URL variable and set it back to 'cid' URL variable
			$cid = $this->input->get('id', array(), 'array');
			$cid = ArrayHelper::toInteger($cid);
			$this->input->set('cid', $cid);
		}

		$result = parent::remove();

		/**
		 * FRONTEND: Check if we cannot redirect back to the deleted item
		 */
		if ($isSite && $result && $returnURL)
		{
			$this->setRedirect(base64_decode($returnURL));
		}
		elseif ($isSite && $result && reset($cid) === $this->input->getInt('id') && $isitemview)
		{
			$non_sef_link = FlexicontentHelperRoute::getCategoryRoute($catid, $Itemid = 0, $urlvars = array());
			$category_link = \Joomla\CMS\Router\Route::_($non_sef_link);
			$this->setRedirect($category_link);
		}
	}


	/**
	 * Restore an old version: open the item form with that version loaded, as the version history of the form does.
	 * The user sees the old values and saves the form. The save creates a new version, updates the search indexes
	 * and applies every rule of the form (hidden fields, field value rights, approval).
	 * The task writes nothing itself.
	 *
	 * @return void
	 *
	 * @since 1.5
	 */
	function restore()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app  = \Joomla\CMS\Factory::getApplication();
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$id			= $this->input->getInt('id', 0);
		$version	= $this->input->getInt('version', 0);
		$record_model = $this->getModel($this->record_name);

		// Check access: user must be able to edit the item
		$record = $id ? $record_model->getRecord($id) : null;

		if (!$record || empty($record->id) || !$record_model->canEdit($record))
		{
			$app->setHeader('status', '403 Forbidden', true);
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');

			return;
		}

		// An item that another user has locked is refused here, as the form refuses it (also for a user who may check in the items of others)
		$__tblType = $this->records_jtable;
		$__tblPrefix = '';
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
		$item->load($id);

		if ($item->checked_out && $item->checked_out != $user->id)
		{
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('JLIB_APPLICATION_ERROR_CHECKIN_USER_MISMATCH'), 'error');

			return;
		}

		$ctrlTask = 'task=items.edit';
		$editURL  = 'index.php?option=com_flexicontent&' . $ctrlTask . '&cid[]=' . $id;

		// A version that this item does not have cannot be loaded: the form opens with the current values and says so
		if (!$version || !$record_model->hasVersion($id, $version))
		{
			$this->setRedirect($editURL, \Joomla\CMS\Language\Text::_('FLEXI_NOTHING_TO_RESTORE'));

			return;
		}

		// The edit task checks the right to edit again, checks the item out and loads the version
		$this->setRedirect($editURL . '&version=' . $version, \Joomla\CMS\Language\Text::sprintf('FLEXI_VERSION_LOADED_SAVE_TO_RESTORE', $version));
	}


	/**
	 * Mark (or unmark) one version as a permanent backup for an item.
	 * Only one version per item can be permanent; it is excluded from version rotation.
	 *
	 * @return void
	 */
	function setversionkeep()
	{
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app     = \Joomla\CMS\Factory::getApplication();
		$cid     = $this->input->get('cid', array(), 'array');
		$id      = $this->input->getInt('id', !empty($cid[0]) ? (int) $cid[0] : 0);
		$version = $this->input->getInt('version', 0);

		$record_model = $this->getModel($this->record_name);
		$record = $id ? \FLEXIUtilities::getVersionRecord($id) : null;

		if (!$record || empty($record->id) || !$record_model->canEdit($record))
		{
			$app->setHeader('status', '403 Forbidden', true);
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');

			return;
		}

		$result = \FLEXIUtilities::setVersionKeep($id, $version);
		if (!$result['success'])
		{
			$app->setHeader('status', '404', true);
			$this->setRedirect($this->returnURL, $result['error'], 'error');

			return;
		}

		$msg = \Joomla\CMS\Language\Text::sprintf(
			$result['keep'] ? 'FLEXI_VERSION_KEPT' : 'FLEXI_VERSION_UNKEPT',
			$version
		);

		if ($app->input->getCmd('format') === 'raw')
		{
			echo json_encode(array('success' => 1, 'version' => $version, 'keep' => $result['keep'], 'message' => $msg));
			jexit();
		}

		$this->setRedirect('index.php?option=com_flexicontent&task=items.edit&cid[]=' . (int) $id, $msg);
	}


	/**
	 * Logic to set the access level of the records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function access()
	{
		parent::access();
	}


	/**
	 * Logic to set the value of custom field(s) via a task call
	 *
	 * @param   array|null  $cid       the ids of the content items to update
	 * @param   array|null  $custom    the values of multiple custom fields indexed by their field name
	 * @param   bool        $checkACL  indicate to check ACL (yes by default)
	 *                                 this should be turned off only when doing direct calls ... e.g. via a CLI script
	 * @return void
	 *
	 * @throws Exception
	 * @since 3.3
	 */
	public function field_set_value(?array $cid = null, ?array $custom = null, bool $checkACL = true)
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$app   = \Joomla\CMS\Factory::getApplication();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$isAdmin  = $app->isClient('administrator');

		// Get model
		//$records_model = $this->getModel($this->record_name_pl);

		if (!$custom)
		{
			// Get field name
			$fieldname = $this->input->get('fieldname', '', 'string');
			// Get new field value
			$values = $this->input->get('values', array(), 'array');

			// Check if field name was provided
			if (!$fieldname)
			{
				$app->setHeader('status', '400 Bad request', true);
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('No fieldname was provided'), 'error');
				$this->setRedirect($this->returnURL);

				return;
			}
			// Check if values were provided
			if ($values === null)
			{
				$app->setHeader('status', '400 Bad request', true);
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('No values were provided'), 'error');
				$this->setRedirect($this->returnURL);

				return;
			}

			// Update this single field
			$custom = [$fieldname => $values];
		}

		// Get and sanitize records ids
		$cid = $cid ?: $this->input->get('cid', array(), 'array');
		$cid = ArrayHelper::toInteger($cid);

		// Check at least one item was selected
		if (!count($cid))
		{
			$app->setHeader('status', '400 Bad request', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), 'error');
			$this->setRedirect($this->returnURL);

			return;
		}

		/**
		 * Find and excluded records that user cannot edit
		 */
		$record_model = $this->getModel($this->record_name);
		$errors = [];
		$modified = 0;

		if ($checkACL)
		{
			$cid_noauth = [];
			foreach ($cid as $i => $_id)
			{
				// The item model keeps the first loaded record: getRecord() of another id returns it again,
				// so load each item explicitly, otherwise every id is checked against the first item's permissions
				$record = $record_model->getItem($_id, $check_view_access = false, $no_cache = true);

				if (!$record || !$record_model->canEdit($record))
				{
					$cid_noauth[] = $_id;
					unset($cid[$i]);
				}
			}

			$is_authorised = count($cid);

			$msg_noauth = \Joomla\CMS\Language\Text::_('These items cannot be changed')
				. ': ' . implode(',', $cid_noauth)
				. ',' . \Joomla\CMS\Language\Text::_('FLEXI_REASON_NO_EDIT_PERMISSION');

			// Check access
			if (!$is_authorised)
			{
				$app->enqueueMessage($msg_noauth, 'error');
				$app->setHeader('status', '403 Forbidden', true);

				if ($this->input->getCmd('tmpl') !== 'component')
				{
					$this->setRedirect($this->returnURL);
				}

				return;
			}
			elseif (count($cid_noauth))
			{
				$errors[] = $msg_noauth;
			}
		}


		foreach ($cid as $item_ID)
		{
			// EITHER Load existing item into the ITEM model
			$item = $record_model->getItem($item_ID, $check_view_access = false, $no_cache = true, $force_version = 0);
			// You can use $item to get existing values
			if (!$item)
			{
				$errors[] = 'item ' . $item_ID . ' not found';
				continue;
			}

			// IMPORTANT: Get existing field values for the item
			$items               = array($item);
			$items_custom_values = FlexicontentFields::getCustomFieldValues($items, 'item');
			$data['custom']      = reset($items_custom_values) ?: array(); // Get data of first item (none if the item has no field values yet)

			// Indicate which item to update
			$data['id'] = $item_ID;
			$data['vstate']  = 2;  // item version is approved

			// Custom fields
			foreach($custom as $fieldname => $values)
			{
				$data['custom'][$fieldname] = $values;  // Values is an array
			}

			// Custom field values are filtered by field so we do not need to validate anything else
			$validated_data = $data; // $record_model->validate($record_model->getForm(), $data);

			// Store the new / existing item and log the result in file and on screen
			$app->input->set('unique_tmp_itemid', $validated_data['id']);
			$record_model->changedCustomFields = array_keys($custom);
			$result = $record_model->store($validated_data, $checkACL);
			$app->input->set('unique_tmp_itemid', null);
			if (!$result)
			{
				$msg = 'Failed to store item ' . $item_ID . ': ' . $record_model->getError();
				\Joomla\CMS\Log\Log::add($msg);
				$errors[] = $msg;
			}
			else
			{
				$modified++;
			}
		}

		// Clear dependent cache data
		$this->_cleanCache();

		$msg = $modified . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_RECORDS_MODIFIED');

		if ($this->input->get('is_ajax') && $errors)
		{
			$app->setHeader('status', '400 Bad Request', true);
			$app->setHeader('Content-Type', 'text/plain; charset=utf-8', true);
			$app->sendHeaders();
			echo $msg . "\n" . implode("\n", $errors);
			$app->close();
		}

		if ($this->input->get('is_ajax')) die('OK');

		foreach ($errors as $error)
		{
			$app->enqueueMessage(htmlspecialchars($error, ENT_QUOTES, 'UTF-8'), 'error');
		}

		$this->setRedirect($this->returnURL, $msg, $errors ? ($modified ? 'warning' : 'error') : 'message');
	}


	/**
	 * Method to fetch the tags edit field for the edit form, this is currently NOT USED
	 *
	 * @since 1.5
	 */
	public function gettags()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken() or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$id    = $this->input->get('id', 0, 'int');
		$record_model = $this->getModel($this->record_name);
		$tags  = $record_model->gettags();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Get tag ids if non-new item
		$used = $id ? $record_model->getUsedtagsIds($id) : null;
		$used = is_array($used) ? $used : array();

		$permission = FlexicontentHelperPerm::getPerm();
		$CanCreateTags = $permission->CanCreateTags;
		$CanUseTags    = $permission->CanUseTags;

		$CanUseTags = $CanUseTags ? '' : ' disabled="disabled"';
		$n = count($tags);
		$html = '';

		// Create list of current item's already assigned tags
		if ($n)
		{
			$html .= '<div class="fc_tagbox" id="fc_tagbox">';
			$html .= '<ul id="ultagbox">';

			for ($i = 0, $n; $i < $n; $i++)
			{
				$tag = $tags[$i];

				if (!in_array($tag->id, $used))
				{
					continue; // Tag not assigned to item
				}

				if ($CanUseTags && in_array($tag->id, $used))
				{
					$html .= '
					<li class="tagitem">
						<span>' . $tag->name . '</span>
						<input type="hidden" name="jform[tag][]" value="' . $tag->tid . '" />
						<a href="#" class="deletetag" title="' . \Joomla\CMS\Language\Text::_('FLEXI_DELETE_TAG') . '"></a>
					</li>';
				}
				else
				{
					$html .= '
					<li class="tagitem plain">
						<span>' . $tag->name . '</span>
						<input type="hidden" name="jform[tag][]" value="' . $tag->tid . '" />
					</li>';
				}
			}

			$html .= '</ul>';
			$html .= '</div>';
			$html .= '<div class="fcclear"></div>';
		}

		if ($CanCreateTags)
		{
			$html .= '
			<div class="fc_addtag">
				<label for="addtags">' . \Joomla\CMS\Language\Text::_('FLEXI_ADD_TAG') . '</label>
				<input type="text" id="tagname" class="inputbox" size="30" />
				<input type="button" class="fc_button" value="' . \Joomla\CMS\Language\Text::_('FLEXI_ADD') . '" onclick="addtag()" />
			</div>';
		}

		echo $html;
	}


	/**
	 * Logic to display batch form for modifying multiple records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function batch()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$app   = \Joomla\CMS\Factory::getApplication();
		$db    = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$cid = $this->input->get('cid', array(), 'array');
		$cid = ArrayHelper::toInteger($cid);

		// Check at least one item was selected
		if (!count($cid))
		{
			$app->setHeader('status', '500', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), 'error');
			$this->setRedirect($this->returnURL);

			return;
		}

		// Calculate access of copyitems task
		$canCopy = $user->authorise('flexicontent.copyitems', 'com_flexicontent');

		// Check access
		if (!$canCopy)
		{
			$app->setHeader('status', 403);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$app->redirect($this->returnURL);
		}

		// Access check
		$copytask_allow_uneditable = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('copytask_allow_uneditable', 1);

		if (!$copytask_allow_uneditable)
		{
			// Remove uneditable items
			$auth_cid = array();
			$non_auth_cid = array();

			// Get record owner and other record data
			$q = $this->_getRecordsQuery($cid, array('id', 'created_by', 'catid'));
			$itemdata = $db->setQuery($q)->loadObjectList('id');

			// Check authorization for edit operation
			foreach ($cid as $id)
			{
				$isOwner = $itemdata[$id]->created_by == $user->id;
				$asset = 'com_content.article.' . $id;
				$canEdit = $user->authorise('core.edit', $asset) || ($user->authorise('core.edit.own', $asset) && $isOwner);

				if ($canEdit)
				{
					$auth_cid[] = $id;
				}
				else
				{
					$non_auth_cid[] = $id;
				}
			}

			// echo "<pre>"; echo "authorized:\n"; print_r($auth_cid); echo "\n\nNOT authorized:\n"; print_r($non_auth_cid); echo "</pre>"; exit;
		}
		else
		{
			$auth_cid = & $cid;
			$non_auth_cid = array();
		}

		// Set warning for uneditable items
		if (count($non_auth_cid))
		{
			$msg_noauth = \Joomla\CMS\Language\Text::_('FLEXI_CANNOT_COPY_ASSETS') . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_REASON_NO_EDIT_PERMISSION')
				. '<br>' . \Joomla\CMS\Language\Text::_('FLEXI_ROWS_SKIPPED') . ' : '. implode(',', $non_auth_cid);
			$app->enqueueMessage($msg_noauth, 'warning');

			if (!count($auth_cid))  // Cancel task if no items can be copied
			{
				$app->redirect($this->returnURL);
			}
		}

		// Set only authenticated item ids, to be used by the parent display method ...
		$cid = $this->input->set('cid', $auth_cid);

		// Display the form of the task
		parent::display();
	}
}
