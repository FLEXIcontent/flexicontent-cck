<?php

/**
 * @package         FLEXIcontent Pro
 * @version         3.3
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2018, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

declare(strict_types=1);

defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Access\Access;
use Joomla\CMS\Cache\Cache;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailHelper;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;
use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;

if (is_file(JPATH_ADMINISTRATOR . '/components/com_flexicontent/defineconstants.php'))
{
	require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/defineconstants.php';
}

/**
 * System plugin: FLEXIcontent pro tasks
 */
class PlgSystemFlexisyspro extends CMSPlugin
{
	public array $task_callable = ['collaborate_form', 'collaborate_email'];

	public string $extension = 'com_flexicontent';

	public Registry $cparams;

	protected $autoloadLanguage = false;

	protected $app;

	protected $db;

	/**
	 * Constructor
	 */
	public function __construct(&$subject, array $config = [])
	{
		parent::__construct($subject, $config);

		static $languageLoaded = false;

		if (!$this->autoloadLanguage && $languageLoaded === false)
		{
			try
			{
				$this->loadLanguage('plg_system_flexisyspro', JPATH_ADMINISTRATOR);
			}
			catch (\Throwable $e)
			{
				// ignore language load errors
			}

			$languageLoaded = true;
		}

		$this->extension = 'com_flexicontent';
		$this->db        = Factory::getDbo();

		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['enabled', 'params']))
			->from($this->db->quoteName('#__extensions'))
			->where($this->db->quoteName('element') . ' = ' . $this->db->quote('com_flexicontent'))
			->where($this->db->quoteName('type') . ' = ' . $this->db->quote('component'));
		$this->db->setQuery($query);
		$component = $this->db->loadObject();

		$this->cparams = $component && $component->enabled ? new Registry($component->params) : new Registry();
		$this->initialize();
	}


	/**
	 * Joomla initialized, but component has not been decided yet, this is good place to some actions regardless of component
	 * OR to make early redirections OR to alter variables used to do routing (deciding the component that will be executed)
	 *
	 * @access public
	 * @return boolean
	 */
	/*public function onAfterInitialise()
	{
	}*/


	/**
	 * Joomla initialized, and component has been decided, and component's optional request (URL) variables have been set (e.g. those set via the menu item)
	 * this is good place to make redirections needing the component's optional request variables, and to calculate data that are globally needed
	 *
	 * @access public
	 * @return boolean
	 */
	/*public function onAfterRoute()
	{
	}*/


	/**
	 * After component has created its output, this is good place to make global replacements
	 *
	 * @access public
	 * @return boolean
	 */
	public function onAfterRender()
	{
		/**
		 * Do replacements at this event, we have already created the field's HTML at an earlier event
		 * because during this event, it is too late to add CSS / JS to Document's head
		 */

		if ($this->params->get('replace_fields', 1) || $this->params->get('replace_items', 1) || $this->params->get('replace_links', 1))
		{
			$this->doReplacementsInResponse(1);
			/*
			//$this->doReplacementsInResponse(-1);
			$replacements_count = $this->doReplacementsInResponse(1);

			// Do not do 2nd level replacements as this may trigger an error: WebAssetManager is locked, you came late
			if ($replacements_count)
			{
				$this->doReplacementsInResponse(-1);
				$replacements_count = $this->doReplacementsInResponse(1);
			}*/
		}

		/**
		 * SAMPLE CODE: Make script blocks HTML compliant having their code inside <![CDATA[...//]>
		 */
		// $app = Factory::getApplication();
		// $html = $app->getBody();

		// We will add CDATAcomment event this everywhere even to script that are file links
		//$html = preg_replace('#<script([^>])*>#', "\n".'$0'."\n".'// <![CDATA['."\n", $html);
		//$html = str_replace('</script>', "\n".'// ]]>'."\n".'</script>', $html);

		//$app->setBody($html);

		return true;
	}


	/**
    * Implements FIELD and ITEM and LINK replacements, allowing:
    *  - 'rendered display' of any field(s)
    *  - 'rendered display' of any item(s)
    *  - item or category links
    * to be placed anywhere inside the joomla response HTML, formats are:
    *
    * {flexi_field:%fieldname%  item:%item_id%  method:%method_name%}
    *     e.g. {flexi_field:field29  item:117}
    *     e.g. {flexi_field:field29  item:117  method:display}
    *
    * {flexi_field:%fieldid%   item:[%item_id% | current]   method:%method_name%}
    *     e.g. {flexi_field:29  item:117      method:display}
    *     e.g. {flexi_field:29  item:current  method:display}
    *
    * {flexi_item:%itemid%  ilayout:%template_name%}
    *     e.g. {flexi_item:4444  ilayout:mydefault}
    *
    * {flexi_item:profile  user:%user_id%  ilayout:%template_name%}
    *     e.g. {flexi_item:profile  user:137  ilayout:mydefault}    // this is user profile item of user no 137
    *
    * {flexi_item:profile  author_of:[%item_id% | current]  ilayout:%template_name%}
    *     e.g. {flexi_item:profile  author_of:441  ilayout:mydefault}    // this is user profile item of user that has authored item no 441
    *     e.g. {flexi_item:profile  author_of:current}           // this is user profile item of user that has authored currently viewed item (current view should be item view)
    *
    * {flexi_link:[item | cat]  [id | alias | title]:id_or_title  linktext:[_title_|_noclose_]}
    *
    *  EXAMPLE of links using title as linktext
    *     e.g.{flexi_link:cat   id:38   linktext:_title_}   // <a href="cat_38_url">Category title</a>
    *     e.g.{flexi_link:item  id:577  linktext:_title_}   // <a href="item_577_url">Item title</a>
    *
    *  EXAMPLE of links using custom HTML as linktext
    *     e.g.{flexi_link:item  id:577  linktext:_noclose_} Some HTML {/flexi_link}  // <a href="item_577_url"> Some HTML </a>
    *
    *  EXAMPLE of links using custom text as linktext
    *     e.g.{flexi_link:item  id:577  linktext:"Some custom text"}   // <a href="item_577_url">Some custom text</a>
    *
    *  EXAMPLE of links created by title
    *     e.g.{flexi_link:item  title:"Title of item 577"}   // <a href="item_577_url">Item title</a>
    *     e.g.{flexi_link:cat  title:"Title of category 38"}   // <a href="cat_38_url">Category title</a>
    *
    * @access   public
    * @return   INT        Number of replacements done
	  * @since 1.0.0
    */
	public function doReplacementsInResponse($replace = 1, $body = null, $item_data = null)
	{
		// **************************
		// EXCLUDE some views / cases
		// **************************

		// Only execute in SITE environment
		$app = $this->app ?: Factory::getApplication();

		if ($app->isClient('administrator'))
		{
			return;
		}

		// Exclude non-html views
		try
		{
			$document = $app->getDocument();
			$docType = $document->getType();
		}
		catch (\Throwable $e)
		{
			return;
		}

		if ($docType !== 'html')
		{
			return;
		}

		// Get URL variables
		$jinput = $app->getInput();
		$option = $jinput->get('option', '', 'CMD');
		$view = $jinput->get('view', '', 'CMD');
		$task = $jinput->get('task', '', 'CMD');
		$db = $this->db ?: Factory::getDbo();

		// Exclude item edit form
		// Need to improve this to allow replacing in module position when item form is active
		$isEditForm = ($option=='com_content' && $view=='form') || ($option=='com_flexicontent' && $view=='item' && $task);

		// TODO try to do replacements only in modules when component area is displaying the item form
		if ($isEditForm)
		{
			return;
		}

		$print_logging_info = $this->cparams->get('print_logging_info');


		// FULL TEXTs of found replacements
		static $field_full_texts, $item_full_texts, $link_full_texts;
		// FULL TEXTs of PROPERTIES that customize the replacements
		static $field_prop_lists, $item_prop_lists, $link_prop_lists;

		// IDs of FIELDs or of ITEMs to be replaced or type(item/cat) of LINK
		static $field_names, $item_ids, $link_types;

		// Replacement properties for FIELDs / ITEMs / LINKs
		static $field_itemids, $field_methods;
		static $item_layouts;
		static $link_target_ids, $link_texts;

		// Rendered FIELDs / ITEMs HTML to be used for replacing the matched replacements
		static $field_html, $item_html, $link_html;



		/**
		 * SECOND call: Replace the replacement code with the rendered field's display
		 */
		if ($replace === 1)
		{
			/**
			 * Replace fields in page's HTML
			 */
			if (!empty($field_full_texts) && $this->params->get('replace_fields', 1))
			{
				if ($print_logging_info) { global $fc_run_times; $start_microtime = microtime(true); }

				$html = method_exists($app, 'getBody') ? $app->getBody() : '';

				if ($body !== null)
				{
					$html = $body;
				}

				foreach ($field_full_texts as $i => $full_text)
				{
					$item_id = $field_itemids[$i];
					$field_name = $field_names[$i];
					$method = isset($field_methods[$i]) ? $field_methods[$i] : 'display';

					if (isset($field_html[$item_id][$field_name][$method]))
					{
						$html = str_replace($full_text, $field_html[$item_id][$field_name][$method], $html);
					}
					else
					{
						$html = $this->params->get('debug_replacements', 1)
							? str_replace($full_text, 'REPLACEMENT NOT FOUND: <pre>' . $full_text . '</pre>', $html)
							: str_replace($full_text, '', $html);
					}
				}

				if (!$body && method_exists($app, 'setBody'))
				{
					$app->setBody($html);
				}

				if ($print_logging_info) @$fc_run_times['global_replacements_pass2'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}



			/**
			 * Replace items in page's HTML
			 */
			if (!empty($item_full_texts) && $this->params->get('replace_items', 1))
			{
				if ($print_logging_info) { global $fc_run_times; $start_microtime = microtime(true); }

				$html = method_exists($app, 'getBody') ? $app->getBody() : ($body ?: '');

				foreach ($item_full_texts as $i => $full_text)
				{
					$item_id = $item_ids[$i];
					$item_layout = $item_layouts[$i];

					if (isset($item_html[$item_id][$item_layout]))
					{
						$html = str_replace($full_text, $item_html[$item_id][$item_layout], $html);
					}
					else
					{
						$html = $this->params->get('debug_replacements', 1)
							? str_replace($full_text, 'REPLACEMENT NOT FOUND: <pre>' . $full_text . '</pre>', $html)
							: str_replace($full_text, '', $html);
					}
				}

				if (!$body && method_exists($app, 'setBody'))
				{
					$app->setBody($html);
				}

				if ($print_logging_info) @$fc_run_times['global_replacements_pass2'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}



			/**
			 * Replace links in page's HTML
			 */
			if (!empty($link_full_texts) && $this->params->get('replace_links', 1))
			{
				if ($print_logging_info) { global $fc_run_times; $start_microtime = microtime(true); }

				$html = method_exists($app, 'getBody') ? $app->getBody() : ($body ?: '');

				foreach ($link_full_texts as $i => $full_text)
				{
					if (isset($link_html[$full_text]))
					{
						$html = str_replace($full_text, $link_html[$full_text], $html);
					}
					else
					{
						$html = $this->params->get('debug_replacements', 1)
							? str_replace($full_text, 'REPLACEMENT NOT FOUND: <pre>' . $full_text . '</pre>', $html)
							: str_replace($full_text, '', $html);
					}
				}

				// Replace link close tag
				$html = preg_replace('#{/flexi_(link)}#ui', '</a>', $html);

				if (!$body && method_exists($app, 'setBody'))
				{
					$app->setBody($html);
				}


				if ($print_logging_info) @$fc_run_times['global_replacements_pass2'] += round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
			}

			// Return number of replacements that may have added new replacements code (aka do not include link replacements)
			return count($field_full_texts) + count($item_full_texts);
		}
		
		$field_full_texts = $item_full_texts = $link_full_texts = array();



		/**
		 * FIRST call: Find replacements and render the fields (must be 2 step to allow adding to the CSS/JS files to the head)
		 */

		if ($print_logging_info) { global $fc_run_times; $start_microtime = microtime(true); }

		/**
		 * Get buffered document HTML
		 */
		//error_reporting(E_ALL);
		//ini_set('display_errors', 1);

		if (!$body)
		{
			if ($replace === -1)
			{
				$buffer['component'][0] = $app->getBody();
			}
			else
			{
				$buffer = $document->getBuffer();
			}
		}

		$html = $body ?: '';

		if (isset($buffer['modules']))
		{
			foreach($buffer['modules'] as &$str)
			{
				/*if ($isEditForm)
				{
					if (is_array($str)) foreach($str as &$_str)
					{
						$_str = str_ireplace("flexi_field:", "flexi_field_MODULE:", $_str);
						$_str = str_ireplace("flexi_item:", "flexi_item_MODULE:", $_str);
					}
					else
					{
						$str = str_ireplace("flexi_field:", "flexi_field_MODULE:", $str);
						$str = str_ireplace("flexi_item:", "flexi_item_MODULE:", $str);
					}
					unset($_str);  // unset loop reference variable
				}*/
				$html .= is_array($str) ? implode("", $str) : $str;
			}

			// Unset loop reference variable
			unset($str);
		}

		// Do not do replacements in component area if current view is the item form
		if (!$isEditForm && isset($buffer['component']))
		{
			foreach($buffer['component'] as &$str)
			{
				$html .= is_array($str) ? implode("", $str) : $str;
			}

			// Unset loop reference variable
			unset($str);
		}

		//$document->setBuffer($buffer);


		// ********************************************************
		// Create regular expresion for matching field replacements
		// and parse the HTML body to locate any replacements
		// ********************************************************
		//$regex_full = '/{flexi_(field|item|link)'.($isEditForm ? '_MODULE' : '').':'
		$regex_full = '/\x7Bflexi_(field|item|link):'
			. '\s*'
			. '([^\s]+)'  // field name or field id or item id or link type
			. '\s+'
			. '([^\x7D]+)'    // other properties ...
			. '\\x7D/ui'
			;

		$res  = preg_match_all($regex_full, $html, $matches);
		if (!$res) return true;
		//echo "<pre>" . print_r($matches,true) . "</pre>";

		// Do some cleaning of the matched HTML
		foreach ($matches as $k => $match_arr)
		{
			if ($k == 0) continue;

			foreach ($match_arr as $i => $match)
			{
				$matches[$k][$i] = trim(str_replace('&nbsp;',' ',$match));
			}
		}


		// *********************************************************************************
		// Parse properties of the fields to be rendered like: item id  -and- display method
		// *********************************************************************************
		//echo "<pre>"; print_r($matches); echo "</pre>";

		$full_texts    = $matches[0];
		$replace_types = $matches[1];
		$target_ids    = $matches[2];
		$target_data   = $matches[3];

		$n = 0;
		$_uniq_fltxts_ = array();

		$field_prop_lists = array();
		$item_prop_lists  = array();
		$link_prop_lists  = array();

		$field_names = array();
		$item_ids    = array();
		$link_types  = array();

		foreach($full_texts as $i => $fltxt)
		{
			// Create only 1 set of properties for every unique full text
			if ( isset($_uniq_fltxts_[$fltxt]) ) continue;
			$_uniq_fltxts_[$fltxt] = 1;

			$replace_type = $replace_types[$i];

			if (!strcasecmp($replace_type,'field'))
			{
				$field_full_texts[$n] = $full_texts[$i];
				$field_names[$n]      = $target_ids[$i];
				$field_prop_lists[$n] = $target_data[$i];
				$n++;
			}
			elseif (!strcasecmp($replace_type,'item'))
			{
				$item_full_texts[$n] = $full_texts[$i];
				$item_ids[$n]        = $target_ids[$i];
				$item_prop_lists[$n] = $target_data[$i];
				$n++;
			}
			elseif (!strcasecmp($replace_type,'link'))
			{
				$link_full_texts[$n] = $full_texts[$i];
				$link_types[$n]      = $target_ids[$i];
				$link_prop_lists[$n] = $target_data[$i];
				$n++;
			}
		}

		/*echo "<pre>" . print_r($field_full_texts,true) . "</pre>";
		echo "<pre>" . print_r($field_names,true) . "</pre>";
		echo "<pre>" . print_r($field_prop_lists,true) . "</pre>";

		echo "<pre>" . print_r($item_full_texts,true) . "</pre>";
		echo "<pre>" . print_r($item_ids,true) . "</pre>";
		echo "<pre>" . print_r($item_prop_lists,true) . "</pre>";

		echo "<pre>" . print_r($link_full_texts,true) . "</pre>";
		echo "<pre>" . print_r($link_types,true) . "</pre>";
		echo "<pre>" . print_r($link_prop_lists,true) . "</pre>";*/


		if ( count($field_full_texts) || count($item_full_texts) || count($link_full_texts) )
		{
			$filter_input = new \Joomla\CMS\Filter\InputFilter();
			$regex_properties = '/\s*'
				. '([^\s]+)'    // property name
				. '\s*:\s*'
				. '([^"\s\x7D]+|"[^"]+")\s*'  // property value
				. '/ui'
				;

			// PARSE properties for FIELD REPLACEMENTS
			if (count($field_prop_lists))
			{
				$field_itemids = array();
				$field_methods = array();
				foreach ($field_prop_lists as $p => $property_list)
				{
					preg_match_all($regex_properties, $property_list, $property_matches, PREG_SET_ORDER);
					foreach ($property_matches as $pm)
					{
						$pm[2] = str_replace('"', '', $pm[2]);
						switch ( $pm[1] )
						{
							case 'item':
								if ($pm[2]!='current')
								{
									$field_itemids[$p] = (int)$pm[2];
								}
								else
								{
									if ($view=='item')
										$field_itemids[$p] = $jinput->get('id', 0, 'INT');
									else if ($view=='category')
										$field_itemids[$p] = $jinput->get('authorid', 0, 'INT');
									else
										$field_itemids[$p] = 0;
								}
								break;
							case 'method':
								$field_methods[$p] = $filter_input->clean( htmlspecialchars_decode($pm[2]), 'CMD');
								break;
						}
					}
				}
			}


			// PARSE properties for ITEM REPLACEMENTS
			if (count($item_prop_lists))
			{
				$item_layouts = array();
				foreach ($item_prop_lists as $p => $property_list)
				{
					$item_layouts[$p] = '';
					preg_match_all($regex_properties, $property_list, $property_matches, PREG_SET_ORDER);
					foreach ($property_matches as $pm)
					{
						$pm[2] = str_replace('"', '', $pm[2]);
						switch ( $pm[1] )
						{
							case 'user':
								$item_ids[$p] = 0;
								$_item_id = (int)$pm[2];
								$query = "SELECT author_basicparams, author_catparams"
									." FROM #__flexicontent_authors_ext"
									." WHERE user_id = " . $_item_id;
								break;
							case 'author_of':
								$item_ids[$p] = 0;
								$_item_id = $pm[2]=='current' ? $jinput->get('id', 0, 'INT') : (int)$pm[2];
								$query = "SELECT author_basicparams, author_catparams"
									." FROM #__flexicontent_authors_ext AS uext"
									." JOIN #__content AS i ON uext.user_id=i.created_by"
									." WHERE i.id = " . $_item_id;
								break;
						}

						switch ( $pm[1] )
						{
							case 'user':
							case 'author_of':
								$db->setQuery($query);
								$author_extdata = $db->loadObject();
								if ($author_extdata)
								{
									$_author_basicreg = new JRegistry($author_extdata->author_basicparams);
									$item_ids[$p] = $_author_basicreg->get('authordescr_itemid', 0);
								}
								$db->setQuery($query);
								$author_extdata = $db->loadObject();
								if ($author_extdata)
								{
									$_author_basicreg = new JRegistry($author_extdata->author_basicparams);
									$item_ids[$p] = $_author_basicreg->get('authordescr_itemid', 0);
								}
								break;

							case 'ilayout':
								$item_layouts[$p] = $filter_input->clean( htmlspecialchars_decode($pm[2]), 'CMD');
								break;
						}
					}
				}
				/*echo __FUNCTION__."():"
					."<br/>\n fields: "  . print_r($field_names, true)
					."<br/>\n items: "   . print_r($field_itemids, true)
					."<br/>\n methods: " . print_r($field_methods,true)
					."";*/
			}


			// PARSE properties for LINK REPLACEMENTS
			if (count($link_prop_lists))
			{
				$link_target_ids = array();
				$link_texts = array();
				foreach ($link_prop_lists as $p => $property_list)
				{
					preg_match_all($regex_properties, $property_list, $property_matches, PREG_SET_ORDER);
					foreach ($property_matches as $pm)
					{
						$pm[2] = str_replace('"', '', $pm[2]);
						switch ( $pm[1] ) {
							case 'id':
								$link_target_ids[$p] = (int)$pm[2];
								$link_types[$p] .= '_id';
								break;
							case 'title':
								$link_target_ids[$p] = $pm[2];
								$link_types[$p] .= '_title';
								break;
							case 'alias':
								$link_target_ids[$p] = $pm[2];
								$link_types[$p] .= '_alias';
								break;
							case 'linktext':
								$link_texts[$p] = $pm[2];
								break;
						}
					}
				}
			}


			// ****************************************************
			// Check if field ids were given instead of field names
			// and retrieve the field names via a single query
			// ****************************************************
			$field_ids = array();
			foreach ($field_names as $field_name)
			{
				if ($field_name == (int) $field_name)
				{
					$field_ids[(int) $field_name] = 1;
				}
			}
			$field_ids = array_keys($field_ids);

			if ( count($field_ids) )
			{
				$query = 'SELECT name, id FROM #__flexicontent_fields WHERE id IN (' . implode(', ', $field_ids) .')';
				$db->setQuery($query);
				$field_data = $db->loadObjectList('id');

				// Set the field names, replacing the field ids
				foreach ($field_names as $i => $field_name)
				{
					$field_id = (int) $field_name;
					if (isset($field_data[$field_id]))
					{
						$field_names[$i] = $field_data[$field_id]->name;
					}
				}
			}


			// **************************************************************************************
			// Despite eliminating same full-texts above, some replacements may still render the same
			// TRIPLET: (itemid, fieldname, displaymethod), so create a unique set for every triplet
			// **************************************************************************************
			$unique_field_replacements = array();
			foreach($field_names as $i => $fieldname)
			{
				if ( !isset($field_itemids[$i]) )
				{
					continue;
				}
				$field_itemid = $field_itemids[$i];
				$field_method = isset($field_methods[$i])
					? $field_methods[$i]
					: 'display';
				$unique_field_replacements[$field_itemid] [$fieldname] [$field_method] = 1;
			}
			//echo "<pre>"; print_r($unique_field_replacements); echo "</pre>";

			$_field_itemids = array();
			$_field_names   = array();
			$_field_methods = array();
			foreach($unique_field_replacements as $itemid => $_i)
			{
				foreach($_i as $fieldname => $_f)
				{
					foreach($_f as $displaymethod => $_m)
					{
						$_field_itemids[] = $itemid;
						$_field_names[]   = $fieldname;
						$_field_methods[] = $displaymethod;
					}
				}
			}
			//echo "<pre>" . print_r($_field_itemids,true) . "</pre>";
			//echo "<pre>" . print_r($_field_names,true) . "</pre>";
			//echo "<pre>" . print_r($_field_methods,true) . "</pre>";



			// ********************************
			// Render the display of the fields
			// ********************************
			if ( !empty($field_full_texts) && $this->params->get('replace_fields', 1) )
			{
				require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.fields.php');

				$field_html = FlexicontentFields::renderFields( $item_per_field=true, $_field_itemids, $_field_names, $view='item', $_field_methods, $cfparams=array() );
			}


			// *******************************
			// Render the display of the items
			// *******************************
			if ( !empty($item_full_texts) && $this->params->get('replace_items', 1) )
			{
				require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.helper.php');

				$fc_html_obj = new flexicontent_html();
				foreach ($item_ids as $i => $item_id)
				{
					if (!$item_id) continue;
					$ilayout = $item_layouts[$i];
					$item_html[$item_id][$ilayout] = $fc_html_obj->renderItem($item_id, 'item', $ilayout);
				}
			}


			// ****************
			// Create the links
			// ****************
			if ( !empty($link_full_texts) && $this->params->get('replace_links', 1) )
			{
				$db = $this->db ?: Factory::getDbo();
				$helperRoute = JPATH_SITE . '/components/com_flexicontent/helpers/route.php';

				if (is_file($helperRoute))
				{
					require_once $helperRoute;
				}

				$_item_ids = array();
				$_item_titles = array();
				$_item_aliases = array();
				$_cat_ids = array();
				$_cat_titles = array();
				$_cat_aliases = array();
				foreach ($link_full_texts as $i => $full_text)
				{
					switch ($link_types[$i])
					{
						case 'item_id':
							$_item_ids[] = $link_target_ids[$i];
							break;
						case 'item_title':
							$_item_titles[] = $link_target_ids[$i];
							break;
						case 'item_alias':
							$_item_aliases[] = $link_target_ids[$i];
							break;
						case 'cat_id':
							$_cat_ids[] = $link_target_ids[$i];
							break;
						case 'cat_title':
							$_cat_titles[] = $link_target_ids[$i];
							break;
						case 'cat_alias':
							$_cat_aliases[] = $link_target_ids[$i];
							break;
					}
				}


				// ***
				// *** Items queries by ID, TITLE, ALIAS
				// ***

				$items_query = 'SELECT a.*, ie.*,'
					. ' CASE WHEN CHAR_LENGTH(a.alias) THEN CONCAT_WS(":", a.id, a.alias) ELSE a.id END as slug,'
					. ' CASE WHEN CHAR_LENGTH(cc.alias) THEN CONCAT_WS(":", cc.id, cc.alias) ELSE cc.id END as categoryslug'
					. ' FROM #__content AS a'
					. ' LEFT JOIN #__flexicontent_items_ext AS ie on ie.item_id = a.id'
					. ' LEFT JOIN #__categories AS cc ON cc.id = a.catid ';

				if (!empty($_item_ids) && !$item_data)
				{
					$query = $items_query . ' WHERE a.id IN ('. implode(',', $_item_ids) .')';
					$db->setQuery($query);
					$item_data = $db->loadObjectList('item_id');
				}

				if (!empty($_item_titles))
				{
					$_titles_quoted = array();
					foreach($_item_titles as $_title)
					{
						$_titles_quoted[] = $db->Quote($_title);
					}
					$query = $items_query . ' WHERE a.title IN ('. implode(',', $_titles_quoted) .')';
					$db->setQuery($query);
					$item_data_titles = $db->loadObjectList('title');
				}

				if (!empty($_item_aliases))
				{
					$_aliases_quoted = array();
					foreach($_item_aliases as $_alias)
					{
						$_aliases_quoted[] = $db->Quote($_alias);
					}
					$query = $items_query . ' WHERE a.alias IN ('. implode(',', $_aliases_quoted) .')';
					$db->setQuery($query);
					$item_data_aliases = $db->loadObjectList('alias');
				}


				// ***
				// *** Categories queries by ID, TITLE, ALIAS
				// ***

				$cats_query = 'SELECT c.*,'
					. ' CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS( \':\', c.id, c.alias ) ELSE c.id END AS slug'
					. ' FROM #__categories AS c';

				if (!empty($_cat_ids))
				{
					$query = $cats_query . ' WHERE c.id IN ('. implode(',', $_cat_ids) .')';
					$db->setQuery($query);
					$cat_data = $db->loadObjectList('id');
				}

				if (!empty($_cat_titles))
				{
					$_titles_quoted = array();
					foreach($_cat_titles as $_title)
					{
						$_titles_quoted[] = $db->Quote($_title);
					}
					$query = $cats_query . ' WHERE c.title IN ('. implode(',', $_titles_quoted) .')';
					$db->setQuery($query);
					$cat_data_titles = $db->loadObjectList('title');
					foreach($cat_data_titles as $_title => $_data) $cat_data[$_title] = $_data;
				}

				if (!empty($_cat_aliases))
				{
					$_aliases_quoted = array();
					foreach($_cat_aliases as $_alias)
					{
						$_aliases_quoted[] = $db->Quote($_alias);
					}
					$query = $cats_query . ' WHERE c.alias IN ('. implode(',', $_aliases_quoted) .')';
					$db->setQuery($query);
					$cat_data_aliases = $db->loadObjectList('alias');
					foreach($cat_data_aliases as $_alias => $_data) $cat_data[$_alias] = $_data;
				}

				foreach ($link_full_texts as $i => $full_text)
				{
					$target_id = $link_target_ids[$i];
					if (!$target_id) continue;

					if
					(
						($link_types[$i]=='item_id' && !isset($item_data[$target_id])) ||
						($link_types[$i]=='item_title' && !isset($item_data_titles[$target_id])) ||
						($link_types[$i]=='item_alias' && !isset($item_data_aliases[$target_id])) ||
						($link_types[$i]=='cat_id'  && !isset($cat_data[$target_id])) ||
						($link_types[$i]=='cat_title'  && !isset($cat_data_titles[$target_id])) ||
						($link_types[$i]=='cat_alias'  && !isset($cat_data_aliases[$target_id]))
					) continue;

					if ( $link_types[$i]=='close' )
					{
						$link_html[$full_text] = '</a>';
						continue;
					}

					switch ($link_types[$i])
					{
						case 'item_id':
							$link_title = $item_data[$target_id]->title;
							$item_slug  = $item_data[$target_id]->slug;
							$cat_slug   = $item_data[$target_id]->categoryslug;
							break;
						case 'item_title':
							$link_title = $item_data_titles[$target_id]->title;
							$item_slug  = $item_data_titles[$target_id]->slug;
							$cat_slug   = $item_data_titles[$target_id]->categoryslug;
							break;
						case 'item_alias':
							$link_title = $item_data_aliases[$target_id]->title;
							$item_slug  = $item_data_aliases[$target_id]->slug;
							$cat_slug   = $item_data_aliases[$target_id]->categoryslug;
							break;
						case 'cat_id':
							$link_title = $cat_data[$target_id]->title;
							$item_slug  = '';
							$cat_slug   = $cat_data[$target_id]->slug;
							break;
						case 'cat_title':
							$link_title = $cat_data_titles[$target_id]->title;
							$item_slug  = '';
							$cat_slug   = $cat_data_titles[$target_id]->slug;
							break;
						case 'cat_alias':
							$link_title = $cat_data_aliases[$target_id]->title;
							$item_slug  = '';
							$cat_slug   = $cat_data_aliases[$target_id]->slug;
							break;
					}

					$link_html[$full_text] = '<a href="'
						.(substr($link_types[$i], 0, 4)=='item'
							? (\class_exists('FlexicontentHelperRoute') ? FlexicontentHelperRoute::getItemRoute($item_slug, $cat_slug) : '')
							: (\class_exists('FlexicontentHelperRoute') ? FlexicontentHelperRoute::getCategoryRoute($cat_slug) : '')
						)
						.'" >'
						.(  empty($link_texts[$i]) || $link_texts[$i]=='_title_' ? $link_title : '' )   // link using title
						.( !empty($link_texts[$i]) && $link_texts[$i]!='_title_' && $link_texts[$i]!='_noclose_' ? $link_texts[$i] : '' )  // link using custom text
						.(  empty($link_texts[$i]) || $link_texts[$i]!='_noclose_' ? '</a>' : '' )   // no close we will link using custom HTML
						;
				}
			}

			if ($print_logging_info) @$fc_run_times['global_replacements_pass1'] = round(1000000 * 10 * (microtime(true) - $start_microtime)) / 10;
		}
	}


	/**
	 * Before header HTML is created but after modules and component HTML has been created, this is a good place to call any code that needs to add CSS/JS files
	 *
	 * @access public
	 * @return boolean
	 * @since 1.0.0
	 */
	public function onBeforeCompileHead()
	{
		/**
		 * Detect replacements at this event, and render the fields HTML
		 * during this event, it is not too late to add CSS / JS to Document's head
		 */
		if ($this->params->get('replace_fields', 1) || $this->params->get('replace_items', 1) || $this->params->get('replace_links', 1))
		{
			$this->doReplacementsInResponse(0);
		}

		$this->sendExpireNotifications();
	}



	private function sendExpireNotifications()
	{
		$expiration_notifications = $this->params->get('expiration_notifications', 0);
		if (!$expiration_notifications) return true;

		// Get last execution time from cache
		$cache = Cache::getInstance('callback', array(
			'defaultgroup' => 'plg_' . $this->_name . '_' . __FUNCTION__,
			'lifetime'     => 3600,
			'caching'      => true,
		));

		try
		{
			$last_check_time = $cache->call(array($this, '_getLastCheckTime'), __FUNCTION__);
		}
		catch (\Throwable $e)
		{
			$last_check_time = time();
		}

		$elapsed_time = time() - (int) $last_check_time;

		if ($elapsed_time < 15 * 60)
		{
			return;
		}

		try
		{
			$cache->clean('plg_' . $this->_name . '_' . __FUNCTION__);
		}
		catch (\Throwable $e)
		{
			// ignore
		}

		try
		{
			$last_check_time = $cache->call(array($this, '_getLastCheckTime'), __FUNCTION__);
		}
		catch (\Throwable $e)
		{
			$last_check_time = time();
		}

		$notify_owner = $this->params->get('expiration_notify_owner', '1');
		$notify_groups = $this->params->get('expiration_notify_groups', array());
		$notify_emails = $this->_getUsersInGroups($notify_groups);

		$notify_days = $this->params->get('expiration_notify_days', "30,15,7,2,0,-1 ");
		$notify_days = preg_split("/[\s]*,[\s]*/", $notify_days);

		$db = $this->db ?: Factory::getDbo();

		$notify_days = ArrayHelper::toInteger($notify_days);
		$notify_days = array_values(array_unique($notify_days));

		foreach($notify_days as $day)
		{
			// Get expired items, continue with next day if none found for given day
			$notify_items_list = $this->_getExpiredItems($day);   // e.g.  ...  array( 0=> (object)array('id'=>1, 'publish_down'=>'2016-10-10', 'title'=>'Title 1') );
			if (!count($notify_items_list)) continue;

			$subject = $day > 0
				? 'Expiration notice: Some item(s) are expiring in next ' . $day . ' days'
				: 'Expiration notice: Some item(s) have expired ' . (-$day) . ' days ago';

			$expiring_msgs = array();
			foreach($notify_items_list as $i => $item)
			{
				$expiring_msgs[$item->id] = ' Item #'.$item->id .' : '. $item->title . ' expiring at: ' . $item->publish_down;
				if ( $notify_owner )
				{
					$owner_email = $this->_getOwnerEmail($item->id);
					if ($owner_email && reset($owner_email) != '')  // catch case owner email is empty e.g. no user
					{
						$this->sendExpirationEmails($subject, $expiring_msgs[$item->id], $owner_email);
					}
				}
			}

			$body = implode(' <br/> ', $expiring_msgs);
			if ($notify_emails && reset($notify_emails) != '')
			{
				$this->sendExpirationEmails($subject, $body, $notify_emails);
			}

			// NOTE 1: last AND clause detects different published_down date for a re-published_item !! so next time it re-expires e.g. after a year we will re-send a new notification
			// NOTE 2: if you use CRON, LOAD joomla framework (google to find how to this)  or DO NOT load it  and use PHP mysqli commands

			foreach ($notify_items_list as $item)
			{
				// 1. Update notifications DB table, so that next run will not re-send notification
				// we will replace the record based on the existence of KEY (item_id, notify_days), also setting new value of 'publish_down', but ignoring its current value
				$query = 'REPLACE INTO #__content_expired_notifications'
				.' (item_id, publish_down, notify_days)'
				.' VALUES(' . $item->id . ', ' . $db->Quote($item->publish_down).', ' . $day . ')';
				$db->setQuery($query)->execute();

				// 2. code to send notification email
				// ...

				// 3. (optional) create a log file or append to a log file
				// ...
			} // end of foreach days
		}
	}


	public function _getLastCheckTime($workname = '')
	{
		return time();
	}


	private function _getExpiredItems($day)
	{
		$db = $this->db ?: Factory::getDbo();
		try
		{
			$nullDate = $db->getNullDate();
		}
		catch (\Throwable $e)
		{
			$nullDate = $db->getNullDate();
		}

		$query = 'SELECT i.id, i.publish_down, i.title'
		//.', DATE_ADD(NOW(), INTERVAL '.$day.' DAY) as interval_end, DATE_ADD(NOW(), INTERVAL '.($day-1).' DAY) as interval_start'
		.' FROM #__content AS i'

		// Find previous notification records (if any such records):  Match all 3 columns
		.' LEFT JOIN #__content_expired_notifications AS n'
		.'  ON n.item_id=i.id AND n.notify_days='.$db->Quote($day) .' AND n.publish_down = i.publish_down'

		.' WHERE 1'
		.'  AND  i.publish_down <> '.$db->Quote($nullDate)   // Send notifications only for items that have an expiring date
		.'  AND  i.state IN (1,-5)'  // Send notifications only for published content
		.'  AND  i.publish_down < DATE_ADD(NOW(), INTERVAL '.$day.' DAY)'  // that are expiring at date interval: [now-days, now-(days+1)]
		.'  AND  i.publish_down > DATE_ADD(NOW(), INTERVAL '.($day-1).' DAY)'
		.'  AND  ISNULL(n.item_id)'  // no previous notification record was found, at joined table "n"
		;

		$db->setQuery($query);
		$notify_items_list = $db->loadObjectList();

		return $notify_items_list;
	}


	private function _getUsersInGroups($notify_groups)
	{
		if ( !count( $notify_groups ) ) return array();

		//foreach($notify_groups as $grp)	$notify_emails = array_merge($notify_emails, JAccess::getUsersByGroup($grp));
		$notify_groups_list = implode(',', $notify_groups);

		$db = $this->db ?: Factory::getDbo();
		$query = $db->getQuery(true);
		$query->select('DISTINCT ' . $db->quoteName('email'))
			->from($db->quoteName('#__users', 'u'))
			->join('INNER', $db->quoteName('#__user_usergroup_map', 'ugm') . ' ON ' . $db->quoteName('ugm.user_id') . ' = ' . $db->quoteName('u.id'))
			->where($db->quoteName('ugm.group_id') . ' IN (' . $notify_groups_list . ')');

		$db->setQuery($query);
		$notify_emails = (array) $db->loadColumn();

		return $notify_emails;
	}


	private function _getOwnerEmail($content_id)
	{
		$db = $this->db ?: Factory::getDbo();
		$query = $db->getQuery(true);
		$query->select('DISTINCT ' . $db->quoteName('email'))
			->from($db->quoteName('#__users', 'u'))
			->join('INNER', $db->quoteName('#__content', 'i') . ' ON ' . $db->quoteName('i.created_by') . ' = ' . $db->quoteName('u.id'))
			->where($db->quoteName('i.id') . ' = ' . (int) $content_id);

		$db->setQuery($query);
		$owner_email = (array) $db->loadColumn();

		return $owner_email;
	}


	// **********************
	// Send expiration emails
	// **********************
	public function sendExpirationEmails($subject, $body, $emails)
	{
		$app = $this->app ?: Factory::getApplication();

		if (!is_array($emails))
		{
			$emails = array_filter((array) $emails);
		}

		if (!count($emails))
		{
			return;
		}

		$config   = $app->getConfig();
		$from     = $config->get('mailfrom');
		$fromname = $config->get('fromname');

		$send_as_bcc = (int) $this->params->get('expiration_send_as_bcc', 0);
		$send_as_bcc = count($emails) === 1 ? 0 : $send_as_bcc;

		$recipient = $this->params->get('expiration_main_recipient', '');
		$recipient = !$send_as_bcc ? $emails : ($recipient ? $recipient : $from);

		$bcc = $send_as_bcc ? $emails : null;
		$cc  = null;

		$html_mode   = true;
		$attachment  = null;
		$replyto     = null;
		$replytoname = null;

		if ($bcc && is_array($bcc))
		{
			$_bcc_ = array_flip($bcc);

			if (isset($_bcc_[$recipient]))
			{
				unset($bcc[$_bcc_[$recipient]]);
			}
		}

		try
		{
			$mailer = Factory::getMailer();
			$send_result = $mailer->sendMail($from, $fromname, $recipient, $subject, $body, $html_mode, $cc, $bcc, $attachment, $replyto, $replytoname);
		}
		catch (\Throwable $e)
		{
			$send_result = $e->getMessage();
		}
		// var_dump($send_result); exit;
	}


	private function initialize()
	{
		if ((int) $this->params->get('initialized', 0) === 1)
		{
			return;
		}

		if (empty($this->_type) || empty($this->_name))
		{
			return;
		}

		$sql_file = __DIR__ . '/installation/install.mysql.utf8.sql';

		if (is_file($sql_file))
		{
			$this->execute_sql_file($sql_file);
		}

		$this->params->set('initialized', '1');
		$_params = json_encode($this->params->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		$db    = $this->db ?: Factory::getDbo();
		$query = $db->getQuery(true)
			->update($db->quoteName('#__extensions'))
			->set($db->quoteName('params') . ' = ' . $db->quote($_params))
			->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
			->where($db->quoteName('folder') . ' = ' . $db->quote($this->_type))
			->where($db->quoteName('element') . ' = ' . $db->quote($this->_name));
		$db->setQuery($query)->execute();
	}

	/**
	 * Helper method to execute an SQL file containing multiple queries
	 *
	 * @return void
	 */
	private function execute_sql_file($sql_file)
	{
		$queries = file_get_contents($sql_file);

		if ($queries === false)
		{
			return;
		}

		$queries = preg_split("/;+(?=([^'|^\\\']*['|\\\'][^'|^\\\']*['|\\\'])*[^'|^\\\']*[^'|^\\\']$)/", $queries);
		$db      = $this->db ?: Factory::getDbo();

		foreach ($queries as $query)
		{
			$query = trim($query);

			if ($query === '')
			{
				continue;
			}

			try
			{
				$db->setQuery($query)->execute();
			}
			catch (\Throwable $e)
			{
				// ignore individual statement errors for legacy install script
			}
		}
	}



	// *******************************
	// HELPER METHODS FOR FILE SHARING
	// *******************************

	/**
	 * Create form for sharing the download link of given file
	 *
	 * @access public
	 * @since 1.0
	 */
	public function collaborate_form($tpl = null)
	{
		$app  = $this->app ?: Factory::getApplication();
		$user = $app->getIdentity() ?: Factory::getUser();
		$db   = $this->db ?: Factory::getDbo();

		$jinput  = $app->getInput();
		$session = $app->getSession();

		$content_id = $jinput->get('content_id', 0, 'int');
		$tpl = $jinput->get('tpl', 'default', 'cmd');

		// Check for missing file id
		if (!$content_id)
		{
			echo Text::_('content id is missing');
			$app->close();
		}

		// Check item exists
		$query = ' SELECT * FROM #__content WHERE id='. $content_id;
		$db->setQuery( $query );
		$item = $db->loadObject();

		if (!$item)
		{
			echo Text::_('content id no ' . $content_id . ', was not found');
			($this->app ?: Factory::getApplication())->close();
		}

		$data = new stdClass();
		$data->content_id = $content_id;

		// Load with previous data, if it exists
		$mailto		= $jinput->get('mailto', '', 'string');
		$sender		= $jinput->get('sender', '', 'string');
		$from			= $jinput->get('from', '', 'string');
		$subject	= $jinput->get('subject', '', 'string');
		$desc     = $jinput->get('desc', '', 'string');

		if ($user->get('id') > 0)
		{
			$data->sender	= $user->get('name');
			$data->from		= $user->get('email');
		}
		else
		{
			$data->sender	= $sender;
			$data->from		= $from;
		}

		$data->subject = $subject;
		$data->desc    = $desc;
		$data->mailto  = $mailto;

		try
		{
			$doc = $app->getDocument();
			$wa  = $doc->getWebAssetManager();

			try
			{
				HTMLHelper::_('bootstrap.loadCss', true);
			}
			catch (\Throwable $e)
			{
				// ignore
			}

			$wa->attachStyleSheet(Uri::root(true) . '/components/com_flexicontent/assets/css/flexicontent.css', ['version' => defined('FLEXI_VHASH') ? FLEXI_VHASH : 'auto']);
		}
		catch (\Throwable $e)
		{
			// ignore
		}

		include __DIR__ . '/tmpl/collaborate_form.php';
		$session->set('com_flexicontent.formtime', time());
	}


	/**
	 * Send email with download (file) link, to the given email address
	 *
	 * @access public
	 * @since 1.0
	 */
	public function collaborate_email()
	{
		// Check for request forgeries
		if (!Session::checkToken('request'))
		{
			echo Text::_('JINVALID_TOKEN');
			($this->app ?: Factory::getApplication())->close();
		}

		$app  = $this->app ?: Factory::getApplication();
		$user = $app->getIdentity() ?: Factory::getUser();
		$db   = $this->db ?: Factory::getDbo();

		$jinput  = $app->getInput();
		$session = $app->getSession();

		$timeout = $session->get('com_flexicontent.formtime', 0);
		if ($timeout == 0 || time() - $timeout < 2)
		{
			$app->enqueueMessage(Text::_('FLEXI_COLLABORATE_EMAIL_NOT_SENT'), 'notice');
			return $this->collaborate_form();
		}

		$config   = $app->getConfig();
		$SiteName = $config->get('sitename');
		$MailFrom = $config->get('mailfrom');
		$FromName = $config->get('fromname');

		$content_id = $jinput->get('content_id', 0, 'int');
		$tpl = $jinput->get('tpl', 'default', 'cmd');

		// Check for missing file id
		if (!$content_id)
		{
			echo Text::_('content id is missing');
			$app->close();
		}


		// Create SELECT OR JOIN / AND clauses for checking Access
		$access_clauses['select'] = '';
		$access_clauses['join']   = '';
		$access_clauses['and']    = '';
		$access_clauses = $this->_createContentItemAccessClause( $get_select_access = false, $include_file = true );


		// Get all needed data related to the given file
		$query  = 'SELECT i.title as item_title, i.introtext as item_introtext, i.fulltext as item_fulltext, u.email as item_owner_email, '

				// Item and Current Category slugs (for URL)
				. ' CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(\':\', i.id, i.alias) ELSE i.id END as itemslug,'
				. ' CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as catslug'

				.' FROM #__content AS i'
				.' LEFT JOIN #__categories AS c ON c.id = i.catid'
				.' LEFT JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id'
				.' LEFT JOIN #__flexicontent_types AS ty ON ie.type_id = ty.id'
				.' LEFT JOIN #__users AS u ON u.id = i.created_by'
				. $access_clauses['join']
				.' WHERE i.id = ' . $content_id
				. $access_clauses['and']
				;
		$db->setQuery($query);
		$item = $db->loadObject();

		if (empty($item))
		{
			echo Text::_('FLEXI_ALERTNOTAUTH') . " Content item data not found OR no access for content item #: " . $content_id;
			$app->close();
		}

		$uri  = Uri::getInstance();
		$base = $uri->toString(array('scheme', 'host', 'port'));
		$vars = ($app->isClient('administrator') ? '&task=items.edit' : 'task=edit') . '&id=' . $content_id;
		$link = $base . Route::_('index.php?option=com_flexicontent&view=item' . $vars, false);

		// Verify that this is a local link
		if (!$link || !Uri::isInternal($link))
		{
			$app->enqueueMessage(Text::_('FLEXI_COLLABORATE_EMAIL_NOT_SENT'), 'notice');

			return $this->collaborate_form();
		}

		// An array of email headers we do not want to allow as input
		$headers = array ('Content-Type:',
							'MIME-Version:',
							'Content-Transfer-Encoding:',
							'bcc:',
							'cc:');

		// An array of the input fields to scan for injected headers
		$fields = array(
			'mailto',
			'sender',
			'from',
			'subject',
		);

		/*
		 * Here is the meat and potatoes of the header injection test.  We
		 * iterate over the array of form input and check for header strings.
		 * If we find one, send an unauthorized header and die.
		 */
		foreach ($fields as $field)
		{
			foreach ($headers as $header)
			{
				$postVal = $app->getInput()->post->get($field, '', 'raw');

				if (strpos((string) $postVal, $header) !== false)
				{
					$app->enqueueMessage(Text::_('FLEXI_NO_ACCESS'), 'error');

					if (method_exists($app, 'setHeader'))
					{
						$app->setHeader('status', 403, true);
					}

					return;
				}
			}
		}

		/*
		 * Free up memory
		 */
		unset ($headers, $fields);

		$email		= $jinput->get('mailto', '', 'string');
		$sender		= $jinput->get('sender', '', 'string');
		$from			= $jinput->get('from', '', 'string');
		$_subject = Text::sprintf('FLEXI_COLLABORATE_SENT_BY', $sender);
		$subject  = $jinput->get('subject', $_subject, 'string');
		$desc     = $jinput->get('desc', '', 'string');

		// Check for a valid to address
		$error = false;

		if (!$email || !MailHelper::isEmailAddress($email))
		{
			$error = Text::sprintf('FLEXI_COLLABORATE_EMAIL_INVALID', $email);
			$app->enqueueMessage($error, 'warning');
		}

		// Check for a valid from address
		if (!$from || !MailHelper::isEmailAddress($from))
		{
			$error = Text::sprintf('FLEXI_COLLABORATE_EMAIL_INVALID', $from);
			$app->enqueueMessage($error, 'warning');
		}

		if ($error)
		{
			return $this->collaborate_form();
		}

		// Build the message to send
		$body  = Text::sprintf('FLEXI_COLLABORATE_EMAIL_MSG', $SiteName, $sender, $from, $link);
		$body .= "\n\n" . Text::_('FLEXI_COLLABORATE_EMAIL_SENDER_NOTES') . ":\n\n" . $desc;

		// Clean the email data
		$subject = MailHelper::cleanSubject($subject);
		$body    = MailHelper::cleanBody($body);
		$sender  = MailHelper::cleanAddress($sender);

		$html_mode=false; $cc=null; $bcc=null;
		$attachment=null; $replyto=null; $replytoname=null;

		// Send the email
		try
		{
			$mailer = Factory::getMailer();
			$send_result = $mailer->sendMail($from, $sender, $email, $subject, $body, $html_mode, $cc, $bcc, $attachment, $replyto, $replytoname);
		}
		catch (\Throwable $e)
		{
			$send_result = $e->getMessage();
		}

		if ($send_result !== true)
		{
			$app->enqueueMessage(Text::_('FLEXI_COLLABORATE_EMAIL_NOT_SENT'), 'notice');

			return $this->collaborate_form();
		}

		try
		{
			$doc = $app->getDocument();
			$wa  = $doc->getWebAssetManager();
			$wa->attachStyleSheet(Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontent.css', ['version' => defined('FLEXI_VHASH') ? FLEXI_VHASH : 'auto']);
		}
		catch (\Throwable $e)
		{
			// ignore
		}

		include __DIR__ . '/tmpl/collaborate_result.php';
	}


	// Private common method to create join + and-where SQL CLAUSEs, for checking access of field - item pair(s), IN FUTURE maybe moved
	private function _createContentItemAccessClause($get_select_access = false, $include_file = false )
	{
		$app = $this->app ?: Factory::getApplication();
		$user = $app->getIdentity() ?: Factory::getUser();
		$select_access = $joinacc = $andacc = '';

		$aid_arr  = Access::getAuthorisedViewLevels($user->id);
		$aid_list = implode(',', ArrayHelper::toInteger($aid_arr));

		// Access Flags for: content item and field
		if ( $get_select_access )
		{
			$select_access .= ', CASE WHEN'.
				'  ty.access IN (0,'.$aid_list.') AND '.
				'   c.access IN (0,'.$aid_list.') AND '.
				'   i.access IN (0,'.$aid_list.')'.
				' THEN 1 ELSE 0 END AS has_content_access';
		}

		else
		{
			$andacc .= ''  // AND content access
				.' AND ty.access IN (0,'.$aid_list.')'
				.' AND  c.access IN (0,'.$aid_list.')'
				.' AND  i.access IN (0,'.$aid_list.')';
		}

		$clauses['select'] = $select_access;
		$clauses['join']   = $joinacc;
		$clauses['and']    = $andacc;
		return $clauses;
	}


	public function manipulateImportFieldValues($field, $values, & $errors)
	{
		$remap_mode = (int) $field->parameters->get('import_fv_remap_mode', 0);
		$ccode_mode = (int) $field->parameters->get('import_fv_ccode_mode', 0);

		$ccode = $field->parameters->get('import_fv_ccode');
		$remap = $field->parameters->get('import_fv_remap');

		/**
		 * Value Remapping
		 */

		if ($remap_mode && $remap)
		{
			// Parse the elements used by field unsetting last element if empty
			$remappings = preg_split("/[\s]*%%[\s]*/", $remap);

			if (empty($remappings[count($remappings)-1]))
			{
				unset($remappings[count($remappings)-1]);
			}

			if ($remappings)
			{
				foreach ($remappings as $i => $r)
				{
					$v = preg_split("/[\s]*::[\s]*/", $r);
					$mappings[$v[0]] = $v[1];
				}

				foreach ($values as & $v)
				{
					$v = isset($mappings[$v]) ? $mappings[$v] : $v;
				}
				unset($v);
			}
		}

		$errors = array();
		$ccode = $ccode ? preg_replace('/^<\?php(.*)(\?>)?$/s', '$1', $ccode) : '';


		/**
		 * Custom code value manipulation
		 */

		if ($ccode_mode && $ccode)
		{
			try
			{
				ob_start();

				$old_error_reporting = error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
				$old_error_handler = set_error_handler('FC_SYS_PRO_PLG_custom_error_handler');

				$values = eval($ccode);

				error_reporting($old_error_reporting);
				set_error_handler($old_error_handler);

				$eval_messages = trim(ob_get_contents());
				ob_clean();

				if ($eval_messages)
				{
					$errors[] = 'Field \'<b>' . $field->label . '</b>\' : <br/> <pre>' . $eval_messages . '</pre>';
				}
			}
			catch (ParseError $e)
			{
				$errors[] =  'Automatic value custom code, failed with: <pre>' . $e->getMessage() . '</pre>';
			}
		}

		/*echo '<pre>';
		echo 'remap ' . print_r($remap, true) . "\n";
		echo 'mappings ' . @ print_r($mappings, true) . "\n";
		echo 'values ' . print_r($values, true) . "\n";
		echo 'ccode ' . print_r($ccode, true) . "\n";
		echo '</pre>';*/

		return $values;
	}


	public function onAllFieldsPostDataValidated($field, $item)
	{
		// Check if using 'auto_value_code', clear 'auto_value', if function not set
		$auto_value = (int) $field->parameters->get('auto_value', 0);
		if ($auto_value === 2)
		{
			$auto_value_code = $field->parameters->get('auto_value_code', '');
			$auto_value_code = preg_replace('/^<\?php(.*)(\?>)?$/s', '$1', $auto_value_code);
		}
		$auto_value = $auto_value === 2 && !$auto_value_code ? 0 : $auto_value;

		if (!$auto_value)
		{
			return;
		}

		$field->postdata = array();

		switch($auto_value)
		{
			case 2:     // AUTOMATIC value, via function
				try {
					ob_start();

					$old_error_reporting = error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
					$old_error_handler = set_error_handler('FC_SYS_PRO_PLG_custom_error_handler');

					$field->postdata = eval($auto_value_code);

					error_reporting($old_error_reporting);
					set_error_handler($old_error_handler);

					$errors = trim(ob_get_contents());
					ob_clean();

					if ($errors)
					{
						Factory::getApplication()->enqueueMessage('Field \'<b>' . $field->label . '</b>\' : <br/> <pre>' . $errors . '</pre>', 'notice');
					}
				}
				catch (\Throwable $e)
				{
					Factory::getApplication()->enqueueMessage('Automatic value custom code, failed with: <pre>' . $e->getMessage() . '</pre>', 'warning');
				}
				break;
		}
	}


	// Method to get Items in steps
	public function getItemsSet($model, $init = false)
	{
		// Clear model data
		$model->setId(-2);
		$model->setId(-1);

		// Get next chunk
		$limit = 20;
		$start = $init ? 0 : ((int) $model->getState('limitstart') + $limit);

		$model->setState('limit', $limit);
		$model->setState('limitstart', $start);

		return $model->getData();
	}
}

	function FC_SYS_PRO_PLG_custom_error_handler($errno, $errstr, $errfile, $errline)
	{
		if (!(error_reporting() & $errno))
		{
			return false;
		}

		if (defined('E_DEPRECATED') && $errno === E_DEPRECATED)
		{
			echo 'NOTICE: ' . $errstr . ' at line: ' . $errline . "\n";

			return true;
		}

		if (defined('E_USER_DEPRECATED') && $errno === E_USER_DEPRECATED)
		{
			echo 'NOTICE: ' . $errstr . ' at line: ' . $errline . "\n";

			return true;
		}

		switch ($errno)
		{
			case E_NOTICE:
			case E_USER_NOTICE:
				echo 'NOTICE: ' . $errstr . ' at line: ' . $errline . "\n";
				break;

			case E_WARNING:
			case E_USER_WARNING:
				echo 'WARNING: ' . $errstr . ' at line: ' . $errline . "\n";
				break;

			case E_ERROR:
			case E_USER_ERROR:
			case E_RECOVERABLE_ERROR:
				echo 'ERROR: ' . $errstr . ' at line: ' . $errline . "\n";
				break;

			default:
				echo 'UNKNOWN ERROR at line: ' . $errline . "\n";
		}

		return true;
	}
