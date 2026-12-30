<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

require_once __DIR__ . '/registrationidentity.class.php';
require_once __DIR__ . '/registrationtransition.class.php';
require_once __DIR__ . '/ticketpolicy.class.php';

/** Shared cashier/admission writer. All writes lock event then registration. */
final class JemTicketService
{
    private object $db;

    /** @param object $db Joomla database connection. */
    public function __construct(object $db)
    {
        $this->db = $db;
    }

    /** A full cancellation preserves the original order. Only its refundable balance is pending. */
    private function paymentForRevision(object $row, int $paid): array
    {
        $retained = 0;
        if ($paid > 0 && (int) $row->status === -1 && JemTicketPolicy::cents((string) ($row->management_fee_gross ?? '0.00')) > 0) {
            $line = $this->db->setQuery("SELECT line_gross, condition_snapshot FROM #__jem_register_items"
                . ' WHERE register_id=' . (int) $row->id . ' AND registration_revision=' . (int) $row->revision
                . " AND line_kind='management_fee'")->loadObject();
            $policy = json_decode((string) ($line->condition_snapshot ?? ''), true);
            if (!isset($policy['refundable']) || $line->line_gross !== $row->management_fee_gross) {
                throw new DomainException('COM_JEM_TK_SETTLEMENT_REVIEW');
            }
            if (!$policy['refundable']) {
                // Never turn a cancellation into a new debt for an unpaid reservation.
                $retained = min($paid, JemTicketPolicy::cents($line->line_gross));
            }
        }

        return JemTicketPolicy::payment($row, $paid, $retained);
    }

