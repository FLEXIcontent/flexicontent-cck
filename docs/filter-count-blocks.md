# Optional precomputed filter counts

Use this on a test copy first. The normal extension installation does not create the table or triggers. This feature is independent of the optional filter lookup index. Each database builds its own summaries. There are no site-specific IDs or visitor records in the migration.

## How counts stay scoped

FLEXIcontent still generates its list of visible IDs using the current view. Each stored row represents one field and 1,000 consecutive positive IDs (1 through 1,000, then 1,001 through 2,000 and so on). It counts distinct items for each exact option. It makes no assumption about who may see those items. The reader only takes a complete row if every ID in the group is in the visible list. Unpublished items, date boundaries, access restrictions, language or category changes can split the list. Remaining IDs are counted directly, including any groups invalidated by edits.

Only the ordinary static checkbox, radio, select and multiple-select path with at most six short option codes can use this. An additional predicate such as another active filter keeps its existing query. The reader rejects colliding codes, incomplete or changed coverage during the read, missing triggers and ambiguous values. It falls back for fewer than 2,000 visible IDs, more than 16 separate runs, less than 75% coverage by field and ID, more than 32 remaining ranges per field or more than 8,000,000 field and ID combinations per query. Those bounds limit planning cost and memory. The regular Joomla filter cache and its expiry policy remain unchanged.

## Installation on one site

1. Back up the database and test its restoration. Use InnoDB, a UTF-8 value column and a database user allowed to create and inspect triggers. Check binary log restrictions with the database administrator. Keep the regular counts if triggers are unavailable. Avoid cascading foreign keys into the source table.
2. Install the application patch first. Check that the summary table and all three trigger names below are unused. In the SQL files under `admin/installation/`, replace `#__` with the Joomla table prefix, including the trailing underscore. Use a dedicated connection with no open transaction. Run each file in order, stopping on the first error.
3. In a maintenance window run [filter-count-blocks.sql](../admin/installation/filter-count-blocks.sql) once. It creates a separate InnoDB table and three triggers on the field relations table. Verify all three before building. The application account needs to see their definitions. The trigger definer must remain available with permission to delete summary rows.
4. Run [filter-count-blocks-refresh.sql](../admin/installation/filter-count-blocks-refresh.sql) to populate the table. This is a full rebuild from the current filter fields in a serializable transaction. It can block writes. On error roll back and close the connection. Never run this inside a web request.
5. Check counts with the filter cache empty, using a guest and a restricted account. Compare against a copy without summaries. Test edits, schedules and category changes. Verify the query trace contains reads of `#__flexicontent_filter_blocks` and measure your own write workload.

## Maintenance and removal

Inserts, updates and deletes remove affected summary rows in the transaction that changed the field. A move invalidates both the old and new locations. Missing groups are counted live. Repeat the refresh at low traffic after bulk changes or when coverage falls. There is no scheduled task and no frontend write to the summaries.

A table replacement, TRUNCATE, trigger removal or a partial restore can bypass invalidation. Before such work, take the site offline and remove the optional objects. Reinstall and refresh from the current data before serving requests. Exclude derived rows from data transfers. Never copy counts between sites or restore old summaries over newer data.

To disable this feature or before uninstalling FLEXIcontent, run [filter-count-blocks-remove.sql](../admin/installation/filter-count-blocks-remove.sql) during maintenance. Only remove the objects created here. The script drops the three triggers before the table. Clear the site's filter cache and verify the same counts with the existing query path.
