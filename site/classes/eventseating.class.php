<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

require_once __DIR__ . '/seatallocation.class.php';

/** Event-specific inventory. All mutations belong to the caller's event-lock transaction. */
final class JemEventSeating
{
    /** @param DatabaseInterface $db Connection owning the registration transaction. */
    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * Pin current published plan revisions and derive usable capacities from their positions.
     * Caller validates event/venue editing permissions and forbids replacement after bookings.
     *
     * @param array $snapshot Authoritative venue configuration, never raw request JSON.
     * @param array $reservedIds Exact positions held by the organiser for this event.
     * @return array Event snapshot with frozen plan IDs and effective area capacities.
     */
    public function pin(array $snapshot, array $reservedIds = []): array
    {
        $plans = [];
        $usable = [];
        $snapshot['spaces'] ??= [];
        foreach ($snapshot['spaces'] as &$space) {
            $layoutId = (int) ($space['layout']['id'] ?? 0);
            $plan = $this->db->setQuery('SELECT id, revision FROM #__jem_seat_plans WHERE published = 1'
                . ' AND venue_layout_id = ' . $layoutId . ' ORDER BY revision DESC', 0, 1)->loadAssoc();
            if (!$plan) {
                throw new DomainException('COM_JEM_SEATING_PUBLISHED_PLAN_REQUIRED');
            }
            $plans[$layoutId] = ['layout_id' => $layoutId, 'plan_id' => (int) $plan['id'], 'revision' => (int) $plan['revision']];
            $rows = $this->db->setQuery('SELECT id, area_code, disabled, counts_capacity FROM #__jem_seat_plan_seats'
                . ' WHERE plan_id = ' . (int) $plan['id'] . ' ORDER BY id')->loadAssocList();
            $counts = [];
            $physicalCounts = [];
            $usableByArea = [];
            $activeAreas = [];
            foreach ($space['capacity_areas'] ?? [] as $area) {
                if (!empty($area['published'])) {
                    $activeAreas[$area['code']] = true;
                }
            }
            foreach ($rows as $row) {
                if (!isset($activeAreas[$row['area_code']])) {
                    throw new DomainException('COM_JEM_SEATING_PLAN_INACTIVE_AREA');
                }
                if (!empty($row['counts_capacity'])) {
                    $physicalCounts[$row['area_code']] = ($physicalCounts[$row['area_code']] ?? 0) + 1;
                }
                if (!empty($row['counts_capacity']) && empty($row['disabled'])) {
                    $counts[$row['area_code']] = ($counts[$row['area_code']] ?? 0) + 1;
                    $usableByArea[$row['area_code']][(int) $row['id']] = true;
                }
            }
            if (empty($space['capacity_areas'])) {
                throw new DomainException('COM_JEM_SEATING_PUBLISHED_PLAN_REQUIRED');
            }
            $layoutCapacity = 0;
            foreach ($space['capacity_areas'] as &$area) {
                if (empty($area['published'])) {
                    continue;
                }
                $area['physical_capacity'] = (int) $area['capacity'];
                if ((int) ($physicalCounts[$area['code']] ?? 0) !== $area['physical_capacity']) {
                    throw new DomainException('COM_JEM_SEATING_INVALID_INVENTORY');
                }
                $area['capacity'] = (int) ($counts[$area['code']] ?? 0);
                $usable += $usableByArea[$area['code']] ?? [];
                if ($area['capacity'] > $area['physical_capacity']) {
                    throw new DomainException('COM_JEM_SEATING_INVALID_INVENTORY');
                }
                $layoutCapacity += $area['capacity'];
            }
            unset($area);
            $space['layout']['physical_capacity'] = (int) $space['layout']['capacity'];
            $space['layout']['capacity'] = $layoutCapacity;
        }
        unset($space);
        if (!$plans) {
            throw new DomainException('COM_JEM_SEATING_PUBLISHED_PLAN_REQUIRED');
        }
        $reserved = [];
        foreach ($reservedIds as $id) {
            if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || !isset($usable[(int) $id]) || isset($reserved[(int) $id])) {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $reserved[(int) $id] = true;
        }
        $snapshot['selected_capacity'] = count($usable);
        $snapshot['seating'] = ['schema' => 'jem-event-seating/v1', 'plans' => array_values($plans),
            'reserved' => array_keys($reserved)];
        sort($snapshot['seating']['reserved'], SORT_NUMERIC);

        return $snapshot;
    }

