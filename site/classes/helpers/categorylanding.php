<?php
/**
 * @package FLEXIcontent
 * @license GNU/GPL v2 or later
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

final class FlexicontentCategoryLanding
{
	/** Only an explicit selection on this category enables the landing page. */
	public static function itemId(int $categoryId): int
	{
		return (int) (self::categoryParams($categoryId)['landing_item_id'] ?? 0);
	}

	public static function shortChildUrls(int $categoryId): bool
	{
		return (int) (self::categoryParams($categoryId)['short_child_urls'] ?? 0) === 1;
	}

	private static function categoryParams(int $categoryId): array
	{
		static $settings = [];

		if (!$categoryId)
		{
			return [];
		}

		if (!isset($settings[$categoryId]))
		{
			$db = Factory::getContainer()->get(DatabaseInterface::class);
			$params = $db->setQuery('SELECT params FROM #__categories WHERE extension = ' . $db->quote('com_content')
				. ' AND id = ' . $categoryId)->loadResult();
			$settings[$categoryId] = (array) json_decode($params ?: '{}', true);
		}

		return $settings[$categoryId];
	}

	/** On a shared category, follow the selected item's Joomla association in the requested language. */
	public static function translatedId(int $categoryId, string $language): int
	{
		static $resolved = [];

		$id = self::itemId($categoryId);
		if (!$id || $language === '' || $language === '*')
		{
			return $id;
		}

		if (!isset($resolved[$categoryId][$language]))
		{
			$db = Factory::getContainer()->get(DatabaseInterface::class);
			$source = $db->setQuery('SELECT language FROM #__content WHERE catid = ' . $categoryId . ' AND id = ' . $id)->loadResult();
			$translation = 0;
			if ($source === $language || $source === '*')
			{
				$translation = $id;
			}
			elseif ($source)
			{
				$links = Associations::getAssociations('com_content', '#__content', 'com_content.item', $id);
				if (isset($links[$language]) && (int) $links[$language]->catid === $categoryId)
				{
					$translation = (int) $links[$language]->id;
				}
			}
			$resolved[$categoryId][$language] = $translation;
		}

		return $resolved[$categoryId][$language];
	}

	/** Can the item be displayed as the page of its category? */
	public static function isPublished(int $id, int $categoryId): bool
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$now = $db->quote(Factory::getDate()->toSql());
		$zero = $db->quote($db->getNullDate());
		$query = 'SELECT id FROM #__content WHERE id = ' . $id . ' AND catid = ' . $categoryId . ' AND state IN (1, -5)'
			. " AND (publish_up IS NULL OR publish_up = $zero OR publish_up <= $now)"
			. " AND (publish_down IS NULL OR publish_down = $zero OR publish_down >= $now)";

		return $id && $db->setQuery($query)->loadResult();
	}

	public static function assertPublished(int $id, int $categoryId): void
	{
		if (!self::isPublished($id, $categoryId))
		{
			throw new \RuntimeException(Text::_('JERROR_LAYOUT_PAGE_NOT_FOUND'), 404);
		}
	}

	/** A localised alias takes precedence over an All Languages item with the same alias. */
	public static function childId(int $categoryId, string $alias, string $language): int
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$sql = 'SELECT id FROM #__content WHERE catid = ' . $categoryId . ' AND alias = ' . $db->quote($alias);
		if ($language !== '')
		{
			$tag = $db->quote($language);
			$sql .= " AND language IN ($tag, '*') ORDER BY CASE WHEN language = $tag THEN 0 ELSE 1 END, id";
		}

		return (int) $db->setQuery($sql, 0, 1)->loadResult();
	}
}
