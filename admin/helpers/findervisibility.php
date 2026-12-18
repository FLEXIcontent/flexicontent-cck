<?php
/**
 * Apply FLEXIcontent visibility to the separate link written by Joomla's Articles indexer.
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

class FlexicontentFinderVisibility
{
	/**
	 * FLEXIcontent updates the Smart Search index on a data change only when Joomla's "Content - Smart Search" plugin is
	 * enabled. That plugin is Joomla's own switch for it: it passes the saves, state changes and deletions of the forms
	 * and of the lists on to the Smart Search plugins. The changes that it does not see (batch tasks, access and category
	 * state changes of the lists) follow the same switch, or the index would hold only a part of the changes
	 *
	 * @return  bool
	 */
	public static function indexingEnabled()
	{
		return PluginHelper::isEnabled('content', 'finder');
	}

	/**
	 * Tell the Smart Search plugins about a change that Joomla's "Content - Smart Search" plugin does not see.
	 * Every Smart Search event that FLEXIcontent triggers itself goes through here
	 *
	 * @param   string  $name       The event, e.g. onFinderAfterSave
	 * @param   array   $arguments  The arguments of the event
	 *
	 * @return  bool  True when the event was sent to the Smart Search plugins and none of them failed
	 */
	public static function notify($name, array $arguments)
	{
		if (!self::indexingEnabled())
		{
			return false;
		}

		// The change that is reported here is stored already. A Smart Search plugin that fails, also one that fails while it
		// is loaded (an outdated third-party plugin), must not turn the finished action into an error page: the index is
		// not up to date then, and that is logged and told to the back-end user. Only these two calls are guarded
		try
		{
			PluginHelper::importPlugin('finder');
			Factory::getApplication()->triggerEvent($name, $arguments);
		}
		catch (\Throwable $e)
		{
			self::reportFailure($name, $e);

			return false;
		}

		return true;
	}

	/**
	 * A Smart Search plugin failed: write it to administrator/logs/flexicontent.finder_errors.php, and warn a back-end user
	 * once per request (a batch reports every item)
	 *
	 * @param   string      $name  The event that was being sent
	 * @param   \Throwable  $e     What the plugin threw
	 *
	 * @return  void
	 */
	private static function reportFailure($name, \Throwable $e)
	{
		static $logger = false, $warned = false;

		try
		{
			if (!$logger)
			{
				Log::addLogger(array('text_file' => 'flexicontent.finder_errors.php'), Log::ALL, array('com_flexicontent.finder'));
				$logger = true;
			}

			Log::add(
				'Smart Search index not updated, a Smart Search plugin failed on ' . $name . ': ' . get_class($e) . ': ' . $e->getMessage()
					. ' in ' . $e->getFile() . ':' . $e->getLine(),
				Log::ERROR,
				'com_flexicontent.finder'
			);
		}
		catch (\Throwable $ignore)
		{
			// The log file can not be written: the warning below is still given
		}

		$app = Factory::getApplication();

		if (!$warned && $app->isClient('administrator'))
		{
			$warned = true;
			$app->getLanguage()->load('com_flexicontent', JPATH_ADMINISTRATOR);
			// The text of the error comes from the plugin and may quote stored data: a message is printed as HTML
			$app->enqueueMessage(Text::sprintf('FLEXI_FINDER_INDEX_NOT_UPDATED', htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')), 'warning');
		}
	}

	public static function accessLevel($article, $type, $path)
	{
		if (!isset($path->published)) return 0;

		$levels = array_unique(array_diff(array_map('intval', [$article, $type, $path->lowest, $path->highest]), [0, 1]));
		return count($levels) > 1 ? 0 : (int) (reset($levels) ?: 1);
	}

	private static function articleUrl($id)
	{
		return 'index.php?option=com_content&view=article&id=' . (int) $id;
	}

	/** Include the main category's ancestors and the adapter's default type when refreshing type 1. */
	private static function items($scope, $ids)
	{
		$ids = array_filter(array_map('intval', (array) $ids));
		if (!$ids) return [];
		$includeDefaultType = $scope === 'type' && in_array(1, $ids, true);

		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select('a.id, a.access, a.state, a.publish_up, a.publish_down, e.item_id AS managed_id, t.access AS type_access, t.published AS type_state')
			->select('MIN(p.published) AS published, MAX(p.published) AS highest_state')
			->select('MIN(NULLIF(p.access, 1)) AS lowest, MAX(NULLIF(p.access, 1)) AS highest')
			->from('#__content AS a')
			->join($includeDefaultType ? 'LEFT' : 'INNER', '#__flexicontent_items_ext AS e ON e.item_id = a.id')
			->join('LEFT', '#__flexicontent_types AS t ON t.id = COALESCE(e.type_id, 1)')
			->join('LEFT', "#__categories AS c ON c.id = a.catid AND c.extension = 'com_content'")
			->join('LEFT', '#__categories AS p ON p.extension = c.extension AND c.lft BETWEEN p.lft AND p.rgt')
			->group('a.id, a.access, a.state, a.publish_up, a.publish_down, e.item_id, t.access, t.published');

		if ($scope === 'category')
		{
			$query->where('EXISTS (SELECT 1 FROM #__categories AS parent WHERE parent.extension = c.extension'
				. ' AND c.lft BETWEEN parent.lft AND parent.rgt AND parent.id IN (' . implode(',', $ids) . '))');
		}
		else
		{
			$query->where(($scope === 'type' ? 't.id' : 'a.id') . ' IN (' . implode(',', $ids) . ')');
		}
		return $db->setQuery($query)->loadObjectList();
	}

	private static function visiblePath($row)
	{
		return (int) $row->published === 1 && (int) $row->highest_state === 1 && (int) $row->type_state === 1;
	}

	/** True when the adapter would index the article and the complete FLEXIcontent path is published. */
	public static function published($row, $archived, $inProgress)
	{
		$state = (int) $row->state;
		return self::visiblePath($row) && ($state === 1 || ($state === 2 && $archived) || ($state === -5 && $inProgress));
	}

	/** Finder calls this immediately before writing an article during a rebuild or reindex. */
	public static function prepare($event)
	{
		$item = $event->getArgument('subject') ?? $event->getArgument(0);
		if (!$item || $item->url !== self::articleUrl($item->id)) return;

		foreach (self::items('article', [$item->id]) as $row)
		{
			$access = self::accessLevel($row->access, $row->type_access, $row);
			// Preserve a stricter visibility level already supplied by a Finder listener.
			$current = (int) $item->access;
			$item->access = $current === 1 || $current === $access ? $access : ($access === 1 ? $current : 0);
			if (!self::visiblePath($row)) $item->state = 0;
		}
	}

	// Compare the actual table object, not just its ID. A request may store it again
	// or load another copy of the same record. Never suppress an unknown event.
	private static $savedVisibility;

	private static function signature($scope, $row)
	{
		return [$scope, (int) $row->id, (int) ($row->access ?? -1), (int) ($row->published ?? -1),
			$scope === 'category' ? (int) ($row->parent_id ?? -1) : null];
	}

	public static function forgetVisibility($row)
	{
		if (isset(self::$savedVisibility[$row])) unset(self::$savedVisibility[$row]);
	}

	public static function rememberVisibility($scope, $row, $changed = false)
	{
		self::$savedVisibility ??= new \WeakMap();
		self::$savedVisibility[$row] = [self::signature($scope, $row), $changed];
	}

	public static function visibilityUnchanged($scope, $row, $nativeCategory = false)
	{
		// Joomla's native category adapter can overwrite access between the
		// table notification and a com_categories save. Reapply our rules then.
		if (!isset(self::$savedVisibility[$row])) return false;
		[$signature, $changed] = self::$savedVisibility[$row];
		return !($nativeCategory && $changed) && $signature === self::signature($scope, $row);
	}

	/** The Finder event normally runs before the type model's fallback. */
	public static function refreshSavedType($row)
	{
		if (self::visibilityUnchanged('type', $row)) return;

		self::refresh('type', [$row->id]);
		self::rememberVisibility('type', $row);
	}

	/** Run after the native adapter, which also updates its rows directly on incremental events. */
	public static function afterSave($event)
	{
		$context = $event->getArgument('context') ?? $event->getArgument(0);
		$row = $event->getArgument('subject') ?? $event->getArgument(1);
		if (!$row) return;

		if (in_array($context, ['com_content.article', 'com_content.form', 'com_flexicontent.form'], true))
			self::refresh('article', [$row->id]);
		elseif ($context === 'com_flexicontent.type')
			self::refreshSavedType($row);
		elseif (in_array($context, ['com_categories.category', 'com_flexicontent.category'], true)
			&& ($row->extension ?? 'com_content') === 'com_content'
			&& !self::visibilityUnchanged('category', $row, $context === 'com_categories.category'))
			self::refresh('category', [$row->id]);
	}

	public static function afterState($event)
	{
		$pks = $event->getArgument('subject') ?? $event->getArgument('pks') ?? $event->getArgument(1);
		if ($event->getName() === 'onFinderCategoryChangeState')
		{
			$extension = $event->getArgument('context') ?? $event->getArgument('extension') ?? $event->getArgument(0);
			if (in_array($extension, ['com_content', 'com_flexicontent'], true)) self::refresh('category', $pks);
			return;
		}
		$context = $event->getArgument('context') ?? $event->getArgument(0);
		if (in_array($context, ['com_content.article', 'com_content.form', 'com_flexicontent.form'], true))
			self::refresh('article', $pks);
		elseif ($context === 'com_content.category')
			self::refresh('category', $pks);
	}

	public static function refresh($scope, $ids)
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$core = new Registry(PluginHelper::getPlugin('finder', 'content')->params ?? '');
		$fc = $scope === 'type' ? new Registry(PluginHelper::getPlugin('finder', 'flexicontent')->params ?? '') : null;
		// Disabling an adapter leaves its existing links in Finder. A later
		// type rename must not be needed to hide a newly restricted subtree.
		if ($scope === 'category' && !PluginHelper::isEnabled('finder', 'flexicontent')
			&& $db->setQuery("SELECT 1 FROM #__finder_links WHERE url LIKE 'index.php?option=com_flexicontent&view=item&id=%'", 0, 1)->loadResult())
		{
			$params = $db->setQuery("SELECT params FROM #__extensions WHERE type = 'plugin' AND folder = 'finder' AND element = 'flexicontent'")->loadResult();
			$fc = new Registry($params ?: '');
		}

		$pending = [];
		foreach (self::items($scope, $ids) as $row)
		{
			$access = self::accessLevel($row->access, $row->type_access, $row);
			$links = [];
			// Only the FLEXIcontent adapter assigns type 1 to an unbound Joomla article.
			if ($row->managed_id !== null)
				$links[self::articleUrl($row->id)] = self::published($row, $core->get('search_archived', 1), false);
			if ($fc)
			{
				$links['index.php?option=com_flexicontent&view=item&id=' . (int) $row->id] =
					self::published($row, $fc->get('search_archived', 1), true);
			}
			foreach ($links as $url => $published)
			{
				$pending[$url] = [
					'access' => (int) $access,
					'state' => (int) $published,
					'publish_start_date' => (int) $row->publish_up ? $row->publish_up : null,
					'publish_end_date' => (int) $row->publish_down ? $row->publish_down : null,
				];
				if (count($pending) === 500)
				{
					self::writeLinks($db, $pending);
					$pending = [];
				}
			}
		}
		if ($pending) self::writeLinks($db, $pending);
	}

	/** Find older category-specific keys in one lookup per batch, including legacy-only items. */
	private static function includeLegacyLinks($db, array $links)
	{
		$patterns = [];
		foreach ($links as $url => $values)
		{
			if (str_starts_with($url, 'index.php?option=com_flexicontent&view=item&id='))
			{
				// Keep the underscore literal so the index can use the whole URL prefix.
				$patterns[] = 'url LIKE ' . $db->quote(str_replace('_', '!_', $url) . '&cid=%') . " ESCAPE '!'";
			}
		}
		if (!$patterns) return $links;

		$query = 'SELECT url FROM #__finder_links WHERE ' . implode(' OR ', $patterns);
		foreach ($db->setQuery($query)->loadColumn() as $url)
		{
			// Match the complete original key, including the item ID, before copying its values.
			$base = explode('&cid=', $url, 2)[0];
			if (isset($links[$base])) $links[$url] = $links[$base];
		}
		return $links;
	}

	/** Update only the specified columns of existing URLs. Never insert missing links. */
	public static function writeLinks($db, array $links)
	{
		foreach (array_chunk($links, 500, true) as $batch)
		{
			self::updateLinks($db, self::includeLegacyLinks($db, $batch));
		}
	}

	private static function updateLinks($db, array $links)
	{
		foreach (array_chunk($links, 500, true) as $batch)
		{
			$urls = [];
			$columns = [];
			foreach ($batch as $url => $values)
			{
				$key = $db->quote($url);
				$urls[] = $key;
				foreach ($values as $column => $value)
				{
					$columns[$column][$key] = $value === null ? 'NULL' : (is_int($value) ? (string) $value : $db->quote($value));
				}
			}

			$query = $db->getQuery(true)->update('#__finder_links');
			foreach ($columns as $column => $values)
			{
				$name = $db->quoteName($column);
				if (count($values) === count($urls) && count(array_unique($values)) === 1)
				{
					$query->set($name . ' = ' . reset($values));
					continue;
				}

				$case = 'CASE url';
				foreach ($values as $url => $value)
				{
					$case .= ' WHEN ' . $url . ' THEN ' . $value;
				}
				$query->set($name . ' = ' . $case . ' ELSE ' . $name . ' END');
			}
			$query->where('url IN (' . implode(',', $urls) . ')');
			$db->setQuery($query)->execute();
		}
	}
}
