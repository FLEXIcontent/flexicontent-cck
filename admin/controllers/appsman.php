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

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentControllerBaseAdmin' => JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'base' . DS . 'baseadmin.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

// Manually import models in case used by frontend, then models will not be autoloaded correctly via getModel('name')
require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'models' . DS . 'appsman.php';
require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/security.php';

/**
 * FLEXIcontent Apps manager Controller
 *
 * @since 3.3
 */
class FlexicontentControllerAppsman extends FlexicontentControllerBaseAdmin
{
	var $records_dbtbl = null;
	var $records_jtable = null;

	var $record_name = 'appsman';
	var $record_name_pl = 'appsman';

	var $_NAME = 'APPSMAN';
	var $record_alias = 'not_applicable';

	var $runMode = 'standalone';

	var $exitHttpHead = null;
	var $exitMessages = array();
	var $exitLogTexts = array();
	var $exitSuccess  = true;

	static $allowed_tables = array(
		'flexicontent_fields',
		'flexicontent_types',
		'flexicontent_templates',
		'categories',
		'usergroups',
		'assets'
	);

	static $table_idcols = array(
		'flexicontent_fields' => 'id',
		'flexicontent_types' => 'id',
		'flexicontent_templates' => 'template',
		'categories' => 'id',
		'usergroups' => 'id',
		'assets' => 'id'
	);

	static $no_id_tables = array();

	/**
	 * Tables of Joomla itself. Only a Super User may add rows to them with an import file, and the columns that
	 * place a row in the tree (or link it to an access asset) are never taken from the file: Joomla calculates them
	 */
	static $core_tree_tables = array(
		'categories' => array('lft', 'rgt', 'level', 'path', 'asset_id'),
		'usergroups' => array('lft', 'rgt'),
	);


	/**
	 * Tell if the rows of a table of an import file may be added by the current user
	 *
	 * @param   string  $table_name   The table name without prefix
	 * @param   bool    $isSuperUser  True if the user is a Super User
	 *
	 * @return  bool
	 */
	public static function canImportTable($table_name, $isSuperUser)
	{
		return $isSuperUser || !isset(self::$core_tree_tables[(string) $table_name]);
	}


	/**
	 * Tell if a column of a row of an import file may be stored
	 *
	 * @param   string  $table_name  The table name without prefix
	 * @param   string  $col         The column name
	 *
	 * @return  bool
	 */
	public static function canImportColumn($table_name, $col)
	{
		return !isset(self::$core_tree_tables[(string) $table_name])
			|| !in_array(strtolower((string) $col), self::$core_tree_tables[(string) $table_name], true);
	}


	/**
	 * Place the imported rows of a Joomla tree table (user groups, categories) in the tree of this site
	 *
	 * The parent of a row is the imported copy of its parent when the file has it, an existing row of this site
	 * otherwise, and the top of the tree when neither exists. Then Joomla rebuilds the tree columns
	 *
	 * @param   object  $db          The database driver
	 * @param   string  $table_name  The table name without prefix
	 * @param   array   $id_map      Map of the row ids of the file to the new row ids
	 * @param   array   $parents     Map of the new row ids to the parent ids that the file had
	 * @param   object  $tree        A table object with a rebuild() method, or null
	 *
	 * @return  void
	 */
	public static function placeImportedTreeRows($db, $table_name, array $id_map, array $parents, $tree = null)
	{
		if (!isset(self::$core_tree_tables[(string) $table_name]) || !$parents)
		{
			return;
		}

		$top = (int) $db->setQuery(
			'SELECT id FROM #__' . $table_name . ' WHERE parent_id = 0 ORDER BY id ASC',
			0,
			1
		)->loadResult();

		foreach ($parents as $new_id => $file_parent)
		{
			$file_parent = (int) $file_parent;

			if (isset($id_map[(string) $file_parent]) && (int) $id_map[(string) $file_parent] !== (int) $new_id)
			{
				$parent_id = (int) $id_map[(string) $file_parent];
			}
			else
			{
				$parent_id = $file_parent > 0 && (int) $file_parent !== (int) $new_id
					? (int) $db->setQuery('SELECT id FROM #__' . $table_name . ' WHERE id = ' . $file_parent)->loadResult()
					: 0;
			}

			$db->setQuery(
				'UPDATE #__' . $table_name
				. ' SET parent_id = ' . (int) ($parent_id ?: $top)
				. ' WHERE id = ' . (int) $new_id
			)->execute();
		}

		if ($tree && method_exists($tree, 'rebuild'))
		{
			$tree->rebuild();
		}
	}


