<?php
/**
 * @version 1.0 $Id$
 * @package Joomla
 * @subpackage FLEXIcontent
 * @copyright (C) 2011 flexicontent.org
 * @license GNU/GPL v3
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


require_once(JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent'.DS.'defineconstants.php');

FLEXI_J40GE
	? require_once (JPATH_SITE.DS.'components'.DS.'com_content'.DS.'src'.DS.'Helper'.DS.'RouteHelper.php')
	: require_once (JPATH_SITE.DS.'components'.DS.'com_content'.DS.'helpers'.DS.'route.php');
require_once(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'helpers'.DS.'route.php');
if (!FLEXI_J40GE) require_once(JPATH_ADMINISTRATOR.DS.'components'.DS.'com_search'.DS.'helpers'.DS.'search.php');

require_once(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.fields.php');
require_once(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.helper.php');

/**
 * Content Search plugin
 *
 * @package		FLEXIcontent.Plugin
 * @subpackage	Search.flexiadvsearch
 * @since		1.6
 */
class plgSearchFlexiadvsearch extends \Joomla\CMS\Plugin\CMSPlugin
{
	var $autoloadLanguage = false;

	/**
	 * Merged FLEXIcontent component and active menu parameters.
	 *
	 * @var \Joomla\Registry\Registry|null
	 */
	protected $_params = null;

	/**
	 * Current active search string.
	 *
	 * @var string|null
	 */
	protected $_active_search = null;

