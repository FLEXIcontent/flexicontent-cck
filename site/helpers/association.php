<?php
/**
 * @package     Joomla.Site
 * @subpackage  com_content
 *
 * @copyright   Copyright (C) 2005 - 2014 Open Source Matters, Inc. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Multilanguage;
use Joomla\Component\Categories\Administrator\Helper\CategoryAssociationHelper as J4_CategoryAssociationHelper;

// Lazy class loading (was JLoader::register): loaded only if/when used.
spl_autoload_register(static function ($class) {
	if ($class === 'FlexicontentHelperRoute' && is_file($f = JPATH_SITE . '/components/com_flexicontent/helpers/route.php')) require_once $f;
}, true, true);


/*
 * Class is different in J3 ...
 */
if (!FLEXI_J40GE)
{
	// Lazy class loading (was JLoader::register): loaded only if/when used.
	spl_autoload_register(static function ($class) {
		if ($class === 'CategoryHelperAssociation' && is_file($f = JPATH_ADMINISTRATOR . '/components/com_categories/helpers/association.php')) require_once $f;
	}, true, true);

	class CategoryAssociationHelper extends CategoryHelperAssociation {}
}
else
{
	class CategoryAssociationHelper extends J4_CategoryAssociationHelper {}
}


/**
 * Content Component Association Helper
 *
 * @package     Joomla.Site
 * @subpackage  com_content
 * @since       3.0
 */
abstract class FlexicontentHelperAssociation extends CategoryAssociationHelper
{
	/**
	 * Method to get the associations for a given item
	 *
	 * @param   integer  $id    Id of the item
	 * @param   string   $view  Name of the view
	 *
	 * @return  array   Array of associations for the item
	 *
	 * @since  3.0
	 */

	public static function getAssociations($id = 0, $view = null)
	{
		$jinput = \Joomla\CMS\Factory::getApplication()->input;

		$view   = is_null($view) ? $jinput->get('view', '', 'cmd') : $view;
		$id     = empty($id) ? $jinput->get('id', 0, 'int') : $id;
		$return = [];

		if ($view === 'item')
		{
			$associations = $id ? self::getItemAssociations($id) : array();

			if (!$associations)
			{
				return self::_getMenuAssociations($view, $id);
			}

			foreach ($associations as $tag => $assoc)
			{
				$return[$tag] = FlexicontentHelperRoute::getItemRoute($assoc->title_slug, $assoc->cat_slug, 0, $assoc) . '&lang=' . self::_getUrlLanguageCode($tag);
			}
			return $return;
		}

		elseif ($view === 'category')
		{
			$cid    = $jinput->getInt('cid');
			$layout = $jinput->getCmd('layout');
			if ($cid)
			{
				$db     = version_compare(JVERSION, '4', 'lt') ? Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class) : Factory::getContainer()->get('DatabaseDriver');
				$category = $db->setQuery('SELECT id, language FROM #__categories WHERE id = ' . $cid)->loadObject();
			}
			// Assume language ALL if no current language
			else $category = (object) array('language' => '*');

			if ($layout === 'tags')
			{
				$tagid = $jinput->getInt('tagid', 0);
				$associations = $tagid ? self::getTagAssociations($tagid) : array();

				if ($associations)
				{
					$urlvars = flexicontent_html::getCatViewLayoutVars($catmodel = null, $use_slug = true);

					foreach ($associations as $tag => $assoc)
					{
						// Language code must be added to the URL for categories of type ALL !!!
						// to allow switching between languages filtering the category items according to their language
						$return[$tag] = FlexicontentHelperRoute::getCategoryRoute($cid, 0, $urlvars, $assoc)
							. ($category->language === '*' ? '&lang=' . self::_getUrlLanguageCode($tag) : '');
					}

					return $return;
				}
			}

			// Generic author and tag menus have no category record to associate.
			if (!$cid && (($layout === 'author' && $jinput->getInt('authorid')) || ($layout === 'tags' && $tagid)))
			{
				return self::getLayoutAssociations($layout);
			}

			$associations = $cid ? self::getCatAssociations($cid) : array();

			if (!$associations)
			{
				$associations = self::_getMenuAssociations($view, $cid);
				foreach ($associations as $tag => $assoc)
				{
					$return[$tag] = $assoc . ($category->language === '*' ? '&lang=' . self::_getUrlLanguageCode($tag) : '');
				}
				return $return;
			}

			$urlvars = flexicontent_html::getCatViewLayoutVars($catmodel = null, $use_slug = true);

			foreach ($associations as $tag => $assoc)
			{
				// Language code must be added to the URL for categories of type ALL !!!
				// to allow switching between languages filtering the category items according to their language
				$return[$tag] = FlexicontentHelperRoute::getCategoryRoute($assoc->title_slug, 0, $urlvars, $assoc)
					. ($category->language === '*' ? '&lang=' . self::_getUrlLanguageCode($tag) : '');
			}

			return $return;
		}

