<?php

/**
 * @version 0.6 stable $Id: helper.php yannick berges
 * @package Joomla
 * @subpackage FLEXIcontent
 * @copyright (C) 2015 Berges Yannick - www.com3elles.com
 * @license GNU/GPL v2

 * special thanks to ggppdk and emmanuel dannan for flexicontent
 * special thanks to my master Marc Studer

 * FLEXIadmin module is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 **/


use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Filesystem\Path;
use Joomla\Registry\Registry;

defined('_JEXEC') or die('Restricted access');

class modFlexigooglemapHelper
{

	/**
	 * Check if the module is properly configured
	 *
	 * @param object    $params       The module parameters
	 * @param bool      $print_error  If true, print error messages
	 *
	 * @return false|object  Returns false if configuration is not valid, otherwise returns the address field object
	 * @since  3.0.0
	 */
	public static function _checkConfiguration($params, $print_error = false)
	{
		/**
		 * Check field ID configured in module configuration
		 */
		$fieldAddressId = (int) $params->get('fieldaddressid');

		if (empty($fieldAddressId)) {
			if ($print_error) echo '<div class="alert alert-warning">' . Text::_('MOD_FLEXIGOOGLEMAP_ADDRESSFORGOT') . '</div>';
			return false;
		}

		/**
		 * Get Address (Maps) field
		 */
		$field = modFlexigooglemapHelper::getField($fieldAddressId);

		if (empty($field))
		{
			/**
			 * Rare error done by webmasters (so do not add language string), the field ID is not a valid field ID or it is not an address field
			 */
			if ($print_error) echo '<div class="alert alert-warning">Address (Maps) Field with id ' . $fieldAddressId . ' or it is not an address field. Please select an appropriate field in module configuration</div>';
			return false;
		}

		return true;
	}

	/**
	 * Get items having map locations (for the given field and the given categories)
	 *
	 * @param object    $params    The module parameters
	 *
	 * @return array|mixed
	 * @since  1.0.0
	 */
	public static function getItemsLocations($params)
	{
		if (!static::_checkConfiguration($params, $print_error = true)) return [];

		// Get field ID configured in module configuration
		$fieldAddressId = (int) $params->get('fieldaddressid');

		/**
		 * First, get the categories that have the items
		 * - By default include children categories
		 */
		$treeInclude = $params->get('treeinclude', 1);
		$catIds      = $params->get('catid');
		$catIds      = is_array($catIds) ? $catIds : [$catIds];
		$catIds      = array_values(array_filter(array_map('intval', array_filter($catIds, 'is_scalar'))));

		/**
		 * Retrieve extra categories, such children or parent categories
		 * - Check if zero allowed categories
		 */
		$catIdsArr = flexicontent_cats::getExtraCats($catIds, $treeInclude, array());
		$catIdsArr = array_values(array_unique(array_map('intval', (array) $catIdsArr)));
		if (empty($catIdsArr)) return [];

		// The module form offers only "DESC LIMIT <number>", any other stored value is ignored
		$count = $params->get('count');
		$count = is_string($count) && preg_match('/^DESC LIMIT [1-9][0-9]{0,5}$/D', $count) ? $count : '';

		/**
		 * Include : 1 or Exclude : 0 categories
		 */
		$method_category = $params->get('method_category', '1');
		$catWhere = $method_category == 0
			? ' rel.catid IN (' . implode(',', $catIdsArr) . ')'
			: ' rel.catid NOT IN (' . implode(',', $catIdsArr) . ')';

		/**
		 * Retrieve the items having the map locations (for the given field and the given categories)
		 */
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$show_noauth = (int) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('show_noauth', 0);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$levels = implode(',', array_map('intval', (array) $user->getAuthorisedViewLevels())) ?: '0';

		// The locations are values of the address field: nothing is listed for a user who may not view that field
		if (!static::canViewAddressField($fieldAddressId))
		{
			return [];
		}

		$queryLoc = 'SELECT a.*, b.field_id, b.value, b.valueorder '
			. ', CASE WHEN CHAR_LENGTH(a.alias) THEN CONCAT_WS(\':\', a.id, a.alias) ELSE a.id END as itemslug'
			. ', CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as catslug'
			. ', GROUP_CONCAT(cc.id SEPARATOR ",") AS catidlist'
			. ', GROUP_CONCAT(cc.alias SEPARATOR ",") AS cataliaslist'
			. ', ext.type_id as type_id'
			. ' FROM #__content AS a'
			. ' JOIN #__categories AS c ON c.id = a.catid'
			. ' LEFT JOIN #__flexicontent_fields_item_relations AS b ON a.id = b.item_id'
			. ' LEFT JOIN #__flexicontent_items_ext AS ext ON a.id = ext.item_id'
			. ' LEFT JOIN #__flexicontent_types AS ty ON ty.id = ext.type_id'
			. ' LEFT JOIN #__flexicontent_cats_item_relations AS rel ON a.id = rel.itemid'
			. ' LEFT JOIN #__categories AS cc ON cc.id = rel.catid'
			. ' WHERE b.field_id = ' . $fieldAddressId . ' AND ' . $catWhere . ' AND a.state = 1';

		// The same rules as the item lists of the component: publish dates, a published main category and, unless
		// the listing of unauthorised content is enabled, the access levels of the item, its main category and its type
		$nowDate  = $db->quote(\Joomla\CMS\Factory::getDate()->toSql());
		$nullDate = $db->quote($db->getNullDate());
		$queryLoc .= ' AND (a.publish_up IS NULL OR a.publish_up = ' . $nullDate . ' OR a.publish_up <= ' . $nowDate . ')'
			. ' AND (a.publish_down IS NULL OR a.publish_down = ' . $nullDate . ' OR a.publish_down >= ' . $nowDate . ')'
			. ' AND a.catid IN (' . flexicontent_security::viewableCategoryIdList($user, true, (bool) $show_noauth) . ')';

		if (!$show_noauth)
		{
			$queryLoc .= ' AND a.access IN (' . $levels . ') AND c.access IN (' . $levels . ') AND (ty.id IS NULL OR ty.access IN (' . $levels . '))';
		}

		/**
		 * Intersect with the item IDs of the current view's filtered item list,
		 * so that markers follow the currently applied filters
		 */
		// The current category view's filtered list as a sub-query: the database matches the few items
		// that have a location against it, instead of returning every listed id to PHP
		$filtered_query = static::getFilteredItemsQueryForView();   // string, or false outside a category view
		if ($filtered_query !== false)
		{
			$queryLoc .= ' AND a.id IN (' . $filtered_query . ')';
		}

		$queryLoc .= ' GROUP BY a.id, b.field_id, b.value, b.valueorder, c.id, ext.type_id'
			. ' ORDER BY a.title ' . $count;
		$itemsLoc = $db->setQuery($queryLoc)->loadObjectList();

		return $itemsLoc;
	}


