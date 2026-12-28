<?php
defined('_JEXEC') or die;

/** Optional indexes for the usage counts in File Manager. Never run during installation. */
final class FlexicontentImageUsageIndex
{
	public static function status($db)
	{
		$table = '#__flexicontent_fields_item_relations';
		$status = $db->setQuery('SHOW TABLE STATUS WHERE Name = ' . $db->quote($db->getPrefix() . 'flexicontent_fields_item_relations'))->loadObjectList();
		$columns = $db->setQuery('SHOW FULL COLUMNS FROM ' . $table)->loadObjectList('Field');
		if (($status[0]->Engine ?? '') !== 'InnoDB' || ($columns['value']->Collation ?? '') !== 'utf8mb4_unicode_ci')
		{
			return 'unsupported';
		}

		$keys = [];
		foreach ($db->setQuery('SHOW INDEX FROM ' . $table)->loadObjectList() as $key)
		{
			$keys[$key->Key_name][$key->Seq_in_index] = $key->Column_name;
		}

		$found = 0;
		foreach (['fc_img_originalname', 'fc_img_existingname'] as $name)
		{
			if (!isset($columns[$name]) && !isset($keys[$name])) continue;
			if (($columns[$name]->Comment ?? '') !== 'fc_image_usage_v1'
				|| stripos($columns[$name]->Extra, 'GENERATED') === false
				|| $columns[$name]->Collation !== $columns['value']->Collation
				|| ($keys[$name] ?? []) != [1 => $name, 2 => 'field_id'])
			{
				return 'conflict';
			}
			$found++;
		}

		return $found === 2 ? 'installed' : ($found ? 'conflict' : 'available');
	}

	public static function install($db)
	{
		$status = self::status($db);
		if ($status !== 'available') return $status;

		$sql = file_get_contents(dirname(__DIR__) . '/installation/image-usage-index.sql');
		if (!$sql) throw new RuntimeException('Missing image usage index SQL');
		$db->setQuery($sql)->execute();
		return self::status($db);
	}
}
