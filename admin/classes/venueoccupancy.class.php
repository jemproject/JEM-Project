<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

final class JemOccupancyConflict extends RuntimeException
{
}

/** Check a proposed schedule against actual bookings, without writing any event data. */
final class JemVenueOccupancy
{
    public static function enforce(array $result): void
    {
        if ($result['status'] === 'block') {
            throw new JemOccupancyConflict($result['message']);
        }
    }

    /** A layout or a ticket area is not a separate physical room. */
    public static function decision(array $left, array $right, bool $allow): string
    {
        $id = (int) ($left['id'] ?? 0);
        $other = (int) ($right['id'] ?? 0);
        if (empty($left['locid']) || (int) $left['locid'] !== (int) ($right['locid'] ?? 0)
            || ($id && ($id === $other || $id === (int) ($right['parent_event_id'] ?? 0)))
            || ($other && $other === (int) ($left['parent_event_id'] ?? 0))) {
            return 'free';
        }

        foreach ([$left, $right] as $event) {
            if ((int) ($event['published'] ?? 1) === -2 || ($event['event_status'] ?? '') === 'cancelled') {
                return 'free';
            }
        }
        if (!empty($left['rooms']) && !empty($right['rooms']) && !array_intersect($left['rooms'], $right['rooms'])) {
            return 'free';
        }
        if (!$allow || !empty($left['registration']) || !empty($right['registration'])) {
            return 'block';
        }

        return 'warn';
    }

    /** Preserve room identity even for previously generated rows missing the relational copy. */
    public static function rooms(array $event, ?array $context = null): array
    {
        if ($context !== null) {
            return array_values(array_filter(array_map('intval', array_column($context['assignments'] ?? [], 'venue_space_id'))));
        }
        if (!empty($event['rooms'])) {
            return $event['rooms'];
        }
        $snapshot = json_decode((string) ($event['venue_snapshot'] ?? ''), true);
        return array_values(array_filter(array_map('intval', array_column($snapshot['spaces'] ?? [], 'id'))));
    }

    private static function registration(array $event, object $settings): bool
    {
        return !empty($event['held']) || (int) ($event['reservedplaces'] ?? 0) > 0
            || (int) ($settings->showfroregistra ?? 2) === 1
            || ((int) ($event['registra'] ?? 0) & 3) !== 0;
    }

    /** Daily/individual opening hours leave the gaps free. Use half-open UTC intervals. */
    private static function intervals(array $data): array
    {
        $event = (object) $data;
        $zone = JemHelper::getEventTimeZoneName($event);
        $utc = new DateTimeZone('UTC');
        $slots = [];
        foreach (JemEventSchedule::intervals($event, $zone, null, null, true) as $session) {
            $start = $session['start']->setTimezone($utc)->format('Y-m-d H:i:s');
            $end = $session['end']->setTimezone($utc)->format('Y-m-d H:i:s');
            if ($start < $end) {
                $slots[] = [$start, $end, $session['start']->format('Y-m-d H:i')];
            }
        }
        if (!$slots) {
            throw new InvalidArgumentException(Text::_('COM_JEM_EVENT_SPACE_CONFLICT_INVALID_INTERVAL'));
        }
        return $slots;
    }

