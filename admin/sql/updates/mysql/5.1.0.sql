-- JEM 5.1.0: event programmes and nested venue hierarchies.
-- Preserve legacy address values; the new region level is intentionally empty.
ALTER TABLE `#__jem_venues` ADD COLUMN `region` VARCHAR(200) NOT NULL DEFAULT '' AFTER `city` /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` MODIFY `city` VARCHAR(200) NULL DEFAULT NULL;
ALTER TABLE `#__jem_venues` MODIFY `state` VARCHAR(200) NULL DEFAULT NULL;
CREATE TABLE IF NOT EXISTS `#__jem_diagnostic_reports` (
    `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    `created` datetime NOT NULL,
    `created_by` int(11) unsigned NOT NULL DEFAULT 0,
    `payload` mediumtext NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_created` (`created`)
) ENGINE=InnoDB;

-- Restore a missing type language column before later update statements use it.
ALTER TABLE `#__jem_types` ADD COLUMN `language` CHAR(7) NOT NULL DEFAULT '*' /** CAN FAIL **/;
-- Types are language-neutral; keep the column for legacy schema/CSV compatibility.
UPDATE `#__jem_types` SET `language` = '*' WHERE `language` <> '*' OR `language` IS NULL;

-- Event programmes can exceed the old 5120-character parameter limit. Existing JSON is preserved.
ALTER TABLE `#__jem_events` MODIFY `attribs` MEDIUMTEXT NULL DEFAULT NULL;
-- Keep the shipped weekend rule editable and useful for historical and future calendars.
UPDATE `#__jem_special_days` SET `start_date` = '1900-01-01', `end_date` = '2100-12-31' WHERE `alias` = 'weekend' AND `weekdays` IN ('0,6', '6,0') AND (`start_date` IS NULL OR `start_date` = '0000-00-00' OR `end_date` IS NULL OR `end_date` = '0000-00-00' OR (`start_date` = '2026-01-01' AND `end_date` = '2030-12-31'));

ALTER TABLE `#__jem_events` ADD COLUMN `parent_event_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `series_order` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `event_tree_order` INT(11) UNSIGNED NOT NULL DEFAULT '0' AFTER `parent_event_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `show_in_calendar` TINYINT(1) UNSIGNED NOT NULL DEFAULT '0' AFTER `event_tree_order` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD INDEX `idx_parent_event` (`parent_event_id`, `event_tree_order`) /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD INDEX `idx_event_calendar_tree` (`show_in_calendar`, `parent_event_id`) /** CAN FAIL **/;

ALTER TABLE `#__jem_venues` ADD COLUMN `parent_venue_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `type_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD COLUMN `venue_tree_order` INT(11) UNSIGNED NOT NULL DEFAULT '0' AFTER `parent_venue_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD INDEX `idx_parent_venue` (`parent_venue_id`, `venue_tree_order`) /** CAN FAIL **/;

-- JEM 5.1.0: stable registration identity and append-only history.
-- PHP postflight performs the idempotent reference and baseline-history
-- backfill before registration writes are enabled.

ALTER TABLE `#__jem_register` ADD COLUMN `reference` VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `comment` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `created` DATETIME NULL DEFAULT NULL AFTER `reference` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `modified` DATETIME NULL DEFAULT NULL AFTER `created` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `revision` INT(10) UNSIGNED NOT NULL DEFAULT '1' AFTER `modified` /** CAN FAIL **/;

RENAME TABLE `#__jem_registration_history` TO `#__jem_register_history` /** CAN FAIL **/;

