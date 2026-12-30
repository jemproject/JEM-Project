<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

require_once __DIR__ . '/recurrencecount.class.php';

/** Lifecycle checks shared by daily maintenance, the event list and manual housekeeping. */
final class JemEventRetention
{
    /** A short generation window can leave an active series with no future rows at all. */
    public static function pending(array $root, string $today): bool
    {
        if (empty($root['recurrence_number']) || !in_array((int) $root['recurrence_type'], range(1, 6), true)) {
            return false;
        }
        $target = JemRecurrenceCount::target($root);
        if ($target) {
            $progress = ['counter' => (int) ($root['recurrence_counter'] ?? 0)];
            JemRecurrenceCount::resume($progress, $root);

            return 1 + $progress['counter'] < $target;
        }

        return empty($root['recurrence_limit_date']) || $root['recurrence_limit_date'] >= $today;
    }

    /** Whether a session is still running or upcoming. Unknown dates are never assumed to be past. */
    private static function current(array $event, string $today): bool
    {
        if (!empty($event['end_utc']) && $event['end_utc'] !== '0000-00-00 00:00:00') {
            return $event['end_utc'] >= gmdate('Y-m-d H:i:s');
        }
        $end = !empty($event['enddates']) && $event['enddates'] !== '0000-00-00'
            ? $event['enddates'] : ($event['dates'] ?? '');

        return !$end || $end === '0000-00-00' || $end >= $today;
    }

    /** Do not deactivate an ongoing or future bookable session with confirmed or waiting attendees. */
    public static function booked(DatabaseInterface $db, array $event, bool $lock = false): bool
    {
        if (!self::current($event, JemHelper::getJoomlaDate())) {
            return false;
        }

        return (bool) $db->setQuery('SELECT id FROM #__jem_register WHERE event = ' . (int) $event['id']
            . ' AND status IN (1, 2) LIMIT 1' . ($lock ? ' FOR UPDATE' : ''))->loadResult();
    }

    /** Only explicit manual deletion is unlocked when the series ends. Never delete its other dates. */
    public static function deletionBlock(DatabaseInterface $db, array $event, bool $lock = false): string
    {
        $id = (int) $event['id'];
        $suffix = $lock ? ' FOR UPDATE' : '';
        $custom = (int) ($event['series_id'] ?? 0);
        $root = empty($event['recurrence_first_id']) && !empty($event['recurrence_type']);
        if ($custom) {
            $root = $id === (int) $db->setQuery('SELECT root_event_id FROM #__jem_event_series WHERE id = '
                . $custom . $suffix)->loadResult();
        }
        if (!$root) {
            $session = $custom || !empty($event['recurrence_first_id']);

            return $session && self::booked($db, $event, $lock) ? 'COM_JEM_EVENT_ACTIVE_BOOKINGS' : '';
        }

        $today = JemHelper::getJoomlaDate();
        $filter = $custom ? 'series_id = ' . $custom : 'id = ' . $id . ' OR recurrence_first_id = ' . $id;
        $sessions = $db->setQuery('SELECT id, dates, enddates, end_utc, published, event_status FROM #__jem_events'
            . ' WHERE ' . $filter . ' ORDER BY id' . $suffix)->loadAssocList();
        $active = [];
        $stopped = true;
        foreach ($sessions as $session) {
            if (in_array((int) $session['published'], [1, 2], true)) {
                $stopped = false;
            }
            if (!self::current($session, $today)) {
                continue;
            }
            if ((int) $session['published'] === 1 && $session['event_status'] !== 'cancelled') {
                return 'COM_JEM_EVENT_ACTIVE_SERIES';
            }
            $active[] = (int) $session['id'];
        }
        if ($active && $db->setQuery('SELECT id FROM #__jem_register WHERE event IN (' . implode(',', $active)
            . ') AND status IN (1, 2) LIMIT 1' . $suffix)->loadResult()) {
            return 'COM_JEM_EVENT_ACTIVE_BOOKINGS';
        }
        if (!$custom && !$stopped && self::pending($event, $today)) {
            return 'COM_JEM_EVENT_ACTIVE_SERIES';
        }

        return '';
    }

    /** Check changes from both list actions and editor saves, inside their transaction. */
    public static function checkDeactivation(DatabaseInterface $db, array $ids, int $state): void
    {
        if ($state === 1 || !$ids) {
            return;
        }
        $rows = $db->setQuery('SELECT * FROM #__jem_events WHERE id IN (' . implode(',', array_map('intval', $ids))
            . ') AND published = 1 ORDER BY id FOR UPDATE')->loadAssocList();
        foreach ($rows as $event) {
            if ((!empty($event['recurrence_type']) || !empty($event['recurrence_first_id']) || !empty($event['series_id']))
                && self::booked($db, $event, true)) {
                throw new DomainException(Text::_('COM_JEM_EVENT_ACTIVE_BOOKINGS'));
            }
        }
    }
}
