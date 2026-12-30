<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

require_once __DIR__ . '/pricedregistration.class.php';
require_once __DIR__ . '/eventseating.class.php';
require_once __DIR__ . '/registrationcomment.class.php';
require_once __DIR__ . '/seattariffs.class.php';

/** Reviewed public orders use the existing commercial writer, never a quantity-only save. */
final class JemFrontendOrder
{
    /** @param mixed $db Joomla database connection. */
    public function __construct(private readonly mixed $db)
    {
    }

    /**
     * List currently published prices visible to the actual booking holder.
     * The quote engine repeats all eligibility, quantity and inventory checks.
     * @param int $eventId Viewable event. @param object $user Actual identity.
     * @return array Eligible selector options, without other users' booking data.
     */
    public function options(int $eventId, object $user): array
    {
        $levels = array_map('intval', $user->getAuthorisedViewLevels());
        $groups = array_map('intval', $user->getAuthorisedGroups());
        $now = $this->db->quote(gmdate('Y-m-d H:i:s'));
        $query = $this->db->getQuery(true)->select(['p.id', 'p.name', 'p.min_quantity', 'p.max_quantity', 'p.amount', 'p.is_default', 'p.user_group_id', 'p.min_age', 'p.max_age', 'p.verification_mode',
            'p.view_rule', 'p.tax_rate_id', 'e.currency', 'e.prices_include_tax', 'e.management_fee_value', 'e.management_fee_refundable',
            'cp.venue_capacity_area_id', 'cp.venue_layout_id', 'cp.name AS area_name'])
            ->from('#__jem_event_prices AS p')->join('LEFT', '#__jem_capacity_pools AS cp ON cp.id=p.capacity_pool_id AND cp.event_id=p.event_id')
            ->join('INNER', '#__jem_events AS e ON e.id=p.event_id')
            ->where('p.event_id=' . $eventId)->where('p.published=1')
            ->where('(p.access_level_id IS NULL OR p.access_level_id=0 OR p.access_level_id IN (' . implode(',', $levels ?: [0]) . '))')
            ->where('(p.user_group_id IS NULL OR p.user_group_id=0 OR p.user_group_id IN (' . implode(',', $groups ?: [0]) . '))')
            ->where('(p.available_from IS NULL OR p.available_from <= ' . $now . ')')
            ->where('(p.available_until IS NULL OR p.available_until >= ' . $now . ')')->order('p.ordering,p.id');
        $options = (array) $this->db->setQuery($query)->loadAssocList();
        $taxes = (new JemPricingQuoteService($this->db))->selectorTaxes($eventId, array_column($options, 'tax_rate_id'));
        $options = array_values(array_filter($options, static fn (array $option): bool => isset($taxes[$option['tax_rate_id']])));
        foreach ($options as &$option) {
            $rate = $taxes[$option['tax_rate_id']];
            $tax = new JemTaxPolicy((string) $rate['tax_type'], (string) $rate['rate'], (int) $option['prices_include_tax'] === 1);
            $option['unit_gross'] = JemTaxCalculator::calculate(
                JemMoney::fromDecimal((string) $option['amount'], (string) $option['currency']), $tax, 1
            )->unitGross->decimal();
            unset($option['amount'], $option['tax_rate_id'], $option['prices_include_tax']);
        }
        unset($option);
        return $options;
    }

