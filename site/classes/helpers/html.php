<?php
defined( '_JEXEC' ) or die( 'Restricted access' );
require_once __DIR__ . '/security.php';

use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Router\Router;
use Joomla\CMS\Factory;
use Joomla\Filesystem\Path;
use Joomla\Database\DatabaseInterface;
use Joomla\CMS\Toolbar\ToolbarFactoryInterface;

class flexicontent_html
{
	// View properties used by embedded item layouts.
	public $item, $params, $params_saved, $tmpl, $print_link, $pageclass_sfx, $fields;

	/** Visible, translated caption and decorative icon used by the media field footers. */
	public static function mediaActionLabel($action)
	{
		static $actions = [
			'upload' => ['upload', 'FLEXI_MEDIA_ACTION_UPLOAD'],
			'files'  => ['folder-open', 'FLEXI_MY_FILES'],
			'url'    => ['link', 'FLEXI_MEDIA_ACTION_URL'],
			'edit'   => ['edit', 'FLEXI_EDIT'],
			'clear'  => ['times', 'FLEXI_CLEAR'],
			'fetch'  => ['sync', 'FLEXI_FETCH'],
		];
		[$icon, $key] = $actions[$action];

		return '<span class="fc-image-tool-icon fas fa-' . $icon . '" aria-hidden="true"></span>'
			. '<span class="fc-tool-label">' . htmlspecialchars(\Joomla\CMS\Language\Text::_($key), ENT_QUOTES, 'UTF-8') . '</span>';
	}

	static $use_bootstrap = true;
	static $icon_classes = null;
	static $option = 'com_flexicontent';
	static $inline_links = array();

	/** A site-defined template can declare its own files in its layout XML. */
	static function loadLayoutAssets($layout)
	{
		return !defined('FLEXI_NO_SITE_ASSETS') || !in_array($layout, array('grid', 'faq', 'items-tabbed', 'table'), true);
	}

	static function loadModuleLayoutAssets($module, $layout)
	{
		return !defined('FLEXI_NO_SITE_ASSETS') || $module !== 'mod_flexicontent'
			|| !in_array($layout, array('default', 'carousel', 'news', 'select'), true);
	}

	static function getInlineLinkOnce($link, $options)
	{
		// Check if already added
		if ( isset(self::$inline_links[$link]) )
		{
			foreach(self::$inline_links[$link]['options'] as $i => $v)
			{
				if ( isset($options[$i]) && $options[$i] == $v )
				{
					return '';
				}
			}
			return '';
		}

		// Check if link already added to head object
		if( isset(Factory::getApplication()->getDocument()->_styleSheets[$link]) )
		{
			$headlink =Factory::getApplication()->getDocument()->_styleSheets[$link];
			if (isset($headlink['options']))
			{
				foreach($headlink['options'] as $i => $v)
				{
					if ( isset($options[$i]) && $options[$i] == $v )
					{
						return '';
					}
				}
			}
		}

		// return an inline link
		self::$inline_links[$link]['options'] = $options;
		$ops = array();
		foreach($options as $i => $v)
		{
			$ops[] =  $i . '=' . $v;
		}
		if ($ops) $link .= '?' . implode('&', $ops);
		return '<link rel="stylesheet" href="'.$link.'">';
	}


	static function load_class_config()
	{
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

		$icon_classes = $cparams->get('font_icon_classes');
		$icon_classes = $icon_classes
			? preg_split("/[\s]*,[\s]*/", $icon_classes)
			: array();

		self::$icon_classes = array();

		foreach ($icon_classes as $d)
		{
			$data = preg_split("/[\s]*:[\s]*/", $d);

			if (count($data) !== 2)
			{
				echo "Misconfigured parameter 'Icon classes': " . $d;
				continue;
			}

			self::$icon_classes[$data[0]] = $data[1];
		}
	}

	/** Pass the controller's save result separately from any messages queued by plugins. */
	public static function get_system_messages_html($add_containers = false, $saved = null)
	{
		// -----------------------------------------------------------------
		// Collect & sort the queue (optionally clearing it as we read it)
		// -----------------------------------------------------------------
		$app       =Factory::getApplication();
		$msgQueue  = $app->getMessageQueue(true);   // true = empty the queue
		$msgsByType = [];
	
		if (!empty($msgQueue))
		{
			foreach ($msgQueue as $msg)
			{
				if (isset($msg['type'], $msg['message']))
				{
					$msgsByType[$msg['type']][] = $msg['message'];
				}
			}
		}
	
		// -----------------------------------------------------------------
		// Start capturing the HTML
		// -----------------------------------------------------------------
		ob_start();
	
		if ($add_containers) : ?>
			<div class="row-fluid">
				<div class="span12">
					<div id="system-message-container">
		<?php endif; ?>
	
		<div id="fc_ajax_system_messages"<?php if ($saved !== null) : ?> data-fc-saved="<?php echo (int) $saved; ?>"<?php endif; ?>>
			<?php
			// =============================================================
			// Check Joomla version and render appropriate messages
			// =============================================================
			if (version_compare(JVERSION, '4.0', 'ge')) {
				// ==========================================================
				// Joomla 4.x and 5.x - Use joomla-alert web components
				// ==========================================================
				if (!empty($msgsByType)) :
					foreach ($msgsByType as $type => $msgs) :
						// Convert Joomla message types to standard types
						switch ($type) {
							case 'error':
								$alertType = 'danger';
								break;
							case 'message':
								$alertType = 'success';
								break;
							default:
								$alertType = $type;
						}
						?>
						<joomla-alert type="<?php echo $alertType; ?>" close-text="Close" dismiss="true">
							<div class="alert-heading">
								<span class="<?php echo $alertType; ?>"></span>
								<span class="visually-hidden"><?php echo ucfirst($type); ?></span>
							</div>
							<div class="alert-wrapper">
								<div class="alert-message">
									<?php foreach ($msgs as $msg) : ?>
										<div><?php echo $msg; ?></div>
									<?php endforeach; ?>
								</div>
							</div>
						</joomla-alert>
					<?php
					endforeach;
				endif;
			} else {
				// ==========================================================
				// Joomla 3.x - Use Bootstrap 2 alerts
				// ==========================================================
				$alert_class = [
					'error'   => 'alert-error',
					'warning' => 'alert-warning',
					'notice'  => 'alert-info',
					'message' => 'alert-success',
					'success' => 'alert-success',
				];
	
				if (!empty($msgsByType)) :
					foreach ($msgsByType as $type => $msgs) : ?>
						<div class="alert <?php echo $alert_class[$type] ?? 'alert-info'; ?>">
							<button type="button" class="close" data-dismiss="alert">&times;</button>
							<h4 class="alert-heading">
								<?php echo \Joomla\CMS\Language\Text::_($type); ?>
							</h4>
	
							<?php foreach ($msgs as $msg) : ?>
								<div class="alert-<?php echo $type; ?>">
									<?php echo $msg; ?>
								</div>
							<?php endforeach; ?>
						</div>
					<?php
					endforeach;
				endif;
			}
			?>
		</div>
	
		<?php if ($add_containers) : ?>
					</div><!-- /system-message-container -->
				</div>
			</div>
		<?php endif;
	
	
		return ob_get_clean();
	}


	static function & checkPHPLimits($required=null, $recommended=null)
	{
		if (!$required)    $required=array('max_input_vars'=>1000, 'suhosin.post.max_vars'=>1000, 'suhosin.request.max_vars'=>1000);
		if (!$recommended) $recommended=array('max_input_vars'=>4000, 'suhosin.post.max_vars'=>4000, 'suhosin.request.max_vars'=>4000);

		$suhosin_loaded = extension_loaded('suhosin');
		$result = array();
		foreach($required as $varname => $req_value)
		{
			if ( substr( $varname, 0, strlen('suhosin.') ) === 'suhosin.' && !$suhosin_loaded ) continue;
			$sys_value = flexicontent_upload::parseByteLimit(ini_get($varname));
			$required_ok    = $sys_value >=  $required[$varname];
			$recommended_ok = $sys_value >=  $recommended[$varname];
			$conf_limit_class  = $recommended_ok ? 'bg-success badge-success' : ($required_ok ? 'bg-warning badge-warning' : 'bg-info badge-important');

			$result[ $recommended_ok ? 'message' : ($required_ok ? 'notice' : 'warning') ][] = '
			<span class="fc-php-limits-box">
				<span class="badge bg-secondary">'.$varname.'</span> =
				<span class="badge '.$conf_limit_class.'">'.$sys_value.'</span>
				&nbsp;&nbsp;|&nbsp;
				<span class="fc-php-limits-box">
					<span class="label">'.\Joomla\CMS\Language\Text::_('FLEXI_REQUIRED').'</span>
					<strong class="badge bg-secondary">'.$required[$varname].'</strong>
					<span class="label">'.\Joomla\CMS\Language\Text::_('FLEXI_RECOMMENDED').'</span>
					<strong class="badge bg-success">'.$recommended[$varname].'</strong>
				</span>
			</span>';
		}
		return $result;
	}


	/* Returns true if any LESS file has changed in the LESS include folders */
	static function dirty_less_incPath_exists($inc_paths, $check_global = true)
	{
		static $_dirty_arr = array();
		static $less_folders = null;
		$app =Factory::getApplication();

		static $print_logging_info = null;
		$print_logging_info = $print_logging_info !== null  ?  $print_logging_info  :  \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('print_logging_info');
		$debug = JDEBUG || $print_logging_info;

		if (!is_array($inc_paths)) $inc_paths = array($inc_paths);

		// Get global include folders
		if ($check_global) {
			if ($less_folders===null) {
				$JTEMPLATE_SITE = flexicontent_html::getSiteTemplate(true);
				$less_folders = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('less_folders', 'JPATH_SITE/components/com_flexicontent/assets/less/ :: JTEMPLATE_SITE/less/com_flexicontent/ ::');
				$_reps = array(
					'JPATH_COMPONENT_SITE' => JPATH_SITE.DS.'components'.DS.'com_flexicontent', 'JPATH_COMPONENT_ADMINISTRATOR' => JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent',
					'JPATH_SITE' => JPATH_SITE, 'JPATH_ADMINISTRATOR' => JPATH_ADMINISTRATOR,
					'JTEMPLATE_SITE' => $JTEMPLATE_SITE
				);
				$less_folders = str_replace(array_keys($_reps), $_reps, $less_folders);
				$less_folders = preg_split("/[\s]*::[\s]*/", $less_folders);
				foreach($less_folders as $k => $v)
				{
					if (!empty($v)) {
						$v = Path::clean($v);
						$v .= $v[strlen($v) - 1] == DS ? '' : DS;
						$less_folders[$k] = $v;
					} else
						unset($less_folders[$k]);
				}
			}
			$inc_paths_all = array_merge($inc_paths, $less_folders);
		}

		//echo "<pre>"; debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); echo "</pre>";
		//echo "<pre>"; print_r( $inc_paths_all); echo "</pre>";

		$_dirty_any = false;  // This FLAG is set in flag for all folders
		foreach ($inc_paths_all as $inc_path)
		{
			// Find if any "include" file has changed and set FLAG
			if ( !$inc_path )
				$_dirty = false;
			else if ( !is_dir($inc_path) )
				$_dirty_arr[$inc_path] = $_dirty = false;
			else
				$_dirty = isset($_dirty_arr[$inc_path]) ? $_dirty_arr[$inc_path] : null;

			// Examine folder if not already examined
			if ($_dirty===null)
			{
				$_dirty = false;
				$inc_files = glob($inc_path.'*.{less}', GLOB_BRACE);  //print_r($inc_files);
				if (!is_array($inc_files) && $debug)Factory::getApplication()->enqueueMessage('Reading LESS folder failed: '.$inc_path, 'notice');
				// The marker time cannot change inside the loop (the loop ends when the marker is touched): read it once
				$marker_ts = is_array($inc_files) && $inc_files ? @filemtime($inc_path.'_config_fc_ts') : false;
				if (is_array($inc_files)) foreach ($inc_files as $confFile) {
					//echo $confFile . " time: ".filemtime($confFile) ."<br>";
					if ($marker_ts === false || filemtime($confFile) > $marker_ts) {
						touch($inc_path.'_config_fc_ts');
						$_dirty = true;
						break;
					}
				}
			}
			$_dirty_arr[$inc_path] = $_dirty;
			$_dirty_any = $_dirty_any || $_dirty;
		}

		return $_dirty_any;
	}


