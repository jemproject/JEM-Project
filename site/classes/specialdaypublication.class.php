<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;

/** Publication policy for a single operation. Never reuse preview rules when storing an import. */
final class JemSpecialDayPublication
{
    private ?array $closures = null;
    private array $messages = [];

    public static function enabled(): bool
    {
        return (int) JemHelper::globalattribs()->get('calendar_special_days_enabled', 0) === 1;
    }

    /**
     * Visibility controls the explanation, not whether a closure applies.
     * Load only scheduling data, once per selection, import or generation run.
     */
    private function closures(): array
    {
        if ($this->closures !== null) {
            return $this->closures;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $types = $db->setQuery('SELECT id, name, attribs FROM #__jem_types WHERE entity = 4 AND published = 1')
            ->loadObjectList('id');
        $byId = [];
        $byName = [];
        foreach ($types as $type) {
            $blocks = (int) (new Registry((string) $type->attribs))->get('block_events', 0) === 1;
            $byId[(int) $type->id] = $blocks;
            $byName[trim((string) $type->name)] = $blocks;
        }
        if (!$types) {
            // Sites still using the legacy named types in Settings.
            foreach (JemHelper::calendarSpecialDayTypes() as $name => $type) {
                $byName[$name] = !empty($type['block_events']);
            }
        }

        $rules = [];
        if (in_array(true, $byName, true) || in_array(true, $byId, true)) {
            $rows = $db->setQuery('SELECT id, day_type_id, day_type, start_date, end_date, weekdays'
                . ' FROM #__jem_special_days WHERE published = 1')->loadObjectList();
            foreach ($rows as $row) {
                $id = (int) $row->day_type_id;
                $blocks = $id ? ($byId[$id] ?? false) : ($byName[$row->day_type] ?? false);
                if (!$blocks) {
                    continue;
                }
                $days = array_filter(array_map('trim', explode(',', (string) $row->weekdays)), 'strlen');
                $from = self::date($row->start_date);
                $to = self::date($row->end_date);
                if ($from !== '' || $days) {
                    $rules[] = [$from, $to === '' && !$days ? $from : $to, array_map('intval', $days), (int) $row->id];
                }
            }
        }

        return $this->closures = $rules;
    }

    /** A calendar without blocking rules does not require a walk through the full series. */
    public function hasClosures(): bool
    {
        return self::enabled() && $this->closures() !== [];
    }

    private static function date(?string $value): string
    {
        $value = trim((string) $value);
        return $value === '0000-00-00' ? '' : $value;
    }

    /** Return the first conflict without expanding long date ranges into calendar entries. */
    public function blockedDate(array $event, ?array &$conflict = null): string
    {
        $conflict = null;
        $start = self::date($event['dates'] ?? null);
        if ($start === '' || (isset($event['published']) && (int) $event['published'] !== 1) || !self::enabled()) {
            return '';
        }

        $end = max($start, self::date($event['enddates'] ?? null));
        $first = '';
        foreach ($this->closures() as [$from, $to, $days, $id]) {
            $date = max($start, $from);
            $last = $to === '' ? $end : min($end, $to);
            if ($date > $last || ($first !== '' && $date >= $first)) {
                continue;
            }

            if ($days) {
                // A weekday mask repeats every seven days, including Sunday (0).
                $day = new DateTimeImmutable($date, new DateTimeZone('UTC'));
                for ($offset = 0; $offset < 7; ++$offset) {
                    if (in_array((int) $day->format('w'), $days, true)) {
                        break;
                    }
                    $day = $day->modify('+1 day');
                }
                $date = $day->format('Y-m-d');
                if ($offset === 7 || $date > $last) {
                    continue;
                }
            }

            if ($first === '' || $date < $first) {
                $first = $date;
                $conflict = ['id' => $id, 'date' => $date];
            }
        }

        return $first;
    }

    /** Explicit dates are a single choice. Reject the whole change on the first new conflict. */
    public function customSeriesError(array $dates, array $previous = []): string
    {
        foreach ($dates as $id => $event) {
            if (($previous[$id] ?? null) === $event) {
                continue;
            }
            $error = $this->error($event);
            if ($error !== '') {
                return $error;
            }
        }

        return '';
    }

    public function error(array $event): string
    {
        $date = $this->blockedDate($event);
        if ($date === '') {
            return '';
        }

        if (isset($this->messages[$date])) {
            return $this->messages[$date];
        }

        // Only the normal, access-filtered calendar can supply labels for the editor.
        $visible = JemHelper::calendarBlockedSpecialDays($date, $date);
        $labels = [];
        foreach ($visible[$date] ?? [] as $day) {
            $labels[] = trim((string) ($day['title'] ?: ($day['type_label'] ?? $day['type'])));
        }
        $labels = array_unique(array_filter($labels));
        if (!$labels) {
            return $this->messages[$date] = Text::sprintf('COM_JEM_EVENT_ERROR_CLOSED_DATE', $date);
        }

        $detail = $date . ' (' . implode(', ', $labels) . ')';
        return $this->messages[$date] = Text::sprintf('COM_JEM_EVENT_ERROR_BLOCKED_SPECIAL_DAY', $detail);
    }
}