CREATE TABLE IF NOT EXISTS `#__jem_register_history` (`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, `operation_reference` VARCHAR(28) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `registration_id` INT(11) UNSIGNED NOT NULL, `registration_reference` VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `revision` INT(10) UNSIGNED NOT NULL, `event_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `event_title` VARCHAR(255) NOT NULL DEFAULT '', `action` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `old_status` TINYINT(3) NULL DEFAULT NULL, `new_status` TINYINT(3) NULL DEFAULT NULL, `old_places` INT(11) NULL DEFAULT NULL, `new_places` INT(11) NULL DEFAULT NULL, `old_user_id` INT(11) NULL DEFAULT NULL, `new_user_id` INT(11) NULL DEFAULT NULL, `actor_user_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `source` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `reason_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL, `forced` TINYINT(1) NOT NULL DEFAULT '0', `changed_fields` TEXT NULL DEFAULT NULL, `occurred` DATETIME NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `idx_history_registration_revision` (`registration_id`,`revision`), UNIQUE KEY `idx_history_operation_registration` (`operation_reference`,`registration_id`), KEY `idx_history_reference_occurred` (`registration_reference`,`occurred`), KEY `idx_history_operation` (`operation_reference`), KEY `idx_history_event_occurred` (`event_id`,`occurred`), KEY `idx_history_actor_occurred` (`actor_user_id`,`occurred`), KEY `idx_history_action_occurred` (`action`,`occurred`), KEY `idx_history_source_occurred` (`source`,`occurred`), KEY `idx_history_status_occurred` (`new_status`,`occurred`), KEY `idx_history_occurred` (`occurred`)) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `#__jem_notifications` (`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, `notification_uuid` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `registration_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `registration_reference` VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `event_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `ticket_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL COMMENT 'Reserved for a future individual ticket/QR phase', `notification_type` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `recipient_type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'user', `recipient_user_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `recipient_name` VARCHAR(255) NOT NULL DEFAULT '', `recipient_email` VARCHAR(320) NOT NULL, `requested_language` VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `resolved_language` VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'en-GB', `language_source` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'fallback', `fallback_reason` VARCHAR(255) NOT NULL DEFAULT '', `template_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `subject` TEXT NOT NULL, `body` MEDIUMTEXT NOT NULL, `htmlbody` MEDIUMTEXT NULL DEFAULT NULL, `payload_json` MEDIUMTEXT NULL DEFAULT NULL, `attachments_json` MEDIUMTEXT NULL DEFAULT NULL COMMENT 'Reserved for a future individual ticket/PDF phase', `content_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `state` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'queued', `scheduled_at` DATETIME NULL DEFAULT NULL, `queued_at` DATETIME NULL DEFAULT NULL, `processing_started_at` DATETIME NULL DEFAULT NULL, `sent_at` DATETIME NULL DEFAULT NULL, `failed_at` DATETIME NULL DEFAULT NULL, `cancelled_at` DATETIME NULL DEFAULT NULL, `next_attempt_at` DATETIME NULL DEFAULT NULL, `attempt_count` INT(10) UNSIGNED NOT NULL DEFAULT '0', `max_attempts` INT(10) UNSIGNED NOT NULL DEFAULT '4', `idempotency_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `resend_of` BIGINT(20) UNSIGNED NULL DEFAULT NULL, `source` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `created` DATETIME NOT NULL, `modified` DATETIME NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `idx_notification_uuid` (`notification_uuid`), UNIQUE KEY `idx_notification_idempotency` (`idempotency_key`), KEY `idx_notification_registration_created` (`registration_id`,`created`), KEY `idx_notification_reference_created` (`registration_reference`,`created`), KEY `idx_notification_event_created` (`event_id`,`created`), KEY `idx_notification_recipient_created` (`recipient_user_id`,`created`), KEY `idx_notification_email_created` (`recipient_email`(191),`created`), KEY `idx_notification_state_attempt` (`state`,`next_attempt_at`), KEY `idx_notification_resend_of` (`resend_of`), KEY `idx_notification_created` (`created`)) ENGINE=InnoDB;

ALTER TABLE `#__jem_notifications` ADD COLUMN `registration_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `registration_reference` /** CAN FAIL **/;
ALTER TABLE `#__jem_notifications` ADD COLUMN `reminder_definition_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `event_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_notifications` ADD INDEX `idx_notification_reminder_schedule` (`reminder_definition_id`,`scheduled_at`) /** CAN FAIL **/;

RENAME TABLE `#__jem_notification_attempts` TO `#__jem_notifications_attempts` /** CAN FAIL **/;

CREATE TABLE IF NOT EXISTS `#__jem_notifications_attempts` (`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, `notification_id` BIGINT(20) UNSIGNED NOT NULL, `attempt_number` INT(10) UNSIGNED NOT NULL, `transport` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'mail', `source` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'automatic', `requested_by_user_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `started_at` DATETIME NOT NULL, `finished_at` DATETIME NULL DEFAULT NULL, `result` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'processing', `transport_message_id` VARCHAR(255) NOT NULL DEFAULT '', `error_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `error_message` VARCHAR(1000) NOT NULL DEFAULT '', PRIMARY KEY (`id`), UNIQUE KEY `idx_attempt_notification_number` (`notification_id`,`attempt_number`), KEY `idx_attempt_notification_started` (`notification_id`,`started_at`), KEY `idx_attempt_result_started` (`result`,`started_at`)) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `#__jem_reminders` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `event_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `source_id` INT(11) UNSIGNED NULL DEFAULT NULL, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `title` VARCHAR(255) NOT NULL DEFAULT '', `minutes` INT(10) UNSIGNED NOT NULL DEFAULT '1440', `published` TINYINT(1) NOT NULL DEFAULT '1', `default_new_event` TINYINT(1) NOT NULL DEFAULT '0', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL, `modified` DATETIME NOT NULL, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_reminder_event_code` (`event_id`,`code`), KEY `idx_reminder_event_published_ordering` (`event_id`,`published`,`ordering`), UNIQUE KEY `idx_reminder_source_event` (`source_id`,`event_id`)) ENGINE=InnoDB;

INSERT IGNORE INTO `#__jem_reminders` (`event_id`, `source_id`, `code`, `title`, `minutes`, `published`, `default_new_event`, `ordering`, `created`, `modified`, `created_by`) VALUES
(0, NULL, 'default_7_days', 'COM_JEM_REMINDER_DEFAULT_7_DAYS', 10080, 1, 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0),
(0, NULL, 'default_24_hours', 'COM_JEM_REMINDER_DEFAULT_24_HOURS', 1440, 1, 1, 2, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0),
(0, NULL, 'default_2_hours', 'COM_JEM_REMINDER_DEFAULT_2_HOURS', 120, 1, 1, 3, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0) /** CAN FAIL **/;

INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('registration_schema_ready', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('notification_retention_days', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('notification_user_resend_limit', '2');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('notification_user_resend_window_hours', '24');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('notification_user_resend_cooldown_minutes', '10');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('notification_max_attempts', '4');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('reminders_enabled', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('reminder_all_day_time', '09:00');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('notification_retry_delays_minutes', '10,30,120');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('notification_schema_ready', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('operating_profile', 'essential');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('operating_profile_configured', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES
('legal_country', ''),
('legal_review_action', 'review'),
('legal_ip_days', '0'),
('legal_comment_days', '0'),
('legal_registration_days', '0'),
('legal_attendee_days', '0'),
('legal_financial_years', '0'),
('legal_financial_basis', 'last_entry');

-- JEM 5.1.0 Point 4B: additive pricing and capacity schema only.
-- Existing events remain classic and legacy registrations receive no monetary values.

ALTER TABLE `#__jem_events` ADD COLUMN `venue_allocation_mode` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'none' AFTER `type_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `capacity_mode` VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'classic' AFTER `venue_allocation_mode` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `pricing_mode` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'classic' AFTER `type_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `pricing_country_code` CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER `pricing_mode` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `pricing_revision` INT(10) UNSIGNED NOT NULL DEFAULT '1' AFTER `pricing_country_code` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `currency` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER `pricing_revision` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `default_tax_rate_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `currency` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `prices_include_tax` TINYINT(1) NOT NULL DEFAULT '1' AFTER `default_tax_rate_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `management_fee_mode` VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'fixed_per_ticket' AFTER `prices_include_tax` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `management_fee_value` DECIMAL(15,2) NOT NULL DEFAULT '0.00' AFTER `management_fee_mode` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `management_fee_basis` VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'gross' AFTER `management_fee_value` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `management_fee_tax_rate_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `management_fee_basis` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `management_fee_refundable` TINYINT(1) NOT NULL DEFAULT '0' AFTER `management_fee_tax_rate_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `venue_profile_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `management_fee_refundable` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `venue_profile_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `venue_profile_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD COLUMN `venue_snapshot` MEDIUMTEXT NULL DEFAULT NULL AFTER `venue_profile_revision` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD INDEX `idx_venue_profile` (`venue_profile_id`,`venue_profile_revision`) /** CAN FAIL **/;

ALTER TABLE `#__jem_register` ADD COLUMN `pricing_mode` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'classic' AFTER `revision` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `currency` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER `pricing_mode` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `subtotal_net` DECIMAL(15,2) NULL DEFAULT NULL AFTER `currency` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `discount_total` DECIMAL(15,2) NULL DEFAULT NULL AFTER `subtotal_net` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `tax_total` DECIMAL(15,2) NULL DEFAULT NULL AFTER `discount_total` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `management_fee_net` DECIMAL(15,2) NULL DEFAULT NULL AFTER `tax_total` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `management_fee_tax` DECIMAL(15,2) NULL DEFAULT NULL AFTER `management_fee_net` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `management_fee_gross` DECIMAL(15,2) NULL DEFAULT NULL AFTER `management_fee_tax` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `grand_total` DECIMAL(15,2) NULL DEFAULT NULL AFTER `management_fee_gross` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `payment_state` VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `grand_total` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `price_locked_at` DATETIME NULL DEFAULT NULL AFTER `payment_state` /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `external_payment_reference` VARCHAR(255) NULL DEFAULT NULL AFTER `price_locked_at` /** CAN FAIL **/;

CREATE TABLE IF NOT EXISTS `#__jem_tax_rates` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(255) NOT NULL DEFAULT '', `tax_type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `rate` DECIMAL(7,2) NOT NULL DEFAULT '0.00', `country_code` CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `region_code` VARCHAR(100) NOT NULL DEFAULT '', `description` TEXT NULL DEFAULT NULL, `valid_from` DATE NULL DEFAULT NULL, `valid_until` DATE NULL DEFAULT NULL, `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', `checked_out` INT(11) UNSIGNED NULL DEFAULT NULL, `checked_out_time` DATETIME NULL DEFAULT NULL, `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_tax_rate_code` (`code`), KEY `idx_tax_rate_published_ordering` (`published`,`ordering`), KEY `idx_tax_rate_country` (`country_code`,`published`,`valid_from`,`valid_until`), KEY `idx_tax_rate_validity` (`valid_from`,`valid_until`)) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `#__jem_capacity_pools` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `event_id` INT(11) UNSIGNED NOT NULL, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(255) NOT NULL DEFAULT '', `description` TEXT NULL DEFAULT NULL, `capacity` INT(10) UNSIGNED NOT NULL DEFAULT '0', `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_capacity_pool_event_code` (`event_id`,`code`), KEY `idx_capacity_pool_event_published` (`event_id`,`published`,`ordering`)) ENGINE=InnoDB;

ALTER TABLE `#__jem_capacity_pools` ADD COLUMN `venue_capacity_area_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `event_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_capacity_pools` ADD COLUMN `venue_layout_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `venue_capacity_area_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_capacity_pools` ADD COLUMN `venue_layout_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `venue_layout_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_capacity_pools` ADD COLUMN `allocation_mode` VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'quantity' AFTER `venue_layout_revision` /** CAN FAIL **/;
ALTER TABLE `#__jem_capacity_pools` ADD INDEX `idx_capacity_pool_venue_area` (`venue_capacity_area_id`) /** CAN FAIL **/;

CREATE TABLE IF NOT EXISTS `#__jem_venue_capacity_profiles` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `venue_id` INT(11) UNSIGNED NOT NULL, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(255) NOT NULL DEFAULT '', `revision` INT(10) UNSIGNED NOT NULL DEFAULT '1', `capacity` INT(10) UNSIGNED NOT NULL DEFAULT '0', `is_default` TINYINT(1) NOT NULL DEFAULT '1', `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_venue_capacity_profile_code` (`venue_id`,`code`), KEY `idx_venue_capacity_profile_default` (`venue_id`,`is_default`,`published`,`ordering`)) ENGINE=InnoDB;
ALTER TABLE `#__jem_venue_capacity_profiles` ADD COLUMN `capacity` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `revision` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_capacity_profiles` ADD COLUMN `ordering` INT(11) NOT NULL DEFAULT '0' AFTER `published` /** CAN FAIL **/;
CREATE TABLE IF NOT EXISTS `#__jem_venue_spaces` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `venue_id` INT(11) UNSIGNED NOT NULL, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(255) NOT NULL DEFAULT '', `color` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#2F6F9F', `description` TEXT NULL DEFAULT NULL, `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_venue_space_code` (`venue_id`,`code`), KEY `idx_venue_space_published` (`venue_id`,`published`,`ordering`)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `#__jem_venue_layouts` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `venue_space_id` INT(11) UNSIGNED NOT NULL, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(255) NOT NULL DEFAULT '', `color` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#B78324', `revision` INT(10) UNSIGNED NOT NULL DEFAULT '1', `capacity` INT(10) UNSIGNED NOT NULL DEFAULT '0', `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_venue_layout_revision` (`venue_space_id`,`code`,`revision`), KEY `idx_venue_layout_published` (`venue_space_id`,`published`,`ordering`)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `#__jem_venue_profile_spaces` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `venue_profile_id` INT(11) UNSIGNED NOT NULL, `venue_space_id` INT(11) UNSIGNED NOT NULL, `venue_layout_id` INT(11) UNSIGNED NOT NULL, `ordering` INT(11) NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_venue_profile_space` (`venue_profile_id`,`venue_space_id`), KEY `idx_venue_profile_layout` (`venue_layout_id`)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `#__jem_event_space_layouts` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `event_id` INT(11) UNSIGNED NOT NULL, `venue_profile_id` INT(11) UNSIGNED NOT NULL, `venue_profile_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0', `venue_profile_space_id` INT(11) UNSIGNED NULL DEFAULT NULL, `venue_space_id` INT(11) UNSIGNED NOT NULL, `venue_layout_id` INT(11) UNSIGNED NOT NULL, `venue_layout_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_event_space_layout_assignment` (`event_id`,`venue_space_id`), KEY `idx_event_space_layout_profile_space` (`venue_profile_space_id`), KEY `idx_event_space_layout_profile` (`venue_profile_id`,`venue_profile_revision`), KEY `idx_event_space_layout_layout` (`venue_layout_id`,`venue_layout_revision`)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `#__jem_space_conflict_overrides` (`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, `event_id` INT(11) UNSIGNED NOT NULL, `conflicting_event_id` INT(11) UNSIGNED NOT NULL, `venue_space_id` INT(11) UNSIGNED NOT NULL, `requested_start_utc` DATETIME NOT NULL, `requested_end_utc` DATETIME NOT NULL, `conflicting_start_utc` DATETIME NOT NULL, `conflicting_end_utc` DATETIME NOT NULL, `reason` VARCHAR(1000) NOT NULL DEFAULT '', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), KEY `idx_space_conflict_event` (`event_id`,`created`), KEY `idx_space_conflict_other_event` (`conflicting_event_id`), KEY `idx_space_conflict_space` (`venue_space_id`,`requested_start_utc`,`requested_end_utc`)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `#__jem_venue_capacity_areas` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `venue_layout_id` INT(11) UNSIGNED NOT NULL, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(255) NOT NULL DEFAULT '', `color` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#8A6D3B', `description` TEXT NULL DEFAULT NULL, `capacity` INT(10) UNSIGNED NOT NULL DEFAULT '0', `allocation_mode` VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'quantity', `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_venue_capacity_area_code` (`venue_layout_id`,`code`), KEY `idx_venue_capacity_area_published` (`venue_layout_id`,`published`,`ordering`)) ENGINE=InnoDB;
ALTER TABLE `#__jem_venue_spaces` ADD COLUMN `color` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#2F6F9F' AFTER `name` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_layouts` ADD COLUMN `color` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#B78324' AFTER `name` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_capacity_areas` ADD COLUMN `color` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#8A6D3B' AFTER `name` /** CAN FAIL **/;

UPDATE `#__jem_venue_capacity_profiles` AS `p` INNER JOIN `#__jem_venues` AS `v` ON `v`.`id` = `p`.`venue_id` SET `p`.`capacity` = `v`.`capacity` WHERE `p`.`capacity` = 0;
INSERT INTO `#__jem_config` (`keyname`,`value`) VALUES ('venue_profile_capacity_migrated','1') ON DUPLICATE KEY UPDATE `value` = '1';
UPDATE `#__jem_venue_capacity_profiles` SET `name` = 'Main' WHERE `code` = 'default' AND `name` = 'Default configuration';
INSERT INTO `#__jem_config` (`keyname`,`value`) VALUES ('venue_profile_main_label_migrated','1') ON DUPLICATE KEY UPDATE `value` = '1';
DELETE FROM `#__jem_venue_capacity_profiles` WHERE `code` = 'default' AND NOT EXISTS (SELECT 1 FROM `#__jem_venue_profile_spaces` WHERE `venue_profile_id` = `#__jem_venue_capacity_profiles`.`id`) AND NOT EXISTS (SELECT 1 FROM `#__jem_events` WHERE `venue_profile_id` = `#__jem_venue_capacity_profiles`.`id`) AND NOT EXISTS (SELECT 1 FROM `#__jem_event_space_layouts` WHERE `venue_profile_id` = `#__jem_venue_capacity_profiles`.`id`);

CREATE TABLE IF NOT EXISTS `#__jem_event_prices` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `event_id` INT(11) UNSIGNED NOT NULL, `capacity_pool_id` INT(11) UNSIGNED NULL DEFAULT NULL, `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(255) NOT NULL DEFAULT '', `description` TEXT NULL DEFAULT NULL, `amount` DECIMAL(15,2) NOT NULL DEFAULT '0.00', `tax_rate_id` INT(11) UNSIGNED NULL DEFAULT NULL, `quota` INT(10) UNSIGNED NULL DEFAULT NULL, `min_quantity` INT(10) UNSIGNED NOT NULL DEFAULT '1', `max_quantity` INT(10) UNSIGNED NULL DEFAULT NULL, `available_from` DATETIME NULL DEFAULT NULL, `available_until` DATETIME NULL DEFAULT NULL, `min_age` TINYINT(3) UNSIGNED NULL DEFAULT NULL, `max_age` TINYINT(3) UNSIGNED NULL DEFAULT NULL, `access_level_id` INT(10) UNSIGNED NULL DEFAULT '1', `user_group_id` INT(10) UNSIGNED NULL DEFAULT NULL, `verification_mode` VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'none', `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_event_price_event_code` (`event_id`,`code`), KEY `idx_event_price_event_published` (`event_id`,`published`,`ordering`), KEY `idx_event_price_pool` (`capacity_pool_id`), KEY `idx_event_price_tax` (`tax_rate_id`), KEY `idx_event_price_availability` (`available_from`,`available_until`)) ENGINE=InnoDB;
ALTER TABLE `#__jem_event_prices` MODIFY `min_quantity` INT(10) UNSIGNED NOT NULL DEFAULT '1' /** CAN FAIL **/;
ALTER TABLE `#__jem_event_prices` MODIFY `access_level_id` INT(10) UNSIGNED NULL DEFAULT '1' /** CAN FAIL **/;

CREATE TABLE IF NOT EXISTS `#__jem_register_items` (`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, `register_id` INT(11) UNSIGNED NOT NULL, `registration_revision` INT(10) UNSIGNED NOT NULL, `line_number` INT(10) UNSIGNED NOT NULL, `line_kind` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `event_price_id` INT(11) UNSIGNED NULL DEFAULT NULL, `capacity_pool_id` INT(11) UNSIGNED NULL DEFAULT NULL, `item_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `item_name` VARCHAR(255) NOT NULL DEFAULT '', `item_description` TEXT NULL DEFAULT NULL, `quantity` INT(10) UNSIGNED NOT NULL DEFAULT '1', `currency` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `price_includes_tax` TINYINT(1) NOT NULL DEFAULT '1', `unit_net` DECIMAL(15,2) NOT NULL DEFAULT '0.00', `unit_tax` DECIMAL(15,2) NOT NULL DEFAULT '0.00', `unit_gross` DECIMAL(15,2) NOT NULL DEFAULT '0.00', `line_net` DECIMAL(15,2) NOT NULL DEFAULT '0.00', `line_tax` DECIMAL(15,2) NOT NULL DEFAULT '0.00', `line_gross` DECIMAL(15,2) NOT NULL DEFAULT '0.00', `tax_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `tax_name` VARCHAR(255) NOT NULL DEFAULT '', `tax_type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `tax_rate` DECIMAL(7,2) NOT NULL DEFAULT '0.00', `calculation_mode` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `calculation_value` DECIMAL(15,2) NULL DEFAULT NULL, `calculation_basis` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `condition_snapshot` MEDIUMTEXT NULL DEFAULT NULL, `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`), UNIQUE KEY `idx_register_item_revision_line` (`register_id`,`registration_revision`,`line_number`), KEY `idx_register_item_price` (`event_price_id`), KEY `idx_register_item_pool` (`capacity_pool_id`), KEY `idx_register_item_kind` (`line_kind`)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `#__jem_register_capacity_allocations` (`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, `register_id` INT(11) UNSIGNED NOT NULL, `registration_revision` INT(10) UNSIGNED NOT NULL, `event_id` INT(11) UNSIGNED NOT NULL, `venue_capacity_area_id` INT(11) UNSIGNED NULL DEFAULT NULL, `venue_layout_id` INT(11) UNSIGNED NOT NULL, `venue_layout_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0', `area_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `area_name` VARCHAR(255) NOT NULL DEFAULT '', `space_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', `space_name` VARCHAR(255) NOT NULL DEFAULT '', `quantity` INT(10) UNSIGNED NOT NULL DEFAULT '0', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`), UNIQUE KEY `idx_register_capacity_revision_area` (`register_id`,`registration_revision`,`venue_layout_id`,`area_code`), KEY `idx_register_capacity_event_area` (`event_id`,`venue_capacity_area_id`), KEY `idx_register_capacity_event_layout` (`event_id`,`venue_layout_id`)) ENGINE=InnoDB;

INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('pricing_schema_ready', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('backend_events_order', 'a.dates');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('backend_events_direction', 'ASC');
INSERT INTO `#__jem_config` (`keyname`, `value`) VALUES ('defaultCurrency', 'EUR')
ON DUPLICATE KEY UPDATE `value` = IF(UPPER(TRIM(`value`)) REGEXP '^[A-Z]{3}$', UPPER(TRIM(`value`)), 'EUR');

ALTER TABLE `#__jem_countries` ADD COLUMN `currency` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER `name` /** CAN FAIL **/;

ALTER TABLE `#__jem_events` ADD COLUMN `image_path` VARCHAR(255) NOT NULL DEFAULT '' AFTER `fullimage` /** CAN FAIL **/;
ALTER TABLE `#__jem_categories` ADD COLUMN `event_image_default_storage` VARCHAR(20) NOT NULL DEFAULT 'shared_root' AFTER `image_as_default` /** CAN FAIL **/;
ALTER TABLE `#__jem_categories` ADD COLUMN `image_path` VARCHAR(255) NOT NULL DEFAULT '' AFTER `image` /** CAN FAIL **/;
ALTER TABLE `#__jem_categories` ADD COLUMN `custom_fields` MEDIUMTEXT NULL DEFAULT NULL AFTER `event_image_default_storage` /** CAN FAIL **/;
ALTER TABLE `#__jem_categories` ADD COLUMN `asset_id` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `id` /** CAN FAIL **/;
ALTER TABLE `#__jem_categories` ADD KEY `idx_asset_id` (`asset_id`) /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD COLUMN `asset_id` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `id` /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD KEY `idx_asset_id` (`asset_id`) /** CAN FAIL **/;

-- JEM 5.1.0: configurable JEM age classifications. Existing records remain
-- unrestricted (NULL) until an administrator explicitly assigns a level.
CREATE TABLE IF NOT EXISTS `#__jem_age_levels` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `title` VARCHAR(100) NOT NULL DEFAULT '', `min_age` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0', `max_age` TINYINT(3) UNSIGNED NOT NULL DEFAULT '99', `badge_label` VARCHAR(32) NOT NULL DEFAULT '', `badge_background` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#1F2937', `badge_text` CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '#FFFFFF', `published` TINYINT(1) NOT NULL DEFAULT '1', `ordering` INT(11) NOT NULL DEFAULT '0', PRIMARY KEY (`id`), UNIQUE KEY `idx_age_level_range` (`min_age`,`max_age`), KEY `idx_age_level_state_order` (`published`,`ordering`)) ENGINE=InnoDB;
ALTER TABLE `#__jem_age_levels` ADD COLUMN `max_age` TINYINT(3) UNSIGNED NOT NULL DEFAULT '99' AFTER `min_age` /** CAN FAIL **/;
ALTER TABLE `#__jem_age_levels` MODIFY `max_age` TINYINT(3) UNSIGNED NOT NULL DEFAULT '99' /** CAN FAIL **/;
ALTER TABLE `#__jem_age_levels` ADD COLUMN `badge_label` VARCHAR(32) NOT NULL DEFAULT '' AFTER `max_age` /** CAN FAIL **/;
ALTER TABLE `#__jem_age_levels` DROP INDEX `idx_age_level_min_age` /** CAN FAIL **/;
UPDATE IGNORE `#__jem_age_levels` SET `max_age` = 99 WHERE `max_age` > 99;
ALTER TABLE `#__jem_age_levels` ADD UNIQUE KEY `idx_age_level_range` (`min_age`,`max_age`) /** CAN FAIL **/;
INSERT IGNORE INTO `#__jem_age_levels` (`id`,`title`,`min_age`,`max_age`,`badge_label`,`badge_background`,`badge_text`,`published`,`ordering`) VALUES (1,'All ages',0,99,'0+','#247A3D','#FFFFFF',1,1),(2,'Ages 6 and over',6,99,'6+','#2F6F9F','#FFFFFF',1,2),(3,'Ages 12 and over',12,99,'12+','#B78324','#FFFFFF',1,3),(4,'Ages 16 and over',16,99,'16+','#B55B00','#FFFFFF',1,4),(5,'Adults only',18,99,'18+','#B3261E','#FFFFFF',1,5),(6,'Seniors',65,99,'65+','#6F42C1','#FFFFFF',1,6);
ALTER TABLE `#__jem_events` ADD COLUMN `age_level_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `type_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_events` ADD KEY `idx_age_level` (`age_level_id`) /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD COLUMN `age_level_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `type_id` /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD KEY `idx_age_level` (`age_level_id`) /** CAN FAIL **/;

-- JEM 5.1.0: stable ID-based venue media paths. Empty image_path keeps the
-- legacy flat images/jem/venues directory; no existing files are moved here.
ALTER TABLE `#__jem_venues` ADD COLUMN `image_path` VARCHAR(255) NOT NULL DEFAULT '' AFTER `locimage` /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD COLUMN `locimage_alt` VARCHAR(255) NOT NULL DEFAULT '' AFTER `image_path` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_capacity_profiles` ADD COLUMN `image` VARCHAR(100) NOT NULL DEFAULT '' AFTER `name` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_capacity_profiles` ADD COLUMN `image_alt` VARCHAR(255) NOT NULL DEFAULT '' AFTER `image` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_spaces` ADD COLUMN `image` VARCHAR(100) NOT NULL DEFAULT '' AFTER `name` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_spaces` ADD COLUMN `image_alt` VARCHAR(255) NOT NULL DEFAULT '' AFTER `image` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_layouts` ADD COLUMN `image` VARCHAR(100) NOT NULL DEFAULT '' AFTER `name` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_layouts` ADD COLUMN `image_alt` VARCHAR(255) NOT NULL DEFAULT '' AFTER `image` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_capacity_areas` ADD COLUMN `image` VARCHAR(100) NOT NULL DEFAULT '' AFTER `name` /** CAN FAIL **/;
ALTER TABLE `#__jem_venue_capacity_areas` ADD COLUMN `image_alt` VARCHAR(255) NOT NULL DEFAULT '' AFTER `image` /** CAN FAIL **/;

-- JEM 5.1.0: configurable upload and aspect-ratio profiles. Existing images
-- remain untouched until an administrator runs the manual Housekeeping action.
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_min_dimension', '64');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_filename_policy', 'unique');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_paste_format', 'original');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_max_dimension', '2560');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('sizelimit', '400');
UPDATE `#__jem_config` SET `value` = '400' WHERE `keyname` = 'sizelimit' AND `value` = '200';
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_intro_mode', 'none');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_intro_required', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_intro_default_dimension', '1200');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_intro_dimension_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_intro_ratio', '16_9');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_intro_ratio_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_intro_custom_ratio', '16:9');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_full_mode', 'none');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_full_required', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_full_default_dimension', '1920');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_full_dimension_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_full_ratio', '16_9');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_full_ratio_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_event_full_custom_ratio', '16:9');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_venue_mode', 'none');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_venue_required', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_venue_default_dimension', '1280');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_venue_dimension_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_venue_ratio', '4_3');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_venue_ratio_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_venue_custom_ratio', '4:3');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_category_mode', 'none');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_category_required', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_category_default_dimension', '800');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_category_dimension_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_category_ratio', '1_1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_category_ratio_mandatory', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('image_category_custom_ratio', '1:1');