	/**
	 * The parts of a stored address value, when it can be shown on the map: it must have a latitude and a longitude
	 *
	 * @param   mixed  $value  The stored value of the address field (serialized), or its parts
	 *
	 * @return  array|false  The parts of the address, false for a value without usable coordinates
	 */
	public static function getUsableCoordinates($value)
	{
		$coords = flexicontent_db::unserialize_array($value, false, false);

		if (!$coords || !isset($coords['lat']) || !isset($coords['lon'])) return false;
		if (!is_scalar($coords['lat']) || !is_scalar($coords['lon'])) return false;
		if (!strlen((string) $coords['lat']) || !strlen((string) $coords['lon'])) return false;

		return $coords;
	}


	/**
	 * Size of a custom marker image. Many locations share a few marker files: every file is read once per request
	 *
	 * @param   string  $marker_path  Absolute path of the image
	 *
	 * @return  array|false  What getimagesize() returns
	 */
	public static function getMarkerSize($marker_path)
	{
		static $sizes = array();

		if (!array_key_exists($marker_path, $sizes))
		{
			$sizes[$marker_path] = getimagesize($marker_path);
		}

		return $sizes[$marker_path];
	}


	/** As getFilteredItemIdsForView(), but returns the id-set statement instead of the ids */
	public static function getFilteredItemsQueryForView()
	{
		static $filtered_query = null;
		if ($filtered_query !== null) return $filtered_query;

		$jinput = \Joomla\CMS\Factory::getApplication()->input;
		if ($jinput->get('option', '', 'cmd') !== 'com_flexicontent' || $jinput->get('view', '', 'cmd') !== 'category')
		{
			return $filtered_query = false;
		}

		try
		{
			$cat_model = new FlexicontentModelCategory();
			$cat_model->getCategory(null, $raiseErrors=false, $checkAccess=false);
			$filtered_query = $cat_model->_buildQuery(-2);
		}
		catch (Exception $e)
		{
			$filtered_query = false;
		}

		return $filtered_query;
	}

