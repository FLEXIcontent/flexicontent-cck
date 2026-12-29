<?php
defined( '_JEXEC' ) or die( 'Restricted access' );
require_once('state.php');

class flexicontent_favs extends flexicontent_state
{
	static $instance = null;   // Needed to for late static binding, definition in parent is not enough, do not remove
	var $records = null;
	var $types = array('item' => 0, 'category' => 1);
	var $ckname = 'fcfavs';


	/**
	 * Gets class's singleton object
	 *
	 * @return  object
	 *
	 * @since 3.3.0
	 */
	public static function getInstance()
	{
		if (static::$instance === null)
		{
			static::$instance = new flexicontent_favs();
		}

		return static::$instance;
	}


	/**
	 * A login while Favourites is unpublished leaves the guest cookie intact.
	 * Signed-in views and filters must agree with the database used by ajaxfav.
	 * The login handler can still import the original records via getRecords().
	 */
	public static function guestItems()
	{
		return \Joomla\CMS\Factory::getApplication()->getIdentity()->id
			? array()
			: self::getInstance()->getRecords('item');
	}


	/**
	 * The item view may prepare every core field, even those its layout never prints.
	 * Check the rendered view / module before Joomla caches its HTML and document assets.
	 */
	public static function buttonAssets($toggle_style, $status_info, $toggle_info, $defer)
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return;

		static $loaded = false, $listening = false;
		if ($loaded) return;

		$app = \Joomla\CMS\Factory::getApplication();
		if ($defer && $app->isClient('site') && $app->getInput()->getCmd('format', 'html') === 'html')
		{
			if ($listening) return;
			$listening = true;
			$onOutput = static function ($event) use (&$loaded, $toggle_style, $status_info, $toggle_info) {
				if ($loaded) return;

				switch ($event->getName())
				{
					case 'onAfterDisplay':
						$html = $event->getArgument('source', '');
						break;
					case 'onAfterRenderModule':
						$html = $event->getArgument('subject')->content ?? '';
						break;
					case 'onBeforeCompileHead':
						// A site template can print a field or raw module outside both events.
						// Joomla 5/6 keeps that HTML in _template, separate from the component
						// buffer. Read it before the asset manager locks, without rendering again.
						$doc = $event->getArgument('document');
						$html = property_exists($doc, '_template')
							? (new \ReflectionProperty($doc, '_template'))->getValue($doc)
							: '';
						if (!str_contains((string) $html, 'fcfavs-icon_box'))
						{
							$html = $doc->getBuffer()['component'][''][''] ?? '';
						}
						break;
				}
				if (str_contains((string) $html, 'fcfavs-icon_box'))
				{
					self::buttonAssets($toggle_style, $status_info, $toggle_info, false);
				}
			};
			$dispatcher = $app->getDispatcher();
			$dispatcher->addListener('onAfterDisplay', $onOutput);
			$dispatcher->addListener('onAfterRenderModule', $onOutput);
			$dispatcher->addListener('onBeforeCompileHead', $onOutput);
			return;
		}

		$loaded = true;
		$document = $app->getDocument();
		flexicontent_html::loadFramework('flexi-lib');
		if (\Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('add_tooltips', 1))
		{
			\Joomla\CMS\HTML\HTMLHelper::_('bootstrap.tooltip');
		}

		// fcfav.js is plain JavaScript: it needs neither jQuery nor the other FLEXIcontent scripts,
		// so its URL globals are set here, if no other FLEXIcontent script has set them (same values as 'flexi_js_common')
		$site_languages    = FLEXIUtilities::getLanguages();
		$current_lang_code = flexicontent_html::getUserCurrentLang(false);
		$default_lang_code = flexicontent_html::getSiteDefaultLang();
		$lang_code         = isset($site_languages->{$current_lang_code}) ? $current_lang_code : $default_lang_code;
		$sef_lang_code     = isset($site_languages->{$lang_code}) ? $site_languages->{$lang_code}->sef : '';

		$document->addScriptDeclaration("
			if (typeof window.jbase_url_fc === 'undefined') window.jbase_url_fc = " . json_encode(\Joomla\CMS\Uri\Uri::base()) . ";
			if (typeof window.jroot_url_fc === 'undefined') window.jroot_url_fc = " . json_encode(\Joomla\CMS\Uri\Uri::root()) . ";
			if (!window.fc_sef_lang) window.fc_sef_lang = " . json_encode((string) $sef_lang_code) . ";
			var fcfav_toggle_style = " . $toggle_style . ";
			var fcfav_status_info = " . $status_info . ";
			var fcfav_toggle_info = " . $toggle_info . ";
		");

		$document->addScript(\Joomla\CMS\Uri\Uri::root(true).'/components/com_flexicontent/assets/js/fcfav.js', array('version' => FLEXI_VHASH));
		$document->getWebAssetManager()->useScript('messages');

		// Make the CSRF token available to the JS, via: Joomla.getOptions('csrf.token')
		\Joomla\CMS\HTML\HTMLHelper::_('form.csrf');

		\Joomla\CMS\Language\Text::script('FLEXI_YOUR_BROWSER_DOES_NOT_SUPPORT_AJAX',true);
		\Joomla\CMS\Language\Text::script('FLEXI_LOADING',true);
		\Joomla\CMS\Language\Text::script('FLEXI_ADDED_TO_YOUR_FAVOURITES',true);
		\Joomla\CMS\Language\Text::script('FLEXI_YOU_NEED_TO_LOGIN',true);
		\Joomla\CMS\Language\Text::script('FLEXI_REMOVED_FROM_YOUR_FAVOURITES',true);
		\Joomla\CMS\Language\Text::script('FLEXI_USERS',true);  //5
		\Joomla\CMS\Language\Text::script('FLEXI_FAVOURE',true);
		\Joomla\CMS\Language\Text::script('FLEXI_REMOVE_FAVOURITE',true); //7
		\Joomla\CMS\Language\Text::script('FLEXI_FAVS_YOU_HAVE_SUBSCRIBED',true);
		\Joomla\CMS\Language\Text::script('FLEXI_FAVS_CLICK_TO_SUBSCRIBE',true);
		\Joomla\CMS\Language\Text::script('FLEXI_TOTAL',true);
	}


	/**
	 * Method to toggle Favoured FLAG form a given $type / (record) $id pair
	 *
	 * @access public
	 * @param  $type    The type of favourites
	 * @param  $id      The ID of a record
	 * @return void
	 *
	 * @since 3.3.0
	 */
	public function toggleIsFavoured($type, $id)
	{
		$this->loadState();
		$records = !empty($this->records->$type) ? $this->records->$type : array();

		if (isset($records[$id]))
		{
			unset($records[$id]);
			$this->records->$type = $records;
			return -1;
		}
		else
		{
			$records[$id] = 1;
			$this->records->$type = $records;
			return 1;
		}
	}


	/**
	 * Method to validate the record data
	 *
	 * @access public
	 * @param  mixed    $record_data   The data of the record inside the cookie
	 *
	 * @return mixed    The validated data
	 *
	 * @since 3.3.0
	 */

	protected function validateRecordData($record_data)
	{
		// If cookie data of a record is set we assumed record is favoured
		return 1;
	}
}
