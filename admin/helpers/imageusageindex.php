<?php
defined('_JEXEC') or die;

/** Optional indexes for the usage counts in File Manager. Never run during installation. */
final class FlexicontentImageUsageIndex
{
	private const NAMES = ['fc_img_originalname', 'fc_img_existingname'];

	public static function status($db)
	{
		$table = '#__flexicontent_fields_item_relations';
		$status = $db->setQuery('SHOW TABLE STATUS WHERE Name = ' . $db->quote($db->getPrefix() . 'flexicontent_fields_item_relations'))->loadObjectList();
		$columns = $db->setQuery('SHOW FULL COLUMNS FROM ' . $table)->loadObjectList('Field');
		// An engine or collation change must not hide the removal action.
		$compatible = ($status[0]->Engine ?? '') === 'InnoDB'
			&& ($columns['value']->Collation ?? '') === 'utf8mb4_unicode_ci';

		$keys = [];
		foreach ($db->setQuery('SHOW INDEX FROM ' . $table)->loadObjectList() as $key)
		{
			// Dropping a column would also change any third-party index using it.
			if (in_array($key->Column_name, self::NAMES, true) && $key->Key_name !== $key->Column_name)
			{
				return 'conflict';
			}

			if (!in_array($key->Key_name, self::NAMES, true)) continue;

			// A 191-character utf8mb4 prefix fits COMPACT. Also recognise the original full-length indexes.
			if ((int) $key->Non_unique !== 1 || $key->Index_type !== 'BTREE'
				|| ($key->Sub_part !== null && ((int) $key->Seq_in_index !== 1 || (int) $key->Sub_part !== 191)))
			{
				return 'conflict';
			}
			$keys[$key->Key_name][$key->Seq_in_index] = $key->Column_name;
		}

		$found = 0;
		foreach (self::NAMES as $name)
		{
			if (!isset($columns[$name]) && !isset($keys[$name])) continue;
			if (($columns[$name]->Comment ?? '') !== 'fc_image_usage_v1'
				|| $columns[$name]->Type !== 'varchar(255)'
				|| stripos($columns[$name]->Extra, 'VIRTUAL GENERATED') === false
				|| $columns[$name]->Collation !== 'utf8mb4_unicode_ci'
				|| ($keys[$name] ?? []) != [1 => $name, 2 => 'field_id'])
			{
				return 'conflict';
			}
			$found++;
		}

		if ($found === 0) return $compatible ? 'available' : 'unsupported';
		if ($found !== count(self::NAMES)) return 'conflict';
		return $compatible ? 'installed' : 'incompatible';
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

	public static function remove($db)
	{
		$status = self::status($db);
		if ($status === 'conflict') return $status;
		if (!in_array($status, ['installed', 'incompatible'], true)) return 'absent';

		$db->setQuery('ALTER TABLE #__flexicontent_fields_item_relations'
			. ' DROP INDEX fc_img_originalname, DROP INDEX fc_img_existingname,'
			. ' DROP COLUMN fc_img_originalname, DROP COLUMN fc_img_existingname')->execute();

		return in_array(self::status($db), ['available', 'unsupported'], true) ? 'removed' : 'failed';
	}
}
