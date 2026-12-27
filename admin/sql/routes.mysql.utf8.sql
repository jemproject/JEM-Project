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
