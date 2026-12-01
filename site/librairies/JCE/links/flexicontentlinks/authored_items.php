<?php

/**
 * @package   	JCE
 * @copyright 	Copyright (C) 2014 FLEXIcontent project. All rights reserved.
 * @license   	GNU/GPL 2 or later - http://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * @author     	Emmanuel Dannan, Ryan Demmer, ggppdk
 * 
 * Flexicontentlinks is free software. This version may have been modified pursuant
 * to the GNU General Public License, and as distributed it includes or
 * is derivative of works licensed under the GNU General Public License or
 * other free or open source software licenses.
 *
 * Based on "joomlalinks" found in JCE's core distribution, and flexicontentlinks by Emmanuel Dannan and Ryan Demmer
 */
defined('_WF_EXT') or die('RESTRICTED');

class FlexicontentlinksAuthored_items extends \Joomla\CMS\Object\CMSObject {

	var $_option = 'com_flexicontent_authored_items';

	/**
	* Constructor activating the default information of the class
	*
	* @access	protected
	*/
	public function __construct($options = array())
	{
	}


	/**
	 * Returns a reference to a editor object
	 *
	 * This method must be invoked as:
	 * 		<pre>  $browser =JContentEditor::getInstance();</pre>
	 *
	 * @access	public
	 * @return	JCE  The editor object.
	 * @since	1.5
	 */
	public static function getInstance()
	{
		static $instance;

		if (!is_object($instance))
		{
			$instance = new FlexicontentlinksAuthored_items();
		}
		return $instance;
	}


	public function getOption()
	{
		return $this->_option;
	}


	public function getList()
	{
		if (WFLinkBrowser_Flexicontentlinks::contentAllowed())
		{
			return '
			<li id="index.php?option=com_flexicontent_authored_items&view=category&layout=author" class="folder fcauthors nolink">
				<div class="uk-tree-row">
					<a href="javascript:;">
						<span class="uk-tree-icon"></span>
						<span class="uk-tree-text">' . \Joomla\CMS\Language\Text::_('FLEXI_EDITOR_LINKS_ITEMS_BY_AUTHOR') . '</span>
					</a>
				</div>
			</li>';
		}
	}


	public function getLinks($args)
	{
		require_once(JPATH_SITE . DIRECTORY_SEPARATOR. 'components' .DIRECTORY_SEPARATOR. 'com_flexicontent' .DIRECTORY_SEPARATOR. 'helpers' .DIRECTORY_SEPARATOR. 'route.php');

		$items = array();
		$layout = isset($args->layout) ? $args->layout : '';

		if ($layout && $layout!='author') return array();
		if (!WFLinkBrowser_Flexicontentlinks::contentAllowed()) return array();

		require_once(JPATH_SITE . DIRECTORY_SEPARATOR. 'components' .DIRECTORY_SEPARATOR. 'com_flexicontent' .DIRECTORY_SEPARATOR. 'classes' .DIRECTORY_SEPARATOR. 'helpers' .DIRECTORY_SEPARATOR. 'security.php');

		$db = \Joomla\CMS\Factory::getDbo();
		$me = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// The list of all accounts, and the login names, are shown only to users that can manage users (by default
		// Administrators and Super Users). Other users see the authors of content that they may view, and themselves
		$showUsername = $me->authorise('core.manage', 'com_users');

		// Add authored items
		$query	= $db->getQuery(true);
		$query->clear();
		$query
			->select($showUsername ? 'u.id, u.name, u.username' : 'u.id, u.name')
			->from('#__users AS u')
			->where('u.block = 0')
			->order('u.name ASC');

		if (!$showUsername)
		{
			$query->where('(u.id = ' . (int) $me->id . ' OR EXISTS (SELECT 1 FROM #__content AS i'
				. ' LEFT JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id'
				. ' LEFT JOIN #__flexicontent_types AS ty ON ty.id = ie.type_id'
				. ' WHERE i.created_by = u.id AND i.state IN (1, -5) AND '
				. implode(' AND ', flexicontent_security::viewableItemConditions($me)) . '))');
		}

		$db->setQuery($query);
		$users = $db->loadObjectList();

		foreach ($users as $user)
		{
			$url = FlexicontentHelperRoute::getCategoryRoute('', 0, array('layout'=>'author', 'authorid'=>$user->id));
			$items[] = array(
				'id'    => 'index.php?option=com_flexicontent_authored_items&view=category&layout=author&authorid='.$user->id,
				'url'   => self::route($url),
				'name'	=> $user->name . ($showUsername ? ' [' . $user->username . ']' : ''),
				'class'	=> 'file flexiauthor'
			);
		}

		return $items;
	}


	private static function route($url)
	{
		return WFLinkBrowser_Flexicontentlinks::route($url);
	}
}