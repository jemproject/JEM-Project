<?php

// Lightweight context for isolated import and publication tests without a live Joomla site.
if (!defined('JPATH_SITE')) {
    require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
    stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
    define('JPATH_SITE', 'jemrecurrence://site');
}

final class JemHelper
{
    public static function globalattribs(): \Joomla\Registry\Registry
    {
        static $settings;
        return $settings ??= new \Joomla\Registry\Registry();
    }

    public static function calendarBlockedSpecialDays($start, $end): array
    {
        return [];
    }
}
