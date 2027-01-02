<?php
/**
 * @package         FLEXIcontent
 * @version         3.3
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2017, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined( '_JEXEC' ) or die( 'Restricted access' );

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;
use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;
use Joomla\CMS\Plugin\PluginHelper;

// Include constants file
require_once (JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent'.DS.'defineconstants.php');

class FlexicontentFields
{
	/**
	 * The display switches are global. Keep the original field parameters separate
	 * from the per-item field objects which loadFieldConfig() can modify.
	 */
	public static function optionalCoreFields()
	{
		static $state;

		if ($state === null)
		{
			$db = Factory::getContainer()->get(DatabaseInterface::class);
			$fields = $db->setQuery(
				"SELECT field_type, published, attribs FROM #__flexicontent_fields"
				. " WHERE iscore = 1 AND field_type IN ('hits', 'voting', 'tags', 'favourites')"
			)->loadObjectList('field_type');

			$voting = (int) ($fields['voting']->published ?? 0) === 1;
			$attribs = $fields['voting']->attribs ?? '';
			$state = array(
				'favourites' => (int) ($fields['favourites']->published ?? 0) === 1,
				'voting' => $voting,
				'reviews' => $voting && (int) (new Registry($attribs))->get('allow_reviews', 0) > 0,
				'voting_attribs' => $attribs,
				'hits' => (int) ($fields['hits']->published ?? 0) === 1,
				'tags' => (int) ($fields['tags']->published ?? 0) === 1,
			);
		}

		return $state;
	}


	/** Public review tasks belong to the base controller, regardless of the active menu view. */
	public static function isReviewTask($task)
	{
		return in_array(strtolower((string) $task), array(
			'getreviewform', 'storereviewform', 'deletereviewform', 'getreviewslist',
			'getreviewtext', 'getreviewsrefresh', 'votereviewuseful', 'getreviewedit',
			'savereviewedit', 'approvereview', 'trashreview',
		), true);
	}


	/** Check both controller routes and tasks handled by the site base controller. */
	public static function checkReviewRequest($view, $controller, $task)
	{
		$task = strtolower((string) $task);
		$review = in_array(strtolower((string) $view), array('review', 'reviews'), true)
			|| in_array(strtolower((string) $controller), array('review', 'reviews'), true)
			|| self::isReviewTask($task);

		if (($review && !self::optionalCoreFields()['reviews'])
			|| (in_array($task, array('vote', 'ajaxvote'), true) && !self::optionalCoreFields()['voting']))
		{
			// Joomla has its "Page not found" text only on the site, and this check also runs in the administrator
			throw new \RuntimeException(Text::_('FLEXI_PAGE_NOT_FOUND'), 404);
		}
	}


	/**
	 * Function to render the field display variables for the given items
	 *
	 * @param 	int 		$item_id
	 * @return 	string  : the HTML of the item view, also the CSS / JS file would have been loaded
	 * @since 1.5
	 */
	static function renderFields( $item_per_field=true, $item_ids=array(), $field_names=array(), $view=FLEXI_ITEMVIEW, $methods=array(), $cfparams=array() )
	{
		require_once(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.helper.php');


		// ***************************
		// Check if no data were given
		// ***************************

		if ( empty($item_ids) || empty($field_names) ) return false;

		// Get item data, needed for rendering fields
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$unique_item_ids = array_unique(array_map('intval', $item_ids));
		$item_ids_list = implode("," , $unique_item_ids) ;

		$query = 'SELECT i.id, i.*, ie.*, '
			. ' CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(\':\', i.id, i.alias) ELSE i.id END as slug,'
			. ' CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug'
			. ' FROM #__content AS i'
			. ' LEFT JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id'
			. ' LEFT JOIN #__categories AS c ON c.id = i.catid'
			. ' WHERE i.id IN ('. $item_ids_list .')'
			//. ' GROUP BY i.id'
			;
		$db->setQuery($query);
		$items = $db->loadObjectList();
		if (empty($items)) return false;

		// Load fields for the entire request before dispatching individual display methods.
		if ($item_per_field)
		{
			self::getFields($items, $view);
		}
		foreach ($items as $i => $item) $_item_id_map[$item->id] = & $items[$i];

		$return = array();
		foreach ($field_names as $i => $field_name)
		{
			$method = isset( $methods[$i] ) ? $methods[$i] : 'display';
			if ( $item_per_field )
			{
				if ( !isset( $_item_id_map[ $item_ids[$i] ] ) )  { /*echo "not found item: ".$item_ids[$i] ." <br/>";*/ continue;}

				// Render Display variable of Field for respective item
				$_item = & $_item_id_map[$item_ids[$i]];
				FlexicontentFields::getFieldDisplay($_item, $field_name, $values=null, $method, $view);

				// Add to return array
				$return[$_item->id][$field_name][$method] = isset($_item->fields[$field_name]->$method)
					? $_item->fields[$field_name]->$method
					: null;
			}
			else
			{
				// Render Display variable of Field for all items
				FlexicontentFields::getFieldDisplay($items, $field_name, $values=null, $method, $view);

				// Add to return array
				foreach ($items as $item)
				{
					$return[$item->id][$field_name][$method] = isset($item->fields[$field_name]->$method)
						? $item->fields[$field_name]->$method
						: null;
				}
			}
		}
		return $return;
	}


	/**
	 * Method to bind fields to an items object
	 *
	 * @access private
	 * @return object
	 * @since 1.5
	 */
	static function & getFields(&$_items, $view = FLEXI_ITEMVIEW, $params = null, $aid = false, $use_tmpl = true, $reuse_loaded = false)
	{
		static $expired_cleaned = false;

		if (!$_items) return $_items;
		if (!is_array($_items))  $items = array( & $_items );  else  $items = & $_items ;

		$jinput    = \Joomla\CMS\Factory::getApplication()->getInput();
		$user      = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$cparams   = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$print_logging_info = $cparams->get('print_logging_info');

		if ( $print_logging_info ) {
			global $fc_run_times;
			$start_microtime = microtime(true);
		}

		// Calculate access for current user if it was not given or if given access is invalid
		$aid = is_array($aid) ? $aid : \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);

		$vars = null;

		if ($reuse_loaded)
		{
			// The caller states that items which already have their fields were loaded earlier in this request
			// (e.g. by a previous getFields() call without parameters) and were not changed since: load only the rest
			$_pending = array();
			foreach ($items as $i => $item)
			{
				if (!isset($item->fields) || !isset($item->fieldvalues))
				{
					$_pending[] = $items[$i];
				}
			}

			if ($_pending)
			{
				FlexicontentFields::getItemFields($_pending, $vars, $view, $aid);
			}
		}
		else
		{
			FlexicontentFields::getItemFields($items, $vars, $view, $aid);
		}

		if ( $print_logging_info )  @$fc_run_times['field_values_params'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;

		$_rendered = array();
		if ($params)  // NULL/empty parameters mean only retrieve field values
		{
			$always_create_fields_display = $cparams->get('always_create_fields_display',0);
			$request_view = $jinput->get('view', '', 'cmd');

			// CHECK if 'always_create_fields_display' enabled and create the display for all item's fields
			// *** This should be normally set to ZERO (never), to avoid a serious performance penalty !!!

			// 0: never, 1: always, 2: only in item view, 3: never unless in a template position,  this effects function:  renderPositions()
			if ($always_create_fields_display==1 || ($always_create_fields_display==2 && $request_view==FLEXI_ITEMVIEW && $view==FLEXI_ITEMVIEW) )
			{
				$field_names = array();
				foreach ($items as $i => $item)
				{
					if ($items[$i]->fields)
					{
						foreach ($items[$i]->fields as $field)
						{
							$values = isset($items[$i]->fieldvalues[$field->id]) ? $items[$i]->fieldvalues[$field->id] : array();
							$field 	= FlexicontentFields::renderField($items[$i], $field, $values, $method='display', $view);
							$field_names[$field->name] = 1;
						}
					}
				}
				foreach ($field_names as $field_name => $_ignore) {
					$_rendered['ALL'][$field_name] = 1;
				}
			}

			// Render field positions
			$items = FlexicontentFields::renderPositions($items, $view, $params, $use_tmpl, $_rendered);
		}
		return $items;
	}


	/**
	 * Method to get fields configuration data by field ids
	 *
	 * @access private
	 * @return object
	 * @since 3
	 */
	static function & indexFieldsByIds($fields, $item=null, $force=false)
	{
		if ( $item && !$force && isset($item->fieldsByIds) )  return $item->fieldsByIds;

		$byIds = array();
		foreach($fields as $_field)
		{
			$byIds[$_field->id] = $_field;
		}
		if ($item) $item->fieldsByIds = & $byIds;

		return $byIds;
	}


	/**
	 * Method to get fields data by field type
	 *
	 * @access public
	 * @return object
	 * @since 3
	 */
	static function getFieldsByType($field_types, $check_access=true, $index_col = 'id')
	{
		if (!count($field_types))
		{
			return array();
		}

		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$field_types_quoted = array();

		foreach ($field_types as $field_type)
		{
			$field_types_quoted[] = $db->Quote($field_type);
		}

		// Field's has_access flag
		if ($check_access)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$select_access = ', CASE WHEN fi.access IN (0,'.$aid_list.') THEN 1 ELSE 0 END AS has_access';
		}
		else
			$select_access = '';

		$query 	= 'SELECT fi.*'
			. $select_access
			. ' FROM #__flexicontent_fields AS fi'
			. ' WHERE fi.field_type IN ('.implode(",", $field_types_quoted).') '
			;
		$db->setQuery($query);
		$fields = $db->loadObjectList($index_col);

		return $fields;
	}


	/**
	 * Method to get fields configuration data by field ids
	 *
	 * @access private
	 * @return object
	 * @since 3
	 */
	static function & getFieldsByIds($field_ids, $check_access=true)
	{
		if (!count($field_ids))
		{
			$fields = array();
			return $fields;
		}

		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$field_ids = ArrayHelper::toInteger($field_ids);

		// Field's has_access flag
		if ($check_access)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$select_access = ', CASE WHEN fi.access IN (0,'.$aid_list.') THEN 1 ELSE 0 END AS has_access';
		}
		else
			$select_access = '';

		$query 	= 'SELECT fi.*'
			. $select_access
			. ' FROM #__flexicontent_fields AS fi'
			. ' WHERE fi.id IN ('.implode(",", $field_ids).') '
			;
		$db->setQuery($query);
		$fields = $db->loadObjectList('id');

		return $fields;
	}


	/**
	 * Method to get fields values data by field ids + item ids
	 *
	 * @access private
	 * @return object
	 * @since 3
	 */
	static function & getFieldValsById($field_ids, $item_ids, $version=0)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$field_ids = ArrayHelper::toInteger($field_ids);
		$item_ids  = ArrayHelper::toInteger($item_ids);

		$query = 'SELECT item_id, field_id, value, valueorder, suborder'
			. ($version ? ' FROM #__flexicontent_items_versions':' FROM #__flexicontent_fields_item_relations')
			. ' WHERE item_id IN ('.implode(",", $item_ids).') '
			. ($field_ids ? ' AND field_id IN ('.implode(",", $field_ids).') ' : '')
			. ($version ? ' AND version=' . (int)$version:'')
			. ' AND value > "" '
			. ' ORDER BY field_id, valueorder, suborder'
			;
		$db->setQuery($query);
		$values = $db->loadObjectList();

		$fieldvalues = array();
		if ($values) foreach ($values as $v)
		{
			$fieldvalues[$v->item_id][$v->field_id][$v->valueorder - 1][$v->suborder - 1] = $v->value;
		}

		foreach ($fieldvalues as & $iv)
		{
			foreach ($iv as & $fv)
			{
				foreach ($fv as & $ov)
				{
					// Maybe examine parameters and avoid this if either of 'allow_multiple' , 'use_ingroup' is set
					if (count($ov) === 1)
					{
						$ov = reset($ov);
					}
				}
				unset($ov);
			}
			unset($fv);
		}
		unset($iv);

		return $fieldvalues;
	}


	/**
	 * Method to fetch the fields from an item object
	 *
	 * @access private
	 * @return object
	 * @since 1.5
	 */
	static function & getItemFields(&$items, &$vars=null, $view=FLEXI_ITEMVIEW, $aid=false)
	{
		if (empty($items))
		{
			return $items;
		}

		static $type_fields = array();

		$dispatcher = \Joomla\CMS\Factory::getApplication()->getDispatcher();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$nullDate = $db->getNullDate();

		// This is optimized regarding the use of SINGLE QUERY to retrieve the core item data
		if ($vars==null)
		{
			$vars['tags']       = FlexicontentFields::_getTags($items, $view);
			$vars['cats']       = FlexicontentFields::_getCategories($items, $view);
			// Explicit favourites menus and module filters fetch their own records.
			$vars['favourites'] = $vars['favoured'] = array();
			if (self::favouritesEnabled())
			{
				$vars['favourites'] = self::_getFavourites($items, $view);
				$vars['favoured']   = self::_getFavoured($items, $view);
			}
			list($vars['authors'], $vars['modifiers']) = FlexicontentFields::_getAuthorsModifiers($items, $view);
			$vars['typenames']  = FlexicontentFields::_getTypenames($items, $view);
			$vars['votes']      = FlexicontentFields::_getVotes($items, $view);
			$vars['custom']     = FlexicontentFields::_getCustomValues($items, $view);
		}

		foreach ($items as $i => $item)
		{
			if (!FLEXI_J16GE && $item->sectionid != FLEXI_SECTION) continue;

			$item_id = $item->id;

			$cats      = isset($vars['cats'][$item_id])      ? $vars['cats'][$item_id]             : array();
			$tags      = isset($vars['tags'][$item_id])      ? $vars['tags'][$item_id]             : array();
			$favourites= isset($vars['favourites'][$item_id])? $vars['favourites'][$item_id]->favs : 0;
			$favoured  = isset($vars['favoured'][$item_id])  ? $vars['favoured'][$item_id]->fav    : 0;
			$author    = isset($vars['authors'][$item_id])   ? $vars['authors'][$item_id]          : '';
			$modifier  = isset($vars['modifiers'][$item_id]) ? $vars['modifiers'][$item_id]        : '';
			$typename  = isset($vars['typenames'][$item_id]) ? $vars['typenames'][$item_id]        : '';
			$vote      = isset($vars['votes'][$item_id])     ? $vars['votes'][$item_id]            : '';
			$custom    = isset($vars['custom'][$item_id])    ? $vars['custom'][$item_id]           : array();

			if ( empty($item->type_id) )
			{
				if (JDEBUG) \Joomla\CMS\Factory::getApplication()->enqueueMessage('Item with id: ' .$item->id. ' has empty type, please edit it and set a type', 'warning');
			}

			// ONCE per Content Item Type (skip this if item has no type)
			else if ( $item->type_id && !isset($type_fields[$item->type_id]) )
			{
				// Field's has_access flag
				$aid_arr = is_array($aid) ? $aid : \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
				$aid_list = implode(",", $aid_arr);
				$select_access = ', CASE WHEN fi.access IN (0,'.$aid_list.') THEN 1 ELSE 0 END AS has_access';

				$query 	= 'SELECT fi.*'
					. $select_access
					. ' FROM #__flexicontent_fields AS fi'
					. ' JOIN #__flexicontent_fields_type_relations AS ftrel ON ftrel.field_id = fi.id AND ftrel.type_id = '.$item->type_id
					. ' WHERE fi.published = 1'
					. ' GROUP BY fi.id'
					. ' ORDER BY ftrel.ordering, fi.ordering, fi.name'
					;
				$db->setQuery($query);
				$type_fields[$item->type_id] = $db->loadObjectList('name');
				//echo "<pre>";  print_r( array_keys($type_fields[$item->type_id]) ); exit;
			}

			// Add custom fields, if these were found
			$item->fields = array();
			if (!empty($type_fields[$item->type_id]))
			{
				foreach($type_fields[$item->type_id] as $field_name => $field_data)
				{
					$item->fields[$field_name] = clone($field_data);
				}
			}

			if (!isset($item->parameters))
			{
				try
				{
					$item->parameters = new \Joomla\Registry\Registry($item->attribs);
				}
				catch (Exception $e)
				{
					$item->parameters = flexicontent_db::check_fix_JSON_column('attribs', 'content', 'id', $item->id, $item->attribs);
				}
			}

			// Property 'params' is an alias of property 'parameters'
			$item->params = $item->parameters;

			$item->text  = $item->introtext . chr(13) . chr(13) . $item->fulltext;
			$item->tags  = $tags;
			$item->cats  = $cats;
			$item->favs  = $favourites;
			$item->fav   = $favoured;

			$item->creator 	= !empty($author->alias) ? $author->alias : (!empty($author->name) ? $author->name : '');
			$item->author		= & $item->creator;  // An alias ... of creator
			$item->modifier	= !empty($modifier->name)      ? $modifier->name  : $item->creator;   // If never modified, set modifier to be the creator
			$item->modified	= $item->modified != $nullDate ? $item->modified  : $item->created;   // If never modified, set modification date to be the creation date

			$item->cmail 		= !empty($author->email)     ? $author->email     : '' ;
			$item->cuname 	= !empty($author->username)  ? $author->username  : '' ;
			$item->mmail		= !empty($modifier->email)   ? $modifier->email   : $item->cmail;
			$item->muname		= !empty($modifier->muname)  ? $modifier->muname  : $item->cuname;

			$item->typename	= !empty($typename->name)    ? $typename->name 	: \Joomla\CMS\Language\Text::_('Article');
			$item->vote			= !empty($vote) ? $vote : '';

			// some aliases to much CORE field names
			$item->categories    = & $item->cats;
			$item->favourites    = & $item->favs;
			$item->document_type = & $item->typename;
			$item->voting        = & $item->vote;

			// custom field values
			$item->fieldvalues = $custom;
		}

		return $items;
	}


	/*
	* Create editing HTML of a field
	*/
	static function getFieldFormDisplay($field, $item, $user)
	{
		// ***
		// *** Apply CONTENT TYPE customizations to CORE FIELDS, e.g a type-specific label & description
		// *** for CUSTOM fields only do basic initialization like language filtering on label & description
		// ***

		FlexicontentFields::loadFieldConfig($field, $item);

		if ($field->iscore)
		{

			// Special case: create MAINTEXT field (description field), by calling the display function of the textarea field (will also check for tabs)
			switch ($field->field_type)
			{
				case 'maintext':
					if (isset($item->item_translations))
					{
						foreach ($item->item_translations as $lang_id => $t)
						{
							if ($item->language == $t->code || $t->code == '*') continue;
							$field->name = array('jfdata',$t->shortcode,'text');
							$field->value[0] = html_entity_decode((string) $t->fields->text->value, ENT_QUOTES, 'UTF-8');
							FLEXIUtilities::call_FC_Field_Func('textarea', 'onDisplayField', array(&$field, &$item) );
							$t->fields->text->tab_labels = $field->tab_labels;
							$t->fields->text->html = $field->html;
							unset( $field->tab_labels );
							unset( $field->html );
						}
					}

					// NOTE: We use the text created by the model and not the text retrieved by the CORE plugin code, which maybe overwritten with JoomFish/Falang data
					$field->name = 'text';
					$field->value[0] = $item->text; // do not decode special characters this was handled during saving !

					// Render the field's (form) HTML
					FLEXIUtilities::call_FC_Field_Func('textarea', 'onDisplayField', array(&$field, &$item) );
					break;

				default:
					// Render the field's (form) HTML (if implemented)
					FLEXIUtilities::call_FC_Field_Func('core', 'onDisplayField', array(&$field, &$item) );
					break;
			}

			return;
		}

		// Check field is assigned to current item type
		else if (!isset($item->fields[$field->name]))
		{
			$field->html = null; //array('<span class="alert alert-info">' . \Joomla\CMS\Language\Text::_('FLEXI_NOT_ASSIGNED'). ' ' . \Joomla\CMS\Language\Text::_('FLEXI_TO') . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_TYPE') . '</span>');
			return;
		}


		// ***
		// *** Create editing HTML of the field NOTE: this is DONE only for CUSTOM fields, since form
		// *** field html is created by the form itself for all CORE fields, (except for 'text' field)
		// ***

		// Check for field configured to be inside a field group and skip it
		if ($field->parameters->get('use_ingroup', 0) && empty($field->ingroup))
		{
			$field->formhidden = 3;
			return;
		}

		$is_editable = !$field->valueseditable || $user->authorise('flexicontent.editfieldvalues', 'com_flexicontent.field.' . $field->id);
		if ($is_editable)
		{
			FLEXIUtilities::call_FC_Field_Func($field->field_type, 'onDisplayField', array( &$field, &$item ));
			if ($field->untranslatable)
			{
				$msg = !isset($field->html) ?
					'<div class="fc_val_plg_not_fould_or_upublished_mssg alert alert-info fc-warning fc-iblock" style="margin:0 2px 6px 2px; max-width: unset;">'.\Joomla\CMS\Language\Text::_( 'FLEXI_PLEASE_PUBLISH_THIS_PLUGIN' ).'</div>' :
					'<div class="fc_val_translation_shared_mssg alert alert-info fc-small fc-iblock" style="margin:0 2px 6px 2px; max-width: unset;">'. \Joomla\CMS\Language\Text::_('FLEXI_FIELD_VALUE_IS_NON_TRANSLATABLE') . '</div>' ;

				if (!is_array($field->html))
				{
					$field->html = $msg .' <div class="fcclear"></div> '. $field->html;
				}
				else
				{
					foreach($field->html as $i => & $field_html)  $field->html[$i] = $msg .' <div class="fcclear"></div> '. $field_html;
					unset($field_html);
				}
			}
		}

		// Non-editable message only
		else if ($field->valueseditable==1)
		{
			$msg = '<div class="alert alert-info fc-small fc-iblock">' . \Joomla\CMS\Language\Text::_($field->parameters->get('no_acc_msg_form') ? $field->parameters->get('no_acc_msg_form') : 'FLEXI_NO_ACCESS_LEVEL_TO_EDIT_FIELD') . '</div>';

			// Handle non-editable field inside fieldgroup
			if (!empty($field->ingroup))
			{
				$field->html = array();
				foreach($field->value as $i => $v) $field->html[$i]= $msg;
			}
			else
			{
				$field->html = $msg;
			}
		}

		// Non-editable message only + display values
		else if ($field->valueseditable==2)
		{
			FLEXIUtilities::call_FC_Field_Func($field->field_type, 'onDisplayFieldValue', array( &$field, $item ));

			$msg = '<div class="alert alert-info fc-small fc-iblock">' . \Joomla\CMS\Language\Text::_($field->parameters->get('no_acc_msg_form') ? $field->parameters->get('no_acc_msg_form') : 'FLEXI_NO_ACCESS_LEVEL_TO_EDIT_FIELD') . '</div>';
			if (!is_array($field->display))
			{
				$field->html = $msg .' <div class="fcclear"></div> <div class="fc-non-editable-value">'. $field->display .'</div>';
			}
			else
			{
				$field->html = array();
				foreach($field->display as $i => & $field_display)  $field->html[$i] = $msg .' <div class="fcclear"></div> <div class="fc-non-editable-value">'. $field_display .'</div>';
				unset($field_display);
			}
		}

		else if ($field->valueseditable==3)
		{
			FLEXIUtilities::call_FC_Field_Func($field->field_type, 'onDisplayFieldValue', array( &$field, $item ));
			if (!is_array($field->display))
			{
				$field->html = '<div class="fc-non-editable-value">'. $field->display .'</div>';
			}
			else
			{
				$field->html = array();
				foreach($field->display as $i => & $field_display)  $field->html[$i] = '<div class="fc-non-editable-value">'. $field_display .'</div>';
				unset($field_display);
			}
		}

		else if ($field->valueseditable==4)
		{
			$field->html = '';
			$field->formhidden = 4;
		}
	}


	/**
	 * Method to render (display method) a field on demand and return the display
	 *
	 * @access public
	 * @return object
	 * @since 1.5.5
	 */
	static function getFieldDisplay(&$item_arr, $fieldname, $single_item_vals=null, $method='display', $view = FLEXI_ITEMVIEW, $reload_field_params = true, $options = null)
	{
		// 1. Convert to array of items if not an array already
		if ( empty($item_arr) ) {
			$err_msg = __FUNCTION__."(): empty item data given";
			return $err_msg;
		}
		else if ( !is_array($item_arr) )
		{
			$items = array( & $item_arr );
		}
		else
		{
			$items = & $item_arr;
		}

		// 2. Make sure that fields have been created for all given items
		$_items = array();
		foreach ($items as $i => $item)  if (!isset($item->fields))  $_items[] = & $items[$i];
		if ( count($_items) )  FlexicontentFields::getFields($_items, $view);

		// 3. Check and create HTML display for the given field name
		$_method_html = array();
		foreach ($items as $item)
		{
			// Find the field inside item
			foreach ($item->fields as $field)
			{
				if ( !empty($field->name) && $field->name==$fieldname ) break;
			}

			// Check if we have already created the display and skip current item
			if ( isset($item->onDemandFields[$fieldname]->{$method}) )
			{
				$field->{$method} = $_method_html[$item->id] = $item->onDemandFields[$fieldname]->{$method};
				continue;
			}

			// Check for not found field, and skip it, this is either due to no access or wrong name ...
			$item->onDemandFields[$fieldname] = new stdClass();
			if ( empty($field->name) || $field->name!=$fieldname)
			{
				$item->onDemandFields[$fieldname]->label = '';
				$item->onDemandFields[$fieldname]->noaccess = true;
				$item->onDemandFields[$fieldname]->errormsg = 'field not assigned to this type of item or current user has no access';
				$item->onDemandFields[$fieldname]->{$method} = '';
				$_method_html[$item->id] = '';
				continue;
			}

			// Get field's values if they were custom values were not given
			if ( $single_item_vals!==null && count($items) == 1 ) {
				// $values is used only if rendering a single item
				$values = $single_item_vals;
			} else {
				$values = isset($item->fieldvalues[$field->id]) ? $item->fieldvalues[$field->id] : array();
			}

			// Set other field data like label and field itself !!!
			$item->onDemandFields[$fieldname]->label = $field->label;
			$item->onDemandFields[$fieldname]->noaccess = false;
			$item->onDemandFields[$fieldname]->field = & $field;

			// Render the (display) method of the field
			if (!isset($field->{$method}))
			{
				/**
				 * Check if field should be rendered as array because it is a field of a group, and we also have a value-order
				 */
				$renderAsArray = $options && isset($options->fieldsOfGroup[$field->id]) && isset($options->valueOrder);

				if ($renderAsArray) $field->ingroup = true;  // Render as array, so that it can be used inside a field group
				$field = FlexicontentFields::renderField($item, $field, $values, $method, $view, false, false, $reload_field_params);
			}
			if (!isset($field->{$method}))
			{
				$field->{$method} = !empty($field->ingroup) ? [] : '';
			}

			// Only cache the result, only if using no values were given, thus DB values were used
			if ( $single_item_vals===null )
			{
				$item->onDemandFields[$fieldname]->{$method} = $field->{$method};
			}

			$_method_html[$item->id] = $field->{$method};
			self::markItemButtons($item, $field);
		}

		// Return field(s) HTML (in case of multiple items this will be an array indexable by item ids
		if ( !is_array($item_arr) )
		{
			// Not isset should occur only when fieldname was not found
			$_method_html = isset($_method_html[$item_arr->id]) ? $_method_html[$item_arr->id] : '';
		}

		return $_method_html;
	}


	/**
	 * Method to render a field
	 *
	 * @access public
	 * @return object
	 * @since 1.5
	 */
	static function renderField(
		&$_item, &$_field, &$values, $method='display', $view=FLEXI_ITEMVIEW,
		$skip_trigger_plgs = false, $event_row = false, $reload_field_params = true)
	{
		static $_trigger_plgs_ft = array();
		static $_created = array();
		$app = \Joomla\CMS\Factory::getApplication();
		$request_view = $app->getInput()->get('view', '', 'cmd');

		// Field's source code, can use this HTTP request variable, to detect who rendered the fields (e.g. they can detect rendering from 'module')
		$app->getInput()->set('flexi_callview', $view);

		static $cparams = null;
		if ($cparams === null)
		{
			$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );
		}

		static $aid;
		if ($aid === null)
		{
			$aid = \Joomla\CMS\Access\Access::getAuthorisedViewLevels(\Joomla\CMS\Factory::getApplication()->getIdentity()->id);
		}

		if (is_array($_item) && is_string($_field)) ;  // ok
		else if (is_object($_item) && is_object($_field)) ; // ok
		else
		{
			$_field->$method = '<div class="alert alert-warning">renderField() must be called with: renderField(array of items, field_name, ...) or renderField(item object, field object, ...)</div>';
			return null;
		}

		// If $method (e.g. display method) is already created,
		// then return the field object without recreating the method
		if ( is_object($_field) && isset($_field->{$method}) ) return $_field;

		// Single item call
		if (!is_array($_item))
		{
			$all_items = array( & $_item );
			$field_name = $_field->name;
			$first_item_field = & $_field;
		}

		// Multi-item call
		else
		{
			$all_items = & $_item ;
			$field_name = $_field;

			$first_item_field = false;
			foreach($all_items as $item)
			{
				if (isset($item->fields[$field_name]))
				{
					$first_item_field = & $item->fields[$field_name];
					break;   // found break out, field found
				}
			}
			if (!$first_item_field) return null;  // none of the items has the field, return
		}


		// Skip items that have already created the given 'method' for this 'field' and for the given view
		// we also use VIEW so that we can reder different displays of the field e.g. item VIEW and module view
		$items = array();
		foreach ($all_items as $_item_)
		{
			// Commented out, TODO: examine if we can return cached value here !!
			//if (isset($_created[$view][$method][$field_name][$_item_->id])) continue;  // Skip this item
			$items[] = $_item_;
			$_created[$view][$method][$field_name][$_item_->id] = 1;
		}

		// Check if item array is empty (all items already rendered)
		if (empty($items))
		{
			return !is_object($_field) ? null : $_field;
		}


		// ***********************************************************************************************************
		// Create field parameters (and values) in an optimized way, and also apply Type Customization for CORE fields
		// ***********************************************************************************************************
		foreach($items as $item)
		{
			// Only rendering 1 item the field object was given, skip current item if it does not have the desired field
			if (is_object($_field))
				$field = $_field;
			else if ( isset($item->fields[$field_name]) )
				$field = $item->fields[$field_name];
			else
				continue;

			$field->item_id = (int)$item->id;  // Some code may make use of this

			// CHECK IF only rendering single field object for a single item  -->  thus we need to use custom values if these were given !
			// NOTE: values are overwritten by onDisplayCoreFieldValue() of CORE fields, and only used by onDisplayFieldValue() of CUSTOM fields

			// CUSTOM VALUEs give for single field rendering, TODO (maybe): in future we may make values an array indexed by item ID
			if ( is_object($_field) && $values!==null )
			{
				$field->value = $values;
			}

			// CUSTOM VALUEs not given or rendering multiple items
			else if (!isset($field->value))
			{
				$field->value = isset($item->fieldvalues[$field->id]) ? $item->fieldvalues[$field->id] : array();
			}

			$reload_field_params || empty($field->parameters) ? FlexicontentFields::loadFieldConfig($field, $item) : false;
		}


		// **********************************************
		// Return no access message if user has no ACCESS
		// **********************************************

		// Calculate has_access flag if it is missing ... FLEXI_ACCESS ... no longer supported here ...
		if ( !isset($first_item_field->has_access) ) {
			$first_item_field->has_access = in_array($first_item_field->access, $aid);
		}
		if ( !$first_item_field->has_access )
		{
			// Get configuration out of the field of the first item, any CONFIGURATION that is different
			// per content TYPE, must not use this, instead it must be retrieved inside the item loops
			$show_acc_msg = $first_item_field->parameters->get('show_acc_msg', 0);
			$no_acc_msg = $first_item_field->parameters->get('no_acc_msg');
			$no_acc_msg = \Joomla\CMS\Language\Text::_( $no_acc_msg ? $no_acc_msg : 'FLEXI_FIELD_NO_ACCESS');

			static $login_link = null;

			if ($show_acc_msg == 2 && $login_link === null)
			{
				if (\Joomla\CMS\Factory::getApplication()->getIdentity()->guest)
				{
					$uri      = \Joomla\CMS\Uri\Uri::getInstance();
					$return   = strtr(base64_encode($uri->toString()), '+/=', '-_,');          // Current URL as return URL (but we will for id / cid)
					$fcreturn = serialize( array('id' => $app->getInput()->getInt('id'), 'cid' => $app->getInput()->getInt('cid')) );  // a special url parameter, used by some SEF code
					$login_link = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' )->get('login_page', 'index.php?option=com_users&view=login')
						. '&return='.$return
						. '&fcreturn='.base64_encode($fcreturn);
				}
				else
				{
					$login_link = '';
				}
			}

			$no_acc_msg .= $show_acc_msg == 2
				? '<a class="fc_no_field_access_login_link" href="' . $login_link . '">' . \Joomla\CMS\Language\Text::_('FLEXI_LOGIN_FIRST') . '</a>'
				: '';

			foreach($items as $item)
			{
				// Only rendering 1 item the field object was given, skip current item if it does not have the desired field
				if (is_object($_field))
					$field = $_field;
				else if ( isset($item->fields[$field_name]) )
					$field = $item->fields[$field_name];
				else
					continue;

				// Only add no access message if field has a value
				if (!empty($field->value))
					$field->$method = $show_acc_msg ? '<span class="fc-noauth fcfield_inaccessible_'.$field->id.'">'.$no_acc_msg.'</span>' : '';
				else
					$field->$method = '';
			}

			// Return field only if single item was given (with a field object)
			return !is_object($_field) ? null : $_field;
		}


		// ***************************************************************************************************
		// Create field HTML by calling the appropriate DISPLAY-CREATING field plugin method.
		// NOTE 1: We will not pass the 'values' method parameter to the display-creating field method,
		//         instead we have set it above as the 'value' field property
		// NOTE 2: For CUSTOM fields the 'values' method parameter is prefered over the 'value' field property
		//         For CORE field, both the above ('values' method parameter and 'value' field property) are
		//         ignored and instead the other method parameters are used, along with the ITEM properties
		// ****************************************************************************************************
		// Log content plugin and other performance information

		$print_logging_info = $cparams->get('print_logging_info');
		if ($print_logging_info)  global $fc_run_times;
		if ($print_logging_info)  $start_microtime = microtime(true);

		if ($first_item_field->iscore == 1)  // CORE field
		{
			//$results = $dispatcher->trigger('onDisplayCoreFieldValue', array( &$_field, $_item, &$_item->parameters, $_item->tags, $_item->cats, $_item->favs, $_item->fav, $_item->vote ));
			//FLEXIUtilities::call_FC_Field_Func('core', 'onDisplayCoreFieldValue', array( &$_field, & $_item, &$_item->parameters, $_item->tags, $_item->cats, $_item->favs, $_item->fav, $_item->vote, null, $method ) );
			$items_params = null;
			FLEXIUtilities::call_FC_Field_Func('core', 'onDisplayCoreFieldValue', array( &$_field, &$items, &$items_params, false, false, false, false, false, null, $method ) );
		}
		else                      // NON CORE field
		{
			// DOES NOT support multiple items YET, do it 1 at a time
			foreach($items as $item)
			{
				// Only rendering 1 item the field object was given, skip current item if it does not have the desired field
				if (is_object($_field))
					$field = $_field;
				else if ( isset($item->fields[$field_name]) )
					$field = $item->fields[$field_name];
				else
					continue;

				//$results = $dispatcher->trigger('onDisplayFieldValue', array( &$field, $item ));
				FLEXIUtilities::call_FC_Field_Func($field->field_type, 'onDisplayFieldValue', array(&$field, $item, null, $method) );
				if ($field->parameters->get('use_ingroup', 0) && empty($field->ingroup) && is_array($field->$method)) $field->$method = implode('', $field->$method);
			}
		}
		if ($print_logging_info) {
			$field_render_time = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			if ( isset($fc_run_times['render_subfields'][$item->id."_".$field->id]) ) {
				$field_render_time = $field_render_time - $fc_run_times['render_subfields'][$item->id."_".$field->id];
				@$fc_run_times['render_subfields'][$field->field_type] += $fc_run_times['render_subfields'][$item->id."_".$field->id];
				unset($fc_run_times['render_subfields'][$item->id."_".$field->id]);
			}
			@$fc_run_times['render_field'][$field->field_type] += $field_render_time;
		}


		// *****************************************
		// Trigger content plugins on the field text
		// *****************************************

		$skip_trigger_plgs = $method === 'csv_export' ? true : $skip_trigger_plgs;

		if ( !$skip_trigger_plgs && !isset($_trigger_plgs_ft[$field_name]) )
		{
			$_t = $first_item_field->parameters->get('trigger_onprepare_content', 0);
			if ($request_view=='category' && $view=='category') $_t = $_t && $first_item_field->parameters->get('trigger_plgs_incatview', 1);
			$_trigger_plgs_ft[$field_name] = $_t;
		}

		// DOES NOT support multiple items, do it 1 at a time
		if ( !$skip_trigger_plgs && !empty($_trigger_plgs_ft[$field_name]) )
		{
			foreach($items as $item)
			{
				// Only rendering 1 item the field object was given, skip current item if it does not have the desired field
				if (is_object($_field))
					$field = $_field;
				else if ( isset($item->fields[$field_name]) )
					$field = $item->fields[$field_name];
				else
					continue;

				if ($print_logging_info)  $start_microtime = microtime(true);
				FlexicontentFields::triggerContentPlugins($field, $item, $method, $view, $event_row);
				if ( $print_logging_info ) @$fc_run_times['content_plg'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}
		}

		// Return field only if single item was given (with a field object)
		return !is_object($_field) ? null : $_field;
	}


	/**
	 * Method to selectively trigger content plugins for the text of the specified field
	 *
	 * @access public
	 * @return object
	 * @since 1.5
	 */
	static function triggerContentPlugins(&$field, &$item, $method, $view=FLEXI_ITEMVIEW, $event_row = false)
	{
		$debug = false;
		static $_plgs_loaded = array();
		static $_fields_plgs = array();

		static $_initialize = false;
		static $_layout, $_view, $_option;
		static $dispatcher, $fcdispatcher;

		$jinput = \Joomla\CMS\Factory::getApplication()->getInput();

		//$flexiparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		//$print_logging_info = $flexiparams->get('print_logging_info');
		// Log content plugin and other performance information
		//if ($print_logging_info) 	global $fc_run_times;

		if (!$_initialize)
		{
			// Include com_content helper files, these are needed by some content plugins
			FLEXI_J40GE
				? require_once (JPATH_SITE.DS.'components'.DS.'com_content'.DS.'src'.DS.'Helper'.DS.'RouteHelper.php')
				: require_once (JPATH_SITE.DS.'components'.DS.'com_content'.DS.'helpers'.DS.'route.php');
			FLEXI_J40GE
				? require_once (JPATH_SITE.DS.'components'.DS.'com_content'.DS.'src'.DS.'Helper'.DS.'QueryHelper.php')
				: require_once (JPATH_SITE.DS.'components'.DS.'com_content'.DS.'helpers'.DS.'query.php');

			// some request and other variables
			$_layout = $jinput->get('layout', '', 'cmd');
			$_view   = $jinput->get('view', '', 'cmd');
			$_option = $jinput->get('option', '', 'cmd');
			$_initialize = true;
			// ***********************************************************************
			// We use a custom Dispatcher to allow selective Content Plugin triggering
			// ***********************************************************************
			$dispatcher = \Joomla\CMS\Factory::getApplication()->getDispatcher();

			// Joomla 4+ triggers content plugins through the application (1213): the FC dispatcher is Joomla 3 only
			if (!FLEXI_J40GE)
			{
				require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'helpers'.DS.'dispatcher.php');
				$fcdispatcher = FCDispatcher::getInstance_FC($debug);
			}
		}
		// Use limitstart only for maintext core field
		$is_maintext = $field->iscore && $field->field_type === 'maintext';
		$limitstart = $is_maintext
			? $jinput->get('limitstart', 0, 'int')
			: null;

		// CASE: FLEXIcontent item view:
		// Set triggering 'context' to 'com_content.article', (and also set the 'view' request variable)
		if ($view == 'item')
		{
			$jinput->set('view', 'article');
		  $context = 'com_content.article';

			// Needed by legacy non-updated plugins
			//if (!FLEXI_J40GE) $jinput->set('view', 'article');
			if (!FLEXI_J40GE) $jinput->set('view', 'article');
			
		}

		// ALL OTHER CASES: (FLEXIcontent category, FLEXIcontent module, etc),
		// Set triggering 'context' to 'com_content.category', (and also set the 'view' request variable)
		else
		{
			$jinput->set('layout', 'blog');
			$jinput->set('view', 'category');
		  $context = 'com_content.category';

			// Needed by legacy non-updated plugins
			//!FLEXI_J40GE ? JRequest::setVar('view', 'category') : null;
			if (!FLEXI_J40GE) $jinput->set('view', 'category');
		}

		// Set the 'option' to 'com_content' but set a flag 'isflexicontent' to indicate triggering from inside FLEXIcontent ... code
		$jinput->set('option', 'com_content');
		$jinput->set('isflexicontent', 'yes');
		$jinput->set('layout_fc', $_layout);

		// Needed by legacy non-updated plugins
		//!FLEXI_J40GE ? JRequest::setVar('option', 'com_content') : null;
		if (!FLEXI_J40GE) $jinput->set('option', 'com_content');


		if ($debug) echo "<br><br>Executing plugins for <b>".$field->name."</b>:<br>";

		if (empty($_fields_plgs[$field->name]))
		{
			// Make sure the necessary plugin are already loaded, but do not try to load them again since this will harm performance
			if (!$field->parameters->get('plugins'))
			{
				$_plgs = null;

				if (empty($_plgs_loaded['__ALL__']))
				{
					\Joomla\CMS\Plugin\PluginHelper::importPlugin('content', $plugin = null, $autocreate = true, $dispatcher);
					$_plgs_loaded['__ALL__'] = 1;
				}
			}
			else
			{
				$_plgs = $field->parameters->get('plugins');
				$_plgs = $_plgs ? $_plgs : array();

				// Compatibility because old versions did not JSON encode the parameters
				$_plgs = is_array($_plgs) ? $_plgs : explode('|', $_plgs);

				if (empty($_plgs_loaded['__ALL__']))
				{
					foreach ($_plgs as $_plg)
					{
						if (empty($_plgs_loaded[$_plg]))
						{
							\Joomla\CMS\Plugin\PluginHelper::importPlugin('content', $_plg, $autocreate = true, $dispatcher);
							$_plgs_loaded[$_plg] = 1;
						}
					}
				}
			}

			$_fields_plgs[$field->name] = $_plgs;
		}

		$plg_arr = $_fields_plgs[$field->name];


		/**
		 * Create record object to be used for plugin triggering
		 */

		// A row was given by 3rd party extension, use its data !
		if ($event_row)
		{
			$record = clone($event_row);
		}

		// Create a new record object
		else
		{
			$record = new stdClass;
		}


		/**
		 * Initialize Record object  to be used for plugin triggering
		 */

		// Field's display HTML will be used as text of plugin triggering
		$record->text = isset($field->{$method}) ? $field->{$method} : '';

		// Needed by some plugins that do not use or clear ->text property
		$record->introtext = $record->text;
		$record->fulltext  = '';

		// Some plugins expect this
		if (isset($item->readmore_link))
		{
			$record->readmore_link = $item->readmore_link;
		}


		/**
		 * Set needed record properties, expected by plugins
		 */
		$record->title = $item->title;
		$record->language = $item->language;
		$record->created_by = $item->created_by;

		$record->id = $item->id;
		$record->slug = isset($item->slug)
			? $item->slug
			: (isset($record->slug) ? $record->slug : $item->id);

		$record->catid = $item->catid;
		$record->catslug = isset($item->categoryslug)
			? $item->categoryslug
			: (isset($record->catslug) ? $record->catslug : $item->catid);

		$record->state = $item->state;
		$record->access = $item->access;
		$record->sectionid = 0;

		$record->fieldid = $field->id;
		$record->type_id = $item->type_id;


		/**
		 * Trigger content plugins on field's HTML display, as if they were a "joomla article"
		 */
		if (FLEXI_J40GE) PluginHelper::importPlugin('content');
		$results = FLEXI_J40GE
			? \Joomla\CMS\Factory::getApplication()->triggerEvent('onContentPrepare', array($context, &$record, &$item->parameters, $limitstart))
			: $fcdispatcher->trigger('onContentPrepare', array ($context, &$record, &$item->parameters, $limitstart), $plg_arr);

		// Get pluing triggering result
		$field->{$method} = $record->text;


		/**
		 * Restore state
		 */

		// Restore 'layout', 'view' and 'option' request variables
		$jinput->set('layout', $_layout);
		$jinput->set('view', $_view);
		$jinput->set('option', $_option);

		// Needed by legacy non-updated plugins
		//!FLEXI_J40GE ? JRequest::setVar('layout', $_layout) : null;
		//!FLEXI_J40GE ? JRequest::setVar('view', $_view) : null;
		//!FLEXI_J40GE ? JRequest::setVar('option', $_option) : null;
		if (!FLEXI_J40GE) $jinput->set('layout', $_layout);
		if (!FLEXI_J40GE) $jinput->set('view', $_view);
		if (!FLEXI_J40GE) $jinput->set('option', $_option);
	}


	/**
	 * Method to get the fields in their positions
	 *
	 * @access private
	 * @return object
	 * @since 1.5
	 */
	static function &renderPositions(&$items, $view = FLEXI_ITEMVIEW, $params = null, $use_tmpl = true, & $_rendered = array())
	{
		if (!$items) return;
		if (!$params) return $items;

		if ($view == 'category')			$layout = 'clayout';
		if ($view == FLEXI_ITEMVIEW)	$layout = 'ilayout';

		$app = \Joomla\CMS\Factory::getApplication();
		$request_view = $app->getInput()->get('view', '', 'cmd');

		// Field's source code, can use this HTTP request variable, to detect who rendered the fields (e.g. they can detect rendering from 'module')
		$app->getInput()->set('flexi_callview', $view);

		if ( $use_tmpl && ($view == 'category' || $view == FLEXI_ITEMVIEW) )
		{
		  $fbypos = flexicontent_tmpl::getFieldsByPositions($params->get($layout, 'grid'), $view);
		  //$onDemandOnly = false;
		}

		// $view == 'module', or other
		else {
			// Create a fake template position, for fields defined via parameters
		  $fbypos[0] = new stdClass();
		  $fbypos[0]->fields = explode(',', $params->get('fields', ''));
		  $fbypos[0]->methods = explode(',', $params->get('methods', ''));
		  $fbypos[0]->position = $view;
		  //$onDemandOnly = true;
		}

		$always_create_fields_display = $params->get('always_create_fields_display',0);

		// Render some fields by default, this is done for compatibility reasons, but avoid rendering these fields again (2nd time),
		// since some of them may also be in template positions. NOTE: this is not needed since renderField() should detect this case
		if ( /*!$onDemandOnly &&*/  $always_create_fields_display != 3) { // value 3 means never create for any view (blog template incompatible)

			$item = reset($items); // get the first item ... so that we can get the name of CORE fields out of it

		  // 'description' item field is implicitly used by category layout of some templates (blog), render it
		  $custom_values = null;
		  if ($view == 'category') {
		    if (isset($item->fields['text']) && !isset($_rendered['ALL']['text'])) {
		    	$_field_name_ = 'text';
		    	FlexicontentFields::renderField($items, $_field_name_, $custom_values, $method='display', $view);
		    }
		    $_rendered['ALL']['text'] = 1;
		  }
			// 'core' item fields are IMPLICITLY used by some item layout of some templates (blog), render them
			else if ($view == FLEXI_ITEMVIEW) {
				// A position (including renderonly) needs Voting even when Reviews are disabled.
				// Preserve implicit rendering for custom layouts and explicit render-all modes.
				$folder = $params->get($layout, 'grid');
				$renderVoting = !$use_tmpl || $always_create_fields_display
					|| !in_array($folder, array('grid', 'faq', 'table', 'items-tabbed'), true)
					|| is_file(JPATH_SITE . '/templates/' . $app->getTemplate()
						. '/html/com_flexicontent/templates/' . $folder . '/item.php');
				foreach ($fbypos as $position)
				{
					if (in_array('voting', $position->fields, true))
					{
						$renderVoting = true;
						break;
					}
				}
				foreach ($item->fields as $field) {
					if (!$renderVoting && $field->name === 'voting')
					{
						// The modular item layout prints display_reviews independently of the stars.
						// Respect the effective settings for this type, even without a Voting position.
						if (empty($field->parameters)) self::loadFieldConfig($field, $item);
						if (!(int) $field->parameters->get('allow_reviews', 0)) continue;
					}
					if ($field->iscore && !isset($_rendered['ALL'][$field->name])) {
						$_field_name_ = $field->name;
						FlexicontentFields::renderField($items, $_field_name_, $custom_values, $method='display', $view);
					}
				}
		    $_rendered['ALL']['core'] = 1;
			}
		}


		// *** RENDER fields on DEMAND, (if present in template positions)
		foreach ($fbypos as $pos) {
		  // RENDER fields if they are present in a template position (or in a dummy template position ... e.g. when called by module)
			foreach ($pos->fields as $c => $f) {

				// CORE/CUSTOM: Render field (if already rendered above, the function will return result immediately)
				$method = (isset($pos->methods[$c]) && $pos->methods[$c]) ? $pos->methods[$c] : 'display';

				// Render ANY CORE field with single call for all items, CORE fields are assigned to ALL types,
				// try to get field out of first item, if it does not exist, then field is a CUSTOM field
				$item = reset($items);
				$field = @ $item->fields[$f];

				if (!$field || !$field->iscore)
				{
					self::preparePosition($items, $f, $view, $_rendered);
				}

				if ($field && $field->iscore)
				{
					// Check if already rendered
					if ( !isset($_rendered['ALL']['core']) && !isset($_rendered['ALL'][$f]) )
					{
						// No custom values for CORE fields, values are decided inside the CORE field
						$values = null;
						FlexicontentFields::renderField($items, $f, $values, $method, $view);
					}
					$_rendered['ALL'][$f] = 1;
				}

				// Render ANY CUSTOM field with per item call
				// *** TODO: (future optimization) render a field at once for ALL ITEMs of SAME content type
				else foreach ($items as $item)
				{
					// Check that field with given name: $f exists for current item (AKA, that it is assigned to the item's type)
					if ( !isset($item->fields[$f]) )  continue;

					// Check if already rendered
					if ( isset($_rendered['ALL'][$f]) || isset($_rendered[$item->id][$f]) ) continue;

					// Get field and field values, currently, custom field values can be passed only for CUSTOM fields, OR versioned CORE/CUSTOM fields too ...
					$field  = $item->fields[$f];
					$values = isset($item->fieldvalues[$field->id]) ? $item->fieldvalues[$field->id] : array();

					// Render the field's display
					$field 	= FlexicontentFields::renderField($item, $field, $values, $method, $view);
					$_rendered[$item->id][$f] = 1;
				}

				foreach ($items as $item)
				{
					// Check that field with given name: $f exists for current item (AKA, that it is assigned to the item's type)
					if ( !isset($item->fields[$f]) )  continue;
					$field = $item->fields[$f];

					// WARN of array field display being invalid
					if ( isset($field->display) && is_array($field->display) )
						$field->display = 'ARRAY';

					// Skip field if empty display was produced
					if ( !isset($field->display) || !strlen($field->display) ) continue;

					// Set field display HTML/data in the template position,
					if (!isset($item->positions[$pos->position]))
						$item->positions[$pos->position] = new stdClass();
					$item->positions[$pos->position]->{$f} = new stdClass();

					$item->positions[$pos->position]->{$f}->id				= $field->id;
					$item->positions[$pos->position]->{$f}->id				= $field->id;
					$item->positions[$pos->position]->{$f}->name			= $field->name;
					$item->positions[$pos->position]->{$f}->label		= $field->parameters->get('display_label') ? $field->label : '';
					$item->positions[$pos->position]->{$f}->display	= $field->display;
					self::markItemButtons($item, $field);
				}
			}
		}
		return $items;
	}


	/** A displayed field that has the buttons of the item: the templates leave out their own ones */
	private static function markItemButtons($item, $field)
	{
		if (!empty($field->replaces_item_buttons))
		{
			$item->_fc_actions_buttons_rendered = true;
		}
	}


	/** Allow display plugins to populate their request caches before the per-item loop. */
	private static function preparePosition($items, $name, $view, $rendered)
	{
		if (count($items) < 2 || isset($rendered['ALL'][$name])) return;

		$groups = [];
		foreach ($items as $item)
		{
			$field = $item->fields[$name] ?? null;
			if (!$field || $field->iscore || empty($field->has_access) || empty($item->id) || isset($rendered[$item->id][$name])) continue;
			$groups[$field->id][] = $item;
		}
		foreach ($groups as $group)
		{
			if (count($group) < 2) continue;
			$field = clone $group[0]->fields[$name];
			if (empty($field->parameters)) self::loadFieldConfig($field, $group[0]);
			else $field->parameters = clone $field->parameters;
			FLEXIUtilities::call_FC_Field_Func($field->field_type, 'onPrepareItemsDisplay', [$field, $group, $view]);
		}
	}

	/**
	 * Method to get the values of the fields for multiple items at once
	 *
	 * @access private
	 * @return object
	 * @since 1.5
	 */
	static function _getCustomValues(&$items, $view = FLEXI_ITEMVIEW)
	{
		$versioned_item = count($items)==1 && !empty($items[0]->version_id) && !empty($items[0]->created_by);
		$version = $versioned_item ? $items[0]->version_id : 0;

		$item_ids = array();
		foreach ($items as $item) $item_ids[] = $item->id;

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$query = 'SELECT field_id, value, item_id, valueorder, suborder'
				.( $version ? ' FROM #__flexicontent_items_versions':' FROM #__flexicontent_fields_item_relations')
				.' WHERE item_id IN (' . implode(',', $item_ids) .')'
				.( $version ? ' AND version=' . (int)$version:'')
				.' AND value > "" '
				.' ORDER BY item_id, field_id, valueorder, suborder'  // first 2 parts are not needed ...
				;
		$db->setQuery($query);
		$values = $db->loadObjectList();

		$fieldvalues = array();
		if ($values) foreach ($values as $v) {
			$fieldvalues[$v->item_id][$v->field_id][$v->valueorder - 1][$v->suborder - 1] = $v->value;
		}
		foreach ($fieldvalues as & $iv) {
			foreach ($iv as & $fv) {
				foreach ($fv as & $ov) {
					if (count($ov) == 1) $ov = reset($ov);
				}
				unset($ov);
			}
			unset($fv);
		}
		unset($iv);
		return $fieldvalues;
	}


	/**
	 * Method to get the custom field values for multiple items at once
	 *
	 * @access public
	 * @return array indexed by item IDs, and then index by field names
	 * @since 3.1.2
	 */
	static function getCustomFieldValues(&$items, $view = FLEXI_ITEMVIEW)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$query = $db->getQuery(true)
			->select('*')
			->from('#__flexicontent_fields');

		$fields = $db->setQuery($query)->loadObjectList('id');
		$custom = FlexicontentFields::_getCustomValues($items, $view);

		$data = array();

		foreach($custom as $item_id => $fdata)
		{
			foreach($fdata as $fid => $fvalues)
			{
				if ( !isset($fields[$fid]) ) continue;

				// Make sure field values is an array
				if (!is_array($fvalues))
				{
					$fvalues = strlen($fvalues) ? array($fvalues) : array();
				}

				// Unserialize values already serialized values
				foreach ($fvalues as $i => $val)
				{
					$array = flexicontent_db::unserialize_array($val, $force_array=false, $force_value=false);

					if ($array !== false)
					{
						$fvalues[$i] = $array;
					}
				}

				$data[$item_id][$fields[$fid]->name] = $fvalues;
			}
		}

		return $data;
	}


	/**
	 * Method to get the tags
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getTags(&$items, $view = FLEXI_ITEMVIEW)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// ***************************************************************
		// SPECIAL CASE for versioned fields in items view when previewing
		// ***************************************************************

		$versioned_item = count($items)==1 && !empty($items[0]->version_id) && !empty($items[0]->tags);

		if ($versioned_item)
		{
			$item = $items[0];
			if ( !count($item->tags) ) return array();
			$item->tags = ArrayHelper::toInteger($item->tags);

			$query 	= 'SELECT DISTINCT t.id AS _id, t.id, t.name, jt.id,jt.title, jt.description,'
				. ' CASE WHEN CHAR_LENGTH(t.alias) THEN CONCAT_WS(\':\', t.id, t.alias) ELSE t.id END as slug'
				. ' FROM #__flexicontent_tags AS t'
				. ' LEFT JOIN #__tags AS jt ON jt.id = t.jtag_id'
				. ' WHERE t.id IN (' . implode(',', $item->tags) . ')'
				. ' AND t.published = 1'
				;
			$tags = $db->setQuery($query)->loadObjectList();

			foreach($tags as $tag)
			{
				$tag->id = $tag->_id;
				$tag->name = $tag->title ?: $tag->name;
				unset($tag->_id);
			}

			$taglists[$item->id] = array_reverse( $tags );
			return $taglists;
		}


		// *************************
		// Get itemid to tagid pairs
		// *************************

		$cids = array();
		foreach ($items as $item)
		{
			$cids[] = $item->id;
		}

		if (empty($cids)) return array();
		$cids = ArrayHelper::toInteger($cids);

		// No item of this site has a tag, or the tags field is unpublished: do not run the queries below
		if (!FlexicontentFields::_hasItemData('tags')) return array();

		$query = 'SELECT t.tid, t.itemid'
			. ' FROM #__flexicontent_tags_item_relations AS t'
			. ' WHERE t.itemid IN (' . implode(',', $cids) .')';
		$item_tagids = $db->setQuery($query)->loadObjectList();

		if ( empty($item_tagids) ) return array();


		// ***************************
		// Get single copy of tag data
		// ***************************

		$query = 'SELECT DISTINCT t.id AS _id, t.name, jt.id, jt.title, jt.description, '
			. ' CASE WHEN CHAR_LENGTH(t.alias) THEN CONCAT_WS(\':\', t.id, t.alias) ELSE t.id END as slug'
			. ' FROM #__flexicontent_tags AS t'
			. ' JOIN #__flexicontent_tags_item_relations AS i ON i.tid = t.id'
			. ' LEFT JOIN #__tags AS jt ON jt.id = t.jtag_id'
			. ' WHERE i.itemid IN (' . implode(',', $cids) . ')'
			. ' AND t.published = 1'
			;
		$tags = $db->setQuery($query)->loadObjectList('_id');

		foreach($tags as $tag)
		{
			$tag->id = $tag->_id;
			$tag->name = $tag->title ?: $tag->name;
			unset($tag->_id);
		}

		// Create an array of every item's tag data
		$taglists = array();

		foreach ($item_tagids as $it)
		{
			if ( !empty($tags[$it->tid]) )
			{
				$taglists[$it->itemid][] = $tags[$it->tid];
			}
		}

		// Workaround for not having "order" column in tags assignments table (should work in MySql, but no guarantee)
		foreach ($taglists as $itemid => $taglist)
		{
			$taglists[$itemid] = array_reverse($taglists[$itemid]);
		}

		return $taglists;
	}

	/**
	 * Method to get the categories
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getCategories(&$items, $view = FLEXI_ITEMVIEW)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// ***************************************************************
		// SPECIAL CASE for versioned fields in items view when previewing
		// ***************************************************************

		$versioned_item = count($items)==1 && !empty($items[0]->version_id) && !empty($items[0]->categories);

		if ($versioned_item)
		{
			$item = $items[0];
			if ( !count($item->categories) ) return array();
			$item->categories = ArrayHelper::toInteger($item->categories);

			$query = 'SELECT DISTINCT c.id, c.title,'
				. ' CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as slug'
				. ' FROM #__categories AS c'
				. ' WHERE c.id IN (' . implode(',', $item->categories) . ')'
				//. ' AND c.published = 1'   // Get unpublished cats too
				;
			$cats = $db->setQuery($query)->loadObjectList();

			$catlists[$item->id] = array_reverse( $cats );
			return $catlists;
		}

		// *************************
		// Get itemid to tagid pairs
		// *************************

		$cids = array();
		foreach ($items as $item)
		{
			$cids[] = $item->id;
		}

		if (empty($cids)) return array();
		$cids = ArrayHelper::toInteger($cids);

		$query = 'SELECT c.catid, c.itemid'
			. ' FROM #__flexicontent_cats_item_relations AS c'
			. ' WHERE c.itemid IN (' . implode(',', $cids) .')';
		$db->setQuery( $query );
		$item_catids = $db->loadObjectList();

		if ( empty($item_catids) ) return array();


		// ***************************
		// Get single copy of cat data
		// ***************************

		$query = 'SELECT DISTINCT c.id, c.title, CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as slug'
			. ' FROM #__categories AS c'
			. ' JOIN #__flexicontent_cats_item_relations AS rel ON rel.catid = c.id'
			. ' WHERE rel.itemid IN (' . implode(',', $cids) . ')'
			//. ' AND c.published = 1'   // Get unpublished cats too
			;

		$db->setQuery( $query );
		$cats = $db->loadObjectList('id');

		// Create an array of every item's cat data
		$catlists = array();

		foreach ($item_catids as $ic)
		{
			if ( !empty($cats[$ic->catid]) )
			{
				$catlists[$ic->itemid][] = $cats[$ic->catid];
			}
		}

		return $catlists;
	}

	/** Reuse the shared page query. Other requests only need the field's publication state. */
	public static function favouritesEnabled()
	{
		return self::_isPageView()
			? self::_hasItemData('favourites_field')
			: self::optionalCoreFields()['favourites'];
	}


	/**
	 * Method to get the nr of favourites
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getFavourites(&$items, $view = FLEXI_ITEMVIEW)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$cids = array();
		foreach ($items as $item) { array_push($cids, $item->id); }

		// Favourites via DB (skipped when no item of this site is a favourite of any user, or the favourites field is unpublished)
		if (FlexicontentFields::_hasItemData('favourites'))
		{
			$query 	= 'SELECT DISTINCT itemid, 1 AS favs FROM #__flexicontent_favourites'
					. " WHERE type = 0 AND itemid IN ('" . implode("','", $cids) . "')"
					;
			$db->setQuery($query);
			$favourites = $db->loadObjectList('itemid');
		}
		else
		{
			$favourites = array();
		}

		// Also add favourites via cookie for guests
		$favs = flexicontent_favs::guestItems();

		foreach($favs as $itemid => $f)
		{
			$favourites[(int)$itemid] = (object) array('itemid' => (int) $itemid, 'favs' => 1);
		}

		return $favourites;
	}

	/**
	 * Method to get the favourites of an user
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getFavoured(&$items, $view = FLEXI_ITEMVIEW)
	{
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$cids = array();
		foreach ($items as $item) { array_push($cids, $item->id); }

		// Favourites via DB (skipped when no item of this site is a favourite of any user, or the favourites field is unpublished)
		if (FlexicontentFields::_hasItemData('favourites'))
		{
			$query 	= 'SELECT DISTINCT itemid, 1 AS fav FROM #__flexicontent_favourites'
				. ' WHERE type = 0 AND itemid IN (' . implode(',', $cids) . ')'
				. ' AND userid = ' . ((int)$user->id)
				;
			$db->setQuery($query);
			$favoured = $db->loadObjectList('itemid');
		}
		else
		{
			$favoured = array();
		}

		// Also add favourites via cookie
		$favs = flexicontent_favs::guestItems();

		foreach($favs as $itemid => $f)
		{
			$favoured[(int)$itemid] = (object) array('itemid' => (int) $itemid, 'fav' => 1);
		}

		return $favoured;
	}

	/**
	 * Method to get the modifiers of the items
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getModifiers(&$items, $view = FLEXI_ITEMVIEW)
	{
		// This is fix for versioned field of modifier in items view when previewing
		$versioned_item = count($items)==1 && !empty($items[0]->version_id) && !empty($items[0]->modified_by);

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$cids = array();
		foreach ($items as $item) { array_push($cids, $item->id); }

		$query 	= 'SELECT i.id, u.name, u.username, u.email FROM #__content AS i'
			. ' LEFT JOIN #__users AS u ON '  .  ( $versioned_item ? 'u.id = '.$items[0]->modified_by : 'u.id = i.modified_by' )
			. " WHERE i.id IN ('" . implode("','", $cids) . "')"
			;
		$db->setQuery($query);
		$modifiers = $db->loadObjectList('id');

		return $modifiers;
	}

	/**
	 * Method to get the authors of the items
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getAuthors(&$items, $view = FLEXI_ITEMVIEW)
	{
		// This is fix for versioned fields in items view when previewing
		$versioned_item = count($items)==1 && !empty($items[0]->version_id) && !empty($items[0]->created_by);

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$cids = array();
		foreach ($items as $item) { array_push($cids, $item->id); }

		$query 	= 'SELECT i.id, u.name, i.created_by_alias as alias, u.username, u.email FROM #__content AS i'
				. ' LEFT JOIN #__users AS u ON '  .  ( $versioned_item ? 'u.id = '.$items[0]->created_by : 'u.id = i.created_by' )
				. " WHERE i.id IN ('" . implode("','", $cids) . "')"
				;
		$db->setQuery($query);
		$authors = $db->loadObjectList('id');

		return $authors;
	}

	/**
	 * Method to get the authors and the modifiers of the items with a single query
	 *
	 * @access	private
	 * @return	array   array(authors, modifiers), each indexed by item id, same data as _getAuthors() and _getModifiers()
	 * @since	5.3
	 */
	static function _getAuthorsModifiers(&$items, $view = FLEXI_ITEMVIEW)
	{
		// Versioned (previewed) item: its author / modifier may differ from the stored ones, use the 2 separate methods
		if (count($items)==1 && !empty($items[0]->version_id))
		{
			return array(
				FlexicontentFields::_getAuthors($items, $view),
				FlexicontentFields::_getModifiers($items, $view),
			);
		}

		$authors = $modifiers = array();

		$cids = array();
		foreach ($items as $item) { array_push($cids, $item->id); }
		$cids = ArrayHelper::toInteger($cids);

		if (empty($cids))
		{
			return array($authors, $modifiers);
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$query 	= 'SELECT i.id, ua.name, i.created_by_alias as alias, ua.username, ua.email'
			. ', um.name AS m_name, um.username AS m_username, um.email AS m_email'
			. ' FROM #__content AS i'
			. ' LEFT JOIN #__users AS ua ON ua.id = i.created_by'
			. ' LEFT JOIN #__users AS um ON um.id = i.modified_by'
			. ' WHERE i.id IN (' . implode(',', $cids) . ')'
			;
		$db->setQuery($query);
		$rows = $db->loadObjectList('id');

		foreach ($rows as $id => $row)
		{
			$authors[$id]   = (object) array('id' => $row->id, 'name' => $row->name, 'alias' => $row->alias, 'username' => $row->username, 'email' => $row->email);
			$modifiers[$id] = (object) array('id' => $row->id, 'name' => $row->m_name, 'username' => $row->m_username, 'email' => $row->m_email);
		}

		return array($authors, $modifiers);
	}


	/**
	 * Check if current request is a plain HTML page view of the site (a GET request without a task),
	 * thus a request during which item data are only read and not modified
	 *
	 * Other formats (json, raw, feed ...), com_ajax calls, forms and the administrator are not page views:
	 * they may output item data directly, e.g. the item's JSON view prints the rating of the item,
	 * which must not depend on the voting field being published
	 *
	 * @return	boolean
	 * @since	5.3
	 */
	static function _isPageView()
	{
		// Not remembered: a task may be added to the request after this is first called (e.g. by URL routing)
		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : '';
		if ($method !== 'GET')
		{
			return false;
		}

		$app = \Joomla\CMS\Factory::getApplication();
		$input = $app->getInput();

		return $app->isClient('site')
			&& !strlen($input->get('task', '', 'cmd'))
			&& $input->get('format', 'html', 'cmd') === 'html'
			&& $input->get('option', '', 'cmd') !== 'com_ajax'
			&& !in_array($input->get('layout', '', 'cmd'), array('form', 'edit'), true);
	}


	/**
	 * Check if a field with the given name exists. During a page view all field names are read once, so that
	 * loadFieldConfig() does not run one query per core field and content type, looking for a
	 * field named  CORE-FIELD-NAME_TYPE-ALIAS  (a legacy way to customize a core field per type), that almost never exists
	 *
	 * @param   string   $name   The field name
	 *
	 * @return	boolean  False only when it is known that no such field exists
	 * @since	5.3
	 */
	static function _fieldNameExists($name)
	{
		static $names = null;

		// Requests that modify data may create fields: unknown, the caller will query
		if (!FlexicontentFields::_isPageView())
		{
			return true;
		}

		if ($names === null)
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

			try
			{
				$names = array_flip(array_map('strtolower', $db->setQuery('SELECT name FROM #__flexicontent_fields')->loadColumn()));
			}
			catch (\Exception $e)
			{
				$names = false;
			}
		}

		return $names === false || isset($names[strtolower($name)]);
	}


	/**
	 * Check if any item of the site has data of the given kind: 'tags', 'favourites', 'votes', 'extravotes'
	 *
	 * Many sites never use tags, favourites or voting, but the data of these were queried for every list of items.
	 * A single query per page view finds which of these DB tables are empty, so that the respective
	 * queries of _getTags(), _getFavourites(), _getFavoured(), _getVotes() can be skipped (their result is known: empty)
	 *
	 * The same query also finds if the core field that displays these data (tags, favourites, voting) is published.
	 * An unpublished core field is never displayed, so by default its data are not loaded either
	 *
	 * @param   string   $name          The kind of item data
	 * @param   boolean  $check_field   False to ignore the published state of the respective core field
	 *
	 * @return	boolean  False only when it is known that no item has such data, or that the respective core field is unpublished
	 * @since	5.3
	 */
	static function _hasItemData($name, $check_field = true)
	{
		static $usage = null;

		// A request that modifies data may add the first tag / favourite / vote of the site and then use it: always query
		if (!FlexicontentFields::_isPageView())
		{
			return true;
		}

		if ($usage === null)
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
			$query = 'SELECT'
				. ' EXISTS (SELECT 1 FROM #__flexicontent_tags_item_relations) AS tags'
				// The scalar subquery returns NULL without probing saved items if the field is unpublished.
				. ', (SELECT EXISTS (SELECT 1 FROM #__flexicontent_favourites WHERE type = 0)'
				. ' FROM #__flexicontent_fields WHERE iscore = 1 AND published = 1'
				. ' AND field_type = ' . $db->Quote('favourites') . ' LIMIT 1) AS favourites'
				. ', EXISTS (SELECT 1 FROM #__content_rating) AS votes'
				. ', EXISTS (SELECT 1 FROM #__flexicontent_items_extravote) AS extravotes'
				. ', EXISTS (SELECT 1 FROM #__flexicontent_fields WHERE iscore = 1 AND published = 1 AND field_type = ' . $db->Quote('tags') . ') AS tags_field'
				. ', EXISTS (SELECT 1 FROM #__flexicontent_fields WHERE iscore = 1 AND published = 1 AND field_type = ' . $db->Quote('voting') . ') AS voting_field'
				;

			try
			{
				$usage = $db->setQuery($query)->loadAssoc() ?: array();
			}
			catch (\Exception $e)
			{
				$usage = array();
			}

			// Zero means the field is published with no saved items. Guests may still have cookies.
			$usage['favourites_field'] = array_key_exists('favourites', $usage)
				? isset($usage['favourites'])
				: self::optionalCoreFields()['favourites'];
		}

		// No item of the site has such data
		if (isset($usage[$name]) && (int) $usage[$name] === 0)
		{
			return false;
		}

		// The core field that displays these data is unpublished
		static $field_of = array('tags' => 'tags_field', 'favourites' => 'favourites_field', 'votes' => 'voting_field', 'extravotes' => 'voting_field');

		if ($check_field && isset($field_of[$name]) && isset($usage[$field_of[$name]]) && (int) $usage[$field_of[$name]] === 0)
		{
			return false;
		}

		return true;
	}


	/**
	 * Method to get the types names of the items
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getTypenames(&$items, $view = FLEXI_ITEMVIEW)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$type_ids = array();
		foreach ($items as $item) { $type_ids[$item->type_id]=1; }
		$type_ids = array_keys($type_ids);

		// During a page view, type names are queried once per type, instead of once per list of items
		static $known_types = array();
		$reuse_known = FlexicontentFields::_isPageView();
		$query_ids = $reuse_known ? array_diff($type_ids, array_keys($known_types)) : $type_ids;

		if ($query_ids)
		{
			$query 	= 'SELECT id, name FROM #__flexicontent_types'
					. " WHERE id IN ('" . implode("','", $query_ids) . "')"
					;
			$db->setQuery($query);
			$types = $db->loadObjectList('id');
		}
		else
		{
			$types = array();
		}

		if ($reuse_known)
		{
			foreach ($query_ids as $type_id)
			{
				$known_types[$type_id] = isset($types[$type_id]) ? $types[$type_id] : false;
			}

			$types = array();
			foreach ($type_ids as $type_id)
			{
				if ($known_types[$type_id])  $types[$type_id] = $known_types[$type_id];
			}
		}

		$typenames = array();
		foreach ($items as $item) {
			$typenames[$item->id] = new stdClass();
			$typenames[$item->id]->name = isset($types[$item->type_id]) ? $types[$item->type_id]->name : 'without type';
		}

		return $typenames;
	}

	/**
	 * Method to get the votes of the items
	 *
	 * @access	private
	 * @return	object
	 * @since	1.5
	 */
	static function _getVotes(&$items, $view = FLEXI_ITEMVIEW)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$cids = array();

		foreach ($items as $item)
		{
			array_push($cids, $item->id);
		}

		// No item of this site has votes, or the voting field is unpublished: do not run the 2 queries below
		$has_votes = FlexicontentFields::_hasItemData('votes');
		$has_extra = FlexicontentFields::_hasItemData('extravotes');

		if (!$has_votes && !$has_extra)
		{
			return array();
		}

		$votes = array();
		if ($has_votes)
		{
			$query = 'SELECT * FROM #__content_rating'
				. " WHERE content_id IN ('" . implode("','", $cids) . "')";
			$db->setQuery($query);
			$votes = $db->loadObjectList('content_id');
		}

		// No item of this site has votes for an extra (composite) voting characteristic
		if (!$has_extra)
		{
			return $votes;
		}

		$query 	= 'SELECT *, field_id as extra_id FROM #__flexicontent_items_extravote'
				. " WHERE content_id IN ('" . implode("','", $cids) . "')"
				;
		$db->setQuery($query);
		$extra_votes= $db->loadObjectList();

		// Assign each item 's extra votes to the item's votes as member variable "extra"
		foreach ($extra_votes as $extra_vote)
		{
			// An item can have extra votes without a row in #__content_rating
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

		return $votes;
	}



	// ***********************************************************
	// Methods for creating field configuration in an OPTMIZED way
	// ***********************************************************

	// Method to create field parameters in an optimized way, and also apply Type Customization for CORE fields
	static function loadFieldConfig(&$field, &$item, $name='', $field_type='', $label='', $desc='', $iscore=1)
	{
		$app = \Joomla\CMS\Factory::getApplication();
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		static $tparams = array();
		static $tinfo   = array();
		static $fdata   = array();

		static $no_typeparams = null;
		if ($no_typeparams)
		{
			$no_typeparams = new \Joomla\Registry\Registry();
		}

		static $is_form=null;

		if ($is_form===null)
		{
			$is_form = (
				in_array($app->getInput()->getCmd('task', ''), array('add', 'edit')) &&
				$app->getInput()->getCmd('view', '') === 'item' &&
				$app->getInput()->getCmd('option', '') === 'com_flexicontent'
			) || (
				$app->getInput()->getCmd('layout', '') === 'form' &&
				$app->getInput()->getCmd('view', '') === 'article' &&
				$app->getInput()->getCmd('option', '') === 'com_content'
			);
		}

		// Create basic field data if no field given
		if (!empty($name))
		{
			$field->iscore = $iscore;
			$field->name = $name;
			$field->field_type = $field_type;
			$field->label = $label;
			$field->description = $desc;
			$field->attribs = '';
		}

		// Get Content Type parameters if not already retrieved
		$type_id = $item
			? $item->type_id
			: 0;

		if ($type_id && ( !isset($tinfo[$type_id]) || !isset($tparams[$type_id]) ) )
		{
			$tinfo[$type_id] = $tparams[$type_id] = null;
			FlexicontentFields::_getTypeToCoreFieldParams ($type_id, $tinfo[$type_id], $tparams[$type_id]);
		}

		// Set Content Type parameters otherwise set empty defaults (e.g. new item form with not typeid set)
		$type_data_exist = $type_id && $tinfo[$type_id] && $tparams[$type_id] ;

		$typename   = $type_data_exist  ?  $tinfo[$type_id]['typename']    :  '';
		$typealias  = $type_data_exist  ?  $tinfo[$type_id]['typealias']   :  '';
		$tindex     = $type_data_exist  ?  $typename.'_'.$typealias        :  'no_type';
		// Custom field parameters do not depend on the content type (2180-2189): share them across types
		if (!$field->iscore) $tindex = 'custom';
		if ($type_data_exist)  $typeparams = & $tparams[$type_id];  else  $typeparams = & $no_typeparams;


		// Create the (CREATED ONCE per field) SHARED object that will contain: (a) label, (b) description, (c) all (merged) field parameters
		// Create parameters once per custom field OR once per pair of:  Core FIELD type - Item CONTENT type
		if ( !isset($fdata[$tindex][$field->name]) )
		{
			if ( !$field->iscore || !$type_id )
			{
				// CUSTOM field or CORE field with no type
				$fdata[$tindex][$field->name] = new stdClass();
				$fdata[$tindex][$field->name]->parameters = new \Joomla\Registry\Registry($field->attribs);
				if ($field->field_type=='maintext' && $fdata[$tindex][$field->name]->parameters->get('trigger_onprepare_content', '')==='')
				{
					$fdata[$tindex][$field->name]->parameters->set('trigger_onprepare_content', 1);  // Default for maintext (description field) is to trigger plugins
				}
			}

			else
			{
				$pn_prefix = $field->field_type!='maintext' ? $field->name : $field->field_type;

				// Initialize an empty object, and create parameters object of the field
				$fdata[$tindex][$field->name] = new stdClass();
				$fdata[$tindex][$field->name]->parameters = new \Joomla\Registry\Registry($field->attribs);

				// SET a type specific label, description for the current CORE  field (according to current language)
				$field_label_type = $tparams[$type_id]->get($pn_prefix.'_label', '');
				$field_desc_type = $tparams[$type_id]->get($pn_prefix.($is_form ? '_desc' : '_viewdesc'), '');
				FlexicontentFields::_getLangSpecificValue ($type_id, $field_label_type, 'label', $fdata[$tindex][$field->name]);
				FlexicontentFields::_getLangSpecificValue ($type_id, $field_desc_type, 'description', $fdata[$tindex][$field->name]);

				// Override field parameters with Type specific Parameters
				if ( isset($tinfo[$type_id]['params'][$pn_prefix]) )
				{
					foreach ($tinfo[$type_id]['params'][$pn_prefix] as $param_name => $param_value)
					{
						$fdata[$tindex][$field->name]->parameters->set( $param_name, $param_value) ;
					}
				}

				// SPECIAL CASE: check if it exists a FAKE (custom) field that customizes CORE field per Content Type
				if (FlexicontentFields::_fieldNameExists($field->name."_".$typealias))
				{
					$query = "SELECT attribs, published FROM #__flexicontent_fields WHERE name=".$db->Quote($field->name."_".$typealias);
					$db->setQuery($query);  //echo $query;
					$data = $db->loadObject(); //print_r($data);
				}
				else
				{
					$data = null;
				}
				if ($data && $data->published)
				{
					\Joomla\CMS\Factory::getApplication()->enqueueMessage(__FUNCTION__."(): Please unpublish plugin with name: ".$field->name."_".$typealias." it is used for customizing a core field",'error');
				}

				// Finally merge custom field parameters with the type specific parameters ones
				if ($data)
				{
					$ts_params = new \Joomla\Registry\Registry($data->attribs);
					$fdata[$tindex][$field->name]->parameters->merge($ts_params);
				}
			}

			// A type override can narrow the global reviews setting, never reopen it.
			if ($field->field_type === 'voting' && $field->iscore && $fdata[$tindex][$field->name]->parameters->get('allow_reviews', 0)
				&& (empty($field->published) || !(int) (new Registry($field->attribs))->get('allow_reviews', 0)))
			{
				$fdata[$tindex][$field->name]->parameters->set('allow_reviews', 0);
			}
		}

		// Set custom label, description or maintain default
		$field->label       =  isset($fdata[$tindex][$field->name]->label)        ?  $fdata[$tindex][$field->name]->label        :  $field->label;
		$field->description =  isset($fdata[$tindex][$field->name]->description)  ?  $fdata[$tindex][$field->name]->description  :  $field->description;
		// Resolve non-empty text on every call. Plugins can load language files between items.
		$field->label = ($field->label ?? '') === '' ? '' : \Joomla\CMS\Language\Text::_($field->label);
		$field->description = ($field->description ?? '') === '' ? '' : \Joomla\CMS\Language\Text::_($field->description);

		// Finally set field's parameters, but to clone ... or not to clone, better clone to allow customizations for individual item fields ...
		$field->parameters = clone($fdata[$tindex][$field->name]->parameters);

		return $field;
	}


	// Method to override PARAMETER VALUES with their Type Specific values
	static function _getTypeToCoreFieldParams ($type_id, & $tinfo, & $tparams) {

		static $core_field_names = null;
		if ( $core_field_names == null ) {
			$query = "SELECT field_type FROM #__flexicontent_fields WHERE iscore=1";
			//echo $query;
			$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
			$db->setQuery($query);
			$core_field_names = $db->loadColumn();

			$core_field_names[] = 'maintext';
			$core_field_names = array_flip($core_field_names);
			unset($core_field_names['text']);
		}

		$query = 'SELECT t.attribs, t.name, t.alias FROM #__flexicontent_types AS t WHERE t.id = ' . $type_id;
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$db->setQuery($query);
		$typedata = $db->loadObject();
		if ( $typedata ) {
			$tinfo['typename']  = $typedata->name;
			$tinfo['typealias'] = $typedata->alias;
			$tparams = new \Joomla\Registry\Registry($typedata->attribs);

			$_tparams = $tparams->toArray();
			$tinfo['params'] = array();

			foreach ($_tparams as $param_name => $param_value) {
				$res = preg_split('/_/', $param_name, 2);
				if ( count($res) < 2 ) continue;

				$o_field_type = $res[0];  $o_param_name = $res[1];
				if ( !isset($core_field_names[$o_field_type]) ) continue;

				//echo "$o_field_type _ $o_param_name = $param_value <br>\n";
				$skipparam = false;

				if ( strlen($param_value) ) {
					/*$skipparam = in_array($o_param_name, array('label','desc','viewdesc'));
					if ($skipparam) continue;*/
					$tinfo['params'][$o_field_type][$o_param_name] = $param_value;
					//echo "$o_field_type _ $o_param_name = $param_value <br>\n";
				}
			}
			//echo "<pre>"; print_r($tinfo['params']); echo "</pre>";
		}
	}


	// Method get a language specific value from given Content Type (or other) Data
	static function _getLangSpecificValue ($type_id, $type_prop_value, $prop_name, & $fdata)
	{
		//--. Get a 2 character language tag
		static $lang = null;
		$lang = substr(\Joomla\CMS\Factory::getApplication()->getLanguage()->getTag(), 0,2);

		// --. SET a type specific label for the current field

		// a. Try field label to get for current language
		$result = preg_match("/(\[$lang\])=([^[]+)/i", $type_prop_value, $matches);
		if ($result)
		{
			$fdata->{$prop_name} = $matches[2];
		}

		else if ($type_prop_value)
		{
			// b. Try to get default for all languages
			$result = preg_match("/(\[default\])=([^[]+)/i", $type_prop_value, $matches);
			if ($result)
			{
				$fdata->{$prop_name} = $matches[2];
			}

			// c. Check that no languages specific string are defined
			else
			{
				$result = preg_match("/(\[??\])=([^[]+)/i", $type_prop_value, $matches);
				if (!$result) {
					$fdata->{$prop_name} = $type_prop_value;
				}
			}
		}

		// d. Maintain field 's default label
		else ;
	}



	// **************************************************************************************
	// Methods (a) for INDEXED FIELDs, and (b) for replacement field values / item properties
	// **************************************************************************************

	// Common method to get the column expressions used to create the field's elements
	static function indexedField_getColsExprs($field, $item, $field_elements)
	{
		$q = preg_replace('/\b(as\s+)(value|text|image|valgrp|state)\b\s*(,)?\s*/i', 'AS \2\3 ', $field_elements);
		$q = preg_replace('/^\s*(select)\b\s*/i', '', $q);
		$q = substr($q, 0, stripos($q, 'from'));
		$q = preg_split('/(AS value,?\s*|AS text,?\s*|AS image,?\s*|AS valgrp,?\s*|AS state,?\s*)/i', $q, -1, PREG_SPLIT_DELIM_CAPTURE);
		array_pop($q);

		$cols = array();
		$step = 0;
		$prev = '';
		foreach($q as $d)
		{
			if ($step % 2 == 1)
			{
				$d = preg_replace('/\b(as\s+)(value|text|image|valgrp|state)\b\s*(,)?\s*/i', '\2', $d);
				$cols[$d] = $prev;
			}
			$prev = $d;
			$step++;
		}
		return $cols;
	}


	// Common method to get the allowed element values (field values with index,label,... properties) for fields that use indexed values
	static function indexedField_getElements($field, $item, $extra_props=array(), &$item_pros=true, $is_filter=false, $and_clause=false, $iLang = false)
	{
		static $_elements_cache = array();

		// static variable (array) so that we load overrides only once per language
		static $lang_overrides;
		$lang_filter_values = $field->parameters->get('lang_filter_values', 1);

		// Check if we have loaded the override file already, (aka we load it only once)
		if ( $iLang && !isset($lang_overrides[$iLang]) && $lang_filter_values )
		{
			$lang_overrides_site[$iLang]  = \Joomla\CMS\Language\LanguageHelper::parseIniFile(JPATH_SITE . '/language/overrides/' . $iLang . '.override.ini');
			$lang_overrides_admin[$iLang] = \Joomla\CMS\Language\LanguageHelper::parseIniFile(JPATH_ADMINISTRATOR . '/language/overrides/' . $iLang . '.override.ini');

			/**
			 * Load frontend language overrides of item's language
			 * then overwrite with backend language overrides 
			 * we do this because ... anyway search index is backend only
			 */
			$lang_overrides[$iLang] = array();
			if ($lang_overrides_site)  foreach($lang_overrides_site[$iLang]  as $i => $v) $lang_overrides[$iLang][strtoupper($i)] = $v;
			if ($lang_overrides_admin) foreach($lang_overrides_admin[$iLang] as $i => $v) $lang_overrides[$iLang][strtoupper($i)] = $v;
		}

		// Get overrides of item's language
		$overrides = $iLang && $lang_filter_values && isset($lang_overrides[$iLang]) ? $lang_overrides[$iLang] : array();


		// For fields that use this parameter
		$sql_mode = (int) $field->parameters->get('sql_mode', 0);
		$canCache = ! $field->parameters->get('nocache');

		if ($canCache && !$and_clause && isset($_elements_cache[$field->id][$iLang][$is_filter]))
		{
			return $_elements_cache[$field->id][$iLang][$is_filter];
		}

		$field_elements = $field->parameters->get('field_elements', '') ;

		$default_extra_props = array('image', 'valgrp', 'state');

		if ($is_filter)
		{
			$filter_customize_options = (int) $field->parameters->get('filter_customize_options', 0);
			$filter_custom_options    = $field->parameters->get('filter_custom_options', '');

			// Custom query for value retrieval
			if ($filter_customize_options && $filter_custom_options)
			{
				$sql_mode = $filter_customize_options === 1;
				$field_elements = $filter_custom_options;
			}

			// Default query for value retrieval
			elseif (!$field_elements)
			{
				$sql_mode = 1;
				$field_elements = 'SELECT DISTINCT value, value as text '
					. ' FROM #__flexicontent_fields_item_relations '
					. ' WHERE field_id={field->id} AND value != ""'
				;
			}

			// Set parameters may be used later
			$field->parameters->set('sql_mode', $sql_mode);
			$field->parameters->set('field_elements', $field_elements);
		}

		// TODO: examine this in combination with canCache
		//$field_elements = FlexicontentFields::replaceFieldValue( $field, $item, $field_elements, 'field_elements' );


		// SQL mode, parameter field_elements contains an SQL query
		if ($sql_mode)
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

			// Get/verify query string, check if item properties and other replacements are allowed and replace them
			$query = preg_match('/^SELECT\b/i', ltrim($field_elements)) ? $field_elements : '';

			if ($query)
			{
				$query = FlexicontentFields::sqlModeQuery($query, $and_clause, $field, $item, $item_pros, $canCache);
			}

			// Execute SQL query to retrieve the field value - label pair, and any other extra properties
			$results = false;

			if ($query)
			{
				$results = $db->setQuery($query)->loadObjectList('value');
			}

			if ($results && $lang_filter_values)
			{
				// Language filter these prefering the overrides in item's language
				foreach ($results as $val => $result)
				{
					$lang_string         = strtoupper($results[$val]->text);
					$results[$val]->text = \Joomla\CMS\Language\Text::_(isset($overrides[$lang_string]) ? $overrides[$lang_string] : $results[$val]->text);
				}
			}

			// !! CHECK: DB query failed or produced an error (AN EMPTY ARRAY IS NOT AN ERROR)
			if (!$query || !is_array($results))
			{
				if ($canCache && !$and_clause)
				{
					$_elements_cache[$field->id][$iLang][$is_filter] = false;
				}

				return false;
			}
		}


		// Elements mode, parameter field_elements contain list of allowed values
		else
		{
			// Parse the elements used by field unsetting last element if empty
			$listelements = preg_split("/[\s]*%%[\s]*/", $field_elements);

			if (empty($listelements[count($listelements)-1]))
			{
				unset($listelements[count($listelements)-1]);
			}

			$props_needed = 2 + count($extra_props);

			// Split elements into their properties: value, label, extra_prop1, extra_prop2
			$listarrays = array();
			$results = array();

			foreach ($listelements as $listelement)
			{
				$listelement_props  = preg_split("/[\s]*::[\s]*/", $listelement);

				// Compatibility with previously stored elements, ignore missing 'valgrp' and 'state'
				if (count($listelement_props) < $props_needed && count($listelement_props)==3 && $extra_props[1]=='valgrp')  $listelement_props[] = null;
				if (count($listelement_props) < $props_needed && count($listelement_props)==4 && $extra_props[2]=='state')   $listelement_props[] = null;

				if (count($listelement_props) < $props_needed)
				{
					echo "Error in field: ".$field->label." while splitting element: ".$listelement." properties needed: ".$props_needed." properties found: ".count($listelement_props);
					return ($_elements_cache[$field->id][$iLang][$is_filter] = false);
				}

				$val = $listelement_props[0];
				$results[$val] = new stdClass();
				$results[$val]->value = $listelement_props[0];
				$results[$val]->text  = $listelement_props[1];

				// Language filter these prefering the overrides in item's language
				if ($lang_filter_values)
				{
					$lang_string         = strtoupper($results[$val]->text);
					$results[$val]->text = \Joomla\CMS\Language\Text::_(isset($overrides[$lang_string]) ? $overrides[$lang_string] : $results[$val]->text);
				}
				
				$el_prop_count = 2;
				$_props = !empty($extra_props) ? $extra_props : $default_extra_props;

				// Optional extra properties for fields that use them
				foreach ($_props as $extra_prop)
				{
					$results[$val]->{$extra_prop} = isset($listelement_props[$el_prop_count]) ? $listelement_props[$el_prop_count] : null;
					$el_prop_count++;
				}
			}
		}

		// Return found elements, caching them if possible (if no item specific elements are used)
		if ($canCache && !$and_clause)
		{
			$_elements_cache[$field->id][$iLang][$is_filter] = & $results;
		}

		return $results;
	}


	// Common method to map element value INDEXES to value objects for fields that use indexed values
	static function indexedField_getValues(&$field, &$elements, $value_indexes, $prepost_prop='text')
	{
		// Check for empty values
		if ( !is_array($value_indexes) && !strlen($value_indexes) )
		{
			return array();
		}

		// Make sure indexes is an array
		$value_indexes = !is_array($value_indexes)
			? array($value_indexes)
			: $value_indexes;

		$pretext='';
		$posttext='';
		if ( $prepost_prop )
		{
			$pretext  = $field->parameters->get( 'pretext', '' ) ;
			$posttext = $field->parameters->get( 'posttext', '' ) ;
			$remove_space = $field->parameters->get( 'remove_space', 0 ) ;

			$pretext 	= $remove_space ? $pretext  : $pretext . ' ';
			$posttext	= $remove_space ? $posttext : ' ' . $posttext;
		}

		// Handle multiple sub-values per value: all of them, of every value
		if (array_filter($value_indexes, 'is_array'))
		{
			$_v = array();
			foreach($value_indexes as $v) foreach((array) $v as $val_index) $_v[] = $val_index;
			$value_indexes = $_v;
		}

		// Get the labels of used values in an display[] array
		$values = array();
		foreach($value_indexes as $val_index)
		{
			if ( !strlen($val_index ?? '') ) continue;
			if ( !isset($elements[$val_index]) ) continue;

			$values[$val_index] = get_object_vars($elements[$val_index] );
			if ($prepost_prop)
			{
				$values[$val_index][$prepost_prop] = $pretext . $values[$val_index][$prepost_prop] . $posttext;
			}
		}

		return $values;
	}


	/**
	 * Put the item values and the value group clause in the SQL query of a field in SQL mode
	 *
	 * The clause holds values of the request inside quotes. It goes only where the query of the administrator has
	 * the marker _valgrp_in_: a one-time token keeps that place while the item and field values are put in, so the
	 * same marker text inside one of those values stays data and the clause is not scanned again
	 *
	 * @param   string  $query       The SQL query of the field
	 * @param   string  $and_clause  The value group clause, or an empty string
	 *
	 * @return  string  The query to run, or an empty string
	 */
	static function sqlModeQuery($query, $and_clause, &$field, &$item, &$item_pros = true, &$canCache = null)
	{
		$token = '__fc_valgrp_' . bin2hex(random_bytes(16)) . '__';
		$query = str_ireplace('_valgrp_in_', $token, (string) $query);
		$query = static::doQueryReplacements($query, $field, $item, $item_pros, $canCache);

		return $query ? str_replace($token, $and_clause ?: ' 1 ', $query) : '';
	}


	// Helper method to replace item properties for the SQL value mode for various fields
	static function doQueryReplacements(&$query, &$field, &$item, &$item_pros=true, &$canCache=null, $is_sql=true)
	{
		// Inside an SQL query a replaced value is escaped, so it stays data wherever the query places it inside quotes
		$_db = $is_sql ? \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class) : null;
		$_propValue = static function ($object, $tag, $prefix_len) use ($_db)
		{
			$prop  = substr($tag, $prefix_len, -1);
			$value = is_object($object) && isset($object->$prop) && is_scalar($object->$prop) ? (string) $object->$prop : '';

			return $_db ? $_db->escape($value) : $value;
		};

		// ***
		// *** Replace item properties
		// ***

		preg_match_all("/{item->[0-9a-zA-Z_]+}/", $query, $matches);

		$canCache = count($matches[0]) == 0;
		if ( !$item_pros && count($matches[0]) )
		{
			$item_pros = count($matches[0]);
			return '';
		}

		// If needed replace item properties, loading the item if not already loaded
		if (count($matches[0]) && !$item)
		{
			if ( empty($field->item_id) ) return;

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
			$item->load( $field->item_id );
		}

		foreach ($matches[0] as $replacement_tag)
		{
			// {item->property}
			$query = str_replace($replacement_tag, $_propValue($item, $replacement_tag, 7), $query);
		}


		// ***
		// *** Replace field properties
		// ***

		if ($field)
		{
			preg_match_all("/{field->[0-9a-zA-Z_]+}/", $query, $matches);
			foreach ($matches[0] as $replacement_tag)
			{
				// {field->property}, the value has always been inserted with a space in front
				$query = str_replace($replacement_tag, ' ' . $_propValue($field, $replacement_tag, 8), $query);
			}
		}

		// ***
		// *** Other replacements: current user language
		// ***

		$query = str_replace("{curr_userlang_shorttag}", flexicontent_html::getUserCurrentLang($short_tag=true), $query);
		$query = str_replace("{curr_userlang_fulltag}", flexicontent_html::getUserCurrentLang($short_tag=false), $query);

		return $query;
	}


	// Helper method to replace a field value inside a given named variable of a given item/field pair
	static function replaceFieldValue( &$field, &$item, $variable, $varname, & $cacheable = false )
	{
		static $parsed = array();
		static $d;
		static $c;

		// Parse field variable if not already parsed
		if ( !isset($parsed[$field->id][$varname]) )
		{
			$parsed[$field->id][$varname] = true;

			$result = preg_match_all("/\{\{([a-zA-Z_0-9-]+)(##)?([0-9]+)?(##)?([a-zA-Z_0-9-]+)?\}\}/", $variable, $field_matches);

			if ($result)
			{
				$d[$field->id][$varname]['fulltxt']   = $field_matches[0];
				$d[$field->id][$varname]['fieldname'] = $field_matches[1];
				$d[$field->id][$varname]['valueno']   = $field_matches[3];
				$d[$field->id][$varname]['propname']  = $field_matches[5];
			}
			else
			{
				$d[$field->id][$varname]['fulltxt']   = array();
				$d[$field->id][$varname]['valueno']   = false;
			}

			$result = preg_match_all("/\{\{(item->)([a-zA-Z_0-9]+)\}\}/", $variable, $field_matches);
			if ($result)
			{
				$c[$field->id][$varname]['fulltxt']   = $field_matches[0];
				$c[$field->id][$varname]['propname']  = $field_matches[2];
			}
			else
			{
				$c[$field->id][$varname]['fulltxt']   = array();
			}

			if ( !count($d[$field->id][$varname]['fulltxt']) && !count($c[$field->id][$varname]['fulltxt']) ) {
				$cacheable = true;
			}
		}


		// ***
		// *** Replace field values / field properties
		// ***

		foreach($d[$field->id][$varname]['fulltxt'] as $i => $fulltxt)
		{
			$fieldname = $d[$field->id][$varname]['fieldname'][$i];
			$valueno   = $d[$field->id][$varname]['valueno'][$i] ? (int) $d[$field->id][$varname]['valueno'][$i] : 0;
			$propname  = $d[$field->id][$varname]['propname'][$i] ? $d[$field->id][$varname]['propname'][$i] : '';

			$fieldid = @ $item->fields[$fieldname]->id;
			$value   = @ $item->fieldvalues[$fieldid][$valueno];

			if (!$fieldid)
			{
				$value = \Joomla\CMS\Factory::getApplication()->isClient('administrator')
					? 'Field with name: '.$fieldname.' not found'
					: '';
				$variable = str_replace($fulltxt, $value, $variable);
				continue;
			}

			$is_indexable = $propname && preg_match("/^_([a-zA-Z_0-9]+)_$/", $propname, $prop_matches) && ($propname = $prop_matches[1]);

			if ($fieldid <= 14 )
			{
				if ($fieldid==13)
				{
					$value = @ $item->categories[$valueno]->{$propname};
				}
				else if ($fieldid==14)
				{
					$value = @ $item->tags[$valueno]->{$propname};
				}
			}

			elseif ($is_indexable)
			{
				if ( $propname!='value' ) // no need for value to retrieve custom elements
				{
					$extra_props = $propname!='text' ? array($propname) : array();  // this will work only if field has a single extra property
					$extra_props = array();
					if ( !isset($item->fields[$fieldname]->parameters) )
					{
						FlexicontentFields::loadFieldConfig($item->fields[$fieldname], $item);
					}
					$elements = FlexicontentFields::indexedField_getElements( $item->fields[$fieldname], $item, $extra_props );
					$value = @ $elements[$value]->{$propname};
				}
			}

			elseif ($propname)
			{
				$value = flexicontent_db::unserialize_array($value, $force_array=false, $force_value=false);
				$value = $value && isset($value[$propname]) ? $value[$propname] : '';
			}

			$variable = str_replace($fulltxt, $value, $variable);
			//echo "<pre>"; print_r($item->fieldvalues[$fieldid]); echo "</pre>"; echo "Replaced $fulltxt with ITEM field VALUE: $value <br>";
		}


		// ***
		// *** Replace item properties
		// ***

		foreach($c[$field->id][$varname]['fulltxt'] as $i => $fulltxt)
		{
			$propname = $c[$field->id][$varname]['propname'][$i];

			if (!isset($item->{$propname}))
			{
				$value = \Joomla\CMS\Factory::getApplication()->isClient('administrator')
					? 'Item property with name: '.$propname.' not found'
					: '';
				$variable = str_replace($fulltxt, $value, $variable);
				continue;
			}
			$value = $item->{$propname};

			$variable = str_replace($fulltxt, $value, $variable);
			//echo "<pre>"; echo "</pre>"; echo "Replaced $fulltxt with ITEM property VALUE: $value <br>";
		}

		// Return variable after all replacements
		return $variable;
	}





	// *********************************************************************
	// Methods for getting fields that support BASIC / ADVANCED search modes
	// *********************************************************************

	// Method to get various - SETs - of search fields, according to given limitations
	// Param 'search_type' : search, filter, all-search, dirty-search, dirty-nosupport, non-search
	static function getSearchFields($key='name', $indexer='advanced', $search_fields=null, $content_types=null, $load_params=true, $item_id=0, $search_type='all-search')
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		static $sp, $nsp;

		switch ($search_type)
		{
			// All fields marked as text-searchable (also are published)
			case 'search':
				$where = $indexer === 'basic' ? ' f.issearch IN (1,2)' : ' f.isadvsearch IN (1,2) ';
				$where = '('.$where.' AND f.published = 1)';
				break;

			// All fields marked as filterable (also are published)
			case 'filter':
				$where = $indexer === 'basic' ? ' f.isfilter IN (1,2)' : ' f.isadvfilter IN (1,2) ';
				$where = '('.$where.' AND f.published = 1)';
				break;

			// ALL fields that must enter values in search index (also are published)
			case 'all-search':
				$where = $indexer === 'basic' ? ' f.issearch IN (1,2)' : ' ( f.isadvsearch IN (1,2) OR f.isadvfilter IN (1,2) )';
				$where = '('.$where.' AND f.published = 1)';
				break;

			// ONLY 'dirty' search fields (also are published)
			case 'dirty-search':
			case 'dirty-nosupport':
				$where = $indexer === 'basic' ? ' f.issearch = 2' : ' ( f.isadvsearch = 2 OR f.isadvfilter = 2 )';
				$where = '('.$where.' AND f.published = 1)';
				break;

			// ALL non-search fields (either OFF or unpublished)
			case 'non-search':
				$where = $indexer === 'basic' ? ' f.issearch IN (-1,0)' : ' ( f.isadvsearch IN (-1,0) AND f.isadvfilter IN (-1,0) )';
				$where = '('.$where.' OR f.published <> 1)';
				break;

			default:
				die(__FUNCTION__ . "(): unknown value for 'search_type' parameter"); // nothing to TODO
		}

		$where .=
			// Limit to given search fields list
			(!empty($search_fields) && is_array($search_fields) ? " AND f.name IN (" . implode('","', $search_fields) . ") " : "") .

			// Limit to given search fields list
			(!empty($search_fields) && is_string($search_fields) ? " AND f.name IN (" . $search_fields . ") " : "") .

			// Limit to given contnt types list
			(!empty($content_types) ? " AND ftr.type_id IN (" . implode(',', $content_types) . ") " : "");

		$query = 'SELECT f.*'
			. ' FROM #__flexicontent_fields AS f'
			. ' JOIN #__flexicontent_fields_type_relations AS ftr ON ftr.field_id = f.id'
			. ' WHERE '. $where
			. ' GROUP BY f.id'

			// If single type given then retrieve ordering for fields of this type
			. ' ORDER BY ' . ($content_types && count($content_types) === 1
				? ' ftr.ordering, f.name'
				: ' f.ordering, f.name'
			)
		;

		if (!isset($sp[$query]))
		{
			$fields = $db->setQuery($query)->loadObjectList($key);

			$sp_fields = array();
			$nsp_fields = array();

			foreach ($fields as $field_id => $field)
			{
				// Skip fields not being capable of advanced/basic search
				if ($indexer === 'basic')
				{
					if (! FlexicontentFields::getPropertySupport($field->field_type, $field->iscore, $search_type === 'filter' ? 'supportfilter' : 'supportsearch'))
					{
						$nsp_fields[$field_id] = $field;
						continue;
					}
				}

				elseif ($search_type !== 'non-search')
				{
					$no_supportadvsearch = ! FlexicontentFields::getPropertySupport($field->field_type, $field->iscore, 'supportadvsearch');
					$no_supportadvfilter = ! FlexicontentFields::getPropertySupport($field->field_type, $field->iscore, 'supportadvfilter');
					$skip_field = ($no_supportadvsearch && $search_type=='search')  ||  ($no_supportadvfilter && $search_type=='filter') ||
						($no_supportadvsearch && $no_supportadvfilter && in_array($search_type, array('all-search', 'dirty-nosupport') ) );

					if ($skip_field)
					{
						$nsp_fields[$field_id] = $field;
						continue;
					}
				}

				$field->item_id = $item_id;
				$field->value   = false;

				if ($load_params)
				{
					$field->parameters = new \Joomla\Registry\Registry($field->attribs);
				}

				$sp_fields[$field_id] = $field;
			}

			$sp[$query]  = $sp_fields;
			$nsp[$query] = $nsp_fields;
		}

		return $indexer === 'advanced' && $search_type === 'dirty-nosupport'
			? $nsp[$query]
			: $sp[$query];
	}


	// Method to get properties support for CORE fields
	static function getPropertySupport_BuiltIn()
	{
		static $info = null;
		if ($info!==null) return $info;

		$info = new stdClass();
		$info->core_search= array('title', 'maintext', 'tags', 'categories'   // CORE fields as text searchable
			, 'created', 'modified', 'createdby','modifiedby', 'type'
		);
		$info->core_filters = array('tags', 'categories'   // CORE fields as filters
			, 'created', 'modified', 'createdby', 'modifiedby', 'type', 'state'
		);
		$info->core_advsearch = array('title', 'maintext', 'tags', 'categories'   // CORE fields as text searchable for search view
			, 'created', 'modified', 'createdby','modifiedby', 'type'
		);
		$info->core_advfilters = array('title', 'maintext', 'tags', 'categories'   // CORE fields as filters for search view
			, 'created', 'modified', 'createdby', 'modifiedby', 'type', 'state'
		);
		$info->indexable_fields = array('categories', 'tags', 'type', 'select', 'selectmultiple', 'checkbox', 'checkboximage', 'radio', 'radioimage');

		return $info;
	}


	// Method to get used the properties supported by given field_type
	static function getPropertySupport($field_type, $iscore, $spname=null)
	{
		static $fi = null;
		if ($fi === null) $fi = FlexicontentFields::getPropertySupport_BuiltIn();

		static $cparams = null;
		if ($cparams === null) $cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );

		static $support_ft = array();
		if ( isset( $support_ft[$field_type] ) ) return !$spname ? $support_ft[$field_type] : $support_ft[$field_type]->{$spname};

		/**
		 * Try to load existing fields with field type
		 * Make sure that the Joomla plugin that implements the type of current flexi field, has been imported
		 */

		//\Joomla\CMS\Plugin\PluginHelper::importPlugin('flexicontent_fields', $field_type);
		$loaded = $field_type
			? FLEXIUtilities::call_FC_Field_Func($iscore ? 'core' : $field_type, null, null)
			: false;

		// Field type was found
		if ($loaded !== false)
		{
			// Get Methods implemented by the field
			$classname	= 'plgFlexicontent_fields'.($iscore ? 'core' : $field_type);
			$classmethods	= get_class_methods($classname);

			// SEARCH/FILTER related properties
			$supportsearch    = $iscore ? in_array($field_type, $fi->core_search)     : in_array('onIndexSearch', $classmethods);
			$supportfilter    = $iscore ? in_array($field_type, $fi->core_filters)    : in_array('onDisplayFilter', $classmethods);
			$supportadvsearch = $iscore ? in_array($field_type, $fi->core_advsearch)  : in_array('onIndexAdvSearch', $classmethods);
			$supportadvfilter = $iscore ? in_array($field_type, $fi->core_advfilters) : in_array('onAdvSearchDisplayFilter', $classmethods);

			// ITEM FORM related properties
			$supportuntranslatable = !$iscore || in_array($field_type, array('maintext', 'tags', 'categories'));
			$supportvalueseditable = !$iscore || $field_type=='maintext';
			$supportformhidden     = !$iscore || $field_type=='maintext';
			$supportedithelp       = !$iscore || $field_type=='maintext';
		}

		// New fields without field type or field type not found / not installed
		else
		{
			// SEARCH/FILTER related properties
			$supportsearch    = false;
			$supportfilter    = false;
			$supportadvsearch = false;
			$supportadvfilter = false;

			// ITEM FORM related properties
			$supportuntranslatable = !$iscore;
			$supportvalueseditable = !$iscore;
			$supportformhidden     = !$iscore;
			$supportedithelp       = !$iscore;
		}

		// This property is usable only when Translation Groups are enabled
		$supportuntranslatable = $supportuntranslatable && flexicontent_db::useAssociations();

		$support_ft[$field_type] = new stdClass();
		$support_ft[$field_type]->supportsearch = $supportsearch;
		$support_ft[$field_type]->supportfilter = $supportfilter;
		$support_ft[$field_type]->supportadvsearch = $supportadvsearch;
		$support_ft[$field_type]->supportadvfilter = $supportadvfilter;
		$support_ft[$field_type]->supportuntranslatable = $supportuntranslatable;
		$support_ft[$field_type]->supportvalueseditable = $supportvalueseditable;
		$support_ft[$field_type]->supportformhidden = $supportformhidden;
		$support_ft[$field_type]->supportedithelp = $supportedithelp;

		return !$spname ? $support_ft[$field_type] : $support_ft[$field_type]->{$spname};
	}





	// *****************************************************************************
	// Common methods for - populating - the BASIC and ADVANCED search INDEX records
	// *****************************************************************************

	// Common method to create (insert) advanced search index DB records for various fields,
	// this can be called by fields or copied inside the field to allow better customization
	static function onIndexAdvSearch(&$field, &$values, &$item, $required_props=array(), $search_props=array(), $props_spacer=' ', $filter_func='strip_tags')
	{
		FlexicontentFields::createIndexRecords($field, $values, $item, $required_props, $search_props, $props_spacer, $filter_func, $for_advsearch=1);
	}


	// Common method to create basic text search index for various fields (added as the property field->search),
	// this can be called by fields or copied inside the field to allow better customization
	static function onIndexSearch(&$field, &$values, &$item, $required_props=array(), $search_props=array(), $props_spacer=' ', $filter_func='strip_tags')
	{
		FlexicontentFields::createIndexRecords($field, $values, $item, $required_props, $search_props, $props_spacer, $filter_func, $for_advsearch=0);
	}


	// Get a pdf parser for parsing the text of CSV files to be added to the search index
	static function getCSVParser()
	{
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$index_csv_files = $cparams->get('index_csv_files', 0);
		$pdfparser_path = 'helpers';

		static $parser = null;
		if ($parser !== null) return $parser;
		$parser = false;

		if (!$index_csv_files || !$pdfparser_path) return $parser;

		// Create parser
		require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'csv.php');
		$parser = new flexicontent_csv();

		return $parser;
	}


	// Get a pdf parser for parsing the text of PDF files to be added to the search index
	static function getPDFParser()
	{
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$index_pdf_files = $cparams->get('index_pdf_files', 0);

		static $parser = null;

		if (!$index_pdf_files || $parser !== null)
		{
			return $parser;
		}

		$parser = false;

		/**
		 * Smalot\PdfParser (no longer used replaced with smaller alternative)
		 */
		/*
		$pdfparser_path = $cparams->get('pdfparser_path', 'components/com_flexicontent/librairies/pdfparser');
		$pdfparser_path = \Joomla\Filesystem\Path::clean($pdfparser_path);

		if (!$pdfparser_path)
		{
			return $parser;
		}

		if (! is_dir($pdfparser_path) || ! is_readable($pdfparser_path))
		{
			// Try relative to Joomla path
			$_pdfparser_path = \Joomla\Filesystem\Path::clean(JPATH_SITE.DS.$pdfparser_path);
			if (! is_dir($_pdfparser_path) || ! is_readable($_pdfparser_path))
			{
				\Joomla\CMS\Factory::getApplication()->enqueueMessage('PDF parser path does not seem to be exist and to be readable: '. $pdfparser_path .' please correct path');
				return $parser;
			}
			$pdfparser_path = $_pdfparser_path;
		}

		$vendor_path = \Joomla\Filesystem\Path::clean($pdfparser_path.DS.'vendor');
		if (! is_dir($vendor_path) || ! is_readable($vendor_path))
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage('PDF parser path does not seem to have installed dependent libraries in vendor subfolder: '. $vendor_path .' please run composer');
			return $parser;
		}

		// Create parser
		require_once(\Joomla\Filesystem\Path::clean($vendor_path.DS.'autoload.php'));
		require_once(\Joomla\Filesystem\Path::clean($pdfparser_path.DS.'src'.DS.'Smalot'.DS.'PdfParser'.DS.'Parser.php'));
		$parser = new \Smalot\PdfParser\Parser();

		return $parser;
		*/

		// Create parser
		require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'helpers'.DS.'pdf.php');
		$parser = new flexicontent_pdf();

		return $parser;
	}


	// Get a language specific handler for parsing the text to be added to the search index
	// e.g. doing word segmentation for a language that does not space-separate the words
	static function getLangHandler($language, $hasHandlerOnly = false)
	{
		// Currently we have dictionary only for Thai
		$language = $language === '*'
			? flexicontent_html::getSiteDefaultLang()
			: $language;

		if ($language != 'th-TH') return false;

		/**
		 * We will always try to split languages if handler exists, meaning that we will
		 * use "filter_word_like_any" only for languages that do not have dictionary splitting
		 */
		/*if ((int) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('filter_word_like_any', 0) !== 0)
		{
			return false;
		}*/

		$segmenter_path = JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'librairies'.DS.'THSplitLib'.DS.'segment.php';

		if (!file_exists($segmenter_path))
		{
			return false;
		}

		// Terminate here, if only checking that language splitter handler exists
		if ($hasHandlerOnly)
		{
			return true;
		}

		require_once ($segmenter_path);

		// Apply caching to dictionary parsing regardless of cache setting ...
		$handlercache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_flexicontent_lang_handlers']);  // Get Joomla Cache of '... lang_handlers' Caching Group
		$handlercache->setCaching(1);         // Force cache ON
		$handlercache->setLifeTime(24*3600);  // Set expire time (hard-code this to 1 day), since it is costly
		$dictionary = $handlercache->get(
			array('Segment', 'loadDictionary'),
			array()
		);
		Segment::setDictionary($dictionary);
		$handler = new Segment();

		return $handler;
	}


	// Common method to create basic/advanced search index for various fields
	static function createIndexRecords(&$field, &$values, &$item, $required_props=array(), $search_props=array(), $props_spacer=' ', $filter_func='strip_tags', $for_advsearch=0)
	{
		$fi = FlexicontentFields::getPropertySupport($field->field_type, $field->iscore);
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// * Per language handlers e.g. word segmenter objects (add spaces between words for language without spaces)
		static $lang_handlers = array();
		static $pdf_parser = null;
		static $csv_parser = null;
		static $search_prefix = null;
		static $indexed_pdfs = array();
		static $pdf_count = 0;
		static $csv_count = 0;

		// Get search prefix
		if ($search_prefix === null)
		{
			$search_prefix = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' )->get('add_search_prefix') ? 'vvv' : '';   // SEARCH WORD Prefix
		}

		// Get PDF parser for indexing PDF files
		if ($pdf_parser === null && !empty($field->field_isfile))
		{
			$pdf_parser = FlexicontentFields::getPDFParser();
		}

		// Get CSV parser for indexing CSV / Excel (TODO) files
		if ($csv_parser === null && !empty($field->field_isfile))
		{
			$csv_parser = FlexicontentFields::getCSVParser();
		}


		if (!$for_advsearch)
		{
			// Check if field type supports text search, this will also skip fields wrongly marked as text searchable
			if (!$fi->supportsearch || !$field->issearch)
			{
				$field->search = array();
				return;
			}
		}

		else
		{
			$field->ai_query_vals = array();

			// Check if field type supports advanced search text searchable or filterable, this will also skip fields wrongly marked
			if ( !($fi->supportadvsearch && $field->isadvsearch) && !($fi->supportadvfilter && $field->isadvfilter) )
			{
				return;
			}
		}

		/**
		 * A null indicates that we do not have posted data, instead indexer is running
		 * and we should retrieve values from the DB executing an SQL query
		 * BUT because we have customizations (for CORE fields),
		 * - like adding metakey to description field
		 * - like adding metakey to cats and tags field (also using falang values)
		 * we must always call method searchIndex_getFieldValues()
		 */
		if ($values === null || $field->iscore)
		{
			$items_values = FlexicontentFields::searchIndex_getFieldValues($field, $item, $for_advsearch);
		}
		else
		{
			$items_values = !is_array($values) ? array($values) : $values;
			$items_values = array($field->item_id => $items_values);
		}

		// Make sure posted data is an array
		$unserialize = isset($field->unserialize)
			? $field->unserialize
			: (count($required_props) || count($search_props));

		// Create the new search data
		foreach($items_values as $itemid => $item_values)
		{
			// Get item language: (a) multi-item indexing via the search indexer or (b) single item indexing via the item save task (e.g. item form)
			$language = isset($field->items_data) ? $field->items_data[$itemid]->language : $item->language;
			if ( !isset($lang_handlers[$language]) )
			{
				$lang_handlers[$language] = FlexicontentFields::getLangHandler($language);
			}
			$lang_handler = $lang_handlers[$language];

			if ( !empty($field->isindexed) && !$field->iscore )
			{
				// Get Elements of the field these will be cached if they do not depend on the item ...
				$field->item_id = $itemid;   // in case it needs to be loaded to replace item properties in a SQL query
				$item_pros = false;

				// We are creating search index, we need to force language to language of current item
				$iLang = $item ? $item->language : $field->items_data[$field->item_id]->language;
				$iLang = $iLang === '*' ? flexicontent_html::getSiteDefaultLang() : $iLang;

				$elements = FlexicontentFields::indexedField_getElements($field, $item, $field->extra_props, $item_pros, false, false, $iLang);
				// Map index field vlaues to their real properties
				$item_values = FlexicontentFields::indexedField_getValues($field, $elements, $item_values, $prepost_prop='');
			}

			$searchindex = array();
			foreach($item_values as $vi => $v)
			{
				// Make sure multi-property data are unserialized
				if ($unserialize && !is_array($v))
				{
					$array = flexicontent_db::unserialize_array($v, $force_array=false, $force_value=false);
					if ( $array!==false )
					{
						$v = $array;
					}
				}

				// Check value is not empty
				if ( !is_array($v) && !(is_string($v) && strlen($v)) ) continue;

				// If has field 'required/search' properties, then check field is multi-property (value is array)
				if ( !is_array($v) && (count($required_props) || count($search_props)) ) continue;

				// Skip multi-property fields if search properties are not specified
				if ( is_array($v) && !count($search_props) ) continue;

				// Check required properties were specified
				$required_exists = true;
				foreach ($required_props as $cp)
				{
					if ( !(isset($v[$cp]) && strlen($v[$cp])) ) $required_exists = false;
				}
				if (!$required_exists) continue;

				// Create search value
				$search_value = array();
				foreach ($search_props as $sp)
				{
					if ( isset($v[$sp]) && strlen($v[$sp]) ) $search_value[] = $v[$sp];
				}

				// Support for indexing text in PDF files
				$err_msg = '';
				$pdf_indexing_aborted = false;
				if ( $pdf_parser && !empty($field->field_isfile) && strtolower(flexicontent_upload::getExt($v['filename'])) == 'pdf' )
				{
					$abspath = \Joomla\Filesystem\Path::clean( ($v['secure'] ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH) .DS. $v['filename'] );  //echo $abspath . "<br/>";  					//echo "<pre>"; print_r($v); echo "</pre>";
					if ( isset($indexed_pdfs[$abspath]) )
					{
						if (strlen($indexed_pdfs[$abspath])) $search_value[] = $indexed_pdfs[$abspath];
					}
					else
					{
						try {
							//\Joomla\CMS\Factory::getApplication()->enqueueMessage(($for_advsearch ? 'Parsing (ADV Index)' : 'Parsing (BASIC Index)') . ': ' . $abspath, 'message');
							$pdf_count++;
							if ($pdf_count % 5 == 0)  gc_collect_cycles();   // Call garbage collector every nnn PDF file parsings
							$pdf_data = @ $pdf_parser->parseFile($abspath);
							$search_value[] = $indexed_pdfs[$abspath] = @ $pdf_data->getText();
						}
						catch (Exception $e) {
							$pdf_indexing_aborted = true;
							$indexed_pdfs[$abspath] = '';
							$err_msg = '';
							if (\Joomla\CMS\Factory::getApplication()->isClient('administrator') && ($last_error = error_get_last()))
							{
								$err_msg .= implode(' ', error_get_last()) . ' <br/> ';
								if (function_exists('error_clear_last')) error_clear_last();
							}
							$err_msg .= $e->getMessage();
						}
					}
				}

				if ($pdf_indexing_aborted)
				{
					\Joomla\CMS\Factory::getApplication()->enqueueMessage('<b>' . $v['filename'] . '</b> : ' . \Joomla\CMS\Language\Text::_('FLEXI_PATH_PDF_PARSING_NOT_SUPPORTED_BY_SEARCH_INDEXING'), 'notice');
				}
				if ($err_msg && JDEBUG)
				{
					\Joomla\CMS\Factory::getApplication()->enqueueMessage($err_msg, 'warning');
				}

				// Support for indexing text in CSV / Excel files
				$err_msg = '';
				$csv_indexing_aborted = false;
				if ( $csv_parser && !empty($field->field_isfile) && strtolower(flexicontent_upload::getExt($v['filename'])) == 'csv' )
				{
					$abspath = \Joomla\Filesystem\Path::clean( ($v['secure'] ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH) .DS. $v['filename'] );  //echo $abspath . "<br/>";  					//echo "<pre>"; print_r($v); echo "</pre>";
					if ( isset($indexed_csvs[$abspath]) )
					{
						if (strlen($indexed_csvs[$abspath])) $search_value[] = $indexed_csvs[$abspath];
					}
					else
					{
						try {
							//\Joomla\CMS\Factory::getApplication()->enqueueMessage(($for_advsearch ? 'Parsing (ADV Index)' : 'Parsing (BASIC Index)') . ': ' . $abspath, 'message');
							$csv_count++;
							if ($csv_count % 5 == 0)  gc_collect_cycles();   // Call garbage collector every nnn CSV file parsings
							$csv_data = @ $csv_parser->parseFile($abspath);
							$search_value[] = $indexed_csvs[$abspath] = @ $csv_data->getText();
						}
						catch (Exception $e) {
							$csv_indexing_aborted = true;
							$indexed_csvs[$abspath] = '';
							$err_msg = '';
							if (\Joomla\CMS\Factory::getApplication()->isClient('administrator') && ($last_error = error_get_last()))
							{
								$err_msg .= implode(' ', error_get_last()) . ' <br/> ';
								if (function_exists('error_clear_last')) error_clear_last();
							}
							$err_msg .= $e->getMessage();
						}
					}
				}
				if ($csv_indexing_aborted)
				{
					\Joomla\CMS\Factory::getApplication()->enqueueMessage('<b>' . $v['filename'] . '</b> : ' . \Joomla\CMS\Language\Text::_('FLEXI_PATH_CSV_PARSING_NOT_SUPPORTED_BY_SEARCH_INDEXING'), 'notice');
				}
				if ($err_msg && JDEBUG)
				{
					\Joomla\CMS\Factory::getApplication()->enqueueMessage($err_msg, 'warning');
				}

				if (count($search_props) && !count($search_value)) continue;  // all search properties were empty, skip this value
				$searchindex[$vi] = (count($search_props))  ?  implode($props_spacer, $search_value)  :  $v;

				// Do a custom stripping of tags on the text
				if ($filter_func == 'strip_tags')
				{
					$searchindex[$vi] = flexicontent_html::striptagsandcut( $searchindex[$vi] );
				}
				else
				{
					$searchindex[$vi] = $filter_func ? $filter_func($searchindex[$vi]) : $searchindex[$vi];
				}
			}

			// if (!empty($pdf_data)) { echo "<pre>"; print_r($searchindex); exit; }
			// if (!empty($csv_data)) { echo "<pre>"; print_r($searchindex); exit; }


			// * Use word segmenter (if it was created) to add spaces between words
			if ($lang_handler)
			{
				foreach($searchindex as $i => $_searchindex)
				{
					$searchindex[$i] = implode(' ', $lang_handler->get_segment_array($clear_previous = true, $_searchindex));
				}
			}

			/**
			 * Note for basic index, the search prefix will be added by the indexer of the controller
			 */
			if ( !$for_advsearch )
			{
				// Ensure search is an array before assigning
				if (!isset($field->search) || !is_array($field->search)) {
					$field->search = array();
				}
				
				// Do not add (yet) search prefix to the words, it will be added by controller
				$field->search[$itemid] = implode(' | ', $searchindex);
			}

			/**
			 * Note for advanced index, we will add the search prefix here because we are creating SQL clauses
			 */
			else
			{
				$n = 0;
				foreach ($searchindex as $vi => $search_text)
				{
					// Add search prefix to the words
					if ($search_prefix)
					{
						$search_text = preg_replace('/(\b[^\s,\.]+\b)/u', $search_prefix.'$0', $search_text);
					}

					// Add new search value into the DB
					$query_val = "( "
						.$field->id. "," .$itemid. "," .($n++). "," .$db->Quote($search_text). "," .$db->Quote($vi).
					")";
					$field->ai_query_vals[] = $query_val;
				}
			}
		}

		//if ($field->id==NN) echo $field->name . ": " . print_r($values, true) . "<br/>";
		//if ($field->id==NN) if ( !empty($searchindex) ) echo implode(' | ', $searchindex) ."<br/><br/>";
	}


	// Method to retrieve field values to be used for creating search indexes
	static function searchIndex_getFieldValues(&$field, &$item, $for_advsearch=0)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$_s = $for_advsearch ? '_s' : '';

		static $nullDate = null;
		static $valCols = array();
		static $txtCols = array();
		static $state_names = null;
		if (!$state_names) $state_names = array(
			1=>\Joomla\CMS\Language\Text::_('FLEXI_PUBLISHED'), -5=>\Joomla\CMS\Language\Text::_('FLEXI_IN_PROGRESS'), 0=>\Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISHED'), -3=>\Joomla\CMS\Language\Text::_('FLEXI_PENDING'),
			-4=>\Joomla\CMS\Language\Text::_('FLEXI_TO_WRITE'), 2=>\Joomla\CMS\Language\Text::_('FLEXI_ARCHIVED'), -2=>\Joomla\CMS\Language\Text::_('FLEXI_TRASHED')
		);

		// Create DB query to retrieve field values
		$values = null;
		switch ($field->field_type)
		{
		case 'title':
			$query  = 'SELECT i.title AS value, i.id AS itemid'
				.' FROM #__content AS i'
				.' WHERE i.id IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		case 'maintext':
			$query  = 'SELECT CONCAT_WS(\' \', i.introtext, i.fulltext, i.metakey) AS value, i.id AS itemid'
				.' FROM #__content AS i'
				.' WHERE i.id IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		case 'categories':
			$query  = 'SELECT c.id AS value_id, rel.itemid AS itemid, '
				. (FLEXI_FALANG
					? 'CONCAT_WS(\' \',
						CASE WHEN (fat.value IS NOT NULL) THEN fat.value ELSE c.title END, 
						CASE WHEN (fak.value IS NOT NULL) THEN fak.value ELSE c.metakey END,
						CASE WHEN (im.language = \'*\') THEN (
							SELECT GROUP_CONCAT(fax.value SEPARATOR \' \') FROM #__falang_content AS fax
							WHERE fax.reference_table = \'categories\' AND fax.reference_field IN (\'title\', \'metakey\') AND fax.reference_id = c.id
						) END
					)'
					: 'CONCAT_WS(\' \', c.title, c.metakey)'
				) . ' AS value '
				.' FROM #__categories AS c'
				.' JOIN #__flexicontent_cats_item_relations AS rel ON c.id=rel.catid'
				. (!FLEXI_FALANG ? '' :
					' LEFT JOIN #__content AS im ON im.id = rel.itemid ' .
					' LEFT JOIN #__languages AS la ON la.lang_code = im.language ' .
					' LEFT JOIN #__falang_content AS fat ON fat.reference_table = "categories" ' .
						' AND fat.reference_field = "title" AND fat.reference_id = c.id AND fat.language_id = la.lang_id' .
					' LEFT JOIN #__falang_content AS fak ON fak.reference_table = "categories" ' .
						' AND fak.reference_field = "metakey" AND fak.reference_id = c.id AND fak.language_id = la.lang_id'
				)
				.' WHERE c.id<>0 AND rel.itemid IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		case 'tags':
			$query  = 'SELECT t.id AS value_id, rel.itemid AS itemid, '
				. (FLEXI_FALANG
					? 'CONCAT_WS(\' \',
						CASE WHEN (fat.value IS NOT NULL) THEN fat.value ELSE t.name END, 
						CASE WHEN (fak.value IS NOT NULL) THEN fak.value ELSE jt.metakey END,
						CASE WHEN (im.language = \'*\') THEN (
							SELECT GROUP_CONCAT(fax.value SEPARATOR \' \') FROM #__falang_content AS fax
							WHERE fax.reference_table = \'tags\' AND fax.reference_field IN (\'title\', \'metakey\') AND fax.reference_id = t.jtag_id
						) END
					)'
					: 'CONCAT_WS(\' \', t.name, jt.metakey)'
				) . ' AS value '
				.' FROM #__flexicontent_tags AS t'
				.' JOIN #__flexicontent_tags_item_relations AS rel ON t.id=rel.tid'
				.' LEFT JOIN #__tags AS jt ON t.jtag_id = jt.id'
				. (!FLEXI_FALANG ? '' :
					' LEFT JOIN #__content AS im ON im.id = rel.itemid ' .
					' LEFT JOIN #__languages AS la ON la.lang_code = im.language ' .
					' LEFT JOIN #__falang_content AS fat ON fat.reference_table = "tags" ' .
						' AND fat.reference_field = "title" AND fat.reference_id = t.jtag_id AND fat.language_id = la.lang_id' .
					' LEFT JOIN #__falang_content AS fak ON fak.reference_table = "tags" ' .
						' AND fak.reference_field = "metakey" AND fak.reference_id = t.jtag_id AND fak.language_id = la.lang_id'
				)
				.' WHERE t.id<>0 AND rel.itemid IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		case 'type':
			$textcol = ', t.name AS value';
			$query 	= ' SELECT t.id AS value_id '.$textcol.', ext.item_id AS itemid'
				. ' FROM #__flexicontent_types AS t'
				.' JOIN #__flexicontent_items_ext AS ext ON t.id=ext.type_id '
				.' WHERE t.id<>0 AND ext.item_id IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		case 'state':
			$textcol = ', CASE i.state';
			foreach($state_names as $_id => $_name)  $textcol .= ' WHEN '.$_id.' THEN '.$db->Quote($_name);
			$textcol .= ' ELSE '.$db->Quote("unknown").' END AS value';
			$query 	= ' SELECT i.state AS value_id '.$textcol.', i.id AS itemid'
				.' FROM #__content AS i'
				.' WHERE i.id IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		case 'created': case 'modified':
			if ($nullDate===null) $nullDate	= $db->getNullDate();

			if (!isset($valCols[$field->field_type]))
			{
				$display_filter_as = (int) $field->parameters->get('display_filter_as'.$_s, 0);
				$date_filter_group = $field->parameters->get('date_filter_group'.$_s, 'month');
				$filter_as_age = $field->parameters->get('filter_as_age'.$_s, 0);

				if ($date_filter_group === 'year')
				{
					$date_valformat  = '%Y';
					$filter_age_type = 'YEAR';
				}
				elseif ($date_filter_group === 'month')
				{
					$date_valformat  = '%Y-%m';
					$filter_age_type = 'MONTH';
				}
				else
				{
					$date_valformat  = '%Y-%m-%d';
					$filter_age_type = 'DAY';
				}

				if (in_array($display_filter_as, array(1, 3)))
				{
					$date_valformat  = '%Y-%m-%d';
					$filter_age_type = 'DAY';
				}

				// Display date 'label' can be different than the (aggregated) date value
				$date_filter_label_format = $field->parameters->get('date_filter_label_format'.$_s, '');
				$date_txtformat = $date_filter_label_format ? $date_filter_label_format : $date_valformat;  // If empty then same as value

				if (!$filter_as_age)
				{
					$valCols[$field->field_type] = sprintf(' DATE_FORMAT(i.%s, "%s") ', $field->field_type, $date_valformat);
					$txtCols[$field->field_type] = sprintf(' DATE_FORMAT(i.%s, "%s") ', $field->field_type, $date_txtformat);
				}
				else
				{
					// Store the day, not the age of today: the search view calculates the age, see indexedDateAgeColumn()
					$valCols[$field->field_type] = sprintf(' DATE_FORMAT(i.%s, "%%Y-%%m-%%d") ', $field->field_type);
					$txtCols[$field->field_type] = $valCols[$field->field_type];
				}
			}

			$valuecol = $valCols[$field->field_type];
			$textcol  = $txtCols[$field->field_type];

			$query 	= 'SELECT '.$valuecol.' AS value_id, '.$textcol.' AS value, i.id AS itemid'
				.' FROM #__content AS i'
				.' WHERE i.'.$field->name.'<>'.$db->Quote($nullDate).' AND i.id IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		case 'createdby': case 'modifiedby':
			$textcol = ', u.name AS value';
			$query 	= ' SELECT u.id AS value_id '.$textcol.', i.id AS itemid'
				. ' FROM #__users AS u'
				.' JOIN #__content AS i ON i.'.$field->name.' = u.id'
				.' WHERE u.id<>0 AND i.id IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')';
			break;

		default:
			if ($field->iscore) $values=array(); //die('Field Type: '.$field->field_type.' does not support FLEXIcontent Advanced Search Indexing');
			$valuesselect = @$field->field_valuesselect ? $field->field_valuesselect : ' fi.value AS value ';
			$valuesjoin   = @$field->field_valuesjoin   ? $field->field_valuesjoin : '';
			$valueswhere  = @$field->field_valueswhere  ? $field->field_valueswhere  : ' AND fi.field_id ='.$field->id;

			$item_id_col = @$field->field_item_id_col ? $field->field_item_id_col : ' fi.item_id ';
			$groupby     = @$field->field_groupby ? $field->field_groupby .', '.$item_id_col : ' GROUP BY fi.value, '.$item_id_col;

			$valuesfrom = !empty($field->field_valuesfrom)
				? $field->field_valuesfrom
				:	' FROM #__flexicontent_fields_item_relations as fi ' .
					' JOIN #__content as i ON i.id=fi.item_id ';

			$query = 'SELECT '.$valuesselect.', '.$item_id_col.' AS itemid'
				. $valuesfrom
				. $valuesjoin
				.' WHERE 1 '
				. $valueswhere
				.' AND '.$item_id_col.' IN ('.(@$field->query_itemids ? implode(',', $field->query_itemids) : $field->item_id) .')'
				. $groupby;
			break;
		}

		//if ($field->id==NN) echo $query;
		//if ($field->id==NN) exit;

		// Execute query if not already done to load a single value column with no value id
		$_raw = !empty($field->field_rawvalues);
		if ($values === null)
		{
			$db->setQuery($query);
			$_values = $db->loadObjectList();
			$values = array();
			if ($_values) foreach($_values as $v)
			{
				if (isset($v->value_id))
					$values[$v->itemid][$v->value_id] = $_raw ? (array) $v : (isset($v->value) ? $v->value : $v->value_id);
				else
					$values[$v->itemid][] = $_raw ? (array) $v : $v->value;
			}
		}

		return $values;
	}





	// ********************************************************************************************
	// Methods for - MATCHING - Field Filters of FC views, (thus limiting the current ITEM LISTING)
	// ********************************************************************************************

	// Private Method to create a generic matching of filter
	static function createFilterValueMatchSQL(&$filter, &$value, $is_full_text=0, $is_search=0, $colname='')
	{
		static $search_prefix = null;
		if ($search_prefix === null) $search_prefix = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' )->get('add_search_prefix') ? 'vvv' : '';   // SEARCH WORD Prefix
		$_search_prefix = $colname=='fs.search_index' ? $search_prefix : '';

		//echo 'filter_id: ' . $filter->id . '<br>';
		//echo '<pre>'; print_r($value); echo '</pre>';

		// ***
		// *** Filter out zero-length values
		// ***

		// *** Force array
		if (!is_array($value))
		{
			$value = array($value);
		}

		$_value = array();

		foreach ($value as $i => $v)
		{
			if (is_array($v))
			{
				// Indirect fitering ... for filtering on values of fields of related items
				if (!is_integer($i))
				{
					$_value[$i] = $v;
				}
				elseif ($i < 0)
				{
					$_value = $v;
				}
				break;
			}
			else
			{
				$v = trim($v);

				if (strlen($v))
				{
					$_value[$i] = $v;
				}
			}
		}
		$value = $_value;

		// No values were given
		if (!count($value))
		{
			return '';
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$display_filter_as = (int) $filter->parameters->get( $is_search ? 'display_filter_as_s' : 'display_filter_as', 0 );
		$filter_compare_type = (int) $filter->parameters->get( 'filter_compare_type', 0 );

		$isDate = in_array($filter->field_type, array('date','created','modified')) || $filter->parameters->get('isdate',0);
		$isRange = in_array( $display_filter_as, array(2,3,8) );
		$isTextInput = $display_filter_as==1 || $display_filter_as==3;
		$quoted = false;

		if (!isset($value[0]) && (isset($value[1]) || isset($value[1])))
		{
			$display_filter_as = $isRange ? $display_filter_as : 2;
			$isRange = true;
		}

		$require_all_values = $filter->parameters->get( 'filter_values_require_all', 0 );
		$require_all_in_SQL = is_array($value) && count($value) > 1 && !$isRange   // prevent require_all for known ranges
			? $require_all_values
			: 0;
		//echo "createFilterValueMatchSQL : filter name: ".$filter->name." Filter Type: ".$display_filter_as." Values: "; print_r($value); echo "<br>";


		// ***
		// *** Extra preparation date filter range, to support date offsets
		// ***

		if ($isDate && !isset($value[0]))
		{
			if (
				(isset($value[1]) && strpos(trim($value[1]), 'now') === 0) ||
				(isset($value[2]) && strpos(trim($value[2]), 'now') === 0)
			) {
				require_once (JPATH_SITE.DS.'modules'.DS.'mod_flexicontent'.DS.'classes'.DS.'datetime.php');
				$v = array();

				if (!empty($value[1]))
				{
					$value[1] = preg_replace('/now\s*/', '', $value[1]);
					$shift = array(
						0 => preg_replace("/[^-+0-9\s]/", "", $value[1]),
						1 => preg_replace("/[0-9-+\s]/", "", $value[1])
					);
					$value[1] = date_time::shift_dates('', $shift[0], $shift[1]);
				}

				if (!empty($value[2]))
				{
					$value[2] = preg_replace('/now\s*/', '', $value[2]);
					$shift = array(
						0 => preg_replace("/[^-+0-9\s]/", "", $value[2]),
						1 => preg_replace("/[0-9-+\s]/", "", $value[2])
					);
					$value[2] = date_time::shift_dates('', $shift[0], $shift[1]);
				}

				// Update filter value to calculated value
				\Joomla\CMS\Factory::getApplication()->getInput()->set('filter_'.$filter->id, $value);
			}
		}


		// ***
		// *** Extra preparation date / text search inputs with custom value formats
		// ***

		if (isset($filter->filter_valueformat))
		{
			$value_suffix = '';

			if ($isDate)
			{
				$date_filter_group = $filter->parameters->get('date_filter_group', 'month');
				$filter_as_age     = $filter->parameters->get('filter_as_age', 0);

				if (!$filter_as_age && !in_array($display_filter_as, array(1, 3)))
				{
					switch($date_filter_group)
					{
						case 'year':
							$value_suffix = '-1-1';
							break;
						case 'month':
							$value_suffix = '-1';
							break;
					}
				}
			}

			foreach ($value as $i => $val)
			{
				$typecasted_val = !$filter_compare_type
					? $db->Quote($value[$i] . $value_suffix)
					: ($filter_compare_type === 1 ? intval($value[$i]) : floatval($value[$i]));

				$value[$i] = str_replace('__filtervalue__', $typecasted_val, $filter->filter_valueformat);
			}

			$quoted = true;
		}


		// ***
		// *** Create the VALUEs WHERE clause
		// ***

		$valueswhere = '';
		if ($isRange)
		{
			// RANGE cases: 2, 3, 8
			if ( empty($quoted) )
			{
				foreach ($value as $i => $v)
				{
					$value[$i] = !$filter_compare_type
						? $db->Quote( preg_replace('/(\b[^\s,\.]+\b)/u', $_search_prefix.'$0', $v) )
						: ($filter_compare_type==1 ? intval($v) : floatval($v));
				}
			}
			$reverse_values = $filter->parameters->get( 'reverse_filter_order', 0) && $display_filter_as == 8;
			$value1 = $reverse_values ? @$value[2] : @$value[1];
			$value2 = $reverse_values ? @$value[1] : @$value[2];
			$value_empty = !strlen(@$value[1] ?? '')  && strlen(@$value[2] ?? '')  ? ' OR _v_="" OR _v_ IS NULL' : '';
			if ( strlen($value1 ?? '') ) $valueswhere .= ' AND (_v_ >=' . $value1 . ')';
			if ( strlen($value2 ?? '') ) $valueswhere .= ' AND (_v_ <=' . $value2 . $value_empty . ')';
		}

		// non-text, aka EXACT value cases: 0, 4, 5, 6, 7, * -OR- isDate
		elseif ($display_filter_as !== 1 || $isDate)
		{
			$value_clauses = array();

			if (!$require_all_in_SQL)
			{
				foreach ($value as $val)
				{
					if (!is_array($val))
					{
						$value_clauses[] = $quoted
							? '_v_=' . $val
							: '_v_=' . $db->Quote( preg_replace('/(\b[^\s,\.]+\b)/u', $_search_prefix.'$0', $val) );
					}
					else
					{
						foreach ($val as $vv)
						{
							$value_clauses[] = $quoted
								? '_v_=' . $vv
								: '_v_=' . $db->Quote( preg_replace('/(\b[^\s,\.]+\b)/u', $_search_prefix.'$0', $vv) );
						}
					}
				}

				if ($value_clauses)
				{
					$valueswhere .= ' AND ('.implode(' OR ', $value_clauses).') ';
				}
			}
			else
			{
				foreach ($value as $val)
				{
					if (!is_array($val))
					{
						$value_clauses[] = $quoted
							? $val
							: $db->Quote( preg_replace('/(\b[^\s,\.]+\b)/u', $_search_prefix.'$0', $val) );
					}
					else
					{
						foreach ($val as $vv)
						{
							$value_clauses[] = $quoted
								? $vv
								: $db->Quote( preg_replace('/(\b[^\s,\.]+\b)/u', $_search_prefix.'$0', $vv) );
						}
					}
				}

				if ($value_clauses)
				{
					$valueswhere = ' AND _v_ IN ('. implode(',', $value_clauses) .')';
				}
			}
		}

		// SINGLE TEXT select value cases
		else
		{
			if (!empty($filter->filter_valueexact))
			{
				$valueswhere .= ' AND _v_=' . $db->Quote( preg_replace('/(\b[^\s,\.]+\b)/u', $_search_prefix.'$0', $value[0]) );
			}
			else
			{
				// DO NOT put % in front of the value since this will force a full table scan instead of indexed column scan
				$_value_like = preg_replace('/(\b[^\s,\.]+\b)/u', $_search_prefix.'$0'.($is_full_text ? '*' : '%'), $value[0]);
				if (empty($quoted))
				{
					$_value_like = $db->Quote($_value_like);
				}
				$valueswhere .= $is_full_text
					? ' AND  MATCH (_v_) AGAINST ('.$_value_like.' IN BOOLEAN MODE)'
					: ' AND _v_ LIKE ' . $_value_like;
			}
		}

		//echo $valueswhere . "<br>";
		return $valueswhere;
	}


	// Method to get the active filter result for Content Lists Views (an SQL where clause part OR an array of item ids, matching field filter)
	static function getFiltered( &$filter, $value, $return_sql=true )
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// Check if field type supports advanced search
		$support = FlexicontentFields::getPropertySupport($filter->field_type, $filter->iscore);
		if ( ! $support->supportfilter )  return null;

		$display_filter_as = $filter->parameters->get( 'display_filter_as', 0 );
		$is_full_text = !empty($filter->is_full_text) ? $filter->is_full_text : $display_filter_as == 1;

		$valueswhere = !empty($filter->filter_valuewhere)
			? $filter->filter_valuewhere
			: FlexicontentFields::createFilterValueMatchSQL($filter, $value, $is_full_text, $is_search=0);

		if (!$valueswhere)
		{
			return;
		}

		$idname = !empty($filter->filter_valuesjoin)
			? 'c.id'
			: 'rel.item_id';
		$colname = !empty($filter->filter_colname)
			? $filter->filter_colname
			: 'value';

		// A field value column has no FULLTEXT index. Only MyISAM can run a boolean MATCH without one (it reads every row),
		// InnoDB answers with SQL error 1191. So on other engines match the words of a text search filter with LIKE
		if (strpos($valueswhere, ' MATCH (_v_) ') !== false && substr($colname, -12) !== 'search_index'
			&& flexicontent_db::getTableEngine('flexicontent_fields_item_relations') !== 'myisam'
		)
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$like_clauses = array();

			foreach (preg_split('/[\s,\.]+/u', (string) reset($value), -1, PREG_SPLIT_NO_EMPTY) as $word)
			{
				$like_clauses[] = '_v_ LIKE ' . $db->Quote('%' . $db->escape($word, true) . '%', false);
			}

			$valueswhere = $like_clauses ? ' AND (' . implode(' OR ', $like_clauses) . ')' : ' AND 0 = 1';
		}

		$valueswhere = str_replace('_v_', $colname, $valueswhere);

		$valuesfrom = !empty($filter->filter_valuesfrom)
			? $filter->filter_valuesfrom
			: null;
		$valuesjoin  = !empty($filter->filter_valuesjoin)
			? $filter->filter_valuesjoin
			: null;

		// Decide to require all values

		$isRange = in_array( $display_filter_as, array(2,3,8) );
		$require_all_values = $filter->parameters->get( 'filter_values_require_all', 0 );
		$require_all_in_SQL = is_array($value) && count($value) > 1 && !$isRange   // prevent require_all for known ranges
			? $require_all_values
			: 0;

		$query = 'SELECT '.($require_all_in_SQL ? $idname : 'DISTINCT ' . $idname);

		// We have a special values join, by default, select from the content table
		if ($valuesjoin)
		{
			$query .= ($valuesfrom ?: ' FROM #__content c')
				. $valuesjoin
				. ' WHERE 1'
				. $valueswhere ;
		}

		// No special values join, by default, select from the values table
		else
		{
			$query .= ($valuesfrom ?: ' FROM #__flexicontent_fields_item_relations as rel')
				. ' WHERE rel.field_id=' . $filter->id
				. $valueswhere ;
		}

		// TEST FILTER VALUE MATCH SQL
		//echo $filter->label . '<pre>' . $query . '</pre>';

		if ($require_all_in_SQL)
		{
			/*
			 * Faceted filter calculation when all values required
			 * Use HAVING COUNT(DISTINCT column of the values), only if require all is enabled
			 * this because the query is slower
			 */
			$query .= ''
				. ' GROUP BY ' . $idname . ' HAVING COUNT(DISTINCT ' . $colname . ') >= ' . count($value)
				. ' ORDER BY NULL';  // THIS should remove filesort in MySQL, and improve performance issue of REQUIRE ALL
		}

		//$query .= ' GROUP BY id';   // BAD PERFORMANCE ?

		if ( !$return_sql )
		{
			//echo "<br>GET FILTERED Items (helper func) -- [".$filter->name."] using in-query ids :<br>". $query."<br>\n";
			$db->setQuery($query);
			$filtered = $db->loadColumn();
			return $filtered;
		}

		else if ($return_sql===2)
		{
			static $iids_tblname  = array();

			$tbl_id = $filter->id . (isset($filter->filt_prop_name) ? '_' . $filter->filt_prop_name : '');

			if (!isset($iids_tblname[$tbl_id]))
			{
				$iids_tblname[$tbl_id] = 'fc_filter_iids_' . $tbl_id;
			}

			$tmp_tbl = $iids_tblname[$tbl_id];

			try {
				// Use sub-query on temporary table
				$db->setQuery('CREATE TEMPORARY TABLE IF NOT EXISTS '.$tmp_tbl.' (id INT, KEY(`id`))');
				$db->execute();
				$db->setQuery('TRUNCATE TABLE '.$tmp_tbl);
				$db->execute();
				$db->setQuery('INSERT INTO '.$tmp_tbl.' '.$query);
				//echo $query; exit;
				$db->execute();
				$_query = $query;
				$query = 'SELECT id FROM '.$tmp_tbl;   //echo "<br/><br/>GET FILTERED Items (helper func) -- [".$filter->name."] using temporary table: ".$query." for :".$_query ." <br/><br/>";
				/*$db->setQuery($query);
				$data = $db->loadObjectList();
				echo "<pre>";
				print_r($data);
				exit;*/
			}
			catch (Exception $e) {
				// Ignore table creation error
				//echo 'SQL QUERY ERROR:<br/>'.nl2br($e->getMessage());
				//echo "<br/><br/>GET FILTERED Items (helper func) -- [".$filter->name."] using subquery: ".$query." <br/><br/>";
			}
		}
		else
		{
			//echo "<br/><br/>GET FILTERED Items (helper func) -- [".$filter->name."] using subquery: ".$query." <br/><br/>";
		}
		return ' AND i.id IN ('. $query .')';
	}


	// Method to get the active filter result Search View (an SQL where clause part OR an array of item ids, matching field filter)
	static function getFilteredSearch( &$filter, $value, $return_sql=true )
	{
		$app = \Joomla\CMS\Factory::getApplication();
		$db  = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// Check if field type supports advanced search
		$support = FlexicontentFields::getPropertySupport($filter->field_type, $filter->iscore);
		if ( ! $support->supportadvsearch && ! $support->supportadvfilter )  return null;

		// Decide to require all values
		$display_filter_as = $filter->parameters->get( 'display_filter_as_s', 0 );

		$isDate = in_array($filter->field_type, array('date','created','modified')) || $filter->parameters->get('isdate',0);
		$isRange = in_array( $display_filter_as, array(2,3,8) );
		$isTextInput = $display_filter_as==1 || $display_filter_as==3;

		$require_all_values = $filter->parameters->get( 'filter_values_require_all', 0 );
		$require_all_in_SQL = is_array($value) && count($value) > 1 && !$isRange   // prevent require_all for known ranges
			? $require_all_values
			: 0;

		$colname = (!empty($filter->isindexed) && !$isTextInput) || $isDate
			? 'fs.value_id'
			: 'fs.search_index';

		// A date filter shown as age: the index holds the day, the age is calculated now
		$colname = self::indexedDateAgeColumn($filter, 'fs') ?: $colname;

		// The date pickers post the day in the label format of the filter: turn it into the day that the index holds
		if (!isset($filter->filter_valueformat) && ($calendar_format = self::searchCalendarValueFormat($filter)))
		{
			$filter->filter_valueformat = $calendar_format;
		}

		// Create where clause for matching the filter's values
		$valueswhere = FlexicontentFields::createFilterValueMatchSQL($filter, $value, $is_full_text=1, $is_search=1, $colname);
		if ( !$valueswhere )  return;
		$valueswhere = str_replace('_v_', $colname, $valueswhere);

		$field_tbl = 'flexicontent_advsearch_index_field_'.$filter->id;
		$query = 'SHOW TABLES LIKE "' . $app->get('dbprefix') . $field_tbl . '"';
		$db->setQuery($query);
		$tbl_exists = (bool) count($db->loadObjectList());
		$field_tbl = $tbl_exists ? $field_tbl : 'flexicontent_advsearch_index';

		// Get ALL items that have such values for the given field
		$query = 'SELECT '.($require_all_in_SQL ? 'fs.item_id' : 'DISTINCT fs.item_id')
			.' FROM #__'.$field_tbl.' AS fs'
			.' WHERE fs.field_id=' . $filter->id
			. $valueswhere ;
		if ($require_all_in_SQL)
		{
			/*
			 * Faceted filter calculation when all values required
			 * Use HAVING COUNT(DISTINCT column of the values), only if require all is enabled
			 * this because the query is slower
			 */
			$query .= ''
				. ' GROUP BY fs.item_id ' . ' HAVING COUNT(DISTINCT ' . $colname . ') >= ' . count($value)
				. ' ORDER BY NULL';  // THIS should remove filesort in MySQL, and improve performance issue of REQUIRE ALL
		}
		//echo 'Filter ['. $filter->label .']: '. $query."<br/><br/>\n";

		if ( !$return_sql ) {
			//echo "<br>GET FILTERED Items (helper func) -- [".$filter->name."] using in-query ids : ". $query."<br>\n";
			$db->setQuery($query);
			$filtered = $db->loadColumn();
			return $filtered;
		}
		else if ($return_sql===2)
		{
			static $iids_tblname  = array();

			$tbl_id = $filter->id . (isset($filter->filt_prop_name) ? '_' . $filter->filt_prop_name : '');

			if (!isset($iids_tblname[$tbl_id]))
			{
				$iids_tblname[$tbl_id] = 'fc_filter_iids_' . $tbl_id;
			}

			$tmp_tbl = $iids_tblname[$tbl_id];

			try {
				// Use sub-query on temporary table
				$db->setQuery('CREATE TEMPORARY TABLE IF NOT EXISTS '.$tmp_tbl.' (id INT, KEY(`id`))');
				$db->execute();
				$db->setQuery('TRUNCATE TABLE '.$tmp_tbl);
				$db->execute();
				$db->setQuery('INSERT INTO '.$tmp_tbl.' '.$query);
				//echo $query; exit;
				$db->execute();
				$_query = $query;
				$query = 'SELECT id FROM '.$tmp_tbl;   //echo "<br/><br/>GET FILTERED Items (helper func) -- [".$filter->name."] using temporary table: ".$query." for :".$_query ." <br/><br/>";
				/*$db->setQuery($query);
				$data = $db->loadObjectList();
				echo "<pre>";
				print_r($data);
				exit;*/
			}
			catch (Exception $e) {
				// Ignore table creation error
				//echo 'SQL QUERY ERROR:<br/>'.nl2br($e->getMessage());
				//echo "<br/><br/>GET FILTERED Items (helper func) -- [".$filter->name."] using subquery: ".$query." <br/><br/>";
			}
		} else {
			//echo "<br/><br/>GET FILTERED Items (helper func) -- [".$filter->name."] using subquery: ".$query." <br/><br/>";
		}
		return ' AND i.id IN ('. $query .')';
	}



	// **********************************************
	// Methods for creating Field Filters of FC views
	// **********************************************

	/**
	 * Cached page counts must stop at the next UTC publication change. Resolve
	 * one conservative deadline per request, only on a count cache miss.
	 */
	private static function filterPublicationDeadline()
	{
		static $until = null;
		if ($until !== null) return $until;

		$start = time();
		try
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
			// Start is inclusive. The last second of publish_down is still visible.
			$sql = 'SELECT LEAST('
				. 'COALESCE(MIN(CASE WHEN publish_up > UTC_TIMESTAMP() THEN TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), publish_up) END), 2147483647),'
				. 'COALESCE(MIN(CASE WHEN publish_down >= UTC_TIMESTAMP() THEN TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), publish_down) + 1 END), 2147483647)'
				. ') FROM #__flexicontent_items_tmp';
			$seconds = $db->setQuery($sql)->loadResult();
			// Round down for clocks on separate hosts. Normal Joomla expiry still applies.
			if (is_numeric($seconds)) return $until = $start + max(0, (int) $seconds - 1);
		}
		catch (\Exception $e)
		{
			// Do not reuse a result with an unknown deadline.
		}
		return $until = 0;
	}


	private static function cachedCategoryCounts($cache, $args)
	{
		// Keep the complete original callback arguments in the key, including
		// the view's permissions. Separate timed entries from legacy results.
		$id = md5(serialize(array('fc_timed_filter_v1', $args)));
		$fresh = false;
		$generate = static function () use ($args, &$fresh) {
			$fresh = true;
			$deadline = self::filterPublicationDeadline();
			return array($deadline, self::createFilterValues(...$args));
		};
		$now = time();
		for ($attempt = 0; $attempt < 2; $attempt++)
		{
			$entry = $cache->get($generate, array(), $id);
			if (isset($entry[0]) && ($fresh || $entry[0] > $now)) return $entry[1];

			try
			{
				$cache->remove($id);
			}
			catch (\Exception $e)
			{
				break;
			}
		}

		// A cache backend can decline eviction. Never return the expired count.
		return self::createFilterValues(...$args);
	}


	// Method to create a category (content list) or search filter
	static function createFilter(&$filter, $value='', $formName='adminForm', $indexed_elements=false, $search_prop='')
	{
		static $faceted_overlimit_msg = null;

		$app = \Joomla\CMS\Factory::getApplication();
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');  // createFilter maybe called in backend too ...
		$print_logging_info = $cparams->get('print_logging_info');

		$option = $app->getInput()->get('option', '', 'cmd');
		$view   = $app->getInput()->get('view', '', 'cmd');

		$isFC = $option === 'com_flexicontent';
		$isCategoryView = $isFC && $view === 'category';
		$isSearchView   = $isFC && $view === 'search';

		if ( $print_logging_info )
		{
			global $fc_run_times;
			$start_microtime = microtime(true);
		}

		// Apply caching to filters regardless of cache setting ...
		if (FLEXI_CACHE)
		{
			$itemcache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_flexicontent_filters']);  // Get Joomla Cache of '...items' Caching Group
			$itemcache->setCaching(1); 		              // Force cache ON
			$itemcache->setLifeTime(FLEXI_CACHE_TIME);
		}

		$isDate = in_array($filter->field_type, array('date','created','modified')) || $filter->parameters->get('isdate',0);
		$_s = $isSearchView ? '_s' : '';

		// Some parameter shortcuts
		$label_filter = $filter->parameters->get( 'display_label_filter'.$_s, 0 ) ;   // How to show filter label
		$faceted_filter = $filter->parameters->get( 'faceted_filter'.$_s, 2);
		$display_filter_as = $filter->parameters->get( 'display_filter_as'.$_s, 0 );  // Filter Type of Display

		$isSlider = $display_filter_as == 7 || $display_filter_as == 8;
		$slider_display_config = $filter->parameters->get( 'slider_display_config'.$_s, 1 );  // Slider found values: 1 or custom values/labels: 2

		// Make sure the current filtering values match the field filter configuration to single or multi-value
		if (in_array($display_filter_as, array(2,3,5,6,8)))
		{
			if (!is_array($value)) $value = strlen($value) ? array($value) : array();
		}
		else
		{
			if (is_array($value)) $value = isset($value[0]) ? $value[0] : null;
		}

		$isRange = in_array( $display_filter_as, array(2,3,8) );
		$require_all_values = $filter->parameters->get( 'filter_values_require_all', 0 );
		$require_all_in_SQL = is_array($value) && count($value) > 1 && !$isRange   // prevent require_all for known ranges
			? $require_all_values
			: 0;

		$show_matching_items = $filter->parameters->get( 'show_matching_items'.$_s, 1 );
		$show_matches = $isRange || !$faceted_filter ?  0  :  $show_matching_items;
		$hide_disabled_values = $filter->parameters->get( 'hide_disabled_values'.$_s, 0 );
		$get_filter_vals = in_array($display_filter_as, array(0,2,4,5,6)) || ($isSlider && $slider_display_config==1);

		$pretext_filter  = $filter->parameters->get( 'pretext_filter'.$_s, '' );
		$posttext_filter = $filter->parameters->get( 'posttext_filter'.$_s, '' );
		$opentag_filter  = $filter->parameters->get( 'opentag_filter'.$_s, '' );
		$closetag_filter = $filter->parameters->get( 'closetag_filter'.$_s, '' );

		$filter_ffname = 'filter_'.$filter->id . (isset($filter->filt_prop_name) ? '[' . $filter->filt_prop_name . ']': '');
		$filter_ffid   = $formName . '_' . $filter->id . (isset($filter->filt_prop_name) ? '_' . $filter->filt_prop_name: '') . '_val';

		// Escape values for output, moved to HTML code, because it causes problem with value matching (==)
		//if (!is_array($value)) $value = htmlspecialchars($value, ENT_COMPAT, 'UTF-8');
		//else foreach ($value as $i => $v) $value[$i] = htmlspecialchars($value[$i], ENT_COMPAT, 'UTF-8');

		// Alter search property name (indexed fields only), remove underscore _ at start & end of it
		if ($indexed_elements && $search_prop)
		{
			preg_match("/^_([a-zA-Z_0-9]+)_$/", $search_prop, $prop_matches);
			$search_prop = @ $prop_matches[1];
		}

		// Get filtering values, this can be cached if not filtering according to current category filters
		if ($get_filter_vals)
		{
			$view_join = '';
			$view_join_n_text = '';
			$view_where = '';
			$filters_where = array();
			$alpha_where = '';
			$text_search = '';
			$view_total = 0;

			// ***
			// *** Limiting of displayed filter values according to current category filtering, but show all field values if filter is active
			// ***

			// Category view, use parameter to decide if limitting filter values
			if ( $isCategoryView )
			{
				global $fc_catview;

				if ($faceted_filter)
				{
					$view_join = @ $fc_catview['join_clauses'];
					$view_join_n_text = @ $fc_catview['join_clauses_with_text'];
					$view_where = @ $fc_catview['where_conf_only'];
					$filters_where = @ $fc_catview['filters_where'];
					$alpha_where = $fc_catview['alpha_where'] ?? '';   // The chosen letter of the alphabetical index
					$text_search = $fc_catview['search'];
					$view_total = isset($fc_catview['view_total']) ? $fc_catview['view_total'] : 0;
				}
			}

			// Search view, use parameter to decide if limitting filter values
			else if ( $isSearchView )
			{
				global $fc_searchview;

				if (empty($fc_searchview))
				{
					return array();  // search view plugin disabled ?
				}

				if ($faceted_filter)
				{
					$view_join = $fc_searchview['join_clauses'];
					$view_join_n_text = $fc_searchview['join_clauses_with_text'];
					$view_where = $fc_searchview['where_conf_only'];
					$filters_where = $fc_searchview['filters_where'];
					$text_search = $fc_searchview['search'];
					$view_total = isset($fc_searchview['view_total']) ? $fc_searchview['view_total'] : 0;
				}
			}

			$createFilterValues = !$isSearchView ? 'createFilterValues' : 'createFilterValuesSearch';

			// Decide if filter display depends on language too
			$lang_code = $isDate && !empty($filter->date_txtformat)? \Joomla\CMS\Factory::getApplication()->getLanguage()->getTag() : null;

			// This is hack for filter core properties to be filterable in search view without being added to the adv search index
			if ($filter->field_type == 'coreprops' &&  $view=='search')
			{
				$createFilterValues = 'createFilterValues';
			}

			// Get filter values considering PAGE configuration (regardless of ACTIVE filters)
			if (isset($filter->filter_options))
			{
				$results_page = $filter->filter_options;
			}
			elseif (FLEXI_CACHE && !$isSearchView && is_string($view_where) && stripos($view_where, 'publish_') !== false)
			{
				$results_page = self::cachedCategoryCounts($itemcache,
					array($filter, $view_join, $view_where, array(), $indexed_elements, $search_prop, $lang_code)
				);
			}
			// Not the ages of a date filter of the search view: they change at midnight, a cached list would disagree with the results
			elseif (FLEXI_CACHE && !($isSearchView && self::indexedDateAgeColumn($filter, 'ai')))
			{
				$results_page = $itemcache->get(
					array('FlexicontentFields', $createFilterValues),
					array($filter, $view_join, $view_where, array(), $indexed_elements, $search_prop, $lang_code)
				);
			}
			elseif (!$isSearchView)
			{
				$results_page = FlexicontentFields::createFilterValues($filter, $view_join, $view_where, array(), $indexed_elements, $search_prop, $lang_code);
			}
			else
			{
				$results_page = FlexicontentFields::createFilterValuesSearch($filter, $view_join, $view_where, array(), $indexed_elements, $search_prop, $lang_code);
			}

			// Get filter values considering ACTIVE filters, but only if there is at least ONE filter active
			$faceted_max_item_limit = 10000;
			if ( $faceted_filter==2 )
			{
				if (isset($filter->filter_options))
				{
					$faceted_filter = 0;
					$results_active = $filter->filter_options;
				}

				elseif ($view_total <= $faceted_max_item_limit)
				{
					/**
					 * DO NOT cache at this point the filter combinations are endless,
					 * so they will produce big amounts of cached data, that will be rarely used ...
					 * but if only a single filter is active we can get the cached result of it ...
					 * because its own filter_where is not used for the filter itself
					 */
					if (!$text_search && !$alpha_where && (count($filters_where)==0 || (count($filters_where)==1 && isset($filters_where[$filter->id] )&& !$require_all_values)))
					{
						$results_active = $results_page;
					}
					elseif (!$isSearchView)
					{
						$results_active = FlexicontentFields::createFilterValues($filter, $view_join_n_text, $view_where . $alpha_where, $filters_where, $indexed_elements, $search_prop, $lang_code);
					}
					else
					{
						$results_active = FlexicontentFields::createFilterValuesSearch($filter, $view_join_n_text, $view_where, $filters_where, $indexed_elements, $search_prop, $lang_code);
					}
				}

				elseif ($faceted_overlimit_msg === null)
				{
					// Set a notice message about not counting item per filter values and instead showing item TOTAL of current category / view
					$faceted_overlimit_msg = 1;
					$filter_messages = array();
					$filter_messages[] = \Joomla\CMS\Language\Text::sprintf('FLEXI_FACETED_ITEM_LIST_OVER_LIMIT', $faceted_max_item_limit, $view_total);
					$app->setUserState('filter_messages', $filter_messages);
				}
			}

			// Decide which results to show those based: (a) on active filters or (b) on page configuration
			// This depends if hiding disabled values (for FACETED: 2) AND if active filters exist
			$use_active_vals = $hide_disabled_values && isset($results_active);
			$results_shown = $use_active_vals ? $results_active : $results_page;
			$update_found = !$use_active_vals && isset($results_active);

			// Set usage counters
			$add_usage_counters = $faceted_filter==2 && $show_matches;
			$results = array();
			foreach ($results_shown as $i => $result)
			{
				$results[$i] = $result;

				// FACETED: 0,1 or NOT showing usage
				// Set usage to non-zero value e.g. -1 ... which maybe used (e.g. disabling values) but not be displayed
				if (!$show_matches || $faceted_filter<2)
					$results[$i]->found = -1;

				// FACETED: 2 and SHOWING PAGE VALUES (not hiding values or no active filters),
				// Set usage of filter values that was calculated according to active filters
				// 1. this overrides value usage calculated for page's configuration (faceted: 1)
				// 2. we set zero if value was not found
				else if ($update_found)
					$results[$i]->found = isset($results_active[$i]->found) ? (int) $results_active[$i]->found : null;

				// FACETED: 1 or hiding unavailable values ... leave value unchanged (if it has been calculated)
				else ;

				// Prepend prefix to value's label
				if ($pretext_filter)
				{
					$results[$i]->text = $pretext_filter . ' ' . $results[$i]->text;
				}

				// Append suffix to value's label
				if ($posttext_filter)
				{
					$results[$i]->text = $results[$i]->text . ' ' . $posttext_filter;
				}

				// Append value usage to value's label
				if ($add_usage_counters && $results[$i]->found)
				{
					$results[$i]->text .= ' ('.$results[$i]->found.')';  // THESE for indexed fields should have been cloned, so it is ok to modify
				}
			}
		}

		else
		{
			$add_usage_counters = false;
			$faceted_filter = 0; // clear faceted filter flag
		}

		$displayData = array(
			'filter' => & $filter,
			'filter_ffid' => $filter_ffid,
			'filter_ffname' => $filter_ffname,
			'results' => & $results,
			'value' => $value,
			'require_all_values' => $require_all_values,
			'isSearchView' => $isSearchView,
		);

		static $template;

		if ($template === null)
		{
			// Get frontend ('site') Joomla template name
			$template = flexicontent_html::getSiteTemplate();
		}

		$layouts_path_1 = JPATH_ROOT . '/templates/' . $template . '/html/layouts/com_flexicontent/items_list_filters';
		$layouts_path_2 = JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'layouts';

		// *** Do not create any HTML just return empty string to indicate a filter that should be skipped
		if ($hide_disabled_values && empty($results))
		{
			$filter->html = '';
		}

		/**
		 * Create the form field(s) used for filtering, note output is captured into filter->html, but we do 'echo \Joomla\CMS\Layout\LayoutHelper::render()' for debugging
		 * Place override at: /templates/TEMPLATENAME/html/layouts/com_flexicontent/items_list_filters/
		 */
		else
		{
			$filter->html = '';

			switch ($display_filter_as)
			{
				// 0: Select (single value selectable), 2: Dual select (value range), 6: Multi Select (multiple values selectable)
				case 0: case 2: case 6:
					$layout_name = 'select_selectmul';
					break;

				// (TODO: autocomplete) ... 1: Text input, 3: Dual text input (value range), both of these can be JS date calendars, 7: Slider, 8: Slider range
				case 1: case 3: case 7: case 8:
					$layout_name = 'txtsearch_date_slider';
					break;

				case 4: case 5:  // 4: radio (single value selectable), 5: checkbox (multiple values selectable)
					$layout_name = 'radio_checkbox';
					break;

				default:
					$layout_name = false;
					$filter->html = 'Case ' . $display_filter_as . ' not implemented';
					break;
			}

			echo \Joomla\CMS\Layout\LayoutHelper::render(
				'items_list_filters.'.$layout_name,
				$displayData,
				file_exists($layouts_path_1 . '/' . $layout_name . '.php') ? $layouts_path_1 : $layouts_path_2
			);
		}
		//$last_error = error_get_last();
		//echo '<pre>'; print_r($last_error); exit;

		// Prepend opening Text to filter's HTML
		if ($opentag_filter)
		{
			$filter->html = $opentag_filter . ' ' . $filter->html;
		}

		// Append closing Text to filter's HTML
		if ($closetag_filter)
		{
			$filter->html = $filter->html . ' ' . $closetag_filter;
		}

		if ($print_logging_info)
		{
			$current_filter_creation = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			$flt_active_count = isset($filters_where) ? count($filters_where) : 0;
			$faceted_str = array(0=>'non-FACETED ', 1=>'FACETED: current view &nbsp; (cacheable) ', 2=>'FACETED: current filters:'." (".$flt_active_count.' active) ');

			$fc_run_times['create_filter'][$filter->name] = $current_filter_creation + (!empty($fc_run_times['create_filter'][$filter->name]) ? $fc_run_times['create_filter'][$filter->name] : 0);

			if (isset($fc_run_times['_create_filter_init']))
			{
				$fc_run_times['create_filter'][$filter->name] -= $fc_run_times['_create_filter_init'];
				$fc_run_times['create_filter_init'] = $fc_run_times['_create_filter_init'] + (!empty($fc_run_times['create_filter_init']) ? $fc_run_times['create_filter_init'] : 0);
				unset($fc_run_times['_create_filter_init']);
			}

			$fc_run_times['create_filter_type'][$filter->name] = $faceted_str[$faceted_filter];
		}

		//$filter_display_typestr = array(0=>'Single Select', 1=>'Single Text', 2=>'Range Dual Select', 3=>'Range Dual Text', 4=>'Radio Buttons', 5=>'Checkbox Buttons');
		//echo "FIELD name: <b>". $filter->name ."</b> Field Type: <b>". $filter->field_type."</b> Filter Type: <b>". $filter_display_typestr[$display_filter_as] ."</b> (".$display_filter_as.") ".sprintf(" %.2f s",$current_filter_creation/1000000)." <br/>";
	}


	// Method to create a calendar form field according to a given configuation, e.g. called during Filter Creation of FC views
	static function createCalendarField($value, $date_allowtime, $fieldname, $elementid, $attribs=array(), $skip_on_invalid=false, $timezone=false, $date_format='%Y-%m-%d')
	{
		@list($date, $time) = preg_split('#\s+#', $value, $limit=2);
		$time = ($date_allowtime==2 && !$time) ? '00:00' : $time;

		try {
			// we check if date has no SYNTAX error (=being invalid) so use $gregorian = true,
			// to avoid it being change according to CALENDAR of current user
			// because user already entered the date in his/her calendar
			if ( !$value ) {
				$date = '';
			} else if (!$date_allowtime || !$time) {
				$date = \Joomla\CMS\HTML\HTMLHelper::_('date',  $date, 'Y-m-d', $timezone, $gregorian = true);
			} else {
				$date = \Joomla\CMS\HTML\HTMLHelper::_('date',  $value, 'Y-m-d H:i', $timezone, $gregorian = true);
			}
		} catch ( Exception $e ) {
			if ($skip_on_invalid) return '';
			else $date = '';
			// System messages are output as HTML
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_CLEARING_INVALID_CALENDAR_DATE', htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8')), 'warning');
		}

		// Create JS calendar
		$time_formats_map = array('0'=>'', '1'=>' %H:%M', '2'=>' 00:00');
		$date_time_format = $date_format . $time_formats_map[$date_allowtime];
		$attribs['showTime'] = $date_allowtime ? 1 : 0;
		return \Joomla\CMS\HTML\HTMLHelper::_('calendar', $date, $fieldname, $elementid, $date_time_format, $attribs);
	}


	// Method to create filter values for a field filter to be used in content lists views (category, etc)
	static function createFilterValues($filter, $view_join, $view_where, $filters_where, $indexed_elements, $search_prop, $lang_code)
	{
		$faceted_filter = $filter->parameters->get( 'faceted_filter', 2);
		$display_filter_as = $filter->parameters->get( 'display_filter_as', 0 );  // Filter Type of Display
		$isRange = in_array( $display_filter_as, array(2,3,8) );
		$lang_filter_values = $filter->parameters->get( 'lang_filter_values', 1);

		$format_output = (int) $filter->parameters->get('format_output', 0);
		if ($format_output > 0)  // 1: decimal, 2: integer
		{
			$decimal_digits_displayed = $format_output === 2 ? 0 : (int)$filter->parameters->get('decimal_digits_displayed', 2);
			$decimal_digits_sep    = $filter->parameters->get('decimal_digits_sep', '.');
			$decimal_thousands_sep = $filter->parameters->get('decimal_thousands_sep', ',');
			$output_prefix = \Joomla\CMS\Language\Text::_($filter->parameters->get('output_prefix', ''));
			$output_suffix = \Joomla\CMS\Language\Text::_($filter->parameters->get('output_suffix', ''));
		}
		else if ($format_output === -1)
		{
			$output_custom_func = $filter->parameters->get('output_custom_func', '');
			$format_output = !$output_custom_func ? 0 : $format_output;
		}

		$show_matching_items = $filter->parameters->get( 'show_matching_items', 1 );
		$show_matches = $isRange || !$faceted_filter ?  0  :  $show_matching_items;

		//echo "<b>FILTER NAME</b>: ". $filter->label ."<br/>\n";
		//echo "<b> &nbsp; view_join</b>: <br/>". $view_join ."<br/>\n";
		//echo "<b> &nbsp;view_where</b>: <br/>". $view_where ."<br/>\n";
		//echo "<b> &nbsp;filters_where</b>: <br/>". print_r($filters_where, true) ."<br/><br/>\n";
		//exit;

		if ($faceted_filter || !$indexed_elements)
		{
			$_results = FlexicontentFields::getFilterValues($filter, $view_join, $view_where, $filters_where, $lang_code, $indexed_elements);
			//if ($filter->id==NN) echo "<pre>". $filter->label.": ". print_r($_results, true) ."\n\n</pre>";
			//echo "<pre>". $filter->label.": ". print_r($_results, true) ."\n\n</pre>";
		}


		// Support of value-indexed fields
		if ($indexed_elements)
		{
			// non-FACETED filter
			if (!$faceted_filter)
			{
				// Clone 'indexed_elements' because they maybe modified
				$results = array();
				foreach ($indexed_elements as $i => $result)
				{
					if (isset($result->state) && $result->state < 1)
					{
						continue;
					}
					$results[$i] = clone($result);
				}
			}

			// FACETED filter
			else
			{
				// Limit indexed element according to DB results found
				$results = array_intersect_key($indexed_elements, $_results);
				//echo "<pre>". $filter->label.": ". print_r($results, true) ."\n\n</pre>";
				if ($faceted_filter==2 && $show_matches) foreach ($results as $i => $result)
				{
					if (isset($result->state) && $result->state < 1)
					{
						unset($results[$i]);
						continue;
					}
					$result->found = $_results[$i]->found;
					// Clone 'indexed_elements' because they maybe modified
					$results[$i] = clone($result);
				}
			}
		}

		// Support for multi-property fields
		else if ($search_prop)
		{
			// Check and unserialize values
			foreach ($_results as $i => $result)
			{
				$array = flexicontent_db::unserialize_array($result->value, $force_array=false, $force_value=false);
				if ( $array!==false )
				{
					$_results[$i] = $array;
				}
			}

			// Index values via the search property
			$results = array();
			foreach ($_results as $i => $result)
			{
				$_results[$i] = is_array($_results[$i])
					? (object) $_results[$i]
					: (object) array($search_prop=>$_results[$i]);
				if ( isset($_results[$i]->$search_prop) )
				{
					$results[ $_results[$i]->$search_prop ] = $_results[$i];
				}
			}
		}

		// non-indexable or single property field
		else
		{
			$results = & $_results;
		}

		if (empty($results)) $results = array();

		// Language filter values/labels (for indexed fields this is already done)
		if ( ($lang_filter_values || $format_output) && !$indexed_elements )
		{
			foreach ($results as $i => $result)
			{
				if ($format_output > 0)  // 1: decimal, 2: integer
				{
					$results[$i]->text = is_numeric($results[$i]->text)
						? number_format($results[$i]->text, $decimal_digits_displayed, $decimal_digits_sep, $decimal_thousands_sep)
						: NULL;
					$results[$i]->text = $results[$i]->text === NULL ? 0 : $results[$i]->text;
					$results[$i]->text = $output_prefix .$results[$i]->text. $output_suffix;
				}
				else if ($format_output === -1)
				{
					$value = & $results[$i]->text;
					$results[$i]->text = eval($output_custom_func);
				}

				if ($lang_filter_values)
				{
					$results[$i]->text = \Joomla\CMS\Language\Text::_($result->text);
				}
			}
			unset($value);
		}

		// Skip sorting for indexed elements, DB query or element entry is responsible
		// for ordering indexable fields, also skip if ordering is done by the filter
		if ( !$indexed_elements && empty($filter->filter_orderby) )
		{
			uksort($results, 'strnatcasecmp');
			if ($filter->parameters->get( 'reverse_filter_order', 0)) $results = array_reverse($results, true);
		}

		return $results;
	}


	// Method to create filter values for a field filter to be used in search view
	static function createFilterValuesSearch($filter, $view_join, $view_where, $filters_where, $indexed_elements, $search_prop, $lang_code)
	{
		$faceted_filter = $filter->parameters->get( 'faceted_filter_s', 2);
		$display_filter_as = $filter->parameters->get( 'display_filter_as_s', 0 );  // Filter Type of Display
		$isRange = in_array( $display_filter_as, array(2,3,8) );
		$lang_filter_values = $filter->parameters->get( 'lang_filter_values', 1);

		$format_output = (int) $filter->parameters->get('format_output', 0);
		if ($format_output > 0)  // 1: decimal, 2: integer
		{
			$decimal_digits_displayed = $format_output==2 ? 0 : (int)$filter->parameters->get('decimal_digits_displayed', 2);
			$decimal_digits_sep    = $filter->parameters->get('decimal_digits_sep', '.');
			$decimal_thousands_sep = $filter->parameters->get('decimal_thousands_sep', ',');
			$output_prefix = \Joomla\CMS\Language\Text::_($filter->parameters->get('output_prefix', ''));
			$output_suffix = \Joomla\CMS\Language\Text::_($filter->parameters->get('output_suffix', ''));
		}
		else if ($format_output === -1)
		{
			$output_custom_func = $filter->parameters->get('output_custom_func', '');
			$format_output = !$output_custom_func ? 0 : $format_output;
		}

		$show_matching_items = $filter->parameters->get( 'show_matching_items_s', 1 );
		$show_matches = $isRange || !$faceted_filter ?  0  :  $show_matching_items;

		$filter->filter_isindexed = (bool) $indexed_elements;
		$indexed_elements_given = is_array($indexed_elements) && $indexed_elements;

		if ($faceted_filter || !$indexed_elements_given)
		{
			$_results = FlexicontentFields::getFilterValuesSearch($filter, $view_join, $view_where, $filters_where, $lang_code);
			//echo "<pre>". $filter->label.": ". print_r($_results, true) ."\n\n</pre>";
		}

		// Support of value-indexed fields
		if ($indexed_elements_given)
		{
			if (!$faceted_filter)
			{
				// Clone 'indexed_elements' because they maybe modified
				$results = array();
				foreach ($indexed_elements as $i => $result)
				{
					$results[$i] = clone($result);
				}
			}

			// Limit indexed element according to DB results found
			else
			{
				$results = array_intersect_key($indexed_elements, $_results);
				//echo "<pre>". $filter->label.": ". print_r($indexed_elements, true) ."\n\n</pre>";
				if ($faceted_filter==2 && $show_matches) foreach ($results as $i => $result)
				{
					$result->found = $_results[$i]->found;
					// Clone 'indexed_elements' because they maybe modified
					$results[$i] = clone($result);
				}
			}
		}

		// Indexed elements not given
		else
		{
			$results = & $_results;
		}

		// Language filter values/labels (for indexed fields this is already done)
		if ( ($lang_filter_values || $format_output) && !$indexed_elements )
		{
			foreach ($results as $i => $result)
			{
				if ($format_output > 0)  // 1: decimal, 2: integer
				{
					$results[$i]->text = number_format((float)$results[$i]->text, $decimal_digits_displayed, $decimal_digits_sep, $decimal_thousands_sep);
					$results[$i]->text = $results[$i]->text === NULL ? 0 : $results[$i]->text;
					$results[$i]->text = $output_prefix .$results[$i]->text. $output_suffix;
				}
				else if ($format_output === -1)
				{
					$value = & $results[$i]->text;
					$results[$i]->text = eval($output_custom_func);
				}

				if ($lang_filter_values)
				{
					$results[$i]->text = \Joomla\CMS\Language\Text::_($result->text);
				}
			}
			unset($value);
		}

		// Skip sorting for indexed elements, DB query or element entry is responsible
		// for ordering indexable fields, also skip if ordering is done by the filter
		if ( !$indexed_elements && empty($filter->filter_orderby_adv) )
		{
			uksort($results, 'strnatcasecmp');
			if ($filter->parameters->get( 'reverse_filter_order', 0)) $results = array_reverse($results, true);
		}

		return $results;
	}


	// Retrieves all available filter values of the given field according to the given VIEW'S FILTERING (Content Lists)
	private static function primeFacetCounts($db, $scope, $tail, $fieldId, $active, &$rawRows, $indexed = null)
	{
		// Each active field may need a different "exclude myself" predicate.
		$eligible = array_diff_key(self::$facetCandidates, (array) $active);
		if (!isset($eligible[$fieldId])) return;

		$ids = array_keys($eligible);
		$codes = [];
		if (is_string($eligible[$fieldId]) && $eligible[$fieldId] !== '' && is_array($indexed) && count($indexed) <= 32)
		{
			// A short static option list lets the database count in field_id order,
			// avoiding a sort of the large text column. Use actual parsed option keys.
			// Every key is compared byte for byte, so any printable text is safe.
			$codes = array_map('strval', array_keys($indexed));
			foreach ($codes as $code)
			{
				if (!preg_match('/^[^\x00-\x1F\x7F]{1,64}$/Du', $code))
				{
					$codes = [];
					break;
				}
			}
			if ($codes) $ids = array_keys($eligible, $eligible[$fieldId], true);
		}

		// Bound each statement on forms with many fields, including the filter module.
		if (count($ids) > 16)
		{
			$offset = intdiv(array_search($fieldId, $ids), 10) * 10;
			$ids = array_slice($ids, $offset, 10);
		}
		// Only fields that share a usable option list are counted together. Any
		// other field keeps its own query: a query for several unlike fields could
		// name a value by another spelling than the field's own query does.
		if (!$codes || count($rawRows) + count($ids) > 32) return;

		static $attempted = [];
		$batch = hash('sha256', $scope . implode(',', $ids));
		if (isset($attempted[$batch]) || count($attempted) >= 16) return;
		$attempted[$batch] = true;

		$keys = [];
		foreach ($ids as $id)
		{
			$keys[$id] = hash('sha256', $scope . ' AND fi.field_id =' . $id . $tail);
		}
		self::countFacetOptions($db, $scope, $keys, $codes, $rawRows);
	}

	/**
	 * A long list of visible articles can consist of just a few consecutive
	 * runs. Derive those runs from the same temporary table as the IN query.
	 * Each gap changes id - dense_rank, even when a join repeated an ID.
	 */
	private static function compactFacetScope($db, $scope)
	{
		if (PHP_INT_SIZE < 8 || !preg_match('/ AND fi\.item_id IN\(SELECT id FROM (fc_view_iids_[0-9]+)\)\s*$/D', $scope, $m))
		{
			return $scope;
		}

		static $ranges = [];
		$table = $m[1];
		if (!isset($ranges[$table]))
		{
			$ranges[$table] = '';
			try
			{
				$sql = 'SELECT MIN(id) AS lo, MAX(id) AS hi FROM ('
					. 'SELECT id, id - CAST(DENSE_RANK() OVER (ORDER BY id) AS SIGNED) AS grp FROM ' . $table
					. ') AS ranked GROUP BY grp LIMIT 17';
				$rows = $db->setQuery($sql)->loadObjectList();
			}
			catch (\Exception $e)
			{
				return $scope;
			}

			// Never use a truncated set. Fragmented lists keep the original lookup.
			if (!$rows || count($rows) > 16) return $scope;
			$parts = [];
			foreach ($rows as $row)
			{
				$parts[] = 'fi.item_id BETWEEN ' . (int) $row->lo . ' AND ' . (int) $row->hi;
			}
			$ranges[$table] = ' AND (' . implode(' OR ', $parts) . ')';
		}

		return $ranges[$table] === '' ? $scope : substr($scope, 0, -strlen($m[0])) . $ranges[$table];
	}


	/**
	 * Read runs of visible IDs in the view query itself. Keep the model's complete
	 * WHERE clause, including exceptions for owners and ancestor access checks.
	 * An empty string requests the existing temporary-table path.
	 */
	private static function directFacetScope($db, $join, $where)
	{
		$types = ' JOIN #__flexicontent_types AS ty ON i.type_id = ty.id';
		$relations = ' JOIN #__flexicontent_cats_item_relations AS rel ON rel.itemid = i.id';
		$categories = ' JOIN #__categories AS c ON c.id = i.catid';
		if (PHP_INT_SIZE < 8 || $join !== $types . $relations . $categories
			|| !is_string($where) || !preg_match('/^ WHERE 1(?:\s+AND\b|$)/i', $where)
			|| preg_match('/[;#]|\b(?:GROUP|ORDER|LIMIT|HAVING|UNION|SELECT|OFFSET|WINDOW)\b/i', $where))
		{
			return '';
		}

		try
		{
			$hint = '';
			if (!preg_match('/\brel\b/i', $where))
			{
				// Whole-site filters require at least one assignment. A second
				// assignment must not multiply an article. Keep the inner joins
				// for category-specific filters that reference the assignment.
				$join = $types . $categories
					. ' AND EXISTS (SELECT 1 FROM #__flexicontent_cats_item_relations AS rel WHERE rel.itemid = i.id)';
				if (!preg_match('/\bi\s*\.\s*(?:created_by|id|featured)\b/i', $where)
					&& method_exists($db, 'isMariaDb') && !$db->isMariaDb()
					&& version_compare($db->getVersion(), '8.0.20', '>=') && strpos($db->getVersion(), '8.') === 0)
				{
					// In the broad MySQL 8 plan avoid a random lookup per item
					// in the type and category tables. Keep the membership index.
					$hint = '/*+ NO_JOIN_INDEX(ty) NO_JOIN_INDEX(c) NO_JOIN_INDEX(i) */ ';
				}
			}
			$sql = 'SELECT MIN(id) AS lo, MAX(id) AS hi FROM (SELECT ' . $hint
				. 'i.id, CAST(i.id AS SIGNED) - CAST(DENSE_RANK() OVER (ORDER BY i.id) AS SIGNED) AS grp'
				. ' FROM #__flexicontent_items_tmp AS i' . $join . $where
				. ') AS ranked GROUP BY grp LIMIT 17';
			$runs = $db->setQuery($sql)->loadObjectList();
		}
		catch (\Exception $e)
		{
			return '';
		}

		if (!is_array($runs) || count($runs) > 16) return '';
		if (!$runs) return ' AND 1=0';
		$parts = [];
		foreach ($runs as $row)
		{
			$parts[] = 'fi.item_id BETWEEN ' . (int) $row->lo . ' AND ' . (int) $row->hi;
		}
		return ' AND (' . implode(' OR ', $parts) . ')';
	}


	/** Only the optional, matching generated column and complete index are usable. */
	private static function hasFacetLookup($db)
	{
		static $ready = null;
		if ($ready !== null) return $ready;
		$ready = false;
		try
		{
			$table = '#__flexicontent_fields_item_relations';
			$columns = $db->setQuery("SHOW FULL COLUMNS FROM $table WHERE Field IN ('value','fc_filter_value')")
				->loadObjectList('Field');
			$lookup = $columns['fc_filter_value'] ?? null;
			if (!$lookup || $lookup->Comment !== 'fc_filter_value_v1'
				|| stripos($lookup->Extra, 'GENERATED') === false || stripos($lookup->Extra, 'INVISIBLE') === false
				|| strtolower($lookup->Type) !== 'varchar(64)'
				|| !$lookup->Collation || $lookup->Collation !== ($columns['value']->Collation ?? null))
			{
				return false;
			}

			$keys = $db->setQuery("SHOW INDEX FROM $table WHERE Key_name = 'fc_filter_lookup'")->loadObjectList();
			$parts = [];
			foreach ($keys as $key)
			{
				if ($key->Sub_part !== null || ($key->Visible ?? 'YES') !== 'YES' || ($key->Ignored ?? 'NO') !== 'NO')
				{
					return false;
				}
				$parts[(int) $key->Seq_in_index] = $key->Column_name;
			}
			ksort($parts);
			$ready = $parts === [1 => 'field_id', 2 => 'fc_filter_value', 3 => 'item_id'];
		}
		catch (\Exception $e)
		{
			// Metadata is optional. Continue with the ordinary count.
		}
		return $ready;
	}


	/** Read short codes in index order, preserving the exact visibility predicate. */
	private static function indexedFacetCounts($db, $where, $keys, $codes, &$rawRows)
	{
		$limit = count($keys) * count($codes) + 1;
		$sql = 'SELECT fi.field_id, fi.fc_filter_value AS code, COUNT(DISTINCT fi.item_id) AS found,'
			. ' MIN(CAST(fi.fc_filter_value AS BINARY)) AS lo, MAX(CAST(fi.fc_filter_value AS BINARY)) AS hi'
			. ' FROM #__flexicontent_fields_item_relations AS fi '
			. $where . ' AND fi.field_id IN (' . implode(',', array_keys($keys)) . ')'
			. ' GROUP BY fi.field_id, fi.fc_filter_value LIMIT ' . $limit;
		try
		{
			$rows = $db->setQuery($sql)->loadObjectList();
		}
		catch (\Exception $e)
		{
			return false;
		}
		if (!is_array($rows) || count($rows) >= $limit) return false;

		$counts = $skip = [];
		foreach ($rows as $row)
		{
			// NULL includes oversized values. Case and trailing-space collisions
			// need the original query to decide which value represents the group.
			if ($row->lo !== $row->hi || !in_array($row->code, $codes, true))
			{
				$skip[$row->field_id] = true;
				continue;
			}
			$counts[$row->field_id][$row->code] = $row->found;
		}

		foreach ($keys as $id => $key)
		{
			if (isset($skip[$id])) continue;
			$values = [];
			foreach ($codes as $code)
			{
				$count = $counts[$id][$code] ?? 0;
				if ($count) $values[$code] = (object) ['value' => $code, 'text' => $code, 'found' => $count];
			}
			$rawRows[$key] = $values;
		}
		return true;
	}


	/** Verify the optional tables and every invalidation rule once per request. */
	private static function facetBlockCollation($db)
	{
		static $collation = null;
		if ($collation !== null) return $collation;
		$collation = '';
		if (!method_exists($db, 'getPrefix')) return '';
		$prefix = $db->getPrefix();
		if (!preg_match('/^[a-zA-Z0-9_]+$/D', $prefix)) return '';

		$source = $db->quote($prefix . 'flexicontent_fields_item_relations');
		$blocks = $prefix . 'flexicontent_filter_blocks';
		$sql = "SELECT t.EVENT_MANIPULATION AS evt, t.ACTION_STATEMENT AS body, c.COLLATION_NAME AS collation_name"
			. " FROM information_schema.TRIGGERS t"
			. " JOIN information_schema.TABLES s ON s.TABLE_SCHEMA = DATABASE() AND s.TABLE_NAME = $source AND s.ENGINE = 'InnoDB'"
			. " JOIN information_schema.TABLES b ON b.TABLE_SCHEMA = DATABASE() AND b.TABLE_NAME = " . $db->quote($blocks)
			. " AND b.ENGINE = 'InnoDB' AND b.TABLE_COMMENT = 'fc_filter_blocks_v1'"
			. " JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = $source AND c.COLUMN_NAME = 'value'"
			. " WHERE t.TRIGGER_SCHEMA = DATABASE() AND t.EVENT_OBJECT_TABLE = $source AND t.ACTION_TIMING = 'AFTER'"
			. " AND t.TRIGGER_NAME IN ('{$prefix}fc_blocks_ai','{$prefix}fc_blocks_ad','{$prefix}fc_blocks_au')"
			. " AND NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS r"
			. " WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.TABLE_NAME = $source"
			. " AND (r.UPDATE_RULE IN ('CASCADE','SET NULL') OR r.DELETE_RULE IN ('CASCADE','SET NULL')))";
		$rows = $db->setQuery($sql)->loadObjectList('evt');
		$old = 'field_id = OLD.field_id AND block_id = (OLD.item_id - 1) DIV 1000';
		$new = str_replace('OLD.', 'NEW.', $old);
		foreach (['INSERT' => $new, 'DELETE' => $old, 'UPDATE' => "($old) OR ($new)"] as $evt => $condition)
		{
			$body = preg_replace('/\s+/', ' ', trim($rows[$evt]->body ?? ''));
			if ($body !== "DELETE FROM `{$blocks}` WHERE $condition") return '';
		}
		$name = $rows['INSERT']->collation_name;
		if (!preg_match('/^utf8(?:mb[34])?_[a-zA-Z0-9_]+$/D', $name)) return '';
		return $collation = $name;
	}


	/**
	 * Only complete runs of 1,000 visible IDs can use stored counts. Read partial
	 * and invalidated runs from the source in the same statement as the payloads.
	 * A change in coverage since the planning query discards the entire attempt.
	 */
	private static function blockFacetCounts($db, $where, $keys, $codes, &$rawRows)
	{
		if (!self::isFacetRangeScope($where)) return false;
		preg_match_all('/BETWEEN ([0-9]+) AND ([0-9]+)/', $where, $runs, PREG_SET_ORDER);
		$blocks = [];
		$total = 0;
		foreach ($runs as [, $lo, $hi])
		{
			if ($lo < 1 || $hi < $lo || $hi > 2147483647) return false;
			$total += $hi - $lo + 1;
			$first = intdiv($lo + 998, 1000);
			$end = intdiv($hi, 1000) - 1;
			if ($first <= $end) $blocks[] = "block_id BETWEEN $first AND $end";
		}
		if (!$blocks || $total < 2000 || $total * count($keys) > 8000000) return false;

		try
		{
			$collation = self::facetBlockCollation($db);
			if (!$collation) return false;
			// Two binary codes in separate blocks may compare equal under the field collation.
			$charset = explode('_', $collation)[0];
			$literals = [];
			foreach ($codes as $code) $literals[] = 'SELECT ' . $db->quote($code) . ' AS code';
			$check = "SELECT COUNT(DISTINCT CONVERT(code USING $charset) COLLATE $collation) AS n FROM ("
				. implode(' UNION ALL ', $literals) . ') AS options_list';
			if ((int) $db->setQuery($check)->loadResult() !== count($codes)) return false;

			$sql = ' FROM #__flexicontent_filter_blocks WHERE field_id IN (' . implode(',', array_keys($keys))
				. ') AND (' . implode(' OR ', $blocks) . ')';
			$plan = $db->setQuery('SELECT field_id, block_id' . $sql)->loadObjectList();
			if (!$plan || count($plan) * 1000 < $total * count($keys) * 0.75) return false;

			$covered = [];
			foreach ($plan as $row) $covered[$row->field_id][$row->block_id] = true;
			$live = [];
			foreach ($keys as $id => $key)
			{
				$gaps = [];
				foreach ($runs as [, $lo, $hi])
				{
					$start = (int) $lo;
					for ($i = intdiv($lo + 998, 1000); $i < intdiv((int) $hi, 1000); $i++)
					{
						if (empty($covered[$id][$i])) continue;
						if ($start <= $i * 1000) $gaps[] = 'fi.item_id BETWEEN ' . $start . ' AND ' . ($i * 1000);
						$start = ($i + 1) * 1000 + 1;
					}
					if ($start <= $hi) $gaps[] = "fi.item_id BETWEEN $start AND $hi";
				}
				if (count($gaps) > 32) return false;
				if ($gaps) $live[] = '(fi.field_id = ' . (int) $id . ' AND (' . implode(' OR ', $gaps) . '))';
			}

			$read = 'SELECT field_id, block_id, payload' . $sql;
			$limit = count($keys) * count($codes) + 1;
			if ($live)
			{
				$codeExpr = "CASE WHEN OCTET_LENGTH(fi.value) BETWEEN 1 AND 64 THEN HEX(fi.value) ELSE '' END";
				$read .= " UNION ALL (SELECT fi.field_id, -1, CONCAT(MIN($codeExpr), ':', COUNT(DISTINCT fi.item_id)) AS payload"
					. ' FROM #__flexicontent_fields_item_relations AS fi FORCE INDEX (PRIMARY) WHERE ' . implode(' OR ', $live)
					. " GROUP BY fi.field_id, $codeExpr LIMIT $limit)";
			}
			$rows = $db->setQuery($read)->loadObjectList();
			if (!$rows || count($rows) >= count($plan) + $limit) return false;
		}
		catch (\Exception $e)
		{
			return false;
		}

		$counts = [];
		$remaining = count($plan);
		$allowed = [];
		foreach ($codes as $code) $allowed[strtoupper(bin2hex($code))] = $code;
		foreach ($rows as $row)
		{
			$id = $row->field_id;
			if (!isset($keys[$id])) return false;
			if ($row->block_id != -1)
			{
				if (!isset($covered[$id][$row->block_id])) return false;
				unset($covered[$id][$row->block_id]);
				$remaining--;
			}
			$seen = [];
			foreach (explode(',', $row->payload) as $entry)
			{
				if (!preg_match('/^([0-9A-F]{2,128}):([1-9][0-9]{0,9})$/D', $entry, $m)) return false;
				if (!isset($allowed[$m[1]]) || isset($seen[$m[1]]) || ($row->block_id != -1 && $m[2] > 1000)) return false;
				$seen[$m[1]] = true;
				$code = $allowed[$m[1]];
				$counts[$id][$code] = ($counts[$id][$code] ?? 0) + (int) $m[2];
				if ($counts[$id][$code] > $total) return false;
			}
		}
		if ($remaining) return false;
		foreach ($keys as $id => $key)
		{
			$values = [];
			foreach ($codes as $code)
			{
				$n = $counts[$id][$code] ?? 0;
				if ($n) $values[$code] = (object) ['value' => $code, 'text' => $code, 'found' => is_int($plan[0]->field_id) ? $n : (string) $n];
			}
			$rawRows[$key] = $values;
		}
		return true;
	}


	private static function isFacetRangeScope($where)
	{
		$part = 'fi\.item_id BETWEEN [0-9]+ AND [0-9]+';
		return preg_match('/^WHERE 1\s+AND \((' . $part . ')(?: OR ' . $part . '){0,15}\)$/D', $where);
	}


	/** Count each item only once per option, even with repeated field values. */
	private static function countFacetOptions($db, $scope, $keys, $codes, &$rawRows)
	{
		$source = ' FROM #__flexicontent_fields_item_relations AS fi ';
		$from = strpos($scope, $source);
		if ($from === false) return;

		// Leave sparse lookups and active filter expressions to the existing plan.
		$compact = self::compactFacetScope($db, $scope);
		$where = trim(substr($compact, $from + strlen($source)));
		$bounded = self::isFacetRangeScope($where);
		// The optional stored counts and lookup index hold up to six short plain codes.
		$stored = count($codes) <= 6 && !preg_grep('/^[a-zA-Z0-9_-]{1,64}$/D', $codes, PREG_GREP_INVERT);
		if ($stored && $bounded && self::blockFacetCounts($db, $where, $keys, $codes, $rawRows))
		{
			return;
		}

		if ($stored && ($bounded || $where === 'WHERE 1') && self::hasFacetLookup($db)
			&& self::indexedFacetCounts($db, $where, $keys, $codes, $rawRows))
		{
			return;
		}

		$columns = [];
		$literals = [];
		foreach ($codes as $index => $code)
		{
			$literals[] = $literal = $db->quote($code);
			$columns[] = 'COUNT(DISTINCT IF(CAST(fi.value AS BINARY) = ' . $literal
				. ', fi.item_id, NULL)) AS n' . $index;
		}

		// Keys merged by the database collation require the original GROUP BY
		// value. Never cache a partial result for that field. Every accepted code
		// is at most 64 characters, so "kinds" counts whole values unless a longer
		// value exists. Such a value is not a code and is rejected with the others.
		$sql = 'SELECT fi.field_id, ' . implode(', ', $columns)
			. ', COUNT(DISTINCT LEFT(fi.value, 64)) AS kinds'
			. ', MAX(IF(CAST(fi.value AS BINARY) IN (' . implode(',', $literals) . '), 0, 1)) AS other'
			. substr($compact, $from)
			. ' AND fi.field_id IN (' . implode(',', array_keys($keys)) . ') GROUP BY fi.field_id';
		try
		{
			$rows = $db->setQuery($sql)->loadObjectList('field_id');
		}
		catch (\Exception $e)
		{
			return;
		}

		foreach ($keys as $id => $key)
		{
			$row = $rows[$id] ?? null;
			if (!$row)
			{
				$rawRows[$key] = [];
				continue;
			}
			$values = [];
			foreach ($codes as $index => $code)
			{
				$count = $row->{'n' . $index};
				if ($count) $values[$code] = (object) ['value' => $code, 'text' => $code, 'found' => $count];
			}
			if ($row->other)
			{
				// Values that are no longer options: read only those, not the whole field again.
				$missing = (int) $row->kinds - count($values);
				if ($missing > 0 && $missing <= 50) $partial[$id] = [$values, $missing];
				continue;
			}
			if (count($values) === (int) $row->kinds) $rawRows[$key] = $values;
		}

		if (!empty($partial))
		{
			self::addFacetStrays($db, $compact, $literals, $keys, $partial, $rawRows);
		}
	}


	/**
	 * Complete the counts of fields that also hold values outside their option
	 * list (a renamed or removed option). The option counts are already known,
	 * so group only the remaining rows. A field is accepted when every value
	 * group found by the database is accounted for exactly once. Anything else,
	 * such as two spellings the collation treats as equal, keeps the original query.
	 */
	private static function addFacetStrays($db, $compact, $literals, $keys, $partial, &$rawRows)
	{
		$sql = 'SELECT fi.field_id AS fc_field, MIN(CAST(fi.value AS BINARY)) AS fc_lo, MAX(CAST(fi.value AS BINARY)) AS fc_hi,'
			. ' MAX(CHAR_LENGTH(fi.value)) AS fc_len, ' . substr($compact, strlen('SELECT '))
			. ' AND fi.field_id IN (' . implode(',', array_keys($partial)) . ')'
			. ' AND IF(CAST(fi.value AS BINARY) IN (' . implode(',', $literals) . '), 0, 1) = 1'
			. ' GROUP BY fi.field_id, fi.value LIMIT 1001';
		try
		{
			$rows = $db->setQuery($sql)->loadObjectList();
		}
		catch (\Exception $e)
		{
			return;
		}
		if (!is_array($rows) || count($rows) > 1000) return;

		$extra = $reject = [];
		foreach ($rows as $row)
		{
			$id = $row->fc_field ?? null;
			if ($id === null || !isset($partial[$id])) return;
			// One exact spelling per group, short enough for the "kinds" count.
			if (!isset($row->value) || $row->fc_lo !== $row->fc_hi || $row->fc_len > 64
				|| isset($partial[$id][0][$row->value]) || isset($extra[$id][$row->value]))
			{
				$reject[$id] = true;
				continue;
			}
			unset($row->fc_field, $row->fc_lo, $row->fc_hi, $row->fc_len);
			$extra[$id][$row->value] = $row;
		}

		foreach ($partial as $id => [$values, $missing])
		{
			if (isset($reject[$id]) || count($extra[$id] ?? []) !== $missing) continue;
			$rawRows[$keys[$id]] = $values + $extra[$id];
		}
	}


	static function getFilterValues(&$filter, &$view_join, &$view_where, &$filters_where, &$lang_code, $indexed = false)
	{
		//echo "<pre>"; debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); echo "</pre>";
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$require_all_values = (int) $filter->parameters->get('filter_values_require_all', 0);
		$filter_where_curr = '';
		foreach ($filters_where as $filter_id => $filter_where)
		{
			if ($require_all_values || $filter_id != $filter->id)
			{
				$filter_where_curr .= ' ' . $filter_where;
			}
		}
		//echo $filter->name . ' - require_all_values'  . (int)$require_all_values . " - filter_where_curr : ". $filter_where_curr ."<br/>";

		// partial SQL clauses
		$valuesselect = !empty($filter->filter_valuesselect)
			? $filter->filter_valuesselect
			: ' fi.value AS value, fi.value AS text';

		$valuesfrom = !empty($filter->filter_valuesfrom)
			? $filter->filter_valuesfrom
			: ($filter->iscore || $filter->field_type=='coreprops' ? ' FROM #__content AS i' : ' FROM #__flexicontent_fields_item_relations AS fi ');

		$valuesjoin = !empty($filter->filter_valuesjoin)
			? $filter->filter_valuesjoin
			: ' ';

		$valueswhere = !empty($filter->filter_valueswhere)
			? $filter->filter_valueswhere
			: ' AND fi.field_id ='.$filter->id;

		// full SQL clauses
		$groupby = !empty($filter->filter_groupby) ? $filter->filter_groupby : ' GROUP BY value ';
		$having  = !empty($filter->filter_having)  ? $filter->filter_having  : '';
		$orderby = !empty($filter->filter_orderby) ? $filter->filter_orderby : '';

		if ($filter->parameters->get( 'reverse_filter_order', 0) && $orderby)
		{
			$replace_count = null;
			$orderby = str_ireplace( ' ASC', ' DESC', $orderby, $replace_count);
			if (!$replace_count) $orderby .= ' DESC';
		}

		$faceted_filter = $filter->parameters->get( 'faceted_filter', 2);
		$display_filter_as = $filter->parameters->get( 'display_filter_as', 0 );  // Filter Type of Display
		$isRange = in_array( $display_filter_as, array(2,3,8) );

		$show_matching_items = $filter->parameters->get( 'show_matching_items', 1 );
		$show_matches = $isRange || !$faceted_filter ?  0  :  $show_matching_items;

		$use_tmp = true;
		static $iids_subquery = null;
		static $iids_tblname  = array();
		$view_n_text = 'SELECT DISTINCT i.id '."\n"
			. ' FROM #__'.($use_tmp ? 'flexicontent_items_tmp' : 'content').' AS i'."\n"
			. $view_join."\n"
			. $view_where."\n"
			;
		if ( !isset($iids_tblname[$view_n_text]) )
		{
			$iids_tblname[$view_n_text] = 'fc_view_iids_'.count($iids_tblname);
		}
		$tmp_tbl = $iids_tblname[$view_n_text];

		// Format string according to language
		static $lc_time_names = null;
		if ($lang_code && !empty($filter->date_txtformat))
		{
			if ($lc_time_names === null)
			{
				$db->setQuery('SELECT @@lc_time_names');
				$lc_time_names = $db->loadResult();
			}
			$language = $lc_time_names !== $lang_code ? $lang_code : null;
		}


		// ***
		// *** Find items belonging to current view
		// ***

		// FACETED FILTER
		if ( $faceted_filter > 1 )
		{
			$item_id_col = !empty($filter->filter_item_id_col)
				? $filter->filter_item_id_col
				: ($filter->iscore || $filter->field_type=='coreprops' ? 'i.id' : 'fi.item_id');
			$plainOptions = $indexed && $faceted_filter == 2 && $show_matches
				&& $item_id_col === 'fi.item_id' && !$lang_code && !$having && !$orderby
				&& $valuesselect === ' fi.value AS value, fi.value AS text'
				&& $valuesfrom === ' FROM #__flexicontent_fields_item_relations AS fi '
				&& $valuesjoin === ' ' && $valueswhere === ' AND fi.field_id =' . $filter->id
				&& $groupby === ' GROUP BY value ';

			// The table name is unique per complete view SQL within this request.
			static $viewRanges = [];
			$rangeWhere = '';
			if ($plainOptions && !empty(self::$facetCandidates[$filter->id]) && !empty($view_where)
				&& !isset($iids_subquery[$view_n_text]))
			{
				if (!isset($viewRanges[$tmp_tbl]))
				{
					$viewRanges[$tmp_tbl] = self::directFacetScope($db, $view_join, $view_where);
				}
				$rangeWhere = $viewRanges[$tmp_tbl];
			}

			if ( !isset($iids_subquery[$view_n_text]) && empty($view_where) )
			{
				$iids_subquery[$view_n_text] = '';  // current view has not limits in where clause
			}

			if ( $rangeWhere === '' && !isset($iids_subquery[$view_n_text]) )
			{
				global $fc_run_times, $fc_jprof, $fc_catview;
				$start_microtime = microtime(true);

				try {
					// Use sub-query on temporary table
					$db->setQuery('CREATE TEMPORARY TABLE IF NOT EXISTS '.$tmp_tbl.' (id INT, KEY(`id`))');
					$db->execute();
					$db->setQuery('TRUNCATE TABLE '.$tmp_tbl);
					$db->execute();
					$db->setQuery('INSERT INTO '.$tmp_tbl.' '.$view_n_text);
					$db->execute();
					$iids_subquery[$view_n_text] = 'SELECT id FROM '.$tmp_tbl;   //echo "<br/><br/> FILTER INITIALIZATION - using temporary table: ".$iids_subquery[$view_n_text]." for :".$view_n_text ." <br/><br/>";
				}
				catch (Exception $e) {
					// Repeat sub-query if creating temporary table failed
					//echo 'SQL QUERY ERROR:<br/>'.nl2br($e->getMessage());
					$iids_subquery[$view_n_text] = $view_n_text;   //echo "<br/><br/> FILTER INITIALIZATION - using subquery: ".$iids_subquery[$view_n_text]." <br/><br/>";
					/*if ($fc_catview['search']) {
						$db->setQuery($view_n_text);
						$item_ids = $db->loadColumn();
						$iids_subquery[$view_n_text] = implode(',', $item_ids);   //echo "<br/><br/> FILTER INITIALIZATION - using item ID list: ".$iids_subquery[$view_n_text]." <br/><br/>";
					}*/
				}
				$fc_run_times['_create_filter_init'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}
			//if ($filter->id==NN) echo "<br/><br/> FILTER INITIALIZATION - using temporary table: ".$iids_subquery[$view_n_text]." for :".$view_n_text ." <br/><br/>";

			$filter_where_curr = preg_replace('/\bi.id\b/', $item_id_col, $filter_where_curr);
			$scope = 'SELECT '. $valuesselect .($faceted_filter && $show_matches ? ', COUNT(DISTINCT '.$item_id_col.') as found ' : '')."\n"
				//.', GROUP_CONCAT('.$item_id_col.' SEPARATOR ",") AS idlist '   // enable FOR DEBUG purposes only
				. $valuesfrom."\n"
				. $valuesjoin."\n"
				. ' WHERE 1 '."\n"
				. ($rangeWhere !== '' ? $rangeWhere."\n" : (empty($iids_subquery[$view_n_text]) ? '' : ' AND '.$item_id_col.' IN('.$iids_subquery[$view_n_text].')'."\n"))
				. $filter_where_curr."\n";
			$query = $scope
				. $valueswhere."\n"
				. $groupby."\n"
				. $having."\n"
				. $orderby
				;
			//if ($filter->id==NN) echo $query."<br/><br/>";
		}

		// Non FACETED filter (according to view but without acounting for filtering and without counting items)
		else
		{
			$query = 'SELECT DISTINCT '. $valuesselect ."\n"
				. $valuesfrom."\n"
				. $valuesjoin."\n"
				. ' WHERE 1 '."\n"
				. $valueswhere."\n"
				//. $groupby."\n"  // replaced by distinct, when not counting items
				. $having."\n"
				. $orderby
				;
		}
		//if ( in_array($filter->field_type, array('tags','created','modified')) ) echo nl2br($query);

		// The final SQL includes the language, view restrictions and active selections.
		// Cache the raw rows only. Callers modify text and labels during formatting.
		static $rawRows = [];
		$key = hash('sha256', (string) $query);
		try {
			if (!isset($rawRows[$key]) && !empty($plainOptions))
			{
				// Only the field ID varies. Preserve every other byte of the individual
				// SQL as the cache key, including view and active filter conditions.
				$tail = substr($query, strlen($scope . $valueswhere));
				self::primeFacetCounts($db, $scope, $tail, $filter->id, $filters_where, $rawRows, $indexed);
			}
			if (!isset($rawRows[$key]))
			{
				$rows = $db->setQuery($query)->loadObjectList('value');
				if (count($rows) <= 1000 && count($rawRows) < 32)
				{
					$rawRows[$key] = $rows;
				}
			}
			$results = array_map(static function ($row) { return clone $row; }, $rawRows[$key] ?? $rows);
		}
		catch (Exception $e) {
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(__FUNCTION__."() Filter for : ".$filter->label." cannot be displayed, SQL QUERY ERROR:<br />" .nl2br(JDEBUG ? $e->getMessage() . '<br/>' . $query : 'Joomla Debug is OFF'), 'warning');
			$results = array();
		}

		// Format string according to language
		if (!empty($language))
		{
			$filter_as_age = $filter->parameters->get('filter_as_age', 0);

			if (!$filter_as_age)
			{
				$date_txtformat = str_replace('%', '', $filter->date_txtformat);
				$nullDate = $db->getNullDate();
				$is_year_group = $filter->parameters->get('date_filter_group', 'month') === 'year';

				foreach($results as &$r)
				{
					if ($r->value && $r->value !== $nullDate)
					{
						$date = new \Joomla\CMS\Date\Date($is_year_group ? $r->value . '-1-1' : $r->value);   // \Joomla\CMS\Date\Date can not handle just year (YYYY) so we use YYYY-1-1
						$r->text = $date->format($date_txtformat);
					}
				}
				unset($r);
			}
		}

		return $results;
	}


	// Retrieves all available filter values of the given field according to the given VIEW'S FILTERING (Search view)
	/**
	 * The age column of a date filter of the search view that is shown as age (field option 'filter_as_age_s'), or null.
	 * The index holds the day in value_id, so the age is right on every day and not only on the day of indexing.
	 * Rows of an older index hold a number there and give no age: the index of the field must be rebuilt once.
	 * The date pickers post calendar dates, not ages: they get no age column and compare the stored day itself
	 */
	static function indexedDateAgeColumn($filter, $tbl)
	{
		$isDate = in_array($filter->field_type, array('date','created','modified')) || $filter->parameters->get('isdate', 0);

		if (!$isDate || !$filter->parameters->get('filter_as_age_s', 0) || in_array((int) $filter->parameters->get('display_filter_as_s', 0), array(1, 3)))
		{
			return null;
		}

		$units = array('year' => 'YEAR', 'month' => 'MONTH');
		$group = $filter->parameters->get('date_filter_group_s', 'month');
		$unit  = $units[$group] ?? 'DAY';

		return ' TIMESTAMPDIFF(' . $unit . ', ' . $tbl . '.value_id, CURDATE()) ';
	}


	/**
	 * How a date picker of the search view (date picker, date picker range) turns its posted text into the day that the index holds, or null.
	 * The calendar shows and posts the day in the label format of the filter (field option 'date_filter_label_format_s'), e.g. 28/11/2026,
	 * the index holds 2026-11-28. A value that is not in the label format (a day typed as 2026-11-28, a 'now +1m' offset) is used as it is
	 */
	static function searchCalendarValueFormat($filter)
	{
		if (!in_array($filter->field_type, array('date', 'created', 'modified')) || !in_array((int) $filter->parameters->get('display_filter_as_s', 0), array(1, 3)))
		{
			return null;
		}

		$format = trim((string) $filter->parameters->get('date_filter_label_format_s', ''));

		if ($format === '' || $format === '%Y-%m-%d')
		{
			return null;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		return ' COALESCE(DATE_FORMAT(STR_TO_DATE(__filtervalue__, ' . $db->quote($format) . '), ' . $db->quote('%Y-%m-%d') . '), __filtervalue__) ';
	}


	static function getFilterValuesSearch(&$filter, &$view_join, &$view_where, &$filters_where, &$lang_code)
	{
		//echo "<pre>"; debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); echo "</pre>";
		$app = \Joomla\CMS\Factory::getApplication();
		$db  = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$require_all_values = (int) $filter->parameters->get('filter_values_require_all', 0);
		$filter_where_curr = '';
		foreach ($filters_where as $filter_id => $filter_where)
		{
			if ($require_all_values || $filter_id != $filter->id)
			{
				$filter_where_curr .= ' ' . $filter_where;
			}
		}

		$isDate = in_array($filter->field_type, array('date','created','modified')) || $filter->parameters->get('isdate',0);
		$using_value_id = $isDate || @$filter->filter_isindexed;
		$valuesselect = $using_value_id ? ' ai.value_id as value, ai.search_index as text ' : ' ai.search_index as value, ai.search_index as text';
		$orderby = @$filter->filter_orderby_adv ? $filter->filter_orderby_adv : '';
		$groupby = ' GROUP BY ai.search_index, ai.value_id';

		// A date filter shown as age: the index holds the day, the age is calculated now
		if ($agecol = self::indexedDateAgeColumn($filter, 'ai'))
		{
			$valuesselect = ' ' . $agecol . ' AS value, ' . $agecol . ' AS text ';
			$groupby = ' GROUP BY ' . $agecol;
			$orderby = ' ORDER BY value';
		}

		if ($filter->parameters->get( 'reverse_filter_order', 0) && $orderby)
		{
			$replace_count = null;
			$orderby = str_ireplace( ' ASC', ' DESC', $orderby, $replace_count);
			if (!$replace_count) $orderby .= ' DESC';
		}

		$faceted_filter = $filter->parameters->get( 'faceted_filter_s', 2);
		$display_filter_as = $filter->parameters->get( 'display_filter_as_s', 0 );  // Filter Type of Display
		$isRange = in_array( $display_filter_as, array(2,3,8) );

		$show_matching_items = $filter->parameters->get( 'show_matching_items_s', 1 );
		$show_matches = $isRange || !$faceted_filter ?  0  :  $show_matching_items;

		$field_tbl = 'flexicontent_advsearch_index_field_'.$filter->id;
		$query = 'SHOW TABLES LIKE "' . $app->get('dbprefix') . $field_tbl . '"';
		$db->setQuery($query);
		$tbl_exists = (bool) count($db->loadObjectList());
		$field_tbl = $tbl_exists ? $field_tbl : 'flexicontent_advsearch_index';


		static $iids_subquery = null;
		static $iids_tblname  = array();

		$view_n_text = 'SELECT DISTINCT i.id '."\n"
			.' FROM #__content i '."\n"
			. $view_join."\n"
			. $view_where."\n"
			;
		if ( !isset($iids_tblname[$view_n_text]) )
		{
			$iids_tblname[$view_n_text] = 'fc_view_iids_'.count($iids_tblname);
		}
		$tmp_tbl = $iids_tblname[$view_n_text];


		// Format string according to language
		static $lc_time_names = null;
		if ($lang_code && !empty($filter->date_txtformat))
		{
			if ($lc_time_names === null)
			{
				$db->setQuery('SELECT @@lc_time_names');
				$lc_time_names = $db->loadResult();
			}
			$language = $lang_code;  // Search view always needs recreation of display, because the field configuration may have changed, since the Search Index was created
		}


		// ***
		// *** Find items belonging to current view
		// ***

		// FACETED FILTER
		if ( $faceted_filter > 1 )
		{
			if ( !isset($iids_subquery[$view_n_text]) && empty($view_where) )  $iids_subquery[$view_n_text] = '';  // current view has not limits in where clause

			if ( !isset($iids_subquery[$view_n_text]) )
			{
				global $fc_run_times, $fc_jprof, $fc_searchview;

				$start_microtime = microtime(true);
				try {
					// Use sub-query on temporary table
					$db->setQuery('CREATE TEMPORARY TABLE IF NOT EXISTS '.$tmp_tbl.' (id INT, KEY(`id`))');
					$db->execute();
					$db->setQuery('TRUNCATE TABLE '.$tmp_tbl);
					$db->execute();
					$db->setQuery('INSERT INTO '.$tmp_tbl.' '.$view_n_text);
					$db->execute();
					$iids_subquery[$view_n_text] = 'SELECT id FROM '.$tmp_tbl;   //echo "<br/><br/> FILTER INITIALIZATION - using temporary table: ".$iids_subquery[$view_n_text]." for :".$view_n_text ." <br/><br/>";
				}
				catch (Exception $e) {
					// Repeat sub-query if creating temporary table failed
					//echo 'SQL QUERY ERROR:<br/>'.nl2br($e->getMessage());
					$iids_subquery[$view_n_text] = $view_n_text;   //echo "<br/><br/> FILTER INITIALIZATION - using subquery: ".$iids_subquery[$view_n_text]." <br/><br/>";
					/*if ($fc_searchview['search']) {
						$db->setQuery($view_n_text);
						$item_ids = $db->loadColumn();
						$iids_subquery[$view_n_text] = implode(',', $item_ids);   //echo "<br/><br/> FILTER INITIALIZATION - using item ID list: ".$iids_subquery[$view_n_text]." <br/><br/>";
					}*/
				}
				$fc_run_times['_create_filter_init'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}

			// Get ALL records that have such values for the given field
			$query = 'SELECT '. $valuesselect .($faceted_filter && $show_matches ? ', COUNT(DISTINCT ai.item_id) as found ' : '')."\n"
				. ' FROM #__'.$field_tbl.' AS ai'."\n"
				. ' WHERE ai.field_id='.(int)$filter->id."\n"
				. ($agecol ? ' AND ' . $agecol . ' IS NOT NULL' . "\n" : '')  // not a day: a row of an index that was built before the day was stored
				. (empty($iids_subquery[$view_n_text]) ? '' : ' AND ai.item_id IN('.$iids_subquery[$view_n_text].')'."\n")
				.  str_replace('i.id', 'ai.item_id', $filter_where_curr)."\n"
				. $groupby . "\n"
				. $orderby
				;
			//if ($filter->id==NN) echo $query."<br/><br/>";
		}

		// Non FACETED filter (according to view but without acounting for filtering and without counting items)
		else {
			$query = 'SELECT DISTINCT '. $valuesselect."\n"
				. ' FROM #__'.$field_tbl.' AS ai'."\n"
				. ' WHERE ai.field_id='.(int)$filter->id."\n"
				. ($agecol ? ' AND ' . $agecol . ' IS NOT NULL' . "\n" : '')  // not a day: a row of an index that was built before the day was stored
				. (empty($iids_subquery[$view_n_text]) ? '' : ' AND ai.item_id IN('.$iids_subquery[$view_n_text].')'."\n")
				.  str_replace('i.id', 'ai.item_id', $filter_where_curr)."\n"
				//. ' GROUP BY ai.search_index, ai.value_id'."\n"  // replaced by distinct, when not counting items
				. $orderby
				;
		}
		//echo $query."<br/><br/>";

		$db->setQuery($query);
		try {
			$results = $db->loadObjectList('value');
			//if ($filter->id==NN) { echo "<pre>"; print_r($results); echo "</pre>"; }
		}
		catch (Exception $e) {
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(__FUNCTION__."() Filter for : ".$filter->label." cannot be displayed, SQL QUERY ERROR:<br />" .nl2br(JDEBUG ? $e->getMessage() . '<br/>' . $query : 'Joomla Debug is OFF'), 'warning');
			$results = array();
		}

		// Format string according to language
		if (!empty($language))
		{
			$filter_as_age = $filter->parameters->get('filter_as_age_s', 0);

			if (!$filter_as_age)
			{
				$date_txtformat = str_replace('%', '', $filter->date_txtformat);
				$nullDate = $db->getNullDate();
				$is_year_group = $filter->parameters->get('date_filter_group_s', 'month') === 'year';

				foreach($results as &$r)
				{
					if ($r->value && $r->value !== $nullDate)
					{
						$date = new \Joomla\CMS\Date\Date($is_year_group ? $r->value . '-1-1' : $r->value);   // \Joomla\CMS\Date\Date can not handle just year (YYYY) so we use YYYY-1-1
						$r->text = $date->format($date_txtformat);
					}
				}
				unset($r);
			}
		}

		static $search_prefix = null;
		if ($search_prefix === null) $search_prefix = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' )->get('add_search_prefix') ? 'vvv' : '';   // SEARCH WORD Prefix
		if ($search_prefix) foreach ($results as $i => $result)
		{
			$result->text = preg_replace('/\b'.$search_prefix.'/u', '', $result->text);
			if (!$using_value_id) $result->value = $result->text;
		}

		return $results;
	}


	/**
	 * Method to set custom filters values VIA configuration parameters
	 * -- CASE 1: CONTENT LISTS (component / category / menu items / filtering module)
	 *    these are set as HTTP Request variables to be used by the filtering mechanism of the category model (content lists)
	 * -- CASE 2: Custom Fields SCOPE of Universal Content MODULE
	 *    these are returned as an array to be used directly into the SQL query
	 *
	 * @access public
	 * @return object
	 * @since 1.5
	 */
	static function setFilterValues( &$cparams, $mfilter_name='persistent_filters', $is_persistent=1, $set_method="httpReq" )
	{
		$jinput = \Joomla\CMS\Factory::getApplication()->getInput();

		$field_filters = array();   // Used when set_method is 'array' instead of 'httpReq'
		$is_persistent =            // Non-httpReq method does not have initial filters
			$set_method!="httpReq" ? 1 : $is_persistent;

		// Get configuration parameter holding the custom field filtering and abort if empty
		$mfilter_data = $cparams->get($mfilter_name, '');
		if (!$mfilter_data)
		{
			$cparams->set($mfilter_name, '');  // Set to empty string for J1.5 compatibility, otherwise this could be empty array too
			return array();
		}

		// Parse configuration parameter into individual fields
		$mfilter_arr = preg_split("/[\s]*%%[\s]*/", $mfilter_data);
		if ( empty($mfilter_arr[count($mfilter_arr)-1]) )
		{
			unset($mfilter_arr[count($mfilter_arr)-1]);
		}

		// This array contains the field (filter) ID that were parsed without errors
		$filter_ids = array();

		foreach ($mfilter_arr as $mfilter)
		{
			// a. Split elements into their properties: filter_id, filter_value
			$_data  = preg_split("/[\s]*##[\s]*/", $mfilter, 2);  //print_r($_data);
			$filter_id = (int) $_data[0];
			$filter_value = @$_data[1];
			//echo "filter_".$filter_id.": "; print_r( $filter_value ); echo "<br/>";

			// b. Basic parsing error check: a non numeric field id
			if ( !$filter_id ) continue;

			// c. Add field (filter) ID into those that are valid
			$filter_ids[] = $filter_id;

			// d. Skip field filter, if it is not persistent and user user has overriden it
			if ( !$is_persistent && $jinput->get('filter_'.$filter_id, false, 'raw') !== false ) continue;

			// ***
			// *** FILTER FOR FIELD OF RELATED ITEM: rel_field_id##rel_item_field_id~~value
			// ***
			$relitem_field_id = 0;
			if (strpos($filter_value, '~~') !== false)
			{
				list($relitem_field_id, $rel_field_value) = explode('~~', $filter_value, 2);
				$relitem_field_id = (int) $relitem_field_id;
				if ($relitem_field_id)
				{
					$filter_value = $rel_field_value;
				}
				//print_r($filter_value);
			}

			// CASE: range values:  value01---value02
			if (strpos($filter_value, '---') !== false)
			{
				$filter_value = explode('---', $filter_value);
				$filter_value[2] = $filter_value[1];
				$filter_value[1] = $filter_value[0];
				unset($filter_value[0]);
			}

			// CASE: multiple values:  value01+++value02+++value03+++value04
			else if (strpos($filter_value, '+++') !== false)
			{
				$filter_value = explode('+++', $filter_value);
			}

			// CASE: specific value:  value01
			else {}

			// *** Add filter for field of related item
			if ($relitem_field_id)
			{
				$filter_value = array(- $relitem_field_id => $filter_value);
			}

			// INDIRECT method of using field filter (via HTTP request)
			if ($set_method=='httpReq')
			{
				$jinput->set('filter_'.$filter_id, $filter_value);
			}

			// DIRECT method of using field filter (via a returned array)
			else
			{
				$field_filters[$filter_id] = $filter_value;
			}
		}

		// INDIRECT method of using field filter (via HTTP request),
		// NOTE: we overwrite the above configuration parameter of custom field filters with an ARRAY OF VALID FILTER IDS, to
		// indicate to category/search model security not to skip these if they are not IN category/search configured filters list
		if ($set_method=='httpReq')
		{
			count($filter_ids) ?
				$cparams->set($mfilter_name, $filter_ids) :
				$cparams->set($mfilter_name, false );  // FALSE means do not retrieve ALL
		}

		// DIRECT method filter values, return an array of filter values (for direct usage into an SQL query)
		else {
			return $field_filters;
		}
	}


	/**
	 * Method to get data of filters
	 *
	 * @access public
	 * @return object
	 * @since 1.5
	 */
	static function & getFilters($filt_param='filters', $usage_param='use_filters', & $params = null, $check_access=true)
	{
		// Parameter that controls using these filters
		$filters = array();
		if ( $usage_param!='__ALL_FILTERS__' && $params && !$params->get($usage_param,0) ) return $filters;

		// Get Filter IDs, false means do retrieve any filter
		$filter_ids = $params
			? $params->get($filt_param, array())
			: array();

		if ($filter_ids === false)
		{
			return $filters;
		}

		// Check if array or comma separated list
		if (!is_array($filter_ids))
		{
			$filter_ids = preg_split("/\s*,\s*/u", $filter_ids);

			if (empty($filter_ids[0]))
			{
				unset($filter_ids[0]);
			}
		}

		// Sanitize the given filter_ids ... just in case
		$filter_ids = array_filter($filter_ids, 'is_numeric');

		// array_flip to get unique filter ids as KEYS (due to flipping) ... and then array_keys to get filter_ids in 0,1,2, ... array
		$filter_ids = array_keys(array_flip($filter_ids));

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// None selected filters means ALL
		$and_scope = $usage_param!='__ALL_FILTERS__' && count($filter_ids) ? ' AND fi.id IN (' . implode(',', $filter_ids) . ')' : '';

		// Use ACCESS Level, usually this is only for shown filters
		$and_access = '';

		if ($check_access)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$and_access = ' AND fi.access IN (0,'.$aid_list.') ';
		}

		// Create and execute SQL query for retrieving filters
		$query  = 'SELECT fi.*'
			. ' FROM #__flexicontent_fields AS fi'
			. ' WHERE fi.published = 1'
			. ' AND fi.isfilter = 1'
			. $and_access
			. $and_scope
			. ' ORDER BY fi.ordering, fi.name';

		// Share only identical filters, including access and scope. Each caller receives fresh rows.
		static $lists = [];
		$lists[$query] ??= $db->setQuery($query)->loadObjectList('id');
		$filters = array_map(static function ($row) { return clone $row; }, $lists[$query]);

		if (!$filters)
		{
			// Create variable to return a reference (also can not return false here as it will mean an error)
			$filters = array();
			return $filters;
		}

		// Order filters according to given order
		$filters_tmp = array();

		if ($params->get('filters_order', 0) && !empty($filter_ids) && $usage_param!='__ALL_FILTERS__')
		{
			foreach( $filter_ids as $filter_id) {
				if ( empty($filters[$filter_id]) ) continue;
				$filter = $filters[$filter_id];
				$filters_tmp[$filter->name] = $filter;
			}
		}

		// Not re-ordering, but index them via fieldname in this case too (for consistency)
		else
		{
			foreach ($filters as $filter)
			{
				$filters_tmp[$filter->name] = $filter;
			}
		}

		$filters = $filters_tmp;

		// Create filter parameters, language filter label, etc
		foreach ($filters as $filter)
		{
			$filter->parameters = new \Joomla\Registry\Registry($filter->attribs);
			$filter->label = \Joomla\CMS\Language\Text::_($filter->label);
		}

		// Return found filters
		return $filters;
	}


	/**
	 * Method to creat the HTML of filters
	 *
	 * @access public
	 * @return object
	 * @since 1.5
	 */
	private static $facetCandidates = [];

	static function renderFilters( &$params, &$filters, $form_name )
	{
		// This is typically loaded in frontend and some filters maybe use it without loading it
		flexicontent_html::loadFramework('flexi_tmpl_common');

		// Make the filter compatible with Joomla standard cache
		$jinput = \Joomla\CMS\Factory::getApplication()->getInput();

		$filter_prefix = ($form_name == 'item_form' ? 'iform_' : '') .'filter_';

		// Only plain option fields from this form can share a count. The exact
		// generated query is checked again after each field plugin has run.
		$candidates = [];
		foreach ($filters as $candidate)
		{
			if (!$candidate->iscore && in_array($candidate->field_type, ['select', 'selectmultiple', 'checkbox', 'radio'], true)
				&& (int) $candidate->parameters->get('faceted_filter', 2) === 2
				&& $candidate->parameters->get('show_matching_items', 1)
				&& !in_array($candidate->parameters->get('display_filter_as', 0), [2, 3, 8]))
			{
				$candidates[(int) $candidate->id] = $candidate->parameters->get('sql_mode', 0)
					? '' : $candidate->parameters->get('field_elements', '');
			}
		}

		$display_label_filter_override = (int) $params->get('show_filter_labels', 0);
		foreach ($filters as $filter_name => $filter)
		{
			$filtervalue = $jinput->get($filter_prefix.$filter->id, '', 'raw');
			//print_r($filtervalue);

			// make sure filter HTML is cleared, and create it
			$display_label_filter_saved = $filter->parameters->get('display_label_filter');
			if ( $display_label_filter_override ) $filter->parameters->set('display_label_filter', $display_label_filter_override); // suppress labels inside filter's HTML (hide or show all labels externally)

			// else ... filter default label behavior
			$filter->html = '';  // make sure filter HTML display is cleared
			$field_type = $filter->iscore ? 'core' : $filter->field_type;
			//$results 	= $dispatcher->trigger('onDisplayFilter', array( &$filter, $filtervalue ));
			$previous = self::$facetCandidates;
			self::$facetCandidates = $candidates;
			try
			{
				FLEXIUtilities::call_FC_Field_Func($field_type, 'onDisplayFilter', array( &$filter, $filtervalue, $form_name ) );
			}
			finally
			{
				self::$facetCandidates = $previous;
			}
			$filter->parameters->set('display_label_filter', $display_label_filter_saved);
		}
	}



	// ***
	// *** Helper methods to create GENERIC ITEM LISTs which also includes RENDERED display of fields and custom HTML
	// ***

	/*
	 * Helper method to perform HTML replacements on given list of item ids (with optional catids too), the items of the item
	 * is either given as parameter or the list is created via a field / item pair (field is relation or relation reverse)
	 *
	 * @param 	object 		$params     some parameters, typically the parameters of a relation field
	 * @param 	string    $itemIDs    the item IDs as index of an array of some item data
	 * @param 	object 		$field      a field that is a relation or relation reverse field
	 * @param 	object 		$item       an item having a relation or relation reverse field
	 * @param 	string    $options    some options like 'return_items_array' meaning to return an items array and not the final HTML
	 *
	 * @return  a string with the rendered display HTML of the calculated items list, or an array of item objects, with their display HTML as a property
	 * @since 2.1
	 *
	 */
	static function getItemsList($params, $itemIDs, $field, $item, $options = null)
	{
		if (!is_object($field) || !is_object($item))  return 'getItemsList : Legacy call not possible, please review your custom code';
		if (!$options) $options = new stdClass();

		// 0: return imploded display HTML
		// 1: return items array with display HTML per item
		// 2: return items array without rendering display HTML
		$return_items_array = isset($options->return_items_array) ? (int) $options->return_items_array : 0;

		// Create the SQL query to retrieve item list data array,
		// ... and check for empty SQL query, e.g. no valid related items for relation field
		$query = FlexicontentFields::createItemsListSQL($params, $itemIDs, $field, $item, $options);
		if (!$query)
		{
			return $return_items_array ? array() : '';
		}

		// Execute SQL query to get item list data array,
		// ... and check for none found items (e.g. none published)
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		try {
			$rows = flexicontent_db::directQuery($query);
			$item_list = array();

			if ($return_items_array != 3)
			{
				foreach ($rows as $row)
				{
					$item_list[$row->id] = empty($row->fc_noaccess) ? $row : self::teaserListItem($row);
				}
				// A short page already contains the exact total. There is no offset here.
				$total = !empty($options->count_query) && count($rows) >= $options->list_limit
					? $db->setQuery($options->count_query)->loadResult()
					: count($rows);
			}
			else
			{
				// instead of items array contains the total
				$total = $rows ? $rows[0]->total : 0;
			}
			$options->total = $total;
		}
		catch (Exception $e) {
			$item_list = $db->setQuery($query)->loadObjectList('id');

			foreach ($item_list as $id => $row)
			{
				if (!empty($row->fc_noaccess)) $item_list[$id] = self::teaserListItem($row);
			}
		}

		// Check for empty array
		if ( !$item_list )
		{
			return $return_items_array ? array() : '';
		}

		// Get Original content ids for creating some untranslatable fields that have share data (like shared folders)
		flexicontent_db::getOriginalContentItemids($item_list);

		// Only return the items array without creating their HTML
		if ( $return_items_array == 2)
		{
			return $item_list;
		}

		// Finally create the display HTML of the items,
		// - either returning an imploded string of the items display HTML
		// - or returning the items data array, with the display HTML as property of every item object
		return FlexicontentFields::createItemsListHTML($params, $item_list, $field, $item, $itemIDs, $options);
	}


	/**
	 * A listed item that the visitor may not open (field option 'relitem_show_noauth'): keep only what its title and link need,
	 * so that no layout, replacement or field can print anything more of it
	 */
	protected static function teaserListItem($row)
	{
		$teaser = new stdClass();

		foreach (array('id', 'title', 'alias', 'catid', 'language', 'type_id', 'state', 'access', 'catidlist', 'cataliaslist', 'fc_noaccess') as $name)
		{
			if (isset($row->$name)) $teaser->$name = $row->$name;
		}

		return $teaser;
	}


	// Helper method to create SQL query for retrieving items list data
	static function createItemsListSQL($params, $itemIDs, $field, $item, $options)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Options
		$reverse_field_id = (int) $params->get('reverse_field', 0);
		$isform = isset($options->isform) ? (int) $options->isform : 0;
		$states = isset($options->items_list_state)   // if isform this is ignored
			? $options->items_list_state
			: array(1,-5,2);
		$sfx = $isform ? '_form' : '';

		$scopes_where = array();
		$noaccess_col = '';

		if (!$isform)
		{
			$samelangonly = !$reverse_field_id || $params->get('samelangonly_view', 1) != -1
				? $params->get('samelangonly_view', 1)
				: $params->get('samelangonly', 1);

			if ($samelangonly)
			{
				$language = !$item->language || $item->language === '*'
					? \Joomla\CMS\Factory::getApplication()->getLanguage()->getTag()
					: $item->language;
				$scopes_where[] = ' (ext.language = ' . $db->Quote($language) . ' OR ext.language = ' . $db->Quote('*') . ') ';
			}

			$use_publish_dates = !$reverse_field_id || $params->get('use_publish_dates_view', 1) != -1
				? $params->get('use_publish_dates_view', 1)
				: $params->get('use_publish_dates', 1);

			if ($use_publish_dates)
			{
				// Date-Times are stored as UTC, we should use current UTC time to compare and not user time (requestTime),
				// thus the items are published globally at the time the author specified in his/her local clock

				//$now  = \Joomla\CMS\Factory::getApplication()->requestTime;   // NOT correct behavior it should be UTC (below)
				//$now  = \Joomla\CMS\Factory::getDate()->toSql();              // NOT good if string passed to function that will be cached, because string continuesly different

				$nowDate = 'UTC_TIMESTAMP()';  //$db->Quote($now);
				$nullDate = $db->getNullDate();

				$scopes_where[] = ' ( i.publish_up is NULL OR i.publish_up = '.$db->Quote($nullDate).' OR i.publish_up <= '.$nowDate.' )';
				$scopes_where[] = ' ( i.publish_down is NULL OR i.publish_down = '.$db->Quote($nullDate).' OR i.publish_down >= '.$nowDate.' )';
			}

			$onlypublished = !$reverse_field_id || $params->get('onlypublished_view', 1) != -1
				? (int) $params->get('onlypublished_view', 1)
				: (int) $params->get('onlypublished', 1);

			if ($onlypublished && count($states))
			{
				$scopes_where[] = ' i.state IN ('.implode(',',$states).')';
			}

			// A visitor gets only the items that he may open: access level of the item, of its type and of its main category,
			// as in the category view. The field option 'relitem_show_noauth' lists the other ones too, as a teaser:
			// these rows are marked with 'fc_noaccess' and get only their title and link
			if (\Joomla\CMS\Factory::getApplication()->isClient('site'))
			{
				$access_join = ' LEFT JOIN #__flexicontent_types AS ty ON ty.id = ext.type_id ';
				$access_conditions = flexicontent_security::viewableItemConditions($user);

				if ((int) $params->get('relitem_show_noauth', 0))
				{
					$noaccess_col = ', MAX(CASE WHEN ' . implode(' AND ', $access_conditions) . ' THEN 0 ELSE 1 END) AS fc_noaccess';
				}
				else foreach ($access_conditions as $condition)
				{
					$scopes_where[] = ' ' . $condition . ' ';
				}
			}
		}


		// Item IDs via reversing a relation field
		if ($reverse_field_id)
		{
			// A partial upgrade or a direct import can leave the derived integer empty.
			// Check once per source field and retain the original matching rule in that case.
			static $hasMissingIds = array();

			if (!isset($hasMissingIds[$reverse_field_id]))
			{
				$hasMissingIds[$reverse_field_id] = (bool) $db->setQuery(
					'SELECT 1 FROM #__flexicontent_fields_item_relations WHERE field_id=' . $reverse_field_id
					. ' AND value_integer IS NULL LIMIT 1'
				)->loadResult();
			}

			$id = (int) $item->id;
			// Imported item[:category] values can disagree with the derived number.
			// Use both indexes to find candidates, then verify the authoritative raw ID.
			$target = 'CAST(fi_rel.value AS SIGNED)=' . $id;
			if (!$hasMissingIds[$reverse_field_id])
			{
				$target .= " AND (fi_rel.value_integer=$id OR fi_rel.value='$id' OR fi_rel.value LIKE '$id:%')";
			}
			$item_join = ' JOIN #__flexicontent_fields_item_relations AS fi_rel'
				. ' ON i.id=fi_rel.item_id AND fi_rel.field_id=' . $reverse_field_id . ' AND ' . $target;
		}

		// Indicate nothing to do, since no related items given
		elseif (empty($itemIDs))
		{
			return false;
		}

		// Item IDs via a given related items list (relation field and ... maybe other cases too)
		else
		{
			$item_where = ' AND i.id IN ('. implode(',', array_keys($itemIDs)) .')';
		}


		// category scope (reverse relation field parameter)
		if($params->get('reverse_scope_category', 0))
		{
			$cat_where = ' AND i.catid IN ('. implode(",", array_values($params->get('reverse_scope_category', 0))) .')';
		}

		// type scope (reverse relation field parameter)
		if($params->get('reverse_scope_types', 0))
		{
			$type_where = ' AND ext.type_id IN ('. implode(",", array_values($params->get('reverse_scope_types', 0))) .')';
		}

		// owner scope
		$ownedbyuser = !$reverse_field_id || $params->get('ownedbyuser_view', -1) != -1
			? (int) $params->get('ownedbyuser_view')
			: (int) $params->get('ownedbyuser', 0);

		switch ($ownedbyuser)
		{
			// Limit the related items list to items created by current user (editor or viewer)
			case 1:
				$itemowned_where = ' AND i.created_by=' . $user->id;
				break;

			// Limit the related items list to items created by the creator of current item
			case 2:
				$itemowned_where = ' AND i.created_by=' . $item->created_by;
				break;

			// case zero, do not apply any limitation to
		}


		// item count limit
		$itemcount = $isform ? (int) $params->get('itemcount_form ', 0) : (int) $params->get('itemcount', 0);
		$limit = $itemcount
			? ' LIMIT ' . $itemcount
			: '';


		// Get orderby SQL CLAUSE ('ordering' is passed by reference but no frontend user override is used (we give empty 'request_var')
		if ($params && $params->get('orderby') == 'manual')
		{
			$order = array(1 => 'manual', 2=>'');
			$orderby = ' ORDER BY FIELD(i.id, '. implode(',', array_keys($itemIDs)) .')';
		}
		else
		{
			$order = '';
			$orderby = flexicontent_db::buildItemOrderBy(
				$params,
				$order, $request_var='', $config_param='orderby',
				$item_tbl_alias = 'i', $relcat_tbl_alias = 'rel',
				$default_order='', $default_order_dir='', $sfx, $support_2nd_lvl=true
			);
		}
		$orderby_join = '';

		// Create JOIN for ordering items by a custom field (use SFX)
		if ( 'field' == $order[1] )
		{
			$orderbycustomfieldid = (int)$params->get('orderbycustomfieldid'.$sfx, 0);
			$orderbycustomfieldint = (int)$params->get('orderbycustomfieldint'.$sfx, 0);
			if ($orderbycustomfieldint == 4)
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

		// Create JOIN for ordering items by a custom field (Level 2)
		if ( $sfx=='' && 'field' == $order[2] )
		{
			$orderbycustomfieldid_2nd = (int)$params->get('orderbycustomfieldid'.'_2nd', 0);
			$orderbycustomfieldint_2nd = (int)$params->get('orderbycustomfieldint'.'_2nd', 0);
			if ($orderbycustomfieldint_2nd == 4)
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

		// Create JOIN for ordering items by author's name
		if ( in_array('author', $order) || in_array('rauthor', $order) ) {
			$orderby_col = '';
			$orderby_join .= ' LEFT JOIN #__users AS u ON u.id = i.created_by';
		}

		// Create JOIN for ordering items by a most commented
		if ( in_array('commented', $order) ) {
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


		// Because query includes specific items it should be fast
		$return_items_array = isset($options->return_items_array) ? (int) $options->return_items_array : 0;

		// Only count found items
		if ($return_items_array == 3)
		{
			$query = 'SELECT COUNT(*) AS total FROM ('
				.' SELECT 1'
				.' FROM #__flexicontent_items_tmp AS i '
				.' LEFT JOIN #__flexicontent_items_ext AS ext ON i.id=ext.item_id '
				. @ $access_join
				. @ $item_join
				. @ $orderby_join
				.' LEFT JOIN #__flexicontent_cats_item_relations AS rel ON i.id=rel.itemid '  // to get info for item's categories
				.' LEFT JOIN #__categories AS c ON c.id=rel.catid '
				.' WHERE 1 '
				. @ $item_where
				. @ $type_where
				. @ $cat_where
				. @ $itemowned_where
				. ($scopes_where ? ' AND ' . implode(' AND ', $scopes_where) : '')
				.' GROUP BY i.id '
				//. $orderby
				//.@ $limit
				.') AS sq';
		}
		else
		{
			$from_where_group = ''
				.' FROM #__content AS i '
				.' LEFT JOIN #__flexicontent_items_ext AS ext ON i.id=ext.item_id '
				. @ $access_join
				. @ $item_join
				. @ $orderby_join
				.' LEFT JOIN #__flexicontent_cats_item_relations AS rel ON i.id=rel.itemid '  // to get info for item's categories
				.' LEFT JOIN #__categories AS c ON c.id=rel.catid '
				.' WHERE 1 '
				. @ $item_where
				. @ $type_where
				. @ $cat_where
				. @ $itemowned_where
				. ($scopes_where ? ' AND ' . implode(' AND ', $scopes_where) : '')
				.' GROUP BY i.id '
				;

			$query = 'SELECT i.*, ext.*,'
				.' GROUP_CONCAT(c.id SEPARATOR  ",") AS catidlist, '
				.' GROUP_CONCAT(c.alias SEPARATOR  ",") AS  cataliaslist '
				. @ $orderby_col
				. $noaccess_col
				. $from_where_group
				. $orderby
				// A unique last sort key, so that a limited list always holds the same items when sort values are equal
				. ($itemcount && trim((string) $orderby) !== '' && strpos($orderby, 'i.id') === false ? ', i.id' : '')
				.@ $limit
				;

			// When the list is limited, its total is the number of rows of the same query without the LIMIT
			// Not SQL_CALC_FOUND_ROWS + FOUND_ROWS(): MySQL 8.0.17+ deprecates them
			$options->list_limit = $itemcount;
			$options->count_query = $itemcount
				? 'SELECT COUNT(*) AS total FROM (SELECT i.id ' . $from_where_group . ') AS fc_list'
				: null;
		}

		//echo "<pre>".$query."</pre>";
		return $query;
	}


	// Helper method to create HTML display of an item list according to replacements
	static function createItemsListHTML($params, & $item_list, $field, $item, & $itemIDs, $options)
	{
		$isform = isset($options->isform) ? (int) $options->isform : 0;
		require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'helpers'.DS.'route.php');

		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		global $globalcats, $globalnoroute, $fc_run_times;
		if (!is_array($globalnoroute)) $globalnoroute = array();

		// Get fields of type relation
		static $disallowed_fieldnames = null;
		$disallowed_fields = array('relation', 'relation_reverse');
		if ($disallowed_fieldnames===null)
		{
			$query = "SELECT name FROM #__flexicontent_fields WHERE field_type IN ('". implode("','", $disallowed_fields) ."')";
			$db->setQuery($query);
			$field_name_col = $db->loadColumn();
			$disallowed_fieldnames = !$field_name_col ? array() : array_flip($field_name_col);
		}

		// Prefix - Suffix - Separator parameters, replacing other field values if found
		$remove_space = $params->get( 'remove_space', 0 ) ;
		$pretext      = $params->get( $isform ? 'pretext_form' : 'pretext', '' ) ;
		$posttext     = $params->get( $isform ? 'posttext_form' : 'posttext', '' ) ;
		$separatorf   = $params->get( $isform ? 'separator' : 'separatorf' ) ;
		$opentag      = $params->get( $isform ? 'opentag_form' : 'opentag', '' ) ;
		$closetag     = $params->get( $isform ? 'closetag_form' : 'closetag', '' ) ;

		if($pretext)  { $pretext  = $remove_space ? $pretext : $pretext . ' '; }
		if($posttext) { $posttext = $remove_space ? $posttext : ' ' . $posttext; }

		switch($separatorf)
		{
			case 0:
			$separatorf = '&nbsp;';
			break;

			case 1:
			$separatorf = '<br class="fcclear" />';
			break;

			case 2:
			$separatorf = '&nbsp;|&nbsp;';
			break;

			case 3:
			$separatorf = ',&nbsp;';
			break;

			case 4:
			$separatorf = $closetag . $opentag;
			break;

			case 5:
			$separatorf = '';
			break;

			default:
			$separatorf = '&nbsp;';
			break;
		}

		// some parameter shortcuts
		$relitem_html_param = $params->get('relitem_html_override', $isform ? 'relitem_html_form' : 'relitem_html');
		$relitem_html       = $params->get( $relitem_html_param, '__display_text__' ) ;
		$displayway	        = $params->get( $isform ? 'displayway_form' : 'displayway', 1 ) ;
		$addlink            = $params->get( $isform ? 'addlink_form' : 'addlink', 1 ) ;
		$addtooltip         = $params->get( $isform ? 'addtooltip_form' : 'addtooltip', 1 ) ;

		// Parse and identify custom fields
		$result = preg_match_all("/\{\{([a-zA-Z_0-9-]+)(##)?([a-zA-Z_0-9-]+)?\}\}/", $relitem_html, $field_matches);
		$custom_field_reps    = $result ? $field_matches[0] : array();
		$custom_field_names   = $result ? $field_matches[1] : array();
		$custom_field_methods = $result ? $field_matches[3] : array();

		/*
		foreach ($custom_field_names as $i => $custom_field_name)
		{
			$parsed_fields[] = $custom_field_names[$i] . ($custom_field_methods[$i] ? "->". $custom_field_methods[$i] : "");
		}
		echo "$relitem_html :: Fields for Related Items List: ". implode(", ", $parsed_fields ? $parsed_fields : array() ) ."<br/>\n";
		*/

		// ***
		// *** Parse and identify language strings and then make language replacements
		// ***

		$result = preg_match_all("/\%\%([^%]+)\%\%/", $relitem_html, $translate_matches);
		$translate_strings = $result ? $translate_matches[1] : array('FLEXI_READ_MORE_ABOUT');
		foreach ($translate_strings as $translate_string)
		{
			$relitem_html = str_replace('%%'.$translate_string.'%%', \Joomla\CMS\Language\Text::_($translate_string), $relitem_html);
		}

		foreach($item_list as $result)
		{
			$itemslug = $result->id.":".$result->alias;
			$catslug = "";

			// Check if removed from category or inside a noRoute category or inside a non-published category and use main category slug or other routable & published category slug
			// ... catidlist / cataliaslist are only populated by the relation list query, other callers (e.g. googlemap module) may pass plain item objects
			$catid_arr = !empty($result->catidlist) ? explode(',', $result->catidlist) : array();
			$catalias_arr = !empty($result->cataliaslist) ? explode(',', $result->cataliaslist) : array();

			for($i=0; $i<count($catid_arr); $i++)
			{
				$itemcataliases[$catid_arr[$i]] = $catalias_arr[$i];
			}

			$rel_itemid = $result->id;
			$rel_catid = isset($itemIDs[$result->id]->catid)
				? $itemIDs[$result->id]->catid
				: $result->catid;

			if ( isset($itemcataliases[$rel_catid]) && !in_array($rel_catid, $globalnoroute) && $globalcats[$rel_catid]->published)
			{
				$catslug = $rel_catid.":".$itemcataliases[$rel_catid];
			}

			else if (!in_array($result->catid, $globalnoroute) && $globalcats[$result->catid]->published )
			{
				$catslug = $globalcats[$result->catid]->slug;
			}

			else
			{
				foreach ($catid_arr as $catid)
				{
					if ( !in_array($catid, $globalnoroute) && $globalcats[$catid]->published)
					{
						$catslug = $globalcats[$catid]->slug;
						break;
					}
				}
			}

			$result->slug = $itemslug;
			$result->categoryslug = $catslug;
		}


		// ***
		// *** Perform field's display replacements
		// ***

		$i_slave = $field ? $item->id . '_' . $field->id : '';
		if ( $i_slave )
		{
			$fc_run_times['render_subfields'][$i_slave] = 0;
		}

		// Treat list creation as the 'sublist' VIEW case
		$_view = 'sublist';

		// Items that the visitor may not open (teasers) get only their title and link: no fields, no item properties
		$full_list = array_filter($item_list, static function ($result) { return empty($result->fc_noaccess); });

		foreach($custom_field_names as $i => $custom_field_name)
		{
			if ( isset($disallowed_fieldnames[$custom_field_name]) ) continue;
			if ( $custom_field_methods[$i] == 'label' ) continue;

			if ($i_slave) $start_microtime = microtime(true);

			$display_var = $custom_field_methods[$i] ? $custom_field_methods[$i] : 'display';
			if ($full_list) FlexicontentFields::getFieldDisplay($full_list, $custom_field_name, $custom_field_values=null, $display_var, $_view, true, $options);

			if ($i_slave) $fc_run_times['render_subfields'][$i_slave] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
		}

		$tooltip_class   = ' hasTooltip';
		$display_html    = [];
		$read_more_about = Text::_('FLEXI_READ_MORE_ABOUT', true);
		foreach($item_list as $result)
		{
			$url_read_more = isset($itemIDs[$result->id]->url_read_more)
				? Text::_($itemIDs[$result->id]->url_read_more, true)
				: $read_more_about;
			$url_class = isset($itemIDs[$result->id]->url_class)
				? $itemIDs[$result->id]->url_class
				: 'relateditem';

			// a. Replace some custom made strings
			$item_url = Route::_(FlexicontentHelperRoute::getItemRoute($result->slug, $result->categoryslug, 0, $result));
			$item_title_escaped = htmlspecialchars($result->title, ENT_COMPAT, 'UTF-8');

			$tooltip_title = flexicontent_html::getToolTip($url_read_more, $item_title_escaped, $translate=0, $escape=0);
			$item_tooltip = ' class="'.$url_class.$tooltip_class.'" title="'.$tooltip_title.'" ';

			$display_text = $displayway ? $item_title_escaped : (int) $result->id;
			$display_text = !$addlink ? $display_text : '<a href="'.$item_url.'"'.($addtooltip ? $item_tooltip : '').' >' .$display_text. '</a>';

			if (!empty($result->fc_noaccess))
			{
				$result->ri_url  = $item_url;
				$result->ri_html = $pretext . '<a href="' . $item_url . '" class="' . $url_class . ' fc_noaccess">' . $item_title_escaped . '</a>' . $posttext;
				$display_html[] = $result->ri_html;
				continue;
			}

			$curr_relitem_html = $relitem_html;
			$curr_relitem_html = str_replace('__item_url__', $item_url, $curr_relitem_html);
			$curr_relitem_html = str_replace('__item_title_escaped__', $item_title_escaped, $curr_relitem_html);
			$curr_relitem_html = str_replace('__item_tooltip__', $item_tooltip, $curr_relitem_html);
			$curr_relitem_html = str_replace('__display_text__', $display_text, $curr_relitem_html);

			// b. Replace item properties, e.g. {item->id}, (item->title}, etc
			$null_field = null;
			// An HTML template, not a query
			$_item_pros = true;
			$_can_cache = null;
			FlexicontentFields::doQueryReplacements($curr_relitem_html, $null_field, $result, $_item_pros, $_can_cache, false);

			// c. Replace HTML display of various item fields
			$err_mssg = 'Cannot replace field: "%s" because it is of not allowed field type: "%s", which can cause loop or other problem';
			foreach($custom_field_names as $i => $custom_field_name)
			{
				$_field = $result->fields[$custom_field_name] ?? false;

				$custom_field_display = '';
				if (isset($disallowed_fieldnames[$custom_field_name]))
				{
					$custom_field_display = sprintf($err_mssg, $custom_field_name, @ $_field->field_type);
				}
				elseif ($_field)
				{
					/**
					 * Check if field should be rendered as array because it is a field of a group, and we also have a value-order
					 */
					$display_var   = $custom_field_methods[$i] ? $custom_field_methods[$i] : 'display';
					$renderAsArray = $options && isset($options->fieldsOfGroup[$_field->id]) && isset($options->valueOrder);

					$custom_field_display = $renderAsArray
						? ($_field->{$display_var}[$options->valueOrder] ?? '')
						: ($_field->{$display_var} ?? '');
				}

				$curr_relitem_html = str_replace($custom_field_reps[$i], $custom_field_display, $curr_relitem_html);
			}

			$result->ri_url  = $item_url;
			$result->ri_html = $pretext . $curr_relitem_html . $posttext;
			$display_html[] = $result->ri_html;
		}

		// Return item list data array
		$return_items_array = isset($options->return_items_array) ? (int) $options->return_items_array : 0;
		if ($return_items_array)
		{
			return $item_list;
		}

		// Return item list HTML
		else
		{
			$display_html = implode($separatorf, $display_html);
			return $display_html
				? $opentag . $display_html . $closetag
				: '';
		}
	}





	// **********************************************
	// Helper methods for handling runtime statistics
	// **********************************************

	static function getFieldRenderTimes( &$fields_render_total=0 )
	{
		global $fc_run_times;
		$fields_render = array();

		$inline_css_val = 'float:left !important; display:inline-block !important;';
		$inline_css_lbl = 'float:left !important; display:inline-block !important; margin-left:8px !important; min-width:100px; text-align:left !important;';
		foreach ($fc_run_times['render_field'] as $field_type => $field_msecs)
		{
			// Total rendering time of fields
			$fields_render_total += $field_msecs;

			// Create Log a message about current field rendering time
			$fld_msg =
				'<span class="flexi value" style="'.$inline_css_val.'">'. sprintf("%.3f s",$field_msecs/1000000) .'</span>'.
				'<span class="flexi label" style="'.$inline_css_lbl.'">'.$field_type.'</span>'
				;
			// Check if field rendered other fields as part of it's display
			if ( isset($fc_run_times['render_subfields'][$field_type]) ) {
				$fld_msg .= " <small> - Field rendered other fields. Time was (retrieval+render)= ";
				$fld_msg .= sprintf("%.3f s", $fc_run_times['render_subfields'][$field_type]/1000000).'</small>';
			}
			$fields_render[] = $fld_msg;
		}
		return $fields_render;
	}


	static function getFilterCreationTimes( &$filters_creation_total=0 )
	{
		global $fc_run_times;
		$filters_creation = array();

		if ( isset($fc_run_times['create_filter_init']) ) {
			$filters_creation_total += $fc_run_times['create_filter_init'];
		}
		$inline_css_val = 'float:left !important; display:inline-block !important;';
		$inline_css_lbl = 'float:left !important; display:inline-block !important; margin-left:8px !important; min-width:100px !important; text-align:left !important;';
		foreach ($fc_run_times['create_filter'] as $field_type => $filter_msecs)
		{
			// Total creation time of filters
			$filters_creation_total += $filter_msecs;

			// Create Log a message about current filter creation time
			$fld_msg =
				'<span class="" style="'.$inline_css_val.'">'. sprintf("%.3f s",$filter_msecs/1000000) .'</span>'.
				'<span class="flexi label" style="'.$inline_css_lbl.'">'.$field_type.'</span>'.
				'<span class="" style="'.$inline_css_val.' min-width:200px;">'.$fc_run_times['create_filter_type'][$field_type].'</span>'
				;

			$filters_creation[] = $fld_msg;
		}
		return $filters_creation;
	}


	/**
	 * Get all field groups and their fields
	 *
	 * @return object|null
	 * @since  3.0.0
	 */
	static function getFieldsPerGroup()
	{
		static $groupInfo = null;
		if ($groupInfo !== null) return $groupInfo;

		$db    = FLEXI_J40GE ? Factory::getContainer()->get(DatabaseInterface::class) : Factory::getContainer()->get(DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select('f.*')
			->from($db->quoteName('#__flexicontent_fields', 'f'))
			->where('f.published = 1')
			->where('f.field_type = ' . $db->quote('fieldgroup'));
		$fieldGroups = $db->setQuery($query)->loadObjectList('id');

		$fieldsIdToFieldName = $db->setQuery($db->getQuery(true)
			->select('id, name')
			->from($db->quoteName('#__flexicontent_fields'))
		)->loadObjectList('id');

		$fields_by_groupId        = [];
		$fieldId_to_groupId_map   = [];
		$fieldname_to_groupId_map = [];

		foreach($fieldGroups as $fieldGroup_fieldId => $fieldGroup_field)
		{
			/**
			 * Parse parameters to get the fields that belong to this field group
			 * Also translate the label of the field group
			 */
			$fieldGroup_field->parameters = new Registry($fieldGroup_field->attribs);
			$fieldGroup_field->label      = Text::_($fieldGroup_field->label);

			$fieldIds = $fieldGroup_field->parameters->get('fields', []) ?: [];
			$fieldIds = is_array($fieldIds) ? $fieldIds : preg_split("/[\|,]/", $fieldIds);

			foreach ($fieldIds as $groupedFieldId)
			{
				$groupedFieldName = $fieldsIdToFieldName[$groupedFieldId]->name ?? null;
				$fields_by_groupId[$fieldGroup_fieldId][]    = $groupedFieldId;
				$fieldId_to_groupId_map[$groupedFieldId]     = $fieldGroup_fieldId;
				$fieldname_to_groupId_map[$groupedFieldName] = $fieldGroup_fieldId;
			}
		}

		$groupInfo = (object) [
			'grps'         => $fieldGroups,
			'grp_to_field' => $fields_by_groupId,
			'field_to_grp' => $fieldId_to_groupId_map,
			'fName_to_grp' => $fieldname_to_groupId_map,
		];

		return $groupInfo;
	}



	/**
	 * Method to get a basic display for fields value data of an item view
	 *
	 * $field->raw_values    (Array of raw unserialized values)
	 * $field->basic_texts   (Array of basic textual display of values)
	 *
	 * @param 	object    $item      the item object of the item component view
	 * @param 	array     $fields    the fields of the item
	 */
	public static function getBasicFieldData($item, $fields)
	{
		foreach ($fields as $fn => $field)
		{
			$field->raw_values  = array();
			$field->basic_texts = array();

			if ($field->iscore)
			{
				$v = $item->$fn;

				$field->raw_values = $v;

				if ($field->field_type === 'type')
				{
					$v = $item->type_id;

					$field->raw_values  = $v;
					$field->basic_texts = \Joomla\CMS\Language\Text::_($item->$fn);
				}
				elseif ($field->field_type === 'createdby' || $field->field_type === 'modifiedby')
				{
					$field->raw_values  = $v;
					$field->basic_texts = $field->field_type === 'createdby' ? $item->author : $item->modifier;
				}
				elseif ($field->field_type === 'state')
				{
					$v = $item->$fn;

					$state_names = array(
						1=>\Joomla\CMS\Language\Text::_('FLEXI_PUBLISHED'), -5=>\Joomla\CMS\Language\Text::_('FLEXI_IN_PROGRESS'), 0=>\Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISHED'),
						-3=>\Joomla\CMS\Language\Text::_('FLEXI_PENDING'), -4=>\Joomla\CMS\Language\Text::_('FLEXI_TO_WRITE'),
						2=>\Joomla\CMS\Language\Text::_('FLEXI_ARCHIVED'), -2=>\Joomla\CMS\Language\Text::_('FLEXI_TRASHED'),
					);

					$field->raw_values  = $v;
					$field->basic_texts = isset($state_names[$v]) ? $state_names[$v] : \Joomla\CMS\Language\Text::_('FLEXI_UNKNOWN');
				}
				else
				{
					$v = $item->$fn;

					$field->raw_values = $v;
				}
			}

			else
			{
				$field->raw_values = isset($item->fieldvalues[$field->id]) ? $item->fieldvalues[$field->id] : array();

				// Safely unserialize
				foreach ($field->raw_values as $i => $v)
				{
					$_v = flexicontent_db::unserialize_array($v, $force_array = true, $force_value = false);
					if ($_v !== false)
					{
						$field->raw_values[$i] = $_v;
					}
				}

				if (in_array($field->field_type, array('select', 'selectmultiple', 'radio', 'radioimage', 'checkbox', 'checkboximage')))
				{
					if (empty($field->parameters))
					{
						FlexicontentFields::loadFieldConfig($field, $item);
					}

					$field->elements = isset($field->elements)
						? $field->elements
						: FlexicontentFields::indexedField_getElements($field, $item);
					$field->basic_texts = array();

					foreach ($field->raw_values as $i => $v)
					{
						if (is_array($v))
						{
							foreach($v as $ii => $vv)
							{
								$field->basic_texts[$fn][$vv] = $field->elements[$vv]->text;
							}
						}
						else
						{
							$field->basic_texts[$fn][$v] = $field->elements[$v]->text;
						}
					}
				}
			}

			/*echo '<pre> <h2>' . $fn . '</h2> <h4>' . $field->field_type . '</h4>';
			print_r(!empty($field->basic_texts) ? $field->basic_texts : $field->raw_values);
			echo '</pre>';*/
		}
	}


	/**
	 * Method to get a basic display for filters value data of a category view
	 *
	 * $filter->raw_values    (Array of filter values filtered via STRING)
	 * $filter->basic_texts   (Array of basic textual display of values)
	 *
	 * @param 	object    $category   the category object of the category component view
	 * @param 	array     $filters    the filters of the category-based view
	 */
	public static function getBasicFilterData($category, $filters)
	{
		$jinput = \Joomla\CMS\Factory::getApplication()->getInput();

		foreach ($filters as $fn => $filter)
		{
			$fn = $filter->name;

			$filter->raw_values  = array();
			$filter->basic_texts = array();

			$vals = $jinput->get('filter_' . $filter->id, null, 'raw');

			if (!is_array($vals))
			{
				if (strlen($vals ?? ''))
				{
					$vals = array($vals);
				}
				else
				{
					continue;
				}
			}

			// Sanitize user submitted input ... and ... remove empty zero length values and empty arrays
			$safe_vals = self::cleanArray($vals, 'STRING', 3);

			if (!is_array($safe_vals) && !strlen($safe_vals))
			{
				continue;
			}

			$filter->raw_values = $safe_vals;

			if ($filter->field_type === 'state')
			{
				$state_names = array(
					1=>\Joomla\CMS\Language\Text::_('FLEXI_PUBLISHED'), -5=>\Joomla\CMS\Language\Text::_('FLEXI_IN_PROGRESS'), 0=>\Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISHED'),
					-3=>\Joomla\CMS\Language\Text::_('FLEXI_PENDING'), -4=>\Joomla\CMS\Language\Text::_('FLEXI_TO_WRITE'),
					2=>\Joomla\CMS\Language\Text::_('FLEXI_ARCHIVED'), -2=>\Joomla\CMS\Language\Text::_('FLEXI_TRASHED'),
				);


				foreach($safe_vals as $v)
				{
					$filter->basic_texts = array($v => (isset($state_names[$v]) ? $state_names[$v] : \Joomla\CMS\Language\Text::_('FLEXI_UNKNOWN')));
				}
			}

			elseif (in_array($filter->field_type, array('select', 'selectmultiple', 'radio', 'radioimage', 'checkbox', 'checkboximage')))
			{
				$_item = null;

				$filter->elements = isset($filter->elements)
					? $filter->elements
					: FlexicontentFields::indexedField_getElements($filter, $_item);
				$filter->basic_texts = array();

				foreach ($safe_vals as $i => $v)
				{
					if (isset($filter->elements[$v]))
					{
						$filter->basic_texts[$v] = $filter->elements[$v]->text;
					}
				}
			}

			/*echo '<pre> <h2>' . $fn . '</h2> <h4>' . $filter->field_type . '</h4>';
			print_r(!empty($filter->basic_texts) ? $filter->basic_texts : $filter->raw_values);
			echo '</pre>';*/
		}
	}

	static function cleanArray($value, $validation = 'STRING', $max_depth = 10)
	{
		static $depth = 0;
		static $noHtmlFilter = null;

		/*
		 * Do not allow = , just for beging safer, in case someone output this as HTML tag property without encoding it,
		 * a combination of = and quotes is unsafe ...
		 */

		if ($noHtmlFilter === null)
		{
			$noHtmlFilter = \Joomla\CMS\Filter\InputFilter::getInstance();
		}

		if (!is_array($value))
		{
			$value = $noHtmlFilter->clean($value, $validation);
			$value = str_replace('=', '', $value);

			return strlen($value) ? $value : '';
		}
		elseif ($depth <= $max_depth)
		{
			++$depth;

			foreach ($value as $i => $v)
			{
			  $v = self::cleanArray($v, $validation, $max_depth);

				if (is_array($v) || strlen($v))
				{
					$value[$i] = $v;
				}
				else
				{
					unset($value[$i]);
				}

			}

			--$depth;

			return count($value) ? $value : '';
		}
		else
		{
			return '';
		}
	}
}
