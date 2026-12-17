ALTER TABLE `#__flexicontent_fields_item_relations`
  ADD COLUMN `fc_filter_value` VARCHAR(64)
    GENERATED ALWAYS AS (CASE WHEN OCTET_LENGTH(`value`) <= 64 THEN `value` ELSE NULL END)
    VIRTUAL INVISIBLE COMMENT 'fc_filter_value_v1';
ALTER TABLE `#__flexicontent_fields_item_relations`
  ADD INDEX `fc_filter_lookup` (`field_id`, `fc_filter_value`, `item_id`);