    /**
     * Change organiser-held positions without replacing the event's pinned plan revisions.
     * Caller must reject this operation once registrations exist.
     * @param array $snapshot Existing numbered seating snapshot.
     * @param array $ids Exact usable seat IDs chosen by the organiser.
     * @return array Snapshot retaining its plans and updated reserved pool.
     */
    public function reserve(array $snapshot, array $ids): array
    {
        $usable = [];
        foreach ($this->inventory(0, $snapshot) as $seat) {
            if (empty($seat['disabled']) && !empty($seat['counts_capacity'])) {
                $usable[$seat['id']] = true;
            }
        }
        $selected = [];
        foreach ($ids as $id) {
            if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || !isset($usable[(int) $id]) || isset($selected[(int) $id])) {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $selected[(int) $id] = true;
        }
        $snapshot['seating']['reserved'] = array_keys($selected);
        sort($snapshot['seating']['reserved'], SORT_NUMERIC);

        return $snapshot;
    }

    /**
     * Prepare an atomic allocation, preserving seats on unrelated registration updates.
     * No public identifier grants access: controllers must check ownership and ACL first.
     *
     * @param object $event Stored event, already locked by the caller.
     * @param object|null $before Previous locked registration.
     * @param object $after Validated next registration state.
     * @param array $allocations Validated capacity area rows for the next revision.
     * @param array $options Optional seatSelection and reviewed seatRelocation flags.
     * @return array|null Decision with before/after audit data, or null for quantity-only events.
     */
    public function prepare(object $event, ?object $before, object $after, array $allocations, array $options): ?array
    {
        $snapshot = json_decode((string) ($event->venue_snapshot ?? ''), true);
        if (($snapshot['seating']['schema'] ?? '') !== 'jem-event-seating/v1') {
            return null;
        }
        $eventId = (int) $event->id;
        $registrationId = (int) ($before->id ?? 0);
        $reserved = ($after->invitation_kind ?? '') === 'reserved';
        $occupies = ((int) $after->status === 1 && empty($after->waiting))
            || ($reserved && (int) $after->status === 0 && empty($after->invitation_revoked));
        $quantities = [];
        if ($occupies) {
            foreach ($allocations as $row) {
                $quantities['area:' . (int) $row['venue_capacity_area_id']] = (int) $row['quantity'];
            }
            if (array_sum($quantities) !== (int) $after->places) {
                throw new DomainException('COM_JEM_SEATING_AREA_QUANTITY');
            }
        }
        $inventory = $this->inventory($eventId, $snapshot);
        $selection = $occupies && array_key_exists('seatSelection', $options) ? $options['seatSelection'] : null;
        if ($selection !== null && !is_array($selection)) {
            throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
        }
        try {
            $chosen = JemSeatAllocation::choose($inventory, $quantities, $registrationId, $reserved,
                $selection, !empty($options['seatRelocation']), $options['preferredOwned'] ?? []);
        } catch (DomainException $error) {
            if ($error instanceof JemManualSeatSelectionRequired) {
                throw new JemManualSeatSelectionRequired($error->area, $eventId);
            }
            $keepsConfirmed = $before && (int) $before->status === 1 && empty($before->waiting);
            if ($error->getMessage() !== 'COM_JEM_SEATING_UNAVAILABLE' || $selection !== null
                || $reserved || $keepsConfirmed || empty($options['allowWaiting']) || empty($event->waitinglist)) {
                throw $error;
            }
            // A general-area request may have only organiser-held seats left.
            // Keep its area request on the waiting list without consuming those seats.
            $after->status = 1;
            $after->waiting = 1;
            $chosen = [];
        }
        $previous = array_values(array_filter($inventory, static fn (array $seat): bool =>
            $registrationId > 0 && (int) $seat['owner'] === $registrationId));
        $chosenMap = array_fill_keys($chosen, true);
        $next = array_values(array_filter($inventory, static fn (array $seat): bool => isset($chosenMap[$seat['id']])));
        $oldIds = array_column($previous, 'id');
        sort($oldIds, SORT_NUMERIC);
        if ($before && $oldIds !== $chosen) {
            $entered = (int) $this->db->setQuery('SELECT COALESCE(SUM(quantity),0) FROM #__jem_ticket_operations'
                . ' WHERE registration_id=' . $registrationId . " AND action='admission'")->loadResult();
            if ($entered > 0) {
                if (empty($options['cancellationWrite']) || array_diff($chosen, $oldIds)) {
                    throw new DomainException('COM_JEM_RELOCATION_ALREADY_ENTERED');
                }
                require_once __DIR__ . '/ticketservice.class.php';
                $areas = [];
                foreach ($allocations as $allocation) {
                    $key = (int) $allocation['venue_capacity_area_id']
                        ? 'area:' . $allocation['venue_capacity_area_id'] : 'layout:' . $allocation['venue_layout_id'];
                    $areas[$key] = (int) $allocation['quantity'];
                }
                (new JemTicketService($this->db))->assertCancellationAdmissions($before, $after, $chosen, $areas, []);
            }
        }


        return ['changed' => $oldIds !== $chosen, 'ids' => $chosen,
            'before' => self::audit($previous), 'after' => self::audit($next)];
    }