	/**
	 * Checks and if needed compiles LESS files to CSS files
	 */
	static function checkedLessCompile($files, $path, $inc_paths=null, $force=false, $check_global_inc = true)
	{
		static $print_logging_info = null;
		$print_logging_info = $print_logging_info !== null  ?  $print_logging_info  :  \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('print_logging_info');
		$debug = JDEBUG || $print_logging_info;

		static $initialized;
		if ($initialized===null)
		{
			$initialized = 1;
		}

		// Validate paths
		$path     = Path::clean($path);
		if (!is_array($inc_paths)) $inc_paths = $inc_paths ? array($inc_paths) : array();
		foreach($inc_paths as $k => $v)
		{
			$v = Path::clean($v);
			$v .= $v[strlen($v) - 1] == DS ? '' : DS;
			$inc_paths[$k] = $v;
		}

		// Check if LESS include paths have modified less files
		$_dirty = flexicontent_html::dirty_less_incPath_exists($inc_paths, $check_global_inc);

		// Find which LESS files have changed
		$stale = array();
		foreach ($files as & $inFile)
		{
			$inFile = Path::clean($inFile);
			$inFilename = basename($inFile);
			$nameOnly   = basename($inFilename, '.less');
			$outFile    = 'css' .DS. $nameOnly . '.css';

			if (!file_exists($path.$inFile)) {
				if ($debug)Factory::getApplication()->enqueueMessage('Path not found: '.$path.$inFile, 'warning');
			} else if ( $_dirty || $force || !is_file($path.$outFile) || filemtime($path.$inFile) > filemtime($path.$outFile) || (filesize($path.$outFile)===0 && is_writable($path.$outFile)) ) {
				$stale[$inFile] = $outFile;
			}
		}
		unset($inFile);
		//echo '<pre>'; print_r($stale); echo '</pre>';

		// We are done if no CSS files need to be updated
		if (empty($stale)) return array();

		static $prev_path = null;
		if ( $prev_path != $path && $debug ) Factory::getApplication()->enqueueMessage('Compiling LESS files in: ' .$path, 'message');

		require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'librairies'.DS.'lessphp'.DS.'lessc.inc.php');
		$compiled = array();
		$msg = ''; $error = false;
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );
		$compressLess = $cparams->get('compress_core_less', 1);

		foreach ($stale as $in => $out)
		{
			// *** WARNING: Always create new object on every call, otherwise files needed more than one place, will may NOT be include
			$less = new \lessc();
			if ($compressLess) {
				$less->setFormatter('compressed');
			}

			// wikimedia/less.php requires explicit import directories
			$importDirs = array_merge(
				array(dirname($path . $in) . DS),
				$inc_paths,
				array(JPATH_SITE . DS . 'components' . DS . 'com_flexicontent' . DS . 'assets' . DS . 'less' . DS)
			);
			$less->setImportDir($importDirs);

			try
			{
				$wasCompiled = $less->compileFile($path.$in, $path.$out);
				if ($wasCompiled) $compiled[$in] = $out;
			}
			catch (Exception $e)
			{
				$error = true;
				if ($debug || Factory::getApplication()->isClient('administrator')) Factory::getApplication()->enqueueMessage(
					'- LESS to CSS halted ... CSS file was not changed ... please edit LESS file(s) find offending <strong>lines</strong> and fix or remove<br>'. str_replace($path.$in, '<br><strong>'.$path.$in.'</strong>', $e->getMessage()), 'notice'
				);
				continue;
			}
		}

		if ( count($compiled) && $debug ) {
			foreach($compiled as $inPath => $outPath) $msg .= '<span class="row" style="display:block; margin:0;"><span class="span4">' . $inPath . '</span><span class="span4">' .$outPath . '</span></span>';
			Factory::getApplication()->enqueueMessage(($prev_path != $path ? '<span class="row" style="display:block; margin:0;"><span class="span4">LESS</span><span class="span4">CSS</span></span>' : '').$msg, 'message');
		}

		$prev_path = $path;
		return !$error ? $stale : false;
	}


	/* Creates Joomla default canonical URL and also finds the configured SEF domain */
	static function getDefaultCanonical(&$_domain=null)
	{
		$app =Factory::getApplication();
		$doc =Factory::getApplication()->getDocument();

		if ($app->getName() != 'site' || $doc->getType() !== 'html') return;

		static $link   = null;
		static $domain = null;
		$_domain = $domain;  // pass it back by reference
		if ($link !== null) return $link;

		// Get SEF plugin configuration
		$plugin = \Joomla\CMS\Plugin\PluginHelper::getPlugin('system', 'sef');
		$pluginParams = new \Joomla\Registry\Registry($plugin ? $plugin->params : null);

		$domain = $pluginParams->get('domain');

		$jversion = new \Joomla\CMS\Version;
		$is_j35ge = version_compare( $jversion->getShortVersion(), '3.4.999', 'ge' );  // includes 3.5.0-beta* too

		if ( ($is_j35ge && $domain === false) || (!$is_j35ge && $domain === null) || $domain === '')
		{
			$domain = \Joomla\CMS\Uri\Uri::getInstance()->toString(array('scheme', 'host', 'port'));
		}
		$_domain = $domain;  // pass it back by reference

		$router = FLEXI_J40GE ?Factory::getContainer()->get(\Joomla\CMS\Router\SiteRouter::class) : $app->getRouter();
		$vars = $router->getVars();

		// Workaround for J5 router notices
		if ($vars['view'] === 'item' && !isset($vars['id']) && isset($vars['Itemid'])) {
			$vars['id'] =Factory::getApplication()->input->getInt('id', 0);
		}
		elseif ($vars['view'] === 'category' && !isset($vars['cid']) && isset($vars['Itemid'])) {
			$vars['cid'] =Factory::getApplication()->input->getInt('cid', 0);
		}

		$link = $domain . \Joomla\CMS\Router\Route::_('index.php?' . http_build_query($vars), false);

		return $link;
	}


	/* Sets the given URL as rel canonical URL, also clearing any already set rel canonical URL */
	static function setRelCanonical($ucanonical)
	{
		$uri = \Joomla\CMS\Uri\Uri::getInstance();
		$doc =Factory::getApplication()->getDocument();

		// Get canonical URL that SEF plugin adds, also $domain passed by reference, to get the domain configured in SEF plugin (multi-domain website)
		$domain = null;
		$defaultCanonical = flexicontent_html::getDefaultCanonical($domain);
		$domain = $domain ? $domain : $uri->toString(array('scheme', 'host', 'port'));

		// Remove trailing slash for home page without subfolder'
		if ($ucanonical === '/')
		{
			$ucanonical = '';
		}

		// Check if the language filter is active
		$app =Factory::getApplication();
		$langfilter = $app->getLanguageFilter();

		// If the language filter is active, do not add the domain as it should already be enabled
		if (!$langfilter) {
		// Add scheme, domain, port only if language filter is not active
		$ucanonical = $domain . $ucanonical;
		}

		// Encode the canonical URL
		$ucanonical_encoded = htmlspecialchars($ucanonical);

		// Get head object
		$head_obj = $doc->mergeHeadData(array(1=>1));

		// Remove canonical inserted by SEF plugin, unsetting default directly may not be reliable, instead we will search for it
		//unset($head_obj->_links[htmlspecialchars($defaultCanonical)]);
		$addRel = true;

		foreach($head_obj->_links as $link => $data)
		{
			if (strtolower($data['relation']) === 'canonical' && strtolower($data['relType']) === 'rel')
			{
				if($link == $ucanonical_encoded)
				{
					$addRel = false;
				}
				else
				{
					// Remove current rel canonical ... which is wrong ...
					unset($head_obj->_links[$link]);
					// Set add flag in case we found multiple canonicals ... and it was cleared by if statement ...
					$addRel = true;
				}
			}
		}

		// Add REL canonical only if different than current URL
		// * J3.5.1+ * Always add canonical, otherwise Joomla SEF plugin will add the default
		if ($addRel /*&& rawurldecode($uri->toString()) != $ucanonical*/)
		{
			$doc->addHeadLink( $ucanonical, 'canonical', 'rel' );
		}
	}


	/**
	 * Get visibility of table columns from Posted Form or from Browser Cookie
	 */
	static function getVisibleColumns($data_tbl_id)
	{
		$app  =Factory::getApplication();
		$jinput = $app->input;
		
		static $columnchoose = false;

		if ($columnchoose === false)
		{
			// First try to find POSTED data
			$columnchoose = $jinput->post->get('columnchoose_'.$data_tbl_id, null, 'array');
			if ($columnchoose !== null)
			{
				$columnchoose = array_keys($columnchoose);
			}

			// Otherwise try to find COOKIE data
			else
			{
				$fc_columnchooser = $jinput->cookie->get('fc_columnchooser', '{}', 'string');

				// Parse the COLUMNS cookie
				try
				{
					$fc_columnchooser = json_decode($fc_columnchooser);

					// Reset cookie if it is not a class, or if the version hash does not matches (reset column chooser on every version upgrade)
					if (!is_object($fc_columnchooser) || !isset($fc_columnchooser->vhash) || $fc_columnchooser->vhash !== FLEXI_VHASH)
					{
						$fc_columnchooser = new stdClass();
						$fc_columnchooser->vhash = FLEXI_VHASH;
						$jinput->cookie->set('fc_columnchooser', json_encode($fc_columnchooser), time()+60*60*24*30, \Joomla\CMS\Uri\Uri::base(true), '');
					}

					// Get specific table data
					elseif (isset($fc_columnchooser->$data_tbl_id))
					{
						$columnchoose = preg_split("/[\s]*,[\s]*/", $fc_columnchooser->$data_tbl_id);
						foreach($columnchoose as $i => $id)
						{
							$columnchoose[$i] = (int) $id;
						}
					}
				}
				catch (Exception $e)
				{
					$fc_columnchooser = new stdClass();
					$fc_columnchooser->vhash = FLEXI_VHASH;
					$jinput->cookie->set('fc_columnchooser', json_encode($fc_columnchooser), time()+60*60*24*30, \Joomla\CMS\Uri\Uri::base(true), '');
					$columnchoose = null;
				}
			}
		}

		return $columnchoose;
	}


	/**
	 * Output the JavaScript to dynamically hide/show columns of a table
	 */
	static function jscode_to_showhide_table($container_div_id, $data_tbl_id, $start_html = '', $end_html = '', $toggle_on_init = 1)
	{
		$document =Factory::getApplication()->getDocument();
		$app  =Factory::getApplication();
		$jinput = $app->input;

		// Note of the column chooser, about the columns hidden on smaller screens
		if (!defined('FLEXI_NO_SITE_ASSETS')) \Joomla\CMS\Language\Text::script('FLEXI_COLUMNS_SCREEN_HIDDEN');

		// Clear legacy cookie
		$legacy_cookie = $jinput->cookie->get('columnchoose_'.$data_tbl_id, null);
		if ($legacy_cookie) $jinput->cookie->set('columnchoose_'.$data_tbl_id, null, 1, '', '');

		$js = "
		var show_col_{$data_tbl_id} = [];
		FlexiForm.ready(function() {
		";

		// Get visibility of table columns from Posted Form or from Browser Cookie
		$columnchoose = self::getVisibleColumns($data_tbl_id);

		if ($columnchoose) foreach ($columnchoose as $colnum)
		{
			$colnum = (int) $colnum;
			$js .= "show_col_{$data_tbl_id}[".$colnum."]=1; \n";
		}

		$firstload = $columnchoose !== null ? "false" : "true";
		$js .= "
			create_column_choosers('$container_div_id', '$data_tbl_id', $firstload, '".$start_html."', '".$end_html."', " . (int) $toggle_on_init . ");
		});
		";
		if (!defined('FLEXI_NO_SITE_ASSETS')) $document->addScriptDeclaration($js);
	}


	/**
	 * Function to create the tooltip text regardless of Joomla version
	 *
	 * @return 	string  : the HTML of the tooltip for usage in the title paramter of the HTML tag
	 * @since 1.5
	 */
	static function getToolTip($title = '', $content = '', $translate = 1, $escape = 1)
	{
		return \Joomla\CMS\HTML\HTMLHelper::tooltipText($title ?? '', $content ?? '', $translate, $escape);
	}


	/**
	 * Create the inline note of a form field: an icon that shows the note in a popover
	 * on mouse hover, keyboard focus or click / tap
	 *
	 * @param   string  $text     The note, a language string or text (may contain HTML)
	 * @param   string  $img      Note image in the assets/images folder, FLEXIcontent's own note images are shown as icons
	 * @param   string  $class    Extra CSS classes of the note
	 * @param   string  $preview  Optional image (assets/images folder) shown after the icon
	 * @param   string  $style    Inline CSS of the note
	 *
	 * @return  string  The HTML of the note
	 * @since   5.1
	 */
	static function getInlineTip($text, $img = '', $class = '', $preview = '', $style = '')
	{
		static $icons = array(
			'comments.png'    => 'icon-info-circle',
			'information.png' => 'icon-info-circle',
			'note.gif'        => 'icon-info-circle',
			'warning.png'     => 'icon-warning',
		);

		// Same options as the field editor, its labels use the same selector
		if (!defined('FLEXI_NO_SITE_ASSETS')) \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.popover', '.hasPopover', array('trigger' => 'click hover focus'));

		$img     = (string) $img ?: 'comments.png';
		$preview = (string) $preview;
		$label   = \Joomla\CMS\Language\Text::_('FLEXI_NOTES');
		$path    = 'administrator/components/com_flexicontent/assets/images/';
		$attribs = array('style' => 'vertical-align: middle; max-height: 24px;');

		// An array of attributes: Joomla 4+ splits an attribute string at every space
		$html = isset($icons[$img])
			? '<span class="' . $icons[$img] . '" aria-hidden="true"></span><span class="visually-hidden">' . $label . '</span>'
			: \Joomla\CMS\HTML\HTMLHelper::image($path . $img, $label, $attribs);

		if ($preview !== '')
		{
			$html .= ' ' . \Joomla\CMS\HTML\HTMLHelper::image($path . $preview, '', $attribs);
		}

		return '<span class="hasPopover fc-inline-tip ' . htmlspecialchars(trim((string) $class), ENT_COMPAT, 'UTF-8') . '" tabindex="0"'
			. ' style="margin-inline-start: 12px;' . ($style ? ' ' . $style : '') . '"'
			. ' data-bs-content="' . htmlspecialchars(\Joomla\CMS\Language\Text::_((string) $text), ENT_COMPAT, 'UTF-8') . '">'
			. $html . '</span>';
	}


	static function escape($str)
	{
		return htmlspecialchars($str, ENT_COMPAT, 'UTF-8');
	}


	static function get_basedomain($url)
	{
		$pieces = parse_url($url);
		$domain = isset($pieces['host']) ? $pieces['host'] : '';
		if (preg_match('/(?P<domain>[a-z0-9][a-z0-9\-]{1,63}\.[a-z\.]{2,6})$/i', $domain, $regs))
		{
			return $regs['domain'];
		}
		return false;
	}


	static function is_safe_url($url, $baseonly=false)
	{
		if (!is_string($url) || preg_match('/[\x00-\x20\x7f\\\\]/', $url))
		{
			return false;
		}

		$checked = flexicontent_security::safeUrl($url);
		if ($checked === '' || $checked !== html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
		{
			return false;
		}

		$networkUrl = '~^(?:https?:)?//~i';
		if (!preg_match($networkUrl, $url))
		{
			return !preg_match($networkUrl, $checked) && !preg_match('~^[^/?#]*:~', $url);
		}

		$siteHost = parse_url(\Joomla\CMS\Uri\Uri::base(), PHP_URL_HOST);
		if (!$siteHost) return false;

		// Check the original redirect target as well as the HTML-decoded form.
		foreach (array($url, $checked) as $target)
		{
			$parts = parse_url($target);
			if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
				|| strcasecmp($parts['host'], $siteHost) !== 0) return false;
		}

		return true;
	}


	static function make_absolute_url($link)
	{
		static $domain = null;
		if ($domain === null)
		{
			$uri = \Joomla\CMS\Uri\Uri::getInstance('SERVER');
			$domain   = $uri->gethost();
		}

		// Is absolute with protocol, NOTHING TO DO
		if ( parse_url($link, PHP_URL_SCHEME) ) $prefix = '';

		// Is absolute without protocol, NOTHING TO DO
		else if (strpos($link, '//') === 0) $prefix = '';

		// Has current domain but no protocol, ADD '//' (so that it is treated as absolute URL)
		else if (strpos($link, $domain) === 0) $prefix = '//';

		// Is absolute without protocol - host - port, NOTHING TO DO
		else if (strpos($link, '/') === 0) $prefix = '';

		// Anything else is relative, prepend full joomla root uri
		else
		{
			$prefix = \Joomla\CMS\Uri\Uri::root();
		}

		$link = empty($link) ? '' : $prefix . $link;
		return $link;
	}


	/** Only embed a current item whose full category path is visible. */
	protected static function canEmbedItem($item, array $levels)
	{
		if (!$item || !$item->parameters->get('access-view') || !in_array((int) $item->state, array(1, -5), true)
			|| $item->publication_scheduled || $item->publication_expired)
		{
			return false;
		}

		return self::isCategoryPathVisible($item->catid, $levels);
	}


	/** Whether a category and all its parents are published and in the given view levels. */
	protected static function isCategoryPathVisible($catid, array $levels)
	{
		$parents = (new flexicontent_cats($catid))->getParentlist();
		if (!$parents)
		{
			return false;
		}

		foreach ($parents as $parent)
		{
			if ((int) $parent->published !== 1 || !in_array((int) $parent->access, $levels, true))
			{
				return false;
			}
		}

		return true;
	}


	/**
	 * The items and categories that a shortcode may show to the current user: the rule of canEmbedItem() for many
	 * records with one query. A user who may edit an item sees it too, so that the preview of an unpublished item works
	 *
	 * @param   array   $ids   The ids
	 * @param   string  $type  'item' or 'cat'
	 *
	 * @return  array  The ids that may be shown
	 */
	public static function getEmbeddableIds(array $ids, $type = 'item')
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (!$ids)
		{
			return array();
		}

		require_once JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.categories.php';

		$user    = Factory::getApplication()->getIdentity();
		$levels  = array_map('intval', $user->getAuthorisedViewLevels());
		$visible = array();
		$isPathVisible = static function ($catid) use (&$visible, $levels)
		{
			return $visible[$catid] ??= self::isCategoryPathVisible($catid, $levels);
		};

		if ($type !== 'item')
		{
			return array_values(array_filter($ids, $isPathVisible));
		}

		$db   = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$now  = $db->quote(Factory::getDate()->toSql());
		$null = $db->quote($db->getNullDate());

		$items = $db->setQuery('SELECT i.id, i.catid, i.created_by, i.access, ty.access AS type_access,'
			. ' CASE WHEN i.state IN (1, -5)'
			. ' AND (i.publish_up IS NULL OR i.publish_up = ' . $null . ' OR i.publish_up <= ' . $now . ')'
			. ' AND (i.publish_down IS NULL OR i.publish_down = ' . $null . ' OR i.publish_down >= ' . $now . ')'
			. ' THEN 1 ELSE 0 END AS is_current'
			. ' FROM #__content AS i'
			. ' LEFT JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id'
			. ' LEFT JOIN #__flexicontent_types AS ty ON ty.id = ie.type_id'
			. ' WHERE i.id IN (' . implode(',', $ids) . ')')->loadObjectList();

		$allowed = array();
		foreach ($items as $item)
		{
			if (((int) $item->is_current && in_array((int) $item->access, $levels, true)
					&& ($item->type_access === null || in_array((int) $item->type_access, $levels, true))
					&& $isPathVisible((int) $item->catid))
				|| $user->authorise('core.edit', 'com_content.article.' . (int) $item->id)
				|| ((int) $user->id && (int) $item->created_by === (int) $user->id
					&& $user->authorise('core.edit.own', 'com_content.article.' . (int) $item->id)))
			{
				$allowed[] = (int) $item->id;
			}
		}

		return $allowed;
	}


	/** Keep a {flexi_...} shortcode, also its closing tag, in the text of a visitor as text: it is displayed as it was typed. */
	public static function escapeShortcodes($html)
	{
		return str_ireplace(array('{flexi_', '{/flexi_'), array('&#123;flexi_', '&#123;/flexi_'), (string) $html);
	}


	/**
	 * Function to render the item view of a given item id
	 *
	 * @param 	int 		$item_id
	 * @return 	string  : the HTML of the item view, also the CSS / JS file would have been loaded
	 * @since 1.5
	 */
	function renderItem($item_id, $view=FLEXI_ITEMVIEW, $ilayout = '')
	{
		// Embedded items can be rendered outside the component.
		require_once JPATH_SITE . '/components/com_flexicontent/helpers/route.php';
		require_once JPATH_SITE . '/components/com_flexicontent/classes/flexicontent.categories.php';
		require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.fields.php');
		//require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'classes'.DS.'flexicontent.helper.php');
		require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'helpers'.DS.'permission.php');
		require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'models'.DS.FLEXI_ITEMVIEW.'.php');

		$app  = Factory::getApplication();
		$user = $app->getIdentity();

		$itemmodel = new FlexicontentModelItem();
		// An unavailable profile must not redirect or interrupt the enclosing category page.
		$item = $itemmodel->getItem((int) $item_id, false, true);
		$aid = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);

		if (!self::canEmbedItem($item, array_map('intval', $aid)))
		{
			return '';
		}

		// Get Item's specific ilayout
		if (!$ilayout)
		{
			$ilayout = $item->parameters->get('ilayout');
		}

		// Get type's ilayout
		if (!$ilayout)
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_types.php';
			$__fcTableDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$type = new flexicontent_types($__fcTableDb);
			$type->id = $item->type_id;
			$type->load();
			$type->params = new \Joomla\Registry\Registry($type->attribs);
			$ilayout = $type->params->get('ilayout') ?: 'default';
		}

		$component = JPATH_SITE . '/components/com_flexicontent/templates/';
		$override = JPATH_SITE . '/templates/' . $app->getTemplate() . '/html/com_flexicontent/templates/';
		$layouts = array($ilayout, 'grid');
		foreach ($layouts as $ilayout)
		{
			if (!flexicontent_tmpl::isLayoutName($ilayout))
			{
				continue;
			}
			foreach (array($override, $component) as $base)
			{
				if (is_file($base . $ilayout . '/item.php'))
				{
					$layoutFile = $base . $ilayout . '/item.php';
					break 2;
				}
			}
		}
		if (!isset($layoutFile))
		{
			return '';
		}

		// Get cached template data, re-parsing XML/LESS files, also loading any template language files of a specific template
		$themes = flexicontent_tmpl::getTemplates(array($ilayout));

		// Get Fields
		list($item) = FlexicontentFields::getFields($item, $view, $item->parameters, $aid);

		// WE WILL NOT LOAD CSS/JS of the item as it may have undesired effects !
		// TODO add parameter for this

		// WE DO NOT TRIGGER CONTENT PLUGINS, as it may have undesired effects ?
		// TODO add parameter for this

		$this->item = $item;
		$this->params_saved = $this->params;
		$this->params = $item->parameters;
		$this->tmpl = '.item.'.$ilayout;
		$itemRoute = FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item);
		$this->print_link = \Joomla\CMS\Router\Route::_($itemRoute . '&pop=1&tmpl=component&print=1');
		$this->pageclass_sfx = '';

		if (!isset($this->item->event))
		{
			$this->item->event = new stdClass();
		}

		$this->item->event->beforeDisplayContent = '';
		$this->item->event->afterDisplayTitle = '';
		$this->item->event->afterDisplayContent = '';
		$this->fields = & $this->item->fields;

		// start capturing output into a buffer
		ob_start();

		include $layoutFile;

		// done with the requested template; get the buffer and clear it.
		$item_html = ob_get_contents();
		ob_end_clean();
		$this->params = $this->params_saved;

		return $item_html;
	}


	static function listall_selector(&$params, $formname='adminForm', $autosubmit=1)
	{
		if (flexicontent_html::initial_list_limited($params))
		{
			$tooltip_class = 'hasTooltip';
			return '
				<input type="checkbox" id="listall" name="listall" value="1" form="'.$formname.'"/>
				<label id="listall-lbl" for="listall" class="btn '.$tooltip_class.'" style="width:100%; margin:8px 0; box-sizing:border-box;" title="'.\Joomla\CMS\Language\Text::_('FLEXI_LISTING_ONLY_FEATURED_CLICK_TO_LIST_ALL_DESC', true).'">
					'.\Joomla\CMS\Language\Text::_('FLEXI_LIST_ALL_ITEMS').'
				</label>
			';
		}
	}


	/** Largest page size the site has configured for this list. */
	public static function getRequestLimitMax($params)
	{
		$options = $params->get('limit_options', '5,10,20,30,50,100,150,200');
		$maximum = max((int) $params->get('limit'), (int) $params->get('limit_before_search_filt'), (int) $params->get('feed_limit'));

		foreach (explode(',', (string) $options) as $option)
		{
			$maximum = max($maximum, (int) trim($option));
		}

		return $maximum > 0 ? $maximum : 200;
	}


	/**
	 * Bound the list size a request asks for. A category list shows no items for zero
	 * or less, so that is left alone there. In a list where zero means "all" it becomes the maximum.
	 */
	public static function getRequestLimit($params, $input, $allowEmpty = false, $exportMax = 0)
	{
		$requested = $input->getInt('limit', 0);
		$maximum = $exportMax > 0 ? $exportMax : self::getRequestLimitMax($params);
		$limit = $requested <= 0 ? ($allowEmpty ? $requested : $maximum) : min($requested, $maximum);

		if ($requested !== $limit)
		{
			// Keep the selector, pagination and the query in agreement.
			$input->set('limit', $limit);
		}

		return $limit;
	}


	static function initial_list_limited(&$params)
	{
		$use_limit_before = (int) $params->get('use_limit_before_search_filt', 0);

		if ($use_limit_before < 2)
		{
			return false;
		}

		$use_limit_before_search_filt =Factory::getApplication()->get('flexicontent.use_limit_before_search_filt');

		if ($use_limit_before_search_filt < 2)
		{
			return false;
		}

		return true;
	}


	static function limit_selector(&$params, $formname='adminForm', $autosubmit=1)
	{
		if (!$params->get('limit_override'))
		{
			return '';
		}

		$app =Factory::getApplication();

		$default_limit = (int) ($app->get('flexicontent.use_limit_before_search_filt') ? $params->get('limit_before_search_filt') : $params->get('limit'));
		$limit_given = strlen( $app->input->get('limit', '', 'string') );
		$limit = $limit_given ? $app->input->get('limit', 0, 'int') : $default_limit;

		flexicontent_html::loadFramework('select2');
		$classes  = "fc_field_filter use_select2_lib";

		$attribs = array(
	    'id' => 'limit', // HTML id for select field
	    'list.attr' => array( // additional HTML attributes for select field
	    ),
	    'list.translate'=>false, // true to translate
	    'option.key'=>'value',   // key name for value in data array
	    'option.text'=>'text',   // key name for text in data array
	    'option.attr'=>'attr',   // key name for attr in data array
	    'list.select'=>$limit    // value of the SELECTED field
		);
		$attribs['list.attr']['onchange'] = $autosubmit ? "adminFormPrepare(this.form, 2);" : null;
		$attribs['list.attr']['class'] = $classes;
		$attribs['list.attr']['form'] = $formname;

		$limit_options = $params->get('limit_options', '5,10,20,30,50,100,150,200');
		$limit_options = preg_split("/[\s]*,[\s]*/", $limit_options);

		$limit_options = ArrayHelper::toInteger($limit_options);

		if (!in_array($default_limit, $limit_options))
		{
			$limit_options[] = $default_limit;
		}

		$limiting = array();

		$limit_override_label = $params->get('limit_override_label', 2);
		$inside_label = $limit_override_label==2 ? ' '.\Joomla\CMS\Language\Text::_('FLEXI_PER_PAGE') : '';

		if ($app->get('flexicontent.use_limit_before_search_filt'))
		{
			$attribs['list.attr']['disabled'] = 'disabled';
			$limiting[] = array(
				'value' => $default_limit,
				'text'  => $default_limit . $inside_label,
				'attr'  => array('data-is-default-value' => '1')
			);
		}
		else foreach($limit_options as $limit_option)
		{
			$attr_arr = $default_limit == $limit_option ? array('data-is-default-value' => '1') : array();
			$limiting[] = array(
				'value' => $limit_option,
				'text'  => $limit_option . $inside_label,
				'attr'  => $attr_arr
			);
		}

		// Outside label
		$outside_label = '';
		if ($limit_override_label==1) {
			$outside_label = '<span class="flexi label limit_override_label">'.\Joomla\CMS\Language\Text::_('FLEXI_PER_PAGE').'</span>';
		}

		return $outside_label.\Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $limiting, 'limit', $attribs);
	}


	static function orderby_selector(&$params, $formname='adminForm', $autosubmit=1, $extra_order_types=array(), $sfx='')
	{
		if ( !$params->get('orderby_override'.$sfx, 0) ) return '';

		$app	=Factory::getApplication();

		$default_orderby = $params->get( 'orderby'.$sfx );
		$orderby = $app->input->get('orderby'.$sfx, '', 'string');
		$options = array_replace(array_map(array(\Joomla\CMS\Language\Text::class, '_'), $extra_order_types), self::getOrderbyOptions($params, $sfx));
		$orderby = is_string($orderby) && $orderby !== '' && array_key_exists($orderby, $options) ? $orderby : $default_orderby;

		flexicontent_html::loadFramework('select2');
		$classes  = "fc_field_filter use_select2_lib";

		$attribs = array(
	    'id' => 'orderby'.$sfx, // HTML id for select field
	    'list.attr' => array( // additional HTML attributes for select field
	    ),
	    'list.translate'=>false, // true to translate
	    'option.key'=>'value',   // key name for value in data array
	    'option.text'=>'text',   // key name for text in data array
	    'option.attr'=>'attr',   // key name for attr in data array
	    'list.select'=>$orderby  // value of the SELECTED field
		);
		$attribs['list.attr']['onchange'] = $autosubmit ? "adminFormPrepare(this.form, 2);" : null;
		$attribs['list.attr']['class'] = $classes;
		$attribs['list.attr']['form'] = $formname;

		$ordering = array();
		foreach ($options as $value => $text)
		{
			$ordering[] = array(
				'value' => $value,
				'text' => $text,
				'attr' => $default_orderby == $value ? array('data-is-default-value' => '1') : array(),
			);
		}

		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $ordering, 'orderby'.$sfx, $attribs);
	}


	/**
	 * Button and attributes of the elements around an ordering selector of the item listings, according to option 'orderby_display'
	 * 0: dropdown, 1: button with a side panel, 2: button on mobile, dropdown on desktop
	 *
	 * @return  array  'class': CSS classes of the box, 'box': its other attributes, 'selector': rest of the class attribute
	 *                 of the element that contains the select, and its other attributes, 'button': HTML of the button.
	 *                 The button is not left to the JS, because the list below would move when it appears
	 */
	static function orderby_box_attribs($params, $sfx = '', $tooltip_class = 'hasTooltip')
	{
		$label_sfx = strtoupper($sfx);
		$display = (int) $params->get('orderby_display', 0);
		$tooltip = 'title="' . self::getToolTip('FLEXI_ORDERBY' . $label_sfx, 'FLEXI_ORDERBY_INFO' . $label_sfx, 1, 1) . '"';

		if (defined('FLEXI_NO_SITE_ASSETS') || !$display) return array('class' => $tooltip_class, 'box' => $tooltip, 'selector' => '"', 'button' => '');

		if ($params->get('orderby_override' . $sfx, 0))
		{
			$document = Factory::getApplication()->getDocument();
			$assets = \Joomla\CMS\Uri\Uri::root(true) . '/components/com_flexicontent/assets/';
			$document->addStyleSheet($assets . 'css/ordering-panel.css', array('version' => FLEXI_VHASH));
			$document->addScript($assets . 'js/ordering-panel.js', array('version' => FLEXI_VHASH));
		}

		// Same choice as in orderby_selector()
		$options = self::getOrderbyOptions($params, $sfx);
		$default = (string) $params->get('orderby' . $sfx);
		$applied = Factory::getApplication()->input->get('orderby' . $sfx, '', 'string');
		if (!is_string($applied) || $applied === '' || !array_key_exists($applied, $options))
		{
			$applied = $default;
		}

		$data = array(
			'title'  => \Joomla\CMS\Language\Text::_('FLEXI_ORDERING_PANEL_TITLE' . $label_sfx),
			'button' => \Joomla\CMS\Language\Text::_('FLEXI_ORDERING_PANEL_BUTTON'),
			'close'  => \Joomla\CMS\Language\Text::_('FLEXI_ORDERING_PANEL_CLOSE'),
			'value'  => $applied,
		);
		$box = '';
		foreach ($data as $name => $value)
		{
			$box .= ' data-fc-ordering-' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
		}

		// The button shows the ordering only if it is not the default one, see also refresh() in ordering-panel.js
		$chosen = $applied !== '' && $applied !== $default ? trim($options[$applied]) : '';
		$button = '<button type="button" class="fc_ordering_btn' . ($chosen !== '' ? ' fc_ordering_chosen' : '') . '" aria-haspopup="dialog"'
			. ' aria-label="' . htmlspecialchars($data['title'] . ($chosen !== '' ? ': ' . $chosen : ''), ENT_QUOTES, 'UTF-8') . '">'
			. '<span class="fc_ordering_icon"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 7h16M4 12h11M4 17h6"/></svg></span>'
			. '<span class="fc_ordering_btn_text">' . htmlspecialchars($chosen !== '' ? $chosen : $data['button'], ENT_QUOTES, 'UTF-8') . '</span></button>';

		return array(
			'button'   => $button,
			'class'    => 'fc_ordering_panel' . ($display === 2 ? ' fc_ordering_mobile' : ''),
			'box'      => trim($box),
			// The tooltip belongs to the dropdown, the button does not need it
			'selector' => $display === 2 ? ' ' . $tooltip_class . '" ' . $tooltip : '"',
		);
	}


	/** The configured ordering choices available to the current viewer. */
	static function getOrderbyOptions($params, $sfx = '', $includeCustom = true)
	{
		$orderby_options = $params->get(
			'orderby_options'.$sfx,
			array('_preconfigured_','date','rdate','modified','alpha','ralpha','author','rauthor','hits','rhits','id','rid','order','jorder')
		);
		$orderby_options = FLEXIUtilities::paramToArray($orderby_options);

		$orderby_names = array(
			'_preconfigured_'=>'FLEXI_ORDER_DEFAULT_INITIAL',
			'date'=>'FLEXI_ORDER_OLDEST_FIRST',
			'rdate'=>'FLEXI_ORDER_MOST_RECENT_FIRST',
			'modified'=>'FLEXI_ORDER_LAST_MODIFIED_FIRST',
			'published'=>'FLEXI_ORDER_RECENTLY_PUBLISHED_FIRST',
			'published_oldest'=>'FLEXI_ORDER_OLDEST_PUBLISHED_FIRST',
			'alpha'=>'FLEXI_ORDER_TITLE_ALPHABETICAL',
			'ralpha'=>'FLEXI_ORDER_TITLE_ALPHABETICAL_REVERSE',
			'author'=>'FLEXI_ORDER_AUTHOR_ALPHABETICAL',
			'rauthor'=>'FLEXI_ORDER_AUTHOR_ALPHABETICAL_REVERSE',
			'hits'=>'FLEXI_ORDER_MOST_HITS',
			'rhits'=>'FLEXI_ORDER_LEAST_HITS',
			'id'=>'FLEXI_ORDER_HIGHEST_ITEM_ID',
			'rid'=>'FLEXI_ORDER_LOWEST_ITEM_ID',
			'commented'=>'FLEXI_ORDER_MOST_COMMENTED',
			'rated'=>'FLEXI_ORDER_BEST_RATED',
			'order'=>'FLEXI_ORDER_CONFIGURED_ORDER',
			'rorder'=>'FLEXI_ORDER_CONFIGURED_ORDER_REVERSE',
			'jorder'=>'FLEXI_ORDER_CONFIGURED_ORDER_JOOMLA',
			'rjorder'=>'FLEXI_ORDER_CONFIGURED_ORDER_JOOMLA_REVERSE',
			'random'=>'FLEXI_ORDER_RANDOM',
			'alias'=>'FLEXI_ORDER_ALIAS',
			'ralias'=>'FLEXI_ORDER_ALIAS_REVERSE'
		);

		$options = array();
		foreach ($orderby_options as $orderby_option)
		{
			if (!is_string($orderby_option) || !isset($orderby_names[$orderby_option])) continue;
			$value = $orderby_option === '_preconfigured_' ? '' : $orderby_option;
			$options[$value] = \Joomla\CMS\Language\Text::_($orderby_names[$orderby_option]);
		}

		if (!$includeCustom) return $options;

		$orderby_custom = preg_split('/\s*,\s*/u', trim((string) $params->get('orderby_custom'.$sfx, ''))) ?: array();
		$custom_order_types = array('alpha', 'int', 'decimal', 'date', 'file_hits');
		$field_ids = array();
		$custom_ops = array();

		foreach ($orderby_custom as $custom_option)
		{
			$order_parts = explode(':', $custom_option);
			if (count($order_parts) < 3 || count($order_parts) > 4) continue;

			list($fieldId, $type, $direction) = $order_parts;
			if (!ctype_digit($fieldId) || (int) $fieldId < 1 || !in_array($type, $custom_order_types, true)
				|| !in_array(strtoupper($direction), array('ASC', 'DESC'), true)) continue;

			$field_ids[(int) $fieldId] = true;
			$custom_ops[] = $order_parts;
		}

		if (!$custom_ops) return $options;

		$fields = FlexicontentFields::getFieldsByIds(array_keys($field_ids));
		foreach ($custom_ops as $op)
		{
			$field = $fields[(int) $op[0]] ?? null;
			if (!$field || empty($field->has_access) || (int) $field->published !== 1) continue;

			$value = 'custom:' . $op[0] . ':' . $op[1] . ':' . $op[2];
			$options[$value] = isset($op[3]) ? \Joomla\CMS\Language\Text::_($op[3])
				: \Joomla\CMS\Language\Text::_($field->label) . ' ' . \Joomla\CMS\Language\Text::_(strcasecmp($op[2], 'ASC') === 0 ? 'FLEXI_INCREASING' : 'FLEXI_DECREASING');
		}

		return $options;
	}


	static function ordery_selector(&$params, $formname='adminForm', $autosubmit=1, $extra_order_types=array(), $sfx='')
	{
		return //'Please search and replace (in your template files): flexicontent_html::ordery_selector with flexicontent_html::orderby_selector'.
			flexicontent_html::orderby_selector($params, $formname, $autosubmit, $extra_order_types, $sfx);
	}


	static function layout_selector(&$params, $formname='adminForm', $autosubmit=1, $layout_type='clayout')
	{
		if ( !$params->get($layout_type.'_switcher') ) return '';
		$default_layout = $params->get($layout_type.'_default', $layout_type=='clayout' ? 'blog' : 'default');

		if ($layout_type=='clayout')
		{
			$displayed_tmpls = $params->get('displayed_'.$layout_type.'s');
			if ( empty($displayed_tmpls) )							$displayed_tmpls = array();
			else if ( ! is_array($displayed_tmpls) )		$displayed_tmpls = explode("|", $displayed_tmpls);
			$current_layout = $params->get('clayout');
			if (count($displayed_tmpls) && $current_layout && !in_array($current_layout, $displayed_tmpls)) $displayed_tmpls[] = $current_layout;
		}

		$allowed_tmpls = $params->get('allowed_'.$layout_type.'s');
		if ( empty($allowed_tmpls) )							$allowed_tmpls = array();
		else if ( ! is_array($allowed_tmpls) )		$allowed_tmpls = explode("|", $allowed_tmpls);

		// Return if none allowed layout(s) were configured / allowed
		$layout_names = $layout_type=='clayout' ? $displayed_tmpls : $allowed_tmpls;
		if (!count($layout_names))  return false;

		$app    =Factory::getApplication();
		$jinput = $app->input;
		$option = $jinput->get('option', '', 'cmd');
		$layout = $jinput->get('layout', '', 'cmd');

		$svar = $layout ? '.'.$layout : '.category';
		$layout_typename = $layout_type=='clayout' ? 'category' : 'items';

		/*if (!$layout) $svar .= $jinput->get('cid', 0, 'INT');
		else if ($layout=='tags') $svar .= $jinput->get('tagid', 0, 'INT');
		else if ($layout=='author') $svar .= $jinput->get('authorid', 0, 'INT');
		if ($layout) $svar .= '.category'.$jinput->get('cid', 0, 'INT');*/

		//$layout = $app->getUserStateFromRequest( $option.$svar.'.'.$layout_type, $layout_type, $default_layout, 'cmd' );
		$layout = $jinput->get($layout_type, $default_layout, 'cmd') ;

		$_switcher_label = $params->get($layout_type.'_switcher_label', 0);
		$inside_label  = $_switcher_label==2 ? ' '.\Joomla\CMS\Language\Text::_('FLEXI_LAYOUT') : '';
		$outside_label = $_switcher_label==1 ? '<span class="flexi label limit_override_label">'.\Joomla\CMS\Language\Text::_('FLEXI_LAYOUT').'</span>' : '';

		// Get layout titles
		$layout_texts = flexicontent_tmpl::getLayoutTexts($layout_typename);

		if ( $params->get('clayout_switcher_display_mode', 1) == 0 )
		{
			flexicontent_html::loadFramework('select2');
			$classes  = "fc_field_filter use_select2_lib";
			//$onchange = !$autosubmit ? '' : ' onchange="adminFormPrepare(this.form, 2);" ';
			//$attribs  = ' class="'.$classes.'" ' . $onchange . ' form="'.$formname.'" ';

			$attribs = array(
		    'id' => $layout_type, // HTML id for select field
		    'list.attr' => array( // additional HTML attributes for select field
		    ),
		    'list.translate'=>false, // true to translate
		    'option.key'=>'value',   // key name for value in data array
		    'option.text'=>'text',   // key name for text in data array
		    'option.attr'=>'attr',   // key name for attr in data array
		    'list.select'=>$layout   // value of the SELECTED field
			);
			$attribs['list.attr']['onchange'] = $autosubmit ? "adminFormPrepare(this.form, 2);" : null;
			$attribs['list.attr']['class'] = $classes;
			$attribs['list.attr']['form'] = $formname;

			$options = array();
			foreach($layout_names as $layout_name)
			{
				$layout_title = !empty($layout_texts->$layout_name->title)  ?  $layout_texts->$layout_name->title  :  $layout_name;
				//$options[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option', $layout_name, $layout_title .$inside_label);
				$attr_arr = $default_layout == $layout_name ? array('data-is-default-value' => '1') : array();
				$options[] = array(
					'value' => $layout_name,
					'text'  => $layout_title .$inside_label,
					'attr'  => $attr_arr
				);
			}
			$html = \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $options, $layout_type, $attribs);
		}
		else
		{
			$tmplurl = 'components/com_flexicontent/templates/';
			$tooltip_class = ' hasTooltip';

			$n = 0;
			$options = array();
			foreach($layout_names as $layout_name)
			{
				$layout_title = !empty($layout_texts->$layout_name->title)  ?  $layout_texts->$layout_name->title  :  '';
				$checked_attr = $layout==$layout_name ? ' checked=checked ' : '';
				$is_default_attr = $default_layout == $layout_name ? ' data-is-default-value="1" ' : '';
				$options[] =
					'<input form="'.$formname.'" type="radio" name="'.$layout_type.'" value="'.$layout_name.'" id="'.$layout_type.$n.'" onchange="adminFormPrepare(this.form, 2); return true;" '.$checked_attr.$is_default_attr.'>'.
					'<label for="'.$layout_type.$n.'" class="btn '.$tooltip_class.'" title="'.$layout_title.'"><img alt="'.$layout_name.'" src="'.$tmplurl.$layout_name.'/clayout.png"></label>'
					;
				$n++;
			}
			$html = '
				<fieldset class="radio btn-group group-fcinfo">
					'.implode('', $options).'
				</fieldset>
			';
		}
		return $outside_label.$html;
	}


	/**
	 * Get the labels of ALL selected options of a filter's HTML
	 * (multi-select filters can have several selected values)
	 *
	 * @access public
	 * @return array
	 * @since 4.2
	 */
	static function getSelectedOptionsLabels($filterHtml)
	{
		$labels = array();

		if (!preg_match_all('/<option\b[^>]*>.*?<\/option>/is', (string) $filterHtml, $opts))
		{
			return $labels;
		}

		foreach ($opts[0] as $optHtml)
		{
			// Keep only selected options
			if (!preg_match('/selected\s*=\s*(?:"selected"|\'selected\'|selected)/i', $optHtml))
			{
				continue;
			}
			// Skip options with an empty value (e.g. the filter's internal prompt label)
			if (preg_match('/value\s*=\s*(["\'])(.*?)\1/i', $optHtml, $valMatch) && $valMatch[2] === '')
			{
				continue;
			}
			$label = trim(strip_tags($optHtml));
			if ($label !== '')
			{
				$labels[] = $label;
			}
		}

		return $labels;
	}


	static function searchphrase_selector(&$params, $formname='adminForm')
	{
		$show_searchphrase = $params->get('show_searchphrase', 1);

		if (!$show_searchphrase)
		{
			return '';
		}

		$app =Factory::getApplication();

		$default_searchphrase = $params->get('default_searchphrase', 'all');
		$p = $app->input->getWord('searchphrase', $app->input->getWord('p', $default_searchphrase));

		$searchphrase_names = array(
			'all'=>'FLEXI_ALL_WORDS',
			'any'=>'FLEXI_ANY_WORDS',
			'natural'=>'FLEXI_NATURAL_PHRASE',
			'natural_expanded'=>'FLEXI_NATURAL_PHRASE_MORE_RESULTS',
			'exact'=>'FLEXI_EXACT_PHRASE',
		);

		$searchphrases = array();

		foreach ($searchphrase_names as $searchphrase_value => $searchphrase_name)
		{
			$searchphrases[] = array(
				'value' => $searchphrase_value,
				'text'  => $searchphrase_name,
				'attr'  => $default_searchphrase === $searchphrase_value ? array('data-is-default-value' => '1') : array()
			);
		}

		$attribs = array(
			'id' => 'searchphrase', // HTML id for select field
			'group.id' => 'id',
			'list.attr' => array('class' => 'fc_field_filter use_select2_lib'),
			'list.translate' => true, // true to translate
			'option.key'  => 'value', // key name for value in data array
			'option.text' => 'text',  // key name for text in data array
			'option.attr' => 'attr',  // key name for attr in data array
			'list.select' => $p, // value of the SELECTED field
		);

		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $searchphrases, 'p', $attribs);
	}


	/**
	 * The notice about the words of a text search that were not searched as they were typed, as HTML (the words are escaped).
	 * It says what happened to a word, see flexicontent_db::getFulltextSearch(). A word that was searched as a whole word
	 * has no notice. Every word is listed once.
	 *
	 * @param   array|string  $stopwords     The words that were left out, missing or too common: an array or a text with spaces
	 * @param   array|string  $skippedwords  The short words that could not be searched
	 * @param   array|string  $prefixwords   The short words that were searched as the start of a word
	 *
	 * @return  string  Empty when there is no such word
	 */
	static function searchWordsNotice($stopwords, $skippedwords, $prefixwords = array())
	{
		$seen  = array();
		$lists = array();

		foreach (array('prefix' => $prefixwords, 'skipped' => $skippedwords, 'stop' => $stopwords) as $kind => $words)
		{
			$lists[$kind] = array();

			foreach (is_array($words) ? $words : preg_split('/\s+/u', (string) $words, -1, PREG_SPLIT_NO_EMPTY) as $word)
			{
				$word = trim((string) $word);
				$key  = mb_strtolower($word, 'UTF-8');

				if ($word !== '' && !isset($seen[$key]))
				{
					$seen[$key] = true;
					$lists[$kind][] = htmlspecialchars($word, ENT_QUOTES, 'UTF-8');
				}
			}
		}

		// The words in the quotation marks of the language, e.g. 'un', 'de'
		$quoted = static function ($words)
		{
			foreach ($words as $i => $word)
			{
				$words[$i] = '<b>' . \Joomla\CMS\Language\Text::sprintf('FLEXI_SEARCH_WORD_QUOTED', $word) . '</b>';
			}

			return implode(', ', $words);
		};
		$lines = array();

		if ($lists['prefix'])
		{
			$lines[] = \Joomla\CMS\Language\Text::sprintf(count($lists['prefix']) > 1 ? 'FLEXI_SEARCH_WORDS_SEARCHED_AS_WORD_START' : 'FLEXI_SEARCH_WORD_SEARCHED_AS_WORD_START', $quoted($lists['prefix']));
		}

		if ($lists['skipped'])
		{
			$lines[] = \Joomla\CMS\Language\Text::sprintf(count($lists['skipped']) > 1 ? 'FLEXI_SEARCH_WORDS_TOO_SHORT_HERE' : 'FLEXI_SEARCH_WORD_TOO_SHORT_HERE', $quoted($lists['skipped']));
		}

		if ($lists['stop'])
		{
			$lines[] = \Joomla\CMS\Language\Text::_('FLEXI_WORDS_IGNORED_MISSING_COMMON') . ': <b>' . implode(' ', $lists['stop']) . '</b>';
		}

		return implode(' <br/> ', $lines);
	}


	/**
	 * Utility function to add JQuery to current Document
	 *
	 * @param 	string 		$text
	 * @param 	int 		$nb
	 * @return 	string
	 * @since 1.5
	 */
	static function loadJQuery( $add_jquery = 1, $add_jquery_ui = 1, $add_jquery_ui_css = 1, $add_remote = 1, $params = null )
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return;

		static $jquery_added = false;
		static $jquery_ui_added = false;
		static $jquery_ui_css_added = false;

		$document =Factory::getApplication()->getDocument();
		$flexiparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$lib_path = '/components/com_flexicontent/librairies';

		$add_remote_forced_jquery = $add_remote === 2;
		$add_remote_forced_jquery_ui = $add_remote === 2;

		if (!$params)
		{
			$params = new \Joomla\Registry\Registry;
		}

		// Set jQuery to load in views that use it
		$JQUERY_VER = FLEXI_J40GE ? '3.3.1' : $params->get('jquery_ver', $flexiparams->get('jquery_ver', '1.8.3'));
		$JQUERY_VER_URL_ATTRS = FLEXI_J40GE ? array(
			'integrity' => 'sha256-FgpCb/KJQlLNfOu91ta32o/NMZxltwRo8QtmkMRdAu8=',
			'crossorigin' => 'anonymous',
		) : null;

		$JQUERY_UI_VER = FLEXI_J40GE ? '1.13.1' : $params->get('jquery_ui_ver', $flexiparams->get('jquery_ui_ver', '1.9.2'));

		// Hashes of the jQuery UI files of the fixed version above, for the copies of code.jquery.com.
		// When the version is changed the hashes must be changed with it.
		$JQUERY_UI_VER_URL_ATTRS = FLEXI_J40GE ? array(
			'integrity' => 'sha384-tc3TMXCcTCib89yECEQXI4e6DhhlwNrqzYpvyeSqBD2vB/KugQH7o3p+/UtKuS5L',
			'crossorigin' => 'anonymous',
		) : array();
		$JQUERY_UI_CSS_HASHES = array(
			'ui-lightness' => 'sha384-HG5zP42GoRuf0kkcbWqxrO6/qvHj0PW7UAl0cPTyaSm4If2hcnGTSIShly0+YoET',
			'smoothness'   => 'sha384-1O/Ea+UHoX8+zUg3pZwYjiQ2ghQi0q3aK9bEDHA21sd/7+6IL5NO2bVfOpSBxTAK',
		);
		$JQUERY_UI_THEME = $params->get('jquery_ui_theme', $flexiparams->get('jquery_ui_theme', 'ui-lightness'));   // FLEXI_JQUERY_UI_CSS_STYLE:  'ui-lightness', 'smoothness'
		if (!in_array($JQUERY_UI_THEME, array('ui-lightness', 'smoothness')))
		{
			$JQUERY_UI_THEME = 'ui-lightness';
		}
		$JQUERY_UI_CSS_URL_ATTRS = FLEXI_J40GE ? array(
			'integrity' => $JQUERY_UI_CSS_HASHES[$JQUERY_UI_THEME],
			'crossorigin' => 'anonymous',
		) : array();
		\Joomla\CMS\Language\Text::script("FLEXI_FORM_IS_BEING_SUBMITTED", true);
		\Joomla\CMS\Language\Text::script("FLEXI_AJAX_SAVE_UNCONFIRMED", true);
		\Joomla\CMS\Language\Text::script("FLEXI_LOADING", true);

		/*
		 * jQuery library
		 */

		if ( $add_jquery && !$jquery_added && !\Joomla\CMS\Plugin\PluginHelper::isEnabled('system', 'jquerysupport') )
		{
			if ($add_remote_forced_jquery)
			{
				\Joomla\CMS\HTML\HTMLHelper::_('jquery.framework');   // add and "override" it
				$document->addScript('https://code.jquery.com/jquery-'.$JQUERY_VER.'.min.js', array(), (array) $JQUERY_VER_URL_ATTRS);
			}
			else
			{
				FLEXI_J30GE
					? \Joomla\CMS\HTML\HTMLHelper::_('jquery.framework')
					: $document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-'.$JQUERY_VER.'.min.js');
			}

			// The 'noConflict()' statement must be inside a js file, to make sure it executed immediately
			if (!FLEXI_J30GE)
			{
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-no-conflict.js');
			}
			//$document->addCustomTag('<script>jQuery.noConflict();</script>');  // not placed in proper place
			$jquery_added = 1;
		}

		/*
		 * jQuery-UI library (and its CSS)
		 */

		if ($add_jquery_ui && !$jquery_ui_added)
		{
			// Load all components of jQuery-UI (add and "override" it)
			if ($add_remote_forced_jquery_ui)
			{
				!FLEXI_J40GE
					? \Joomla\CMS\HTML\HTMLHelper::_('jquery.ui', array())
					: false;
				$document->addScript('https://code.jquery.com/ui/'.$JQUERY_UI_VER.'/jquery-ui.min.js', array(), $JQUERY_UI_VER_URL_ATTRS);
			}
			else
			{
				if (FLEXI_J40GE)
				{
					$document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-ui-'.$JQUERY_UI_VER.'/jquery-ui.min.js');
				}
				elseif (FLEXI_J30GE)
				{
					\Joomla\CMS\HTML\HTMLHelper::_('jquery.ui', array('core', 'sortable'));   // 'core' in J3+ includes all parts of jQuery-UI CORE component: Core, Widget, Mouse, Position
					if ( !$params || $params->get('load-ui-dialog', 1) )        $document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-ui/jquery.ui.dialog.min.js');
					if ( !$params || $params->get('load-ui-menu', 1) )          $document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-ui/jquery.ui.menu.min.js');
					if ( !$params || $params->get('load-ui-autocomplete', 1) )  $document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-ui/jquery.ui.autocomplete.min.js');
					if ( !$params || $params->get('load-ui-progressbar', 1) )   $document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-ui/jquery.ui.progressbar.min.js');
				}
				else
				{
					$document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-ui-'.$JQUERY_UI_VER.'.js');
				}
			}

			$jquery_ui_added = 1;
		}

		// Add jQuery UI theme, this is included in J3+ when executing jQuery-UI framework is called
		if ( $add_jquery_ui_css && !$jquery_ui_css_added )
		{
			// FLEXI_JQUERY_UI_CSS_STYLE:  'ui-lightness', 'smoothness', ...
			$add_remote_forced_jquery_ui
				? $document->addStyleSheet('https://code.jquery.com/ui/'.$JQUERY_UI_VER.'/themes/'.$JQUERY_UI_THEME.'/jquery-ui.css', array(), $JQUERY_UI_CSS_URL_ATTRS)
				: $document->addStyleSheet(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/css/'.$JQUERY_UI_THEME.'/jquery-ui-'.$JQUERY_UI_VER.'.css');
			$jquery_ui_css_added = 1;
		}
	}


	/**
	 * Utility function to get the Mobile Detector Object
	 *
	 * @param 	string 		$text
	 * @param 	int 		$nb
	 * @return 	string
	 * @since 1.5
	 */
	static function getMobileDetector()
	{
		static $mobileDetector = null;

		if ( $mobileDetector===null ) {
			require_once (JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'librairies'.DS.'mobiledetect'.DS.'Mobile_Detect.php');
			$mobileDetector = new Mobile_Detect_FC();
		}

		return $mobileDetector;
	}


	/** Load the shared tag picker for an item or import form. */
	static function loadTagPicker($fieldName, $assignTask, $itemLanguage = false)
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return;

		$app = \Joomla\CMS\Factory::getApplication();
		$document = $app->getDocument();
		$root = \Joomla\CMS\Uri\Uri::root(true);
		$base = \Joomla\CMS\Uri\Uri::base(true);
		$token = \Joomla\CMS\Session\Session::getFormToken() . '=1';
		$config = array(
			'name' => $fieldName,
			'suggestions' => $base . '/components/com_flexicontent/tasks/core.php?task=viewtags&format=json&lang='
				. rawurlencode($app->getLanguage()->getTag()) . '&' . $token,
			'assign' => $base . '/index.php?option=com_flexicontent&task=' . $assignTask . '&format=raw&' . $token,
			'itemLanguage' => $itemLanguage,
			'keepOpen' => $itemLanguage,
			'removeLabel' => \Joomla\CMS\Language\Text::_('FLEXI_DELETE_TAG'),
			'requestError' => \Joomla\CMS\Language\Text::_('JERROR_AN_ERROR_HAS_OCCURRED'),
			'assignError' => \Joomla\CMS\Language\Text::_('FLEXI_ERROR_SAVING_TAG'),
		);
		self::loadFramework('form-utils');
		$document->addScript($root . '/components/com_flexicontent/assets/js/tag-picker.js', array('version' => 'auto'));
		$document->addStyleSheet($root . '/components/com_flexicontent/assets/css/tag-picker.css', array('version' => 'auto'));
		$document->addScriptDeclaration('FlexiForm.ready(() => fc_initTagPicker('
			. json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
			. '));');
	}

	/**
	 * Administrator pages start without the shared jQuery loader: every FLEXIcontent view, and the FLEXIcontent
	 * settings and fields that Joomla's own screens show (Options, Modules, Menus, Plugins, the article form).
	 * A list of views is not used, so a new view does not load jQuery by omission.
	 * A legacy library still loads jQuery itself when a page uses it.
	 */
	static function usesNativeAdminAssets()
	{
		return FLEXI_J40GE && Factory::getApplication()->isClient('administrator');
	}

	/**
	 * Are the secondary assets loaded without blocking the display of the page
	 * (component option 'defer_frontend_assets', only in the HTML pages of the frontend)
	 *
	 * @return  boolean
	 */
	static function deferAssets()
	{
		$app = Factory::getApplication();

		return $app->isClient('site')
			&& (int) \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('defer_frontend_assets', 0) === 1
			&& $app->getDocument()->getType() === 'html';
	}


	/**
	 * Add a script that the page does not need while it is displayed: with the option 'defer_frontend_assets' it gets
	 * 'defer', so inline scripts that use it must wait for DOMContentLoaded
	 *
	 * @param   string  $url         URL of the script (with $asset_name: its path from the root of the site)
	 * @param   array   $options     Options of the asset, e.g. array('version' => FLEXI_VHASH)
	 * @param   string  $asset_name  When given, the script is added with the WebAssetManager, under this name
	 *
	 * @return  void
	 */
	static function addDeferrableScript($url, array $options = array(), $asset_name = '')
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return;

		$document   = Factory::getApplication()->getDocument();
		$attributes = self::deferAssets() ? array('defer' => true) : array();

		if ($asset_name !== '')
		{
			$document->getWebAssetManager()->registerAndUseScript($asset_name, $url, $options, $attributes);
		}
		else
		{
			$document->addScript($url, $options, $attributes);
		}
	}


	/**
	 * Add a style sheet of something that is not seen when the page is first displayed: with the option
	 * 'defer_frontend_assets' it is loaded without blocking the display
	 *
	 * @param   string  $url         URL of the style sheet (with $asset_name: its path from the root of the site)
	 * @param   array   $options     Options of the asset, e.g. array('version' => FLEXI_VHASH)
	 * @param   string  $asset_name  When given, the style sheet is added with the WebAssetManager, under this name
	 *
	 * @return  void
	 */
	static function addDeferrableStyle($url, array $options = array(), $asset_name = '')
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return;

		$document = Factory::getApplication()->getDocument();
		$defer    = self::deferAssets();

		// A style sheet for printing does not block the display, it is applied to the screen when it is loaded
		$attributes = $defer
			? array('media' => 'print', 'onload' => "this.media='all'", 'data-fc-deferred-css' => '1')
			: array();

		if ($asset_name !== '')
		{
			$document->getWebAssetManager()->registerAndUseStyle($asset_name, $url, $options, $attributes);
		}
		else
		{
			$document->addStyleSheet($url, $options, $attributes);
		}

		if (!$defer)
		{
			return;
		}

		// Without JavaScript
		$href = ($asset_name !== '' ? \Joomla\CMS\Uri\Uri::root(true) . '/' : '') . $url;

		if (!empty($options['version']))
		{
			$href .= (strpos($href, '?') === false ? '?' : '&') . $options['version'];
		}

		$document->addCustomTag('<noscript><link rel="stylesheet" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"></noscript>');

		// With a Content Security Policy that forbids inline event handlers, 'onload' does not run: this script does its work
		$document->addScript(\Joomla\CMS\Uri\Uri::root(true) . '/components/com_flexicontent/assets/js/fc-deferred-css.js', array('version' => FLEXI_VHASH), array('defer' => true));
	}


	/** Load a JavaScript framework once per request. */
	/**
	 * Render a FLEXIcontent custom icon. In SVG-only mode (loadfw_icons=3, frontend)
	 * this returns an inline SVG referencing the FC sprite; otherwise it returns a
	 * classic <span class="icon-*"> (rendered by the loaded icon font / Joomla compat).
	 *
	 * @param  string $name   Sprite/name key (e.g. 'list', 'folder') or a full icon class
	 * @param  string $class  Extra CSS classes
	 * @param  string $attrs  Extra HTML attributes
	 */
	public static function icon($name, $class = '', $attrs = '')
	{
		static $map = array(
			'items' => 'list', 'item' => 'list', 'stack' => 'list',
			'types' => 'briefcase', 'type' => 'briefcase', 'briefcase' => 'briefcase',
			'categories' => 'folder', 'fc_categories' => 'folder', 'folder' => 'folder', 'category' => 'folder',
			'fields' => 'sliders', 'field' => 'sliders', 'signup' => 'sliders', 'sliders' => 'sliders',
			'tags' => 'tags', 'tag' => 'tags',
			'reviews' => 'comments', 'review' => 'comments', 'comments' => 'comments', 'comments-2' => 'comments', 'fc-review' => 'comments',
			'templates' => 'eye', 'template' => 'eye', 'eye' => 'eye', 'paint-brush' => 'eye',
			'stats' => 'chart-bar', 'chart' => 'chart-bar', 'chart-bar' => 'chart-bar',
			'groups' => 'users', 'group' => 'users', 'users' => 'users', 'users-cog' => 'users',
			'filemanager' => 'images', 'files' => 'images', 'images' => 'images', 'image' => 'images',
			'import' => 'upload', 'upload' => 'upload',
			'plugins' => 'plug', 'power-cord' => 'plug', 'plug' => 'plug',
			'translations' => 'flag', 'flag' => 'flag',
			'home' => 'home', 'flexicontent' => 'home',
			'mediadata' => 'sliders', 'equalizer' => 'sliders',
			'authors' => 'users', 'user' => 'users',
			'search' => 'magnifying-glass', 'searchtext' => 'magnifying-glass',
		);

		$app     = Factory::getApplication();
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$mode    = (int) $cparams->get('loadfw_icons', 1);
		$key     = preg_replace('/^(icon-|fcsb-icon-|fc-)/', '', trim($name));

		$extraClass = $class ? ' ' . trim($class) : '';
		$extraAttrs = $attrs ? ' ' . $attrs : '';

		if ($app->isClient('site') && $mode === 3 && isset($map[$key]))
		{
			$sprite = \Joomla\CMS\Uri\Uri::root(true) . '/components/com_flexicontent/assets/images/icons.svg#fc-' . $map[$key];
			return '<svg class="fc-icon fc-icon-' . htmlspecialchars($map[$key], ENT_QUOTES, 'UTF-8') . $extraClass . '" aria-hidden="true" focusable="false"' . $extraAttrs . '><use href="' . $sprite . '" xlink:href="' . $sprite . '"></use></svg>';
		}

		$iconClass = strpos($name, 'icon-') === 0 ? $name : 'icon-' . $key;
		return '<span class="' . htmlspecialchars($iconClass . $extraClass, ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"' . $extraAttrs . '></span>';
	}

	static function loadFramework( $framework, $mode='', $params=null )
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return false;

		// Detect already loaded framework
		static $_loaded = array();
		if ( isset($_loaded[$framework]) ) return $_loaded[$framework];
		$_loaded[$framework] = false;

		// Get frameworks that are configured to be loaded manually in frontend (e.g. via the Joomla template)
		$app     =Factory::getApplication();
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

		static $load_frameworks = null;
		static $load_jquery = null;
		static $jquery_for_plugins = null;
		static $jquery_free_front = null;

		if (!isset($load_frameworks[$framework]))
		{
			if ($load_jquery === null)
			{
				// Generic/native pages do not preload jQuery in Choices mode.
				// Selected legacy widgets below request their own dependencies explicitly.
				$useChoicesJs = (int) $cparams->get('select_lib_type', 0) === 1;
				$load_jquery = !self::usesNativeAdminAssets()
					&& !(FLEXI_J40GE && $app->isClient('site'))
					&& ( (int) $cparams->get('loadfw_jquery', 1) === 1 || !$app->isClient('site') )
					&& ! ( $app->isClient('site') && $useChoicesJs );

				// Retained for the legacy bootstrap-toggle compatibility path.
				$jquery_for_plugins = (int) $cparams->get('loadfw_jquery', 1) === 1 || !$app->isClient('site');

				// Choices.js mode without jQuery for plugins: the site front has no jQuery at all
				$jquery_free_front = $app->isClient('site') && $useChoicesJs && !$jquery_for_plugins;
			}

			$loadfw_param   = 'loadfw_' . strtolower(str_replace('-', '_', $framework));
			$load_framework = (int) $cparams->get($loadfw_param, 1);

			// mode 3 = SVG-only (frontend): still needs to load (sprite helper CSS), not the font
			$load_frameworks[$framework] = $load_framework === 1 || $load_framework === 3 || ($load_framework === 2 && !$app->isClient('site'));
		}

		// Set loaded flag
		$_loaded[$framework] = $load_frameworks[$framework];
		// This adapter is also required when the template supplies Masonry itself.
		if ($framework === 'masonry')
		{
			$document = $app->getDocument();
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/masonry-layout.js', array('version' => FLEXI_VHASH));
		}

		// Do not progress further if it is disabled
		if ( !$load_frameworks[$framework] ) return false;

		// Load Framework
		$document =Factory::getApplication()->getDocument();
		$lib_path = '/components/com_flexicontent/librairies';
		$js = "";
		$css = "";

		static $shared_js_added = null;
		if ( $shared_js_added === null )
		{
			$js .= "
				var jbase_url_fc = ".json_encode(\Joomla\CMS\Uri\Uri::base()).";
				var jroot_url_fc = ".json_encode(\Joomla\CMS\Uri\Uri::root()).";
				var jclient_path_fc = ".json_encode(\Joomla\CMS\Uri\Uri::base(true)).";
			";
			$shared_js_added = true;
		}

		switch ( $framework )
		{
			case 'jQuery':
				if ($load_jquery) flexicontent_html::loadJQuery(1, 1, 1, 1, $params);
				break;

			case 'bootstrap-toggle':
				// A jQuery plugin: on a jQuery-free front the checkboxes stay plain checkboxes
				if ($jquery_free_front) break;
				if ($jquery_for_plugins) flexicontent_html::loadJQuery();

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/bootstrap-toggle';
				$document->addScript($framework_path.'/js/bootstrap2-toggle.min.js');
				$document->addStyleSheet($framework_path.'/css/bootstrap2-toggle.min.css');

				$js .= "
					jQuery(document).ready(function(){
						jQuery('input.fc_checkboxtoggle').bootstrapToggle();
					});
				";

				break;

			case 'touch-punch':
				$mobileDetector = flexicontent_html::getMobileDetector();
				$isMobile = $mobileDetector->isMobile() || $mobileDetector->isTablet();
				if ($isMobile && $load_jquery)
				{
					if ($load_jquery) flexicontent_html::loadJQuery();
					$document->addScript(\Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jquery/js/jquery-ui/jquery.ui.touch-punch.min.js');
				}
				break;

			case 'grapejs':

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/grapesjs';

				$grapjs_vers = '0.16.22'; // need to update
				$url_grapjs_css = 'https://unpkg.com/grapesjs@' . $grapjs_vers . '/dist/css/grapes.min.css';
				$url_grapjs_js = 'https://unpkg.com/grapesjs@' . $grapjs_vers . '/dist/grapes.min.js';

				// Files of a fixed version from a public CDN carry the hash of their content (also below: CKEditor, the marker
				// library of Google Maps, Pannellum). When a version is changed its hash must be changed with it.
				$document->addStyleSheet($url_grapjs_css, array(), array('integrity' => 'sha384-NgYkviF1QYt5u7JTDH4F5cjuuD66x03ziu7A7IUB8VIFQKZgFDRaQIjdTlg1EGis', 'crossorigin' => 'anonymous'));
				$document->addStyleSheet($framework_path.'/stylesheets/grapesjs-preset-webpage.min.css?0.1.10');
				$document->addStyleSheet($framework_path.'/stylesheets/tooltip.css');
				$document->addStyleSheet($framework_path.'/stylesheets/grapesjs-plugin-filestack.css');
				$document->addStyleSheet($framework_path.'/stylesheets/demos.css');

				$document->addScript('https://static.filestackapi.com/v3/filestack.js');
				flexicontent_html::loadFramework('flexi-lib');
				$document->addScript($url_grapjs_js, array(), array('integrity' => 'sha384-M913B9OGq8BuWWzEcBN1aDy7AU5/NrlBJqlH3ECKJ4iLC3uQD3SL1B49B7lSh9SX', 'crossorigin' => 'anonymous'));


				// GrapesJS Plugins
				//$document->addScript('https://unpkg.com/grapesjs-blocks-basic');
				$document->addScript($framework_path.'/js/grapesjs-preset-webpage.min.js?0.1.10');
				$document->addScript($framework_path.'/js/grapesjs-lory-slider.min.js?0.1.5');
				$document->addScript($framework_path.'/js/grapesjs-tabs.min.js?0.1.1');
				$document->addScript($framework_path.'/js/grapesjs-custom-code.min.js?0.1.1');
				$document->addScript($framework_path.'/js/grapesjs-touch.min.js?0.1.1');
				$document->addScript($framework_path.'/js/grapesjs-parser-postcss.min.js?0.1.1');
				$document->addScript($framework_path.'/js/grapesjs-tooltip.min.js?0.1.1');
				//shapedivider module
				//$document->addScript('https://unpkg.com/grapesjs-shape-divider');  
				//ckeditor for graps
				$document->addScript($framework_path.'/js/grapesjs-plugin-ckeditor.min.js?0.0.9');
				$document->addScript('https://cdn.ckeditor.com/4.14.1/standard-all/ckeditor.js', array(), array('integrity' => 'sha384-NpiXKpOhtQoSrIoZJ7h0E022OikCppWFWwremUigC1T5qx4slbuNkailUR0qETeo', 'crossorigin' => 'anonymous'));
				//bs4
				//$document->addScript($framework_path.'/js/grapesjs-blocks-bootstrap4.min');
				break;

			case 'grapesjs_view':
				self::loadFramework('form-utils');
				$js .= "FlexiForm.ready(function () {
					document.querySelectorAll('.tab-container').forEach(function (tab) {
						tab.addEventListener('click', function (event) { event.preventDefault(); });
					});
				});";
				break;

			case 'sabberworm':

				$framework_folder = JPATH_ROOT.$lib_path.'/php_css_parser';
				require_once(Path::clean($framework_folder . '/autoload.php'));
				break;

			case 'mousewheel':
				// Called only by widgets that actually use the mousewheel plugin.
				flexicontent_html::loadJQuery(1, 0, 0);  // a jQuery plugin: load jQuery itself (core only, without jQuery UI)

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/mousewheel';
				$document->addScript($framework_path.'/jquery.mousewheel.min.js');
				break;

			case 'mCSB':
				// mCustomScrollbar is a jQuery plugin; in choices mode (jQuery-free front) the
				// native CSS scrollbar rules in flexi_choices.css (.fc_add_scroller) are used instead.
				$mcsb_cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
				$mcsb_site_choices = $app->isClient('site') && (int) $mcsb_cparams->get('select_lib_type', 0) === 1;
				if ($mcsb_site_choices) break;

				flexicontent_html::loadJQuery(1, 0, 0);

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/mCSB';

				// Load jQuery mouse wheel as this JS can make use of it
				flexicontent_html::loadFramework('mousewheel');

				// Add mousewheel plugin (this is optional)
				//$document->addScript($framework_path.'/jquery.mousewheel.min.js');

				$document->addScript($framework_path.'/jquery.mCustomScrollbar.min.js');
				$document->addStyleSheet($framework_path.'/jquery.mCustomScrollbar.min.css');

				$js .= "
					jQuery(document).ready(function(){
						jQuery('.fc_add_scroller').mCustomScrollbar({
							theme:'dark-thick',
							advanced:{updateOnContentResize: true}
						});
						jQuery('.fc_add_scroller_horizontal').mCustomScrollbar({
							theme:'dark-thick',
							horizontalScroll:true,
							advanced:{updateOnContentResize: true}
						});
					});
				";
				break;

			case 'image-picker':
				flexicontent_html::loadJQuery(1, 0, 0);

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/image-picker';
				$document->addScript($framework_path.'/image-picker.min.js');
				$document->addStyleSheet($framework_path.'/image-picker.css');
				break;

			case 'masonry':
				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/masonry';
				$document->addScript($framework_path.'/masonry.pkgd.min.js');
				break;

			case 'google-maps':
				$force_language_code  = $mode == 'form'
					? $params->get('api_lang_code_edit', flexicontent_html::getUserCurrentLang())
					: $params->get('api_lang_code', flexicontent_html::getUserCurrentLang());
				$force_language_param = '&language=' . $force_language_code;
				$apikey = trim((string) $params->get('google_maps_js_api_key', $params->get('apikey')));

				// Key is not empty
				if ($apikey)
				{
					// Get head object
					$head_obj = $document->mergeHeadData(array(1=>1));

					// Unset any previous URL that had no KEY
					unset($head_obj->_links['https://maps.google.com/maps/api/js?libraries=geometry,places' . $force_language_param]);
				}

				// Key is empty
				else
				{
					// Unset framework-added Flag, to allow retry with other module or field configuration, that may have configured a KEY
					unset($load_frameworks[$framework]);
				}

				// Add map link 
				$document->addScript('https://maps.google.com/maps/api/js?libraries=geometry,places' . ($apikey ? '&key=' . $apikey : '') . $force_language_param);
				// Add JS library for markers at the same location
				$document->addScript('https://cdnjs.cloudflare.com/ajax/libs/OverlappingMarkerSpiderfier/1.0.3/oms.min.js', array(), array('integrity' => 'sha384-KT28B74TXc0QCOqUUQHuoE0AC0uwd+ssHjV3Wh0BXeNJGxLGormf+6wEzoVJs+/g', 'crossorigin' => 'anonymous'));
				break;

			case 'openstreetmap' :
				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/leaflet';
				$document->addStyleSheet($framework_path.'/leaflet.css');
				$document->addStyleSheet($framework_path.'/MarkerCluster.css');
				$document->addStyleSheet($framework_path.'/MarkerCluster.Default.css');
				$document->addScript($framework_path.'/leaflet.js');
				$document->addScript($framework_path.'/leaflet.markercluster.js');
				break;


			case 'pannellum' :
				$document->addStyleSheet('https://cdn.jsdelivr.net/npm/pannellum@2.5.6/build/pannellum.css', array(), array('integrity' => 'sha384-02yn80EH0cF+s23taAmuhEZ04p3CTbQvV0QZMr2reUxajpfvcLNKlzsPkZwx14mf', 'crossorigin' => 'anonymous'));
				$document->addScript('https://cdn.jsdelivr.net/npm/pannellum@2.5.6/build/pannellum.js', array(), array('integrity' => 'sha384-S5+w/JlcNAOymqXGNrvzn2F++XsaHTJdex6KE5VbKryfFgqJiRUJOgOkUqaiOZTf', 'crossorigin' => 'anonymous'));
				break;

			case 'choices-core':
				$framework_path = \Joomla\CMS\Uri\Uri::root(true) . $lib_path . '/choicesjs';
				$css_path = \Joomla\CMS\Uri\Uri::root(true) . '/components/com_flexicontent/assets/css';
				$version = array('version' => '11.1.0');
				$document->addScript($framework_path . '/choices.min.js', $version);
				$document->addScript($framework_path . '/sortable.min.js', $version);
				$document->addStyleSheet($framework_path . '/choices.min.css', $version);
				$document->addStyleSheet($css_path . '/flexi_choices.css', array('version' => '2.5'));
				\Joomla\CMS\Language\Text::script('FLEXI_NO_RESULTS', false);
				\Joomla\CMS\Language\Text::script('FLEXI_NO_CHOICES', false);
				break;

			case 'select2':
				// Keep the framework name and load setting used by existing layouts.
				flexicontent_html::loadFramework('flexi-lib');
				$mobileDetector = flexicontent_html::getMobileDetector();
				$isMobile = $mobileDetector->isMobile() || $mobileDetector->isTablet();
				if ($isMobile && $app->isClient('site') && $cparams->get('mobile_skip_choices', 0))
				{
					$js .= "window.skip_select2_js = 1;\nFlexiForm.ready(function() { fc_attachSelect2(document.body); });\n";
					break;
				}
				self::loadFramework('choices-core');

				// Keep FLEXIcontent's Choices instance if Joomla's fancy-select loads its copy later.
				$js .= "window.fc_Choices = window.Choices;\n"
					. "window.fc_use_choicesjs = true;\n"
					. "window.skip_select2_js = " . ($isMobile ? 1 : 0) . ";\n"
					. "FlexiForm.ready(function() { fc_attachSelect2(document.body); });\n";
				break;

			case 'inputmask':
				flexicontent_html::loadFramework('form-utils');
				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/inputmask';
				$document->addScript($framework_path.'/inputmask.min.js', array('version' => '5.0.10'));
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/input-masks.js', array('version' => FLEXI_VHASH));
				break;

			case 'prettyCheckable':
				// Native inputs preserve the label, keyboard focus and form state.
				return $_loaded[$framework] = false;

			case 'multibox':
			case 'jmultibox':
				flexicontent_html::loadJQuery(1, 0, 0);

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/jmultibox';

				// Add JS
				$document->addScript($framework_path.'/js/jmultibox.js');
				$document->addScript($framework_path.'/js/jquery.vegas.js');

				// Add CSS
				$document->addStyleSheet($framework_path.'/styles/multibox.css');
				$document->addStyleSheet($framework_path.'/styles/jquery.vegas.css');
				if (substr($_SERVER['HTTP_USER_AGENT'],0,34)=="Mozilla/4.0 (compatible; MSIE 6.0;") {
					$document->addStyleSheet($framework_path.'/styles/multibox-ie6.css');
				}

				// Attach multibox to ... this will be left to the caller so that it will create a multibox object with custom options
				$js .= "";
				break;

			case 'fancybox':
				// An explicitly selected gallery needs jQuery core, independently of the select widget.
				flexicontent_html::loadJQuery(1, 0, 0);  // a jQuery plugin: load jQuery itself (core only, without jQuery UI)

				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/jquery-easing.js');

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/fancybox';

				// Load jQuery mouse wheel as this JS can make use of it
				flexicontent_html::loadFramework('mousewheel');

				// Add fancyBox CSS / JS
				$document->addStyleSheet($framework_path.'/dist/jquery.fancybox.min.css');
				$document->addScript($framework_path.'/dist/jquery.fancybox.min.js');

				// Attach fancybox to all elements having a specific CSS class
				$js .= "
					jQuery(document).ready(function(){
						jQuery('.fancybox').fancybox({
							'openEffect'	: 'elastic',
							'closeEffect'	: 'elastic',
							'openEasing'  : 'easeOutCubic',
							'closeEasing' : 'easeInCubic',
							'idleTime'    : 0
						});
					});
				";
				break;

			case 'galleriffic':
				flexicontent_html::loadJQuery(1, 0, 0);

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/galleriffic';
				$document->addStyleSheet($framework_path.'/css/basic.css');
				$document->addScript($framework_path.'/js/jquery.galleriffic.js');

				break;

			case 'elastislide':
				flexicontent_html::loadJQuery(1, 0, 0);

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/elastislide';
				$document->addStyleSheet($framework_path.'/css/gallery.css');

				$document->addScript($framework_path.'/js/jquery.tmpl.min.js');
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/jquery-easing.js', array('version' => FLEXI_VHASH));

				$document->addScript($framework_path.'/js/jquery.elastislide.js');
				$document->addScript($framework_path.'/js/gallery.js');
				break;

			case 'photoswipe':
				// This bundled version exposes a native API; its jQuery adapter uses removed .live().
				flexicontent_html::loadFramework('form-utils');

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/photoswipe';

				//$document->addStyleSheet($framework_path.'/lib/jquery.mobile/jquery.mobile.css');
				$document->addStyleSheet($framework_path.'/photoswipe.css');

				//$document->addScript($framework_path.'/lib/jquery.mobile/jquery.mobile.js');
				$document->addScript($framework_path.'/lib/simple-inheritance.min.js');
				//$document->addScript($framework_path.'/lib/jquery.animate-enhanced.min.js');
				$document->addScript($framework_path.'/code.photoswipe.min.js');

				$js .= "
					FlexiForm.ready(function() {
						Code.photoSwipe('.photoswipe_fccontainer a');
					});
				";
				break;

			case 'glightbox':
				// GLightbox is a pure vanilla JS lightbox (MIT), no jQuery dependency.
				// It is loaded in both standard and Choices.js (jQuery-free front) modes.
				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/glightbox';
				// With the option 'defer_frontend_assets' the code that uses it must wait for DOMContentLoaded
				self::addDeferrableStyle($framework_path.'/dist/css/glightbox.min.css');
				self::addDeferrableScript($framework_path.'/dist/js/glightbox.min.js', array(
					'version' => (string) filemtime(dirname(__DIR__, 2).'/librairies/glightbox/dist/js/glightbox.min.js'),
				));

				// Attaching the lightbox is left to the caller so that it creates
				// a GLightbox instance with field specific options
				$js .= "";
				break;

			case 'swiper':
				// Swiper is a pure vanilla JS carousel/slider (MIT), no jQuery dependency.
				// It is loaded in both standard and Choices.js (jQuery-free front) modes.
				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/swiper';
				$document->addStyleSheet($framework_path.'/dist/css/swiper-bundle.min.css');
				$document->addScript($framework_path.'/dist/js/swiper-bundle.min.js');

				// Attaching the carousel is left to the caller so that it creates
				// Swiper instances with field specific options
				$js .= "";
				break;

			case 'fcxSlide':
				flexicontent_html::loadJQuery(1, 0, 0);
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/jquery-easing.js');

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/fcxSlide';
				$document->addScript($framework_path.'/class.fcxSlide.js', array('version' => FLEXI_VHASH));
				$document->addStyleSheet($framework_path.'/fcxSlide.css', array('version' => FLEXI_VHASH));
				//$document->addScript($framework_path.'/class.fcxSlide.packed.js', array('version' => FLEXI_VHASH));
				break;

			case 'imagesLoaded':
				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/imagesLoaded';
				$document->addScript($framework_path.'/imagesloaded.pkgd.min.js');
				break;

			case 'zTree':
				flexicontent_html::loadJQuery(1, 0, 0);

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/zTree';
				$document->addStyleSheet($framework_path.'/css/flexi_ztree.css');
				$document->addStyleSheet($framework_path.'/css/zTreeStyle/zTreeStyle.css');
				$document->addScript($framework_path.'/js/jquery.ztree.all-3.5.min.js');
				//$document->addScript($framework_path.'/js/jquery.ztree.core-3.5.js');
				//$document->addScript($framework_path.'/js/jquery.ztree.excheck-3.5.js');
				//$document->addScript($framework_path.'/js/jquery.ztree.exedit-3.5.js');
				break;

			case 'nouislider':

				$framework_path = \Joomla\CMS\Uri\Uri::root(true).$lib_path.'/nouislider';
				$document->addStyleSheet($framework_path.'/nouislider.min.css');
				$document->addScript($framework_path.'/nouislider.min.js');
				break;

			case 'flexi_js_common':

				$site_languages = FLEXIUtilities::getLanguages();
  				$current_lang_code = flexicontent_html::getUserCurrentLang(false);
  				$default_lang_code = flexicontent_html::getSiteDefaultLang();
				$lang_code = isset($site_languages->{$current_lang_code}) ? $current_lang_code : $default_lang_code;
				$sef_lang_code = isset($site_languages->{$lang_code}) ? $site_languages->{$lang_code}->sef : '';

				$needed_vars = array('cid', 'cids', 'cc');
				$FC_URL_VARS = array();

				foreach($needed_vars as $nv)
				{
					!isset($_GET[$nv]) ?: $FC_URL_VARS[$nv] = $_GET[$nv];
				}

				$js .= "
					var fc_sef_lang = '" . $sef_lang_code . "';
					var fc_root_uri = '" . \Joomla\CMS\Uri\Uri::root(true) . "';
					var fc_base_uri = '" . \Joomla\CMS\Uri\Uri::base(true) . "';
					var FC_URL_VARS = " . json_encode($FC_URL_VARS) . ";
				";

				break;

			case 'flexi_tmpl_common':
				if ($load_jquery) flexicontent_html::loadJQuery();

				flexicontent_html::loadFramework('flexi_js_common');
				flexicontent_html::loadFramework('select2');  // make sure select2 is loaded

				// Make sure user cookie is set
				$jcookie = $app->input->cookie;
				$fc_uid = $jcookie->get( 'fc_uid', null);
				$hashedUA =Factory::getApplication()->getIdentity()->id
					? \Joomla\CMS\User\UserHelper::getShortHashedUserAgent()
					: 'p';

				if ($fc_uid != $hashedUA)
				{
					$jcookie->set( 'fc_uid', $hashedUA, 0);
				}

				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/tmpl-common.js', array('version' => FLEXI_VHASH));
				if ($load_jquery) $document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/jquery-easing.js', array('version' => FLEXI_VHASH));
				\Joomla\CMS\Language\Text::script("FLEXI_APPLYING_FILTERING", true);
				\Joomla\CMS\Language\Text::script("FLEXI_TYPE_TO_LIST", true);
				\Joomla\CMS\Language\Text::script("FLEXI_TYPE_TO_FILTER", true);
				\Joomla\CMS\Language\Text::script("FLEXI_UPDATING_CONTENTS", true);

				break;

			case 'flexi-lib':
				flexicontent_html::loadFramework('form-utils');
				if (version_compare(JVERSION, '5.0', '>='))
				{
					$document->getWebAssetManager()->useScript('joomla.dialog-autocreate')->useScript('messages');
				}
				if ($load_jquery) flexicontent_html::loadJQuery();

				flexicontent_html::loadFramework('flexi_js_common');

				// For J3.7.0+ , load polyfills for older IE browsers: < IE11
				if (FLEXI_J37GE)
				{
					\Joomla\CMS\HTML\HTMLHelper::_('behavior.polyfill', array('event', 'classlist', 'map'), 'lte IE 11');
				}

				$js .= "";

				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/flexi-lib.js', array('version' => FLEXI_VHASH));
				\Joomla\CMS\Language\Text::script("FLEXI_NOT_AN_IMAGE_FILE", true);
				\Joomla\CMS\Language\Text::script("FLEXI_IMAGE", true);
				\Joomla\CMS\Language\Text::script('FLEXI_LOADING_IMAGES',true);
				\Joomla\CMS\Language\Text::script('FLEXI_THUMBNAILS',true);
				\Joomla\CMS\Language\Text::script("FLEXI_NO_ITEMS_SELECTED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_ARE_YOU_SURE", true);
				\Joomla\CMS\Language\Text::script("FLEXI_APPLYING_FILTERING");

				/**
				 * MANAGE FILTERING MESSAGE DISPLAY 
				 */

				// Content Box
				$content_color    = $cparams->get('page_reloading_content_color', 'rgba(0, 0, 0, 1)');
				$content_bg_color = $cparams->get('page_reloading_content_bg_color', 'rgba(255, 255, 255, 1)');

				// Logo ... in Content Box
				$logo_imgsrc   = $cparams->get('page_reloading_logo_imgsrc', '');
				$logo_imgsrc   = $logo_imgsrc ? \Joomla\CMS\Uri\Uri::root() . $logo_imgsrc : '';
				$logo_opacity  = $cparams->get('page_reloading_logo_opacity', 100);
				$logo_opacity  = number_format(($logo_opacity / 100.0), 2, '.', '');

				// Text Message ... in Content Box
				$mssg_display  = $cparams->get('page_reloading_mssg_display', 1);
				$mssg_text     = $cparams->get('page_reloading_mssg_text', 'FLEXI_APPLYING_FILTERING');

				// Progress Bar ... in Content Box
				$pbar_display  = $cparams->get('page_reloading_pbar_display', 1);
				$pbar_color    = $cparams->get('page_reloading_pbar_color', 'rgba(0, 153, 255, 1)');

				// Overlay Box
				$overlay_bg_color = $cparams->get('page_reloading_overlay_bg_color', 'rgba(0, 0, 0, 0.3)');

				// Get other CSS

				// Create CSS style as an array, we will implode it using '; '
				$styles = (object) array(
					'content_box'  => 'background-color: ' . $content_bg_color . '; color: ' . $content_color . ';' ,
					'logo_box'     => 'opacity: ' . $logo_opacity . ';',
					'mssg_box'     => '',
					'progress_bar' => 'background-color: ' . $pbar_color . ';' ,
					'overlay_box'  => 'background-color: ' . $overlay_bg_color . ';',
				);

				if ( $cparams->get('page_reloading_enable', 1) ) :
					// Preserve configured progress styling on native forms.
					$js .= '
						FlexiForm.ready(function() {
							if (!document.getElementById("fc_filter_form_blocker")) document.body.insertAdjacentHTML("afterbegin", \'\\
								<div id="fc_filter_form_blocker" style="display: none;">\\
									<div class="fc_blocker_overlay" style="' . $styles->overlay_box . '"></div>\\
									<div class="fc_blocker_content" style="' . $styles->content_box . '">\\
										' . ($logo_imgsrc  ? '<div class="fc_blocker_logo" style="' . $styles->logo_box . '" ><img src="' . $logo_imgsrc . '" alt="' . $mssg_text . '"></div>' : '') . '\\
										' . ($mssg_display ? '<div class="fc_blocker_mssg" style="' . $styles->mssg_box . '" >' . \Joomla\CMS\Language\Text::_($mssg_text, true) . '</div>' : '') . '\\
										' . ($pbar_display ? '<div class="fc_blocker_bar"><div style="' . $styles->progress_bar . '"></div></div>' : '') . '\\
									</div>\\
								</div>\\
							\');
						});
					';
				endif;
				break;

			// Used only by content / configuration forms, that have form elements needing this
			case 'form-utils':
				\Joomla\CMS\Language\Text::script('FLEXI_FORM_IS_BEING_SUBMITTED', true);
				\Joomla\CMS\Language\Text::script('FLEXI_AJAX_SAVE_UNCONFIRMED', true);
				\Joomla\CMS\Language\Text::script('FLEXI_LOADING', true);
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/form-utils.js', array('version' => FLEXI_VHASH));
				break;

			case 'sortable':
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/librairies/choicesjs/sortable.min.js', array('version' => FLEXI_VHASH));
				break;

			case 'field-repeater':
				flexicontent_html::loadFramework('flexi-lib');
				flexicontent_html::loadFramework('sortable');
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/field-repeater.js', array('version' => FLEXI_VHASH));
				break;

			case 'indexed-field':
				flexicontent_html::loadFramework('field-repeater');
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/indexed-field.js', array('version' => FLEXI_VHASH));
				break;

			case 'native-field-controls':
				flexicontent_html::loadFramework('form-utils');
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/native-field-controls.js', array('version' => FLEXI_VHASH));
				break;

			case 'media-field-controls':
				flexicontent_html::loadFramework('form-utils');
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/media-field-controls.js', array('version' => FLEXI_VHASH));
				break;

			case 'media-metadata':
				flexicontent_html::loadFramework('form-utils');
				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/media-metadata.js', array('version' => FLEXI_VHASH));
				break;

			case 'flexi-lib-form':
				flexicontent_html::loadFramework('form-utils');
				flexicontent_html::loadFramework('sortable');
				if ($load_jquery) flexicontent_html::loadJQuery();

				$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/flexi-lib-form.js', array('version' => FLEXI_VHASH));
				\Joomla\CMS\Language\Text::script("FLEXI_EDIT", true);
				\Joomla\CMS\Language\Text::script("FLEXI_ADD", true);
				\Joomla\CMS\Language\Text::script("FLEXI_NA", true);
				\Joomla\CMS\Language\Text::script("FLEXI_PUBLISHED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_UNPUBLISHED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_EXPIRED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_ARCHIVED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_TRASHED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_REMOVE", true);
				\Joomla\CMS\Language\Text::script("FLEXI_ORDER", true);
				\Joomla\CMS\Language\Text::script("FLEXI_INDEXED_FIELD_UNUSED_COL_DISABLED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_INDEXED_FIELD_VALGRP_COL_DISABLED", true);
				\Joomla\CMS\Language\Text::script("FLEXI_INDEXED_FIELD_STATE_COL_DISABLED", true);
				\Joomla\CMS\Language\Text::script('FLEXI_REQUIRED',true);
				\Joomla\CMS\Language\Text::script('FLEXI_INVALID',true);
				\Joomla\CMS\Language\Text::script('FLEXI_INPUTMASK_INCOMPLETE', true);
				\Joomla\CMS\Language\Text::script('FLEXI_VALIDATION_EMAIL_FORMAT', true);
				\Joomla\CMS\Language\Text::script('JLIB_FORM_FIELD_INVALID',true);
				\Joomla\CMS\Language\Text::script('FLEXI_AUTO',true);
				\Joomla\CMS\Language\Text::script('FLEXI_FIELD_SELECT_AT_LEAST_PROMPT',true);
				\Joomla\CMS\Language\Text::script('FLEXI_FIELD_SELECT_UP_TO_PROMPT',true);
				\Joomla\CMS\Language\Text::script('FLEXI_FIELD_SELECT_EXACTLY_PROMPT',true);
				break;

			case 'icons':
				// Icon font is a frontend concern only: the administrator template (Atum) always loads Font Awesome
				if (!$app->isClient('site')) break;

				$wa   = $document->getWebAssetManager();
				$mode = (int) $cparams->get('loadfw_icons', 1);

				// SVG-only mode: no icon font, only the small sprite helper CSS
				if ($mode === 3)
				{
					$wa->registerAndUseStyle('com_flexicontent.icons', 'components/com_flexicontent/assets/images/fc-icons.css', array('version' => FLEXI_VHASH));
					break;
				}

				// Avoid a duplicate <link> when the template already loads Joomla's Font Awesome compatibility build
				$already_loaded = false;

				if ($wa->assetExists('style', 'fontawesome') && $wa->isAssetActive('style', 'fontawesome'))
				{
					$already_loaded = str_contains((string) $wa->getAsset('style', 'fontawesome')->getUri(), 'joomla-fontawesome');
				}

				if (!$already_loaded)
				{
					$wa->registerAndUseStyle('com_flexicontent.icons', 'system/joomla-fontawesome.min.css');
				}
				break;

			default:
				Factory::getApplication()->enqueueMessage(__FUNCTION__.' Cannot load unknown Framework: '.$framework, 'error');
				break;
		}

		// Add custom JS & CSS code
		if ($js)  $document->addScriptDeclaration($js);
		if ($css) $document->addStyleDeclaration($css);
		return $_loaded[$framework];
	}


	/**
	 * Escape an HTML string so that it can be used directly by JS source code
	 *
	 * @param 	string 		$text
	 * @param 	int 		$nb
	 * @return 	string
	 * @since 1.5
	 */
	static function encodeHTML($string, $no_quote='s')
	{
		$string = trim(json_encode($string, FLEXI_PHP_54GE ? JSON_UNESCAPED_UNICODE : 0), '"');
		if ($no_quote === 1)
		{
		}
		else if ($no_quote === 2)
		{
			$string = str_replace("\\'", "\\\\\\'", addslashes($string));
		}
		else if ($no_quote === 'd')
		{
			$string = str_replace('\\"', '"', $string);
			$string = str_replace("'", "\\'", $string);
		}

		return $string;
	}

	// DEPRECATED, instead use: encodeHTML()
	static function escapeJsText($string, $no_quote='s')
	{
		return flexicontent_html::encodeHTML($string, $no_quote);
	}


	/**
	 * Trims whitespace from an array of strings
	 *
	 * @param 	string array			$arr_str
	 * @return 	string array
	 * @since 1.5
	 */
	static function arrayTrim($arr_str) {
		if(!is_array($arr_str)) return false;
		foreach($arr_str as $k=>$a) {
			$arr_str[$k] = trim($a);
		}
		return $arr_str;
	}


	// Server-Side validation. The optional $maxbytes is the size of a database column: it counts bytes, $maxlength counts characters
	static function dataFilter( $v, $maxlength=0, $validation='string', $check_callable=0, $maxbytes=0 )
	{
		// validation: Strip HTML and cut the text
		if ($validation=='-1') return flexicontent_html::striptagsandcut( $v, $maxlength );

		// The limit is a number of characters, as in the 'maxlength' of the form. A cut inside a character is refused by the database
		$v = $maxlength ? mb_substr((string) $v, 0, $maxlength, 'UTF-8') : $v;

		// validation: via function call
		if ($check_callable)
		{
			if (strpos($validation, '::') !== false && is_callable(explode('::', $validation)))
			{
				return call_user_func(explode('::', $validation), $v);   // A callback class method
			}
			elseif (function_exists($validation))
			{
				return $validation($v);
			}
		}

		// Map integer validation code to custom validation types
		$_map = array('1'=>'safehtml_decode_first', '2'=>'joomla_text_filters', '3'=>'safehtml_allow_encoded');
		$validation = isset($_map[$validation])  ?  $_map[$validation]  :  $validation;

		// Create a safe-HTML or a no-HTML filter
		if ($validation=='safehtml_decode_first' || $validation=='safehtml_allow_encoded')
		{
			$safeHtmlFilter = \Joomla\CMS\Filter\InputFilter::getInstance([], [], 1, 1);
		}
		else if ($validation!='joomla_ug_text_filters')
		{
			$noHtmlFilter = \Joomla\CMS\Filter\InputFilter::getInstance();
		}

		// Do the filtering
		$validation = strtoupper($validation);
		switch ($validation)
		{
			case 'SAFEHTML_DECODE_FIRST':
				// Allow safe HTML ... but also decode HTML special characters before filtering
				// Decoding allows removal of e.g. &lt;badtag&gt; ... &lt;/badtag&gt;
				$v = $safeHtmlFilter->clean($v, 'string');
				break;

			case 'SAFEHTML_ALLOW_ENCODED':
				// Allow safe HTML ... and allow ANY HTML if encoded, e.g. allows &lt;i&gt; ... &lt;/i&gt;
				$v = $safeHtmlFilter->clean($v, 'html');
				break;

			case 'JOOMLA_TEXT_FILTERS':
				// Filter according to user group Text Filters
				$v = \Joomla\CMS\Component\ComponentHelper::filterText($v);
				break;

			case 'ACCESSLEVEL':
				// Filter using known access levels
				if ( ((int) $v) != $v )
				{
					$v = 1;  // Public
					break;
				}
				$v = (int) $v;

				$options = \Joomla\CMS\HTML\HTMLHelper::_('access.assetgroups');
				$found = false;
				foreach ($options as $o)
				{
					if ($o->value== $v)
					{
						$found = true;
						break;
					}
				}
				if (!$found) $v = 1;
				break;

			case 'URL':
				// This cleans some of the more dangerous characters but leaves special characters that are valid.
				$v = trim($noHtmlFilter->clean($v, 'HTML'));

				// <>" are never valid in a uri see http://www.ietf.org/rfc/rfc1738.txt.
				$v = str_replace(array('<', '>', '"'), '', $v);

				// Convert to Punycode string
				$v = \Joomla\CMS\String\PunycodeHelper::urlToPunycode( $v );
				break;

			case 'EMAIL':
				// Use the Joomla mail helper to validate emails
				if ( !\Joomla\CMS\Mail\MailHelper::isEmailAddress($v) ) $v = '';
				break;

			default:
				// Filter using \Joomla\CMS\Filter\InputFilter
				$v = $noHtmlFilter->clean($v, $validation);
				break;
		}

		$v = trim($v);

		// Never cut inside a character. Not mb_strcut(): Joomla has no replacement for it on servers without mbstring
		if ($maxbytes && strlen($v) > $maxbytes)
		{
			while ($maxbytes > 0 && (ord($v[$maxbytes]) & 0xC0) === 0x80) $maxbytes--;
			$v = substr($v, 0, $maxbytes);
		}

		return $v;
	}


	/**
	 * Strip html tags and cut after x characters, optionally adding a toggler button to show the trimmed text
	 *
	 * @param 	string 		$text
	 * @param 	int 		$nb
	 * @return 	string
	 * @since 1.5
	 */
	static function striptagsandcut($text, $chars=null, &$uncut_length=0, $options = null)
	{
		$options = $options ?: array(
			'cut_at_word' => false,
			'more_box_id' => '',
			'more_toggler' => 0,
			'more_icon' => 'icon-paragraph-center',
			'more_txt' => '...',
			'modal_title'=>'...',
			'keep_jplugins_code' => false
		);

		// Convert html entities to characters so that they will not be removed ... by strip_tags
		$cleantext = html_entity_decode ($text ?? '', ENT_NOQUOTES, 'UTF-8');

		// Add whitespaces at start/end of tags so that words will not be joined,
		//$cleantext = preg_replace('/(<\/[^>]+>((?!\P{L})|(?=[0-9])))|(<[^>\/][^>]*>)/u', ' $1', $cleantext);
		//$cleantext = preg_replace('/(<\/[^>]+>(?![\:|\.|,|:|"|\']))|(<[^>\/][^>]*>)/u', ' $1', $cleantext);

		// Add whitespaces at start/end of BLOCK AND LINE BREAKING TAGS so that words will not be joined,
		$cleantext = preg_replace('/(<|<\/)('.
			'address|article|aside|blockquote|br|canvas|dd|div|dl|dt|'.
			'fieldset|figcaption|figure|footer|form|h1|h2|h3|h4|h5|h6|header|hgroup|hr|li|'.
			'main|nav|noscript|ol|output|p|pre|section|table|tfoot|ul|video'.
			')\b/i',
		' $1$2', $cleantext);

		// Strip javascript
		$cleantext = preg_replace('#<script(.*?)>(.*?)</script>#is', '', $cleantext);

		// Strip html tags
		$cleantext = strip_tags($cleantext);

		// Strip SCRIPT tags already done above
		//$cleantext = preg_replace( '#<script\b[^>]*>(.*?)<\/script>#is', '', $cleantext );

		// Clean Joomla Plugin code
		if ( empty($options['keep_jplugins_code']) )
		{
			$patterns = array();
			$patterns[] = '#\[(.*?)\]#';
			$patterns[] = '#{(.*?)}#';
			$patterns[] = '#&(.*?);#';

			foreach ($patterns as $pattern)
			{
				$cleantext = preg_replace( $pattern, '', $cleantext );
			}
		}

		// Replace multiple spaces, tabs, newlines, etc with a SINGLE whitespace so that text length will be calculated correctly
		$cleantext = preg_replace('/[\p{Z}\s]{2,}/u', ' ', $cleantext);  // Unicode safe whitespace replacing

		// Calculate length according to UTF-8 encoding
		$uncut_length = StringHelper::strlen($cleantext);

		// Cut off the text if required
		if ($chars && $uncut_length > $chars)
		{
			// If not cutting at middle of word, then find closest whitespace, that is previous to the word
			if (!$options['cut_at_word'])
			{
				$chars = StringHelper::strrpos(StringHelper::substr($cleantext, 0, $chars), ' ');
	    }

	    // Cut the text
			$text1 = StringHelper::substr($cleantext, 0, $chars);

			// Add a toggle of the full text
			switch ($options['more_toggler'])
			{
			case 2:
				$box_js = !empty($options['more_box_id'])
					? ' var box = document.getElementById(\'' . $options['more_box_id'] . '\'); '
					: ' var box = this.parentElement.previousElementSibling; ';
				$text2 = (empty($options['more_box_id']) ? '
					<div style="display:none;">
						'. $text . '
					</div>' : '') . '
					<span class="readmore">
						<button type="button" style="cursor: pointer;" class="btn btn-mini" onclick="' . $box_js . ' fc_file_props_handle = fc_showAsDialog(box, 800, 600, null, { title: \'' . \Joomla\CMS\Language\Text::_($options['modal_title']) . '\'}); return false;">
							<span class="'.$options['more_icon'].'"></span>
							'.\Joomla\CMS\Language\Text::_($options['more_txt']).'
						</button>
					</span>';
				break;
			case 1:
				$text2 = '
					<button type="button" style="cursor: pointer;" class="btn btn-mini" onclick="var box = this.nextElementSibling; box.style.display = box.style.display == \'none\' ? \'block\' : \'none\'; return false;">
						<span class="'.$options['more_icon'].'"></span>
						'.\Joomla\CMS\Language\Text::_($options['more_txt']).'
					</button>
					<span class="fc_cutted_text" style="display: none;">
						' . htmlspecialchars(StringHelper::substr($cleantext, $chars), ENT_COMPAT, 'UTF-8') . '
					</span>';
				break;
			default:
				$text2 = ' ' . \Joomla\CMS\Language\Text::_($options['more_txt']);
				break;
			}
		}
		else
		{
			$text1 = $cleantext;
			$text2 = '';
		}

		// Reencode HTML special characters, (but do not encode UTF8 characters)
		// and RETURN cutted text, optionally adding a show all text button
		return htmlspecialchars($text1, ENT_COMPAT, 'UTF-8') . $text2;
	}


	/**
	 * Make image tag from field or extract image from introtext
	 *
	 * @param 	array 		$row
	 * @return 	string
	 * @since 1.5
	 */
	static function extractimagesrc( $row )
	{

		$regex = '#<\s*img [^\>]*src\s*=\s*(["\'])(.*?)\1#im';

		if (isset($row->fields['text']->display)) preg_match ($regex, $row->fields['text']->display, $matches);
		if (empty($matches)) preg_match ($regex, $row->introtext, $matches);
		if (empty($matches)) preg_match ($regex, $row->fulltext, $matches);

		$image = !empty($matches) ? $matches[2] : '';

		// Case of local file, check that file exists and that it is a public image: the path was written by the author
		// and the callers build a (signed) thumbnail URL for it, see flexicontent_images::phpThumbPublicImage()
		if (!preg_match("#^(?:https?|ftp)://#i", $image))
		{
			$image = flexicontent_images::phpThumbPublicImage($image) && file_exists( JPATH_SITE . DS . $image ) ? $image : '';
		}

		// Case of URL, its path must not lead into a protected folder of this site either
		elseif (!flexicontent_images::phpThumbPublicImage($image, true))
		{
			$image = '';
		}

		return $image;
	}


	/**
	 * Logic to change the state of an item
	 *
	 * @access public
	 * @return void
	 * @since 1.0
	 */
	static function setitemstate($controller_obj, $type = 'html', $record_name = 'item')
	{
		$app =Factory::getApplication();
		$jinput = $app->input;

		// Check for request forgeries
		if (!\Joomla\CMS\Session\Session::checkToken('request'))
		{
			$type === 'json'
				? jexit(json_encode(array('error' => \Joomla\CMS\Language\Text::_('JINVALID_TOKEN'), 'html' => '---', 'title' => \Joomla\CMS\Language\Text::_('Aborted'))))
				: jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));
		}

		$id = $jinput->get('id', 0, 'int');
		$jinput->set('cid', $id);

		$model  = $controller_obj->getModel($record_name);
		$record = $model->getItem($id);
		$user   =Factory::getApplication()->getIdentity();
		$state  = $jinput->get('state', 0, 'int');
		$perms  = FlexicontentHelperPerm::getPerm();

		$archive_unsupported = !isset($model->supported_conditions[2]);
		$trash_unsupported   = !isset($model->supported_conditions[-2]);

		// Determine priveleges of the current user on the given item
		/*if (!in_array($record_name, array('item', 'category', 'tag', 'review', 'type', 'field', 'file')))
		{
			die('flexicontent_html::' . __FUNCTION__ . '() , unknown type: ' . $record_name);
		}*/

		// Check if locked, (we catch case that property checked_out does not exist using empty()
		$canCheckin = empty($record->checked_out) || $record->checked_out == $user->id || $user->authorise('core.admin', 'com_checkin');

		// Determine privileges of the current user on the given item
		$has_config     = $perms->CanConfig;
		$has_edit_state = $model->canEditState($record);
		$has_trash      = $has_edit_state;
		$has_archive    = $record_name === 'item'
			? $has_edit_state && $perms->CanArchives
			: $has_edit_state;

		// Clear access if record is locked
		$has_edit_state = $canCheckin && $has_edit_state;
		$has_trash      = $canCheckin && $has_trash;
		$has_archive    = $canCheckin && $has_archive;

		// Clear access if state is not supported
		$has_trash   = $has_trash && empty($trash_unsupported);
		$has_archive = $has_archive && empty($archive_unsupported);

		// Has access to specific state, and doing the specific state change
		$has_n_doing_edit_state = $has_edit_state && (
			in_array($state, array(0,1,-5)) || ($has_config && in_array($state, array(-3,-4)))
		);
		$has_n_doing_delete     = $has_trash && $state === -2;
		$has_n_doing_archive    = $has_archive && $state === 2;

		// Check if user can change of the item to the requested state
		if (!$has_n_doing_edit_state && !$has_n_doing_delete && !$has_n_doing_archive)
		{
			$message = \Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR');
			if ($type === 'json')
			{
				$app->enqueueMessage($message, 'warning');
				jexit(json_encode(array('error' => self::get_system_messages_html())));
			}
			jexit($message);
		}

		// Set new item state (model will also handle cache cleaning)
		if (!$model->setitemstate($id, $state))
		{
			$msg = \Joomla\CMS\Language\Text::_('FLEXI_ERROR_SETTING_THE_ITEM_STATE') . ' : ' . $model->getError();

			if ($type === 'json')
			{
				$app->enqueueMessage($msg, 'warning');
				$data = array('error'=>flexicontent_html::get_system_messages_html(), 'html'=>'---', 'title'=>\Joomla\CMS\Language\Text::_('Aborted'));
				jexit(json_encode($data));
			}
			else
			{
				jexit($msg);
			}
		}

		// Output new state icon and terminate
		$tmpparams = new \Joomla\Registry\Registry();
		$tmpparams->set('stateicon_popup', 'basic');
		$stateicon = flexicontent_html::stateicon($state, $tmpparams, $type);

		jexit($stateicon);
	}


	/**
	 * Creates a font icon or image icon for the button according to configuration object
	 *
	 * @param  object  $params   Configuration parameters, typically of component plus some override
	 * @param  array   $config   Configuration for creating the icon
	 * @param  string  $icon     The icon HTML
	 *
	 * @since  3.3.0
	 */
	static function createFcBtnIcon($params, $config, & $icon)
	{
		$show_icons = (int) $params->get('show_icons', 2);
		$use_font   = (int) $params->get('use_font_icons', 1);

		if ($show_icons && $use_font)
		{
			if (self::$icon_classes === null)
			{
				self::load_class_config();
			}

			$icon_class = !empty(self::$icon_classes[$config->iconname])
				? self::$icon_classes[$config->iconname]
				: $config->icondefault;

			if ($show_icons === 2)
			{
				$icon_class .= ' fcIconPadRight';
			}

			$icon = '<i class="' . $icon_class . '"></i>';
		}

		elseif ($show_icons)
		{
			$iconpath = !empty($config->iconpath)
				? $config->iconpath . '/' . $config->iconimage
				: FLEXI_ICONPATH . $config->iconimage;
			$icon = \Joomla\CMS\HTML\HTMLHelper::image($iconpath, \Joomla\CMS\Language\Text::_($config->icontitle), $attribs = '');
		}
	}


	/**
	 * Creates the rss feed button
	 *
	 * @param string $print_link
	 * @param array $params
	 * @since 1.0
	 */
	static function feedbutton($view, &$params, $slug = null, $itemslug = null, $reserved=null, $item = null)
	{
		if ( !$params->get('show_feed_icon', 1) ||Factory::getApplication()->input->getInt('print', 0) ) return;

		$uri    = \Joomla\CMS\Uri\Uri::getInstance();
		$base  	= $uri->toString( array('scheme', 'host', 'port'));

		//TODO: clean this static stuff (Probs when determining the url directly with subdomains)
		if ($view == 'category')
		{
			$non_sef_link = null;
			flexicontent_html::createCatLink($slug, $non_sef_link);
			$link = $base . \Joomla\CMS\Router\Route::_($non_sef_link . '&format=feed&type=rss');
			//$link = $base.\Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&cid='.$slug.'&format=feed&type=rss', false );
		}
		elseif ($view == FLEXI_ITEMVIEW)
		{
			$link = $base . \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($itemslug, $slug, 0, $item).'&format=feed&type=rss');
			//$link = $base.\Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&cid='.$slug.'&id='.$itemslug.'&format=feed&type=rss', false );
		}
		elseif ($view == 'tags')
		{
			$link = $base . \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getTagRoute($itemslug) . '&format=feed&type=rss');
			//$link = $base.\Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&id='.$slug.'&format=feed&type=rss', false );
		}
		else
		{
			$link = $base . \Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&format=feed&type=rss', false );
		}

		// Workaround for bug due 3rd party plugin calling methods that force \Joomla\CMS\Document\Document format to be HTML
		if (strpos($link, 'format=feed') === false)
		{
			$link = $link . (strpos($link, '?') !== false ? '&' : '?') . 'format=feed';
		}

		$status = 'status=no,toolbar=no,scrollbars=yes,titlebar=no,menubar=no,resizable=yes,left=50,width=\'+(screen.width-100)+\',top=20,height=\'+(screen.height-160)+\',directories=no,location=no';
		$onclick = ' window.open(this.href,\'win2\',\''.$status.'\'); return false; ';

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'feed',
			'icondefault' => 'icon-feed',
			'iconimage' => 'livemarks.png',
			'icontitle' => 'FLEXI_FEED',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = '';
		self::createFcBtnIcon($params, $config, $image);

		$overlib = \Joomla\CMS\Language\Text::_( 'FLEXI_FEED_TIP' );
		$text = \Joomla\CMS\Language\Text::_( 'FLEXI_FEED' );

		$button_classes = 'fc_feedbutton';
		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		// $link as set above
		$output	= ' <a href="'.$link.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" title="'.$tooltip_title.'"' . (!defined('FLEXI_NO_SITE_ASSETS') ? ' onclick="' . $onclick . '"' : '') . ' >'.$image.$caption.'</a>';
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		return $output;
	}


	/**
	 * Creates the delete button
	 *
	 * @param array $params
	 * @since 1.0
	 */
	static function deletebutton($item, &$params)
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return '';

		if ( !$params->get('show_deletebutton', 0) ||Factory::getApplication()->input->getInt('print', 0) ) return;

		$user	=Factory::getApplication()->getIdentity();

		// Determine if current user can delete the given item
		$asset = 'com_content.article.' . $item->id;
		$has_delete = FlexicontentHelperPerm::itemActionsPossible(['core.delete', 'core.delete.own'], $user)
			&& ($user->authorise('core.delete', $asset) || ($item->created_by == $user->get('id') && $user->authorise('core.delete.own', $asset)));

		// Create the delete button only if user can delete the give item
		if (!$has_delete)
		{
			return;
		}

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'delete',
			'icondefault' => 'icon-delete',
			'iconimage' => 'delete.png',
			'iconpath' => 'components/com_flexicontent/assets/images',  // Use icon from flexicontent assets folder
			'icontitle' => 'FLEXI_DELETE',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = '';
		self::createFcBtnIcon($params, $config, $image);

		$overlib 	= \Joomla\CMS\Language\Text::_( 'FLEXI_DELETE_TIP' );
		$text 		= \Joomla\CMS\Language\Text::_( 'FLEXI_DELETE' );

		$button_classes = 'fc_deletebutton';
		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		//$Itemid =Factory::getApplication()->input->get('Itemid', 0, 'int');  // Maintain menu item ? e.g. current category view,
		$Itemid = 0;
		$item_url = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, $Itemid, $item));
		$link = $item_url . (strpos($item_url, '?') !== false ? '&' : '?') . 'task=remove' . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1';

		$view =Factory::getApplication()->input->getCmd('view', '');
		$link .= '&isitemview=' . ($view == 'item' ? '1' : '0');

		$targetLink = "_self";
		self::loadFramework('flexi-lib');
		$confirm_text = \Joomla\CMS\Language\Text::_('FLEXI_ARE_YOU_SURE_PERMANENT_DELETE', true);

		$output	= ' <a href="'.$link.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" onclick="return FlexiForm.confirmLink(this, \''.$confirm_text.'\', event)" target="'.$targetLink.'" title="'.$tooltip_title.'">'.$image.$caption.'</a>';
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		return $output;
	}


	/** Keep frontend download and button permissions in sync, including category overrides. */
	public static function canExportCsv($categoryId)
	{
		$asset = (int) $categoryId > 0 ? 'com_content.category.' . (int) $categoryId : 'com_flexicontent';

		return Factory::getApplication()->getIdentity()->authorise('core.export', $asset);
	}

	/**
	 * Creates the CSV export button
	 *
	 * @param array $params
	 * @since 1.0
	 */
	static function csvbutton($view, &$params, $slug = null, $itemslug = null, $reserved=null, $item = null)
	{
		if ( !$params->get('show_csvbutton', 0) ||Factory::getApplication()->input->getInt('print', 0) ) return;

		if (!self::canExportCsv($slug))
		{
			return;
		}

		$uri    = \Joomla\CMS\Uri\Uri::getInstance();
		$base  	= $uri->toString( array('scheme', 'host', 'port'));

		$has_export_all_btn = false;

		$memory_limit = ini_get('memory_limit');
		if (preg_match('/^(\d+)(.)$/', $memory_limit, $matches))
		{
			switch($matches[2])
			{
				case 'G': $memory_limit = $matches[1] * 1024 * 1024 *1024; break;
				case 'M': $memory_limit = $matches[1] * 1024 * 1024; break;
				case 'K': $memory_limit = $matches[1] * 1024; break;
				default:  $memory_limit = $memory_limit; break;
			}
		}
		$export_limit = ($memory_limit - (15 * 1024 * 1024)) / (1024 * 50);
		$export_limit = (int) $memory_limit === -1 ? 20000 : max(1, min(20000, (int) $export_limit));


		//TODO: clean this static stuff (Probs when determining the url directly with subdomains)
		if ($view == 'category')
		{
			$has_export_all_btn = true;

			$filters = flexicontent_html::getCatViewFilterVars();
			$input = Factory::getApplication()->input;
			$start = $input->getInt('limitstart', $input->getInt('start'));
			$limit = $input->getInt('limit');

			$non_sef_link = null;
			flexicontent_html::createCatLink($slug, $non_sef_link);

			// Route the category before adding the query. SEF routing can decode
			// reserved characters inside filter values into URL delimiters.
			$route = $base . \Joomla\CMS\Router\Route::_($non_sef_link . '&format=csv', false);
			$separator = strpos($route, '?') === false ? '?' : '&';
			$query = ltrim($filters, '&');
			$page = $query . ($start ? '&start=' . $start : '') . ($limit > 0 ? '&limit=' . $limit : '');
			$link = htmlspecialchars($route . ($page !== '' ? $separator . ltrim($page, '&') : ''), ENT_QUOTES, 'UTF-8');
			$all = ltrim($query . '&start=0&limit=' . (int) $export_limit, '&');
			$link_all_pages = htmlspecialchars($route . $separator . $all, ENT_QUOTES, 'UTF-8');

			//$link = $base.\Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&cid='.$slug.'&format=csv', false );
		} elseif ($view == FLEXI_ITEMVIEW) {
			$link = $base . \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($itemslug, $slug, 0, $item).'&format=csv');
			//$link = $base.\Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&cid='.$slug.'&id='.$itemslug.'&format=csv', false );
		} elseif ($view == 'tags') {
			$link = $base . \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getTagRoute($itemslug).'&format=csv');
			//$link = $base.\Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&id='.$slug.'&format=csv', false );
		} else {
			$link = $base . \Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&format=csv', false );
		}

		$status = 'status=no,toolbar=no,scrollbars=yes,titlebar=no,menubar=no,resizable=yes,left=50,width=\'+(screen.width-100)+\',top=20,height=\'+(screen.height-160)+\',directories=no,location=no';
		$onclick = ' window.open(this.href,\'win2\',\''.$status.'\'); return false; ';

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'csv',
			'icondefault' => 'icon-download',
			'iconimage' => 'csv.png',
			'icontitle' => 'FLEXI_CSV_EXPORT',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = '';
		self::createFcBtnIcon($params, $config, $image);

		$overlib = \Joomla\CMS\Language\Text::_( 'FLEXI_CSV_TIP_THIS_PAGE' );
		$text = \Joomla\CMS\Language\Text::_( 'FLEXI_CSV' );

		$button_classes = 'fc_csvbutton';
		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		// Export current page
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP')
			. ' <a href="'.$link.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" title="'.$tooltip_title.'"' . (!defined('FLEXI_NO_SITE_ASSETS') ? ' onclick="' . $onclick . '"' : '') . ' >'
				. $image . ($has_export_all_btn? '<span class="icon-file"></span> ' : '')
				. $caption // . ($has_export_all_btn? ' (Current page)' : '')
				. '</a>'
			. \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		// Export all pages
		if (!empty($link_all_pages))
		{
			$overlib = \Joomla\CMS\Language\Text::_( 'FLEXI_CSV_TIP' ) . ($has_export_all_btn ? '<br>' . \Joomla\CMS\Language\Text::sprintf( 'FLEXI_CSV_TIP_EXPORT_LIMIT',  $export_limit) : '');
			$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

			$output .= \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP')
				. ' <a href="'.$link_all_pages.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" title="'.$tooltip_title.'"' . (!defined('FLEXI_NO_SITE_ASSETS') ? ' onclick="' . $onclick . '"' : '') . ' >'
					. $image . ($has_export_all_btn? '<span class="icon-book"></span> ' : '')
					. $caption // . ($has_export_all_btn? ' (All pages)' : '')
					. '</a>'
				. \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');
		}

		return $output;
	}


	/**
	 * Creates the print button
	 *
	 * @param string $print_link
	 * @param array $params
	 * @since 1.0
	 */
	static function printbutton($print_link, &$params)
	{
		if ( !$params->get('show_print_icon') ||Factory::getApplication()->input->getInt('print', 0) ) return;

		$status = 'status=no,toolbar=no,scrollbars=yes,titlebar=no,menubar=no,resizable=yes,left=50,width=\'+(screen.width-100)+\',top=20,height=\'+(screen.height-160)+\',directories=no,location=no';
		$onclick = ' window.open(this.href,\'win2\',\''.$status.'\'); return false; ';
		$link = \Joomla\CMS\Router\Route::_($print_link);

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'print',
			'icondefault' => 'icon-print',
			'iconimage' => 'printButton.png',
			'icontitle' => 'FLEXI_PRINT',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = '';
		self::createFcBtnIcon($params, $config, $image);

		$overlib = \Joomla\CMS\Language\Text::_( 'FLEXI_PRINT_TIP' );
		$text = \Joomla\CMS\Language\Text::_( 'FLEXI_PRINT' );

		$button_classes = 'fc_printbutton';

		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		// $link as set above
		$output	= ' <a href="'.$link.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" title="'.$tooltip_title.'"' . (!defined('FLEXI_NO_SITE_ASSETS') ? ' onclick="' . $onclick . '"' : '') . ' rel="nofollow">'.$image.$caption.'</a>';
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		return $output;
	}


	/**
	 * Creates the email button
	 *
	 * @param string $print_link
	 * @param array $params
	 * @since 1.0
	 */
	static function mailbutton($view, &$params, $slug = null, $itemslug = null, $reserved=null, $item = null)
	{
		static $initialize = null;
		static $uri, $base;

		if ( !$params->get('show_email_icon') ||Factory::getApplication()->input->getInt('print', 0) ) return;

		if ($initialize === null) {
			if (file_exists ( JPATH_SITE.DS.'components'.DS.'com_mailto'.DS.'helpers'.DS.'mailto.php' )) {
				require_once(JPATH_SITE.DS.'components'.DS.'com_mailto'.DS.'helpers'.DS.'mailto.php');
				$uri  = \Joomla\CMS\Uri\Uri::getInstance();
				$base = $uri->toString( array('scheme', 'host', 'port'));
				$initialize = true;
			} else {
				$initialize = false;
			}
		}
		if ( $initialize === false ) return;

		//TODO: clean this static stuff (Probs when determining the url directly with subdomains)
		if($view == 'category') {
			$non_sef_link = null;
			flexicontent_html::createCatLink($slug, $non_sef_link);
			$link = $base . \Joomla\CMS\Router\Route::_($non_sef_link);
			//$link = $base . \Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&cid='.$slug, false );
		} elseif($view == FLEXI_ITEMVIEW) {
			$link = $base . \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($itemslug, $slug, 0, $item));
			//$link = $base . \Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&cid='.$slug.'&id='.$itemslug, false );
		} elseif($view == 'tags') {
			$link = $base . \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getTagRoute($itemslug));
			//$link = $base . \Joomla\CMS\Router\Route::_( 'index.php?view='.$view.'&id='.$slug, false );
		} else {
			$link = $base . \Joomla\CMS\Router\Route::_( 'index.php?view='.$view, false );
		}

		$mail_to_url = \Joomla\CMS\Router\Route::_('index.php?option=com_mailto&tmpl=component&link='.MailToHelper::addLink($link));$status = 'status=no,toolbar=no,scrollbars=yes,titlebar=no,menubar=no,resizable=yes,left=50,width=\'+(screen.width-100)+\',top=20,height=\'+(screen.height-160)+\',directories=no,location=no';
		$status = 'left=50,width=\'+((screen.width-100) > 800 ? 800 : (screen.width-100))+\',top=20,height=\'+((screen.width-160) > 800 ? 800 : (screen.width-160))+\',menubar=yes,resizable=yes';
		$onclick = ' window.open(this.href,\'win2\',\''.$status.'\'); return false; ';

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'mail',
			'icondefault' => 'icon-envelope',
			'iconimage' => 'emailButton.png',
			'icontitle' => 'FLEXI_EMAIL',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = '';
		self::createFcBtnIcon($params, $config, $image);

		$overlib = \Joomla\CMS\Language\Text::_( 'FLEXI_EMAIL_TIP' );
		$text = \Joomla\CMS\Language\Text::_( 'FLEXI_EMAIL' );

		$button_classes = 'fc_mailbutton';

		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		// emailed link was set above
		$output	= ' <a href="'.$mail_to_url.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" title="'.$tooltip_title.'"' . (!defined('FLEXI_NO_SITE_ASSETS') ? ' onclick="' . $onclick . '"' : '') . ' rel="nofollow">'.$image.$caption.'</a>';
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		return $output;
	}


	/**
	 * Creates the pdf button
	 *
	 * @param int $id
	 * @param array $params
	 * @since 1.0
	 */
	static function pdfbutton($item, &$params)
	{
		if ( FLEXI_J16GE || !$params->get('show_pdf_icon') ||Factory::getApplication()->input->getInt('print', 0) ) return;

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'pdf',
			'icondefault' => 'icon-book',
			'iconimage' => 'pdf_button.png',
			'icontitle' => 'FLEXI_CREATE_PDF',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = null;
		self::createFcBtnIcon($params, $config, $image);

		$overlib = \Joomla\CMS\Language\Text::_( 'FLEXI_CREATE_PDF_TIP' );
		$text = \Joomla\CMS\Language\Text::_( 'FLEXI_CREATE_PDF' );

		$button_classes = 'fc_pdfbutton';

		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		$link 	= \Joomla\CMS\Router\Route::_('index.php?view='.FLEXI_ITEMVIEW.'&cid='.$item->categoryslug.'&id='.$item->slug.'&format=pdf');
		$output	= ' <a href="'.$link.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" title="'.$tooltip_title.'">'.$image.$caption.'</a>';
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		return $output;
	}


	/**
	 * Creates the state selector button
	 *
	 * @param int $id
	 * @param array $params
	 * @since 1.0
	 */
	static function statebutton($record, $params = null, $config = null)
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return '';

		$config = $config ?: (object) array(
			'controller'     => 'items',
			'record_name'    => 'item',
			'state_propname' => 'state',
			'addToggler'     => true,
			'tipPlacement'   => null,
			'class'          => null,
			'locked'         => false,
		);

		$user    =Factory::getApplication()->getIdentity();
		$isAdmin =Factory::getApplication()->isClient('administrator');
		$isPrint =Factory::getApplication()->input->getInt('print', 0);

		// Check if state icon should not be shown (note: parameters are usually NULL in backend)
		if (!$isAdmin && ($params && !$params->get('show_state_icon', 1) || $isPrint))
		{
			return;
		}

		$recordClass = 'FlexicontentModel' . ucfirst($config->record_name);

		// Check if already loaded
		if (!class_exists($recordClass))
		{
			// Prefer frontend record model if it exists
			// Lazy class loading (was JLoader::register): load the record model only if/when used
			$recordPath = !$isAdmin && file_exists(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'models'.DS.$config->record_name.'.php')
				? JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'models'.DS.$config->record_name.'.php'
				: JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent'.DS.'models'.DS.$config->record_name.'.php';
			spl_autoload_register(static function ($class) use ($recordClass, $recordPath) {
				if ($class === $recordClass && is_file($recordPath)) require_once $recordPath;
			}, true, true);
		}

		// One model per record type: it is only needed for its list of supported states, which does not depend on
		// the record. (Creating one per row ran a query per row of every list that shows state buttons.)
		static $models = array();

		if (!isset($models[$recordClass]))
		{
			try
			{
				$models[$recordClass] = new $recordClass();
			}
			catch (Exception $e)
			{
				die('flexicontent_html::' . __FUNCTION__ . '() , unknown type: ' . $config->record_name);
			}
		}

		$model = $models[$recordClass];

		$archive_unsupported = !isset($model->supported_conditions[2]);
		$trash_unsupported   = !isset($model->supported_conditions[-2]);

		$refresh_on_success  = in_array($config->record_name, array('category')) ? 'true' : 'false';

		static $state_names_added = null;
		if (!$state_names_added)
		{
			$state_names_added = true;
			$state_names_js = array();

			foreach ($model->supported_conditions as $state_id => $state_name)
			{
				\Joomla\CMS\Language\Text::script($state_name, true);
				$state_names_js[] = "'" . $state_id . "' : '" . $state_name . "'";
			}

			Factory::getApplication()->getDocument()->addScriptDeclaration('
				var _fc_state_titles = { ' . implode(' , ', $state_names_js) . '};
			');
		}


		/**
		 * Calculate Edit / Edit state if not already calculated, some record types
		 * do not have atomic assets, for them we will use 'canManage' permission
		 */

		$canArchives = $config->record_name == 'item' ? FlexicontentHelperPerm::getPerm()->CanArchives : null;

		$record->canCheckin = isset($record->canCheckin)
			? $record->canCheckin
			: empty($record->checked_out) || $record->checked_out == $user->id || $user->authorise('core.admin', 'com_checkin');

		$record->canEditState = isset($record->canEditState) ? $record->canEditState : $model->canEditState($record);
		$record->canDelete    = isset($record->canDelete) ? $record->canDelete : $model->canDelete($record);

		// Clear access if record is locked
		$has_edit_state = $record->canCheckin && $record->canEditState;
		$has_delete     = $record->canCheckin && $record->canDelete;
		$has_archive    = $record->canCheckin && $record->canEditState && ($canArchives || $canArchives === null);

		// Clear access if state is not supported
		$has_delete  = $has_delete && empty($trash_unsupported);
		$has_archive = $has_archive && empty($archive_unsupported);

		$canChangeState = ($has_edit_state || $has_delete || $has_archive) && !$config->locked;

		// A read-only state is still displayed to signed-in owners in My Items.
		if (!$isAdmin && !$canChangeState && $user->guest) return '';

		// Some string and flags
		$nullDate       =Factory::getContainer()->get(DatabaseInterface::class)->getNullDate();
		$img_path       = \Joomla\CMS\Uri\Uri::root(true) . '/components/com_flexicontent/assets/images/';
		$use_font_icons = $isAdmin || ($params && $params->get('use_font_icons', 1));


		/**
		 * Display state toggler if it can do any of state change
		 */

		static $js_and_css_added = false;

		if (!$js_and_css_added && $canChangeState && $config->addToggler)
		{
			// File exists both in frontend & backend (and is different), so we will use 'base' method and not 'root'
			\Joomla\CMS\Language\Text::script('FLEXI_ACTION', true);
			if ($config->record_name == 'item')
			{
				\Joomla\CMS\Language\Text::script('FLEXI_SET_STATE_AS_IN_PROGRESS', true);
				\Joomla\CMS\Language\Text::script('FLEXI_SET_STATE_AS_PENDING', true);
				\Joomla\CMS\Language\Text::script('FLEXI_SET_STATE_AS_TO_WRITE', true);
			}
			\Joomla\CMS\Language\Text::script('FLEXI_SET_STATE_TO', true);
			\Joomla\CMS\Language\Text::script('FLEXI_PUBLISH_THIS_ITEM', true);
			\Joomla\CMS\Language\Text::script('FLEXI_UNPUBLISH_THIS_ITEM', true);
			\Joomla\CMS\Language\Text::script('FLEXI_ARCHIVE_THIS_ITEM', true);
			\Joomla\CMS\Language\Text::script('FLEXI_TRASH_THIS_ITEM', true);

			flexicontent_html::loadFramework('flexi_tmpl_common');

			$doc =Factory::getApplication()->getDocument();
			$doc->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/stateselector.js', array('version' => FLEXI_VHASH));
			$js = '
				var fc_statehandler_singleton = new fc_statehandler({
					task: ' . json_encode($isAdmin ? $config->controller . '.setitemstate' : 'setitemstate') . ',
					token: ' . json_encode(\Joomla\CMS\Session\Session::getFormToken()) . ',
					img_path: ' . json_encode($img_path) . ',
					font_icons: ' . ($use_font_icons ? 'true' : 'false') . ',
					refresh_on_success: ' . $refresh_on_success . '
				});
			';
			$doc->addScriptDeclaration($js);
			$js_and_css_added = true;
		}

		static $state_names = null;
		static $state_descrs = null;
		static $state_imgs = null;
		static $font_icons = null;
		static $tooltip_class = null;
		static $state_tips = null;
		static $button_classes = null;
		static $jtext = array();
		static $icon_params = null;

		if (!$state_names)
		{
			$state_names = array(
				 1  => \Joomla\CMS\Language\Text::_('FLEXI_PUBLISHED'),
				-5  => \Joomla\CMS\Language\Text::_('FLEXI_IN_PROGRESS'),
				 0  => \Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISHED'),
				-3  => \Joomla\CMS\Language\Text::_('FLEXI_PENDING'),
				-4  => \Joomla\CMS\Language\Text::_('FLEXI_TO_WRITE'),
				 2  => \Joomla\CMS\Language\Text::_('FLEXI_ARCHIVED'),
				-2  => \Joomla\CMS\Language\Text::_('FLEXI_TRASHED'),
				'u' => \Joomla\CMS\Language\Text::_('FLEXI_UNKNOWN'),
			);
			$state_descrs = array(
				 1  => \Joomla\CMS\Language\Text::_('FLEXI_PUBLISH_THIS_ITEM'),
				-5  => \Joomla\CMS\Language\Text::_('FLEXI_SET_STATE_AS_IN_PROGRESS'),
				 0  => \Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISH_THIS_ITEM'),
				-3  => \Joomla\CMS\Language\Text::_('FLEXI_SET_STATE_AS_PENDING'),
				-4  => \Joomla\CMS\Language\Text::_('FLEXI_SET_STATE_AS_TO_WRITE'),
				 2  => \Joomla\CMS\Language\Text::_('FLEXI_ARCHIVE_THIS_ITEM'),
				-2  => \Joomla\CMS\Language\Text::_('FLEXI_TRASH_THIS_ITEM'),
				'u' => \Joomla\CMS\Language\Text::_('FLEXI_UNKNOWN'),
			);
			$state_imgs = array(
				 1  => 'accept.png',
				-5  => 'publish_g.png',
				 0  => 'publish_x.png',
				-3  => 'publish_r.png',
				-4  => 'publish_y.png',
				 2  => 'archive.png',
				-2  => 'trash.png',
				'u' => 'unknown.png',
			);
			$font_icons = array(
				 1  => 'publish',
				-5  => 'checkmark-2',
				 0  => 'unpublish',
				-3  => 'question',
				-4  => 'pencil-2',
				 2  => 'archive',
				-2  => 'trash',
				'u' => 'question-2',
			);

			$tooltip_class = ' hasTooltip';
			$state_tips = array();
			$title_header = '';//\Joomla\CMS\Language\Text::_( 'FLEXI_ACTION' );

			foreach ($state_names as $state_id => $i)
			{
				$state_tips[$state_id] = flexicontent_html::getToolTip($title_header, $state_descrs[$state_id], 0, 1);
			}

			$button_classes = 'fc_statebutton';

			if ($config->class)
			{
				$button_classes .= ' ' . $config->class;
			}
			elseif (!$params || !$params->get('btn_grp_dropdown', 0))
			{
				$button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			}
			else
			{
				$button_classes .= ' btn';
			}

			$jtext['icon_sep']         = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');
			$jtext['start_immediately']= \Joomla\CMS\Language\Text::_('FLEXI_START_IMMEDIATELY');
			$jtext['start']            = \Joomla\CMS\Language\Text::_('FLEXI_START');
			$jtext['finish_no_expiry'] = \Joomla\CMS\Language\Text::_('FLEXI_FINISH_NO_EXPIRY');
			$jtext['finish']           = \Joomla\CMS\Language\Text::_('FLEXI_FINISH');
			$jtext['change_state']     = \Joomla\CMS\Language\Text::_('FLEXI_CLICK_TO_CHANGE_STATE');
			$jtext['action']           = \Joomla\CMS\Language\Text::_('FLEXI_ACTION');

			$icon_params = new \Joomla\Registry\Registry();
			$icon_params->set('stateicon_popup', 'none');
			$icon_params->set('use_font_icons', $use_font_icons);
		}

		// Create state icon
		$state = $record->{$config->state_propname};

		if (!isset($state_names[$state]))
		{
			$state = 'u';
		}

		$state_text = !empty($model->supported_conditions[$state])
			? \Joomla\CMS\Language\Text::_($model->supported_conditions[$state])
			: null;
		$stateicon = flexicontent_html::stateicon($state, $icon_params, 'html', $state_text, $record, $show_status = 2);

		$tz_string =Factory::getApplication()->get('offset');
		$tz = new DateTimeZone( $tz_string );
		$tz_offset = $tz->getOffset(new \Joomla\CMS\Date\Date()) / 3600;

		// Create publish information
		$publish_info = array();

		if (isset($record->publish_up))
		{
			if ($record->publish_up)
			{
				$publish_up =Factory::getDate($record->publish_up);
				$publish_up->setTimezone($tz);
			}
			$publish_info[] = !$record->publish_up || $record->publish_up == $nullDate
				? $jtext['start_immediately']
				: $jtext['start'] .": ". \Joomla\CMS\HTML\HTMLHelper::_('date', $publish_up->toSql(), 'Y-m-d H:i:s');
		}

		if (isset($record->publish_down))
		{
			if ($record->publish_down)
			{
				$publish_down =Factory::getDate($record->publish_down);
				$publish_down->setTimezone($tz);
			}
			$publish_info[] = !$record->publish_down || $record->publish_down == $nullDate
				? $jtext['finish_no_expiry']
				: $jtext['finish'] .": ". \Joomla\CMS\HTML\HTMLHelper::_('date', $publish_down->toSql(), 'Y-m-d H:i:s');
		}


		// Create the state selector button and return it
		if ($canChangeState && $config->addToggler)
		{
			// Only add user's permitted states on the current item
			if ($has_edit_state)
			{
				$state_ids = $config->record_name === 'item'
					? (FlexicontentHelperPerm::getPerm()->CanConfig ? array(1, -5, 0, -3, -4) : array(1, -5, 0))
					: array(1, 0);
			}

			if ($has_archive)
			{
				$state_ids[] = 2;
			}

			if ($has_delete)
			{
				$state_ids[] = -2;
			}

			if ($config->tipPlacement)
			{
				$tooltip_placement = $config->tipPlacement !== 'top' ? $config->tipPlacement : '';
			}
			elseif (!$params || !$params->get('show_icons', 2))
			{
				$tooltip_placement = 'top';
			}
			else
			{
				$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
			}

			$state_js_ids = array();
			$state_js_titles = array();

			foreach ($state_ids as $i => $state_id)
			{
				$state_js_ids[] = array('i' => $state_id);

				if (!empty($model->supported_conditions[$state_id]))
				{
					//$state_js_titles[$state_id] = \Joomla\CMS\Language\Text::_($model->supported_conditions[$state_id]);
				}
			}

			$state_js_ids_list    = count($state_js_ids) ? ' data-st="' . htmlspecialchars(json_encode($state_js_ids), ENT_COMPAT, 'UTF-8') . '" ' : '';
			$state_js_titles_list = count($state_js_titles) ? ' data-tt="' . htmlspecialchars(json_encode($state_js_titles), ENT_COMPAT, 'UTF-8') . '" ' : '';

			$tooltip_title = flexicontent_html::getToolTip(
				$state_text ?: \Joomla\CMS\Language\Text::_('FLEXI_PUBLISH_INFORMATION'),
				' &nbsp; ' . implode("\n<br> &nbsp; \n", $publish_info) . '<br>' . $jtext['change_state'],
				0, 1
			);

			$output = '
			<div class="statetoggler ' . $button_classes . ' ' . $tooltip_class . '" ' . ($tooltip_placement ? ' data-placement="' . $tooltip_placement . '"' : '') . ' title="' . $tooltip_title . '">
				<div class="statetoggler_inner">
					<button type="button" id="row' . $record->id . '" class="stateopener ntxt"
						aria-label="' . htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_CHANGE_STATE'), ENT_QUOTES, 'UTF-8') . '"
						aria-description="' . htmlspecialchars(strip_tags($state_text ?: $state_names[$state]), ENT_QUOTES, 'UTF-8') . '"
						aria-expanded="false" aria-controls="fc-state-options-' . $record->id . '"
						onclick="fc_statehandler_singleton.toggleSelector(this)">
						' . $stateicon . '
					</button>
					<div class="options" id="fc-state-options-' . $record->id . '" data-id="' . $record->id . '" ' . $state_js_ids_list . ' ' . $state_js_titles_list . '></div>
				</div>
			</div>';
		}

		// Backend, possibly with state selector disabled
		elseif ($isAdmin)
		{
			if ($canChangeState)
			{
				$publish_info[] = '<br>' . \Joomla\CMS\Language\Text::_('FLEXI_STATE_CHANGER_DISABLED');
			}

			$tooltip_title = flexicontent_html::getToolTip(\Joomla\CMS\Language\Text::_( 'FLEXI_PUBLISH_INFORMATION' ), implode("\n<br>\n", $publish_info), 0);
			$output = '
				<div id="row' . $record->id . '" class="statetoggler_disabled ' . $config->class . '">
					<span class="disabled ' . $tooltip_class . '" title="' . $tooltip_title . '">
						' . $stateicon . '
					</span>
				</div>';
			$output	= $jtext['icon_sep'] .$output. $jtext['icon_sep'];
		}

		// Owners can follow moderation in My items even when they cannot change publication state.
		elseif ($config->record_name === 'item' && !$user->guest && (int) ($record->created_by ?? 0) === (int) $user->id
			&& Factory::getApplication()->input->getCmd('layout') === 'myitems')
		{
			$output = '<span class="fc-state-readonly">' . htmlspecialchars($state_text ?: $state_names[$state], ENT_QUOTES, 'UTF-8') . '</span>';
		}

		// Frontend with no permissions to edit / delete / archive
		else
		{
			$output = '';
		}

		return $output;
	}


	/**
	 * Creates the approval button
	 *
	 * @param int $id
	 * @param array $params
	 * @since 1.0
	 */
	static function approvalbutton($item, &$params)
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return '';

		if (Factory::getApplication()->input->getInt('print', 0) ) return;

		static $user = null, $requestApproval = null;
		if ($user === null) {
			$user	=Factory::getApplication()->getIdentity();
			$requestApproval = $user->authorise('flexicontent.requestapproval',	'com_flexicontent');
		}

		// Skip items not in draft state
		if ( $item->state != -4 )  return;

		// Skip not-owned items, unless having privilege to send approval request for any item
		if ( !$requestApproval && $item->created_by != $user->get('id') )  return;

		// Determine if current user can edit state of the given item
		$asset = 'com_content.article.' . $item->id;
		$has_edit_state = FlexicontentHelperPerm::itemActionsPossible(['core.edit.state', 'core.edit.state.own'], $user)
			&& ($user->authorise('core.edit.state', $asset) || ($item->created_by == $user->get('id') && $user->authorise('core.edit.state.own', $asset)));

		// Create the approval button only if user cannot edit the item (**note check at top of this method)
		if ($has_edit_state)
		{
			return;
		}

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'approval',
			'icondefault' => 'icon-key',
			'iconimage' => 'key_add.png',
			'iconpath' => 'components/com_flexicontent/assets/images',  // Use icon from flexicontent assets folder
			'icontitle' => 'FLEXI_APPROVAL_REQUEST',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = null;
		self::createFcBtnIcon($params, $config, $image);

		$overlib 	= \Joomla\CMS\Language\Text::_( 'FLEXI_APPROVAL_REQUEST_INFO' );
		$text 		= \Joomla\CMS\Language\Text::_( 'FLEXI_APPROVAL_REQUEST' );

		$button_classes = 'fc_approvalbutton';

		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		$Itemid = 0;
		$item_url = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, $Itemid, $item));
		$link = $item_url . (strpos($item_url, '?') !== false ? '&' : '?') . 'task=approval' . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1';

		$targetLink = "_self";
		self::loadFramework('flexi-lib');
		$confirm_text = \Joomla\CMS\Language\Text::_('FLEXI_CONFIRM_SEND_APPROVAL', true) . '\n' . ' (' . addslashes($overlib) . ')';  // '\n': a line break written for the JS string of the onclick attribute (a real line break is a JS syntax error)

		$output	= ' <a href="'.$link.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" onclick="return FlexiForm.confirmLink(this, \''.$confirm_text.'\', event)" target="'.$targetLink.'" title="'.$tooltip_title.'">'.$image.$caption.'</a>';
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		return $output;
	}


	/**
	 * Creates the edit button
	 *
	 * @param int $id
	 * @param array $params
	 * @since 1.0
	 */
	static function editbutton($item, &$params)
	{
		if ( !$params->get('show_editbutton', 1) ||Factory::getApplication()->input->getInt('print', 0) ) return;

		$app  =Factory::getApplication();
		$user	=Factory::getApplication()->getIdentity();
		$tmpl = $app->input->getCmd('tmpl');

		// Determine if current user can edit the given item
		$asset = 'com_content.article.' . $item->id;
		$has_edit_state = FlexicontentHelperPerm::itemActionsPossible(['core.edit', 'core.edit.own'], $user)
			&& ($user->authorise('core.edit', $asset) || ($item->created_by == $user->get('id') && $user->authorise('core.edit.own', $asset)));

		// Create the edit button only if user can edit the give item
		if (!$has_edit_state)
		{
			return;
		}

		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'edit',
			'icondefault' => 'icon-pencil',
			'iconimage' => 'edit.png',
			'icontitle' => 'FLEXI_EDIT',
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = null;
		self::createFcBtnIcon($params, $config, $image);

		$overlib 	= \Joomla\CMS\Language\Text::_( 'FLEXI_EDIT_TIP' );
		$text 		= \Joomla\CMS\Language\Text::_( 'FLEXI_EDIT' );

		$button_classes = 'fc_editbutton';

		if ($show_icons === 1)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $text;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .= self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall';
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($text, $overlib, 0);

		if ((int) $params->get('show_editbutton', 1) === 1)
		{
			//$Itemid =Factory::getApplication()->input->get('Itemid', 0, 'int');  // Maintain menu item ? e.g. current category view,
			$Itemid = 0;
			$item_url = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, $Itemid, $item));
			$link = $item_url . (strpos($item_url, '?') !== false ? '&' : '?') . 'task=edit' . ($tmpl ? '&tmpl=' . $tmpl : '');
			$targetLink = "_self";
		}
		elseif ((int) $params->get('show_editbutton', 1) === 2)
		{
			$link = \Joomla\CMS\Uri\Uri::base(true).'/administrator/index.php?option=com_flexicontent&task=items.edit&cid[]='.$item->id;
			$targetLink = "_blank";
		}

		$output	= ' <a href="'.$link.'" class="'.$button_classes.'" data-placement="' . $tooltip_placement . '" target="'.$targetLink.'" title="'.$tooltip_title.'">'.$image.$caption.'</a>';
		$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');

		return $output;
	}


	/**
	 * Creates the add button
	 *
	 * @param array $params
	 * @since 1.0
	 */
	static function addbutton(&$params, &$submit_cat = null, $menu_itemid = 0, $btn_text = '', $auto_relations = false, $ignore_unauthorized = null)
	{
		if ( !$params->get('show_addbutton', 1) ||Factory::getApplication()->input->getInt('print', 0) ) return;

		$app =Factory::getApplication();
		$user	=Factory::getApplication()->getIdentity();

		// If not given get from component parameters
		if ($ignore_unauthorized === null && !empty($submit_cat->parameters) && is_object($submit_cat->parameters))
		{
			$ignore_unauthorized = $submit_cat->parameters->get('nonauth_addbutton', 0);
		}

		// Convert to true / false
		$ignore_unauthorized = !$user->id
			? (int) $ignore_unauthorized === 2
			: (int) $ignore_unauthorized > 0;

		/**
		 * The 'Add' button will appear to logged users only ... unless
		 * we have a PERFORMANCE-SAFE option for showing it
		 *  - either unauthorized guest users are allowed (= aka no need to calculate 'CREATE' ACL)
		 *  - or a specific category ID was given (= aka we need to calculate 'CREATE' ACL for given category only)
		 */
		if (!$user->id)
		{
			$submit_catid_given = $submit_cat && $submit_cat->id;

			if (!$ignore_unauthorized && !$submit_catid_given)
			{
				return '';
			}
		}


		// IF not auto-relation given ... then check if current view / layout can use ADD button
		if (!$auto_relations)
		{
			$view   = $app->input->get('view', '', 'CMD');
			$layout = $app->input->get('layout', '', 'CMD');

			if ($view !== 'category' || $layout === 'author' || $layout === 'favs')
			{
				return '';
			}
		}


		/**
		 * Check if user can ADD to (a) Given category or to (b) at Any category
		 */

		// (a) Given category
		if ($submit_cat && $submit_cat->id)
		{
			$canAdd = FlexicontentHelperPerm::itemActionsPossible(['core.create'], $user)
				&& $user->authorise('core.create', 'com_content.category.' . $submit_cat->id);
		}

		// (b) Any category (or to the CATEGORY IDS of given CATEGORY VIEW OBJECT)
		else
		{
			// Given CATEGORY VIEW OBJECT may limit to specific category ids
			$canAdd = $user->authorise('core.create', 'com_flexicontent');

			if (!$canAdd && $user->id)
			{
				/**
				 * Performance concern (NULL for $canAdd) means SOFT DENY, also check for logged user
				 * thus to avoid checking some/ALL categories for "create" privelege for unlogged users
				 */
				$specific_catids = $submit_cat ? @ $submit_cat->ids  :  false;
				if ($specific_catids && count($specific_catids) > 3) $specific_catids = false;
				$allowedcats = FlexicontentHelperPerm::getAllowedCats( $user, $actions_allowed=array('core.create'), $require_all=true, $check_published = true, $specific_catids, $find_first = true );
				$canAdd = count($allowedcats);
			}
		}

		if (!$canAdd && !$ignore_unauthorized)
		{
			return '';
		}


		/**
		 * Create submit button/icon text
		 */

		if (is_object($btn_text))
		{
			$btn_title = \Joomla\CMS\Language\Text::_( $btn_text->title );
			$btn_desc  = \Joomla\CMS\Language\Text::_( $btn_text->tooltip );
		}
		else
		{
			$btn_title = \Joomla\CMS\Language\Text::_( 'FLEXI_ADD' );
			$btn_desc  = $btn_text ?
				\Joomla\CMS\Language\Text::_($btn_text) :
				\Joomla\CMS\Language\Text::_( $submit_cat && $submit_cat->id  ?  'FLEXI_ADD_NEW_CONTENT_TO_CURR_CAT'  :  'FLEXI_ADD_NEW_CONTENT_TO_LIST' ) ;
		}


		/**
		 * Create link
		 */

		// Add Itemid (if given) and do SEF URL routing it --before-- appending more variables, so that
		// ... menu item URL variables from given menu item ID will be appended if SEF URLs are OFF
		$menu_itemid = $menu_itemid ? $menu_itemid : (int)$params->get('addbutton_menu_itemid', 0);
		$menu_typeid = 0;
		
		if ($menu_itemid)
		{
			$menu = $app->getMenu()->getItem($menu_itemid);
			$menu_typeid = isset($menu->query['typeid']) ? (int) $menu->query['typeid'] : 0;
		}

		if ($menu_typeid)
		{
			$link  = 'index.php?option=com_flexicontent' . ($menu_itemid
				? '&amp;Itemid='.$menu_itemid
				: '&amp;view='.FLEXI_ITEMVIEW.'&amp;task=items.add&amp;id=0'
			);			
			$link  = \Joomla\CMS\Router\Route::_( $link);
		}
		else
		{
			$link  = 'index.php?option=com_flexicontent' . ($menu_itemid ? '&amp;menu_id='.$menu_itemid : '')
				. '&amp;view=types&amp;tmpl=component&amp;layout=typeslist&amp;action=new';
			$link  = \Joomla\CMS\Uri\Uri::base() . $link;
		}

		// Add main category ID (if given)
		if ($submit_cat && $submit_cat->id)
		{
			$link .= (strstr($link, '?') ? '&amp;' : '?') . 'maincat='.$submit_cat->id;
		}

		// Append autorelate information to the URL (if given)
		if ($auto_relations)
		{
			foreach ($auto_relations as $auto_relation)
			{
				$link .= (strstr($link, '?') ? '&amp;' : '?') . 'autorelation_'.$auto_relation->fieldid.'='.$auto_relation->itemid;
			}
		}


		/**
		 * Finally create the submit icon / button
		 */


		// Get font icon or image icon for the button
		$config = (object) array(
			'iconname' => 'new',
			'icondefault' => 'icon-new',
			'iconimage' => 'plus-button.png',
			'iconpath' => 'components/com_flexicontent/assets/images',  // Use icon from flexicontent assets folder
			'icontitle' => $btn_desc,
		);

		$show_icons = (int) $params->get('show_icons', 2);
		$image = '';
		self::createFcBtnIcon($params, $config, $image);

		/*if (!$auto_relations)
		{
			$image = '';
		}*/

		$button_classes = 'fc_addbutton';

		if ($show_icons === 1 && !$auto_relations)
		{
			$caption = '';
			$button_classes .= '';
			$tooltip_placement = 'top';
		}
		else
		{
			$caption = $btn_title;
			if ( !$params->get('btn_grp_dropdown', 0) ) $button_classes .=
				(self::$use_bootstrap ? ' btn btn-small' : ' fc_button fcsimple fcsmall')
				.($auto_relations ? ' btn-success' : '');
			$tooltip_placement = !$params->get('btn_grp_dropdown', 0) ? 'top' : 'left';
		}

		$button_classes .= ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip($btn_title, $btn_desc, 0);

		$output = ' <a href="' . $link . '" class="' . $button_classes . '" data-placement="' . $tooltip_placement . '" title="' . $tooltip_title . '"
		' . (!defined('FLEXI_NO_SITE_ASSETS') && !$menu_typeid
			? 'onclick="var url = this.getAttribute(\'href\'); fc_showDialog(url, \'fc_modal_popup_container\', 0, 1200, 0, false, {\'title\': \''.flexicontent_html::encodeHTML(\Joomla\CMS\Language\Text::_('FLEXI_TYPE'), 2).'\'}); return false;" '
			: '') . '
		>' . $image.$caption . '</a>';

		if (!$auto_relations)
		{
			$output = \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP') . $output . \Joomla\CMS\Language\Text::_('FLEXI_ICON_SEP');
		}

		return $output;
	}


	/**
	 * Creates the stateicon
	 *
	 * @param int $state
	 * @param array $params
	 * @since 1.0
	 */
	static function stateicon($state, $params, $type = 'html', &$state_text = null, $item = null, $show_status = 0)
	{
		static $jtext_state = null;
		static $tooltip_class = ' hasTooltip';

		static $state_names = null;
		static $state_imgs = null;

		static $state_basictips = null;
		static $state_fulltips = null;

		static $state_icons = array();
		static $font_icons = null;

		if ($state_names === null)
		{
			$jtext_state = \Joomla\CMS\Language\Text::_( 'FLEXI_STATE' );
			$state_names = array(
				 1  => \Joomla\CMS\Language\Text::_('FLEXI_PUBLISHED'),
				-5  => \Joomla\CMS\Language\Text::_('FLEXI_IN_PROGRESS'),
				 0  => \Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISHED'),
				-3  => \Joomla\CMS\Language\Text::_('FLEXI_PENDING'),
				-4  => \Joomla\CMS\Language\Text::_('FLEXI_TO_WRITE'),
				 2  => \Joomla\CMS\Language\Text::_('FLEXI_ARCHIVED'),
				-2  => \Joomla\CMS\Language\Text::_('FLEXI_TRASHED'),
				'u' => \Joomla\CMS\Language\Text::_('FLEXI_UNKNOWN'),
				'e' => \Joomla\CMS\Language\Text::_('FLEXI_PUBLICATION_EXPIRED'),
				's' => \Joomla\CMS\Language\Text::_('FLEXI_SCHEDULED_FOR_PUBLICATION'),
			);
			$state_imgs = array(
				 1  => 'accept.png',
				-5  => 'publish_g.png',
				 0  => 'publish_x.png',
				-3  => 'publish_r.png',
				-4  => 'publish_y.png',
				 2  => 'archive.png',
				-2  => 'trash.png',
				'u' => 'unknown.png',
				'e' => 'clock.png',
				's' => 'warning.png',
			);
			$font_icons = array(
				 1  => 'publish',
				-5  => 'checkmark-2',
				 0  => 'unpublish',
				-3  => 'question',
				-4  => 'pencil-2',
				 2  => 'archive',
				-2  => 'trash',
				'u' => 'question-2',
				'e' => 'expired',
				's' => 'pending',
			);

			foreach($state_names as $state_id => $state_name)
			{
				$content = str_replace('::', '-', $state_name);
				$state_fulltips[$state_id] = flexicontent_html::getToolTip($jtext_state, $content, 0);
			}

			foreach($state_names as $state_id => $state_name)
			{
				$content = str_replace('::', '-', $state_name);
				$state_basictips[$state_id] = $jtext_state.' : '.$content;
			}
		}

		// Check for invalid state
		if (!isset($state_names[$state]))
		{
			$state = 'u';
		}

		// Check for expired that is published / in progress / archived
		if ($item && $show_status && !empty($item->publication_expired) && in_array($state, array(1, -5, 2)))
		{
			$show_status === 1
				? $state = 'e'
				: $is_expired = true;
		}

		// Check for scheduled that is published / in progress / archived
		elseif ($item && $show_status && !empty($item->publication_scheduled) && in_array($state, array(1, -5, 2)))
		{
			$show_status === 1
				? $state = 's'
				: $is_scheduled = true;
		}

		$scheduled_expired_html = !empty($is_expired)
			? '<span class="fc_expired"></span>'
			: (!empty($is_scheduled) ? '<span class="fc_scheduled"></span>' : '');

		$show_icons = (int) $params->get('show_icons', 1);
		$state_text = $state_text ?: $state_names[$state];

		// Return state name if not showing icons
		if (!$show_icons)
		{
			return $state_names[$state];
		}

		// Return cached icon if already calculated
		$popup_type = $type === 'json'
			? 'basic'
			: $params->get('stateicon_popup', 'full');

		if (isset($state_icons[$state][$popup_type]))
		{
			return $scheduled_expired_html . $state_icons[$state][$popup_type];
		}

		// If using font icons
		$use_font = $params->get('use_font_icons', 1);
		$icon_class = $use_font ? 'icon-'.$font_icons[$state] : '';

		// Create output
		$data = array();
		switch ( $popup_type )
		{
			case 'none':
				$data['class'] = $icon_class;
				break;
			case 'basic':
			case 'full': default:
				$data['class'] = $icon_class . ' ' . ($popup_type != 'basic' ? $tooltip_class : '');
				$data['title'] = $state_basictips[$state];
				break;
		}

		// Special case return uncached JSON encoded data
		if ($type === 'json')
		{
			$data['html'] = ($use_font
				? '<span class="' . $data['class'] . '"></span>'
				: \Joomla\CMS\HTML\HTMLHelper::image('components/com_flexicontent/assets/images/'.$state_imgs[$state], $state_text, '')
			) . ($show_icons === 2
				? '<span class="fc-mssg-inline fc-info fc-iblock fc-nobgimage">' . $state_text . '</span>'
				: ''
			);

			unset($data['class']);
			return json_encode($data);
		}

		// Create state icon image, cache it and return it
		$tag_attribs = '';
		foreach($data as $key => $val)
		{
			$tag_attribs .= ' ' . $key . '="' . $val . '" ';
		}
		$state_icons[$state][$popup_type] = ($use_font
			? '<span ' . $tag_attribs . '></span>'
			: \Joomla\CMS\HTML\HTMLHelper::image('components/com_flexicontent/assets/images/'.$state_imgs[$state], $state_text, $tag_attribs)
		) . ($show_icons === 2
				? '<span class="fc-mssg-inline fc-info fc-iblock fc-nobgimage">' . $state_text . '</span>'
				: ''
		);

		return $scheduled_expired_html . $state_icons[$state][$popup_type];
	}


	/**
	 * Creates the ratingbar
	 *
	 * @deprecated
	 * @param array $item
	 * @since 1.0
	 */
	static function ratingbar($item)
	{
		if ((int) $item->votes <= 0)
		{
			return '<span class="badge">'.\Joomla\CMS\Language\Text::_( 'FLEXI_NOT_YET_RATED' ).'</span>';
		}

		// Round to integer percentage in case it was not done already in the SQL query
		$rating = round($item->votes);

		$tooltip_class = ' hasTooltip';
		$tooltip_title = flexicontent_html::getToolTip(\Joomla\CMS\Language\Text::_('FLEXI_RATING'), \Joomla\CMS\Language\Text::_( 'FLEXI_SCORE' ).': '.$rating.'%', 0, 1);
		$output = '<span class="qf_ratingbarcontainer'.$tooltip_class.'" title="'.$tooltip_title.'">';
		$output .= '<span class="qf_ratingbar" style="width:'.$rating.'%;">&nbsp;</span></span>';

		return $output;
	}

	/**
	 * Creates the voteicons
	 * Deprecated to ajax votes
	 *
	 * @param array $params
	 * @since 1.0
	 */
	static function voteicons($item, &$params)
	{
		static $voteup, $votedown, $tooltip_class, $tip_vote_up, $tip_vote_down;
		if (!$tooltip_class)
		{
			$tooltip_class = ' hasTooltip';
			$show_icons = (int) $params->get('show_icons');

			if ($show_icons)
			{
				$voteup = \Joomla\CMS\HTML\HTMLHelper::image('components/com_flexicontent/assets/images/'.'thumb_up.png', \Joomla\CMS\Language\Text::_( 'FLEXI_GOOD' ), NULL);
				$votedown = \Joomla\CMS\HTML\HTMLHelper::image('components/com_flexicontent/assets/images/'.'thumb_down.png', \Joomla\CMS\Language\Text::_( 'FLEXI_BAD' ), NULL);
			}
			else
			{
				$voteup = \Joomla\CMS\Language\Text::_( 'FLEXI_GOOD' ). '&nbsp;';
				$votedown = '&nbsp;'.\Joomla\CMS\Language\Text::_( 'FLEXI_BAD' );
			}

			$tip_vote_up = flexicontent_html::getToolTip('FLEXI_VOTE_UP', 'FLEXI_VOTE_UP_TIP', 1, 1);
			$tip_vote_down = flexicontent_html::getToolTip('FLEXI_VOTE_DOWN', 'FLEXI_VOTE_DOWN_TIP', 1, 1);
		}

		$item_url = \Joomla\CMS\Router\Route::_('index.php?task=vote&vote=1&cid='.$item->categoryslug.'&id='.$item->slug.'&layout='.$params->get('ilayout') . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1');
		$link = $item_url . (strpos($item_url, '?') !== false ? '&' : '?');
		$output = '<a href="'.$link.'vote=1" class="fc_vote_up'.$tooltip_class.'" title="'.$tip_vote_up.'">'.$voteup.'</a>';
		$output .= ' - ';
		$output .= '<a href="'.$link.'vote=1" class="fc_vote_down'.$tooltip_class.'" title="'.$tip_vote_down.'">'.$votedown.'</a>';

		return $output;
	}

	/**
	 * Are the reviews multilingual: shared by the language versions of items, marked with their language, and translatable
	 *
	 * @param   object   $field   The voting field (with its parameters)
	 *
	 * @return  boolean
	 */
	static function reviewsMultilang($field)
	{
		return $field && (int) $field->parameters->get('allow_reviews', 0) && (int) $field->parameters->get('reviews_multilang', 0);
	}


	/**
	 * Are the reviews written without a title (parameter of the voting field).
	 * Titles that are stored already stay in the database, but they are not used
	 *
	 * @param   object|null   $field   The voting field (with its parameters), default: its configuration without item type
	 *
	 * @return  boolean
	 */
	static function reviewsNoTitle($field = null)
	{
		$field = $field ?: static::getVotingFieldConfig();

		return $field && (int) $field->parameters->get('reviews_no_title', 0);
	}


	/**
	 * The start of the text of a review, in one line, cut between words. It names a review that has no title
	 *
	 * @param   string   $text     The text of the review
	 * @param   int      $length   Maximum number of characters
	 *
	 * @return  string   Plain text (not escaped)
	 */
	static function reviewExcerpt($text, $length = 60)
	{
		$text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

		if (mb_strlen($text, 'UTF-8') <= $length)
		{
			return $text;
		}

		// One character more: a word that ends at the limit is kept
		$cut   = mb_substr($text, 0, $length + 1, 'UTF-8');
		$space = mb_strrpos($cut, ' ', 0, 'UTF-8');

		// A text without spaces (or with a very long word) is cut inside the word
		$cut = mb_substr($cut, 0, $space > $length / 2 ? $space : $length, 'UTF-8');

		return rtrim($cut, ' .,;:!?-') . '…';
	}


	/**
	 * Get the language that the displayed reviews must be readable in: the language of the page, if the reviews of
	 * other languages without translation are hidden, otherwise empty (reviews of every language are displayed)
	 *
	 * @param   object   $field      The voting field
	 * @param   string   $language   The language tag of the page
	 *
	 * @return  string
	 */
	static function getReviewsReadableLanguage($field, $language)
	{
		return static::reviewsMultilang($field) && !(int) $field->parameters->get('reviews_show_untranslated', 0)
			? (string) $language
			: '';
	}


	/**
	 * Language versions of items that share their rating and reviews: the items connected via (language) associations,
	 * if the reviews are multilingual. Only the associated items that are published and viewable are included
	 *
	 * @param   array    $item_ids   The ids of the items
	 * @param   object   $field      The voting field (with its parameters)
	 *
	 * @return  array    item id => array(content id => language tag), the item itself is always the first (without language)
	 */
	static function getReviewItemGroups($item_ids, $field)
	{
		static $associated = array();

		$item_ids = array_values(array_unique(array_filter(array_map('intval', (array) $item_ids))));
		$groups   = array();

		foreach ($item_ids as $_id)
		{
			$groups[$_id] = array($_id => '');
		}

		if (!static::reviewsMultilang($field))
		{
			return $groups;
		}

		$missing = array_values(array_diff($item_ids, array_keys($associated)));

		if ($missing)
		{
			$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$levels = array_map('intval', \Joomla\CMS\Factory::getApplication()->getIdentity()->getAuthorisedViewLevels());

			foreach ($missing as $_id)
			{
				$associated[$_id] = array();
			}

			$query = $db->getQuery(true)
				->select('a.id AS item_id, c.id AS content_id, c.language')
				->from('#__associations AS a')
				->join('INNER', '#__associations AS b ON b.' . $db->quoteName('key') . ' = a.' . $db->quoteName('key') . ' AND b.context = a.context AND b.id <> a.id')
				->join('INNER', '#__content AS c ON c.id = b.id')
				->where('a.context = ' . $db->Quote('com_content.item'))
				->where('a.id IN (' . implode(',', $missing) . ')')
				->where('c.state IN (1, -5)')
				->where('c.access IN (' . implode(',', $levels ?: array(0)) . ')')
				->order('c.id');

			foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
			{
				$associated[(int) $row->item_id][(int) $row->content_id] = (string) $row->language;
			}
		}

		foreach ($item_ids as $_id)
		{
			$groups[$_id] += $associated[$_id];
		}

		return $groups;
	}


	/**
	 * Get the stored votes of items, per voting type
	 *
	 * @param   array   $content_ids   The ids of the items
	 *
	 * @return  array   content id => array('main' or id of the voting characteristic => object(rating_sum, rating_count))
	 */
	static function getRatingSums($content_ids)
	{
		$content_ids = array_values(array_unique(array_map('intval', (array) $content_ids)));
		$sums        = array();

		if (!$content_ids)
		{
			return $sums;
		}

		$db    = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$where = 'content_id IN (' . implode(',', $content_ids) . ')';

		$query = $db->getQuery(true)->select('content_id, rating_sum, rating_count')->from('#__content_rating')->where($where);

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
		{
			$sums[(int) $row->content_id]['main'] = $row;
		}

		$query = $db->getQuery(true)->select('content_id, field_id, rating_sum, rating_count')->from('#__flexicontent_items_extravote')->where($where);

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
		{
			$sums[(int) $row->content_id][(int) $row->field_id] = $row;
		}

		return $sums;
	}


	/**
	 * Add up the votes of items
	 *
	 * @param   array   $sums          The votes, as returned by getRatingSums()
	 * @param   array   $content_ids   The items to add up
	 *
	 * @return  array   'main' or id of the voting characteristic => object(rating_sum, rating_count)
	 */
	static function addRatingSums($sums, $content_ids)
	{
		$total = array();

		foreach ($content_ids as $_id)
		{
			foreach ($sums[$_id] ?? array() as $xid => $row)
			{
				if (!isset($total[$xid]))
				{
					$total[$xid] = (object) array('rating_sum' => 0, 'rating_count' => 0);
				}

				$total[$xid]->rating_sum   += (int) $row->rating_sum;
				$total[$xid]->rating_count += (int) $row->rating_count;
			}
		}

		return $total;
	}


	/**
	 * Get the votes to display for an item: if the item shares its rating with its language versions, the votes of all of them
	 *
	 * @param   int      $item_id    The id of the item
	 * @param   mixed    $vote       The votes of the item (object, or empty)
	 * @param   object   $field      The voting field
	 * @param   array    $page_ids   Other items of the page, to load their data with the same queries
	 *
	 * @return  mixed    The given votes, or a new object with the total votes
	 */
	static function getSharedVote($item_id, $vote, $field, $page_ids = array())
	{
		static $sums = array();

		$item_id = (int) $item_id;
		$groups  = static::getReviewItemGroups(array_merge(array($item_id), (array) $page_ids), $field);
		$ids     = array_keys($groups[$item_id]);

		if (count($ids) < 2)
		{
			return $vote;
		}

		$missing = array();

		foreach ($groups as $group)
		{
			$missing += array_diff_key($group, $sums);
		}

		if ($missing)
		{
			$found = static::getRatingSums(array_keys($missing));

			foreach (array_keys($missing) as $_id)
			{
				$sums[$_id] = $found[$_id] ?? array();
			}
		}

		$total  = static::addRatingSums($sums, $ids);
		$shared = is_object($vote) ? clone $vote : new \stdClass();

		$shared->rating_sum   = isset($total['main']) ? $total['main']->rating_sum : 0;
		$shared->rating_count = isset($total['main']) ? $total['main']->rating_count : 0;
		unset($total['main']);

		$shared->extra = array();

		foreach ($total as $xid => $row)
		{
			$row->extra_id = $xid;
			$shared->extra[$xid] = $row;
		}

		return $shared;
	}


	/**
	 * Get the item that holds the review of the logged user, among the language versions that share their reviews.
	 * The review form updates / deletes this review, instead of creating one more review
	 *
	 * @param   int      $item_id   The id of the item (displayed page)
	 * @param   object   $field     The voting field
	 *
	 * @return  int      The id of the item with the review of the user, or the given item id if there is none
	 */
	static function getUserReviewItemId($item_id, $field)
	{
		$item_id = (int) $item_id;
		$uid     = (int) \Joomla\CMS\Factory::getApplication()->getIdentity()->id;
		$groups  = static::getReviewItemGroups($item_id, $field);

		if (!$uid || !isset($groups[$item_id]) || count($groups[$item_id]) < 2)
		{
			return $item_id;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = $db->getQuery(true)
			->select('r.content_id')
			->from('#__flexicontent_reviews AS r')
			->where('r.type = ' . $db->Quote('item'))
			->where('r.user_id = ' . $uid)
			->where('r.content_id IN (' . implode(',', array_keys($groups[$item_id])) . ')')
			->where('r.state <> -2')
			->where('CHAR_LENGTH(TRIM(r.text)) > 0')
			// The same review that is displayed as the review of the user
			->order('(r.state = 1) DESC, (r.content_id = ' . $item_id . ') DESC, r.id DESC');

		return (int) $db->setQuery($query, 0, 1)->loadResult() ?: $item_id;
	}


	/**
	 * Get the item that a vote (stars) must be applied to: if the user already voted for another language version
	 * of the item, then that vote is changed, instead of counting one more vote
	 *
	 * @param   int      $item_id   The id of the item (displayed page)
	 * @param   object   $field     The voting field
	 *
	 * @return  int      The id of the item
	 */
	static function getUserVoteItemId($item_id, $field)
	{
		$item_id = (int) $item_id;
		$groups  = static::getReviewItemGroups($item_id, $field);

		if (!isset($groups[$item_id]) || count($groups[$item_id]) < 2)
		{
			return $item_id;
		}

		$ids = array_keys($groups[$item_id]);
		$uid = (int) \Joomla\CMS\Factory::getApplication()->getIdentity()->id;

		// Logged users: their rating is stored in their review record
		if ($uid)
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

			$query = $db->getQuery(true)
				->select('r.content_id')
				->from('#__flexicontent_reviews AS r')
				->where('r.type = ' . $db->Quote('item'))
				->where('r.user_id = ' . $uid)
				->where('r.content_id IN (' . implode(',', $ids) . ')')
				->where('r.state <> -2')
				->order('(r.content_id = ' . $item_id . ') DESC, (CHAR_LENGTH(TRIM(r.text)) > 0) DESC, r.id DESC');

			$found = (int) $db->setQuery($query, 0, 1)->loadResult();

			if ($found)
			{
				return $found;
			}
		}

		// Votes of the current session (the given item is checked first)
		$vote_history = \Joomla\CMS\Factory::getApplication()->getSession()->get('vote_history', array(), 'flexicontent');

		foreach ($ids as $_id)
		{
			if (!empty($vote_history[$_id]))
			{
				return $_id;
			}
		}

		return $item_id;
	}


	/**
	 * Get the ratings without review (records without text) that the logged user gave to the given items
	 *
	 * @param   array   $content_ids   The ids of the items
	 *
	 * @return  array   Objects (id, content_id, average_rating)
	 */
	static function getUserRatingOnlyRecords($content_ids)
	{
		$content_ids = array_values(array_unique(array_map('intval', (array) $content_ids)));
		$uid         = (int) \Joomla\CMS\Factory::getApplication()->getIdentity()->id;

		if (!$uid || !$content_ids)
		{
			return array();
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = $db->getQuery(true)
			->select('r.id, r.content_id, r.average_rating')
			->from('#__flexicontent_reviews AS r')
			->where('r.type = ' . $db->Quote('item'))
			->where('r.user_id = ' . $uid)
			->where('r.content_id IN (' . implode(',', $content_ids) . ')')
			->where('r.state <> -2')
			->where('(r.text IS NULL OR CHAR_LENGTH(TRIM(r.text)) = 0)');

		return $db->setQuery($query)->loadObjectList() ?: array();
	}


	/**
	 * Get the WHERE conditions (array) selecting the reviews that the current user can see, for the given items:
	 * the public sees published + approved reviews with text, the author also sees his own (pending) review,
	 * and moderators (users that can change the state of the reviewed content) also see the pending reviews
	 *
	 * @param   object   $db         The database object
	 * @param   array    $item_ids   The ids of the reviewed items
	 * @param   string   $language   If given, only the reviews that can be read in this language: written in it, or with an
	 *                               up to date translation (and the reviews of the user, and the pending ones for moderators)
	 *
	 * @return  array    The WHERE conditions
	 */
	static function reviewsVisibleWhere($db, $item_ids, $language = '')
	{
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$uid      = (int) $user->id;
		$item_ids = array_values(array_unique(array_map('intval', (array) $item_ids)));

		$visible   = array('r.approved = 1');
		$moderated = array();

		if ($uid)
		{
			$visible[] = 'r.user_id = ' . $uid;

			foreach ($item_ids as $_id)
			{
				if ($user->authorise('core.edit.state', 'com_content.article.' . $_id))
				{
					$moderated[] = $_id;
				}
			}

			if ($moderated)
			{
				$visible[] = 'r.content_id IN (' . implode(',', $moderated) . ')';
			}
		}

		$where = array(
			'r.type = ' . $db->Quote('item'),
			'r.state = 1',
			'CHAR_LENGTH(TRIM(r.text)) > 0',
			'r.content_id IN (' . ($item_ids ? implode(',', $item_ids) : '0') . ')',
			'(' . implode(' OR ', $visible) . ')',
		);

		if ((string) $language !== '')
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/reviewtranslations.php';

			$like = $db->Quote(explode('-', $language)[0] . '-%');

			// Written in the language, a review without language is considered to have the language of its item
			$readable = array(
				'r.language LIKE ' . $like,
				'(r.language = ' . $db->Quote('') . ' AND r.content_id IN (SELECT c.id FROM #__content AS c'
					. ' WHERE c.language = ' . $db->Quote('*') . ' OR c.language LIKE ' . $like . '))',
			);

			$translated = FlexicontentReviewTranslations::getTranslatedReviewIds($item_ids, $language);

			if ($translated)
			{
				$readable[] = 'r.id IN (' . implode(',', $translated) . ')';
			}

			if ($uid)
			{
				$readable[] = 'r.user_id = ' . $uid;
			}

			if ($moderated)
			{
				$readable[] = '(r.approved = 0 AND r.content_id IN (' . implode(',', $moderated) . '))';
			}

			$where[] = '(' . implode(' OR ', $readable) . ')';
		}

		return $where;
	}


	/**
	 * Get the number of (visible) reviews of the given items, with a single query (used for the reviews counter)
	 *
	 * @param   array    $item_ids   The ids of the reviewed items
	 * @param   object   $field      The voting field, if given: the reviews of the language versions that share their reviews are counted too
	 * @param   string   $language   The language of the page (used if the field hides the reviews without translation)
	 *
	 * @return  array    Array of item id => number of reviews
	 */
	static function getItemReviewCounts($item_ids, $field = null, $language = '')
	{
		static $counts = array();

		$item_ids = array_values(array_unique(array_map('intval', (array) $item_ids)));
		$groups   = static::getReviewItemGroups($item_ids, $field);
		$all_ids  = $item_ids;

		foreach ($groups as $group)
		{
			$all_ids = array_merge($all_ids, array_keys($group));
		}

		$all_ids  = array_values(array_unique($all_ids));
		$readable = static::getReviewsReadableLanguage($field, $language);
		$missing  = array_values(array_diff($all_ids, array_keys($counts[$readable] ?? array())));

		if ($missing)
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

			$query = $db->getQuery(true)
				->select('r.content_id, COUNT(*) AS total')
				->from('#__flexicontent_reviews AS r')
				->where(static::reviewsVisibleWhere($db, $missing, $readable))
				->group('r.content_id');

			$found = $db->setQuery($query)->loadAssocList('content_id', 'total');

			foreach ($missing as $_id)
			{
				$counts[$readable][$_id] = (int) ($found[$_id] ?? 0);
			}
		}

		$totals = array();

		foreach ($item_ids as $_id)
		{
			$totals[$_id] = array_sum(array_intersect_key($counts[$readable] ?? array(), $groups[$_id] ?? array($_id => '')));
		}

		return $totals;
	}


	/**
	 * Get the number of stars (1 to $stars) of the rating of a review, rating = percentage (0 - 100)
	 * Same rounding as the SQL condition of reviewStarWhere()
	 *
	 * @param   int|float  $percent  The rating of the review as a percentage
	 * @param   int        $stars    The number of stars of the rating
	 *
	 * @return  int  The number of stars, 0 if the review has no rating
	 */
	static function reviewStarBucket($percent, $stars = 5)
	{
		return (int) $percent > 0 ? max(1, (int) round($percent * max(1, (int) $stars) / 100)) : 0;
	}


	/**
	 * SQL condition: the review has the given rating (number of stars), used by the filter of the reviews list
	 *
	 * @param   int   $star    The number of stars to match
	 * @param   int   $stars   The number of stars of the rating
	 *
	 * @return  string  The SQL condition
	 */
	static function reviewStarWhere($star, $stars = 5)
	{
		return '(r.average_rating > 0 AND GREATEST(1, ROUND(r.average_rating * ' . max(1, (int) $stars) . ' / 100)) = ' . (int) $star . ')';
	}


	/**
	 * Get the distribution of the ratings of the (visible) reviews of an item: number of reviews for each number of stars
	 *
	 * @param   int|array   $item_id   The id of the reviewed item, or the ids of the items that share their reviews
	 * @param   int         $stars     The number of stars of the rating
	 * @param   string      $readable  Only the reviews readable in this language, see getReviewsReadableLanguage()
	 *
	 * @return  array  Array of stars => number of reviews, for 1 to $stars (reviews without rating are not counted)
	 */
	static function getItemReviewDistribution($item_id, $stars = 5, $readable = '')
	{
		$stars = max(1, (int) $stars);
		$db    = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = $db->getQuery(true)
			->select('CAST(GREATEST(1, ROUND(r.average_rating * ' . $stars . ' / 100)) AS UNSIGNED) AS stars, COUNT(*) AS total')
			->from('#__flexicontent_reviews AS r')
			->where(static::reviewsVisibleWhere($db, (array) $item_id, $readable))
			->where('r.average_rating > 0')
			->group('stars');

		$found = $db->setQuery($query)->loadAssocList('stars', 'total') ?: array();
		$dist  = array();

		for ($s = 1; $s <= $stars; $s++)
		{
			$dist[$s] = (int) ($found[$s] ?? 0);
		}

		return $dist;
	}


	/**
	 * Get the review of the current (logged) user for the given item
	 *
	 * @param   int|array   $item_id   The id of the reviewed item, or the ids of the items that share their reviews (the displayed item first)
	 *
	 * @return  object|null   The review (with the author name) or null
	 */
	static function getItemOwnReview($item_id)
	{
		$item_ids = array_values(array_map('intval', (array) $item_id));
		$uid = (int) \Joomla\CMS\Factory::getApplication()->getIdentity()->id;

		if (!$uid)
		{
			return null;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = $db->getQuery(true)
			->select('r.*')
			->select('CASE WHEN u.id IS NOT NULL THEN u.name ELSE r.name END AS author_name')
			->from('#__flexicontent_reviews AS r')
			->join('LEFT', '#__users AS u ON u.id = r.user_id')
			->where(static::reviewsVisibleWhere($db, $item_ids))
			->where('r.user_id = ' . $uid)
			->order('(r.content_id = ' . (int) reset($item_ids) . ') DESC, r.id DESC');

		return $db->setQuery($query, 0, 1)->loadObject() ?: null;
	}


	/**
	 * Get a page of the reviews of an item, newest first, without the review of the current user (it is displayed separately)
	 *
	 * @param   int|array   $item_id   The id of the reviewed item, or the ids of the items that share their reviews:
	 *                                then the reviews in the language of the page are returned first
	 * @param   int   $offset    Number of reviews to skip
	 * @param   int   $limit     Number of reviews to return
	 * @param   int   $star      Return only the reviews with this rating (number of stars), 0: all reviews
	 * @param   int   $stars     The number of stars of the rating
	 * @param   int   $own_id    The review displayed separately as the review of the user (used with several items)
	 * @param   string  $language  The language tag of the page (used with several items)
	 * @param   string  $readable  Only the reviews readable in this language, see getReviewsReadableLanguage()
	 *
	 * @return  array   The reviews (with the author name)
	 */
	static function getItemReviewsPage($item_id, $offset, $limit, $star = 0, $stars = 5, $own_id = 0, $language = '', $readable = '')
	{
		$uid = (int) \Joomla\CMS\Factory::getApplication()->getIdentity()->id;
		$db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$item_ids = array_values(array_map('intval', (array) $item_id));
		$shared   = count($item_ids) > 1;
		$order    = '';

		// Reviews in the language of the page first, for reviews without language: those of the displayed item
		if ($shared)
		{
			$of_item = 'r.content_id = ' . (int) reset($item_ids);
			$order   = $language !== ''
				? '(CASE WHEN r.language = ' . $db->Quote('') . ' THEN (' . $of_item . ')'
					. ' ELSE (r.language LIKE ' . $db->Quote(explode('-', $language)[0] . '-%') . ') END) DESC, '
				: '(' . $of_item . ') DESC, ';
		}

		$query = $db->getQuery(true)
			->select('r.*')
			->select('CASE WHEN u.id IS NOT NULL THEN u.name ELSE r.name END AS author_name')
			->from('#__flexicontent_reviews AS r')
			->join('LEFT', '#__users AS u ON u.id = r.user_id')
			->where(static::reviewsVisibleWhere($db, $item_ids, $readable))
			->order($order . 'r.submit_date DESC, r.id DESC');

		// With several items the user can have more than one (older) review, only the separately displayed one is excluded
		if ($shared && $own_id)
		{
			$query->where('r.id <> ' . (int) $own_id);
		}
		elseif (!$shared && $uid)
		{
			$query->where('r.user_id <> ' . $uid);
		}

		// Only the reviews with the given rating (number of stars)
		if ((int) $star > 0)
		{
			$query->where(static::reviewStarWhere($star, $stars));
		}

		return $db->setQuery($query, max(0, (int) $offset), max(1, (int) $limit))->loadObjectList() ?: array();
	}


	/**
	 * Identify the voter of the 'useful' votes of reviews: logged users by user id, guests by IP address
	 *
	 * @return  array   array(user id, ip), the ip is empty for logged users
	 */
	static function getReviewVoterKey()
	{
		$uid = (int) \Joomla\CMS\Factory::getApplication()->getIdentity()->id;

		return array($uid, $uid ? '' : substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 50));
	}


	/**
	 * Get the 'useful' votes of the current user (or guest IP) for the given reviews
	 *
	 * @param   array   $review_ids   The ids of the reviews
	 *
	 * @return  array   Array of review id => 1 (useful) or 0 (not useful), reviews without a vote are not included
	 */
	static function getReviewUsefulVotes($review_ids)
	{
		$review_ids = array_values(array_unique(array_filter(array_map('intval', (array) $review_ids))));

		if (!$review_ids)
		{
			return array();
		}

		list($uid, $ip) = static::getReviewVoterKey();

		if (!$uid && $ip === '')
		{
			return array();
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = $db->getQuery(true)
			->select('review_id, vote')
			->from('#__flexicontent_reviews_useful')
			->where('review_id IN (' . implode(',', $review_ids) . ')')
			->where('user_id = ' . $uid)
			->where('ip = ' . $db->Quote($ip));

		return array_map('intval', $db->setQuery($query)->loadAssocList('review_id', 'vote'));
	}


	/**
	 * Get the number of stars used for the ratings of reviews (same as the voting field)
	 *
	 * @return  int  The number of stars (1 to 10)
	 *
	 * @since   3.3.0
	 */
	static function getVotingFieldConfig()
	{
		static $field = false;

		if ($field === false)
		{
			$db    = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$field = $db->setQuery('SELECT * FROM #__flexicontent_fields WHERE field_type = ' . $db->Quote('voting'))->loadObject();

			if ($field)
			{
				// The item is passed by reference, so it must be a variable
				$item = (object) array('type_id' => 0);
				FlexicontentFields::loadFieldConfig($field, $item);
			}
		}

		return $field ?: null;
	}

	static function reviewStarsCount()
	{
		static $stars = null;

		if ($stars === null)
		{
			$stars = 5;
			$field = static::getVotingFieldConfig();

			if ($field)
			{
				$resolution = max(5, min(100, (int) $field->parameters->get('rating_resolution', 5)));
				$stars      = (int) $field->parameters->get('rating_stars', 5);
				$stars      = max(1, min(10, $stars > 0 ? min($stars, $resolution) : $resolution));
			}
		}

		return $stars;
	}

	/**
	 * Get the voting characteristics of the composite voting (extra votes) of the voting field
	 *
	 * @param   object  $field  The voting field
	 *
	 * @return  array   xid => object(title, desc), empty if composite voting is disabled
	 */
	static function getVotingCharacteristics($field)
	{
		$chars = array();

		if (!$field || !(int) $field->parameters->get('enable_extra_votes', 0))
		{
			return $chars;
		}

		$extra_votes = preg_split("/[\s]*%%[\s]*/", (string) $field->parameters->get('extra_votes', ''));

		foreach ($extra_votes as $extra_vote)
		{
			if (trim($extra_vote) === '')
			{
				continue;
			}

			$parts = explode('##', $extra_vote);
			$xid   = (int) trim($parts[0]);

			if ($xid < 1)
			{
				continue;
			}

			$chars[$xid] = (object) array(
				'title' => isset($parts[1]) ? trim($parts[1]) : '',
				'desc'  => isset($parts[2]) ? trim($parts[2]) : '',
			);
		}

		return $chars;
	}

	/**
	 * Creates a read-only display of rating stars (e.g. for the rating of a review)
	 *
	 * @param   int     $percent  The rating as a percentage (0 - 100)
	 * @param   int     $stars    The number of stars to display
	 * @param   string  $size     CSS size of each star
	 *
	 * @return  string  The HTML of the stars, self-contained (inline styles)
	 *
	 * @since   3.3.0
	 */
	static function reviewStars($percent, $stars = 5, $size = '1.1em')
	{
		$percent = max(0, min(100, (int) $percent));
		$stars   = max(1, min(10, (int) $stars));
		$size    = htmlspecialchars($size, ENT_QUOTES, 'UTF-8');
		$label   = round($percent * $stars / 100, 1) . ' / ' . $stars;

		$star = '<svg viewBox="0 0 576 512" aria-hidden="true" focusable="false" style="flex:none;width:' . $size . ';height:' . $size . ';"><path fill="currentColor" d="M316.9 18C311.6 7 300.4 0 288.1 0s-23.4 7-28.8 18L195 150.3 51.4 171.5c-12 1.8-22 10.2-25.7 21.7s-.7 24.2 7.9 32.7L137.8 327 113.2 469.7c-2 12 3 24.2 12.9 31.3s23 8 33.8 2.3l128.3-68.5 128.3 68.5c10.8 5.7 23.9 4.9 33.8-2.3s14.9-19.3 12.9-31.3L438.5 327 542.7 225.9c8.6-8.5 11.7-21.2 7.9-32.7s-13.7-19.9-25.7-21.7L381.2 150.3 316.9 18z"/></svg>';
		$row  = str_repeat($star, $stars);

		return '<span class="fc-review-stars" role="img" aria-label="' . $label . '" title="' . $label . '" style="position:relative;display:inline-block;white-space:nowrap;line-height:1;vertical-align:middle;">'
			. '<span style="display:inline-flex;color:#ccc;">' . $row . '</span>'
			. '<span style="position:absolute;left:0;top:0;display:inline-flex;overflow:hidden;width:' . $percent . '%;color:#f5a623;">' . $row . '</span>'
			. '</span>';
	}

	/**
	 * Creates the ajax voting stars system
	 *
	 * @param array $field
	 * @param int or string $xid
	 * @since 1.0
	 */
	static function ItemVote(&$field, $xid, $vote)
	{
		// Check for invalid xid
		if ($xid !== 'main' && $xid !== 'extra' && $xid !== 'all' && !(int) $xid)
		{
			return 'ItemVote(): invalid xid \'' . $xid . '\' was given';
		}

		if (!$vote)
		{
			$vote = new stdClass();
			$vote->rating_sum = $vote->rating_count = 0;
		}
		elseif (!isset($vote->rating_sum) || !isset($vote->rating_sum))
		{
			$vote->rating_sum = $vote->rating_count = 0;
		}

		$html = '';
		$int_xid = (int) $xid;
		$item_id = $field->item_id;
		$review_type = 'item';
		// Reviews are enabled and new submissions are allowed (the review button / list is displayed by the reviews list of the field)
		$add_review_form = (int) ($field->parameters->get('allow_reviews', 0) && $field->parameters->get('allow_submit_review_by', 0));


		// Get extra voting option (composite voting)
		$xids = array();
		$enable_extra_votes = (int) $field->parameters->get('enable_extra_votes', 0);

		// Characteristics are not displayed with the rating (they are rated in the review form only), the overall rating is then read-only
		$extra_hidden = $enable_extra_votes && !(int) $field->parameters->get('extra_show_in_display', 1);

		if ($enable_extra_votes && !$extra_hidden && ($xid === 'all' || $xid === 'extra' || $int_xid))
		{
			// Retrieve and split-up extra vote types, (removing last one if empty)
			$extra_votes = $field->parameters->get('extra_votes', '');
			$extra_votes = preg_split("/[\s]*%%[\s]*/", $extra_votes);

			if (empty($extra_votes[count($extra_votes)-1]))
			{
				unset($extra_votes[count($extra_votes)-1]);
			}

			// Split extra voting ids (xid) and their titles
			foreach ($extra_votes as $extra_vote)
			{
				@list($extra_id, $extra_title, $extra_desc) = explode("##", $extra_vote);
				$xids[$extra_id] = new stdClass();
				$xids[$extra_id]->id    = (int) $extra_id;
				$xids[$extra_id]->title = \Joomla\CMS\Language\Text::_($extra_title);
				$xids[$extra_id]->desc  = \Joomla\CMS\Language\Text::_($extra_desc);
			}
		}

		// Get user current history so that it is reflected on the voting
		$vote_history =Factory::getApplication()->getSession()->get('vote_history', array(),'flexicontent');
		if (!isset($vote_history[$item_id]) || !is_array($vote_history[$item_id]))
		{
			$vote_history[$item_id] = array();
		}

		// Add main voting option
		if ($xid === 'main' || $xid === 'all')
		{
			$vote_label = $field->parameters->get('main_label_show', 1)
				? \Joomla\CMS\Language\Text::_($field->parameters->get('main_label', 'FLEXI_VOTE_AVERAGE_RATING'))
				: '';
			$counter_show_label = $field->parameters->get('main_counter_show_label', 1);
			$html .= flexicontent_html::ItemVoteDisplay(
				$field,
				$item_id,
				$vote->rating_sum,
				$vote->rating_count,
				'main',
				$vote_label,
				$stars_override = 0,
				($allow_vote = !$extra_hidden && (isset($vote->allow_vote) ? $vote->allow_vote : true)),
				$vote_counter = 'default',
				$counter_show_label,
				$add_review_form,
				$xids,
				$review_type
			);
		}

		// Add extra voting option
		if ($xid === 'all' || $xid === 'extra' || ($int_xid && isset($xids[$xid])))
		{
			/**
			 * If integer then add specific voting option for the given XID,
			 * if string (either 'all' or 'extra') then add all extra voting options
			 */
			$_xids = $int_xid
				? array($int_xid => $xids[$int_xid])
				: $xids;

			$counter_show_label = $field->parameters->get('extra_counter_show_label', 1);

			foreach ($_xids as $extra_id => $xid_obj)
			{
				if (!isset($vote->extra[$extra_id]))
				{
					$extra_vote = new stdClass();
					$extra_vote->rating_sum = $extra_vote->rating_count = 0;
					$extra_vote->extra_id = $extra_id;
				}
				else
				{
					$extra_vote = $vote->extra[$extra_id];
				}

				// Display incomplete vote
				if ((int) $extra_id && !isset($vote_history[$item_id]['main']) && isset($vote_history[$item_id][$extra_id]))
				{
					$rating_sum = $vote_history[$item_id][$extra_id];
					$rating_count = 1;
				}
				else
				{
					$rating_sum = 0;
					$rating_count = 0;
				}

				$html .= flexicontent_html::ItemVoteDisplay(
					$field,
					$item_id,
					($extra_vote->rating_sum + $rating_sum),
					($extra_vote->rating_count + $rating_count),
					$extra_vote->extra_id,
					$xid_obj,
					$stars_override = 0,
					($allow_vote = isset($vote->allow_vote) ? $vote->allow_vote : true),
					$vote_counter = 'default',
					$counter_show_label
				);
			}
		}

		return '
		<div class="' . $field->name . '-group">
			' . $html . '
		</div>';
	}


	/**
	 * Method that creates the stars
	 *
	 * @param array				$field
	 * @param int 				$id
	 * @param int			 	$rating_sum
	 * @param int 				$rating_count
	 * @param int or string 	$xid
	 * @since 1.0
	 */
	static function ItemVoteDisplay($field, $id, $rating_sum, $rating_count, $xid, $xiddata='', $stars_override=0, $allow_vote=true, $vote_counter='default', $counter_show_label=true, $add_review_form=0, $xids=array(), $review_type='item', $display_context='')
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return '';

		static $acclvl_names  = null;
		static $star_tooltips = null;
		static $star_classes  = null;

		$user    =Factory::getApplication()->getIdentity();
		$db      =Factory::getContainer()->get(DatabaseInterface::class);
		$cparams = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$app     =Factory::getApplication();
		$view    = $app->input->get('flexi_callview', '', 'cmd');

		// Only label given
		if (!is_object($xiddata))
		{
			$label = $xiddata;
			$desc  = '';
		}

		// Label & description
		else
		{
			$label = $xiddata->title;
			$desc  = $xiddata->desc;
		}

		$int_xid = (int) $xid;


		/**
		 * Find if user has the ACCESS level required for voting
		 */

		 // Note  will need to remove static calculation, if this gets implemented per type
		static $has_acclvl, $acclvl;

		if ($has_acclvl === null)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$acclvl = (int) $field->parameters->get('submit_acclvl', 1);
			$has_acclvl = in_array($acclvl, $aid_arr);
		}


		/**
		 * Calculate NO access actions, (case that user cannot vote)
		 */

		if (!$has_acclvl)
		{
			if ($user->id)
			{
				$no_acc_msg = $field->parameters->get('logged_no_acc_msg', '');
				$no_acc_url = $field->parameters->get('logged_no_acc_url', '');
				$no_acc_doredirect  = (int) $field->parameters->get('logged_no_acc_doredirect', 0);
				$no_acc_askredirect = (int) $field->parameters->get('logged_no_acc_askredirect', 1);
			}
			else
			{
				$no_acc_msg  = $field->parameters->get('guest_no_acc_msg', '');
				$no_acc_url  = $field->parameters->get('guest_no_acc_url', '');
				$no_acc_doredirect  = (int) $field->parameters->get('guest_no_acc_doredirect', 2);
				$no_acc_askredirect = (int) $field->parameters->get('guest_no_acc_askredirect', 1);
			}

			// Decide no access Redirect URLs
			if ($no_acc_doredirect === 2)
			{
				$com_users = 'com_users';
				$no_acc_url = $cparams->get('login_page', 'index.php?option='.$com_users.'&view=login');
			}
			elseif ($no_acc_doredirect === 0)
			{
				$no_acc_url = '';
			}
			// else unchanged


			// Decide no access Redirect Message
			$no_acc_msg = $no_acc_msg ? \Joomla\CMS\Language\Text::_($no_acc_msg, true) : null;

			// Find name of required Access Level
			if (!$no_acc_msg)
			{
				$acclvl_name = '';

				// Retrieve this ONCE (static var)
				if ($acclvl && empty($acclvl_names))
				{
					$acclvl_names = flexicontent_db::getAccessNames();
				}

				$acclvl_name = !empty($acclvl_names[$acclvl])
					? $acclvl_names[$acclvl]
					: 'Access Level: ' . $acclvl . ' not found / was deleted';
				$no_acc_msg = \Joomla\CMS\Language\Text::sprintf('FLEXI_VOTE_NO_ACCESS_TO_VOTE', $acclvl_name);
			}

			$no_acc_msg_redirect = \Joomla\CMS\Language\Text::_($no_acc_doredirect === 2
				? 'FLEXI_VOTE_CONFIM_REDIRECT_TO_LOGIN_REGISTER'
				: 'FLEXI_VOTE_CONFIM_REDIRECT'
			);
		}

		if ($vote_counter !== 'default' && $vote_counter !== '')
		{
			$counter = $vote_counter ? 1 : 0;
		}
		else
		{
			$counter = (int) $field->parameters->get($int_xid ? 'extra_counter' : 'main_counter', 1);
		}

		$class = $field->name . '-row';

		// Display info e.g. counter if unrated, TODO add parameter
		$show_unrated    = (int) $field->parameters->get('show_unrated', 0);
		$show_percentage = (int) $field->parameters->get($int_xid ? 'extra_counter_show_percentage' : 'main_counter_show_percentage', 0);

		// Get number of displayed stars, configuration
		$rating_resolution = (int)$field->parameters->get('rating_resolution', 5);
		$rating_resolution = $rating_resolution >= 5 ? $rating_resolution : 5;
		$rating_resolution = $rating_resolution <= 100 ? $rating_resolution : 100;

		// Get number of displayed stars, configuration
		$rating_stars = (int) ($stars_override ? $stars_override : $field->parameters->get('rating_stars', 5));
		$rating_stars = $rating_stars > $rating_resolution ? $rating_resolution  :  $rating_stars;  // Limit stars to resolution


		static $js_and_css_added = false;

		static $review_title_added = false;
		if (!$review_title_added && $field->parameters->get('allow_reviews', 0))
		{
			Factory::getApplication()->getDocument()->addScriptDeclaration('
				if (typeof window.FC_VOTE_REVIEW_TITLE === "undefined") window.FC_VOTE_REVIEW_TITLE = '.json_encode(\Joomla\CMS\Language\Text::_('FLEXI_VOTE_REVIEW_THIS_ITEM')).';
			');
			$review_title_added = true;
		}

		if (!$js_and_css_added)
		{
			$cparams = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );

			// Load tooltips JS
			if ($cparams->get('add_tooltips', 1)) \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.tooltip');

			$document =Factory::getApplication()->getDocument();
			$document->addStyleSheet(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/css/fcvote.css', array('version' => FLEXI_VHASH));
			self::loadFramework('flexi-lib');
			self::addDeferrableScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/fcvote.js', array('version' => FLEXI_VHASH));

			// The stars are seen before a deferred fcvote.js runs: a click made meanwhile (on a star, or on a button
			// of the reviews) is held, and repeated when the script is there
			if (self::deferAssets())
			{
				$document->addScriptDeclaration('
				(function () {
					var held = null;
					function hold(e) {
						var el = e.target.closest ? e.target.closest("a.fc_dovote, [onclick*=\'fcvote_\']") : null;
						if (!el) return;
						e.preventDefault();
						e.stopImmediatePropagation();
						held = el;
					}
					document.addEventListener("click", hold, true);
					// Deferred scripts have run when this event fires
					document.addEventListener("DOMContentLoaded", function () {
						document.removeEventListener("click", hold, true);
						if (held && window.fcvote_reviews_modal) held.click();
					});
				})();
				');
			}

			// Make the CSRF token available to the JS, via: Joomla.getOptions('csrf.token')
			\Joomla\CMS\HTML\HTMLHelper::_('form.csrf');

			// URL globals + SEF language for fcvote.js (standalone: loaded without flexi_js_common / flexi_tmpl_common)
			$sef_lang_code = '';
			// getLanguages() returns an array of language objects, indexed here by language code
			$site_languages = \Joomla\CMS\Language\LanguageHelper::getLanguages('lang_code');
			$lang_code = \Joomla\CMS\Factory::getApplication()->getLanguage()->getTag();
			if (isset($site_languages[$lang_code]))
			{
				$sef_lang_code = $site_languages[$lang_code]->sef;
			}
			$document->addScriptDeclaration('
				if (typeof window.jbase_url_fc === "undefined") window.jbase_url_fc = '.json_encode(\Joomla\CMS\Uri\Uri::base()).';
				if (typeof window.jroot_url_fc === "undefined") window.jroot_url_fc = '.json_encode(\Joomla\CMS\Uri\Uri::root()).';
				if (typeof window.fc_sef_lang === "undefined") window.fc_sef_lang = '.json_encode((string) $sef_lang_code).';
			');

			// Star size and colors, via voting field parameters (Viewing -> Basic)
			$star_size = (int) $field->parameters->get('stars_size', 24) ?: 24;

			$star_color       = trim($field->parameters->get('stars_color', '#FFB400'));
			$star_color_empty = trim($field->parameters->get('stars_color_empty', '#CCCCCC'));

			// Sanitize colors, allowing HEX notation or CSS color names
			$star_color = preg_match('/^(#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|[a-z]+)$/i', $star_color)
				? $star_color
				: '#FFB400';
			$star_color_empty = preg_match('/^(#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|[a-z]+)$/i', $star_color_empty)
				? $star_color_empty
				: '#CCCCCC';

			$stars_shown = $rating_stars ?: $rating_resolution;
			$element_width = $stars_shown * $star_size;

			$css = '
			/* This is via voting field parameter, please edit field configuration to override them */
			.'.$class.' div.fcvote ul.fcvote_list {
				height:'.$star_size.'px!important;
				width:'.$element_width.'px!important;
				--fcvote-star:'.$star_size.'px;
			}
			.'.$class.' div.fcvote ul.fcvote_list .fcvote-stars-fill {
				width:'.$element_width.'px!important;
			}
			.'.$class.' div.fcvote ul.fcvote_list > li.fcvote-stars {
				color:'.$star_color_empty.'!important;
			}
			.'.$class.' div.fcvote ul.fcvote_list .fcvote-stars-fill {
				color:'.$star_color.'!important;
			}
			';

			$rating_texts = trim($field->parameters->get(
				'rating_texts',
				'FLEXI_VOTE_VERY_POOR, FLEXI_VOTE_POOR, FLEXI_VOTE_FAIR, FLEXI_VOTE_GOOD, FLEXI_VOTE_EXCELLENT'
			));
			$rating_texts = preg_split("/\s*,\s*/u", $rating_texts);

			$star_tooltips = array();
			$star_classes  = array();

			for ($i = 1; $i <= $rating_resolution; $i++)
			{
				$star_zindex  = $rating_resolution - $i + 2;
				$star_percent = (int) round(100 * ($i / $rating_resolution));
				$css .= '.' . $class . ' div.fcvote ul.fcvote_list > .voting-links a.star' . $i . ' { width: ' . $star_percent . '%!important; z-index: ' . $star_zindex . '; }' . "\n";
				$star_classes[$i] = 'star' . $i;

				switch (true)
				{
					case $star_percent <= 20:
						$star_tooltips[$i] = \Joomla\CMS\Language\Text::_(isset($rating_texts[0]) ? $rating_texts[0] : 'FLEXI_VOTE_VERY_POOR');
						break;

					case $star_percent <= 40:
						$star_tooltips[$i] = \Joomla\CMS\Language\Text::_(isset($rating_texts[1]) ? $rating_texts[1] : 'FLEXI_VOTE_POOR');
						break;

					case $star_percent <= 60:
						$star_tooltips[$i] = \Joomla\CMS\Language\Text::_(isset($rating_texts[2]) ? $rating_texts[2] : 'FLEXI_VOTE_FAIR');
						break;

					case $star_percent <= 80:
						$star_tooltips[$i] = \Joomla\CMS\Language\Text::_(isset($rating_texts[3]) ? $rating_texts[3] : 'FLEXI_VOTE_GOOD');
						break;

					default:
						$star_tooltips[$i] = \Joomla\CMS\Language\Text::_(isset($rating_texts[4]) ? $rating_texts[4] : 'FLEXI_VOTE_EXCELLENT');
						break;
				}
				$star_tooltips[$i] .= ' ' . $i . '/' . $rating_resolution;
			}

			// Own star size of the lists (category views and modules)
			$list_size = (int) $field->parameters->get('stars_size_list', 0);

			if ($list_size && $list_size !== $star_size)
			{
				$list_row = '.'.$class.'.fcvote-view-list';
				$css .= '
				'.$list_row.' div.fcvote ul.fcvote_list {
					height:'.$list_size.'px!important;
					width:'.($stars_shown * $list_size).'px!important;
					--fcvote-star:'.$list_size.'px;
				}
				'.$list_row.' div.fcvote ul.fcvote_list .fcvote-stars-fill {
					width:'.($stars_shown * $list_size).'px!important;
				}
				';
			}

			// Compact display (a star and the rating number), both have the color of the stars
			foreach (array('item' => $star_size, 'list' => $list_size ?: $star_size) as $_view_type => $_size)
			{
				$_row = '.'.$class.'.fcvote-view-'.$_view_type;
				$css .= '
				'.$_row.' .fcvote-compact {
					height:'.$_size.'px;
					font-size:'.(int) round($_size * 0.85).'px;
					color:'.$star_color.';
				}
				'.$_row.' .fcvote-compact svg.fcvote-star {
					width:'.$_size.'px;
					height:'.$_size.'px;
				}
				'.$_row.' .fcvote-compact.fcvote-compact-unrated {
					color:'.$star_color_empty.';
				}
				';
			}

			$document->addStyleDeclaration($css);
			$js_and_css_added = true;
		}

		$percent = 0;
		$factor = (int) round(100 / $rating_resolution);

		if ((int) $rating_count !== 0)
		{
			$percent = number_format(((int) $rating_sum / (int) $rating_count) * $factor, 2);
		}
		elseif ($show_unrated === 0)
		{
			$counter = -1;
		}

		// Disable showing vote counter in extra votes
		if ($int_xid)
		{
			$counter !== 2 ?: $counter = 0;
		}

		// Disable showing vote counter in main vote
		else
		{
			$counter !== 3 ?: $counter = 0;
		}

		$nocursor = !$allow_vote
			? 'cursor: unset !important;'
			: '';

		$html_vote_links = '';

		if ($allow_vote)
		{
			// HAS Voting ACCESS
			if ($has_acclvl)
			{
				$href = 'javascript:;';
				$onclick = '';
			}

			// NO Voting ACCESS
			else
			{
				// WITHOUT Redirection
				if (!$no_acc_url)
				{
					$href = 'javascript:;';
					$popup_msg = addcslashes($no_acc_msg, "'");
					$onclick = 'FlexiForm.alert(\''.$popup_msg.'\');';
				}

				// WITH Redirection
				else
				{
					$href = $no_acc_url;
					$popup_msg = addcslashes($no_acc_msg . "\\n\\n" . $no_acc_msg_redirect, "'");

					if ($no_acc_askredirect==2)       $onclick = 'return FlexiForm.confirmLink(this, \''.$popup_msg.'\', event);';
					else if ($no_acc_askredirect==1)  $onclick = 'return FlexiForm.alertLink(this, \''.$popup_msg.'\', event);';
					else                              $onclick = 'return true;';
				}
			}

			$dovote_class = $has_acclvl ? 'fc_dovote' : '';

			// Tooltip of the stars (e.g. 'Good 4/5'), it is displayed by fcvote.js (not by the tooltip library of the site: it was not hidden after clicking), can be disabled in the field configuration
			$show_star_tips = (int) $field->parameters->get('stars_tooltips', 1);

			for ($i = 1; $i <= $rating_resolution; $i++)
			{
				$tip_attrs = $show_star_tips
					? ' data-fcvote-tip="' . htmlspecialchars($star_tooltips[$i], ENT_QUOTES, 'UTF-8') . '" aria-label="' . htmlspecialchars($star_tooltips[$i], ENT_QUOTES, 'UTF-8') . '"'
					: '';

				$html_vote_links .= '
					<li class="voting-links"><a' . (!defined('FLEXI_NO_SITE_ASSETS') ? ' onclick="' . $onclick . '"' : '') . ' href="'.$href.'"'.$tip_attrs.' class="'.$dovote_class.' '.$star_classes[$i].'" data-rel="'.$id.'_'.$xid.'">'.$i.'</a></li>';
			}
		}

		/**
		 * Build the star icons HTML: the row of stars is drawn by CSS (a repeated mask, see fcvote.css), so the markup has
		 * no per-star code: an in-flow layer of empty stars plus 2 clipped overlay layers of filled stars:
		 * 'current-rating' (the average rating) and 'hover-rating' (JS-driven vote preview)
		 * The single star of the compact display is an inline SVG icon (Font Awesome 'star' shape)
		 */
		$star_svg_full  = '<svg class="fcvote-star fcvote-star-full" viewBox="0 0 576 512" aria-hidden="true" focusable="false"><path fill="currentColor" d="M316.9 18C311.6 7 300.4 0 288.1 0s-23.4 7-28.8 18L195 150.3 51.4 171.5c-12 1.8-22 10.2-25.7 21.7s-.7 24.2 7.9 32.7L137.8 327 113.2 469.7c-2 12 3 24.2 12.9 31.3s23 8 33.8 2.3l128.3-68.5 128.3 68.5c10.8 5.7 23.9 4.9 33.8-2.3s14.9-19.3 12.9-31.3L438.5 327 542.7 225.9c8.6-8.5 11.7-21.2 7.9-32.7s-13.7-19.9-25.7-21.7L381.2 150.3 316.9 18z"/></svg>';

		$stars_shown = $rating_stars ?: $rating_resolution;

		/**
		 * Rating microdata: only for the main rating of the item view, and only for the schema.org types for which
		 * Google accepts a nested 'AggregateRating' (it is nested inside the 'itemscope' of the item layout)
		 */
		static $rating_itemtypes = array(
			'SoftwareApplication', 'MobileApplication', 'WebApplication', 'VideoGame', 'Game', 'Product', 'Book', 'Course',
			'Event', 'LocalBusiness', 'Movie', 'Recipe', 'Organization', 'MediaObject', 'MusicRecording', 'MusicPlaylist',
			'Episode', 'CreativeWorkSeason', 'CreativeWorkSeries',
		);

		$add_microdata = (int) $percent && !$int_xid && $view === 'item'
			&& isset($field->item_microdata_itemtype)
			&& in_array($field->item_microdata_itemtype, $rating_itemtypes, true);

		// Lists (category views, modules) and the item view have their own display type and star size
		$callview  = $display_context ?: ($view ?: $app->input->getCmd('view', ''));
		$view_type = $app->isClient('administrator') || $callview === 'item' ? 'item' : 'list';

		// Compact display: only of the main rating (the characteristics of composite voting are always rows of stars)
		$compact = !$int_xid && !$app->isClient('administrator')
			&& (int) $field->parameters->get($view_type === 'item' ? 'stars_display' : 'stars_display_list', 0);

		// In the item view the row of stars replaces the compact display on mouse over, to allow voting
		// (not with 1 - 2 stars, they are narrower than the compact display)
		$expandable = $compact && $view_type === 'item' && $allow_vote && $stars_shown >= 3;

		if ($compact && $view_type === 'item' && $allow_vote && !$expandable)
		{
			$compact = 0;
		}

		$html_stars = $compact && !$expandable ? '' : '
				<ul class="fcvote_list">
					<li class="fcvote-stars"></li>
					<li class="current-rating" style="width:'.(float)$percent.'%;'.$nocursor.'"><span class="fcvote-stars-fill"></span></li>
					<li class="hover-rating"><span class="fcvote-stars-fill"></span></li>
					'.$html_vote_links.'
				</ul>';

		if ($compact)
		{
			$average = (int) $rating_count ? number_format((int) $rating_sum / (int) $rating_count, 1, '.', '') : '';

			$html_compact = '
				<span class="fcvote-compact'.($average === '' ? ' fcvote-compact-unrated' : '').'" data-resolution="'.$rating_resolution.'">
					'.$star_svg_full.'<span class="fcvote-compact-value">'.$average.'</span>
				</span>';

			$html_stars = !$expandable ? $html_compact : '
				<div class="fcvote-compact-wrap" tabindex="0">'.$html_compact.$html_stars.'
				</div>';
		}

		return '
		<div class="'.$class.' '.$class.'_'.$xid.' fcvote-view-'.$view_type.'">
			<div class="fcvote fcvote-box-'.$xid.'">
				<div class="nowrap_box fcvote-label-outer">
					'.($label ? '<div class="fcvote-label xid-'.$xid.'">'.$label.'</div>' : '').'
					<div class="fc-mssg fc-info fc-iblock fc-nobgimage fcvote-count" '.( !$rating_count || (($counter==-1 || $counter==0) && !$show_percentage) ? 'style="display:none;"' : '' ).'>'.
						($show_percentage ? ((int)$percent ? (int)$percent.'%' : '') : '').
						( $counter==-1 || $counter==0 ? '' :
							($show_percentage && (int)$percent ? ' - ' : '').
							($rating_count ? $rating_count : '0').
							($counter_show_label ? ' '.\Joomla\CMS\Language\Text::_( $rating_count!=1 ? 'FLEXI_VOTES' : 'FLEXI_VOTE' ) : '')
						).'
					</div>'.
					(!$add_microdata ? '' : '
					<span itemprop="aggregateRating" itemscope itemtype="https://schema.org/AggregateRating">
						<meta itemprop="ratingValue" content="'.round($percent).'" />
						<meta itemprop="bestRating"  content="100" />
						<meta itemprop="ratingCount" content="'.$rating_count.'" />
					</span>').'
				</div>
				'.$html_stars.'

				'.(!$has_acclvl && $xid === 'main' && $view === 'item'
					? '<p class="fcvote-access-note">'.htmlspecialchars($no_acc_msg, ENT_QUOTES, 'UTF-8').'</p>'
					: '').'
				<div class="fcvote_message" ></div>

				'.( $desc ? '<div class="fcvote-desc">'.$desc.'</div>' :'' ).'
			</div>
		</div>';
	}


	/**
	 * Creates the favourited by user list
	 *
	 * @param array $params
	 * @since 1.0
	 */
	static function favoured_userlist($field, $item, & $favourites, $type='item')
	{
		$layouts_path = null;

		/**
		 * field: 'Favourites' field
		 * item: item or category record
		 * type: 'item' or 'category'
		 * favourites: value (of field)
		 */

		$displayData = array(
			'field'      => $field,
			'item'       => $item,
			'type'       => $type,
			'favourites' => $favourites,
		);

		return \Joomla\CMS\Layout\LayoutHelper::render('flexicontent_fields.favourites.userlist', $displayData, $layouts_path);
	}


	/**
	 * Creates the favourite icons
	 *
	 * @param array $params
	 * @since 1.0
	 */
	static function favicon($field, & $favoured, $item, $type='item')
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return '';

		$layouts_path = null;

		/**
		 * field: 'Favourites' field
		 * item: item or category record
		 * type: 'item' or 'category'
		 * favoured: value (of field)
		 */

		$displayData = array(
			'field'    => $field,
			'item'     => $item,
			'type'     => $type,
			'favoured' => $favoured,
		);

		return \Joomla\CMS\Layout\LayoutHelper::render('flexicontent_fields.favourites.favicon', $displayData, $layouts_path);
	}


	/**
	 * Method to build a list of radio or checkbox buttons
	 *
	 * @return array
	 * @since 1.5
	 */
	static function buildradiochecklist($options, $name, $selected, $buildtype=0, $attribs = '', $tagid=null, $label_class='', $label_on_class='', $fset_attribs='')
	{
		$add_fset = $buildtype==1 || $buildtype==3;
		$selected = is_array($selected) ? $selected : array($selected);
		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );

		// Set input-set attributes and input's label class if not given
		$fset_attribs = !$fset_attribs && $add_fset
			? ' class="radio btn-group group-fcinfo"'
			: $fset_attribs;
		$label_class = !$label_class && $add_fset
			? ''
			: $label_class;
		$label_on_class = !$label_on_class && $add_fset
			? ''
			: $label_on_class;

		$html = $add_fset ? '<fieldset ' . $fset_attribs . '>' : '';
		$n = 0;
		foreach ($options as $value => $text) {
			$tagid_n = $tagid.$n;
			$html .='
			<input type="'.($buildtype > 1 ? 'checkbox' : 'radio').'" '.(in_array($value, $selected) ? ' checked="checked" ' : '').' value="'.$value.'" id="'.$tagid_n.'" name="'.$name.'" '.$attribs.'/>
			<label id="'.$tagid_n.'-lbl" for="'.$tagid_n.'" class="' . (in_array($value, $selected) ? $label_on_class : '') . $label_class.'">'.$text.'</label>
			';
			$n++;
		}
		$html .= $add_fset ? '</fieldset>' : '';
		return $html;
	}


	/**
	 * Method to build the list for types
	 *
	 * @return array
	 * @since 1.5
	 */
	static function buildtypesselect($types, $name, $selected, $displaytype, $attribs = 'class="inputbox"', $tagid=null, $check_perms=false)
	{
		$_list = array();

		if (!is_numeric($displaytype) && is_string($displaytype))
			$_list[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', $displaytype );
		else if ($displaytype)
			$_list[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', \Joomla\CMS\Language\Text::_( 'FLEXI_SELECT_TYPE' ) );

		if ($check_perms)
			$user =Factory::getApplication()->getIdentity();

		$selected_arr = is_array($selected) ? $selected : ($selected ? array($selected) : array());
		foreach ($types as $type)
		{
			$allowed = true;

			if ($check_perms)
			{
				$allowed = !$type->id || in_array($type->id, $selected_arr) || !$type->itemscreatable || $user->authorise('core.create', 'com_flexicontent.type.' . $type->id);
			}

			if ( !$allowed && $type->itemscreatable == 1 ) continue;

			if ( !$allowed && $type->itemscreatable == 2 )
				$_list[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', $type->id, \Joomla\CMS\Language\Text::_($type->name), 'value', 'text', $disabled = true );
			else
				$_list[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', $type->id, \Joomla\CMS\Language\Text::_($type->name));
		}

		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );
		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $_list, $name, $attribs, 'value', 'text', $selected, $tagid );
	}


	/**
	 * Method to build the list of the autors
	 *
	 * @return array
	 * @since 1.5
	 */
	static function buildauthorsselect($list, $name, $selected, $displaytype, $attribs = 'class="inputbox"', $tagid=null)
	{
		$_list = array();

		if (!is_numeric($displaytype) && is_string($displaytype))
			$_list[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', $displaytype );
		else if ($displaytype)
			$_list[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', \Joomla\CMS\Language\Text::_( 'FLEXI_SELECT_AUTHOR' ) );

		$user_id_str = \Joomla\CMS\Language\Text::_('FLEXI_ID') .': ';
		foreach ($list as $item) {
			$_list[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', $item->id, $item->name ? $item->name : $user_id_str . $item->id );
		}

		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );
		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $_list, $name, $attribs, 'value', 'text', $selected, $tagid );
	}


	/**
	 * Method to build the list of the autors
	 *
	 * @return array
	 * @since 1.5
	 */
	static function buildtagsselect($name, $attribs, $selected, $displaytype=1, $tagid=null, $extra_options=array())
	{
		$db =Factory::getContainer()->get(DatabaseInterface::class);
		$query = 'SELECT id, name'
		. ' FROM #__flexicontent_tags'
		. ' ORDER BY name ASC'
		;
		$db->setQuery($query);
		$data = $db->loadObjectList();

		$options = array();
		if (!is_numeric($displaytype) && is_string($displaytype))
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', $displaytype);
		else if ($displaytype)
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', \Joomla\CMS\Language\Text::_( 'FLEXI_SELECT_TAG' ));

		// Optional special entries listed before the tags, array(value => text)
		foreach ($extra_options as $extra_value => $extra_text)
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', $extra_value, $extra_text);

		foreach ($data as $val)
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', $val->id, $val->name);

		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );
		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $options, $name, $attribs, 'value', 'text', $selected, $tagid );
	}


	/**
	 * Method to build the list for types when performing an edit action
	 *
	 * @return array
	 * @since 1.5
	 */
	static function buildfieldtypeslist($list, $name, $selected, $displaytype, $attribs = 'class="inputbox"', $tagid=null)
	{
		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );

		// $displaytype: 0, is ungrouped
		if (!$displaytype)
		{
			ksort( $list, SORT_STRING );
			return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $list, $name, $attribs, 'value', 'text', $selected, $tagid );
		}

		// $displaytype: 1, is grouped
		else
		{
			$attribs = is_array($attribs)
				? ArrayHelper::toString($attribs)
				: $attribs;

			$field_types = array();
			$n = 0;
			$in_grp = false;
			foreach ($list as $key => $data)
			{
				if ( !is_numeric($key) )
				{
					$field_types[$key] = $data;
					$in_grp = true;
				}
				else
				{
					$n = !$in_grp ? $n : ($n + 1);
					$field_types[$n]['items'][] = $data;
					$in_grp = false;
				}
			}

			$xml = new SimpleXMLElement("<element $attribs />");
			$xml = (array)$xml->attributes();
			$attributes = $xml['@attributes'];

			$attribs = array(
				'id' => $tagid, // HTML id for select field
				'group.id' => 'id',
				'list.attr' => $attributes, // array(),  // additional HTML attributes for select field
				'list.translate'=>false, // true to translate
				'option.key'=>'value', // key name for value in data array
				'option.text'=>'text', // key name for text in data array
				'option.attr'=>'attr', // key name for attr in data array
				'list.select'=>$selected, // value of the SELECTED field
			);

			return \Joomla\CMS\HTML\HTMLHelper::_('select.groupedlist', $field_types, $name, $attribs);
		}
	}


	/**
	 * Method to build the file extension list
	 *
	 * @return array
	 * @since 1.5
	 */
	static function buildfilesextlist($name, $attribs, $selected, $displaytype=1, $tagid=null, $extensions=null)
	{
		$db =Factory::getContainer()->get(DatabaseInterface::class);
		$query = 'SELECT DISTINCT ext'
		. ' FROM #__flexicontent_files'
		. ' ORDER BY ext ASC'
		;
		$db->setQuery($query);
		$data = $db->loadColumn();

		if (!is_numeric($displaytype) && is_string($displaytype))
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', $displaytype);
		else if ($displaytype)
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', \Joomla\CMS\Language\Text::_( 'FLEXI_ALL_EXT' ));

		foreach ($extensions === null ? $data : array_intersect($data, $extensions) as $val)
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', $val, $val);

		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );
		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $options, $name, $attribs, 'value', 'text', $selected, $tagid );
	}

	/**
	 * Method to build the uploader list
	 *
	 * @return array
	 * @since 1.5
	 */
	static function builduploaderlist($name, $attribs, $selected, $displaytype=1, $tagid=null)
	{
		$db =Factory::getContainer()->get(DatabaseInterface::class);
		// One row per uploader, by name. The order was that of the file extension of an unspecified file of each uploader
		$query = 'SELECT f.uploaded_by AS uid, u.name AS name'
		. ' FROM (SELECT DISTINCT uploaded_by FROM #__flexicontent_files) AS f'
		. ' LEFT JOIN #__users AS u ON u.id = f.uploaded_by'
		. ' ORDER BY u.name ASC, f.uploaded_by ASC'
		;
		$db->setQuery($query);
		$data = $db->loadObjectList();

		if (!is_numeric($displaytype) && is_string($displaytype))
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', $displaytype);
		else if ($displaytype)
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', '', \Joomla\CMS\Language\Text::_( 'FLEXI_ALL_UPLOADERS' ));

		foreach ($data as $val)
			$options[] = \Joomla\CMS\HTML\HTMLHelper::_( 'select.option', $val->uid, $val->name ?? '' );

		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );
		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $options, $name, $attribs, 'value', 'text', $selected, $tagid );
	}


	/**
	 * Method to build the Joomfish languages list
	 *
	 * @return object
	 * @since 1.5
	 */
	static function buildlanguageslist($name, $attribs, $selected, $displaytype=1, $allowed_langs=null, $published_only=true, $disable_langs=null, $add_all=true, $radio_conf=false)
	{
		$db =Factory::getContainer()->get(DatabaseInterface::class);
		$tagid = null; // ... not provided
		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );

		$selected_found = false;
		$all_langs = FLEXIUtilities::getlanguageslist($published_only, $add_all);
		$user_langs = null;

		if ($allowed_langs)
		{
			$_allowed = array_flip($allowed_langs);

			foreach ($all_langs as $index => $lang)
			{
				if (isset($_allowed[$lang->code]))
				{
					$user_langs[] = $lang;
					// Check if selected language was added to the user langs
					$selected_found = ($lang->code == $selected) ? true : $selected_found;
				}
			}
		}
		else
		{
			$user_langs = $all_langs;
			$selected_found = true;
		}

		if ($disable_langs)
		{
			$_disabled = array_flip($disable_langs);
			$_user_langs = array();

			foreach ($user_langs as $index => $lang)
			{
				if (!isset($_disabled[$lang->code]))
				{
					$_user_langs[] = $lang;
					// Check if selected language was added to the user langs
					$selected_found = ($lang->code == $selected) ? true : $selected_found;
				}
			}
			$user_langs = $_user_langs;
		}

		if (!count($user_langs))
		{
			return "user is not allowed to use any language";
		}

		// Force first language to be selected
		if (!$selected_found)
		{
			$selected = $user_langs[0]->code;
		}

		/**
		 * For radio cases
		 */
		if ($radio_conf && empty($radio_conf['flags']) && empty($radio_conf['texts']))
		{
			$radio_conf['flags'] = $radio_conf['texts'] = 1;
		}

		$required = $radio_conf && !empty($radio_conf['required'])
			? ' required validate-radio '
			: '';

		$langs = array();
		switch ($displaytype)
		{
			// Drop-down SELECT of ALL languages
			case 1: case 2: default:
				// WITH custom prompt to select language
				if (!is_numeric($displaytype) && is_string($displaytype))
				{
					$langs[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  '', $displaytype);
				}

				// WITH empty prompt to select language, e.g. used in items/category manager
				elseif ($displaytype == 2)
				{
					$langs[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  '', \Joomla\CMS\Language\Text::_( 'FLEXI_SELECT_LANGUAGE' ));
				}

				foreach ($user_langs as $lang)
				{
					$langs[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  $lang->code, $lang->name );
				}

				$list = \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $langs, $name, $attribs, 'value', 'text', $selected, $tagid);
				break;

			// RADIO selection of ALL languages (Flag icons only) e.g. item form,
			case 3:
				$checked	= '';
				$list = '<div class="group-fcset fc_input_set">';

				foreach ($user_langs as $lang)
				{
					if ($lang->code == $selected)
					{
						$checked = ' checked="checked"';
					}

					$list .= '<input id="'.$tagid.'_'.$lang->id.'" type="radio" name="'.$name.'" value="'.$lang->code.'"'.$checked.' class="'.$required.'" data-element-grpid="'.$tagid.'" />';
					$list .= '<label class="lang_box" for="'.$tagid.'_'.$lang->id.'" title="'.$lang->name.'" >';

					if ($lang->shortcode === '*')
					{
						$list .= \Joomla\CMS\Language\Text::_('FLEXI_ALL');
					}
					else
					{
						// Add Flag if configure and it exists
						if (!$radio_conf || $radio_conf['flags'])
						{
							$list .= !empty($lang->imgsrc)
								? '<img src="' . $lang->imgsrc . '" alt="' . $lang->name . '" />'
								:  $lang->code;
						}

						// Add text if configured
						if ( !$radio_conf || $radio_conf['texts']==1 ) {
							$list .= $lang->code;
						} else if ( $radio_conf['texts']==2 ) {
							$list .= $lang->title;
						} else if ( $radio_conf['texts']==3 ) {
							$list .= $lang->title_native;
						} else if ( $conf['texts']==4 ) {
							$list .= $lang->name;
						} else {
							$list .= '';
						}
					}

					$list .= '</label>';
					$checked	= '';
				}
				$list .= '</div>';
				break;

			// RADIO selection of ALL languages, with empty default option "Keep original language", e.g. when copying/moving items
			case 4:
				$list  = '<input id="lang9999" type="radio" name="'.$name.'" class="'.$required.'" value="" checked="checked" data-element-grpid="'.$tagid.'" />';
				$list .= '<label class="lang_box" for="lang9999" title="'.\Joomla\CMS\Language\Text::_( 'FLEXI_NOCHANGE_LANGUAGE_DESC' ).'" >';
				$list .= \Joomla\CMS\Language\Text::_( 'FLEXI_NOCHANGE_LANGUAGE' );
				$list .= '</label><div class="fcclear"></div>';
				$list .= '<div class="group-fcset fc_input_set">';

				foreach ($user_langs as $lang)
				{
					$list .= '<input id="'.$tagid.'_'.$lang->id.'" type="radio" name="'.$name.'" class="'.$required.'" value="'.$lang->code.'" data-element-grpid="'.$tagid.'" />';
					$list .= '<label class="lang_box" for="'.$tagid.'_'.$lang->id.'" title="'.$lang->name.'">';

					if ($lang->shortcode === '*')
					{
						$list .= \Joomla\CMS\Language\Text::_('FLEXI_ALL');
					}
					elseif (@$lang->imgsrc)
					{
						$list .= '<img src="'.$lang->imgsrc.'" alt="'.$lang->name.'" />';
					}
					else
					{
						$list .= $lang->name;
					}
					$list .= '&nbsp;</label>';
				}
				$list .= '</div>';
				break;

			// RADIO selection of ALL languages, EXCLUDE selected language, e.g. when translating items into another language
			case 5:

			// Also exclude '*' (ALL) language
			case 7:
				$list = '<div class="group-fcset fc_input_set">';

				foreach ($user_langs as $lang)
				{
					if ($lang->code == $selected) continue;
					if ($displaytype == 7 && $lang->shortcode === '*') continue;

					$list .= '<input id="'.$tagid.'_'.$lang->id.'" type="radio" name="'.$name.'" class="'.$required.'" value="'.$lang->code.'" data-element-grpid="'.$tagid.'" />';
					$list .= '<label class="lang_box" for="'.$tagid.'_'.$lang->id.'" title="'.$lang->name.'">';

					if ($lang->shortcode === '*')
					{
						$list .= \Joomla\CMS\Language\Text::_('FLEXI_ALL');
					} else if (@$lang->imgsrc) {
						$list .= '<img src="'.$lang->imgsrc.'" alt="'.$lang->name.'" />';
					} else {
						$list .= $lang->name;
					}
					$list .= '</label>';
				}
				$list .= '</div>';
				break;

			// RADIO selection of ALL languages, with empty option "Use language column", e.g. used in CSV import view
			case 6:
				$list = '<div class="group-fcset fc_input_set">';

				$checked = $selected == '-99' ? 'checked="checked"' : '';
				$list .= '<input id="lang-99" type="radio" name="'.$name.'" class="'.$required.'" value="-99" '.$checked.' data-element-grpid="'.$tagid.'" />';
				$tooltip_class = ' hasTooltip';
				$tooltip_title = flexicontent_html::getToolTip('FLEXI_USE_LANGUAGE_COLUMN', 'FLEXI_USE_LANGUAGE_COLUMN_TIP', 1, 1);
				$list .= '<label class="lang_box'.$tooltip_class.'" for="lang-99" title="'.$tooltip_title.'">';
				$list .= \Joomla\CMS\Language\Text::_( 'FLEXI_USE_LANGUAGE_COLUMN' );
				$list .= '</label>';

				foreach ($user_langs as $lang)
				{
					$checked = $lang->code==$selected ? 'checked="checked"' : '';
					$list .= '<input id="'.$tagid.'_'.$lang->id.'" type="radio" name="'.$name.'" class="'.$required.'" value="'.$lang->code.'" '.$checked.' data-element-grpid="'.$tagid.'" />';
					$list .= '<label class="lang_box" for="'.$tagid.'_'.$lang->id.'" title="'.$lang->name.'">';
					if ($lang->shortcode === '*')
					{
						$list .= \Joomla\CMS\Language\Text::_('FLEXI_ALL');
					}
					/*elseif (@$lang->imgsrc)
					{
						$list .= '<img src="'.$lang->imgsrc.'" alt="'.$lang->name.'" />';
					}*/
					else
					{
						$list .= $lang->name;
					}
					$list .= '&nbsp;</label>';
				}
				$list .= '</div>';
				break;
		}
		return $list;
	}


	/**
	 * Method to build the Joomfish languages list
	 *
	 * @return object
	 * @since 1.5
	 */
	static function buildstateslist($name, $attribs, $selected, $displaytype=1, $tagid=null, $batch=false)
	{
		static $state_names = null;
		static $state_descrs = null;
		static $state_imgs = null;

		if (!$state_names)
		{
			$state_names = array(
				 1  => \Joomla\CMS\Language\Text::_('FLEXI_PUBLISHED'),
				-5  => \Joomla\CMS\Language\Text::_('FLEXI_IN_PROGRESS'),
				 0  => \Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISHED'),
				-3  => \Joomla\CMS\Language\Text::_('FLEXI_PENDING'),
				-4  => \Joomla\CMS\Language\Text::_('FLEXI_TO_WRITE'),
				 2  => \Joomla\CMS\Language\Text::_('FLEXI_ARCHIVED'),
				-2  => \Joomla\CMS\Language\Text::_('FLEXI_TRASHED'),
				'u' => \Joomla\CMS\Language\Text::_('FLEXI_UNKNOWN'),
			);
			$state_descrs = array(
				 1 => \Joomla\CMS\Language\Text::_('FLEXI_PUBLISH_THIS_ITEM'),
				-5 => \Joomla\CMS\Language\Text::_('FLEXI_SET_STATE_AS_IN_PROGRESS'),
				 0 => \Joomla\CMS\Language\Text::_('FLEXI_UNPUBLISH_THIS_ITEM'),
				-3 => \Joomla\CMS\Language\Text::_('FLEXI_SET_STATE_AS_PENDING'),
				-4 => \Joomla\CMS\Language\Text::_('FLEXI_SET_STATE_AS_TO_WRITE'),
				 2 => \Joomla\CMS\Language\Text::_('FLEXI_ARCHIVE_THIS_ITEM'),
				-2 => \Joomla\CMS\Language\Text::_('FLEXI_TRASH_THIS_ITEM'),
				'' => 'FLEXI_UNKNOWN',
			);
			$state_imgs = array(
				 1 => 'accept.png',
				-5 => 'publish_g.png',
				 0 => 'publish_x.png',
				-3 => 'publish_r.png',
				-4 => 'publish_y.png',
				 2 => 'archive.png',
				-2 => 'trash.png',
				'' => 'unknown.png',
			);
		}

		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option', '', \Joomla\CMS\Language\Text::_(!is_numeric($displaytype) && is_string($displaytype) ? $displaytype : 'FLEXI_DO_NOT_CHANGE'));
		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option', -4, $state_names[-4]);
		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option', -3, $state_names[-3]);
		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option', -5, $state_names[-5]);
		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  1, $state_names[1]);
		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  0, $state_names[0]);
		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option',  2, $state_names[2]);
		$state[] = \Joomla\CMS\HTML\HTMLHelper::_('select.option', -2, $state_names[-2]);

		if ($batch)
		{
			$perms = FlexicontentHelperPerm::getPerm();
			$state = array_values(array_filter($state, static function ($option) use ($perms) {
				return ($perms->CanConfig || $perms->SuperAdmin || !in_array((int) $option->value, array(-3, -4), true))
					&& ($perms->CanArchives || (int) $option->value !== 2);
			}));
		}

		$tagid = $tagid ? $tagid : str_replace( '[', '_', preg_replace('#\]|\[\]#', '',($name)) );

		if ($displaytype == 1 || (!is_numeric($displaytype) && is_string($displaytype)))
		{
			$list = \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $state, $name, $attribs, 'value', 'text', $selected, $tagid);
		}

		elseif ($displaytype == 2)
		{
			$state_ids   = array(1, -5, 0, -3, -4); // published: 1, -5   unpublished: 0, -3, -4
			$state_ids[] = 2;  // archived
			$state_ids[] = -2;  // trashed
			$state_colors= array(1=>'darkgreen', -5=>'darkgreen', 0=>'darkred', -3=>'darkred', -4=>'darkred', 2=>'darkblue', -2=>'gray');

			$img_path = \Joomla\CMS\Uri\Uri::root(true)."/components/com_flexicontent/assets/images/";

			$list = '<div class="group-fcset fc_input_set">';

			$checked = $selected == '-99' ? ' checked="checked"' : '';
			$list .= '<input id="state-99" type="radio" name="state" class="state" value="-99" '.$checked.'/>';
			$tooltip_class = ' hasTooltip';
			$tooltip_title = flexicontent_html::getToolTip('FLEXI_USE_STATE_COLUMN', 'FLEXI_USE_STATE_COLUMN_TIP', 1, 1);
			$list .= '<label class="state_box'.$tooltip_class.'" for="state-99" title="'.$tooltip_title.'">';
			$list .= \Joomla\CMS\Language\Text::_( 'FLEXI_USE_STATE_COLUMN' );
			$list .= '</label>';

			foreach ($state_ids as $i => $state_id)
			{
				//if ($state_id==0 || $state_id==2) $list .= "<br>";
				$checked = $state_id==$selected ? ' checked="checked"' : '';
				$list .= '<input id="state'.$state_id.'" type="radio" name="state" class="state" value="'.$state_id.'" '.$checked.'/>';
				$list .= '<label class="state_box" for="state'.$state_id.'" title="'.$state_names[$state_id].'" style="color:'.$state_colors[$state_id].';">';
				$list .= $state_names[$state_id];
				//$list .= '<img src="'.$img_path.$state_imgs[$state_id].'" width="16" height="16" style="border-width:0;" alt="'.$state_names[$state_id].'" />';
				$list .= '</label>';
			}
			$list .= '</div>';
		}

		else
		{
			$list = 'Bad type in buildstateslist()';
		}

		return $list;
	}


	/**
	 * Method to get the user's Current Language
	 *
	 * @return string
	 * @since 1.5
	 */
	static function getUserCurrentLang($short_tag=true)
	{
		static $UILang = null;
		if ($UILang) return $UILang[$short_tag];

		// Get CURRENT user interface language. Content language can be natively switched in J2.5
		// by using (a) the language switcher module and (b) the Language Filter - System Plugin
		$UILang[false] =Factory::getApplication()->getLanguage()->getTag();
		$UILang[true]  = substr($UILang[false], 0,2);

		return $UILang[$short_tag];
	}


	static function loadComponentLanguage($client = 0)
	{
		static $loaded = array();
		if (isset($loaded[$client])) return;

		if (Factory::getApplication()->isClient('administrator') && $client = 0) return;

		// Load english language file for 'com_flexicontent' and then override with current language file. Do not force a reload for either (not needed)
		Factory::getApplication()->getLanguage()->load('com_flexicontent', ($client ? JPATH_ADMINISTRATOR : JPATH_SITE), 'en-GB', $force_reload = false, $load_default = true);
		Factory::getApplication()->getLanguage()->load('com_flexicontent', ($client ? JPATH_ADMINISTRATOR : JPATH_SITE), null, $force_reload = false, $load_default = true);
		$loaded[$client] = true;
	}


	static function loadModuleLanguage($modulename)
	{
		static $loaded = array();
		if (isset($loaded[$modulename])) return;

		// Load english language file for current module then override (forcing a reload) with current language file
		Factory::getApplication()->getLanguage()->load($modulename, JPATH_SITE, 'en-GB', $force_reload = false, $load_default = true);
		Factory::getApplication()->getLanguage()->load($modulename, JPATH_SITE, null, $force_reload = true, $load_default = true);

		// Load component frontend language file
		flexicontent_html::loadComponentLanguage($client = 0);
		$loaded[$modulename] = true;
	}


	/**
	 * Method to get Site (Frontend) default language
	 * NOTE: ... this is the default language of created content for J1.5, but in J1.6+ is '*' (=all)
	 * NOTE: ... joomfish creates translations in all other languages
	 *
	 * @return string
	 * @since 1.5
	 */
	static function getSiteDefaultLang()
	{
		$languages = \Joomla\CMS\Component\ComponentHelper::getParams('com_languages');
		$lang = $languages->get('site', 'en-GB');
		return $lang;
	}

	static function nl2space($string) {
		if(gettype($string)!="string") return false;
		$strlen = strlen($string);
		$array = array();
		$str = "";
		for($i=0;$i<$strlen;$i++) {
			if(ord($string[$i])===ord("\n")) {
				$str .= ' ';
				continue;
			}
			$str .= $string[$i];
		}
		return $str;
	 }


	/**
		Diff implemented in pure php, written from scratch.
		Copyright (C) 2003  Daniel Unterberger <diff.phpnet@holomind.de>
		Copyright (C) 2005  Nils Knappmeier next version

		This program is free software; you can redistribute it and/or
		modify it under the terms of the GNU General Public License
		as published by the Free Software Foundation; either version 2
		of the License, or (at your option) any later version.

		This program is distributed in the hope that it will be useful,
		but WITHOUT ANY WARRANTY; without even the implied warranty of
		MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
		GNU General Public License for more details.

		You should have received a copy of the GNU General Public License
		along with this program; if not, write to the Free Software
		Foundation, Inc., 59 Temple Place - Suite 330, Boston, MA  02111-1307, USA.

		http://www.gnu.org/licenses/gpl.html

		About:
		I searched a function to compare arrays and the array_diff()
		was not specific enough. It ignores the order of the array-values.
		So I reimplemented the diff-function which is found on unix-systems
		but this you can use directly in your code and adopt for your needs.
		Simply adopt the formatline-function. with the third-parameter of arr_diff()
		you can hide matching lines. Hope someone has use for this.

		Contact: d.u.diff@holomind.de <daniel unterberger>
	**/

	## PHPDiff returns the differences between $old and $new, formatted
	## in the standard diff(1) output format.

	static function PHPDiff($t1,$t2)
	{
		# split the source text into arrays of lines
		//$t1 = explode("\n",$old);
		$x=array_pop($t1);
		if ($x>'') $t1[]="$x\n\\ No newline at end of file";
		//$t2 = explode("\n",$new);
		$x=array_pop($t2);
		if ($x>'') $t2[]="$x\n\\ No newline at end of file";

		# build a reverse-index array using the line as key and line number as value
		# don't store blank lines, so they won't be targets of the shortest distance
		# search
		foreach($t1 as $i=>$x) if ($x>'') $r1[$x][]=$i;
		foreach($t2 as $i=>$x) if ($x>'') $r2[$x][]=$i;

		$a1=0; $a2=0;   # start at beginning of each list
		$actions=array();

		# walk this loop until we reach the end of one of the lists
		while ($a1<count($t1) && $a2<count($t2))
		{
			# if we have a common element, save it and go to the next
			if ($t1[$a1]==$t2[$a2]) { $actions[]=4; $a1++; $a2++; continue; }

			# otherwise, find the shortest move (Manhattan-distance) from the
			# current location
			$best1=count($t1); $best2=count($t2);
			$s1=$a1; $s2=$a2;
			while(($s1+$s2-$a1-$a2) < ($best1+$best2-$a1-$a2)) {
			$d=-1;
			foreach((array)@$r1[$t2[$s2]] as $n)
			if ($n>=$s1) { $d=$n; break; }
			if ($d>=$s1 && ($d+$s2-$a1-$a2)<($best1+$best2-$a1-$a2))
			{ $best1=$d; $best2=$s2; }
			$d=-1;
			foreach((array)@$r2[$t1[$s1]] as $n)
			if ($n>=$s2) { $d=$n; break; }
			if ($d>=$s2 && ($s1+$d-$a1-$a2)<($best1+$best2-$a1-$a2))
			{ $best1=$s1; $best2=$d; }
			$s1++; $s2++;
			}
			while ($a1<$best1) { $actions[]=1; $a1++; }  # deleted elements
			while ($a2<$best2) { $actions[]=2; $a2++; }  # added elements
		}

		# we've reached the end of one list, now walk to the end of the other
		while($a1<count($t1)) { $actions[]=1; $a1++; }  # deleted elements
		while($a2<count($t2)) { $actions[]=2; $a2++; }  # added elements

		# and this marks our ending point
		$actions[]=8;

		# now, let's follow the path we just took and report the added/deleted
		# elements into $out.
		$op = 0;
		$x0=$x1=0; $y0=$y1=0;
		$out1 = array();
		$out2 = array();
		foreach($actions as $act) {
			if ($act==1) { $op|=$act; $x1++; continue; }
			if ($act==2) { $op|=$act; $y1++; continue; }
			if ($op>0) {
				//$xstr = ($x1==($x0+1)) ? $x1 : ($x0+1).",$x1";
				//$ystr = ($y1==($y0+1)) ? $y1 : ($y0+1).",$y1";
				/*if ($op==1) $out[] = "{$xstr}d{$y1}";
				elseif ($op==3) $out[] = "{$xstr}c{$ystr}";*/
				while ($x0<$x1) { $out1[] = $x0; $x0++; }   # deleted elems
				/*if ($op==2) $out[] = "{$x1}a{$ystr}";
				elseif ($op==3) $out[] = '---';*/
				while ($y0<$y1) { $out2[] = $y0; $y0++; }   # added elems
			}
			$x1++; $x0=$x1;
			$y1++; $y0=$y1;
			$op=0;
		}
		//$out1[] = '';
		//$out2[] = '';
		return array($out1, $out2);
	}

	/*static function flexiHtmlDiff($old, $new, $mode=0)
	{
		$t1 = explode(" ",$old);
		$t2 = explode(" ",$new);
		$out = flexicontent_html::PHPDiff( $t1, $t2 );
		$html1 = array();
		$html2 = array();
		foreach($t1 as $k=>$o) {
			if(in_array($k, $out[0])) $html1[] = "<s>".($mode?htmlspecialchars($o, ENT_QUOTES):$o)."</s>";
			else $html1[] = ($mode?htmlspecialchars($o, ENT_QUOTES)."<br>":$o);
		}
		foreach($t2 as $k=>$n) {
			if(in_array($k, $out[1])) $html2[] = "<u>".($mode?htmlspecialchars($n, ENT_QUOTES):$n)."</u>";
			else $html2[] = ($mode?htmlspecialchars($n, ENT_QUOTES)."<br>":$n);
		}
		$html1 = implode(" ", $html1);
		$html2 = implode(" ", $html2);
		return array($html1, $html2);
	}*/

	static function flexiHtmlDiff($before, $after, $mode=0)
	{
		require_once (JPATH_SITE.'/components/com_flexicontent/librairies/phpdiff/diff.php');
		$diff = new fc_diff_class;
		$difference = new stdClass;
		$difference->mode = 'w';
		$difference->patch = true;
		$after_patch = new stdClass;
		if ($diff->FormatDiffAsHtml($before, $after, $difference) && $diff->Patch($before, $difference->difference, $after_patch))
		{
			//echo '<div>Difference</div><div class="frameResults">', $difference->html, '</div>';
			//echo '<div>Patch</div><div class="frameResults">', ($after === $after_patch->after ? 'OK: The patched text matches the text after.' : 'There is a BUG: The patched text (<strong>'.HtmlSpecialChars($after_patch->after).'</strong>) does not match the text after (<strong>'.HtmlSpecialChars($after).'</strong>).'), '</div>';
			return array(
				0 => ($mode ? htmlspecialchars($before, ENT_QUOTES, 'UTF-8') : $before),
				1 => ($mode ? htmlspecialchars($after, ENT_QUOTES, 'UTF-8') : $after),
				2 => ($mode ? $difference->html : htmlspecialchars_decode($difference->html)),
			);
		}
		else
		{
			echo '<div>Error: ', htmlspecialchars($diff->error), '</div>';
			return array(0 => $before . '<br>' . $diff->error, $after);
		}
	}


	/**
	 * Method to retrieve mappings of CORE fields (Names to Types and reverse)
	 *
	 * @return object
	 * @since 1.5
	 */
	static function getJCoreFields($ffield=NULL, $map_maintext_to_introtext=false, $reverse=false) {
		if(!$reverse)  // MAPPING core fields NAMEs => core field TYPEs
		{
			$flexifield = array(
				'title'=>'title',
				'categories'=>'categories',
				'tags'=>'tags',
				'text'=>'maintext',
				'created'=>'created',
				'created_by'=>'createdby',
				'modified'=>'modified',
				'modified_by'=>'modifiedby',
				'hits'=>'hits',
				'document_type'=>'type',
				'version'=>'version',
				'state'=>'state'
			);
			if ($map_maintext_to_introtext)
			{
				$flexifield['introtext'] = 'maintext';
			}
		}
		else    // MAPPING core field TYPEs => core fields NAMEs
		{
			$flexifield = array(
				'title'=>'title',
				'categories'=>'categories',
				'tags'=>'tags',
				'maintext'=>'text',
				'created'=>'created',
				'createdby'=>'created_by',
				'modified'=>'modified',
				'modifiedby'=>'modified_by',
				'hits'=>'hits',
				'type'=>'document_type',
				'version'=>'version',
				'state'=>'state'
			);
			if ($map_maintext_to_introtext)
			{
				$flexifield['maintext'] = 'introtext';
			}
		}
		if($ffield===NULL) return $flexifield;
		return isset($flexifield[$ffield])?$flexifield[$ffield]:NULL;
	}

	static function getFlexiFieldId($jfield=NULL) {
		$flexifields = array(
			'introtext'=>1,
			'text'=>1,
			'created'=>2,
			'created_by'=>3,
			'modified'=>4,
			'modified_by'=>5,
			'title'=>6,
			'hits'=>7,
			'version'=>9,
			'state'=>10,
			'catid'=>13,
		);
		if($jfield===NULL) return $flexifields;
		return isset($flexifields[$jfield])?$flexifields[$jfield]:0;
	}

	static function getFlexiField($jfield=NULL) {
		$flexifields = array(
			'introtext'=>'text',
			'fulltext'=>'text',
			'created'=>'created',
			'created_by'=>'createdby',
			'modified'=>'modified',
			'modified_by'=>'modifiedby',
			'title'=>'title',
			'hits'=>'hits',
			'version'=>'version',
			'state'=>'state'
		);
		if($jfield===NULL) return $flexifields;
		return isset($flexifields[$jfield])?$flexifields[$jfield]:0;
	}


	/**
	 * Method to get types list e.g. when performing an edit action optionally checking 'create' ACCESS for the types
	 *
	 * @return array
	 * @since 1.5
	 */
	static function getTypeslist ( $type_ids=false, $check_perms = false, $published=true )
	{
		// Return cached result
		static $all_types;
		if ( empty( $type_ids ) && isset( $all_types[$check_perms][$published] ) )   return $all_types[$check_perms][$published];

		// Custom type_ids array given, do the query
		$type_ids_list = false;
		if ( !empty($type_ids) && is_array($type_ids) )
		{
			$type_ids = ArrayHelper::toInteger($type_ids);
			$type_ids_list = implode(',', $type_ids);
		}

		$where = array();
		if ($published)
			$where[] = 'published = 1';
		if ($type_ids_list)
			$where[] = 'id IN ('. $type_ids_list .' ) ';

		$db =Factory::getContainer()->get(DatabaseInterface::class);
		$query = 'SELECT * '
				. ' FROM #__flexicontent_types'
				. ($where ? ' WHERE ' . implode(' AND ', $where) : '')
				. ' ORDER BY name ASC';
		$db->setQuery($query);
		$types = $db->loadObjectList('id');
		if ($check_perms)
		{
			$user =Factory::getApplication()->getIdentity();
			$_types = array();
			foreach ($types as $type_id => $type) {
				$allowed = ! $type->itemscreatable || $user->authorise('core.create', 'com_flexicontent.type.' . $type->id);
				if ( $allowed ) $_types[$type_id] = $type;
			}
			$types = $_types;
		}
		if (!$published) {
			foreach ($types as $type_id => $type) {
				if ( !$type->published ) $types[$type_id]->name .= ' -U-';
			}
		}

		// Cache function result
		if ( empty($type_ids ) )  $all_types[$check_perms][$published] = $types;
		return $types;
	}


	/**
	 * Displays a list of the available access view levels
	 *
	 * @param	string	The form field name.
	 * @param	string	The name of the selected section.
	 * @param	string	Additional attributes to add to the select field.
	 * @param	mixed	True to add "All Sections" option or and array of option
	 * @param	string	The form field id
	 *
	 * @return	string	The required HTML for the SELECT tag.
	 */
	static function userlevel($name, $selected, $attribs = '', $extra_options = true, $id = false, $createlist = true)
	{
		static $options;
		if (!$options)
		{
			$db		=Factory::getContainer()->get(DatabaseInterface::class);
			$query	= $db->getQuery(true);
			$query->select('a.id AS value, a.title AS text');
			$query->from('#__viewlevels AS a');
			if (!$createlist)
			{
				$query->where('a.id="'.$selected.'"');
			}
			$query->group('a.id');
			$query->order('a.ordering ASC');
			$query->order('`title` ASC');

			// Get the options.
			$options = $db->setQuery($query)->loadObjectList('value');

			// Return ACCESS LEVEL NAME
			if (!$createlist)
			{
				$_option = reset($options);
				return $_option->text;
			}

			// If params is an array, push these options to the array
			if (is_array($extra_options))
			{
				$options = array_merge($extra_options, $options);
			}
			// If all levels is allowed, push it into the array.
			elseif ($extra_options)
			{
				//array_unshift($options, \Joomla\CMS\HTML\HTMLHelper::_('select.option', '', \Joomla\CMS\Language\Text::_('JOPTION_ACCESS_SHOW_ALL_LEVELS')));
			}
		}

		$ops = $options;

		$selected_arr = is_array($selected) ? $selected : array($selected);
		foreach($selected_arr as $sel)
		{
			if ( !isset($ops[$sel]) ) $ops[] = (object) array('value'=>$sel, 'text'=>$sel);
		}

		return \Joomla\CMS\HTML\HTMLHelper::_('select.genericlist', $ops, $name,
			array(
				'list.attr' => $attribs,
				'list.select' => $selected,
				'id' => $id
			)
		);
	}


	/*
	 * Method to create a Tabset for given label-html arrays
	 * param  string			$date
	 * return boolean			true if valid date, false otherwise
	 */
	static function createFieldTabber( &$field_html, &$field_tab_labels, $class )
	{
		$not_in_tabs = "";

		$output = "<!-- tabber start --><div class='fctabber ".$class."'>"."\n";

		foreach ($field_html as $i => $html) {
			// Hide field when it has no label, and skip creating tab
			$no_label = ! isset( $field_tab_labels[$i] );
			$not_in_tabs .= $no_label ? "<div style='display:none!important'>".$field_html[$i]."</div>" : "";
			if ( $no_label ) continue;

			$output .= "	<div class='tabbertab'>"."\n";
			$output .= "		<h3 class='tabberheading'>".$field_tab_labels[$i]."</h3>"."\n";   // Current TAB LABEL
			$output .= "		".$not_in_tabs."\n";                        // Output hidden fields (no tab created), by placing them inside the next appearing tab
			$output .= "		".$field_html[$i]."\n";                     // Current TAB CONTENTS
			$output .= "	</div>"."\n";

			$not_in_tabs = "";     // Clear the hidden fields variable
		}
		$output .= "</div><!-- tabber end -->";
		$output .= $not_in_tabs;      // Output ENDING hidden fields, by placing them outside the tabbing area
		return $output;
	}


	// * Create a spacer inside Joomla Toolbar
	static function spacer($width = 32)
	{
		static $i = 0;

		$btn_name = 'fc_toolbar_spacer_' . ($i++);
		$toolbar = \Joomla\CMS\Factory::getApplication()->getDocument()->getToolbar('toolbar');
		$toolbar->appendButton('Custom', '<span style="width: ' . (int) $width. 'px; height: 1px; display: inline-block;"></span>', $btn_name);
	}


	// * Create a custom button inside Joomla Toolbar
	static function addToolBarButton(
		$text='Button Text', $btn_name='btnname', $full_js='', $err_msg='', $confirm_msg='', $task='btntask', $extra_js='',
		$list=true, $menu=true, $confirm=true, $btn_class="", $btn_icon="", $attrs='', $auto_add = true, $tag_type='a',
		$tbname = 'toolbar'
	)
	{
		self::loadFramework('flexi-lib');
		if (FLEXI_J40GE) {
		$toolbar = \Joomla\CMS\Toolbar\Toolbar::getInstance($tbname);
		} else {
		$toolbar = \Joomla\CMS\Factory::getApplication()->getDocument()->getToolbar($tbname);
		}		
		$text  = \Joomla\CMS\Language\Text::_($text);
		$class = $btn_icon ? $btn_icon : 'icon-32-'.$btn_name;
		$btn_sm_class = FLEXI_J40GE ? 'btn btn-sm' : 'btn btn-small';

		if ( !$full_js )
		{
			$err_msg = $err_msg ? $err_msg : \Joomla\CMS\Language\Text::sprintf('FLEXI_SELECT_LIST_ITEMS_TO', $btn_name);
			$err_msg = flexicontent_html::escapeJsText(strip_tags($err_msg), "d");
			$confirm_msg = $confirm_msg ? $confirm_msg : \Joomla\CMS\Language\Text::_('FLEXI_ARE_YOU_SURE');
			$confirm_msg = flexicontent_html::escapeJsText(strip_tags($confirm_msg), "d");

			$full_js = $extra_js ."; Joomla.submitbutton('$task');";
			if ($confirm)
			{
				$full_js = "if (await FlexiForm.confirm('".$confirm_msg."')) { ".$full_js." }";
			}
			if (!$menu)
			{
				$full_js = "hideMainMenu(); " . $full_js;
			}
		}

		if ($list)
		{
			$full_js = "if (document.adminForm.boxchecked.value==0) { FlexiForm.alert('".$err_msg."') ;} else { ".$full_js." }";
		}

		if (strpos($full_js, 'await FlexiForm.confirm(') !== false)
		{
			$full_js = "return FlexiForm.runAction(this, async () => { " . $full_js . " });";
		}
		$full_js = "javascript: $full_js";

		$button_html	= '
		<'.$tag_type.' '.($tag_type=='a' ? 'href="javascript:;"' : ($tag_type=='button' ? 'type="button"' : '')).'
			onclick="'.htmlspecialchars($full_js, ENT_QUOTES, 'UTF-8').'"
			class="toolbar ' . $btn_sm_class . ' ' . $btn_class . '"
			' . $attrs . '
		>
			<span class="'.$class.'" aria-hidden="true"></span>
			'.$text.'
		</'.$tag_type.'>';

		// Keep the existing click handler; expose native buttons to Joomla's keyboard shortcuts.
		if (FLEXI_J40GE && $tag_type === 'button' && in_array($btn_name, array('save', 'apply', 'apply_ajax'), true))
		{
			$shortcut_class = $btn_name === 'save' ? 'button-save' : 'button-apply';
			$button_html = '<joomla-toolbar-button>' . str_replace('class="toolbar ', 'class="toolbar ' . $shortcut_class . ' ', $button_html) . '</joomla-toolbar-button>';
		}

		if (!$auto_add)
		{
			return $button_html;
		}
		$toolbar->appendButton('Custom', $button_html, $btn_name);
	}


	// * Create a drop down button menu inside Joomla Toolbar
	static function addToolBarDropMenu($btn_arr, $btn_group_name, $drop_btn = null, $ops = array(), $tbname = 'toolbar')
	{
		if (!defined('FLEXI_NO_SITE_ASSETS')) \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.dropdown');
				if (FLEXI_J40GE) {
		$toolbar = \Joomla\CMS\Toolbar\Toolbar::getInstance($tbname);
		} else {
		$toolbar = \Joomla\CMS\Factory::getApplication()->getDocument()->getToolbar($tbname);
		}
		static $btngroup_id = 0;
		$btngroup_id++;

		if (count($btn_arr) < 2 || !empty($ops['add_inline']))
		{
			if (count($btn_arr) === 1 || !empty($ops['add_inline']))
			{
				foreach ($btn_arr as $btn_name => $btn_html)
				{
					$btn_html = str_replace('_DDI_class_', '', $btn_html);
					$toolbar->appendButton('Custom', $btn_html, $btn_name);
				}
			}

			return;
		}

		if (!empty($ops['drop_class_full']))
		{
			$drop_btn_class = $ops['drop_class_full'];
		}
		else
		{
			$drop_btn_class =
				(FLEXI_J40GE
					? 'btn btn-sm toolbar dropdown-toggle dropdown-toggle-split'
					: 'btn btn-small toolbar dropdown-toggle'
				) .
				(!empty($ops['drop_class_extra'])
					? ' ' . $ops['drop_class_extra']
					: ''
				);
		}
		
		if ($drop_btn)
		{
			$drop_btn = str_replace('<button ', '<button id="btngroup_id_' . $btngroup_id . '" ', $drop_btn);
		}

		$primary_button = str_replace('_DDI_class_', '', array_shift($btn_arr));
		$buttons_html = '
			<div class="buttons btn-group' . (FLEXI_J40GE ? ' dropdown' : '') . '">
				'.$primary_button.'
			  '.($drop_btn ?: '
			  <button type="button" class="' . $drop_btn_class . '"
					' . (FLEXI_J40GE ? ' data-bs-toggle="dropdown" ' : ' data-toggle="dropdown" ') .'
					id="btngroup_id_' . $btngroup_id . '" aria-expanded="false"
					aria-label="' . htmlspecialchars(\Joomla\CMS\Language\Text::_('JOPTIONS'), ENT_QUOTES, 'UTF-8') . '"
				>
			    <span class="caret"></span>
			  </button>').'
				<ul class="dropdown-menu dropdown-menu-right" role="menu" aria-labelledby="btngroup_id_' . $btngroup_id . '">
					<li>' . implode("</li>\n<li>", $btn_arr) . '</li>
				</ul>
			</div>';

		// Add drop-down class to the items
		$buttons_html = str_replace('_DDI_class_', 'dropdown-item', $buttons_html);

		$toolbar->appendButton(
			'Custom',
			$buttons_html,
			$btn_group_name
		);
	}


	// ************************************************************************
	// Calculate CSS classes needed to add special styling markups to the items
	// ************************************************************************
	static function	calculateItemMarkups($items, $params)
	{
		global $globalcats;
		global $globalnoroute;
		$globalnoroute = !is_array($globalnoroute) ? array() : $globalnoroute;

		$db   =Factory::getContainer()->get(DatabaseInterface::class);
		$user =Factory::getApplication()->getIdentity();
		$aids = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);


		// **************************************
		// Get configuration about markups to add
		// **************************************

		// Get addcss parameters
		$mu_addcss_cats = $params->get('mu_addcss_cats', array('featured'));
		$mu_addcss_cats = FLEXIUtilities::paramToArray($mu_addcss_cats);
		$mu_addcss_acclvl = $params->get('mu_addcss_acclvl', array('needed_acc', 'obtained_acc'));
		$mu_addcss_acclvl = FLEXIUtilities::paramToArray($mu_addcss_acclvl);
		$mu_addcss_radded   = $params->get('mu_addcss_radded', 0);
		$mu_addcss_rupdated = $params->get('mu_addcss_rupdated', 0);

		// Calculate addcss flags
		$add_featured_cats = in_array('featured', $mu_addcss_cats);
		$add_other_cats    = in_array('other', $mu_addcss_cats);
		$add_no_acc        = in_array('no_acc', $mu_addcss_acclvl);
		$add_free_acc      = in_array('free_acc', $mu_addcss_acclvl);
		$add_needed_acc    = in_array('needed_acc', $mu_addcss_acclvl);
		$add_obtained_acc  = in_array('obtained_acc', $mu_addcss_acclvl);

		// Get addtext parameters
		$mu_addtext_cats   = $params->get('mu_addtext_cats', 1);
		$mu_addtext_acclvl = $params->get('mu_addtext_acclvl', array('no_acc', 'free_acc', 'needed_acc', 'obtained_acc'));
		$mu_addtext_acclvl = FLEXIUtilities::paramToArray($mu_addtext_acclvl);
		$mu_addtext_radded   = $params->get('mu_addtext_radded', 1);
		$mu_addtext_rupdated = $params->get('mu_addtext_rupdated', 1);

		// Calculate addtext flags
		$add_txt_no_acc       = in_array('no_acc', $mu_addtext_acclvl);
		$add_txt_free_acc     = in_array('free_acc', $mu_addtext_acclvl);
		$add_txt_needed_acc   = in_array('needed_acc', $mu_addtext_acclvl);
		$add_txt_obtained_acc = in_array('obtained_acc', $mu_addtext_acclvl);

		$mu_add_condition_obtainded_acc = $params->get('mu_add_condition_obtainded_acc', 1);

		$mu_no_acc_text   = \Joomla\CMS\Language\Text::_( $params->get('mu_no_acc_text',   'FLEXI_MU_NO_ACC') );
		$mu_free_acc_text = \Joomla\CMS\Language\Text::_( $params->get('mu_free_acc_text', 'FLEXI_MU_NO_ACC') );


		// *******************************
		// Prepare data needed for markups
		// *******************************

		// a. Get Featured categories and language filter their titles
		$featured_cats_parent = $params->get('featured_cats_parent', 0);
		$disabled_cats = $params->get('featured_cats_parent_disable', 1) ? array($featured_cats_parent) : array();
		$featured_cats = array();
		if ( $add_featured_cats && $featured_cats_parent )
		{
			$where[] = isset($globalcats[$featured_cats_parent])  ?
				'id IN (' . $globalcats[$featured_cats_parent]->descendants . ')' :
				'parent_id = '. $featured_cats_parent
				;
			if (!empty($disabled_cats)) $where[] = 'id NOT IN (' . implode(", ", $disabled_cats) . ')';  // optionally exclude category root of featured subtree
			$query = 'SELECT c.id'
				. ' FROM #__categories AS c'
				. (count($where) ? ' WHERE ' . implode( ' AND ', $where ) : '')
				;
			$db->setQuery($query);

			$featured_cats = $db->loadColumn();
			$featured_cats = $featured_cats ? array_flip($featured_cats) : array();

			foreach ($featured_cats as $featured_cat => $i)
			{
				$featured_cats_titles[$featured_cat] = \Joomla\CMS\Language\Text::_($globalcats[$featured_cat]->title);
			}
		}


		// b. Get Access Level names (language filter them)
		if ( $add_needed_acc || $add_obtained_acc )
		{
			$access_names = flexicontent_db::getAccessNames();
		}


		// c. Calculate creation time intervals
		if ( $mu_addcss_radded )
		{
			$nowdate_secs = time();
			$ra_timeframes = trim($params->get('mu_ra_timeframe_intervals', '24h,2d,7d,1m,3m,1y,3y'));
			$ra_timeframes = preg_split("/\s*,\s*/u", $ra_timeframes);

			$ra_names = trim($params->get('mu_ra_timeframe_names', 'FLEXI_24H_RA , FLEXI_2D_RA , FLEXI_7D_RA , FLEXI_1M_RA , FLEXI_3M_RA , FLEXI_1Y_RA , FLEXI_3Y_RA'));
			$ra_names = preg_split("/\s*,\s*/u", $ra_names);

			$unit_hour_map = array('h'=>1, 'd'=>24, 'm'=>24*30, 'y'=>24*365);
			$unit_word_map = array('h'=>'hours', 'd'=>'days', 'm'=>'months', 'y'=>'years');
			$unit_text_map = array(
				'h'=>'FLEXI_MU_HOURS', 'd'=>'FLEXI_MU_DAYS', 'm'=>'FLEXI_MU_MONTHS', 'y'=>'FLEXI_MU_YEARS'
			);
			foreach($ra_timeframes as $i => $timeframe) {
				$unit = substr($timeframe, -1);
				if ( !isset($unit_hour_map[$unit]) ) {
					echo "Improper timeframe ': ".$timeframe."' for recently added content, please fix in configuration";
					continue;
				}
				$timeframe  = (int) $timeframe;
				$ra_css_classes[$i] = '_item_added_within_' . $timeframe . $unit_word_map[$unit];
				$ra_timeframe_secs[$i] = $timeframe * $unit_hour_map[$unit] * 3600;
				$ra_timeframe_text[$i] = @ $ra_names[$i] ? \Joomla\CMS\Language\Text::_($ra_names[$i]) : \Joomla\CMS\Language\Text::_('FLEXI_MU_ADDED') . \Joomla\CMS\Language\Text::sprintf($unit_text_map[$unit], $timeframe);
			}
		}


		// d. Calculate updated time intervals
		if ( $mu_addcss_rupdated )
		{
			$nowdate_secs = time();
			$ru_timeframes = trim($params->get('mu_ru_timeframe_intervals', '24h,2d,7d,1m,3m,1y,3y'));
			$ru_timeframes = preg_split("/\s*,\s*/u", $ru_timeframes);

			$ru_names = trim($params->get('mu_ru_timeframe_names', 'FLEXI_24H_RU , FLEXI_2D_RU , FLEXI_7D_RU , FLEXI_1M_RU , FLEXI_3M_RU , FLEXI_1Y_RU , FLEXI_3Y_RU'));
			$ru_names = preg_split("/\s*,\s*/u", $ru_names);

			$unit_hour_map = array('h'=>1, 'd'=>24, 'm'=>24*30, 'y'=>24*365);
			$unit_word_map = array('h'=>'hours', 'd'=>'days', 'm'=>'months', 'y'=>'years');
			$unit_text_map = array(
				'h'=>'FLEXI_MU_HOURS', 'd'=>'FLEXI_MU_DAYS', 'm'=>'FLEXI_MU_MONTHS', 'y'=>'FLEXI_MU_YEARS'
			);
			foreach($ru_timeframes as $i => $timeframe) {
				$unit = substr($timeframe, -1);
				if ( !isset($unit_hour_map[$unit]) ) {
					echo "Improper timeframe ': ".$timeframe."' for recently updated content, please fix in configuration";
					continue;
				}
				$timeframe  = (int) $timeframe;
				$ru_css_classes[$i] = '_item_updated_within_' . $timeframe . $unit_word_map[$unit];
				$ru_timeframe_secs[$i] = $timeframe * $unit_hour_map[$unit] * 3600;
				$ru_timeframe_text[$i] = @ $ru_names[$i] ? \Joomla\CMS\Language\Text::_($ru_names[$i]) : \Joomla\CMS\Language\Text::_('FLEXI_MU_UPDATED') . \Joomla\CMS\Language\Text::sprintf($unit_text_map[$unit], $timeframe);
			}
		}


		// **********************************
		// Create CSS markup classes per item
		// **********************************
		$public_acclvl = 1;
		foreach ($items as $item)
		{
			$item->css_markups = array();
			//$item->categories = isset($item->categories) ? $item->categories : array();

			// Category markups
			if ( $add_featured_cats || $add_other_cats ) foreach ($item->categories as $item_cat) {
				$is_featured_cat = isset( $featured_cats[$item_cat->id] );

				if ( $is_featured_cat && !$add_featured_cats  ) continue;   // not adding featured cats
				if ( !$is_featured_cat && !$add_other_cats  )   continue;   // not adding other cats
				if ( in_array($item_cat->id, $globalnoroute) )	continue;   // non-linkable/routable 'special' category

				$item->css_markups['itemcats'][] = '_itemcat_'.$item_cat->id;
				$item->ecss_markups['itemcats'][] = ($is_featured_cat ? ' mu_featured_cat' : ' mu_normal_cat') . ($mu_addtext_cats ? ' mu_has_text' : '');
				$item->title_markups['itemcats'][] = $mu_addtext_cats  ?  ($is_featured_cat ? $featured_cats_titles[$item_cat->id] : (isset($globalcats[$item_cat->id]) ? $globalcats[$item_cat->id]->title : ''))  :  '';
			}


			// recently-added Timeframe markups
			if ($mu_addcss_radded) {
				$item_timeframe_secs = $nowdate_secs - strtotime($item->created);
				$mr = -1;

				foreach($ra_timeframe_secs as $i => $timeframe_secs) {
					// Check if item creation time has surpassed this time frame
					if ( $item_timeframe_secs > $timeframe_secs) continue;

					// Check if this time frame is more recent than the best one found so far
					if ($mr != -1 && $timeframe_secs > $ra_timeframe_secs[$mr]) continue;

					// Use current time frame
					$mr = $i;
				}
				if ($mr >= 0) {
					$item->css_markups['timeframe'][] = $ra_css_classes[$mr];
					$item->ecss_markups['timeframe'][] = ' mu_ra_timeframe' . ($mu_addtext_radded ? ' mu_has_text' : '');
					$item->title_markups['timeframe'][] = $mu_addtext_radded ? $ra_timeframe_text[$mr] : '';
				}
			}


			// recently-updated Timeframe markups
			if ($mu_addcss_rupdated) {
				$item_timeframe_secs = $nowdate_secs - strtotime($item->modified);
				$mr = -1;

				foreach($ru_timeframe_secs as $i => $timeframe_secs) {
					// Check if item creation time has surpassed this time frame
					if ( $item_timeframe_secs > $timeframe_secs) continue;

					// Check if this time frame is more recent than the best one found so far
					if ($mr != -1 && $timeframe_secs > $ru_timeframe_secs[$mr]) continue;

					// Use current time frame
					$mr = $i;
				}
				if ($mr >= 0) {
					$item->css_markups['timeframe'][] = $ru_css_classes[$mr];
					$item->ecss_markups['timeframe'][] = ' mu_ru_timeframe' . ($mu_addtext_rupdated ? ' mu_has_text' : '');
					$item->title_markups['timeframe'][] = $mu_addtext_rupdated ? $ru_timeframe_text[$mr] : '';
				}
			}


			// Get item's access levels if this is needed
			if ($add_free_acc || $add_needed_acc || $add_obtained_acc) {
				$all_acc_lvls = array();
				$all_acc_lvls[] = $item->access;
				$all_acc_lvls[] = $item->category_access;
				$all_acc_lvls[] = $item->type_access;
				$all_acc_lvls = array_unique($all_acc_lvls);
			}


			// No access markup
			if ($add_no_acc && !$item->has_access) {
				$item->css_markups['access'][]   = '_item_no_access';
				$item->ecss_markups['access'][] =  ($add_txt_no_acc ? ' mu_has_text' : '');
				$item->title_markups['access'][] = $add_txt_no_acc ? $mu_no_acc_text : '';
			}


			// Free access markup, Add ONLY if item has a single access level the public one ...
			if ( $add_free_acc && $item->has_access && count($all_acc_lvls)==1 && $public_acclvl == reset($all_acc_lvls) )
			{
				$item->css_markups['access'][]   = '_item_free_access';
				$item->ecss_markups['access'][]  = $add_txt_free_acc ? ' mu_has_text' : '';
				$item->title_markups['access'][] = $add_txt_free_acc ? $mu_free_acc_text : '';
			}


			// Needed / Obtained access levels markups
			if ($add_needed_acc || $add_obtained_acc)
			{
				foreach($all_acc_lvls as $all_acc_lvl)
				{
					if ($public_acclvl == $all_acc_lvl) continue;  // handled separately above

					$has_acclvl = in_array($all_acc_lvl, $aids);
					if (!$has_acclvl) {
						if (!$add_needed_acc) continue;   // not adding needed levels
						$item->css_markups['access'][] = '_acclvl_'.$all_acc_lvl;
						$item->ecss_markups['access'][] = ' mu_needed_acclvl' . ($add_txt_needed_acc ? ' mu_has_text' : '');
						$item->title_markups['access'][] = $add_txt_needed_acc ? $access_names[$all_acc_lvl] : '';
					} else {
						if (!$add_obtained_acc) continue; // not adding obtained levels
						if ($mu_add_condition_obtainded_acc==0 && !$item->has_access) continue;  // do not add obtained level markups if item is inaccessible
						$item->css_markups['access'][] = '_acclvl_'.$all_acc_lvl;
						$item->ecss_markups['access'][] = ' mu_obtained_acclvl' . ($add_txt_obtained_acc ? ' mu_has_text' : '');
						$item->title_markups['access'][] = $add_txt_obtained_acc ? $access_names[$all_acc_lvl] : '';
					}
				}
			}
		}
	}

	static function createCatLink($slug, &$non_sef_link, $catmodel=null)
	{
		$menus  =Factory::getApplication()->getMenu();
		$menu   = $menus->getActive();
		$Itemid = $menu ? $menu->id : 0;

		// Get URL variables
		$urlvars = flexicontent_html::getCatViewLayoutVars($catmodel, $use_slug = true);

		// Category link for single/multiple category(-ies)  --OR--  "current layout" link for myitems/author/favs/tags layouts
		$non_sef_link = FlexicontentHelperRoute::getCategoryRoute($slug, $Itemid, $urlvars);
		$category_link = \Joomla\CMS\Router\Route::_($non_sef_link);

		return $category_link;
	}


	static function getCatViewLayoutVars($obj=null, $use_slug = false)
	{
		static $_layout_vars = array();
		if (isset($_layout_vars[$use_slug]))
		{
			return $_layout_vars[$use_slug];
		}

		// Get URL variables
		$app =Factory::getApplication();
		$layout_vars = array();

		$layout_vars['layout']   = $obj && isset($obj->_layout) ? $obj->_layout : $app->input->get('layout', '', 'CMD');

		if (!$use_slug)
		{
			$layout_vars['cid']      = $obj && isset($obj->_id) ? $obj->_id : $app->input->get('cid', 0, 'INT');
			$layout_vars['authorid'] = $obj && isset($obj->_authorid) ? $obj->_authorid : $app->input->get('authorid', 0, 'INT');
			$layout_vars['tagid']    = $obj && isset($obj->_tagid) ? $obj->_tagid : $app->input->get('tagid', 0, 'INT');
		}
		else
		{
			$layout_vars['cid']      = $obj && isset($obj->_id) ? $obj->_id : $app->input->get('cid', 0, 'STRING');
			$layout_vars['authorid'] = $obj && isset($obj->_authorid_slug) ? $obj->_authorid_slug : $app->input->get('authorid', 0, 'STRING');
			$layout_vars['tagid']    = $obj && isset($obj->_tagid_slug) ? $obj->_tagid_slug : $app->input->get('tagid', 0, 'STRING');
		}

		if ($obj && isset($obj->_ids))
		{
			$layout_vars['cids'] = !is_array($obj->_ids)
				? $obj->_ids
				: implode(',' , $obj->_ids);
		}
		else
		{
			$cids = $app->input->get('cids', array(), 'array');

			if (!is_array($cids))
			{
				$cids = preg_replace( '/[^0-9,]/i', '', (string) $cids );
				$cids = explode(',', $cids);
			}

			$cids = ArrayHelper::toInteger($cids);
			$layout_vars['cids'] = implode(',' , $cids);
		}

		$_layout_vars[$use_slug] = $layout_vars;
		return $layout_vars;
	}

	static function getCatViewFilterVars($obj=null)
	{
		$app =Factory::getApplication();
		$jinput = $app->input;

		// Keep only listing parameters, including array filters submitted by the form.
		// The two CSV links set their own pagination.
		$filters = array();
		$keys = array('letter', 'p', 'searchphrase', 'q', 'listall', 'orderby', 'orderby_2nd');
		foreach ($jinput->getArray() as $key => $value)
		{
			if (strpos($key, 'filter') === 0 || in_array($key, $keys, true))
			{
				$filters[$key] = $value;
			}
		}
		$query = http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
		return $query !== '' ? '&' . $query : '';
	}

	// Get Prefix - Suffix - Separator parameters and other common parameters
	static function getDateFieldDisplay($field_parameters, $date = '', $pfx = '')
	{
		// Some variables
		$config =Factory::getApplication()->getConfig();
		$user =Factory::getApplication()->getIdentity();

		// Timezone configuration
		$date_allowtime = $field_parameters->get( $pfx.'date_allowtime', 1 ) ;
		$use_editor_tz  = $field_parameters->get( $pfx.'use_editor_tz', 0 ) ;
		$use_editor_tz  = $date_allowtime ? $use_editor_tz : 0;  // Timezone IS disabled, if time usage is disabled
		$customdate     = $field_parameters->get( $pfx.'custom_date', 'DATE_FORMAT_LC2' ) ;
		$dateformat     = $field_parameters->get( $pfx.'date_format', '' ) ;
		$dateformat = $dateformat && $dateformat != '_custom_' ? \Joomla\CMS\Language\Text::_($dateformat) :
			($field_parameters->get( $pfx.'lang_filter_format', 0) ? \Joomla\CMS\Language\Text::_($customdate) : $customdate);

		$display_tz_logged   = $field_parameters->get( $pfx.'display_tz_logged', 2) ;
		$display_tz_guests   = $field_parameters->get( $pfx.'display_tz_guests', 2) ;
		$display_tz_suffix   = $field_parameters->get( $pfx.'display_tz_suffix', 1) ;

		// Get timezone to use for displaying the date,  this is a string for J2.5 and an (offset) number for J1.5
		if ($user->id) {
			$tz_suffix_type = $display_tz_logged;
		} else {
			$tz_suffix_type = $display_tz_guests;
		}

		// Decide the timezone to use
		$tz_info = '';
		switch ($tz_suffix_type)
		{
			default: // including value -1 for raw for output, see above
			case 0:
				$timezone = 'UTC';
				break;
			case 1:
				$timezone = 'UTC';   // ' UTC+0'
				break;
			case 2:
				$timezone = $config->get('offset');  // Site's timezone
				break;
			case 3:
				$timezone = $user->getParam('timezone' );  // User's local time
				break;
		}

		// Display timezone suffix if this is enabled
		if ($display_tz_suffix && $tz_suffix_type > 0)
		{
			$tz = new DateTimeZone($timezone);
			$tz_offset = $tz->getOffset(new \Joomla\CMS\Date\Date()) / 3600;
			$tz_info =  $tz_offset > 0 ? ' UTC +'.$tz_offset : ' UTC '.$tz_offset;
		}

		// Return date
		try {
			return \Joomla\CMS\HTML\HTMLHelper::_('date', $date, $dateformat, $timezone ) . $tz_info;
		} catch ( Exception $e ) {
			return '';
		}
	}
	
	
	// Get site template full, or name only
	public static function getSiteTemplate($full_path = false)
	{
		static $site_template, $site_template_full_path;

		if ($site_template === null)
		{
			// This does not work in backend because JPATH_THEMES is set to backend folder and folder exists check fails ...
			//$site_template = CMSApplication::getInstance('site')->getTemplate();

			$app =Factory::getApplication();
			$db  =Factory::getContainer()->get(DatabaseInterface::class);
			$site_template = $app->isClient('site')
				? $app->getTemplate()
				: $db->setQuery('SELECT template FROM #__template_styles WHERE client_id = 0 AND home = 1')->loadResult();
			$site_template_full_path = Path::clean(JPATH_SITE . '/templates/' . $site_template);
		}

		return $full_path ? $site_template_full_path : $site_template;
	}

	// Get SEF url regardless of being in backend / frontend
	public static function getSefUrl($url, $xhtml = true, $ssl = null)
	{
		$router = Factory::getContainer()->get(\Joomla\CMS\Router\SiteRouter::class);
		$url    = $router->build($url)->toString();

		return $url;
	}


	/** @deprecated Joomla's media field no longer needs per-template layouts. */
	public static function install_template_overrides($display_mssg = false)
	{
	}


	/**
	 * Method to diplay field showing inherited value
	 *
	 * @access	private
	 * @return	void
	 * @since	1.5
	 */
	public static function getInheritedFieldDisplay($field, $params, $_v = null)
	{
		$_v = $params ? $params->get($field->fieldname) : $_v;

		if ($_v === '' || $_v === null)
		{
			return $field->input;
		}

		elseif ($field->getAttribute('type')==='fcordering' || $field->getAttribute('type')==='list' || ($field->getAttribute('type')==='multilist' && $field->getAttribute('subtype')==='list'))
		{
			$_v = htmlspecialchars( $_v, ENT_COMPAT, 'UTF-8' );
			if (preg_match('/<option\s*value="' . preg_quote($_v, '/') . '"\s*>(.*?)<\/option>/', $field->input, $matches))
			{
				return str_replace(
					\Joomla\CMS\Language\Text::_('FLEXI_USE_GLOBAL'),
					\Joomla\CMS\Language\Text::_('FLEXI_USE_GLOBAL') . ' (' . $matches[1] . ')',
					$field->input);
			}
		}

		elseif ($field->getAttribute('type')==='radio' || $field->getAttribute('type')==='fcradio' || ($field->getAttribute('type')==='multilist' && $field->getAttribute('subtype')==='radio'))
		{
			$_v = htmlspecialchars( $_v, ENT_COMPAT, 'UTF-8' );
			$has_btn_check = strpos($field->input, 'btn-check') !== 0;
			return str_replace(
				'value="'.$_v.'"',
				'value="'.$_v.'" class="fc-inherited-value' . ($has_btn_check ? ' btn-check' : '') . '" ',
				$field->input);
		}

		elseif ($field->getAttribute('type')==='fccheckbox' && is_array($_v))
		{
			$_input = $field->input;
			foreach ($_v as $v)
			{
				$v = htmlspecialchars( $v, ENT_COMPAT, 'UTF-8' );
				$_input = str_replace(
					'value="'.$v.'"',
					'value="'.$v.'" class="fc-inherited-value" ',
					$_input);
			}
			return $_input;
		}

		elseif ($field->getAttribute('type')==='text' || $field->getAttribute('type')==='fcmedia' || $field->getAttribute('type')==='media')
		{
			$_v = htmlspecialchars( preg_replace('/[\n\r]/', ' ', $_v), ENT_COMPAT, 'UTF-8' );
			return str_replace(
				'<input ',
				'<input placeholder="'.$_v.'" ',
				preg_replace('/^(\s*<input\s[^>]+)placeholder="[^"]+"/i', '\1 ', $field->input)
			);
		}
		elseif ($field->getAttribute('type')==='textarea')
		{
			$_v = htmlspecialchars(preg_replace('/[\n\r]/', ' ', $_v), ENT_COMPAT, 'UTF-8' );
			return str_replace(
				'<textarea ',
				'<textarea placeholder="'.$_v.'" ',
				preg_replace('/^(\s*<textarea\s[^>]+)placeholder="[^"]+"/i', '\1 ', $field->input)
			);
		}

		elseif ( method_exists($field, 'setInherited') )
		{
			$field->setInherited($_v);
			return $field->input;
		}

		return $field->input;
	}


	/**
	 * Render the version history table of an item.
	 * Shared by the item form and the Ajax pagination endpoint, so both renderings
	 * always stay identical (including the comparison link's opening mode).
	 *
	 * @param   array   $versions  Rows from ParentClassItem::getVersionList()
	 * @param   object  $item      Item (needs id, created, creator, current version)
	 * @param   array   $options   Rendering options, see renderVersionRow()
	 *
	 * @return  string
	 */
	public static function renderVersionsTable($versions, $item, $options)
	{
		$html = '<table class="table table-sm fc-version-table">'
			. '<thead><tr>'
			. '<th scope="col">' . \Joomla\CMS\Language\Text::_('FLEXI_VERSION') . '</th>'
			. '<th scope="col">' . \Joomla\CMS\Language\Text::_('JDATE') . '</th>'
			. '<th scope="col">' . \Joomla\CMS\Language\Text::_('JAUTHOR') . '</th>'
			. '<th scope="col">' . \Joomla\CMS\Language\Text::_('FLEXI_VERSION_BACKUP') . '</th>'
			. '<th scope="col">' . \Joomla\CMS\Language\Text::_('FLEXI_ACTIONS') . '</th>'
			. '</tr></thead><tbody>';

		if (empty($item->id))
		{
			$html .= '<tr><td colspan="5" class="versions-first">'
				. \Joomla\CMS\Language\Text::_('FLEXI_NEW_ARTICLE')
				. '</td></tr>';
		}
		else
		{
			foreach ($versions as $version)
			{
				if ((int) $version->nr > 0)
				{
					$html .= self::renderVersionRow($version, $item, $options);
				}
			}
		}

		return $html . '</tbody></table>';
	}


	/**
	 * Render one row of the version history table.
	 *
	 * Expected options:
	 *   item_id, current_version, is_site, allow_comparing, can_keep, task_items, token, date_format
	 *
	 * @return  string
	 */
	public static function renderVersionRow($version, $item, $options)
	{
		$nr       = (int) $version->nr;
		$isSite   = !empty($options['is_site']);
		$current  = (int) $options['current_version'];
		$isCurrent = $nr === $current;
		$isKept   = !empty($version->keep);
		$dateFormat = !empty($options['date_format'])
			? $options['date_format']
			: 'd/M H:i';
		$taskItems = isset($options['task_items']) ? $options['task_items'] : 'task=items.';
		$token    = isset($options['token']) ? $options['token'] : \Joomla\CMS\Session\Session::getFormToken();
		$itemId   = (int) $options['item_id'];
		$compareMode = isset($options['compare_mode']) ? $options['compare_mode'] : 'inline';

		$classes = array('fc-version-row');
		if ($isCurrent) $classes[] = 'active-version';
		if ($isKept)    $classes[] = 'is-kept';

		$author = $nr === 1
			? (isset($item->creator) ? $item->creator : '')
			: $version->modifier;
		$author = self::striptagsandcut($author, 25);

		// Permanent backup marker (one per item, excluded from rotation)
		$keepCell = '<td class="versions fc-version-keep-cell">';
		if (!empty($options['can_keep']) && !$isSite)
		{
			$keepUrl = \Joomla\CMS\Uri\Uri::base(true) . '/index.php?option=com_flexicontent&task=items.setversionkeep&format=raw'
				. '&id=' . $itemId . '&version=' . $nr . '&' . $token . '=1';
			$keepLabel = $isKept
				? \Joomla\CMS\Language\Text::sprintf('FLEXI_VERSION_UNKEEP', $nr)
				: \Joomla\CMS\Language\Text::sprintf('FLEXI_VERSION_KEEP', $nr);
			$keepIcon = $isKept ? 'icon-lock' : 'icon-unlock';
			$keepCell .= '<a href="javascript:;" data-keep-url="' . htmlspecialchars($keepUrl, ENT_COMPAT, 'UTF-8') . '"'
				. ' class="fc-version-keep hasTooltip'
				. ($isKept ? ' is-kept' : ' is-unlocked') . '" title="' . htmlspecialchars($keepLabel, ENT_COMPAT, 'UTF-8') . '"'
				. ' data-version="' . $nr . '">'
				. '<span class="' . $keepIcon . '" aria-hidden="true"></span>'
				. '<span class="visually-hidden">' . htmlspecialchars($keepLabel, ENT_COMPAT, 'UTF-8') . '</span>'
				. '</a>';
		}
		elseif ($isKept)
		{
			$keepCell .= '<span class="icon-lock text-warning" aria-hidden="true"></span>';
		}
		$keepCell .= '</td>';

		// Comment tooltip
		$comment = !empty($version->comment)
			? $version->comment
			: \Joomla\CMS\Language\Text::_('FLEXI_NO_VERSION_COMMENT');
		$tooltip = \Joomla\CMS\HTML\HTMLHelper::tooltipText(
			\Joomla\CMS\Language\Text::_('FLEXI_COMMENT'),
			$comment,
			0,
			1
		);
		// tooltipText() already escapes its output when $escape = 1 (as passed above)
		$actions = '<a href="javascript:;" class="hasTooltip fc-version-comment" title="' . $tooltip . '">'
			. '<span class="icon-comment" aria-hidden="true"></span>'
			. '<span class="visually-hidden">' . \Joomla\CMS\Language\Text::_('FLEXI_COMMENT') . '</span>'
			. '</a>';

		// Compare with current version: new browser tab (inline) or Joomla dialog (popup)
		if (!$isSite && !$isCurrent && !empty($options['allow_comparing']))
		{
			$compareUrl = 'index.php?option=com_flexicontent&view=itemcompare&cid[]=' . $itemId
				. '&version=' . $nr . '&tmpl=component';
			$compareLabel = \Joomla\CMS\Language\Text::_('FLEXI_COMPARE_WITH_CURRENT_VERSION');

			if ($compareMode === 'popup')
			{
				$dialogOptions = array(
					'popupType'  => 'iframe',
					'src'        => \Joomla\CMS\Uri\Uri::base(true) . '/' . $compareUrl,
					'textHeader' => $compareLabel . ' #' . $nr,
					'width'      => '90%',
					'height'     => '85%',
				);
				$actions .= ' <a class="fc-version-compare hasTooltip" href="' . htmlspecialchars($compareUrl, ENT_COMPAT, 'UTF-8') . '"'
					. ' data-joomla-dialog="' . htmlspecialchars(json_encode($dialogOptions, JSON_UNESCAPED_SLASHES), ENT_COMPAT, 'UTF-8') . '"'
					. ' title="' . htmlspecialchars($compareLabel, ENT_COMPAT, 'UTF-8') . '">'
					. '<span class="icon-eye-open" aria-hidden="true"></span>'
					. '<span class="visually-hidden">' . $compareLabel . '</span>'
					. '</a>';
			}
			else
			{
				$actions .= ' <a class="fc-version-compare hasTooltip" href="' . htmlspecialchars($compareUrl, ENT_COMPAT, 'UTF-8') . '"'
					. ' target="_blank" rel="noopener noreferrer"'
					. ' title="' . htmlspecialchars($compareLabel, ENT_COMPAT, 'UTF-8') . '">'
					. '<span class="icon-eye-open" aria-hidden="true"></span>'
					. '<span class="visually-hidden">' . $compareLabel . '</span>'
					. '</a>';
			}
		}

		// Restore (loads the version into the edit form)
		if (!$isSite)
		{
			if ($isCurrent)
			{
				$actions .= ' <span class="fc-version-current badge bg-success">'
					. \Joomla\CMS\Language\Text::_('FLEXI_CURRENT') . '</span>';
			}
			else
			{
				$restoreUrl = 'index.php?option=com_flexicontent&' . $taskItems . 'edit'
					. '&cid[]=' . $itemId . '&version=' . $nr . '&' . $token . '=1';
				$restoreLabel = \Joomla\CMS\Language\Text::sprintf('FLEXI_REVERT_TO_THIS_VERSION', $nr);
				$actions .= ' <a href="javascript:;" class="fc-version-restore hasTooltip"'
					. ' data-restore-url="' . htmlspecialchars(\Joomla\CMS\Uri\Uri::base(true) . '/' . $restoreUrl, ENT_COMPAT, 'UTF-8') . '"'
					. ' title="' . htmlspecialchars($restoreLabel, ENT_COMPAT, 'UTF-8') . '">'
					. '<span class="icon-undo" aria-hidden="true"></span>'
					. '<span class="visually-hidden">' . $restoreLabel . '</span>'
					. '</a>';
			}
		}

		return '<tr class="' . implode(' ', $classes) . '" data-version="' . $nr . '">'
			. '<td class="versions fc-version-nr">#' . $nr . '</td>'
			. '<td class="versions fc-version-date">' . \Joomla\CMS\HTML\HTMLHelper::_('date', ($nr === 1 ? $item->created : $version->date) ?: '', $dateFormat) . '</td>'
			. '<td class="versions fc-version-author">' . htmlspecialchars($author, ENT_COMPAT, 'UTF-8') . '</td>'
			. $keepCell
			. '<td class="versions fc-version-actions">' . $actions . '</td>'
			. '</tr>';
	}
}