	/**
	 * Give the imported categories their permission asset
	 *
	 * The asset of a category is never taken from the file: the number would point to an asset of the site that the
	 * file comes from. Without an asset the permissions of the category could not be set apart from the component,
	 * and the items in it would not inherit from it. The asset lies under the asset of the parent category, or under
	 * the asset of the component for a category of the first level, as Joomla's category table places it.
	 *
	 * @param   object         $db        The database driver
	 * @param   array          $ids       The ids of the new categories
	 * @param   callable|null  $newAsset  Returns an asset table object (for the tests)
	 *
	 * @return  int  The number of assets that were made
	 */
	public static function createImportedCategoryAssets($db, array $ids, $newAsset = null)
	{
		$ids = array_values(array_filter(array_map('intval', $ids)));

		if (!$ids)
		{
			return 0;
		}

		$newAsset = $newAsset ?: static function () use ($db)
		{
			return new \Joomla\CMS\Table\Asset($db);
		};

		// Parents first: the asset of a child lies under the asset of its parent
		$rows = $db->setQuery(
			'SELECT id, parent_id, extension, title FROM #__categories'
			. ' WHERE id IN (' . implode(',', $ids) . ') AND (asset_id IS NULL OR asset_id = 0)'
			. ' ORDER BY lft ASC'
		)->loadObjectList();
		$made = 0;

		foreach ($rows as $row)
		{
			$parent_asset = (int) $db->setQuery(
				'SELECT a.id FROM #__categories AS c JOIN #__assets AS a ON a.id = c.asset_id'
				. ' WHERE c.id = ' . (int) $row->parent_id . ' AND c.parent_id > 0'
			)->loadResult();

			if (!$parent_asset)
			{
				$parent_asset = (int) $db->setQuery('SELECT id FROM #__assets WHERE name = ' . $db->quote((string) $row->extension))->loadResult();
			}

			if (!$parent_asset)
			{
				continue;
			}

			$name  = $row->extension . '.category.' . (int) $row->id;
			$asset = $newAsset();
			$asset->loadByName($name);
			$asset->setLocation($parent_asset, 'last-child');
			$asset->parent_id = $parent_asset;
			$asset->name      = $name;
			$asset->title     = (string) $row->title;

			if (empty($asset->rules))
			{
				$asset->rules = '{}';
			}

			if ($asset->check() && $asset->store())
			{
				$db->setQuery('UPDATE #__categories SET asset_id = ' . (int) $asset->id . ' WHERE id = ' . (int) $row->id)->execute();
				$made++;
			}
		}

		return $made;
	}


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
		$this->registerTask('initxml',  'import');
		$this->registerTask('clearxml',  'import');
		$this->registerTask('processxml', 'import');

		$this->registerTask('exportxml', 'export');
		$this->registerTask('exportsql', 'export');
		$this->registerTask('exportcsv', 'export');