		else
		{
			// We do not have do associations for legacy views, use current Joomla menu item associations
			return array();
		}
	}


	/**
	 * The code of a language in the addresses of the site: "URL Language Code" of the content language.
	 * It is not always the start of the language tag: with en-GB and en-US the codes are e.g. "en" and "en-us"
	 */
	private static function _getUrlLanguageCode($tag)
	{
		$languages = LanguageHelper::getLanguages('lang_code');

		return !empty($languages[$tag]->sef) ? $languages[$tag]->sef : substr($tag, 0, 2);
	}


	/**
	 * Get the translations of an item that the item view shows to the current user, and the item itself
	 */
	public static function getItemAssociations($item_id)
	{
		if (!$item_id)
		{
			return array();
		}

		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		$viewable = flexicontent_security::viewableItemConditions($user, 'i', 'ty');

		// As for Joomla articles: who may edit articles also gets the links to translations that are not public yet
		if (!$user->authorise('core.edit.state', 'com_content') && !$user->authorise('core.edit', 'com_content'))
		{
			$now  = $db->quote(Factory::getDate()->toSql());
			$null = $db->quote($db->getNullDate());

			$viewable[] = 'i.state IN (1, -5, 2)';
			$viewable[] = '(i.publish_up IS NULL OR i.publish_up = ' . $null . ' OR i.publish_up <= ' . $now . ')';
			$viewable[] = '(i.publish_down IS NULL OR i.publish_down = ' . $null . ' OR i.publish_down >= ' . $now . ')';
		}

		$query = 'SELECT i.language, ie.type_id, i.id, i.catid, '
			. '  CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(":", i.id, i.alias) ELSE i.id END as title_slug, '
			. '  CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(":", c.id, c.alias) ELSE c.id END as cat_slug '
			. ' FROM #__associations AS a'
			. ' JOIN #__associations AS k ON a.`key`=k.`key`'
			. ' JOIN #__content AS i ON i.id = k.id'
			. ' JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id '
			. ' LEFT JOIN #__flexicontent_types AS ty ON ty.id = ie.type_id '
			. ' JOIN #__categories AS c ON c.id = i.catid '
			. ' WHERE a.id = '. $item_id .' AND a.context = ' . $db->Quote('com_content.item')
			. ' AND (i.id = ' . (int) $item_id . ' OR (' . implode(' AND ', $viewable) . '))';

		$translations = $db->setQuery($query)->loadObjectList('language');

		return $translations;
	}


	public static function getTagAssociations($tag_id)
	{

		if (!$tag_id)
		{
			return array();
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if (!FLEXI_FALANG) return array();

		$query  =
			//'SELECT la.lang_code AS language, t.id AS id, '
			'SELECT la.lang_code AS language, t.id AS id, '
			. '  CASE WHEN CHAR_LENGTH(fat.value) THEN fat.value ELSE t.name END as title, '
			. '  CONCAT_WS(":", t.id, t.alias) AS title_slug '
			//. '  CASE WHEN CHAR_LENGTH(faa.value) THEN CONCAT_WS(":", t.id, faa.value) ELSE CONCAT_WS(":", t.id, t.alias) END as title_slug '
			.' FROM #__flexicontent_tags AS t'
			.' JOIN #__tags AS jt ON t.jtag_id = jt.id'
			. ' JOIN #__falang_content AS fat ON fat.reference_table = "tags" '
			. '   AND fat.reference_field = "title" AND fat.reference_id = t.jtag_id'
			. ' LEFT JOIN #__falang_content AS faa ON faa.reference_table = "tags" '
			. '   AND faa.reference_field = "alias" AND faa.reference_id = t.jtag_id'
			. ' JOIN #__languages AS la ON la.lang_id = fat.language_id '
			. ' WHERE t.id = '. $tag_id;
		;
		$translations = $db->setQuery($query)->loadObjectList('language');
		$lang = flexicontent_html::getSiteDefaultLang();
		if ($translations && !isset($translations[$lang]))
		{
			$tag = $db->setQuery('SELECT t.name AS title, CONCAT_WS(":", t.id, t.alias) AS title_slug '
				. ' FROM #__flexicontent_tags AS t'
				. ' WHERE t.id = '. $tag_id
			)->loadObject();
			$translations[$lang] = (object) array('language' => $lang, 'id' => ($tag_id), 'title' => $tag->title, 'title_slug' => $tag->title_slug);
		}
		//echo '<pre>'; print_r($translations); echo '</pre>'; exit;

		return $translations;
	}


	/**
	 * Get the translations of a category that are published and viewable for the current user, and the category itself
	 */
	public static function getCatAssociations($cat_id)
	{
		if (!$cat_id)
		{
			return array();
		}

		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$query = 'SELECT c.language, c.id, '
			. '  CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(":", c.id, c.alias) ELSE c.id END as title_slug '
			. ' FROM #__associations AS a'
			. ' JOIN #__associations AS k ON a.`key`=k.`key`'
			. ' JOIN #__categories AS c ON c.id = k.id '
			. ' WHERE a.id = '. $cat_id .' AND a.context = ' . $db->Quote('com_categories.item')
			. ' AND (c.id = ' . (int) $cat_id . ' OR c.id IN (' . flexicontent_security::viewableCategoryIdList($user, true) . '))';

		$translations = $db->setQuery($query)->loadObjectList('language');

		return $translations;
	}


	private static function getLayoutAssociations($layout)
	{
		$app = \Joomla\CMS\Factory::getApplication();
		$menus = $app->getMenu();
		$current = $menus->getActive();
		if (!$current) return array();

		$other = \Joomla\CMS\Language\Associations::getAssociations('com_menus', '#__menu', 'com_menus.item', $current->id, 'id', '', '');
		$key = $layout === 'author' ? 'authorid' : 'tagid';
		$id = $app->input->getInt($key);
		$links = array();
		foreach (\Joomla\CMS\Language\LanguageHelper::getLanguages('lang_code') as $tag => $language)
		{
			$target = isset($other[$tag]) ? $menus->getItem($other[$tag]->id) : ($current->language === '*' ? $current : null);
			if (!$target || ($target->query['option'] ?? '') !== 'com_flexicontent'
				|| ($target->query['layout'] ?? '') !== $layout || !empty($target->query['cid'])
				|| (!empty($target->query[$key]) && (int) $target->query[$key] !== $id))
			{
				continue;
			}
			$slug = $app->input->getString($key, (string) $id);
			$vars = array('layout' => $layout, $key => (int) $slug === $id ? $slug : $id);
			$links[$tag] = FlexicontentHelperRoute::getCategoryRoute(0, $target->id, $vars, (object) array('language' => '*'))
				. '&lang=' . $language->sef;
		}
		return $links;
	}


	private static function _getMenuAssociations($view, $id)
	{
		if ($view == 'item')
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_items.php';
			$record = new flexicontent_items(\Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
			$record->load(array('id' => $id));
		}
		elseif ($view == 'category')
		{
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_categories.php';
			$record = new flexicontent_categories(\Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
			$record->load(array('id' => $id));
		}

		if (($view !== 'item' && $view !== 'category') || $record->language !== '*')
		{
			return array();
		}

		$app    = \Joomla\CMS\Factory::getApplication();
		$jinput = $app->input;
		$menus  = $app->getMenu();
		$Itemid = $jinput->getInt('Itemid', 0);

		$langAssociations = \Joomla\CMS\Language\Associations::getAssociations('com_menus', '#__menu', 'com_menus.item', $Itemid, 'id', '', '');
		$associations     = array();

		foreach ($langAssociations as $tag => $menu_item)
		{
			$menu    = $menus->getItem($menu_item->id);
			$moption = isset($menu->query['option']) ? $menu->query['option'] : '';

			$matched = false;

			if (0 && $moption !== 'com_flexicontent')
			{
				// Active menu is a Non-flexicontent menu item, e.g. a Joomla category or Joomla article menu item
				// just switch to associated menu item without also pointing to the record
				$associations[$tag] = 'index.php?Itemid=' . $menu_item->id;
			}

			elseif ($view === 'item')
			{
				$title_slug = $record->id . ':' . $record->alias;
				$cat_slug   = self::_getItemCatSlug($record, $menu, $categoryLanguage);
				if ($categoryLanguage !== '*' && $categoryLanguage !== $tag)
				{
					// The item's category cannot be routed under a menu in the other language.
					$associations[$tag] = 'index.php?Itemid=' . (int) $menu_item->id . '&lang=' . self::_getUrlLanguageCode($tag);
					continue;
				}

				$associations[$tag] = FlexicontentHelperRoute::getItemRoute($title_slug, $cat_slug, $menu_item->id, $record) . '&lang=' . self::_getUrlLanguageCode($tag);
			}
			elseif ($view === 'category')
			{
				$title_slug = $record->id . ':' . $record->alias;
				$urlvars    = flexicontent_html::getCatViewLayoutVars($catmodel = null, $use_slug = true);

				$associations[$tag] = FlexicontentHelperRoute::getCategoryRoute($title_slug, $menu_item->id, $urlvars, $record) . '&lang=' . self::_getUrlLanguageCode($tag);
			}
			else
			{
				// UNHANDLED view case, switch to associated menu item without also pointing to the record
				$associations[$tag] = 'index.php?Itemid=' . $menu_item->id;
			}
		}

		return $associations;
	}



	/**
	 *  Get category slug for a content item, considering if the given menu item points to a category belonging to the item
	 */
	private static function _getItemCatSlug($record, $menu, &$categoryLanguage)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$moption = isset($menu->query['option']) ? $menu->query['option'] : '';
		$mview   = isset($menu->query['view']) ? $menu->query['view'] : '';
		$mcid    = isset($menu->query['cid']) ? $menu->query['cid'] : '';

		/**
		 * Get the categories assigned to the item
		 */
		$catids  = array();

		if ($moption === 'com_flexicontent' && $mview === 'category' && $mcid)
		{
			$query = $db->getQuery(true)->select('catid')
				->from('#__flexicontent_cats_item_relations')
				->where('itemid = ' . (int) $record->id);

			$catids = $db->setQuery($query)->loadColumn();
		}

		// Use matching category from menu item, otherwise use main category of item
		$matched_cid = in_array($mcid, $catids) ? $mcid : $record->catid;

		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_categories.php';
		$cat = new flexicontent_categories(\Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class));
		$cat->load(array('id' => $matched_cid));

		$categoryLanguage = $cat->language;
		return $matched_cid . ($cat ? ':' . $cat->alias : '');
	}
}

