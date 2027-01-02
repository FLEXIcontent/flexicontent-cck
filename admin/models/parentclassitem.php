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
use Joomla\CMS\Table\Table;

require_once('base/base.php');

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentHelperNotificationMail' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/notificationmail.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

/**
 * FLEXIcontent Component (Common) Item Model (FrontEnd / BackEnd)
 *
 */
class ParentClassItem extends FCModelAdmin
{
	/**
	 * Record name, (parent class property), this is used for: naming session data, XML file of class, etc
	 *
	 * @var string
	 */
	protected $name = 'item';

	/**
	 * Record database table
	 *
	 * @var string
	 */
	var $records_dbtbl = 'content';

	/**
	 * Record jtable name
	 *
	 * @var string
	 */
	var $records_jtable = 'flexicontent_items';

	/**
	 * Column names
	 */
	var $state_col   = 'state';
	var $name_col    = 'title';
	var $parent_col  = 'catid';

	/**
	 * Record primary key
	 *
	 * @var int
	 */
	var $_id = null;

	/** Custom field values cached for this request, keyed by item ID and version. */
	private static $customFieldValues = array();

	/**
	 * Record data
	 *
	 * @var object
	 */
	var $_record = null;

	/**
	 * Events context to use during model FORM events and diplay PREPARE events triggering
	 *
	 * @var object
	 */
	var $events_context = 'com_content.article';

	/**
	 * Record's type alias string
	 *
	 * @var        string
	 */
	public $type_alias = 'com_content.article';

	/**
	 * Flag to indicate adding new records with next available ordering (at the end),
	 * this is ignored if this record DB model does not have 'ordering'
	 *
	 * @var boolean
	 */
	var $useLastOrdering = false;

	/**
	 * Plugin group used to trigger events
	 *
	 * @var boolean
	 */
	var $plugins_group = 'content';

	/**
	 * Records real extension
	 *
	 * @var string
	 */
	var $extension_proxy = null;

	/**
	 * Context to use for registering (language) associations
	 *
	 * @var string
	 */
	var $associations_context = 'com_content.item';


	/**
	 * Array of supported state conditions of the record
	 */
	var $supported_conditions = array(
		 1 => 'FLEXI_PUBLISHED',
		 0 => 'FLEXI_UNPUBLISHED',
		-5 => 'FLEXI_IN_PROGRESS',
		-3 => 'FLEXI_PENDING',
		-4 => 'FLEXI_TO_WRITE',
		 2 => 'FLEXI_ARCHIVED',
		-2 => 'FLEXI_TRASHED'
	);

	/**
	 * Groups of Fields that can be partially present in the form
	 */
	var $mergeableGroups = array('attribs', 'metadata');

	/**
	 * Various record specific properties
	 *
	 */

	/**
	 * component + type parameters
	 *
	 * @var object
	 */
	var $_cparams = null;

	/**
	 * Item current category id (currently used for FRONTEND only)
	 *
	 * @var int
	 */
	var $_cid = null;

	/**
	 * Template configuration name (layout)
	 *
	 * @var int
	 */
	var $_ilayout = null;

	/**
	 * Item 's type or type via URL variable for new items
	 *
	 * @var int
	 */
	var $_typeid = null;

	/**
	 * Item version of loaded data
	 *
	 * @var int
	 */
	var $_version = null;

	/**
	 * Associated item translations
	 *
	 * @var array
	 */
	var $_translations = null;

	/**
	 * Refuse the save when a required custom field is left empty. Set by the save task of the item form only,
	 * other saves (CSV import, batch, single field updates) do not come from a form that asked for these fields
	 *
	 * @var bool
	 */
	public $checkRequiredFields = false;

	/**
	 * Labels of the required custom fields that the last refused save left empty
	 *
	 * @var array
	 */
	public $missingRequiredFields = array();

	/**
	 * Names of the custom fields that the next save changes, NULL for all of them. All others keep their stored value.
	 * Set by saves that do not come from the item form (CSV import, batch, single field updates, article form)
	 *
	 * @var array|null
	 */
	public $changedCustomFields = null;

	/**
	 * "Save as copy": the stored field values of the copied item, by field id. The copy gets them for fields that the form
	 * does not show or that the user may not edit
	 *
	 * @var array
	 */
	public $copiedFieldValues = array();

	/**
	 * Field types whose onBeforeSaveField() only checks and formats form input. A stored value that is kept must not go
	 * through it: it does not have the format of the form input, and it would be changed or refused
	 *
	 * @var array
	 */
	protected static $formInputTypes = array(
		'text', 'textselect', 'textarea', 'color', 'date', 'subform',
		'select', 'selectmultiple', 'radio', 'radioimage', 'checkbox', 'checkboximage',
		'email', 'weblink', 'phonenumbers', 'termlist', 'sharedmedia', 'addressint', 'linkslist',
	);

	/**
	 * Field types that are checked by checkRequiredFields: after onBeforeSaveField() they have no value when their form inputs were left empty
	 *
	 * @var array
	 */
	protected static $requiredCheckTypes = array(
		'text', 'textselect', 'textarea', 'color', 'date',
		'select', 'selectmultiple', 'radio', 'radioimage', 'checkbox', 'checkboximage',
		'email', 'weblink', 'phonenumbers', 'termlist', 'sharedmedia',
	);

	/**
	 * Field types whose handler does work that cannot be taken back when the item is not saved after all
	 * (an account is created, mails are sent). They are handled after all other fields, see saveFields()
	 */
	protected static $handledLastTypes = array('account_via_submit');

	/**
	 * Constructor
	 *
	 * @since 3.3.0
	 */
	public function __construct($config = array())
	{
		if (\Joomla\CMS\Factory::getApplication()->isClient('site'))
		{
			$this->record_keys = array('id');
		}

		$this->debug_tags = false;
		$this->use_jtable_publishing = true;

		parent::__construct($config);

		$jinput = \Joomla\CMS\Factory::getApplication()->input;

		// The parent constructor has already called this model's setId() for an existing item.
		if ($this->_id) return;

		// Set current category ID and current type ID via URL variables (only for new items)
		$currcatid = $jinput->get('catid', 0, 'int') ?: $jinput->get('cid', 0, 'int');
		$typeid = $jinput->get('typeid', 0, 'int');

		// For new item, try to use posted data
		if (!$this->_id && (!$currcatid || !$typeid))
		{
			$data = $jinput->get('jform', array(), 'array');

			$currcatid = !$currcatid && isset($data['catid'])
				? (int) $data['catid']
				: $currcatid;
			$typeid = !$typeid && isset($data['type_id'])
				? (int) $data['type_id']
				: $typeid;
		}

		$this->setId($this->_id, $currcatid, $typeid, null);
	}


	public function getRecord($pk = null)
	{
		if (is_numeric($pk) && (int) $pk > 0 && ((int) $pk !== (int) $this->_id
			|| (isset($this->_record->id) && (int) $this->_record->id !== (int) $pk)))
		{
			$this->setId((int) $pk, 0, 0, null);
		}

		return parent::getRecord($pk);
	}

	/**
	 * Method to set the identifier
	 *
	 * @param		int	    $id        record identifier
	 * @param		int	    $currcatid record's current category
	 * @param		int	    $typeid    record's type
	 * @param		string  $ilayout   record's item layout
	 *
	 * @since	3.3.0
	 */
	function setId($id, $currcatid = null, $typeid = null, $ilayout = null)
	{
		// A cache of categories assigned to every item
		static $item_cids = array();

		// Set record id and wipe data, if setting a different ID
		if ($this->_id != $id || (isset($this->_record->id) && (int) $this->_record->id !== (int) $id))
		{
			$this->_id = (int) $id;
			$this->_record = null;
			$this->_version = null;
			$this->_cparams = null;
		}

		// Same ID if not setting custom category / type / layout then return
		elseif ($currcatid === null && $typeid === null && $ilayout === null)
		{
			return;
		}

		// Set current category and verify that item is assigned to this category, (SECURITY concern)
		$this->_cid = $currcatid !== null
			? (int) $currcatid
			: (int) $this->_cid;

		// Verify current category is assigned
		if ($this->_id)
		{
			if (!isset($item_cids[$this->_id]))
			{
				$query = 'SELECT catid '
					. ' FROM #__flexicontent_cats_item_relations '
					. ' WHERE itemid = ' . (int) $this->_id;

				$item_cids[$this->_id] = $this->_db->setQuery($query)->loadObjectList('catid');
			}

			if (!isset($item_cids[$this->_id][$this->_cid]))
			{
				$this->_cid = 0;
			}
		}

		// Get main category as current category fallback
		if (!$this->_cid)
		{
			$query = 'SELECT catid '
				. ' FROM #__content'
				. ' WHERE id = ' . (int) $this->_id;
			$this->_cid = $this->_db->setQuery($query)->loadResult();
		}

		// Set item layout
		$this->_ilayout = $ilayout;

		// Set item type, then, -for new item- verify item type exists, -for existing item- its current type will be forced (SECURITY concern)
		$this->_typeid = $typeid !== null
			? (int) $typeid
			: (int) $this->_typeid;

		// Verify item's type. This method verify new item type exists or gets item type for existing item
		if ($this->_id || $this->_typeid)
		{
			// For new items if item type is not found, then an empty type is return that has ZERO id (=item type not set)
			$this->_typeid = $this->getItemType()->id;
		}

		// Recalculate if needed, component + type parameters
		$this->getComponentTypeParams();
	}


	/**
	 * Method to get component + type parameters these are enough for the backend,
	 * also they are needed before frontend view's FULL item parameters are created
	 *
	 * @access	public
	 * @return	int item identifier
	 */
	function getComponentTypeParams($forced_typeid = 0)
	{
		// Calculate component + type parameters
		static $CTparams = array();
		if (!$forced_typeid && isset($CTparams[$this->_typeid]))
		{
			$this->_cparams = $CTparams[$this->_typeid];
			return $this->_cparams;
		}

		// Get component parameters
		$params  = new \Joomla\Registry\Registry();
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$params->merge($cparams);

		// Merge into them the type parameters, *(type was set/verified above)
		if ($this->_typeid || $forced_typeid)
		{
			$tparams = $this->getTypeparams($forced_typeid);
			$tparams = $this->_new_JRegistry($tparams);
			$params->merge($tparams);
		}

		// Return forced parameters without setting them into the object
		if ($forced_typeid)
		{
			return $params;
		}

		// Set and return component + type parameters
		$this->_cparams = $CTparams[$this->_typeid] = $params;
		return $this->_cparams;
	}


	/** Initial state used when a new item requires moderation. */
	public function getNewItemStateForNonPublisher($isSite)
	{
		return $isSite
			? (int) $this->_cparams->get('non_publishers_item_state_fe', -3)
			: (int) $this->_cparams->get('non_publishers_item_state', -4);
	}


	/**
	 * Method to get item's type id
	 *
	 * @access	public
	 * @return	int item identifier
	 */
	function getTypeId()
	{
		return $this->_typeid;
	}


	/**
	 * Method to set & override item's layout
	 *
	 * @access	public
	 * @param	int item identifier
	 */
	function setItemLayout($name=null)
	{
		$this->_ilayout = $name;
	}


	/**
	 * Method to get a record.
	 *
	 * @param	  integer   $pk                 An optional id of the object to get, otherwise the id from the model state is used.
	 * @param	  boolean   $check_view_access  Whether to check current user access of the item ... this includes CATEGORY ACCESS + TYPE ACCESS of the item
	 * @param	  boolean   $no_cache           Force reloading the item, e.g. useful if item may have changed in the DB, or if current object may have been modified
	 * @param	  boolean   $force_version      Force loading data of specific item version
	 *
	 * @return	mixed 	Record data object on success, false on failure.
	 *
	 * @since	1.6
	 */
	public function getItem($pk = null, $check_view_access = true, $no_cache = false, $force_version = 0)
	{
		$app     = \Joomla\CMS\Factory::getApplication();
		$cparams = $this->_cparams;
		$jinput  = $app->input;

		// View access done is meant only for FRONTEND !!! ... force it to false
		// (also for Web Services, which work with this back-end model: the check is a method of the site model)
		if ($app->isClient('administrator') || $app->isClient('api'))
		{
			$check_view_access = false;
		}

		// Initialise and set primary if it was not given already
		$pk = !empty($pk) ? $pk : $this->_id;
		$pk = !empty($pk) ? $pk : (int) $this->getState($this->getName().'.id');

		/**
		 * Set new item id, clearing item data, ONLY IF DIFFERENT than existing primary key
		 * But do not reset typeid, etc for new item creation
		 */
		if ($pk != $this->_id || $no_cache)
		{
			$pk
				? $this->setId($pk, 0, 0, null)
				: $this->setId($pk);
		}

		// --. Try to load existing item ... ZERO $force_version means unversioned data or maintain currently loaded version
		if ($pk && $this->_loadRecord($pk, $no_cache, $force_version))
		{
			/**
			 * Successfully loaded existing item, do some extra manipulation of the loaded item ...
			 */

			// Load item parameters with heritage
			$this->_loadItemParams($no_cache);

			// Check item viewing access
			if ($check_view_access)
			{
				$this->_check_viewing_access($force_version);
			}
		}

		// --. Failed to load existing item, or check_view_access indicates not to create a new item object
		elseif ($pk || $check_view_access === 2)
		{
			if ($app->isClient('site'))
			{
				$msg = $pk ?
					\Joomla\CMS\Language\Text::sprintf('FLEXI_CONTENT_UNAVAILABLE_ITEM_NOT_FOUND', $pk) :   // ID is set, indicate that it was not found
					\Joomla\CMS\Language\Text::_( 'FLEXI_REQUESTED_PAGE_COULD_NOT_BE_FOUND' );  // ID is not set propably some bad URL so give a more general message
			}
			else
			{
				$msg = \Joomla\CMS\Language\Text::_('Item not found') . ': ' . ($pk ?: '');
			}

			// In case of checking view access ONLY THEN throw a non found exception
			if ($check_view_access)
			{
				throw new Exception($msg, 404);
			}

			// Return to caller indication that loading failed, set Error Message if not already set
			else
			{
				if (!$this->getError())
				{
					$this->setError($msg);
				}

				return false;
			}
		}

		// --. Initialize new item, if not already initialized, currently this succeeds always
		elseif (!$this->_record)
		{
			$this->_initRecord();

			// Load item parameters with heritage, (SUBMIT ITEM FORM)
			$this->_loadItemParams($no_cache);

			// Update item's default language now that all parameters have been loaded
			$this->_record->language = $this->getDefaultItemLanguage($this->_record);
		}

		// Verify item's type. This method verify new item type exists or gets item type for existing item
		$this->_typeid = $this->_record->type_id = $this->getItemType()->id;

		// Recalculate if needed, component + type parameters
		$this->getComponentTypeParams();

		// This is used in places that item data need to be retrieved again because item object was not given
		global $fc_view_item;
		$fc_view_item = $this->_record;

		return $this->_record;
	}


	/**
	 * Method to load record data
	 *
	 * @return	boolean	True on success
	 *
	 * @since	1.0
	 */
	protected function _loadRecord($pk = null, $no_cache=false, $force_version=0)
	{
		//echo 'force_version: '.$force_version ."<br/>";
		//echo "<pre>"; debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); echo "</pre>";

		// This is ITEM cache. NOTE: only unversioned items are cached
		static $items = array();
		global $fc_list_items;    // Global item cache (unversioned items)
		static $unapproved_version_notice;

		// If PK was provided and it is also not a name, then treat it as a primary key value
		$pk = $pk ? (int) $pk : (int) $this->_id;

		// Only try to load existing item
		if (!$pk)
		{
			return false;
		}

		// -- To load a different item:
		// a. use member function function setId($id, $currcatid=0) to change primary key and then call getItem()
		// b. call getItem($pk, $check_view_access=true) passing the item id and maybe also disabling read access checkings, to avoid unwanted messages/errors

		// Clear item to make sure it is reloaded
		if ( $no_cache )
		{
			//echo "********************************<br/>\n CLEARING CACHE of ALREADY loaded item: {$pk}<br/> ********************************<br/><br/><br/>";
			$this->_record = null;
		}

		// Only retrieve item if not already, ZERO $force_version means unversioned data or maintain currently loaded version
		elseif (isset($this->_record) && (!$force_version || $force_version==$this->_version))
		{
			//echo "********************************<br/>\n RETURNING ALREADY loaded item: {$pk}<br/> ********************************<br/><br/><br/>";
			//echo "<pre>"; debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); echo "</pre>";
			return (bool) $this->_record;
		}

		$db   = $this->_db;
		$app  = \Joomla\CMS\Factory::getApplication();
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$cparams = $this->_cparams;
		$jinput  = $app->input;
		$task    = $jinput->get('task', false, 'cmd');
		$layout  = $jinput->get('layout', false, 'cmd');
		$view    = $jinput->get('view', false, 'cmd');
		$option  = $jinput->get('option', false, 'cmd');
		$use_versioning = $cparams->get('use_versioning', 1);
		$editjf_translations = $cparams->get('editjf_translations', 0);


		// ***
		// *** Check if loading specific VERSION and generate version related messages
		// ***

		$current_version = (int) FLEXIUtilities::getCurrentVersions($pk, true, $force=true); // Get current item version
		$last_version    = (int) FLEXIUtilities::getLastVersions($pk, true, $force=true);    // Get last version (=latest one saved, highest version id)

		// ***
		// *** Decide the version to load: (a) the one specified or (b) UNversioned data (these should be same as current version data) or (c) the latest one
		// ***

		// Force version to zero (load current version), when not using versioning mode
		if (!$use_versioning)
		{
			$version = 0;
		}

		// Force a specific version
		else if ($force_version)
		{
			$version = (int) $force_version;

			/**
			 * Load latest, but catch cases when we enable versioning mode after an item has been saved in unversioning mode
			 * in these case we will load CURRENT version instead of the default for the item edit form which is the LATEST (for backend/fontend)
			 */

			if ($version === -1)
			{
				//echo "LOADING LATEST: current_version >= last_version : $current_version >= $last_version <br/>";
				$version = ($current_version >= $last_version) ? 0 : $last_version;
			}
			// Force currently active version for negative version passed
			else
			{
				$version = $version > 0 ? $version : 0;
			}
		}

		// Load currently active version
		else
		{
			$version = 0;
		}

		// Check if item is alredy loaded and is of correct version
		if ( $this->_version == $version && isset($this->_record) )
		{
			return (bool) $this->_record;
		}
		$this->_version = $version; // Set number of loaded version
		//echo 'version: '.$version ."<br/>";

		// Current version number given, the data from the versioning table should be the same as the data from normal tables
		// we do not force $version to ZERO to allow testing the field data of current version from the versioning table
		//if ($version == $current_version) $version = 0;   // Force zero to retrieve unversioned data

		// Check if not loading the current version while we are in edit form, and raise a notice to inform the user
		if ($version && $version != $current_version  && $task=='edit' && $option=='com_flexicontent' && !$unapproved_version_notice)
		{
			$unapproved_version_notice = 1;
			if (!$app->isClient('administrator'))
			{
				$message = (object) array('type'=>'notice', 'showAfterLoad'=>true, 'text'=>
					\Joomla\CMS\Language\Text::_('FLEXI_LOADING_UNAPPROVED_VERSION_NOTICE')
				);
			}
			else
			{
				$message = (object) array('type'=>'notice', 'showAfterLoad'=>true, 'text'=>
					\Joomla\CMS\Language\Text::_('FLEXI_LOADING_UNAPPROVED_VERSION_NOTICE_ADMIN') . ' :: ' .
					\Joomla\CMS\Language\Text::sprintf('FLEXI_LOADED_VERSION_INFO_NOTICE_ADMIN', $version, $current_version)
				);
			}
			$this->registerMessage($message);
		}


		// Only unversioned items are cached, use cache if no specific version was requested
		if ( !$version && isset($items[$pk]) && !$no_cache)
		{
			//echo "********************************<br/>\n RETURNING CACHED item: {$pk}<br/> ********************************<br/><br/><br/>";
			$this->_record = $items[$pk];
			return (bool) $this->_record;
		}

		//echo "**************************<br/>\n LOADING item id: {$pk}  version:{$this->_version}<br/> **************************<br/><br/><br/>";
		//echo "<pre>"; debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); echo "</pre>";


		// ***
		// *** TRY TO LOAD ITEM DATA
		// ***
		try
		{
			// ***
			// *** Item Retrieval BACKEND (and Web Services, which work with the back-end models)
			// ***
			if ( ($app->isClient('administrator') || $app->isClient('api')) && $view !== 'itemcompare')
			{
				$item   = $this->getTable();
				$result = $item->load($pk);  // try loading existing item data
				if ($result===false)
				{
					$this->setError('Record # ' . $pk . ' not found');
					return false;
				}
			}

			// ***
			// *** Item Retrieval FRONTEND
			// ***
			else
			{
				// Extra access columns for main category and content type (item access will be added as 'access')
				$select_access = 'mc.access as category_access, ty.access as type_access';

				// Access Flags for: content type, main category, item
				$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->get('id'));
				$aid_list = implode(",", $aid_arr);
				$select_access .= ', CASE WHEN ty.access IN (0,'.$aid_list.') THEN 1 ELSE 0 END AS has_type_access';
				$select_access .= ', CASE WHEN mc.access IN (0,'.$aid_list.') THEN 1 ELSE 0 END AS has_mcat_access';
				$select_access .= ', CASE WHEN  i.access IN (0,'.$aid_list.') THEN 1 ELSE 0 END AS has_item_access';

				// SQL date strings, current date and null date
				$sqlNowDateQuoted  = $db->Quote(\Joomla\CMS\Factory::getDate()->toSql());
				$sqlNullDateQuoted = $db->Quote($db->getNullDate());

				// Decide to limit to CURRENT CATEGORY
				$limit_to_cid = $this->_cid ? ' AND rel.catid = '. (int) $this->_cid : ' AND rel.catid = i.catid';

				// Rating data are loaded only if items of the site have votes and the voting field is published
				$load_rating = FlexicontentFields::_hasItemData('votes');

				// Get voting resolution
				$rating_resolution = $load_rating ? (int)$this->getVotingResolution() : 0;

				// *******************************
				// Initialize and create the query
				// *******************************
				$query = $db->getQuery(true);

				$query->select('i.*, ie.*');                              // Item basic and extended data
				$query->select($select_access);                              // Access Columns and Access Flags for: content type, main category, item
				if ($version) $query->select('ver.version_id');           // Versioned item viewing
				$query->select('c.id AS catid, i.catid as maincatid');    // Current category id and Main category id
				$query->select(
					'c.title AS category_title, c.alias AS category_alias, c.lft,c.rgt, '.  // Current category data
					'mc.title AS maincat_title, mc.alias AS maincat_alias');                // Main category data
				$query->select('ty.name AS typename, ty.alias as typealias');             // Content Type data, and author data
				$query->select('ua.name AS author');                                       // Author data

				// Rating count, Rating & Score
				$query->select($load_rating
					? 'v.rating_count as rating_count, ROUND( v.rating_sum / v.rating_count ) AS rating, ((v.rating_sum / v.rating_count)*'.(100 / $rating_resolution).') as score'
					: 'NULL AS rating_count, NULL AS rating, NULL AS score'
				);

				// Item and Current Category slugs (for URL)
				$query->select('CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(\':\', i.id, i.alias) ELSE i.id END as slug');
				$query->select('CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug');

				// Publication Scheduled / Expired Flags
				$query->select('CASE WHEN i.publish_up is NULL OR i.publish_up = '.$sqlNullDateQuoted.' OR i.publish_up <= '.$sqlNowDateQuoted.' THEN 0 ELSE 1 END as publication_scheduled');
				$query->select('CASE WHEN i.publish_down is NULL OR i.publish_down = '.$sqlNullDateQuoted.' OR i.publish_down >= '.$sqlNowDateQuoted.' THEN 0 ELSE 1 END as publication_expired' );

				if (FLEXI_J40GE)
				{
					$query->select([
						$db->quoteName('wa.stage_id', 'stage_id'),
						$db->quoteName('ws.title', 'stage_title'),
						$db->quoteName('ws.workflow_id', 'workflow_id'),
						$db->quoteName('w.title', 'workflow_title'),
					]);
				}

				// From content table, and extended item table, content type table, user table, rating table, categories relation table
				$query->from('#__content AS i');
				$query->join('LEFT', '#__flexicontent_items_ext AS ie ON ie.item_id = i.id');
				$query->join('LEFT', '#__flexicontent_types AS ty ON (CASE WHEN ie.type_id = 0 THEN ' . (int) $this->_typeid . ' ELSE ie.type_id END) = ty.id');
				$query->join('LEFT', '#__users AS ua on ua.id = i.created_by');
				if ($load_rating)
				{
					$query->join('LEFT', '#__content_rating AS v ON i.id = v.content_id');
				}
				$query->join('LEFT', '#__flexicontent_cats_item_relations AS rel ON rel.itemid = i.id' . $limit_to_cid);

				// Join twice on category table, once for current category and once for item's main category
				$query->join('LEFT', '#__categories AS c on c.id = rel.catid');   // All item's categories
				$query->join('LEFT', '#__categories AS mc on mc.id = i.catid');   // Item's main category

				if (FLEXI_J40GE)
				{
					$query->join('LEFT', '#__workflow_associations AS wa ON wa.item_id = i.id AND wa.extension = "com_content.article"');
					$query->join('LEFT', '#__workflow_stages AS ws ON ws.id = wa.stage_id');
					$query->join('LEFT', '#__workflows AS w ON w.id = ws.workflow_id');
				}

				// NOTE: version_id is used by field helper file to load the specified version, the reason for left join here is to verify that the version exists
				if ($version)
				{
					$query->join('LEFT', '#__flexicontent_versions AS ver ON ver.item_id = i.id AND ver.version_id = '. $db->Quote($version) );
				}

				$query->where('i.id = ' . (int) $pk);

				$db->setQuery($query);  //echo $db->replacePrefix($query);

				// Do not translate, this is the Falang overriden method of a database extended Class
				// Try to execute query directly and load the data as an object
				if ( FLEXI_FISH && $task=='edit' && $option=='com_flexicontent' && in_array( $app->get('dbtype') , array('mysqli','mysql') ) )
				{
					$data = flexicontent_db::directQuery($query);
					$data = isset($data[0]) ? $data[0] : null;
				}
				else
				{
					$data = $db->loadObject();  //print_r($data); exit;
				}

				if (!$data)
				{
					$this->setError('Record # ' . $pk . ' not found');
					return false;
				}

				if ($version && !$data->version_id)
				{
					$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('NOTICE: Requested item version %d was not found, loaded currently active version', $version), 'notice');
				}

				$item = & $data;
			}

			/**
			 * Make sure item has workflow assigned
			 */
			if (FLEXI_J40GE && $item->stage_id === null)
			{
				flexicontent_db::assign_default_WF($item->id, $item);
			}

			// Catch case that current category ID has been changed since last checked !!
			if (!$item->catid)
			{
				$item->catid = $item->maincatid;
			}

			// Retrieve voting information
			$editForm = $option === 'com_flexicontent' && $task === 'edit' && $app->isClient('administrator');
			$votes = !$editForm || FlexicontentFields::optionalCoreFields()['voting'] ? $this->getVotes() : array();
			$item->vote = isset($votes[$this->_id]) ? $votes[$this->_id] : null;

			// Use configured type if existing item has no type
			$this->_typeid = $item->type_id ?: $this->_typeid;
			$item->type_id = $this->_typeid;
			$this->getComponentTypeParams();

			// -- Create the description field called 'text' by appending introtext + readmore + fulltext
			$item->text = $item->introtext;
			$item->text .= StringHelper::strlen( StringHelper::trim($item->fulltext) ) ? '<hr id="system-readmore" />' . $item->fulltext : "";

			//echo "<br/>Current version (Frontend Active): " . $item->version;
			//echo "<br/>Version to load: ".$version;
			//echo "<br/><b> *** db title:</b> ".$item->title;
			//echo "<br/><b> *** db text:</b> ".$item->text;
			//echo "<pre>*** item data: "; print_r($item); echo "</pre>"; exit;

			// Load associated content items
			$useAssocs = $this->useAssociations();

			if ($useAssocs)
			{
				$item->associations = array();

				if ($item->id != null)
				{
					$associations = \Joomla\CMS\Language\Associations::getAssociations('com_content', '#__content', 'com_content.item', $item->id);

					foreach ($associations as $tag => $association)
					{
						$item->associations[$tag] = $association->id;
					}
					$item->associations = ArrayHelper::toInteger($item->associations);
				}
			}

			// ***
			// *** Retrieve all active site languages, and create empty item translation objects for each of them
			// ***
			$nn_content_tbl = 'falang_content';

			if ( FLEXI_FISH )
			{
				$site_languages = $this->getFalangLanguages();
				$item_translations = new stdClass();
				foreach($site_languages as $lang_id => $lang_data)
				{
					if ( !$lang_id && $item->language!='*' ) continue;
					$lang_data->fields = new stdClass();
					$item_translations->{$lang_id} = $lang_data;
				}
			}

			// ***
			// *** Retrieve and prepare Falang data
			// ***

			if ( FLEXI_FISH && $task=='edit' && $option=='com_flexicontent' )
			{
				// -- Try to retrieve all Falang data for the current item
				$query = 'SELECT jfc.language_id, jfc.reference_field, jfc.value, jfc.published'
					. ' FROM #__' . $nn_content_tbl . ' AS jfc '
					. ' WHERE jfc.reference_table = ' . $db->Quote($this->records_dbtbl) . ' AND jfc.reference_id = ' . (int) $pk
					;
				$translated_fields = $db->setQuery($query)->loadObjectList();

				if ( $editjf_translations == 0 && $translated_fields )  // 1:disable without warning about found translations
				{
					$app->enqueueMessage(
						'3rd party Falang translations detected for current item. ' .
						'You can either enable editing them or disable this message in FLEXIcontent component configuration'
					, 'message');
				}

				else if ( $editjf_translations == 2 )
				{
					// -- Parse translation data according to their language
					if ( $translated_fields )
					{
						// Add retrieved translated item properties
						foreach ($translated_fields as $field_data)
						{
							// A content language can be removed while its translations remain in FaLang.
							if (!isset($item_translations->{$field_data->language_id}))
							{
								continue;
							}

							$item_translations ->{$field_data->language_id} ->fields ->{$field_data->reference_field} = new stdClass();
							$item_translations ->{$field_data->language_id} ->fields ->{$field_data->reference_field}->value = $field_data->value;
							$found_languages[$field_data->language_id] = $item_translations->{$field_data->language_id}->name;
						}
						//echo "<br/>Falang translations found for: " . implode(",", $found_languages);
					}

					foreach ($item_translations as $lang_id => $translation_data)
					{
						// Default title can be somewhat long, trim it to first word, so that it is more suitable for tabs
						if ($translation_data->shortcode !== $translation_data->code)
						{
							list($translation_data->name) = explode(' ', trim($translation_data->name));
						}

						// Create text field value for all languages
						$translation_data->fields->text = new stdClass();
						$translation_data->fields->text->value = $translation_data->fields->introtext->value ?? '';
						$fulltext = $translation_data->fields->fulltext->value ?? '';
						if (StringHelper::strlen(StringHelper::trim($fulltext)))
						{
							$translation_data->fields->text->value .= '<hr id="system-readmore" />' . $fulltext;
						}
					}

					$item->item_translations = & $item_translations;
				}
			}
			//echo "<pre>"; print_r($item->item_translations); exit;


			// ***
			// *** Overwrite item fields with the requested VERSION data
			// ***

			$item->current_version = $current_version;
			$item->last_version    = $last_version;
			if ($use_versioning && $version)
			{
				// Overcome possible group concat limitation
				$query="SET SESSION group_concat_max_len = 9999999";
				$db->setQuery($query);
				$db->execute();

				$query = "SELECT f.id, f.name, f.field_type, GROUP_CONCAT(iv.value SEPARATOR ',') as value, count(f.id) as valuecount, iv.field_id"
					." FROM #__flexicontent_items_versions as iv "
					." LEFT JOIN #__flexicontent_fields as f on f.id=iv.field_id"
					." WHERE iv.version='".$version."' AND (f.iscore=1 OR iv.field_id=-1 OR iv.field_id=-2) AND iv.item_id='".$pk."'"
					// By the versioned field id: f.id is NULL for the two pseudo fields (-1 and -2), which shared one row before
					." GROUP BY iv.field_id";
				$db->setQuery($query);
				$fields = $db->loadObjectList();
				$fields = $fields ? $fields : array();

				// Use versioned data, by overwriting the item data
				//echo "<br/>Overwritting fields with version: $version";
				foreach($fields as $f)
				{
					//echo "<br/><b>{$f->field_id} : ". $f->name."</b> : "; print_r($f->value);

					$fieldname = $f->name;

					// Skip fields that should not have been versioned: hits, state, voting
					if ($f->field_type=='hits' || $f->field_type=='state' || $f->field_type=='voting')
					{
						continue;
					}

					// Set version variable to indicate the loaded version
					else if ($f->field_type=='version')
					{
						$item->version = $version;
					}

					// categories and tags must have been serialized but some earlier versions did not do it,
					// we will check before unserializing them, otherwise they were concatenated to a single string and use explode ...
					else if( $fieldname=='categories'|| $fieldname=='tags' )
					{
						$array = flexicontent_db::unserialize_array($f->value, $force_array=false, $force_value=false);
						$item->$fieldname = $array ?: explode(',', $f->value);
					}

					else if ($f->field_id==-1)
					{
						if ( FLEXI_FISH )
						{
							$jfdata = flexicontent_db::unserialize_array($f->value, $force_array=false, $force_value=false);
							$item_lang = substr($item->language ,0,2);
							if ($jfdata) foreach ($item_translations as $lang_id => $translation_data)
							{
								//echo "<br/>Adding values for: ".$translation_data->shortcode;
								if ( empty($jfdata[$translation_data->shortcode]) ) continue;
								foreach ($jfdata[$translation_data->shortcode] as $fieldname => $fieldvalue)
								{
									//echo "<br/>".$translation_data->shortcode.": $fieldname => $fieldvalue";
									if ($translation_data->shortcode != $item_lang)
									{
										$translation_data->fields->$fieldname = new stdClass();
										$translation_data->fields->$fieldname->value = $fieldvalue;
									}
									else
									{
										$item->$fieldname = $fieldvalue;
									}
								}
							}
						}
					}

					// Other item properties that were versioned, such as alias, catid, meta params, attribs
					else if ($f->field_id==-2)
					{
						$item_data = flexicontent_db::unserialize_array($f->value, $force_array=false, $force_value=false);
						if ($item_data) foreach ($item_data as $k => $v) $item->$k = $v;
					}

					// Other fields (maybe serialized or not but we do not unserialized them, this is responsibility of the field itself)
					else if ($fieldname)
					{
						$item->$fieldname = $f->value;
					}
				}
				// The text field is stored in the db as to seperate fields: introtext & fulltext
				// So we search for the {readmore} tag and split up the text field accordingly.
				$this->splitText($item);
			}

