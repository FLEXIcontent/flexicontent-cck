<?php
/**
 * @version 1.5 stable $Id: install.php 1789 2013-10-15 02:25:46Z ggppdk $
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

defined( '_JEXEC' ) or die( 'Restricted access' );


// Joomla version variables
if (!defined('FLEXI_J16GE') || !defined('FLEXI_J30GE'))
{
	$jversion = new \Joomla\CMS\Version;
}
if (!defined('FLEXI_J16GE'))   define('FLEXI_J16GE', version_compare( $jversion->getShortVersion(), '1.6.0', 'ge' ) );
if (!defined('FLEXI_J30GE'))   define('FLEXI_J30GE', version_compare( $jversion->getShortVersion(), '3.0.0', 'ge' ) );
if (!defined('FLEXI_J40GE'))   define('FLEXI_J40GE', version_compare( $jversion->getShortVersion(), '4.0.0', 'ge' ) );

class com_flexicontentInstallerScript
{
	/**
	 * The storage engine of the DB tables of a NEW installation: 'InnoDB' or 'MyISAM'.
	 * Existing sites are never changed by an upgrade, they have an optional dashboard task for it
	 */
	const NEW_INSTALL_ENGINE = 'InnoDB';

	private $tablesBeforeInstall = array();

	public $release;
	public $release_existing;
	public $minimum_joomla_release;

	/*
	* $parent is the class calling this method.
	* $type is the type of change (install, update or discover_install, not uninstall).
	* preflight runs before anything else and while the extracted files are in the uploaded temp folder.
	* If preflight returns false, Joomla will abort the update and undo everything already done.
	*/
	function preflight( $type, $parent )
	{
		// Try to increment some limits
		@ set_time_limit( 150 );   // try to set execution time 2.5 minutes
		ignore_user_abort( true ); // continue execution if client disconnects

		// Try to increment memory limits
		$memory_limit	= trim( @ ini_get( 'memory_limit' ) );
		if ( $memory_limit )
		{
			switch (strtolower(substr($memory_limit, -1)))
			{
				case 'm': $memory_limit = (int)substr($memory_limit, 0, -1) * 1048576; break;
				case 'k': $memory_limit = (int)substr($memory_limit, 0, -1) * 1024; break;
				case 'g': $memory_limit = (int)substr($memory_limit, 0, -1) * 1073741824; break;
				case 'b':
				switch (strtolower(substr($memory_limit, -2, 1)))
				{
					case 'm': $memory_limit = (int)substr($memory_limit, 0, -2) * 1048576; break;
					case 'k': $memory_limit = (int)substr($memory_limit, 0, -2) * 1024; break;
					case 'g': $memory_limit = (int)substr($memory_limit, 0, -2) * 1073741824; break;
					default : break;
				} break;
				default: break;
			}
			if ( $memory_limit < 16000000 ) @ ini_set( 'memory_limit', '16M' );
			if ( $memory_limit < 32000000 ) @ ini_set( 'memory_limit', '32M' );
			if ( $memory_limit < 64000000 ) @ ini_set( 'memory_limit', '64M' );
			if ( $memory_limit < 12800000 ) @ ini_set( 'memory_limit', '128M' );
		}

		// First check PHP minimum version is running
		$PHP_VERSION_NEEDED = '8.2.0';
		if (version_compare(PHP_VERSION, $PHP_VERSION_NEEDED, '<'))
		{
			// load english language file for 'com_flexicontent' component then override with current language file
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, 'en-GB', true);
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR, null, true);

			\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_UPGRADE_PHP_VERSION_GE', $PHP_VERSION_NEEDED), 'warning');
			return false;
		}

		// Get existing manifest data
		$existing_manifest = $this->getExistingManifest();

		// Must be known before the new files are copied
		$this->oldDefaultHeights = $type == 'update' && $this->_hasOldDefaultHeights(JPATH_ADMINISTRATOR . '/components/com_flexicontent/config.xml');

		// Get Joomla version
		$jversion = new \Joomla\CMS\Version();

		// File version of new manifest file
		$this->release = $parent->getManifest()->version;

		// File version of existing manifest file
		$this->release_existing = $existing_manifest[ 'version' ];

		// Manifest file minimum Joomla version
		$this->minimum_joomla_release = (string) $parent->getManifest()->attributes()->version;

		// Only execute during install / update not during uninstallation (J4 will run post flight during uninstall too)
		if ($type=='update' || $type=='install') :
		?>

		<table style="border-collapse: collapse; background-color: transparent;">
			<tr>
				<td valign="top">
		    	<img src="<?php echo 'components/com_flexicontent/assets/images/logo.png'; ?>" style="width:300px; margin: 0px 48px 0px 0px;" alt="FLEXIcontent Logo" />
				</td>
				<td valign="top">
	     	 	<span><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_DESCRIPTION'); ?></></span><br />
	      	<font class="small">by <a href="http://www.flexicontent.org" target="_blank">Emmanuel Danan</a>,
	      	<font class="small">by <a href="http://www.flexicontent.org" target="_blank">Georgios Papadakis</a>,
	      	<font class="small">by <a href="http://www.flexicontent.org" target="_blank">Berges Yannick</a>,
	      	<font class="small">by <a href="http://www.flexicontent.org" target="_blank">Suriya Kaewmungmuang</a>,
					<br/>
	      	<font class="small">and <a href="http://www.marvelic.co.th" target="_blank">Marvelic Engine Co.,Ltd.</a><br/>
				</td>
			</tr>

		</table>

		<?php
		echo '
		<div class="alert alert-info" style="margin:32px 0px 0px 0px;">' .\Joomla\CMS\Language\Text::_('Performing prior to installation tasks ... '). '
		<br/>
		<ul>
			<li>
				' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_REQUIRED_PHPVER') . '
				' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_MIN').': <span class="badge bg-info badge-info">' . $PHP_VERSION_NEEDED . '</span>
				' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_CURRENT').': <span class="badge bg-success badge-success">' . PHP_VERSION . '</span>
			</li>
		';

		// Check that current Joomla release is not older than minimum required
		if ( version_compare($jversion->getShortVersion(), $this->minimum_joomla_release, 'lt') )
		{
			echo '</ul>';
			\Joomla\CMS\Factory::getApplication()->enqueueMessage('Cannot install com_flexicontent in a Joomla release prior to ' . $this->minimum_joomla_release, 'warning');
			return false;
		}
		else
		{
			echo '
				<li>
					' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_REQUIRED_JVER') . '
					' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_MIN').': <span class="badge bg-info badge-info">' . $this->minimum_joomla_release . '</span>
					' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_CURRENT').': <span class="badge bg-success badge-success">' . $jversion->getShortVersion() . '</span>
				</li>';
		}

		// Print message about installing / updating / downgrading FLEXIcontent
		$downgrade_allowed = true;
		if ($type=='update')
		{
			if ( !$downgrade_allowed && version_compare( $this->release, $this->release_existing, '<' ) )
			{
				$from_to = ''
					.\Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_FROM'). ' <span class="badge bg-info badge-info">' .$this->release_existing. '</span> '
					.\Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_TO'). ' <span class="badge bg-warning badge-warning">' .$this->release. '</span> ';
				// ?? Abort if the component being installed is not newer than the currently installed version
				//echo '</ul>';
				\Joomla\CMS\Factory::getApplication()->enqueueMessage('Can not perform downgrade of FLEXIcontent ' . $from_to, 'warning');
				return false;
				echo '</ul>';
				return false;  // Returning false here would abort
			}
		}

		echo '
		</ul>
		</div>
		';

		endif; // type == install / update

		// Set a flag about FLEXIcontent being installed (1) or upgraded (0)
		define('FLEXI_NEW_INSTALL', $type=='install' ? 1 : 0);
		if (FLEXI_NEW_INSTALL && self::NEW_INSTALL_ENGINE === 'InnoDB')
		{
			// CREATE TABLE IF NOT EXISTS leaves old tables in place, including backups with our prefix.
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$this->tablesBeforeInstall = $db->getTableList();
		}
	}


	/*
	* $parent is the class calling this method.
	* install runs after the database scripts are executed.
	* If the extension is new, the install method is run.
	* If install returns false, Joomla will abort the install and undo everything already done.
	*/
	function install( $parent )
	{
		echo '
		<div class="alert alert-success" style="margin:8px 0px 8px 0px;">'
			. \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_INSTALLING') . ' '
			//. \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_VERSION')
			. ' <span class="badge bg-success badge-success">'.$this->release.'</span>
		</div>';

		if ( ! $this->do_extra( $parent ) ) return false;  // Abort installation

		// You can have the backend jump directly to the newly installed component configuration page
		// $parent->getParent()->setRedirectURL('index.php?option=com_flexicontent');
	}


	/*
	* $parent is the class calling this method.
	* update runs after the database scripts are executed.
	* If the extension exists, then the update method is run.
	* If this returns false, Joomla will abort the update and undo everything already done.
	*/
	function update( $parent )
	{
		echo '<div class="alert alert-success" style="margin:8px 0px 8px 0px;">'
			. \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_UPDATING_INSTALLATION') . ' '
			//. \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_VERSION')
			;

		if ( version_compare( $this->release, $this->release_existing, 'ge' ) ) {
			echo '
				<span class="badge bg-success badge-success">' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_UPGRADING') . '</span>
				' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_FROM') . ' <span class="badge bg-info badge-info">' . $this->release_existing . '</span>
				' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_TO')   . ' <span class="badge bg-success badge-success">' . $this->release . '</span>';
		}
		else
		{
			echo '
				<span class="badge bg-warning badge-warning">' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_DOWNGRADING') . '</span>
				' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_FROM') . ' <span class="badge bg-info badge-info">' . $this->release_existing . '</span>
				' . \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_TO')   . ' <span class="badge bg-info badge-info">' . $this->release . '</span>';
		}
		echo '</div>';

		if ( ! $this->do_extra( $parent ) ) return false;  // Abort installation

		// You can have the backend jump directly to the newly updated component configuration page
		// $parent->getParent()->setRedirectURL('index.php?option=com_flexicontent');
	}


	function do_extra( $parent )
	{
		// init vars
		$error = false;
		$extensions = array();

		// clear a cache
		$cache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => '']);
		$cache->clean( '_system' );  // This might be necessary as installing-uninstalling in same session may result in wrong extension ids, etc
		$cache->clean( 'com_flexicontent' );
		$cache->clean( 'com_flexicontent_tmpl' );
		$cache->clean( 'com_flexicontent_cats' );
		$cache->clean( 'com_flexicontent_tree' );
		$cache->clean( 'com_flexicontent_items' );
		$cache->clean( 'com_flexicontent_filters' );

		// reseting post installation session variables
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();
		$session->set('flexicontent.postinstall', false);
		$session->set('flexicontent.allplgpublish', false);
		$session->set('flexicontent.allplgpublish', false);
		$session->set('unbounded_noext', false, 'flexicontent');
		$session->set('unbounded_badcat', false, 'flexicontent');

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// Both installation and upgrade need a field-attributed basic autocomplete index.
		// Never copy the legacy merged text: it cannot be checked against field permissions.
		// Keep successful owner and group deliveries across updates, independent of the shortcode plugin.
		$db->setQuery('CREATE TABLE IF NOT EXISTS #__flexicontent_expiry_mail ('
			. 'item_id INT UNSIGNED NOT NULL, publish_down DATETIME NOT NULL, notify_days INT NOT NULL, '
			. 'audience TINYINT UNSIGNED NOT NULL, PRIMARY KEY (item_id, notify_days, audience)'
			. ') ENGINE=InnoDB')->execute();

		$basic_index_exists = in_array($db->getPrefix() . 'flexicontent_basicsearch_index', $db->getTableList(), true);
		$db->setQuery('CREATE TABLE IF NOT EXISTS #__flexicontent_basicsearch_index ('
			. 'item_id INT UNSIGNED NOT NULL, field_id INT UNSIGNED NOT NULL, search_index LONGTEXT NOT NULL,'
			. 'PRIMARY KEY (item_id, field_id), KEY field_id (field_id), FULLTEXT KEY search_index (search_index)'
			. ') ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
		if (!$basic_index_exists && !FLEXI_NEW_INSTALL)
		{
			// The preflight language cache may still contain the previous package's strings.
			$language_source = isset($parent) ? $parent->getParent()->getPath('source') : $this->parent->getPath('source');
			\Joomla\CMS\Factory::getApplication()->getLanguage()->load('com_flexicontent', $language_source . '/admin', 'en-GB', true);
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(
				\Joomla\CMS\Language\Text::_('FLEXI_BASIC_AUTOCOMPLETE_REBUILD'), 'notice');

			// The notice above is shown only once: also flag the basic-searchable fields as 'dirty',
			// so that the backend keeps asking for a rebuild of the Basic index until it has been done
			$db->setQuery('UPDATE #__flexicontent_fields SET issearch = 2 WHERE issearch = 1 AND published = 1')->execute();
		}

		// Parse XML file to identify additional extensions,
		// This code part (for installing additional extensions) originates from Zoo J1.5 Component:
		// @author    YOOtheme http://www.yootheme.com
		// @copyright Copyright (C) 2007 - 2009 YOOtheme GmbH
		// @license GPLv2
		$manifest = isset($parent) ? $parent->getParent()->manifest : $this->manifest;
		$source   = isset($parent) ? $parent->getParent()->getPath('source') : $this->parent->getPath('source');
		$additional = $manifest->xpath('additional');
		$additional = count($additional) ? reset($additional) : NULL;

		if (is_object($additional) && count($additional->children()))
		{
			$exts = $additional->children();
			foreach ($exts as $ext)
			{
				$extensions[] = array(
					'name' => strip_tags( $ext->asXml() ),
					'type' => $ext->getName(),
					'folder' => $source.'/' . $ext->attributes()->folder,
					'ext_name' => ((string) $ext->attributes()->name),  // needs to be converted to string
					'ext_folder' => ((string) $ext->attributes()->instfolder),  // needs to be converted to string
					'enabled' => ((string) $ext->attributes()->enabled),
					'installer' => new \Joomla\CMS\Installer\Installer(),
					'status' => null,
				);
	    }
			//echo "<pre>"; print_r($extensions); echo "</pre>"; exit;
		}


		// Install discovered extensions
		foreach ($extensions as $i => $extension)
		{
			$jinstaller = & $extensions[$i]['installer'];    // new \Joomla\CMS\Installer\Installer();

			// J1.6+ installer requires that we explicit set override/upgrade options
			$jinstaller->setOverwrite(true);
			$jinstaller->setUpgrade(true);
			$jinstaller->setDatabase($db);

			// A field plugin or an editor button that is installed for the first time (e.g. a field type added by this version) is
			// enabled; one that exists keeps its state, so that a plugin disabled by the admin stays disabled
			if (in_array($extensions[$i]['ext_folder'], array('flexicontent_fields', 'editors-xtd'), true) && $extensions[$i]['type'] === 'plugin' && !$extensions[$i]['enabled'])
			{
				$exists = (int) $db->setQuery('SELECT COUNT(*) FROM #__extensions'
					. ' WHERE type = ' . $db->Quote('plugin')
					. '  AND folder = ' . $db->Quote($extensions[$i]['ext_folder'])
					. '  AND element = ' . $db->Quote($extensions[$i]['ext_name'])
				)->loadResult();

				if (!$exists)
				{
					$extensions[$i]['enabled'] = 1;
				}
			}

			if ($jinstaller->install($extensions[$i]['folder']))
			{
				$extensions[$i]['status'] = true;
				$ext_manifest = $jinstaller->getManifest();
				$ext_manifest_name = $ext_manifest->name;
				//if ($ext_manifest_name!=$extensions[$i]['name'])  echo $ext_manifest_name." - ".$extensions[$i]['name'] . "<br/>";

				// Force existing plugins/modules to use name found in each extension's manifest file
				if (1) //if ( in_array($extensions[$i]['ext_folder'], array('flexicontent_fields', 'flexicontent', 'search', 'content', 'system')) || $extensions[$i]['type']=='module' )
				{
					$ext_tbl = '#__extensions';
					$query = 'UPDATE '.$ext_tbl
						//.' SET name = '.$db->Quote($extensions[$i]['name'])
						.' SET name = '.$db->Quote($ext_manifest_name)
						.($extensions[$i]['enabled'] ? ', enabled = ' . (int) $extensions[$i]['enabled'] : '')
						.' WHERE element = '.$db->Quote($extensions[$i]['ext_name'])
						.'  AND folder = '.$db->Quote($extensions[$i]['ext_folder'])
						.'  AND type = '.$db->Quote($extensions[$i]['type'])
						;
					$db->setQuery($query)->execute();
				}
			}
			else
			{
				$extensions[$i]['status'] = false;
				if ( !FLEXI_NEW_INSTALL )
				{
					$error = true;
					break;
				}
			}
		}

		/**
		 * Disabled bootstrap sliders, to allow automatic non-user interactive upgrade scripts to run
		 * Instead we will use buttons with basic JS to toggle the installation logs
		 */

		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.startAccordion', 'additional-extensions', array());
		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.addSlide', 'additional-extensions', \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_LOG') . ' : ' . \Joomla\CMS\Language\Text::_( 'COM_FLEXICONTENT_ADDITIONAL_EXTENSIONS' ), 'additional-extensions-slide0' );
		?>

		<button type="button" class="btn btn-primary" onclick="var tbl = document.getElementById('fc_additional_extensions_log'); tbl.style.display = tbl.style.display === 'none' ? '' : 'none';">
			<?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_LOG') . ' : ' . \Joomla\CMS\Language\Text::_( 'COM_FLEXICONTENT_ADDITIONAL_EXTENSIONS' ); ?>
		</button>

		<table class="adminlist" id="fc_additional_extensions_log" style="display: none;">
			<thead>
				<tr>
					<th style="text-align:left; width:500px;">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_EXTENSION'); ?></span>
					</th>
					<th style="text-align:left">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_STATUS'); ?></span>
					</th>
				</tr>
			</thead>
			<tfoot>
				<tr>
					<td colspan="2">&nbsp;</td>
				</tr>
			</tfoot>
			<tbody>
				<?php foreach ($extensions as $i => $ext) : ?>
					<tr class="row<?php echo $i % 2; ?>">
						<td class="key" style="font-size:11px;">[<?php echo \Joomla\CMS\Language\Text::_($ext['type']); ?>] <?php echo $ext['name']; ?></td>
						<td>
							<?php
							if ($ext['status']===null)
								$status_class = 'badge';
							else if ($ext['status'])
								$status_class = 'badge bg-success badge-success';
							else
								$status_class = 'badge badge-error';
							?>
							<span class="<?php echo $status_class; ?>">
								<?php
									if ( $ext['status'] === null ) {
										echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_SKIPPED');
									} else if ($ext['status']) {
										echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_INSTALLED');
									} else {
										$msg = \Joomla\CMS\Language\Text::_(FLEXI_NEW_INSTALL ? 'Upgrade ERROR (extension removed)' : 'Installation -- FAILED --' ) ."<br/>";
										if (FLEXI_NEW_INSTALL) $msg .= "FLEXIcontent may not work properly, please install an older or newer FLEXIcontent package";
										echo $msg;
										\Joomla\CMS\Factory::getApplication()->enqueueMessage('<br/>'.$extensions[$i]['name'] .' '. \Joomla\CMS\Language\Text::_($extensions[$i]['type']) . ': ' . $msg, 'warning');
									}
								?>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.endSlide');
		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.endAccordion');

		// Rollback on installation errors, abort() will be called on every additional extension installed above
		if ($error)
		{
			for ($i = 0; $i < count($extensions); $i++)
			{
				if ( $extensions[$i]['status'] )
				{
					$extensions[$i]['installer']->abort('<span style="color:black">'.
						$extensions[$i]['name'] .' '. \Joomla\CMS\Language\Text::_($extensions[$i]['type']) .' '. \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_INSTALLED') .':</span>'.
						' <span class="badge bg-warning badge-warning">'. \Joomla\CMS\Language\Text::_('rolling back').'</span>',
						$extensions[$i]['type']
					);
					//$extensions[$i]['status'] = false;
				} /*else if ( $extensions[$i]['status'] === false ) {
					$msg = ' <span style="color:red">'. \Joomla\CMS\Language\Text::_('-- FAILED --').'</span>';
					\Joomla\CMS\Factory::getApplication()->enqueueMessage('<span style="color:black">'.$extensions[$i]['name'] . ' ' . \Joomla\CMS\Language\Text::_($extensions[$i]['type']) . ' ' . \Joomla\CMS\Language\Text::_('Install') . '</span> : ' . $msg, 'warning');
				} else {
					$msg = ' <span style="color:darkgray">'. \Joomla\CMS\Language\Text::_('Skipped').'</span>';
					\Joomla\CMS\Factory::getApplication()->enqueueMessage('<span style="color:black">'.$extensions[$i]['name'] . ' ' . \Joomla\CMS\Language\Text::_($extensions[$i]['type']) . ' ' . \Joomla\CMS\Language\Text::_('Install') . '</span> : ' . $msg, 'warning');
				}*/
			}

			return false;  // returning false here will cancel (abort) component installation and rollback changes
		}
		// All OK, or acceptable errors
		return true;
	}


	/*
	* Create the Joomla mail templates used by the FLEXIcontent notifications.
	* Existing templates are left untouched, so user customisations are preserved.
	*/
	function _createNotificationMailTemplates()
	{
		if (!class_exists('\\Joomla\\CMS\\Mail\\MailTemplate'))
		{
			return;
		}

		$helper = JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/notificationmail.php';

		if (!is_file($helper))
		{
			return;
		}

		require_once $helper;

		try
		{
			FlexicontentHelperNotificationMail::ensureTemplates(true);
		}
		catch (\Throwable $e)
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(
				'FLEXIcontent notification mail templates: ' . $e->getMessage(),
				'warning'
			);
		}
	}


	/*
	* $parent is the class calling this method.
	* $type is the type of change (install, update or discover_install, not uninstall).
	* postflight is run after the extension is registered in the database.
	*/
	function postflight( $type, $parent )
	{
		// Only execute during install / update not during uninstallation (J4 will run post flight during uninstall too)
		if ($type != 'install' && $type != 'update')
		{
			return;
		}

		$app = \Joomla\CMS\Factory::getApplication();
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$dbprefix = $app->get('dbprefix');
		$dbname   = $app->get('db');

		// Copy our data source plugin into JSitemap (com_jmap), if it is installed
		$this->_installJsitemapPlugin($parent->getParent()->getPath('source'));

		// Create the FLEXIcontent notification mail templates, without overwriting customised ones
		$this->_createNotificationMailTemplates();

		// Features of the former Pro system plugin are part of the component now: keep them working as they were set
		if ($type == 'update')
		{
			$this->_adoptProPluginSettings($parent->getParent()->getPath('source'));

			// The option for the icon font has a new name
			$this->_adoptIconSetting();
		}

		// Delete files of earlier versions that are no longer part of the package
		$this->_removeObsoleteFiles();
		$this->removeLegacyMediaOverrides();

		if ($this->oldDefaultHeights)
		{
			$this->_forgetOldDefaultHeights();
		}

		/*
		// always create or modify these parameters
		$params['my_param0'] = 'Component version ' . $this->release;
		$params['my_param1'] = 'Another value';

		// define the following parameters only if it is an original install
		if ( $type == 'install' ) {
			$params['my_param2'] = '4';
			$params['my_param3'] = 'Star';
		}

		$this->_setComponentParams( $params );*/

		/*\Joomla\CMS\Factory::getApplication()->enqueueMessage('
			Please clear your frontend / backend Joomla cache once, <br/>
			- to make sure that any changes (e.g in filtering) take immediate effect<br/>
			In case of display issue, press CTRL+F5 / F5 / command+R, (Windows / Linux / Apple\'s Safari)<br/>
			- to make sure that latest FLEXIcontent JS/CSS is retrieved',
			'warning'
		);*/

		echo FLEXI_J40GE
			? '<link type="text/css" href="components/com_flexicontent/assets/css/j3x.css" rel="stylesheet">'
			: '<link type="text/css" href="components/com_flexicontent/assets/css/j4x.css" rel="stylesheet">';
		echo '<link type="text/css" href="components/com_flexicontent/assets/css/flexicontentbackend.css" rel="stylesheet">';

		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.startAccordion', 'upgrade-tasks', array());
		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.addSlide', 'upgrade-tasks', \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_LOG') . ' : ' . \Joomla\CMS\Language\Text::_( 'COM_FLEXICONTENT_UPGRADE_TASKS' ), 'upgrade-tasks-slide0' );
		?>

		<button type="button" class="btn btn-primary" onclick="var tbl = document.getElementById('fc_upgrade_tasks_log'); tbl.style.display = tbl.style.display === 'none' ? '' : 'none';">
			<?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_LOG') . ' : ' . \Joomla\CMS\Language\Text::_( 'COM_FLEXICONTENT_UPGRADE_TASKS' ); ?>
		</button>

		<table class="adminlist" id="fc_upgrade_tasks_log" style="display: none;">
			<thead>
				<tr>
					<th style="text-align:left; width:500px;">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_TASKS'); ?></span>
					</th>
					<th style="text-align:left">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_STATUS'); ?></span>
					</th>
				</tr>
			</thead>
			<tfoot>
				<tr>
					<td colspan="2">&nbsp;</td>
				</tr>
			</tfoot>
			<tbody>

		<?php
		// Fix for categories with wrong extension
		$query = 'UPDATE #__categories SET extension = "com_content", published = 0 WHERE  extension = "com_flexicontent"';
		$db->setQuery($query);
		$db->execute();

		$deprecated_fields = array(
			'hidden'=>'text',
			'relateditems'=>'relation',
			'relateditems_backlinks'=>'relation_reverse',
			'sharedaudio'=>'sharedmedia',
			'sharedvideo'=>'sharedmedia',
			'extendedweblink'=>'weblink',
			'minigallery'=>'image',
			'groupmarker'=>'custom_form_html'
		);

		// Get DB table information

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_fields_item_relations"';
		$db->setQuery($query);
		$fi_rels_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_items_versions"';
		$db->setQuery($query);
		$fi_vers_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_versions"';
		$db->setQuery($query);
		$fv_vers_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_favourites"';
		$db->setQuery($query);
		$favs_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_files"';
		$db->setQuery($query);
		$files_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_fields"';
		$db->setQuery($query);
		$fields_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_types"';
		$db->setQuery($query);
		$types_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_tags"';
		$db->setQuery($query);
		$tags_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_items_ext"';
		$db->setQuery($query);
		$iext_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_advsearch_index"';
		$db->setQuery($query);
		$advsearch_index_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_authors_ext"';
		$db->setQuery($query);
		$authors_ext_tbl_exists = (bool) count($db->loadObjectList());

		// BETA table
		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_reviews_dev"';
		$db->setQuery($query);
		$reviews_beta_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_reviews"';
		$db->setQuery($query);
		$reviews_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_reviews_useful"';
		$db->setQuery($query);
		$reviews_useful_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_reviews_translations"';
		$db->setQuery($query);
		$reviews_translations_tbl_exists = (bool) count($db->loadObjectList());

		// Comments / questions of the 'discussion' field: the comments, their likes, their reactions and their translations
		$comments_tbls_exist = true;

		foreach (array('flexicontent_comments', 'flexicontent_comments_votes', 'flexicontent_comments_reactions', 'flexicontent_comments_subscriptions', 'flexicontent_comments_translations') as $_comments_tbl)
		{
			$db->setQuery('SHOW TABLES LIKE "' . $dbprefix . $_comments_tbl . '"');
			$comments_tbls_exist = $comments_tbls_exist && (bool) count($db->loadObjectList());
		}

		$query = 'SHOW TABLES LIKE "' . $dbprefix . '__flexicontent_mediadatas"';
		$db->setQuery($query);
		$mediadatas_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_templates"';
		$db->setQuery($query);
		$templates_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_layouts_conf"';
		$db->setQuery($query);
		$layouts_conf_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_items_tmp"';
		$db->setQuery($query);
		$content_cache_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_download_history"';
		$db->setQuery($query);
		$dl_history_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_download_coupons"';
		$db->setQuery($query);
		$dl_coupons_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_download_log"';
		$db->setQuery($query);
		$dl_log_tbl_exists = (bool) count($db->loadObjectList());

		$query = 'SHOW TABLES LIKE "' . $dbprefix . 'flexicontent_file_usage"';
		$db->setQuery($query);
		$file_usage_tbl_exists = (bool) count($db->loadObjectList());

		// Data Types of columns
		$tbl_names_arr = array('flexicontent_files', 'flexicontent_fields', 'flexicontent_types');
		foreach ($tbl_names_arr as $tbl_name)
		{
			$full_tbl_name = $dbprefix . $tbl_name;
			$query = "SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_COMMENT, EXTRA"
				. " FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = " . $db->quote($dbname) . " AND TABLE_NAME = " . $db->quote($full_tbl_name);
			$db->setQuery($query);
			$tbl_datatypes[$tbl_name] = $db->loadAssocList('COLUMN_NAME');
		}
		?>


		<?php
		// Delete orphan plugin entries
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Delete orphan plugin entries</td>
					<td>
					<?php
					$queries = array();
					$queries[] ="DELETE FROM `#__extensions` WHERE folder='flexicontent_fields' AND element IN ('flexisystem', 'flexiadvroute', 'flexisearch', 'flexiadvsearch', 'flexinotify')";

					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								echo ($count_rows = $db->getAffectedRows()) ?
									'<span class="badge bg-success badge-success">'.$count_rows.' effected rows </span>' :
									'<span class="badge bg-info badge-info">no changes</span>' ;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Enable FLEXIcontent system plugins
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Enable FLEXIcontent system plugins</td>
					<td>
					<?php
					$queries = array();
					$queries[] = "UPDATE #__extensions SET enabled=1 WHERE type='plugin' AND (element=".$db->Quote('flexisystem')." OR element=".$db->Quote('flexiadvroute').") AND folder=".$db->Quote('system');

					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								echo ($count_rows = $db->getAffectedRows()) ?
									'<span class="badge bg-success badge-success">'.$count_rows.' effected rows </span>' :
									'<span class="badge bg-info badge-info">no changes</span>' ;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Update DB table flexicontent_fields: Convert deprecated fields types to 'text' field type
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Converting deprecated fields types:</td>
					<td>
					<?php
					//echo '<br/><span class="label">' . implode('</span><span class="label">', array_keys($deprecated_fields)) . '</span>';
					$msg = array();
					$n = 0;
					if ($fields_tbl_exists)
					{
						foreach ($deprecated_fields as $old_type => $new_type)
						{
							$deprecate_custom = '_deprecate_field_' . $old_type;
							method_exists(get_class($this), $deprecate_custom)
								//? call_user_func_array(array($this, $deprecate_custom), array($old_type, $new_type, & $msg, & $n))
								? $this->$deprecate_custom($old_type, $new_type, $msg, $n)
								: $this->_deprecate_field($old_type, $new_type, $msg, $n);

							$n++;
						}
					}
					?>
					</td>
					<td> <?php echo implode("\n", $msg); ?> </td>
				</tr>

		<?php
		// Rename OLD parameter names to new names
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Converting old field parameter names to new names</td>
					<td>
					<?php
					$msg = array();
					$n = 0;
					$field_ids = $db->setQuery('SELECT id FROM #__flexicontent_fields WHERE field_type = ' . $db->Quote('addressint'))->loadColumn();

					foreach($field_ids as $field_id)
					{
						$_updated = $this->_renameExtensionLegacyParameters(
							$_map = array('field_prefix' => 'opentag', 'field_suffix' => 'closetag'),
							$_dbtbl_name = 'flexicontent_fields',
							$_dbcol_name = 'attribs',
							$_record_id = $field_id 
						);

						if ($_updated) $msg[] = 'Update field: ' . $field_id . '<br>';

						$n++;
					}
					?>
					</td>
					<td> <?php echo implode("\n", $msg); ?> </td>
				</tr>

		<?php
		// Upgrade DB tables: ADD new columns
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Upgrading DB tables (adding/dropping columns): </td>
					<td>
					<?php
					$tbls = array();
					if ($fi_rels_tbl_exists) $tbls[] = "#__flexicontent_fields_item_relations";
					if ($fi_vers_tbl_exists) $tbls[] = "#__flexicontent_items_versions";
					if ($fv_vers_tbl_exists) $tbls[] = "#__flexicontent_versions";
					if ($favs_tbl_exists)    $tbls[] = "#__flexicontent_favourites";
					if ($files_tbl_exists)   $tbls[] = "#__flexicontent_files";
					if ($fields_tbl_exists)  $tbls[] = "#__flexicontent_fields";
					if ($types_tbl_exists)   $tbls[] = "#__flexicontent_types";
					if ($tags_tbl_exists)    $tbls[] = "#__flexicontent_tags";
					if ($iext_tbl_exists)    $tbls[] = "#__flexicontent_items_ext";
					if ($templates_tbl_exists)        $tbls[] = "#__flexicontent_templates";
					if ($content_cache_tbl_exists)    $tbls[] = "#__flexicontent_items_tmp";
					if ($advsearch_index_tbl_exists)  $tbls[] = "#__flexicontent_advsearch_index";
					if ($reviews_tbl_exists)          $tbls[] = "#__flexicontent_reviews";
					if ($mediadatas_tbl_exists)       $tbls[] = "#__flexicontent_mediadatas";
					foreach ($tbls as $tbl) $tbl_fields[$tbl] = $db->getTableColumns($tbl);

					$queries = array();
					if ( $iext_tbl_exists ) {
						$_query = "ALTER TABLE `#__flexicontent_items_ext`";
						$_querycols = array();
						if (array_key_exists('cnt_state', $tbl_fields['#__flexicontent_items_ext'])) $_querycols[] = "  DROP `cnt_state`";
						if (array_key_exists('cnt_access', $tbl_fields['#__flexicontent_items_ext'])) $_querycols[] = " DROP `cnt_access`";
						if (array_key_exists('cnt_publish_up', $tbl_fields['#__flexicontent_items_ext'])) $_querycols[] = " DROP `cnt_publish_up`";
						if (array_key_exists('cnt_publish_down', $tbl_fields['#__flexicontent_items_ext'])) $_querycols[] = " DROP `cnt_publish_down`";
						if (array_key_exists('cnt_created_by', $tbl_fields['#__flexicontent_items_ext'])) $_querycols[] = " DROP `cnt_created_by`";
						if (!array_key_exists('lang_parent_id', $tbl_fields['#__flexicontent_items_ext'])) $_querycols[] = " ADD `lang_parent_id` INT(11) UNSIGNED NOT NULL DEFAULT '0' AFTER `type_id`";
						if (!array_key_exists('is_uptodate', $tbl_fields['#__flexicontent_items_ext'])) $_querycols[] = " ADD `is_uptodate` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0' AFTER `type_id`";
						if (!empty($_querycols)) $queries[] = $_query . implode(",", $_querycols);
					}

					if ($fi_rels_tbl_exists && !array_key_exists('suborder', $tbl_fields['#__flexicontent_fields_item_relations'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_fields_item_relations` ADD `suborder` INT(11) NOT NULL DEFAULT '1' AFTER `valueorder`";
					}
					if ($fi_vers_tbl_exists && !array_key_exists('suborder', $tbl_fields['#__flexicontent_items_versions'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_items_versions` ADD `suborder` INT(11) NOT NULL DEFAULT '1' AFTER `valueorder`";
					}

					// Versions metadata TABLE: permanent backup flag (excluded from rotation)
					if ($fv_vers_tbl_exists && !array_key_exists('keep', $tbl_fields['#__flexicontent_versions'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_versions` ADD `keep` TINYINT(1) NOT NULL DEFAULT '0' AFTER `state`";
					}

					if ($fi_rels_tbl_exists && !array_key_exists('value_integer', $tbl_fields['#__flexicontent_fields_item_relations'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_fields_item_relations` ADD `value_integer` BIGINT(20) NULL AFTER `value`";
					}
					if ($fi_rels_tbl_exists && !array_key_exists('value_decimal', $tbl_fields['#__flexicontent_fields_item_relations'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_fields_item_relations` ADD `value_decimal` DECIMAL(65,15) NULL AFTER `value_integer`";
					}
					if ($fi_rels_tbl_exists && !array_key_exists('value_datetime', $tbl_fields['#__flexicontent_fields_item_relations'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_fields_item_relations` ADD `value_datetime` DATETIME NULL AFTER `value_decimal`";
					}

					/*if ($fi_rels_tbl_exists && !array_key_exists('qindex01', $tbl_fields['#__flexicontent_fields_item_relations'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_fields_item_relations` ADD `qindex01` MEDIUMTEXT NULL DEFAULT NULL AFTER `value_datetime`";
					}
					if ($fi_rels_tbl_exists && !array_key_exists('qindex02', $tbl_fields['#__flexicontent_fields_item_relations'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_fields_item_relations` ADD `qindex02` MEDIUMTEXT NULL DEFAULT NULL AFTER `qindex01`";
					}
					if ($fi_rels_tbl_exists && !array_key_exists('qindex03', $tbl_fields['#__flexicontent_fields_item_relations'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_fields_item_relations` ADD `qindex03` MEDIUMTEXT NULL DEFAULT NULL AFTER `qindex02`";
					}

					if ($fi_vers_tbl_exists && !array_key_exists('qindex01', $tbl_fields['#__flexicontent_items_versions'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_items_versions` ADD `qindex01` MEDIUMTEXT NULL DEFAULT NULL AFTER `value`";
					}
					if ($fi_vers_tbl_exists && !array_key_exists('qindex02', $tbl_fields['#__flexicontent_items_versions'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_items_versions` ADD `qindex02` MEDIUMTEXT NULL DEFAULT NULL AFTER `qindex01`";
					}
					if ($fi_vers_tbl_exists && !array_key_exists('qindex03', $tbl_fields['#__flexicontent_items_versions'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_items_versions` ADD `qindex03` MEDIUMTEXT NULL DEFAULT NULL AFTER `qindex02`";
					}*/

					// Favourites TABLE
					if ( $favs_tbl_exists && !array_key_exists('type', $tbl_fields['#__flexicontent_favourites'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_favourites` ADD `type` INT(11) NOT NULL DEFAULT '0' AFTER `notify`";
					}
					if ($favs_tbl_exists && !$db->setQuery("SHOW INDEX FROM `#__flexicontent_favourites` WHERE Key_name = 'type' OR (Column_name = 'type' AND Seq_in_index = 1)")->loadObject())
					{
						$queries[] = "ALTER TABLE `#__flexicontent_favourites` ADD INDEX `type` (`type`)";
					}

					// Files TABLE
					$tbl_name = 'flexicontent_files';
					$changes = array();

					if ( $files_tbl_exists && !array_key_exists('filename_original', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `filename_original` VARCHAR(255) NOT NULL DEFAULT '' AFTER `filename`";
					}
					if ( $files_tbl_exists && !array_key_exists('description', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `description` TEXT NOT NULL AFTER `altname`";
					}
					if ( $files_tbl_exists && !array_key_exists('language', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `language` CHAR(7) NOT NULL DEFAULT '*' AFTER `published`";
					}
					if ( $files_tbl_exists && !array_key_exists('size', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `size` INT(11) unsigned NOT NULL default '0' AFTER `hits`";
					}
					if ( $files_tbl_exists && !array_key_exists('estorage_fieldid', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `estorage_fieldid` INT(11) NOT NULL default '0' AFTER `url`";
						$changes[] = "ADD KEY `estorage_fieldid` (`estorage_fieldid`)";
					}
					if ( $files_tbl_exists && !array_key_exists('assignments', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `assignments` INT(11) unsigned NOT NULL default '0' AFTER `size`";
					}
					if ( $files_tbl_exists && !array_key_exists('stamp', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `stamp` tinyint(3) unsigned NOT NULL default '1' AFTER `assignments`";
					}
					if ( $files_tbl_exists && !array_key_exists('custom1', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `custom1` MEDIUMTEXT NULL AFTER `stamp`";
					}
					if ( $files_tbl_exists && !array_key_exists('custom2', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `custom2` MEDIUMTEXT NULL AFTER `custom1`";
					}
					if ( isset($tbl_datatypes[$tbl_name]) && strtolower($tbl_datatypes[$tbl_name]['attribs']['DATA_TYPE']) != 'mediumtext' ) {
						$changes[] = "CHANGE `attribs` `attribs` MEDIUMTEXT NOT NULL";
					}

					if ($changes)
					{
						$queries[] = "ALTER TABLE `#__".$tbl_name."` "
							. ' CHANGE `uploaded` `uploaded` DATETIME NULL DEFAULT NULL, CHANGE `checked_out_time` `checked_out_time` DATETIME NULL DEFAULT NULL, '
							. implode(' , ', $changes);
					}

					// Files TABLE: lookups that had no index. The uploader of a file and the size of its uploads (uploader filter,
					// authors list), the list of file extensions, and finding a file record by the name of the file
					if ($files_tbl_exists)
					{
						$file_index_columns = array();
						foreach ($db->setQuery("SHOW INDEX FROM `#__flexicontent_files`")->loadObjectList() as $file_index)
						{
							if ((int) $file_index->Seq_in_index === 1) $file_index_columns[$file_index->Column_name] = true;
						}

						$file_indexes = array();
						if (empty($file_index_columns['uploaded_by'])) $file_indexes[] = "ADD KEY `uploaded_by` (`uploaded_by`, `size`)";
						if (empty($file_index_columns['ext']))         $file_indexes[] = "ADD KEY `ext` (`ext`)";
						if (empty($file_index_columns['filename']))    $file_indexes[] = "ADD KEY `filename` (`filename`(191))";

						if ($file_indexes)
						{
							$queries[] = "ALTER TABLE `#__".$tbl_name."` " . implode(' , ', $file_indexes);
						}
					}

					// Fields TABLE
					$tbl_name = 'flexicontent_fields';
					$changes = array();
					$asset = $tbl_datatypes[$tbl_name]['asset_id'] ?? null;
					if ($asset && $asset['IS_NULLABLE'] === 'NO' && $asset['COLUMN_DEFAULT'] === null)
					{
						$changes[] = "ALTER COLUMN `asset_id` SET DEFAULT 0";
					}

					if ( $fields_tbl_exists && !array_key_exists('untranslatable', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `untranslatable` TINYINT(1) NOT NULL DEFAULT '0' AFTER `isadvsearch`";
					}
					if ( $fields_tbl_exists && !array_key_exists('isadvfilter', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `isadvfilter` TINYINT(1) NOT NULL DEFAULT '0' AFTER `isfilter`";
					}
					if ( $fields_tbl_exists && !array_key_exists('formhidden', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `formhidden` SMALLINT(8) NOT NULL DEFAULT '0' AFTER `untranslatable`";
					}
					if ( $fields_tbl_exists && !array_key_exists('valueseditable', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `valueseditable` SMALLINT(8) NOT NULL DEFAULT '0' AFTER `formhidden`";
					}
					if ( $fields_tbl_exists && !array_key_exists('edithelp', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `edithelp` SMALLINT(8) NOT NULL DEFAULT '2' AFTER `formhidden`";
					}
					if ( $fields_tbl_exists && !array_key_exists('asset_id', $tbl_fields['#__'.$tbl_name]) ) {
						$changes[] = "ADD `asset_id` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `id`";
					}
					if ( isset($tbl_datatypes[$tbl_name]) && strtolower($tbl_datatypes[$tbl_name]['attribs']['DATA_TYPE']) != 'mediumtext' ) {
						$changes[] = "CHANGE `attribs` `attribs` MEDIUMTEXT NOT NULL";
					}

					if ($changes)
					{
						$queries[] = "ALTER TABLE `#__".$tbl_name."` " . implode(' , ', $changes);
					}

					// Types TABLE
					$tbl_name = 'flexicontent_types';
					$changes = array();

					if ( $types_tbl_exists && !array_key_exists('asset_id', $tbl_fields['#__'.$tbl_name]) ) {
						$changes[] = "ADD `asset_id` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `id`";
					}
					if ( $types_tbl_exists && !array_key_exists('itemscreatable', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `itemscreatable` SMALLINT(8) NOT NULL DEFAULT '0' AFTER `published`";
					}
					if ( isset($tbl_datatypes[$tbl_name]) && strtolower($tbl_datatypes[$tbl_name]['attribs']['DATA_TYPE']) != 'mediumtext' ) {
						$changes[] = "CHANGE `attribs` `attribs` MEDIUMTEXT NOT NULL";
					}
					if ( $types_tbl_exists && !array_key_exists('description', $tbl_fields['#__'.$tbl_name])) {
						$changes[] = "ADD `description` TEXT NULL AFTER `alias`";
					}

					if ($changes)
					{
						$queries[] = "ALTER TABLE `#__".$tbl_name."` " . implode(' , ', $changes);
					}

					// Tags TABLE
					$tbl_name = 'flexicontent_tags';
					if ( $tags_tbl_exists && !array_key_exists('jtag_id', $tbl_fields['#__'.$tbl_name]) ) {
						$queries[] = "ALTER TABLE `#__".$tbl_name."` ADD `jtag_id` INT(10) UNSIGNED NULL AFTER `checked_out_time`";
					}

					// Templates TABLE
					if ( $templates_tbl_exists && !array_key_exists('cfgname', $tbl_fields['#__flexicontent_templates'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_templates` ADD `cfgname` varchar(50) NOT NULL default '' AFTER `template`";
					}
					if ( $templates_tbl_exists && !array_key_exists('id', $tbl_fields['#__flexicontent_templates'])) {
						$queries[] = "ALTER TABLE `#__flexicontent_templates` DROP PRIMARY KEY";
						$queries[] = "ALTER TABLE `#__flexicontent_templates` ADD `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT KEY FIRST";
					}

					$upgrade_count = 0;
					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) upgraded: '.$upgrade_count.'</span>';
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Create/Upgrade ADVANCED index DB table: ADD column and indexes
		// Because Adding indexes can be heavy to the SQL server (if not done asychronously ??) we truncate table OR drop it and recreate it
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Create/Upgrade advanced search index table: </td>
					<td>
					<?php

			    $queries = array();
					if ( $advsearch_index_tbl_exists ) {
				    $db->setQuery("SHOW INDEX FROM #__flexicontent_advsearch_index");
				    $_indexes = $db->loadObjectList();
				    foreach ($_indexes as $tbl_index) $tbl_indexes['#__flexicontent_advsearch_index'][$tbl_index->Key_name] = true;
				  }

					if ( !$advsearch_index_tbl_exists || !array_key_exists('sid', $tbl_fields['#__flexicontent_advsearch_index']) ) {
						if ( $advsearch_index_tbl_exists) $queries[] = "DROP TABLE `#__flexicontent_advsearch_index`";
						$queries[] = "CREATE TABLE `#__flexicontent_advsearch_index` (
							`sid` int(11) NOT NULL auto_increment,
							`field_id` int(11) NOT NULL, `item_id` int(11) NOT NULL, `extraid` int(11) NOT NULL,
							`search_index` longtext NOT NULL, `value_id` varchar(255) NULL,
							PRIMARY KEY (`field_id`,`item_id`,`extraid`),
							KEY `sid` (`sid`),
							KEY `field_id` (`field_id`),
							KEY `item_id` (`item_id`),
							FULLTEXT `search_index` (`search_index`),
							KEY `value_id` (`value_id`(191))
							) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}

					/*
					$_add_indexes = array();
					if ( $advsearch_index_tbl_exists && !array_key_exists('field_id', $tbl_indexes['#__flexicontent_advsearch_index'])) {
						$_add_indexes[] = " ADD KEY ( `field_id` ) ";
					}
					if ( $advsearch_index_tbl_exists && !array_key_exists('item_id', $tbl_indexes['#__flexicontent_advsearch_index'])) {
						$_add_indexes[] = " ADD KEY ( `item_id` ) ";
					}
					if ( $advsearch_index_tbl_exists && !array_key_exists('search_index', $tbl_indexes['#__flexicontent_advsearch_index'])) {
						$_add_indexes[] = " ADD FULLTEXT ( `search_index` ) ";
					}
					if ( $advsearch_index_tbl_exists && !array_key_exists('value_id', $tbl_indexes['#__flexicontent_advsearch_index'])) {
						$_add_indexes[] = " ADD KEY ( `value_id` ) ";
					}

					if (count($_add_indexes)) {
						$db->setQuery('TRUNCATE TABLE #__flexicontent_advsearch_index');
						$db->execute();   // Truncate table of search index to avoid long-delay on indexing
						$queries[] = "ALTER TABLE `#__flexicontent_advsearch_index` ". implode(",", $_add_indexes);
					}
					*/

					$upgrade_count = 0;
					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) created / upgraded: '.$upgrade_count.'</span>';
						if ($upgrade_count) echo ' Please <span class="badge bg-warning badge-warning">re-index</span> your content';
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Create authors_ext table if it does not exist
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Create/Upgrade authors configuration DB table: </td>
					<td>
					<?php

			    $queries = array();
					if ( !$authors_ext_tbl_exists ) {
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_authors_ext` (
						  `user_id` int(11) unsigned NOT NULL,
						  `author_basicparams` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
						  `author_catparams` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
						  PRIMARY KEY  (`user_id`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}

					$upgrade_count = 0;
					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) created / upgraded: '.$upgrade_count.'</span>';
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Create flexicontent_reviews table if it does not exist
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Create/Upgrade reviews DB table: </td>
					<td>
					<?php

			    $queries = array();
					if ($reviews_beta_tbl_exists)
					{
						$queries[] = "DROP TABLE `#__flexicontent_reviews_dev`";
					}

					if (!$reviews_tbl_exists)
					{
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_reviews` (
							`id` int(11) NOT NULL auto_increment,
							`content_id` int(11) NOT NULL,
							`type` varchar(255) NOT NULL DEFAULT 'item',
							`average_rating` int NOT NULL,
							`custom_ratings` text NULL,
							`user_id` int(11) NOT NULL DEFAULT '0',
							`name` varchar(255) NOT NULL DEFAULT '',
							`email` varchar(255) NOT NULL DEFAULT '',
							`title` varchar(255) NULL,
							`title_old` varchar(255) NULL,
							`text` mediumtext NULL,
							`text_old` mediumtext NULL,
							`language` char(7) NOT NULL DEFAULT '',
							`state` tinyint(3) NOT NULL DEFAULT '0',
							`approved` tinyint(3) NOT NULL DEFAULT '0',
							`verified` tinyint(3) NOT NULL DEFAULT '0',
							`useful_yes` int(11) NOT NULL DEFAULT '0',
							`useful_no` int(11) NOT NULL DEFAULT '0',
							`submit_date` datetime NOT NULL,
							`update_date` datetime NOT NULL DEFAULT '1000-01-01 00:00:00',
							`checked_out` int(11) unsigned NOT NULL default '0',
							`checked_out_time` datetime NOT NULL default '1000-01-01 00:00:00',
							`attribs` mediumtext NULL,
							PRIMARY KEY  (`id`),
							KEY (`content_id`, `user_id`, `type`(191)),
							KEY (`content_id`, `type`(191)),
							KEY `user_id` (`user_id`),
							FULLTEXT KEY `title` (`title`),
							FULLTEXT KEY `text` (`text`),
							KEY `state` (`state`),
							KEY `approved` (`approved`),
							KEY `verified` (`verified`),
							KEY `useful_yes` (`useful_yes`),
							KEY `useful_no` (`useful_no`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`;";
					}

					// Table with the 'useful' votes of the reviews
					if (!$reviews_useful_tbl_exists)
					{
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_reviews_useful` (
							`review_id` int(11) NOT NULL,
							`user_id` int(11) NOT NULL DEFAULT '0',
							`ip` varchar(50) NOT NULL DEFAULT '',
							`vote` tinyint(1) NOT NULL DEFAULT '1',
							`vote_date` datetime NOT NULL,
							PRIMARY KEY  (`review_id`, `user_id`, `ip`),
							KEY `user_id` (`user_id`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`;";
					}

					// Table with the translations of the reviews
					if (!$reviews_translations_tbl_exists)
					{
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_reviews_translations` (
							`review_id` int(11) NOT NULL,
							`language` char(7) NOT NULL,
							`title` varchar(255) NOT NULL DEFAULT '',
							`text` mediumtext NULL,
							`original_hash` char(32) NOT NULL DEFAULT '',
							`engine` varchar(20) NOT NULL DEFAULT '',
							`modified` datetime NOT NULL,
							`modified_by` int(11) NOT NULL DEFAULT '0',
							PRIMARY KEY  (`review_id`, `language`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`;";
					}

					// Engine of the machine translations, empty for manual translations
					if ($reviews_translations_tbl_exists && !array_key_exists('engine', $db->getTableColumns('#__flexicontent_reviews_translations')))
					{
						$queries[] = "ALTER TABLE `#__flexicontent_reviews_translations` ADD `engine` varchar(20) NOT NULL DEFAULT '' AFTER `original_hash`";
					}

					if ( $reviews_tbl_exists && !array_key_exists('name', $tbl_fields['#__flexicontent_reviews']) ) {
						$queries[] = "ALTER TABLE `#__flexicontent_reviews` ADD `name` varchar(255) NOT NULL DEFAULT '' AFTER `user_id`";
					}
					if ( $reviews_tbl_exists && !array_key_exists('title_old', $tbl_fields['#__flexicontent_reviews']) ) {
						$queries[] = "ALTER TABLE `#__flexicontent_reviews` ADD `title_old` varchar(255) NULL AFTER `title`";
					}
					if ( $reviews_tbl_exists && !array_key_exists('text_old', $tbl_fields['#__flexicontent_reviews']) ) {
						$queries[] = "ALTER TABLE `#__flexicontent_reviews` ADD `text_old` mediumtext NULL AFTER `text`";
					}
					if ( $reviews_tbl_exists && !array_key_exists('verified', $tbl_fields['#__flexicontent_reviews']) ) {
						$queries[] = "ALTER TABLE `#__flexicontent_reviews` ADD `verified` tinyint(3) NOT NULL DEFAULT '0' AFTER `approved`";
					}
					if ( $reviews_tbl_exists && !array_key_exists('language', $tbl_fields['#__flexicontent_reviews']) ) {
						// Language of the original title / text, existing reviews get the language of the reviewed item (items for all languages: unknown)
						$queries[] = "ALTER TABLE `#__flexicontent_reviews` ADD `language` char(7) NOT NULL DEFAULT '' AFTER `text_old`";
						$queries[] = "UPDATE `#__flexicontent_reviews` AS r INNER JOIN `#__content` AS c ON c.id = r.content_id"
							. " SET r.language = c.language WHERE r.type = 'item' AND r.language = '' AND c.language <> '*'";
					}

					$upgrade_count = 0;

					if (!empty($queries))
					{
						foreach ($queries as $query)
						{
							try {
								$db->setQuery($query)->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) created / upgraded: '.$upgrade_count.'</span>';
					}

					else
					{
						echo '<span class="badge bg-info badge-info">nothing to do</span>';
					}
					?>
					</td>
				</tr>

		<?php
		// Create the tables of the comments / questions ('discussion' field) if they do not exist
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Create/Upgrade comments DB tables: </td>
					<td>
					<?php

					$queries = array();

					if (!$comments_tbls_exist)
					{
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_comments` (
						  `id` int(11) NOT NULL auto_increment,
						  `field_id` int(11) NOT NULL DEFAULT '0',
						  `content_id` int(11) NOT NULL DEFAULT '0',
						  `parent_id` int(11) NOT NULL DEFAULT '0',
						  `thread_id` int(11) NOT NULL DEFAULT '0',
						  `depth` tinyint(3) NOT NULL DEFAULT '0',
						  `user_id` int(11) NOT NULL DEFAULT '0',
						  `name` varchar(255) NOT NULL DEFAULT '',
						  `email` varchar(255) NOT NULL DEFAULT '',
						  `title` varchar(255) NOT NULL DEFAULT '',
						  `text` mediumtext NULL,
						  `text_old` mediumtext NULL,
						  `language` char(7) NOT NULL DEFAULT '',
						  `state` tinyint(3) NOT NULL DEFAULT '1',
						  `approved` tinyint(3) NOT NULL DEFAULT '0',
						  `verified` tinyint(3) NOT NULL DEFAULT '1',
						  `is_official` tinyint(3) NOT NULL DEFAULT '0',
						  `likes` int(11) NOT NULL DEFAULT '0',
						  `dislikes` int(11) NOT NULL DEFAULT '0',
						  `ip` varchar(50) NOT NULL DEFAULT '',
						  `submit_date` datetime NOT NULL,
						  `update_date` datetime NOT NULL DEFAULT '1000-01-01 00:00:00',
						  `import_source` varchar(20) NOT NULL DEFAULT '',
						  `import_id` int(11) NOT NULL DEFAULT '0',
						  `checked_out` int(11) unsigned NOT NULL DEFAULT '0',
						  `checked_out_time` datetime NOT NULL DEFAULT '1000-01-01 00:00:00',
						  `attribs` mediumtext NULL,
						  PRIMARY KEY  (`id`),
						  KEY `item` (`field_id`, `content_id`, `state`, `approved`),
						  KEY `content_id` (`content_id`),
						  KEY `thread_id` (`thread_id`),
						  KEY `parent_id` (`parent_id`),
						  KEY `user_id` (`user_id`),
						  KEY `submit_date` (`submit_date`),
						  KEY `import` (`import_source`, `import_id`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";

						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_comments_votes` (
						  `comment_id` int(11) NOT NULL,
						  `user_id` int(11) NOT NULL DEFAULT '0',
						  `ip` varchar(50) NOT NULL DEFAULT '',
						  `vote` tinyint(1) NOT NULL DEFAULT '1',
						  `vote_date` datetime NOT NULL,
						  PRIMARY KEY  (`comment_id`, `user_id`, `ip`),
						  KEY `user_id` (`user_id`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";

						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_comments_reactions` (
						  `comment_id` int(11) NOT NULL,
						  `user_id` int(11) NOT NULL DEFAULT '0',
						  `ip` varchar(50) NOT NULL DEFAULT '',
						  `reaction` varchar(20) NOT NULL,
						  `react_date` datetime NOT NULL,
						  PRIMARY KEY  (`comment_id`, `user_id`, `ip`, `reaction`),
						  KEY `user_id` (`user_id`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";

						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_comments_subscriptions` (
						  `id` int(11) NOT NULL AUTO_INCREMENT,
						  `field_id` int(11) NOT NULL DEFAULT '0',
						  `content_id` int(11) NOT NULL DEFAULT '0',
						  `user_id` int(11) NOT NULL DEFAULT '0',
						  `email` varchar(191) NOT NULL DEFAULT '',
						  `token` char(32) NOT NULL,
						  `confirmed` tinyint(1) NOT NULL DEFAULT '1',
						  `created` datetime NOT NULL,
						  PRIMARY KEY  (`id`),
						  UNIQUE KEY `subscriber` (`content_id`, `field_id`, `email`),
						  UNIQUE KEY `token` (`token`),
						  KEY `user_id` (`user_id`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";

						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_comments_translations` (
						  `comment_id` int(11) NOT NULL,
						  `language` char(7) NOT NULL,
						  `text` mediumtext NULL,
						  `original_hash` char(32) NOT NULL DEFAULT '',
						  `engine` varchar(20) NOT NULL DEFAULT '',
						  `modified` datetime NOT NULL,
						  `modified_by` int(11) NOT NULL DEFAULT '0',
						  PRIMARY KEY  (`comment_id`, `language`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}

					// Guests confirm their address first, the subscriptions of an earlier version count as confirmed
					if (in_array($dbprefix . 'flexicontent_comments_subscriptions', $db->getTableList(), true)
						&& !array_key_exists('confirmed', $db->getTableColumns('#__flexicontent_comments_subscriptions')))
					{
						$queries[] = "ALTER TABLE `#__flexicontent_comments_subscriptions` ADD `confirmed` tinyint(1) NOT NULL DEFAULT '1' AFTER `token`";
					}

					$upgrade_count = 0;

					foreach ($queries as $query)
					{
						try {
							$db->setQuery($query)->execute();
							$upgrade_count++;
						}
						catch (Exception $e) {
							echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
						}
					}

					echo $upgrade_count
						? '<span class="badge bg-success badge-success">table(s) created / upgraded: ' . $upgrade_count . '</span>'
						: '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Create flexicontent_mediadatas table if it does not exist
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Create/Upgrade media data DB table: </td>
					<td>
					<?php

			    $queries = array();

					if (!$mediadatas_tbl_exists)
					{
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_mediadatas` (
							`id` int(11) NOT NULL auto_increment,
							`file_id` int(11) NOT NULL,
							`state` tinyint(3) NOT NULL DEFAULT '1',
							`media_type` int(11) NOT NULL default 0, /* 0: audio , 1: video */
							`media_format` varchar(255) NULL, /* e.g 'video', 'wav', 'audio' */
							`codec_type` varchar(255) NULL, /* e.g 'audio' */
							`codec_name` varchar(255) NULL, /* e.g 'mp3', 'pcm_s24le' */
							`codec_long_name` varchar(255) NULL, /* e.g 'PCM signed 24-bit little-endian' , 'MP3 (MPEG audio layer 3)' */
							`resolution` varchar(255) NULL, /* e.g. 1280x720, 1920x1080 */
							`fps` double NULL, /* e.g. 50 (frames per second) */
							`bit_rate` int(11) NULL, /* e.g. 256000 , 320000 (bps) */
							`bits_per_sample` int(11) NULL, /* e.g. 16, 24, 32 (# bits) */
							`sample_rate` int(11) NULL, /* e.g. 44100 (HZ) */
							`duration` int(11) NOT NULL, /* e.g. 410 (seconds) */
							`channels` varchar(255) NULL, /* e.g. 1, 2, 4 (number of channels) */
							`channel_layout` varchar(255) NULL, /* e.g. 'stereo', 'mono' */
							`checked_out` int(11) unsigned NOT NULL default '0',
							`checked_out_time` datetime NOT NULL default '1000-01-01 00:00:00',
							`attribs` mediumtext NULL,
							PRIMARY KEY  (`id`),
							UNIQUE `file_id` (`file_id`),
							KEY `state` (`state`),
							KEY `media_type` (`media_type`),
							KEY `media_format` (`media_format`(191)),
							KEY `resolution` (`resolution`(191)),
							KEY `fps` (`fps`),
							KEY `bit_rate` (`bit_rate`),
							KEY `bits_per_sample` (`bits_per_sample`),
							KEY `sample_rate` (`sample_rate`),
							KEY `duration` (`duration`),
							KEY `channels` (`channels`(191)),
							KEY `channel_layout` (`channel_layout`(191))
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`;";
					}

					$upgrade_count = 0;

					if (!empty($queries))
					{
						foreach ($queries as $query)
						{
							try {
								$db->setQuery($query)->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) created / upgraded: '.$upgrade_count.'</span>';
					}

					else
					{
						echo '<span class="badge bg-info badge-info">nothing to do</span>';
					}
					?>
					</td>
				</tr>

		<?php
		// Create content_cache table if it does not exist
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Create/Upgrade content cache DB table: </td>
					<td>
					<?php

			    $queries = array();
					if ( !$content_cache_tbl_exists ) {
						$queries[] = "
							CREATE TABLE `#__flexicontent_items_tmp` (
							 `id` int(10) unsigned NOT NULL,
							 `title` VARCHAR(255) NOT NULL,
							 `alias` VARCHAR(400) NOT NULL,
							 `state` tinyint(3) NOT NULL DEFAULT '0',
							 `catid` int(10) unsigned NOT NULL DEFAULT '0',
							 `created` datetime NOT NULL DEFAULT '1000-01-01 00:00:00',
							 `created_by` int(10) unsigned NOT NULL DEFAULT '0',
							 `modified` datetime NOT NULL DEFAULT '1000-01-01 00:00:00',
							 `modified_by` int(10) unsigned NOT NULL DEFAULT '0',
							 " . (FLEXI_J40GE ? "
							    `publish_up` datetime NULL DEFAULT NULL,
							    `publish_down` datetime NULL DEFAULT NULL,
							 " : "
							    `publish_up` datetime NULL DEFAULT '1000-01-01 00:00:00',
							    `publish_down` datetime NULL DEFAULT '1000-01-01 00:00:00',
							 ") . "
							 `version` int(10) unsigned NOT NULL DEFAULT '1',
							 `ordering` int(11) NOT NULL DEFAULT '0',
							 `access` int(10) unsigned NOT NULL DEFAULT '0',
							 `hits` int(10) unsigned NOT NULL DEFAULT '0',
							 `featured` tinyint(3) unsigned NOT NULL DEFAULT '0',
							 `language` char(7) NOT NULL,
							 `type_id` int(11) NOT NULL DEFAULT '0',
							 `lang_parent_id` int(11) NOT NULL DEFAULT '0',
							 PRIMARY KEY (`id`),
							 FULLTEXT KEY `title` (`title`),
							 KEY `alias` (`alias`(64)),
							 KEY `state` (`state`),
							 KEY `catid` (`catid`),
							 KEY `created_by` (`created_by`),
							 KEY `access` (`access`),
							 KEY `language` (`language`),
							 KEY `featured` (`featured`),
							 KEY `type_id` (`type_id`),
							 KEY `lang_parent_id` (`lang_parent_id`)
							) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
						";
					} else {
						$_querycols = array();
						// This flag belongs to items_ext only. Older repairs also added it to the derived table.
						if (array_key_exists('is_uptodate', $tbl_fields['#__flexicontent_items_tmp'])) $_querycols[] = " DROP `is_uptodate`";
						if (array_key_exists('sectionid', $tbl_fields['#__flexicontent_items_tmp'])) $_querycols[] = " DROP `sectionid`";  // Drop J1.5 sectionid
						if (!array_key_exists('alias', $tbl_fields['#__flexicontent_items_tmp'])) $_querycols[] = " ADD `alias` VARCHAR(400) NOT NULL AFTER `title`";
						if (!array_key_exists('type_id', $tbl_fields['#__flexicontent_items_tmp'])) $_querycols[] = " ADD `type_id` INT(11) NOT NULL DEFAULT '0' AFTER `language`";
						if (!array_key_exists('lang_parent_id', $tbl_fields['#__flexicontent_items_tmp'])) $_querycols[] = " ADD `lang_parent_id` INT(11) UNSIGNED NOT NULL DEFAULT '0' AFTER `type_id`";
			      if (FLEXI_J40GE) $_querycols[] = " CHANGE `publish_up` `publish_up` DATETIME NULL DEFAULT NULL";
			      if (FLEXI_J40GE) $_querycols[] = " CHANGE `publish_down` `publish_down` DATETIME NULL DEFAULT NULL";
						if (!empty($_querycols)) $queries[] = "ALTER TABLE `#__flexicontent_items_tmp` " . implode(",", $_querycols);
					}

					$upgrade_count = 0;
					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) created / upgraded: '.$upgrade_count.'</span>';
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Create/Upgrade DB tables for downloads enhancements
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Create/Upgrade DB tables for downloads enhancements: </td>
					<td>
					<?php

			    $queries = array();

					if ( !$dl_history_tbl_exists ) {
						$queries[] = "
						CREATE TABLE `#__flexicontent_download_history` (
							`id` int(11) NOT NULL AUTO_INCREMENT,
							`user_id` int(11) NOT NULL,
							`file_id` int(11) NOT NULL,
							`hits` int(11) NOT NULL,
							`last_hit_on` datetime NOT NULL,
							PRIMARY KEY (`id`),
							KEY `user_id` (`user_id`),
							KEY `file_id` (`file_id`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}

					if ( !$dl_log_tbl_exists ) {
						$queries[] = "
						CREATE TABLE `#__flexicontent_download_log` (
							`id` int(11) NOT NULL AUTO_INCREMENT,
							`user_id` int(11) NOT NULL DEFAULT 0,
							`visitor_id` varchar(32) NOT NULL DEFAULT '',
							`ip_hash` varchar(32) NOT NULL DEFAULT '',
							`file_id` int(11) NOT NULL,
							`field_id` int(11) NOT NULL DEFAULT 0,
							`downloaded_on` datetime NOT NULL,
							`expire_on` datetime NOT NULL,
							PRIMARY KEY (`id`),
							KEY `user_time` (`user_id`, `downloaded_on`),
							KEY `visitor_time` (`visitor_id`, `downloaded_on`),
							KEY `ip_time` (`ip_hash`, `downloaded_on`),
							KEY `expire_on` (`expire_on`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}

					if ( !$dl_coupons_tbl_exists ) {
						$queries[] = "
						CREATE TABLE `#__flexicontent_download_coupons` (
							`id` int(11) NOT NULL AUTO_INCREMENT,
							`user_id` int(11) NOT NULL,
							`file_id` int(11) NOT NULL,
							`token` varchar(255) NOT NULL,
							`hits` int(11) NOT NULL,
							`hits_limit` int(11) NOT NULL,
							`expire_on` datetime NOT NULL default '1000-01-01 00:00:00',
							PRIMARY KEY (`id`),
							KEY `user_id` (`user_id`),
							KEY `file_id` (`file_id`),
							KEY `token` (`token`(191))
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}


					if ( !$file_usage_tbl_exists ) {
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_file_usage` (
							`id` int(11) NOT NULL,
							`context` varchar(255) NOT NULL,
							`file_id` int(11) NOT NULL default '0',
							`prop` varchar(255) NOT NULL,
							KEY  `id` (`id`),
							KEY  `file_id` (`file_id`),
							KEY  `context` (`context`(191)),
							KEY  `prop` (`prop`(191))
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}

					$upgrade_count = 0;
					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) created / upgraded: '.$upgrade_count.'</span>';
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Download links recorded for articles before a link had to pass a rights check: review them once.
		// This runs after the table above exists, see flexicontent_security::reviewRecordedFileLinks()
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Review download links recorded by earlier versions: </td>
					<td>
					<?php
					try {
						require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/security.php';
						$review = flexicontent_security::reviewRecordedFileLinks($db);

						if ($review === null) {
							echo '<span class="badge bg-info badge-info">nothing to do</span>';
						}
						else {
							echo '<span class="badge bg-success badge-success">links reviewed: ' . (int) $review['reviewed'] . ', no longer granting a download: ' . count($review['removed']) . '</span>';

							if ($review['removed']) {
								// Keep a record: a link that is wanted is recorded again when a user who may use the file removes it, saves, and adds it again
								$pairs = array_map(function ($pair) { return 'item ' . (int) $pair[0] . ' / file ' . (int) $pair[1]; }, $review['removed']);
								echo '<br/><small>' . htmlspecialchars(implode(', ', array_slice($pairs, 0, 50)) . (count($pairs) > 50 ? ', ...' : ''), ENT_QUOTES, 'UTF-8') . '</small>';

								try {
									\Joomla\CMS\Log\Log::addLogger(array('text_file' => 'flexicontent.file_links_review.php'), \Joomla\CMS\Log\Log::ALL, array('flexicontent_file_links'));
									\Joomla\CMS\Log\Log::add('Recorded download links removed by the review: ' . implode(', ', $pairs), \Joomla\CMS\Log\Log::NOTICE, 'flexicontent_file_links');
								}
								catch (\Throwable $e) {}
							}
						}
					}
					catch (\Throwable $e) {
						// Nothing was marked as done, the next update reviews again
						echo '<span class="badge badge-error">Error</span> ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
					}
					?>
					</td>
				</tr>

		<?php
		// Create layouts_conf table if it does not exist
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Create/Upgrade layouts configuration DB table: </td>
					<td>
					<?php

			    $queries = array();
					if ( !$layouts_conf_tbl_exists ) {
						$queries[] = "
						CREATE TABLE IF NOT EXISTS `#__flexicontent_layouts_conf` (
						  `template` varchar(50) NOT NULL default '',
						  `cfgname` varchar(50) NOT NULL default '',
						  `layout` varchar(20) NOT NULL default '',
						  `attribs` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
						  PRIMARY KEY  (`template`,`cfgname`,`layout`)
						) ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`";
					}

					$upgrade_count = 0;
					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								$upgrade_count++;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
						echo '<span class="badge bg-success badge-success">table(s) created / upgraded: '.$upgrade_count.'</span>';
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Create fields table if it does not exist
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Create/Upgrade fields DB table: </td>
					<td>
					<?php

			    $queries = array();
					$description = $tbl_datatypes['flexicontent_fields']['description'] ?? null;
					if ($description && $description['DATA_TYPE'] === 'varchar' && $description['EXTRA'] === ''
						&& in_array($description['COLUMN_DEFAULT'], array(null, '', "''", 'NULL'), true))
					{
						// Match the capacity of a new site without changing existing text, collation or nullability.
						$queries[] = "ALTER TABLE `#__flexicontent_fields` MODIFY `description` TEXT CHARACTER SET "
							. $db->quoteName($description['CHARACTER_SET_NAME']) . ' COLLATE ' . $db->quoteName($description['COLLATION_NAME'])
							. ($description['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL') . ' COMMENT ' . $db->quote($description['COLUMN_COMMENT']);
					}

					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								echo ($count_rows = $db->getAffectedRows()) ?
									'<span class="badge bg-success badge-success">'.$count_rows.' effected rows </span>' :
									'<span class="badge bg-info badge-info">no changes</span>' ;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// Decide if search re-indexing is needed
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Set re-index needed flag to fields</td>
					<td>
					<?php
			    $queries = array();

					// Check if there is need to update the search-index
			    $version_needs_search_reindex = version_compare($this->release_existing, '3.0.10', '<');

					if ($fields_tbl_exists && $version_needs_search_reindex)
					{
						$db->setQuery('SELECT COUNT(*) FROM #__flexicontent_items_ext LIMIT 1');
						$has_items = $db->loadResult();
						if ($has_items)
						{
							// Set dirty SEARCH properties of published fields to be ON
							$set_clause = ' SET'.
								' issearch = CASE issearch WHEN 1 THEN 2   ELSE issearch   END,'.
								' isfilter = CASE isfilter WHEN 1 THEN 2   ELSE isfilter   END,'.
								' isadvsearch = CASE isadvsearch WHEN 1 THEN 2   ELSE isadvsearch   END,'.
								' isadvfilter = CASE isadvfilter WHEN 1 THEN 2   ELSE isadvfilter   END';
							$queries[] = 'UPDATE #__flexicontent_fields'. $set_clause	." WHERE published=1";
						}
					}

					// Reverse relations now look up the derived item ID. Older imports may
					// have left it empty or stale. Preserve the raw item[:category] value.
					if ($type === 'update' && $fields_tbl_exists && $fi_rels_tbl_exists && version_compare($this->release_existing, '5.5', '<='))
					{
						$queries[] = "UPDATE IGNORE #__flexicontent_fields_item_relations AS r"
							. " JOIN #__flexicontent_fields AS f ON f.id = r.field_id"
							. " SET r.value_integer = CAST(SUBSTRING_INDEX(r.value, ':', 1) AS SIGNED)"
							. " WHERE f.field_type = 'relation'"
							. " AND NOT (r.value_integer <=> CAST(SUBSTRING_INDEX(r.value, ':', 1) AS SIGNED))";
					}

			    $version_needs_values_fix = version_compare($this->release_existing, '3.3.6', '<');

					if ($fields_tbl_exists && $version_needs_values_fix)
					{
						$db->setQuery('SELECT COUNT(*) FROM #__flexicontent_items_ext LIMIT 1');
						$has_items = $db->loadResult();

						if ($has_items)
						{
							// Set dirty Flag to force fixing values via re-indexing
							$set_clause = ' SET'.
								' issearch = CASE issearch WHEN 1 THEN 2   ELSE issearch   END,'.
								' isfilter = CASE isfilter WHEN 1 THEN 2   ELSE isfilter   END,'.
								' isadvsearch = CASE isadvsearch WHEN 1 THEN 2   ELSE isadvsearch   END,'.
								' isadvfilter = CASE isadvfilter WHEN 1 THEN 2   ELSE isadvfilter   END';
							$queries[] = 'UPDATE #__flexicontent_fields ' . $set_clause	. ' WHERE field_type=' . $db->Quote('date');
						}
					}

					if ( !empty($queries) ) {
						foreach ($queries as $query) {
							$db->setQuery($query);
							try {
								$db->execute();
								echo ($count_rows = $db->getAffectedRows()) ?
									'<span class="badge bg-success badge-success">'.$count_rows.' effected rows </span>' :
									'<span class="badge bg-info badge-info">no changes</span>' ;
							}
							catch (Exception $e) {
								echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
								continue;
							}
						}
					}
					else echo '<span class="badge bg-info badge-info">nothing to do</span>';
					?>
					</td>
				</tr>

		<?php
		// DATETIME columns of older installations default to the zero date, which a database server in its default (strict)
		// mode refuses in every ALTER TABLE that is run outside of Joomla. Give them the default of a new installation
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Zero-date column defaults: </td>
					<td>
					<?php
					require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/dbengine.php';

					try {
						$date_cols = FlexicontentDbEngine::fixZeroDateDefaults($db);

						echo $date_cols
							? '<span class="badge bg-success badge-success">' . count($date_cols) . ' column(s) updated</span> ' . htmlspecialchars(implode(', ', $date_cols), ENT_QUOTES, 'UTF-8')
							: '<span class="badge bg-info badge-info">nothing to do</span>';
					}
					catch (Exception $e) {
						echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
					}
					?>
					</td>
				</tr>

		<?php
		// Convert the tables that still use the 3-byte utf8 character set to utf8mb4. Every table is copied by its ALTER,
		// so the large ones are left for the dashboard's post-installation task, which converts one table per request
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Convert DB tables to utf8mb4: </td>
					<td>
					<?php
					require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/dbcharset.php';

					try {
						// Tables up to 32 MB, and no new table once 15 seconds have passed
						$charset_log = FlexicontentDbCharset::convertPending($db, 32 * 1024 * 1024, 15);
						$charset_left = count(FlexicontentDbCharset::getPendingTables($db));

						foreach ($charset_log as $tbl_name => $result) {
							echo ($result[0]
								? '<span class="badge bg-success badge-success">converted</span> '
								: '<span class="badge badge-error">SQL Error</span> '
							) . htmlspecialchars($tbl_name . ': ' . $result[1], ENT_QUOTES, 'UTF-8') . '<br/>';
						}

						echo $charset_left
							? '<span class="badge bg-warning badge-warning">' . $charset_left . ' table(s) left for the dashboard\'s post-installation task</span>'
							: ($charset_log ? '' : '<span class="badge bg-info badge-info">nothing to do</span>');
					}
					catch (Exception $e) {
						echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
					}
					?>
					</td>
				</tr>

			</tbody>
		</table>
		<?php
		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.endSlide');
		//echo \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.endAccordion');

		// New installation: give the (still empty) DB tables the engine chosen by NEW_INSTALL_ENGINE
		if (FLEXI_NEW_INSTALL && self::NEW_INSTALL_ENGINE === 'InnoDB')
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/dbengine.php';

			try {
				while (($engine_result = FlexicontentDbEngine::convertNext($db, $this->tablesBeforeInstall)) && $engine_result[1]);

				if (!empty($engine_result)) {
					echo '<span class="badge badge-error">SQL Error</span> ' . htmlspecialchars($engine_result[0] . ': ' . $engine_result[2], ENT_QUOTES, 'UTF-8') . '<br/>';
				}
			}
			catch (Exception $e) {
				echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
			}
		}
		?>

		<?php
		// Upgrade of a site that was moved to InnoDB: a table that this upgrade has just created must not stay MyISAM
		if (!FLEXI_NEW_INSTALL)
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/dbengine.php';

			try {
				FlexicontentDbEngine::followSiteEngineForEmptyTables($db);
			}
			catch (Exception $e) {
				echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
			}
		}
		?>

		<div class="alert alert-success" style="margin: 8px 0 64px 0;">
			<button type="button" class="btn btn-info" onclick="window.open('index.php?option=com_flexicontent','_self');" style="cursor: pointer;">
				<?php echo \Joomla\CMS\Language\Text::_('FLEXI_DASHBOARD'); ?>
		</button>
			<?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_PLEASE_COMPLETE_POST_INSTALL_TASKS_AT_DASHBOARD'); ?>
  	</div>

		<?php
		/* This code maybe used in the future to automate post-installation tasks
			<tr>
				<td valign="top">
					<?php // echo \Joomla\CMS\Language\Text::_('Choose an option to finish the install :'); ?>
				</td>
				<td valign="top" width="100%" style="font-weight: bold; color: red; font-size: 14px;">
					<a href="index.php?option=com_flexicontent&task=finishinstall&action=newinstall" style="font-weight: bold; color: red; font-size: 14px;">
		    		<?php // echo \Joomla\CMS\Language\Text::_('New install'); ?>
					</a>&nbsp;&nbsp;|&nbsp;&nbsp;
					<a href="index.php?option=com_flexicontent&task=finishinstall&action=update" style="font-weight: bold; color: red; font-size: 14px;">
		    		<?php // echo \Joomla\CMS\Language\Text::_('Update an existing install'); ?>
					</a>
				</td>
			</tr>
		*/
	}

	/*
	* $parent is the class calling this method
	* uninstall runs before any other action is taken (file removal or database processing).
	*/
	function uninstall( $parent )
	{
		$app = \Joomla\CMS\Factory::getApplication();

		// Extra CSS needed for J3.x+
		echo FLEXI_J40GE
			? '<link type="text/css" href="components/com_flexicontent/assets/css/j3x.css" rel="stylesheet">'
			: '<link type="text/css" href="components/com_flexicontent/assets/css/j4x.css" rel="stylesheet">';

		// Installed component manifest file version
		$this->release = $parent->getManifest()->version;
		echo '<div class="alert alert-info" style="margin:32px 0px 8px 0px;">' .'Uninstalling FLEXIcontent '.$this->release. '</div>';

		// init vars
		$error = false;
		$extensions = array();
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$dbprefix = $app->get('dbprefix');
		$dbname   = $app->get('db');

		// Uninstall additional flexicontent modules/plugins found in Joomla DB,
		// This code part (for uninstalling additional extensions) originates from Zoo J1.5 Component:
		// Original uninstall.php file
		// @package   Zoo Component
		// @author    YOOtheme http://www.yootheme.com
		// @copyright Copyright (C) 2007 - 2009 YOOtheme GmbH
		// @license   http://www.gnu.org/licenses/gpl-2.0.html GNU/GPLv2 only
		$manifest = isset($parent) ? $parent->getParent()->manifest : $this->manifest;
		$additional = $manifest->xpath('additional');
		$additional = count($additional) ? reset($additional) : NULL;

		if ( is_object($additional) && count( $additional->children() ) )
		{
			$exts = $additional->children();
			foreach ($exts as $ext)
			{
				// set query
				switch ( $ext->getName() )
				{
					case 'plugin':
						if( $ext->attributes()->instfolder )
						{
							$query = 'SELECT * FROM #__extensions'
								.' WHERE type='.$db->Quote($ext->getName())
								.'  AND element='.$db->Quote( $ext->attributes()->name )
								.'  AND folder='.$db->Quote( $ext->attributes()->instfolder )
								;
							// query extension id and client id
							$db->setQuery($query);
							$res = $db->loadObject();

							$res_id = (int)( @$res->extension_id );
							$extensions[] = array(
								'name' => strip_tags( $ext->asXml() ),
								'type' => $ext->getName(),
								'id' => $res_id,
								'client_id' => isset($res->client_id) ? $res->client_id : 0,
								'installer' => new \Joomla\CMS\Installer\Installer(),
								'status' => false
							);
						}
						break;
					case 'module':
						$query = 'SELECT * FROM #__extensions'
							.' WHERE type='.$db->Quote($ext->getName())
							.'  AND element='.$db->Quote($ext->attributes()->name)
							;
						// query extension id and client id
						$db->setQuery($query);
						$res = $db->loadObject();

						$res_id = (int)( @$res->extension_id );
						$extensions[] = array(
							'name' => $ext->asXml(),
							'type' => $ext->getName(),
							'id' => $res_id,
							'client_id' => isset($res->client_id) ? $res->client_id : 0,
							'installer' => new \Joomla\CMS\Installer\Installer(),
							'status' => false);
						break;
				}
			}
		}

		// uninstall additional extensions
		for ($i = 0; $i < count($extensions); $i++) {
			$extension =& $extensions[$i];

			// Joomla 6 no longer gives a new Installer its database: without this every uninstall below throws
			// and the bundled plugins / modules stay installed (the system plugin then breaks every page)
			$extension['installer']->setDatabase($db);

			if ($extension['id'] > 0 && $extension['installer']->uninstall($extension['type'], $extension['id'], $extension['client_id'])) {
				$extension['status'] = true;
			}
		}

		// The link browser for the JCE editor is not named in the manifest: the dashboard installs it on sites that have JCE
		$jce_links_installer = JPATH_SITE . '/components/com_flexicontent/librairies/JCE/installer.php';

		if (is_file($jce_links_installer))
		{
			require_once $jce_links_installer;

			try
			{
				$jce_links_removed = FlexicontentJceLinks::uninstall();
			}
			catch (\Throwable $e)
			{
				$jce_links_removed = false;
			}

			if ($jce_links_removed !== null)
			{
				$extensions[] = array('name' => 'JCE - FLEXIcontent Links', 'type' => 'plugin', 'status' => $jce_links_removed);
			}
		}

		?>
		<div class="alert alert-warning" style="margin:24px 0px 2px 0px; width: 300px;"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_ADDITIONAL_EXTENSIONS'); ?></div>
		<table class="adminlist">
			<thead>
				<tr>
					<th style="text-align:left; width:500px;">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_EXTENSION'); ?></span>
					</th>
					<th style="text-align:left">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_STATUS'); ?></span>
					</th>
				</tr>
			</thead>
			<tfoot>
				<tr>
					<td colspan="2">&nbsp;</td>
				</tr>
			</tfoot>
			<tbody>
				<?php foreach ($extensions as $i => $ext) : ?>
					<tr class="row<?php echo ($i+1) % 2; ?>">
						<td class="key" style="font-size:11px;">[<?php echo \Joomla\CMS\Language\Text::_($ext['type']); ?>] <?php echo $ext['name']; ?></td>
						<td>
							<?php $status_class = $ext['status'] ? 'badge bg-success badge-success' : 'badge badge-error'; ?>
							<span class="<?php echo $status_class; ?>"><?php echo $ext['status'] ? \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_UNINSTALLED') : \Joomla\CMS\Language\Text::_('uninstall FAILED'); ?></span>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<br/>
		<table class="adminlist">
			<thead>
				<tr>
					<th style="text-align:left; width:500px;">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_TASKS'); ?></span>
					</th>
					<th style="text-align:left">
						<span class="label"><?php echo \Joomla\CMS\Language\Text::_('COM_FLEXICONTENT_STATUS'); ?></span>
					</th>
				</tr>
			</thead>
			<tfoot>
				<tr>
					<td colspan="2">&nbsp;</td>
				</tr>
			</tfoot>
			<tbody>

		<?php
		// Alter com_flexicontent jcomments comments to be com_content comments
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Restore jComments comment to be of com_content Type</td>
					<td>
						<?php
						$queries = array();

						$query = 'SHOW TABLES LIKE "' . \Joomla\CMS\Factory::getApplication()->get('dbprefix') . 'jcomments"';
						$db->setQuery($query);
						$jcomments_tbl_exists = (bool) count($db->loadObjectList());
						if ($jcomments_tbl_exists) {
							$queries['jcomments'] = 'UPDATE #__jcomments AS j SET j.object_group="com_content" WHERE j.object_group="com_flexicontent" ';
							$queries['jcomments_objects'] = 'UPDATE #__jcomments_objects AS j SET j.object_group="com_content" WHERE j.object_group="com_flexicontent" ';
						}

						if ( !empty($queries) ) {
							$count_rows = 0;
							foreach ($queries as $tbl => $query) {
								$db->setQuery($query);
								try {
									$db->execute();
									if ($tbl=='jcomments') $count_rows = (int)$db->getAffectedRows();
								}
								catch (Exception $e) {
									echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
									break;
								}
							}
							if ( $count_rows ) {
								echo '<span class="badge bg-success badge-success">'.\Joomla\CMS\Language\Text::_("Comments restored").' ('.$count_rows.' effected rows)</span>';
							} else echo '<span class="badge bg-info badge-info">restoring not needed</span>';
						}
						else echo '<span class="badge bg-info badge-info">jComments not installed, nothing to do</span>';
						?>
					</td>
				</tr>
		<?php
		// Restore com_content component asset, as asset parent_id, for the top-level 'com_content' categories
		?>
				<tr class="row1">
					<td class="key" style="font-size:11px;">Restore com_content top-level category assets</td>
					<td>
						<?php
						$asset = new \Joomla\CMS\Table\Asset(\Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
						$asset_loaded = $asset->loadByName('com_content');  // Try to load component asset for com_content
						if (!$asset_loaded) {
							$result = 0;
						} else {
							$cc_asset = new \Joomla\CMS\Table\Asset(\Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
							$query = 'SELECT s.id FROM #__assets AS s'
								.' JOIN #__categories AS c ON s.id=c.asset_id'
								.' WHERE c.parent_id=1 AND c.extension="com_content"';
							$db->setQuery($query);
							$asset_ids = $db->loadColumn();

							$result = 2;
							foreach ($asset_ids as $asset_id)
							{
								//echo $asset_id." parent to -> " .$asset->id ."<br/>";
								$cc_asset->load($asset_id);
								$cc_asset->parent_id = $asset->id;
								$cc_asset->lft = $asset->rgt;
								$cc_asset->setLocation($asset->id, 'last-child');

								// Save the category asset (create or update it)
								if (!$cc_asset->check() || !$cc_asset->store(false)) {
									echo $cc_asset->getError();
									echo " Problem restoring asset with id: ".$cc_asset ->id;
									//echo " Problem for category with id: ".$category->id. "(".$category->title.")";
									//echo $cc_asset->getError();
									$result = 1;
								}
							}
						}

						$status_class = $result==2 ? 'badge bg-success badge-success' : 'badge badge-error';
						?>
						<span class="<?php echo $status_class; ?>"><?php
						if ($result==2) {
							echo \Joomla\CMS\Language\Text::_("Assets restored");
						} else if ($result==1) {
							echo \Joomla\CMS\Language\Text::_("Failed to restore some assets");
						} else {
							echo \Joomla\CMS\Language\Text::_("Failed to load asset for com_content.");
						}
						?></span>
					</td>
				</tr>



		<?php
		// Drop search tables
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Remove search tables</td>
					<td>
						<?php
						$tbl_prefix = $dbprefix.'flexicontent_advsearch_index_field_';
						$query = "SELECT TABLE_NAME
							FROM INFORMATION_SCHEMA.TABLES
							WHERE TABLE_SCHEMA = '".$dbname."' AND TABLE_NAME LIKE '".$tbl_prefix."%'
							";
						$db->setQuery($query);
						$tbl_names = $db->loadColumn();

						$count_removed = 0;
						if (count($tbl_names)) {
							foreach($tbl_names as $tbl_name) {
								$db->setQuery( 'DROP TABLE '.$tbl_name );
								try {
									$db->execute();
									$count_removed++;
								}
								catch (Exception $e) {
									echo '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
									continue;
								}
							}
							echo '<span class="badge bg-success badge-success">table(s) removed: '.$count_removed.'</span>';
						}
						else echo '<span class="badge bg-info badge-info">nothing to do</span>';
						?>
					</td>
				</tr>


		<?php
		// Remove stock template overrides from earlier versions
		?>
				<tr class="row0">
					<td class="key" style="font-size:11px;">Remove template overrides</td>
					<td>
						<?php
						$count_removed = $this->removeLegacyMediaOverrides();
						echo '<span class="badge bg-success badge-success">template override(s) removed: ' . $count_removed . '</span>';
						?>
					</td>
				</tr>

			</tbody>
		</table>
			<?php
	}

	/*
	* get a variable from the manifest file (actually, from the manifest cache).
	*/
	public function getExistingManifest( $name='com_flexicontent', $type='component' )
	{
		static $paramsArr = null;
		if ($paramsArr !== null) return $paramsArr;

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$db->setQuery( 'SELECT manifest_cache FROM #__extensions WHERE element = '. $db->quote($name) .' AND type= '. $db->quote($type) );
		$manifest_cache =  $db->loadResult();

		$paramsArr = json_decode((string) $manifest_cache, true);
		$paramsArr = is_array($paramsArr) ? $paramsArr : array();
		$paramsArr['version'] = (string) ($paramsArr['version'] ?? '0.0.0');
		return $paramsArr;
	}

	/*
	* sets parameter values in the component's row of the extension table
	*/
	/**
	 * JSitemap (com_jmap) data sources are not Joomla extensions, they are folders inside com_jmap/plugins/,
	 * so the installer cannot install them: copy our data source there, but only if com_jmap is installed
	 *
	 * @param   string  $source  Path of the extracted installation package
	 *
	 * @return  void
	 */
	private function _installJsitemapPlugin($source)
	{
		$src = rtrim($source, '/\\') . '/plugins/jsitemap/flexicontent';
		$dst = JPATH_ADMINISTRATOR . '/components/com_jmap/plugins/flexicontent';

		// JSitemap is not installed (or too old to have the external plugins folder), nothing to do
		if (!is_dir(JPATH_ADMINISTRATOR . '/components/com_jmap/plugins') || !is_dir($src))
		{
			return;
		}

		try
		{
			if (!is_dir($dst) && !mkdir($dst, 0755, true))
			{
				throw new RuntimeException('cannot create folder ' . $dst);
			}

			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ($iterator as $file)
			{
				$target = $dst . '/' . $iterator->getSubPathName();

				if ($file->isDir())
				{
					if (!is_dir($target) && !mkdir($target, 0755, true))
					{
						throw new RuntimeException('cannot create folder ' . $target);
					}
				}
				elseif (!@copy($file->getPathname(), $target))
				{
					// Existing file may be owned by another system user (e.g. copied manually): it is not writable
					// by the web server, but it can be replaced if the folder is writable
					if (!is_file($target) || !@unlink($target) || !@copy($file->getPathname(), $target))
					{
						throw new RuntimeException('cannot copy file ' . $target
							. (is_file($target) ? ' (existing file is not writable, owner uid ' . @fileowner($target) . ', web server uid ' . (function_exists('posix_geteuid') ? posix_geteuid() : '?') . ')' : ''));
					}
				}
			}

			// README is for the repository only
			if (is_file($dst . '/README.md'))
			{
				unlink($dst . '/README.md');
			}

			echo '<div class="alert alert-success" style="margin:8px 0px 8px 0px;">FLEXIcontent data source for JSitemap (com_jmap) was installed / updated</div>';
		}
		catch (Throwable $e)
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage('Could not install the FLEXIcontent data source for JSitemap: ' . $e->getMessage() . '. You can copy plugins/jsitemap/flexicontent manually to ' . $dst, 'warning');
		}
	}


	/** Remove copies installed by previous releases, including those in inactive templates. */
	private function removeLegacyMediaOverrides(): int
	{
		// SHA-256 of the shipped layouts, normalized to LF across Git and ZIP installations.
		$stockHashes = [
			'images' => [
				'd223a067e299a2f423c7c49c419adde7d9f4011c69d70bb6aab212f71772971a', // 234df181b
				'da40791134464094711fb2f33b9912031f5f88b77e16c0774771028e87fb134e', // 7a302ccd4
				'8799232f340d9c00d504402484ea5b491706dfc54aecb8e5789dfb176676f2fc', // 90f3832db
				'9c8b0b0ec6f66904c8ddd5001a02da20aca4d4d7a127eea803dcb93311481d60', // a4cda1ac8
				'83d4d6ade68c11e030739b108271d1718451b8aeccd58b174ac5978b1b7ee1bc', // ef718f34c
				'9e96bbd915395e4eca9f6c015c56b33a66a8992df9d43b9b14e00d43442e2e62', // dd75d7ab9
				'fa52c77b9e6e6d2ed1f6acc90d46777f9cb9fceca303676ceda0da801f45d1e7', // 5aeef1daf
				'4d8f8fdc53672d5f10e1684013f70df8ebefe1389ea0b539a737021cf86b236a', // 23ae0cd68
				'55a10b0c750adeb9203a85fe9678933ff3da42b831fb08c4c092ecd18655909e', // 5d9038eb4
			],
			'imageslist' => [
				'3935c352719dbf5d933fee7b43b401ceab971bc34515eedce4778018ce56202d', // 234df181b
				'6da8a18068a3dbdb498681a1aff28be5183b7a7db192cf2b71d93e855122d568', // a4cda1ac8
				'f0c61bb42646f10084b26a2bea19eda0d8e7ce7d2dd268ba3c34edf15c94dc4f', // ef718f34c
				'2ade77373c860979ed8234cf31c66d940608dec849feb9667dea5e08b9449987', // dd75d7ab9
				'322bbdcd46d5c681f72ab94d7921660501a37e22c823ecad80433b76798ec704', // 600d1c233
				'6b48fc41f4a1a88b7657dbea7b5f3640d3bc3ebb3b2903055c136b493e7b2050', // 23ae0cd68
				'92f3b5442a768039073753c131f3e4c829224ed8b2e75aad5f05b6d47cc69bac', // 5d9038eb4
			],
		];
		$removed = 0;

		foreach ([JPATH_SITE, JPATH_ADMINISTRATOR] as $base)
		{
			foreach ($stockHashes as $view => $hashes)
			{
				foreach (glob($base . '/templates/*/html/com_media/' . $view . '/default_fc.php') ?: [] as $file)
				{
					if (!is_file($file) || is_link($file))
					{
						continue;
					}

					$contents = file_get_contents($file);
					if ($contents !== false && in_array(hash('sha256', str_replace("\r\n", "\n", $contents)), $hashes, true))
					{
						if (unlink($file))
						{
							$removed++;
						}
					}
				}
			}
		}
		return $removed;
	}


	/**
	 * An update copies the new files but does not delete files that left the package: remove them here
	 *
	 * Only the listed files are deleted, and a folder only if it is empty afterwards
	 *
	 * @return  void
	 */
	private function _removeObsoleteFiles()
	{
		$obsolete = array(
			JPATH_SITE . '/components/com_flexicontent/layouts/html/com_media/images' => array('default_fc.php'),
			JPATH_SITE . '/components/com_flexicontent/layouts/html/com_media/imageslist' => array('default_fc.php'),
			// json_encode() / json_decode() fallback for PHP < 5.2, removed in 5.3
			JPATH_SITE . '/components/com_flexicontent/librairies/json' => array('JSON.php', 'jsonwrapper_inner.php'),
			JPATH_SITE . '/components/com_flexicontent/librairies/lessphp' => array('lessify', 'lessify.inc.php'),
			// jQuery plugins that no page loads since the native editor and uploader (#1421)
			JPATH_SITE . '/components/com_flexicontent/assets/js' => array('jquery.autogrow.js', 'jquery.pager.js', 'plupload-extend.js'),
		);

		foreach ($obsolete as $folder => $files)
		{
			if (!is_dir($folder))
			{
				continue;
			}

			foreach ($files as $file)
			{
				if (is_file($folder . '/' . $file))
				{
					@unlink($folder . '/' . $file);
				}
			}

			// rmdir() only removes an empty folder: files added by the site owner are left alone
			@rmdir($folder);
		}
	}


	/** The files that are updated have the old default heights */
	private $oldDefaultHeights = false;


	/*
	 * Up to 5.5 the default height in the options was 36. The version number is not enough: it is still 5.5 in files that
	 * already use every saved height. There the same values were chosen, they must stay.
	 */
	private function _hasOldDefaultHeights($config_file)
	{
		return is_file($config_file)
			&& preg_match('/<field\b[^>]*\bname="form-inp-height"[^>]*\bdefault="36"/', (string) file_get_contents($config_file)) === 1;
	}


	/*
	 * Up to 5.5 the heights of form elements, buttons, filters and manager lists were used only when the core LESS files
	 * were recompiled, otherwise 42px was displayed. Now a saved height is always used. Saving the options stored the old
	 * defaults (36, 36, 36, 32) without anybody choosing them: forget them, so that the site keeps its look.
	 */
	private function _forgetOldDefaultHeights()
	{
		$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$where  = ' WHERE type = ' . $db->quote('component') . ' AND element = ' . $db->quote('com_flexicontent');
		$params = json_decode((string) $db->setQuery('SELECT params FROM #__extensions' . $where)->loadResult());
		$old    = array('form-inp-height' => 36, 'ctrls-inp-height' => 36, 'filts-inp-height' => 36, 'fcman-inp-height' => 32);

		if (!is_object($params) || (int) ($params->recompile_core_less ?? 0))
		{
			return;
		}

		foreach ($old as $name => $height)
		{
			if ((int) ($params->{$name} ?? 0) !== $height)
			{
				return;
			}
		}

		foreach ($old as $name => $height)
		{
			unset($params->{$name});
		}

		$db->setQuery('UPDATE #__extensions SET params = ' . $db->quote(json_encode($params)) . $where)->execute();
	}


	/*
	 * The option 'loadfw_icomoon_css' was replaced by 'loadfw_icons', whose default is to load Font Awesome. Keep the choice
	 * of the site, otherwise one that had no icon font gets the stylesheet on every page of the frontend.
	 *
	 * Old values: 1 = load icomoon.css, 2 = do not load it. Any other value was not loaded either.
	 * New values: 1 = load Font Awesome, that has the icon-* classes of icomoon too, 2 = no icon font, 3 = SVG (is new).
	 *
	 * Runs once: a value that was saved with the new name is not changed.
	 */
	private function _adoptIconSetting()
	{
		$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$where  = ' WHERE type = ' . $db->quote('component') . ' AND element = ' . $db->quote('com_flexicontent');
		$params = json_decode((string) $db->setQuery('SELECT params FROM #__extensions' . $where)->loadResult());

		if (!is_object($params) || !property_exists($params, 'loadfw_icomoon_css') || property_exists($params, 'loadfw_icons'))
		{
			return;
		}

		$params->loadfw_icons = (int) $params->loadfw_icomoon_css === 1 ? '1' : '2';

		$db->setQuery('UPDATE #__extensions SET params = ' . $db->quote(json_encode($params)) . $where)->execute();
	}


	private function _setComponentParams($param_array)
	{
		if ( count($param_array) > 0 )
		{
			// read the existing component value(s)
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$db->setQuery('SELECT params FROM #__extensions WHERE element = "com_flexicontent"');
			$params = json_decode( $db->loadResult(), true );
			// add the new variable(s) to the existing one(s)
			foreach ( $param_array as $name => $value ) {
				$params[ (string) $name ] = (string) $value;
			}
			// store the combined new and existing values back as a JSON string
			$paramsString = json_encode( $params );
			$db->setQuery('UPDATE #__extensions SET params = ' .
			$db->quote( $paramsString ) .
			' WHERE name = "com_flexicontent"' );
			$db->execute();
		}
	}


	/*
	 * Take over the settings of the former Pro system plugin (flexisyspro): the emails about expiring items and the
	 * emails to collaborators are features of the component now, and are off there by default. The plugin that has the
	 * same name now only has the shortcodes, but its record still has the old settings.
	 *
	 * Runs once: a setting that the configuration of the component already has is not changed.
	 */
	private function _adoptProPluginSettings($source)
	{
		$app = \Joomla\CMS\Factory::getApplication();
		$db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		try
		{
			$plugin = $db->setQuery('SELECT enabled, params FROM #__extensions'
				. ' WHERE type = ' . $db->quote('plugin') . ' AND folder = ' . $db->quote('system') . ' AND element = ' . $db->quote('flexisyspro'))->loadObject();
			$old = $plugin ? json_decode((string) $plugin->params) : null;

			// A plugin that was off did none of this. Only the former version has a setting for the expiry emails
			if (!$plugin || !(int) $plugin->enabled || !is_object($old) || !property_exists($old, 'expiration_notifications'))
			{
				return;
			}

			$component = $db->setQuery('SELECT extension_id, params FROM #__extensions'
				. ' WHERE type = ' . $db->quote('component') . ' AND element = ' . $db->quote('com_flexicontent'))->loadObject();
			$params   = json_decode((string) $component->params);
			$params   = is_object($params) ? $params : new \stdClass;
			$messages = array();

			if ((int) $old->expiration_notifications && !property_exists($params, 'expiration_notifications'))
			{
				foreach (array('expiration_notifications', 'expiration_notify_days', 'expiration_notify_owner',
					'expiration_notify_groups', 'expiration_send_as_bcc', 'expiration_main_recipient') as $name)
				{
					if (property_exists($old, $name)) $params->{$name} = $old->{$name};
				}

				// The emails that the plugin has sent, so that nobody gets the same one again. 1: owner, 2: user groups
				if (in_array($db->getPrefix() . 'content_expired_notifications', $db->getTableList(), true))
				{
					$db->setQuery('INSERT IGNORE INTO #__flexicontent_expiry_mail (item_id, publish_down, notify_days, audience)'
						. ' SELECT n.item_id, n.publish_down, n.notify_days, a.audience FROM #__content_expired_notifications AS n'
						. ' CROSS JOIN (SELECT 1 AS audience UNION ALL SELECT 2) AS a')->execute();
				}

				$messages[] = 'FLEXI_PRO_EXPIRY_SETTINGS_MOVED';
			}

			// The plugin had no setting for the collaboration button, it was there when the plugin was enabled
			if (!property_exists($params, 'enable_collaboration_email'))
			{
				$params->enable_collaboration_email = '1';
				$messages[] = 'FLEXI_PRO_COLLABORATE_SETTING_MOVED';
			}

			if (!$messages)
			{
				return;
			}

			$db->setQuery('UPDATE #__extensions SET params = ' . $db->quote(json_encode($params))
				. ' WHERE extension_id = ' . (int) $component->extension_id)->execute();

			// The language that is loaded may still have the strings of the previous package
			$app->getLanguage()->load('com_flexicontent', $source . '/admin', 'en-GB', true);

			foreach ($messages as $message)
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_($message), 'notice');
			}
		}
		catch (\Throwable $e)
		{
			$app->enqueueMessage('FLEXIcontent could not take over the settings of the former Pro plugin: ' . $e->getMessage()
				. '. Please check the notifications in the configuration of FLEXIcontent.', 'warning');
		}
	}


	/*
	 * Rename Extension's Legacy Parameters to new names
	 */
	private function _renameExtensionLegacyParameters($map, $dbtbl_name, $dbcol_name, $record_id)
	{
		// Load parameters directly from DB
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'SELECT ' . $dbcol_name
			. ' FROM #__' . $dbtbl_name . ' '
			. ' WHERE '
			. '  id = ' . (int) $record_id
			;
		$attribs = $db->setQuery($query)->loadResult();

		// Decode parameters
		$_attribs = json_decode($attribs);

		$update_needed = false;

		// Set old parameter values into new parameters, removing the old parameter values
		foreach($map as $old => $new)
		{
			if (isset($_attribs->$old))
			{
				// Set new parameter value and remove legacy parameter value
				$_attribs->$new = $_attribs->$old;
				unset($_attribs->$old);

				$update_needed = true;
			}
		}

		if ($update_needed)
		{
			// Re-encode parameters
			$attribs = json_encode($_attribs);

			// Store field parameter back to the DB
			$query = 'UPDATE #__' . $dbtbl_name . ''
				.' SET ' . $dbcol_name . '=' . $db->Quote($attribs)
				.' WHERE id = ' . (int) $record_id
				;
			$db->setQuery($query)->execute();
		}

		return $update_needed;
	}


	/*
	 * Set extension parameters of matching extension records to specific values
	 */
	private function _setExtensionParameters(
			$tbl = '#__flexicontent_fields',
			$match_cols = array('field_type' => 'minigallery'),
			$id_col = 'id',
			$attr_col = 'attribs',
			$attr_vals = array(),  // For an example see minigallery case
			$attr_vals_fix = array()  // For an example see groupmarker case
	)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		
		$where = array();
		foreach($match_cols as $col => $val)
		{
			$where[]= $db->QuoteName($col) . ' = ' . $db->Quote($val);
		}

		$query = 'SELECT ' . $id_col . ', ' . $attr_col .
			' FROM ' . $tbl .
			' WHERE ' . implode(' AND ', $where)
			;
		$records = $db->setQuery($query)->loadObjectList();

		foreach($records as $r)
		{
			$r->$attr_col = json_decode($r->$attr_col);

			foreach($attr_vals as $i => $v)
			{
				$r->$attr_col->$i = $v;
			}

			foreach($attr_vals_fix as $i => $m)
			{
				if ($r->$attr_col->$i === $m[0])
				{
					$r->$attr_col->$i = $m[1];
				}
			}

			$r->$attr_col = json_encode($r->$attr_col);

			$query = 'UPDATE ' . $tbl .
				' SET ' . $attr_col . '=' . $db->Quote($r->$attr_col) .
				' WHERE ' . $id_col . ' = ' . $r->$id_col
				;
			$result = $db->setQuery($query)->execute();
		}
	}


	/*
	 * Deprecate 'minigallery' field type as 'image' field type
	 */
	private function _deprecate_field_minigallery($old_type, $new_type, & $msg, & $n)
	{
		$msg[$n++] = $this->_setExtensionParameters(
			$tbl = '#__flexicontent_fields',
			$match_cols = array('field_type' => 'minigallery'),
			$id_col = 'id',
			$attr_col = 'attribs',
			$attr_vals = array('allow_multiple' => 1, 'image_source' => 0, 'target_dir' => 0, 'popuptype' => 7)
		);

		$this->_deprecate_field($old_type, $new_type, $msg, $n);
	}


	/*
	 * Deprecate 'groupmarker' field type as 'image' field type
	 */
	private function _deprecate_field_groupmarker($old_type, $new_type, & $msg, & $n)
	{
		$msg[$n++] = $this->_setExtensionParameters(
			$tbl = '#__flexicontent_fields',
			$match_cols = array('field_type' => 'groupmarker'),
			$id_col = 'id',
			$attr_col = 'attribs',
			$attr_vals = array(),
			$attr_vals_fix = array('marker_type' => array('html_separator', 'custom_html') /* param2 => array('old value', 'new value')...*/)
		);

		$this->_deprecate_field($old_type, $new_type, $msg, $n);
	}


	/*
	 * Deprecate '$old_type' field type as '$new_type' field type
	 */
	private function _deprecate_field($old_type, $new_type, & $msg, & $n)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = 'UPDATE #__flexicontent_fields'
			.' SET field_type = ' .$db->Quote($new_type)
			.' WHERE field_type = ' .$db->Quote($old_type);

		try {
			$db->setQuery($query)->execute();
		}
		catch (Exception $e) {
			$msg[$n] = '<span class="badge badge-error">SQL Error</span> '. $e->getMessage() . '<br/>';
			return;
		}

		$count_rows = $db->getAffectedRows();
		$msg[$n] = '<span class="label label-'.($count_rows ? 'warning' : 'info').'">'.$count_rows.'</span><span class="label">'.$old_type.'</span> &nbsp; ';

		$query = 'SELECT *, extension_id AS id '
			.' FROM #__extensions'
			.' WHERE type="plugin"'
			.'  AND element='.$db->Quote( $old_type )
			.'  AND folder='.$db->Quote( 'flexicontent_fields' );

		$ext = $db->setQuery($query)->loadAssoc();

		if ($ext && $ext['id'] > 0)
		{
			$installer = new \Joomla\CMS\Installer\Installer();
			$installer->setDatabase(\Joomla\CMS\Factory::getContainer()->get('DatabaseDriver'));

			$msg[$n] = $installer->uninstall($ext['type'], $ext['id'], (int)$ext['client_id'])
				? '<br/>'.$msg[$n].', uninstalling plugin: <span class="badge bg-success badge-success">success</span> <br/>'
				: '<br/>'.$msg[$n].', uninstalling plugin: <span class="badge badge-error">failed</span> <br/>';
		}
	}
}
