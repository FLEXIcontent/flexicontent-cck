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

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Registry\Registry;

if (is_file(JPATH_ADMINISTRATOR . '/components/com_flexicontent/defineconstants.php'))
{
	require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/defineconstants.php';
}

/**
 * System plugin: FLEXIcontent shortcodes
 */
class PlgSystemFlexisyspro extends CMSPlugin
{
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

		$this->cparams = \Joomla\CMS\Component\ComponentHelper::isEnabled($this->extension)
			? clone \Joomla\CMS\Component\ComponentHelper::getParams($this->extension)
			: new Registry();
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
    *     e.g. {flexi_item:4444}                    // with the layout of the item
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
						$html = $this->params->get('debug_replacements', 0)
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
						$html = $this->params->get('debug_replacements', 0)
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
						// The closing tag of a link around custom HTML is replaced below: keep the pair, as an anchor without target
						$anchor = ($link_texts[$i] ?? '') === '_noclose_' ? '<a>' : '';
						$html = $this->params->get('debug_replacements', 0)
							? str_replace($full_text, 'REPLACEMENT NOT FOUND: <pre>' . $full_text . '</pre>' . $anchor, $html)
							: str_replace($full_text, $anchor, $html);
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
				$piece = is_array($str) ? implode('', $str) : $str;
				if (stripos((string) $piece, '{flexi_') !== false)
				{
					$html .= $piece;
				}
			}

			// Unset loop reference variable
			unset($str);
		}

		// Do not do replacements in component area if current view is the item form
		if (!$isEditForm && isset($buffer['component']))
		{
			foreach($buffer['component'] as &$str)
			{
				$piece = is_array($str) ? implode('', $str) : $str;
				if (stripos((string) $piece, '{flexi_') !== false)
				{
					$html .= $piece;
				}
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
		$regex_full = '/\x7Bflexi_(?|(field|item|link):'
			. '\s*'
			. '([^\s\x7D%"<>]+)'  // field name or field id or item id or link type, never beyond the shortcode or in an encoded URL
			. '\s+'
			. '([^\x7D]+)'    // other properties ...
			. '|(item):\s*(\d+)\s*()'  // only the item id, without other properties
			. ')\x7D/ui'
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

		// Text of the visitor, e.g. the words of a search in a text box or in a link, also if a template has its own layout
		$plain   = static function ($text) { return preg_replace('/[\s+]+/', '', html_entity_decode(rawurldecode($text), ENT_QUOTES, 'UTF-8')); };
		$request = $plain(($_SERVER['REQUEST_URI'] ?? '') . '&' . http_build_query($_POST));

		foreach($full_texts as $i => $fltxt)
		{
			// Create only 1 set of properties for every unique full text
			if ( isset($_uniq_fltxts_[$fltxt]) ) continue;
			$_uniq_fltxts_[$fltxt] = 1;

			// A shortcode that was sent with this request was not written by an author, it stays text
			if (stripos($request, $plain($fltxt)) !== false) continue;

			$replace_type = $replace_types[$i];
			if (!$this->params->get('replace_' . strtolower($replace_type) . 's', 1)) continue;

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
								static $authors = array();
								if (!isset($authors[$query]))
								{
									$author = $db->setQuery($query)->loadObject();
									$authors[$query] = $author ? (int) (new Registry($author->author_basicparams))->get('authordescr_itemid', 0) : 0;
								}
								$item_ids[$p] = $authors[$query];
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
				require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.helper.php');
				require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.fields.php');

				// Only fields of items that the user may view, the others are replaced by nothing
				$_allowed_items = flexicontent_html::getEmbeddableIds($_field_itemids);
				foreach ($_field_itemids as $i => $_item_id)
				{
					if (!in_array((int) $_item_id, $_allowed_items, true))
					{
						unset($_field_itemids[$i], $_field_names[$i], $_field_methods[$i]);
					}
				}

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
					if (!array_key_exists($ilayout, $item_html[$item_id] ?? array()))
					{
						$item_html[$item_id][$ilayout] = $fc_html_obj->renderItem($item_id, 'item', $ilayout);
					}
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

				// Only links to items and categories that the user may view, also the title and alias of the others are private
				require_once JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.helper.php';
				$_link_items = array($item_data ?: array(), $item_data_titles ?? array(), $item_data_aliases ?? array());
				$_allowed    = flexicontent_html::getEmbeddableIds(array_column(array_merge(...array_map('array_values', $_link_items)), 'id'));
				$_filter     = static function ($row) use (&$_allowed) { return in_array((int) ($row->id ?? 0), $_allowed, true); };

				$item_data         = array_filter($item_data ?: array(), $_filter);
				$item_data_titles  = array_filter($item_data_titles ?? array(), $_filter);
				$item_data_aliases = array_filter($item_data_aliases ?? array(), $_filter);

				$_link_cats = array($cat_data ?? array(), $cat_data_titles ?? array(), $cat_data_aliases ?? array());
				$_allowed   = flexicontent_html::getEmbeddableIds(array_column(array_merge(...array_map('array_values', $_link_cats)), 'id'), 'cat');

				$cat_data         = array_filter($cat_data ?? array(), $_filter);
				$cat_data_titles  = array_filter($cat_data_titles ?? array(), $_filter);
				$cat_data_aliases = array_filter($cat_data_aliases ?? array(), $_filter);

				foreach ($link_full_texts as $i => $full_text)
				{
					$target_id = $link_target_ids[$i] ?? null;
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
	}
}
