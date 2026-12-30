<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

require_once JPATH_SITE . '/components/com_jem/classes/eventretention.class.php';

/** Manual review of completed events. No mutation takes place during preview. */
final class JemHousekeepingEvents
{
    public const PAGE_SIZE = 50;
    public const SESSION = 'com_jem.housekeeping.past_events';
    public const ACTION = 'housekeeping.deletePastEvents';

    public static function validateRange(string $from, string $to): void
    {
        foreach ([$from, $to] as $day) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException('COM_JEM_PAST_EVENTS_RANGE_ERROR');
            }
        }
        if ($from > $to || $to >= JemHelper::getJoomlaDate()) {
            throw new InvalidArgumentException('COM_JEM_PAST_EVENTS_RANGE_ERROR');
        }
    }

    public static function allowed(object $event): bool
    {
        return JemHelperBackend::canManage('jem.tools.manage')
            && JemHelperBackend::can('event', 'delete', $event)
            && ((int) $event->published === -2 || JemHelperBackend::can('event', 'edit.state', $event));
    }

    private static function endDate(array $row): string
    {
        return !empty($row['enddates']) && $row['enddates'] !== '0000-00-00' ? $row['enddates'] : $row['dates'];
    }

    /** Include the whole stored event so an edit invalidates the previous review. */
    public static function snapshot(array $event): string
    {
        return hash('sha256', serialize($event));
    }

    public static function blocked(DatabaseInterface $db, array $row, bool $lock = false): string
    {
        if (!empty($row['checked_out'])) {
            return 'COM_JEM_PAST_EVENTS_CHECKED_OUT';
        }
        if (empty($row['dates']) || $row['dates'] === '0000-00-00' || self::endDate($row) >= JemHelper::getJoomlaDate()
            || (!empty($row['end_utc']) && $row['end_utc'] >= gmdate('Y-m-d H:i:s'))) {
            return 'COM_JEM_PAST_EVENTS_RANGE_ERROR';
        }
        $suffix = $lock ? ' FOR UPDATE' : '';
        $id = (int) $row['id'];
        if ($db->setQuery('SELECT id FROM #__jem_events WHERE parent_event_id = ' . $id . ' LIMIT 1' . $suffix)->loadResult()) {
            return 'COM_JEM_EVENT_ERROR_HAS_CHILDREN';
        }
        foreach (['#__jem_register' => 'event', '#__jem_register_history' => 'event_id', '#__jem_ticket_operations' => 'event_id'] as $table => $column) {
            if ($db->setQuery("SELECT id FROM $table WHERE $column = $id LIMIT 1" . $suffix)->loadResult()) {
                return 'COM_JEM_PAST_EVENTS_HISTORY';
            }
        }

        return JemEventRetention::deletionBlock($db, $row, $lock);
    }

    public static function preview(DatabaseInterface $db, string $from, string $to, int $after = 0): array
    {
        self::validateRange($from, $to);
        $rows = $db->setQuery("SELECT * FROM #__jem_events WHERE dates > 0 AND id > " . max(0, $after)
            . " AND IF(enddates IS NULL OR enddates = '0000-00-00', dates, enddates) BETWEEN "
            . $db->quote($from) . ' AND ' . $db->quote($to) . ' ORDER BY id', 0, self::PAGE_SIZE + 1)->loadAssocList();
        $more = count($rows) > self::PAGE_SIZE;
        $items = [];
        $last = 0;
        foreach (array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            $last = (int) $row['id'];
            if (!self::allowed((object) $row)) {
                continue;
            }
            $reason = self::blocked($db, $row);
            $items[$last] = [
                'title' => $row['title'],
                'end' => self::endDate($row),
                'reason' => $reason,
                'snapshot' => $reason === '' ? self::snapshot($row) : '',
            ];
        }

        return ['from' => $from, 'to' => $to, 'items' => $items, 'next' => $more ? $last : 0];
    }

    /** Reject the entire selection if it contains an unreviewed or protected event. */
    public static function selection(array $items, array $ids): array
    {
        $selection = [];
        foreach ($ids as $id) {
            if (!is_scalar($id) || !ctype_digit((string) $id) || empty($items[(int) $id]['snapshot'])) {
                throw new InvalidArgumentException('COM_JEM_PAST_EVENTS_REVIEW');
            }
            $selection[(int) $id] = $items[(int) $id]['snapshot'];
        }
        if (!$selection || count($selection) > self::PAGE_SIZE) {
            throw new InvalidArgumentException('COM_JEM_PAST_EVENTS_REVIEW');
        }

        return $selection;
    }
}
