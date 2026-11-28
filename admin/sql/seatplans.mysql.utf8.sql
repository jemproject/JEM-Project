CREATE TABLE IF NOT EXISTS `#__jem_seat_plans` (
    `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
    `venue_layout_id` int(11) unsigned NOT NULL,
    `revision` int(10) unsigned NOT NULL,
    `edit_version` int(10) unsigned NOT NULL DEFAULT '1',
    `published` tinyint(1) NOT NULL DEFAULT '0',
    `geometry` mediumtext NOT NULL,
    `created` datetime NOT NULL,
    `created_by` int(11) unsigned NOT NULL,
    `modified` datetime NOT NULL,
    `modified_by` int(11) unsigned NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_seat_plan_revision` (`venue_layout_id`, `revision`),
    KEY `idx_seat_plan_state` (`venue_layout_id`, `published`, `revision`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `#__jem_event_seats` (
    `event_id` int(11) unsigned NOT NULL,
    `seat_id` bigint(20) unsigned NOT NULL,
    `register_id` int(11) unsigned NOT NULL,
    `registration_revision` int(10) unsigned NOT NULL,
    `ticket_reference` varchar(29) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    PRIMARY KEY (`event_id`, `seat_id`),
    UNIQUE KEY `idx_event_seat_ticket` (`ticket_reference`),
    KEY `idx_event_seat_owner` (`register_id`, `event_id`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `#__jem_seat_plan_seats` (
    `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    `plan_id` int(11) unsigned NOT NULL,
    `area_code` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `seat_key` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `row_label` varchar(32) NOT NULL,
    `seat_label` varchar(32) NOT NULL,
    `position_x` decimal(10,2) NOT NULL,
    `position_y` decimal(10,2) NOT NULL,
    `seat_size` decimal(5,2) NOT NULL DEFAULT '16.00',
    `seat_type` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'standard',
    `disabled` tinyint(1) NOT NULL DEFAULT '0',
    `counts_capacity` tinyint(1) NOT NULL DEFAULT '1',
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_seat_plan_key` (`plan_id`, `seat_key`),
    KEY `idx_seat_plan_area` (`plan_id`, `area_code`)
) ENGINE=InnoDB;
