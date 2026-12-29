<?php
/**
 * @version 1.5 stable $Id: category.php 1959 2014-09-18 00:15:15Z ggppdk $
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

// no direct access
defined( '_JEXEC' ) or die( 'Restricted access' );

use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;


/**
 * FLEXIcontent Component Model
 *
 * @package Joomla
 * @subpackage Flexicontent
 * @since		1.0
 */
class FlexicontentModelCategory extends \Joomla\CMS\MVC\Model\BaseDatabaseModel {
	public $mergeMenuParams = false;
	/**
	 * Category id
	 *
	 * @var int
	 */
	var $_id = null;

	/**
	 * Category ids (multiple category view)
	 *
	 * @var int
	 */
	var $_ids = array();

	/**
	 * Excluded category ids (used by AUTHOR layout), their descendants are excluded too
	 *
	 * @var array
	 */
	var $_excl_ids = array();

	/**
	 * Category properties
	 *
	 * @var object
	 */
	var $_category = null;

	/**
	 * Array of sub-categories data
	 *
	 * @var mixed
	 */
	var $_childs = null;

	/**
	 * Template configuration name (layout)
	 *
	 * @var int
	 */
	var $_clayout = null;

	/**
	 * Array of peer-categories data
	 *
	 * @var mixed
	 */
	var $_peers = null;

	/**
	 * Category/Subcategory (current page) ITEMS  (belonging to $_data_cats Categories)
	 *
	 * @var mixed
	 */
	var $_data = null;

	/**
	 * Array of subcategory ids, including category id (or ids for multi-category view) too, used to create the ITEMS list
	 * @var array
	 */
	var $_data_cats = null;

	/**
	 * Count of the total (not just current page) Category/Subcategory ITEMS
	 *
	 * @var integer
	 */
	var $_total = null;

	/**
	 * Category parameters, merged with (a) Component and (b) Current Joomla menu item
	 *
	 * @var object
	 */
	var $_params = null;

	/**
	 * Author of listed items (used by AUTHOR / MYITEMS layout)
	 *
	 * @var integer
	 */
	var $_authorid = 0;

	/**
	 * User id for favoured items (used by FAVS layout)
	 *
	 * @var integer
	 */
	var $_uid = 0;

	/**
	 * Tag id for tagged items (used by TAGS layout)
	 *
	 * @var integer
	 */
	var $_tagid = 0;

	/**
	 * Category layout
	 *
	 * @var string
	 */
	var $_layout = '';  // !! This should be empty for empty for 'category' layout

	/**
	 * Comments information for cat's items
	 *
	 * @var string
	 */
	var $_comments = null;

	/**
	 * Tag data for tagged items (used by TAGS layout)
	 *
	 * @var object
	 */
	var $_tag = null;


	/**
	 * Current / active search elements
	 *
	 * @var string
	 */
	var $_active_filts  = null;
	var $_active_search = null;
	var $_active_ai     = null;


	/**
	 * The words of the text filter that were not searched, see flexicontent_db::getFulltextSearch()
	 *
	 * @var array
	 */
	var $_ignored_words = null;


	/**
	 * Array of supported state conditions of the record
	 */
	var $supported_conditions = array(
		 1 => 'FLEXI_PUBLISHED',
		 0 => 'FLEXI_UNPUBLISHED',
		 2 => 'FLEXI_ARCHIVED',
		-2 => 'FLEXI_TRASHED'
	);

	/**
	 * Constructor
	 *
	 * @since 1.5
	 */
	public function __construct()
	{
		// Set category id and call constrcuctor
		$cid = \Joomla\CMS\Factory::getApplication()->input->get('cid', 0, 'int');

		// Catch case that 'cid' is an array (bug or not so proper url)
		$cid = is_array($cid) ? (int) reset($cid) : $cid;
		\Joomla\CMS\Factory::getApplication()->input->set('cid', $cid ?: null);

		// This will set the category id and clear all member variables
		$this->setId($cid);

		parent::__construct();

		// Populate state data, if record id is changed this function must be called again
		$this->populateRecordState();
	}


	/**
	 * Method to populate the category model state.
	 *
	 * return	void
	 * @since	1.5
	 */
	protected function populateRecordState($ordering = null, $direction = null)
	{
		$app    = \Joomla\CMS\Factory::getApplication();
		$user   = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$jinput = $app->input;
		$option = $jinput->get('option', '', 'cmd');
		$view   = $jinput->get('view', '', 'cmd');
		$p      = $option.'.'.$view.'.';

		$this->_layout = $app->input->get('layout', '', 'cmd');  // !! This should be empty for empty for 'category' layout

		// Force layout to be have proper value
		if ( $this->_layout && !in_array($this->_layout, array('favs','tags','mcats','myitems','author')) )
		{
			//JError::raiseNotice(0, "'layout' variable is ".$this->_layout.", acceptable are: 'favs','tags','mcats','myitems','author', this may be due to some 3rd party plugin");
			$this->_layout = '';
			$app->input->set('layout', '');
		}

		$this->_clayout = $jinput->get('clayout', '', 'cmd');  // !! This should be empty for using view's configured clayout (template)

		switch ($this->_layout)
		{
			case 'author':
				$this->_authorid = $jinput->get('authorid', 0, 'int');
				$this->_authorid_slug = $jinput->get('authorid', 0, 'string');

				// Optional multiple categories to include / exclude (in addition to single 'cid')
				foreach (array('cids' => '_ids', 'excl_cids' => '_excl_ids') as $_var => $_prop)
				{
					$_list = $jinput->get($_var, array(), 'array');

					if (!is_array($_list))
					{
						$_list = explode(',', preg_replace('/[^0-9,]/i', '', (string) $_list));
					}

					$this->$_prop = array_values(array_filter(array_unique(ArrayHelper::toInteger($_list))));
				}
				break;

			case 'myitems':
				$this->_authorid = $user->id;
				$this->_authorid_slug = $user->id . '-' . $user->username;
				break;

			case 'favs':
				$this->_uid = $user->id;
				break;

			case 'tags':
				$this->_tagid = $jinput->get('tagid', 0, 'int');
				$this->_tagid_slug = $jinput->get('tagid', 0, 'string');
				break;

			case 'mcats':
				$_cids = $jinput->get('cids', array(), 'array');

				if (!is_array($_cids))
				{
					$_cids = preg_replace('/[^0-9,]/i', '', (string) $_cids);
					$_cids = explode(',', $_cids);
				}

				$_cids = ArrayHelper::toInteger($_cids);
				$this->_ids = $_cids;

				// Clear category id, it is not used by this layout
				$this->_id = 0;
				break;

			default:
				if (!$this->_id) {}
				break;
		}

		// Set behaviour variables into state
		$this->setState('layout', $this->_layout);
		$this->setState('authorid', $this->_authorid);
		$this->setState('tagid', $this->_tagid);
		$this->setState('uid', $this->_uid);
		$this->setState('cids', $this->_ids);
		$this->setState('clayout', $this->_clayout);

		// Other
		//if ($this->_id) $app->setUserState( $option.'.nav_catid',  $this->_id );
		$this->setState('option', $option);

		// We set category parameters to component parameters, these will be full calculated when getCategory() is called
		$this->_params = new \Joomla\Registry\Registry();
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$this->_params->merge($cparams);


		// ***
		// *** Set state EXCEPT: limit and limitstart that will be calculated at getData()
		// *** and after getCategory() has been called thus parameters have been loaded fully
		// ***

		// Set filter order variables into state
		$this->setState('filter_order', $jinput->get('filter_order', 'i.title', 'cmd'));
		$this->setState('filter_order_Dir', $jinput->get('filter_order_Dir', 'ASC', 'cmd'));
	}


	/**
	 * Method to set the category id
	 *
	 * @access	public
	 * @param	int	category ID number
	 */
	function setId($cid)
	{
		// Set new category ID and wipe data
		if ($this->_id != $cid)
		{
			$this->_category  = null;
			$this->_childs    = null;
			$this->_data      = null;
			$this->_data_cats = null;
			$this->_total     = null;
			$this->_params    = null;
			$this->_comments  = null;
			$this->_clayout   = null;
		}

		$this->_id = $cid;
	}


	/**
	 * Method to set & override item's layout
	 *
	 * @access	public
	 * @param	int item identifier
	 */
	function setCatLayout($name=null)
	{
		$this->_clayout = $name;
		$this->setState('clayout', $this->_clayout);
	}