	/**
	 * Get the item IDs of the current view's filtered item list (all results, not limited by pagination)
	 *
	 * This makes the map markers follow the currently AJAX/applied filters of the
	 * com_flexicontent 'category' view (and its mcats layout, etc).
	 *
	 * @return array|false  The filtered item IDs (array) or false when this cannot/should not be
	 *                      computed (e.g. current view is not a com_flexicontent category view)
	 * @since  3.0.0
	 */
	public static function getFilteredItemIdsForView()
	{
		static $filtered_ids_cache = null;

		if (isset($filtered_ids_cache)) return $filtered_ids_cache;

		$app    = \Joomla\CMS\Factory::getApplication();
		$jinput = $app->input;

		if ($jinput->get('option', '', 'cmd') !== 'com_flexicontent' || $jinput->get('view', '', 'cmd') !== 'category')
		{
			$filtered_ids_cache = false;
			return $filtered_ids_cache;
		}

		try
		{
			/**
			 * Reuse the category model to build the exact filtered query of the current view
			 * - the LIMIT/OFFSET is applied in model's getData(), so _buildQuery() returns all matching items
			 */
			$cat_model = new FlexicontentModelCategory();
			$cat_model->getCategory(null, $raiseErrors=false, $checkAccess=false);
			$query = $cat_model->_buildQuery();

			$filtered_ids_cache = array();
			$rows = flexicontent_db::directQuery($query);
			foreach ($rows as $row)
			{
				if (!empty($row->id)) $filtered_ids_cache[] = (int) $row->id;
			}
		}
		catch (Exception $e)
		{
			$filtered_ids_cache = false;
		}

		return $filtered_ids_cache;
	}


	/**
	 * Render the HTML popup window display of all location markers for the given items array
	 *
	 * @param object      $params     The module parameters
	 * @param ?object[]   $mapItems   The items having these markers, to be used by the module layout
	 * @param object      $module     The module object
	 *
	 * @return string[]   The rendered HTML and other Metadata of the map Locations for the $mapItems that will be matched according to configuration
	 * @throws Exception
	 *@since  3.0.0
	 */
	public static function renderMapLocations($params, &$mapItems, $module)
	{
		if (!static::canViewAddressField((int) $params->get('fieldaddressid')))
		{
			$mapItems = [];
			return [];
		}

		// The layout name becomes part of an include path: a plain name only
		$layout               = $params->get('layout', 'default');
		$layout               = is_string($layout) && preg_match('/^[A-Za-z0-9_-]+$/D', $layout) ? $layout : 'default';
		$renderedMapLocations = [];
		file_exists(dirname(__FILE__) . '/tmpl/' . $layout . '_mapLocations.php')
			? include(dirname(__FILE__) . '/tmpl/' . $layout . '_mapLocations.php')
			: include(dirname(__FILE__) . '/tmpl/default_mapLocations.php');

		return $renderedMapLocations;
	}

	/**
	 * Render the HTML popup window display of location marker for the given item
	 *
	 * @param  object    $params          The module parameters
	 * @param  object    $locationItem    The item for which the marker will be rendered (together with one of its location coordinates via $locationCoords)
	 * @param  string[]  $locationCoords  The coordinates of the location, indexes:
	 *                                     'lat', 'lon', 'addr1', 'city', 'province', 'state', 'zip', 'country', 'addr_display', 'url', 'custom_marker', 'marker_anchor'
	 * @param  string[]  $mapLocations    The rendered HTML and other Metadata of the map Locations for the $mapItems that will be matched according to configuration
	 *                                     (to be used by the module layout)
	 * @param  object[]  $mapItems        The items having these markers, to be used by the module layout
	 * @param  object    $module          The module object
	 * @param  int       $valueOrder      The value order of the location item, used to group-set when the address field is inside a field-group field
	 *
	 * @return void
	 * @since 3.0.0
	 */
	public static function renderLocation($params, $locationItem, $locationCoords, &$mapLocations, &$mapItems, $module, $valueOrder)
	{
		//echo $valueOrder . '<br>';
		// The layout name becomes part of an include path: a plain name only
		$layout               = $params->get('layout', 'default');
		$layout               = is_string($layout) && preg_match('/^[A-Za-z0-9_-]+$/D', $layout) ? $layout : 'default';
		file_exists(dirname(__FILE__) . '/tmpl/' . $layout . '_mapLocation.php')
			? include(dirname(__FILE__) . '/tmpl/' . $layout . '_mapLocation.php')
			: include(dirname(__FILE__) . '/tmpl/default_mapLocation.php');
	}