	/**
	 * Constructor
	 *
	 * @access      public
	 * @param       object  $subject The object to observe
	 * @param       array   $config  An array that holds the plugin configuration
	 * @since       1.5
	 */
	public function __construct(& $subject, $config)
	{
		parent::__construct($subject, $config);

		static $language_loaded = null;
		if (!$this->autoloadLanguage && $language_loaded === null) $language_loaded = \Joomla\CMS\Plugin\CMSPlugin::loadLanguage('plg_search_flexiadvsearch', JPATH_ADMINISTRATOR);

		// Get the COMPONENT only parameter
		$this->_params = new \Joomla\Registry\Registry();
		$this->_params->merge(\Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent'));

		// Merge the active menu parameters
		$menu = \Joomla\CMS\Factory::getApplication()->getMenu()->getActive();

		if ($menu)
		{
			$this->_params->merge($menu->getParams());
		}
	}


	/**
	* @return array An array of search areas
	*/
	public function onContentSearchAreas()
	{
		static $areas = array
		(
			'flexicontent' => 'FLEXICONTENT'
		);

		return $areas;
	}


	/**
	 * Search method
	 *
	 * The sql must return the following fields that are used in a common display routine:
	 *
	 *   href, title, section, created, text, browsernav
	 *
	 * @param string Target search string
	 * @param string matching option, natural|natural_expanded|exact|any|all
	 * @param string ordering option, newest|oldest|popular|alpha|category
	 * @param mixed An array if restricted to areas, null if search all
	 */
	public function onContentSearch($text, $phrase = '', $ordering = '', $areas = null)
	{
		// Initialize variables
		$app      = \Joomla\CMS\Factory::getApplication();
		$jinput   = \Joomla\CMS\Factory::getApplication()->input;

		$option = $jinput->getCmd('option', '');
		$view   = $jinput->getCmd('view', '');

		$db       = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$user     = $app->getIdentity();
		$field_view_levels = array_map('intval', $user->getAuthorisedViewLevels());
		$can_view_field = static function ($field) use ($field_view_levels) {
			return !(int) $field->access || in_array((int) $field->access, $field_view_levels, true);
		};

		$app->setUserState('fc_view_total_'.$view, 0);
		$app->setUserState('fc_view_limit_max_'.$view, 0);

		// Check if not requested search areas, inside this search areas of this plugin
		if ( is_array($areas) && !array_intersect($areas, array_keys($this->onContentSearchAreas())) )
		{
			return array();
		}


		// Get parameters
		$params  = $this->_params;

		// some parameter shortcuts for SQL query
		$show_noauth  = $params->get('show_noauth', 0);
		$orderby_override = $params->get('orderby_override', 0);
		$orderby_override_2nd = $params->get('orderby_override_2nd', 0);
		$search_prefix = $params->get('add_search_prefix') ? 'vvv' : '';


		/**
		 * Some parameter shortcuts common among search view and advanced search plugin
		 */

		$canseltypes = (int) $params->get('canseltypes', 1);
		$txtmode     = (int) $params->get('txtmode', 0);  // 0: BASIC Index, 1: ADVANCED Index without search fields user selection, 2: ADVANCED Index with search fields user selection

		// Get if text searching according to specific (single) content type
		$show_txtfields = (int) $params->get('show_txtfields', 1);  // 0: hide, 1: according to content, 2: use custom configuration
		$show_txtfields = !$txtmode ? 0 : $show_txtfields;  // disable this flag if using BASIC index for text search

		// Get if filtering according to specific (single) content type
		$show_filters   = (int) $params->get('show_filters', 1);  // 0: hide, 1: according to content, 2: use custom configuration

		// Force single type selection and showing the content type selector
		$type_based_search = $show_filters === 1 || $show_txtfields === 1;
		$canseltypes = $type_based_search ? 1 : $canseltypes;


		/**
		 * Get Content Types allowed for user selection in the Search Form
		 * Also retrieve their configuration, plus the currently selected types
		 */

		// Get them from configuration
		$contenttypes = $params->get('contenttypes', array(), 'array');

		// Sanitize them as integers and as an array
		$contenttypes = ArrayHelper::toInteger($contenttypes);

		// Make sure these are unique too
		$contenttypes = array_unique($contenttypes);

		// Check for zero content types (can occur during sanitizing content ids to integers)
		foreach($contenttypes as $i => $v)
		{
			if (!$contenttypes[$i])
			{
				unset($contenttypes[$i]);
			}
		}

		// Force hidden content type selection if only 1 content type was initially configured
		$canseltypes = count($contenttypes) === 1 ? 0 : $canseltypes;
		$params->set('canseltypes', $canseltypes);  // SET "type selection FLAG" back into parameters

		// Type data and configuration (parameters), if no content types specified then all will be retrieved
		$typeData = flexicontent_db::getTypeData($contenttypes, 1);
		$contenttypes = array();

		foreach($typeData as $tdata)
		{
			$contenttypes[] = $tdata->id;
		}

		// Get Content Types to use either those currently selected in the Search Form, or those hard-configured in the search menu item
		if ($canseltypes)
		{
			// Get them from user request data
			$form_contenttypes = $jinput->get('contenttypes', array(), 'array');

			// Sanitize them as integers and as an array
			$form_contenttypes = ArrayHelper::toInteger($form_contenttypes);

			// Make sure these are unique too
			$form_contenttypes = array_unique($form_contenttypes);

			// Check for zero content type (can occur during sanitizing content ids to integers)
			foreach($form_contenttypes as $i => $v)
			{
				if (!$form_contenttypes[$i])
				{
					unset($form_contenttypes[$i]);
				}
			}

			// Limit to allowed item types (configuration) if this is empty
			$form_contenttypes = array_intersect($contenttypes, $form_contenttypes);

			// If we found some allowed content types then use them otherwise keep the configuration defaults
			if (!empty($form_contenttypes))
			{
				$contenttypes = $form_contenttypes;
			}
		}

		// Type based seach, get a single content type (first one, if more than 1 were given ...)
		if ($type_based_search && $canseltypes && !empty($form_contenttypes))
		{
			$single_contenttype = reset($form_contenttypes);
			$contenttypes = $form_contenttypes = array($single_contenttype);
		}
		else
		{
			$single_contenttype = false;
		}



		/**
		 * Text Search Fields of the search form
		 */

		if (!$txtmode)
		{
			$txtflds = array();
			$fields_text = array();
		}

		else
		{
			$txtflds = '';

			if ($show_txtfields === 1)
			{
				$txtflds = $single_contenttype
					? $typeData[$single_contenttype]->params->get('searchable', '')
					: '';
			}
			elseif ($show_txtfields)
			{
				$txtflds = $params->get('txtflds', '');
			}

			// Sanitize them
			$txtflds = preg_replace("/[\"'\\\]/u", "", $txtflds);
			$txtflds = array_unique(preg_split("/\s*,\s*/u", $txtflds));
			if ( !strlen($txtflds[0]) ) unset($txtflds[0]);

			// Create a comma list of them
			$txtflds_list = count($txtflds) ? "'".implode("','", $txtflds)."'" : '';

			// Retrieve field properties/parameters, verifying the support to be used as Text Search Fields
			// This will return all supported fields if field limiting list is empty
			$fields_text = FlexicontentFields::getSearchFields($key='id', $indexer='advanced', $txtflds_list, $contenttypes, $load_params=true, 0, 'search');

			// If all entries of field limiting list were invalid, get ALL
			if (empty($fields_text))
			{
				if (!empty($contenttypes))
				{
					$fields_text = FlexicontentFields::getSearchFields($key='id', $indexer='advanced', null, $contenttypes, $load_params=true, 0, 'search');
				}
				else
				{
					$fields_text = array();
				}
			}
		}


		/**
		 * Filter Fields of the search form
		 */

		// Get them from type configuration or from search menu item
		$filtflds = '';

		if ($show_filters === 1)
		{
			$filtflds = $single_contenttype
				? $typeData[$single_contenttype]->params->get('filters', '')
				: '';
		}
		elseif ($show_filters)
		{
			$filtflds = $params->get('filtflds', '');
		}

		// Sanitize them
		$filtflds = preg_replace("/[\"'\\\]/u", "", $filtflds);
		$filtflds = array_unique(preg_split("/\s*,\s*/u", $filtflds));

		foreach ($filtflds as $i => $v)
		{
			if (!$v)
			{
				unset($filtflds[$i]);
			}
		}

		// Create a comma list of them
		$filtflds_list = count($filtflds) ? "'" . implode("','", $filtflds) . "'" : '';


		/**
		 * Retrieve field properties/parameters, verifying they support to be used as Filter Fields
		 * This will return all supported fields if field limiting list is empty
		 */

		if (count($filtflds))
		{
			$filters_tmp = FlexicontentFields::getSearchFields($key='name', $indexer='advanced', $filtflds_list, $contenttypes, $load_params=true, 0, 'filter');

			// Use custom order
			$filters = array();

			if ($canseltypes && $show_filters)
			{
				foreach($filtflds as $field_name)
				{
					if (empty($filters_tmp[$field_name]))
					{
						continue;
					}

					$filter_id = $filters_tmp[$field_name]->id;
					$filters[$filter_id] = $filters_tmp[$field_name];
				}
			}

			else
			{
				// Index by filter_id in this case too (for consistency, although we do not use the array index ?)
				foreach( $filters_tmp as $filter)
				{
					$filters[$filter->id] = $filter;
				}
			}

			unset($filters_tmp);
		}


		/**
		 * If configured filters were either not found or were invalid for the current content type(s)
		 * then retrieve all fields marked as filterable for the give content type(s)
		 * this is useful to list per content type filters automatically, even when not set or misconfigured
		 */

		if (empty($filters))
		{
			// If filters are type based and a type was not selected yet, then do not set any filters
			if ($type_based_search && $canseltypes && empty($form_contenttypes))
			{
				$filters = array();
			}

			// Set filters according to currently used content types
			else
			{
				$filters = !empty($contenttypes)
					? FlexicontentFields::getSearchFields($key='id', $indexer='advanced', null, $contenttypes, $load_params=true, 0, 'filter')
					: array();
			}
		}


		// Search results and filter predicates must respect the current field
		// access, independently of which user originally built the shared index.
		$fields_text = array_filter($fields_text, $can_view_field);
		$filters = array_filter($filters, $can_view_field);

		// The merged basic index of an item has the text of all its fields. For a user that may not view one of the text-searchable
		// fields, use the basic index that has a row per field, so that only the fields that the user may view are matched and shown
		$basic_by_field = !$txtmode && $db->setQuery('SELECT 1 FROM #__flexicontent_fields'
			. ' WHERE published = 1 AND issearch IN (1,2)'
			. ' AND access NOT IN (0' . (count($field_view_levels) ? ',' . implode(',', $field_view_levels) : '') . ')'
			. ' LIMIT 1')->loadResult();

		/**
		 * Load Plugin parameters
		 */

		$plugin = \Joomla\CMS\Plugin\PluginHelper::getPlugin('search', 'flexiadvsearch');
		$pluginParams = new \Joomla\Registry\Registry($plugin->params);

		// Shortcuts for plugin parameters
		$search_limit    = $params->get( 'search_limit', $pluginParams->get( 'search_limit', 20 ) );      // Limits the returned results of this seach plugin
		$filter_lang     = $params->get( 'filter_lang', $pluginParams->get( 'filter_lang', 1 ) );         // Language filtering enabled
		$search_archived = $params->get( 'search_archived', $pluginParams->get( 'search_archived', 1 ) ); // Include archive items into the search
		$browsernav      = $params->get( 'browsernav', $pluginParams->get( 'browsernav', 2 ) );           // Open search in window (for value 1)


		// ***
		// *** Various other variable USED in the SQL query like (a) current frontend language and (b) -this- plugin specific ordering, (c) null / now dates, (d) etc
		// ***

		// Get current frontend language (fronted user selected)
		$lang = flexicontent_html::getUserCurrentLang();

		// NULL and CURRENT dates,
		// NOTE: the current date needs to use built-in MYSQL function, otherwise filter caching can not work because the CURRENT DATETIME is continuously different !!!
		//$now = \Joomla\CMS\Factory::getDate()->toSql();
		$_nowDate = 'UTC_TIMESTAMP()'; //$db->Quote($now);
		$nullDate = $db->getNullDate();

		// Section name
		$searchFlexicontent = \Joomla\CMS\Language\Text::_( 'FLEXICONTENT' );

		// REMOVED / COMMENTED OUT this feature:
		// Require any OR all Filters ... this can be user selectable
		//$show_filtersop = $params->get('show_filtersop', 1);
		//$default_filtersop = $params->get('default_filtersop', 'all');
		//$FILTERSOP = !$show_filtersop ? $default_filtersop : $app->input->getCmd('filtersop', $default_filtersop);


		// ***
		// *** Create WHERE clause part for Text Search
		// ***

		$select_relevance = array();
		$text_search = $this->_buildTextSearch($text, $phrase, $txtmode, $select_relevance, $basic_by_field);

		// Priority of the content types (type parameter 'search_priority'), it is the first sort criterion
		$type_priority_cases = array();
		foreach ($typeData as $_tdata)
		{
			$_type_priority = (int) $_tdata->params->get('search_priority', 0);
			if ($_type_priority > 0)
			{
				$type_priority_cases[] = 'WHEN ' . (int) $_tdata->id . ' THEN ' . $_type_priority;
			}
		}
		if ($type_priority_cases)
		{
			$select_relevance = array('type_priority' => 'CASE ty.id ' . implode(' ', $type_priority_cases) . ' ELSE 0 END') + (array) $select_relevance;
		}


		// ***
		// *** Create ORDER clause
		// ***

		// FLEXIcontent search view, use FLEXIcontent ordering
		$orderby_join = '';
		$orderby_col = '';
		if ($app->input->getCmd('option', '') == 'com_flexicontent')
		{
			// Get defaults
			$request_var = $orderby_override || $orderby_override_2nd ? 'orderby' : '';
			$default_order = $app->input->getCmd('filter_order', 'i.title');
			$default_order_dir = $app->input->getCmd('filter_order_Dir', 'ASC');

			$order = '';
			$orderby = flexicontent_db::buildItemOrderBy(
				$params,
				$order, $request_var, $_config_param='orderby',
				$_item_tbl_alias = 'i', $_relcat_tbl_alias = 'rel',
				$default_order, $default_order_dir, $sfx='', $support_2nd_lvl=true
			);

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

			// Create JOIN for ordering items by their ordering attribute (in item's main category)
			if ( in_array('order', $order) )
			{
				$orderby_join .= ' LEFT JOIN #__flexicontent_cats_item_relations AS rel ON rel.itemid = i.id AND rel.catid = i.catid';
			}
		}

		// non-FLEXIcontent search view, use general ordering of search plugins (this is a parameter passed to this onContentSearch() function)
		else
		{
			switch ( $ordering )
			{
				//case 'relevance': $orderby = ' ORDER BY score DESC, i.title ASC'; break;
				case 'oldest':   $orderby = 'i.created ASC'; break;
				case 'popular':  $orderby = 'i.hits DESC'; break;
				case 'alpha':    $orderby = 'i.title ASC'; break;
				case 'category': $orderby = 'c.title ASC, i.title ASC'; break;
				case 'newest':   $orderby = 'i.created DESC'; break;
				default:         $orderby = 'i.created DESC'; break;
			}
			$orderby = ' ORDER BY '. $orderby;
		}

		// Add relevance columns to ORDER BY and to SELECT clauses
		if ($select_relevance)
		{
			$priorities = array();
			$n = count($select_relevance);
			foreach ($select_relevance as $s)
			{
				$priorities['priority' . $n] = ' (' . $s . ') AS priority' . $n;
				$n--;
			}

			$select_relevance = ', ' . implode(', ', $priorities) ;
			$ord_priorities = implode(' DESC, ', array_keys($priorities)) . ' DESC, ';
			$orderby = str_replace( 'ORDER BY ', 'ORDER BY ' . $ord_priorities, $orderby);
		}
		else
		{
			$select_relevance = '';
		}


		// ***
		// *** Create JOIN clause and WHERE clause part for filtering by current (viewing) access level
		// ***

		$joinaccess	= '';
		$andaccess	= '';
		$select_access = '';

		// Extra access columns for main category and content type (item access will be added as 'access')
		$select_access .= ',  c.access as category_access, ty.access as type_access';

		if ( !$show_noauth )
		{
			// User not allowed to LIST unauthorized items
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$andaccess .= ' AND ty.access IN (0,'.$aid_list.')';
			$andaccess .= ' AND  c.access IN (0,'.$aid_list.')';
			$andaccess .= ' AND  i.access IN (0,'.$aid_list.')';
			$select_access .= ', 1 AS has_access';
		}

		else
		{
			// Access Flags for: content type, main category, item
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$select_access .= ', '
				.' CASE WHEN '
				.'  ty.access IN ('.$aid_list.') AND '
				.'   c.access IN ('.$aid_list.') AND '
				.'   i.catid IN (' . flexicontent_security::viewableCategoryQuery($user, true) . ') AND '
				.'   i.access IN ('.$aid_list.') '
				.' THEN 1 ELSE 0 END AS has_access';
		}


		// ***
		// *** Create WHERE clause part for filtering by current active language, and current selected contend types ( !! although this is possible via a filter too ...)
		// ***

		$andlang = '';
		if (	$app->isClient('site') &&
					( FLEXI_FISH || (FLEXI_J16GE && $app->getLanguageFilter()) ) &&
					$filter_lang  // Language filtering enabled
		) {
			$andlang .= ' AND ( ie.language LIKE ' . $db->Quote( $lang .'%' ) . (FLEXI_J16GE ? ' OR ie.language="*" ' : '') . ' ) ';
		}

		// Filter by currently selected content types
		$andcontenttypes = count($contenttypes) ? ' AND ie.type_id IN ('. implode(",", $contenttypes) .') ' : '';


		// ***
		// *** Create the AND-WHERE clause parts for the currentl active Field Filters
		// ***

		$return_sql = 2;
		$filters_where = array();
		foreach($filters as $field)
		{
			// Get value of current filter, and SKIP it if value is EMPTY
			$filtervalue = $app->input->get('filter_'.$field->id, '', 'array');
			$empty_filtervalue_array  = is_array($filtervalue)  && !strlen(trim(implode('',$filtervalue)));
			$empty_filtervalue_string = !is_array($filtervalue) && !strlen(trim($filtervalue));
			if ($empty_filtervalue_array || $empty_filtervalue_string) continue;

			// Call field filtering of advanced search to find items matching the field filter (an SQL SUB-QUERY is returned)
			$field_filename = $field->iscore ? 'core' : $field->field_type;
			$filtered = FLEXIUtilities::call_FC_Field_Func($field_filename, 'getFilteredSearch', array( &$field, &$filtervalue, &$return_sql ));

			// An empty return value means no matching values were found
			$filtered = empty($filtered) ? ' AND 0 ' : $filtered;

			// A string mean a subquery was returned, while an array means that item ids we returned
			$filters_where[$field->id] = is_array($filtered) ?  ' AND i.id IN ('. implode(',', $filtered) .')' : $filtered;

			/*if ($filters_where[$field->id]) {
				echo "\n<br/>Filter:". $field->name ." : ";   print_r($filtervalue);
				echo "<br>".$filters_where[$field->id]."<br/>";
			}*/
		}
		//echo "\n<br/><br/>Filters Active: ". count($filters_where)."<br/>";
		//echo "<pre>"; print_r($filters_where);
		//exit;


		// ***
		// *** Create Filters JOIN clauses and AND-WHERE clause parts
		// ***

		// JOIN clause - USED - to limit returned 'text' to the text of TEXT-SEARCHABLE only fields ... (NOT shared with filters)
		if ( !$txtmode && !$basic_by_field )
		{
			$onBasic_textsearch    = $text_search;
			$onAdvanced_textsearch = '';
			$join_textsearch = '';
			$join_textfields = '';
			$join_textdata   = '';
		}

		else
		{
			$onBasic_textsearch    = '';
			$onAdvanced_textsearch = $text_search;
			$join_textsearch = $txtmode
				? ' JOIN #__flexicontent_advsearch_index as ts ON ts.item_id = i.id AND ts.field_id IN ('
					. (count($fields_text) ? implode(',', array_keys($fields_text)) : '0') . ')'
				: ' JOIN #__flexicontent_basicsearch_index as ts ON ts.item_id = i.id';
			// Apply this to both the matching query and the result-text query.
			$join_textfields = ' JOIN #__flexicontent_fields as txtf ON txtf.id=ts.field_id'
				. ' AND txtf.published = 1 AND txtf.' . ($txtmode ? 'isadvsearch' : 'issearch') . ' IN (1,2)'
				. ' AND txtf.access IN (0' . (count($field_view_levels) ? ',' . implode(',', $field_view_levels) : '') . ')';
			// Basic index: an item found only via filters is also listed when it has no text that the user may view
			$join_textdata = $txtmode
				? $join_textsearch . $join_textfields
				: ' LEFT JOIN (#__flexicontent_basicsearch_index as ts' . $join_textfields . ') ON ts.item_id = i.id';
		}

		// JOIN clauses ... (shared with filters)
		$join_clauses =  ''
			. ' JOIN #__categories AS c ON c.id = i.catid'
			. ' JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id'
			. ' JOIN #__flexicontent_types AS ty ON ie.type_id = ty.id'
			;

		$join_clauses_with_text =  ''
			. ' JOIN #__categories AS c ON c.id = i.catid'
			. ' JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id' . $onBasic_textsearch
			. ' JOIN #__flexicontent_types AS ty ON ie.type_id = ty.id'
			. ($text_search ?
				$join_textsearch . $onAdvanced_textsearch .
				$join_textfields : '');

		$catid = $jinput->getInt('cid', 0);
		$cids = array();

		if ($catid)
		{
			$cids[] = $catid;
			$query = 'SELECT id,lft,rgt FROM `#__categories` WHERE id = ' . (int) $catid;

			if ($cat = $db->setQuery($query)->loadObject())
			{
				$query = 'SELECT sub.id FROM `#__categories` as sub '
					. ' WHERE sub.lft >= ' . (int) $cat->lft . ' AND sub.rgt <= ' . (int) $cat->rgt . ' AND published = 1 ';

				$subs = $db->setQuery($query)->loadColumn();
				if (is_array($subs))
				{
					$subs = ArrayHelper::toInteger($subs);
					$cids = array_merge($cids, $subs);
				}
			}
		}

		// AND-WHERE sub-clauses ... (shared with filters)
		$where_conf = ' WHERE 1 '
			. (count($cids) > 0 ? ' AND i.catid IN (' . implode(',', $cids) . ')' : '')
			. ' AND i.state IN (1,-5'. ($search_archived ? ','.(FLEXI_J16GE ? 2:-1) :'' ) .') '
			. ' AND i.catid IN (' . flexicontent_security::viewableCategoryQuery($user, true, (bool) $show_noauth) . ') '
			. ' AND ( i.publish_up IS NULL OR i.publish_up = '.$db->Quote($nullDate).' OR i.publish_up <= '.$_nowDate.' )'
			. ' AND ( i.publish_down IS NULL OR i.publish_down = '.$db->Quote($nullDate).' OR i.publish_down >= '.$_nowDate.' )'
			. $andaccess
			. $andlang
			. $andcontenttypes
			;

		// AND-WHERE sub-clauses for text search ... (shared with filters)
		$and_where_filters = count($filters_where) ? implode( " ", $filters_where) : '';


		// ***
		// *** Set variables used by filters creation mechanism
		// ***

		global $fc_searchview;
		$fc_searchview['join_clauses'] = $join_clauses;
		$fc_searchview['join_clauses_with_text'] = $join_clauses_with_text;
		$fc_searchview['where_conf_only'] = $where_conf;   // WHERE of the view (mainly configuration dependent)
		$fc_searchview['filters_where'] = $filters_where;  // WHERE of the filters
		$fc_searchview['search'] = $text_search;  // WHERE for text search
		$fc_searchview['params'] = $params; // view's parameters


		// ***
		// *** Execute search query.  NOTE this is skipped it if (a) no text-search and no (b) no filters are active
		// ***

		// Do not check for 'contentypes' this are based on configuration and not on form submitted data,
		// considering contenttypes or other configuration based parameters, will return all items on initial search view display !
		if ( !count($filters_where) && !strlen($text) /*&& !strlen($andcontenttypes)*/ ) return array();

		$print_logging_info = $params->get('print_logging_info');
		if ( $print_logging_info ) { global $fc_run_times; $start_microtime = microtime(true); }


		// ***
		// *** Overcome possible group concat limitation
		// ***

		$query="SET SESSION group_concat_max_len = 9999999";
		$db->setQuery($query);
		$db->execute();


		// ***
		// *** Get the items
		// ***

		// The total of matching items is a column of the list: COUNT(*) OVER(), counted after GROUP BY. One statement
		// instead of SQL_CALC_FOUND_ROWS + FOUND_ROWS(), which MySQL 8.0.17+ deprecates
		$query = 'SELECT i.id'
			. $orderby_col
			. $select_relevance
			. ', COUNT(*) OVER() AS fc_list_total'
			. ' FROM #__flexicontent_items_tmp AS i'
			. $join_clauses_with_text
			. $orderby_join
			. $joinaccess
			. $where_conf
			. $and_where_filters
			. ' GROUP BY i.id '
			. $orderby
			// A unique last sort key. Without SQL_CALC_FOUND_ROWS the database may stop sorting at the LIMIT,
			// and rows with equal sort values could then repeat or go missing across pages
			. (trim((string) $orderby) !== '' && strpos($orderby, 'i.id') === false ? ', i.id' : '')
			;
		//echo "Adv search plugin main SQL query: ".nl2br($query)."<br/><br/>";

		// NOTE: The plugin will return a PRECONFIGURED limited number of results, the SEARCH VIEW to do the pagination, splicing (appropriately) the data returned by all search plugins
		try {
			// Get items, we use direct query because we don't need Joom!Fish or Falang layer at --this-- STEP
			// which may slow down the query considerably in large sites
			$query_limited = $query . ' LIMIT '.$search_limit.' OFFSET 0';
			$rows = flexicontent_db::directQuery($query_limited);
			$item_ids = array();
			foreach ($rows as $row) $item_ids[] = $row->id;

			// Get current items total for pagination: every row of the list carries it
			$fc_searchview['view_total'] = $rows ? $rows[0]->fc_list_total : 0;
			$app->setUserState('fc_view_total_'.$view, $fc_searchview['view_total']);
		}

		catch (Exception $e) {
			// Get items via normal joomla SQL layer
			$db->setQuery($query, 0, $search_limit);
			$item_ids = $db->loadColumn(0);
		}

		if ( !count($item_ids) ) return array();  // No items found


		// ***
		// *** Get the item data
		// ***

		$query_data = 'SELECT i.id, i.title AS title, i.created, i.id AS fc_item_id, i.access, ie.type_id, i.language'
			. ', c.title AS maincat_title, c.alias AS maincat_alias'  // Main category data
			. ( !$txtmode && !$basic_by_field ?
				', ie.search_index AS text' :
				', COALESCE(GROUP_CONCAT(ts.search_index ORDER BY txtf.ordering ASC SEPARATOR \' \'), \'\') AS text'
				)
			. ', CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(\':\', i.id, i.alias) ELSE i.id END as slug'
			. ', CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug'
			. ', CONCAT_WS( " / ", c.title, i.title ) AS section'
			. $select_access
			. ' FROM #__flexicontent_items_tmp AS i'
			. $join_clauses     // without on-join for basic text search
			. $join_textdata    // without on-join for advanced text search, with the text searchable fields: their access and the ordering of their texts above
			//. $orderby_join
			//. $joinaccess
			. ' WHERE i.id IN ('.implode(',',$item_ids).') '
			. ' GROUP BY i.id '
			. ' ORDER BY FIELD(i.id, '. implode(',', $item_ids) .')'
		;
		//require_once(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'librairies'.DS.'SqlFormatter'.DS.'SqlFormatter.php');
		//echo str_replace('PPP_', '#__', SqlFormatter::format(str_replace('#__', 'PPP_', $query)))."<br/>";

		$list = $db->setQuery($query_data)->loadObjectList();

		if ( $print_logging_info ) @$fc_run_times['search_query_runtime'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;


		// ***
		// *** Create item links and other variables
		// ***

		//echo "<pre>"; print_r($list); echo "</pre>";
		if( $list )
		{
			if ( count($list) >= $search_limit )
				$app->setUserState('fc_view_limit_max_'.$view, $search_limit);

			$item_cats = FlexicontentFields::_getCategories($list);
			foreach($list as $key => $item)
			{
				$item->text = preg_replace('/\b'.$search_prefix.'/', '', $item->text);
				$item->categories = isset($item_cats[$item->id])  ?  $item_cats[$item->id] : array();  // in case of item categories missing

				// If joomla article view is allowed allowed and then search view may optional create Joomla article links
				if( $typeData[$item->type_id]->params->get('allow_jview', 0) == 1 && $typeData[$item->type_id]->params->get('search_jlinks', 1) )
				{
					// ContentHelperRoute is a Joomla 3 class name, Joomla 6 has it only with the Backward Compatibility 6 plugin
					$item->href = \Joomla\CMS\Router\Route::_(FLEXI_J40GE
						? \Joomla\Component\Content\Site\Helper\RouteHelper::getArticleRoute($item->slug, $item->categoryslug, $item->language)
						: ContentHelperRoute::getArticleRoute($item->slug, $item->categoryslug, $item->language));
				}
				else
				{
					$item->href = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item));
				}
				$item->browsernav = $browsernav;
			}
		}

		return $list;
	}


