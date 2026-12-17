SET @fc_old_concat = @@SESSION.group_concat_max_len;
SET SESSION group_concat_max_len = 1024;
SET TRANSACTION ISOLATION LEVEL SERIALIZABLE;
START TRANSACTION;

DELETE FROM `#__flexicontent_filter_blocks`;

INSERT INTO `#__flexicontent_filter_blocks` (field_id, block_id, payload)
SELECT field_id, block_id, GROUP_CONCAT(CONCAT(code, ':', n) ORDER BY code SEPARATOR ',')
FROM (
  SELECT fi.field_id, (fi.item_id - 1) DIV 1000 AS block_id,
         CASE WHEN OCTET_LENGTH(fi.value) BETWEEN 1 AND 64 THEN HEX(fi.value) ELSE '' END AS code,
         COUNT(DISTINCT fi.item_id) AS n
  FROM `#__flexicontent_fields` AS f
  JOIN `#__flexicontent_fields_item_relations` AS fi ON fi.field_id = f.id
  WHERE f.isfilter = 1 AND f.field_type IN ('radio', 'checkbox', 'select', 'selectmultiple')
    AND fi.item_id > 0
  GROUP BY fi.field_id, block_id, code
) AS counts
GROUP BY field_id, block_id
HAVING COUNT(*) <= 6 AND MIN(LENGTH(code)) > 0;

COMMIT;
SET SESSION group_concat_max_len = @fc_old_concat;