    /**
     * Prepare authoritative amounts and exact seats without reserving anything.
     * @param object $event Authorised event. @param object $user Actual identity.
     * @param array $input Price quantities, optional seat IDs and comment.
     * @param JemPricingQuoteContext|null $desk Trusted cashier context; never accepted directly from HTTP input.
     * @return array Server-owned review, to retain in the user's session.
     */
    public function preview(object $event, object $user, array $input, ?JemPricingQuoteContext $desk = null): array
    {
        $registration = $desk ? null : $this->renewableRegistration($event, (int) $user->id);
        $prices = $input['prices'] ?? [];
        if (!is_array($prices) || count($prices) > 200) {
            throw new InvalidArgumentException('COM_JEM_PRICED_REGISTRATION_SELECTION_REQUIRED');
        }
        $selections = [];
        foreach ($prices as $id => $quantity) {
            if (!preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $quantity)
                || strlen((string) $id) > 9 || strlen((string) $quantity) > 6) {
                throw new InvalidArgumentException('COM_JEM_PRICED_REGISTRATION_SELECTION_REQUIRED');
            }
            if ((int) $quantity > 0) {
                $selections[] = ['event_price_id' => (int) $id, 'quantity' => (int) $quantity];
            }
        }
        $this->assertExtension($registration, $selections);
        $seats = null;
        if (array_key_exists('seats', $input)) {
            if (!is_string($input['seats']) || strlen($input['seats']) > 400000) {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $seats = json_decode($input['seats'], true, 2, JSON_THROW_ON_ERROR);
            if (!is_array($seats) || !array_is_list($seats) || count($seats) > 20000) {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
        }
        $service = new JemPricedRegistrationService($this->db);
        $context = $desk ?? JemPricingQuoteContext::fromIdentity($user, (int) $event->pricing_revision, (int) ($registration->id ?? 0));
        $quote = $service->quote((int) $event->id, $selections, $context);
        $after = (object) ['id' => (int) ($registration->id ?? 0), 'status' => 1, 'waiting' => $quote['inventory_state'] === 'waiting_list' ? 1 : 0,
            'places' => $quote['quantity']];
        $areaRows = [];
        foreach ($service->quoteCapacityAllocations($quote) as $key => $quantity) {
            $areaRows[] = ['venue_capacity_area_id' => (int) substr($key, 5), 'quantity' => $quantity];
        }
        $seating = (new JemEventSeating($this->db))->prepare($event, $registration, $after,
            $areaRows, $seats !== null ? ['seatSelection' => $seats] : []);
        if ($seating !== null && !$after->waiting) {
            $seats = $seating['ids'];
        }
        $seatPrices = array_key_exists('seat_prices', $input) ? JemSeatTariffs::parse($input['seat_prices']) : null;
        if ($seatPrices !== null && ($seats === null || $after->waiting || $seating === null)) {
            throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
        }
        if ($seating !== null && !$after->waiting) {
            $items = JemSeatTariffs::bind($service->quoteItems($quote), $seating['after'],
                JemSeatTariffs::areas($this->db, (int) $event->id), $seatPrices);
            $seatPrices = JemSeatTariffs::mapping($items);
            $byPrice = array_column($quote['lines'], null, 'event_price_id');
            foreach ($seating['after'] as &$seat) {
                $line = $byPrice[$seatPrices[(int) $seat['id']]];
                $seat['ticket_type'] = $line['name'];
                $seat['unit_gross'] = $line['unit_gross'];
            }
            unset($seat);
        }
        if ($registration && (int) $registration->status === 1 && $seating !== null) {
            $owned = (new JemEventSeating($this->db))->ownedSeats((int) $event->id,
                json_decode($event->venue_snapshot, true), (int) $registration->id);
            if (array_diff(array_column($owned, 'id'), $seating['ids'])) {
                throw new DomainException('COM_JEM_ORDER_EXTENSION_ONLY');
            }
            $current = $this->existingOrder($event, $registration);
            foreach ($current['seats'] as $id => $price) {
                if (($seatPrices[$id] ?? 0) !== $price) {
                    throw new DomainException('COM_JEM_ORDER_EXTENSION_ONLY');
                }
            }
        }
        // A waiting order has no assigned seat; never promise the selected positions.
        return ['event' => (int) $event->id, 'uid' => (int) $user->id, 'created' => time(),
            'operation' => JemRegistrationIdentity::generateOperationReference(), 'selections' => $selections,
            'registration_id' => (int) ($registration->id ?? 0), 'registration_revision' => (int) ($registration->revision ?? 0),
            'seats' => $seats, 'seat_prices' => $seatPrices, 'seating' => $seating, 'quote' => $quote,
            'comment' => JemRegistrationComment::normalise($input['comment'] ?? '')];
    }

    /**
     * Confirm only server-retained review data, with current prices and locked inventory.
     * @param object $event Fresh authorised event. @param object $user Actual identity.
     * @param array $review Session-owned review. @return object Committed writer result.
     */
    public function confirm(object $event, object $user, array $review): object
    {
        if (($review['event'] ?? 0) !== (int) $event->id || ($review['uid'] ?? 0) !== (int) $user->id
            || (int) ($review['created'] ?? 0) < time() - 900) {
            throw new RuntimeException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
        $registration = $this->renewableRegistration($event, (int) $user->id);
        if ((int) ($registration->id ?? 0) !== (int) ($review['registration_id'] ?? 0)
            || (int) ($registration->revision ?? 0) !== (int) ($review['registration_revision'] ?? 0)) {
            throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
        $context = JemPricingQuoteContext::fromIdentity($user, (int) $review['quote']['pricing_revision'], (int) ($registration->id ?? 0));
        $options = ['actorId' => (int) $user->id, 'source' => 'site.event.priced_order',
            'respectPlaces' => true, 'allowWaiting' => true,
            'expectedRevision' => (int) ($review['registration_revision'] ?? 0),
            'expectedInventoryState' => $review['quote']['inventory_state']];
        if ($review['seats'] !== null) {
            $options['seatSelection'] = $review['seats'];
            $options['seatPriceSelection'] = $review['seat_prices'] ?? null;
        }
        return (new JemPricedRegistrationService($this->db))->confirm((int) $event->id,
            $review['selections'], $context, $review['quote']['quote_fingerprint'], $review['operation'],
            ['comment' => $review['comment']], $options);
    }

    /**
     * Provide the holder's current quantities and exact tariffs for an additive order.
     * @param object $event Authorised event. @param object|null $row Owned registration.
     * @return array Immutable defaults for existing entries, never another holder's information.
     */
    public function existingOrder(object $event, ?object $row): array
    {
        $result = ['quantities' => [], 'seats' => [], 'prices' => []];
        if (!$row || (int) $row->status !== 1 || !empty($row->waiting)) {
            return $result;
        }
        $items = $this->db->setQuery('SELECT * FROM #__jem_register_items WHERE register_id='
            . (int) $row->id . ' AND registration_revision=' . (int) $row->revision . ' ORDER BY line_number')->loadObjectList();
        foreach ($items as $item) {
            if ($item->line_kind === 'management_fee') {
                $result['fee'] = (string) $item->unit_gross;
                $result['fee_units'] = (int) $item->quantity;
                $policy = json_decode((string) $item->condition_snapshot, true);
                $result['fee_refundable'] = !empty($policy['refundable']);
            }
            if ($item->line_kind === 'admission') {
                $result['quantities'][(int) $item->event_price_id] = (int) $item->quantity;
                $result['prices'][(int) $item->event_price_id] = (string) $item->unit_gross;
            }
        }
        $snapshot = json_decode((string) ($event->venue_snapshot ?? ''), true) ?: [];
        if (($snapshot['seating']['schema'] ?? '') === 'jem-event-seating/v1') {
            $owned = (new JemEventSeating($this->db))->ownedSeats((int) $event->id, $snapshot, (int) $row->id);
            $result['seats'] = JemSeatTariffs::mapping(JemSeatTariffs::bind($items, $owned,
                JemSeatTariffs::areas($this->db, (int) $event->id)));
        }
        return $result;
    }

    /** @param object|null $row Owned registration. @param array $selections Complete reviewed quantities. @return void Reject reductions through the add-only form. */
    private function assertExtension(?object $row, array $selections): void
    {
        if (!$row || (int) $row->status !== 1) {
            return;
        }
        $quantities = array_column($selections, 'quantity', 'event_price_id');
        $items = $this->db->setQuery('SELECT event_price_id,quantity FROM #__jem_register_items WHERE register_id='
            . (int) $row->id . ' AND registration_revision=' . (int) $row->revision . " AND line_kind='admission'")->loadObjectList();
        foreach ($items as $item) {
            if (($quantities[(int) $item->event_price_id] ?? 0) < (int) $item->quantity) {
                throw new DomainException('COM_JEM_ORDER_EXTENSION_ONLY');
            }
        }
        if (array_sum($quantities) <= (int) $row->places) {
            throw new DomainException('COM_JEM_ORDER_EXTENSION_ONLY');
        }
    }

    /**
     * Allow a fresh quote for a cancelled or declined public response; preserve invitations and settlement review.
     * @param object $event Current event. @param int $uid Actual holder. @return object|null Inactive response, if any.
     */
    private function renewableRegistration(object $event, int $uid): ?object
    {
        if ($uid < 1 || !in_array((string) ($event->pricing_mode ?? ''), ['single', 'multiple', 'priced'], true)) {
            throw new DomainException('JERROR_ALERTNOAUTHOR');
        }
        if (!empty($event->seriesbooking) && empty($event->singlebooking)) {
            throw new DomainException('COM_JEM_ORDER_SERIES_REQUIRED');
        }
        $row = $this->db->setQuery('SELECT * FROM #__jem_register WHERE event=' . (int) $event->id . ' AND uid=' . $uid)->loadObject();
        if ($row && (!in_array((int) $row->status, [-1, 1], true) || !empty($row->waiting) || !empty($row->invitation_key))) {
            throw new DomainException('COM_JEM_ORDER_EXISTING');
        }
        if (!$row || (int) $row->status === -1) {
            JemRegistrationRebooking::assertAllowed($this->db, (int) $event->id, $uid);
        }
        if ($row && (in_array((string) ($row->payment_state ?? ''), ['paid', 'refund_pending'], true)
            || $this->db->setQuery('SELECT id FROM #__jem_ticket_operations WHERE registration_reference='
                . $this->db->quote($row->reference) . ' LIMIT 1')->loadResult())) {
            throw new DomainException('COM_JEM_TK_SETTLEMENT_REVIEW');
        }
        return $row ?: null;
    }
}
