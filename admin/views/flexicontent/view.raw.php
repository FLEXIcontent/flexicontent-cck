<?php
/**
 * @version 1.5 stable $Id: view.html.php 1900 2014-05-03 07:25:51Z ggppdk $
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
defined('_JEXEC') or die('Restricted access');


require_once __DIR__ . '/version.php';

/**
 * HTML View class for the FLEXIcontent View
 */
class FlexicontentViewFlexicontent extends \Joomla\CMS\MVC\View\HtmlView
{
	use FlexicontentVersionCheck;

	/**
	 * Creates the Entrypage
	 *
	 * @since 1.0
	 */
	function display($tpl = null)
	{
		$app    = \Joomla\CMS\Factory::getApplication();
		$params = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

		// Special displaying when getting flexicontent version
		$layout = $app->input->getString('layout', '');

		if ($layout == 'fversion')
		{
			$this->fversion($params);
		}

		// Raw output
		parent::display($tpl);
	}
}