	/**
	 * Method to build the part of WHERE clause related to Alpha Index
	 *
	 * @access private
	 * @return array
	 */
	function _buildTextSearch($text = null, $phrase = null, $txtmode = 0, & $select_relevance = array(), $basic_by_field = false)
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

		if (!strlen($text))
		{
			$q = $app->input->getString('q', '');
			$q = $q !== parse_url(@$_SERVER["REQUEST_URI"], PHP_URL_PATH) ? $q : '';

			$original_text = $app->input->getString('filter', $q);
		}
		else
		{
			$original_text = $text;
		}

		// Set _relevant _active_* FLAG
		$this->_active_search = $text;

		// Text search using LIKE %word% (compatibility for language without spaces)
		$filter_word_like_any = (int) $this->_params->get('filter_word_like_any', 0);

		// Text search relevance [title] or [title, search index]
		$filter_word_relevance_order = (int) $this->_params->get('filter_word_relevance_order', 0);

		// Priority of the kind of field (title, category, tags) in which the words are found, only for the advanced index (1 row per field value)
		$filter_word_field_priority = array();
		if ($txtmode)
		{
			// Sortable option, e.g. "title,categories,tags", the previous list option stored a number (1..6)
			$_prio_cfg = trim((string) $this->_params->get('filter_word_field_priority', ''));
			$_prio_legacy = array(
				1 => array('title', 'categories', 'tags'),
				2 => array('title', 'tags', 'categories'),
				3 => array('categories', 'title', 'tags'),
				4 => array('categories', 'tags', 'title'),
				5 => array('tags', 'title', 'categories'),
				6 => array('tags', 'categories', 'title')
			);

			if (ctype_digit($_prio_cfg))
			{
				$filter_word_field_priority = $_prio_legacy[(int) $_prio_cfg] ?? array();
			}
			else foreach (preg_split('/\s*,\s*/', $_prio_cfg) as $_ft)
			{
				if (in_array($_ft, array('title', 'categories', 'tags'), true) && !in_array($_ft, $filter_word_field_priority, true))
				{
					$filter_word_field_priority[] = $_ft;
				}
			}
		}

