<?php
/**
 * @package         FLEXIcontent
 * @version         3.4
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2020, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */


defined( '_JEXEC' ) or die( 'Restricted access' );
// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FCField' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/fcfield/parentfield.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

class plgFlexicontent_fieldsAccount_via_submit extends FCField
{
	//static $prior_to_version = "3.2";  // Display message for non free plugin
	static $field_types = null; // Automatic, do not remove since needed for proper late static binding, define explicitely when a field can render other field types
	var $task_callable = null;  // Field's methods allowed to be called via AJAX

	// ***
	// *** CONSTRUCTOR
	// ***

	public function __construct( &$subject, $params )
	{
		parent::__construct( $subject, $params );
	}



	// ***
	// *** DISPLAY methods, item form & frontend views
	// ***

	// Method to create field's HTML display for item form
	public function onDisplayField(&$field, &$item)
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;

		$field->label = $field->parameters->get('label_form') ? \Joomla\CMS\Language\Text::_($field->parameters->get('label_form')) : \Joomla\CMS\Language\Text::_($field->label);

		// initialize framework objects and other variables
		$document = \Joomla\CMS\Factory::getApplication()->getDocument();
		$cparams  = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );

		$tooltip_class = 'hasTooltip';
		$add_on_class    = $cparams->get('bootstrap_ver', 2)==2  ?  'add-on' : 'input-group-addon';
		$input_grp_class = $cparams->get('bootstrap_ver', 2)==2  ?  'input-append input-prepend' : 'input-group';
		$btn_item_class  = $cparams->get('bootstrap_ver', 2)==2  ?  'btn' : 'btn btn-outline-secondary';
		$btn_group_class = $cparams->get('bootstrap_ver', 2)==2  ?  'btn-group' : 'btn-group';
		$form_font_icons = $cparams->get('form_font_icons', 1);
		$font_icon_class = $form_font_icons ? ' fcfont-icon' : '';
		$font_icon_class .= FLEXI_J40GE ? ' icon icon- ' : '';


		// ****************
		// Number of values
		// ****************
		$required   = (int) $field->parameters->get('required', 0);
		$required   = $required ? ' required' : '';


		// *************
		// Email address
		// *************

		// Input field display size & max characters
		$size       = (int) $field->parameters->get( 'size', 30 ) ;
		$maxlength  = (int) $field->parameters->get( 'maxlength', 0 ) ;   // client/server side enforced
		$inputmask	= $field->parameters->get( 'inputmask', 'email' ) ;

		// create extra HTML TAG parameters for the form field
		$attribs = $field->parameters->get( 'extra_attributes', '' ) ;
		if ($maxlength) $attribs .= ' maxlength="'.$maxlength.'" ';
		$attribs .= ' size="'.$size.'" ';
		$classes = $required;

		static $inputmask_added = false;
	  if ($inputmask && !$inputmask_added) {
			$inputmask_added = true;
			flexicontent_html::loadFramework('inputmask');
		}
		if ($inputmask) {
			$attribs .= " data-inputmask=\" 'alias': 'email' \" ";
			$classes .= ' has_inputmask';
		}
		$classes .= ' validate-email';


		// **********************************
		// Full, first, last names (optional)
		// **********************************

		// Optional properties
		$usefull   = $field->parameters->get( 'use_full', 0 ) ;
		$usefirst  = $field->parameters->get( 'use_first', 0 ) ;
		$uselast   = $field->parameters->get( 'use_last', 0 ) ;

		if ( !$field->parameters->get('initialized',0) ) $this->initialize($field);

		// Initialise property with default value
		if ( !$item->id ) {
			$value = array();
			$value['addr'] = '';
			$value['full'] = '';
			$value['first'] = '';
			$value['last'] = '';
		}

		// CSS classes of value container
		$value_classes  = 'fcfieldval_container valuebox fcfieldval_container_'.$field->id;

		// Field name and HTML TAG id
		$fieldname = 'custom['.$field->name.']';
		$elementid = 'custom_'.$field->name;

		$js = '';
		$css = '
		div[class^="fcfield_avs_box-"] {
			clear: both;
			float: left !important;
		}
		';
		if (!defined('FLEXI_NO_SITE_ASSETS'))
		{
			if ($js)  $document->getWebAssetManager()->addInlineScript($js);
			if ($css) $document->getWebAssetManager()->addInlineStyle($css);
		}


		/**
		 * Create field's HTML display for item form
		 */

		$field->html = array();

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		if ($item->id)
		{
			if ($field->parameters->get('display_item_owner', 0))
			{
				$owner = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById((int) $item->created_by);
			  $field->html[] = '
			  <div class="'.$input_grp_class.' fc-xpended">
				  <span class="' . $add_on_class . ' fc_acc_via_mail_item_owner">'.\Joomla\CMS\Language\Text::_( 'FLEXI_ACCOUNT_V_SUBMIT_ITEM_OWNER' ).'</span>
				  <span class="' . $add_on_class . '" style="font-weight: bold; background: #f7f7f7; padding-left: 32px; padding-right: 32px;">
				  	<span class="fc_acc_via_mail_owner_name">'.$owner->name.'</span>
				  	<span class="fc_acc_via_mail_owner_uname">['.$owner->username.']</span>
				  </span>
				 </div>
				 ';
				//<span class="fc_acc_via_mail_owner_uid">: '.$owner->id.'</span>';
			}
		}
		elseif ($user->id)
		{
			if ($field->parameters->get('display_when_logged', 0))
			{
			  $field->html[] = '
			  <div class="'.$input_grp_class.' fc-xpended">
				  <span class="' . $add_on_class . ' fc_acc_via_mail_logged_as">'.\Joomla\CMS\Language\Text::_( 'FLEXI_ACCOUNT_V_SUBMIT_LOGGED_AS' ).'</span>
				  <span class="' . $add_on_class . '" style="font-weight: bold; background: #f7f7f7; padding-left: 32px; padding-right: 32px;">
			  		<span class="fc_acc_via_mail_owner_name">'.$user->name.'</span>
			  		<span class="fc_acc_via_mail_owner_uname">['.$user->username.']</span>
				  </span>
				 </div>
				';
				//<span class="fc_acc_via_mail_owner_uid">: '.$user->id.'</span>';
			}
		}
		else
		{
			$n = 0;
			$fieldname_n = $fieldname.'['.$n.']';
			$elementid_n = $elementid.'_'.$n;

			$value['addr'] = !empty($value['addr']) ? $value['addr'] : '';
			$addr = '
				<div class="fcfield_avs_box-addr nowrap_box">
					<label class="label">'.\Joomla\CMS\Language\Text::_( 'FLEXI_ACCOUNT_V_SUBMIT_ADDR' ).'</label>
					<input class="avs_addr fcfield_textval'.$classes.'" name="'.$fieldname_n.'[addr]" id="'.$elementid_n.'" type="text" value="'.htmlspecialchars(\Joomla\CMS\String\PunycodeHelper::emailToUTF8($value['addr']), ENT_COMPAT, 'UTF-8').'" '.$attribs.' />
				</div>';

			$full = '';

			if ($usefull)
			{
				$value['full'] = !empty($value['full']) ? $value['full'] : '';
				$full = '
				<div class="fcfield_avs_box-full nowrap_box">
					<label class="label">'.\Joomla\CMS\Language\Text::_( 'FLEXI_ACCOUNT_V_SUBMIT_FULLNAME' ).'</label>
					<input class="avs_full fcfield_textval" name="'.$fieldname_n.'[full]" type="text" size="'.$size.'" value="'.htmlspecialchars($value['full'], ENT_COMPAT, 'UTF-8').'" />
				</div>';
			}

			$first = '';

			if ($usefirst)
			{
				$value['first'] = !empty($value['first']) ? $value['first'] : '';
				$first = '
				<div class="fcfield_avs_box-first nowrap_box">
					<label class="label">'.\Joomla\CMS\Language\Text::_( 'FLEXI_ACCOUNT_V_SUBMIT_FIRSTNAME' ).'</label>
					<input class="avs_first fcfield_textval" name="'.$fieldname_n.'[first]" type="text" size="'.$size.'" value="'.htmlspecialchars($value['first'], ENT_COMPAT, 'UTF-8').'" />
				</div>';
			}

			$last = '';

			if ($uselast)
			{
				$value['last'] = !empty($value['last']) ? $value['last'] : '';
				$last = '
				<div class="fcfield_avs_box-last nowrap_box">
					<label class="label">'.\Joomla\CMS\Language\Text::_( 'FLEXI_ACCOUNT_V_SUBMIT_LASTNAME' ).'</label>
					<input class="avs_last fcfield_textval" name="'.$fieldname_n.'[last]" type="text" size="'.$size.'" value="'.htmlspecialchars($value['last'], ENT_COMPAT, 'UTF-8').'" />
				</div>';
			}

			$field->html[] = '
				'.$addr.'
				'.$full.'
				'.$first.'
				'.$last.'
				';
		}

		if (!count($field->html) && $field->formhidden != 4)
		{
			$field->html[] = '';
		}

		$field->html = !count($field->html)
			? null
			: '<div class="fcfieldval_container valuebox fcfieldval_container_'.$field->id.'">' . $field->html[0] .'</div>';
	}


	// Method to create field's HTML display for frontend views
	public function onDisplayFieldValue(&$field, $item, $values = null, $prop = 'display')
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;
	}



	// ***
	// *** METHODS HANDLING before & after saving / deleting field events
	// ***

	/**
	 * Count the mail of one guest submission against the mail allowance: one attempt of the visitor's address, and
	 * every mail to send against the allowance of the site
	 *
	 * @param   int  $mails  The number of mails that the submission sends
	 *
	 * @return  bool  False when the allowance is used up (or can not be counted): nothing may be sent
	 */
	protected static function consumeSubmitMailAllowance($mails)
	{
		if ((int) $mails < 1)
		{
			return true;
		}

		require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/security.php';

		try
		{
			flexicontent_security::consumeMailAttempt('guest-submit');

			for ($n = 0; $n < (int) $mails; $n++)
			{
				flexicontent_security::consumeMailSendQuota('guest-submit');
			}
		}
		catch (\RuntimeException $e)
		{
			return false;
		}

		return true;
	}


	// Method to handle field's values before they are saved into the DB
	public function onBeforeSaveField( &$field, &$post, &$file, &$item )
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;

		// Check if item is an existing item, being modified, if so then nothing to do
		$isnew = $item->_isnew;
		if (!$isnew) return;

		// Check if user is logged, if so then nothing to do
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		if ($user->id)
		{
			$post = array();
			return;
		}

		// Check if not inside form
		$app = \Joomla\CMS\Factory::getApplication();
		$layout = $app->input->get('layout', '', 'cmd');
		$task   = $app->input->get('task', '', 'cmd');
		if ( $layout != "form" && $task != 'add' && $task != 'edit' ) return;


		// Server side validation
		$maxlength  = (int) $field->parameters->get( 'maxlength', 0 ) ;

		// Make sure posted data is an array
		$post = !is_array($post) ? array($post) : $post;
		if ( !isset($post[0]) )
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage('empty FORM data for field: Account via submit', 'error');
			return false;
		}


		// **************************************************************
		// Validate data, skipping values that are empty after validation
		// **************************************************************

		$email = flexicontent_html::dataFilter($post[0]['addr'], $maxlength, 'EMAIL', 0);  // Clean bad text/html

		// Cancel item creation, if email is invalid
		if ( !$email || !\Joomla\CMS\Mail\MailHelper::isEmailAddress($email) )
		{
			$error	=
				\Joomla\CMS\Language\Text::sprintf('FLEXI_ACCOUNT_V_SUBMIT_INVALID_EMAIL', $post[0]['addr']).' '.
				\Joomla\CMS\Language\Text::_('FLEXI_ACCOUNT_V_SUBMIT_PROVIDE_VALID_EMAIL');
			\Joomla\CMS\Factory::getApplication()->enqueueMessage($error, 'error');
			return false;
		}

		$full  = flexicontent_html::dataFilter(@$post[0]['full'], 0, 'STRING', 0);
		$first = flexicontent_html::dataFilter(@$post[0]['first'], 0, 'STRING', 0);
		$last  = flexicontent_html::dataFilter(@$post[0]['last'], 0, 'STRING', 0);
		$password = \Joomla\CMS\User\UserHelper::genRandomPassword(8);
		$gender = flexicontent_html::dataFilter(@$post[0]['gender'], 0, 'STRING', 0);
		if(!$gender || !in_array($gender, array('M', 'F'))) {
			$gender = 'M';
		}
		$name = trim($full ? $full : $first.' '.$last);
		$name = $name ? $name : $email;

		// Make sure field is initialized
		$this->initialize($field);

		// Every accepted submission sends mail to an address that the guest typed: the mail of a new account, the mail with
		// the edit link, or both. That mail counts against the allowance of the other mail that a visitor can cause
		$mails = ((int) $field->parameters->get('create_accounts', 0) ? 1 : 0) + ((int) $field->parameters->get('create_coupons', 0) ? 1 : 0);

		if (!static::consumeSubmitMailAllowance($mails))
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ACCOUNT_V_SUBMIT_TOO_MANY_SUBMISSIONS'), 'error');
			return false;
		}

		// Check email already used
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$db->setQuery('SELECT id FROM #__users WHERE email = ' . $db->Quote($email));
		$existingUserID = $db->loadResult();

        // Supplying an existing email address is not proof of account ownership.
        if ($existingUserID)
        {
            $app = \Joomla\CMS\Factory::getApplication();
            $app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_ACCOUNT_V_SUBMIT_EMAIL_EXISTS', $email), 'error');
            return false;
        }

		// The edit coupon table may be non-transactional. Remove a failed coupon explicitly.
		$sendCoupon = function () use ($db, &$item, &$field, $email) {
			if (!$field->parameters->get('create_coupons', 0)) return true;

			/**
			 * A coupon gives edit access to the item that has its id. Remove what an earlier item left behind: a coupon of this id
			 * (this item is new, so that coupon belongs to an item that is gone) and coupons of items that no longer exist,
			 * e.g. because the save of a new item was aborted after its coupon was created
			 */
			$query = 'DELETE FROM #__flexicontent_edit_coupons'
				. ' WHERE id = ' . (int) $item->id . ' OR id NOT IN (SELECT c.id FROM #__content AS c)';
			$db->setQuery( $query );
			$db->execute();

			$token = bin2hex(random_bytes(32));
			$query = 'INSERT #__flexicontent_edit_coupons '
				. 'SET timestamp = '.time()
				. ', email = '.$db->Quote($email)
				. ', token = ' . $db->Quote($token)
				. ', id = ' . $item->id
				;
			$db->setQuery( $query );
			$db->execute();
			$sent = false;
			try
			{
				$sent = $this->sendEditCoupon($item, $field, $email, $token);
				return $sent;
			}
			finally
			{
				if (!$sent)
				{
					$db->setQuery('DELETE FROM #__flexicontent_edit_coupons WHERE id = ' . (int) $item->id
						. ' AND token = ' . $db->quote($token))->execute();
				}
			}
		};

		if (!$field->parameters->get('create_accounts', 0))
		{
			if (!$sendCoupon()) return false;
			return;
		}

		$newUserID = $this->registerUser($name, $email, $email, $password, $gender, $field, $sendCoupon);
		if (!$newUserID)
		{
			$error = \Joomla\CMS\Language\Text::_('FLEXI_ACCOUNT_V_SUBMIT_ACCOUNT_CREATION_FAILED');
			\Joomla\CMS\Factory::getApplication()->enqueueMessage($error, 'error');
			return false;
		}

		$item->created_by = $newUserID;
	}


	// Method to take any actions/cleanups needed after field's values are saved into the DB
	public function onAfterSaveField( &$field, &$post, &$file, &$item )
	{
	}


	// Method called just before the item is deleted to remove custom item data related to the field
	public function onBeforeDeleteField(&$field, &$item)
	{
		if ( !in_array($field->field_type, static::$field_types) ) return;

		// The edit coupon of the item must not outlive it: a later item that gets the same id would be editable with it
		if (empty($item->id)) return;

		try
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$db->setQuery('DELETE FROM #__flexicontent_edit_coupons WHERE id = ' . (int) $item->id)->execute();
		}
		catch (\Exception $e)
		{
			// The table is created when the field issues its first coupon, there is nothing to remove before that
		}
	}



	// ***
	// *** VARIOUS HELPER METHODS
	// ***

	function initialize(&$field)
	{
		if ( $field->parameters->get('initialized',0) ) return;  // initialization already done

		// Execute SQL installation file
		$sql_file = dirname(__FILE__) .DS. 'installation' .DS. 'install.mysql.utf8.sql';
		flexicontent_db::execute_sql_file($sql_file);

		$attribs = json_decode($field->attribs);
		$attribs->initialized = 1;
		$attribs = json_encode($attribs);

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = "UPDATE #__flexicontent_fields SET attribs=".$db->Quote($attribs) ." WHERE id = ".$field->id;
		$result = $db->setQuery($query)->execute();
	}


	/** Keep new account rows provisional until both required visitor messages have succeeded. */
	public static function registerUser($name, $username, $email, $password, $gender, &$field, ?callable $sendCoupon = null)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$createdId = 0;
		$committed = false;
		$db->transactionStart(true);
		try
		{
			if (!self::createSubmitAccount($name, $username, $email, $password, $gender, $field, $sendCoupon, $createdId))
			{
				return false;
			}

			$db->transactionCommit(true);
			$committed = true;
			return $createdId;
		}
		finally
		{
			if (!$committed)
			{
				// Use the caller's savepoint if one exists. A user plugin can veto User::delete().
				try
				{
					$db->transactionRollback(true);
				}
				finally
				{
					if ($createdId) self::checkAccountRollback($db, $createdId);
				}
			}
		}
	}


	/** Handle legacy non-transactional tables or an implicit commit by a user plugin. */
	private static function checkAccountRollback($db, $id)
	{
		try
		{
			if (!$db->setQuery('SELECT id FROM #__users WHERE id = ' . (int) $id)->loadResult()) return;
			$user = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById((int) $id);
			if ((int) $user->id === (int) $id && $user->delete()
				&& !$db->setQuery('SELECT id FROM #__users WHERE id = ' . (int) $id)->loadResult()) return;
		}
		catch (\Throwable $e)
		{
			// Report only the ID. The underlying exception may contain account data.
		}

		\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ACCOUNT_V_SUBMIT_RECOVERY'), 'error');
		\Joomla\CMS\Log\Log::add('Failed submission. Check incomplete Joomla user ID ' . (int) $id, \Joomla\CMS\Log\Log::ERROR, 'com_flexicontent');
	}


	private static function createSubmitAccount($name, $username, $email, $password, $gender, &$field, $sendCoupon, &$createdId)
	{
		// Initialize new usertype setting
		\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_users', JPATH_SITE, 'en-GB', false);
		\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_users', JPATH_SITE, null, true);

		$app = \Joomla\CMS\Factory::getApplication();
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$usersConf = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_users' );

		$useractivation = $field->parameters->get('useractivation', '');
		$useractivation = (int) ($useractivation === '' ? $usersConf->get('useractivation', 2) : $useractivation);
		if (!in_array($useractivation, array(0, 1, 2), true)) $useractivation = 2;
		$new_usertype = $field->parameters->get('new_usertype', '');
		$new_usertype = (int) ($new_usertype === '' ? $usersConf->get('new_usertype', 2) : $new_usertype);
		$mail_to_admin  = $field->parameters->get('mail_to_admin', $usersConf->get('mail_to_admin', 1));  // Default: use Joomla com_users setting (1=enabled)
		$adm_email_bcc  = $field->parameters->get('adm_email_bcc', 1);  // Default: send single email to admins as BCC

		// Add 'salt' to password
		$password_clear  = $password;
		$password_hashed = \Joomla\CMS\User\UserHelper::hashPassword($password);

		$activation = \Joomla\CMS\Application\ApplicationHelper::getHash(\Joomla\CMS\User\UserHelper::genRandomPassword());

		$instance = \Joomla\CMS\User\User::getInstance();
		$instance->set('id',       0);
		$instance->set('name',     $name);
		$instance->set('username', $username);
		$instance->set('password', $password_hashed);
		$instance->set('password_clear' , $password_clear);
		$instance->set('email',    $email);
		$instance->set('usertype', 'deprecated');
		$instance->set('groups',   array($new_usertype));
		$instance->set('activation', $activation);

		// Here is possible set user profile details
		$instance->set('profile',  array('gender' =>  $gender));

		// Email with activation link
		if ($useractivation === 1 || $useractivation === 2)
		{
			$instance->set('block', 1);
		}

		// Load the users plugin group, and create the user
		\Joomla\CMS\Plugin\PluginHelper::importPlugin('user');
		if (!$instance->save() || !$instance->id) return false;

		// Only this exact newly saved account may be rolled back.
		$createdId = (int) $instance->id;
		$user = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($createdId);

		// User creation failed ?? !!
		if ( !$user->id )  return false;

		$data = $user->getProperties();
		$data['fromname'] = $app->get('fromname');
		$data['mailfrom'] = $app->get('mailfrom');
		$data['sitename'] = $app->get('sitename');
		$data['siteurl']  = \Joomla\CMS\Uri\Uri::root();
		$data['password_clear'] = $password_clear;
		$data['activation'] = $activation;


		switch ($useractivation) {
		case 2:  // Verify email, then require administrator activation
		case 1:  // Self-activate via link in email
			// Set the link to confirm the user email (activation URL)
			$uri = \Joomla\CMS\Uri\Uri::getInstance();
			$base = $uri->toString(array('scheme', 'user', 'pass', 'host', 'port'));
			$data['activate'] = $base . \Joomla\CMS\Router\Route::_('index.php?option=com_users&task=registration.activate&token=' . $data['activation'], false);

			$emailSubject = \Joomla\CMS\Language\Text::sprintf( 'COM_USERS_EMAIL_ACCOUNT_DETAILS', $data['name'], $data['sitename'] );
			$emailBody = \Joomla\CMS\Language\Text::sprintf(
				($useractivation == 2 ? 'COM_USERS_EMAIL_REGISTERED_WITH_ADMIN_ACTIVATION_BODY' : 'COM_USERS_EMAIL_REGISTERED_WITH_ACTIVATION_BODY'),
				$data['name'], $data['sitename'],
				$data['activate'], $data['siteurl'],
				$data['username'], $data['password_clear']
			);

			$emailBody = str_replace('{ACTIVATE}', '<a href="' . $data['activate'] . '">' . $data['activate'] . '</a>', $emailBody);
			break;

		case 0:   // Instant account activation without verification, just notify the user of his/her account
		default:
			$emailSubject = \Joomla\CMS\Language\Text::sprintf( 'COM_USERS_EMAIL_ACCOUNT_DETAILS', $data['name'], $data['sitename'] );
			$emailBody = \Joomla\CMS\Language\Text::sprintf(
				'COM_USERS_EMAIL_REGISTERED_BODY',
				$data['name'], $data['sitename'],
				$data['siteurl'],
				$data['username'], $data['password_clear']
			);
			break;
		}

		// The texts of Joomla have {SITENAME}, own overrides may still have {SITE_NAME}
		$tags = array('{NAME}' => $data['name'], '{SITENAME}' => $data['sitename'], '{SITE_NAME}' => $data['sitename'],
			'{SITEURL}' => $data['siteurl'], '{USERNAME}' => $data['username']);

		$emailSubject = strtr($emailSubject, $tags);
		$emailBody    = strtr($emailBody, $tags + array('{PASSWORD_CLEAR}' => $data['password_clear']));


		// Clean the email data
		//$emailSubject = \Joomla\CMS\Mail\MailHelper::cleanSubject($emailSubject);
		//$emailBody    = \Joomla\CMS\Mail\MailHelper::cleanBody($emailBody);
		//$fromname     = \Joomla\CMS\Mail\MailHelper::cleanAddress($data['fromname']);
		$recipient = array($email);

		$html_mode=true; $cc=null; $bcc=null;
		$attachment=null; $replyto=null; $replytoname=null;

		// Send the email
		try {
			$send_result = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Mail\MailerFactoryInterface::class)->createMailer()->sendMail(
				$data['mailfrom'], $data['fromname'], $recipient, $emailSubject, $emailBody,
				$html_mode, $cc, $bcc, $attachment, $replyto, $replytoname
			);
		} catch(\Exception $e) {
			$send_result = false;
		}

		if ( !$send_result )
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text:: _ ('COM_USERS_REGISTRATION_SEND_MAIL_FAILED'), 'warning');
			return false;
		}

		if ($sendCoupon && !$sendCoupon()) return false;

		// Send Notification mail to administrators
		if ($useractivation < 2 && $mail_to_admin == 1)
		{
			$emailSubject = \Joomla\CMS\Language\Text::sprintf( 'COM_USERS_EMAIL_ACCOUNT_DETAILS', $data['name'], $data['sitename'] );
			$emailBody    = \Joomla\CMS\Language\Text::sprintf(
				'COM_USERS_EMAIL_REGISTERED_NOTIFICATION_TO_ADMIN_BODY',
				$data['name'], $data['username'],	$data['siteurl']
			);

			$emailSubject = strtr($emailSubject, $tags);
			$emailBody    = strtr($emailBody, $tags);

			// Get all admin users
			$rows = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName(array('name', 'email', 'sendEmail')))
					->from($db->quoteName('#__users'))
					->where($db->quoteName('sendEmail') . ' = ' . 1)
			)->loadObjectList();

			// Send single mail to all superadministrators id
			$adm_emails = array();
			foreach ($rows as $row)
			{
				if ($adm_email_bcc && $row->email == $data['mailfrom']) continue;
				$adm_emails[] = $row->email;
			}
			$recipient = $adm_email_bcc ? array($data['mailfrom']) : $adm_emails;
			$bcc       = $adm_email_bcc ? $adm_emails : null;

			// Remove main recepient from BCC, to avoid email failing
			if ($bcc)
			{
				$_bcc_ = array_flip($bcc);
				if ( isset($_bcc_[$data['mailfrom']]) ) unset($bcc[$_bcc_[$data['mailfrom']]]);
			}

			// Send the email
			try {
				$send_result = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Mail\MailerFactoryInterface::class)->createMailer()->sendMail(
					$data['mailfrom'], $data['fromname'], $recipient, $emailSubject, $emailBody,
					$html_mode, $cc, $bcc, $attachment, $replyto, $replytoname
				);
			} catch(\Exception $e) {
				$send_result = false;
			}

			// The account is created and its owner has got the password, only the administrators do not know yet
			if ( !$send_result )
			{
				\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text:: _('COM_USERS_REGISTRATION_ACTIVATION_NOTIFY_SEND_MAIL_FAILED'), 'warning');
			}
		}

		return true;
	}


	function sendEditCoupon(&$item, &$field, $email, $token)
	{
		$db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$app = \Joomla\CMS\Factory::getApplication();

		$SiteName	= $app->get('sitename');
		$mailfrom = $app->get('mailfrom');
		$fromname = $app->get('fromname');

		// Check for a valid from address
		if (! $mailfrom || ! \Joomla\CMS\Mail\MailHelper::isEmailAddress($mailfrom))
		{
			$warning = \Joomla\CMS\Language\Text::sprintf('FLEXI_ACCOUNT_V_SUBMIT_INVALID_EMAIL', $mailfrom);
			\Joomla\CMS\Factory::getApplication()->enqueueMessage($warning, 'warning');
		}

		$subject = \Joomla\CMS\Language\Text::sprintf('FLEXI_ACCOUNT_V_SUBMIT_YOUR_NEW_ITEM_AT', $SiteName);
		$desc    = \Joomla\CMS\Language\Text::_( $field->parameters->get('coupon_desc'), '...' );
		$link = \Joomla\CMS\Router\Route::_(
			\Joomla\CMS\Uri\Uri::root(false).
			//'index.php?option=com_flexicontent&view='.FLEXI_ITEMVIEW.'&cid='.$item->catid.'&id='.$item->id.
			FlexicontentHelperRoute::getItemRoute($item->id, $item->catid).
			'&task=edit&edittok='.$token
		);

		// Build the message to send
		$body  = \Joomla\CMS\Language\Text::sprintf('FLEXI_ACCOUNT_V_SUBMIT_EDIT_LINK_SEND_INFO', $SiteName, $fromname, $mailfrom, $link);
		$body	.= "\n\n".$desc; // Extra text

		// Clean the email data
		$emailSubject = \Joomla\CMS\Mail\MailHelper::cleanSubject($subject);
		$emailBody    = \Joomla\CMS\Mail\MailHelper::cleanBody($body);
		$fromname     = \Joomla\CMS\Mail\MailHelper::cleanAddress($fromname);
		$recipient = array($email);

		$html_mode=true; $cc=null; $bcc=null;
		$attachment=null; $replyto=null; $replytoname=null;

		// Send the email
		try {
			$send_result = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Mail\MailerFactoryInterface::class)->createMailer()->sendMail(
				$mailfrom, $fromname, $recipient, $emailSubject, $emailBody,
				$html_mode, $cc, $bcc, $attachment, $replyto, $replytoname
			);
		} catch(\Exception $e) {
			$send_result = false;
		}

		if ( !$send_result )
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text:: _ ('FLEXI_ACCOUNT_V_SUBMIT_EDIT_LINK_NOT_SENT'), 'warning');
			return false;
		}
		return true;
	}

}