-- JEM 5.1.0: shared event status indicators for event modules.
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_ribbons', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_ribbon_position', 'diagonal_ascending');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_ribbon_scale', '100');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_ribbon_side_margin', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_last_places_mode', 'places');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_last_places_threshold', '10');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_new_days', '7');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_cancelled', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_postponed', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_rescheduled', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_moved_online', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_preorder', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_soldout', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_waitinglist', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_last_places', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_new', '1');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_active_open', '0');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_cancelled_bg', '#b3261ee6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_cancelled_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_postponed_bg', '#b55b00e6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_postponed_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_rescheduled_bg', '#2456a5e6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_rescheduled_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_moved_online_bg', '#247a3de6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_moved_online_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_preorder_bg', '#b55b00e6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_preorder_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_soldout_bg', '#b3261ee6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_soldout_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_waitinglist_bg', '#b55b00e6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_waitinglist_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_last_places_bg', '#b55b00e6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_last_places_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_new_bg', '#2456a5e6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_new_text', '#ffffff');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_open_bg', '#247a3de6');
INSERT IGNORE INTO `#__jem_config` (`keyname`, `value`) VALUES ('module_status_color_open_text', '#ffffff');

-- Optional per-image accessibility text and credits.
ALTER TABLE `#__jem_events` ADD COLUMN `image_metadata` TEXT NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_categories` ADD COLUMN `image_metadata` TEXT NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_venues` ADD COLUMN `image_metadata` TEXT NULL DEFAULT NULL /** CAN FAIL **/;