		if ($phrase === null)
		{
			$default_searchphrase = $this->_params->get('default_searchphrase', 'all');
			$phrase = $app->input->get('searchphrase', $app->input->get('p', $default_searchphrase, 'word'), 'word');
		}

		$si_tbl = !$txtmode
			? ($basic_by_field ? 'flexicontent_basicsearch_index' : 'flexicontent_items_ext')
			: 'flexicontent_advsearch_index';

		// Try to add space between words for current language using a dictionary
		$lang_handler = FlexicontentFields::getLangHandler(\Joomla\CMS\Factory::getApplication()->getLanguage()->getTag());

		if ($lang_handler)
		{
			$text = implode(' ', $lang_handler->get_segment_array($clear_previous = true, trim($original_text)));
		}
		else
		{
			$text = trim($original_text);
		}

		// Prefix the words for short word / stop words matching
		$search_prefix = $this->_params->get('add_search_prefix') ? 'vvv' : '';
		$text_np = $text;
		$text = preg_replace('/(\b[^\s,\.]+\b)/u', $search_prefix.'$0', $text_np);

		// Split to words
		$words_np = flexicontent_db::getBooleanSearchWords(preg_split('/\s\s*/u', $text_np), 'flexicontent_items_tmp', 'title');
		$words = flexicontent_db::getBooleanSearchWords(preg_split('/\s\s*/u', $text), $si_tbl);

