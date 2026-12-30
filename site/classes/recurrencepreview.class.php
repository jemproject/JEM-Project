<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

/** Read-only details for the two event editors. Never persist labels or recalculate saved progress. */
final class JemRecurrencePreview
{
    private const MAX_DETAILS = 30;

    public static function build($db, array $event, array $rules, array $levels, bool $continuing): array
    {
        $target = JemRecurrenceCount::target($event);
        $saved = [];
        $rows = [];
        $progress = [];
        if ($continuing) {
            $id = (int) $event['id'];
            $rows = $db->setQuery('SELECT dates, published, event_status FROM #__jem_events'
                . ' WHERE id = ' . $id . ' OR recurrence_first_id = ' . $id)->loadAssocList();
            foreach ($rows as $row) {
                $saved[$row['dates']] = true;
            }
            if ($target) {
                $progress = self::progress($event, $rows, $target);
            }
        }

        // The current calendar can differ from the one used when earlier sessions were created.
        // Never report an existing occurrence as skipped or consume the count a second time.
        $details = [];
        $skipped = 0;
        $collect = static function (string $start, array $conflict) use (&$details, &$skipped, $saved): void {
            if (isset($saved[$start])) {
                return;
            }
            if (++$skipped <= self::MAX_DETAILS) {
                $details[$start] = $conflict;
            }
        };
        $cursor = (array) ($event['attribs']['recurrence_cursor'] ?? []);
        $through = $target ? ($cursor['dates'] ?? '') : $event['recurrence_limit_date'];
        $complete = !$through || JemRecurrenceCount::scanDates($event, $rules, $through, $collect);

        $last = $target ? JemRecurrenceCount::project($event, $rules, $collect) : null;
        // A completed cursor is a generation marker, not evidence that the final session still exists.
        if ($progress && !$progress['pending']) {
            $last = null;
            foreach ($rows as $row) {
                if ((int) $row['published'] === 1 && $row['event_status'] !== 'cancelled'
                    && $row['dates'] === ($cursor['dates'] ?? $event['dates'])) {
                    $last = $row['dates'];
                    break;
                }
            }
        }

        $summary = $last ? Text::sprintf('COM_JEM_RECURRENCE_COUNT_SUMMARY', $target, self::formatDate($last)) : '';
        $heading = $skipped ? Text::sprintf('COM_JEM_RECURRENCE_SKIPPED', $skipped) : '';
        if ($skipped > self::MAX_DETAILS) {
            $heading .= ' ' . Text::sprintf('COM_JEM_RECURRENCE_SKIPPED_LIMIT', self::MAX_DETAILS);
        }
        if (!$complete) {
            $heading = trim($heading . ' ' . Text::_('COM_JEM_RECURRENCE_PREVIEW_PARTIAL'));
        }

        return [
            'date' => $last,
            'total' => $target,
            'summary' => $summary,
            'progress' => $progress,
            'progressLabel' => self::progressLabel($progress),
            'skippedLabel' => $heading,
            'skipped' => self::describe($db, $details, $levels),
        ];
    }

    /** Count only saved positions as used. A future generation window is not a deletion. */
    private static function progress(array $event, array $rows, int $target): array
    {
        $cursor = (array) ($event['attribs']['recurrence_cursor'] ?? []);
        $generated = 1 + (int) ($cursor['counter'] ?? 0);
        $counts = ['planned' => $target, 'active' => 0, 'cancelled' => 0, 'inactive' => 0,
            'removed' => max(0, $generated - count($rows)), 'pending' => max(0, $target - $generated)];
        foreach ($rows as $row) {
            if ((int) $row['published'] === -2) {
                ++$counts['removed'];
            } elseif ($row['event_status'] === 'cancelled') {
                ++$counts['cancelled'];
            } elseif ((int) $row['published'] !== 1) {
                ++$counts['inactive'];
            } else {
                ++$counts['active'];
            }
        }

        return $counts;
    }

    private static function progressLabel(array $counts): string
    {
        $parts = [];
        foreach ($counts as $key => $count) {
            if ($count || $key === 'active') {
                $parts[] = Text::sprintf('COM_JEM_RECURRENCE_PROGRESS_' . strtoupper($key), $count);
            }
        }

        return implode(' · ', $parts);
    }

    /** Fetch explanations in one authorised query. Never send rule IDs or hidden labels to the browser. */
    private static function describe($db, array $details, array $levels): array
    {
        if (!$details) {
            return [];
        }

        $ids = implode(',', array_unique(array_map('intval', array_column($details, 'id'))));
        $access = implode(',', array_map('intval', $levels ?: [0]));
        $query = $db->getQuery(true)->select(['d.id', 'd.title', 't.name AS type_name'])
            ->from('#__jem_special_days AS d')
            ->join('LEFT', '#__jem_types AS t ON t.id = d.day_type_id')
            ->where('d.id IN (' . $ids . ') AND d.published = 1 AND d.access IN (' . $access . ')')
            ->where('(COALESCE(d.day_type_id, 0) = 0 OR (t.entity = 4 AND t.published = 1 AND t.access IN (' . $access . ')))');
        $visible = $db->setQuery($query)->loadAssocList('id');
        $lines = [];
        foreach ($details as $start => $conflict) {
            $line = self::formatDate($start);
            $day = $visible[$conflict['id']] ?? null;
            if ($day) {
                $reason = trim((string) $day['title']) ?: trim((string) $day['type_name']);
                if ($start !== $conflict['date']) {
                    $reason = trim(self::formatDate($conflict['date']) . ' ' . $reason);
                }
                if ($reason !== '') {
                    $line .= ' — ' . $reason;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private static function formatDate(string $date): string
    {
        return Factory::getDate($date, 'UTC')->format(Text::_('DATE_FORMAT_LC3'), false, true);
    }
}
