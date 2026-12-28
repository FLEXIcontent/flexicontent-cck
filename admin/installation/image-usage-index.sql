ALTER TABLE #__flexicontent_fields_item_relations
  ADD COLUMN fc_img_originalname VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    GENERATED ALWAYS AS (CASE
      WHEN INSTR(CAST(`value` AS BINARY), '"originalname";s:') = 0 THEN NULL
      WHEN LENGTH(SUBSTRING_INDEX(`value`, '"originalname";s:', 2)) < LENGTH(`value`) THEN ''
      WHEN CHAR_LENGTH(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(`value`, '"originalname";s:', -1), '";', 1), ':"', -1)) > 255 THEN ''
      WHEN SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(`value`, '"originalname";s:', -1), '";', 1), ':"', -1) = '' THEN NULL
      ELSE SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(`value`, '"originalname";s:', -1), '";', 1), ':"', -1) END) VIRTUAL COMMENT 'fc_image_usage_v1',
  ADD INDEX fc_img_originalname (fc_img_originalname(191), field_id),
  ADD COLUMN fc_img_existingname VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    GENERATED ALWAYS AS (CASE
      WHEN INSTR(CAST(`value` AS BINARY), '"existingname";s:') = 0 THEN NULL
      WHEN LENGTH(SUBSTRING_INDEX(`value`, '"existingname";s:', 2)) < LENGTH(`value`) THEN ''
      WHEN CHAR_LENGTH(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(`value`, '"existingname";s:', -1), '";', 1), ':"', -1)) > 255 THEN ''
      WHEN SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(`value`, '"existingname";s:', -1), '";', 1), ':"', -1) = '' THEN NULL
      ELSE SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(`value`, '"existingname";s:', -1), '";', 1), ':"', -1) END) VIRTUAL COMMENT 'fc_image_usage_v1',
  ADD INDEX fc_img_existingname (fc_img_existingname(191), field_id);
