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

use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;
use Joomla\Database\DatabaseInterface;


// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentControllerBaseAdmin' => JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'base' . DS . 'baseadmin.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

// Manually import models in case used by frontend, then models will not be autoloaded correctly via getModel('name')
require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'models' . DS . 'import.php';

/**
 * FLEXIcontent Import Controller
 *
 * NOTE: -Only- if this controller is needed by frontend URLs, then create a derived controller in frontend 'controllers' folder
 *
 * @since 3.3
 */
class FlexicontentControllerImport extends FlexicontentControllerBaseAdmin
{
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

		// Register task aliases
		$this->registerTask('initcsv',   'importcsv');
		$this->registerTask('clearcsv',  'importcsv');
		$this->registerTask('testcsv',   'importcsv');
	}


	/**
	 * Execute the import task, display a log-like AJAX-based layout,
	 * to display results including any warnings
	 * LAYOUT: -- import_process.php --
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function processcsv()
	{
		if (!FlexicontentHelperPerm::getPerm()->CanImport)
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
		}
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));
		parent::display();
	}


	/**
	 * Logic to handle various tasks for importing csv files with content item data
	 * These run before the final "processcsv" task that will create the content items
	 *
	 * TODO: move code parts to helper methods
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function importcsv()
	{
		if (!FlexicontentHelperPerm::getPerm()->CanImport)
		{
			throw new \RuntimeException(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 403);
		}
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app = \Joomla\CMS\Factory::getApplication();
		$jinput = $app->input;

		// Check for request forgeries
		if ($this->input->getCmd('task') !== 'importcsv')
		{
			echo '<link rel="stylesheet" href="' . \Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/flexicontentbackend.css?' . FLEXI_VHASH . '" />';
			$rtl_sfx = !\Joomla\CMS\Factory::getApplication()->getLanguage()->isRtl() ? '' : '_rtl';
			$fc_css = \Joomla\CMS\Uri\Uri::base(true) . '/components/com_flexicontent/assets/css/' . (FLEXI_J40GE ? 'j4x' . $rtl_sfx . '.css' : 'j3x' . $rtl_sfx . '.css');
			echo '<link rel="stylesheet" href="' . $fc_css . '?' . FLEXI_VHASH . '" />';
		}

		require_once dirname(__DIR__) . '/helpers/importrows.php';

		// Get item model
		$itemmodel = $this->getModel('item');
		$model     = $this->getModel('import');

		// Set some variables
		$link  = 'index.php?option=com_flexicontent&view=import';  // $_SERVER['HTTP_REFERER'];
		$task  = $jinput->get('task', '', 'cmd');
		$db    = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session = \Joomla\CMS\Factory::getApplication()->getSession();
		$has_zlib = function_exists("zlib_encode"); // Version_compare(PHP_VERSION, '5.4.0', '>=');

		$parse_log = "\n\n\n" . '<b>please click</b> <a href="' . $link . '">here</a> to return previous page' . "\n\n\n";
		$log_filename = 'importcsv_' . ($user->id) . '.php';

		\Joomla\CMS\Log\Log::addLogger(
			array(
				'text_file' => $log_filename,  // Sets the target log file
			'text_entry_format' => '{DATETIME} {PRIORITY} {MESSAGE}'  // Sets the format of each line
			),
			\Joomla\CMS\Log\Log::ALL,  // Sets messages of all log levels to be sent to the file
			array('com_flexicontent.importcsv')  // category of logged messages
		);

		// ***
		// *** Execute according to task
		// ***

		switch ($task)
		{
			// ***
			// *** RESET/CLEAR an already started import task, e.g. import process was interrupted for some reason
			// ***

			case 'clearcsv':
				FlexicontentImportRows::remove($session->get('csvimport_rows', null, 'flexicontent'));
				$session->set('csvimport_rows', null, 'flexicontent');
				$this->clearRetainedCsv($app);

				// Clear any import data from session
				$conf = $has_zlib ? base64_encode(zlib_encode(serialize(null), -15)) : base64_encode(serialize(null));

				$session->set('csvimport_config', $conf, 'flexicontent');
				$session->set('csvimport_lineno', 0, 'flexicontent');
				FlexicontentImportRows::removeJob($session->get('csvimport_job', null, 'flexicontent'));
				$session->set('csvimport_job', null, 'flexicontent');

				// Set a message that import task was cleared and redirect
				$app->enqueueMessage('Import task cleared', 'notice');
				$this->setRedirect($link);

				return;
			break;

			// ***
			// *** CONTINUE an already started (multi-step) import task
			// ***

			case 'importcsv':

				$conf   = $session->get('csvimport_config', "", 'flexicontent');
				$conf		= unserialize($conf ? ($has_zlib ? zlib_decode(base64_decode($conf)) : base64_decode($conf)) : "");

				$lineno = $session->get('csvimport_lineno', 999999, 'flexicontent');

				if (empty($conf))
				{
					echo '<b style="color:red">ERROR:</b> Session conf is empty &mdash; import task not initialized or session expired.<br/>';
					jexit();
				}

				// CONTINUE to do the import
				// ...
			break;

			// ***
			// *** INITIALIZE (prepare) import by getting configuration and reading CSV file
			// ***

			case 'initcsv':
			case 'testcsv':

				$conf  = array();
				$conf['failure_count'] = $conf['success_count'] = 0;

				// Retrieve Basic configuration
				$conf['id_col'] = $jinput->get('id_col', 0, 'int');
				$conf['type_id']  = $jinput->get('type_id', 0, 'int');
				$conf['language'] = $jinput->get('language', '', 'string');
				$conf['state']    = $jinput->get('state', '', 'int');
				$conf['access']   = $jinput->get('access', '', 'int');

				// Main and secondary categories
				$conf['maincat'] 	= $jinput->get('maincat', 0, 'int');
				$conf['maincat_col'] = $jinput->get('maincat_col', 0, 'int');
				$conf['seccats'] = $jinput->get('seccats', array(), 'array');
				$conf['seccats'] = ArrayHelper::toInteger($conf['seccats']);
				$conf['seccats_col'] = $jinput->get('seccats_col', 0, 'int');

				// Tags
				$conf['tags_col'] = $jinput->get('tags_col', 0, 'int');
				$conf['tags_ids'] = array_values(array_filter(ArrayHelper::toInteger($jinput->get('tags_ids', array(), 'array'))));

				// Publication: META data
				$conf['created_by_col'] = $jinput->get('created_by_col', 0, 'int');
				$conf['modified_by_col'] = $jinput->get('modified_by_col', 0, 'int');

				// Publication: META data
				$conf['metadesc_col'] = $jinput->get('metadesc_col', 0, 'int');
				$conf['metakey_col'] = $jinput->get('metakey_col', 0, 'int');
				$conf['custom_ititle_col'] = $jinput->get('custom_ititle_col', 0, 'int');

				// Publication: dates
				$conf['modified_col'] = $jinput->get('modified_col', 0, 'int');
				$conf['created_col'] = $jinput->get('created_col', 0, 'int');
				$conf['publish_up_col'] = $jinput->get('publish_up_col', 0, 'int');
				$conf['publish_down_col'] = $jinput->get('publish_down_col', 0, 'int');

				// Advanced configuration
				$conf['ignore_unused_cols'] = $jinput->get('ignore_unused_cols', 0, 'int');
				$conf['items_per_step'] = $jinput->get('items_per_step', 5, 'int');

				if ($conf['items_per_step'] > 50)
				{
					$conf['items_per_step'] = 50;
				}

				if (! $conf['items_per_step'])
				{
					$conf['items_per_step'] = 5;
				}

				// CSV file format
				$conf['mval_separator']   = $jinput->get('mval_separator', '', 'string');
				$conf['mprop_separator']  = $jinput->get('mprop_separator', '', 'string');
				$conf['field_separator']  = $jinput->get('field_separator', '', 'string');
				$conf['enclosure_char']   = $jinput->get('enclosure_char', '', 'string');
				$conf['record_separator'] = $jinput->get('record_separator', '', 'string');
				$conf['fc_csv_escaped']   = $jinput->getInt('fc_csv_escaped', 0);
				$conf['debug_records']    = $jinput->get('debug_records', 0, 'int');  // Debug, print parsed data without importing

				// ***
				// *** Obligatory form fields, js validation should have prevented form submission but check anyway
				// ***

				// Check for the required Content Type Id
				if (!$conf['type_id'])
				{
					$app->enqueueMessage('Please select Content Type for the imported items', 'error');
					$app->redirect($link);
				}

				// Check for the required main category
				if (!$conf['maincat'] && !$conf['maincat_col'])
				{
					$app->enqueueMessage('Please select main category for the imported items', 'error');
					$app->redirect($link);
				}

				// ***
				// *** Check for (required) CSV file format variables, js validation should have prevented form submission but check anyway
				// ***

				if ($conf['mval_separator'] == '' || $conf['mprop_separator'] == '')
				{
					$app->enqueueMessage('CSV format not valid, please enter multi-value, and multi-property Separators', 'error');
					$app->redirect($link);
				}

				if ($conf['field_separator'] == '' || $conf['record_separator'] == '')
				{
					$app->enqueueMessage('CSV format not valid, please enter Field Separator and Item Separator', 'error');
					$app->redirect($link);
				}

				// Retrieve the uploaded CSV file
				$csvfile = $_FILES['csvfile']['tmp_name'] ?? '';
				$prev_csv_key = 'com_flexicontent.import.csvfile';

				if (is_file($csvfile))
				{
					// Keep a copy of the uploaded file, so that it need not be selected again after returning to the form (test / error)
					$this->clearRetainedCsv($app);
					$tempDir = realpath(sys_get_temp_dir());
					$siteDir = realpath(JPATH_ROOT);
					$keep_path = $tempDir && $siteDir && !str_starts_with($tempDir . DIRECTORY_SEPARATOR, $siteDir . DIRECTORY_SEPARATOR)
						? tempnam($tempDir, 'fci') : false;
					$keep_name = basename((string) @$_FILES["csvfile"]["name"]);

					if ($keep_path && copy($csvfile, $keep_path))
					{
						$app->setUserState($prev_csv_key, array('path' => $keep_path, 'name' => $keep_name));
					}
					elseif ($keep_path)
					{
						unlink($keep_path);
					}
				}
				else
				{
					// No new file selected: use the file kept from a previous submit
					$prev_csv = $app->getUserState($prev_csv_key, null);

					if ($prev_csv && !empty($prev_csv['path']) && is_file($prev_csv['path']))
					{
						$csvfile = $prev_csv['path'];
					}
				}

				if (!is_file($csvfile))
				{
					$app->enqueueMessage('Upload file error!', 'error');
					$app->redirect($link);
				}

				// ***
				// *** Retrieve CSV file format variables, EXPANDING the Escape Characters like '\n' ... provided by the form
				// ***

				$pattern = '/(?<!\\\)(\\\(?:n|r|t|v|f|[0-7]{1,3}|x[0-9a-f]{1,2}))/i';
				$replace = 'eval(\'return "$1";\')';

				$conf['mval_separator']  = preg_replace_callback(
					$pattern,
					function ($matches) {
						$r = $matches[1];
						eval("\$r = \"$r\";");

						return $r;
					},
					$conf['mval_separator']
				);

				$conf['mprop_separator']  = preg_replace_callback(
					$pattern,
					function ($matches) {
						$r = $matches[1];
						eval("\$r = \"$r\";");

						return $r;
					},
					$conf['mprop_separator']
				);

				$conf['field_separator']  = preg_replace_callback(
					$pattern,
					function ($matches) {
						$r = $matches[1];
						eval("\$r = \"$r\";");

						return $r;
					},
					$conf['field_separator']
				);

				$conf['enclosure_char']   = preg_replace_callback(
					$pattern,
					function ($matches) {
						$r = $matches[1];
						eval("\$r = \"$r\";");

						return $r;
					},
					$conf['enclosure_char']
				);

				$conf['record_separator'] = preg_replace_callback(
					$pattern,
					function ($matches) {
						$r = $matches[1];
						eval("\$r = \"$r\";");

						return $r;
					},
					$conf['record_separator']
				);

				// ***
				// *** Read & Parse the CSV file according the given format
				// ***

				$contents = FLEXIUtilities::csvstring_to_array(file_get_contents($csvfile), $conf['field_separator'], $conf['enclosure_char'], $conf['record_separator']);

				// Only item exports using this convention can distinguish a marker from a literal apostrophe.
				if (!empty($conf['fc_csv_escaped']))
				{
					array_walk_recursive($contents, static function (&$cell)
					{
						if (preg_match("/^'+[=+\\-@\t\r]/", (string) $cell))
						{
							$cell = substr($cell, 1);
						}
					});
				}

				// Basic error checking, for empty data
				if (!$contents || count($contents[0]) <= 0)
				{
					$app->enqueueMessage('CSV file format is not correct!', 'error');
					$app->redirect($link);
				}

				// Only the header row was found: the Item Separator did not match anything in the file, the whole file was read as a single row
				if (count($contents) < 2)
				{
					$app->enqueueMessage(
						'CSV file has no item rows: Item Separator [ ' . htmlspecialchars($jinput->get('record_separator', '', 'string')) . ' ] was not found in the file. '
						. 'Use a single backslash to write a new line, e.g. <b>\n~~</b> (and not <b>\\\\n~~</b>)',
						'error'
					);
					$app->redirect($link);
				}

				// ***
				// *** Get field names (from the header line (row 0), and remove it form the data array
				// ***

				$conf['columns'] = flexicontent_html::arrayTrim($contents[0]);
				unset($contents[0]);
				foreach ($conf['columns'] as $i => $v)
				{
					// Only Printable latin ASCII in fieldname. This will also remove any UTF-8 BOM header at first column name ...
					$conf['columns'][$i] = preg_replace('/[\x00-\x1F\x7F-\xFF]/', '', $v);
				}

				$q = $db->getQuery(true)
					->select('fi.*')
					->from('#__flexicontent_fields AS fi')
					->join('INNER', '#__flexicontent_fields_type_relations AS ftrel ON ftrel.field_id = fi.id AND ftrel.type_id = ' . (int) $conf['type_id'])
					;
				$conf['custom_fields'] = $db->setQuery($q)->loadObjectList('name');

				// Prevent automated raw insertion of tags, we will use special code
				unset($conf['custom_fields']['tags']);

				// ***
				// *** Check for REQUIRED columns and decide CORE property columns to use
				// ***

				$conf['core_props'] = array();
				$conf['attribs'] = array();
				$conf['metadata'] = array();

				if ($conf['id_col'] && !in_array('id', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'id\'</b> (Item ID)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['id_col'])
				{
					$conf['core_props']['id'] = 'Item ID';
				}

				if (!in_array('title', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'title\'</b>', 'error');
					$app->redirect($link);
				}

				$conf['core_props']['title'] = 'Title (core)';
				$conf['core_props']['text']  = 'Description (core)';
				$conf['core_props']['alias'] = 'Alias (core)';

				if ($conf['language'] == '-99' && !in_array('language', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'language\'</b>', 'error');
					$app->redirect($link);
				}
				elseif ($conf['language'] == '-99')
				{
					$conf['core_props']['language'] = 'Language';
				}

				if ($conf['state'] == '-99' && !in_array('state', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'state\'</b>', 'error');
					$app->redirect($link);
				}
				elseif ($conf['state'] == '-99')
				{
					$conf['core_props']['state'] = 'State';
				}

				if ($conf['access'] === 0 && !in_array('access', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'access\'</b>', 'error');
					$app->redirect($link);
				}
				elseif ($conf['access'] === 0)
				{
					$conf['core_props']['access'] = 'Access';
				}

				if ($conf['maincat_col'] && !in_array('catid', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'catid\'</b> (Primary category)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['maincat_col'])
				{
					$conf['core_props']['catid'] = 'Primary category';
				}

				if ($conf['seccats_col'] && !in_array('cid', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'cid\'</b> (Secondary categories)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['seccats_col'])
				{
					$conf['core_props']['cid'] = 'Secondary categories';
				}

				if ($conf['created_col'] && !in_array('created', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'created\'</b> (Creation date)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['created_col'])
				{
					$conf['core_props']['created'] = 'Creation Date';
				}

				if ($conf['created_by_col'] && !in_array('created_by', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'created_by\'</b> (Creator - Author)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['created_by_col'])
				{
					$conf['core_props']['created_by'] = 'Creator (Author)';
				}

				if ($conf['modified_col'] && !in_array('modified', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'modified\'</b> (Modification date)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['modified_col'])
				{
					$conf['core_props']['modified'] = 'Modification Date';
				}

				if ($conf['modified_by_col'] && !in_array('modified_by', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'modified_by\'</b> (Last modifier)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['modified_by_col'])
				{
					$conf['core_props']['modified_by'] = 'Last modifier';
				}

				if ($conf['metadesc_col'] && !in_array('metadesc', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'metadesc\'</b> (META Description)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['metadesc_col'])
				{
					$conf['core_props']['metadesc'] = 'META Description';
				}

				if ($conf['metakey_col'] && !in_array('metakey', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'metakey\'</b> (META Keywords)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['metakey_col'])
				{
					$conf['core_props']['metakey'] = 'META Keywords';
				}

				if ($conf['custom_ititle_col'] && !in_array('custom_ititle', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'custom_ititle\'</b> (Custom &lt;title&gt;)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['custom_ititle_col'])
				{
					$conf['attribs']['custom_ititle'] = 'Custom &lt;title&gt;';
				}

				if ($conf['publish_up_col'] && !in_array('publish_up', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'publish_up\'</b> (Start publication date)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['publish_up_col'])
				{
					$conf['core_props']['publish_up'] = 'Start publication date';
				}

				if ($conf['publish_down_col'] && !in_array('publish_down', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'publish_down\'</b> (End publication Date)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['publish_down_col'])
				{
					$conf['core_props']['publish_down'] = 'End publication Date';
				}

				if ($conf['tags_col'] == 1 && !in_array('tags_names', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'tags_names\'</b> (Comma separated list of tag names)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['tags_col'] == 1)
				{
					$conf['core_props']['tags_names'] = 'Tag names';
					$tags_model	= $this->getModel('tags');
				}

				if ($conf['tags_col'] == 2 && !in_array('tags_raw', $conf['columns']))
				{
					$app->enqueueMessage('CSV file lacks column <b>\'tags_raw\'</b> (Comma separated list of tag ids)', 'error');
					$app->redirect($link);
				}
				elseif ($conf['tags_col'] == 2)
				{
					$conf['core_props']['tags_raw'] = 'Tags';
					$tags_model	= $this->getModel('tags');
				}

				// Tags selected in the import form (use only existing tag ids), assigned to all items:
				// options 'b', 'c' add them to the tags of the column, option 'd' uses only them (required)
				$conf['tags_ids'] = $conf['tags_col'] && $conf['tags_ids']
					? $db->setQuery('SELECT id FROM #__flexicontent_tags WHERE id IN (' . implode(',', $conf['tags_ids']) . ')')->loadColumn()
					: array();

				if ($conf['tags_col'] == 3 && !$conf['tags_ids'])
				{
					$app->enqueueMessage('Please select the tags to assign to all imported items (Tags TAB)', 'error');
					$app->redirect($link);
				}

				// ***
				// *** Verify that custom specified item ids do not already exist
				// ***

				$conf['existing_ids'] = array();

				if ($conf['id_col'])
				{
					// Get 'id' column no
					$id_col_no = 0;

					foreach ($conf['columns'] as $col_no => $column)
					{
						if ($conf['columns'][$col_no] == 'id')
						{
							$id_col_no = $col_no;
							break;
						}
					}

					// Get custom IDs in csv file
					$custom_id_arr = array();

					foreach ($contents as $fields)
					{
						$custom_id_arr[] = (int) $fields[$id_col_no];
					}

					$custom_id_list = "'" . implode("','", $custom_id_arr) . "'";

					// Cross check them if they already exist in the DB
					$q = "SELECT id FROM #__content WHERE id IN (" . $custom_id_list . ")";
					$db->setQuery($q);
					$conf['existing_ids'] = array_flip($db->loadColumn());

					// Throw error if we are only IMPORTING (creating) new items but existing item ids were found
					if ($conf['id_col'] == 1 && $conf['existing_ids'] && count($conf['existing_ids']))
					{
						$app->enqueueMessage('File has ' . count($conf['existing_ids']) . ' item IDs that already exist: ' . implode(", ", array_keys($conf['existing_ids'])) . ', <br/>Please fix or enable -updating- of existing items too', 'error');
						$app->redirect($link);
					}

					// Throw error if we are only UPDATING new items but not all item ids were found
					if ($conf['id_col'] == 3 && count($conf['existing_ids']) < count($custom_id_arr))
					{
						$existing_ids = array_keys($conf['existing_ids']);
						$missing_count = count($custom_id_arr) - count($existing_ids);
						$missing_ids   = array_diff($custom_id_arr, $existing_ids);
						$app->enqueueMessage('File has ' . $missing_count . ' item IDs that do not exist in DB : ' . implode(", ", $missing_ids) . ', <br/>Please fix or enable -creating- of existing items too', 'error');
						$app->redirect($link);
					}
				}

				// ***
				// *** Verify that all non core property columns are field names
				// ***

				$unused_columns = array();

				foreach ($conf['columns'] as $colname)
				{
					// Tag columns are known columns, they are used or ignored according to the Tags option (e.g. ignored for option 'd')
					if ($colname === 'tags_names' || $colname === 'tags_raw')
					{
						continue;
					}

					if (!isset($conf['core_props'][$colname]) && !isset($conf['custom_fields'][$colname]) && !isset($conf['attribs'][$colname]) && !isset($conf['metadata'][$colname]))
					{
						$unused_columns[] = $colname;
					}
				}

				if (count($unused_columns))
				{
					$types = flexicontent_html::getTypesList($_type_ids = false, $_check_perms = false, $_published = true);
					$typeName = htmlspecialchars($types[$conf['type_id']]->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
					$unused_columns = array_map(static function ($name) {
						return htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
					}, $unused_columns);

					if (!$conf['ignore_unused_cols'])
					{
						$app->enqueueMessage('
							File has unused ' . count($unused_columns) . ' columns : [ ' . implode(' ], [ ', $unused_columns) . ' ]' .
							' <br/><br/>Their fields (fieldnames in column header) are not assigned to chosen content type : <b>' . $typeName . '</b>' .
							' <br/><br/>Please enable option: <b>\'Ignore unused columns\'</b>',
							'warning'
						);
						$app->redirect($link);
					}
					else
					{
						$app->enqueueMessage('
							File has unused ' . count($unused_columns) . ' columns: <b>' . implode(', ', $unused_columns) . '</b>' .
							' <br/>These columns will be ignored, because their fields (fieldnames in column header) are not assigned to chosen <b>content type</b> :' . $typeName,
							'notice'
						);
					}
				}

				$conf['contents']   = & $contents;

				// ***
				// *** Verify that imported files exist in the media/documents folders
				// ***

				// Get fields that use files
				// The folders are given relative to the site root and must stay inside it
				$conf['media_folder'] = flexicontent_security::siteRelativeFolder($jinput->get('media_folder', '', 'string'));
				$conf['docs_folder']  = flexicontent_security::siteRelativeFolder($jinput->get('docs_folder', '', 'string'));

				if ($conf['media_folder'] === false || $conf['docs_folder'] === false)
				{
					$app->enqueueMessage('The media folder and the documents folder must be existing folders inside the site, given relative to the site root', 'error');
					$app->redirect($link);
				}

				// Files are imported only from a folder made for them, not from the site root or from a folder of the system
				// (temporary files, e.g. the CSV files that other users uploaded, cache, logs, administrator)
				$file_field_folders = array('image' => 'media_folder', 'file' => 'docs_folder', 'mediafile' => 'docs_folder');
				$used_folders = array();

				foreach ($conf['columns'] as $colname)
				{
					if (isset($conf['custom_fields'][$colname]->field_type, $file_field_folders[$conf['custom_fields'][$colname]->field_type]))
					{
						$used_folders[$file_field_folders[$conf['custom_fields'][$colname]->field_type]] = 1;
					}
				}

				foreach (array('media_folder', 'docs_folder') as $folder_var)
				{
					if (!$this->_isImportSourceFolder($conf[$folder_var], isset($used_folders[$folder_var])))
					{
						$app->enqueueMessage(
							'Files can not be imported from the folder "' . htmlspecialchars($conf[$folder_var], ENT_QUOTES, 'UTF-8') . '".'
							. ' Please use a folder made for the imported files (e.g. tmp/fcimport_docs or a sub-folder of images),'
							. ' and not the site root or the temporary, cache, log or administrator folder of the site',
							'error'
						);
						$app->redirect($link);
					}
				}

				/**
				 * All parameters are passed by reference so that they are modified in case of
				 * parse errors or missing file errors and the $task will be set to 'testcsv'
				 */
				$this->checkfiles($conf, $parse_log, $task);
				$this->parsevalues($conf, $parse_log, $task);

				// The preview and all import steps use contents_parsed only.
				unset($conf['contents'], $contents);

				if ($task === 'initcsv')
				{
					try
					{
						$job = FlexicontentImportRows::createJob();
					}
					catch (\RuntimeException $e)
					{
						$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CSV_CHECKPOINT_ERROR'), 'error');
						$this->setRedirect($link);
						return;
					}
					$previousRows = $session->get('csvimport_rows', null, 'flexicontent');
					if (\Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('csvimport_temp_rows', 0)
						&& !FlexicontentImportRows::save($conf, (int) $app->get('lifetime') * 60))
					{
						$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CSV_ROWS_FALLBACK'), 'notice');
					}

					// Store the row reference only after the file has been written successfully.
					$session->set('csvimport_config',
						( $has_zlib ? base64_encode(zlib_encode(serialize($conf), -15)) : base64_encode(serialize($conf)) ),
						'flexicontent'
					);

					$session->set('csvimport_lineno', 0, 'flexicontent');
					FlexicontentImportRows::removeJob($session->get('csvimport_job', null, 'flexicontent'));
					$session->set('csvimport_job', $job, 'flexicontent');

					$session->set('csvimport_rows', $conf['rows_id'] ?? null, 'flexicontent');
					FlexicontentImportRows::remove($previousRows);
					// Test/validation failures need the original upload. A prepared file-backed import does not.
					if (!empty($conf['rows_id'])) $this->clearRetainedCsv($app);

					// Set a message that import task was prepared and redirect
					$app->enqueueMessage(
						'Import task prepared. <br/>' .
						'File has ' . ($conf['rows_count'] ?? count($conf['contents_parsed'])) . ' records (content items)' .
						' and ' . count($conf['columns']) . ' columns (fields)',
						'message'
					);
					$this->setRedirect($link);

					return;
				}

				// ELSE -- task == 'testcsv'
				else
				{
					$conf['debug_records'] = $conf['debug_records'] ? $conf['debug_records'] : 2;
				}

			break;

			// ***
			// *** UNKNWOWN task, terminate
			// ***

			default:

				// Set an error message about unknown task and redirect
				$app->enqueueMessage('Unknown task: ' . $task, 'error');
				$this->setRedirect($link);

				return;

			break;
		}

		// ***
		// *** Handle each row (item) using store() method of the item model to create the items
		// ***

		if ($conf['tags_col'])
		{
			$tags_model = $this->getModel('tags');
		}

		$colcount  = count($conf['columns']);
		$itemcount = $conf['rows_count'] ?? count($conf['contents_parsed']);
		$items_per_call = $jinput->get('items_per_call', 0, 'int');
		$jinput->set('import_media_folder', $conf['media_folder']);
		$jinput->set('import_docs_folder', $conf['docs_folder']);
		$jinput->set('id_col', $conf['id_col']);
		$jinput->set('import_columns', $conf['columns']);  // A field that is not a column of the file keeps the values that the item has

		// A row that was started but not finished ended PHP (memory or time limit, exit in a plugin). Its item may exist already.
		// If the server stopped PHP the session was not stored, then only the file of the import knows the rows
		$interrupted = 0;

		if ($task === 'importcsv')
		{
			try
			{
				list($started, $finished) = FlexicontentImportRows::resumeJob($session->get('csvimport_job', null, 'flexicontent'));
			}
			catch (\RuntimeException $e)
			{
				echo '<b style="color:red">ERROR:</b> ' . \Joomla\CMS\Language\Text::_($e->getCode() === 409 ? 'FLEXI_CSV_STEP_RUNNING' : 'FLEXI_CSV_CHECKPOINT_ERROR') . '<br/>';
				jexit();
			}

			if ($finished < (int) $lineno || $started > $itemcount)
			{
				jexit('fail||||' . \Joomla\CMS\Language\Text::_('FLEXI_CSV_CHECKPOINT_ERROR'));
			}
			$lineno = $finished;
			$interrupted = $started > $finished ? $started : 0;
		}

		$lineno  = $task === 'testcsv' ? 1 : max($lineno, $interrupted) + 1;
		$linelim = $items_per_call ? $lineno + $items_per_call - 1 : $itemcount;
		$linelim = $linelim > $itemcount ? $itemcount : $linelim;


		// Try to prevent PHP timeouts, item saving can be slow when fields post-process media files
		@set_time_limit(300);

		if ($task === 'importcsv')
		{
			if (!empty($conf['rows_id']) && $lineno <= $linelim)
			{
				try
				{
					$conf['contents_parsed'] = FlexicontentImportRows::read($conf, $lineno, $linelim);
				}
				catch (\RuntimeException $e)
				{
					jexit('fail||||' . \Joomla\CMS\Language\Text::sprintf('FLEXI_CSV_ROWS_MISSING', $lineno - 1));
				}
			}

			// The browser advances its progress on success. Validate the batch before sending this prefix.
			echo 'success||||' . \Joomla\CMS\Session\Session::getFormToken() . '||||';

			// Do not import the row again, that would add the same item twice
			if ($interrupted)
			{
				$conf['failure_count']++;
				$msg = \Joomla\CMS\Language\Text::sprintf('FLEXI_CSV_ROW_INTERRUPTED', $interrupted);
				\Joomla\CMS\Log\Log::add($msg, \Joomla\CMS\Log\Log::WARNING, 'com_flexicontent.importcsv');
				echo $this->_failedItemMsg($msg);
				$this->checkpointRow($interrupted, true);
				$session->set('csvimport_lineno', $interrupted, 'flexicontent');
			}
		}

		for (; $lineno <= $linelim; $lineno++)
		{
			// Remember the row before it is stored, "finally" does not run if PHP ends inside it
			if ($task === 'importcsv')
			{
				$this->checkpointRow($lineno, false);
			}

			try
			{
				$_d = & $conf['contents_parsed'][$lineno];
				$data = array();
				$data['custom'] = array();
				$data['attribs']  = array();
				$data['metadata'] = array();

				$c_item_id = 0;
				$item = null;
				$data['id'] = 0;

				// Check the row before processing fields, which can create tags or import media.
				if ($task !== 'testcsv')
				{
					$c_item_id = $conf['id_col'] && isset($conf['core_props']['id']) ? (int) ($_d['id'] ?? 0) : 0;
					$isUpdate = $conf['id_col'] > 1 && $c_item_id > 0 && isset($conf['existing_ids'][$c_item_id]);
					if ($isUpdate)
					{
						$item = $itemmodel->getItem($c_item_id, false, true, 0);
						$canImportRow = $item && (int) $item->id === $c_item_id && $itemmodel->canEdit($item, $user);
					}
					else
					{
						$catid = (int) (isset($conf['core_props']['catid']) && isset($_d['catid']) ? $_d['catid'] : $conf['maincat']);
						$typeId = (int) $conf['type_id'];
						$canImportRow = $catid > 0 && $typeId > 0
							&& $user->authorise('core.create', 'com_content.category.' . $catid)
							&& $itemmodel->canCreateType(array($typeId));
					}

					if (!$canImportRow)
					{
						$conf['failure_count']++;
						$msg = 'Item no: ' . $lineno . ' : ' . \Joomla\CMS\Language\Text::_($isUpdate ? 'FLEXI_NO_ACCESS_EDIT' : 'FLEXI_NO_ACCESS_CREATE');
						\Joomla\CMS\Log\Log::add($msg, \Joomla\CMS\Log\Log::WARNING, 'com_flexicontent.importcsv');
						echo $this->_failedItemMsg($msg);
						continue;
					}

					$q = $db->getQuery(true)
						->select('fi.*')
						->from('#__flexicontent_fields AS fi')
						->join('INNER', '#__flexicontent_fields_type_relations AS ftrel ON ftrel.field_id = fi.id AND ftrel.type_id = ' . (int) $conf['type_id'])
						;
					$custom_fields = $db->setQuery($q)->loadObjectList('name');

					$_item = (object) array('type_id' => $conf['type_id']);

					foreach($custom_fields as $field)
					{
						FlexicontentFields::loadFieldConfig($field, $_item);
					}


					/**
					 * Assign field values to appropriates index of $data array
					 * so that they are used for binding / and by custom field saving
					 */
					foreach ($_d as $fieldname => $field_values)
					{
						// Manipulate the imported field values according to field configuration
						if (isset($custom_fields[$fieldname]))
						{
							$errors = null;
							$field_values = $this->manipulateImportFieldValues($custom_fields[$fieldname], $field_values, $errors);

							foreach ($errors as $err)
							{
								echo '<div>' . htmlspecialchars((string) $err, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
							}
						}

						if ($fieldname === 'tags_names')
						{
							if ($conf['tags_col'] == 1)
							{
								// Get tag names from comma separated list, filtering out bad characters
								$remove = array("\n", "\r\n", "\r");
								$tns_list = str_replace($remove, ' ', $field_values);
								$tns_list = strip_tags($tns_list);
								$tns_list = preg_replace("/[\"\\\]/u", "", $tns_list);  //  "/[\"'\\\]/u"
								$tns = array_unique(preg_split("/\s*,\s*/u", $tns_list));
								$tns_quoted = array();

								foreach ($tns as $tindex => $tname)
								{
									if ($tname)
									{
										$tns_quoted[] = $db->Quote($tname);
									}
								}

								if (count($tns_quoted))
								{
									$tns_list_quoted = implode(",", $tns_quoted);
									$q = "SELECT name FROM #__flexicontent_tags WHERE name IN (" . $tns_list_quoted . ")";
									$db->setQuery($q);
									$tns_e = $db->loadColumn();
									$tns_m = array_diff($tns, $tns_e);

									if (count($tns_m))
									{
										// Create a newline separated list of tag names and then import missing tags,
										// thus making sure they are inserted into the tags DB table if not already present
										$tns_list_m = implode("\n", $tns_m);
										$tags_model->importList($tns_list_m);
									}

									// Get tag ids
									$q = "SELECT id FROM #__flexicontent_tags WHERE name IN (" . $tns_list_quoted . ")";
									$db->setQuery($q);
									$data['tag'] = $db->loadColumn();
								}
							}
						}

						elseif ($fieldname === 'tags_raw')
						{
							if ($conf['tags_col'] == 2)
							{
								// Get tag ids from comma separated list, filtering out bad characters
								$_tis_list = preg_replace("/[\"'\\\]/u", "", $field_values);
								$_tis = array_unique(array_map('intval', explode(',', $_tis_list)));
								$_tis = array_flip($_tis);

								// Check to use only existing tag ids
								$_tis_list = implode(",", array_keys($_tis));
								$q = "SELECT id FROM #__flexicontent_tags WHERE id IN (" . $_tis_list . ")";
								$db->setQuery($q);
								$data['tag'] = $db->loadColumn();
							}
						}

						elseif (isset($conf['core_props'][$fieldname]))
						{
							$data[$fieldname] = $field_values;
						}

						elseif ($fieldname === 'attribs')
						{
							$data['attribs'] = $field_values;
						}

						elseif ($fieldname === 'metadata')
						{
							$data['metadata'] = $field_values;
						}

						else
						{
							$data['custom'][$fieldname] = $field_values;
						}
					}
				}

				// Use the same ID that was authorized above.
				$data['id'] = $item ? (int) $item->id : 0;

				$data['vstate']  = 2;

				// Tags selected in the import form, assigned to all items
				if ($conf['tags_col'] == 3)
				{
					$data['tag'] = $conf['tags_ids'];
				}
				elseif ($conf['tags_ids'])
				{
					$data['tag'] = array_values(array_unique(array_merge(isset($data['tag']) ? (array) $data['tag'] : array(), $conf['tags_ids'])));
				}

				if (!$data['id'])
				{
					$data['type_id'] = (int) $conf['type_id'];
					$data['language']= isset($data['language']) ? $data['language'] : $conf['language'];
					$data['state']   = isset($data['state'])    ? $data['state']    : $conf['state'];
					$data['access']  = isset($data['access'])   ? $data['access']   : $conf['access'];

					$data['catid']   = isset($catid) ? $catid : (int) $conf['maincat'];
					$data['cid']     = isset($data['cid'])      ? $data['cid']      : $conf['seccats'];
				}

				// ***
				// *** CREATE / UPDATE --OR-- UPDATE-only CASEs with item ID given
				// ***

				if ($item)
				{
					// Maintain content type for existing items
					$data['type_id'] = $item->type_id;

					// IMPORTANT: Get existing field values for the item
					$items = array($item);
					$items_custom_values = FlexicontentFields::getCustomFieldValues($items, 'item');
					$data_custom = $data['custom'];  // Backup field values from file
					$data['custom'] = reset($items_custom_values); // Get data of first item
					$changed_fields = array_keys($data_custom);

					// Override existing item field values with those from file
					foreach ($data_custom as $i => $v)
					{
						$data['custom'][$i] = $v;
					}

					// Backup attribs from file
					$data_attribs = $data['attribs'];

					if (!is_array($item->attribs) && !is_object($item->attribs))
					{
						$item->attribs = new \Joomla\Registry\Registry($item->attribs);
					}

					$data['attribs'] = is_object($item->attribs) ? $item->attribs->toArray() : $item->attribs;

					// Override existing item attribs with those from file
					foreach ($data_attribs as $i => $v)
					{
						$data['attribs'][$i] = $v;
					}

					$data_metadata = $data['metadata'];  // Backup metadata from file

					if (!is_array($item->metadata) && !is_object($item->metadata))
					{
						$item->metadata = new \Joomla\Registry\Registry($item->metadata);
					}

					$data['metadata'] = is_object($item->metadata) ? $item->metadata->toArray() : $item->metadata;

					// Override existing item metadata with those from file
					foreach ($data_metadata as $i => $v)
					{
						$data['metadata'][$i] = $v;
					}
				}
				//echo '<pre>'; print_r($data); echo '</pre>'; exit;

				$isNew = $data['id'] == 0;
				$itemmodel->changedCustomFields = !$isNew && $item ? $changed_fields : null;  // The others keep their stored value
				$importId = $isNew && in_array($conf['id_col'], array(1, 2)) ? max(0, $c_item_id) : 0;

				// If testing format then output some information
				if ($task === 'testcsv')
				{
					if ($lineno == 1)
					{
						$parse_log .= '
							<span class="fc-mssg fc-info">
							Testing file format <br/>
							COLUMNS: ' . htmlspecialchars(implode(', ', $conf['columns']), ENT_QUOTES, 'UTF-8') . '<br/>
							</span><hr/>
						';
					}

					foreach ($_d as $i => $flddata)
					{
						if (is_string($_d[$i]))
						{
							if (StringHelper::strlen($_d[$i]) > 80)
							{
								$_d[$i] = StringHelper::substr(strip_tags($_d[$i]), 0, 80) . ' ... ';
							}
						}
					}

					if ($lineno <= $conf['debug_records'])
					{
						$parse_log .= "<pre><b>Item no $lineno:</b>\n" . htmlspecialchars(print_r($_d, true), ENT_QUOTES, 'UTF-8') . "</pre><hr/>";
					}
					else
					{
						$parse_log .= "<b>Item no $lineno:</b> <br/>" .
						"<u>TITLE</u>: " . htmlspecialchars((string) $_d['title'], ENT_QUOTES, 'UTF-8') . "<br/>" .
						"<u>TEXT</u>: " . htmlspecialchars((string) $_d['text'], ENT_QUOTES, 'UTF-8') . "<hr/>";
					}
				}

				// Otherwise (if not testing) try to create / update the item by using Item Model's store() method
				elseif (!$this->storeImportedItem($itemmodel, $data, $importId, !empty($isUpdate)))
				{
					$conf['failure_count']++;
					$msg = 'Failed item no: ' . $lineno . ". titled as: '" . $data['title'] . "' : " . $itemmodel->getError();
					\Joomla\CMS\Log\Log::add($msg, \Joomla\CMS\Log\Log::WARNING, 'com_flexicontent.importcsv');
					echo $this->_failedItemMsg($msg);
				}

				// Item record successfully stored
				else
				{
					$conf['success_count']++;
					$msg = 'Imported item no: ' . $lineno . ". titled as: '" . $data['title'] . "'";
					\Joomla\CMS\Log\Log::add($msg, \Joomla\CMS\Log\Log::INFO, 'com_flexicontent.importcsv');
					echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . "<br/>";
				}
			}
			catch (\Throwable $e)
			{
				$conf['failure_count']++;
				$msg = 'Failed item no: ' . $lineno . (isset($data['title']) ? ". titled as: '" . $data['title'] . "'" : '') . ' : UNCAUGHT ERROR: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
				\Joomla\CMS\Log\Log::add($msg, \Joomla\CMS\Log\Log::WARNING, 'com_flexicontent.importcsv');
				echo $this->_failedItemMsg($msg);
			}
			finally
			{
				// Every attempted row counts, including permission failures and caught exceptions.
				if ($task === 'importcsv')
				{
					$this->checkpointRow($lineno, true);
					$session->set('csvimport_lineno', $lineno, 'flexicontent');
				}
			}
		}

		// fclose($fp);

		// Done nothing more to do
		if ($task === 'testcsv')
		{
			echo $parse_log;
			echo "\n\n\n" . '<b>please click</b> <a href="' . $link . '">here</a> to return previous page' . "\n\n\n";
			jexit();
		}

		// When import is finished clean cache (after the loop $lineno is the next line to import)
		if ($lineno > $itemcount)
		{
			FlexicontentImportRows::remove($conf['rows_id'] ?? null);
			$session->set('csvimport_rows', null, 'flexicontent');
			$this->clearRetainedCsv($app);
			// The import can be asked for its last row again, the session has it now
			$session->set('csvimport_lineno', $itemcount, 'flexicontent');
			// Clean item's cache
			$cache = FLEXIUtilities::getCache($group = '', 0);
			$cache->clean('com_flexicontent_items');
			$cache->clean('com_flexicontent_filters');
			$cache = FLEXIUtilities::getCache($group = '', 1);
			$cache->clean('com_flexicontent_items');
			$cache->clean('com_flexicontent_filters');

			// Set a total results message and redirect
			$msg =
				'Imported items: ' . $conf['success_count'] . ' , failed items: ' . $conf['failure_count'] .
				', please review (in the logs folder) the import log file: ' . $log_filename;

			// $app->enqueueMessage($msg, ($conf['failure_count']==0 && $conf['success_count']>0) ? 'message' : 'warning');
			// $this->setRedirect($link);  // commented out this via AJAX call now
		}

		jexit();
	}


	/** A batch can already have sent the success prefix when storage fails. */
	private function checkpointRow(int $row, bool $finished): void
	{
		try
		{
			FlexicontentImportRows::markRow($row, $finished);
		}
		catch (\RuntimeException $e)
		{
			jexit('||||checkpoint-error||||' . \Joomla\CMS\Language\Text::_('FLEXI_CSV_CHECKPOINT_ERROR'));
		}
	}

	/** Remove only this session's temporary copy, including the previous per-user format. */
	/**
	 * Store one row of the file. A new item counts against the item limit of its author ("Maximum number of items" of
	 * the author profile), as a new item of the item form does. An import that is run by a Super User is not limited.
	 *
	 * @param   object   $itemmodel  The item model
	 * @param   array    $data       The data of the row
	 * @param   mixed    $importId   The id of the import, passed to the model
	 * @param   boolean  $isUpdate   True when the row updates an existing item
	 *
	 * @return  boolean  The result of the store. A refusal by the limit is set as the error of the model
	 */
	protected function storeImportedItem($itemmodel, $data, $importId, $isUpdate)
	{
		$store = static function () use ($itemmodel, $data, $importId)
		{
			return $itemmodel->store($data, true, null, $importId);
		};

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		if ($isUpdate || $user->authorise('core.admin'))
		{
			return $store();
		}

		$author = !empty($data['created_by']) ? (int) $data['created_by'] : (int) $user->id;

		try
		{
			return flexicontent_db::storeWithinAuthorQuotas(
				\Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class), array($author => 1), $store
			);
		}
		catch (\DomainException $e)
		{
			$itemmodel->setError($e->getMessage());

			return false;
		}
	}


	private function clearRetainedCsv($app)
	{
		$key = 'com_flexicontent.import.csvfile';
		$previous = $app->getUserState($key);
		$app->setUserState($key, null);
		$path = $previous['path'] ?? '';
		if (!$path || !is_file($path) || is_link($path)) return;

		$legacy = rtrim($app->get('tmp_path', JPATH_ROOT . '/tmp'), '/\\') . '/fcimport_csv_' . (int) $app->getIdentity()->id . '.csv';
		if ($path === $legacy || (realpath(dirname($path)) === realpath(sys_get_temp_dir()) && str_starts_with(basename($path), 'fci')))
		{
			unlink($path);
		}
	}

	/**
	 * Create the HTML of a failed item message for the import progress page, which counts them (CSS class 'fc_import_failed')
	 *
	 * @param   string  $msg  The message
	 *
	 * @return  string
	 */
	protected function _failedItemMsg($msg)
	{
		return '<div class="fc_import_failed" style="color: #c00; font-weight: bold;">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div>';
	}


	/**
	 * Check that a folder may be the source of the files that an import registers
	 *
	 * The folder was already checked to be an existing folder inside the site, see flexicontent_security::siteRelativeFolder().
	 * A value of a file column may name a sub-folder too, so every file below the folder can be imported. Refused are:
	 * - the site root, when the import has a file column that uses the folder
	 * - the temporary folder of the site (it holds e.g. the CSV files that other users uploaded). Its sub-folders
	 *   can be used, the default import folders are such folders
	 * - the cache, log and administrator folders and their sub-folders
	 *
	 * @param   string   $folder  Folder relative to the site root, empty for the site root
	 * @param   boolean  $used    True if the import has a file column that reads files from the folder
	 *
	 * @return  boolean
	 */
	protected function _isImportSourceFolder($folder, $used = true)
	{
		if (!is_string($folder))
		{
			return false;
		}

		if ($folder === '')
		{
			return !$used;
		}

		$clean = static function ($path)
		{
			$path = $path !== false && $path !== null && $path !== '' ? realpath((string) $path) : false;

			if ($path === false)
			{
				return false;
			}

			$path = rtrim(str_replace('\\', '/', $path), '/');

			return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
		};

		$root = $clean(JPATH_SITE);
		$real = $root !== false ? $clean(JPATH_SITE . '/' . $folder) : false;

		if ($real === false || $real === $root)
		{
			return false;
		}

		$app = \Joomla\CMS\Factory::getApplication();

		// Refused, but not their sub-folders
		foreach (array(JPATH_SITE . '/tmp', $app->get('tmp_path')) as $path)
		{
			if ($real === $clean($path))
			{
				return false;
			}
		}

		// Refused together with their sub-folders
		foreach (array(JPATH_SITE . '/cache', JPATH_SITE . '/logs', JPATH_SITE . '/administrator', JPATH_ADMINISTRATOR, $app->get('log_path')) as $path)
		{
			$path = $clean($path);

			if ($path !== false && ($real === $path || strpos($real . '/', $path . '/') === 0))
			{
				return false;
			}
		}

		return true;
	}


	/**
	 * Logic to check existence of files that will be assigned to created items
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	protected function checkfiles(&$conf, &$parse_log, &$task)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$app = \Joomla\CMS\Factory::getApplication();
		$jinput = $app->input;

		$mfolder  = \Joomla\Filesystem\Path::clean(JPATH_SITE . DS . $conf['media_folder'] . DS);
		$dfolder  = \Joomla\Filesystem\Path::clean(JPATH_SITE . DS . $conf['docs_folder'] . DS);

		$ff_types_to_props = array('image' => 'originalname', 'file' => '_value_', 'mediafile' => '_value_');
		$ff_types_to_paths = array('image' => $mfolder, 'file' => $dfolder, 'mediafile' => $dfolder);
		$ff_names_to_types = array();

		foreach ($conf['custom_fields'] as $_fld)
		{
			if (isset($ff_types_to_props[$_fld->field_type]))
			{
				$ff_names_to_types[$_fld->name] = $_fld->field_type;
			}
		}

		// Fields that should be skipped from file checking
		$conf['skip_file_field'] = $jinput->get('skip_file_field', array(), 'array');

		// Get file field present in the header
		$ff_fields = array();

		foreach ($conf['columns'] as $col_no => $column)
		{
			$fld_name = $conf['columns'][$col_no];

			if (isset($ff_names_to_types[$fld_name]))
			{
				$ff_fields[$col_no] = $fld_name;
			}
		}

		// Get filenames from file columns
		$filedata_arr = array();

		foreach ($conf['contents'] as $lineno => $fields)
		{
			foreach ($ff_fields as $col_no => $fld_name)
			{
				$filedata_arr[$fld_name][$lineno] = $fields[$col_no];
			}
		}

		// echo "<pre>"; print_r($filedata_arr); jexit();
		if (count($filedata_arr))
		{
			$filenames_missing    = array();
			$filenames_unreadable = array();

			foreach ($filedata_arr as $fld_name => $filedata)
			{
				$field_type = $ff_names_to_types[$fld_name];
				$prop_name = $ff_types_to_props[$field_type];
				$srcpath_original = $ff_types_to_paths[$field_type];

				foreach ($filedata as $lineno => $field_data)
				{
					// Split multi-value field
					$vals = strlen($field_data) ? preg_split("/[\s]*" . $conf['mval_separator'] . "[\s]*/", $field_data) : array();
					$vals = flexicontent_html::arrayTrim($vals);
					unset($field_values);

					// Handle each value of the field
					$field_values = array();

					foreach ($vals as $i => $val)
					{
						// Split multiple property fields
						$props = strlen($val) ? preg_split("/[\s]*" . $conf['mprop_separator'] . "[\s]*/", $val) : array();
						$props = flexicontent_html::arrayTrim($props);
						unset($prop_arr);

						// Handle each property of the value
						foreach ($props as $j => $prop)
						{
							if (preg_match('/\[-(.*)-\]=(.*)/', $prop, $matches))
							{
								$prop_arr[$matches[1]] = $matches[2];
							}
						}

						$filename = '';
						$filename_tags = '';

						if (!isset($prop_arr))
						{
							$filename = $val;

							// Importable CSV export format, e.g. file.webp{Alt}...{/Alt} or file.zip{Altname}...{/Altname}{Desc}...{/Desc}
							// External files {URL}...{/URL} or http(s):// / ftp:// URLs have no file on the server, skip checking them
							if (preg_match('#^\{URL\}#', $filename) || preg_match('#^(?:https?|ftp)://#i', $filename))
							{
								$filename = '';
							}

							// Check only the filename, keeping the property tags to be added back to the value
							elseif (preg_match('#^(.*?)(\{[A-Za-z][A-Za-z0-9]*\}.*)$#s', $filename, $matches))
							{
								$filename      = trim($matches[1]);
								$filename_tags = $matches[2];
							}
						}
						else
						{
							$filename = $prop_arr[$prop_name];
						}

						if ($filename)
						{
							$path_parts = pathinfo($filename);
							$fext  = isset($path_parts['extension']) ? $path_parts['extension'] : '';
							$fname = $path_parts['filename'];

							//echo "<pre>"; print_r(\Joomla\Filesystem\Path::clean( $srcpath_original . $filename)); echo '</pre>';
							//echo "<pre>"; print_r(\Joomla\Filesystem\Path::clean( $srcpath_original . ($filename_LE = $fname . '.' . strtolower($fext)))); echo '</pre>';
							//echo "<pre>"; print_r(\Joomla\Filesystem\Path::clean( $srcpath_original . ($filename_UE = $fname . '.' . strtoupper($fext)))); echo '</pre>';

							$_filename = file_exists( \Joomla\Filesystem\Path::clean($srcpath_original . $filename) ) ? $filename : false;
							$_filename = $_filename ?:
								(file_exists( \Joomla\Filesystem\Path::clean($srcpath_original . ($filename_LE = $fname . '.' . strtolower($fext))) ) ? $filename_LE : false);
							$_filename = $_filename ?:
								(file_exists( \Joomla\Filesystem\Path::clean($srcpath_original . ($filename_UE = $fname . '.' . strtoupper($fext))) ) ? $filename_UE : false);

							if ($_filename)
							{
								// Update value in-place within the multi-value array instead of overwriting the entire cell
								if (!isset($prop_arr))
								{
									$vals[$i] = $_filename . $filename_tags;
								}
								else
								{
									$vals[$i] = str_replace(
										'[-' . $prop_name . '-]=' . $filename,
										'[-' . $prop_name . '-]=' . $_filename,
										$val
									);
								}
							}

							if (!$_filename)
							{
								$filenames_missing[$fld_name][$filename][] = $lineno;
							}

							// File exists but PHP can not read it (e.g. permissions of uploaded files), copying it during import would fail
							elseif (!is_readable(\Joomla\Filesystem\Path::clean($srcpath_original . $_filename)))
							{
								$filenames_unreadable[$fld_name][$_filename][] = $lineno;
							}
						}

						// Reconstruct the full cell value with all corrected filenames
						$col_no = array_search($fld_name, $ff_fields);
						$conf['contents'][$lineno][$col_no] = implode($conf['mval_separator'], $vals);
					}
				}
			}
			//echo '<pre>'; print_r($conf['contents']); echo '</pre>'; exit;

			// Cross check them if they already exist in the DB
			$non_skipped_files_found = false;

			if (count($filenames_missing))
			{
				foreach ($filenames_missing as $fld_name => $fld_files_missing)
				{
					if (in_array($fld_name, $conf['skip_file_field']))
					{
						continue;
					}

					if (!$non_skipped_files_found)
					{
						$parse_log .= '<span class="fc-mssg fc-error"> CSV File has FILE references to <b>missing media / document files</b>, <br/>please fix or <b>set EACH field to be skipped</b> from checking' . "\n";
						$non_skipped_files_found = true;

						if ($task != 'testcsv')
						{
							$parse_log .= '<br/><b>-- (DEBUG was auto enabled for first 2 records)</b>' . "\n";
							$task = 'testcsv';
						}

						$parse_log .= '</span>';
					}

					$field_type = $ff_names_to_types[$fld_name];
					$srcpath_original = $ff_types_to_paths[$field_type];
					$parse_log .= '
					<span class="fc-mssg fc-warning">
					FIELD: <b> ' . htmlspecialchars((string) $fld_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b> has ' . count($fld_files_missing) . ' missing filename(s) <br/>
					-- Not found in folder: <b> ' . htmlspecialchars((string) $srcpath_original, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' </b><br/>
					-- Missing filenames list: <br/> ';

					foreach ($fld_files_missing as $filename_missing => $line_nums)
					{
						$parse_log .= 'LINE ' . implode(',', $line_nums) . ': ' . htmlspecialchars((string) $filename_missing, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' <br/>';
					}

					$parse_log .= '
					</span>
					';
				}
			}

			// Files that exist but are not readable, importing them would fail (not skippable, fix file permissions)
			if (count($filenames_unreadable))
			{
				$parse_log .= '<span class="fc-mssg fc-error"> CSV File has FILE references to files that exist but <b>are not readable</b> by the web server (PHP), '
					. '<br/>please fix their <b>permissions</b> (e.g. files 644, folders 755), importing them would fail' . "\n";

				if ($task != 'testcsv')
				{
					$parse_log .= '<br/><b>-- (DEBUG was auto enabled for first 2 records)</b>' . "\n";
					$task = 'testcsv';
				}

				$parse_log .= '</span>';

				foreach ($filenames_unreadable as $fld_name => $fld_files_unreadable)
				{
					$field_type = $ff_names_to_types[$fld_name];
					$srcpath_original = $ff_types_to_paths[$field_type];
					$parse_log .= '
					<span class="fc-mssg fc-warning">
					FIELD: <b> ' . htmlspecialchars((string) $fld_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b> has ' . count($fld_files_unreadable) . ' not readable file(s) <br/>
					-- In folder: <b> ' . htmlspecialchars((string) $srcpath_original, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' </b><br/>
					-- Not readable filenames list: <br/> ';

					foreach ($fld_files_unreadable as $filename_unreadable => $line_nums)
					{
						$parse_log .= 'LINE ' . implode(',', $line_nums) . ': ' . htmlspecialchars((string) $filename_unreadable, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' <br/>';
					}

					$parse_log .= '
					</span>
					';
				}
			}

			$conf['filenames_missing'] = $filenames_missing;
			$conf['ff_types_to_paths'] = $ff_types_to_paths;
		}
	}


	/**
	 * Logic to parse field values strings, splitting every string to multiple values and possibly every value to multiple properties
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	protected function parsevalues(&$conf, &$parse_log, &$task)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$colcount = count($conf['columns']);
		$conf['contents_parsed'] = array();

		foreach ($conf['contents'] as $lineno => $fields)
		{
			if (count($fields) > $colcount)
			{
				$msg = "Redundadant columns at record row " . $lineno . ", Found # columns: " . count($fields) . " > expected: " . $colcount;
				\Joomla\CMS\Log\Log::add($msg, \Joomla\CMS\Log\Log::NOTICE, 'com_flexicontent.importcsv');

				if ($task === 'testcsv')
				{
					$parse_log .= $msg;
				}
			}

			// Handle each field of the item
			// $conf['contents_parsed'][$lineno] = array();

			// Prepare request variable used by the item's Model
			$data = array();

			foreach ($fields as $col_no => $field_data)
			{
				if ($col_no >= $colcount)
				{
					break;
				}

				$fieldname = $conf['columns'][$col_no];

				if (isset($conf['core_props'][$fieldname]))
				{
					$field_values = trim($field_data);
				}
				else
				{
					// Split multi-value field
					$vals = strlen($field_data) ? preg_split("/[\s]*" . $conf['mval_separator'] . "[\s]*/", $field_data) : array();
					$vals = flexicontent_html::arrayTrim($vals);

					// Handle each value of the field
					$field_values = array();

					foreach ($vals as $i => $val)
					{
						// Split multiple property fields
						$props = strlen($val) ? preg_split("/[\s]*" . $conf['mprop_separator'] . "[\s]*/", $val) : array();
						$props = flexicontent_html::arrayTrim($props);
						unset($prop_arr);

						// Handle each property of the value
						foreach ($props as $j => $prop)
						{
							if (preg_match('/\[-(.*)-\]=(.*)/', $prop, $matches))
							{
								$prop_arr[$matches[1]] = $matches[2];
							}
						}

						$field_values[] = isset($prop_arr) ? $prop_arr : $val;
					}
				}

				// $conf['contents_parsed'][$lineno][$fieldname] = $field_values;

				// Assign array of field values to the item data row
				if ($fieldname == 'id')
				{
					if ($conf['id_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'title' || $fieldname == 'text' || $fieldname == 'alias')
				{
					$data[$fieldname] = $field_values;
				}
				elseif ($fieldname == 'language')
				{
					if ($conf['language'] == '-99')
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'state')
				{
					if ($conf['state'] == '-99')
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'access')
				{
					if ($conf['access'] === 0)
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'catid')
				{
					if ($conf['maincat_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'cid')
				{
					if ($conf['seccats_col'])
					{
						$data[$fieldname] = preg_split("/[\s]*,[\s]*/", $field_values);
					}
				}
				elseif ($fieldname == 'tags_names' || $fieldname == 'tags_raw')
				{
					$data[$fieldname] = $field_values;  // *** TODO more during insertion ... check tags exist and create missing
				}
				elseif ($fieldname == 'created')
				{
					if ($conf['created_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'created_by')
				{
					if ($conf['created_by_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'modified')
				{
					if ($conf['modified_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'modified_by')
				{
					if ($conf['modified_by_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'metadesc')
				{
					if ($conf['metadesc_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'metakey')
				{
					if ($conf['metakey_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'custom_ititle')
				{
					if ($conf['custom_ititle_col'])
					{
						$data['attribs'][$fieldname] = reset($field_values);  // non-array
					}
				}
				elseif ($fieldname == 'publish_up')
				{
					if ($conf['publish_up_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				elseif ($fieldname == 'publish_down')
				{
					if ($conf['publish_down_col'])
					{
						$data[$fieldname] = $field_values;
					}
				}
				else
				{
					// Custom Fields
					$data[$fieldname] = $field_values;
				}
			}

			$conf['contents_parsed'][$lineno] = $data;
		}
	}


	/**
	 * Apply field mappings and custom code to the imported values.
	 *
	 * @return mixed
	 *
	 * @since 3.3
	 */
	protected function manipulateImportFieldValues($field, $values, & $errors)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$errors = array();
		if (empty($field->parameters))
		{
			return $values;
		}

		require_once dirname(__DIR__) . '/helpers/fieldvalues.php';

		return FlexicontentFieldValues::onImport($field, $values, $errors);
	}
}
