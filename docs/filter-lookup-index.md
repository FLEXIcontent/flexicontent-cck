# Optional index for FLEXIcontent filter counts

This is an opt-in database change for sites where computing option counts is slow. Extension upgrades do not run it. Each Joomla installation needs its own index. MySQL or MariaDB keeps the key updated when rows change. There is no separate service or scheduled rebuild.

## Check the site

- Test a copy with the same server and database settings. The migration requires an engine supporting an indexed, invisible virtual column and permission to alter the field relations table. The target versions for testing are MySQL 8.0.30 and MariaDB 10.11.19 with InnoDB. Leave other engines and older releases on the existing count method until tested.
- Use an eligible radio, checkbox, select or multiple select field with matching counts enabled and up to six fixed codes containing ASCII letters, digits, underscores or hyphens. Each code can be 1 to 64 characters long. The optimized query handles unrestricted counts and compact visible ID lists. Dynamic SQL, additional selection conditions and fragmented lists retain the existing queries.
- Inspect the definition of `#__flexicontent_fields_item_relations`. Its table default and `value` column should have the same character set and collation. Check that `fc_filter_value` and `fc_filter_lookup` are unused. Stop if a different extension or a prior attempt has created either name. A partial installation does not enable the lookup.
- Check disk space for the new key and temporary build files. The key covers every row in the field relations table. It adds storage and write overhead. On a small or effectively cached site that cost may outweigh the page savings.

## Install and check

Back up the site and database. Schedule the table alteration when traffic is low because large builds can block writes. Run the two statements in [filter-lookup-index.sql](../admin/installation/filter-lookup-index.sql) once on the intended site, in order. Replace `#__` with that site's actual database prefix when using a SQL client.

Check the column and key with `SHOW FULL COLUMNS` and `SHOW INDEX`. The generated column must be invisible, with comment `fc_filter_value_v1`, matching collation, and a full index in field, value, item order. Confirm the before and after counts on cache misses, including restricted content, repeated values, zero codes and edited items. Use the server's query plan to check which index it chooses. Recheck after moving a site or restoring a backup. A database export tool must preserve invisible generated columns and keys.

## Roll back

Run only the statements for objects created by this migration. Substitute the same site prefix. If the key failed to build, only the column needs removal.

```sql
ALTER TABLE `#__flexicontent_fields_item_relations` DROP INDEX `fc_filter_lookup`;
ALTER TABLE `#__flexicontent_fields_item_relations` DROP COLUMN `fc_filter_value`;
```

The previous count path resumes on new requests. No option data is stored exclusively in the index.
