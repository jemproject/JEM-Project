<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;

require_once __DIR__ . '/recurrenceexclusions.class.php';
require_once __DIR__ . '/specialdaypublication.class.php';

/** Count mode is opt-in. A legacy recurrence_limit by itself never changes a series. */
final class JemRecurrenceCount
{
    // Bound the search even if every matching weekday is permanently excluded.
    public const MAX_CANDIDATES = 10000;

    public static function target(array $event): int
    {
        $type = (int) ($event['recurrence_type'] ?? 0);
        if ($type < 1 || $type > 6 || (new Registry($event['attribs'] ?? []))->get('recurrence_end_mode') !== 'count') {
            return 0;
        }

        return max(1, (int) ($event['recurrence_limit'] ?? 0));
    }

    public static function bindEditor(object $item): void
    {
        $total = self::target((array) $item);
        $item->recurrence_end_mode = $total ? 'count' : 'date';
        $item->recurrence_occurrences = $total ?: null;
    }

    public static function restoreOmittedMode(array &$data, array $stored): void
    {
        if (!array_key_exists('recurrence_end_mode', $data) && ($target = self::target($stored))) {
            $data['recurrence_end_mode'] = 'count';
            $data['recurrence_occurrences'] = $target;
        }
        if (($data['recurrence_end_mode'] ?? '') === 'count') {
            $data['recurrence_limit_date'] = null;
        }
    }

    /** Preserve omitted fields on partial updates. Never trust a submitted progress marker. */
    public static function prepare(array &$data, array $stored): void
    {
        $previous = self::target($stored);
        $mode = $data['recurrence_end_mode'] ?? ($previous ? 'count' : 'date');
        $type = (int) ($data['recurrence_type'] ?? $stored['recurrence_type'] ?? 0);
        $attributes = new Registry($data['attribs'] ?? $stored['attribs'] ?? []);
        $attributes->remove('recurrence_end_mode');
        $attributes->remove('recurrence_cursor');

        // Keep the original schedule of last-day series created before the first-month rule.
        // Derive the policy from the saved root, including when a form omits its attributes.
        $attributes->remove('recurrence_include_start_month');
        $saved = new Registry($stored['attribs'] ?? []);
        if ($type === 6 && ((int) ($stored['recurrence_type'] ?? 0) !== 6 || $saved->get('recurrence_include_start_month'))) {
            $attributes->set('recurrence_include_start_month', true);
        }

        if ($type >= 1 && $type <= 6 && $mode === 'count') {
            $count = $data['recurrence_occurrences'] ?? (isset($data['recurrence_end_mode']) ? '' : $previous);
            if (!self::valid($count)) {
                throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_COUNT_INVALID'));
            }

            $attributes->set('recurrence_end_mode', 'count');
            $cursor = $saved->get('recurrence_cursor');
            if ($previous && $cursor) {
                $attributes->set('recurrence_cursor', $cursor);
            }
            $data['recurrence_limit'] = (int) $count;
            $data['recurrence_limit_date'] = null;
        } elseif ($previous) {
            $data['recurrence_limit'] = 0;
        }

        $data['attribs'] = $attributes->toArray();
        unset($data['recurrence_end_mode'], $data['recurrence_occurrences']);
    }

    public static function valid($count): bool
    {
        return (is_int($count) || is_string($count))
            && preg_match('/^[1-9][0-9]*$/D', (string) $count) && (int) $count <= self::MAX_CANDIDATES;
    }

    /** Same date arithmetic and closure rules for the editor and scheduled generation. */
    public static function excluded(array $row, array $rules, bool $published, JemSpecialDayPublication $publication, ?array &$conflict = null): bool
    {
        $conflict = null;
        return ($rules && JemRecurrenceExclusions::matches($rules, $row['dates'], $row['enddates'] ?? null, $conflict))
            || ($published && $publication->blockedDate($row, $conflict) !== '');
    }

    /** The root is occurrence 1. The calculated last start date is indicative, never a fixed cutoff. */
    public static function project(array $event, array $rules, ?callable $onSkip = null): string
    {
        $target = self::target($event);
        if (!$target) {
            throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_COUNT_RULE'));
        }

        return self::walk($event, $rules, $target, null, $onSkip);
    }

    /** Preview exclusions through an inclusive date without consuming the saved count cursor. */
    public static function scanDates(array $event, array $rules, string $through, callable $onSkip): bool
    {
        return self::walk($event, $rules, 0, $through, $onSkip) !== '';
    }

    /** Project accepted sessions, including those beyond the current generation window. */
    public static function sessions(array $event, array $rules): array
    {
        $type = (int) ($event['recurrence_type'] ?? 0);
        if ($type < 1 || $type > 6 || !empty($event['recurrence_first_id'])) {
            return [$event];
        }
        $target = self::target($event);
        $through = null;
        if (!$target) {
            $through = $event['recurrence_limit_date'] ?? '';
            if (!$through || $through === '0000-00-00') {
                $months = self::anticipation($type, JemHelper::config());
                $through = (new DateTimeImmutable('now +' . $months . ' month'))->format('Y-m-d');
            }
        }
        $rows = [$event];
        $last = self::walk($event, $rules, $target, $through, null, static function (array $next) use (&$rows): void {
            $next['id'] = 0;
            $rows[] = $next;
        });
        if ($last === '') {
            throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_COUNT_RULE'));
        }

        return $rows;
    }