    /**
     * All proposed dates share a venue and a room selection. One range query per schedule.
     * Save callers own a transaction. Serialize on the venue even if one event has no rooms.
     * Preview callers take no locks and never receive other events' titles or IDs.
     */
    public static function review(array $events, ?array $context, bool $lock, array $replaced = []): array
    {
        $empty = ['status' => 'free', 'message' => '', 'audit' => []];
        $venue = (int) ($events[0]['locid'] ?? 0);
        if (!$venue || empty($events[0]['dates'])) {
            return ['status' => 'unknown'] + $empty;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $settings = JemHelper::config();
        $allow = (int) ($settings->allow_event_overlap ?? 0) === 1;
        $rooms = self::rooms($events[0], $context);
        $ids = array_filter(array_map('intval', array_column($events, 'id')));
        $slots = [];
        $held = [];
        $single = count($events) === 1;
        if ($lock) {
            $db->setQuery('SELECT id FROM #__jem_venues WHERE id = ' . $venue . ' FOR UPDATE')->loadResult();
        }
        if ($lock && $rooms) {
            $rooms = array_values(array_unique($rooms));
            sort($rooms, SORT_NUMERIC);
            $locked = $db->setQuery('SELECT id FROM #__jem_venue_spaces WHERE venue_id = ' . $venue
                . ' AND id IN (' . implode(',', $rooms) . ') ORDER BY id FOR UPDATE')->loadColumn();
            if (array_map('intval', $locked) !== $rooms) {
                throw new InvalidArgumentException(Text::_('COM_JEM_EVENT_PRICING_ERROR_CONFIGURATION_SELECTION'));
            }
        }
        if ($allow && $ids) {
            $held = array_fill_keys($db->setQuery('SELECT event FROM #__jem_register WHERE event IN ('
                . implode(',', $ids) . ') AND ((status = 1 AND waiting = 0) OR reserved_assigned > 0)'
                . ($lock ? ' FOR UPDATE' : ''))->loadColumn(), true);
        }
        foreach ($events as $key => $event) {
            if ((int) ($event['published'] ?? 1) === -2 || ($event['event_status'] ?? '') === 'cancelled') {
                continue;
            }
            $event['rooms'] = $rooms;
            $event['held'] = isset($held[$event['id'] ?? 0]);
            $event['registration'] = self::registration($event, $settings);
            foreach (self::intervals($event) as [$start, $end, $label]) {
                $slots[] = [$start, $end, $key, $label];
            }
            $events[$key] = $event;
        }
        if (!$slots) {
            return $empty;
        }
        sort($slots);
        $start = $slots[0][0];
        $end = max(array_column($slots, 1));
        $query = $db->getQuery(true)
            ->select('e.id,e.locid,e.parent_event_id,e.registra,e.reservedplaces,e.dates,e.enddates,e.times,e.endtimes,'
                . 'e.timezone_mode,e.timezone,e.attribs,e.venue_snapshot,l.venue_space_id')
            ->from('#__jem_events AS e')
            ->join('LEFT', '#__jem_event_space_layouts AS l ON l.event_id = e.id')
            ->where('e.locid = ' . $venue)
            ->where('e.start_utc < ' . $db->quote($end))
            ->where('e.end_utc > ' . $db->quote($start))
            ->where('e.published <> -2')
            ->where("(e.event_status IS NULL OR e.event_status <> 'cancelled')")
            ->order('e.id, l.venue_space_id');
        if ($allow) {
            $query->select('EXISTS (SELECT 1 FROM #__jem_register AS r WHERE r.event = e.id'
                . ' AND ((r.status = 1 AND r.waiting = 0) OR r.reserved_assigned > 0)) AS held');
        }
        $ignored = array_fill_keys(array_merge($ids, $replaced), true);
        $existing = [];
        foreach ($db->setQuery((string) $query . ($lock ? ' FOR UPDATE' : ''))->loadAssocList() as $row) {
            $id = (int) $row['id'];
            if (isset($ignored[$id])) {
                continue;
            }
            $existing[$id] ??= $row;
            if ($row['venue_space_id']) {
                $existing[$id]['rooms'][] = (int) $row['venue_space_id'];
            }
        }

        // Sweep the combined timeline. Sessions belonging to the same event never conflict.
        foreach ($existing as $id => $row) {
            $row['rooms'] = self::rooms($row);
            $row['registration'] = self::registration($row, $settings);
            $key = -$id;
            $events[$key] = $row;
            foreach (self::intervals($row) as [$from, $to]) {
                $slots[] = [$from, $to, $key, ''];
            }
        }
        sort($slots);
        $active = [];
        $problems = [];
        $audit = [];
        foreach ($slots as $slot) {
            foreach ($active as $index => $earlier) {
                if ($earlier[1] <= $slot[0]) {
                    unset($active[$index]);
                    continue;
                }
                if ($earlier[2] === $slot[2] || ($earlier[2] < 0 && $slot[2] < 0)) {
                    continue;
                }
                [$a, $b] = $slot[2] < 0 ? [$earlier, $slot] : [$slot, $earlier];
                $left = $events[$a[2]];
                $right = $events[$b[2]];
                $decision = self::decision($left, $right, $allow);
                if ($decision === 'free') {
                    continue;
                }
                $problems[$decision][$a[3]] = true;
                if ($lock && $decision === 'warn' && $single && $b[2] < 0) {
                    $common = array_intersect($left['rooms'], $right['rooms']);
                    foreach ($common ?: [0] as $room) {
                        $audit[] = [
                            'conflicting_event_id' => (int) $right['id'], 'venue_space_id' => $room,
                            'requested_start_utc' => $a[0], 'requested_end_utc' => $a[1],
                            'conflicting_start_utc' => $b[0], 'conflicting_end_utc' => $b[1],
                            'reason' => 'Allowed by the event overlap setting',
                        ];
                    }
                }
            }
            $active[] = $slot;
        }
        if (!$problems) {
            return $empty;
        }
        $status = isset($problems['block']) ? 'block' : 'warn';
        $dates = array_keys($problems[$status]);
        sort($dates);
        $message = Text::sprintf(
            $status === 'block' ? 'COM_JEM_OCCUPANCY_BLOCK' : 'COM_JEM_OCCUPANCY_WARN',
            implode(', ', array_slice($dates, 0, 10)) . (count($dates) > 10 ? ' …' : '')
        );
        return ['status' => $status, 'message' => $message, 'audit' => $audit];
    }
}