	/**
	 * Method to get Data
	 *
	 * @access public
	 * @return mixed
	 */
	function getData()
	{
		// Make sure category has been loaded
		$this->getCategory();

		$app = \Joomla\CMS\Factory::getApplication();

		$print_logging_info = $this->_params->get('print_logging_info');
		if ( $print_logging_info )  global $fc_run_times;


		// Get limit from http request OR use default category parameters
		$this->_listall = $app->input->get('listall', 0, 'int');
		$this->_active_limit = strlen( $app->input->get('limit', '', 'string') );
		$exportMax = (int) $this->getState('category.csv_limit', 0);
		$limit = $this->_active_limit
			? flexicontent_html::getRequestLimit($this->_params, $app->input, true, $exportMax)
			: $this->_params->get('limit');
		$this->setState('limit', $limit);


		// Allow limit zero to achieve a category view without items
		if ($limit <= 0)
		{
			$this->_data = array();
		}

		// Load the content only if has not been loaded already
		if ( $this->_data !== null )
		{
			return $this->_data;
		}


		if ( $print_logging_info )  $start_microtime = microtime(true);

		// 1, create full query: filter, ordered, limited
		$query = $this->_buildQuery();

		// Check if Text Search / Filters / AI are NOT active and special before FORM SUBMIT (per page) -limit- was configured
		// NOTE: this must run AFTER _buildQuery() !
		$use_limit_before = $app->get('flexicontent.use_limit_before_search_filt', 0);
		if ( $use_limit_before )
		{
			$limit_before = (int) $this->_params->get('limit_before_search_filt', 0);
			$limit = $limit_before;
			$app->input->set('limit', $limit);
			$this->setState('limit', $limit);
		}

		// Get limitstart, and in case limit has been changed, adjust it accordingly
		$limitstart	= $app->input->get('limitstart', $app->input->get('start', 0, 'int'), 'int');
		$limitstart = ( $limit != 0 ? (int)(floor($limitstart / $limit) * $limit) : 0 );
		// Avoid integer overflow
		if ($limitstart < 0){
			$limitstart = 0;
		}
		$this->setState('limitstart', $limitstart);

		// Make sure limitstart is set
		$app->input->set('limitstart', $limitstart);
		$app->input->set('start', $limitstart);

		$caps = $this->_getAuthorCaps();

		if ($caps)
		{
			// Author layout with limits: get all ordered ids, apply limits, then paginate the result
			$rows = flexicontent_db::directQuery($query);
			$seen = array();
			$per_cat = array();
			$all_ids = array();

			foreach ($rows as $row)
			{
				if (isset($seen[$row->id])) continue;
				if ($caps['per_cat'] && (isset($per_cat[$row->lim_catid]) ? $per_cat[$row->lim_catid] : 0) >= $caps['per_cat']) continue;

				$seen[$row->id] = 1;
				$per_cat[$row->lim_catid] = (isset($per_cat[$row->lim_catid]) ? $per_cat[$row->lim_catid] : 0) + 1;
				$all_ids[] = (int) $row->id;

				if ($caps['total'] && count($all_ids) >= $caps['total']) break;
			}

			$this->_total = count($all_ids);
			$query_ids = $limit > 0 ? array_slice($all_ids, $limitstart, $limit) : $all_ids;
		}

		else
		{
			try {
				// 2, get items, we use direct query because we don't need Joom!Fish or Falang layer at --this-- STEP
				// which may slow down the query considerably in large sites
				$query_limited = $query
					. ' LIMIT ' . $limit
					. ' OFFSET ' . $limitstart;
				$rows = flexicontent_db::directQuery($query_limited);
				$query_ids = array();
				foreach ($rows as $row) $query_ids[] = $row->id;
				//$this->_db->setQuery($query, $limitstart, $limit);
				//$query_ids = $this->_db->loadColumn();

				// 3, get current items total for pagination: every row of the list carries it (COUNT(*) OVER() in _buildQuery())
				if ($rows && isset($rows[0]->fc_list_total))
				{
					$this->_total = $rows[0]->fc_list_total;
				}

				// The caller reads no total (feeds): getTotal() still counts on demand
				elseif ($this->getState('list.no_total'))
				{
					$this->_total = null;
				}

				// No row to read it from. A page after the last one (or a limit of zero) still needs the total
				elseif ($limitstart || !$limit)
				{
					$this->_total = null;
					$this->getTotal();
				}
				else
				{
					$this->_total = 0;
				}
			}

			catch (Exception $e) {
				// 2, get items via normal joomla SQL layer
				$this->_db->setQuery($query, $limitstart, $limit);
				$query_ids = $this->_db->loadColumn();

				// 3, get current items total for pagination
				if (count($query_ids))
				{
					$this->_total = null;
					$this->getTotal();
				}
				else
				{
					$this->_total = 0;
				}
			}
		}

		// Assign total number of items found this will be used to decide whether to do item counting per filter value
		global $fc_catview;
		$fc_catview['view_total']  = $this->_total;

		// 4, get item data
		if (count($query_ids)) $query = $this->_buildQuery($query_ids);
		$_data = array();
		if (count($query_ids)) {
			$this->_db->setQuery($query);
			$_data = $this->_db->loadObjectList('id');
		}

		// 5, reorder items
		$this->_data = array();
		if ($_data) foreach($query_ids as $item_id) {
			$this->_data[] = $_data[$item_id];
		}

		// Get Original content ids for creating some untranslatable fields that have share data (like shared folders)
		flexicontent_db::getOriginalContentItemids($this->_data);

		if ( $print_logging_info ) @$fc_run_times['execute_main_query'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		// This is used in places that item data need to be retrieved again because item object was not given
		global $fc_list_items;
		foreach ($this->_data as $_item) $fc_list_items[$_item->id] = $_item;

		return $this->_data;
	}

	/**
	 * Check if the loaded list is a TAGS layout with locked filters that has no items to show: an unpublished tag,
	 * a tag without items of the locked filter value, or a page after the last one.
	 * An empty result of a text search, alpha index or of a non-locked filter is a normal page, not a missing one
	 *
	 * @return boolean
	 */
	public function isEmptyLockedTagList()
	{
		if ($this->_layout !== 'tags' || (int) $this->getState('limit') <= 0 || count($this->getData()))
		{
			return false;
		}

		$locked_ids = $this->_params->get('use_persistent_filters')
			? array_filter(array_map('intval', (array) $this->_params->get('persistent_filters', array())))
			: array();

		if (!$locked_ids)
		{
			return false;
		}

		// Text search, as it was used by the list
		global $fc_catview;
		$input = \Joomla\CMS\Factory::getApplication()->input;

		if (!empty($fc_catview['search']) || strlen($input->get('letter', '', 'string')))
		{
			return false;
		}

		foreach (array_keys($input->getArray()) as $name)
		{
			if (!preg_match('/^filter_([0-9]+)$/', $name, $matches) || in_array((int) $matches[1], $locked_ids, true))
			{
				continue;
			}

			$value = $input->get($name, '', 'raw');

			if (is_array($value) ? array_filter($value) : strlen((string) $value))
			{
				return false;
			}
		}

		return true;
	}


	/**
	 * Total nr of Categories
	 *
	 * @access public
	 * @return integer
	 */
	function getTotal()
	{
		// Lets load the total nr if it doesn't already exist
		if ($this->_total === null)
		{
			//$query = $this->_buildQuery();
			//$this->_total = (int) $this->_getListCount($query);

			$query_count = $this->_buildQuery(-1);
			$this->_db->setQuery($query_count);
			$this->_total = $this->_db->loadResult();
		}

		return $this->_total;
	}


	/**
	 * Display name of the author of the AUTHOR layout, for the page heading
	 *
	 * The name is given only for an author who has at least one item in the list of the current visitor
	 * (the configured list, before the text search and the filters of the request), and to the author himself.
	 * Any other user id gets an empty name, like a user id that does not exist, thus the layout does not tell
	 * visitors the names of accounts that have no content that the visitor may see
	 *
	 * @return string
	 */
	function getAuthorName()
	{
		if ($this->_layout !== 'author' || (int) $this->_authorid <= 0)
		{
			return '';
		}

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$is_own_page = (int) $user->id === (int) $this->_authorid;
		$listed = $is_own_page || (int) $this->getTotal() > 0;

		if (!$listed)
		{
			// The current list is empty, this may be due to the text search or the filters of the request: look at the list without them
			global $fc_catview;

			if (!empty($fc_catview['where_conf_only']) && isset($fc_catview['join_clauses']))
			{
				$query = 'SELECT 1 FROM #__flexicontent_items_tmp AS i ' . $fc_catview['join_clauses'] . $fc_catview['where_conf_only'];
				$listed = (bool) $this->_db->setQuery($query, 0, 1)->loadResult();
			}
		}

		if (!$listed)
		{
			return '';
		}

		if (!$is_own_page)
		{
			$levels = array_merge(array(0), array_map('intval', $user->getAuthorisedViewLevels()));
			$query = "SELECT id FROM #__flexicontent_fields WHERE iscore = 1 AND published = 1 AND name = 'created_by'"
				. ' AND access IN (' . implode(',', $levels) . ')';
			if (!$this->_db->setQuery($query, 0, 1)->loadResult()) return '';
		}

		$author = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById((int) $this->_authorid);

		return $author ? (string) $author->name : '';
	}


	/**
	 * Method to get the pagination object
	 *
	 * @access	public
	 * @return	string
	 */
	public function getPagination()
	{
		// Load the content if it doesn't already exist
		if (empty($this->_pagination))
		{
			$limit = (int) $this->getState('limit');
			$limitstart = (int) $this->getState('limitstart');

			//jimport('cms.pagination.pagination');
			require_once (JPATH_COMPONENT.DS.'helpers'.DS.'pagination.php');
			$this->_pagination = new FCPagination($this->getTotal(), $limitstart, $limit);
		}
		return $this->_pagination;
	}


	/**
	 * Returns category parameters (merged in order: component, menu item, category and author overidden params)
	 *
	 * @access public
	 * @return integer
	 */
	function &getParams()
	{
		return $this->_params;
	}


	/**
	 * Get item limits of AUTHOR layout: total items and items per category (0 = unlimited)
	 *
	 * @return array|false  False if no limit is configured
	 */
	function _getAuthorCaps()
	{
		if ($this->_layout != 'author')
		{
			return false;
		}

		$total   = max(0, (int) $this->_params->get('author_limit_total', 0));
		$per_cat = max(0, (int) $this->_params->get('author_limit_per_cat', 0));

		return $total || $per_cat ? array('total' => $total, 'per_cat' => $per_cat) : false;
	}


	/**
	 * Builds the query
	 *
	 * @access public
	 * @return string
	 */
	function _buildQuery( $query_ids = false, $count_total = true )
	{
		$app     = \Joomla\CMS\Factory::getApplication();
		$jinput  = $app->input;
		$option  = $this->getState('option');
		$params  = $this->_params;

		$counting = true;
		$extra_where = '';

		if ($query_ids == -1 || $query_ids == -2)
		{
			// Get FROM and JOIN SQL CLAUSES
			$fromjoin = $this->_buildItemFromJoin($counting);

			// ... count rows
			// Create sql WHERE clause
			$where = $this->_buildItemWhere('where', $counting, $extra_where);
		}

		elseif (!$query_ids)
		{
			// Get FROM and JOIN SQL CLAUSES
			$select_relevance = array();
			$fromjoin = $this->_buildItemFromJoin($counting, $select_relevance);

			// Create sql WHERE clause
			$where = $this->_buildItemWhere('where', $counting, $extra_where);

			// Create sql ORDERBY clause -and- set 'order' variable (passed by reference), that is, if frontend user ordering override is allowed
			$order = '';
			$orderby = $this->_buildItemOrderBy($order);
			$orderby_join = '';

			if ($this->_id)
			{
				// Keep the effective ordering of both levels. The token "field" alone loses
				// the column, type and direction when two menus list the same category.
				$navOrder = $order;
				$navOrder['menu'] = (int) $jinput->get('Itemid', 0, 'int');
				foreach (array(1 => '', 2 => '_2nd') as $level => $sfx)
				{
					if ($order[$level] === 'field')
					{
						$navOrder['fields'][$level] = array(
							(int) $params->get('orderbycustomfieldid' . $sfx, 0),
							(int) $params->get('orderbycustomfieldint' . $sfx, 0),
							strtoupper($params->get('orderbycustomfielddir' . $sfx, 'ASC'))
						);
					}
				}
				$app->setUserState($option . '.' . $this->_id . '.nav_orderby', $navOrder);
			}

			// Set order array (2-level) in case it is later needed
			$this->_category->_order_arr = $order;

			// Create JOIN for ordering items by a custom field (Level 1)
			if ( 'field' == $order[1] )
			{
				$orderbycustomfieldid = (int)$params->get('orderbycustomfieldid', 0);
				$orderbycustomfieldint = (int)$params->get('orderbycustomfieldint', 0);
				if ($orderbycustomfieldint === 4)
				{
					$orderby_join .= '
						LEFT JOIN (
							SELECT rf.item_id, SUM(fdat.hits) AS file_hits
							FROM #__flexicontent_fields_item_relations AS rf
							LEFT JOIN #__flexicontent_files AS fdat ON fdat.id = rf.value
					 		WHERE rf.field_id='.$orderbycustomfieldid.'
					 		GROUP BY rf.item_id
					 	) AS dl ON dl.item_id = i.id';
				}
				else $orderby_join .= ' LEFT JOIN #__flexicontent_fields_item_relations AS f ON f.item_id = i.id AND f.field_id='.$orderbycustomfieldid;
			}

			if ( 'custom:' == substr($order[1], 0, 7) )
			{
				$order_parts = preg_split("/:/", $order[1]);
				$_field_id = (int) @ $order_parts[1];
				$_o_method = @ $order_parts[2];

				if ($_field_id && count($order_parts) === 4)
				{
					if ($_o_method=='file_hits')
					{
						$orderby_join .= '
							LEFT JOIN (
								SELECT rf.item_id, SUM(fdat.hits) AS file_hits
								FROM #__flexicontent_fields_item_relations AS rf
								LEFT JOIN #__flexicontent_files AS fdat ON fdat.id = rf.value
						 		WHERE rf.field_id='.$_field_id.'
						 		GROUP BY rf.item_id
						 	) AS dl ON dl.item_id = i.id';
					}
					else $orderby_join .= ' LEFT JOIN #__flexicontent_fields_item_relations AS f ON f.item_id = i.id AND f.field_id='.$_field_id;
				}
			}

			// Create JOIN for ordering items by a custom field (Level 2)
			if ( 'field' == $order[2] )
			{
				$orderbycustomfieldid_2nd = (int)$params->get('orderbycustomfieldid'.'_2nd', 0);
				$orderbycustomfieldint_2nd = (int)$params->get('orderbycustomfieldint'.'_2nd', 0);
				if ($orderbycustomfieldint_2nd === 4)
				{
					$orderby_join .= '
						LEFT JOIN (
							SELECT f2.item_id, SUM(fdat2.hits) AS file_hits2
							FROM #__flexicontent_fields_item_relations AS f2
							LEFT JOIN #__flexicontent_files AS fdat2 ON fdat2.id = f2.value
					 		WHERE f2.field_id='.$orderbycustomfieldid_2nd.'
					 		GROUP BY f2.item_id
					 	) AS dl2 ON dl2.item_id = i.id';
				}
				else $orderby_join .= ' LEFT JOIN #__flexicontent_fields_item_relations AS f2 ON f2.item_id = i.id AND f2.field_id='.$orderbycustomfieldid_2nd;
			}

			if ( 'custom:' == substr($order[2], 0, 7) )
			{
				$order_parts = preg_split("/:/", $order[2]);
				$_field_id = (int) @ $order_parts[1];
				$_o_method = @ $order_parts[2];

				if ($_field_id && count($order_parts) === 4)
				{
					if ($_o_method=='file_hits')
					{
						$orderby_join .= '
							LEFT JOIN (
								SELECT f2.item_id, SUM(fdat2.hits) AS file_hits2
								FROM #__flexicontent_fields_item_relations AS f2
								LEFT JOIN #__flexicontent_files AS fdat2 ON fdat2.id = f2.value
						 		WHERE f2.field_id='.$_field_id.'
						 		GROUP BY f2.item_id
						 	) AS dl2 ON dl2.item_id = i.id';
					}
					else $orderby_join .= ' LEFT JOIN #__flexicontent_fields_item_relations AS f2 ON f2.item_id = i.id AND f2.field_id='.$_field_id;
				}
			}

			// Create JOIN for ordering items by author's name
			if ( in_array('author', $order) || in_array('rauthor', $order) )
			{
				$orderby_col = '';
				$orderby_join .= ' LEFT JOIN #__users AS u ON u.id = i.created_by';
			}

			// Create JOIN for ordering items by a most commented
			if ( in_array('commented', $order) )
			{
				$orderby_col   = ', COUNT(DISTINCT com.id) AS comments_total';
				$orderby_join .= ' LEFT JOIN #__jcomments AS com ON com.object_id = i.id AND com.object_group="com_flexicontent" AND com.published="1"';
			}

			// Create JOIN for ordering items by a most rated
			if ( in_array('rated', $order) )
			{
				$rating_join = null;
				$orderby_col   = ', ' . flexicontent_db::buildRatingOrderingColumn($rating_join);
				$orderby_join .= ' LEFT JOIN ' . $rating_join;
			}
		}

		else
		{
			// Get FROM and JOIN SQL CLAUSES
			$fromjoin = $this->_buildItemFromJoin();

			// SELECT sub-clause to calculate details of the access level items in regards to current user
			$select_access = $this->_buildAccessSelect();

			// Create JOIN (and select column) of image field used as item image in RSS feed
			$feed_image_source = $jinput->get('format', '', 'cmd') == "feed"  ?  (int) $params->get('feed_image_source', 0)  :  0;
			if ($feed_image_source) {
				$feed_img_join = ' LEFT JOIN #__flexicontent_fields_item_relations AS img ON img.item_id = i.id AND img.field_id='.$feed_image_source;
				$feed_img_col = ', img.value as image';
			}
		}

		if ($query_ids == -1)
		{
			$query = ' SELECT COUNT(DISTINCT i.id) '
				;
		}

		elseif ($query_ids == -2)
		{
			$query = ' SELECT i.id ';  // the id set of the list, for a sub-query: no order, no total, no limit
		}

		elseif (!$query_ids)
		{
			// The total of the list is a column of the list: COUNT(*) OVER(), one statement instead of SQL_CALC_FOUND_ROWS
			// + FOUND_ROWS(), which MySQL 8.0.17+ deprecates. A window function counts the rows before DISTINCT is applied,
			// the list is therefore grouped by the item id instead: the same rows, because every other column
			// of the list has one value per item
			$list_total = $count_total && !$this->_getAuthorCaps();
			// Feeds read no total: keep the grouped list (same rows, same order) and leave out the window
			$grouped    = $list_total;
			$list_total = $list_total && !$this->getState('list.no_total');

			$query = 'SELECT '
				. ($grouped ? '' : ' DISTINCT') . ' i.id '
				. @ $orderby_col
				. ($this->_getAuthorCaps() ? ', rel.catid AS lim_catid, (rel.catid <> i.catid) AS lim_notmain' : '')
				. ($list_total ? ', COUNT(*) OVER() AS fc_list_total' : '')
				;
		}

		else
		{
			// One row per item, so an item that is in several categories needs a definite one here: the category that the
			// list ordered it by (see below). That is its main category when the page lists it, else the lowest category id
			$_page_cats = $this->_data_cats ? implode(',', array_map('intval', $this->_data_cats)) : '';
			$_on_page   = $_page_cats !== '' ? ' AND rel.catid IN (' . $_page_cats . ')' : '';

			$query = 'SELECT i.*, ie.*, u.name as author, ty.name AS typename, ty.alias AS typealias,'
				. ' COALESCE('
				. '  MAX(CASE WHEN rel.catid = i.catid' . $_on_page . ' THEN rel.catid END),'
				. ($_page_cats !== '' ? '  MIN(CASE WHEN rel.catid IN (' . $_page_cats . ') THEN rel.catid END),' : '')
				. '  MIN(rel.catid)'
				. ' ) as rel_catid,'
				. ' c.title AS maincat_title, c.alias AS maincat_alias,'  // Main category data
				. ' CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(\':\', i.id, i.alias) ELSE i.id END as slug,'
				. ' CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug'
				. @ $feed_img_col      // optional
				. $select_access
				;
		}

		if (!$query_ids && $select_relevance)
		{
			$priorities = array();
			$n = count($select_relevance);
			foreach ($select_relevance as $s)
			{
				$priorities['priority' . $n] = ' (' . $s . ') AS priority' . $n;
				$n--;
			}
			$query .= ', ' . implode(', ', $priorities) ;
			$ord_priorities = implode(' DESC, ', array_keys($priorities)) . ' DESC, ';
			$orderby = str_replace( 'ORDER BY ', 'ORDER BY ' . $ord_priorities, $orderby);
		}

		$query .= $fromjoin;

		if ($query_ids == -1 || $query_ids == -2)
		{
			$query .= ""
				. $where . $extra_where
				//. ' GROUP BY i.id '
				;
		}

		elseif (!$query_ids)
		{
			// Author item limits: the rows of an item (one per category) must come in a fixed order, so that the item
			// is counted in the same category on every page load: main category first, then by category id
			$lim_orderby = $this->_getAuthorCaps()
				? (trim((string) $orderby) !== '' ? ', ' : ' ORDER BY ') . 'lim_notmain, lim_catid'
				: '';

			// A unique last sort key. Without SQL_CALC_FOUND_ROWS the database may stop sorting at the LIMIT,
			// and rows with equal sort values could then repeat or go missing across pages
			$id_orderby = $grouped && trim((string) $orderby) !== '' && strpos($orderby, 'i.id') === false
				? ', i.id'
				: '';

			// The list is grouped by item: ordering by category and position (rel.catid, rel.ordering) then needs a definite row
			// of an item that is in several of the listed categories. As for the author item limits above: the row of its
			// main category when that category is listed, else the lowest category id
			if ($grouped && strpos((string) $orderby, 'rel.') !== false)
			{
				$orderby = preg_replace('/\brel\.catid\b/',
					'COALESCE(MAX(CASE WHEN rel.catid = i.catid THEN rel.catid END), MIN(rel.catid))',
					$orderby
				);

				// The position inside that same category
				$orderby = preg_replace('/\brel\.ordering\b/',
					'COALESCE(MAX(CASE WHEN rel.catid = i.catid THEN rel.ordering END),'
					. ' SUBSTRING_INDEX(GROUP_CONCAT(rel.ordering ORDER BY rel.catid), \',\', 1) + 0)',
					$orderby
				);
			}

			$query .= ""
				. @ $orderby_join  // optional
				. $where . $extra_where
				. ($grouped ? ' GROUP BY i.id ' : '')
				. $orderby
				. $id_orderby
				. $lim_orderby
				;
		}

		else
		{
			$query .= ""
				. @ $feed_img_join    // optional
				. ' WHERE i.id IN ('. implode(',', $query_ids) .')'
				. ' GROUP BY i.id'
				//. ' ORDER BY FIELD(i.id, '. implode(',', $query_ids) .')'
				;
		}

		//echo $query."<br/><br/> \n";
		return $query;
	}



	/**
	 * Retrieve subcategory ids of a given category
	 *
	 * @access public
	 * @return string
	 */
	function &_getDataCats($id_arr)
	{
		if ( $this->_data_cats!==null ) return $this->_data_cats;

		global $globalcats;
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$ordering = 'c.lft ASC';

		$show_noauth = $this->_params->get('show_noauth', 0);   // show unauthorized items
		$display_subcats = $this->_params->get('display_subcategories_items', 2);   // include subcategory items

		// Select only categories that user has view access, if listing of unauthorized content is not enabled
		$joinaccess = '';
		$andaccess = '';
		if (!$show_noauth)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$andaccess .= ' AND c.access IN (0,'.$aid_list.')';
		}

		// Calculate categories to use for retrieving items
		$query_catids = array();
		foreach ($id_arr as $id)
		{
			$query_catids[$id] = 1;
			if ( $display_subcats==2 && !empty($globalcats[$id]->descendantsarray) ) {
				foreach ($globalcats[$id]->descendantsarray as $subcatid) $query_catids[$subcatid] = 1;
			}
		}
		$query_catids = array_keys($query_catids);

		// Items in featured categories
		/*$cats_featured = $this->_params->get('display_cats_featured', 0);
		$featured_cats_parent = $this->_params->get('featured_cats_parent', 0);
		$query_catids_exclude = array();
		if ($cats_featured && $featured_cats_parent) {
			foreach ($globalcats[$featured_cats_parent]->descendantsarray as $subcatid) $query_catids_exclude[$subcatid] = 1;
		}*/

		// filter by depth level
		if ($display_subcats==0) {
			// Include categories
			$anddepth = ' AND c.id IN (' .implode(',', $query_catids). ')';
		} else if ($display_subcats==1) {
			// Include categories and their subcategories
			$anddepth  = ' AND ( c.parent_id IN (' .implode(',', $query_catids). ')  OR  c.id IN (' .implode(',', $query_catids). ') )';
		} else {
			// Include categories and their descendants
			$anddepth = ' AND c.id IN (' .implode(',', $query_catids). ')';
		}

		// Finally create the query to get the category ids.
		// NOTE: this query is not just needed to get 1st level subcats, but it always needed TO ALSO CHECK the ACCESS LEVEL
		$query = 'SELECT c.id'
			. ' FROM #__categories AS c'
			. $joinaccess
			. ' WHERE c.published = 1'
			. $andaccess
			. $anddepth
			. ' ORDER BY '.$ordering
			;

		$this->_db->setQuery($query);
		$this->_data_cats = $this->_db->loadColumn();

		return $this->_data_cats;
	}