CREATE TABLE IF NOT EXISTS `#__jem_ticket_operations` (
    `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    `operation_reference` varchar(28) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `registration_id` int(11) unsigned NOT NULL,
    `registration_reference` varchar(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `registration_revision` int(10) unsigned NOT NULL,
    `event_id` int(11) unsigned NOT NULL,
    `event_title` varchar(255) NOT NULL DEFAULT '',
    `action` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `quantity` int(10) unsigned NOT NULL DEFAULT '0',
    `allocations` text NOT NULL,
    `seat_ids` text NULL DEFAULT NULL,
    `amount` decimal(15,2) NULL DEFAULT NULL,
    `currency` char(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    `method` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    `external_reference` varchar(255) NOT NULL DEFAULT '',
    `actor_user_id` int(11) unsigned NOT NULL,
    `occurred` datetime NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_ticket_operation` (`operation_reference`),
    KEY `idx_ticket_registration` (`registration_reference`, `id`),
    KEY `idx_ticket_event` (`event_id`, `action`)
) ENGINE=InnoDB;

-- Invitation holders, capabilities and organiser-pool provenance (no new tables).
ALTER TABLE `#__jem_register` MODIFY `uid` INT(11) NULL DEFAULT NULL;
ALTER TABLE `#__jem_register` ADD COLUMN `guest_email` VARCHAR(254) NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `guest_name` VARCHAR(255) NOT NULL DEFAULT '' /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_key` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_scope` VARCHAR(8) NOT NULL DEFAULT 'single' /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_root` INT UNSIGNED NOT NULL DEFAULT 0 /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_kind` VARCHAR(8) NOT NULL DEFAULT '' /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_quantity` INT UNSIGNED NOT NULL DEFAULT 0 /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_free` TINYINT NOT NULL DEFAULT 0 /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_message` TEXT NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_expires` DATETIME NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_revoked` TINYINT NOT NULL DEFAULT 0 /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_actor` INT UNSIGNED NOT NULL DEFAULT 0 /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `invitation_terms` MEDIUMTEXT NULL DEFAULT NULL /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `reserved_assigned` INT UNSIGNED NOT NULL DEFAULT 0 /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD COLUMN `reserved_confirmed` INT UNSIGNED NOT NULL DEFAULT 0 /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD UNIQUE KEY `idx_register_guest` (`event`,`guest_email`) /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD KEY `idx_invitation_key` (`invitation_key`) /** CAN FAIL **/;
ALTER TABLE `#__jem_register` ADD KEY `idx_invitation_token` (`invitation_token_hash`) /** CAN FAIL **/;
ALTER TABLE `#__jem_register_history` ADD COLUMN `invitation_snapshot` TEXT NULL DEFAULT NULL /** CAN FAIL **/;