			// -- Retrieve tags field value (if not using versioning)
			if ( $use_versioning && $version )
			{
				// Check version value was found
				if (!isset($item->tags) || !is_array($item->tags))
				{
					$item->tags = array();
				}
			}
			else
			{
				// Retrieve unversioned value
				$query = $db->getQuery(true)
					->select('DISTINCT tid')
					->from('#__flexicontent_tags_item_relations')
					->where('itemid = ' . (int) $pk);

				// Only skip unpublished tag IDs on a plain public item page. Forms, versions,
				// integrations and other views (including tag filters) retain their assignments.
				$publicItem = $option === 'com_flexicontent' && $view === 'item'
					&& FlexicontentFields::_isPageView();
				$item->tags = FlexicontentFields::_hasItemData('tags', $publicItem) ? $db->setQuery($query)->loadColumn() : array();
				$item->tags = array_reverse($item->tags);
			}

			echo empty($this->debug_tags) ? null : '<b>' . __FUNCTION__ . '()</b><blockquote> DB fctag_ids: ' . print_r($item->tags, true) . '</blockquote>';

			// Not for another version, e.g. an older one: the tags that were removed in it would be added again
			if ($task === 'edit' && $option === 'com_flexicontent' && (!$use_versioning || !$version || (int) $version === $current_version))
			{
				// 1. Merge ($_replaceTags = false) Joomla tags assignment into FC tags assignments
				// 2. Find if we needed to add FC Tag assignments to Joomla tags assignments
				$new_fctags_ids = $this->mergeJTagsAssignments($item, $_jtags = null, $_replaceTags = false);

				// 3. Add (if needed) extra Joomla tags assignments so that they match FC Tag assignment
				//    ... since we overwrite, we do this only if we are executing FLEXIcontent component
				if ($new_fctags_ids) $this->saveJTagsAssignments($item->tags, $item->id);
			}

			// -- Retrieve categories field value (if not using versioning)
			if ( $use_versioning && $version )
			{
				// Check version value was found, and is valid (above code should have produced an array)
				if ( !isset($item->categories) || !is_array($item->categories) )
				{
					$item->categories = array();
				}
			}
			else
			{
				// Retrieve unversioned value
				$query = $db->getQuery(true)
					->select('DISTINCT catid')
					->from('#__flexicontent_cats_item_relations')
					->where('itemid = ' . (int) $pk);
				$item->categories = $db->setQuery($query)->loadColumn();
			}

			// Make sure catid is in categories array
			if ($item->catid && !in_array($item->catid, $item->categories))
			{
				$item->categories[] = $item->catid;
			}

			// 'cats' is an alias of categories
			$item->cats = & $item->categories;

			// Set original content item id, e.g. maybe used by some fields that are marked as untranslatable
			$useAssocs = $this->useAssociations();
			if ($useAssocs)
			{
				$site_default = substr(flexicontent_html::getSiteDefaultLang(), 0,2);
				$is_content_default_lang = $site_default == substr((string) $item->language, 0,2);
				if ($is_content_default_lang)
				{
					$item->lang_parent_id = $item->id;
				}
				else
				{
					$item->lang_parent_id = 0;
					$langAssocs = $this->getLangAssocs($item->id);
					foreach($langAssocs as $content_id => $_assoc)
					{
						if ($site_default == substr($_assoc->language, 0,2))
						{
							$item->lang_parent_id = $content_id;
							break;
						}
					}
				}
			}

			// Execute the extra "_afterLoad" record steps
			$this->_afterLoad($item);

