<?php
/**
 * @package         FLEXIcontent
 * @version         3.4
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2020, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

spl_autoload_register(static function ($class) {
	$map = array(
		'FCField' => JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/fcfield/parentfield.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

JLoader::register('flexicontent_html', JPATH_SITE . '/components/com_flexicontent/classes/helpers/html.php');

class plgFlexicontent_fieldsItem_actions extends FCField
{
	static $field_types = null; // Automatic, do not remove since needed for proper late static binding
	var $task_callable = null;

	public function __construct(&$subject, $params)
	{
		parent::__construct($subject, $params);
	}

	// ***
	// *** DISPLAY methods, item form & frontend views
	// ***

	// Method to create field's HTML display for item form
	public function onDisplayField(&$field, &$item)
	{
		if (!in_array($field->field_type, static::$field_types)) return;
	}

	// Method to create field's HTML display for frontend views
	public function onDisplayFieldValue(&$field, $item, $values = null, $prop = 'display')
	{
		if (!in_array($field->field_type, static::$field_types)) return;

		$field->label = \Joomla\CMS\Language\Text::_($field->label);

		// Set field and item objects
		$this->setField($field);
		$this->setItem($item);

		/**
		 * One time initialization
		 */

		static $initialized = null;
		static $app, $document, $option, $format, $realview;

		if ($initialized === null)
		{
			$initialized = 1;

			$app      = \Joomla\CMS\Factory::getApplication();
			$document = \Joomla\CMS\Factory::getDocument();
			$option   = $app->input->getCmd('option', '');
			$format   = $app->input->getCmd('format', 'html');
			$realview = $app->input->getCmd('view', '');
		}

		// Current view variable
		$view = $app->input->getCmd('flexi_callview', ($realview ?: 'item'));
		$sfx  = $view === 'item' ? '' : '_cat';

		// Check if field should be rendered according to configuration
		if (!$this->checkRenderConds($prop, $view))
		{
			return;
		}

		// On print view there are no action buttons
		if ($app->input->getInt('print', 0))
		{
			return;
		}

		// This field is meant for item contexts (item view / item listings rendered as items)
		if (!is_object($item) || !isset($item->id) || !$item->id)
		{
			return;
		}

		// Use merged item parameters (component/category/type/item/menu) like templates do
		$params = !empty($item->parameters) ? clone $item->parameters : clone \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

		// Field-level options
		$display_mode     = (int) $field->parameters->get('display_mode', 0);  // 0: auto (respect params), 1: force dropdown, 2: force inline
		$btn_grp_class    = (string) $field->parameters->get('btn_grp_dropdown_class', '');
		$container_class  = (string) $field->parameters->get('container_class', '');
		$use_legacy_guard = (int) $field->parameters->get('use_legacy_guard', 1);

		// Per-button enable switches (field config). Default: use legacy show_* behavior.
		$show_print    = (int) $field->parameters->get('show_print', 1);
		$show_email    = (int) $field->parameters->get('show_email', 1);
		$show_pdf      = (int) $field->parameters->get('show_pdf', 1);
		$show_edit     = (int) $field->parameters->get('show_edit', 1);
		$show_state    = (int) $field->parameters->get('show_state', 1);
		$show_delete   = (int) $field->parameters->get('show_delete', 1);
		$show_approval = (int) $field->parameters->get('show_approval', 1);

		// Compute print link from the current URL, like the component views do.
		// This keeps layout and filtering URL variables, avoiding a different link from the legacy buttons.
		$print_link = !empty($this->print_link) ? $this->print_link : null;
		if (!$print_link)
		{
			$curr_url = \Joomla\CMS\Uri\Uri::getInstance()->toString(array('path', 'query'));
			if ($curr_url === '')
			{
				require_once JPATH_SITE . '/components/com_flexicontent/helpers/route.php';
				$curr_url = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item));
			}
			$curr_url   = str_replace('&', '&amp;', $curr_url);
			$print_link = $curr_url . (strstr($curr_url, '?') ? '&amp;' : '?') . 'pop=1&amp;tmpl=component&amp;print=1';
		}

		// Temporarily override dropdown mode if requested by field
		if ($display_mode === 1)
		{
			$params->set('btn_grp_dropdown', 1);
		}
		elseif ($display_mode === 2)
		{
			$params->set('btn_grp_dropdown', 0);
		}

		$btn_grp_dropdown = (int) $params->get('btn_grp_dropdown', 0);

		// In dropdown mode show the button labels next to their icons (show_icons=2),
		// otherwise the core helpers render icon-only anchors.
		if ($btn_grp_dropdown)
		{
			$params->set('show_icons', 2);
		}

		// Button group icon class: field overrides, else keep param/default
		if ($btn_grp_class === '')
		{
			$btn_grp_class = $params->get('btn_grp_dropdown_class', 'icon-options');
		}

		// The core helpers also gate on legacy show_* params. When this field enables a button,
		// force the matching legacy param on the cloned params so the field controls visibility,
		// while helpers still enforce ACLs and other internal checks.
		if ($show_print)    { $params->set('show_print_icon', 1); }
		if ($show_email)    { $params->set('show_email_icon', 1); }
		if ($show_pdf)      { $params->set('show_pdf_icon', 1); }
		if ($show_edit && !$params->get('show_editbutton'))   { $params->set('show_editbutton', 1); }
		if ($show_state)    { $params->set('show_state_icon', 1); }
		if ($show_delete)   { $params->set('show_deletebutton', 1); }
		// approvalbutton has no legacy show_* param; it is controlled by state/ACL.

		// Build buttons using core helpers (they apply ACL + internal checks)
		$pdfbutton      = $show_pdf ? flexicontent_html::pdfbutton($item, $params) : '';
		$mailbutton     = $show_email ? flexicontent_html::mailbutton(FLEXI_ITEMVIEW, $params, $item->categoryslug, $item->slug, 0, $item) : '';
		$printbutton    = $show_print ? flexicontent_html::printbutton($print_link, $params) : '';
		$editbutton     = $show_edit ? flexicontent_html::editbutton($item, $params) : '';
		$statebutton    = $show_state ? flexicontent_html::statebutton($item, $params) : '';
		$deletebutton   = $show_delete ? flexicontent_html::deletebutton($item, $params) : '';
		$approvalbutton = $show_approval ? flexicontent_html::approvalbutton($item, $params) : '';

		// Fallback for the email button: the core helper depends on the com_mailto helper file, absent on some Joomla 4+ installs.
		// The PDF button has none: without a PDF generator format=pdf gives the ordinary page
		if ($show_email && !$mailbutton && empty($app->input->getInt('print', 0)))
		{
			$item_url_abs = \Joomla\CMS\Uri\Uri::getInstance()->toString(array('scheme', 'host', 'port'))
				. \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item));
			$subject = rawurlencode($item->title ?? '');
			$body    = rawurlencode($item_url_abs);
			$mail_label = \Joomla\CMS\Language\Text::_('FLEXI_EMAIL');
			$mailbutton = ' <a href="mailto:?subject=' . $subject . '&amp;body=' . $body . '" class="fc_mailbutton" title="' . htmlspecialchars($mail_label, ENT_QUOTES, 'UTF-8') . '" rel="nofollow"><span class="icon-envelope' . ($btn_grp_dropdown ? ' fcIconPadRight' : '') . '"></span>' . ($btn_grp_dropdown ? $mail_label : '') . '</a> ';
		}

		$has_buttons = ($pdfbutton || $mailbutton || $printbutton || $editbutton || $deletebutton || $statebutton || $approvalbutton);

		// Nothing to show
		if (!$has_buttons)
		{
			return;
		}

		// The hardcoded buttons of the templates are left out when this field is displayed. A field can also be created without
		// being displayed (option to create all fields always): FlexicontentFields marks the item when the field is placed
		$field->replaces_item_buttons = (bool) $use_legacy_guard;

		// Get layout name
		$viewlayout = $field->parameters->get('viewlayout', '');
		$viewlayout = $viewlayout && $viewlayout !== 'value_default' ? $viewlayout : 'value_default';

		// Create field's viewing HTML, using layout file
		$field->{$prop} = array();
		include(self::getViewPath($field->field_type, $viewlayout));

		if (is_array($field->{$prop}))
		{
			$field->{$prop} = implode('', $field->{$prop});
		}
	}
}