    public static function anticipation(int $type, object $settings): int
    {
        $field = [1 => 'day', 2 => 'week', 3 => 'month', 4 => 'week', 5 => 'year', 6 => 'lastday'][$type] ?? 'day';
        return max(0, (int) ($settings->{'recurrence_anticipation_' . $field} ?? 0));
    }

    private static function walk(
        array $event,
        array $rules,
        int $target,
        ?string $through,
        ?callable $onSkip,
        ?callable $onSession = null
    ): string
    {
        $start = (string) ($event['dates'] ?? '');
        $interval = (int) ($event['recurrence_number'] ?? 0);
        $limits = [1 => 31, 2 => 52, 3 => 18, 4 => 7, 5 => 12, 6 => 7];
        if (!isset($limits[(int) $event['recurrence_type']]) || !JemHelper::isValidCalendarDate($start, 'Y-m-d')
            || $interval < 1 || $interval > $limits[(int) $event['recurrence_type']]
            || (!empty($event['enddates']) && (!JemHelper::isValidCalendarDate($event['enddates'], 'Y-m-d')
                || $event['enddates'] < $start))) {
            throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_COUNT_RULE'));
        }

        $event['enddates'] ??= null;
        $event['weekstart'] = JemHelper::config()->weekdaystart;
        $event['recurrence_byday'] ??= '';
        $event['recurrence_bylastday'] ??= '';
        $event['recurrence_include_start_month'] = (new Registry($event['attribs'] ?? []))->get('recurrence_include_start_month', false);
        $publication = new JemSpecialDayPublication();
        $published = (int) ($event['published'] ?? 1) !== 0;
        $event['published'] = (int) $published;
        if ($onSession === null && $through !== null && !$rules && (!$published || !$publication->hasClosures())) {
            return $start;
        }
        $event['counter'] = 0;
        if ($target) {
            self::resume($event, $event);
        }
        $detached = (array) (new Registry($event['attribs'] ?? []))->get('series_detached_dates', []);
        $total = 1 + $event['counter'];
        for ($attempt = 0; $attempt < self::MAX_CANDIDATES && (!$target || $total < $target); ++$attempt) {
            $next = JemHelper::calculate_recurrence($event);
            if (!$next || $next['dates'] <= $event['dates'] || strlen($next['dates']) !== 10) {
                break;
            }
            if ($through !== null && $next['dates'] > $through) {
                return $event['dates'];
            }
            $event = $next;
            if (in_array($event['dates'], $detached, true)) {
                continue;
            }
            if (!self::excluded($event, $rules, $published, $publication, $conflict)) {
                ++$total;
                if ($onSession !== null) {
                    $onSession($event);
                }
            } elseif ($onSkip !== null) {
                $onSkip($event['dates'], $conflict);
            }
        }

        if ($through !== null) {
            return $event['dates'] >= $through ? $event['dates'] : '';
        }
        if ($total !== $target) {
            throw new InvalidArgumentException(Text::sprintf('COM_JEM_RECURRENCE_COUNT_UNREACHABLE', $total, $target));
        }

        return $event['dates'];
    }

    /** The last stored occurrence might since have been detached, trashed or permanently deleted. */
    public static function resume(array &$row, array $root): void
    {
        $cursor = (array) (new Registry($root['attribs'] ?? []))->get('recurrence_cursor', []);
        if (!empty($cursor['counter']) && (int) $cursor['counter'] >= (int) $row['counter']) {
            $row['counter'] = (int) $cursor['counter'];
            $row['dates'] = $cursor['dates'];
            $row['enddates'] = $cursor['enddates'] ?? null;
        }
    }

    /** Persist only after the event and its relations succeed, inside the same transaction. */
    public static function advance($db, array &$root, array $row): void
    {
        $attributes = new Registry($root['attribs']);
        $attributes->set('recurrence_cursor', [
            'counter' => (int) $row['counter'],
            'dates' => $row['dates'],
            'enddates' => $row['enddates'] ?? null,
        ]);
        $next = (string) $attributes;
        $db->setQuery('UPDATE #__jem_events SET attribs = ' . $db->quote($next)
            . ' WHERE id = ' . (int) $root['id']
            . ' AND recurrence_limit = ' . (int) $root['recurrence_limit']
            . ' AND attribs = ' . $db->quote($root['attribs']))->execute();
        if ((int) $db->getAffectedRows() !== 1) {
            throw new RuntimeException(Text::_('COM_JEM_RECURRENCE_CHANGE_FAILED'));
        }
        $root['attribs'] = $next;
    }
}