		if (strlen($text))
		{
			$ts = !$txtmode && !$basic_by_field ? 'ie' : 'ts';
			$escaped_text_np = $db->escape($text_np, true);
			$quoted_text_np  = $db->Quote($escaped_text_np, false);

			$escaped_text = $db->escape($text, true);
			$quoted_text  = $db->Quote($escaped_text, false);
			$exact_text   = $db->Quote('%' . $escaped_text . '%', false);

			$isprefix = $phrase !== 'exact';
			$stopwords = array();
			$shortwords = array();

			/*
			 * LIKE %word% search (needed by languages without spaces),
			 * (1) Skip / Ignore this for languages with spaces, unless the searched text itself is Chinese or Japanese
			 * (2) Skip / Ignore this if current language supports splitting via dictionary
			 */
			if (flexicontent_db::useLikeSearch($filter_word_like_any, $text_np))
			{
				// The text without the search prefix, because it is also matched inside the words of the index
				$_index_match = flexicontent_db::getLikeSearchCondition($ts . '.search_index', $text_np, $phrase, $search_prefix);
				$_title_relev = flexicontent_db::getLikeSearchCondition('i.title', $text_np, $phrase);

				// Needed by "Most relevant first: Yes". Without it the relevance column was empty: an SQL syntax error
				$_index_relev = $_index_match;
			}

			elseif (($terms = flexicontent_db::getQuotedSearchTerms($text_np, $phrase)) !== null)
			{
				$_index_match = flexicontent_db::getQuotedFulltextCondition($ts . '.search_index', $terms, $phrase, $search_prefix, $si_tbl);
				$_title_relev = flexicontent_db::getQuotedFulltextCondition('i.title', $terms, $phrase, '', 'content');
				$_index_relev = $_index_match;
			}

			/*
			 * FullText search
			 */
			else
			{
				if (!$search_prefix)
				{
					$words = flexicontent_db::removeInvalidWords($words, $stopwords, $shortwords, $si_tbl, 'search_index', $isprefix);
				}

				// TODO: Check this if using advanced search index we do not have stop words or too short words
				if ($si_tbl=='flexicontent_advsearch_index')
				{
					$words = array_merge($words, $stopwords, $shortwords);
					$stopwords = $shortwords = array();
				}

				// Abort if all words are stop-words or too short, we could try to execute a query that only contains a LIKE %...% , but it would be too slow
				if (empty($words))
				{
					return ' AND 0 = 1 ';
				}

				switch ($phrase)
				{
				case 'natural':
					$_index_match = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN NATURAL LANGUAGE MODE) ';
					$_title_relev = ' MATCH (i.title) AGAINST ('.$quoted_text_np.' IN NATURAL LANGUAGE MODE) ';
					$_index_relev = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN NATURAL LANGUAGE MODE) ';
					break;

				case 'natural_expanded':
					$_index_match = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' WITH QUERY EXPANSION) ';
					$_title_relev = ' MATCH (i.title) AGAINST ('.$quoted_text_np.' WITH QUERY EXPANSION) ';
					$_index_relev = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' WITH QUERY EXPANSION) ';
					break;

				case 'exact':
					// Speed optimization ... 2-level searching: first require ALL words via FULLTEXT index, then require exact text via LIKE %phrase%
					$newtext = '+' . implode(' +', $words);
					$escaped_text = $db->escape($newtext);
					$quoted_text  = $db->Quote($escaped_text, false);

					// Relevance by title, try to match (EXACT) words, via OR ignoring stop words and short words ...
					$newtext_np = implode(' ', $words_np);
					$escaped_text_np = $db->escape($newtext_np);
					$quoted_text_np  = $db->Quote($escaped_text_np, false);

					$_index_match = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN BOOLEAN MODE) AND '.$ts.'.search_index LIKE '.$exact_text;
					$_title_relev = ' MATCH (i.title) AGAINST ('.$quoted_text_np.' IN BOOLEAN MODE) ';
					$_index_relev = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN BOOLEAN MODE) ';
					break;

				case 'all':
					$nospace_languages = array('th-TH');

					$is_nospace_language = in_array(\Joomla\CMS\Factory::getApplication()->getLanguage()->getTag(), $nospace_languages);

					// TODO check if not using the * for THAI is appropriate & needed
					$newtext = $is_nospace_language
						? '+' . implode( ' +', $words ) . ''  // This is worked for Thai language.
						: '+' . implode( '* +', $words ) . '*';  // This is not worked for Thai language.

					$escaped_text = $db->escape($newtext);
					$quoted_text  = $db->Quote($escaped_text, false);

					// Relevance by title, try to match (PREFIXED) words, via OR ignoring stop words and short words ...
					$newtext_np = implode( '* ', $words_np ) . '*';
					$escaped_text_np = $db->escape($newtext_np);
					$quoted_text_np  = $db->Quote($escaped_text_np, false);

					if ($is_nospace_language)
					{
						// Text nLH (no-Language-Handler, aka NO SPACES added to guess and seperate words)
						$text_nLH = trim($original_text);  
						$escaped_text_nLH = $db->escape($text_nLH, true);
						// LIKE value with its % wildcards, quoted as one value
						$quoted_text_nLH  = $db->Quote('%' . $escaped_text_nLH . '%', false);

						$_index_match = " (MATCH (".$ts.".search_index) AGAINST (".$quoted_text." IN BOOLEAN MODE) OR i.title LIKE ".$quoted_text_nLH.") ";
						$_title_relev = " (MATCH (i.title) AGAINST (".$quoted_text_np." IN BOOLEAN MODE) OR i.title LIKE ".$quoted_text_nLH.") ";
						$_index_relev = " (MATCH (".$ts.".search_index) AGAINST (".$quoted_text." IN BOOLEAN MODE) OR i.title LIKE ".$quoted_text_nLH.") ";
					}
					else
					{
						$_index_match = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN BOOLEAN MODE) ';
						$_title_relev = ' MATCH (i.title) AGAINST ('.$quoted_text_np.' IN BOOLEAN MODE) ';
						$_index_relev = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN BOOLEAN MODE) ';
					}
					break;

				case 'any':
				default:
					$newtext = implode( '* ', $words ) . '*';
					$escaped_text = $db->escape($newtext);
					$quoted_text  = $db->Quote($escaped_text, false);

					// Relevance by title, try to match (PREFIXED) words, via OR ignoring stop words and short words ...
					$newtext_np = implode( '* ', $words_np ) . '*';
					$escaped_text_np = $db->escape($newtext_np);
					$quoted_text_np  = $db->Quote($escaped_text_np, false);

					$_index_match = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN BOOLEAN MODE) ';
					$_title_relev = ' MATCH (i.title) AGAINST ('.$quoted_text_np.' IN BOOLEAN MODE) ';
					$_index_relev = ' MATCH ('.$ts.'.search_index) AGAINST ('.$quoted_text.' IN BOOLEAN MODE) ';
					break;
				}
			}

			// Field kind priority: the text search clause is part of the JOIN of the index rows, so the rows of an item are only the matching ones,
			// and an item has a priority when it has a matching row of that kind of field (MAX over its rows)
			if ($filter_word_field_priority)
			{
				foreach ($filter_word_field_priority as $_field_type)
				{
					$select_relevance['fld_' . $_field_type] = 'MAX(txtf.field_type = ' . $db->Quote($_field_type) . ')';
				}
			}

			// Title relevance clause, Search index relevance clause (best matching row of the item, not an arbitrary one)
			if ($filter_word_relevance_order > 0)
			{
				$select_relevance['rel_title'] = $_title_relev;
			}

			if ($filter_word_relevance_order > 1)
			{
				$select_relevance['rel_index'] = 'MAX(' . $_index_relev . ')';
			}

			// Indicate ignored words
			$app->input->set('ignoredwords', implode(' ', $stopwords));
			$app->input->set('shortwords', implode(' ', $shortwords));

			// Construct TEXT SEARCH limitation clause
			$text_search = ' AND '. $_index_match;
		}

		return $text_search;
	}
}
