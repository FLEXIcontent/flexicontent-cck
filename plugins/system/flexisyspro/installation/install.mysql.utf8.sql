
CREATE TABLE IF NOT EXISTS `#__content_expired_notifications` (
	item_id INT(11) unsigned NOT NULL,
	publish_down DATETIME NOT NULL,
	notify_days INT NOT NULL,
	KEY (`publish_down`),
	PRIMARY KEY (`item_id`, `notify_days`)
) ENGINE=MyISAM CHARACTER SET `utf8` COLLATE `utf8_general_ci`;