    /**
     * Check a dedicated operation permission, optionally scoped to event categories.
     * @param object $user Current Joomla identity.
     * @param string $action pay or admit.
     * @param array $categories Event category IDs.
     * @return bool Whether this operation is authorised.
     */
    public static function can(object $user, string $action, array $categories = []): bool
    {
        if (!(int) $user->id || !in_array($action, ['pay', 'admit'], true)) {
            return false;
        }
        if (!$categories) {
            return $user->authorise('jem.tickets.' . $action, 'com_jem');
        }
        foreach ($categories as $id) {
            if ($user->authorise('jem.tickets.' . $action, 'com_jem.category.' . (int) $id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Apply the ticket-desk ACL policy to an already validated event.
     * @param object $user Authenticated operator.
     * @param string $action Dedicated pay or admit permission.
     * @param int $eventId Authoritative event ID from the stored reservation.
     * @return bool Permission in the event's current categories, or component scope when uncategorised.
     */
    public function canForEvent(object $user, string $action, int $eventId): bool
    {
        return $eventId > 0 && self::can($user, $action, $this->categories($eventId));
    }

    /** @param int $eventId Event ID. @return int[] Assigned categories. */
    private function categories(int $eventId): array
    {
        return array_map('intval', $this->db->setQuery('SELECT catid FROM #__jem_cats_event_relations WHERE itemid=' . $eventId)->loadColumn());
    }

    /**
     * Find a reservation only in the selected event and within the operator's scope.
     * @param string $reference Opaque locator, never an authorisation credential.
     * @param int $eventId Selected gate/event.
     * @param object $user Current operator.
     * @return array Safe display data and a concurrency version.
     */
    public function lookup(string $reference, int $eventId, object $user): array
    {
        [$event, $row, $rights] = $this->load($reference, $eventId, $user);
        return $this->snapshot($event, $row, $rights, (int) $user->id);
    }

    /**
     * Load event, identity and reservation without leaking unauthorised records.
     * @param string $reference Reservation reference.
     * @param int $eventId Event chosen by the operator.
     * @param object $user Current identity.
     * @param bool $owner Allow the owner to download their own PDF.
     * @return array Event, reservation and permitted operations.
     */
    private function load(string $reference, int $eventId, object $user, bool $owner = false): array
    {
        if (!(int) $user->id || $eventId < 1 || !JemRegistrationIdentity::isRegistrationReference($reference)) {
            throw new DomainException('COM_JEM_TK_NOT_FOUND');
        }
        $categories = $this->categories($eventId);
        $rights = ['pay' => self::can($user, 'pay', $categories), 'admit' => self::can($user, 'admit', $categories)];
        if (!$owner && !array_filter($rights)) {
            throw new DomainException('JERROR_ALERTNOAUTHOR');
        }
        $db = $this->db;
        $event = $db->setQuery('SELECT id,title,dates,times,published,event_status,locid,venue_snapshot,attribs,datimage,image_path,article_id FROM #__jem_events WHERE id=' . $eventId)->loadObject();
        $row = $db->setQuery('SELECT * FROM #__jem_register WHERE event=' . $eventId . ' AND reference=' . $db->quote($reference))->loadObject();
        $scannedSeat = null;
        if ($event && !$row) {
            $claim = $db->setQuery('SELECT register_id,seat_id FROM #__jem_event_seats WHERE event_id='
                . $eventId . ' AND ticket_reference=' . $db->quote($reference))->loadObject();
            if ($claim) {
                $row = $db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $claim->register_id
                    . ' AND event=' . $eventId)->loadObject();
                $scannedSeat = (int) $claim->seat_id;
            }
        }
        if (!$event || !$row || ($owner && (int) $row->uid !== (int) $user->id && !array_filter($rights))) {
            throw new DomainException('COM_JEM_TK_NOT_FOUND');
        }
        $event->scanned_seat = $scannedSeat;
        $event->lookup_reference = $reference;
        return [$event, $row, $rights];
    }

    /**
     * Read durable collection and admission history for a reservation.
     * @param string $reference Immutable reservation reference.
     * @return array Current accumulated money, places and last operation ID.
     */
    private function ledger(string $reference): array
    {
        $rows = $this->db->setQuery('SELECT * FROM #__jem_ticket_operations WHERE registration_reference='
            . $this->db->quote($reference) . ' ORDER BY id')->loadObjectList();
        $result = ['paid' => 0, 'entered' => 0, 'last' => 0, 'pools' => [], 'history' => [], 'currency' => '', 'seats' => []];
        foreach ($rows as $row) {
            $result['last'] = (int) $row->id;
            if ($row->action === 'payment') {
                if ($result['currency'] !== '' && $result['currency'] !== $row->currency) {
                    throw new DomainException('COM_JEM_TK_CURRENCY_CHANGED');
                }
                $result['currency'] = $row->currency;
                $result['paid'] += JemTicketPolicy::cents($row->amount);
            } else {
                $result['entered'] += (int) $row->quantity;
                foreach (json_decode($row->seat_ids ?? '[]', true, 512, JSON_THROW_ON_ERROR) as $id) {
                    $result['seats'][(string) $id] = true;
                }
                foreach (json_decode($row->allocations, true, 512, JSON_THROW_ON_ERROR) as $pool => $quantity) {
                    $result['pools'][$pool] = ($result['pools'][$pool] ?? 0) + (int) $quantity;
                }
            }
            $result['history'][] = ['action' => $row->action, 'quantity' => (int) $row->quantity,
                'amount' => $row->amount, 'currency' => $row->currency, 'occurred' => $row->occurred,
                'operator' => (int) $row->actor_user_id, 'method' => $row->method];
        }
        $result['history'] = array_slice($result['history'], -20);
        return $result;
    }

    /**
     * Resolve current physical allocations, then commercial pools, then general admission.
     * @param object $row Current reservation revision.
     * @return array Pool labels and reserved quantities.
     */
    private function pools(object $row): array
    {
        $db = $this->db;
        $where = 'register_id=' . (int) $row->id . ' AND registration_revision=' . (int) $row->revision;
        $pools = [];
        foreach ($db->setQuery('SELECT * FROM #__jem_register_capacity_allocations WHERE ' . $where)->loadObjectList() as $area) {
            $key = (int) $area->venue_capacity_area_id ? 'area:' . $area->venue_capacity_area_id : 'layout:' . $area->venue_layout_id;
            $pools[$key] = ['name' => trim($area->space_name . ' / ' . $area->area_name, ' /'), 'quantity' => (int) $area->quantity];
        }
        if (!$pools && $row->pricing_mode !== 'classic') {
            $labels = [];
            foreach ($db->setQuery("SELECT capacity_pool_id,item_name,SUM(quantity) AS quantity FROM #__jem_register_items WHERE "
                . $where . " AND line_kind='admission' GROUP BY capacity_pool_id,item_name ORDER BY MIN(id)")->loadObjectList() as $line) {
                $key = 'pool:' . (int) $line->capacity_pool_id;
                $pools[$key] = $pools[$key] ?? ['name' => $line->item_name, 'quantity' => 0];
                $pools[$key]['quantity'] += (int) $line->quantity;
                $labels[$key][] = (int) $line->quantity . '× ' . $line->item_name;
            }
            // Preserve single-type labels; mixed tariffs still share one admission pool.
            foreach ($labels as $key => $names) {
                if (count($names) > 1) {
                    $pools[$key]['name'] = implode(', ', $names);
                }
            }
        }
        return $pools ?: ['general' => ['name' => 'COM_JEM_TK_GENERAL', 'quantity' => (int) $row->places]];
    }

    /**
     * Read seat labels only after the reservation holder/operator has been authorised.
     * @param object $event Stored event, including its immutable venue snapshot.
     * @param object $row Authorised reservation.
     * @return array Room, area, row and seat references; no other holders or credentials.
     */
    private function seatReferences(object $event, object $row): array
    {
        $snapshot = json_decode((string) ($event->venue_snapshot ?? ''), true);
        if (($snapshot['seating']['schema'] ?? '') !== 'jem-event-seating/v1') {
            return [];
        }
        $names = [];
        foreach ($snapshot['spaces'] ?? [] as $space) {
            foreach ($space['capacity_areas'] ?? [] as $area) {
                $names[(int) $space['layout']['id'] . ':' . $area['code']] = [
                    'room' => (string) $space['name'], 'area' => (string) $area['name'],
                    'pool' => 'area:' . (int) $area['id'],
                ];
            }
        }
        $seats = $this->db->setQuery('SELECT s.id, e.ticket_reference, s.plan_id, s.seat_key, p.venue_layout_id, s.area_code, s.row_label, s.seat_label, s.seat_type'
            . ' FROM #__jem_event_seats AS e INNER JOIN #__jem_seat_plan_seats AS s ON s.id=e.seat_id'
            . ' INNER JOIN #__jem_seat_plans AS p ON p.id=s.plan_id WHERE e.event_id=' . (int) $event->id
            . ' AND e.register_id=' . (int) $row->id . ' ORDER BY p.venue_layout_id, s.area_code, s.id')->loadAssocList();
        // Existing beta claims receive a stable code once; concurrent readers cannot replace it.
        $prefix = null;
        foreach ($seats as &$seat) {
            if (empty($seat['ticket_reference'])) {
                $country = preg_match('/^[A-Z]{3}[0-9]+$/D', (string) ($row->reference ?? ''))
                    ? substr($row->reference, 1, 2) : 'ZZ';
                $prefix ??= JemRegistrationIdentity::configuredPrefix($this->db);
                $candidate = JemRegistrationIdentity::generateEventRegistrationReference((int) $event->id, $prefix, $country);
                $where = 'event_id=' . (int) $event->id . ' AND register_id=' . (int) $row->id . ' AND seat_id=' . (int) $seat['id'];
                $this->db->setQuery('UPDATE #__jem_event_seats SET ticket_reference=' . $this->db->quote($candidate)
                    . ' WHERE ' . $where . ' AND ticket_reference IS NULL')->execute();
                $seat['ticket_reference'] = $this->db->setQuery('SELECT ticket_reference FROM #__jem_event_seats WHERE ' . $where)->loadResult();
            }
        }
        unset($seat);
        require_once __DIR__ . '/eventseating.class.php';
        $zones = (new JemEventSeating($this->db))->zoneLabels(array_column($seats, 'plan_id'));
        return array_map(static function (array $seat) use ($names, $zones): array {
            $name = $names[(int) $seat['venue_layout_id'] . ':' . $seat['area_code']] ?? ['room' => '', 'area' => $seat['area_code']];
            return $name + ['id' => (string) $seat['id'], 'reference' => (string) $seat['ticket_reference'], 'zone' => $zones[(int) $seat['plan_id'] . ':' . $seat['seat_key']] ?? '', 'row' => $seat['row_label'], 'seat' => $seat['seat_label'], 'type' => $seat['seat_type']];
        }, $seats);
    }

    /**
     * Compose lookup data from the live registration and append-only operations.
     * @param object $event Current event.
     * @param object $row Current reservation.
     * @param array $rights Operator permissions.
     * @param int|null $viewerId Viewing identity, including zero for an external invitation.
     * @param string $languageTag Recipient language, or empty for the current request.
     * @return array Locator, monetary state, allocations and audit information.
     */
    private function snapshot(object $event, object $row, array $rights, ?int $viewerId = null, string $languageTag = ''): array
    {
        $ledger = $this->ledger($row->reference);
        if ($ledger['paid'] && $ledger['currency'] !== $row->currency) {
            throw new DomainException('COM_JEM_TK_CURRENCY_CHANGED');
        }
        if (!$ledger['paid'] && !in_array($row->payment_state, [null, '', 'free', 'unpaid'], true)) {
            throw new DomainException('COM_JEM_TK_SETTLEMENT_REVIEW');
        }
        $payment = $this->paymentForRevision($row, $ledger['paid']);
        $pools = $this->pools($row);
        foreach ($pools as $key => &$pool) {
            $pool['entered'] = $ledger['pools'][$key] ?? 0;
            $pool['remaining'] = max(0, min($pool['quantity'] - $pool['entered'], (int) $row->places - $ledger['entered']));
        }
        unset($pool);
        $seats = $this->seatReferences($event, $row);
        foreach ($seats as &$seat) {
            $seat['entered'] = isset($ledger['seats'][$seat['id']]);
        }
        unset($seat);
        $venue = (int) ($event->locid ?? 0) > 0 ? $this->db->setQuery(
            'SELECT venue,street,postalCode,city,country FROM #__jem_venues WHERE id=' . (int) $event->locid)->loadAssoc() : [];
        $items = $row->pricing_mode === 'classic' ? [] : $this->db->setQuery(
            'SELECT * FROM #__jem_register_items WHERE register_id=' . (int) $row->id
            . ' AND registration_revision=' . (int) $row->revision . ' ORDER BY line_number')->loadAssocList();
        $seatItems = [];
        foreach ($items as $item) {
            $conditions = json_decode((string) ($item['condition_snapshot'] ?? ''), true) ?: [];
            foreach ($conditions['seat_ids'] ?? [] as $id) {
                $seatItems[(int) $id] = ['ticket_type' => $item['item_name'], 'price' => $item['unit_gross']];
            }
        }
        foreach ($seats as &$seat) {
            $seat += $seatItems[(int) $seat['id']] ?? [];
        }
        unset($seat);
        $attribs = json_decode((string) ($event->attribs ?? ''), true) ?: [];
        // Old count-only admission cannot truthfully identify which physical seats entered.
        $unmappedAdmission = $seats && $ledger['entered'] > count($ledger['seats']);
        return ['reference' => $row->reference, 'lookup_reference' => $event->lookup_reference ?? $row->reference,
            'scanned_seat' => $event->scanned_seat ?? null,
            'qr_mode' => ($attribs['ticket_qr_mode'] ?? '') === 'seats' && count($seats) === (int) $row->places ? 'seats' : 'reservation',
            'venue' => $venue ?: [], 'image' => ['name' => $event->datimage ?? '', 'path' => $event->image_path ?? ''],
            'items' => $items, 'total' => $row->grand_total, 'event_id' => (int) $event->id,
            'event' => empty($event->article_id) ? $event->title : JemHelper::getEventDisplayTitle($event, $languageTag, $viewerId),
            'date' => $event->dates, 'time' => $event->times, 'places' => (int) $row->places,
            'confirmed' => (int) $row->status === 1 && !(int) $row->waiting,
            'event_open' => (int) $event->published === 1 && !in_array($event->event_status, ['cancelled', 'postponed'], true),
            'holder' => empty($row->uid) && !empty($row->guest_name) ? (string) $row->guest_name
                : (string) $this->db->setQuery('SELECT name FROM #__users WHERE id=' . (int) $row->uid)->loadResult(),
            'currency' => $row->currency, 'payment' => $payment, 'entered' => $ledger['entered'],
            'remaining' => max(0, (int) $row->places - $ledger['entered']), 'pools' => $pools, 'rights' => $rights,
            'seats' => $seats,
            'blocked' => $unmappedAdmission ? 'COM_JEM_TK_SEATS_REVIEW'
                : JemTicketPolicy::blocked($event, $row, $payment, $ledger['entered']),
            'version' => (int) $row->revision . ':' . $ledger['last'], 'history' => $ledger['history'],
            'operation' => JemRegistrationIdentity::generateOperationReference()];
    }

    /**
     * Record collection or admission exactly once, with authoritative validation.
     * @param string $action payment or admission.
     * @param array $input Submitted locator, event, version, operation and operation details.
     * @param object $user Authenticated operator.
     * @return array Updated lookup data, including duplicate acknowledgement.
     */
    public function execute(string $action, array $input, object $user): array
    {
        if (!in_array($action, ['payment', 'admission'], true)
            || !JemRegistrationIdentity::isOperationReference($input['operation'] ?? '')) {
            throw new DomainException('COM_JEM_TK_INVALID_OPERATION');
        }
        $reference = (string) ($input['reference'] ?? '');
        $eventId = (int) ($input['event_id'] ?? 0);
        $permission = $action === 'payment' ? 'pay' : 'admit';
        $canonical = ['action' => $action, 'event' => $eventId, 'reference' => $reference,
            'quantity' => $input['quantity'] ?? '', 'pool' => $input['pool'] ?? '',
            'amount' => $input['amount'] ?? '', 'currency' => $input['currency'] ?? '',
            'method' => $input['method'] ?? '', 'receipt' => $input['receipt'] ?? ''];
        if (($input['seats'] ?? '') !== '') {
            $canonical['seats'] = $input['seats'];
        }
        $fingerprint = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
        // Authorise before acquiring locks; recheck after locking against current categories.
        [, $initial] = $this->load($reference, $eventId, $user);
        $reservationReference = (string) $initial->reference;
        $db = $this->db;
        $db->transactionStart();
        try {
            $db->setQuery('SELECT id FROM #__jem_events WHERE id=' . $eventId . ' FOR UPDATE')->loadResult();
            $db->setQuery('SELECT id FROM #__jem_register WHERE event=' . $eventId . ' AND reference=' . $db->quote($reservationReference) . ' FOR UPDATE')->loadResult();
            [$event, $row, $rights] = $this->load($reference, $eventId, $user);
            if (!$rights[$permission]) {
                throw new DomainException('JERROR_ALERTNOAUTHOR');
            }
            $prior = $db->setQuery('SELECT * FROM #__jem_ticket_operations WHERE operation_reference=' . $db->quote($input['operation']))->loadObject();
            $snapshot = $this->snapshot($event, $row, $rights, (int) $user->id);
            if ($prior) {
                if ($prior->fingerprint !== $fingerprint || (int) $prior->actor_user_id !== (int) $user->id) {
                    throw new DomainException('COM_JEM_TK_INVALID_OPERATION');
                }
                $db->transactionCommit();
                return $snapshot + ['duplicate' => true];
            }
            if (($input['version'] ?? '') !== $snapshot['version']) {
                throw new DomainException('COM_JEM_TK_STALE');
            }
            if (!$snapshot['event_open'] || !$snapshot['confirmed']) {
                throw new DomainException('COM_JEM_TK_NOT_CONFIRMED');
            }
            $operation = (object) ['operation_reference' => $input['operation'], 'fingerprint' => $fingerprint,
                'registration_id' => (int) $row->id, 'registration_reference' => $row->reference,
                'registration_revision' => (int) $row->revision, 'event_id' => $eventId, 'event_title' => $event->title,
                'action' => $action, 'quantity' => 0, 'allocations' => '{}', 'amount' => null,
                'currency' => '', 'method' => '', 'external_reference' => '', 'actor_user_id' => (int) $user->id,
                'occurred' => gmdate('Y-m-d H:i:s')];
            if ($action === 'payment') {
                $amount = JemTicketPolicy::cents((string) ($input['amount'] ?? ''));
                if ($amount < 1 || $snapshot['payment']['due'] !== $amount || ($input['currency'] ?? '') !== $row->currency
                    || !in_array($input['method'] ?? '', ['cash', 'bank_transfer'], true)) {
                    throw new DomainException('COM_JEM_TK_INVALID_AMOUNT');
                }
                $receipt = trim((string) ($input['receipt'] ?? ''));
                if (strlen($receipt) > 255 || preg_match('/[\x00-\x1f\x7f]/', $receipt)
                    || ($input['method'] === 'bank_transfer' && $receipt === '')) {
                    throw new DomainException('COM_JEM_TK_RECEIPT_REQUIRED');
                }
                $operation->amount = JemTicketPolicy::money($amount);
                $operation->currency = $row->currency;
                $operation->method = $input['method'];
                $operation->external_reference = $receipt;
            } else {
                if ($snapshot['blocked'] !== '') {
                    throw new DomainException($snapshot['blocked']);
                }
                $raw = (string) ($input['quantity'] ?? '');
                $pool = (string) ($input['pool'] ?? '');
                if (!preg_match('/^[1-9][0-9]{0,7}$/D', $raw) || !isset($snapshot['pools'][$pool])
                    || (int) $raw > $snapshot['pools'][$pool]['remaining'] || (int) $raw > $snapshot['remaining']) {
                    throw new DomainException('COM_JEM_TK_INVALID_QUANTITY');
                }
                if ($snapshot['seats']) {
                    $selected = self::admissionSeats((string) ($input['seats'] ?? ''), $snapshot['seats'], $pool, (int) $raw);
                    if (!empty($snapshot['scanned_seat']) && $selected !== [(string) $snapshot['scanned_seat']]) {
                        throw new DomainException('COM_JEM_TK_SEATS_REQUIRED');
                    }
                    $operation->seat_ids = json_encode($selected, JSON_THROW_ON_ERROR);
                }
                $operation->quantity = (int) $raw;
                $operation->allocations = json_encode([$pool => (int) $raw], JSON_THROW_ON_ERROR);
            }
            $db->insertObject('#__jem_ticket_operations', $operation);
            if ($action === 'payment') {
                $db->setQuery('UPDATE #__jem_register SET payment_state=' . $db->quote('paid')
                    . ', external_payment_reference=' . $db->quote($operation->external_reference)
                    . ' WHERE id=' . (int) $row->id)->execute();
            }
            $result = $this->snapshot($event, $row, $rights, (int) $user->id);
            $db->transactionCommit();
            return $result + ['duplicate' => false];
        } catch (Throwable $error) {
            $db->transactionRollback();
            throw $error;
        }
    }

    /**
     * Validate a reduction without releasing any admission already recorded.
     * Called before review and again with the event/registration locked at commit.
     * @param object $before Current reservation identity.
     * @param object $after Proposed remaining reservation.
     * @param array|null $seats Exact retained numbered seats, or null for quantity-only admission.
     * @param array $areas Remaining physical area quantities, keyed by area/layout identity.
     * @param array $lines Remaining commercial lines for events without physical areas.
     * @return void
     */
    public function assertCancellationAdmissions(object $before, object $after, ?array $seats, array $areas, array $lines): void
    {
        $ledger = $this->ledger($before->reference);
        if (!$ledger['entered']) {
            return;
        }
        $remaining = JemRegistrationTransition::activePlaces($after);
        if ((int) $before->uid !== (int) $after->uid || $remaining < $ledger['entered']
            || $remaining >= JemRegistrationTransition::activePlaces($before)) {
            throw new DomainException('COM_JEM_TK_ADMITTED_LOCKED');
        }
        if ($seats !== null) {
            // A legacy admission without exact seat IDs cannot safely identify a cancellable seat.
            if (count($ledger['seats']) !== $ledger['entered']
                || array_diff(array_keys($ledger['seats']), $seats)) {
                throw new DomainException('COM_JEM_TK_ADMITTED_LOCKED');
            }
        } elseif ($ledger['seats']) {
            throw new DomainException('COM_JEM_TK_ADMITTED_LOCKED');
        }
        $pools = $areas;
        if (!$pools) {
            foreach ($lines as $line) {
                $line = (array) $line;
                if (($line['line_kind'] ?? '') === 'admission') {
                    $key = 'pool:' . (int) ($line['capacity_pool_id'] ?? 0);
                    $pools[$key] = ($pools[$key] ?? 0) + (int) $line['quantity'];
                }
            }
        }
        $pools = $pools ?: ['general' => $remaining];
        foreach ($ledger['pools'] as $pool => $used) {
            if ((int) ($pools[$pool] ?? 0) < $used) {
                throw new DomainException('COM_JEM_TK_ADMITTED_LOCKED');
            }
        }
    }

    /**
     * Validate exact seats against the locked reservation, never client labels or quantities alone.
     * @param string $json Submitted array of physical seat IDs.
     * @param array $seats Authorised current seat assignments and admission state.
     * @param string $pool Selected capacity area.
     * @param int $quantity Number of people being admitted.
     * @return array Unique seat ID strings for the immutable operation record.
     */
    private static function admissionSeats(string $json, array $seats, string $pool, int $quantity): array
    {
        if (strlen($json) > 400000) {
            throw new DomainException('COM_JEM_TK_SEATS_REQUIRED');
        }
        try {
            $selected = json_decode($json, false, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DomainException('COM_JEM_TK_SEATS_REQUIRED');
        }
        if (!is_array($selected) || !array_is_list($selected) || count($selected) !== $quantity) {
            throw new DomainException('COM_JEM_TK_SEATS_REQUIRED');
        }
        $available = [];
        foreach ($seats as $seat) {
            if (!$seat['entered'] && $seat['pool'] === $pool) {
                $available[$seat['id']] = true;
            }
        }
        $ids = [];
        foreach ($selected as $id) {
            if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || !isset($available[(string) $id]) || isset($ids[(string) $id])) {
                throw new DomainException('COM_JEM_TK_SEATS_REQUIRED');
            }
            $ids[(string) $id] = (string) $id;
        }
        return array_values($ids);
    }

    /**
     * Keep real settlement history across booking edits; do not invent a refund.
     * Called by the registration writer while it owns event and registration locks.
     * @param object $before Existing reservation.
     * @param object $after Proposed reservation.
     * @param object|null $attendeeOperator Authenticated staff member editing attendance, when applicable.
     * @return void
     */
    public function reconcile(object $before, object $after, ?object $attendeeOperator = null): void
    {
        $ledger = $this->ledger($before->reference);
        $staffChange = $attendeeOperator !== null
            && (JemRegistrationTransition::logicalStatus($before) !== JemRegistrationTransition::logicalStatus($after)
                || (int) $before->places !== (int) $after->places);
        if ($staffChange && !$ledger['paid'] && in_array($before->payment_state ?? '', ['paid', 'refund_pending'], true)) {
            throw new DomainException('COM_JEM_TK_SETTLEMENT_REVIEW');
        }
        if (!$ledger['paid'] && !$ledger['entered']) {
            return;
        }
        if ((int) $before->uid !== (int) $after->uid || ($ledger['paid'] && $before->currency !== $after->currency)) {
            throw new DomainException('COM_JEM_TK_IDENTITY_LOCKED');
        }
        // Recorded admissions cannot be released by any reservation writer.
        // Cancellation deadlines and stricter seat/area checks still apply separately.
        if ($ledger['entered'] > JemRegistrationTransition::activePlaces($after)) {
            throw new DomainException('COM_JEM_TK_ADMITTED_LOCKED');
        }
        if ($ledger['paid']) {
            $previous = $this->paymentForRevision($before, $ledger['paid']);
            $next = $this->paymentForRevision($after, $ledger['paid']);
            if ($attendeeOperator !== null && ($staffChange || $previous['total'] !== $next['total'])
                && !$this->canForEvent($attendeeOperator, 'pay', (int) $before->event)) {
                throw new DomainException('COM_JEM_TK_PAID_CHANGE_PERMISSION');
            }
            if (((int) $before->status === -1 && (int) $after->status !== -1)
                || ($previous['refund'] > 0 && $next['total'] > $previous['total'])) {
                // No refund settlement workflow exists yet; do not recycle possibly refunded money.
                throw new DomainException('COM_JEM_TK_SETTLEMENT_REVIEW');
            }
            $after->payment_state = $next['state'];
            $after->external_payment_reference = $before->external_payment_reference;
        }
    }

    /**
     * Render data for a holder already authorised by the invitation capability/session.
     * This method is internal; controllers must never accept an arbitrary ID as authority.
     * @param object $row Authorised stored registration.
     * @param string $languageTag Recipient language, or empty for the current request.
     * @return array Current PDF data.
     */
    public function invitationDocument(object $row, string $languageTag = ''): array
    {
        if (empty($row->invitation_key) || (int) $row->status !== 1 || !empty($row->waiting)) {
            throw new DomainException('COM_JEM_TK_NOT_CONFIRMED');
        }
        $event = $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=' . (int) $row->event)->loadObject();
        if (!$event) {
            throw new DomainException('COM_JEM_TK_NOT_FOUND');
        }
        return $this->snapshot($event, $row, ['pay' => false, 'admit' => false], (int) $row->uid, $languageTag);
    }

    /**
     * Load the current documents for the verified guest and reservation revision.
     * @param object $row Stored reservation returned by the guest booking or notification workflow.
     * @param string $languageTag Recipient language, or empty for the current request.
     * @return array Private data for the reservation and admission PDFs.
     */
    public function guestBookingDocument(object $row, string $languageTag = ''): array
    {
        // The writer returns only changed fields. Read the committed defaults and payment state.
        $stored = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $row->id
            . ' AND event=' . (int) $row->event . ' AND uid IS NULL AND guest_verified_at IS NOT NULL')->loadObject();
        if (!$stored || (int) $stored->status !== 1 || !empty($stored->waiting) || (int) $stored->revision !== (int) $row->revision
            || strcasecmp((string) $stored->guest_email, (string) $row->guest_email) !== 0) {
            throw new DomainException('COM_JEM_TK_NOT_CONFIRMED');
        }
        $event = $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=' . (int) $stored->event)->loadObject();
        if (!$event) {
            throw new DomainException('COM_JEM_TK_NOT_FOUND');
        }
        return $this->snapshot($event, $stored, ['pay' => false, 'admit' => false], 0, $languageTag);
    }

    /**
     * Load private PDF data for an authenticated owner or authorised operator.
     * @param string $reference Reservation locator. @param int $eventId Event ID.
     * @param object $user Current identity.
     * @param string $languageTag Recipient language, or empty for the current request.
     * @return array Safe PDF snapshot.
     */
    public function document(string $reference, int $eventId, object $user, string $languageTag = ''): array
    {
        [$event, $row, $rights] = $this->load($reference, $eventId, $user, true);
        if ((int) $row->status !== 1 || (int) $row->waiting) {
            throw new DomainException('COM_JEM_TK_NOT_CONFIRMED');
        }
        return $this->snapshot($event, $row, $rights, (int) $user->id, $languageTag);
    }
}
