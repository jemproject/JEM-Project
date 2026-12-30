<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/** Registration dates are stored in UTC. A series rule follows local calendar days. */
final class JemSeriesPeriod
{
    public const FIELDS = ['registra_from', 'registra_until', 'unregistra_until'];

    private static function attributes(array $event): array
    {
        $value = $event['attribs'] ?? [];
        return is_string($value) ? (array) json_decode($value, true) : (array) $value;
    }

    public static function mode(array $event): string
    {
        return (self::attributes($event)['series_period'] ?? '') === 'relative' ? 'relative' : 'shared';
    }

    public static function editorValue(object $event): string
    {
        return !empty($event->id) && (!empty($event->recurrence_type) || !empty($event->series_id))
            ? self::mode((array) $event) : '';
    }

    /** Only the root editor can change the rule. Old and partial forms preserve the stored rule. */
    public static function prepare(array &$data, array $stored, bool $custom, bool $child): void
    {
        $choice = $data['series_period'] ?? '';
        unset($data['series_period']);
        $attrs = self::attributes($data);
        unset($attrs['series_period']);
        $data['attribs'] = $attrs;
        if ($child) {
            if (isset(self::attributes($stored)['series_period'])) {
                $data['attribs']['series_period'] = self::mode($stored);
            }
            return;
        }
        if (!$custom && empty($data['recurrence_type'])) {
            return;
        }

        $existing = !empty($stored['recurrence_type']) || !empty($stored['series_id']);
        if ($choice === '') {
            if ($existing) {
                $choice = self::mode($stored);
            } else {
                $series = !empty($data['seriesbooking']);
                $mixed = $series && !empty($data['singlebooking']);
                if ($mixed && ((int) ($data['registra'] ?? 0) === 2 || (int) ($data['unregistra'] ?? 0) === 2)) {
                    throw new InvalidArgumentException(Text::_('COM_JEM_SERIES_PERIOD_REQUIRED'));
                }
                $choice = $series ? 'shared' : 'relative';
            }
        }
        if (!in_array($choice, ['shared', 'relative'], true)) {
            throw new InvalidArgumentException(Text::_('COM_JEM_SERIES_PERIOD_REQUIRED'));
        }

        $data['attribs']['series_period'] = $choice;
    }

    /** Always calculate from the first session, including after skipped dates and DST transitions. */
    public static function periods(array $root, string $date): array
    {
        $values = array_intersect_key($root, array_flip(self::FIELDS));
        if (self::mode($root) !== 'relative' || empty($root['dates']) || $date === '' || $date === $root['dates']) {
            return $values;
        }

        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone(JemHelper::getEventTimeZoneName($root));
        // Use a count of calendar days, never a month interval or a fixed number of UTC seconds.
        $days = (new DateTimeImmutable($root['dates'], $utc))->diff(new DateTimeImmutable($date, $utc))->format('%r%a');
        foreach ($values as $field => $value) {
            if (!$value || $value === '0000-00-00 00:00:00') {
                continue;
            }

            $values[$field] = (new DateTimeImmutable($value, $utc))->setTimezone($zone)
                ->modify($days . ' days')->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        return $values;
    }

    /** Recalculate inherited values only. Keep dates manually customised on a session. */
    public static function inherit(array &$target, array $root, array $previous = [], array $stored = []): void
    {
        $mode = self::mode($root);
        $attributes = self::attributes($target);
        $attributes['series_period'] = $mode;
        $target['attribs'] = $attributes;
        $old = $previous && $stored ? self::periods($previous, (string) $stored['dates']) : [];
        $new = self::periods($root, (string) $target['dates']);
        foreach ($new as $field => $value) {
            if ($stored && self::mode($previous) === $mode && array_key_exists($field, $old)
                && ($stored[$field] ?? null) !== $old[$field]) {
                $value = $stored[$field] ?? null;
            }
            $target[$field] = $value;
        }
    }

    /** Ignore only the individual opening/closing times when the whole series is open. */
    public static function acceptsSeries(object $event, object $anchor, int $now): bool
    {
        if ((int) ($anchor->registra ?? 0) === 1) {
            return JemHelper::isEventRegistrationOpen($event, $now);
        }
        if (!JemHelper::isEventRegistrationOpen($anchor, $now) || empty($event->seriesbooking)
            || !in_array((int) ($event->registra ?? 0), [1, 2], true)) {
            return false;
        }
        $session = clone $event;
        $session->registra = 1;
        return JemHelper::isEventRegistrationOpen($session, $now);
    }

    /** A whole-series request has one window, even when submitted from a later date. */
    public static function anchor($db, object $event): ?object
    {
        if (empty($event->seriesbooking) || self::mode((array) $event) !== 'relative'
            || ((int) ($event->registra ?? 0) !== 2 && (int) ($event->unregistra ?? 0) !== 2)
            || (empty($event->recurrence_type) && empty($event->series_id))) {
            return null;
        }

        $id = (int) ($event->recurrence_first_id ?? 0);
        if (!empty($event->series_id)) {
            $series = (int) $event->series_id;
            $condition = 'series_id = ' . $series . ' AND id = (SELECT root_event_id FROM #__jem_event_series WHERE id = ' . $series . ')';
        } elseif ($id > 0) {
            $condition = 'id = ' . $id . ' AND recurrence_first_id = 0';
        } else {
            return $event;
        }

        $root = $db->setQuery('SELECT id, dates, times, start_utc, timezone_mode, timezone, locid, registra,'
            . ' registra_from, registra_until, unregistra, unregistra_until, seriesbooking, attribs'
            . ' FROM #__jem_events WHERE ' . $condition)->loadObject();
        if (!$root || empty($root->seriesbooking) || self::mode((array) $root) !== 'relative') {
            // A missing root cannot turn a closed series into an individual booking.
            return (object) ['registra' => 0, 'unregistra' => 0];
        }
        return $root;
    }
}
