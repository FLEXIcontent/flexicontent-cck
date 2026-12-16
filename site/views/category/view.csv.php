<?php
/**
 * @version 1.5 stable $Id: view.html.php 1959 2014-09-18 00:15:15Z ggppdk $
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


/**
 * HTML View class for the Category View
 *
 * @package Joomla
 * @subpackage FLEXIcontent
 * @since 1.0
 */
class FlexicontentViewCategory extends \Joomla\CMS\MVC\View\HtmlView
{
	/**
	 * Creates the page's display
	 *
	 * @since 1.0
	 */
	function display( $tpl = null )
	{
		$start_microtime = microtime(true);
		$max_execution_time = (int) ini_get('max_execution_time');
		$item_count = 0;

		// Initialize framework variables
		$app      = \Joomla\CMS\Factory::getApplication();
		$jinput   = $app->input;
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$aid      = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);

		// Get model
		$model  = $this->getModel();
		if ($app->isClient('site'))
		{
			// Use the same matching menu settings and locked filters as the HTML view.
			$model->mergeMenuParams = true;
		}

		// Get the category, loading category data and doing parameters merging
		$category = $this->get('Category');

		if ($app->isClient('site') && !flexicontent_html::canExportCsv($category->id ?? 0))
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR'), 403);
		}

		// Get category parameters as VIEW's parameters (category parameters are merged parameters in order: layout(template-manager)/component/ancestors-cats/category/author/menu)
		$params   = $category->parameters;


		/**
		 * Get configuration parameters
		 * For backend this is component parameters only
		 * For frontend this category parameters as VIEW's parameters (category parameters are merged parameters in order: layout(template-manager)/component/ancestors-cats/category/author/menu)
		 */
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$params  = $app->isClient('administrator')
			? $cparams
			: $model->getCategory()->parameters;

		// Check if CSV export button is enabled for current view
		$show_csvbutton = $app->isClient('administrator')
			? $params->get('show_csvbutton_be', 0)
			: $params->get('show_csvbutton', 0) ;

		if (!$show_csvbutton)
		{
			die('CSV export not enabled for this view');
		}

		$field_sep = (string) $cparams->get('csv_export_field_sep', ',');
		$this->csvSeparator = $field_sep;

		// Check if current view is filtered by item type
		$filter_type    = $model->getState('filter_type');
		$csv_header     = $app->isClient('administrator') ? (int) $model->getState('csv_header') : (int) $cparams->get('csv_export_header', 1);
		$csv_raw_export = $app->isClient('administrator') ? (int) $model->getState('csv_raw_export') : 0;
		$csv_all_fields = $app->isClient('administrator') ? (int) $model->getState('csv_all_fields') : 0;
		$err_count      = 0;
		$csv_header     = $csv_header === -1 ? (int) $cparams->get('csv_export_header', 1) : $csv_header;

		if (!$filter_type && $app->isClient('administrator'))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CSV_EXPORT_PLEASE_FILTER_BY_TYPE'), 'warning');
			$app->redirect($this->_getSafeReferer());
		}

		if (!$csv_header && $app->isClient('administrator'))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('Please select Field name or Field label as header row.'), 'warning');
			$err_count++;
		}

		if (!$csv_raw_export && $app->isClient('administrator'))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('Please select to export values according to field configuration or to export raw values.'), 'warning');
			$err_count++;
		}

		if (!$csv_all_fields && $app->isClient('administrator'))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('Please select to export all fields or only configured fields'), 'warning');
			$err_count++;
		}

		if ($err_count)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('(Set this inside filters slider)'), 'warning');
			$app->redirect($this->_getSafeReferer());
		}

		// Map of CORE to item properties
		$core_props = array(

			// Core fields (Having field property 'iscore': 1)
			'title'        => 'title',
			'created_by'   => 'author',
			'modified_by'  => 'modifier',
			'created'      => 'created',
			'modified'     => 'modified',
			
			// Core-property fields (Having field type: 'coreprops')
			'id'           => 'id',
			'access'       => 'access',
			'alias'        => 'alias',
			'lang'         => 'language',
			'language'     => 'language',
			'category'     => 'catid',
			'created_by_alias' => 'created_by_alias',
			'publish_up'   =>'publish_up',
			'publish_down' =>'publish_down',
		);

		$has_pro       = \Joomla\CMS\Plugin\PluginHelper::isEnabled($extfolder = 'system', $extname = 'flexisyspro');
		$export_all_be = $has_pro && $app->isClient('administrator') && $jinput->getCmd('items_set', '') === 'all';

		if ($export_all_be)
		{
			// Create plugin instance
			$className   = 'plg' . ucfirst($extfolder) . $extname;
			$dispatcher  = JEventDispatcher::getInstance();
			$plg_db_data = \Joomla\CMS\Plugin\PluginHelper::getPlugin($extfolder, $extname);

			$plg = new $className($dispatcher, array(
				'type'   => $extfolder,
				'name'   => $extname,
				'params' => $plg_db_data->params,
			));

			if (!method_exists($plg, 'getItemsSet'))
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_PRO_VERSION_OUTDATED'), 'warning');
				$app->redirect($this->_getSafeReferer());
			}
		}


		/**
		 * Get first set of items
		 */
		if ($export_all_be)
		{
			$items = $plg->getItemsSet($model, $_init = true);
		}
		else
		{
			$limit = $jinput->get('limit', $model->getState('limit'));
			$limit = $limit > 5000 ? 5000 : $limit;
			$jinput->set('limit', $limit);
			$model->setState('limit', $limit);
			$items = $model->getData();
		}

		// Get custom fields and load their values
		$_vars = null;
		FlexicontentFields::getItemFields($items, $_vars, $_view = 'category', $aid);
		

		/**
		 * Find fields that will be added to CSV export
		 */

		$total_fields = 0;
		$item0        = reset($items);
		
		foreach ($item0->fields ?? array() as $field)
		{
			FlexicontentFields::loadFieldConfig($field, $item0);

			$is_coreprops_form_field = $field->field_type === 'coreprops' && substr($field->name, 0 , 5) === 'form_';
			$include_in_csv_export = (int) $field->parameters->get('include_in_csv_export', 0);
			// A "core properties" field named form_* places a part of the item form (categories, meta data ...): it has no
			// value of its own, so it is never a column of the export, also when it is marked for export
			$include_in_csv_export = $is_coreprops_form_field ? 0 : ($csv_all_fields !== 2 ? $include_in_csv_export : 1);

			if (!$include_in_csv_export)
			{
				continue;
			}

			$total_fields++;
		}

		// Abort if no fields were configured for CSV export
		// An empty listing has no first item from which to derive the header.
		if ($item0 && $total_fields === 0)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CSV_EXPORT_ZERO_FIELDS_CONFIGURED_FOR_CSV_EXPORT'), 'warning');
			$app->redirect($this->_getSafeReferer());
		}



		/**
		 * 1. Output HTTP HEADERS
		 */

		@ob_end_clean();
		header("Pragma: no-cache");
		header("Cache-Control: no-cache");
		header("Expires: Mon, 26 Jul 1997 05:00:00 GMT");
		header('Content-Encoding: UTF-8');
		header('Content-type: text/csv; charset=UTF-8');
		header('Content-Disposition: attachment; filename=EXPORT-'.rand().'.csv');
		//header("Content-Transfer-Encoding: binary");
		echo "\xEF\xBB\xBF"; // UTF-8 BOM


		/**
		 * 2. Output HEADERS row
		 */
		 
		$delim = '';

		foreach ($item0->fields ?? array() as $field)
		{
			$is_coreprops_form_field = $field->field_type === 'coreprops' && substr($field->name, 0 , 5) === 'form_';
			$include_in_csv_export = (int) $field->parameters->get('include_in_csv_export', 0);
			$include_in_csv_export = $is_coreprops_form_field ? 0 : ($csv_all_fields !== 2 ? $include_in_csv_export : 1);

			if (!$include_in_csv_export)
			{
				continue;
			}

			echo $delim . $this->_encodeCSVField($csv_header === 1 ? $field->label : $field->name);
			$delim = $field_sep;
			$total_fields++;
		}
		echo "\n";


		// Try to create CSV export with all items
		$limitstart = 0;
		$limit      = 2000;
		
		$model->setState('limit', $limit);

		/**
		 * 3. Output data rows
		 */
		while (!empty($items))
		{
			$item_count += count($items);

			foreach($items as $item)
			{
				// An item that the list shows although the visitor may not view it ("Unauthorised items: Show") is not exported:
				// the export gives field values, and those belong to the item view
				if ($app->isClient('site') && isset($item->has_access) && !$item->has_access)
				{
					$item_count--;
					continue;
				}

				// Zero unneeded search index text
				$item->search_index = '';

				$delim = '';

				foreach($item0->fields as $field_name => $field)
				{
					$is_coreprops_form_field = $field->field_type === 'coreprops' && substr($field->name, 0 , 5) === 'form_';
					$include_in_csv_export = (int) $field->parameters->get('include_in_csv_export', 0);
					$include_in_csv_export = $is_coreprops_form_field ? 0 : ($csv_all_fields !== 2 ? $include_in_csv_export : 1);

					$csv_strip_html = (int) $field->parameters->get('csv_strip_html', 0);

					if (!$include_in_csv_export)
					{
						continue;
					}

					// Render field's CSV display
					elseif ($include_in_csv_export === 2)
					{
						FlexicontentFields::getFieldDisplay($items, $field->name, $values = null, $method = 'csv_export');
					}

					echo $delim;
					$delim = $field_sep;
					$vals = '';

					// Raw exports must enforce the same field view access as rendered output.
					// The delimiter is already emitted, so denied fields keep an empty CSV cell.
					if (empty($field->has_access))
					{
						continue;
					}

					// CASE 1: RENDERED value display !
					if ($include_in_csv_export === 2)
					{
						// Check that field created a non-empty 'display' property named: "csv_export"
						$vals = isset($item->onDemandFields[$field->name]->csv_export)
							? $item->onDemandFields[$field->name]->csv_export
							: '';

						// Smart strip HTML tags without cutting the text
						if ($csv_strip_html)
						{
							$vals = flexicontent_html::striptagsandcut($vals);
						}
					}

					// CASE 2: CORE properties (special case), TODO: Implement this as "RENDERED value display" (and make it default output for them ?)
					elseif ($field->iscore && isset($core_props[$field_name]))
					{
						if ($csv_raw_export === 2 && isset($item->$field_name))
						{
							$vals = $item->$field_name;
						}
						else
						{
							$prop = $core_props[$field_name];
							$vals = $item->$prop;
						}
					}

					elseif ($field->field_type === 'coreprops' && $include_in_csv_export === 1)
					{
						$props_type = $field->parameters->get('props_type', '');
						$prop = isset($core_props[$props_type]) ? $core_props[$props_type] : $props_type;
						$vals = isset($item->$prop) ? $item->$prop : '';
					}

					// CASE 3: RAW value display !
					elseif (isset($item->fieldvalues[$field->id]))
					{
						$vals = array();

						foreach ($item->fieldvalues[$field->id] as $v)
						{
							$vals[] = is_array($v) ? implode(' | ', $v) : $v;
						}
					}

					try {
						if (is_array($vals))
							echo $this->_encodeCSVField( implode(', ', $vals ) );
						else
							echo $this->_encodeCSVField( $vals );
					} catch (\Throwable $e) {
						echo '';
					}
				}

				echo "\n";
			}

			/**
			 * Get time spent so far and break if near max_executime time
			 */
			$elapsed_seconds = microtime(true) - $start_microtime;

			if ($max_execution_time && $elapsed_seconds > 3 * $max_execution_time / 4)
			{
				// Message cannot be set when using jexit() ...
				//$app->enqueueMessage('Exported ' . $item_count . ' items. <br> 3/4 of max execution time ' . $max_execution_time . ' reached before exporting all items.', 'warning');
				break;
			}

			/**
			 * Get next set of items from the model
			 */
			$items = $export_all_be
				? $plg->getItemsSet($model)
				: array();

			// Get custom fields and load their values
			$_vars = null;
			FlexicontentFields::getItemFields($items, $_vars, $_view = 'category', $aid);
		}
		
		if (!count($items))
		{
			// Message cannot be set when using jexit() ...
			//$app->enqueueMessage('Exported all items' ), 'warning');
		}

		// Need to exist here !! to avoid any other output
		jexit();
	}


	protected $csvSeparator = ',';

	protected function _encodeCSVField($string)
	{
		$string = (string) $string;

		// A spreadsheet runs a cell that starts with one of these characters as a formula: mark it as text. Plain numbers are left as they are
		if ($string !== '' && strpbrk($string[0], "=+-@\t\r") !== false && !is_numeric($string))
		{
			$string = "'" . $string;
		}

		if (($this->csvSeparator !== '' && strpos($string, $this->csvSeparator) !== false) || strpos($string, '"') !== false || strpos($string, "\n") !== false || strpos($string, "\r") !== false)
		{
			$string = '"' . str_replace('"', '""', $string) . '"';
		}

		//return mb_convert_encoding($string, 'UTF-16LE', 'UTF-8');
		return $string;
	}


	protected function _getSafeReferer()
	{
		// Get safe referer in case we abort
		$referer = !empty($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : null;
		return flexicontent_html::is_safe_url($referer)
			? $referer
			: \Joomla\CMS\Uri\Uri::base();
	}
}