    /**
     * Persist only an already validated allocation while the caller retains the event lock.
     * The primary key is an additional guard against allocating the same event seat twice.
     *
     * @param object $registration Stored registration with its new revision and identifier.
     * @param array $decision Result from prepare(), not client-provided data.
     * @return void
     */
    public function persist(object $registration, array $decision): void
    {
        $eventId = (int) $registration->event;
        $id = (int) $registration->id;
        require_once __DIR__ . '/registrationidentity.class.php';
        $previous = $this->db->setQuery('SELECT seat_id,ticket_reference FROM #__jem_event_seats WHERE event_id='
            . $eventId . ' AND register_id=' . $id)->loadAssocList('seat_id');
        $country = preg_match('/^[A-Z]{3}[0-9]+$/D', (string) ($registration->reference ?? ''))
            ? substr($registration->reference, 1, 2) : 'ZZ';
        $this->db->setQuery('DELETE FROM #__jem_event_seats WHERE event_id = ' . $eventId
            . ' AND register_id = ' . $id)->execute();
        $prefix = null;
        foreach (array_chunk($decision['ids'], 200) as $chunk) {
            $query = $this->db->getQuery(true)->insert('#__jem_event_seats')
                ->columns(['event_id', 'seat_id', 'register_id', 'registration_revision', 'ticket_reference']);
            foreach ($chunk as $seatId) {
                $reference = $previous[$seatId]['ticket_reference'] ?? null;
                if (!$reference) {
                    $prefix ??= JemRegistrationIdentity::configuredPrefix($this->db);
                    $reference = JemRegistrationIdentity::generateEventRegistrationReference($eventId, $prefix, $country);
                }
                $query->values($eventId . ',' . (int) $seatId . ',' . $id . ',' . (int) $registration->revision
                    . ',' . $this->db->quote($reference));
            }
            $this->db->setQuery($query)->execute();
        }
    }

