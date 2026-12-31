<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

require_once __DIR__ . '/venueoccupancy.class.php';

/**
 * Authoritative UTC availability checks for physical Venue Spaces.
 */
final class JemSpaceAvailabilityService
{
    public static function intervalsOverlap(
        string $firstStart,
        string $firstEnd,
        string $secondStart,
        string $secondEnd
    ): bool {
        return $firstStart < $secondEnd && $firstEnd > $secondStart;
    }

    /**
     * Lock selected Spaces and reject overlapping Event intervals.
     *
     * @return array<int,array<string,mixed>> Accepted override audit rows.
     */
    public static function assertAvailable(
        array $eventData,
        array $capacityContext,
        int $eventId,
        bool $override,
        string $reason,
        bool $overrideAuthorised
    ): array {
        $eventData['id'] = $eventData['id'] ?? $eventId;
        if (!empty($capacityContext['physical_active']) && (empty($eventData['locid']) || empty($eventData['dates']))) {
            throw new InvalidArgumentException(Text::_('COM_JEM_EVENT_SPACE_CONFLICT_INVALID_INTERVAL'));
        }
        $result = JemVenueOccupancy::review([$eventData], $capacityContext, true);
        JemVenueOccupancy::enforce($result);
        // An administrator can document an allowed exception, never bypass a block.
        if ($override && $result['audit']) {
            if (!$overrideAuthorised) {
                throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }
            $reason = trim(strip_tags($reason));
            if ($reason === '') {
                throw new InvalidArgumentException(Text::_('COM_JEM_EVENT_SPACE_CONFLICT_REASON_REQUIRED'));
            }
            foreach ($result['audit'] as &$row) {
                $row['reason'] = $reason;
            }
            unset($row);
        }

        return $result['audit'];
    }

    /**
     * Change authorised rows atomically. Every state except trash can occupy a room.
     * Run after ACL checks and finish before Joomla plugins or Finder see the change.
     */
    public static function updatePublication(DatabaseInterface $db, array $ids, int $state, ?int $userId): int
    {
        $ids = array_unique(array_map('intval', $ids));
        if (!$ids) {
            return 0;
        }

        $guard = ' AND (published IS NULL OR published <> ' . $state . ')';
        if ($userId !== null) {
            $guard .= ' AND (checked_out IS NULL OR checked_out = 0 OR checked_out = ' . $userId . ')';
        }

        $db->transactionStart(true);
        try {
            // Lock the exact selection before determining which rows leave the trash.
            $rows = $db->setQuery(
                'SELECT id, published FROM #__jem_events WHERE id IN (' . implode(',', $ids) . ')'
                . $guard . ' ORDER BY id FOR UPDATE'
            )->loadAssocList('id', 'published');
            $updated = 0;
            if ($rows) {
                require_once JPATH_SITE . '/components/com_jem/classes/eventretention.class.php';
                JemEventRetention::checkDeactivation($db, array_keys($rows), $state);
                $sql = 'UPDATE #__jem_events SET published = ' . $state
                    . ' WHERE id IN (' . implode(',', array_map('intval', array_keys($rows))) . ')' . $guard;
                if (!$db->setQuery($sql)->execute()) {
                    throw new RuntimeException(Text::_('COM_JEM_STATUS_UPDATE_FAILED'));
                }
                $updated = (int) $db->getAffectedRows();
                $restored = array_keys($rows, -2);
                if ($updated && $restored) {
                    // The provisional update lets each restored row see the others in the same selection.
                    self::checkRestoredSpaces($db, $restored);
                }
            }

            $db->transactionCommit(true);

            return $updated;
        } catch (Throwable $error) {
            $db->transactionRollback(true);
            throw $error;
        }
    }

    /** Check the provisional batch against itself and other bookings in venue order. */
    private static function checkRestoredSpaces(DatabaseInterface $db, array $ids): void
    {
        $rows = $db->setQuery(
            'SELECT e.id,e.locid,e.dates,e.times,e.enddates,e.endtimes,e.start_utc,e.end_utc,e.parent_event_id,'
            . 'e.timezone_mode,e.timezone,e.attribs,e.registra,e.reservedplaces,e.venue_snapshot,l.venue_space_id'
            . ' FROM #__jem_events AS e LEFT JOIN #__jem_event_space_layouts AS l ON l.event_id = e.id'
            . ' WHERE e.id IN (' . implode(',', array_map('intval', $ids)) . ') AND e.published <> -2'
            . " AND (e.event_status IS NULL OR e.event_status <> 'cancelled')"
            . ' ORDER BY e.locid,e.id,l.venue_space_id FOR UPDATE'
        )->loadAssocList();
        $events = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $events[$id] ??= $row;
            if ($row['venue_space_id']) {
                $events[$id]['rooms'][] = (int) $row['venue_space_id'];
            }
        }
        foreach ($events as $event) {
            if (empty($event['locid']) || empty($event['dates'])) {
                if (JemVenueOccupancy::rooms($event)) {
                    throw new DomainException(Text::_('COM_JEM_EVENT_SPACE_CONFLICT_INVALID_INTERVAL'));
                }
                continue;
            }
            if (!$event['start_utc'] || !$event['end_utc'] || $event['start_utc'] >= $event['end_utc']) {
                throw new DomainException(Text::_('COM_JEM_EVENT_SPACE_CONFLICT_INVALID_INTERVAL'));
            }

            $result = JemVenueOccupancy::review([$event], null, true);
            if ($result['status'] === 'block') {
                // My Events must not disclose a conflicting event's title or dates.
                throw new DomainException(Text::_('COM_JEM_EVENT_SPACE_RESTORE_CONFLICT'));
            }
            if ($result['status'] === 'warn') {
                Factory::getApplication()->enqueueMessage($result['message'], 'warning');
            }
        }
    }

    /**
     * Persist accepted exceptions append-only after the Event has an ID.
     */
    public static function saveOverrides(int $eventId, array $rows): void
    {
        if ($eventId < 1 || !$rows) {
            return;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $identity = Factory::getApplication()->getIdentity();
        $created = Factory::getDate()->toSql();
        foreach ($rows as $row) {
            $audit = (object) array_merge($row, array(
                'event_id' => $eventId,
                'created' => $created,
                'created_by' => (int) ($identity->id ?? 0),
            ));
            $db->insertObject('#__jem_space_conflict_overrides', $audit, 'id');
        }
    }
}