	/**
	 * Get a default Marker icon URL for map locations that do not specify a specific marker icon
	 *
	 * @param   object   $params         The module parameters
	 * @param   int     &$markerWidth    The marker width, (passed by reference)
	 * @param   int     &$markerHeight   The marker height, (passed by reference)
	 * @param   int     &$markerAnchorX  The marker anchor X position relative to the marker width, (passed by reference)
	 * @param   int     &$markerAnchorY  The marker anchor Y position relative to the marker height, (passed by reference)
	 *
	 * @since 3.0.0
	 */
	public static function getDefaultMarkerURL($params, &$markerWidth = 0, &$markerHeight = 0, &$markerAnchorX = 0, &$markerAnchorY = 0)
	{
		/**
		 * Get marker mode, 'lettermarkermode' was old parameter name, (in future wew may more more modes, so the old parameter name was renamed)
		 */
		$markerMode  = (int) $params->get('markermode', $params->get('lettermarkermode', 0));
		$markerImage = $params->get('markerimage', '');

		// The file of the image, the image picker of Joomla adds its own details after a '#'
		$markerFile = JPATH_SITE . '/' . explode('#', (string) $markerImage, 2)[0];

		/**
		 * Fall-back to the default marker icon if custom image not set, or if its file no longer exists
		 */
		$markerMode = ($markerMode === 1 && !$markerImage) || ($markerMode === 0 && !is_file($markerFile))
			? -1   // Default marker icon
			: $markerMode;

		$defaultMarker_path = '';

		switch ($markerMode)
		{
			/**
			 * 'Letter' mode
			 */
			case 1:
				$color_to_file = [
					'red'   => 'spotlight-waypoint-b.png',
					'green' => 'spotlight-waypoint-a.png',
					''      => 'spotlight-waypoint-b.png' /* '' is for not set*/
				];
				$defaultMarker_url = "https://mts.googleapis.com/vt/icon/name=icons/spotlight/"
					. $color_to_file[$params->get('markercolor', '')]
					. "?text=" . $params->get('lettermarker')
					. "&psize=16&font=fonts/arialuni_t.ttf&color=ff330000&scale=1&ax=44&ay=48";
				break;
			/**
			 * 'Local image file' mode
			 */
			case 0:
				$defaultMarker_path = $markerFile;
				$defaultMarker_url  = Uri::root(true) . '/' . $markerImage;
				break;

			/**
			 * Default marker icon: !!! AVOID changing the default marker icon URL
			 * - so that we do not have to call getimagesize() on it, which will cause a delay during PHP execution
			 */
			case -1:
			default:
				$defaultMarker_url = null;
				/*$defautmarker_url = $params->get('mapapi', 'googlemap') === 'googlemap'
					? 'https://maps.gstatic.com/mapfiles/api-3/images/spotlight-poi2.png'
					: 'https://unpkg.com/leaflet@1.5.1/dist/images/marker-icon.png';*/
				break;
		}

		/**
		 * Calculate the default Marker Size and placement
		 * - Only calculate these if the default marker has been changed, because this is maybe a URL on which we need to call getimagesize()
		 * - in order to avoid delay during PHP execution due to getimagesize() call, we use caching to store the marker size and marker anchor position
		 */

		if ($defaultMarker_url && $params->get('mapapi', 'googlemap') !== 'googlemap')
		{
			if (FLEXI_CACHE) {
				$cache = \Joomla\CMS\Factory::getContainer()->get(CacheControllerFactoryInterface::class)
					->createCacheController('callback', ['defaultgroup' => 'com_flexicontent']);
				$cache->setCaching(1);
				$cache->setLifeTime(FLEXI_CACHE_TIME);
				list($markerWidth, $markerHeight) = $cache->get('getimagesize', array($defaultMarker_path ?: $defaultMarker_url));
			} else {
				list($markerWidth, $markerHeight) = getimagesize($defaultMarker_path ?: $defaultMarker_url);
			}

			/**
			 * Marker anchor default marker anchor.
			 * - This is the point of the marker that touches the map location.
			 * - For default marker icons this is the bottom center.
			 */
			$markerAnchorX = $markerWidth / 2;
			$markerAnchorY = $markerHeight;
		}

		return $defaultMarker_url;
	}


	private static function canViewAddressField($id)
	{
		$field = static::getField($id);
		return $field && isset($field->access) && ((int) $field->access === 0 || in_array((int) $field->access,
			array_map('intval', \Joomla\CMS\Factory::getApplication()->getIdentity()->getAuthorisedViewLevels()), true));
	}


	/**
	 * Load a Flexicontent field via its ID
	 *
	 * @param   int  $fieldId  The field ID
	 *
	 * @return  object|false  The field object if found, otherwise false
	 * @since   3.0.0
	 */
	public static function getField($fieldId)
	{
		/**
		 * Return already loaded field
		 */
		static $fields = [];
		if (isset($fields[$fieldId])) return $fields[$fieldId];

		/**
		 * Load the field
		 */
		$_fields = FlexicontentFields::getFieldsByIds(array($fieldId), false);
		$field   = !empty($_fields[$fieldId]) ? $_fields[$fieldId] : false;

		/**
		 * Parse field parameters
		 */
		if ($field)
		{
			$field->parameters = new Registry($field->attribs);
		}

		/**
		 * Cache and return the field
		 */
		return $fields[$fieldId] = $field;
	}

}