-- Reviewed administrative reservation relocations (also checked for earlier 5.1 betas).
ALTER TABLE `#__jem_register_history` ADD COLUMN `change_snapshot` MEDIUMTEXT NULL DEFAULT NULL /** CAN FAIL **/;

-- Preflight initializes existing children once; repeat installations preserve individual choices.
ALTER TABLE `#__jem_events` ADD COLUMN `inherit` TINYINT(1) UNSIGNED NOT NULL DEFAULT '0' AFTER `series_order` /** CAN FAIL **/;

CREATE TABLE IF NOT EXISTS `#__jem_event_routes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` INT UNSIGNED NOT NULL,
  `created_by` INT UNSIGNED NOT NULL,
  `title` VARCHAR(120) NOT NULL,
  `settings` TEXT NOT NULL,
  `geometry` MEDIUMTEXT NOT NULL,
  `original` MEDIUMTEXT NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_event_routes_event` (`event_id`, `id`),
  KEY `idx_event_routes_library` (`event_id`, `created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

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

-- Numbered-seat admission and complete locators; operation references remain unchanged.
ALTER TABLE `#__jem_ticket_operations` ADD COLUMN `seat_ids` TEXT NULL DEFAULT NULL AFTER `allocations` /** CAN FAIL **/;
-- Postflight fills legacy NULL references before enforcing NOT NULL. Leave nullability
-- unspecified here so Joomla does not expect the temporary nullable migration state.
ALTER TABLE `#__jem_register` MODIFY `reference` VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin;
ALTER TABLE `#__jem_register_history` MODIFY `registration_reference` VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;
ALTER TABLE `#__jem_notifications` MODIFY `registration_reference` VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '';
ALTER TABLE `#__jem_ticket_operations` MODIFY `registration_reference` VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;

