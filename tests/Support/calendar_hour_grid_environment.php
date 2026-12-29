<?php

declare(strict_types=1);

namespace Joomla\CMS {
    final class Factory
    {
        public static object $application;

        public static function getApplication(): object
        {
            return self::$application;
        }
    }
}

namespace Joomla\CMS\Language {
    if (!class_exists(Text::class, false)) {
        final class Text
        {
            public static function _(string $key): string
            {
                return $key;
            }
        }
    }
}

namespace Joomla\CMS\Router {
    final class Route
    {
        public static function _(string $url, bool $xhtml = true): string
        {
            return $xhtml ? str_replace('&', '&amp;', $url) : $url;
        }
    }
}

namespace Joomla\CMS\Uri {
    final class Uri
    {
        private array $query = [
            'option' => 'com_jem', 'view' => 'weekcal', 'weekID' => '45',
            'modjemcal_month' => 11, 'modjemcal_year' => 2026, 'modjemcal_id' => 17,
        ];

        public static function getInstance(): self
        {
            return new self();
        }

        public function getQuery(bool $asArray = false): array
        {
            return $this->query;
        }

        public function setQuery(array $query): void
        {
            $this->query = $query;
        }

        public function __toString(): string
        {
            return 'index.php?' . http_build_query($this->query);
        }
    }
}

namespace {
    final class JemHelper
    {

        /** @param mixed $start Period start. @param mixed $end Period end. @return bool Use real navigation with no fixture bounds. */
        public static function isCalendarPeriodNavigable($start, $end = null): bool
        {
            require_once JEM_TEST_ROOT . '/site/helpers/calendarnavigation.php';
            return \JemCalendarNavigation::allows($start, $end);
        }

        /** @param string $href Escaped URL. @param mixed $start Start. @param mixed $end End. @param string $rel Relationship. @return string Real navigation markup. */
        public static function calendarNavigationAttributes($href, $start, $end = null, $rel = ''): string
        {
            require_once JEM_TEST_ROOT . '/site/helpers/calendarnavigation.php';
            return \JemCalendarNavigation::attributes($href, $start, $end, $rel);
        }
        public static function isValidCalendarDate(string $date): bool
        {
            return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date);
        }

        public static function getJoomlaTimeZoneName(): string
        {
            return 'Europe/Madrid';
        }

        public static function getJoomlaDate(): string
        {
            return '2026-11-05';
        }

        public static function getEventTimeZoneName(object $event): string
        {
            return 'Europe/Madrid';
        }

        public static function calendarSpecialDays(string $start, string $end): array
        {
            return ['2026-11-07' => [
                ['type' => 'Weekend', 'title' => 'Saturday and Sunday', 'color' => '#d1d5db'],
                ['type' => 'Holiday', 'title' => 'Local holiday', 'color' => '#ffcc00'],
            ]];
        }

        public static function renderCalendarSpecialDayBadges(string $date, ?array $specialDays = null): string
        {
            return implode('', array_map(static fn (array $day): string => $day['title'], $specialDays ?? []));
        }
    }

    final class JemOutput
    {
        /** @param object $event Row. @return string Neutral indicator in this unrelated rendering fixture. */
        public static function eventStatusLabel($event): string { return ''; }

        /** @param object $event Row. @return string Neutral indicator in this unrelated rendering fixture. */
        public static function moduleEventStatusBadge($event): string { return ''; }

        public static function formatdate(string $date, string $format = ''): string
        {
            return $format === '' ? $date : (new \DateTimeImmutable($date))->format($format);
        }
    }

    final class JemHelperRoute
    {
        public static function getEventRoute(string $slug): string
        {
            return '/event/' . $slug;
        }
    }
}