    /**
     * Read optional zone labels from immutable plan metadata in one query.
     * Zones partition an area visually; they never create another capacity or price pool.
     *
     * @param array $planIds Authoritative plan IDs read from a snapshot or stored seats.
     * @return array Labels keyed by plan ID and stable seat key.
     */
    public function zoneLabels(array $planIds, ?array &$restrictedSeats = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $planIds), static fn (int $id): bool => $id > 0)));
        if (!$ids) {
            return [];
        }
        $result = [];
        $plans = $this->db->setQuery('SELECT id, geometry FROM #__jem_seat_plans WHERE id IN ('
            . implode(',', $ids) . ')')->loadAssocList();
        foreach ($plans as $plan) {
            $geometry = json_decode((string) $plan['geometry'], true);
            foreach ($geometry['areas'] ?? [] as $area) {
                foreach ($area['drawing']['appearance'] ?? [] as $key => $appearance) {
                    if ($restrictedSeats !== null && !empty($appearance['restricted_view'])) {
                        $restrictedSeats[(int) $plan['id'] . ':' . $key] = true;
                    }
                    if (is_string($appearance['zone'] ?? null) && $appearance['zone'] !== '') {
                        $result[(int) $plan['id'] . ':' . $key] = $appearance['zone'];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Read inventory from pinned plans, including unavailable positions for drawing.
     * Internal method: owner IDs must never be exposed by a public controller.
     *
     * @param int $eventId Event containing its own independent occupancy.
     * @param array $snapshot Stored snapshot with trusted plan references.
     * @param string|null $areaKey Optional authoritative sector key, limiting the SQL payload.
     * @return array Authoritative inventory in deterministic physical ID order.
     */
    public function inventory(int $eventId, array $snapshot, ?string $areaKey = null): array
    {
        $areaKeys = [];
        foreach ($snapshot['spaces'] ?? [] as $space) {
            foreach ($space['capacity_areas'] ?? [] as $area) {
                if (!empty($area['published'])) {
                    $areaKeys[(int) $space['layout']['id'] . ':' . $area['code']] = 'area:' . (int) $area['id'];
                }
            }
        }
        $plans = array_column($snapshot['seating']['plans'] ?? [], 'plan_id');
        if (!$plans) {
            return [];
        }
        $sector = '';
        if ($areaKey !== null) {
            $location = array_search($areaKey, $areaKeys, true);
            if ($location === false) {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            [$layoutId, $code] = explode(':', $location, 2);
            $sector = ' AND p.venue_layout_id = ' . (int) $layoutId . ' AND s.area_code = ' . $this->db->quote($code);
        }
        $reserved = array_fill_keys(array_map('intval', $snapshot['seating']['reserved'] ?? []), true);
        $rows = $this->db->setQuery('SELECT s.id, s.plan_id, s.seat_key, s.row_label, s.seat_label, s.seat_type, s.area_code, '
            . 's.position_x, s.position_y, s.seat_size, s.disabled, s.counts_capacity, p.venue_layout_id, '
            . 'COALESCE(e.register_id, 0) AS owner FROM #__jem_seat_plan_seats AS s'
            . ' INNER JOIN #__jem_seat_plans AS p ON p.id = s.plan_id AND p.published = 1'
            . ' LEFT JOIN #__jem_event_seats AS e ON e.seat_id = s.id AND e.event_id = ' . $eventId
            . ' WHERE s.plan_id IN (' . implode(',', array_map('intval', $plans)) . ')' . $sector . ' ORDER BY s.id')->loadAssocList();
        foreach ($rows as &$row) {
            $key = (int) $row['venue_layout_id'] . ':' . $row['area_code'];
            if (!isset($areaKeys[$key])) {
                throw new DomainException('COM_JEM_SEATING_INVALID_INVENTORY');
            }
            $row['id'] = (int) $row['id'];
            $row['area'] = $areaKeys[$key];
            $row['reserved'] = isset($reserved[$row['id']]);
        }
        unset($row);

        require_once __DIR__ . '/seatassignmentpolicy.class.php';
        $documents = $this->db->setQuery('SELECT id, geometry FROM #__jem_seat_plans WHERE id IN ('
            . implode(',', array_map('intval', $plans)) . ')')->loadAssocList('id');
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['plan_id'] . ':' . $row['area_code']][] = $row;
        }
        $rows = [];
        foreach ($groups as $group) {
            $first = $group[0];
            $geometry = json_decode($documents[$first['plan_id']]['geometry'], true) ?: [];
            $drawing = $geometry['areas'][$first['area_code']]['drawing'] ?? [];
            foreach ($group as &$position) {
                $appearance = $drawing['appearance'][$position['seat_key']] ?? [];
                $position['zone'] = $appearance['zone'] ?? '';
                if (!empty($appearance['restricted_view'])) {
                    $position['restricted_view'] = true;
                }
            }
            unset($position);
            $policy = $drawing['assignment'] ?? [];
            array_push($rows, ...JemSeatAssignmentPolicy::score($group, $policy));
        }
        return $rows;
    }

    /**
     * Describe published areas in the event's pinned plans, without loading seat inventory.
     * @param array $snapshot Stored snapshot of an already authorised event.
     * @return array Independent layout/floor maps with public paths and labels only.
     */
    public function overview(array $snapshot): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval',
            array_column($snapshot['seating']['plans'] ?? [], 'plan_id')))));
        if (!$ids) {
            return [];
        }
        $plans = $this->db->setQuery('SELECT id, venue_layout_id, geometry FROM #__jem_seat_plans'
            . ' WHERE published = 1 AND id IN (' . implode(',', $ids) . ')')->loadAssocList('id');
        $maps = [];
        foreach ($snapshot['spaces'] ?? [] as $space) {
            foreach ($snapshot['seating']['plans'] ?? [] as $pin) {
                $plan = $plans[(int) $pin['plan_id']] ?? null;
                if (!$plan || (int) $pin['layout_id'] !== (int) ($space['layout']['id'] ?? 0)
                    || (int) $plan['venue_layout_id'] !== (int) $pin['layout_id']) {
                    continue;
                }
                $document = json_decode($plan['geometry'], true) ?: [];
                foreach ($space['capacity_areas'] ?? [] as $area) {
                    if (empty($area['published'])) {
                        continue;
                    }
                    $canvas = $document['areas'][$area['code']] ?? [];
                    $drawing = $canvas['drawing'] ?? [];
                    $floor = (int) ($drawing['floor'] ?? 0);
                    $key = (int) $plan['id'] . ':' . $floor;
                    if (!isset($maps[$key])) {
                        $background = '';
                        if (!empty($document['background'])) {
                            if (!class_exists('JemSeatPlanDrawing')) {
                                require_once JPATH_ADMINISTRATOR . '/components/com_jem/classes/seatplandrawing.class.php';
                            }
                            $background = JemSeatPlanDrawing::backgroundUrl($document['background']);
                        }
                        $maps[$key] = ['label' => (string) ($space['name'] ?? '') . ' / '
                            . (string) ($space['layout']['name'] ?? ''), 'floor' => $floor,
                            'floor_label' => (string) ($drawing['floor_label'] ?? ''),
                            'width' => (float) ($document['width'] ?? 1000),
                            'height' => (float) ($document['height'] ?? 700),
                            'background' => $background, 'areas' => []];
                    }
                    $path = $drawing['overview_path'] ?? [];
                    if (!$path) {
                        $path = array_map(static fn (array $point): array => ['x' => $point[0], 'y' => $point[1]],
                            $canvas['polygon'] ?? []);
                    }
                    $maps[$key]['areas'][] = ['key' => 'area:' . (int) $area['id'],
                        'label' => (string) ($area['name'] ?? ''), 'path' => $path,
                        'colour' => (string) ($area['color'] ?? '#dcebf6')];
                }
            }
        }

        return array_values($maps);
    }

    /**
     * Describe one sector for a viewer already authorised to see the event.
     * Registration identity and reserved entitlement must come from the server, never the request.
     * @param int $eventId Authorised event identifier.
     * @param array $snapshot Stored event snapshot.
     * @param string $areaKey Sector selected by the visitor.
     * @param int $registrationId Current viewer's registration, or zero.
     * @param bool $reserved Whether the viewer holds a reserved invitation.
     * @return array Geometry and public seat states without registration or user identifiers.
     */
    public function sector(int $eventId, array $snapshot, string $areaKey, int $registrationId = 0, bool $reserved = false): array
    {
        $seats = $this->inventory($eventId, $snapshot, $areaKey);
        $geometry = ['width' => 1000, 'height' => 700];
        $appearance = [];
        foreach ($snapshot['spaces'] ?? [] as $space) {
            foreach ($space['capacity_areas'] ?? [] as $area) {
                if ('area:' . (int) $area['id'] !== $areaKey || empty($area['published'])) {
                    continue;
                }
                foreach ($snapshot['seating']['plans'] ?? [] as $plan) {
                    if ((int) $plan['layout_id'] !== (int) $space['layout']['id']) {
                        continue;
                    }
                    $document = $this->db->setQuery('SELECT geometry FROM #__jem_seat_plans WHERE published = 1 AND id = '
                        . (int) $plan['plan_id'])->loadResult();
                    $document = json_decode((string) $document, true);
                    $canvas = $document['areas'][$area['code']] ?? [];
                    $background = '';
                    if (!empty($canvas['background'])) {
                        if (!class_exists('JemSeatPlanDrawing')) {
                            require_once JPATH_ADMINISTRATOR . '/components/com_jem/classes/seatplandrawing.class.php';
                        }
                        $background = JemSeatPlanDrawing::backgroundUrl($canvas['background']);
                    }
                    $geometry = ['width' => (float) ($canvas['width'] ?? 1000), 'height' => (float) ($canvas['height'] ?? 700),
                        'background' => $background,
                        'row_origin' => ($canvas['drawing']['assignment']['rows'] ?? '') === 'concentric'
                            ? ($canvas['drawing']['assignment']['centre'] ?? null) : null,
                        'outline' => $canvas['drawing']['outline'] ?? [], 'objects' => $canvas['drawing']['objects'] ?? [],
                        'floor' => (int) ($canvas['drawing']['floor'] ?? 0), 'floor_label' => $canvas['drawing']['floor_label'] ?? ''];
                    $appearance = $canvas['drawing']['appearance'] ?? [];
                }
            }
        }
        $public = [];
        foreach ($seats as $seat) {
            $own = $registrationId > 0 && (int) $seat['owner'] === $registrationId;
            $available = empty($seat['disabled']) && !empty($seat['counts_capacity'])
                && ((int) $seat['owner'] === 0 || $own) && (bool) $seat['reserved'] === $reserved;
            $state = $own ? 'owned' : (!empty($seat['disabled']) || empty($seat['counts_capacity']) ? 'blocked'
                : ((int) $seat['owner'] > 0 ? 'occupied' : (!empty($seat['reserved']) ? 'reserved' : 'available')));
            $public[] = ['id' => (int) $seat['id'], 'zone' => $seat['zone'], 'row' => $seat['row_label'], 'label' => $seat['seat_label'],
                'type' => $seat['seat_type'], 'x' => (float) $seat['position_x'], 'y' => (float) $seat['position_y'],
                'size' => (float) $seat['seat_size'], 'angle' => (float) ($appearance[$seat['seat_key']]['angle'] ?? 0),
                'width' => (float) ($appearance[$seat['seat_key']]['width'] ?? $seat['seat_size']),
                'height' => (float) ($appearance[$seat['seat_key']]['height'] ?? $seat['seat_size']),
                'symbol' => $appearance[$seat['seat_key']]['symbol'] ?? 'none',
                'restricted_view' => !empty($seat['restricted_view']),
                'fill' => $appearance[$seat['seat_key']]['fill'] ?? '#ffffff',
                'stroke' => $appearance[$seat['seat_key']]['stroke'] ?? '#265b83', 'state' => $state, 'selectable' => $available];
        }

        return ['area' => $areaKey, 'canvas' => $geometry, 'seats' => $public];
    }

    /**
     * Read only the current viewer's seat references for initialising a multi-sector selection.
     * @param int $eventId Authorised event.
     * @param array $snapshot Stored event snapshot.
     * @param int $registrationId Server-resolved viewer registration, never a submitted identifier.
     * @return array Seat IDs and area keys without owner identifiers.
     */
    public function ownedSeats(int $eventId, array $snapshot, int $registrationId): array
    {
        if ($registrationId < 1) {
            return [];
        }
        $areas = [];
        foreach ($snapshot['spaces'] ?? [] as $space) {
            foreach ($space['capacity_areas'] ?? [] as $area) {
                $areas[(int) $space['layout']['id'] . ':' . $area['code']] = 'area:' . (int) $area['id'];
            }
        }
        $rows = $this->db->setQuery('SELECT s.id, s.plan_id, s.seat_key, s.area_code, s.row_label, s.seat_label, s.seat_type, p.venue_layout_id FROM #__jem_event_seats AS e'
            . ' INNER JOIN #__jem_seat_plan_seats AS s ON s.id = e.seat_id'
            . ' INNER JOIN #__jem_seat_plans AS p ON p.id = s.plan_id'
            . ' WHERE e.event_id = ' . $eventId . ' AND e.register_id = ' . $registrationId . ' ORDER BY s.id')->loadAssocList();
        $result = [];
        $restrictedSeats = [];
        $zones = $this->zoneLabels(array_column($rows, 'plan_id'), $restrictedSeats);
        foreach ($rows as $row) {
            $key = (int) $row['venue_layout_id'] . ':' . $row['area_code'];
            if (!isset($areas[$key])) {
                throw new DomainException('COM_JEM_SEATING_INVALID_INVENTORY');
            }
            $position = (int) $row['plan_id'] . ':' . $row['seat_key'];
            $result[] = ['id' => (int) $row['id'], 'type' => $row['seat_type'], 'zone' => $zones[$position] ?? '',
                'area' => $areas[$key], 'row' => $row['row_label'], 'label' => $row['seat_label']]
                + (isset($restrictedSeats[$position]) ? ['restricted_view' => true] : []);
        }

        return $result;
    }

    /**
     * Preserve visible seat references in the existing registration history snapshot.
     * @param array $seats Internal inventory positions.
     * @return array Non-secret labels surviving later removal of the venue or event.
     */
    private static function audit(array $seats): array
    {
        return array_map(static fn (array $seat): array => array_intersect_key($seat,
            array_flip(['id', 'area', 'venue_layout_id', 'area_code', 'zone', 'row_label', 'seat_label', 'seat_type', 'restricted_view'])), $seats);
    }
}