	/**
	 * Get the categories having an unpublished category in their path (the category itself or an ancestor),
	 * or if view levels are given, having a category of a view level other than these in their path.
	 * The item view does not show the items of such a category
	 *
	 * @param   array|null  $aid_arr  The view levels to check the path against, null to check the published state instead
	 *
	 * @return  array  The category ids
	 */
	function _getClosedPathCats($aid_arr = null)
	{
		global $globalcats;

		$closed  = array();
		$allowed = $aid_arr === null ? null : array_flip($aid_arr);

		foreach ((array) $globalcats as $cat)
		{
			foreach ($cat->ancestorsarray as $pcid)
			{
				if (!isset($globalcats[$pcid]))
				{
					continue;
				}

				$pcat = $globalcats[$pcid];

				if ($allowed === null ? $pcat->published != 1 : ((int) $pcat->access && !isset($allowed[(int) $pcat->access])))
				{
					$closed[] = (int) $cat->id;
					break;
				}
			}
		}

		return $closed;
	}



	/**
	 * Method to build the part of SELECT clause that calculates item access
	 *
	 * @access private
	 * @return string
	 */
	function _buildAccessSelect()
	{
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$show_noauth = $this->_params->get('show_noauth', 0);

		$select_access = '';

		// Extra access columns for main category and content type (item access will be added as 'access')
		$select_access .= ', c.access as category_access, ty.access as type_access';

		if ($show_noauth)
		{
			// Access Flags for: content type, main category, item
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$select_access .= ', '
				.' CASE WHEN '
				.'  ty.access IN (0,'.$aid_list.') AND '
				.'   c.access IN (0,'.$aid_list.') AND '
				.'   i.access IN (0,'.$aid_list.') '
				.' THEN 1 ELSE 0 END AS has_access';
		}
		else
		{
			$select_access .= ', 1 AS has_access';
		}

		return $select_access;
	}


	/**
	 * Build the order clause for item listing
	 *
	 * @access private
	 * @return string
	 */
	function _buildItemOrderBy(& $order='')
	{
		$request_var = $this->_params->get('orderby_override', 0) || $this->_params->get('orderby_override_2nd', 0) ? 'orderby' : '';
		$default_order = $this->getState('filter_order');
		$default_order_dir = $this->getState('filter_order_Dir');

		// Precedence: $request_var ==> $order ==> $config_param ==> $default_order
		return flexicontent_db::buildItemOrderBy(
			$this->_params,
			$order, $request_var, $config_param='orderby',
			$item_tbl_alias = 'i', $relcat_tbl_alias = 'rel',
			$default_order, $default_order_dir, $sfx='', $support_2nd_lvl=true
		);
	}


	/**
	 * Build the order clause for subcategory listing
	 *
	 * @access private
	 * @return string
	 */
	function _buildCatOrderBy()
	{
		$request_var = '';
		$config_param = 'subcat_orderby';
		$default_order = 'c.lft';
		$default_order_dir = 'ASC';

		// Precedence: $request_var ==> $order ==> $config_param ==> $default_order
		return flexicontent_db::buildCatOrderBy(
			$this->_params,
			$order='', $request_var, $config_param,
			$cat_tbl_alias = 'c', $user_tbl_alias = 'u',
			$default_order, $default_order_dir
		);
	}


	/**
	 * Method to build the WHERE clause
	 *
	 * @access private
	 * @return array
	 */
	function _buildItemFromJoin($counting = false, & $select_relevance = array())
	{
		static $fromjoin = null;

		if (!empty($fromjoin[$counting]))
		{
			return $fromjoin[$counting];
		}

		// 0: Basic Search Index, 1: Advanced Search Index
		$txtmode = 0;
		$text_search = $this->_buildTextSearch(null, null, $txtmode, $select_relevance);

		global $fc_catview;
		$fc_catview['search'] = $text_search;

		$tmp_only = $counting && !$text_search;
		$from_clause = $counting ? ' FROM #__flexicontent_items_tmp AS i ' : ' FROM #__content AS i ';

		$_join_clauses = ''
			. ($this->_layout=='favs' ? ' LEFT JOIN #__flexicontent_favourites AS fav ON fav.itemid = i.id AND type = 0' : '')
			. ($this->_layout=='tags' ? ' JOIN #__flexicontent_tags_item_relations AS tag ON tag.itemid = i.id' : '')
			. ($this->_layout=='tags' ? ' JOIN #__flexicontent_tags AS tagtbl ON tagtbl.id = tag.tid AND tagtbl.published = 1' : '')
			. ' JOIN #__flexicontent_types AS ty ON '. ($counting ? 'i.' : 'ie.') .'type_id = ty.id'
			. ' JOIN #__flexicontent_cats_item_relations AS rel ON rel.itemid = i.id'
			. ' JOIN #__categories AS c ON c.id = i.catid'
			. ($counting ? '' : ' LEFT JOIN #__users AS u ON u.id = i.created_by')
			;
		$join_clauses_with_text =
			(!$counting || $text_search
				? ' JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id ' . $text_search
				: ''
			)
			.$_join_clauses;
		$join_clauses =
			(!$counting
				? ' JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id '
				: ''
			)
			.$_join_clauses;

		global $fc_catview;

		if ($counting)
		{
			$fc_catview['join_clauses'] = $join_clauses;
			$fc_catview['join_clauses_with_text'] = $join_clauses_with_text;
		}

		$fromjoin[$counting] = $counting
			? $from_clause . $join_clauses_with_text
			: $from_clause . $join_clauses;

		return $fromjoin[$counting];
	}


	/**
	 * Method to build the WHERE clause
	 *
	 * @access private
	 * @return array
	 */
	function _buildItemWhere( $wherepart='where', $counting = false, &$extra_where = '' )
	{
		global $globalcats, $fc_catview;
		if ( isset($fc_catview[$wherepart]) ) return $fc_catview[$wherepart];

		$app    = \Joomla\CMS\Factory::getApplication();
		$jinput = $app->input;
		$option = $this->getState('option');
		$user		= \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// Date-Times are stored as UTC, we should use current UTC time to compare and not user time (requestTime),
		//  thus the items are published globally at the time the author specified in his/her local clock
		//$app  = \Joomla\CMS\Factory::getApplication();
		//$now  = FLEXI_J16GE ? $app->requestTime : $app->get('requestTime');   // NOT correct behavior it should be UTC (below)
		//$date = \Joomla\CMS\Factory::getDate();
		//$now  = FLEXI_J16GE ? $date->toSql() : $date->toMySQL();              // NOT good if string passed to function that will be cached, because string continuesly different
		$_nowDate = 'UTC_TIMESTAMP()'; //$db->Quote($now);
		$nullDate = $db->getNullDate();

		$use_tmp = $counting == true;

		$lang = flexicontent_html::getUserCurrentLang();  // Get user current language
		$catlang = $this->_params->get('language', '');         // Category language parameter, currently UNUSED
		$filtercat  = $this->_params->get('filtercat', 0);      // Filter items using currently selected language

		// Show special state items
		$show_noauth = $this->_params->get('show_noauth', 0);   // Show unauthorized items

		// Not when a text is searched: the text of an item that the visitor may not view must not decide what is listed
		$show_noauth = flexicontent_db::showUnauthorisedItems($show_noauth, flexicontent_db::getListFilterText());
		$show_owned = $this->_params->get('show_owned', 1);     // Show items owned by current user, regardless of their state
		// Trashed items are listed only when this is set to Show, and only to users who may ignore the state of items.
		// The name is not 'show_trashed': that older option worked the wrong way round, and its stored values are not read
		$show_trashed = (int) $this->_params->get('show_trashed_items', 0);

		// First thing we need to do is to select only the requested items
		$where = ' WHERE 1';
		if ($this->_authorid)
			$where .= ' AND i.created_by = ' . $db->Quote($this->_authorid);

		// Prevent author's profile item from appearing in the author listings
		if ($this->_authorid && (int)$this->_params->get('authordescr_itemid'))
			$where .= ' AND i.id != ' . (int)$this->_params->get('authordescr_itemid');

		// Limit to favourites
		if ($this->_layout=='favs')
		{
			// Favourites via cookie
			$favs = array_keys(flexicontent_favs::guestItems());

			// First thing we need to do is to select only the requested FAVOURED items
			$where_favs = array();
			$where_favs[] = $this->_uid   ? 'fav.userid = ' . (int)$this->_uid      : '0';
			$where_favs[] = !empty($favs) ? 'i.id IN (' . implode(',', $favs) . ')' : '0';

			$where .= ' AND (' . implode(' OR ', $where_favs) . ')';
		}

		// Limit to give tag id
		if ($this->_layout=='tags')
			$where .= ' AND tag.tid = ' . $db->Quote($this->_tagid);

		if ($this->_id || count($this->_ids))
		{
			$id_arr = array_values(array_unique(array_merge($this->_id ? array($this->_id) : array(), $this->_ids)));

			// Author layout: selected categories always include their descendants, regardless of 'display_subcategories_items'
			if ($this->_layout == 'author')
			{
				foreach ($id_arr as $_sel_id)
				{
					if (!empty($globalcats[$_sel_id]->descendantsarray))
					{
						foreach ($globalcats[$_sel_id]->descendantsarray as $_sub_id) $id_arr[] = (int) $_sub_id;
					}
				}
				$id_arr = array_values(array_unique($id_arr));
			}
			// Get sub categories used to create items list, according to configuration and user access
			$this->_getDataCats($id_arr);
			$_data_cats = "'".implode("', '", $this->_data_cats)."'";
			$where .= ' AND rel.catid IN ('.$_data_cats.')';
		}

		// Exclude items assigned to given categories (and their descendants), used by AUTHOR layout
		if ($this->_layout == 'author' && count($this->_excl_ids))
		{
			$excl_cats = array();
			foreach ($this->_excl_ids as $excl_id)
			{
				$excl_cats[$excl_id] = 1;
				if (!empty($globalcats[$excl_id]->descendantsarray))
				{
					foreach ($globalcats[$excl_id]->descendantsarray as $subcatid) $excl_cats[(int) $subcatid] = 1;
				}
			}
			$where .= ' AND NOT EXISTS (SELECT 1 FROM #__flexicontent_cats_item_relations AS excl_rel'
				. ' WHERE excl_rel.itemid = i.id AND excl_rel.catid IN (' . implode(',', array_keys($excl_cats)) . '))';
		}

		// Get privilege to view non viewable items (upublished, archived, trashed, expired, scheduled).
		// NOTE:  ACL view level is checked at a different place
		$ignoreState =  $this->_params->get('use_list_items_in_any_state_acl', 0) && $user->authorise('flexicontent.ignoreviewstate', 'com_flexicontent');

		if (!$ignoreState)
		{
			$OR_isOwner = $user->id && $show_owned ? ' OR i.created_by = ' . $user->id : '';
			//$OR_isModifier = $user->id ? ' OR i.modified_by = ' . $user->id : '';

			// Limit by publication state. Exception: when displaying personal user items or items modified by the user
			$where .= ' AND ( i.state IN (1, -5) ' . $OR_isOwner . ')';   // . $OR_isModifier

			// Limit by publish up/down dates. Exception: when displaying personal user items or items modified by the user
			$where .= ' AND ( ( i.publish_up is NULL OR i.publish_up = '.$db->Quote($nullDate).' OR i.publish_up <= '.$_nowDate.' ) ' . $OR_isOwner . ')';   // . $OR_isModifier
			$where .= ' AND ( ( i.publish_down is NULL OR i.publish_down = '.$db->Quote($nullDate).' OR i.publish_down >= '.$_nowDate.' ) ' . $OR_isOwner . ')';   // . $OR_isModifier

			// Limit to a published main category that has no unpublished ancestor, as the item view does (same exception for owned items)
			$closed_cats = $this->_getClosedPathCats();
			$where .= ' AND ( ( c.published = 1' . ($closed_cats ? ' AND i.catid NOT IN (' . implode(',', $closed_cats) . ')' : '') . ' ) ' . $OR_isOwner . ')';
		}

		// Trashed items are listed only to users who may list items in any state, and only when the option says Show.
		// The exception for owned items (above) does not include them: Hide leaves them out for everybody
		if (!$ignoreState || !$show_trashed)
		{
			$where .= ' AND ( i.state <> -2)';
		}

		// Filter the category view with the active language
		// But not language filter: favourites
		if ($filtercat && $this->_layout !== 'favs')
		{
			$lta = 'i';
			//$where .= ' AND ( '.$lta.'.language LIKE ' . $db->Quote( $lang .'%' ) . ' OR '.$lta.'.language="*" ) ';
			$where .= ' AND (' . $lta . ' .language = ' . $db->Quote(\Joomla\CMS\Factory::getApplication()->getLanguage()->getTag()) . ' OR ' . $lta . '.language = ' . $db->Quote('*') . ')';
		}

		$where .= !FLEXI_J16GE ? ' AND i.sectionid = ' . FLEXI_SECTION : '';

		// Select only items that user has view access, if listing of unauthorized content is not enabled
		// Checking item, category, content type access levels
		if (!$show_noauth && $this->_layout!='myitems')
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$where .= ' AND ty.access IN (0,'.$aid_list.')';
			$where .= ' AND  c.access IN (0,'.$aid_list.')';
			$where .= ' AND  i.access IN (0,'.$aid_list.')';

			// Also the ancestors of the main category, as the item view does
			$closed_cats = $this->_getClosedPathCats($aid_arr);
			$where .= $closed_cats ? ' AND i.catid NOT IN (' . implode(',', $closed_cats) . ')' : '';
		}