CREATE TABLE IF NOT EXISTS `#__jem_ticket_sales` (
    `operation_reference` varchar(28) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `actor_user_id` int(11) unsigned NOT NULL,
    `event_id` int(11) unsigned NOT NULL,
    `user_id` int(11) unsigned DEFAULT NULL,
    `guest_name` varchar(255) NOT NULL DEFAULT '',
    `guest_email` varchar(255) DEFAULT NULL,
    `email_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    `otp_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `otp_expires` datetime DEFAULT NULL,
    `otp_attempts` tinyint(3) unsigned NOT NULL DEFAULT '0',
    `otp_sent_at` datetime DEFAULT NULL,
    `verified_at` datetime DEFAULT NULL,
    `consumed_at` datetime DEFAULT NULL,
    `review_json` mediumtext DEFAULT NULL,
    `registration_id` int(11) unsigned DEFAULT NULL,
    `created` datetime NOT NULL,
    PRIMARY KEY (`operation_reference`),
    KEY `idx_ticket_sale_actor` (`actor_user_id`,`created`),
    KEY `idx_ticket_sale_holder` (`user_id`,`otp_sent_at`),
    KEY `idx_ticket_sale_registration` (`registration_id`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `#__jem_guest_codes` (
    `operation_reference` varchar(28) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `event_id` int unsigned NOT NULL,
    `email_hash` char(64) CHARACTER SET ascii NOT NULL,
    `network_hash` char(64) CHARACTER SET ascii NOT NULL,
    `otp_hash` char(64) CHARACTER SET ascii DEFAULT NULL,
    `otp_attempts` tinyint unsigned NOT NULL DEFAULT 0,
    `otp_sent_at` datetime NOT NULL,
    `otp_expires` datetime NOT NULL,
    `verified_at` datetime DEFAULT NULL,
    `consumed_at` datetime DEFAULT NULL,
    `registration_id` int unsigned DEFAULT NULL,
    PRIMARY KEY (`operation_reference`),
    KEY `idx_guest_email_time` (`email_hash`,`otp_sent_at`),
    KEY `idx_guest_network_time` (`network_hash`,`otp_sent_at`),
    KEY `idx_guest_code_time` (`otp_sent_at`)
) ENGINE=InnoDB;
ALTER TABLE `#__jem_register` ADD COLUMN `guest_verified_at` datetime NULL DEFAULT NULL /** CAN FAIL **/;
