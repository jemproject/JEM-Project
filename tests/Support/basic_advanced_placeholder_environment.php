<?php

declare(strict_types=1);

/** Unrelated flag configuration for the actual Basic module template. */
final class JemHelper
{
    /** @return string No linked article exists in these placeholder fixtures. */
    public static function getMoreInformationDisplay($params): string
    {
        return '';
    }

    /** @return object Flag path used by the template setup. */
    public static function config(): object
    {
        return (object) ['flagicons_path' => 'media/flags-png'];
    }
}

/** Excludes status-badge formatting from the tooltip and navigation regression. */
final class JemOutput
{
    public static function formattime(string $time, string $format = '', bool $suffix = true): string
    {
        return $format === '' ? $time : (new \DateTimeImmutable($time))->format($format);
    }

    public static function formatdate(string $date, string $format = ''): string
    {
        return $format === '' ? $date : (new \DateTimeImmutable($date))->format($format);
    }

    /** @param object $item Event. @return string No extra decoration. */
    public static function moduleEventStatusBadge(object $item): string
    {
        return '';
    }
}