		// Calculate filters and alphaindex WHERE clauses
		$filters_where = $this->_buildFiltersWhere();
		$alpha_where   = $this->_buildAlphaIndexWhere();


		// All items / Normal only / Featured only
		$flag_featured = (int) $this->_params->get('display_flag_featured', 0);


		// Check if doing a before FORM SUBMIT, "FEATURED ONLY" item list  --  then check if Text Search / Filters / AI are NOT active and LIST-ALL Flag not present
		$use_limit_before = (int) $this->_params->get('use_limit_before_search_filt', 0);

		$app->set('flexicontent.use_limit_before_search_filt', 0);
		if ( $use_limit_before )
		{
			if ( empty($this->_active_filts) && empty($this->_active_search) && empty($this->_active_ai) && empty($this->_listall) )
			{
				$app->set('flexicontent.use_limit_before_search_filt', $use_limit_before);
				if ($use_limit_before==2) $flag_featured = 2;
			}
		}


		// Now include featured items according to state calculated above
		if ( !$app->get('flexicontent.use_limit_before_search_filt', 0) )
			switch ($flag_featured)
			{
				case 1: $where .= ' AND i.featured=0'; break;   // 1: normal only
				case 2: $where .= ' AND i.featured=1'; break;   // 2: featured only
				default: break;  // 0: both normal and featured
			}
		else
			switch ($flag_featured)
			{
				case 1: $extra_where .= ' AND i.featured=0'; break;   // 1: normal only
				case 2: $extra_where .= ' AND i.featured=1'; break;   // 2: featured only
				default: break;  // 0: both normal and featured
			}


		$fc_catview['filters_where'] = $filters_where;
		$fc_catview['alpha_where'] = $alpha_where;

		$filters_where = implode(' ', $filters_where);

		$fc_catview['where_no_alpha']   = $where . $filters_where;
		$fc_catview['where_no_filters'] = $where . $alpha_where;
		$fc_catview['where_conf_only']  = $where;

		$fc_catview['where'] = $where . $filters_where . $alpha_where;

