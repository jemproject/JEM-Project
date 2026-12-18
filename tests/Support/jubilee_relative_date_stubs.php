<?php

declare(strict_types=1);

// Controlled Joomla boundaries; the complete production helper and PHP date arithmetic run unchanged.
namespace Joomla\CMS\MVC\Model {
    final class BaseDatabaseModel
    {
        /** @param string $path Unused model path. @param string $prefix Model prefix. @return void */
        public static function addIncludePath($path, $prefix): void
        {
        }
    }
}

namespace Joomla\CMS\Date {
    class Date extends \DateTime
    {
        public static string $today = '2026-11-15';

        /** @param string $date Date or controlled current instant. @param string $timezone User/site zone. */
        public function __construct($date = 'now', $timezone = 'UTC')
        {
            parent::__construct($date === 'now' ? self::$today . ' 12:00:00' : $date, new \DateTimeZone($timezone));
        }
    }
}

namespace Joomla\CMS {
    final class Factory
    {
        public static string $siteZone = 'UTC';
        public static ?string $userZone = null;

        /** @return object Application exposing the configured site timezone. */
        public static function getApplication(): object
        {
            return new class {
                /** @param string $key Requested setting. @return string Site timezone. */
                public function get($key): string
                {
                    return Factory::$siteZone;
                }
            };
        }

        /** @return object User with an optional timezone override. */
        public static function getUser(): object
        {
            return new class {
                /** @param string $key Requested setting. @param string $default Site zone. @return string */
                public function getParam($key, $default): string
                {
                    return Factory::$userZone ?? $default;
                }
            };
        }
    }
}

namespace Joomla\CMS\Language {
    final class Text
    {
        public static array $strings = [];

        /** @param string $key Language key. @return string Real English text or untranslated key. */
        public static function _($key): string
        {
            return self::$strings[$key] ?? $key;
        }

        /** @param string $key Language key. @param mixed ...$args Substitutions. @return string */
        public static function sprintf($key, ...$args): string
        {
            return sprintf(self::_($key), ...$args);
        }
    }
}

namespace {
    if (!defined('JPATH_SITE')) {
        define('JPATH_SITE', JEM_TEST_ROOT);
    }

    final class JemOutput
    {
        /** @param mixed $date Calendar date. @param string $format Display option. @return string */
        public static function formatdate($date, $format = ''): string
        {
            return (string) $date;
        }

        /** @param string $time Event time. @param string $format Display option. @param bool $suffix Add suffix. @return string */
        public static function formattime($time, $format = '', $suffix = false): string
        {
            return $time;
        }

        /** @param string $date Empty calendar date. @param string $time Empty time. @return string */
        public static function formatDateTime($date, $time): string
        {
            return 'Open date';
        }
    }
}
