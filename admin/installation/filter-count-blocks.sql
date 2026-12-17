CREATE TABLE `#__flexicontent_filter_blocks` (
  field_id INT NOT NULL,
  block_id INT NOT NULL,
  payload VARBINARY(850) NOT NULL,
  PRIMARY KEY (field_id, block_id)
) ENGINE=InnoDB COMMENT='fc_filter_blocks_v1';

CREATE TRIGGER `#__fc_blocks_ai` AFTER INSERT ON `#__flexicontent_fields_item_relations`
FOR EACH ROW DELETE FROM `#__flexicontent_filter_blocks`
WHERE field_id = NEW.field_id AND block_id = (NEW.item_id - 1) DIV 1000;

CREATE TRIGGER `#__fc_blocks_ad` AFTER DELETE ON `#__flexicontent_fields_item_relations`
FOR EACH ROW DELETE FROM `#__flexicontent_filter_blocks`
WHERE field_id = OLD.field_id AND block_id = (OLD.item_id - 1) DIV 1000;

CREATE TRIGGER `#__fc_blocks_au` AFTER UPDATE ON `#__flexicontent_fields_item_relations`
FOR EACH ROW DELETE FROM `#__flexicontent_filter_blocks`
WHERE (field_id = OLD.field_id AND block_id = (OLD.item_id - 1) DIV 1000)
   OR (field_id = NEW.field_id AND block_id = (NEW.item_id - 1) DIV 1000);