			// Assign found record to the _record member property
			$this->_record = & $item;
		}

		catch (JException $e)
		{
			$this->_record = false;
			$this->_typeid = 0;
			$this->getComponentTypeParams();
			if (!$version)
			{
				$items[$pk] = false;
				$fc_list_items[$pk] = false;
			}

			$this->setError($e);
		}

		// Add to record to cache if it is non-versioned data
		$is_cli = php_sapi_name() === 'cli';
		if (!$version && !$is_cli)
		{
			$items[$pk] = $this->_record;
			$fc_list_items[$pk] = $this->_record;
		}

		return (bool) $this->_record;
	}


	/**
	 * Method to get the record form.
	 *
	 * @param   array    $data      Data for the form.
	 * @param   boolean  $loadData  True if the form is to load its own data (default case), false if not.
	 *
	 * @return  \Joomla\CMS\Form\Form|boolean  A \Joomla\CMS\Form\Form object on success, false on failure
	 *
	 * @since   1.6
	 */
	public function getForm($data = array(), $loadData = true)
	{
		static $cache = array();
		$cache_index = $this->_id . '.' . (string) $loadData;

		if (!$data)
		{

			if (isset($cache[$cache_index]))
			{
				return $cache[$cache_index];
			}
		}

		$app = \Joomla\CMS\Factory::getApplication();
		$perms = FlexicontentHelperPerm::getPerm();

		// Retrieve item if not already done, (loading item should been done by the view !), but:
		// 1) allow maintaining existing value:   $no_cache=false
		// 2) load by default the last saved version:   $force_version=-1   means latest (last saved) version)
		$this->getItem(null, $check_view_access=false, $no_cache=false, $force_version=0);

		// Prepare item data for being loaded into the form:
		// (a) Convert parameters 'images', 'urls,' 'attribs' & 'metadata' to an array
		// (b) Set property 'cid' (form field categories)

		$this->_record->itemparams = new \Joomla\Registry\Registry();

		if ($this->_id)
		{
			$json_columns = array('images', 'urls', 'attribs', 'metadata');

			foreach($json_columns as $colname)
			{
				$this->_prepareMergeJsonParams($colname);
			}
		}
		else
		{
			$this->_record->attribs = array();
			$this->_record->metadata = array();
			$this->_record->images = array();
			$this->_record->urls = array();
		}
		//echo "<pre>"; print_r($this->_record->itemparams); exit;

		// Set item property 'cid' (form field categories is named cid)
		$this->_record->cid = $this->_record->categories;

		// Get the form.
		$form = parent::getForm($data, $loadData);

		if (empty($form))
		{
			return false;
		}

		unset($this->_record->cid);

		// Determine correct permissions to check.
		$id = !empty($data['id']) ? $data['id'] : (int) $this->getState($this->getName().'.id');
		$isNew = !$id;

		// Existing record
		if (!$isNew)
		{
			// Can only edit in selected categories.
			$form->setFieldAttribute('catid', 'action', 'core.edit');
			// Can only edit own in selected categories.
			$form->setFieldAttribute('catid', 'action', 'core.edit.own');
		}

		// New record
		else
		{
			// Can only create in selected categories.
			$form->setFieldAttribute('catid', 'action', 'core.create');
		}

		$canEditState = $this->canEditState( empty($data) ? null : (object)$data );
		$autoPublished = !empty($this->_record->submit_conf['autopublished']);

		// Modify the form based on Edit State access controls.
		if (!$autoPublished && !$canEditState)
		{
			$frontend_new = $isNew && $app->isClient('site');

			/* Allow 'publish_up' & 'publish_down' only for NEW items
			 * These will either be overriden on item creation (via menu override)
			 * or they should be checked by the reviewer that will approve / publish the item
			 */
			if ($isNew)
			{
				$form->setValue('publish_up', null, '');
				$form->setValue('publish_down', null, '');
				$form->setFieldAttribute('publish_up', 'hint', \Joomla\CMS\Language\Text::_('FLEXI_FIELD_ACCESS_CHECKED_DURING_SAVE'));
				$form->setFieldAttribute('publish_down', 'hint', \Joomla\CMS\Language\Text::_('FLEXI_FIELD_ACCESS_CHECKED_DURING_SAVE'));
			}
			// (item edit form ACL) edit publish up / down
			elseif (empty($perms->EditPublishUpDown))
			{
				$form->setFieldAttribute('publish_up', 'disabled', 'true');
				$form->setFieldAttribute('publish_down', 'disabled', 'true');
				$form->setFieldAttribute('publish_up', 'filter', 'unset');
				$form->setFieldAttribute('publish_down', 'filter', 'unset');
			}

			// Skip disabling & unsetting state for new items in frontend to allow override via menu (auto-publish), menu override must be checked during store
			if (!$frontend_new)
			{
				$form->setFieldAttribute('state', 'disabled', 'true');
				$form->setFieldAttribute('state', 'filter', 'unset');
			}

			// DO not -disable- & -filter- 'vstate' it is needed during model's store and any tampering by user of it has no effect if no publish privilege !
			//$form->setFieldAttribute('vstate', 'disabled', 'true');
			//$form->setFieldAttribute('vstate', 'filter', 'unset');
		}


		// (no edit state ACL or is frontend) disable & filter fields 'featured' & 'ordering' fields
		if (!$app->isClient('administrator') || !$canEditState)
		{
			$form->setFieldAttribute('featured', 'disabled', 'true');
			$form->setFieldAttribute('ordering', 'disabled', 'true');
			$form->setFieldAttribute('featured', 'filter', 'unset');
			$form->setFieldAttribute('ordering', 'filter', 'unset');
		}

		// (item edit form ACL) edit creation date
		if (!$perms->EditCreationDate)
		{
			$form->setFieldAttribute('created', 'disabled', 'true');
			$form->setFieldAttribute('created', 'filter', 'unset');
		}

		// (item edit form ACL) edit creation date
		if (!$perms->EditCreator)
		{
			$form->setFieldAttribute('created_by', 'disabled', 'true');
			$form->setFieldAttribute('created_by_alias', 'disabled', 'true');
			$form->setFieldAttribute('created_by', 'filter', 'unset');
			$form->setFieldAttribute('created_by_alias', 'filter', 'unset');
		}

		// (item edit form ACL) edit viewing access level
		if (!$perms->CanAccLvl || !$canEditState)
		{
			$form->setFieldAttribute('access', 'disabled', 'true');
			$form->setFieldAttribute('access', 'filter', 'unset');
		}

		// (item edit form ACL) edit viewing access level
		if (!$perms->CanRights)
		{
			$form->setFieldAttribute('rules', 'disabled', 'true');
			$form->setFieldAttribute('rules', 'filter', 'unset');
		}

		// Check if item has languages associations, and disable changing category and language in frontend
		/*$useAssocs = $this->useAssociations();

		if (!$isNew && $app->isClient('site') && $useAssocs)
		{
			$associations = \Joomla\CMS\Language\Associations::getAssociations('com_content', '#__content', 'com_content.item', $id);

			// Make fields read only
			if (!empty($associations))
			{
				$form->setFieldAttribute('language', 'readonly', 'true');
				$form->setFieldAttribute('catid', 'readonly', 'true');
				$form->setFieldAttribute('language', 'filter', 'unset');
				$form->setFieldAttribute('catid', 'filter', 'unset');
			}
		}*/

		if (!$data)
		{
			$cache[$cache_index] = $form;
		}

		return $form;
	}


	/**
	 * Auto-populate the model state.
	 *
	 * Note. Calling getState in this method will result in recursion.
	 *
	 * @param   \Joomla\CMS\Form\Form   $form   The form object
	 * @param   array   $data   The data to be merged into the form object
	 * @param   string  $plugins_group  The name of the plugin group to import and trigger
	 *
	 * @return  void
	 *
	 * @since    3.0
	 */
	protected function preprocessForm(\Joomla\CMS\Form\Form $form, $data, $plugins_group = null)
	{
		// Association content items
		$app = \Joomla\CMS\Factory::getApplication();
		$useAssocs = $this->useAssociations();

		if ($useAssocs)
		{
			$languages = \Joomla\CMS\Language\LanguageHelper::getLanguages('lang_code');
			$addform = new SimpleXMLElement('<form />');
			$fields = $addform->addChild('fields');
			$fields->addAttribute('name', 'associations');
			$fieldset = $fields->addChild('fieldset');
			$fieldset->addAttribute('name', 'item_associations');
			$fieldset->addAttribute('description', 'COM_CONTENT_ITEM_ASSOCIATIONS_FIELDSET_DESC');
			$add = false;

			foreach ($languages as $tag => $language)
			{
				if (empty($data->language) || $tag != $data->language)
				{
					$add = true;
					$field = $fieldset->addChild('field');
					$field->addAttribute('name', $tag);
					$field->addAttribute('type', 'item');
					$field->addAttribute('language', $tag);
					$field->addAttribute('label', $language->title);
					$field->addAttribute('translate_label', 'false');
					$field->addAttribute('edit', 'true');
					$field->addAttribute('clear', 'true');
					$field->addAttribute('filter', 'INT');  // also enforced later, but better to have it here too
				}
			}
			if ($add)
			{
				$form->load($addform, false);
			}
		}

		// Trigger the default form events.
		$plugins_group = $plugins_group ?: $this->plugins_group;

		try
		{
			parent::preprocessForm($form, $data, $plugins_group);
		}
		catch (Exception $e)
		{
			$app      = \Joomla\CMS\Factory::getApplication();
			$isClient = $app->isClient('site');
			$errMssg  = $isClient
				? 'Form maybe loaded / saved incomplete'
				: '3rd-party plugin triggering to prepare form failed. Form will be loaded/saved only with basic data : <b> ' . $e->getMessage() . '</b>';
			$app->enqueueMessage($errMssg, ($isClient ? 'notice' : 'warning'));
		}
	}


	/**
	 * Forget the form data of a refused save that wait in the session to be shown again
	 */
	public function clearFormData()
	{
		$app = \Joomla\CMS\Factory::getApplication();

		foreach (array('data', 'custom', 'jfdata', 'unique_tmp_itemid') as $part)
		{
			$app->setUserState($this->option . '.edit.' . $this->getName() . '.' . $part, false);
		}
	}


	/**
	 * Forget the form data of a refused save, if they belong to another item than the one that is opened now.
	 * The form has the id of the item in it, it would save this item in place of the other one
	 */
	public function dropOtherFormData()
	{
		$data = \Joomla\CMS\Factory::getApplication()->getUserState($this->option . '.edit.' . $this->getName() . '.data');

		if (!$data)
		{
			return;
		}

		$data    = (array) $data;
		$type_id = !$this->_id && !empty($data['type_id'])
			? \Joomla\CMS\Factory::getApplication()->getInput()->getInt('typeid', 0)
			: 0;

		if ((int) ($data['form_id'] ?? $data['id'] ?? 0) !== (int) $this->_id || ($type_id && $type_id !== (int) $data['type_id']))
		{
			$this->clearFormData();
		}
	}


	/**
	 * Method to get the data that should be injected in the form.
	 *
	 * @return  mixed  The data for the form.
	 *
	 * @since   1.6
	 */
	protected function loadFormData()
	{
		$this->dropOtherFormData();

		// Check the session for previously entered form data.
		$app = \Joomla\CMS\Factory::getApplication();
		$data = $app->getUserState($this->option.'.edit.'.$this->getName().'.data', array());

		// Clear form data from session
		$app->setUserState($this->option.'.edit.'.$this->getName().'.data', false);

		if (empty($data))
		{
			$item = $this->getItem(null, $check_view_access=false, $no_cache=false, $force_version=0);

			/**
			 * Clone the item, skipping any extra \Joomla\Registry\Registry / Array properties like fields and parameters
			 * that will slow down or cause recursion during \Joomla\CMS\Form\Form operations like bind
			 */

			$data = $this->getTable();

			foreach($item as $i => $v)
			{

				if ($i === 'fields' || $i === 'parameters')
				{
					continue;
				}

				if (is_object($v))
				{
					/**
					 * Form fieldsets like 'params', if they are a registry object they may
					 * cause a failure due to some 3rd party plugins, convert them to arrays
					 */
					$data->$i = $v instanceof Registry
						? $data->params->toArray()
						: clone $v;
				}
				else
				{
					$data->$i = $v;
				}
			}
		}
		else
		{
   			// Split text to introtext & fulltext
    		if ( !StringHelper::strlen(StringHelper::trim((string)($data['introtext'] ?? ''))) && !StringHelper::strlen(StringHelper::trim((string)($data['fulltext'] ?? ''))) )
    	{
        	$this->splitText($data);
   		 }
    		if ($this->_record)
    	{
        if ( StringHelper::strlen(StringHelper::trim((string)($data['text'] ?? ''))) )      $this->_record->text      = $data['text'];
        if ( StringHelper::strlen(StringHelper::trim((string)($data['introtext'] ?? ''))) ) $this->_record->introtext = $data['introtext'];
        if ( StringHelper::strlen(StringHelper::trim((string)($data['fulltext'] ?? ''))) )  $this->_record->fulltext  = $data['fulltext'];
        if ( isset($data['language']) )  $this->_record->language  = $data['language'];
        if ( isset($data['catid']) )     $this->_record->catid  = $data['catid'];
    }
}

		$events_context = $this->events_context ?: $this->option.'.'.$this->getName();
		$this->preprocessData($events_context, $data);

		return $data;
	}


	/**
	 * Method to calculate Item Access Permissions
	 *
	 * @access	private
	 * @return	void
	 * @since	1.5
	 */
	function getItemAccess()
	{
		$iparams_extra = new \Joomla\Registry\Registry();

		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$asset   = $this->type_alias . '.' . $this->_id;

		// Check if item was editable, but was rendered non-editable
		$hasTmpEdit = false;
		$hasCoupon  = false;
		if ($session->has('rendered_uneditable', 'flexicontent'))
		{
			$rendered_uneditable = $session->get('rendered_uneditable', array(),'flexicontent');
			$hasTmpEdit = !empty($this->_id) && !empty($rendered_uneditable[$this->_id]);  // editable temporarily
			$hasCoupon  = !empty($this->_id) && !empty($rendered_uneditable[$this->_id]) && $rendered_uneditable[$this->_id] == 2;  // editable temporarily via coupon
		}


		// ***
		// *** Compute CREATE access permissions.
		// ***

		if ( !$this->_id )
		{
 			// First check type 's create-items ACL. NOTE: an empty type_id, results to true, this will allow form to open without an empty TYPE selector
			$hasTypeCreate = FlexicontentHelperPerm::checkTypeAccess($this->_typeid, 'core.create');
			if (!$hasTypeCreate)
			{
				return $iparams_extra;  // no create items access in type, return
			}

			// Check that user can create item in at least one category ... NOTE: a hard deny on global / component, will be checked to avoid checking ALL categories
			$canCreateAny = FlexicontentHelperPerm::getPermAny('core.create');
			$iparams_extra->set('access-create', $canCreateAny);

			// Skip further ACL checks, since for new item, we do not calculate EDIT, DELETE and VIEW access
			return $iparams_extra;
		}


		// ***
		// *** Existing item, load item if not already loaded
		// ***

		if ( empty($this->_record) )
		{
			$this->_record = $this->getItem();
		}

		$isOwner = !empty($this->_record->created_by) && $this->_record->created_by == $user->get('id');

		if (!empty($user->guest) && $this->type_alias === 'com_content.article'
			&& !FlexicontentHelperPerm::itemActionsPossible(['core.edit', 'core.edit.own', 'core.edit.state', 'core.edit.state.own', 'core.delete', 'core.delete.own'], $user))
		{
			if ($hasTmpEdit) $iparams_extra->set('access-edit', true);
			$iparams_extra->set('access-edit-state', false);
			$iparams_extra->set('access-view', $this->canView($this->_record));
			return $iparams_extra;
		}

		if ( $this->_id )
		{
			// ***
			// *** Compute EDIT access permissions.
			// ***

			if ($hasTmpEdit)
			{
				$iparams_extra->set('access-edit', true);
			}
			else
			{
				// Get "edit /edit.own items" permission on the type of the item
				// NOTE: these always return true, as they do not exist YET, so they are for possible future use
				$hasTypeEdit = FlexicontentHelperPerm::checkTypeAccess($this->_typeid, 'core.edit');
				$hasTypeEditOwn = FlexicontentHelperPerm::checkTypeAccess($this->_typeid, 'core.edit.own');

				// Check edit permission on the item
				if ($hasTypeEdit && $user->authorise('core.edit', $asset))
				{
					$iparams_extra->set('access-edit', true);
				}

				// no edit permission, Check if edit.own permission on the item
				else if ($hasTypeEditOwn && $user->authorise('core.edit.own', $asset) && $isOwner)
				{
					$iparams_extra->set('access-edit', true);
				}
			}


			// ***
			// *** Compute EDIT STATE access permissions.
			// ***

			$iparams_extra->set('access-edit-state', $this->canEditState($this->_record));


			// ***
			// *** Compute DELETE access permissions.
			// ***

			// Get "delete items" permission on the type of the item
			// NOTE: these always return true, as they do not exist YET, so they are for possible future use
			$hasTypeDelete = FlexicontentHelperPerm::checkTypeAccess($this->_typeid, 'core.delete');
			$hasTypeDeleteOwn = FlexicontentHelperPerm::checkTypeAccess($this->_typeid, 'core.delete.own');

			// first check delete permission on the item
			if ($hasTypeDelete && $user->authorise('core.delete', $asset))
			{
				$iparams_extra->set('access-delete', true);
			}
			// no delete permission, check delete.own permission if the item is owned by the user
			else if ($hasTypeDeleteOwn && $user->authorise('core.delete.own', $asset) && ($isOwner || $hasCoupon)) // hasCoupon acts as item owner
			{
				$iparams_extra->set('access-delete', true);
			}
		}


		// ***
		// *** Compute VIEW access permissions.
		// ***

		$iparams_extra->set('access-view', $this->canView($this->_record));

		return $iparams_extra;
	}



	/**
	 * Method to check if you can assign a (new/existing) item in the specified categories
	 *
	 * @param	array	An array of input data.
	 *
	 * @return	boolean
	 * @since	1.6
	 */
	protected function itemAllowedInCats($data = array())
	{
		// Initialise variables.
		$user		= \Joomla\CMS\Factory::getApplication()->getIdentity();

		$cats = isset($data['cid']) ? $data['cid'] : array();
		if ( !empty($data['catid']) && !in_array($data['catid'], $cats) )
		{
			$cats[] =  $data['catid'];
		}

		$allow = null;
		if (count($cats))
		{
			$allow = true;
			foreach ($cats as $currcatid)
			{
				// If the category has been passed in the data or URL check it.
				$cat_allowed = $user->authorise('core.create', 'com_content.category.' . $currcatid);
				if (!$cat_allowed)
				{
					\Joomla\CMS\Factory::getApplication()->enqueueMessage("No access to add item to category with id " . $currcatid, 'warning');
					return false;
				}
				$allow &= $cat_allowed;
			}
		}

		if ($allow === null)
		{
			// no categories specified, revert to the component permissions.
			$allow	= $user->authorise('core.create', 'com_flexicontent');
		}

		return $allow;
	}


	/**
	 * Method to check if the user can create items of the given type
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.5
	 */
	function canCreateType($type_ids=false, $any = true, & $types = null)
	{
		$types = $this->getTypeslist ( $type_ids );
		if ( empty($types) ) return false;

		$user	= \Joomla\CMS\Factory::getApplication()->getIdentity();
		$canCreate = $any ? false : true;

		foreach ($types as $type)
		{
			$type->allowed = ! $type->itemscreatable || $user->authorise('core.create', 'com_flexicontent.type.' . $type->id);

			// Require ANY or ALL
			$canCreate = $any  ?  ($canCreate || $type->allowed)  :  ($canCreate && $type->allowed);
			if ($canCreate && $any) return true;
		}

		return $canCreate;
	}


	/**
	 * Method to initialise the record data
	 *
	 * @return	boolean	True on success
	 *
	 * @since	1.5
	 */
	protected function _initRecord(&$record = null, $initOnly = false)
	{
		parent::_initRecord($record, $parent_initOnly = true);

		// Get some variables
		$app     = \Joomla\CMS\Factory::getApplication();
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();


		// ***
		// *** Set model's default values into the record properties, overriding DB table column default values
		// ***

		$this->setDefaults($record);


		// ***
		// *** non-DB properties
		// ***
		$record->text      = null;
		$record->sectionid = FLEXI_SECTION;  // Deprecated do not use !!

		$record->current_version = 0;
		$record->last_version    = 0;
		$record->lang_parent_id  = 0;  // Deprecated do not use !!

		$record->rating_count = 0;
		$record->rating       = 0;
		$record->score        = 0;

		$record->parameters   = $this->_cparams;  // Initialized to component + type parameters


		// ***
		// *** non-DB properties, that are handled by _afteLoad() below
		// ***

		//$record->access_level  = null;  // Title of item's access level

		// Item's main category
		//$record->categoryslug    = null;   // Slug
		//$record->category_access = null;   // Access level

		// Item's Type
		//$record->typename     = null;  // Title
		//$record->typealias    = null;  // Alias
		//$record->type_access  = null;  // Access level

		//$record->creator       = '';  // Name of item's creator (owner)
		//$record->creatoremail  = '';  // Email of item's creator (owner)
		//$record->author        = '';  // ... alias of the creator

		//$record->modifier      = '';  // Name of item's last modifier
		//$record->modifieremail = '';  // Email of item's last modifier

		$this->_record = $record;

		// Execute "_afterLoad" steps, we prevented parent method from running these during record initialization
		if ( !$initOnly )
		{
			$this->_afterLoad($this->_record);
		}

		return true;
	}


	/**
	 * Return default language for new items
	 *
	 * @since	3.3
	 */
	protected function getDefaultItemLanguage($record)
	{
		$params = !empty($record->parameters) ? $record->parameters : $this->_cparams;

		$app    = \Joomla\CMS\Factory::getApplication();
		$user   = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$CFGsfx = $app->isClient('site') ? '_fe' : '_be';

		$default_lang = $params->get('default_language' . $CFGsfx, '_author_lang_');

		// Check if using author default language
		$default_lang = $default_lang === '_author_lang_'
			? $user->getParam(($app->isClient('site') ? 'language' : 'admin_language'), '*')
			: $default_lang;

		// Check if using Site default language
		$default_lang = $default_lang === '_site_default_'
			? \Joomla\CMS\Component\ComponentHelper::getParams('com_languages')->get('site', '*')
			: $default_lang;

		return $default_lang;
	}


	/**
	 * Set model's default values into the record properties, overriding DB table column default values
	 *
	 * Note. Calling getState in this method will result in recursion.
	 *
	 * @since	1.6
	 */
	protected function setDefaults($record)
	{
		$app   = \Joomla\CMS\Factory::getApplication();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Default -- Dates: current and null.
		$currentdate = \Joomla\CMS\Factory::getDate();

		// Default -- Created By (Owner).
		$default_created_by = $user->get('id') ?: flexicontent_db::getSuperUserID();

		// Default -- Access level.
		// -- NOTE: This default will be forced if user has not access level edit privelege
		$default_accesslevel = $app->get( 'access', $public_acclevel = 1 );

		// Default -- Publication state.
		// -- NOTE: this will only be used if user has publish privilege, otherwise items will be forced to (a) pending_approval state for NEW ITEMS and (b) to item's current state for EXISTING ITEMS
		$default_state = $app->isClient('administrator')
			? $this->_cparams->get('new_item_state', $pubished_state = 1)      // Use the configured setting for backend items
			: $this->_cparams->get('new_item_state_fe', $pubished_state = 1);  // Use the configured setting for frontend items

		// Match what store() accepts for a new item, without changing the non-publisher workflow.
		$showState = $this->_cparams->get($app->isClient('administrator') ? 'usestate_be' : 'usestate_fe', 1);
		if ($showState && in_array((int) $default_state, array(-3, -4), true) && !$this->canSetFormState((int) $default_state))
		{
			$default_state = 0;
		}

		// Default -- Language
		// -- NOTE: There are language limitations per user / usergroup that may override the defaults ...
		$default_lang = $this->getDefaultItemLanguage($record);

		// ***
		// *** DB properties that do not use DB / getTable() defaults
		// ***

		$record->id             = 0;  // DB setting: no default value
		$record->version        = 0;  // DB setting: 1
		$record->created        = $currentdate->toSql();
		$record->created_by     = $default_created_by;
		$record->publish_up     = $currentdate->toSql();
		$record->publish_down   = FLEXI_J40GE ? NULL : $this->_db->getNullDate();
		$record->access         = $default_accesslevel;
		$record->state          = $default_state;
		$record->language       = $default_lang;


		// ***
		// *** DB properties that use DB / getTable() defaults
		// ***

		//$record->catid        = 0;
		//$record->title        = '';  // required
		//$record->alias        = '';
		//$record->introtext    = null;  // required
		//$record->fulltext     = null;  // required
		//$record->metadesc     = null;
		//$record->metakey      = null;
		//$record->hits         = 0;

		//$record->images       = null;
		//$record->urls         = null;
		//$record->attribs      = null;
		//$record->metadata     = null;

		//$record->modified     = FLEXI_J40GE ? NULL : $this->_db->getNullDate();
		//$record->modified_by  = 0;
		//$record->created_by_alias = null;


		// ***
		// *** (a) Some items_ext DB properties , (b) Type id & main category id,  (c) Categories and Tags
		// ***

		$record->search_index = null;

		$record->type_id      = $this->_typeid;
		$record->catid        = $this->_cid;

		$record->categories   = array();
		$record->tags         = array();
	}


	/**
	 * Auto-populate the model state.
	 *
	 * Note. Calling getState in this method will result in recursion.
	 *
	 * @since	1.6
	 */
	protected function populateState()
	{
		parent::populateState();

		// Set global parameters: component + type parameters, ? UNUSED ? maybe used by parent class
		$this->setState('params', $this->_cparams);
	}


	/**
	 * Method to create or update a record a record
	 *
	 * @param		array			$data        Array of record data to use for creating or updating a record
	 * @param		boolean   $checkACL    Whether to check ACL: edit.state.*, and editfieldvalue
	 *
	 * @return	boolean	True on success
	 *
	 * @since	3.3.0
	 */
	function store($data, $checkACL = true, ?array $batch_excluded_ids = null, int $importId = 0)
	{
		global $fc_run_times;
		$start_microtime = microtime(true);

		// ***
		// *** Initialize various variables
		// ***

		$db     = $this->_db;
		$app    = \Joomla\CMS\Factory::getApplication();
		$user   = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$isSite = $app->isClient('site');
		$CFGsfx = $isSite ? '_fe' : '_be';

		$jinput     = \Joomla\CMS\Factory::getApplication()->input;
		$dispatcher = JEventDispatcher::getInstance();
		$cparams    = $this->_cparams;

		$option = $jinput->get('option', '', 'cmd');
		$view   = $jinput->get('view', '', 'cmd');
		$task   = $jinput->get('task', '', 'cmd');
		$jinput->set('isflexicontent', 'yes');
		self::internalContentEvents(true);

		$use_versioning = $cparams->get('use_versioning', 1);
		$print_logging_info = $cparams->get('print_logging_info');

		// Dates displayed in the item form, are in user timezone for J2.5, and in site's default timezone for J1.5
		$site_zone = $app->get('offset');
		$user_zone = $user->getParam('timezone', $site_zone);
		$tz_offset = $user_zone;

		// Sanitize id and approval flag as integers
		$data['vstate'] = (int)$data['vstate'];
		$data['id']     = (int)$data['id'];
		$isNew = ! $data['id'];


		// ***
		// *** Get an empty item model (with default values)
		// ***

		$item = $this->getTable();
		$item->_isnew = $isNew;  // Pass information, if item is new to the fields


		// ***
		// *** Load existing item into the empty item model
		// ***

		if (!$isNew)
		{
			// Bind inline edits to the source article, including the values used in revision history.
			$loadSource = $isSite && FLEXI_FISH && $cparams->get('editjf_translations', 0) == 2;
			$item->load($data['id'], true, $loadSource);

			// Retrieve property: 'tags', that do not exist in the DB TABLE class, but are created by the ITEM model
			$query = $db->getQuery(true)
				->select('DISTINCT tid')
				->from('#__flexicontent_tags_item_relations')
				->where('itemid = ' . (int) $item->id);
			$item->tags = $db->setQuery($query)->loadColumn();
			$item->tags = array_reverse($item->tags);

			// Retrieve property: 'categories', that do not exist in the DB TABLE class, but are created by the ITEM model
			$query = $db->getQuery(true)
				->select('DISTINCT catid')
				->from('#__flexicontent_cats_item_relations')
				->where('itemid = ' . (int) $item->id);
			$item->categories = $db->setQuery($query)->loadColumn();

			// We need to convert FC item state TO a joomla's article state ... when triggering the before save content event
			$fc_state = $item->state;
			if ( in_array($fc_state, array(1,-5)) ) $jm_state = 1;           // published states
			else if ( in_array($fc_state, array(0,-3,-4)) ) $jm_state = 0;   // unpublished states
			else $jm_state = $fc_state;                                      // trashed & archive states

			// Frontend SECURITY concern: ONLY allow to set item type for new items !!! ... or for items without type ?!
			if ($isSite && $item->type_id && ($option === 'com_flexicontent' || $item->version > 1))
			{
				unset($data['type_id']);
			}

			// Also make sure owner of existing item is not empty to avoid using GUEST user as owner during ACL calculation
			if ( !$item->created_by )
			{
				$item->created_by = flexicontent_db::getSuperUserID();
			}

			// Also make sure we have a valid access level
			if ( !$item->access || !flexicontent_html::userlevel(null, $item->access, null, null, '', $_createlist = false) )
			{
				$item->access = $app->get( 'access', $public_acclevel = 1 );
			}
		}


		// ***
		// *** Reset new item, just set some properties since we have already created a new item only via DB TABLE object
		// ***

		else
		{
			// Reset record properties to their DB table Columns default values
			$item->reset();

			// Set model's default values into the record properties, overriding DB table column default values
			$this->setDefaults($item);
		}

		// Make sure type is set e.g. coming from Joomla article form
		if (!$item->type_id && !empty($data['type_id']))
		{
			$item->type_id = (int) $data['type_id'];
		}

		// ***
		// *** Create a copy of the old item, to be able to reference previous values
		// ***

		$old_item = clone($item);


		// ***
		// *** Process given tags, if none given then do not set $data['tags'] (current DB values for tags will be maintained)
		// ***

		$this->_prepareTags($item, $data);


		// ***
		// *** Process given categories, if none given then use their current DB value to make the processing
		// ***

		if ($this->_prepareCategories($item, $data) === false)
		{
			return false;
		}


		// ***
		// *** Check and process other item DATA like title, description, etc
		// ***

		// Trim title, but allow not setting it ... to maintain current value (but we will also need to override 'required' during validation)
		if (isset($data['title']))
		{
			$data['title'] = trim($data['title']);
		}


		// Reconstruct 'text' (description) field if it has splitted up e.g. to seperate editors per tab
		if (isset($data['text']) && is_array($data['text']))
		{
			// Force a readmore at the end of text[0] (=before TABs text) ... so that the before TABs text acts as introtext
			$data['text'][0] .= (preg_match('#<hr\s+id=("|\')system-readmore("|\')\s*\/*>#i', $data['text'][0]) == 0) ? ("\n".'<hr id="system-readmore" />') : "" ;
			$data['text'] = implode('', $data['text']);
		}

		// The text field is stored in the db as to seperate fields: introtext & fulltext
		// So we search for the {readmore} tag and split up the text field accordingly.
		$this->splitText($data);


		// ***
		// *** Special handling of some FIELDSETs: e.g. 'attribs/params' and optionally for other fieldsets too, like: 'metadata'
		// *** By doing partial merging of these arrays we support having only a sub-set of them inside the form
		// *** we will use mergeAttributes() instead of bind(), thus fields that are not set will maintain their current DB values,
		// ***
		$mergeProperties = $this->mergeableGroups;
		$mergeOptions = array(
			'params_fset'  => 'attribs',
			'layout_type'  => 'item',
			'model_names'  => array($this->option => $this->getName(), 'com_content' => 'article'),
			'cssprep_save' => false,
		);
		$this->mergeAttributes($item, $data, $mergeProperties, $mergeOptions);


		// Unset the above handled FIELDSETs from $data, since we selectively merged them above into the RECORD,
		// thus they will not overwrite the respective RECORD's properties during call of \Joomla\CMS\Table\Table::bind()
		foreach($mergeProperties as $prop)
		{
			unset($data[$prop]);
		}


		/**
		 * ACL CHECKs
		 */

		if ($checkACL)
		{
			/**
			 * Retrieve submit configuration for new items in frontend
			 */

			if ($isSite && $isNew && !empty($data['submit_conf']))
			{
				$typeId = (int) ($data['type_id'] ?? $item->type_id);
				$submitMenu = flexicontent_security::getItemSubmissionMenu($app, $typeId);
				$submit_conf = flexicontent_security::getItemSubmitConfiguration($app, $submitMenu, $typeId, $data['submit_conf']);

				$autopublished    = $submit_conf && !empty($submit_conf['autopublished'])    ? $submit_conf['autopublished']    : null;  // Override flag for both TYPE and CATEGORY ACL
				$overridecatperms = !empty($submit_conf['overridecatperms'])
					&& flexicontent_security::canUseSubmissionCategoryOverride($submitMenu, $user);  // Override flag for CATEGORY ACL

				if ( $autopublished)
				{
					// Dates forced during autopublishing
					if (!empty($submit_conf['autopublished_up_interval']))
					{
						$publish_up_date = \Joomla\CMS\Factory::getDate(); // Gives editor's timezone by default
						$publish_up_date->modify('+ '.$submit_conf['autopublished_up_interval'].' minutes');
						$publish_up_forced = $publish_up_date->toSql();
					}
					if (!empty($submit_conf['autopublished_down_interval']))
					{
						$publish_down_date = \Joomla\CMS\Factory::getDate(); // Gives editor's timezone by default
						$publish_down_date->modify('+ '.$submit_conf['autopublished_down_interval'].' minutes');
						$publish_down_forced = $publish_down_date->toSql();
					}
				}

				// Other submit configuration
				$submit_cids  = isset($submit_conf['cids']) ? $submit_conf['cids'] : null;
				$maincatid    = isset($submit_conf['maincatid']) ? (int) $submit_conf['maincatid'] : 0;
				$maincat_show = isset($submit_conf['maincat_show']) ? (int) $submit_conf['maincat_show'] : 0;
				$postcats     = isset($submit_conf['postcats']) ? (int) $submit_conf['postcats'] : 0;
			}
			else
			{
				$autopublished    = 0;
				$overridecatperms = 0;

				// Other submit configuration
				$submit_cids  = null;
				$maincatid    = 0;
				$maincat_show = 0;
				$postcats     = 0;
			}


			/**
			 * SECURITY concern: Check form tampering of categories, of:
			 * (a) menu overridden categories for frontent item submit
			 * (b) or check user has 'create' privilege in item categories
			 */

			$allowed_cid = $overridecatperms
				? $submit_cids
				: FlexicontentHelperPerm::getAllowedCats($user, $actions_allowed = array('core.create'), $require_all=true);

			// Add the "default" main category to allowed categories
			if ($overridecatperms && $maincatid)
			{
				$allowed_cid[] = $maincatid;
			}

			// Force main category if main category selector (maincat_show:1) was disabled (and default main category was configured)
			if ($overridecatperms && $maincat_show === 1 && $maincatid)
			{
				$data['catid'] = $maincatid;
			}

			$checkNewSiteCategory = $isSite && $isNew && $option === 'com_flexicontent';

			// A list that comes from ACL is also enforced when it is empty: the user may then create in no category
			if ($checkNewSiteCategory || !$overridecatperms || !empty($allowed_cid))
			{
				// Existing assignments are allowed when editing an item.
				if (!$checkNewSiteCategory) $allowed_cid = array_merge($allowed_cid, $item->categories);

				// Check main category tampering. The main category of a new item is the requested one, so it is never "unchanged"
				if (!in_array($data['catid'], $allowed_cid) && ($isNew || $data['catid'] != $item->catid))
				{
					$this->setError( 'main category is not in allowed list (form tampered ?)' );
					return false;
				}

				// Check multi category tampering
				if (!$isNew || !$overridecatperms || $postcats === 2)
				{
					$data['categories'] = array_intersect($data['categories'], $allowed_cid);
				}
				elseif ($postcats === 1)
				{
					$data['categories'] = array($data['catid']);
				}
				// $postcats === 0 or other
				else
				{
					$data['categories'] = $allowed_cid;
				}

				// Make sure values are unique
				$data['categories'] = array_keys(array_flip($data['categories']));
			}


			/**
			 * SECURITY concern: Prevent users from changing the item owner and creation date unless either they are super admin or they have special ACL privileges
			 */

			if (!$user->authorise('flexicontent.editcreator', 'com_flexicontent'))
			{
				unset($data['created_by']);
				unset($data['created_by_alias']);
			}

			if (!$user->authorise('flexicontent.editcreationdate', 'com_flexicontent'))
			{
				unset($data['created']);
			}


			/**
			 * SECURITY concern: Check can edit state using proper owner, type and new category (all of them FORCED above)
			 */

			// Save old main category & creator (owner)
			$old_created_by = $item->created_by;
			$old_catid      = $item->catid;

			// Set proper into the item record proper owner (FORCED above) and type(FORCED above) + new main category
			$item->created_by = isset($data['created_by']) ? $data['created_by'] : $item->created_by;
			$item->catid      = $data['catid'];
			$item->type_id    = isset($data['type_id']) ? $data['type_id'] : $item->type_id;

			$canEditState     = $this->canEditState($item);

			// Restore old main category & creator (owner) (in case following code chooses to keep them)
			$item->created_by = $old_created_by;
			$item->catid      = $old_catid;

			// If cannot edit state or is frontend, then prevent user from changing 'featured' & 'ordering'
			if (!$canEditState || $isSite)
			{
				unset($data['featured']);
				unset($data['ordering']);
			}


			/**
			 * ACL CHECK: if no edit state then do extra filtering of fields
			 * Note some fields are not filtered since item will go under approval
			 */
			if (!$canEditState)
			{
				$AutoApproveChanges = $user->authorise('flexicontent.autoapprovechanges',	'com_flexicontent');
				$data['vstate'] = $AutoApproveChanges ? 2 : 1;

				// Allow 'publish_up' & 'publish_down' only for NEW items (we may override these with specific value below ...)
				if (!$isNew && !$user->authorise('flexicontent.editpublishupdown', 'com_flexicontent'))
				{
					unset($data['publish_up']);
					unset($data['publish_down']);
				}

				// Override the above values with forced auto-publishing data
				if (!empty($publish_up_forced))
				{
					$data['publish_up'] = $publish_up_forced;
				}

				if (!empty($publish_down_forced))
				{
					$data['publish_down'] = $publish_down_forced;
				}

				$pubished_state = 1;
				$pending_approval_state = -3;

				// For existing items, force pending-state approval when user cannot publish, and versioning is OFF (aka not possible to use 'currently' active version + unapproved new version)
				if (!$isNew)
				{
					$catid_changed_n_vers_off = $old_catid != $data['catid'] && !$use_versioning;

					if ($catid_changed_n_vers_off)
					{
						$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_WARNING_CONTENT_UNPUBLISHED_CAT_CHANGED_REAPPROVAL_NEEDED'), 'warning');
					}

					$data['state'] = $catid_changed_n_vers_off
						? $pending_approval_state
						: $item->state;
				}

				// Autopublishing new item via menu configuration
				elseif ($autopublished)
				{
					$data['state'] = $pubished_state;
				}

				// The preselected forced state of -NEW- items for users that CANNOT publish, and autopublish via menu item is disabled
				else
				{
					$data['state'] = $this->getNewItemStateForNonPublisher($isSite);
				}
			}

			/**
			 * A user who may change the state is offered some states only with the right that they need: archived
			 * (Archive items), pending approval and to write (Configure). The list, AJAX and batch state changes refuse
			 * them without that right, and so does the form. A value that is no state is refused too. The state that
			 * the item has already can always be kept
			 */
			if ($canEditState && isset($data['state']) && ($isNew || (int) $data['state'] !== (int) $item->state)
				&& !$this->canSetFormState((int) $data['state']))
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('JLIB_APPLICATION_ERROR_EDITSTATE_NOT_PERMITTED'), 'warning');
				$data['state'] = $isNew ? 0 : $item->state;
			}

			/**
			 * SECURITY concern: Check form tampering of allowed languages
			 * NOTE: hiding language is checked by controller
			 */

			$authorparams = flexicontent_db::getUserConfig($user->get('id'));
			$allowed_langs = $authorparams->get('langs_allowed',null);
			$allowed_langs = !$allowed_langs ? null : FLEXIUtilities::paramToArray($allowed_langs);

			if (!$isNew && $allowed_langs)
			{
				$allowed_langs[] = $item->language;
			}

			if ($allowed_langs && isset($data['language']) && !in_array($data['language'], $allowed_langs))
			{
				$app->enqueueMessage('You are not allowed to assign language: '.$data['language'].' to Content Items', 'warning');
				unset($data['language']);
				if ($isNew) return false;
			}
		}

		else
		{
			$canEditState = true;
		}


		// ***
		// *** Prior to bind changes
		// ***

		// For new items get next available ordering number
		if ($isNew)
		{
			$this->useLastOrdering = empty($item->ordering) || !$canEditState;
		}

		// Extra steps after loading record, and before calling \Joomla\CMS\Table\Table::bind()
		$this->_prepareBind($item, $data);


		// ***
		// *** Bind given (possibly modifed) item DATA and PARAMETERS to the item object
		// ***

		if ( !$item->bind($data) )
		{
			$app->enqueueMessage('Failed to bind() item data', 'warning');
			$this->setError($item->getError());
			return false;
		}


		// ***
		// *** Check and correct CORE item properties (some such work was done above before binding)
		// ***

		// -- Modification Date and Modifier, (a) new item gets null modification date and (b) existing item get the current date
		if ($isNew)
		{
			$item->modified    = FLEXI_J40GE ? NULL : $this->_db->getNullDate();
			$item->modified_by = 0;
		}
		else
		{
			$datenow = \Joomla\CMS\Factory::getDate();
			$item->modified    = !empty($data['__keep_modified__']) ? $data['modified'] : $datenow->toSql();
			$item->modified_by = !empty($data['__keep_modified__']) ? $data['modified_by'] : $user->get('id');
			$item->modified     = $item->modified === '0000-00-00 00:00:00' && FLEXI_J40GE ? NULL : $item->modified;
		}

		// Clear up-to date marking of this item so that its modification time will be used ...
		$item->is_uptodate = 0;

		// -- Creation Date
		if ($item->created && StringHelper::strlen(StringHelper::trim( $item->created )) <= 10)
		{
			$item->created 	.= ' 00:00:00';
		}
		$date = \Joomla\CMS\Factory::getDate($item->created);
		if (!empty($data['created']))
		{
			$date->setTimeZone( new DateTimeZone( $tz_offset ) );  // Date originated from form field, so it was in user's timezone
		}
		$item->created = $date->toSql();

		// -- New item on Joomla 4+: like com_content, use the creation date and creator as modification date and modifier.
		// #__content.modified is NOT NULL without a default, so leaving it NULL stores 0000-00-00 00:00:00 there, while
		// #__flexicontent_items_tmp stores its 1000-01-01 default. The post-installation check "Update temporary item data"
		// then fails, and the next administrator session is redirected from every FLEXIcontent view to the dashboard
		if ($isNew && FLEXI_J40GE)
		{
			$item->modified    = $item->created;
			$item->modified_by = $item->created_by;
		}


		// -- Publish UP Date
		if ($item->publish_up && StringHelper::strlen(StringHelper::trim( $item->publish_up )) <= 10)
		{
			$item->publish_up 	.= ' 00:00:00';
		}
		$date = \Joomla\CMS\Factory::getDate($item->publish_up);
		if (!empty($data['publish_up']))
		{
			$date->setTimeZone( new DateTimeZone( $tz_offset ) );   // Date originated from form field, so it was in user's timezone
		}
		$item->publish_up = $date->toSql();


		// -- Publish Down Date
		if (!$item->publish_down || trim($item->publish_down) == \Joomla\CMS\Language\Text::_('FLEXI_NEVER') || trim($item->publish_down) == '' || $item->publish_down == $db->getNullDate())
		{
			$item->publish_down = FLEXI_J40GE ? NULL : $this->_db->getNullDate();
		}
		else
		{
			if ( StringHelper::strlen(StringHelper::trim( $item->publish_down )) <= 10 )
			{
				$item->publish_down .= ' 00:00:00';
			}
			$date = \Joomla\CMS\Factory::getDate($item->publish_down);
			if (!empty($data['publish_down']))
			{
				$date->setTimeZone( new DateTimeZone( $tz_offset ) );  // Date originated from form field, so it was in user's timezone
			}
			$item->publish_down = $date->toSql();
		}


		// Auto assign the default language if not set, (security of allowing language usage and of language in user's allowed languages was checked above)
		$item->language = $item->language ?: $this->getDefaultItemLanguage($item);


		// Ignore language parent id, we are now using J3.x associations
		$item->lang_parent_id = 0;


		// ***
		// *** Get version info, force version approval ON is versioning disabled, and decide new item's current version number
		// ***

		$current_version = (int) FLEXIUtilities::getCurrentVersions($item->id, true);
		$last_version    = (int) FLEXIUtilities::getLastVersions($item->id, true);

		// (a) Force item approval when versioning disabled
		$data['vstate'] = ( !$use_versioning ) ? 2 : $data['vstate'];

		// (b) Force item approval when item is not yet visible (is in states (a) Draft or (b) Pending Approval)
		$data['vstate'] = ( $item->state==-3 || $item->state==-4 ) ? 2 : $data['vstate'];

		// (c) The language and the translation links belong to the item, not to a version: a save that waits for approval
		// does not change them. Say so when they were posted changed, instead of dropping the change without a word
		if (!$isNew && (int) $data['vstate'] !== 2)
		{
			$language_changed = isset($data['language']) && is_string($data['language']) && $data['language'] !== '' && $data['language'] !== (string) $old_item->language;

			if ($language_changed || (isset($data['associations']) && $this->postedAssociationsDiffer($item->id, $old_item->language, $data['associations'])))
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_LANG_ASSOC_NOT_SAVED_NEED_APPROVAL'), 'warning');
			}
			unset($data['language'], $data['associations']);
			$item->language = $old_item->language;
		}

		// Decide new current version for the item, this depends if versioning is ON and if versioned is approved
		if ( !$use_versioning ) {
			// not using versioning, increment current version numbering
			$item->version = $isNew ? 1 : $current_version+1;
		} else {
			// using versioning, increment last version numbering, or keep current version number if new version was not approved
			$item->version = $isNew ? 1 : ( $data['vstate']==2 ? $last_version+1 : $current_version);
		}
		// *** Item version should be zero when form was loaded with no type id,
		// *** thus next item form load will load default values of custom fields
		$item->version = ($isNew && !empty($data['type_id_not_set']) ) ? 0 : $item->version;

		if ( $print_logging_info ) @$fc_run_times['item_store_prepare'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		// ***
		// *** Make sure we import flexicontent AND content plugins since we will be triggering their events
		// ***

		\Joomla\CMS\Plugin\PluginHelper::importPlugin('flexicontent');

		if ($this->plugins_group)
		{
			\Joomla\CMS\Plugin\PluginHelper::importPlugin($this->plugins_group);
		}


		// ***
		// *** Trigger Event 'onBeforeSaveItem' of FLEXIcontent plugins (such plugin is the 'flexinotify' plugin)
		// ***

		if ( $print_logging_info ) $start_microtime = microtime(true);

		$this->_update_mcats($data, $item, true);

		$results = FLEXI_J40GE
			? $app->triggerEvent('onBeforeSaveItem', array(&$item, $isNew))
			: $dispatcher->trigger('onBeforeSaveItem', array(&$item, $isNew));

		$this->_update_mcats($data, $item);

		// Abort item save if any plugin returns a result === false
		if (is_array($results) && in_array(false, $results, true))
		{
			$this->setError('At least 1 content plugin has failed to save its data (Event onBeforeSaveItem). Aborting');
			if ($item->getError()) $app->enqueueMessage($item->getError(), 'notice');
			return false;
		}

		if ( $print_logging_info ) $fc_run_times['onBeforeSaveItem_event'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		// ***
		// *** Trigger Event 'OnBeforeContentSave' (J1.5) or 'onContentBeforeSave' (J2.5) of Joomla's Content plugins
		// ***

		if ($option === 'com_flexicontent' || !$option)
		{
			// Some compatibility steps
			if (!$isNew)
			{
				$db->setQuery( 'UPDATE #__content SET state = '. $jm_state .' WHERE id = '.$item->id );
				$db->execute();
			}
			$jinput->set('view', 'article');
			$jinput->set('option', 'com_content');

			if ( $print_logging_info ) $start_microtime = microtime(true);

			$this->_update_mcats($data, $item, true);

			$results = FLEXI_J40GE
				? $app->triggerEvent($this->event_before_save, array('com_content.article', &$item, $isNew, $data))
				: $dispatcher->trigger($this->event_before_save, array('com_content.article', &$item, $isNew, $data));

			$this->_update_mcats($data, $item);

			if ( $print_logging_info ) $fc_run_times['onContentBeforeSave_event'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;

			// Reverse compatibility steps
			if (!$isNew)
			{
				$db->setQuery( 'UPDATE #__content SET state = '. $fc_state .' WHERE id = '.$item->id );
				$db->execute();
			}
			$jinput->set('view', $view);
			$jinput->set('option', $option);

			// Abort item save if any plugin returns a result === false
			if (is_array($results) && in_array(false, $results, true))
			{
				$this->setError('At least 1 content plugin has failed to save its data (Event onBeforeSaveItem). Aborting');
				if ($item->getError()) $app->enqueueMessage($item->getError(), 'notice');
				return false;
			}
		}


		// ***
		// *** IF new item, create it before saving the fields (and constructing the search_index out of searchable fields)
		// ***

		if ( $print_logging_info ) $start_microtime = microtime(true);

		// Only create the item not save the CUSTOM fields yet, no need to rebind this is already done above
		if( $isNew )
		{
			if (!$this->applyCurrentVersion($item, $data, true, null, $importId))
			{
				return false;
			}
		}

		// ??? Make sure the data of the model are correct  ??? ... maybe this no longer needed
		// e.g. because getForm() is used to validate input data and may have set an empty item and empty id
		// e.g. type_id of item may have been altered by authorized users
		else
		{
			$this->_id     = $item->id;
			$this->_record = & $item;
			$this->_typeid = $item->type_id;
			$this->getComponentTypeParams();
		}

		// Set item parameters, to the component + type parametes e.g. needed by onBeforeSaveField event
		$item->parameters = $this->_cparams;

		if ( $print_logging_info ) $fc_run_times['item_store_core'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		// ***
		// *** Save fields values to appropriate tables (versioning table or normal tables)
		// *** NOTE: This allow canceling of item save operation, if 'abort' is returned
		// ***

		// Do not try to load fields / save field values, if applying type
		$result = true;
		if ($task != 'apply_type')
		{
			if ( $print_logging_info ) $start_microtime = microtime(true);

			// null indicates to retrieve it inside saveFields
			$files = null;  // $_FILES;  //$app->input->files->get('files');
			$core_data_via_events = null;

			$result = $this->saveFields($isNew, $item, $data, $files, $old_item, $core_data_via_events, $checkACL, $batch_excluded_ids ?? array());

			// Allow custom redirection on failure
			if (!empty($item->abort_save))
			{
				$result = 'abort';
				unset($item->abort_save);

				if (!empty($item->abort_redirect_url))
				{
					$this->abort_redirect_url = $item->abort_redirect_url;
					unset($item->abort_redirect_url);
				}
			}

			if ( $print_logging_info ) $fc_run_times['item_store_custom'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


			// Re-split possibly modified text to introtext, fulltext
			$this->splitText($core_data_via_events);

			// Re-bind (possibly modified data) to the item
			if (!$item->bind($core_data_via_events))
			{
				$app->enqueueMessage('Failed to (re) bind() item data. Aborting', 'error');
				$this->setError($item->getError());
				return false;
			}
		}

		$version_approved = $isNew || $data['vstate']==2;

		if ($result === 'abort')
		{
			if ($isNew)
			{
				// Fields that already gave their uploaded files to the new item take them back for the next save of the form
				foreach ($item->fields ?? array() as $field)
				{
					if (!$field->iscore) FLEXIUtilities::call_FC_Field_Func($field->field_type, 'onRefusedNewItem', array(&$field, &$item));
				}

				$db->setQuery('DELETE FROM #__assets WHERE id = (SELECT asset_id FROM #__content WHERE id='.$item->id.')');
				$db->execute();
				$db->setQuery('DELETE FROM #__content WHERE id ='.$item->id);
				$db->execute();
				$db->setQuery('DELETE FROM #__flexicontent_items_ext WHERE item_id='.$item->id);
				$db->execute();
				$db->setQuery('DELETE FROM #__flexicontent_items_tmp WHERE id='.$item->id);
				$db->execute();
				if (FLEXI_J40GE)
				{
					// The default workflow was assigned when the item was first stored
					$db->setQuery('DELETE FROM #__workflow_associations WHERE item_id=' . (int) $item->id . ' AND extension=' . $db->quote('com_content.article'));
					$db->execute();
				}

				// Language associations are stored at the end of saveFields(): they exist here only when the save was stopped
				// after that, through $item->abort_save. The row of the item that is not created must not stay in its group
				$db->setQuery('DELETE FROM #__associations WHERE id=' . (int) $item->id . ' AND context=' . $db->quote($this->associations_context));
				$db->execute();

				$db->setQuery('DELETE FROM #__flexicontent_tags_item_relations WHERE itemid='.$item->id);
				$db->execute();
				$db->setQuery('DELETE FROM #__flexicontent_fields_item_relations WHERE item_id='.$item->id);
				$db->execute();
				$db->setQuery('DELETE FROM #__flexicontent_items_versions WHERE item_id='.$item->id);
				$db->execute();

				$this->setId(0);
				$this->setError( $this->getError().' '.\Joomla\CMS\Language\Text::_('FLEXI_NEW_ITEM_NOT_CREATED') );
			}
			else
			{
				$this->setError( $this->getError().' '.\Joomla\CMS\Language\Text::_('FLEXI_EXISTING_ITEM_NOT_SAVED') );
			}

			// Return false this will indicate to the controller to abort saving
			// and set POSTED data into session so that form reloads them properly
			return false;
		}


		// ***
		// *** ITEM DATA SAVED:  EITHER new, OR approving current item version
		// ***

		if ( $version_approved )
		{
			// Save -both- item CORE data AND custom fields, rebinding the CORE ITEM DATA since the onBeforeSaveField may have modified them
			if ( $print_logging_info ) $start_microtime = microtime(true);
			if( !$this->applyCurrentVersion($item, $data, $createonly=false, $batch_excluded_ids) ) return false;
			if ( $print_logging_info ) @$fc_run_times['item_store_core'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			//echo "<pre>"; var_dump($data); exit();

			// The item, its tags and its categories are stored now: index the core fields again, they are read from the database
			if ($task != 'apply_type' && !empty($item->fields) && is_array($item->fields))
			{
				$this->reindexCoreFields($item);
			}


			$this->syncFeaturedOnSave($item, $isNew || (int) $old_item->featured !== (int) $item->featured);


			// ***
			// *** Trigger Event 'onAfterContentSave' (J1.5) OR 'onContentAfterSave' (J2.5 ) of Joomla's Content plugins
			// ***
			if ($option === 'com_flexicontent' || !$option)
			{
				if ( $print_logging_info ) $start_microtime = microtime(true);

				// Some compatibility steps
				$jinput->set('view', null);
				$jinput->set('option', 'com_content');

				$results = FLEXI_J40GE
					? $app->triggerEvent($this->event_after_save, array('com_content.article', &$item, $isNew, $data))
					: $dispatcher->trigger($this->event_after_save, array('com_content.article', &$item, $isNew, $data));

				// Abort further actions if any plugin returns a result === false
				/*if (is_array($results) && in_array(false, $results, true))
				{
					$this->setError('At least 1 content plugin has failed to save its data (Event onContentAfterSave). Aborting');
					if ($item->getError()) $app->enqueueMessage($item->getError(), 'notice');
					return false;
				}*/

				// Reverse compatibility steps
				$jinput->set('view', $view);
				$jinput->set('option', $option);

				if ( $print_logging_info ) @$fc_run_times['onContentAfterSave_event'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}
		}


		// ***
		// *** Trigger Event 'onAfterSaveItem' of FLEXIcontent plugins (such plugin is the 'flexinotify' plugin)
		// ***

		if ( $print_logging_info ) $start_microtime = microtime(true);

		// The item form offers "notify the owner" and "notify the subscribers" only when the configuration allows them,
		// a request for them that was posted anyway is dropped
		if (!(int) $cparams->get('allow_owner_notify' . $CFGsfx, $isSite ? 0 : 1))
		{
			unset($data['notify_owner']);
		}

		if (!(int) $cparams->get('allow_subscribers_notify' . $CFGsfx, $isSite ? 0 : 1))
		{
			unset($data['notify']);
		}

		$results = FLEXI_J40GE
			? $app->triggerEvent('onAfterSaveItem', array(&$item, &$data))
			: $dispatcher->trigger('onAfterSaveItem', array(&$item, &$data));

		// Abort further actions if any plugin returns a result === false
		/*if (is_array($results) && in_array(false, $results, true))
		{
			$this->setError('At least 1 content plugin has failed to save its data (Event onAfterSaveItem). Aborting');
			if ($item->getError()) $app->enqueueMessage($item->getError(), 'notice');
			return false;
		}*/

		if ( $print_logging_info ) @$fc_run_times['onAfterSaveItem_event'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		// ***
		// *** ITEM DATA NOT SAVED:  NEITHER new, NOR approving current item version
		// ***

		if ( !$version_approved )
		{
			if ( $cparams->get('approval_warning_aftersubmit' . $CFGsfx, 1) )
			{
				// Warn editor that his/her changes will need approval to before becoming active / visible
				$canEditState
					? \Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_SAVED_VERSION_WAS_NOT_APPROVED_NOTICE'.($app->isClient('administrator') ? '_ADMIN' : '')), 'notice')
					: \Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_SAVED_VERSION_MUST_BE_APPROVED_NOTICE'.($app->isClient('administrator') ? '_ADMIN' : '')), 'notice');
			}
			// Set modifier and modification time (as if item has been saved), so that we can use this information for updating the versioning tables
			$datenow = \Joomla\CMS\Factory::getDate();
			$item->modified			= !empty($data['__keep_modified__']) ? $item->modified : $datenow->toSql();
			$item->modified_by	= !empty($data['__keep_modified__']) ? $item->modified_by : $user->get('id');
			$item->modified     = $item->modified === '0000-00-00 00:00:00' && FLEXI_J40GE ? NULL : $item->modified;
		}


		// ***
		// *** Create and store version METADATA information
		// ***

		if ( $print_logging_info ) $start_microtime = microtime(true);
		if ($use_versioning)
		{
			$v = new stdClass();
			$v->item_id			= (int)$item->id;
			$v->version_id	= ($isNew && !empty($data['type_id_not_set']) ) ? 0 : (int)$last_version+1;
			$v->created			= $item->created;
			$v->created_by	= $item->created_by;
			if ($item->modified && $item->modified != $this->_db->getNullDate()) {
				// NOTE: We set modifier as creator of the version, and modication date as creation date of the version
				$v->created		 = $item->modified;
				$v->created_by = $item->modified_by;
			}
			$v->comment		= isset($data['versioncomment']) ? htmlspecialchars($data['versioncomment'], ENT_QUOTES) : '';
			$this->_db->insertObject('#__flexicontent_versions', $v);
		}


		// ***
		// *** Delete old versions that are above the limit of kept versions
		// ***

		// A version marked as permanent backup does not count towards the limit and is never rotated away
		$kept_version = (int) FLEXIUtilities::getKeptVersion($item->id);
		$vcount	= FLEXIUtilities::getVersionsCount($item->id, true);
		$vmax	= $cparams->get('nr_versions', 10);

		if ($vcount > $vmax) {
			$deleted_version = FLEXIUtilities::getFirstVersion($item->id, $vmax, $current_version, true);
			$keep_filter_values = $kept_version ? ' AND version!=' . $kept_version : '';
			$keep_filter_meta   = $kept_version ? ' AND version_id!=' . $kept_version : '';
			$query = 'DELETE'
					.' FROM #__flexicontent_items_versions'
					.' WHERE item_id = ' . (int)$item->id
					.' AND version <=' . $deleted_version
					.' AND version!=' . (int)$current_version
					. $keep_filter_values
					;
			$this->_db->setQuery($query);
			$this->_db->execute();

			$query = 'DELETE'
					.' FROM #__flexicontent_versions'
					.' WHERE item_id = ' . (int)$item->id
					.' AND version_id <=' . $deleted_version
					.' AND version_id!=' . (int)$current_version
					. $keep_filter_meta
					;
			$this->_db->setQuery($query);
			$this->_db->execute();
		}
		if ( $print_logging_info ) @$fc_run_times['ver_cleanup_ver_metadata'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		// ***
		// *** Trigger Event 'onCompleteSaveItem' of FLEXIcontent plugins (such plugin is the 'flexinotify' plugin)
		// ***

		if ( $print_logging_info ) $start_microtime = microtime(true);

		$results = FLEXI_J40GE
			? $app->triggerEvent('onCompleteSaveItem', array(&$item, &$fields))
			: $dispatcher->trigger('onCompleteSaveItem', array(&$item, &$fields));

		// Abort further actions if any plugin returns a result === false
		/*if (is_array($results) && in_array(false, $results, true))
		{
			$this->setError('At least 1 content plugin has failed to save its data (Event onCompleteSaveItem). Aborting');
			if ($item->getError()) $app->enqueueMessage($item->getError(), 'notice');
			return false;
		}*/

		if ( $print_logging_info ) @$fc_run_times['onCompleteSaveItem_event'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;

		return true;
	}


	/**
	 * Give the translations of an item the search index entries of fields that have the same value in all languages
	 *
	 * @param   int    $itemId      The saved item, its entries are up to date
	 * @param   array  $targets     The translations
	 * @param   array  $fieldIds    The fields
	 * @param   array  $filterables The fields that have an own index table
	 */
	private function copySearchIndex($itemId, array $targets, array $fieldIds, array $filterables)
	{
		$db      = $this->_db;
		$itemIds = implode(',', ArrayHelper::toInteger($targets));
		$cond    = ' AND field_id IN (' . implode(',', ArrayHelper::toInteger($fieldIds)) . ')';
		$tables  = array('#__flexicontent_basicsearch_index' => 'field_id, search_index', '#__flexicontent_advsearch_index' => 'field_id, extraid, search_index, value_id');

		foreach (array_intersect($filterables, $fieldIds) as $fieldId)
		{
			$tables['#__flexicontent_advsearch_index_field_' . (int) $fieldId] = $tables['#__flexicontent_advsearch_index'];
		}

		foreach ($tables as $table => $columns)
		{
			$db->setQuery("DELETE FROM $table WHERE item_id IN ($itemIds)" . $cond)->execute();

			foreach ($targets as $target)
			{
				$db->setQuery("INSERT INTO $table (item_id, $columns) SELECT " . (int) $target . ", $columns FROM $table WHERE item_id = $itemId" . $cond)->execute();
			}
		}

		// Also clear the aggregate of a translation that lost its last index row.
		$texts = array_fill_keys(ArrayHelper::toInteger($targets), array());

		foreach ($db->setQuery("SELECT item_id, search_index FROM #__flexicontent_basicsearch_index WHERE item_id IN ($itemIds) ORDER BY field_id")->loadObjectList() as $row)
		{
			$texts[$row->item_id][] = $row->search_index;
		}

		foreach ($texts as $target => $text)
		{
			$db->setQuery('UPDATE #__flexicontent_items_ext SET search_index = ' . $db->quote(implode(' | ', $text)) . ' WHERE item_id = ' . (int) $target)->execute();
		}
	}


	/** Append an automatic link to each editable destination revision and, when approved, its live values. */
	private function appendReverseRelation($field, $value, $useVersioning, $updateLive, &$inserted)
	{
		$db = $this->_db;
		$itemId = (int) $field->use_item_id;
		$fieldId = (int) $field->use_field_id;
		$where = ' WHERE item_id = ' . $itemId . ' AND field_id = ' . $fieldId;
		$quoted = $db->quote($value);
		// Allocate from the destination set in the insert itself. A retry must keep the existing position.
		$missing = " HAVING COUNT(CASE WHEN SUBSTRING_INDEX(value, ':', 1) = " . $db->quote((string) (int) $value) . ' THEN 1 END) = 0';

		if ($useVersioning)
		{
			$current = (int) FLEXIUtilities::getCurrentVersions($itemId, true, true);
			$latest = (int) FLEXIUtilities::getLastVersions($itemId, true, true);
			foreach (array_unique(array_filter(array($current, $latest))) as $version)
			{
				$db->setQuery('INSERT INTO #__flexicontent_items_versions (item_id, field_id, version, valueorder, suborder, value)'
					. ' SELECT ' . $itemId . ', ' . $fieldId . ', ' . $version . ', COALESCE(MAX(valueorder), 0) + 1, 1, ' . $quoted
					. ' FROM #__flexicontent_items_versions' . $where . ' AND version = ' . $version . $missing)->execute();
				if ($db->getAffectedRows())
				{
					$inserted[] = 'DELETE FROM #__flexicontent_items_versions' . $where . ' AND version = ' . $version . ' AND value = ' . $quoted;
				}
			}
		}

		if ($updateLive)
		{
			$db->setQuery('INSERT INTO #__flexicontent_fields_item_relations (item_id, field_id, valueorder, suborder, value, value_integer, value_decimal)'
				. ' SELECT ' . $itemId . ', ' . $fieldId . ', COALESCE(MAX(valueorder), 0) + 1, 1, ' . $quoted . ', ' . (int) $value . ', ' . (int) $value
				. ' FROM #__flexicontent_fields_item_relations' . $where . $missing)->execute();
			if ($db->getAffectedRows())
			{
				$inserted[] = 'DELETE FROM #__flexicontent_fields_item_relations' . $where . ' AND value = ' . $quoted;
			}
		}
	}

	/**
	 * Check if a field is required and has no value to save (the field's 'postdata' as left by onBeforeSaveField())
	 *
	 * Only fields that the item form shows on its own and can be judged here are checked. Skipped: core fields, field types
	 * not listed in $requiredCheckTypes, fields used inside a field group, fields shown on a condition ('showon'),
	 * cascaded (dependent) selections, automatic values and automatic dates. Such a field is saved as before.
	 *
	 * @param   object  $field  The field with its 'parameters' and 'postdata'
	 *
	 * @return  boolean
	 */
	protected function isRequiredFieldEmpty($field)
	{
		$params = $field->parameters;

		if ($field->iscore || !in_array($field->field_type, static::$requiredCheckTypes, true) || !(int) $params->get('required', 0))
		{
			return false;
		}

		if ((int) $params->get('use_ingroup', 0) || trim((string) $params->get('showon', '')) !== ''
			|| (int) $params->get('cascade_after', 0) || (int) $params->get('auto_value', 0)
			|| ($field->field_type === 'date' && (int) $params->get('date_source', 0)))
		{
			return false;
		}

		return !$this->hasFieldValue($field->postdata);
	}


	/**
	 * Whether the current user may give an item this state with the item form: the rule by which the form offers
	 * the states (see the item view), for a user who may change the state of the item
	 *
	 * @param   int  $state  The posted state
	 *
	 * @return  boolean
	 */
	protected function canSetFormState($state)
	{
		$perms = FlexicontentHelperPerm::getPerm();

		return in_array($state, array(1, 0, -5, -3, -4, 2, -2), true)
			&& (!in_array($state, array(-3, -4), true) || !empty($perms->CanConfig) || !empty($perms->SuperAdmin))
			&& ($state !== 2 || !empty($perms->CanArchives));
	}


	/**
	 * The labels of the required custom fields for which the item form posted no value, before any field has handled
	 * its data. Only the fields that the form lets this user fill are looked at: the same rule as in saveFields(),
	 * where a field that is hidden in the form or not editable by the user keeps its stored value.
	 *
	 * @param   array    $fields    The fields of the item
	 * @param   array    $data      The posted data
	 * @param   boolean  $checkACL  Whether the save follows the form (hidden fields, edit rights of field values)
	 * @param   boolean  $isSite    Site application
	 * @param   boolean  $isAdmin   Back end
	 * @param   object   $user      The user who saves
	 *
	 * @return  array
	 */
	protected function getRequiredFieldsNotPosted($fields, $data, $checkACL, $isSite, $isAdmin, $user)
	{
		$labels = array();

		foreach ($fields as $field)
		{
			if ($field->iscore)
			{
				continue;
			}

			$is_editable  = !$checkACL || !$field->valueseditable || $user->authorise('flexicontent.editfieldvalues', 'com_flexicontent.field.' . $field->id);
			$is_hidden_fe = $checkACL && $isSite && ($field->formhidden==1 || $field->formhidden==3 || $field->parameters->get('frontend_hidden'));
			$is_hidden_be = $checkACL && $isAdmin && ($field->formhidden==2 || $field->formhidden==3 || $field->parameters->get('backend_hidden'));

			if ($is_hidden_fe || $is_hidden_be || !$is_editable)
			{
				continue;
			}

			// The same question as after the handlers, asked of the posted value
			$had   = property_exists($field, 'postdata');
			$saved = $had ? $field->postdata : null;
			$raw   = isset($data['custom'][$field->name]) ? $data['custom'][$field->name] : '';

			$field->postdata = $this->formatToArray(is_array($raw) || is_object($raw) ? $raw : (string) $raw);
			$empty = $this->isRequiredFieldEmpty($field);

			if ($had)
			{
				$field->postdata = $saved;
			}
			else
			{
				unset($field->postdata);
			}

			if ($empty)
			{
				$labels[] = \Joomla\CMS\Language\Text::_($field->label);
			}
		}

		return $labels;
	}


	/**
	 * Check if field values (or the properties of a value) contain anything that is not an empty string
	 *
	 * @param   mixed  $values
	 *
	 * @return  boolean
	 */
	protected function hasFieldValue($values)
	{
		foreach ((array) $values as $value)
		{
			if (is_array($value) || is_object($value) ? $this->hasFieldValue($value) : strlen(trim((string) $value)))
			{
				return true;
			}
		}

		return false;
	}


	/**
	 * Method to save field values of the item in field versioning DB table or in ..._fields_item_relations DB table
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.0
	 */
	function saveFields($isNew, &$item, &$data, &$files, &$old_item = null, &$core_data_via_events = null, $checkACL = true, array $excluded_assoc_ids = array())
	{
		if (!$old_item)
		{
			$old_item = & $item;
		}

		$app     = \Joomla\CMS\Factory::getApplication();
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$isSite  = $app->isClient('site');
		$isAdmin = !$isSite;  // Treat non-site (e.g. CLI) as if being admin
		
		$dispatcher = JEventDispatcher::getInstance();
		$cparams    = $this->_cparams;
		$use_versioning = $cparams->get('use_versioning', 1);
		$print_logging_info = $cparams->get('print_logging_info');
		$last_version = (int) FLEXIUtilities::getLastVersions($item->id, true);
		$mval_query = true;

		if ( $print_logging_info ) global $fc_run_times;
		if ( $print_logging_info ) $start_microtime = microtime(true);


		// ***
		// *** Checks for untranslatable fields
		// ***

		// CASE 1. Check if saving an item that translates an original content in site's default language
		// ... Decide whether to retrieve field values of untranslatable fields from the original content item
		$useAssocs = $this->useAssociations();

		$site_default = substr(flexicontent_html::getSiteDefaultLang(), 0,2);
		$is_content_default_lang = $site_default == substr((string) $item->language, 0,2);

		$get_untraslatable_values = $useAssocs && !$is_content_default_lang;
		if ($useAssocs)
		{
			$langAssocs = $this->getLangAssocs();
			// ... Get item ids of the associated items, so that we save into the untranslatable fields
			$_langAssocs = $langAssocs;
			unset($_langAssocs[$this->_id]);
			$assoc_item_ids = array_diff(array_keys($_langAssocs), $excluded_assoc_ids);
		}
		if (empty($assoc_item_ids)) $assoc_item_ids = array();

		// Authorizing the source item never authorizes a direct update to a live translation.
		if ($assoc_item_ids)
		{
			$assoc_item_ids = array_values(array_filter($assoc_item_ids, function ($assoc_item_id) use ($user)
			{
				return flexicontent_db::canEditAssocItem((int) $assoc_item_id, $user);
			}));
		}


		// ***
		// *** Get item's fields ... and their values (for untranslatable fields the field values from original content item are retrieved
		// ***

		$original_content_id = 0;
		if ($get_untraslatable_values)
		{
			foreach($langAssocs as $content_id => $_assoc)
			{
				if ($site_default == substr($_assoc->language, 0,2))
				{
					$original_content_id = $content_id;
					break;
				}
			}
		}
		//\Joomla\CMS\Factory::getApplication()->enqueueMessage(__FUNCTION__.'(): '.$original_content_id.' '.print_r($assoc_item_ids, true),'message');
		$fields = $this->getExtrafields($force=true, $original_content_id, $old_item);
		$item->fields = & $fields;
		$item->calculated_fieldvalues = array();

		// Get uploaded files information (name, size, location, etc) and also apply default 'file-is-safe' filtering
		if ($files === null)
		{
			foreach($fields as $field)
			{
				$file = $app->input->files->get($field->name, null, 'cmd');
				if ($file)
				{
					$files[$field->name] = $file;
				}
			}
		}


		// ***
		// *** Loop through Fields triggering onBeforeSaveField Event handlers, this was seperated from the rest of the process
		// *** to give chance to ALL fields to check their DATA and cancel item saving process before saving any new field values
		// ***

		$searchindex = array();
		//$qindex = array();

		$core_data_via_events = array();  // Extra validation for some core fields via onBeforeSaveField
		$core_via_post = array('title'=>1, 'text'=>1);

		$postdata = array();
		$kept_dbvals = array();  // Fields that the form does not let this user edit, their stored value is kept

		// Fields that this save changes, if the caller has named them
		$changed_fields = $this->changedCustomFields;
		$this->changedCustomFields = null;

		// Save main category id of the item
		$this->_update_mcats($data, $item, true);


		// ***
		// *** Item form only: a required custom field for which the form posted nothing is known already. Refuse the save
		// *** now, before any field handles its data: a handler may do work that cannot be taken back (the "Account via
		// *** submit" field creates the account and sends its mails). The check after the handlers stays, see below
		// ***

		if ($this->checkRequiredFields && ($isNew || (int) $old_item->type_id === (int) $item->type_id))
		{
			$not_posted = $this->getRequiredFieldsNotPosted($fields, $data, $checkACL, $isSite, $isAdmin, $user);

			foreach ($not_posted as $label)
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('JLIB_FORM_VALIDATE_FIELD_REQUIRED', $label), 'error');
			}

			if ($not_posted)
			{
				$this->missingRequiredFields = $not_posted;

				return 'abort';
			}
		}

		// The fields that do such work are handled after all the others, so that a field which refuses its value stops
		// the save before them
		$handled_last = array();

		foreach ($fields as $name => $field)
		{
			if (in_array($field->field_type, static::$handledLastTypes, true))
			{
				$handled_last[$name] = $field;
			}
		}

		foreach(array_diff_key($fields, $handled_last) + $handled_last as $field)
		{
			// Set vstate property into the field object to allow this to be changed be the before saving  field event handler
			$field->item_vstate = $data['vstate'];

			$is_editable   = !$checkACL || !$field->valueseditable || $user->authorise('flexicontent.editfieldvalues', 'com_flexicontent.field.' . $field->id);
			$is_hidden_fe  = $checkACL && $isSite && ($field->formhidden==1 || $field->formhidden==3 || $field->parameters->get('frontend_hidden'));
			$is_hidden_be  = $checkACL && $isAdmin && ($field->formhidden==2 || $field->formhidden==3 || $field->parameters->get('backend_hidden'));
			$maintain_dbval = false;

			// FORM HIDDEN FIELDS (FRONTEND/BACKEND) AND (ACL) UNEDITABLE FIELDS: maintain their DB value ...
			// NOTE: this will not / should not execute if $checkACL is OFF !!!
			if ($is_hidden_fe || $is_hidden_be || !$is_editable)
			{
				if ($isNew && !$field->iscore && isset($this->copiedFieldValues[$field->id]))
				{
					$field->value = $this->copiedFieldValues[$field->id];
				}

				$postdata[$field->name] = $field->value;
				$maintain_dbval = true;
				$kept_dbvals[$field->name] = true;
			}

			else if ($field->iscore)
			{
				// (posted) CORE FIELDS: if not set maintain their DB value ...
				if ( isset($core_via_post[$field->name]) )
				{
					if ( isset($data[$field->name]) ) {
						$postdata[$field->name] = $data[$field->name];
					}
					else {
						$postdata[$field->name] = $field->value;
						$maintain_dbval = true;
					}
				}

				// (not posted) CORE FIELDS: get current value
				else
				{
					// Get value from the updated item instead of old data
					$postdata[$field->name] = $this->getCoreFieldValue($field, 0);
				}
			}

			// OTHER (non-hidden) CUSTOM FIELDS
			else
			{
				$postdata[$field->name] = isset($data['custom'][$field->name]) ? $data['custom'][$field->name] : null;
				$maintain_dbval = $changed_fields !== null && !$isNew && !in_array($field->name, $changed_fields, true);
			}

			// The stored value is kept, and the field has nothing else to do: use it as it is
			if ($maintain_dbval && $this->isFormInputOnly($field))
			{
				$postdata[$field->name] = $this->getStoredRows($field);
				continue;
			}

			// Force array for field values
			if ( !is_array($postdata[$field->name]) )
			{
				$postdata[$field->name] = strlen($postdata[$field->name] ?? '') ? array($postdata[$field->name]) : array();
			}

			// Unserialize values already serialized values
			// e.g. (a) if current values used are from DB or (b) are being imported from CSV file that contains exported serialized data
			// (we exclude inner serialized objects, as theses are not valid user data)
			foreach ($postdata[$field->name] as $i => $postdata_val)
			{
				$postdata[$field->name][$i] = flexicontent_db::unserialize_array($postdata_val, $force_array=false, $force_value=true);
			}

			// Trigger plugin Event 'onBeforeSaveField'
			if (!$field->iscore || isset($core_via_post[$field->name]))
			{
				//$qindex[$field->name] = NULL;
				$field_type = $field->iscore ? 'core' : $field->field_type;
				$file_data  = isset($files[$field->name]) ? $files[$field->name] : null;  // Pass a copy field's FILE data
				$result = FLEXIUtilities::call_FC_Field_Func($field_type, 'onBeforeSaveField', array( &$field, &$postdata[$field->name], &$file_data, &$item /*, &$qindex[$field->name]*/ ));

				if ($result===false)
				{
					// Field requested to abort item saving
					$this->setError( \Joomla\CMS\Language\Text::sprintf('FLEXI_FIELD_VALUE_IS_INVALID', $field->label) );
					return 'abort';
				}
			}

			// Currently other CORE fields, these are skipped we will not call onBeforeSaveField() on them, neither rebind them
			else
			{
			}

			// Get vstate property from the field object back to the data array ... in case it was modified, since some field may decide to prevent approval !
			$data['vstate'] = $field->item_vstate;
		}

		// Update multi-category data, in case category was modified
		$this->_update_mcats($data, $item);



		// ***
		// *** Set values of other fields (e.g. this is used for "Properties as Fields" feature)
		// ***

		foreach($item->calculated_fieldvalues as $fieldname => $fieldvalues)
		{
			if (isset($fields[$fieldname]))
			{
				$postdata[$fieldname] = $fieldvalues;
			}
		}
		unset($item->calculated_fieldvalues);



		// ***
		// *** Set postdata / filedata field properties
		// ***

		foreach($fields as $field)
		{
			$field->filedata = isset($files[$field->name]) ? $files[$field->name] : null;
			$field->postdata = $this->formatToArray( $postdata[$field->name] );
		}


		// ***
		// *** Trigger plugin Event 'onAllFieldsPostDataValidated'
		// ***

		// Save main category id of the item
		$this->_update_mcats($data, $item, true);

		foreach($fields as $field)
		{
			$field_type = $field->iscore ? 'core' : $field->field_type;
			$result = FLEXIUtilities::call_FC_Field_Func($field_type, 'onAllFieldsPostDataValidated', array( &$field, &$item ));

			if ($result === 'abort')
			{
				return $result;
			}

			// For CORE field get the modified data, which will be used for storing in DB (these will be re-bind later)
			if ( isset($core_via_post[$field->name]) )
			{
				$core_data_via_events[$field->name] = isset($field->postdata[0]) ? $field->postdata[0] : '';
			}

			// Make sure any modified values are an array
			$field->postdata = $this->formatToArray( $field->postdata );
		}

		// Update multi-category data, in case category was modified
		$this->_update_mcats($data, $item);


		// ***
		// *** Item form only: refuse the save if a required custom field was left empty (the browser checks this too, but it can be bypassed)
		// *** Not checked when the type of an existing item changes, because the form had the fields of the previous type
		// ***

		$this->missingRequiredFields = array();

		if ($this->checkRequiredFields && ($isNew || (int) $old_item->type_id === (int) $item->type_id))
		{
			foreach ($fields as $field)
			{
				if (empty($kept_dbvals[$field->name]) && $this->isRequiredFieldEmpty($field))
				{
					$this->missingRequiredFields[] = \Joomla\CMS\Language\Text::_($field->label);
				}
			}

			foreach ($this->missingRequiredFields as $label)
			{
				// Same message as for a required core field, e.g. the title
				$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('JLIB_FORM_VALIDATE_FIELD_REQUIRED', $label), 'error');
			}

			if ($this->missingRequiredFields)
			{
				return 'abort';
			}
		}


		if ( $print_logging_info ) @$fc_run_times['fields_value_preparation'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
		if ( $print_logging_info ) $start_microtime = microtime(true);


		/**
		 * Clean-up per field search-index TABLES
		 */

		$filterables = FlexicontentFields::getSearchFields('id', $indexer='advanced', null, null, $_load_params=true, 0, $search_type='filter');
		$filterables = array_keys($filterables);
		$filterables = array_flip($filterables);

		$dbprefix = $app->get('dbprefix');
		$dbname   = $app->get('db');
		$tbl_prefix = $dbprefix . 'flexicontent_advsearch_index_field_';
		$query = 'SELECT TABLE_NAME
			FROM INFORMATION_SCHEMA.TABLES
			WHERE TABLE_SCHEMA = ' . $this->_db->Quote($dbname) . ' AND TABLE_NAME LIKE ' . $this->_db->Quote($tbl_prefix . '%')
		;
		$tbl_names = $this->_db->setQuery($query)->loadColumn();

		foreach($tbl_names as $tbl_name)
		{
			$_field_id = str_replace($tbl_prefix, '', $tbl_name);

			// Drop the table of no longer filterable field
			if (!isset($filterables[$_field_id]))
			{
				$this->_db->setQuery( 'DROP TABLE IF EXISTS '.$tbl_name );
			}

			// Remove item's old advanced search index entries, but not if the new version waits for approval: the current one stays displayed
			elseif ($data['vstate'] == 2 || $isNew)
			{
				$query = 'DELETE FROM ' . $tbl_name . ' WHERE item_id = ' . (int) $item->id;
				$this->_db->setQuery($query)->execute();
			}
		}


		/**
		 * VERIFY all search tables exist
		 */

		$tbl_names_flipped = array_flip($tbl_names);
		foreach ($filterables as $_field_id => $_ignored)
		{
			$tbl_name = $app->get('dbprefix').'flexicontent_advsearch_index_field_'.$_field_id;
			if ( isset($tbl_names_flipped[$tbl_name]) ) continue;
			$query = '
			CREATE TABLE IF NOT EXISTS `' .$tbl_name. '` (
			  `sid` int(11) NOT NULL auto_increment,
			  `field_id` int(11) NOT NULL,
			  `item_id` int(11) NOT NULL,
			  `extraid` int(11) NOT NULL,
			  `search_index` longtext NOT NULL,
			  `value_id` varchar(255) NULL,
			  PRIMARY KEY (`field_id`,`item_id`,`extraid`),
			  KEY `sid` (`sid`),
			  KEY `field_id` (`field_id`),
			  KEY `item_id` (`item_id`),
			  FULLTEXT `search_index` (`search_index`),
			  KEY `value_id` (`value_id`(191))
			) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`
			';
			$this->_db->setQuery($query);
			$this->_db->execute();

			// A new table must not come back as MyISAM on a site that was moved to InnoDB
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/dbengine.php';
			FlexicontentDbEngine::followSiteEngine($this->_db, $tbl_name);
		}


		/**
		 * Loop through Fields triggering onIndexAdvSearch, onIndexSearch Event handlers, this was seperated from the before save field
		 * event, so that we will update search indexes only if the above has not canceled saving OR has not canceled version approval
		 */

		$ai_query_vals = array();
		$ai_query_vals_f = array();
		$basic_index = array();

		if ($fields)
		{
			foreach($fields as $field)
			{
				$field_type = $field->iscore ? 'core' : $field->field_type;

				// Update (regardless of state!!) search indexes if document version is approved OR item is new
				if ($data['vstate'] == 2 || $isNew)
				{
					// Trigger plugin Event 'onIndexAdvSearch' to update field-item pair records in advanced search index
					FLEXIUtilities::call_FC_Field_Func($field_type, 'onIndexAdvSearch', array( &$field, &$field->postdata, &$item ));

					if (isset($field->ai_query_vals))
					{
						foreach ($field->ai_query_vals as $query_val)
						{
							$ai_query_vals[] = $query_val;
						}

						// Current for advanced index only
						if (isset($filterables[$field->id]))
						{
							foreach ($field->ai_query_vals as $query_val) $ai_query_vals_f[$field->id][] = $query_val;
						}
					}

					// Trigger plugin Event 'onIndexSearch' to update item 's (basic) search index record
					FLEXIUtilities::call_FC_Field_Func($field_type, 'onIndexSearch', array( &$field, &$field->postdata, &$item ));

					if (isset($field->search[$item->id]) && strlen($field->search[$item->id]))
					{
						$searchindex[] = $field->search[$item->id];
						$basic_index[$item->id][$field->id] = $field->search[$item->id];
					}
				}
			}
		}

		if ($data['vstate'] == 2 || $isNew)
		{
			flexicontent_db::replaceBasicSearchIndex(array($item->id), $basic_index);

			// Remove item's old advanced search index entries
			$query = "DELETE FROM #__flexicontent_advsearch_index WHERE item_id=". $item->id;
			$this->_db->setQuery($query)->execute();
		}

		// Store item's advanced search index entries
		$queries = array();

		if (count($ai_query_vals))
		{
			$queries[] = "INSERT INTO #__flexicontent_advsearch_index "
				." (field_id,item_id,extraid,search_index,value_id) VALUES "
				.implode(",", $ai_query_vals);

			$this->_db->setQuery($query)->execute();
		}

		// Current for advanced index only
		foreach($ai_query_vals_f as $_field_id => $_query_vals)
		{
			$queries[] = "INSERT INTO #__flexicontent_advsearch_index_field_".$_field_id
				." (field_id,item_id,extraid,search_index,value_id) VALUES "
				.implode(",", $_query_vals);
		}

		foreach ($queries as $query)
		{
			$this->_db->setQuery($query)->execute();
		}

		// Assigned created basic search index into item object
		$search_prefix = $cparams->get('add_search_prefix') ? 'vvv' : '';   // SEARCH WORD Prefix
		$item->search_index = implode(' | ', $searchindex);
		if ($search_prefix && $item->search_index) $item->search_index = preg_replace('/(\b[^\s,\.]+\b)/u', $search_prefix.'$0', trim($item->search_index));

		// Check if vstate was set to 1 (no approve new version) while versioning is disabled
		if (!$use_versioning && $data['vstate']!=2) {
			$data['vstate'] = 2;
			$app->enqueueMessage('vstate cannot be set to 1 (=no approve new version) when versioning is disabled', 'notice' );
		}

		if ( $print_logging_info ) @$fc_run_times['fields_value_indexing'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;



		if ( $print_logging_info ) $start_microtime = microtime(true);

		if ($data['vstate'] == 2)
		{
			$query = 'DELETE FROM #__flexicontent_items_versions WHERE item_id = ' . (int) $item->id . ' AND version=' . ((int) $last_version + 1);
			$this->_db->setQuery($query)->execute();
		}


		/**
		 * Loop through Fields saving the field values
		 */

		if ($fields)
		{
			// Do not save if versioning disabled or item has no type (version 0)
			$record_versioned_data = $use_versioning && $item->version;

			$ver_query_vals = array();
			$rel_query_vals = array();
			$rel_update_objs = array();
			$reverseRelations = array();

			// Add the new values to the database
			foreach($fields as $field)
			{
				//$qindex_values = $qindex[$field->name];
				$i = 1;

				foreach ($field->postdata as $posted_value)
				{
					// An automatic reverse relation belongs to the selected item's revisions.
					if ($field->field_type === 'relation_reverse' && !empty($field->use_item_id))
					{
						$reverseRelations[] = array($field, $posted_value);
						continue;
					}

					// Create field obj for DB insertion
					$obj = new stdClass();
					$obj->field_id 		= !empty($field->use_field_id) ? $field->use_field_id : $field->id;
					$obj->item_id 		= !empty($field->use_item_id) ? $field->use_item_id : $item->id;
					$obj->valueorder	= !empty($field->use_valueorder) ? $field->use_valueorder : $i;
					$obj->suborder    = 1;
					$obj->version			= (int)$last_version+1;
					$use_ingroup = $field->parameters->get('use_ingroup', 0);

					// Serialize the properties of the value, normally this is redudant, since the field must have had serialized the parameters of each value already
					if ( !empty($field->use_suborder) && is_array($posted_value) )
						$obj->value = null;
					else
						$obj->value = is_array($posted_value) ? serialize($posted_value) : $posted_value;
					//$obj->qindex01 = isset($qindex_values['qindex01']) ? $qindex_values['qindex01'] : NULL;
					//$obj->qindex02 = isset($qindex_values['qindex02']) ? $qindex_values['qindex02'] : NULL;
					//$obj->qindex03 = isset($qindex_values['qindex03']) ? $qindex_values['qindex03'] : NULL;

					// -- a. Add versioning values, but do not version the 'hits' or 'state' or 'voting' fields
					if ($record_versioned_data && $field->field_type!='hits' && $field->field_type!='state' && $field->field_type!='voting')
					{
						// Insert only if value non-empty
						if ( !empty($field->use_suborder) && is_array($posted_value) )
						{
							$obj->suborder = 1;

							foreach ($posted_value as $v)
							{
								$obj->value = $v;
								//echo "<pre>"; print_r($obj); echo "</pre>";
								if (! $mval_query) $this->_db->insertObject('#__flexicontent_items_versions', $obj);
								else $ver_query_vals[] = "("
									.$obj->field_id. "," .$obj->item_id. "," .$obj->valueorder. "," .$obj->suborder. "," .$obj->version. "," .$this->_db->Quote($obj->value)
								.")";
								$obj->suborder++;
							}
							unset($v);
						}

						// ISSET will also skip -null-, but valueorder will be incremented (e.g. we want this for fields in a field group)
						elseif (isset($obj->value) && strlen(trim($obj->value)))
						//else if ( isset($obj->value) && ($use_ingroup || strlen(trim($obj->value))) )
						{
							//echo "<pre>"; print_r($obj); echo "</pre>";
							if (! $mval_query) $this->_db->insertObject('#__flexicontent_items_versions', $obj);
							else $ver_query_vals[] = "("
								.$obj->field_id. "," .$obj->item_id. "," .$obj->valueorder. "," .$obj->suborder. "," .$obj->version. "," .$this->_db->Quote($obj->value)
								//. "," .$this->_db->Quote($obj->qindex01) . "," .$this->_db->Quote($obj->qindex02) . "," .$this->_db->Quote($obj->qindex03)
							.")";
						}
					}
					//echo $field->field_type." - ".$field->name." - ".strlen(trim($obj->value))." ".$field->iscore."<br/>";

					// -- b. If item is new OR version is approved, AND field is not core (aka stored in the content table or in special table), then add field value to field values table
					if(	( $isNew || $data['vstate']==2 ) && !$field->iscore )
					{
						// UNSET version it it used only verion data table, and insert only if value non-empty
						unset($obj->version);

						if (!empty($field->use_suborder) && is_array($posted_value))
						{
							$obj->suborder = 1;
							foreach ($posted_value as $v)
							{
								$obj->value = $v;

								if (!$mval_query)
								{
									$this->_db->insertObject('#__flexicontent_fields_item_relations', $obj);
									flexicontent_db::setValues_commonDataTypes($obj);
								}
								else
								{
									$rel_query_vals[] = "("
										.$obj->field_id. "," .$obj->item_id. "," .$obj->valueorder. "," .$obj->suborder. "," .$this->_db->Quote($obj->value)
									.")";
									$rel_update_objs[] = clone($obj);

									// The same value in the translations, their old one was deleted above
									if ($field->untranslatable) foreach ($assoc_item_ids as $t_item_id)
									{
										$t_obj = clone $obj;
										$t_obj->item_id = $t_item_id;
										$rel_query_vals[] = "("
											.$t_obj->field_id. "," .$t_obj->item_id. "," .$t_obj->valueorder. "," .$t_obj->suborder. "," .$this->_db->Quote($t_obj->value)
										.")";
										$rel_update_objs[] = $t_obj;
									}
								}

								$obj->suborder++;
							}
							unset($v);
						}

						// ISSET will also skip -null-, but valueorder will be incremented (e.g. we want this for fields in a field group)
						elseif (isset($obj->value) && strlen(trim($obj->value)))
						//else if ( isset($obj->value) && ($use_ingroup || strlen(trim($obj->value))) )
						{
							if (! $mval_query)
							{
								$this->_db->insertObject('#__flexicontent_fields_item_relations', $obj);
								flexicontent_db::setValues_commonDataTypes($obj);
							}
							else
							{
								$rel_query_vals[] = "("
									.$obj->field_id. "," .$obj->item_id. "," .$obj->valueorder. "," .$obj->suborder. "," .$this->_db->Quote($obj->value)
									//. "," .$this->_db->Quote($obj->qindex01) . "," .$this->_db->Quote($obj->qindex02) . "," .$this->_db->Quote($obj->qindex03)
								.")";
								$rel_update_objs[] = clone($obj);
							}

							// Save field value in all translating items, if current field is untranslatable
							// NOTE: item itself is not include in associated translations, no need to check for it and skip it
							if (count($assoc_item_ids) && $field->untranslatable)
							{
								foreach($assoc_item_ids as $t_item_id)
								{
									//echo "setting Untranslatable value for item_id: ".$t_item_id ." field_id: ".$field->id."<br/>";
									$obj->item_id = $t_item_id;
									if (! $mval_query)
									{
										$this->_db->insertObject('#__flexicontent_fields_item_relations', $obj);
										flexicontent_db::setValues_commonDataTypes($obj);
									}
									else
									{
										$rel_query_vals[] = "("
											.$obj->field_id. "," .$obj->item_id. "," .$obj->valueorder. "," .$obj->suborder. "," .$this->_db->Quote($obj->value)
											//. "," .$this->_db->Quote($obj->qindex01) . "," .$this->_db->Quote($obj->qindex02) . "," .$this->_db->Quote($obj->qindex03)
										.")";
										$rel_update_objs[] = clone($obj);
									}
								}
							}
						}
					}
					$i++;
				}
			}


			/**
			 * Insert values in item fields versioning table
			 */

			if (count($ver_query_vals))
			{
				$query = "INSERT INTO #__flexicontent_items_versions "
					." (field_id,item_id,valueorder,suborder,version,value"
					//.",qindex01,qindex02,qindex03"
					.") VALUES "
					."\n".implode(",\n", $ver_query_vals);

				$this->_db->setQuery($query)->execute();
			}

			// The version has the values of unpublished fields too, so that they are there if the field is published again
			if ($record_versioned_data)
			{
				$query = 'INSERT IGNORE INTO #__flexicontent_items_versions (field_id,item_id,valueorder,suborder,version,value)'
					. ' SELECT r.field_id, r.item_id, r.valueorder, r.suborder, ' . ((int) $last_version + 1) . ', r.value'
					. ' FROM #__flexicontent_fields_item_relations AS r'
					. ' JOIN #__flexicontent_fields AS f ON f.id = r.field_id AND f.published <> 1 AND f.iscore = 0'
					. ' WHERE r.item_id = ' . (int) $item->id;
				$this->_db->setQuery($query)->execute();
			}


			/**
			 * IF new version is approved, remove old version values from the field table.
			 * The new values are in the versioning table already: they are not lost if anything goes wrong from here on
			 */

			if ($data['vstate'] == 2)
			{
				// The values of unpublished fields are not in the form and are not stored again below, keep them
				$query = 'DELETE FROM #__flexicontent_fields_item_relations WHERE item_id = ' . (int) $item->id
					. ' AND field_id NOT IN (SELECT id FROM #__flexicontent_fields WHERE published <> 1)';
				$this->_db->setQuery($query)->execute();

				$untranslatable_fields = array();
				if ($fields) foreach($fields as $field)
				{
					if(	$field->iscore ) continue;
					if (count($assoc_item_ids) && $field->untranslatable)
					{
						// Delete field values in all translating items, if current field is untranslatable and current item version is approved
						// NOTE: item itself is not include in associated translations, no need to check for it and skip it
						if (! $mval_query)
						{
							$query = 'DELETE FROM #__flexicontent_fields_item_relations WHERE item_id IN ('.implode(',',$assoc_item_ids).') AND field_id='.$field->id;
							$this->_db->setQuery($query)->execute();
						}
						else
						{
							$untranslatable_fields[] = $field->id;
						}
					}
				}

				if (count($untranslatable_fields))
				{
					$query = 'DELETE FROM #__flexicontent_fields_item_relations WHERE item_id IN ('.implode(',',$assoc_item_ids).') AND field_id IN ('.implode(',',$untranslatable_fields) .')';
					$this->_db->setQuery($query)->execute();
				}
			}


			/**
			 * Insert values in item fields relation table
			 */

			if (count($rel_query_vals))
			{
				$query = "INSERT INTO #__flexicontent_fields_item_relations "
					." (field_id,item_id,valueorder,suborder,value"
					//.",qindex01,qindex02,qindex03"
					.") VALUES "
					."\n".implode(",\n", $rel_query_vals);

				$this->_db->setQuery($query)->execute();
			}

			// Update values of common data types
			if ($rel_update_objs) flexicontent_db::setValues_commonDataTypes($rel_update_objs);
			//echo "<pre>"; print_r($rel_update_objs); exit;

			// The translations have new values in these fields, their search indexes too
			if (!empty($untranslatable_fields))
			{
				$this->copySearchIndex((int) $item->id, $assoc_item_ids, $untranslatable_fields, array_keys($filterables));
			}


			/**
			 * Save other versioned item data into the field versioning table
			 */

			// a. Save a version of item properties that do not have a corresponding CORE Field
			if ( $record_versioned_data )
			{
				$obj = new stdClass();
				$obj->field_id 		= -2;  // ID of Fake Field used to contain item properties not having a corresponding CORE field
				$obj->item_id 		= $item->id;
				$obj->valueorder	= 1;
				$obj->suborder	  = 1;
				$obj->version			= (int)$last_version+1;

				$item_data = array();
				$iproperties = array('alias', 'catid', 'metadesc', 'metakey', 'metadata', 'attribs', 'urls', 'images');
				foreach ( $iproperties as $iproperty) $item_data[$iproperty] = $item->{$iproperty};

				$obj->value = serialize( $item_data );
				$this->_db->insertObject('#__flexicontent_items_versions', $obj);
			}

			// b. Finally save a version of the posted Falang translated data for J1.5, if such data are editted inside the item edit form
			/*if ( FLEXI_FISH && !empty($data['jfdata']) && $record_versioned_data )
			{
				$obj = new stdClass();
				$obj->field_id 		= -1;  // ID of Fake Field used to contain the Falang translated item data
				$obj->item_id 		= $item->id;
				$obj->valueorder	= 1;
				$obj->suborder    = 1;
				$obj->version			= (int)$last_version+1;

				$item_lang = substr($item->language ,0,2);
				$data['jfdata'][$item_lang]['title'] = $item->title;
				$data['jfdata'][$item_lang]['alias'] = $item->alias;
				$data['jfdata'][$item_lang]['text'] = $item->text;
				$data['jfdata'][$item_lang]['metadesc'] = $item->metadesc;
				$data['jfdata'][$item_lang]['metakey'] = $item->metakey;
				$obj->value = serialize($data['jfdata']);
				$this->_db->insertObject('#__flexicontent_items_versions', $obj);
			}*/
		}

		if (!empty($reverseRelations))
		{
			// On non-transactional tables compensate only for links inserted by this save.
			$inserted = array();
			try
			{
				foreach ($reverseRelations as [$relation, $value])
				{
					$this->appendReverseRelation($relation, $value, $use_versioning, $isNew || $data['vstate'] == 2, $inserted);
				}
			}
			catch (\RuntimeException $error)
			{
				foreach (array_reverse($inserted) as $undo)
				{
					$this->_db->setQuery($undo)->execute();
				}
				\Joomla\CMS\Log\Log::add($error->getMessage(), \Joomla\CMS\Log\Log::ERROR, 'com_flexicontent');
				$this->setError(\Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED'));
				return 'abort';
			}
		}

		// The pre-save field lookup may have cached an empty row set for a new item.
		// After-save plugins and notification templates must see the values just written.
		unset(self::$customFieldValues[$item->id]);

		if ( $print_logging_info ) @$fc_run_times['fields_value_saving'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		/**
		 * Trigger onAfterSaveField Event
		 */

		if ( $fields )
		{
			if ( $print_logging_info ) $start_microtime = microtime(true);
			foreach($fields as $field)
			{
				$field_type = $field->iscore ? 'core' : $field->field_type;
				$file_data  = isset($files[$field->name]) ? $files[$field->name] : null;  // Pass a copy field's FILE data
				$result = FLEXIUtilities::call_FC_Field_Func($field_type, 'onAfterSaveField', array( &$field, &$field->postdata, &$file_data, &$item ));
				// *** $result is ignored
			}
			if ( $print_logging_info ) @$fc_run_times['onAfterSaveField_event'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
		}

		return true;
	}


	/**
	 * Index the core fields of an item again, after the item was stored
	 *
	 * The index text of a core field (title, description with meta keywords, categories, tags, dates ...) is always
	 * read from the database, see FlexicontentFields::createIndexRecords(). saveFields() builds the search indexes
	 * before the item, its tags and its categories are stored, so the indexes of an existing item held the previous
	 * title and description until the next save, and those of a new item had no categories and no tags.
	 *
	 * The text of the other fields is used as saveFields() built it from the posted values.
	 *
	 * @param   object  $item  The stored item, with the fields that saveFields() has set
	 *
	 * @return  void
	 */
	protected function reindexCoreFields(&$item)
	{
		$db      = $this->_db;
		$item_id = (int) $item->id;

		$filterables = FlexicontentFields::getSearchFields('id', $indexer='advanced', null, null, $_load_params=false, 0, $search_type='filter');
		$searchindex = array();
		$basic_index = array();
		$queries     = array();

		foreach ($item->fields as $field)
		{
			if ($field->iscore)
			{
				// The handlers do not clear the text of a field that has no values any more, e.g. the last tag was removed
				if (isset($field->search) && is_array($field->search))
				{
					unset($field->search[$item_id]);
				}

				FLEXIUtilities::call_FC_Field_Func('core', 'onIndexAdvSearch', array( &$field, &$field->postdata, &$item ));
				FLEXIUtilities::call_FC_Field_Func('core', 'onIndexSearch', array( &$field, &$field->postdata, &$item ));

				// Replace the advanced index records of this field only
				$queries[] = 'DELETE FROM #__flexicontent_advsearch_index WHERE item_id = ' . $item_id . ' AND field_id = ' . (int) $field->id;

				if (isset($filterables[$field->id]))
				{
					$queries[] = 'DELETE FROM #__flexicontent_advsearch_index_field_' . (int) $field->id . ' WHERE item_id = ' . $item_id;
				}

				if (!empty($field->ai_query_vals))
				{
					$queries[] = 'INSERT INTO #__flexicontent_advsearch_index'
						. ' (field_id,item_id,extraid,search_index,value_id) VALUES '
						. implode(',', $field->ai_query_vals);

					if (isset($filterables[$field->id]))
					{
						$queries[] = 'INSERT INTO #__flexicontent_advsearch_index_field_' . (int) $field->id
							. ' (field_id,item_id,extraid,search_index,value_id) VALUES '
							. implode(',', $field->ai_query_vals);
					}
				}
			}

			if (isset($field->search[$item_id]) && strlen($field->search[$item_id]))
			{
				$searchindex[] = $field->search[$item_id];
				$basic_index[$item_id][$field->id] = $field->search[$item_id];
			}
		}

		flexicontent_db::replaceBasicSearchIndex(array($item_id), $basic_index);

		$search_prefix = $this->_cparams->get('add_search_prefix') ? 'vvv' : '';   // SEARCH WORD Prefix
		$item->search_index = implode(' | ', $searchindex);
		if ($search_prefix && $item->search_index) $item->search_index = preg_replace('/(\b[^\s,\.]+\b)/u', $search_prefix.'$0', trim($item->search_index));

		$queries[] = 'UPDATE #__flexicontent_items_ext SET search_index = ' . $db->Quote($item->search_index) . ' WHERE item_id = ' . $item_id;

		foreach ($queries as $query)
		{
			$db->setQuery($query)->execute();
		}
	}


	/**
	 * Method to apply a NEW CURRENT version when saving an APPROVED item version
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.0
	 */
	function applyCurrentVersion(&$item, &$data, $createonly=false, ?array $batch_excluded_ids = null, int $importId = 0)
	{
		$app     = \Joomla\CMS\Factory::getApplication();
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$cparams = $this->_cparams;
		$isNew   = !$item->id;

		$editjf_translations = $cparams->get('editjf_translations', 0);

		// ***
		// *** Check and store item in the db
		// ***

		// Make sure the data is valid
		if (!$item->check())
		{
			$this->setError($item->getError());
			return false;
		}

		// The inline form edits the source and translations separately, even on a translated page.
		$inlineFalang = FLEXI_FISH && $editjf_translations == 2;
		$sourceFields = $inlineFalang && $app->isClient('site') ? array_keys($data) : null;

		if (!$item->store(true, $importId, $sourceFields))
		{
			$this->setError($item->getError());
			return false;
		}

		// Set model properties
		$this->_id     = $item->id;
		$this->_record = & $item;
		$this->_typeid = $item->type_id;
		$this->getComponentTypeParams();


		// ***
		// *** Assign default workflow to new items
		// ***

		if (FLEXI_J40GE && $isNew)
		{
		  flexicontent_db::assign_default_WF($item->id, $item);
		}


		// ***
		// *** Update language Associations
		// ***

		$this->saveAssociations($item, $data);


		// ***
		// *** Save access information
		// ***

		// Rules for J1.6+ are handled in the JTABLE class of the item with overriden \Joomla\CMS\Table\Table functions: bind() and store()


		// ***
		// *** If creating only return ...
		// ***

		if ($createonly) return true;


		// ***
		// *** Save Falang data in the db
		// ***

		if ($inlineFalang && !empty($data['jfdata']) && is_array($data['jfdata']))
		{
			$this->_saveJFdata( $data['jfdata'], $item );
		}


		// ***
		// *** Delete old tag relations and store the new ones
		// ***

		if (isset($data['tags']))
		{
			echo empty($this->debug_tags) ? null : '<b>' . __FUNCTION__ . '()</b><blockquote> Replacing Tags with: ' . print_r($data['tags'], true) . '</blockquote>';
			$this->saveFcTagsAssignments($data['tags'], $item->id, $_replace = true);
			$this->saveJTagsAssignments($data['tags'], $item->id, $_checkACL = false);  // This user may save the item, e.g. as its author
		}


		// ***
		// *** Tags field is configured as "Non-translatable": the same tags are assigned to all language versions (associated items)
		// ***

		if (isset($data['tags']) && !$isNew && $this->useAssociations() && $this->isTagsFieldUntranslatable())
		{
			// Get (non-cached) associations, they may have been just changed
			$assocs = flexicontent_db::getLangAssocs(array((int) $item->id));
			$assoc_item_ids = isset($assocs[$item->id]) ? array_diff(array_keys($assocs[$item->id]), array((int) $item->id), $batch_excluded_ids ?? array()) : array();

			foreach ($assoc_item_ids as $assoc_item_id)
			{
				// Association membership does not grant permission to edit the target item
				if (!flexicontent_db::canEditAssocItem((int) $assoc_item_id, $user))
				{
					continue;
				}

				$this->saveFcTagsAssignments($data['tags'], (int) $assoc_item_id, $_replace = true);
				$this->saveJTagsAssignments($data['tags'], (int) $assoc_item_id, $_checkACL = false);
			}
		}


		// ***
		// *** Delete only category relations which are not part of the categories array anymore to avoid loosing ordering
		// ***

		$cats = & $data['categories'];
		$query 	= 'DELETE FROM #__flexicontent_cats_item_relations'
			. ' WHERE itemid = ' . (int) $item->id
			. ($cats ? ' AND catid NOT IN (' . implode(', ', $cats) . ')' : '')
			;
		$this->_db->setQuery($query)->execute();

		// Get an array of the item's used categories (already assigned in DB)
		$query 	= 'SELECT catid'
			. ' FROM #__flexicontent_cats_item_relations'
			. ' WHERE itemid = ' . (int) $item->id
			;
		$non_altered_cats = $this->_db->setQuery($query)->loadColumn();

		// Insert only the new records
		$cat_vals = array();
		foreach($cats as $catid)
		{
			if (!in_array($catid, $non_altered_cats))
			{
				$cat_vals[] = '(' . (int) $catid . ',' . (int) $item->id . ')';
			}
		}

		if ( !empty($cat_vals) )
		{
			$query 	= 'INSERT INTO #__flexicontent_cats_item_relations'
				. ' (catid, itemid)'
				. ' VALUES ' . implode(',', $cat_vals)
				;
			$this->_db->setQuery($query)->execute();
		}

		// ***
		// *** Categories field is configured as "Non-translatable": same categories are assigned to all language versions
		// ***

		if (!$isNew && $this->useAssociations() && flexicontent_db::isCategoriesFieldUntranslatable())
		{
			$allowed_cats = FlexicontentHelperPerm::getAllowedCats($user, array('core.create'));
			flexicontent_db::propagateCategoriesToAssocs((int) $item->id, $allowed_cats, $batch_excluded_ids ?? array());
		}

		return true;
	}


	/**
	 * Keep existing form keys for unique short codes. Use the full tag for regional variants.
	 */
	private function getFalangLanguages()
	{
		$languages = FLEXIUtilities::getlanguageslist();
		$counts = array_count_values(array_column($languages, 'shortcode'));

		foreach ($languages as $id => $language)
		{
			// The utility caches language objects shared with other views and fields.
			$languages[$id] = clone $language;
			if ($counts[$language->shortcode] > 1)
			{
				$languages[$id]->shortcode = $language->code;
				$languages[$id]->name = explode(' ', trim($language->name))[0] . ' [' . $language->code . ']';
			}
		}

		return $languages;
	}


	/**
	 * Method to save Falang item translation data
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.0
	 */
	function _saveJFdata( & $jfdata_arr, & $item)
	{
		// The item table already stored the source article, including nullable publication dates.
		// Only write translations here, using Joomla's configured database driver.
		$db = $this->_db;
		$nn_content_tbl = 'falang_content';

		$modified = $item->modified ? $item->modified : $item->created;
		$modified_by = $item->modified_by ? $item->modified_by : $item->created_by;

		// Get active languages
		$langs = new stdClass();
		foreach ($this->getFalangLanguages() as $language)
		{
			$langs->{$language->shortcode} = $language;
		}

		$aliasLanguages = null;
		foreach($jfdata_arr as $shortcode => $jfdata)
		{
			if (!isset($langs->$shortcode) || !is_array($jfdata))
			{
				continue;
			}

			// Reconstruct (main)text field if it has splitted up e.g. to seperate editors per tab
			if (!empty($jfdata['text']) && is_array($jfdata['text']))
			{
				// Force a readmore at the end of text[0] (=before TABs text) ... so that the before TABs text acts as introtext
				$jfdata['text'][0] .= (preg_match('#<hr\s+id=("|\')system-readmore("|\')\s*\/*>#i', $jfdata['text'][0]) == 0) ? ("\n".'<hr id="system-readmore" />') : "" ;
				$jfdata['text'] = implode('', $jfdata['text']);
			}
			if (isset($jfdata['text']))
			{
				$jfdata['text'] = (string) $jfdata['text'];
				$this->splitText($jfdata);
			}

			if (isset($jfdata['title']))
			{
				$jfdata['title'] = trim($jfdata['title']);
			}
			// A hidden alias is not posted. Generate it only if this language has no saved alias.
			if (!array_key_exists('alias', $jfdata) && ($jfdata['title'] ?? '') !== '')
			{
				if ($aliasLanguages === null)
				{
					$query = $db->getQuery(true)
						->select('language_id')
						->from('#__falang_content')
						->where('reference_table = ' . $db->quote($this->records_dbtbl))
						->where('reference_id = ' . (int) $item->id)
						->where('reference_field = ' . $db->quote('alias'));
					$aliasLanguages = array_flip($db->setQuery($query)->loadColumn());
				}

				if (!isset($aliasLanguages[$langs->$shortcode->id]))
				{
					$jfdata['alias'] = '';
				}
			}

			if (isset($jfdata['alias']) && (trim($jfdata['alias']) !== '' || ($jfdata['title'] ?? '') !== ''))
			{
				$jfdata['lang_code'] = $langs->$shortcode->code;
				$jfdata['alias'] = $this->getSafeUniqueAlias($item, $jfdata);
			}

			// Empty values clear a translation. Leave hidden fields and other FaLang data alone.
			$translated_fields = array_intersect(['title', 'alias', 'introtext', 'fulltext', 'metadesc', 'metakey'], array_keys($jfdata));
			if (!$translated_fields)
			{
				continue;
			}

			$query = 'DELETE FROM  #__' . $nn_content_tbl
				. ' WHERE language_id = ' . (int) $langs->$shortcode->id
				. '  AND reference_table = ' . $db->Quote($this->records_dbtbl)
				. '  AND reference_id = ' . (int) $item->id
				. ' AND reference_field IN (' . implode(',', $db->quote($translated_fields)) . ')';
			$db->setQuery($query)->execute();

			// FaLang falls back to the source per column. A translated body owns both halves,
			// including an empty half when its Read More break differs from the original.
			$hasBody = isset($jfdata['text']) && ($jfdata['introtext'] !== '' || $jfdata['fulltext'] !== '');

			foreach ($translated_fields as $fieldname)
			{
				$bodyField = $fieldname === 'introtext' || $fieldname === 'fulltext';
				if (!is_string($jfdata[$fieldname]) || ($jfdata[$fieldname] === '' && !($bodyField && $hasBody)))
				{
					continue;
				}
				$query = 'INSERT INTO #__' . $nn_content_tbl
					. ' (language_id, reference_id, reference_table, reference_field, value, original_value, original_text, modified, modified_by, published) '
					. ' VALUES ( '
						. (int) $langs->$shortcode->id . ', '
						. (int) $item->id . ', '
						. $db->Quote($this->records_dbtbl) . ', '
						. $db->Quote($fieldname) . ', '
						. $db->Quote($jfdata[$fieldname]) . ', '
						. $db->Quote(md5($item->$fieldname)) . ', '
						. $db->Quote($item->$fieldname) . ', '
						. $db->Quote($modified) . ', '
						. $db->Quote($modified_by) . ', '
						. '1)';
				$db->setQuery($query)->execute();
			}
		}

		return true;
	}


	/**
	 * Method to load content article parameters
	 *
	 * @access	private
	 * @return	void
	 * @since	1.5
	 */
	function _loadItemParams($force=false)
	{
		if (!$force && !empty($this->_record->parameters)) return;

		$app = \Joomla\CMS\Factory::getApplication();

		// Web Services work with the back-end models and have no menu (asking Joomla for it is an error there)
		$isApi = $app->isClient('api');
		$menu  = $isApi ? null : $app->getMenu()->getActive();  // Retrieve currently active menu item (NOTE: this applies when Itemid variable or menu item alias exists in the URL)
		$isnew = !$this->_id;


		/**
		 * Retrieve RELATED parameters that will be merged into item's parameters
		 */

		// Retrieve COMPONENT parameters
		$compParams = \Joomla\CMS\Component\ComponentHelper::getComponent('com_flexicontent')->params;

		// Retrieve parameters of current category (NOTE: this applies when cid variable exists in the URL)
		$catParams = '';
		if ($this->_cid)
		{
			$query = 'SELECT c.title, c.params FROM #__categories AS c WHERE c.id = ' . (int) $this->_cid;
			$this->_db->setQuery($query);
			$catData = $this->_db->loadObject();
			// The cid of the URL may name a category that does not exist (e.g. task=items.edit&cid=<item id>)
			if ($catData)
			{
				$catParams = $catData->params;
				$this->_record->category_title = $catData->title;
			}
		}
		$catParams = $this->_new_JRegistry($catParams);

		// Retrieve/Create item's Content Type parameters
		$typeParams = $this->getTypeparams();
		$typeParams = $this->_new_JRegistry($typeParams);

		// Create item parameters
		if ( !is_object($this->_record->attribs) )
		{
			try
			{
				$itemParams = new \Joomla\Registry\Registry($this->_record->attribs);
			}
			catch (Exception $e)
			{
				$itemParams = flexicontent_db::check_fix_JSON_column('attribs', 'content', 'id', $this->_record->id, $this->_record->attribs);
			}
		}
		else
		{
			$itemParams = $this->_record->attribs;
		}

		/**
		 * Bug fix for bad parameter merge code in item model for parameters not present in the form
		 */
		$itemParams = $this->_new_JRegistry($itemParams);

		// Retrieve Layout's parameters, also deciding the layout
		if ($app->isClient('administrator') || $isApi || !empty($this->isForm))
		{
			$ilayout = $itemParams->get('ilayout', $typeParams->get('ilayout', 'grid'));
			$this->setItemLayout($ilayout);
		}
		else
		{
			$this->decideLayout($compParams, $typeParams, $itemParams, $catParams);
		}

		$layoutParams = $this->getLayoutparams();
		$layoutParams = $this->_new_JRegistry($layoutParams);  //print_r($layoutParams);


		/**
		 * Start merging of parameters, OVERRIDE ORDER: layout(template-manager)/component/category/type/item/menu/access
		 */

		// a0. Merge Layout parameters into the page configuration
		$params = new \Joomla\Registry\Registry();
		$params->merge($layoutParams);

		// a1. Start with empty registry, then merge COMPONENT parameters
		$params->merge($compParams);

		// b. Merge parameters from current category, but prevent some settings from propagating ... to the item, that are meant for
		//    category view only, these are legacy settings that were removed from category.xml, but may exist in saved configurations
		
		// Do not merge ALL category parameters !! into item, as they are 99% irrelevant
		if (0)
		{
			$catParams->set('show_title', '');
			$catParams->set('show_editbutton', '');
			$params->merge($catParams);
		}
		else
		{
			if (strlen($catParams->get('automatic_pathways', ''))) $params->set('automatic_pathways', $catParams->get('automatic_pathways'));
			if (strlen($catParams->get('add_canonical', ''))) $params->set('add_canonical', $catParams->get('add_canonical'));
			if (strlen($catParams->get('microdata_itemtype_cat', ''))) $params->set('microdata_itemtype', $catParams->get('microdata_itemtype_cat'));
			if (strlen($catParams->get('comments', ''))) $params->set('comments', $catParams->get('comments'));
		}

		// c. Merge TYPE parameters into the page configuration
		$params->merge($typeParams);

		// d. Merge ITEM parameters into the page configuration
		$params->merge($itemParams);

		// e. Merge ACCESS permissions into the page configuration
		$accessperms = $this->getItemAccess();
		$params->merge($accessperms);

		// d. Merge the active menu parameters, verify menu item points to current FLEXIcontent object
		if ( $menu && !empty($this->mergeMenuParams) )
		{
			if (!empty($this->isForm))
			{
				$this->menu_matches = false;
				$view_ok = 'item' == @$menu->query['view'] || 'article' == @$menu->query['view'];
				$this->menu_matches = $view_ok;
			}
			else
			{
				$view_ok = 'item' == @$menu->query['view'] || 'article' == @$menu->query['view'];
				$cid_ok  = $app->input->get('cid', 0, 'INT') == (int) @$menu->query['cid'];
				$id_ok   = $app->input->get('id', 0, 'INT')  == (int) @$menu->query['id'];
				$this->menu_matches = $view_ok /*&& $cid_ok*/ && $id_ok;
			}
		}

		// Active menu did not match to current item
		else
		{
			$this->menu_matches = false;
		}

		// MENU ITEM matched, merge parameters and use its page heading (but use menu title if the former is not set)
		if ( $this->menu_matches )
		{
			$params->merge($menu->getParams());
			$default_heading = $menu->title;

			// Cross set (show_) page_heading / page_title for compatibility of J2.5+ with J1.5 template (and for J1.5 with J2.5 template)
			$params->def('page_heading', $params->get('page_title',   $default_heading));
			$params->def('page_title',   $params->get('page_heading', $default_heading));
		  $params->def('show_page_heading', $params->get('show_page_title',   0));
		  $params->def('show_page_title',   $params->get('show_page_heading', 0));
		}

		// MENU ITEM did not match, clear page title (=browser window title) and page heading so that they are calculated below
		else
		{
			// Clear some menu parameters
			//$params->set('pageclass_sfx',	'');  // CSS class SUFFIX is behavior, so do not clear it ?

			// Calculate default page heading (=called page title in J1.5), which in turn will be document title below !! ...
			$default_heading = empty($this->isForm) ? $this->_record->title :
				(!$isnew ? \Joomla\CMS\Language\Text::_( 'FLEXI_EDIT' ) : \Joomla\CMS\Language\Text::_( 'FLEXI_NEW' ));

			// Decide to show page heading (=J1.5 page title), there is no need for this in item view
			$show_default_heading = 0;

			// Set both (show_) page_heading / page_title for compatibility of J2.5+ with J1.5 template (and for J1.5 with J2.5 template)
			$params->set('page_title',   $default_heading);
			$params->set('page_heading', $default_heading);
		  $params->set('show_page_heading', $show_default_heading);
			$params->set('show_page_title',   $show_default_heading);
		}

		// Prevent showing the page heading if (a) IT IS same as item title and (b) item title is already configured to be shown
		if ( $params->get('show_title', 1) ) {
			if ($params->get('page_heading') == $this->_record->title) $params->set('show_page_heading', 0);
			if ($params->get('page_title')   == $this->_record->title) $params->set('show_page_title',   0);
		}

		// Also convert metadata property string to registry object
		try
		{
			$this->_record->metadata = new \Joomla\Registry\Registry($this->_record->metadata);
		}
		catch (Exception $e)
		{
			$this->_record->metadata = flexicontent_db::check_fix_JSON_column('metadata', 'content', 'id', $this->_record->id);
		}

		// Manually apply metadata from type parameters ... currently only 'robots' makes sense to exist per type
		if ( !$this->_record->metadata->get('robots') )   !$this->_record->metadata->set('robots', $typeParams->get('robots'));


		/**
		 * Finally set 'parameters' property of the item
		 */
		$this->_record->parameters = $params;
	}


	/**
	 * Method to fetch used tags IDs as an array when performing an edit action
	 *
	 * @param int id
	 * @return array
	 * @since 1.0
	 */
	function getUsedtagsIds($item_id=0)
	{
		// Allow retrieval of tags of any item
		$item_id = $item_id ? $item_id : $this->_id;

		// *** NOTE: this->_record->tags may already contain a VERSIONED array of values !!!
		if( $this->_id == $item_id && !empty($this->_record->tags) ) {
			// Return existing tags of current item
			return $this->_record->tags;
		}
		else if ($item_id) {
			// Not current item, or current item's tags are not set
			$query = "SELECT tid FROM #__flexicontent_tags_item_relations WHERE itemid ='".$item_id."'";
			$this->_db->setQuery($query);
			$tags = $this->_db->loadColumn();
			if ($this->_id == $item_id) {
				// Retrieved tags of current item, set them
				$this->_record->tags = $tags;
			}
			$tags = array_reverse($tags);
			return $tags;
		} else {
			return array();
		}
	}


	/**
	 * Method to get the list of the used tags
	 *
	 * @param 	array
	 * @return 	array
	 * @since 	3.0.15
	 */
	function getTagsByIds($tagIds, $indexed = true)
	{
		if (empty($tagIds))
		{
			return array();
		}

		$lang_code = !empty($this->_record->language) ? $this->_record->language : \Joomla\CMS\Factory::getApplication()->getLanguage()->getTag();

		$query = $this->_db->getQuery(true)
			->select('la.*')
			->from('#__languages AS la')
			->where('la.lang_code = ' . $this->_db->quote($lang_code))
			;
		$lang = $this->_db->setQuery($query)->loadObject();

		$query 	= 'SELECT t.*, t.id as tid,'
			. (!FLEXI_FALANG || !$lang ? ' "" AS translated_text' : ' fa.value AS translated_text')
			. ' FROM #__flexicontent_tags as t '
			. (!FLEXI_FALANG || !$lang ? '' : ' LEFT JOIN #__falang_content AS fa ON fa.reference_table = "tags" AND fa.reference_field = "title" AND fa.reference_id = t.jtag_id'
				. ' AND fa.language_id = ' . (int) $lang->lang_id)
			. ' WHERE t.id IN (\'' . implode("','", $tagIds).'\')'
			. ' ORDER BY name ASC'
			;
		$tagsData = $this->_db->setQuery($query)->loadObjectList('tid');

		if ($indexed) return $tagsData;

		$tags = array();
		foreach($tagIds as $tid)
		{
			if ( !empty($tagsData[$tid]) )
			{
				$tags[] = $tagsData[$tid];
			}
		}

		return $tags;
	}


	/**
	 * Method to get the list of the used tags
	 *
	 * @param 	array
	 * @return 	array
	 * @since 	1.5.2
	 */
	function getUsedtagsData($tagIds, $indexed = false)
	{
		return $this->getTagsByIds($tagIds, $indexed);
	}


	/**
	 * Method to get a list of all available tags Data
	 *
	 * @param 	array
	 * @return 	array
	 * @since 	1.5.2
	 */
	function getAlltags()
	{
		$query = 'SELECT * FROM #__flexicontent_tags ORDER BY name';
		$tags = $this->_db->setQuery($query)->loadObjectList();

		return $tags;
	}


	/**
	 * Method to restore an old version
	 *
	 * The task items.restore no longer calls this method: it opens the item form with the version loaded, and the
	 * save of the form restores it. This method replaces the custom field values only. It does not restore the core
	 * fields (title, text, categories, tags), it does not update the search indexes, and it sets the version of the
	 * article back to the restored number. It is kept, with its checks, for code that calls it directly.
	 *
	 * @param int id
	 * @param int version
	 * @return int
	 * @since 1.5
	 */
	function restore($version, $id)
	{
		$id = (int) $id;
		$version = (int) $version;
		$db = $this->_db;
		$db->transactionStart();
		$previousValues = null;

		try
		{
			// Serialize changes to this article and verify the snapshot before replacing live values.
			$article = $db->setQuery('SELECT a.id, a.created_by, a.state, a.catid, e.type_id FROM #__content AS a'
				. ' LEFT JOIN #__flexicontent_items_ext AS e ON e.item_id = a.id WHERE a.id = ' . $id . ' FOR UPDATE')->loadObject();
			$records = $db->setQuery('SELECT iv.field_id, iv.item_id, iv.value, iv.valueorder, iv.suborder, f.iscore, f.valueseditable'
				. ' FROM #__flexicontent_items_versions AS iv'
				. ' JOIN #__flexicontent_fields AS f ON f.id = iv.field_id'
				. ' WHERE iv.item_id = ' . $id . ' AND iv.version = ' . $version)->loadObjectList();

			if (!$article || !$records)
			{
				$db->transactionRollback();
				return false;
			}

			$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
			if (!$this->canEdit($article, $user) || (!in_array((int) $article->state, [-3, -4], true)
				&& !$this->canEditState($article, $user) && !$user->authorise('flexicontent.autoapprovechanges', 'com_flexicontent')))
			{
				throw new \Joomla\CMS\Access\Exception\NotAllowed(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
			}
			// Fields hidden in the back-end form keep their stored values, as a back-end save keeps them; like protected fields they are not deleted or reinserted
			$hidden = $this->getBackendHiddenRestoreFields($id, $records);
			$protected = $hidden + $this->getProtectedRestoreFields($id, $records, $user, $hidden);

			// Legacy installations can still have a nontransactional field table.
			// Keep the current values while the article lock is held so a failed write is recoverable there too.
			$tableName = $db->replacePrefix('#__flexicontent_fields_item_relations');
			$engine = $db->setQuery('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '
				. $db->quote($tableName))->loadResult();
			if (strcasecmp((string) $engine, 'InnoDB') !== 0)
			{
				$previousValues = $db->setQuery('SELECT * FROM #__flexicontent_fields_item_relations WHERE item_id = ' . $id)->loadObjectList();
			}

			$db->setQuery('DELETE FROM #__flexicontent_fields_item_relations WHERE item_id = ' . $id
				. ($protected ? ' AND field_id NOT IN (' . implode(',', array_keys($protected)) . ')' : ''))->execute();
			foreach ($records as $record)
			{
				if (!(int) $record->iscore && !isset($protected[$record->field_id]))
				{
					unset($record->iscore, $record->valueseditable);
					$db->insertObject('#__flexicontent_fields_item_relations', $record);
					flexicontent_db::setValues_commonDataTypes($record);
				}
			}
			$db->setQuery('UPDATE #__content SET version = ' . $version . ' WHERE id = ' . $id)->execute();
			$db->transactionCommit();
			return true;
		}
		catch (\Throwable $e)
		{
			try
			{
				if ($previousValues !== null)
				{
					$db->setQuery('DELETE FROM #__flexicontent_fields_item_relations WHERE item_id = ' . $id)->execute();
					foreach ($previousValues as $row)
					{
						// The optional image usage columns are computed by the database and cannot be written
						unset($row->fc_img_originalname, $row->fc_img_existingname);
						$db->insertObject('#__flexicontent_fields_item_relations', $row);
					}
				}
			}
			finally
			{
				$db->transactionRollback();
			}
			throw $e;
		}
	}


	/**
	 * Fields that a save of the back-end item form keeps unchanged because the form hides them (see saveFields()):
	 * form hidden in the back-end (2) or everywhere (3), or the backend_hidden option of the field.
	 */
	private function getBackendHiddenRestoreFields($id, $records)
	{
		$snapshotIds = array_unique(array_map('intval', array_column($records, 'field_id'))) ?: [0];
		$fields = $this->_db->setQuery('SELECT f.id, f.formhidden, f.attribs FROM #__flexicontent_fields AS f WHERE f.iscore = 0'
			. ' AND (f.id IN (' . implode(',', $snapshotIds) . ')'
			. ' OR f.id IN (SELECT r.field_id FROM #__flexicontent_fields_item_relations AS r WHERE r.item_id = ' . (int) $id . '))')->loadObjectList();
		$hidden = [];
		foreach ($fields as $field)
		{
			$parameters = new \Joomla\Registry\Registry($field->attribs);
			if (in_array((int) $field->formhidden, [2, 3], true) || $parameters->get('backend_hidden'))
				$hidden[(int) $field->id] = true;
		}
		return $hidden;
	}


	/** Refuse a partial restore when a restricted field would change, including removal of a live-only value. Fields in $kept are not restored, so they cannot change. */
	private function getProtectedRestoreFields($id, $records, $user, array $kept = [])
	{
		$live = $this->_db->setQuery('SELECT r.field_id, r.valueorder, r.suborder, r.value FROM #__flexicontent_fields_item_relations AS r'
			. ' JOIN #__flexicontent_fields AS f ON f.id = r.field_id WHERE f.iscore = 0 AND f.valueseditable <> 0'
			. ' AND r.item_id = ' . (int) $id)->loadObjectList();
		$current = $snapshot = $protected = [];
		foreach ($live as $row)
		{
			$current[$row->field_id][$row->valueorder . ':' . $row->suborder] = $row->value;
		}
		foreach ($records as $row)
		{
			if (!$row->iscore && $row->valueseditable)
				$snapshot[$row->field_id][$row->valueorder . ':' . $row->suborder] = $row->value;
		}
		foreach (array_keys($current + $snapshot) as $fieldId)
		{
			if (isset($kept[$fieldId]) || $user->authorise('flexicontent.editfieldvalues', 'com_flexicontent.field.' . $fieldId)) continue;
			$before = $current[$fieldId] ?? [];
			$after = $snapshot[$fieldId] ?? [];
			ksort($before);
			ksort($after);
			if ($before !== $after)
				throw new \Joomla\CMS\Access\Exception\NotAllowed(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
			$protected[(int) $fieldId] = true;
		}
		return $protected;
	}

	/**
	 * Method to fetch tags according to a given mask
	 *
	 * @return  An array of tag data objects
	 *
	 * @since 1.5
	 */
	function gettags($mask="", $limit = 100)
	{
		$query = $this->_db->getQuery(true)
			->select('*')
			->from('#__flexicontent_tags')
			->where('published = 1')
			->order($this->_db->quoteName('name'))
			->setLimit((int) $limit, $offset = 0);

		if ($mask)
		{
			$escaped_mask = $this->_db->escape($mask, true);
			$quoted_escaped_mask = $this->_db->Quote('%' . $escaped_mask . '%', false);

			$query->where($this->_db->quoteName('name') . ' LIKE ' . $quoted_escaped_mask);
		}

		$tags = $this->_db->setQuery($query)->loadObjectList();

		return $tags;
	}


	/**
	 * Method to reset hits
	 *
	 * @param int id
	 * @return int
	 * @since 1.0
	 */
	function resetHits($id = 0)
	{
		$id = (int) ($id ?: $this->_id);

		if (!$id)
		{
			return;
		}

		$row = $this->getTable();
		$row->load($id);
		$row->hits = 0;
		$row->store();

		return $row->id;
	}


	/**
	 * Method to reset votes
	 *
	 * @param int id
	 * @return int
	 * @since 1.0
	 */
	function resetVotes($id = 0)
	{
		$id = (int) ($id ?: $this->_id);

		if (!$id)
		{
			return;
		}

		// Delete main vote type
		$query = 'DELETE FROM #__content_rating WHERE content_id = ' . (int) $id;
		$this->_db->setQuery($query)->execute();

		// Delete extra vote types
		$query = 'DELETE FROM #__flexicontent_items_extravote WHERE content_id = ' . (int) $id;
		$this->_db->setQuery($query)->execute();
	}


	/**
	 * Method to get votes
	 *
	 * @param int id
	 * @return object
	 * @since 1.0
	 */
	public function getVotes($cids = null)
	{
		if ($cids && !is_array($cids))
		{
			$cids = array($cids);
		}

		elseif (!$cids && $this->_id)
		{
			$cids = array($this->_id);
		}

		$cids = ArrayHelper::toInteger($cids);

		if (!$cids)
		{
			return array();
		}

		// No item of the site has votes, or the voting field is unpublished: do not run the 2 queries below
		$has_votes = FlexicontentFields::_hasItemData('votes');
		$has_extra = FlexicontentFields::_hasItemData('extravotes');

		if (!$has_votes && !$has_extra)
		{
			return array();
		}

		$votes = array();
		if ($has_votes)
		{
			$query = $this->_db->getQuery(true)
				->select('*')
				->from('#__content_rating')
				->where('content_id IN (' . implode(', ', $cids) . ')');

			$votes = $this->_db->setQuery($query)->loadObjectList('content_id');
		}

		$extra_votes = array();
		if ($has_extra)
		{
			$query = $this->_db->getQuery(true)
				->select('*, field_id as extra_id')
				->from('#__flexicontent_items_extravote')
				->where('content_id IN (' . implode(', ', $cids) . ')');

			$extra_votes = $this->_db->setQuery($query)->loadObjectList();
		}

		// Assign each item 's extra votes to the item's votes as member variable "extra"
		foreach ($extra_votes as $extra_vote)
		{
			if (!isset($votes[$extra_vote->content_id]))
			{
				$votes[$extra_vote->content_id] = new stdClass;
			}
			if (!isset($votes[$extra_vote->content_id]->extra))
			{
				$votes[$extra_vote->content_id]->extra = array();
			}
			$votes[$extra_vote->content_id]->extra[$extra_vote->extra_id] = $extra_vote;
		}

		// Compatibility for legacy calling of the method
		if (isset($votes[$this->_id]))
		{
			$votes[0] = $votes[$this->_id];
		}

		return $votes;
	}


	public function getRatingDisplay($id = 0)
	{
		$id = (int) ($id ?: $this->_id);

		$votes = $this->getVotes($id);

		// Item may have no row in #__content_rating (no votes yet), or only extra votes
		$rating_count = isset($votes[$id]->rating_count) ? (int) $votes[$id]->rating_count : 0;

		if ($rating_count > 0)
		{
			$rating_resolution = $this->getVotingResolution($id);
			$rating_sum = (int) $votes[$id]->rating_sum;

			$score = $rating_sum / $rating_count * (100 / $rating_resolution);
			$score = round($score, 2);
			$vote  = $rating_count . ' ' . \Joomla\CMS\Language\Text::_($rating_count > 1 ? 'FLEXI_VOTES' : 'FLEXI_VOTE');
			return $score . '% | ' . $vote;
		}

		return \Joomla\CMS\Language\Text::_('FLEXI_NOT_RATED_YET');
	}


	function getVotingResolution($id = 0)
	{
		static $rating_resolution = array();
		$id = (int) ($id ?: $this->_id);
		if (isset($rating_resolution[$id])) return $rating_resolution[$id];

		$this->_db->setQuery('SELECT * FROM #__flexicontent_fields WHERE field_type="voting"');
		$field = $this->_db->loadObject();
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
		$item->load( $id );
		FlexicontentFields::loadFieldConfig($field, $item);

		$_rating_resolution = (int)$field->parameters->get('rating_resolution', 5);
		$_rating_resolution = $_rating_resolution >= 5   ?  $_rating_resolution  :  5;
		$_rating_resolution = $_rating_resolution <= 100 ?  $_rating_resolution  :  100;
		$rating_resolution[$id] = $_rating_resolution;

		return $rating_resolution[$id];
	}


	/**
	 * Method to get hits
	 *
	 * @param int id
	 * @return int
	 * @since 1.0
	 */
	function gethits($id = 0)
	{
		$id = (int) ($id ?: $this->_id);

		$this->_db->setQuery('SELECT hits FROM #__content WHERE id = ' . (int) $id);
		return $this->_db->loadResult();
	}



	/**
	 * Method to get subscriber count
	 *
	 * @TODO add the notification as an option with a checkbox in the favourites screen
	 * @return object
	 * @since 1.5
	 */
	function getSubscribersCount($id = 0)
	{
		static $subscribers = array();
		$id = (int) ($id ?: $this->_id);
		if ( isset($subscribers[$id]) ) return $subscribers[$id];

		$query	= 'SELECT COUNT(*)'
				.' FROM #__flexicontent_favourites AS f'
				.' LEFT JOIN #__users AS u'
				.' ON u.id = f.userid'
				.' WHERE f.itemid = ' . (int) $id . ' AND f.type = 0'
				.'  AND u.block=0 ' //.' AND f.notify = 1'
				;
		$this->_db->setQuery($query);
		$subscribers[$id] = $this->_db->loadResult();
		return $subscribers[$id];
	}


	/**
	 * Find the item type for a given or for current item ID, ... verifying that the type exists ...
	 *
	 * @return array
	 * @since 1.5
	 */
	function getItemType()
	{
		static $itemTypes = array();
		static $knownTypes = null;

		if ($knownTypes === null)
		{
			$query = 'SELECT id, name FROM #__flexicontent_types';
			$knownTypes = $this->_db->setQuery($query)->loadObjectList('id');
		}
		$knownTypes[0] = (object) array('id' => 0, 'name'=> null);

		// New item, just verify item type exists
		if ( !$this->_id )
		{
			return isset($knownTypes[$this->_typeid])
				? $knownTypes[$this->_typeid]
				: (object) array('id' => 0, 'name'=> null);
		}

		// Existing item, return its type if already known
		elseif (isset($itemTypes[$this->_id]))
		{
			return $itemTypes[$this->_id];
		}

		// Existing item, get its type
		$query = 'SELECT ie.type_id'
			. ' FROM #__flexicontent_items_ext as ie'
			. ' JOIN #__flexicontent_types as t ON ie.type_id=t.id'
			. ' WHERE ie.item_id = ' . (int) $this->_id;
		$typeID = (int) $this->_db->setQuery($query)->loadResult();

		// Use configured type if existing item has no type
		if (!$typeID)
		{
			return isset($knownTypes[$this->_typeid])
				? $knownTypes[$this->_typeid]
				: $knownTypes[0];
		}

		$itemTypes[$this->_id] = isset($knownTypes[$typeID])
			? $knownTypes[$typeID]
			: $knownTypes[0];

		return $itemTypes[$this->_id];
	}


	/**
	 * Method to get used categories when performing an edit action
	 *
	 * @return array
	 * @since 1.0
	 */
	function getCatsselected($item_id = 0)
	{
		// Allow retrieval of categories of any item
		$item_id = (int) ($item_id ?: $this->_id);

		// Return existing categories of current item
		// NOTE: 'categories' property may already contain a VERSIONED array of values
		if( $this->_id == $item_id && !empty($this->_record->categories) )
		{
			return $this->_record->categories;
		}

		// Not current item, or current item's categories are not set
		else if ($item_id)
		{
			$query = 'SELECT tid FROM #__flexicontent_cats_item_relations WHERE itemid = ' . (int) $item_id;
			$categories = $this->_db->setQuery($query)->loadColumn();

			if ($this->_id == $item_id)
			{
				// Retrieved categories of current item, set them
				$this->_record->categories = $categories;

				// Also set 'cats' which is alias of categories (possibly used by CORE plugin for displaying in frontend)
				$this->_record->cats = & $this->_record->categories;
			}

			return $categories;
		}

		// Zero item_id return empty array
		else
		{
			return array();
		}
	}


	/**
	 * Method to get the type parameters of an item
	 *
	 * @return string
	 * @since 1.5
	 */
	function getTypeparams($forced_typeid = 0)
	{
		$typeid = $forced_typeid ?: $this->_typeid;
		$typeid = $forced_typeid === NULL ? 0 : $typeid;

		return flexicontent_db::getTypeAttribs(false, $typeid, 0);
	}


	/**
	 * Method to get the layout parameters of an item
	 *
	 * @return string
	 * @since 3.0
	 */
	function getLayoutparams($force = false)
	{
		return $this->_ilayout ? flexicontent_tmpl::getLayoutparams('items', $this->_ilayout, '', $force) : '';
	}


	/**
	 * Method to get types list
	 *
	 * @return array
	 * @since 1.5
	 */
	function getTypeslist ( $type_ids=false, $check_perms = false, $published=true )
	{
		return flexicontent_html::getTypesList( $type_ids, $check_perms, $published);
	}


	/**
	 * Method to retrieve the value of a core field for a specified item version
	 *
	 * @return array
	 * @since 1.5
	 */
	function getCoreFieldValue($field, $version = 0, $old_item=null)
	{
		if ($old_item) {
			$item = $old_item;
		} else if (isset($this->_record)) {
			$item = $this->_record;
		} else {
			$item = $this->getItem();  // This fuction calls the load item function for existing item and init item function in the case of new item
		}

		switch ($field->field_type) {
			case 'created': // created
			$field_value = array($item->created);
			break;

			case 'createdby': // created by
			$field_value = array($item->created_by);
			break;

			case 'modified': // modified
			$field_value = array($item->modified);
			break;

			case 'modifiedby': // modified by
			$field_value = array($item->modified_by);
			break;

			case 'title': // title
			$field_value = array($item->title);
			break;

			case 'hits': // hits
			$field_value = array($item->hits);
			break;

			case 'type': // document type
			$field_value = array($item->type_id);
			break;

			case 'version': // version
			$field_value = array($item->version);
			break;

			case 'state': // publication state
			$field_value = array($item->state);
			break;

			case 'voting': // voting button // remove dummy value in next version for legacy purposes
			$field_value = array('button'); // dummy value to force display
			break;

			case 'favourites': // favourites button // remove dummy value in next version for legacy purposes
			$field_value = array('button'); // dummy value to force display
			break;

			case 'score': // voting score // remove dummy value in next version for legacy purposes
			$field_value = array('button'); // dummy value to force display
			break;

			case 'categories': // assigned categories
			$field_value = isset($item->categories) ? $item->categories : array();
			break;

			case 'tags': // assigned tags
			$field_value = isset($item->tags) ? $item->tags : array();
			break;

			case 'maintext': // main text
			$value = StringHelper::strlen( StringHelper::trim($item->fulltext ?? '') ) ? $item->introtext . "<hr id=\"system-readmore\" />" . $item->fulltext : $item->introtext;
			$field_value = array($value);
			break;
		}

		return $field_value;
	}


	/**
	 * Method to get the values of an extrafield
	 *
	 * @return object
	 * @since 1.5
	 * @todo move in a specific class and add the parameter $itemid
	 */
	function getCustomFieldsValues($item_id=0, $version=0)
	{
		if (!$item_id)  $item_id = $this->_id;
		if (!$item_id)  return array();

		// The version is also an array key below: null as an array key is deprecated in PHP 8.5
		$version = (int) $version;

		$field_values = &self::$customFieldValues;
		if ( isset($field_values[$item_id][$version] ) )
			return $field_values[$item_id][$version];

		$cparams = $this->_cparams;
		$use_versioning = $cparams->get('use_versioning', 1);

		$query = 'SELECT field_id, value, valueorder, suborder'
			.( ($version<=0 || !$use_versioning) ? ' FROM #__flexicontent_fields_item_relations AS fv' : ' FROM #__flexicontent_items_versions AS fv' )
			.' WHERE fv.item_id = ' . (int)$item_id
			.( ($version>0 && $use_versioning) ? ' AND fv.version='.((int)$version) : '')
			.' ORDER BY field_id, valueorder, suborder'
			;
		$this->_db->setQuery($query);
		$rows = $this->_db->loadObjectList();

		// Add values to cached array
		$field_values[$item_id][$version] = array();
		foreach ($rows as $row) {
			$field_values[$item_id][$version][$row->field_id][$row->valueorder-1][$row->suborder-1] = $row->value;
		}

		foreach ($field_values[$item_id][$version] as & $fv) {
			foreach ($fv as & $ov) {
				if (count($ov) == 1) $ov = reset($ov);
			}
			unset($ov);
		}
		unset($fv);

		return $field_values[$item_id][$version];
	}


	/**
	 * Method to get the FIELDs (configuration and values) belonging to the Content Type of:
	 * (a) either the current item or (b) or the current _typeid (new items)
	 *
	 * NOTE: Fields are skipped if (a) are not pubished OR (b) no longer belong to the item type
	 * NOTE: VERSIONED field values will be retrieved if version is set in the HTTP REQUEST !!!
	 *
	 * @return object
	 * @since 1.5
	 */
	function getExtrafields($force = false, $original_content_id = 0, $old_item=null)
	{
		static $fields;
		if ($fields && !$force)
		{
			return $fields;
		}

		$use_versioning = $this->_cparams->get('use_versioning', 1);

		// Get item's type_id, loading item if neccessary
		$typeid = $this->_id ? $this->get('type_id') : 0;
		$typeid = $typeid ?: $this->_typeid;

		$type_join = ' JOIN #__flexicontent_fields_type_relations AS ftrel ON ftrel.field_id = fi.id AND ftrel.type_id = ' . $typeid;

		$query = 'SELECT  fi.*'
			. ' FROM #__flexicontent_fields AS fi'
			. ($typeid ? $type_join : '')            // Require field belonging to item type
			. ' WHERE fi.published = 1'              // Require field published
			. ($typeid ? '' : ' AND fi.iscore = 1')  // Get CORE fields when typeid not set
			. ' ORDER BY '. ($typeid ? 'ftrel.ordering, ' : '') .'fi.ordering, fi.name'
			;
		$fields = $this->_db->setQuery($query)->loadObjectList('name');

		// Get values of CUSTOM fields for current item
		// (int): the id of a new item is null, and null as an array key is deprecated in PHP 8.5
		$custom_vals[(int) $this->_id] = $this->getCustomFieldsValues($this->_id, $this->_version);

		// Get values of language parent item (if not loading a specific version) to use them for untranslatable fields
		if ( $original_content_id && !$this->_version)
		{
			$custom_vals[$original_content_id] = $this->getCustomFieldsValues($original_content_id, 0);
		}

		foreach ($fields as $field)
		{
			$field->item_id = (int)$this->_id;

			// Version number should be ZERO when versioning disabled, or when wanting to load the current version !!!
			// Load CURRENT (non-versioned) core field from properties of item object
			if ( (!$this->_version || !$use_versioning) && $field->iscore)
			{
				$field->value = $this->getCoreFieldValue($field, $this->_version, $old_item);
			}

			// Load non core field (versioned or non-versioned) OR core field (versioned only)
			// while checking if current field is using untranslatable value from original content item
			else
			{
				$item_id = ($original_content_id && $field->untranslatable && !$this->_version) ? $original_content_id : (int) $this->_id;
				$field->value = isset($custom_vals[$item_id][$field->id]) ? $custom_vals[$item_id][$field->id] : array();

				// Categories and Tags must have been serialized but some early versions did not do it, we will check before unserializing them
				if ($field->name=='categories' || $field->name=='tags')
				{
					$array = !isset($field->value[0]) ? array() : flexicontent_db::unserialize_array($field->value[0], $force_array=true, $force_value=false);
					if ( $array!==false )
					{
						$field->value = $array;
					}
				}
			}

			//echo "Got ver($this->_version) id {$field->id}: ". $field->name .": ";  print_r($field->value); 	echo "<br/>";
			$field->parameters = new \Joomla\Registry\Registry($field->attribs);
		}

		return $fields;
	}


	/**
	 * Check if saving a value of this field is nothing more than checking and formatting the input of the form
	 *
	 * @param   object  $field  The field
	 *
	 * @return  boolean
	 */
	protected function isFormInputOnly($field)
	{
		return !$field->iscore
			&& in_array($field->field_type, static::$formInputTypes, true)
			// A date field that sets the current time itself
			&& ($field->field_type !== 'date' || (int) $field->parameters->get('date_source', 0) !== 3);
	}


	/**
	 * Get the stored values of a field in the format that saves them again without a change
	 *
	 * @param   object  $field  The field
	 *
	 * @return  array   One element per row, NULL for a row without a value (e.g. in a field group)
	 */
	protected function getStoredRows($field)
	{
		$values = is_array($field->value) ? $field->value : (strlen((string) $field->value) ? array($field->value) : array());
		$rows   = array();

		foreach ($values as $i => $value)
		{
			$rows = array_pad($rows, (int) $i, null);
			$rows[(int) $i] = $value;
		}

		// Rows of several values, e.g. the selected options. A row with one value was loaded as text
		if (array_filter($rows, 'is_array'))
		{
			$field->use_suborder = true;
			$rows = array_map(static function ($row) { return $row === null ? array() : (array) $row; }, $rows);
		}

		return $rows;
	}


	/**
	 * Method to get the versionlist which belongs to the item
	 *
	 * @return object
	 * @since 1.5
	 */
	function getVersionList($limitstart=0, $versionsperpage=0)
	{
		$query 	= 'SELECT v.version_id AS nr, v.created AS date, ua.name AS modifier, v.comment AS comment, v.keep AS keep'
				.' FROM #__flexicontent_versions AS v'
				.' LEFT JOIN #__users AS ua ON ua.id = v.created_by'
				.' WHERE item_id = ' . (int)$this->_id
				.' ORDER BY version_id ASC'
				. ($versionsperpage?' LIMIT '.$limitstart.','.$versionsperpage:'')
				;
		$this->_db->setQuery($query);
		return $this->_db->loadObjectList();
	}


	/**
	 * Method to count the number of versions that the item has
	 *
	 * @return object
	 * @since 1.5
	 */
	function getVersionCount()
	{
		$query 	= 'SELECT count(*) as num'
				.' FROM #__flexicontent_versions AS v'
				.' LEFT JOIN #__users AS ua ON ua.id = v.created_by'
				.' WHERE item_id = ' . (int) $this->_id
				;
		$this->_db->setQuery($query);
		return $this->_db->loadResult();
	}


	/**
	 * Whether the item form can load the given version of the item: versioning is in use, the version is in the
	 * version list of this item and it has stored values. For any other number the form would show the current
	 * values, or empty fields.
	 *
	 * @param   int  $id       The item id
	 * @param   int  $version  The version number
	 *
	 * @return  boolean
	 */
	public function hasVersion($id, $version)
	{
		$id      = (int) $id;
		$version = (int) $version;

		if ($id <= 0 || $version <= 0 || !$this->getComponentTypeParams()->get('use_versioning', 1))
		{
			return false;
		}

		$query = 'SELECT COUNT(*) FROM #__flexicontent_versions AS v'
			. ' WHERE v.item_id = ' . $id . ' AND v.version_id = ' . $version
			. ' AND EXISTS (SELECT 1 FROM #__flexicontent_items_versions AS iv WHERE iv.item_id = v.item_id AND iv.version = v.version_id)';

		return (bool) $this->_db->setQuery($query)->loadResult();
	}


	/*
	 * Method to retrieve the configuration for the Content Submit/Update notifications
	 */
	function & getNotificationsConf(&$params)
	{
		// Not kept between calls: the recipients depend on the categories of the current item,
		// and a batch (e.g. approval requests of several items) calls this once per item
		$nConf = null;

		// (a) Check if notifications are not enabled
		if ( !$params->get('enable_notifications', 0) )
		{
			$nConf = false;
			return $nConf;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$nConf = new stdClass();

		// (b) Get Content Type specific notifications (that override global)
		$only_cat_conf = $params->get('nf_allow_cat_specific') && $params->get('cats_enable_notifications') == '2';
		$nConf->userlist_notify_new            = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('userlist_notify_new'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
		$nConf->usergrps_notify_new            = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('usergrps_notify_new', array()) );
		$nConf->userlist_notify_new_pending    = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('userlist_notify_new_pending'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
		$nConf->usergrps_notify_new_pending    = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('usergrps_notify_new_pending', array()) );

		$nConf->userlist_notify_existing             = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('userlist_notify_existing'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
		$nConf->usergrps_notify_existing             = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('usergrps_notify_existing', array()) );
		$nConf->userlist_notify_existing_reviewal    = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('userlist_notify_existing_reviewal'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
		$nConf->usergrps_notify_existing_reviewal    = $only_cat_conf ? array() : FLEXIUtilities::paramToArray( $params->get('usergrps_notify_existing_reviewal', array()) );

		// (c) Get category specific notifications
		if ( $params->get('nf_allow_cat_specific') )
		{
			$cats = $this->get('categories');
			$query = "SELECT params FROM #__categories WHERE id IN (".implode(',',$cats).")";
			$db->setQuery( $query );
			$mcats_params = $db->loadColumn();

			foreach ($mcats_params as $cat_params)
			{
				$cat_params = $this->_new_JRegistry($cat_params);
				if ( ! $cat_params->get('cats_enable_notifications', 0) ) continue;  // Skip this category if category-specific notifications are not enabled for this category

				$cats_userlist_notify_new            = FLEXIUtilities::paramToArray( $cat_params->get('cats_userlist_notify_new'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
				$cats_usergrps_notify_new            = FLEXIUtilities::paramToArray( $cat_params->get('cats_usergrps_notify_new', array()) );
				$cats_userlist_notify_new_pending    = FLEXIUtilities::paramToArray( $cat_params->get('cats_userlist_notify_new_pending'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
				$cats_usergrps_notify_new_pending    = FLEXIUtilities::paramToArray( $cat_params->get('cats_usergrps_notify_new_pending', array()) );

				$cats_userlist_notify_existing             = FLEXIUtilities::paramToArray( $cat_params->get('cats_userlist_notify_existing'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
				$cats_usergrps_notify_existing             = FLEXIUtilities::paramToArray( $cat_params->get('cats_usergrps_notify_existing', array()) );
				$cats_userlist_notify_existing_reviewal    = FLEXIUtilities::paramToArray( $cat_params->get('cats_userlist_notify_existing_reviewal'), $regex="/[\s]*,[\s]*/", $filterfunc="trim");
				$cats_usergrps_notify_existing_reviewal    = FLEXIUtilities::paramToArray( $cat_params->get('cats_usergrps_notify_existing_reviewal', array()) );

				$nConf->userlist_notify_new            = array_unique(array_merge($nConf->userlist_notify_new,            $cats_userlist_notify_new));
				$nConf->usergrps_notify_new            = array_unique(array_merge($nConf->usergrps_notify_new,            $cats_usergrps_notify_new));
				$nConf->userlist_notify_new_pending    = array_unique(array_merge($nConf->userlist_notify_new_pending,    $cats_userlist_notify_new_pending));
				$nConf->usergrps_notify_new_pending    = array_unique(array_merge($nConf->usergrps_notify_new_pending,    $cats_usergrps_notify_new_pending));

				$nConf->userlist_notify_existing             = array_unique(array_merge($nConf->userlist_notify_existing,             $cats_userlist_notify_existing));
				$nConf->usergrps_notify_existing             = array_unique(array_merge($nConf->usergrps_notify_existing,             $cats_usergrps_notify_existing));
				$nConf->userlist_notify_existing_reviewal    = array_unique(array_merge($nConf->userlist_notify_existing_reviewal,    $cats_userlist_notify_existing_reviewal));
				$nConf->usergrps_notify_existing_reviewal    = array_unique(array_merge($nConf->usergrps_notify_existing_reviewal,    $cats_usergrps_notify_existing_reviewal));
			}
		}
		//echo "<pre>"; print_r($nConf); exit;

		// Construct configuation parameter names
		$nConf_emails = new stdClass();
		$notify_types = array('notify_new', 'notify_new_pending', 'notify_existing', 'notify_existing_reviewal');
		foreach ($notify_types as $ntype) {
			$ugrps   [$ntype] = 'usergrps_'.$ntype;
			$ulist   [$ntype] = 'userlist_'.$ntype;
		}

		// (e) Get emails, but first convert user groups to user ids
		foreach ($notify_types as $ntype)
		{
			$user_emails = array();

			// emails for user ids
			$user_emails_ulist = array();
			$_user_ids = array();
			$_user_names = array();
			foreach ($nConf->{$ulist[$ntype]} as $user_id_name) {
				if ( is_numeric($user_id_name) ) $_user_ids[] = (int) $user_id_name;
				elseif ($user_id_name !== '') $_user_names[] = $user_id_name;  // quoted once, below
			}
			if ( count($_user_ids) || count($_user_names) )
			{
				$query = "SELECT DISTINCT email FROM #__users";
				$where_clauses = array();
				if ( count($_user_ids) )   $where_clauses[] = " id IN (".implode(",",$_user_ids).") ";
				if ( count($_user_names) ) {
					$_user_names_quoted = array();
					foreach ($_user_names as $_user_name) {
						$_user_names_quoted[] = $db->Quote($_user_name);
					}
					$where_clauses[] = " username IN (".implode(",",$_user_names_quoted).") ";
				}
				$query .= " WHERE " . implode (' OR ', $where_clauses);
				$db->setQuery( $query );
				$user_emails_ulist = $db->loadColumn();
			}

			$user_emails_ugrps = array();

			// The group ids come from stored component, type and category parameters: use them as integers only
			$_group_ids = array();

			foreach ((array) $nConf->{$ugrps[$ntype]} as $_group_id)
			{
				if (is_scalar($_group_id) && (int) $_group_id > 0)
				{
					$_group_ids[(int) $_group_id] = (int) $_group_id;
				}
			}

			if (count($_group_ids))
			{
				// emails for user groups
				$query = 'SELECT DISTINCT email FROM #__users as u'
					. ' JOIN #__user_usergroup_map ugm ON u.id = ugm.user_id AND ugm.group_id IN (' . implode(',', $_group_ids) . ')';

				$user_emails_ugrps = $db->setQuery($query)->loadColumn();
			}

			// merge them
			$user_emails = array_unique( array_merge($user_emails_ulist, $user_emails_ugrps) );

			$nConf_emails->{$ntype} = $user_emails;
		}

		$nConf->emails = $nConf_emails;
		//echo "<pre>"; print_r($nConf); exit;

		return $nConf;
	}


	/**
	 * Method to get the FlexiContent custom fields used by the notification emails
	 *
	 * @return  array
	 */
	protected function getNotificationFields()
	{
		$fields = $this->getExtrafields(true);

		return is_array($fields) ? $fields : array();
	}


	/**
	 * Method to build the FlexiContent custom field tags used by the notification mail templates
	 *
	 * @return  array
	 */
	protected function getNotificationFieldTags()
	{
		return FlexicontentHelperNotificationMail::getFieldTags($this->getNotificationFields());
	}


	// *****************************************************************************************
	// If there are emails to notify for current saving case, then send the notifications emails
	// *****************************************************************************************
	function sendNotificationEmails(&$notify_vars, &$params, $manual_approval_request=0)
	{
		$needs_version_reviewal     = $notify_vars->needs_version_reviewal;
		$needs_publication_approval = $notify_vars->needs_publication_approval;

		$isNew         = $notify_vars->isnew;
		$notify_emails = $notify_vars->notify_emails;
		$notify_text   = $notify_vars->notify_text;
		$before_cats   = $notify_vars->before_cats;
		$after_cats    = $notify_vars->after_cats;
		$oitem         = isset($notify_vars->original_item) ? $notify_vars->original_item : null;

		if ( !count($notify_emails) ) return true;

		$app     = \Joomla\CMS\Factory::getApplication();
		$db      = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$use_versioning = $this->_cparams->get('use_versioning', 1);

		// Select the Joomla mail template to use for the current notification case
		$notify_type = FlexicontentHelperNotificationMail::getTypeFromFlags(
			$isNew, $needs_publication_approval, $needs_version_reviewal, $manual_approval_request
		);

		// Get category titles of categories add / removed from the item
		$cats_added_titles = $cats_removed_titles = array();
		if ( !$isNew )
		{
			$cats_added_ids = array_diff(array_keys($after_cats), array_keys($before_cats));
			foreach($cats_added_ids as $cats_added_id)
			{
				$cats_added_titles[] = $after_cats[$cats_added_id]->title;
			}

			$cats_removed_ids = array_diff(array_keys($before_cats), array_keys($after_cats));
			foreach($cats_removed_ids as $cats_removed_id)
			{
				$cats_removed_titles[] = $before_cats[$cats_removed_id]->title;
			}
			$cats_altered = count($cats_added_ids) + count($cats_removed_ids);
			$after_maincat = $this->get('catid');
		}

		// Get category titles in the case of new item or categories unchanged
		$cats_titles = array();
		if ( $isNew || !$cats_altered)
		{
			foreach($after_cats as $after_cat)
			{
				$cats_titles[] = $after_cat->title;
			}
		}

		// Current category assignments, always used by the mail template tags
		$current_cats_titles = array();
		foreach($after_cats as $after_cat)
		{
			$current_cats_titles[] = $after_cat->title;
		}


		// **************
		// CREATE SUBJECT
		// **************
		$srvname = preg_replace('#www\.#','', $_SERVER['SERVER_NAME']);
		$url     = parse_url($srvname);
		$domain  = !empty($url["host"]) ? $url["host"] : $url["path"];
		$subject = '['.$domain.'] - ';
		if ( !$manual_approval_request ) {

			// (a) ADD INFO of being new or updated
			$subject .= \Joomla\CMS\Language\Text::_( $isNew? 'FLEXI_NF_NEW_CONTENT_SUBMITTED' : 'FLEXI_NF_EXISTING_CONTENT_UPDATED') . " ";

			// (b) ADD INFO about editor's name and username (or being guest)
			$subject .= !$user->get('id') ? \Joomla\CMS\Language\Text::sprintf('FLEXI_NF_BY_GUEST') : \Joomla\CMS\Language\Text::sprintf('FLEXI_NF_BY_USER', $user->get('name'), $user->get('username'));

			// (c) (new items) ADD INFO for content needing publication approval
			if ($isNew) {
				$subject .= ": ";
				$subject .= \Joomla\CMS\Language\Text::_( $needs_publication_approval ? 'FLEXI_NF_NEEDS_PUBLICATION_APPROVAL' : 'FLEXI_NF_NO_APPROVAL_NEEDED');
			}

			// (d) (existing items with versioning) ADD INFO for content needing version reviewal
			if ( !$isNew && $use_versioning) {
				$subject .= ": ";
				$subject .= \Joomla\CMS\Language\Text::_( $needs_version_reviewal ? 'FLEXI_NF_NEEDS_VERSION_REVIEWAL' : 'FLEXI_NF_NO_REVIEWAL_NEEDED');
			}

		} else {
			$subject .= \Joomla\CMS\Language\Text::_('FLEXI_APPROVAL_REQUEST');
		}


		// *******************
		// CREATE MESSAGE BODY
		// *******************

		// The notification mail templates expose all of these values as tags.
		// The legacy hardcoded body (used only when the template system is unavailable) keeps including all of them.
		$nf_extra_properties = array('creator', 'modifier', 'created', 'modified', 'viewlink', 'editlinkfe', 'editlinkbe');

		// ADD INFO for item title
		// This body is HTML: titles and names are encoded (the subject is plain text and is not)
		$nf_html = static function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };

		$body  = '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_CONTENT_TITLE' ) . "</b>: ";
		if ( !$isNew ) {
			$_changed = $oitem->title != $this->get('title');
			$body .= " [ ". \Joomla\CMS\Language\Text::_($_changed ? 'FLEXI_NF_MODIFIED' : 'FLEXI_NF_UNCHANGED') . " ] : <br/>\r\n";
			$body .= !$_changed ? "" : $nf_html($oitem->title) . " &nbsp; ==> &nbsp; ";
		}
		$body .= $nf_html($this->get('title')). "<br/>\r\n<br/>\r\n";

		// ADD INFO about state
		$state_names = array(1=>'FLEXI_PUBLISHED', -5=>'FLEXI_IN_PROGRESS', 0=>'FLEXI_UNPUBLISHED', -3=>'FLEXI_PENDING', -4=>'FLEXI_TO_WRITE', (FLEXI_J16GE ? 2:-1)=>'FLEXI_ARCHIVED', -2=>'FLEXI_TRASHED');

		$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_CONTENT_STATE' ) . "</b>: ";
		if ( !$isNew ) {
			$_changed = $oitem->state != $this->get('state');
			$body .= " [ ". \Joomla\CMS\Language\Text::_( $_changed ? 'FLEXI_NF_MODIFIED' : 'FLEXI_NF_UNCHANGED') . " ] : <br/>\r\n";
			$body .= !$_changed ? "" : \Joomla\CMS\Language\Text::_( $state_names[$oitem->state] ) . " &nbsp; ==> &nbsp; ";
		}
		$body .= \Joomla\CMS\Language\Text::_( $state_names[$this->get('state')] ) ."<br/><br/>\r\n";

		// ADD INFO for author / modifier
		if ( in_array('creator',$nf_extra_properties) )
		{
			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_CREATOR_LONG' ) . "</b>: ";
			if ( !$isNew ) {
				$_changed = $oitem->created_by != $this->get('created_by');
				$body .= " [ ". \Joomla\CMS\Language\Text::_($_changed ? 'FLEXI_NF_MODIFIED' : 'FLEXI_NF_UNCHANGED') . " ] : <br/>\r\n";
				$body .= !$_changed ? "" : $nf_html($oitem->creator) . " &nbsp; ==> &nbsp; ";
			}
			$body .= $nf_html($this->get('creator')). "<br/>\r\n";
		}
		if ( in_array('modifier',$nf_extra_properties) && !$isNew )
		{
			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_MODIFIER_LONG' ) . "</b>: ";
			$body .= $nf_html($this->get('modifier')). "<br/>\r\n";
		}
		$body .= "<br/>\r\n";

		// ADD INFO about creation / modification times. Use site's timezone !! we must
		// (a) set timezone to be site's timezone then
		// (b) call $date_OBJECT->format()  with s local flag parameter set to true
		$tz_offset = \Joomla\CMS\Factory::getApplication()->get('offset');
		$tz = new DateTimeZone($tz_offset);
		$tz_offset_str = $tz->getOffset(new \Joomla\CMS\Date\Date()) / 3600;
		$tz_offset_str = ' &nbsp; (UTC+'.$tz_offset_str.') ';

		if ( in_array('created',$nf_extra_properties) )
		{
			$date_created = \Joomla\CMS\Factory::getDate($this->get('created'));
			$date_created->setTimezone($tz);

			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_CREATION_TIME' ) . "</b>: ";
			$body .= $date_created->format($format = 'D, d M Y H:i:s', $local = true);
			$body .= $tz_offset_str. "<br/>\r\n";
		}
		if ( in_array('modified',$nf_extra_properties) && !$isNew )
		{
			$date_modified = \Joomla\CMS\Factory::getDate($this->get('modified'));
			$date_modified->setTimezone($tz);

			$body .= '<b>' . \Joomla\CMS\Language\Text::_( 'FLEXI_NF_MODIFICATION_TIME' ) . '</b>: '
				. $date_modified->format($format = 'D, d M Y H:i:s', $local = true)
				. $tz_offset_str. "<br/>\r\n";
		}
		$body .= "<br/>\r\n";

		// ADD INFO about category assignments
		$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_CATEGORIES_ASSIGNMENTS').'</b>';
		$body .= !$isNew
			? " [ ". \Joomla\CMS\Language\Text::_( $cats_altered ? 'FLEXI_NF_MODIFIED' : 'FLEXI_NF_UNCHANGED') . " ] : <br/>\r\n"
			: " : <br/>\r\n";

		if ( !empty($cats_titles) )
		{
			foreach ($cats_titles as $i => $cats_title)
			{
				$body .= " &nbsp; ". ($i+1) .". ". $nf_html($cats_title) ."<br/>\r\n";
			}
		}

		// ADD INFO for category assignments added or removed
		if ( !empty($cats_added_titles) )
		{
			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_ITEM_CATEGORIES_ADDED') . "</b> : <br/>\r\n";
			foreach ($cats_added_titles as $i => $cats_title)
			{
				$body .= " &nbsp; ". ($i+1) .". ". $nf_html($cats_title) ."<br/>\r\n";
			}
		}
		if ( !empty($cats_removed_titles) )
		{
			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_ITEM_CATEGORIES_REMOVED') . "</b> : <br/>\r\n";
			foreach ($cats_removed_titles as $i => $cats_title)
			{
				$body .= " &nbsp; ". ($i+1) .". ". $nf_html($cats_title) ."<br/>\r\n";
			}
		}
		$body .= "<br/>\r\n<br/>\r\n";

		// ADD INFO for custom notify text
		$subject .= ' '. \Joomla\CMS\Language\Text::_( $notify_text );

		// Create the non-SEF URL
		$site_languages = FLEXIUtilities::getLanguages();
		$sef_lang = $this->_record->language != '*' && isset($site_languages->{$this->_record->language}) ? $site_languages->{$this->_record->language}->sef : '';
		$item_url =
			FlexicontentHelperRoute::getItemRoute($this->_record->slug, $this->_record->categoryslug, 0, $this->_record)
			. ($sef_lang ? '&lang=' . $sef_lang : '');

		// Create the SEF URL
		$item_url = $app->isClient('administrator')
			? flexicontent_html::getSefUrl($item_url)   // ..., $_xhtml= true, $_ssl=-1);
			: \Joomla\CMS\Router\Route::_($item_url);  // ..., $_xhtml= true, $_ssl=-1);

		// Make URL absolute since this URL will be emailed
		$item_url = \Joomla\CMS\Uri\Uri::getInstance()->toString(array('scheme', 'host', 'port')) . $item_url;

		// ADD INFO for view/edit link
		if ( in_array('viewlink',$nf_extra_properties) )
		{
			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_VIEW_IN_FRONTEND' ) . "</b> : <br/>\r\n &nbsp; ";
			$link = $item_url;
			$body .= '<a href="' . $link . '" target="_blank">' . $link . "</a><br/>\r\n<br/>\r\n";  // THIS IS BOGUS *** for unicode menu aliases
			//$body .= $link . "<br/>\r\n<br/>\r\n";
		}
		if ( in_array('editlinkfe',$nf_extra_properties) )
		{
			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_EDIT_IN_FRONTEND' ) . "</b> : <br/>\r\n &nbsp; ";
			$link = $item_url . (strstr($item_url, '?') ? '&amp;' : '?') . 'task=edit';
			$body .= '<a href="' . $link . '" target="_blank">' . $link . "</a><br/>\r\n<br/>\r\n";  // THIS IS BOGUS *** for unicode menu aliases
			//$body .= $link . "<br/>\r\n<br/>\r\n";
		}
		if ( in_array('editlinkbe',$nf_extra_properties) )
		{
			$body .= '<b>'.\Joomla\CMS\Language\Text::_( 'FLEXI_NF_EDIT_IN_BACKEND' ) . "</b> : <br/>\r\n &nbsp; ";
			$fc_ctrl_task = 'task=items.edit';
			$link = \Joomla\CMS\Router\Route::_( \Joomla\CMS\Uri\Uri::root().'administrator/index.php?option=com_flexicontent&'.$fc_ctrl_task.'&cid='.$this->get('id') );
			$body .= '<a href="' . $link . '" target="_blank">' . $link . "</a><br/>\r\n<br/>\r\n";  // THIS IS BOGUS *** for unicode menu aliases
			//$body .= $link . "<br/>\r\n<br/>\r\n";
		}

		// Introtext / fulltext are no longer appended to the legacy body:
		// the notification mail templates expose them as {INTROTEXT} and {FULLTEXT} tags.


		// *******************************************************
		// Build the data used by the Joomla mail template tags
		// *******************************************************
		$tag_state = isset($state_names[$this->get('state')])
			? \Joomla\CMS\Language\Text::_($state_names[$this->get('state')])
			: (string) $this->get('state');

		// Guard against null / invalid dates: do not render a bogus date for new items
		$null_date     = $db->getNullDate();
		$created_value = (string) $this->get('created');

		$tag_created = '';

		if ($created_value && $created_value !== $null_date && $created_value !== '0000-00-00 00:00:00')
		{
			$tag_created_date = \Joomla\CMS\Factory::getDate($created_value);
			$tag_created_date->setTimezone($tz);
			$tag_created = $tag_created_date->format('D, d M Y H:i:s', true) . ' ' . $tz->getName();
		}

		$modified_value = (string) $this->get('modified');

		$tag_modified = '';

		if ($modified_value && $modified_value !== $null_date && $modified_value !== '0000-00-00 00:00:00')
		{
			$tag_modified_date = \Joomla\CMS\Factory::getDate($modified_value);
			$tag_modified_date->setTimezone($tz);
			$tag_modified = $tag_modified_date->format('D, d M Y H:i:s', true) . ' ' . $tz->getName();
		}

		$tag_edit_url_fe = $item_url . (strstr($item_url, '?') ? '&' : '?') . 'task=edit';
		$tag_edit_url_be = \Joomla\CMS\Router\Route::_(
			\Joomla\CMS\Uri\Uri::root() . 'administrator/index.php?option=com_flexicontent&task=items.edit&cid=' . $this->get('id')
		);

		$template_data = array(
			'sitename'           => (string) $app->get('sitename'),
			'siteurl'            => \Joomla\CMS\Uri\Uri::root(),
			'title'              => (string) $this->get('title'),
			'id'                 => (string) $this->get('id'),
			'state'              => $tag_state,
			'creator'            => (string) $this->get('creator'),
			'modifier'           => (string) $this->get('modifier'),
			'editor_name'        => $user->get('id') ? (string) $user->get('name') : \Joomla\CMS\Language\Text::_('FLEXI_NF_BY_GUEST'),
			'editor_username'    => (string) $user->get('username'),
			'created'            => $tag_created,
			'modified'           => $tag_modified,
			'categories'         => implode(', ', $current_cats_titles),
			'categories_added'   => implode(', ', $cats_added_titles),
			'categories_removed' => implode(', ', $cats_removed_titles),
			'view_url'           => $item_url,
			'edit_url_fe'        => $tag_edit_url_fe,
			'edit_url_be'        => $tag_edit_url_be,
			'introtext'          => flexicontent_html::striptagsandcut( $this->get('introtext'), 200 ),
			'fulltext'           => flexicontent_html::striptagsandcut( $this->get('fulltext'), 200 ),
			'notify_text'        => $notify_text ? \Joomla\CMS\Language\Text::_($notify_text) : '',
			'category_text'      => FlexicontentHelperNotificationMail::getCategoryText((int) $this->get('catid'), $notify_type),
		);

		// Add FlexiContent custom fields as {FIELD_<NAME>} tags and as a {FIELDS} summary
		$notification_fields = array();

		if (FlexicontentHelperNotificationMail::isAvailable())
		{
			$notification_fields = $this->getNotificationFields();

			// The {FIELDS} summary lists only the fields that every recipient may view: any user or user group can be
			// configured as recipient (per category too), these are not always users who may view all fields of the item
			$template_data       = array_merge(
				$template_data,
				FlexicontentHelperNotificationMail::getFieldTags(
					$notification_fields,
					FlexicontentHelperNotificationMail::getRecipientViewLevels($notify_emails)
				)
			);
		}

		// Raw context used to evaluate the {if ...} blocks of the templates
		$condition_context = array(
			'catid'     => (int) $this->get('catid'),
			'incat'     => array_map('intval', array_keys($after_cats)),
			'state_id'  => (int) $this->get('state'),
			'lang'      => FlexicontentHelperNotificationMail::getLanguage((string) $this->get('language')),
			'type_id'   => (int) $this->get('type_id'),
			'item_id'   => (int) $this->get('id'),
			'author_id' => (int) $this->get('created_by'),
			'editor_id' => (int) $user->get('id'),
			'fields'    => FlexicontentHelperNotificationMail::getFieldConditionContext($notification_fields),
		);


		// **********
		// Send email
		// **********
		$from      = $app->get( 'mailfrom' );
		$fromname  = $app->get( 'fromname' );
		$recipient = $params->get('nf_send_as_bcc', 0) ? array($from) : $notify_emails;
		$cc  = null;
		$bcc = $params->get('nf_send_as_bcc', 0) ? $notify_emails : null;
		$attachment  = null;
		$replyto     = null;
		$replytoname = null;

		// Remove main recepient from BCC, to avoid email failing
		if ($bcc)
		{
			$_bcc_ = array_flip($bcc);
			if ( isset($_bcc_[$from]) ) unset($bcc[$_bcc_[$from]]);
		}

		// Send through the Joomla mail template system, when available
		$send_result = FlexicontentHelperNotificationMail::send(
			$notify_type,
			$notify_emails,
			$template_data,
			(string) $this->get('language'),
			(bool) $params->get('nf_send_as_bcc', 0),
			$condition_context
		);

		$template_used = $send_result !== null;

		// Fallback to the legacy hardcoded email when the template system is not available
		if ($send_result === null)
		{
			$html_mode = true;
			$send_result = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Mail\MailerFactoryInterface::class)->createMailer()->sendMail( $from, $fromname, $recipient, $subject, $body, $html_mode, $cc, $bcc, $attachment, $replyto, $replytoname );
		}

		$debug_str = ""
			."<br/>MODE: " . ($template_used ? 'Joomla mail template: ' . $notify_type : 'legacy hardcoded email') . "<br/>"
			."<br/>FROM: $from"
			."<br/>FROMNAME:  $fromname <br/>"
			."<br/>RECIPIENTS: " .implode(",", $recipient)
			."<br/>BCC: ". ($bcc ? implode(",",$bcc) : '')."<br/>"
			."<br/>SUBJECT: " . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . " <br/>"
			."<br/><br/>**********<br/>BODY<br/>**********<br/> $body <br/>"
			;

		$condition_errors = FlexicontentHelperNotificationMail::getLastConditionErrors();

		if ($condition_errors)
		{
			$debug_str .= "<br/><br/>CONDITIONS<br/>" . implode('<br/>', array_map('htmlspecialchars', $condition_errors)) . '<br/>';
		}

		if ($send_result) {
			// OK
			if ($params->get('nf_enable_debug',0)) {
				$app->enqueueMessage("Sending WORKFLOW notification emails SUCCESS", 'message' );
				$app->enqueueMessage($debug_str, 'message' );
			}
		} else {
			// NOT OK
			if ($params->get('nf_enable_debug',0)) {
				$app->enqueueMessage("Sending WORKFLOW notification emails FAILED", 'warning' );
				$app->enqueueMessage($debug_str, 'message' );
			}
		}
		return $send_result;
	}


	/**
	 * Method to build an object with the items submitted to approval
	 * it also verifies if the item state are correct (draft state is -4)
	 * and if it belongs to the user
	 *
	 * @access	public
	 * @params	array
	 * @return	object
	 * @since	1.5
	 */
	function isUserDraft($cid)
	{
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		if ($cid)
		{
			$query 	= 'SELECT c.id, c.catid, c.created_by, c.title, cat.title AS cattitle, c.checked_out'
					. ' FROM #__content AS c'
					. ' LEFT JOIN #__categories AS cat on cat.id = c.catid'
					. ' WHERE c.state = -4'
					//. ' AND c.created_by = ' . (int) $user->get('id')
					. (FLEXI_J16GE ? ' AND cat.extension="'.FLEXI_CAT_EXTENSION.'"' : '')
					. ' AND c.id IN ( '. implode(',', $cid).' )'
					//. ' AND ( c.checked_out = 0 OR checked_out IS NULL OR ( c.checked_out = ' . (int) $user->get('id'). ' ) )'
					;
			$this->_db->setQuery( $query );
			$cids = $this->_db->loadObjectList();
		}

		return $cids;
	}


	/**
	 * Method to find reviewers of new item
	 *
	 * @access	public
	 * @params	int			the id of the item
	 * @params	int			the catid of the item
	 * @return	object		the validators object
	 * @since	1.5
	 */
	function getApprovalRequestReceivers($id, $catid)
	{
		// We will use the email receivers of --new items-- pending approval, as receivers of the manual approval request
		$nConf = $this->getNotificationsConf($this->_cparams);
		$validators = new stdClass();

		// No configuration when notifications are disabled: no receivers, the caller then uses the address of the site
		$validators->notify_emails = $nConf && isset($nConf->emails->notify_new_pending)
			? (array) $nConf->emails->notify_new_pending
			: array();
		$validators->notify_text = ''; // clear this ... default is : 'text_notify_new_pending', but it is not used the case of manual approval

		return $validators;
	}


	/**
	 * Logic to submit item to approval
	 *
	 * @access public
	 * @return void
	 * @since 1.5
	 */
	function approval($cid)
	{
		$db = $this->_db;
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$approvables = $this->isUserDraft($cid);

		$requestApproval = $user->authorise('flexicontent.requestapproval',	'com_flexicontent');

		$submitted = 0;
		$noprivilege = array();
		$checked_out = array();
		$publishable = array();
		foreach ($approvables as $approvable)
		{
			// Check if not owned (while not have global request approval privilege)
			if ( !$requestApproval && $approvable->created_by != (int) $user->get('id') ) {
				$noprivilege[] = $approvable->title;
				continue;
			}

			// Check if checked out (edited) by different user
			if ( $approvable->checked_out != 0 && $approvable->checked_out != (int) $user->get('id') ) {
				$checked_out[] = $approvable->title;
				continue;
			}

			// Get item setting it into the model (ITEM DATE: _id, _type_id, _params, etc will be updated)
			$item = $this->getItem($approvable->id, $check_view_access=false, $no_cache=true);

			// Get publish privilege
			$canEditState = $this->canEditState( $item );
			if ( $canEditState ) {
				$publishable[] = $item->title;
				continue;
			}

			// Set to pending approval
			$this->setitemstate($approvable->id, -3);

			$validators = $this->getApprovalRequestReceivers($approvable->id, $approvable->catid);

			if ( !count($validators->notify_emails) ) {
				$validators->notify_emails[] = \Joomla\CMS\Factory::getApplication()->get('mailfrom');
			}

			$query 	= 'SELECT DISTINCT c.id, c.title FROM #__categories AS c'
				. ' LEFT JOIN #__flexicontent_cats_item_relations AS rel ON rel.catid = c.id'
				. ' WHERE rel.itemid = '.(int) $approvable->id;
			$db->setQuery( $query );
			$after_cats = $db->loadObjectList('id');

			$notify_vars = new stdClass();
			$notify_vars->needs_version_reviewal     = 0;
			$notify_vars->needs_publication_approval = 1;
			$notify_vars->isnew         = 1;
			$notify_vars->notify_emails = $validators->notify_emails;
			$notify_vars->notify_text   = $validators->notify_text;
			$notify_vars->before_cats   = array();
			$notify_vars->after_cats    = $after_cats;

			$this->sendNotificationEmails($notify_vars, $this->_cparams, $manual_approval_request=1);
			$submitted++;
		}

		// Number of submitted items
		if ( $submitted) {
			$approve_str = $submitted > 1 ? 'FLEXI_APPROVAL_ITEMS_SUBMITTED' : 'FLEXI_APPROVAL_ITEM_SUBMITTED';
			$msg = ($submitted > 1 ? $submitted : '') . \Joomla\CMS\Language\Text::_( $approve_str );
		} else {
			$msg = \Joomla\CMS\Language\Text::_( 'FLEXI_APPROVAL_NO_ITEMS_SUBMITTED' );
		}

		// Number of excluded items, and message that items must be owned and in draft state
		$excluded = count($cid) - $submitted;
		$msg .= $excluded  ?  ' '. $excluded .' '. \Joomla\CMS\Language\Text::_( 'FLEXI_APPROVAL_ITEMS_EXCLUDED' )  :  '';

		// Message about excluded non-owned items, that are being owned be a different user (this means current user does not have global request approval privilege)
		if ( count($noprivilege) ) {
			$noprivilege_str = '"'. implode('" , "', $noprivilege) .'"';
			$msg .= '<div>'.\Joomla\CMS\Language\Text::sprintf('FLEXI_APPROVAL_NO_REQUEST_PRIV_EXCLUDED', $noprivilege_str).'</div>';
		}

		// Message about excluded checked_out items, that are being edited be a different user
		if ( count($checked_out) ) {
			$checked_out_str = '"'. implode('" , "', $checked_out) .'"';
			$msg .= '<div>'.\Joomla\CMS\Language\Text::sprintf('FLEXI_APPROVAL_CHECKED_OUT_EXCLUDED', $checked_out_str).'</div>';
		}

		// Message about excluded publishable items, that can be published by the owner
		if ( count($publishable) ) {
			$publishable_str = '"'. implode('" , "', $publishable) .'"';
			$msg .= '<div>'.\Joomla\CMS\Language\Text::sprintf('FLEXI_APPROVAL_PUBLISHABLE_EXCLUDED', $publishable_str).'</div>';
		}

		$this->cleanCache(null, 0);
		$this->cleanCache(null, 1);
		return $msg;
	}


	/**
	 * Method to get item (language) associations
	 *
	 * @param		int			The id of the item
	 *
	 * @return	array		The array of associations
	 */
	/**
	 * Method to check if the core field 'tags' is configured as non-translatable (field option), i.e. value is shared by the language versions
	 *
	 * @return  boolean
	 *
	 * @since   3.3.0
	 */
	public function isTagsFieldUntranslatable()
	{
		static $untranslatable = null;

		if ($untranslatable === null)
		{
			$query = $this->_db->getQuery(true)
				->select('untranslatable')
				->from('#__flexicontent_fields')
				->where('iscore = 1')
				->where('field_type = ' . $this->_db->Quote('tags'));

			$untranslatable = (bool) $this->_db->setQuery($query)->loadResult();
		}

		return $untranslatable;
	}


	function getLangAssocs($id=0)
	{
		static $translations = array(0 => array());

		$id = (int) ($id ?: $this->_id);

		// No cached data, get associated translations
		if ($id && !isset($translations[$id]))
		{
			$translations[$id] = array();

			foreach(flexicontent_db::getLangAssocs(array($id)) as $item_id => $assocs)
			{
				$translations[$item_id] = $assocs;
			}
		}

		return $translations[$id];
	}


	/**
	 * Update FLEXIcontent's copy after Joomla has changed the featured flag.
	 * Joomla owns the content and frontpage tables in this event path.
	 */
	public function mirrorFeatured($pks, $value)
	{
		$pks = array_filter(ArrayHelper::toInteger((array) $pks), static function ($id) { return $id > 0; });

		if ($pks)
		{
			$this->_db->setQuery('UPDATE #__flexicontent_items_tmp SET featured = ' . (int) $value
				. ' WHERE id IN (' . implode(',', $pks) . ')')->execute();
			$this->cleanCache(null, 0);
			$this->cleanCache(null, 1);
		}

		return true;
	}


	/**
	 * Skip a redundant rewrite only if the article, listing and front page agree.
	 * Keep the same cache invalidation when no rows need changing.
	 */
	protected function syncFeaturedOnSave($item, $changed)
	{
		if (!$changed)
		{
			$id = (int) $item->id;
			$flag = (int) $item->featured;
			$sql = 'SELECT 1 FROM #__' . $this->records_dbtbl . ' AS a'
				. ' JOIN #__flexicontent_items_tmp AS i ON i.id = a.id'
				. ' LEFT JOIN #__content_frontpage AS f ON f.content_id = a.id'
				. ' WHERE a.id = ' . $id . ' AND a.featured = ' . $flag . ' AND i.featured = ' . $flag
				. ($flag ? ' AND f.content_id IS NOT NULL' : ' AND f.content_id IS NULL');
			if ($this->_db->setQuery($sql)->loadResult())
			{
				$this->cleanCache(null, 0);
				$this->cleanCache(null, 1);
				return;
			}
		}

		$this->featured(array($item->id), $item->featured);
	}


	/**
	 * Method to toggle the featured setting of articles.
	 *
	 * @param	array	The ids of the items to toggle.
	 * @param	int		The value to toggle to.
	 *
	 * @return	boolean	True on success.
	 */
	public function featured($pks, $value = 0, $cleanCache = true)
	{
		$db  = $this->_db;
		$pks = (array) $pks;
		$pks = ArrayHelper::toInteger($pks);

		if (count($pks))
		{
			try {
				/**
				 * Toggle featured flag in the data tables
				 */
				$query = 'UPDATE #__%s SET featured = ' . (int) $value . ' WHERE id IN (' . implode(',', $pks) . ')';
				$db->setQuery(sprintf($query, $this->records_dbtbl))->execute();
				$db->setQuery(sprintf($query, 'flexicontent_items_tmp'))->execute();

				/**
				 * Add / Remove record in the 'content_frontpage' DB table
				 */

				// (a) To clear flag just delete the records
				if ((int) $value == 0)
				{
					$db->setQuery('DELETE FROM #__content_frontpage WHERE content_id IN ('.implode(',', $pks).')')->execute();
				}

				// (b) To set records we need to add ONLY the new ones
				else
				{
					// First, we find out which of our new featured articles are already featured.
					$old_featured = $db->setQuery('SELECT f.content_id FROM #__content_frontpage AS f WHERE content_id IN ('.implode(',', $pks).')')->loadColumn();
					$new_featured = array_diff($pks, $old_featured);

					// Now add only the new records
					if (count($new_featured))
					{
						$tuples = array();

						foreach ($new_featured as $pk)
						{
							$tuples[] = '(' . $pk . ', 0)';
						}

						$db->setQuery(
							'INSERT INTO #__content_frontpage '
							. '(' . $db->quoteName('content_id') . ', ' . $db->quoteName('ordering') . ')'
							. ' VALUES ' . implode(',', $tuples)
						)->execute();
					}
				}
			}
			catch (Exception $e) {
				$this->setError($e->getMessage());
				return false;
			}

			$this->getTable('flexicontent_content_frontpage', '')->reorder();

			if ($cleanCache)
			{
				// Joomla uses the application cache path and accepts only the group argument.
				$this->cleanCache(null, 0);
			}
		}

		return true;
	}


	/**
	 * Method to split description text into 'introtext' and 'fulltext' so that these properties are ready for storing in the DB
	 *
	 */
	function splitText(& $data)
	{
		// The text field is stored in the db as to seperate fields: introtext & fulltext
		// So we search for the {readmore} tag and split up the text field accordingly.
		$pattern = '#<hr\s+id=("|\')system-readmore("|\')\s*\/*>#i';
		if (is_array($data))
		{
			$tagPos = preg_match($pattern, $data['text'] ?? '');
			if ($tagPos == 0)
			{
				$data['introtext'] = @ $data['text'];
				$data['fulltext']  = '';
			}
			else
			{
				list($data['introtext'], $data['fulltext']) = preg_split($pattern, $data['text'], 2);
				$data['fulltext'] = StringHelper::strlen( StringHelper::trim($data['fulltext']) ) ? $data['fulltext'] : '';
			}
		}

		else
		{
			$item = & $data;
			$tagPos = preg_match($pattern, $item->text);
			if ($tagPos == 0)
			{
				$item->introtext = $item->text;
				$item->fulltext  = '';
			}
			else
			{
				list($item->introtext, $item->fulltext) = preg_split($pattern, $item->text, 2);
				$item->fulltext = StringHelper::strlen( StringHelper::trim($item->fulltext) ) ? $item->fulltext : '';
			}
		}
	}


	/**
	 * Check that alias is unique within item's categories
	 */
	function getSafeUniqueAlias($item, $data)
	{
		// Set alias if not already set
		$alias = trim($data['alias']);
		$alias = strlen($alias) ? $alias : $data['title'];

		// Make alias safe and transliterate it
		$alias = \Joomla\CMS\Application\ApplicationHelper::stringURLSafe($alias, $data['lang_code']);

		// Check for almost empty alias and use date and seconds plugs language code
		if (trim(str_replace('-', '', $alias)) == '')
		{
			return \Joomla\CMS\Factory::getDate()->format('Y-m-d-H-i-s') . '-' . $data['lang_code'];
		}

		// Also check for unique Alias
		$sub_q = 'SELECT catid FROM #__flexicontent_cats_item_relations WHERE itemid=' . (int) $item->id;
		$query = 'SELECT COUNT(*) FROM #__flexicontent_items_tmp AS i '
			.' JOIN #__flexicontent_items_ext AS e ON i.id = e.item_id '
			.' LEFT JOIN #__flexicontent_cats_item_relations AS rel ON i.id = rel.itemid '
			.' WHERE i.alias=' . $this->_db->Quote($alias)
			.'  AND (i.catid=' . (int) $item->catid
			// CURRENTLY for unique alias check only main category,
			// as checking all categories (should we choose to do it), should be done in a different way, checking every category with individual SQL query in a loop
			//. (!empty($item->categories) ? ' OR rel.catid IN (' . implode(', ', ArrayHelper::toInteger($item->categories)) . ')' : '')
			. ' )'
			.'  AND i.language = ' . $this->_db->Quote($item->language)
			.'  AND i.id <> ' . (int) $item->id
			;

		$count = $this->_db->setQuery($query)->loadResult();
		$duplicates_found = (bool) $count;

		return !$duplicates_found
			? $alias
			: $alias . ' (' . $item->id . ')';
	}


	/**
	 * Method to prepare categories in data array for being store in the DB
	 *
	 */
	protected function _prepareCategories($item, & $data)
	{
		$cats = isset($data['categories'])
			? $data['categories']
			: (isset($data['cid']) ? $data['cid'] : $item->categories);
		$featured_cats = isset($data['featured_cid'])
			? $data['featured_cid']
			: array();

		// Force arrays of integers
		$cats = ArrayHelper::toInteger($cats);
		$featured_cats = ArrayHelper::toInteger($featured_cats);

		// Auto-assign a not set main category: keep the one of an existing item, else use the first out of secondary categories
		if ( empty($data['catid']) )
		{
			if (!empty($item->id) && !empty($item->catid) && (!$cats || in_array((int) $item->catid, $cats, true)))
			{
				$data['catid'] = (int) $item->catid;
			}
			elseif (!empty($cats[0]))
			{
				$data['catid'] = $cats[0];
			}
		}

		$cats_indexed = array_flip($cats);
		// Add the primary cat to the array if it's not already in
		if ( !empty($data['catid']) && !isset($cats_indexed[$data['catid']]) )
		{
			$cats_indexed[$data['catid']] = 1;
		}

		// Add the featured cats to the array if it's not already in
		if ( !empty($featured_cats) ) foreach ( $featured_cats as $featured_cat )
		{
			if ( $featured_cat && !isset($cats_indexed[$featured_cat]) )  $cats_indexed[$featured_cat] = 1;
		}

		// Reassign (unique) categories back to the cats array
		$cats = array_keys($cats_indexed);


		// ***
		// *** Retrieve author configuration, and apply category limitations
		// ***

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$authorparams = flexicontent_db::getUserConfig($user->get('id'));

		// At least one category needs to be assigned
		if (!is_array( $cats ) || count( $cats ) < 1)
		{
			$this->setError(\Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') .", ". \Joomla\CMS\Language\Text::_('FLEXI_REASON') .": ". \Joomla\CMS\Language\Text::_('FLEXI_SELECT_CATEGORY'));
			return false;
		}

		// Check more than allowed categories
		else
		{
			// Get author's maximum allowed categories per item and set js limitation
			$max_cat_assign = intval($authorparams->get('max_cat_assign',0));

			// Verify category limitation for current author
			if ( $max_cat_assign && count($cats) > $max_cat_assign )
			{
				$existing_only = false;
				if ( count($cats) <= count($item->categories) )
				{
					// Maximum number of categories is exceeded, but do not abort if only using existing categories
					$existing_only = true;
					foreach ($cats as $newcat)
					{
						$existing_only = $existing_only && in_array($newcat, $item->categories);
					}
				}

				if (!$existing_only)
				{
					$this->setError(\Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') .", ". \Joomla\CMS\Language\Text::_('FLEXI_REASON') .": ". \Joomla\CMS\Language\Text::_('FLEXI_TOO_MANY_ITEM_CATEGORIES').$max_cat_assign);
					return false;
				}
			}
		}


		// ***
		// *** Set processed categories it to real name of field: 'categories' INSTEAD OF 'cid'
		// ***

		$data['categories']  = $cats;
		unset($data['cid']);
		unset($data['featured_cid']);
	}


	/**
	 * Method to prepare tags in data array for being store in the DB
	 *
	 */
	protected function _prepareTags($item, & $data)
	{
		if ( !isset($data['tag']) && ! isset($data['tags']) )
		{
			// Do not set $data['tags'] thus item will maintain its current tag assignments
			return;
		}

		$tags = isset($data['tags'])
			? $data['tags']
			: $data['tag'];

		// Make tags unique
		$tags = ArrayHelper::toInteger($tags);
		$tags = array_keys(array_flip($tags));

		// Remove Empty Tags
		foreach($tags as $i => $tag)
		{
			if (!$tag) unset($tags[$i]);
		}

		// Set tags back using itsreal name of field: 'tags'       INSTEAD OF 'tag'
		$data['tags'] = $tags;
		unset($data['tag']);

		echo empty($this->debug_tags) ? null : '<b>' . __FUNCTION__ . '()</b><blockquote> Prepared tags: ' . print_r($tags, true) . '</blockquote>';
	}


	/**
	 * Method to merge JSON (column) data to item parameters
	 *
	 */
	private function _prepareMergeJsonParams($colname)
	{
		$registry = new \Joomla\Registry\Registry();

		try
		{
			// PHP 8.1+: loadString() throws a TypeError on NULL (e.g. NULL column of a new / reused record), so cast to string
			is_array($this->_record->$colname)
				? $registry->loadArray($this->_record->$colname)
				: $registry->loadString((string) $this->_record->$colname);
		}
		catch (\Throwable $e)
		{
			$registry = flexicontent_db::check_fix_JSON_column($colname, $this->records_dbtbl, 'id', $this->_record->id, $this->_record->$colname);
		}

		$this->_record->$colname = $registry->toArray();
		$this->_record->itemparams->merge($registry);
	}


	/**
	 * Custom clean the cache
	 *
	 * @param   string   $group      Clean cache only in the given group
	 * @param   integer  $client_id  Site Cache (0) / Admin Cache (1) or both Caches (-1)
	 *
	 * @return  void
	 *
	 * @since   3.2.0
	 */
	protected function cleanCache($group = null, $client_id = 0)
	{
		if ($group)
		{
			parent::cleanCache($group, $client_id);
		}

		// An empty '$group' will clean '$this->option' which is the Component VIEW Cache, we will do a little more ...
		else
		{
			/**
			 * Note: null should be the same as $this->option ...
			 * Maybe add option not clean Component's VIEW cache it will be too aggressive ...
			 */
			if (1)
			{
				parent::cleanCache(null, $client_id);
				parent::cleanCache('com_content', $client_id);
			}

			parent::cleanCache('com_flexicontent_items', $client_id);
			parent::cleanCache('com_flexicontent_filters', $client_id);
			parent::cleanCache('com_modules', $client_id);
			parent::cleanCache('page', $client_id);
		}
	}


	/**
	 * Method to change the title & alias.
	 *
	 * @param   integer  $parent_id  If applicable, the id of the parent (e.g. assigned category)
	 * @param   string   $alias      The alias / name.
	 * @param   string   $title      The title / label.
	 *
	 * @return  array    Contains the modified title and alias / name.
	 *
	 * @since   1.7
	 */
	protected function generateNewTitle($parent_id, $alias, $title)
	{
		// Alter the title & alias
		$table = $this->getTable();

		while ($table->load(array('alias' => $alias)))
		{
			$title = StringHelper::increment($title);
			$alias = StringHelper::increment($alias, 'dash');
		}

		return array($title, $alias);
	}


	/**
	 * Method to check if the user can edit the record
	 *
	 * @return	boolean	True on success
	 *
	 * @since	3.2.0
	 */
	public function canEdit($record = null, $user = null)
	{
		$record  = $record ?: $this->_record;
		$user    = $user ?: \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$isOwner = !empty($record->created_by) && ( $record->created_by == $user->get('id') );

		// Check if item was editable, but was rendered non-editable
		$hasTmpEdit = false;
		$hasCoupon  = false;
		if ($session->has('rendered_uneditable', 'flexicontent'))
		{
			$rendered_uneditable = $session->get('rendered_uneditable', array(),'flexicontent');
			$hasTmpEdit = !empty($record->id) && !empty($rendered_uneditable[$record->id]);  // editable temporarily
			$hasCoupon = !empty($record->id) && !empty($rendered_uneditable[$record->id]) && $rendered_uneditable[$record->id] == 2;  // editable temporarily via coupon
		}

		if ($hasTmpEdit)
		{
			return true;
		}

		// Get "edit items" permission on the type of the item
		// NOTE: these always return true. A type has no such permission, it restricts the creation of its items only
		// (see FlexicontentHelperPerm::checkTypeAccess): the permissions of the item and of its category decide
		$hasTypeEdit    = !$record->type_id ? true : FlexicontentHelperPerm::checkTypeAccess($record->type_id, 'core.edit');
		$hasTypeEditOwn = !$record->type_id ? true : FlexicontentHelperPerm::checkTypeAccess($record->type_id, 'core.edit.own');
		if (!$hasTypeEdit && !$hasTypeEditOwn) return false;

		// Existing item, use item specific permissions
		if (!empty($record->id))
		{
			if (!empty($user->guest) && $this->type_alias === 'com_content.article'
				&& !FlexicontentHelperPerm::itemActionsPossible(['core.edit', 'core.edit.own'], $user)) return false;

			$asset = $this->type_alias . '.' . $record->id;
			$allowed =
				($hasTypeEdit && $user->authorise('core.edit', $asset)) ||
				($hasTypeEditOwn && $user->authorise('core.edit.own', $asset) && ($isOwner || $hasCoupon));  // hasCoupon acts as item owner
		}

		// *** New item *** ... edit should not be used on new item, always return false
		else
		{
			$allowed = false;
		}

		return $allowed;
	}


	/**
	 * True when a save of this existing item by the current user waits for approval: versioning is on, the item is
	 * not a draft or a pending one, and the user may neither change its state nor have changes approved automatically
	 *
	 * @return	boolean
	 */
	public function saveNeedsApproval($record = null)
	{
		$record = $record ?: $this->_record;

		if (!$record || empty($record->id) || in_array((int) $record->state, array(-3, -4), true))
		{
			return false;
		}
		$cparams = $this->_cparams ?: \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

		return $cparams->get('use_versioning', 1)
			&& !$this->canEditState($record)
			&& !\Joomla\CMS\Factory::getApplication()->getIdentity()->authorise('flexicontent.autoapprovechanges', 'com_flexicontent');
	}


	/**
	 * True when the translation links that the form posted are not the ones that are stored for the item
	 *
	 * @param   int     $item_id   The item
	 * @param   string  $language  The language of the item (its own entry in the posted links does not count)
	 * @param   mixed   $posted    The posted links: language tag => item id, empty for none
	 */
	protected function postedAssociationsDiffer($item_id, $language, $posted)
	{
		if (!flexicontent_db::useAssociations())
		{
			return false;
		}

		$db     = $this->_db;
		$stored = $db->setQuery('SELECT c.language, k.id'
			. ' FROM #__associations AS a'
			. ' JOIN #__associations AS k ON k.' . $db->qn('key') . ' = a.' . $db->qn('key') . ' AND k.context = a.context'
			. ' JOIN #__content AS c ON c.id = k.id'
			. ' WHERE a.id = ' . (int) $item_id . ' AND a.context = ' . $db->quote('com_content.item') . ' AND k.id <> ' . (int) $item_id
		)->loadAssocList('language', 'id');

		$posted = array_filter(array_map('intval', array_filter((array) $posted, 'is_scalar')));
		unset($posted[$language]);
		$stored = array_map('intval', $stored);
		ksort($posted);
		ksort($stored);

		return $posted !== $stored;
	}


	/**
	 * Method to check if the user can edit record 's state
	 *
	 * @return	boolean	True on success
	 *
	 * @since	3.2.0
	 */
	public function canEditState($record = null, $user = null)
	{
		$record  = $record ?: $this->_record;
		$user    = $user ?: \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$isOwner = !empty($record->created_by) && ( $record->created_by == $user->get('id') );

		$hasCoupon = false;
		if ($session->has('rendered_uneditable', 'flexicontent'))
		{
			$rendered_uneditable = $session->get('rendered_uneditable', array(),'flexicontent');
			$hasCoupon = !empty($record->id) && !empty($rendered_uneditable[$record->id]) && $rendered_uneditable[$record->id] == 2;  // editable temporarily via coupon
		}

		// Get "edit items state" permission on the type of the item
		// NOTE: these always return true, a type has no such permission (see FlexicontentHelperPerm::checkTypeAccess)
		$hasTypeEditState    = !$record->type_id ? true : FlexicontentHelperPerm::checkTypeAccess($record->type_id, 'core.edit.state');
		$hasTypeEditStateOwn = !$record->type_id ? true : FlexicontentHelperPerm::checkTypeAccess($record->type_id, 'core.edit.state.own');
		if (!$hasTypeEditState && !$hasTypeEditStateOwn) return false;

		// Existing item, use item specific permissions
		if (!empty($record->id))
		{
			if (!empty($user->guest) && $this->type_alias === 'com_content.article'
				&& !FlexicontentHelperPerm::itemActionsPossible(['core.edit.state', 'core.edit.state.own'], $user)) return false;

			$asset = $this->type_alias . '.' . $record->id;
			$allowed =
				($hasTypeEditState && $user->authorise('core.edit.state', $asset)) ||
				($hasTypeEditStateOwn && $user->authorise('core.edit.state.own', $asset) && ($isOwner || $hasCoupon));  // hasCoupon acts as item owner
		}

		// *** New item *** (NOTE: VALIDATION should be done again during item creation !!)
		elseif ( !empty($record->catid) )
		{
			// New item with main category set, use category ACL
			$cat_asset = 'com_content.category.' . (int) $record->catid;
			$allowed =
				($hasTypeEditState && $user->authorise('core.edit.state', $cat_asset)) ||
				($hasTypeEditStateOwn && $user->authorise('core.edit.state.own', $cat_asset) && $isOwner);
		}
		else
		{
			// New item  without main category set, use general edit.state/edit.state.own permissions
			$allowed =
				($hasTypeEditState && $user->authorise('core.edit.state', 'com_flexicontent')) ||
				($hasTypeEditStateOwn && $user->authorise('core.edit.state.own', 'com_flexicontent'));
		}

		return $allowed;
	}


	/**
	 * Method to check if the user can delete the record
	 *
	 * @return	boolean	True on success
	 *
	 * @since	3.2.0
	 */
	public function canDelete($record = null)
	{
		$record  = $record ?: $this->_record;
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$isOwner = !empty($record->created_by) && ( $record->created_by == $user->get('id') );

		// Existing item, use item specific permissions
		if (!empty($record->id))
		{
			if (!empty($user->guest) && $this->type_alias === 'com_content.article'
				&& !FlexicontentHelperPerm::itemActionsPossible(['core.delete', 'core.delete.own'], $user)) return false;

			$asset = $this->type_alias . '.' . $record->id;
			$allowed = $user->authorise('core.delete', $asset) || ($user->authorise('core.delete.own', $asset) && $isOwner);
		}

		// Delete should not be used only on existing records, always return false
		else
		{
			$allowed = false;
		}

		return $allowed;
	}


	/**
	 * Method to check if the user can edit record 's state
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	3.2.0
	 */
	function canView($record=null)
	{
		$record = $record ?: $this->_record;
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$isOwner = !empty($this->_record->created_by) && $this->_record->created_by == $user->get('id');

		// The access filter has been set, we already know current user can view this item or we should not check access
		if ($this->getState('filter.access'))
		{
			return true;
		}

		// The access filter has not been set, we will set access flag(s) if not set already the layout takes some responsibility for display of limited information,
		$groups = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->get('id'));

		if ( !isset($record->has_item_access) )
		{
			$record->has_item_access = in_array($record->access, $groups);
		}

		if ( !isset($record->has_mcat_access) )
		{
			$no_mcat_info = $record->catid == 0 || !isset($record->category_access) || $record->category_access === null;
			$record->has_mcat_access = $no_mcat_info || in_array($record->category_access, $groups);
		}

		if ( !isset($record->has_type_access) )
		{
			$no_type_info = $this->_typeid == 0 || !isset($record->type_access) || $record->type_access === null;
			$record->has_type_access = $no_type_info || in_array($record->type_access, $groups);
		}

		return $record->has_item_access && $record->has_mcat_access && $record->has_type_access;
	}


	/**
	 * Method to do some record / data preprocessing before call \Joomla\CMS\Table\Table::bind()
	 *
	 * Note. Typically called inside this MODEL 's store()
	 *
	 * @param   object     $record   The record object
	 * @param   array      $data     The new data array
	 *
	 * @since	3.2.0
	 */
	protected function _prepareBind($record, & $data)
	{
		// Call parent class bind preparation
		parent::_prepareBind($record, $data);
	}


	/**
	 * Method to do some work after record has been stored
	 *
	 * Note. Typically called inside this MODEL 's store()
	 *
	 * @param   object     $record   The record object
	 * @param   array      $data     The new data array
	 *
	 * @since	3.2.0
	 */
	// TODO add call of this method, currently unused
	protected function _afterStore($record, & $data)
	{
		parent::_afterStore($record, $data);
	}


	/**
	 * Method to do some work after record has been loaded via \Joomla\CMS\Table\Table::load()
	 *
	 * Note. Typically called inside this MODEL 's store()
	 *
	 * @param	object   $record   The record object
	 *
	 * @since	3.2.0
	 */
	protected function _afterLoad($record)
	{
		parent::_afterLoad($record);

		// ***
		// *** Retrieve item properties not defined in the model's CLASS (if not already popuplated)
		// ***

		$public_acclevel = 1;


		// ***
		// *** Item's access level data (its title, e.g. title: 'Public')
		// ***

		if ( !$record->access )
		{
			$record->access_level = '';
		}
		else if ( !isset($record->access_level) )
		{
			$query = 'SELECT title FROM #__viewlevels WHERE id = '. (int) $record->access;
			$this->_db->setQuery($query);
			$record->access_level = $this->_db->loadResult();
		}


		// ***
		// *** Get category data for the item's main category, access is used later to determine viewing of the item
		// ***

		if ( !$record->catid )
		{
			$record->categoryslug    = '';
			$record->category_access = $public_acclevel;
		}
		else if ( !isset($record->category_access) || !isset($record->categoryslug) )
		{
			$query = 'SELECT id, title, access FROM #__categories WHERE id = '. (int) $record->catid;
			$cat = $this->_db->setQuery($query)->loadObject();
			$record->categoryslug    = $cat ? $cat->id . ':' . $cat->title : '';
			$record->category_access = $cat ? $cat->access : $public_acclevel;
		}
		// Force to public access if category access level is empty
		$record->category_access = !empty($record->category_access) ? $record->category_access : $public_acclevel;


		// ***
		// *** Item's slug
		// ***

		$record->slug = isset($record->slug) ? $record->slug : $record->id . ':' . $record->alias ;


		// ***
		// *** Get type data for the item's type, access is used later to determine viewing of the item
		// ***

		if ( !$record->type_id )
		{
			$record->typename    = '';
			$record->typealias   = '';
			$record->type_access = '';
		}
		else if ( !isset($record->type_access) || !isset($record->typename) || !isset($record->typealias) )
		{
			$query = 'SELECT name, alias, access FROM #__flexicontent_types WHERE id = '. (int) $record->type_id;
			$type = $this->_db->setQuery($query)->loadObject();
			$record->typename    = $type ? $type->name : '';
			$record->typealias   = $type ? $type->alias : '';
			$record->type_access = $type ? $type->access : $public_acclevel;
		}
		// Force to public access if type access level is empty
		$record->type_access = !empty($record->type_access) ? $record->type_access : $public_acclevel;


		// ***
		// *** Get rating data
		// ***

		if (!$record->id)
		{
			$record->rating_count = 0;
			$record->rating       = 0;
			$record->score        = 0;
		}
		elseif (!isset($record->rating_count) || !isset($record->rating) || !isset($record->score))
		{
			// No item of the site has votes, or the voting field is unpublished: no rating data to query
			if (!FlexicontentFields::_hasItemData('votes'))
			{
				$rating_data = null;
			}
			else
			{
				$rating_resolution = (int)$this->getVotingResolution();

				// Get category access for the item's main category, used later to determine viewing of the item
				$query = 'SELECT '
					.' v.rating_count as rating_count, ROUND( v.rating_sum / v.rating_count ) AS rating, ((v.rating_sum / v.rating_count)*'.(100 / $rating_resolution).') as score'
					.' FROM #__content_rating AS v WHERE v.content_id = '. (int) $record->id
					;
				$this->_db->setQuery($query);
				$rating_data = $this->_db->loadObject();
			}
			$record->rating_count = !$rating_data ? 0 : $rating_data->rating_count;
			$record->rating       = !$rating_data ? 0 : $rating_data->rating;
			$record->score        = !$rating_data ? 0 : $rating_data->score;
		}


		// ***
		// *** Retrieve Creator (owner) data (e.g. name and email used to display the gravatar)
		// ***

		// For new item, if creator id is empty, then set it to current user id
		if ( !$record->id && !$record->created_by )
		{
			$record->created_by = \Joomla\CMS\Factory::getApplication()->getIdentity()->id;
		}

		if ( !$record->created_by )
		{
			$record->creator      = '';
			$record->creatoremail = '';
			$record->author = & $record->creator;  // an alias
		}
		else if ( !isset($record->creator) || !isset($record->creatoremail) || !isset($record->author) )
		{
			$query = 'SELECT name, email FROM #__users WHERE id = '. (int) $record->created_by;
			$creator = $this->_db->setQuery($query)->loadObject();
			$record->creator      = $creator ? $creator->name : '';
			$record->creatoremail = $creator ? $creator->email : '';
			$record->author = & $record->creator;  // an alias
		}


		// ***
		// *** Retrieve Last modifier data
		// ***

		if ($record->created_by == $record->modified_by)
		{
			$record->modifier = $record->creator;
			$record->modifieremail = $record->creatoremail;
		}

		if ( !$record->modified_by )
		{
			$record->modifier = '';
			$record->modifieremail = '';
		}
		else if ( !isset($record->modifier) || !isset($record->modifieremail) )
		{
			$query = 'SELECT name, email FROM #__users WHERE id = '. (int) $record->modified_by;
			$modifier = $this->_db->setQuery($query)->loadObject();
			$record->modifier      = $modifier ? $modifier->name : '';
			$record->modifieremail = $modifier ? $modifier->email : '';
		}


		// Clear modified Date, if it is an empty "DB-null" date
		if ($record->modified == $this->_db->getNulldate())
		{
			$record->modified = null;
		}


		// ***
		// *** Detect if current version doesnot exist in version table and add it !!! e.g. after enabling versioning
		// ***

		if ( $this->_cparams->get('use_versioning', 1) && $record->id && $record->current_version > $record->last_version )
		{
			require_once(JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent'.DS.'models'.DS.'flexicontent.php');
			$fleximodel = new FlexicontentModelFlexicontent();
			$fleximodel->addCurrentVersionData($record->id);
			$record->last_version = $record->last_version = $record->current_version;
		}
	}


/**
     * Method to sync FLEXIcontent item's tags with their respective Joomla article tags
     *
     * @return   void
     *
     * @since   3.3.0
     */
    protected function syncJTagAssignments($fctags, $pks, $contexts, $replaceTags = true, $checkACL = true)
    {
        // Force le type booléen immédiatement pour satisfaire la stricte conformité de Joomla 6
        $replaceTags = (bool) $replaceTags;

        // Make sure re-usable member properties have been initialized
        $this->initBatch();

        $jtag_ids = array();
        $jtags = $this->createFindJoomlaTags($fctags, true, $indexCol = 'id');

        foreach($jtags as $fctag_id => $jtag)
        {
            $fctags[$fctag_id]->jtag_id_new = $jtag ? $jtag->id : 0;

            /**
             * Warning ... the TagsHelper method expects that Tag Ids are 'STRING' type ! or if we want to pass tag
             * titles of existing tags, ... we need to prefix them with '#new#' to avoid being interpreted as Tag Ids
             */
            if ($jtag)
            {
                $jtag_ids[] = (string) $jtag->id;
            }

            $DEBUG_fctag_TO_jtag[$fctag_id] = $jtag ? $jtag->id : 0;
        }

        if (!empty($this->debug_tags))
        {
            echo '<b>' . __FUNCTION__ . '()</b><blockquote>'
                . (count($jtags) ?
                    ' FCTAG to JTAG ids: ' . print_r($DEBUG_fctag_TO_jtag, true) . '<br>'
                        . ' Assigning Joomla Tags to item ' . reset($pks)
                    : ' Deleting Joomla Tags assignments of item ' . reset($pks)
                ) . '</blockquote>';
        }

        foreach ($pks as $pk)
        {
            if (!$checkACL || $this->user->authorise('core.edit', $contexts[$pk]))
            {
                $this->table->reset();
                $this->table->load($pk);

                // An empty replacement must clear the existing Joomla assignments.
                // SetNewTags can skip an empty list when no store set tagsChanged.
                if (FLEXI_J40GE && !$jtag_ids && $replaceTags)
                {
                    $tagsHelper = $this->table->getTagsHelper();

                    if (!$tagsHelper || !$tagsHelper->deleteTagData($this->table, $pk))
                    {
                        $this->setError($this->table->getError());

                        return false;
                    }

                    continue;
                }

                // Joomla 6 : On injecte la propriété dans l'objet Table car le plugin Taggable l'y cherche
                $this->table->replaceTags = $replaceTags;
                
                // Optionnel mais recommandé : injecter les tags dans l'objet table pour le Helper
                $this->table->newTags = $jtag_ids;

                // Add new tags, keeping existing ones
                if (FLEXI_J40GE)
                {
                    $setTagsEvent = \Joomla\CMS\Event\AbstractEvent::create(
                        'onTableSetNewTags',
                        array(
                            'subject'     => $this->table,
                            'newTags'     => $jtag_ids,
                            'replaceTags' => $replaceTags,
                            // Joomla 6 passes it to TagsHelper::postStore(..., bool $remove): null is a TypeError there
                            'removeTags'  => false,
                        )
                    );

                    // On force l'argument dans l'événement pour être certain qu'il ne soit pas NULL
                    $setTagsEvent->setArgument('replaceTags', $replaceTags);

                    try
                    {
                        $this->table->getDispatcher()->dispatch('onTableSetNewTags', $setTagsEvent);
                    }
                    catch (\Throwable $e) // Utilisation de Throwable pour capturer les erreurs de type PHP 8
                    {
                        $this->setError('Joomla Tags Error: ' . $e->getMessage());

                        return false;
                    }
                }
                else
                {
                    if (!$jtag_ids)
                    {
                        $this->tagsObserver->onBeforeDelete($this->table->id);
                    }
                    else
                    {
                        $result = $this->tagsObserver->setNewTags($jtag_ids, $replaceTags);

                        if (!$result)
                        {
                            $this->setError($this->table->getError());

                            return false;
                        }
                    }
                }
            }
            else
            {
                $this->setError(\Joomla\CMS\Language\Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));

                return false;
            }
        }

        // Clean the cache
        $this->cleanCache(null, 0);
        $this->cleanCache(null, 1);
    }


	/**
	 * Method to update mapping of FLEXIcontent tags to their respective Joomla tags
	 *
	 * @return  void
	 *
	 * @since   3.3.0
	 */
	protected function updateJTagMappings($fctags)
	{
		$i = 0;
		$query_vals = array();

		foreach($fctags as $fctag)
		{
			if ($fctag->jtag_id_new != $fctag->jtag_id)
			{
				$fctag->jtag_id = $fctag->jtag_id_new;

				$query_vals[$fctag->id] = ' WHEN ' . $fctag->id . ' THEN ' . $this->_db->Quote((int) $fctag->jtag_id);

				$DEBUG_fctag_TO_jtag[$fctag->id] = $fctag->jtag_id;
			}
			unset($fctag->jtag_id_new);
			$i++;
		}

		echo empty($this->debug_tags) ? null : '<b>' . __FUNCTION__ . '()</b><blockquote> '
			. (count($query_vals)
				? ' FCTAG to JTAG ids: ' . print_r($DEBUG_fctag_TO_jtag, true) . '<br>'
					. ' -- Setting jtag_id column OF __flexicontent_tags TABLE'
				: ' no need to update <b>jtag_id</b> column OF __flexicontent_tags TABLE '
			)  . '</blockquote>';

		if (count($query_vals))
		{
			$query 	= 'UPDATE #__flexicontent_tags SET jtag_id = CASE id '
				. implode(' ', $query_vals)
				. ' END '
				. ' WHERE id IN (' . implode(',', array_keys($query_vals)) . ')'
				;
			$this->_db->setQuery($query)->execute();
		}
	}


	/**
	 * Method to populate respective Joomla Tag data for a given array of FC tags
	 *
	 * @param   array   $fctags      The array of FC Tags
	 *
	 * @return  array   The array of FC Tags that was provided
	 *
	 * @since   3.3.0
	 */
	protected function loadJoomlaTagsData(& $fctags)
	{
		if (empty($fctags))
		{
			return $fctags;
		}

		$jtag_ids = array();

		foreach ($fctags as $fctag)
		{
			if ((int) $fctag->jtag_id)
			{
				$jtag_ids[] = (int) $fctag->jtag_id;
			}
		}

		if ($jtag_ids)
		{
			$query = $this->_db->getQuery(true)
				->select('*')
				->from('#__tags')
				->where('id IN (' . implode(', ', $jtag_ids) . ')');
			$jtags = $this->_db->setQuery($query)->loadObject('id');

			foreach ($fctags as $fctag)
			{
				$fctag->jtag = isset($jtags[$fctag->jtag_id])
					? $jtags[$fctag->jtag_id]
					: null;
			}
		}

		return $fctags;
	}


	/**
	 * Find Joomla tags when given respective FC tags, creating them if they do not exist
	 *
	 * @param   array   $tags       Tags text array from the field
	 * @param   array   $checkACL   Flag to indicate if tag creation ACL should be used
	 * @param   string  $indexCol   Tag table column (name) whose value to use for indexing the return array
	 *
	 * @return  array   An array of tag data (or null tag data), indexed by the value of the given tag column
	 *
	 * @since   3.3.0
	 */
	public function createFindJoomlaTags($tags, $checkACL = true, $indexCol = 'id')
	{
		return flexicontent_db::createFindJoomlaTags($tags, $checkACL, $indexCol);
	}


	/**
	 * Find FC tags when given respective Joomla tags, creating them if they do not exist
	 *
	 * @param   array   $tags       Tags text array from the field
	 * @param   array   $checkACL   Flag to indicate if tag creation ACL should be used
	 * @param   string  $indexCol   Tag table column (name) whose value to use for indexing the return array
	 *
	 * @return  array   An array of tag data (or null tag data), indexed by the value of the given tag column
	 *
	 * @since   3.3.0
	 */
	public function createFindFcTags($tags, $checkACL = true, $indexCol = 'id')
	{
		$newTags = array();

		if (empty($tags))
		{
			return $newTags;
		}

		// We will use the tags table to store them
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_tags.php';
		$__fcTableDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$tagTable = new flexicontent_tags($__fcTableDb);
		$canCreate = FlexicontentHelperPerm::getPerm()->CanTags;

		foreach ($tags as $key => $tag)
		{
			$tagText = $tag->title;

			$loaded = false;

			// Clear old data if exist
			$tagTable->reset();

			// (A) Try to load the selected tag via id
			if ($tag->fctag_id && $tagTable->load((int) $tag->fctag_id))
			{
				$loaded = true;
			}

			// (B) Try to load the selected tag via title
			elseif ($tagTable->load(array('name' => $tagText)))
			{
				$loaded = true;
			}

			// (C) Create the tag if we are allowed to do it
			else
			{
				if ($checkACL && !$canCreate)
				{
					$newTags[$tag->{$indexCol}] = null;
					continue;
				}

				// Set title then call check() method to auto-create an alias
				$tagTable->name = $tagText;
				$tagTable->check();

				// (C) Try to load the selected tag, via auto-created alias
				if ($tagTable->alias && $tagTable->load(array('alias' => $tagTable->alias)))
				{
					$loaded = true;
				}

				// (D) Tag not found. Create a new tag at top-level with language 'ALL', with public access
				else
				{
					// Prepare tag data
					$tagTable->id = 0;
					$tagTable->name = $tagText;
					$tagTable->jtag_id = $tag->id;
					$tagTable->published = 1;

					// Try to store tag
					if ($tagTable->check())
					{
						if ($tagTable->store())
						{
							$loaded = true;
						}
					}
				}
			}

			if ($loaded)
			{
				if (!$tagTable->jtag_id)
				{
					$tagTable->jtag_id = $tag->id;
					$tagTable->store();
				}

				$newTags[$tag->{$indexCol}] = (object) array(
					'id' => (int) $tagTable->id,
					'title' => $tagTable->name,
					'alias' => $tagTable->alias
				);
			}
			else
			{
				$newTags[$tag->{$indexCol}] = null;
			}
		}

		return $newTags;
	}


	/**
	 * Method to get an array of the Joomla tags assigned to an item, optionally retrieving the tag data.
	 *
	 * @param   string   $contentType  Content type alias. Dot separated.
	 * @param   integer  $id           Id of the item to retrieve tags for.
	 * @param   boolean  $getTagData   If true, data from the tags table will be included, defaults to true.
	 *
	 * @return  array    Array of of tag objects
	 *
	 * @since   3.3.0
	 */
	public function getJTagsAssignments($contentType = null, $id = 0, $getTagData = true)
	{
		$this->initBatch();
		$db = $this->_db;

		$contentType = $contentType ?: $this->type_alias;
		$id = (int) ($id ?: $this->_id);

		// Create the query
		$query = $db->getQuery(true)
			->select('m.tag_id, ft.id AS fctag_id')
			->from('#__contentitem_tag_map AS m ')
			->join('INNER', '#__tags AS t ON m.tag_id = t.id')
			->join('LEFT', '#__flexicontent_tags AS ft ON ft.jtag_id = t.id')
			->where(array(
				'm.type_alias = ' . $db->quote($contentType),
				'm.content_item_id = ' . (int) $id,
			));

		if ($getTagData)
		{
			$query->select('t.*');
		}

		return $db->setQuery($query)->loadObjectList();
	}


	/**
	 * Method to merge Joomla tags assignments of an item, to existing FC tag assignments of the item, finding / creating / mapping respective FC tags as needed
	 *
	 * @param   array    $item       The FC item object
	 * @param   array    $jtags      The Joomla tags assigned to the item
	 *
	 * @return  array    Array all FC tags assigned to the item after merging Joomla tag assignments
	 *
	 * @since   3.3.0
	 */
	public function mergeJTagsAssignments($item = null, $jtags = null, $replaceTags = false)
	{
		$db = $this->_db;

		$item = $item ?: $this->_record;
		$jtags = $jtags !== null
			? $jtags
			: $this->getJTagsAssignments();

		// Find / Create respective fc tags
		$fctags = $this->createFindFcTags($jtags, $_checkACL = false, $_indexCol = 'id');

		$old_tags = array_flip($item->tags);
		$new_tags = array();

		// Find which tags are not already assigned to given FC item, or add them all if replacing existing ones
		foreach ($fctags as $fctag)
		{
			if ($replaceTags || !isset($old_tags[$fctag->id]))
			{
				$new_tags[] = $fctag->id;
			}
		}

		echo empty($this->debug_tags) ? null : '<b>' . __FUNCTION__ . '()</b><blockquote>'
			. ' EXISTING fctag_ids  = ' . print_r($old_tags, true) . '<br>'
			. ' EXTRA fctag_ids due to JTags = ' . print_r($new_tags, true)
			. '</blockquote>';


		// Only update FC tag relations in DB if we have new tags
		if (count($new_tags) || $replaceTags)
		{
			$tags = array_flip($new_tags);
			$this->saveFcTagsAssignments($new_tags, $item->id, $replaceTags);

			// Add the new assignment to the already loaded FC item
			foreach($new_tags as $fctag_id)
			{
				$item->tags[] = $fctag_id;
			}
		}

		return $new_tags;
	}



	/**
	 * Method to save Joomla tags when given existing Joomla tags assigned to an item
	 *
	 * @param   array     $tags       The FC tag ids to be assigned to the item
	 * @param   integer   $id         The FC item id
	 * @param   boolean   $replace    Indicates that old tags needed to be deleted (being replaced)
	 *
	 * @return  void
	 *
	 * @since   3.3.0
	 */
	public function saveJTagsAssignments($fctag_ids, $id = null, $checkACL = true)
	{
		$id = (int) ($id ?: $this->_id);

		// Make sure re-usable member properties have been initialized
		$this->initBatch();
		$asset = $this->type_alias . '.' . $id;

		// Create the tags helper instance will update the Joomla tags of the article, using the given tags observer instance
		if (!FLEXI_J40GE)
		{
			$this->createTagsHelper($this->tagsObserver, $this->type, $id, $this->type_alias, $this->table);
		}

		// Load data of FLEXIcontent tags
		$fctags = $this->getTagsByIds($fctag_ids);
		echo empty($this->debug_tags) ? null : '<b>' . __FUNCTION__ . '()</b><blockquote> '
			. ' -- fctag_ids: ' . print_r($fctag_ids, true) . '<br>'
			. ' -- CALLING -- <u>syncJTagAssignments</u>(fctags) -- TO save <b>JTAG assignments</b> for item ' . $id . '<br>'
			. ' -- CALLING -- <u>updateJTagMappings</u>(fctags) -- TO update <b>jtag_id</b> column of TBL \'flexicontent_tags\'<br>'
			. '</blockquote>';

		// Sync the tags assignments
		$this->syncJTagAssignments($fctags, array($id), array($id => $asset), true, $checkACL);

		// Update (if needed) mappings of FLEXIcontent tags to Joomla tags
		$this->updateJTagMappings($fctags);
	}


	/**
	 * Method to save FC tags assigned to an item when given an array of FC tags Ids
	 *
	 * @param   array     $tags       The FC tag ids to be assigned to the item
	 * @param   integer   $id         The FC item id
	 * @param   boolean   $replace    Indicates that old tags needed to be deleted (being replaced)
	 *
	 * @return  void
	 *
	 * @since   3.3.0
	 */
	public function saveFcTagsAssignments($tags, $id = null, $replaceTags = true)
	{
		$db = $this->_db;
		$id = (int) ($id ?: $this->_id);

		// Delete old tag relations
		if ($replaceTags)
		{
			$query = 'DELETE FROM #__flexicontent_tags_item_relations'
				. ' WHERE itemid = ' . (int) $id
				;
			$db->setQuery($query)->execute();
		}

		echo empty($this->debug_tags) ? null : '<b>' . __FUNCTION__ . '()</b><blockquote> tags: ' . print_r($tags, true) . '</blockquote>';

		$tag_vals = array();
		foreach($tags as $tagid)
		{
			$tag_vals[] = '(' . (int) $tagid . ',' . (int) $id . ')';
		}

		// Store the new tag relations
		if (count($tag_vals))
		{
			// If replacing Tags then it is safe to use 'INSERT' otherwise avoid duplicate errors using the slower 'REPLACE'
			$query = ($replaceTags ? 'INSERT' : 'REPLACE')
				. ' INTO #__flexicontent_tags_item_relations'
				. ' (tid, itemid)'
				. ' VALUES ' . implode(',', $tag_vals)
				;
			$db->setQuery($query)->execute();
		}
	}


	/**
	 * Method to handle partial form data
	 *
	 * @param   \Joomla\CMS\Form\Form   $form   A \Joomla\CMS\Form\Form object.
	 * @param   mixed   $data   The data expected for the form.
	 *
	 * @return  void
	 *
	 * @since   3.3.0
	 */
	protected function handlePartialForm($form, & $data)
	{
		$app    = \Joomla\CMS\Factory::getApplication();
		$isSite = $app->isClient('site');
		$CFGsfx = $isSite ? '_fe' : '_be';

		if (empty($this->_record) || empty($this->_record->parameters))
		{
			return;
		}

		foreach($this->mergeableGroups as $grp_name)
		{
			if ($grp_name === 'metadata')
			{
				if ($this->_record->parameters->get('usemetadata' . $CFGsfx, ($isSite ? 1 : 2)) < 1)
				{
					// Unset so that they will not be used during binding
					unset($data['metakey']);
					unset($data['metadesc']);
				}

				if ($this->_record->parameters->get('usemetadata' . $CFGsfx, ($isSite ? 1 : 2)) < 2)
				{
					// Set to false to indicate maintaining DB value
					foreach ($form->getGroup($grp_name) as $field)
					{
						$data[$grp_name][$field->fieldname] = false;
					}
				}

				continue;
			}

			foreach ($form->getFieldsets($grp_name) as $fsname => $fieldSet)
			{
				$skip = ($fsname === 'params-basic' && $this->_record->parameters->get('usedisplaydetails' . $CFGsfx, ($isSite ? 0 : 2)) < 1)
					|| ($fsname === 'params-advanced' && $this->_record->parameters->get('usedisplaydetails' . $CFGsfx, ($isSite ? 0 : 2)) < 2)
					|| ($fsname === 'params-seoconf' && $this->_record->parameters->get('useseoconf' . $CFGsfx, ($isSite ? 0 : 1)) < 1)
					|| ($fsname === 'themes' && $this->_record->parameters->get('selecttheme' . $CFGsfx, ($isSite ? 0 : 1)) < 1)
					;

				// Check for values that were posted individually and do not skipped them, e.g. comments in params-advanced
				$individual_params = array();
				if ($fsname === 'params-advanced' && (int) $this->_record->parameters->get('allowdisablingcomments' . $CFGsfx, 1))
				{
					$individual_params['comments'] = isset($data[$grp_name]['comments']) ? $data[$grp_name]['comments'] : false;
				}

				if ($skip)
				{
					// Set to false to indicate maintaining DB value
					foreach ($form->getFieldset($fsname) as $field)
					{
						$data[$grp_name][$field->fieldname] = false;
					}

					// Check for values that were posted individually and do not skipped them
					foreach ($individual_params as $field_name => $field_value)
					{
						$data[$grp_name][$field_name] = $field_value;
					}
				}
			}
		}
	}


	/**
	 * Create a \Joomla\Registry\Registry object checking for legacy bug of bad parameter merging code in during model saving
	 */
	private function _new_JRegistry($params)
	{
		if (!is_object($params))
		{
			$params = new \Joomla\Registry\Registry($params);
		}

		$attribs = $params->toArray();
		$err = false;

		foreach ($attribs as $i => $v)
		{
			if ($v === false)
			{
				unset($attribs[$i]);
				$err = true;
			}
		}

		if ($err || !is_object($params))
		{
			$params = new \Joomla\Registry\Registry($attribs);
		}

		return $params;
	}


	/**
	 * Re-add possibly modified main category to the multi-categories after events like:
	 *   onContentBeforeSave, onBeforeSaveField, onAllFieldsPostDataValidated, etc
	 *
	 * @param   array     $data         The form data by reference
	 * @param   object    $item         The item record
	 * @param   boolean   $save_catid   Indicates to save (remember) the current catid till next method call
	 *
	 * @return  void
	 *
	 * @since   3.4.0
	 */
	private function _update_mcats(&$data, $item, $save_catid = false)
	{
		static $main_catids = array();

		// Store current main category
		if ($save_catid)
		{
			$main_catids[$item->id] = $item->catid;
		}

		// Store update categories array
		else
		{
			$catid_before_events = $main_catids[$item->id];

			$item->catid   = (int) $item->catid;
			$data['catid'] = $item->catid;

			$cats_indexed = array_flip($data['categories']);
			unset($cats_indexed[$catid_before_events]);
			$cats_indexed[$item->catid] = 1;

			$data['categories'] = array_keys($cats_indexed);
		}
	}
}