		// Can manage ACL
		$this->canManage = FlexicontentHelperPerm::getPerm()->CanConfig;
	}


	/**
	 * Logic to add to export
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	function addtoexport()
	{
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app   = \Joomla\CMS\Factory::getApplication();
		$model = $this->getModel($this->record_name);
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$session  = \Joomla\CMS\Factory::getApplication()->getSession();

		// Calculate ACL access
		$is_authorised = $this->canManage;

		// Check access
		if (!$is_authorised)
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$app->redirect($this->returnURL);
		}


		/**
		 * Security Concern: check for allowed tables
		 */

		$table = strtolower($this->input->get('table', 'flexicontent_fields', 'cmd'));

		if (!in_array($table, self::$allowed_tables))
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ACCESS') . ' Table: ' . $table . ' not in allowed tables', 'error');
			$app->redirect($this->returnURL);
		}

		$ids_are_integers = $table != 'flexicontent_templates';

		/**
		 * Get rows ids
		 */

		$cid = $this->input->get('cid', array(), 'array');

		if ($ids_are_integers)
		{
			$cid = ArrayHelper::toInteger($cid);
		}

		$conf = $session->get('appsman_export', array(), 'flexicontent');
		if (!is_array($conf)) $conf = array();

		$count_new = 0;
		$count_old = 0;

		foreach ($cid as $_id)
		{
			if (!isset($conf[$table][$_id]))
			{
				$count_new++;
			}
			else
			{
				$count_old++;
			}

			$conf[$table][$_id] = 1;
		}


		/**
		 * Some tables have related DB data, add them
		 */

		$customHandler_msg = array();
		$customHandler = 'getRelatedIds_' . $table;

		if (is_callable(array($model, $customHandler)))
		{
			$related_ids = $model->$customHandler($cid);

			foreach ($related_ids as $_table => $_cid)
			{
				$customHandler_msg[] = '- added related ' . count($_cid) . ' records from <strong>' . $_table . '</strong>';

				foreach ($_cid as $_id)
				{
					$conf[$_table][$_id] = 1;
				}
			}
		}

		$customHandler_msg = empty($customHandler_msg) ? '' : "<br/>\n" . implode("<br/>\n", $customHandler_msg);

		/**
		 * Set row ids into session, and redirect back to refere with a message
		 */

		$session->set('appsman_export', $conf, 'flexicontent');

		$app->enqueueMessage('TABLE: <strong>' . $table . '</strong><br/>' . $count_new . ' new records added, ' . $count_old . ' existing records updated' . $customHandler_msg, 'notice');
		$this->setRedirect($this->returnURL);
	}


	/**
	 * Clear export configuration from session
	 *
	 * @return void
	 *
	 * @since	3.3
	 */
	public function exportclear()
	{
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app      = \Joomla\CMS\Factory::getApplication();
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();

		// Calculate access
		$is_authorised = $this->canManage;

		// Check access
		if (!$is_authorised)
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$app->redirect($this->returnURL);
		}

		$session->set('appsman_export', array(), 'flexicontent');

		$app->enqueueMessage('Export list cleared', 'notice');
		$this->setRedirect($this->returnURL);
	}


	/**
	 * Logic to import the configuration of an 'application', the 'process*' tasks are aliased to this task
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function import()
	{
		$task = strtolower($this->input->get('task', '', 'cmd'));
		if (in_array($task, array('initxml', 'processxml'), true))
		{
			flexicontent_security::requirePostToken();
		}
		else
		{
			\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));
		}

		$app      = \Joomla\CMS\Factory::getApplication();
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();
		$document = \Joomla\CMS\Factory::getApplication()->getDocument();
		$has_zlib = version_compare(PHP_VERSION, '5.4.0', '>=');

		$this->input->set('view', $this->record_name);
		$this->input->set('hidemainmenu', 1);

		// Get/Create the view
		$viewType   = $document->getType();
		$viewName   = $this->input->get('view', $this->default_view, 'cmd');
		$viewLayout = $this->input->get('layout', 'default', 'string');
		$view = $this->getView($viewName, $viewType, '', array('base_path' => $this->basePath, 'layout' => $viewLayout));

		// Get/Create the model
		$model = $this->getModel($this->record_name);

		// Push the model into the view (as default), later we will call the view display method instead of calling parent's display task, because it will create a 2nd model instance !!
		$view->setModel($model, true);
		$view->document = $document;

		// Calculate access
		$is_authorised = $this->canManage;

		// Check access
		if (!$is_authorised)
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$app->redirect($this->returnURL);
		}

		/**
		 * Execute according to task
		 */

		switch ($task)
		{
			/**
			 * RESET/CLEAR an already started import task, e.g. import process was interrupted for some reason
			 */

			case 'clearxml':

				// Clear any import data from session
				$session->set('appsman_config', '', 'flexicontent');

				// Set a message that import task was cleared and redirect
				$app->enqueueMessage('Import task cleared', 'notice');
				$app->redirect($this->returnURL);
				break;

			/**
			 * EXECUTE an already initialized (prepared) import task
			 */

			case 'processxml':

				$conf   = $session->get('appsman_config', "", 'flexicontent');
				$conf = $conf ? unserialize($has_zlib ? zlib_decode(base64_decode($conf)) : base64_decode($conf), array('allowed_classes' => false)) : null;

				if (empty($conf))
				{
					$app->setHeader('status', '200 OK', true);
					$app->enqueueMessage('Can not continue import, import task not initialized or already finished', 'error');
					$app->redirect($this->returnURL);
				}

				libxml_use_internal_errors(true);
				$xml = simplexml_load_string($conf['xml']);

				if (!$xml)
				{
					foreach(libxml_get_errors() as $error)
					{
						$err_msg[] = $error->message;
					}

					$app->setHeader('status', '500', true);
					$app->enqueueMessage('Can not parse XML file: ' . implode('<br>', $err_msg), 'error');
					$app->redirect($this->returnURL);
				}

				$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$nullDate = $db->getNullDate();

				$corePropsFields = array();
				if ($xml->xpath('./rows[@table="flexicontent_fields"]/row'))
				{
					$corePropsFields = $db->setQuery($db->getQuery(true)
						->select('*')
						->from('#__flexicontent_fields')
						->where('field_type = ' . $db->quote('coreprops'))
						->where('name LIKE ' . $db->quote('form_%'))
					)->loadObjectList('name');
				}

				// Import writes directly to the database, so check executable settings before any insert.
				if (!$user->authorise('core.admin'))
				{
					foreach ($xml->rows as $table)
					{
						$tableName = (string) $table['table'];
						if ($tableName !== 'flexicontent_fields' && $tableName !== 'flexicontent_types') continue;
						foreach ($table->row as $row)
						{
							if ($tableName === 'flexicontent_fields' && ((int) trim((string) $row->iscore, '"')
								|| isset($corePropsFields[trim((string) $row->name, '"')]))) continue;
							foreach ($row as $column => $value)
							{
								if (strcasecmp($column, 'attribs') !== 0) continue;
								$attribs = (string) FlexicontentModelAppsman::importValue($value);
								flexicontent_security::assertTrustedConfigurationChange('', $attribs, $user);
							}
						}
					}
				}

				// Consume the prepared import before writes so a failed or refreshed request cannot replay it.
				$session->set('appsman_config', '', 'flexicontent');
				$remap = array();

				foreach ($xml->rows as $table)
				{
					$table_name  = (string) $table->attributes()->table;
					$table_label = ucfirst(str_replace('flexicontent_', '', $table_name));
					$remap[$table_name] = array();

					$rows = $table->row;

					if (!count($rows))
					{
						continue;
					}

					if (!isset(self::$table_idcols[$table_name]))
					{
						continue;
					}

					// TODO: allow here assets too
					if ($table_name == 'assets' || $table_name == 'flexicontent_templates')
					{
						continue;
					}

					// User groups and categories belong to Joomla: adding them needs the Super User, as in Joomla's own managers
					if (!self::canImportTable($table_name, $user->authorise('core.admin')))
					{
						$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_APPSMAN_IMPORT_TABLE_NEEDS_SUPER_USER', $table_label), 'warning');
						continue;
					}

					echo "Doing table: " . $table_name . "<br/>";

					$id_colname   = self::$table_idcols[$table_name];
					$file_parents = array();

					foreach ($rows as $row)
					{
						$obj = new stdClass;
						$__idColVal     = isset($row->id)
							? (int) trim((string) $row->id, '"')
							: 0;
						$__nameColVal   = isset($row->name)
							? trim((string) $row->name, '"')
							: '';
						$__isCoreColVal = isset($row->iscore)
							? (int) trim((string) $row->iscore, '"')
							: 0;

						if ($table_name === 'flexicontent_fields' && $__nameColVal && isset($corePropsFields[$__nameColVal]))
						{
							/**
							 * Skip coreprops field columns, doing a remap of the existing 'coreprops' field in current website installation
							 */
							$remap[$table_name][(string)$__idColVal] = (int) $corePropsFields[$__nameColVal]->id;
							continue;
						}
						else if ($table_name === 'flexicontent_fields' && (int) $__isCoreColVal)
						{
							/**
							 * Skip core field columns, and maintain the ID (remapping to same ID)
							 */
							$remap[$table_name][(string)$__idColVal] = (int) $__idColVal;
							continue;
						}

						foreach ($row as $col => $val)
						{
							$val = FlexicontentModelAppsman::importValue($val);

							if ($col == $id_colname)
							{
								$old_id = $val;
							}

							// The place of a row in a Joomla tree is never taken from the file
							if (!self::canImportColumn($table_name, $col))
							{
								continue;
							}

							if ($col == 'checked_out_time')
							{
								$obj->$col = $nullDate;
							}
							elseif ($col == 'checked_out')
							{
								$obj->$col = 0;
							}
							else
							{
								$obj->$col = ($col == $id_colname && $table_name !== 'flexicontent_templates')
									? 0
									: $val;
							}
						}

						//echo 'Doing: ' . $table_name . ' row<br/>';
						//echo '<pre>' . print_r($obj, true) . '</pre>';

						// Insert record in DB
						$db->insertObject('#__'.$table_name, $obj);

						// Get id of the new record
						$new_id = (int) $db->insertid();
						$remap[$table_name][(string) $old_id] = $new_id;

						if (isset(self::$core_tree_tables[$table_name]) && $new_id)
						{
							$file_parents[$new_id] = isset($obj->parent_id) ? (int) $obj->parent_id : 0;
						}
					}

					// Let Joomla calculate the tree columns of the new user groups or categories
					if ($file_parents)
					{
						$tree = $table_name === 'usergroups'
							? new \Joomla\CMS\Table\Usergroup($db)
							: new \Joomla\CMS\Table\Category($db);
						self::placeImportedTreeRows($db, $table_name, $remap[$table_name], $file_parents, $tree);

						// The new categories get their own permission asset, under the asset of their parent
						if ($table_name === 'categories')
						{
							self::createImportedCategoryAssets($db, array_keys($file_parents));

							// The lists and forms read the category tree from a cache: the system plugin empties it on the next
							// page (site and back end), so that they know the new categories
							$session->set('clear_cats_cache', 1, 'flexicontent');
						}
					}
				}
				//echo "<pre>"; print_r($remap); exit;

				// Special handling tables
				foreach ($xml->rows as $table)
				{
					$table_name  = (string) $table->attributes()->table;
					$table_label = ucfirst(str_replace('flexicontent_', '', $table_name));

					$rows = $table->row;

					if (!count($rows))
					{
						continue;
					}

					$customHandler = 'doImport_' . $table_name;

					if (is_callable(array($model, $customHandler)))
					{
						$model->$customHandler($rows, $remap);
					}
				}

				// echo "<pre>"; print_r($xml); echo "</pre>";
				// CONTINUE to do the import task ...
				break;

			/**
			 * INITIALIZE (prepare) import by getting configuration and reading XML file
			 */

			case 'initxml':

				// Retrieve the temporary path of the uploaded file
				$xmlfile = $_FILES['xmlfile']['tmp_name'] ?? '';

				if (!is_string($xmlfile) || !is_file($xmlfile))
				{
					$app->enqueueMessage('Upload file error!', 'error');
					$app->redirect($this->returnURL);
				}

				$zip = new ZipArchive;
				$zip_result = $zip->open($xmlfile);

				if ($zip_result === true)
				{
					$conf['xml'] = $zip->getFromName('dbdata.xml');
				}
				elseif ($zip_result === ZipArchive::ER_NOZIP)
				{
					$conf['xml'] = file_get_contents($xmlfile);
				}
				else
				{
					$app->enqueueMessage('Error reading file', 'error');
					$app->redirect($this->returnURL);
				}

				// Set import configuration into session
				$session->set('appsman_config',
					( $has_zlib ? base64_encode(zlib_encode(serialize($conf), -15)) : base64_encode(serialize($conf)) ),
					'flexicontent'
				);

				// Set a message that import task was prepared and redirect
				$app->setHeader('status', '200 OK', true);
				$app->enqueueMessage('Import task prepared', 'message');
				$app->redirect($this->returnURL);
				break;

			/**
			 * UNKNWOWN task, terminate
			 */

			default:

				// Set an error message about unknown task and redirect
				$app->setHeader('status', '200 OK', true);
				$app->enqueueMessage('Unknown task: ' . $task, 'error');
				$app->redirect($this->returnURL);
				break;
		}

		// Call display method of the view, instead of calling parent's display task, because it will create a 2nd model instance !!
		$view->display();
	}


	/**
	 * Logic to export 'application' data into an archive, other export tasks are aliased to this task
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function export()
	{
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app      = \Joomla\CMS\Factory::getApplication();
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();
		$document = \Joomla\CMS\Factory::getApplication()->getDocument();

		$this->input->set('view', $this->record_name);
		$this->input->set('hidemainmenu', 1);

		// Get/Create the view
		$viewType   = $document->getType();
		$viewName   = $this->input->get('view', $this->default_view, 'cmd');
		$viewLayout = $this->input->get('layout', 'default', 'string');
		$view = $this->getView($viewName, $viewType, '', array('base_path' => $this->basePath, 'layout' => $viewLayout));

		// Get/Create the model
		$model = $this->getModel($this->record_name);

		// Push the model into the view (as default), later we will call the view display method instead of calling parent's display task, because it will create a 2nd model instance !!
		$view->setModel($model, true);
		$view->document = $document;

		// Calculate / check access
		$is_authorised = $user->authorise('core.admin', 'com_flexicontent');

		if (!$is_authorised)
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ACCESS'), 'error');
			$app->redirect($this->returnURL);
		}

		// Get export task
		$task = strtolower($this->input->get('task', 'exportxml', 'cmd'));
		$export_type = str_replace('export', '', $task);

		// Get optional filename of export file
		$filename = $this->input->get('export_filename', '', 'cmd');

		// When export type is given, we require that specific table and specific IDs are given too
		if ($export_type)
		{
			$table = strtolower($this->input->get('table', '', 'cmd'));
			$ids_are_integers = $table != 'flexicontent_templates';

			$cid = $this->input->get('cid', array(), 'array');

			if ($ids_are_integers)
			{
				$cid = ArrayHelper::toInteger($cid);
			}

			if (!$table)
			{
				$error[500] = \Joomla\CMS\Language\Text::_('No table name given. Export aborted');
			}
			elseif (!in_array($table, self::$allowed_tables))
			{
				$error[403] = \Joomla\CMS\Language\Text::_('FLEXI_NO_ACCESS') . ' Table: ' . $table . ' not in allowed tables. Export aborted';
			}
			elseif (!count($cid))
			{
				$error[500] = \Joomla\CMS\Language\Text::_('No records IDs were specified. Export aborted');
			}

			if (!empty($error))
			{
				$err_statuses = array_keys($error);
				$app->setHeader('status', reset($err_statuses), true);
				$app->enqueueMessage(reset($error), 'error');
				$app->redirect($this->returnURL);
			}
		}

		// Export records from single table into the specified FILE FORMAT
		if ($export_type)
		{
			$table_name = '#__' . $table;
			$id_colname = self::$table_idcols[$table];
			$rows = $model->getTableRows($table_name, $id_colname, $cid, $id_is_unique = true);

			if (empty($rows))
			{
				$app->setHeader('status', '200 OK', true);
				$app->enqueueMessage("No rows to export", 'notice');
				$app->redirect($this->returnURL);
			}

			switch ($export_type)
			{
				case "xml":
					$customHandler = 'getExtraData_' . $table;
					$content = '<?xml version="1.0"?>'
						. "\n<conf>\n"
						. $model->create_XML_records($rows, $table_name, $id_colname, $clear_id = false)
						. (is_callable(array($model, $customHandler)) ? $model->$customHandler($rows) : '')
						. "\n</conf>";
					break;
				case "sql":
					$content = $model->create_SQL_file($rows, $table_name, $id_colname, $clear_id = false);
					break;
				case "csv":
					$content = $model->create_CSV_file($rows, $table_name, $id_colname, $clear_id = false);
					break;
				default:
					$content = false;
					$app->enqueueMessage("Unknown/unhandle file format: " . $export_type, 'error');
					break;
			}
		}

		// No specific file type and no specific table to export, export specific records from all TABLES into single archive file using files in XML format
		else
		{
			$conf = $session->get('appsman_export', array(), 'flexicontent');
			$content = '';

			foreach (self::$allowed_tables as $table)
			{
				if (empty($conf[$table]))
				{
					continue;
				}

				$cid = array_keys($conf[$table]);

				$table_name = '#__' . $table;
				$id_colname = self::$table_idcols[$table];
				$rows = $model->getTableRows($table_name, $id_colname, $cid, $id_is_unique = true);

				$content .= $model->create_XML_records($rows, $table_name, $id_colname, $clear_id = false);
				$customHandler = 'getExtraData_' . $table;

				if (is_callable(array($model, $customHandler)))
				{
					$content .= $model->$customHandler($rows);
				}
			}

			if ($content)
			{
				$content = '<?xml version="1.0"?>'
					. "\n<conf>\n"
					. $content
					. "\n</conf>";
			}
		}

		// Check if no content to export
		if (!$content)
		{
			$app->setHeader('status', '200 OK', true);
			$app->enqueueMessage("No rows to export", 'notice');
			$app->redirect($this->returnURL);
		}

		$filename = $filename ? $filename : 'dbdata';// Str_replace('#__', '', $table);
		$filename .= '.' . ($export_type ? $export_type : 'xml');

		// Simple export from a string
		if ($export_type)
		{
			$downloadname = $filename;
			$downloadsize = strlen($content);
		}

		else
		{
			/**
			 * Create temporary archive name
			 */

			$tmp_ffname = 'fcmd_uid_' . $user->id . '_' . date('Y-m-d__H-i-s');
			$archivename = $tmp_ffname . '.zip';
			$archivepath = \Joomla\Filesystem\Path::clean($app->get('tmp_path') . DS . $archivename);

			/**
			 * Create a new Zip archive on the server disk
			 */

			$zip = new flexicontent_zip;  // Extends ZipArchive
			$res = $zip->open($archivepath, ZipArchive::CREATE);

			if (!$res)
			{
				die('failed creating temporary archive: ' . $archivepath);
			}

			$zip->addFromString($filename, $content);

			/**
			 * Get extra files for those tables that need this
			 */

			foreach (self::$allowed_tables as $table)
			{
				if (empty($conf[$table]))
				{
					continue;
				}

				$customHandler = 'getExtraFiles_' . $table;

				if (is_callable(array($model, $customHandler)))
				{
					// Custom file handler needs the DB rows of the current table, get them
					$cid = array_keys($conf[$table]);

					$id_colname = self::$table_idcols[$table];
					$table_name = '#__' . $table;
					$rows = $model->getTableRows($table_name, $id_colname, $cid, $id_is_unique = true);

					$model->$customHandler($rows, $zip);
				}
			}

			$zip->close();
			$downloadname = $archivename;
			$downloadsize = filesize($archivepath);
		}

		/**
		 * Output HTTP headers
		 */

		header("Pragma: public"); // Required
		header("Expires: 0");
		header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
		header("Cache-Control: private", false); // Required for certain browsers
		header('Content-Type: application/force-download');  // header('Content-Type: text/'.$export_type);
		header("Content-Disposition: attachment; filename=\"" . $downloadname . "\";");  // quote to allow spaces in filenames
		header("Content-Transfer-Encoding: Binary");
		header("Content-Length: " . $downloadsize);

		/**
		 * Output the file
		 */

		if ($export_type)
		{
			// Simple export from a string
			echo $content;
		}
		else
		{
			/**
			 * When more than 1MB, (highest possible for fread should be 8MB)
			 * read archive file from the server disk in chunks
			 */
			$MB_limit  = 1;
			$chunksize = $MB_limit * (1024 * 1024);
			$filesize  = filesize($archivepath);

			if ($filesize > $chunksize)
			{
				$handle = @fopen($archivepath, "rb");

				while (!feof($handle))
				{
					print(@fread($handle, $chunksize));
					ob_flush();
					flush();
				}

				fclose($handle);
			}
			else
			{
				/**
				 * This is good for small files, it will read an output the file into
				 * memory and output it, it will cause a memory exhausted error on large files
				 */
				ob_clean();
				flush();
				readfile($archivepath);
			}

			// Remove temporary archive file
			unlink($archivepath);
		}

		$app->close();
	}
}