		return $fc_catview[$wherepart];
	}


	/**
	 * Method to build the part of WHERE clause related to Alpha Index
	 *
	 * @access private
	 * @return array
	 */
	function _buildTextSearch($text = null, $phrase = null, $txtmode = 0, & $select_relevance = array())
	{
		$app    = \Joomla\CMS\Factory::getApplication();
		$option = $app->input->getCmd('option', '');
		$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		static $text_search = null;

		if ($text_search !== null)
		{
			return $text_search;
		}

		$text_search = '';


		/**
		 * Create query CLAUSE for Text Search
		 */

		if (!$this->_params->get('frontend_text_search', 1))
		{
			return $text_search;
		}

		if ($text === null)
		{
			$q = $app->input->getString('q', '');
			$q = $q !== parse_url(@$_SERVER["REQUEST_URI"], PHP_URL_PATH) ? $q : '';

			$text = $app->input->get('filter', $q, 'string');
			$text = preg_replace('/^[-]/', '', $text);

			// As in the search view: a text filter has a longest length, every word of it is one more condition
			$text = flexicontent_db::limitSearchText($text);
		}

		if (trim((string) $text) === '')
		{
			return $text_search;
		}

		// Set _relevant _active_* FLAG
		$this->_active_search = $text;

		// Text search using LIKE %word% (compatibility for language without spaces)
		$filter_word_like_any = (int) $this->_params->get('filter_word_like_any', 0);

		// Text search relevance [title] or [title, search index]
		$filter_word_relevance_order = (int) $this->_params->get('filter_word_relevance_order', 0);

		if ($phrase === null)
		{
			$default_searchphrase = $this->_params->get('default_searchphrase', 'all');
			$phrase = $app->input->get('searchphrase', $app->input->get('p', $default_searchphrase, 'word'), 'word');
		}

		$si_tbl = !$txtmode
			? 'flexicontent_items_ext'
			: 'flexicontent_advsearch_index';

		// Try to add space between words for current language using a dictionary
		$lang_handler = FlexicontentFields::getLangHandler(\Joomla\CMS\Factory::getApplication()->getLanguage()->getTag());
		if ($lang_handler)
		{
			$text = implode(' ', $lang_handler->get_segment_array($clear_previous = true, trim($text)));
		}

		// Prefix the words for short word / stop words matching
		$search_prefix = $this->_params->get('add_search_prefix') ? 'vvv' : '';
		$text_np = trim($text);
		$text = preg_replace('/(\b[^\s,\.]+\b)/u', $search_prefix.'$0', $text_np);

		// The basic index: the merged text of the item, or for a visitor who may not view every text-searchable field
		// the per-field index in the fields of the visitor, see flexicontent_db::getViewableTextFieldsScope()
		$by_field = !$txtmode && strlen($text) ? flexicontent_db::getViewableTextFieldsScope() : null;

		if ($by_field !== null)
		{
			$si_tbl = 'flexicontent_basicsearch_index';
		}

		// Split to words
		$words_np = flexicontent_db::getBooleanSearchWords(preg_split('/\s\s*/u', $text_np), 'flexicontent_items_tmp', 'title');
		$words = flexicontent_db::getBooleanSearchWords(preg_split('/\s\s*/u', $text), $si_tbl);

		if (strlen($text))
		{
			$ts = !$txtmode && $by_field === null ? 'ie' : 'ts';
			$stopwords = array();
			$skippedwords = array();
			$prefixwords = array();
			$_words_relev = '';

			// All words: the conditions of the words, one by one
			$_index_terms = array();

			/*
			 * LIKE %word% search (needed by languages without spaces),
			 * (1) Skip / Ignore this for languages with spaces, unless the searched text itself is Chinese or Japanese
			 * (2) Skip / Ignore this if current language supports splitting via dictionary
			 */
			if (flexicontent_db::useLikeSearch($filter_word_like_any, $text_np))
			{
				// The text without the search prefix, because it is also matched inside the words of the index
				$_index_match = flexicontent_db::getLikeSearchCondition($ts . '.search_index', $text_np, $phrase, $search_prefix, $_index_terms);
				$_title_relev = flexicontent_db::getLikeSearchCondition('i.title', $text_np, $phrase);

				// Needed by "Most relevant first: Yes". Without it the relevance column was empty: an SQL syntax error
				$_index_relev = $_index_match;
			}

			elseif (($terms = flexicontent_db::getQuotedSearchTerms($text_np, $phrase)) !== null)
			{
				$_index_match = flexicontent_db::getQuotedFulltextCondition($ts . '.search_index', $terms, $phrase, $search_prefix, $si_tbl, $_index_terms);
				$_title_relev = flexicontent_db::getQuotedFulltextCondition('i.title', $terms, $phrase, '', 'content');
				$_index_relev = $_index_match;
			}

			/*
			 * FullText search
			 */
			else
			{
				// One set of rules for the category text filter and the search view, see flexicontent_db::getFulltextSearch()
				$search = flexicontent_db::getFulltextSearch($phrase, $text, $words, $ts . '.search_index', $si_tbl, $search_prefix);

				$stopwords    = $search['stopwords'];
				$skippedwords = $search['skippedwords'];
				$prefixwords  = $search['prefixwords'];

				// Abort if no word can be searched: all words are missing or too common, or too short to be searched here
				if ($search['match'] === '')
				{
					$this->_setIgnoredWords($stopwords, $skippedwords, $prefixwords);

					return ' AND 0 = 1 ';
				}

				$_index_match = $search['match'];
				$_index_relev = $search['relev'];
				$_index_terms = $search['terms'];
				$_title_relev = flexicontent_db::getTitleRelevance($phrase, $text_np, $words_np);
				$_words_relev = $search['hits'] ? implode(' + ', $search['hits']) : '';
			}

			// Per-field index: the item is listed when one of the fields that the visitor may view has the text. All words:
			// when these fields have every word, also in different fields, see flexicontent_db::getFieldScopeSearchCondition()
			if ($by_field !== null)
			{
				$_index_relev = flexicontent_db::getFieldScopeSearchRelevance($by_field, $_index_relev, $_index_terms);
				$_index_match = flexicontent_db::getFieldScopeSearchCondition($by_field, $_index_match, $_index_terms);
				$_words_relev = $_words_relev !== '' ? ' (SELECT MAX(' . $_words_relev . ')' . $by_field . ') ' : '';
			}

			// Any word, with short words that are matched outside of the index: the items that have more of the searched words come first
			if ($filter_word_relevance_order > 1 && $_words_relev !== '')
			{
				$select_relevance['rel_words'] = $_words_relev;
			}

			// Title relevance clause, Search index relevance clause ... (currently search index relevance not DONE)
			if ($filter_word_relevance_order > 0)
			{
				$select_relevance['rel_title'] = $_title_relev;
			}

			if ($filter_word_relevance_order > 1)
			{
				$select_relevance['rel_index'] = $_index_relev;
			}

			// Indicate ignored words
			$this->_setIgnoredWords($stopwords, $skippedwords, $prefixwords);

			// Construct TEXT SEARCH limitation clause
			$text_search = ' AND '. $_index_match;
		}

		return $text_search;
	}


	/**
	 * Remember the words of the text filter that were not searched, for the notice of the filter form
	 *
	 * @param   array   $stopwords     The words that were left out of the search: missing or too common
	 * @param   array   $skippedwords  The short words that could not be searched
	 * @param   array   $prefixwords   The short words that were searched as the start of a word
	 */
	protected function _setIgnoredWords($stopwords, $skippedwords, $prefixwords)
	{
		$this->_ignored_words = array(
			'stopwords'    => array_values(array_unique($stopwords)),
			'skippedwords' => array_values(array_unique($skippedwords)),
			'prefixwords'  => array_values(array_unique($prefixwords)),
		);

		// The request values that the search view also sets
		$app = \Joomla\CMS\Factory::getApplication();
		$app->input->set('ignoredwords', implode(' ', $this->_ignored_words['stopwords']));
		$app->input->set('shortwords', implode(' ', $this->_ignored_words['skippedwords']));
		$app->input->set('prefixwords', implode(' ', $this->_ignored_words['prefixwords']));
	}


	/**
	 * The words of the text filter that were not searched as they were typed, known after the items have been loaded
	 *
	 * @return  array  'stopwords': words that are missing or too common, 'skippedwords': short words that could not be searched,
	 *                 'prefixwords': short words that were searched as the start of a word.
	 *                 The lists are empty when every word was searched
	 */
	function getIgnoredWords()
	{
		return $this->_ignored_words ?: array('stopwords' => array(), 'skippedwords' => array(), 'prefixwords' => array());
	}


	/**
	 * Method to build the part of WHERE clause related to Alpha Index
	 *
	 * @access private
	 * @return array
	 */
	function _buildFiltersWhere()
	{
		global $fc_catview;
		$app    = \Joomla\CMS\Factory::getApplication();
		$option = $this->getState('option');
		$db     = $this->_db;

		$filters_where = array();

		// Get filters these are EITHER (a) all filters (to do active only) OR (b) Locked filters
		// USING all filters here to allow filtering via module, thus category view can be filtered even if 'use_filters' is OFF
		$shown_filters = $this->_params->get('frontend_field_filters', 1)
			? FlexicontentFields::getFilters('filters', '__ALL_FILTERS__', $this->_params, true)
			: array();
		$locked_filters = FlexicontentFields::getFilters( 'persistent_filters', 'use_persistent_filters', $this->_params, $check_access=false );
		$filters = array();
		if ($shown_filters)  foreach($shown_filters  as $_filter) $filters[$_filter->id] = $_filter;
		if ($locked_filters) foreach($locked_filters as $_filter) $filters[$_filter->id] = $_filter;

		// Override text search auto-complete category ids with those of filter 13
		$_cids = $app->input->get('filter_13', array(), 'array');

		if (isset($filters[13]) && !empty($_cids))
		{
			if (!is_array($_cids))
			{
				$_cids = preg_replace('/[^0-9,]/i', '', (string) $_cids);
				$_cids = explode(',', $_cids);
			}

			$_cids = ArrayHelper::toInteger($_cids);

			$this->_params->set('txt_ac_cid', 'NA');
			$this->_params->set('txt_ac_cids', $_cids);
		}

		// Get SQL clause for filtering via each field
		$return_sql = 2;

		if ($filters) foreach ($filters as $filter)
		{
			// Get filter values, setting into appropriate session variables
			$filt_vals = $app->input->get('filter_' . $filter->id, '', 'array');

			// Skip filters without value
			if (is_array($filt_vals))
			{
				$is_empty = true;
				if (count($filt_vals))
				{
					foreach ($filt_vals as $v)
					{
						if (is_array($v)) {
							$v2 = reset($v);

							$is_empty = $is_empty && (is_array($v2)
								? false
								: !strlen(trim(implode('', $v))));
						}
						else $is_empty = $is_empty && !strlen(trim($v));
					}
				}
			}
			else
			{
				$is_empty = !strlen(trim($filt_vals));
			}

			if (!$filter->parameters->get('allow_filtering_empty', 0) && $is_empty)
			{
				continue;
			}

			// Set _relevant _active_* FLAG
			if (!$is_empty)
			{
				$this->_active_filts[ $filter->id ] = $filt_vals;
			}

			//echo "Category model active filters: [".$filter->id."] <pre>"; print_r($filt_vals); echo "</pre>";
			$filters_where[ $filter->id ] = $this->_getFiltered($filter, $filt_vals, $return_sql);
		}

		return $filters_where;
	}


	/**
	 * Method to get the visible category filters according to category parameters
	 *
	 * @access private
	 * @return array
	 */
	function &getFilters() {
		return FlexicontentFields::getFilters('filters', 'use_filters', $this->_params, $check_access=true);
	}


	/**
	 * Method to build the part of WHERE clause related to Alpha Index
	 *
	 * @access private
	 * @return array
	 */
	function _buildAlphaIndexWhere()
	{
		// Get alpha index request variable and do some security checks, by removing any quotes and other non-valid characters
		$alpha = \Joomla\CMS\Factory::getApplication()->input->get('letter', '', 'string');
		$alpha = preg_replace ("/(\(|\)\'|\"|\\\)/u", "", $alpha);

		if (StringHelper::strlen($alpha)==0) {
			// nothing to do
			return '';
		}

		// Detect and handle character groups and character ranges,  WARNING: The following is needed because
		// utf8 is multibyte and MySQL regexp doesnot support multibyte, thus we can not use [] with utf8

		$range = explode("-", $alpha);
		if (count($range) > 2)
		{
			echo "Error in Alpha Index please correct letter range: ".$alpha."<br>";
			return '';
		}

		else if (count($range) == 1)
		{
			$regexp = '"^('.StringHelper::substr($alpha,0,1);
			for($i=1; $i<StringHelper::strlen($alpha); $i++) :
				$regexp .= '|'.StringHelper::substr($alpha,$i,1);
			endfor;
			$regexp .= ')"';
		}

		else if (count($range) == 2)
		{

			// Get range characters
			$startletter = $range[0];  $endletter = $range[1];

			// ERROR CHECK: Range START and END are single character strings
			if (StringHelper::strlen($startletter) != 1 || StringHelper::strlen($endletter) != 1) {
				echo "Error in Alpha Index<br>letter range: ".$alpha." start and end must be one character<br>";
				return '';
			}

			// Get ord of characters and their rangle length
			$startord=FLEXIUtilities::uniord($startletter);
			$endord=FLEXIUtilities::uniord($endletter);
			$range_length = $endord - $startord;

			// ERROR CHECK: Character range has at least one character
			if ($range_length > 50 || $range_length < 1) {
				// A sanity check that the range is something logical and that
				echo "Error in Alpha Index<br>letter range: ".$alpha.", is incorrect or contains more that 50 characters<br>";
				return '';
			}

			// Check if any character out of the range characters exists
			// Meaning (There is at least on item title starting with one of the range characters)
			$regexp = '"^('.$startletter;
			for($uord=$startord+1; $uord<=$endord; $uord++) :
				$regexp .= '|'.FLEXIUtilities::unichr($uord);
			endfor;
			$regexp .= ')"';

		} else {
			echo "Error in Alpha Index<br>incorrect letter range: ".$alpha."<br>";
			return '';
		}

		$where = '';
		if ( !empty($regexp) )
		{
			if ($alpha == '0') {
				$where = ' AND ( CONVERT (( i.title ) USING BINARY) REGEXP CONVERT ('.$regexp.' USING BINARY) )' ;
			}
			elseif (!empty($alpha)) {
				$where = ' AND ( CONVERT (LOWER( i.title ) USING BINARY) REGEXP CONVERT ('.$regexp.' USING BINARY) )' ;
			}
			//$alpha_term = $this->_db->escape( '^['.$alpha.']', true );
			//$where = ' AND LOWER( i.title ) RLIKE '.$this->_db->Quote( $alpha_term, false );
		}

		$this->_active_ai = $alpha;  // Set _relevant _active_* FLAG
		return $where;
	}


	/**
	 * Method to build the childs categories query
	 *
	 * @access private
	 * @return string
	 */
	function _buildChildsQuery($id=0, $compact = false)
	{
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$show_noauth = $this->_params->get('show_noauth', 0);   // Show unauthorized items

		// Select only categories that user has view access, if listing of unauthorized content is not enabled
		$joinaccess = '';
		$andaccess = '';
		if (!$show_noauth)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$andaccess .= ' AND c.access IN (0,'.$aid_list.')';
		}

		// AND-WHERE clause : filter by parent category (-ies)
		if ($id) $id_arr = array($id);
		else $id_arr  = $this->_id ? array($this->_id) : $this->_ids;
		$id_list = implode(',', $id_arr);
		$andparent = ' AND c.parent_id IN ('. $id_list .')';

		// ORDER BY clause
		$orderby = $this->_buildCatOrderBy();

		// JOIN clause : category creator (needed for J2.5 category ordering)
		$creator_join = ' LEFT JOIN #__users AS u ON u.id = c.created_user_id';

		$query = $compact ? 'SELECT c.id, c.title, c.description, c.params,' : 'SELECT c.*,';
		$query .= ' CASE WHEN CHAR_LENGTH( c.alias ) THEN CONCAT_WS( \':\', c.id, c.alias ) ELSE c.id END AS slug'
			. ' FROM #__categories AS c'
			. $joinaccess
			. $creator_join
			. ' WHERE c.published = 1'
			.(FLEXI_J16GE ? ' AND c.extension='.$this->_db->Quote(FLEXI_CAT_EXTENSION) : '')
			. $andparent
			. $andaccess
			. $orderby
			;
		return $query;
	}


	/**
	 * Method to get the assigned items for a category
	 *
	 * @access private
	 * @return int
	 */
	function _getassigned($id)
	{
		$counts = $this->_getassignedMany(array((int) $id));

		return $counts[(int) $id];
	}


	/**
	 * Method to get the number of assigned items of several categories (each including its sub-categories)
	 * with one query
	 *
	 * @param   int[]  $ids  Category ids
	 *
	 * @return  int[]  Item count per category id
	 */
	function _getassignedMany($ids)
	{
		global $globalcats;

		$ids = array_values(array_unique(array_map('intval', $ids)));

		if (!$ids)
		{
			return array();
		}

		// Map every counted category to the requested category whose sub-tree contains it. The sub-trees of
		// sibling categories do not overlap, so COUNT(DISTINCT itemid) per group equals one count per category.
		// If they do overlap (e.g. a multi-category view of nested categories), count each category separately.
		$tree_of = array();
		$overlap = false;

		foreach ($ids as $id)
		{
			$list = !empty($globalcats[$id]->descendants) ? $globalcats[$id]->descendants : $id;

			foreach (array_map('intval', explode(',', $list)) as $catid)
			{
				$overlap = $overlap || isset($tree_of[$catid]);
				$tree_of[$catid] = $id;
			}
		}

		if ($overlap && count($ids) > 1)
		{
			$counts = array();

			foreach ($ids as $id)
			{
				$counts += $this->_getassignedMany(array($id));
			}

			return $counts;
		}

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// Get the view's parameters
		$use_tmp = true;

		// Date-Times are stored as UTC, we should use current UTC time to compare and not user time (requestTime),
		//  thus the items are published globally at the time the author specified in his/her local clock
		//$app  = \Joomla\CMS\Factory::getApplication();
		//$now  = FLEXI_J16GE ? $app->requestTime : $app->get('requestTime');   // NOT correct behavior it should be UTC (below)
		//$date = \Joomla\CMS\Factory::getDate();
		//$now  = FLEXI_J16GE ? $date->toSql() : $date->toMySQL();              // NOT good if string passed to function that will be cached, because string continuesly different
		$_nowDate = 'UTC_TIMESTAMP()'; //$db->Quote($now);
		$nullDate = $db->getNullDate();

		// Get some parameters and other info
		$catlang = $this->_params->get('language', '');          // Category language (currently UNUSED)
		$lang = flexicontent_html::getUserCurrentLang();  // Get user current language
		$filtercat  = $this->_params->get('filtercat', 0);       // Filter items using currently selected language

		// Show special state items
		$show_noauth = $this->_params->get('show_noauth', 0);   // Show unauthorized items
		$show_owned = $this->_params->get('show_owned', 1);     // Show items owned by current user, regardless of their state
		// Trashed items are listed only when this is set to Show, and only to users who may ignore the state of items.
		// The name is not 'show_trashed': that older option worked the wrong way round, and its stored values are not read
		$show_trashed = (int) $this->_params->get('show_trashed_items', 0);

		// First thing we need to do is to select only the requested items
		$where = ' WHERE 1 ';
		if ($this->_authorid)
			$where .= ' AND i.created_by = ' . $db->Quote($this->_authorid);

		// Filter the category view with the current user language
		if ($filtercat)
		{
			$lta = $use_tmp ? 'i': 'ie';
			//$where .= ' AND ( '.$lta.'.language LIKE ' . $db->Quote( $lang .'%' ) . ' OR '.$lta.'.language="*" ) ';
			$where .= ' AND (' . $lta . ' .language = ' . $db->Quote(\Joomla\CMS\Factory::getApplication()->getLanguage()->getTag()) . ' OR ' . $lta . '.language = ' . $db->Quote('*') . ')';
		}

		// Get privilege to view non viewable items (upublished, archived, trashed, expired, scheduled).
		// NOTE:  ACL view level is checked at a different place
		$ignoreState =  $this->_params->get('use_list_items_in_any_state_acl', 0) && $user->authorise('flexicontent.ignoreviewstate', 'com_flexicontent');

		if (!$ignoreState)
		{
			$OR_isOwner = $user->id && $show_owned ? ' OR i.created_by = ' . $user->id : '';
			//$OR_isModifier = $user->id ? ' OR i.modified_by = ' . $user->id : '';

			// Limit by publication state. Exception: when displaying personal user items or items modified by the user
			$where .= ' AND ( i.state IN (1, -5) ' . $OR_isOwner . ')';   // . $OR_isModifier

			// Limit by publish up/down dates. Exception: when displaying personal user items or items modified by the user
			$where .= ' AND ( ( i.publish_up is NULL OR i.publish_up = '.$db->Quote($nullDate).' OR i.publish_up <= '.$_nowDate.' ) ' . $OR_isOwner . ')';   // . $OR_isModifier
			$where .= ' AND ( ( i.publish_down is NULL OR i.publish_down = '.$db->Quote($nullDate).' OR i.publish_down >= '.$_nowDate.' ) ' . $OR_isOwner . ')';   // . $OR_isModifier
		}

		// Trashed items are listed only to users who may list items in any state, and only when the option says Show.
		// The exception for owned items (above) does not include them: Hide leaves them out for everybody
		if (!$ignoreState || !$show_trashed)
		{
			$where .= ' AND ( i.state <> -2)';
		}

		// Count items according to full depth level !!!
		$where .= ' AND rel.catid IN (' . implode(',', array_keys($tree_of)) . ')';

		// Select only items that user has view access, if listing of unauthorized content is not enabled
		// Checking item, category, content type access level
		if (!$show_noauth)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$where .= ' AND ty.access IN (0,'.$aid_list.')';
			$where .= ' AND mc.access IN (0,'.$aid_list.')';
			$where .= ' AND  i.access IN (0,'.$aid_list.')';
		}

		// Group by the requested category that each counted category belongs to
		$group_of = array();

		foreach ($ids as $id)
		{
			$group_of[] = ' WHEN rel.catid IN (' . implode(',', array_keys($tree_of, $id, true)) . ') THEN ' . $id;
		}

		$query 	= 'SELECT CASE' . implode('', $group_of) . ' END AS cnt_catid, COUNT(DISTINCT rel.itemid) AS cnt'
			. ' FROM #__flexicontent_cats_item_relations AS rel'
			. (!$use_tmp ?
				' JOIN #__content AS i ON rel.itemid = i.id' :
				' JOIN #__flexicontent_items_tmp AS i ON rel.itemid = i.id' )
			. (!$use_tmp ? ' JOIN #__flexicontent_items_ext AS ie ON rel.itemid = ie.item_id' : '' )
			. ' JOIN #__flexicontent_types AS ty ON ' .(!$use_tmp ? 'ie' : 'i'). '.type_id = ty.id'
			. ' JOIN #__categories AS mc ON mc.id =   i.catid AND mc.published = 1'
			. $where
			. ' GROUP BY cnt_catid'
			;

		$counts = array_fill_keys($ids, 0);

		foreach ($db->setQuery($query)->loadObjectList() as $row)
		{
			$counts[(int) $row->cnt_catid] = (int) $row->cnt;
		}

		return $counts;
	}


	/**
	 * Method to return sub categories of the give category id
	 * todo: see above and merge
	 *
	 * @access private
	 * @return array
	 */
	function _getsubs($id)
	{
		$user			= \Joomla\CMS\Factory::getApplication()->getIdentity();
		$show_noauth = $this->_params->get('show_noauth', 0);   // Show unauthorized items

		// Where
		$where = ' WHERE c.published = 1';
		$where .= ' AND c.parent_id = '. (int)$id;

		// Select only categories that user has view access, if listing of unauthorized content is not enabled
		$joinaccess = '';
		$andaccess = '';
		if (!$show_noauth)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$andaccess .= ' AND c.access IN (0,'.$aid_list.')';
		}

		// *** Removed : (a) Retrieving all category columns and (b) ordering categories,
		// since this is currently only used for counting subcategories ... so only category ids are retrieved
		$creator_join = FLEXI_J16GE ? ' LEFT JOIN #__users AS u ON u.id = c.created_user_id' : '';
		$orderby = $this->_buildCatOrderBy();

		$query = 'SELECT DISTINCT c.id '
			. ' FROM #__categories as c'
			. $joinaccess
			. $creator_join
			. $where
			. $andaccess
			. $orderby
			;

		$this->_db->setQuery($query);
		$subcats = $this->_db->loadObjectList();

		return $subcats;
	}


	/**
	 * Method to return the sub categories of several categories with one query
	 *
	 * @param   int[]  $ids  Parent category ids
	 *
	 * @return  array  Per parent id, the same list of objects (with an 'id' property) that _getsubs() returns
	 */
	function _getsubsMany($ids)
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));

		if (!$ids)
		{
			return array();
		}

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$show_noauth = $this->_params->get('show_noauth', 0);   // Show unauthorized items

		$where = ' WHERE c.published = 1'
			. ' AND c.parent_id IN (' . implode(',', $ids) . ')';

		// Select only categories that user has view access, if listing of unauthorized content is not enabled
		if (!$show_noauth)
		{
			$aid_list = implode(',', \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id));
			$where .= ' AND c.access IN (0,' . $aid_list . ')';
		}

		// No DISTINCT: the join to the creator is one-to-one, so no category can be returned twice,
		// and MySQL's ONLY_FULL_GROUP_BY mode rejects DISTINCT with an ordering column that is not selected
		$query = 'SELECT c.id, c.parent_id'
			. ' FROM #__categories as c'
			. ' LEFT JOIN #__users AS u ON u.id = c.created_user_id'
			. $where
			. $this->_buildCatOrderBy()
			;

		$subcats = array();

		foreach ($this->_db->setQuery($query)->loadObjectList() as $row)
		{
			$subcats[(int) $row->parent_id][] = (object) array('id' => $row->id);
		}

		return $subcats;
	}

	/**
	 * Method to get the children of a category
	 *
	 * @access private
	 * @return array
	 */

	function getChilds()
	{
		// Make sure category has been loaded
		$this->getCategory();

		// Author layout lists only items, category filters must not produce sub-category links
		if ($this->_layout == 'author' || (!$this->_id && !count($this->_ids)))
		{
			return array();
		}

		$show_itemcount   = $this->_params->get('show_itemcount', 1);

		$print_logging_info = $this->_params->get('print_logging_info');
		if ( $print_logging_info )  global $fc_run_times;

		$query = $this->_buildChildsQuery();
		$this->_childs = $this->_getList($query);

		// Item counts and sub-category lists of all children, one query each (was two queries per child)
		$ids = array_map(function ($c) { return (int) $c->id; }, $this->_childs);

		if ( $print_logging_info )  $start_microtime = microtime(true);
		$counts  = $show_itemcount ? $this->_getassignedMany($ids) : array();
		if ( $print_logging_info ) @$fc_run_times['item_counting_sub_cats'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
		$subcats = $this->_getsubsMany($ids);

		foreach ($this->_childs as $category)
		{
			$category->assigneditems = $show_itemcount ? ($counts[(int) $category->id] ?? 0) : null;
			$category->subcats = $subcats[(int) $category->id] ?? array();
		}

		return $this->_childs;
	}



	/**
	 * Method to get the children of a category
	 *
	 * @access private
	 * @return array
	 */

	function getPeers($compact = false)
	{
		// Make sure category has been loaded
		$this->getCategory();

		if (!$this->_id || !$this->_category)
		{
			return array();
		}

		$show_itemcount   = $this->_params->get('show_itemcount_peercat', $compact ? 0 : 1);

		$print_logging_info = $this->_params->get('print_logging_info');
		if ( $print_logging_info )  global $fc_run_times;

		$query = $this->_buildChildsQuery($this->_category->parent_id, $compact);
		$this->_peers = $this->_getList($query);

		// Item counts and sub-category lists of all peers, one query each (was two queries per peer)
		$ids = array_map(function ($c) { return (int) $c->id; }, $this->_peers);

		if ( $print_logging_info )  $start_microtime = microtime(true);
		$counts  = $show_itemcount ? $this->_getassignedMany($ids) : array();
		if ( $print_logging_info ) @$fc_run_times['item_counting_peer_cats'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
		$subcats = $this->_getsubsMany($ids);

		foreach ($this->_peers as $category)
		{
			$category->assigneditems = $show_itemcount ? ($counts[(int) $category->id] ?? 0) : null;
			$category->subcats = $subcats[(int) $category->id] ?? array();
		}

		return $this->_peers;
	}


	/**
	 * Method to load the Category
	 *
	 * @access public
	 * @return array
	 */
	function getCategory($pk = null, $raiseErrors = true, $checkAccess = true, $checkPublished = true)
	{
		// Return cached result if category has been loaded already (false means category view without current category)
		if ($this->_category !== null)
		{
			return $this->_category;
		}

		// Initialize some vars
		$app  = \Joomla\CMS\Factory::getApplication();
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Set a specific id
		if ($pk)
		{
			$this->_id = $pk;
		}

		$cat_required = $this->_layout == '';
		$cat_usable   = !$this->_layout || $this->_layout!='mcats';

		// Clear category id, if current layout cannot be limited to a specific category
		$this->_id = $cat_usable ? $this->_id : 0;

		if ($this->_id)
		{
			require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.categories.php');  // If category model is loaded from 3rd party code
			$catshelper = new flexicontent_cats($this->_id);
			$parents    = $catshelper->getParentlist($all_cols=false);
			$parents_published = true;

			// Check if category's parents are published
			if ($checkPublished)
			{
				foreach($parents as $parent)
				{
					if (!$parent->published)
					{
						$parents_published = false;
						break;
					}
				}
			}

			/**
			 * Retrieve category data, but ONLY if current layout can use it, ('mcats' does not since it uses multiple ids)
			 */
			if ($parents_published)
			{
				$query 	= 'SELECT c.*,'
					. ' CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as slug'
					. ' FROM #__categories AS c'
					. ' WHERE c.id = '.$this->_id
					. ($checkPublished ? ' AND c.published = 1' : '') . ' AND c.extension=' . $this->_db->Quote(FLEXI_CAT_EXTENSION)
					;
				$this->_db->setQuery($query);
				$_category = $this->_db->loadObject();   // False if not found or unpublished
			}

			// A parent category is unpublished
			else
			{
				$_category = false;
			}
		}

		// No category id given, or category id is not applicable for current layout
		else
		{
			$_category = false;
		}


		/**
		 * Check category was found / is published, and throw an error. Note that an empty
		 * layout means single category view, so raise an error if category id is missing
		 */

		if (($this->_id || $cat_required) && !$_category)
		{
			$err_mssg = $err_type = false;
			if (!$_category) {
				$err_mssg = \Joomla\CMS\Language\Text::sprintf( 'FLEXI_CONTENT_CATEGORY_NOT_FOUND_OR_NOT_PUBLISHED', $this->_id );
				$err_type = 404;
			}

			// Throw error -OR- return if errors suppresed
			if ($err_mssg)
			{
				if (!$raiseErrors) return false;
				throw new Exception($err_mssg, $err_type);
			}
		}


		/**
		 * Some layouts optionally limit to a specific category, for these
		 * create an empty category data object (if one was not created already)
		 */

		if ($this->_layout)
		{
			if ($this->_layout!='mcats' && !empty($_category))
			{
				$this->_category = $_category;
			}
			else
			{
				$this->_category = new stdClass;
				$this->_category->published = 1;
				$this->_category->id = $this->_id;   // can be zero for layouts: author/myitems/favs/tags, etc
				$this->_category->title = '';
				$this->_category->description = '';
				$this->_category->slug = '';
				$this->_category->ids = $this->_ids; // mcats layout but it can be empty, to allow all categories
			}
		}

		else
		{
			$this->_category = $_category;
		}


		/**
		 * Check for proper layout configuration and throw error
		 */

		if ($this->_layout)
		{
			$err_mssg = $err_type = false;

			switch($this->_layout)
			{
				case 'author':
					if (!$this->_authorid)
					{
						$err_mssg = \Joomla\CMS\Language\Text::_( 'FLEXI_CANNOT_LIST_CONTENT_AUTHORID_NOT_SET');
						$err_type = 404;
					}
					break;

				case 'tags':
					if (!$this->_tagid)
					{
						$err_mssg = \Joomla\CMS\Language\Text::_( 'FLEXI_CANNOT_LIST_CONTENT_TAGID_NOT_SET');
						$err_type = 404;
					} elseif (!$this->getTag())
					{
						$err_mssg = \Joomla\CMS\Language\Text::_( 'JERROR_LAYOUT_PAGE_NOT_FOUND');
						$err_type = 404;
					}
					break;

				case 'myitems':
					if (!$this->_authorid)
					{
						$err_mssg = \Joomla\CMS\Language\Text::_( 'FLEXI_LOGIN_TO_DISPLAY_YOUR_CONTENT');
						$err_type = 403;
						$login_redirect = true;
					}
					break;

				case 'favs':
					if (!$this->_uid)
					{
						// Get Favourites field configuration
						$favs_field = reset(FlexicontentFields::getFieldsByIds(array(12)));
						$favs_field->parameters = new \Joomla\Registry\Registry($favs_field->attribs);
						$allow_guests_favs = $favs_field->parameters->get('allow_guests_favs', 1);
						if (!$allow_guests_favs)
						{
							$err_mssg = \Joomla\CMS\Language\Text::_( 'FLEXI_LOGIN_TO_DISPLAY_YOUR_FAVOURED_CONTENT');
							$err_type = 403;
							$login_redirect = true;
						}
					}
					break;

				default:
					if (!in_array($this->_layout, array('favs','tags','mcats','myitems','author')))
					{
						$err_mssg = \Joomla\CMS\Language\Text::sprintf( 'FLEXI_CONTENT_LIST_LAYOUT_IS_NOT_SUPPORTED', $this->_layout );
						$err_type = 404;
					}
					break;
			}

			// Raise a notice and redirect
			if ($err_mssg)
			{
				if (!$raiseErrors)
				{
					return false;
				}

				if (!empty($login_redirect))
				{
					// redirect unlogged user to login
					$uri		= \Joomla\CMS\Uri\Uri::getInstance();
					$return	= $uri->toString();
					$url  = $this->_params->get('login_page', 'index.php?option=com_users&view=login');
					$return = strtr(base64_encode($return), '+/=', '-_,');
					$url .= '&return='.$return; // '&return='.base64_encode($return);
					$url .= '&isfcurl=1';

					$app->setHeader('status', $err_type, true);
					$app->enqueueMessage($err_mssg, 'error');
					$app->redirect($url);
				}
				else
				{
					throw new Exception($err_mssg, $err_type);
				}
			}
		}


		/**
		 * Force loading of category parameters
		 */

		$this->_loadCategoryParams($force=true);
		$this->_category->parameters = $this->_params;
		$this->_category->metadata = $this->_category->id
			? new \Joomla\Registry\Registry($this->_category->metadata)
			: null;


		/**
		 * Check whether category access level allows access and throw errors
		 * but skip checking Access if so requested via function parameter
		 */

		if (!$checkAccess)
		{
			return $this->_category;
		}

		$canread = true;

		// Check access level of category and of its parents
		if ($this->_id)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$allowed_levels = array_flip($aid_arr);
			$canread = isset($allowed_levels[$this->_category->access]);

			if ($canread)
			{
				foreach($parents as $parent)
				{
					if (!isset($allowed_levels[$parent->access]))
					{
						$canread = false;
						break;
					}
				}
			}
		}

		// Handle unreadable category (issue 403 unauthorized error, redirecting unlogged users to login)
		if ($this->_id && !$canread)
		{
			if ($user->guest)
			{
				// Redirect to login
				$uri		= \Joomla\CMS\Uri\Uri::getInstance();
				$return	= $uri->toString();
				$url  = $this->_params->get('login_page', 'index.php?option=com_users&view=login');
				$return = strtr(base64_encode($return), '+/=', '-_,');
				$url .= '&return='.$return; // '&return='.base64_encode($return);
				$url .= '&isfcurl=1';

				$app->setHeader('status', 403, true);
				$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_LOGIN_TO_ACCESS', $url), 'error');
				$app->redirect($url);
			}

			elseif ($this->_params->get('unauthorized_page', ''))
			{
				$app->redirect($this->_params->get('unauthorized_page'));
			}

			else
			{
				$app->setHeader('status', 403, true);
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_VIEW'), 'error');
				$app->redirect('index.php');
			}
		}

		return $this->_category;
	}


	/**
	 * Method to load the Tags Data, when layout is 'tags'
	 *
	 * @access public
	 * @return array
	 */
	function getTag()
	{
		if (!$this->_tagid)
		{
			$this->_tag = false;
		}

		// Return cached result if tag has been already loaded (false means category view without tag)
		if ($this->_tag !== null)
		{
			return $this->_tag;
		}

		// Load tag data
		$query = $this->_db->getQuery(true)
			->select('ft.*')
			->select('CASE WHEN CHAR_LENGTH(ft.alias) THEN CONCAT_WS(\':\', ft.id, ft.alias) ELSE ft.id END as slug')
			->from('#__flexicontent_tags AS ft')
			->where('ft.id = ' . (int) $this->_tagid)
			;

		$this->_tag = $this->_db->setQuery($query)->loadObject();

		// Abort further execution if tag not found
		if (!$this->_tag)
		{
			return $this->_tag;
		}

		// Get the linked joomla tag
		if (!empty($this->_tag->jtag_id))
		{
			$query = $this->_db->getQuery(true)
				->select('t.*')
				->from('#__tags AS t')
				->where('t.id = ' . (int) $this->_tag->jtag_id)
				;
			$this->_tag->jtag = $this->_db->setQuery($query)->loadObject();
		}
		else
		{
			$this->_tag->jtag = false;
		}

		// Assign tag parameters from Joomla tag params
		$this->_tag->params = $this->_tag->jtag
			? new \Joomla\Registry\Registry($this->_tag->jtag->params)
			: null;

		// Assign tag metadata parameters from Joomla tag metadata params
		if ($this->_tag->jtag)
		{
			$this->_tag->jtag->metadata = $this->_tag->jtag
				? new \Joomla\Registry\Registry($this->_tag->jtag->metadata)
				: null;
		}

		return $this->_tag;
	}


	/**
	 * Method to decide which item layout to use
	 *
	 * @access	public
	 * @param	int item identifier
	 */
	function decideLayout(&$params)
	{
		$fallback = 'grid';
		$app      = \Joomla\CMS\Factory::getApplication();

		// Decide to use MOBILE or DESKTOP category template layout
		$useMobile = (int) $params->get('use_mobile_layouts', 0 );

		if ($useMobile)
		{
			$force_desktop_layout = $params->get('force_desktop_layout', 0 );
			$mobileDetector       = flexicontent_html::getMobileDetector();

			$isMobile  = $mobileDetector->isMobile();
			$isTablet  = $mobileDetector->isTablet();
			$useMobile = $force_desktop_layout  ?  $isMobile && !$isTablet  :  $isMobile;
		}

		$_clayout = $useMobile ? 'clayout_mobile' : 'clayout';

		// A. Get category layout from HTTP request
		$clayout = $this->_clayout === '__request__'
			? $app->input->getCmd('clayout', false)
			: false;

		// B. Get category layout from the -- configuration parameter name -- (that was decided above)
		if (!$clayout)
		{
			$clayout = $params->get($_clayout, $fallback);
		}

		// Get all templates from cache, (without loading any language file this will be done at the view)
		$themes = flexicontent_tmpl::getTemplates();

		// Verify the category layout exists
		if (!isset($themes->category->{$clayout}))
		{
			$component_default_layout = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('clayout');

			$fixed_clayout = isset($themes->category->{$component_default_layout})
				? $component_default_layout
				: $fallback;

			//echo "<pre>"; debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); echo "</pre>";
			\Joomla\CMS\Factory::getApplication()->enqueueMessage('
				Current category Layout (template) is \'' . $clayout . '\' does not exist<br/>
				- Please correct this in the URL or in Content Type configuration.<br/>
				- Using Template Layout: \'' . $fixed_clayout . '\'
			', 'notice');
			$clayout = $fixed_clayout;

			// Manually load Template-Specific language file of back fall clayout
			FLEXIUtilities::loadTemplateLanguageFile($clayout);
		}


		/**
		 * Finally set the clayout (template name) into model / category's parameters / HTTP Request
		 */

		$this->setCatLayout($clayout);

		// Set possibly modified clayout (a) into category parameters and (b) into HTTP request
		$params->set('clayout', $clayout);
		$app->input->set('clayout', $clayout);
	}



	/**
	 * Function to check if current menu is a good match of current view,
	 * This is useful for deciding to use its parameters for current view
	 *
	 * @access	private
	 * @return	void
	 * @since	1.5
	 */
	public function menuMatches($menu)
	{
		if (!$menu)
		{
			return false;
		}

		$view_ok      = @$menu->query['view']    == 'category';
		$cid_ok       = @$menu->query['cid']     == $this->_id || ( $this->_layout && empty($menu->query['cid']) );
		$layout_ok    = @$menu->query['layout']  == $this->_layout;

		// Examine author only for author layout, !! thus ignoring empty author_id when layout is 'myitems' or 'favs', for them this is set explicitely (* see populateRecordState() function)
		$authorid_ok  = $this->_layout !== 'author' || empty($menu->query['authorid']) || $menu->query['authorid'] == $this->_authorid;

		// Examine tagid only for tags layout
		$tagid_ok     = $this->_layout !== 'tags'   || empty($menu->query['tagid'])    || $menu->query['tagid'] == $this->_tagid;
		
		// Examine cids only for mcats layout
		if ($this->_layout !== 'mcats')
		{
			$cids_ok = true;
		}
		else
		{
			$_cids = @$menu->query['cids'];

			if (!is_array($_cids))
			{
				$_cids = preg_replace('/[^0-9,]/i', '', (string) $_cids);
				$_cids = explode(',', $_cids);
			}

			$_cids = ArrayHelper::toInteger($_cids);
			$diff = array_diff($this->_ids, $_cids);
			$cids_ok = count($diff) === 0;
		}

		$matched = $view_ok && $cid_ok & $layout_ok && $authorid_ok && $cids_ok;
		return $matched;
	}


	/**
	 * Method to load content article parameters
	 *
	 * @access	private
	 * @return	void
	 * @since	1.5
	 */
	private function _loadCategoryParams($force=false)
	{
		if ( $this->_params !== NULL && !$force ) return;
		$id = (int)$this->_id;

		$app  = \Joomla\CMS\Factory::getApplication();
		$menu = $app->getMenu()->getActive();     // Retrieve active menu item
		if ($menu)
			$menu_params = $menu->getParams();

		// a. Clone component parameters ... we will use these as parameters base for merging
		$compParams = clone(\Joomla\CMS\Component\ComponentHelper::getComponent('com_flexicontent')->params);     // Get the COMPONENT only parameters

		$debug_inheritcid = $app->input->get('print', null, 'cmd') ? 0 : $compParams->get('debug_inheritcid');
		if ($debug_inheritcid) {
			$merge_stack = array();
			array_push($merge_stack, "CLONED COMPONENT PARAMETERS");
			array_push($merge_stack, "MERGED LAYOUT PARAMETERS");
		}

		// b. Retrieve category parameters and create parameter object
		if ($id)
		{
			// getCategory() has just loaded this row with all its columns
			$catParams = !empty($this->_category) && (int) $this->_category->id === (int) $id && is_string($this->_category->params)
				? $this->_category->params
				: $this->_db->setQuery('SELECT params FROM #__categories WHERE id = ' . $id)->loadResult();
			$catParams = $this->_new_JRegistry($catParams);
		}
		else
		{
			$catParams = new \Joomla\Registry\Registry();
		}


		// c. Retrieve author parameters if using displaying AUTHOR/MYITEMS layouts, and merge them into category parameters
		if ($this->_authorid!=0)
		{
			$query = 'SELECT author_basicparams, author_catparams FROM #__flexicontent_authors_ext WHERE user_id = ' . $this->_authorid;
			$this->_db->setQuery($query);
			$author_extdata = $this->_db->loadObject();

			if ($author_extdata)
			{
				// Merge author basic parameters
				$_author_basicreg = $this->_new_JRegistry($author_extdata->author_basicparams);
				if ($_author_basicreg->get('orderbycustomfieldid')==="0") $_author_basicreg->set('orderbycustomfieldid', '');
				$catParams->merge( $_author_basicreg );

				// Merge author OVERRIDDEN category parameters
				$_author_catreg = $this->_new_JRegistry($author_extdata->author_catparams);
				if ( $_author_basicreg->get('override_currcat_config',0) ) {
					if ($_author_catreg->get('orderbycustomfieldid')==="0") $_author_catreg->set('orderbycustomfieldid', '');
					$catParams->merge( $_author_catreg );
				}
			}
		}


		// d. Retrieve inherited parameter and create parameter objects
		global $globalcats;
		$heritage_stack = array();
		$inheritcid = $catParams->get('inheritcid', '');
		$inheritcid_comp = $compParams->get('inheritcid', -1);
		$inherit_parent = $inheritcid==='-1' || ($inheritcid==='' && $inheritcid_comp);

		// CASE A: inheriting from parent category tree
		if ( $id && $inherit_parent && !empty($globalcats[$id]->ancestorsonly) ) {
			$order_clause = 'level';  // 'FIELD(id, ' . $globalcats[$id]->ancestorsonly . ')';
			$query = 'SELECT title, id, params FROM #__categories'
				.' WHERE id IN ( ' . $globalcats[$id]->ancestorsonly . ')'
				.' ORDER BY '.$order_clause.' DESC';
			$this->_db->setQuery($query);
			$catdata = $this->_db->loadObjectList('id');

			if (!empty($catdata))
			{
				foreach ($catdata as $parentcat)
				{
					$parentcat->params = $this->_new_JRegistry($parentcat->params);
					array_push($heritage_stack, $parentcat);
					$inheritcid = $parentcat->params->get('inheritcid', '');
					$inherit_parent = $inheritcid==='-1' || ($inheritcid==='' && $inheritcid_comp);
					if ( !$inherit_parent ) break; // Stop inheriting from further parent categories
				}
			}
		}

		// CASE B: inheriting from specific category
		elseif ($id && $inheritcid > 0 && !empty($globalcats[$inheritcid]))
		{
			$query = 'SELECT title, params FROM #__categories WHERE id = '. $inheritcid;
			$this->_db->setQuery($query);
			$catdata = $this->_db->loadObject();

			if ($catdata)
			{
				$catdata->params = $this->_new_JRegistry($catdata->params);
				array_push($heritage_stack, $catdata);
			}
		}


		// *******************************************************************************************************************
		// Start merging of parameters, OVERRIDE ORDER: layout(template-manager)/component/ancestors-cats/category/author/menu
		// *******************************************************************************************************************

		// -1. layout parameters will be placed on top at end of this code ...

		// 0. Start from component parameters
		$params = new \Joomla\Registry\Registry();
		$params->merge($compParams);

		// 1. Merge category's inherited parameters (e.g. ancestor categories or specific category)
		while (!empty($heritage_stack)) {
			$catdata = array_pop($heritage_stack);
			if ($catdata->params->get('orderbycustomfieldid')==="0") $catdata->params->set('orderbycustomfieldid', '');
			$params->merge($catdata->params);
			if ($debug_inheritcid) array_push($merge_stack, "MERGED CATEGORY PARAMETERS of (inherit-from) category: ".$catdata->title);
		}

		// 2. Merge category parameters (potentially overriden via  author's category parameters)
		if ($catParams->get('orderbycustomfieldid')==="0") $catParams->set('orderbycustomfieldid', '');
		$params->merge($catParams);
		if ($debug_inheritcid && $id)
			array_push($merge_stack, "MERGED CATEGORY PARAMETERS of current category");
		if ($debug_inheritcid && $this->_authorid && !empty($_author_catreg) && $_author_catreg->get('override_currcat_config',0))
			array_push($merge_stack, "MERGED CATEGORY PARAMETERS of (current) author: {$this->_authorid}");

		// g. Verify menu item points to current FLEXIcontent object, and then merge menu item parameters
		if ( $menu && !empty($this->mergeMenuParams) )
		{
			$this->_menu_itemid = $menu->id;

			// We will merge menu parameters last, thus overriding the default categories parameters if either
			// (a) override is enabled in the menu or (b) category Layout is 'myitems' or 'favs' or 'tags' or 'mcats' which has no default parameters
			$menu_matches = $this->menuMatches($menu);
			$overrideconf = $menu_params->get('override_defaultconf',0) || $this->_layout=='myitems' || $this->_layout=='favs' || $this->_layout=='mcats' || $this->_layout=='tags';

			if ( $menu_matches && $overrideconf ) {
				// Add - all - menu parameters related or not related to category parameters override
				if ($menu_params->get('orderbycustomfieldid')==="0") $menu_params->set('orderbycustomfieldid', '');
				$params->merge($menu_params);
				if ($debug_inheritcid) array_push($merge_stack, "MERGED CATEGORY PARAMETERS of (current) menu item: ".$menu->id);
			} else if ($menu_matches) {
				// Add menu parameters - not - related to category parameters override
				$params->set( 'page_title', $menu_params->get('page_title') );
				$params->set( 'show_page_heading', $menu_params->get('show_page_heading') );
				$params->set( 'page_heading', $menu_params->get('page_heading') );
			}
			// Always add these
			$params->set( 'item_depth', $menu_params->get('item_depth') );
			$params->set( 'pageclass_sfx', $menu_params->get('pageclass_sfx') );

			// Author layout item limits are menu item settings (not part of the overridable category configuration)
			if ($this->_layout == 'author')
			{
				$params->set( 'author_limit_total', $menu_params->get('author_limit_total', 0) );
				$params->set( 'author_limit_per_cat', $menu_params->get('author_limit_per_cat', 0) );
			}
		}


		// Parameters meant for lists
		$params->set('show_editbutton', $params->get('show_editbutton_lists', 1));
		$params->set('show_deletebutton', $params->get('show_deletebutton_lists', 0));
		$params->set('show_state_icon', $params->get('show_state_icon_lists', 0));
		$params->set('show_title', $params->get('show_title_lists', 1));
		$params->set('link_titles', $params->get('link_titles_lists', 1));

		// Set filter values (initial or locked) via configuration parameters
		if ($params->get('use_persistent_filters')) FlexicontentFields::setFilterValues( $params, 'persistent_filters', $is_persistent=1);
		if ($compParams->get('frontend_field_filters', 1))
		{
			FlexicontentFields::setFilterValues($params, 'initial_filters', 0);
		}
		else
		{
			$params->set('frontend_field_filters', 0);
			$params->set('use_filters', 0);
		}

		if (!$compParams->get('frontend_text_search', 1))
		{
			$params->set('frontend_text_search', 0);
			$params->set('use_search', 0);
		}

		// Bugs of v2.0 RC2
		if (is_array($orderbycustomfieldid = $params->get('orderbycustomfieldid', 0)))
		{
			$app->enqueueMessage("FLEXIcontent versions up to to v2.0 RC2a, had a bug, please open category and resave it, you can use 'copy parameters' to quickly update many categories", 'notice');
			$params->set('orderbycustomfieldid', $orderbycustomfieldid[0]);
		}

		if (preg_match("/option=com_user&/", $params->get('login_page', '')))
		{
			$app->enqueueMessage("The login url seems to be wrongly set in the FLEXIcontent component configuration.<br /> Please replace: <u>option=com_user</u> with <u>option=com_users</u>", 'notice');
			$params->set('login_page', str_replace("com_user&", "com_users&", $params->get('login_page', '')));
		}


		// Retrieve Layout's parameters, also deciding the layout
		$this->decideLayout($params);
		$layoutParams = $this->getLayoutparams();
		$layoutParams = $this->_new_JRegistry($layoutParams);  //print_r($layoutParams);

		// Allow global layout parameters to be inherited properly, placing on TOP of all others
		$this->_params = clone($layoutParams);
		$this->_params->merge($params);
		$merge_stack[1] = "MERGED LAYOUT PARAMETERS of '".$this->_clayout ."'";

		if ($debug_inheritcid)
		{
			$app->enqueueMessage(implode("<br/>\n", $merge_stack));
		}

		// Set category id for TEXT autocomplete (maybe overriden by category filter 13 in getFilters)
		$this->_params->set('txt_ac_cid',  (!empty($this->_id) ? $this->_id : 'NA') );
		// Set category ids for TEXT autocomplete (maybe overriden by category filter 13 in getFilters)
  	$this->_params->set('txt_ac_cids', (!empty($this->_ids) ? $this->_ids : array()) );

		// Include subcat items
		$display_subcats = $this->_params->get('display_subcategories_items', 2);   // include subcategory items
		$this->_params->set('txt_ac_usesubs', (int) $display_subcats );

		// Also set into a global variable
		global $fc_catview;
		$fc_catview['params'] = $this->_params;
	}


	/**
	 * Method to get the active filter result
	 *
	 * @access private
	 * @return string
	 * @since 1.5
	 */
	function _getFiltered( &$filter, $value, $return_sql=true )
	{
		$field_type = $filter->field_type;

		if ( in_array($field_type, array('createdby','modifiedby','type','categories','tags')) )
		{
			$values = is_array($value) ? $value : array($value);
		}

		switch($field_type)
		{
			case 'language':
				$values_quoted = array();
				foreach ($values as $v) $values_quoted[] = $db->Quote($v);
				$query  = 'SELECT id'
						. ' FROM #__flexicontent_items_tmp'
						. ' WHERE language IN ('. implode(",", $values_quoted) .')';
				//$filter_query = ' AND i.created_by IN ('. implode(",", $values_quoted) .')';
				break;

			case 'createdby':
				$values = ArrayHelper::toInteger($values);  // Sanitize filter values as integers
				$query  = 'SELECT id'
						. ' FROM #__flexicontent_items_tmp'
						. ' WHERE created_by IN ('. implode(",", $values) .')';
				//$filter_query = ' AND i.created_by IN ('. implode(",", $values) .')';   // no db quoting needed since these were typecasted to ints
				break;

			case 'modifiedby':
				$values = ArrayHelper::toInteger($values);  // Sanitize filter values as integers
				$query  = 'SELECT id'
						. ' FROM #__flexicontent_items_tmp'
						. ' WHERE modified_by IN ('. implode(",", $values) .')';
				//$filter_query = ' AND i.modified_by IN ('. implode(",", $values) .')';   // no db quoting needed since these were typecasted to ints
				break;

			case 'type':
				$values = ArrayHelper::toInteger($values);  // Sanitize filter values as integers
				$query  = 'SELECT id'
						. ' FROM #__flexicontent_items_tmp'
						. ' WHERE type_id IN ('. implode(",", $values) .')';
				//$filter_query = ' AND ie.type_id IN ('. implode(",", $values) .')';   // no db quoting needed since these were typecasted to ints
				break;

			case 'state':
				$stateids = array ( 'PE' => -3, 'OQ' => -4, 'IP' => -5, 'P' => 1, 'U' => 0, 'A' => 2, 'T' => -2 );
				$values = is_array($value) ? $value : array($value);
				$filt_states = array();
				foreach ($values as $i => $v) if (isset($stateids[$v])) $filt_states[] = $stateids[$v];
				$query  = 'SELECT id'
						. ' FROM #__flexicontent_items_tmp'
						. ' WHERE ' . ($filt_states ? 'state IN ('. implode(",", $filt_states) .')' : '0=1');  // An unknown state matches nothing
				//$filter_query = !count($values) ? ' AND 1 ' : ' AND i.state IN ('. implode(",", $filt_states) .')';   // no db quoting needed since these were typecasted to ints
				break;

			case 'categories':
				$values = ArrayHelper::toInteger($values);  // Sanitize filter values as integers
				global $globalcats;
				$display_subcats = $this->_params->get('display_subcategories_items', 2);   // include subcategory items
				$query_catids = array();
				foreach ($values as $id)
				{
					if (!$id) continue;
					$query_catids[$id] = 1;
					if ( $display_subcats==2 && !empty($globalcats[$id]->descendantsarray) ) {
						foreach ($globalcats[$id]->descendantsarray as $subcatid) $query_catids[$subcatid] = 1;
					}
				}
				$query_catids = array_keys($query_catids);
				$query  = 'SELECT itemid'
						. ' FROM #__flexicontent_cats_item_relations'
						. ' WHERE ' . ($query_catids ? 'catid IN ('. implode(",", $query_catids) .')' : '0=1');  // An unknown category matches nothing
						;
				//$filter_query = ' AND rel.catid IN ('. implode(",", $values) .')';
				break;

			case 'tags':
				$values = ArrayHelper::toInteger($values);  // Sanitize filter values as integers
				$query  = 'SELECT itemid'
						. ' FROM #__flexicontent_tags_item_relations'
						. ' WHERE tid IN ('. implode(",", $values) .')';  // no db quoting needed since these were typecasted to ints
						;
					$require_all_values = $filter->parameters->get('filter_values_require_all', 0);

					if ($require_all_values && count($values) > 1)
					{
						// Do not use distinct on column, it makes it is very slow, despite column having an index !!
						// e.g. HAVING COUNT(DISTINCT colname) = ...
						// Instead the field code should make sure that no duplicate values are saved in the DB !!
						$query .= ''
							. ' GROUP BY itemid HAVING COUNT(*) >= ' . count($values)
							. ' ORDER BY NULL';  // THIS should remove filesort in MySQL, and improve performance issue of REQUIRE ALL
					}

				//$filter_query = ' AND tag.tid IN ('. implode(",", $values) .')';
				break;

			default:
				// Make sure plugin file of current file is loaded and then check if custom filtering function exists
				$field_type_file = $filter->iscore ? 'core' : $field_type;
				$path = JPATH_ROOT.DS.'plugins'.DS.'flexicontent_fields'.DS.strtolower($field_type_file).(FLEXI_J16GE ? DS.strtolower($field_type_file) : "").'.php';
				if ( file_exists($path) ) {
					require_once($path);
					$method_exists = method_exists("plgFlexicontent_fields{$field_type_file}", "getFiltered");
				}

				// Use custom field filtering if 'getFiltered' plugin method exists, otherwise try to use our default filtering function
				$filtered = ! @ $method_exists ?
					FlexicontentFields::getFiltered($filter, $value, $return_sql) :
					FLEXIUtilities::call_FC_Field_Func($field_type_file, 'getFiltered', array( &$filter, &$value, &$return_sql ));
				//print_r($filtered); echo '<br/><br/>';
				break;
		}

		if ( !isset($filter_query) )
		{
			if ( isset($filtered) )
			{
				// nothing to do
			}
			else if ( !isset($query) )
			{
				$filtered = '';
				//echo "Unhandled case for filter: ". $filter->name ." in 'FlexicontentModelCategory::getFiltered()', query variable not set<br/>\n";
			}
			else if ( !$return_sql )
			{
				//echo "<br>GET FILTERED Items (cat model) -- [".$filter->name."] using in-query ids :<br>". $query."<br>\n";
				$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$db->setQuery($query);
				$filtered = $db->loadColumn();
			}
			else if ($return_sql===2)
			{
				$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				static $iids_tblname  = array();
				if ( !isset($iids_tblname[$filter->id]) ) {
					$iids_tblname[$filter->id] = 'fc_filter_iids_'.$filter->id;
				}
				$tmp_tbl = $iids_tblname[$filter->id];

				try {
					// Use sub-query on temporary table
					$db->setQuery('CREATE TEMPORARY TABLE IF NOT EXISTS '.$tmp_tbl.' (id INT, KEY(`id`))');
					$db->execute();
					$db->setQuery('TRUNCATE TABLE '.$tmp_tbl);
					$db->execute();
					$db->setQuery('INSERT INTO '.$tmp_tbl.' '.$query);
					$db->execute();
					$_query = $query;
					$query = 'SELECT id FROM '.$tmp_tbl;   //echo "<br/><br/>GET FILTERED Items (cat model) -- [".$filter->name."] using temporary table: ".$query." for :".$_query ." <br/><br/>";
					/*$db->setQuery($query);
					$data = $db->loadObjectList();
					echo "<pre>";
					print_r($data);
					exit;*/
				}
				catch (Exception $e) {
					// Ignore table creation error, we will handle it below by creating a subquery
					//echo 'SQL QUERY ERROR:<br/>'.nl2br($e->getMessage());
					//echo "<br/><br/>GET FILTERED Items (cat model) -- [".$filter->name."] using subquery: ".$query." <br/><br/>";
				}
			}
			else
			{
				//echo "<br/><br/>GET FILTERED Items (cat model) -- [".$filter->name."] using subquery: ".$query." <br/><br/>";
			}

			// Create subquery if temporary table creation failed
			if ( !isset($filtered) && isset($query) )  $filtered = ' AND i.id IN (' . $query . ')';

			// An empty return value means no matching values were found
			$filtered = empty($filtered) ? ' AND 0 ' : $filtered;

			// A string mean a subquery was returned, while an array means that item ids we returned
			$filter_query = is_array($filtered) ?  ' AND i.id IN ('. implode(',', $filtered) .')' : $filtered;
		}
		//echo "<br/>" .$filter->name. ': '. $filter_query."<br/>";

		return $filter_query;
	}


	/**
	 * Method to get the layout parameters of an item
	 *
	 * @return string
	 * @since 1.5
	 */
	function getLayoutparams($force = false)
	{
		return $this->_clayout ? flexicontent_tmpl::getLayoutparams('category', $this->_clayout, '', $force) : '';
	}


	/**
	 * Method to build the alphabetical index
	 *
	 * @access public
	 * @return array
	 * @since 1.5
	 */
 	function getAlphaindex()
	{
		// Make sure category has been loaded
		$this->getCategory();

		$print_logging_info = $this->_params->get('print_logging_info');
		if ( $print_logging_info )  global $fc_run_times;
		if ( $print_logging_info )  $start_microtime = microtime(true);

		$select_relevance = array();
		$fromjoin = $this->_buildItemFromJoin($counting = true);
		$where    = $this->_buildItemWhere('where_no_alpha');

		$query	= //'SELECT DISTINCT i.title_ai AS alpha'
		'SELECT DISTINCT LOWER(SUBSTRING(i.title FROM 1 FOR 1)) AS alpha';

		$query .= ''
			. $fromjoin
			. $where
			//. ' GROUP BY alpha'
			. ' ORDER BY alpha ASC'
			;
		$this->_db->setQuery($query);
		$alpha = $this->_db->loadColumn();

		if ( $print_logging_info ) @$fc_run_times['execute_alphaindex_query'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;

		return $alpha;
	}


	function &getCommentsInfo ( $item_ids = false)
	{
		// Return existing data and initialize array
		if ($this->_comments!==null) return $this->_comments;
		$this->_comments = array();

		// Check jcomments plugin is installed and enabled
		if ( !\Joomla\CMS\Plugin\PluginHelper::isEnabled('system', 'jcomments') )  return $this->_comments;

		// Normal case, item ids not given, we will retrieve comments information of cat/sub items
		if ( empty($item_ids) )
		{
			// First make sure item data have been retrieved
			$this->getData();
			if ( empty($this->_data) )  return $this->_comments;

			// Then get item ids
			$item_ids = array();
			foreach ($this->_data as $item) $item_ids[] = $item->id;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'SELECT COUNT(com.object_id) AS total, com.object_id AS item_id'
		      . ' FROM #__jcomments AS com'
		      . ' WHERE com.object_id in (' . implode(',',$item_ids) .')'
		      . ' AND com.object_group = ' . $db->Quote('com_flexicontent')
		      . ' AND com.published = 1'
		      . ' GROUP BY com.object_id'
		      ;
		$db->setQuery($query);
		$comments = $db->loadObjectList('item_id');

		if ( $comments ) $this->_comments = $comments;

		return $comments;
	}


	/**
	 * Increment the hit counter for the category.
	 * @param   int  $pk  Optional primary key of the category to increment.
	 * @return  boolean True if successful; false otherwise and internal error set.
	 */
	public function hit($pk = 0)
	{
		// Initialise variables.
		$pk = !empty($pk) ? $pk : $this->_id;
		if (!$pk) return;

		$db = $this->getDBO();
		$query = $db->getQuery(true)
			->update('#__categories')
			->set('hits = hits + 1')
			->where('id = ' . (int) $pk);
		$db->setQuery($query);
		$db->execute();

		return true;
	}


	public function logSearch($search_term)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$params = \Joomla\CMS\Component\ComponentHelper::getParams('com_search');
		$enable_log_searches = $params->get('enabled');

		$search_term_quoted = $db->Quote(trim($search_term));

		if ($enable_log_searches)
		{
			$query = 'SELECT hits'
				. ' FROM #__core_log_searches'
				. ' WHERE LOWER( search_term ) = ' . $search_term_quoted;

			$hits = (int) $db->setQuery($query)->loadResult();

			if ($hits)
			{
				$query = 'UPDATE #__core_log_searches'
					. ' SET hits = ( hits + 1 )'
					. ' WHERE LOWER( search_term ) = ' . $search_term_quoted;
				$db->setQuery($query)->execute();
			}
			else
			{
				$query = 'INSERT INTO #__core_log_searches VALUES (' . $search_term_quoted . ', 1 )';
				$db->setQuery($query)->execute();
			}
		}
	}


	/**
	 * Method to get the nr of favourites of anitem
	 *
	 * @access	public
	 * @return	integer on success
	 * @since	1.0
	 */
	function getFavourites()
	{
		return flexicontent_db::getFavourites($type=1, $this->_id);
	}


	/**
	 * Method to get the nr of favourites of an user
	 *
	 * @access	public
	 * @return	integer on success
	 * @since	1.0
	 */
	function getFavoured()
	{
		return flexicontent_db::getFavoured($type=1, $this->_id, \Joomla\CMS\Factory::getApplication()->getIdentity()->id);
	}


	/**
	 * Method to remove a favourite
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.0
	 */
	function removefav()
	{
		return flexicontent_db::removefav($type=1, $this->_id, \Joomla\CMS\Factory::getApplication()->getIdentity()->id);
	}


	/**
	 * Method to add a favourite
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.0
	 */
	function addfav()
	{
		return flexicontent_db::addfav($type=1, $this->_id, \Joomla\CMS\Factory::getApplication()->getIdentity()->id);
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
}
