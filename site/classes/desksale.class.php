<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\UserFactoryInterface;

require_once __DIR__ . '/ticketservice.class.php';
require_once __DIR__ . '/deskverification.class.php';
require_once __DIR__ . '/frontendorder.class.php';

/** Desk-only orchestration; existing quote, seat, reservation and payment services remain authoritative. */
final class JemDeskSale
{
    /** @param object $db Joomla database connection. */
    public function __construct(private readonly object $db)
    {
    }

    /** @param object $actor Current operator. @return array Published events this operator may sell. */
    public function events(object $actor): array
    {
        $result = [];
        if (!(int) $actor->id) {
            return $result;
        }
        foreach ($this->db->setQuery('SELECT * FROM #__jem_events WHERE published=1 ORDER BY dates,times,id')->loadObjectList() as $event) {
            try {
                $this->assertEvent($event, $actor);
                $result[(int) $event->id] = $event->title . ' (' . $event->dates . ')';
            } catch (DomainException) {
                continue;
            }
        }
        return $result;
    }

    /** @param int $id Event ID. @param object $actor Operator. @param bool $requireOpen Require a new sale. @return object Authorised event. */
    public function event(int $id, object $actor, bool $requireOpen = true): object
    {
        $event = $this->db->setQuery('SELECT e.*, ea.min_age AS event_age_minimum, ea.max_age AS event_age_maximum,'
            . ' va.min_age AS venue_age_minimum, va.max_age AS venue_age_maximum'
            . ' FROM #__jem_events AS e LEFT JOIN #__jem_venues AS v ON v.id=e.locid'
            . ' LEFT JOIN #__jem_age_levels AS ea ON ea.id=e.age_level_id'
            . ' LEFT JOIN #__jem_age_levels AS va ON va.id=v.age_level_id WHERE e.id=' . $id)->loadObject();
        if (!$event) {
            throw new DomainException('JERROR_ALERTNOAUTHOR');
        }
        $this->assertEvent($event, $actor, $requireOpen);
        return $event;
    }

    /** @param object $event Stored event. @param object $actor Operator. @param bool $requireOpen Check new-sale eligibility. @return void Enforce desk scope and open registration. */
    private function assertEvent(object $event, object $actor, bool $requireOpen = true): void
    {
        if (!JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING)
            || !(new JemTicketService($this->db))->canForEvent($actor, 'pay', (int) $event->id)) {
            throw new DomainException('JERROR_ALERTNOAUTHOR');
        }
        // Existing reservations can still be collected or printed after new registration closes.
        if (!$requireOpen) {
            return;
        }
        if ((int) (JemHelper::config()->showfroregistra ?? 0) === 0
            || !JemHelper::isEventPublishedNow($event) || !JemHelper::isEventRegistrationOpen($event)
            || JemRegistrationAccessPolicy::eventStatusMessage($event) !== '') {
            throw new DomainException('COM_JEM_TK_EVENT_CLOSED');
        }
        if ((int) $event->maxplaces < 1) {
            throw new DomainException('COM_JEM_DESK_CAPACITY_REQUIRED');
        }
        if (!empty($event->seriesbooking) && empty($event->singlebooking)) {
            throw new DomainException('COM_JEM_ORDER_SERIES_REQUIRED');
        }
    }

    /**
     * Resolve an existing user by exact email, username or administrator-approved custom identity fields.
     * @param string $search Supplied identity, never an SQL pattern. @return object One active existing user.
     */
    private function findUser(string $search): object
    {
        $search = trim($search);
        if ($search === '' || mb_strlen($search) > 255) {
            throw new DomainException('COM_JEM_DESK_USER_NOT_FOUND');
        }
        $value = $this->db->quote($search);
        $where = ['u.email=' . $value, 'u.username=' . $value];
        $fields = array_filter(array_map('intval', (array) (JemHelper::config()->desk_identity_fields ?? [])));
        if ($fields) {
            $where[] = "u.id IN (SELECT v.item_id FROM #__fields_values AS v INNER JOIN #__fields AS f ON f.id=v.field_id"
                . " WHERE f.context='com_users.user' AND f.state=1 AND f.type IN ('text','telephone','integer')"
                . ' AND f.id IN (' . implode(',', $fields) . ') AND v.value=' . $value . ')';
        }
        $ids = $this->db->setQuery('SELECT u.id FROM #__users AS u WHERE (' . implode(' OR ', $where)
            . ") AND u.block=0 AND u.activation IN ('','0') ORDER BY u.id", 0, 2)->loadColumn();
        if (count($ids) !== 1) {
            throw new DomainException('COM_JEM_DESK_USER_NOT_FOUND');
        }
        return Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $ids[0]);
    }

    /**
     * Start a private operation and send an account-holder code through JEM mailer when needed.
     * @param array $input Event and buyer identification. @param object $actor Current cashier.
     * @return object Pending operation; controllers expose only its reference and verification requirement.
     */
    public function begin(array $input, object $actor): object
    {
        $event = $this->event((int) ($input['event_id'] ?? 0), $actor);
        $guest = ($input['buyer'] ?? '') === 'guest';
        $holder = $guest ? null : $this->findUser((string) ($input['identity'] ?? ''));
        $name = $guest ? trim((string) ($input['guest_name'] ?? '')) : '';
        $email = $guest ? trim((string) ($input['guest_email'] ?? '')) : trim((string) $holder->email);
        if (($guest && ($name === '' || mb_strlen($name) > 255))
            || ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255))
            || (!$guest && $email === '')) {
            throw new DomainException('COM_JEM_DESK_GUEST_INVALID');
        }
        $buyer = $holder ?: Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById(0);
        $this->assertBuyer($buyer, $event);
        $this->deskRegistration($event, (int) $buyer->id);
        $now = gmdate('Y-m-d H:i:s');
        $operation = (object) ['operation_reference' => JemRegistrationIdentity::generateOperationReference(),
            'actor_user_id' => (int) $actor->id, 'event_id' => (int) $event->id,
            'user_id' => $holder ? (int) $holder->id : null, 'guest_name' => $name,
            'guest_email' => $guest && $email !== '' ? $email : null,
            'email_hash' => $holder ? hash('sha256', strtolower($email)) : '',
            'otp_hash' => null, 'otp_expires' => null, 'otp_attempts' => 0, 'otp_sent_at' => null,
            'verified_at' => null, 'consumed_at' => null, 'created' => $now];
        // Serialise issuance for the same operator and recipient, including different browser sessions.
        $locks = array_unique(array_filter([(int) $actor->id, (int) ($holder->id ?? 0)]));
        sort($locks, SORT_NUMERIC);
        $this->db->transactionStart();
        try {
            $this->db->setQuery('SELECT id FROM #__users WHERE id IN (' . implode(',', $locks) . ') ORDER BY id FOR UPDATE')->loadColumn();
            $recent = $this->db->quote(gmdate('Y-m-d H:i:s', time() - 3600));
            $count = (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_sales WHERE actor_user_id='
                . (int) $actor->id . ' AND created>=' . $recent)->loadResult();
            if ($count >= 100) {
                throw new DomainException('COM_JEM_DESK_RATE_LIMIT');
            }
            if ($holder) {
                $prior = $this->db->setQuery('SELECT otp_sent_at FROM #__jem_ticket_sales WHERE user_id='
                    . (int) $holder->id . ' AND otp_sent_at>=' . $recent . ' ORDER BY otp_sent_at DESC')->loadColumn();
                if (count($prior) >= 5 || ($prior && strtotime($prior[0] . ' UTC') > time() - 60)) {
                    throw new DomainException('COM_JEM_DESK_RATE_LIMIT');
                }
                $code = JemDeskVerification::generate();
                $operation->otp_hash = JemDeskVerification::digest($code, $operation, (string) Factory::getApplication()->get('secret'));
                $operation->otp_sent_at = $now;
                $operation->otp_expires = gmdate('Y-m-d H:i:s', time() + JemDeskVerification::LIFETIME);
                $this->db->setQuery('UPDATE #__jem_ticket_sales SET otp_hash=NULL WHERE user_id=' . (int) $holder->id
                    . ' AND actor_user_id=' . (int) $actor->id . ' AND consumed_at IS NULL')->execute();
            }
            $this->db->insertObject('#__jem_ticket_sales', $operation);
            $this->db->transactionCommit();
        } catch (Throwable $error) {
            $this->db->transactionRollback();
            throw $error;
        }
        if ($holder && !$this->mail('onJemDeskVerification', [$holder, $event, $code])) {
            $this->db->setQuery('UPDATE #__jem_ticket_sales SET otp_hash=NULL WHERE operation_reference='
                . $this->db->quote($operation->operation_reference))->execute();
            throw new DomainException('COM_JEM_DESK_MAIL_FAILED');
        }
        return $operation;
    }

    /** @param string $reference Private operation reference. @param object $actor Operator. @return object Owned operation. */
    public function load(string $reference, object $actor): object
    {
        if (!JemRegistrationIdentity::isOperationReference($reference) || !(int) $actor->id) {
            throw new DomainException('JERROR_ALERTNOAUTHOR');
        }
        $row = $this->db->setQuery('SELECT * FROM #__jem_ticket_sales WHERE operation_reference='
            . $this->db->quote($reference) . ' AND actor_user_id=' . (int) $actor->id)->loadObject();
        if (!$row || !(new JemTicketService($this->db))->canForEvent($actor, 'pay', (int) $row->event_id)) {
            throw new DomainException('JERROR_ALERTNOAUTHOR');
        }
        return $row;
    }

    /** @param string $reference Operation. @param string $code Submitted OTP. @param object $actor Cashier. @return void */
    public function verify(string $reference, string $code, object $actor): void
    {
        $this->load($reference, $actor);
        $this->db->transactionStart();
        try {
            $row = $this->db->setQuery('SELECT * FROM #__jem_ticket_sales WHERE operation_reference='
                . $this->db->quote($reference) . ' FOR UPDATE')->loadObject();
            $this->holder($row, false);
            $valid = JemDeskVerification::verify($row, $code, (string) Factory::getApplication()->get('secret'), time());
            $this->db->updateObject('#__jem_ticket_sales', $row, 'operation_reference', true);
            $this->db->transactionCommit();
        } catch (Throwable $error) {
            $this->db->transactionRollback();
            throw $error;
        }
        if (!$valid) {
            throw new DomainException('COM_JEM_DESK_CODE_INVALID');
        }
    }

    /** @param object $operation Stored operation. @param bool $verified Require completed verification. @return object Holder's real ACL identity. */
    public function holder(object $operation, bool $verified = true): object
    {
        $holder = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $operation->user_id);
        if ($operation->user_id) {
            if (!$holder->id || $holder->block || !in_array((string) $holder->activation, ['', '0'], true)
                || !hash_equals($operation->email_hash, hash('sha256', strtolower(trim($holder->email))))
                || ($verified && (empty($operation->consumed_at) || empty($operation->verified_at)))) {
                throw new DomainException('COM_JEM_DESK_VERIFY_REQUIRED');
            }
        }
        if ($verified && empty($operation->registration_id)
            && strtotime(($operation->verified_at ?: $operation->created) . ' UTC') < time() - 900) {
            throw new DomainException('COM_JEM_DESK_EXPIRED');
        }
        return $holder;
    }

    /** @param object $operation Authorised operation. @param array $input Quantities and seats. @param object $actor Cashier. @return array Authoritative review. */
    public function preview(object $operation, array $input, object $actor): array
    {
        if (!empty($operation->registration_id)) {
            throw new DomainException('COM_JEM_DESK_ALREADY_SAVED');
        }
        $event = $this->event((int) $operation->event_id, $actor);
        $holder = $this->assertHolder($operation, $event);
        $before = $this->deskRegistration($event, (int) $holder->id);
        if (in_array((string) $event->pricing_mode, ['single', 'multiple', 'priced'], true)) {
            $context = JemPricingQuoteContext::fromDesk($holder, (int) $event->id,
                (int) $event->pricing_revision, (int) ($before->id ?? 0));
            $review = (new JemFrontendOrder($this->db))->preview($event, $holder, $input, $context);
            if ($review['quote']['inventory_state'] !== 'available') {
                throw new DomainException('COM_JEM_SEATING_UNAVAILABLE');
            }
        } else {
            $review = $this->freeReview($event, $input);
        }
        // Pin the reviewed state on the server. Never infer a replacement from the submitted form.
        $review['registration_id'] = (int) ($before->id ?? 0);
        $review['registration_revision'] = (int) ($before->revision ?? 0);
        $review['operation'] = $operation->operation_reference;
        $review['key'] = bin2hex(random_bytes(24));
        // Event then operation is the same lock order used by confirmation.
        $this->db->transactionStart();
        try {
            $this->db->setQuery('SELECT id FROM #__jem_events WHERE id=' . (int) $event->id . ' FOR UPDATE')->loadResult();
            $fresh = $this->load($operation->operation_reference, $actor);
            if (!empty($fresh->registration_id)) {
                throw new DomainException('COM_JEM_DESK_ALREADY_SAVED');
            }
            $update = (object) ['operation_reference' => $operation->operation_reference,
                'review_json' => json_encode($review, JSON_THROW_ON_ERROR)];
            $this->db->updateObject('#__jem_ticket_sales', $update, 'operation_reference');
            $this->db->transactionCommit();
        } catch (Throwable $error) {
            $this->db->transactionRollback();
            throw $error;
        }
        return $review;
    }

    /**
     * Confirm the retained review. Replaying this operation recovers the same reservation.
     * Payment remains a separate explicit, idempotent cashier action.
     * @param object $operation Owned pending sale. @param string $key Review key. @param object $actor Cashier.
     * @return object Committed reservation.
     */
    public function confirm(object $operation, string $key, object $actor): object
    {
        $operation = $this->load($operation->operation_reference, $actor);
        $review = json_decode((string) $operation->review_json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($review) || !hash_equals($review['key'] ?? '', $key) || $key === '') {
            throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
        if (!empty($operation->registration_id)) {
            return $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $operation->registration_id)->loadObject();
        }
        $event = $this->event((int) $operation->event_id, $actor);
        $holder = $this->assertHolder($operation, $event);
        if ((int) $review['created'] < time() - 900) {
            throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
        if (($review['kind'] ?? '') === 'free') {
            return $this->confirmFree($operation, $review, $actor);
        }
        $context = JemPricingQuoteContext::fromDesk($holder, (int) $event->id,
            (int) $review['quote']['pricing_revision'], (int) ($review['registration_id'] ?? 0));
        $result = (new JemPricedRegistrationService($this->db))->confirm((int) $event->id, $review['selections'], $context,
            $review['quote']['quote_fingerprint'], $operation->operation_reference,
            ['comment' => $review['comment'], 'guest_name' => $operation->guest_name, 'guest_email' => $operation->guest_email],
            ['actorId' => (int) $actor->id, 'source' => 'ticket.desk.sale', 'respectPlaces' => true, 'allowWaiting' => false,
                'expectedRevision' => (int) ($review['registration_revision'] ?? 0),
                'expectedInventoryState' => 'available', 'seatSelection' => $review['seats'], 'seatPriceSelection' => $review['seat_prices'],
                'reasonCode' => $operation->user_id ? 'holder_email_verified' : 'walk_in_sale'],
            fn (object $row) => $this->completeLocked($operation, $key, $actor, $row));
        return $result->after;
    }

    /**
     * Send only currently paid or free tickets to the stored buyer; never a caller-supplied recipient.
     * @param object $operation Authorised desk sale. @param object $actor Current cashier.
     * @return void
     */
    public function sendTickets(object $operation, object $actor): void
    {
        $operation = $this->load($operation->operation_reference, $actor);
        $row = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $operation->registration_id
            . ' AND event=' . (int) $operation->event_id)->loadObject();
        if (!$row) {
            throw new DomainException('COM_JEM_TK_NOT_FOUND');
        }
        $ticket = (new JemTicketService($this->db))->document($row->reference, (int) $row->event, $actor);
        if (!$ticket['confirmed'] || !in_array($ticket['payment']['state'], ['free', 'paid'], true)) {
            throw new DomainException('COM_JEM_TK_PAYMENT_REQUIRED');
        }
        $email = $row->uid ? (string) $this->db->setQuery('SELECT email FROM #__users WHERE id=' . (int) $row->uid)->loadResult()
            : (string) $row->guest_email;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('COM_JEM_DESK_PRINT_ONLY');
        }
        if (!$this->mail('onJemDeskTickets', [$email, $ticket])) {
            throw new DomainException('COM_JEM_DESK_MAIL_FAILED');
        }
    }

    /**
     * Review a capacity-only reservation without creating artificial prices or holding inventory.
     * @param object $event Current event. @param array $input Quantities and optional seat identifiers.
     * @return array Server-owned review using the same presentation shape as priced admissions.
     */
    public function freeReview(object $event, array $input): array
    {
        $capacity = (new JemRegistrationService($this->db))->capacityOptions((int) $event->id);
        $quantities = [];
        $lines = [];
        $areaRows = [];
        if ($capacity->enabled) {
            $requested = $input['areas'] ?? [];
            if (!is_array($requested) || count($requested) > 200) {
                throw new DomainException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $options = array_column($capacity->options, null, 'key');
            foreach ($requested as $key => $value) {
                if (!isset($options[$key])) {
                    throw new DomainException('COM_JEM_SEATING_INVALID_SELECTION');
                }
                $quantity = self::quantity($value);
                if ($quantity > (int) $options[$key]['remaining']) {
                    throw new DomainException('COM_JEM_SEATING_UNAVAILABLE');
                }
                if ($quantity) {
                    $quantities[$key] = $quantity;
                    $areaRows[] = ['venue_capacity_area_id' => (int) substr($key, 5), 'quantity' => $quantity];
                    $lines[] = ['name' => $options[$key]['area_name'], 'quantity' => $quantity, 'line_gross' => '0.00'];
                }
            }
            $quantity = array_sum($quantities);
        } else {
            $quantity = self::quantity($input['places'] ?? '0');
            $lines[] = ['name' => $event->title, 'quantity' => $quantity, 'line_gross' => '0.00'];
        }
        if ($quantity < max(1, (int) $event->minbookeduser)
            || ((int) $event->maxbookeduser > 0 && $quantity > (int) $event->maxbookeduser)) {
            throw new DomainException('COM_JEM_DESK_QUANTITY');
        }
        $used = (int) $this->db->setQuery('SELECT COALESCE(SUM(GREATEST(places,1)),0) FROM #__jem_register WHERE event='
            . (int) $event->id . ' AND status=1 AND waiting=0')->loadResult();
        if (!empty($event->waitinglist) && JemWaitingListPromotion::hasPriority($this->db, (int) $event->id)) {
            throw new DomainException('COM_JEM_WAITINGLIST_PRIORITY');
        }
        if ($used + $quantity + max(0, (int) $event->reservedplaces) > (int) $event->maxplaces) {
            throw new DomainException('COM_JEM_SEATING_UNAVAILABLE');
        }
        $seatOptions = [];
        if (array_key_exists('seats', $input)) {
            if (!is_string($input['seats']) || strlen($input['seats']) > 400000) {
                throw new DomainException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $seats = json_decode($input['seats'], true, 2, JSON_THROW_ON_ERROR);
            if (!is_array($seats) || !array_is_list($seats) || count($seats) > 20000) {
                throw new DomainException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $seatOptions['seatSelection'] = $seats;
        }
        $after = (object) ['id' => 0, 'status' => 1, 'waiting' => 0, 'places' => $quantity];
        $seating = (new JemEventSeating($this->db))->prepare($event, null, $after, $areaRows, $seatOptions);
        if ($seating) {
            foreach ($seating['after'] as &$seat) {
                $seat['ticket_type'] = $seat['area_name'] ?? '';
                $seat['unit_gross'] = '0.00';
            }
            unset($seat);
        }
        return ['kind' => 'free', 'created' => time(), 'areas' => $quantities, 'places' => $quantity,
            'seats' => $seating['ids'] ?? null, 'seating' => $seating,
            'comment' => JemRegistrationComment::normalise($input['comment'] ?? ''),
            'quote' => ['lines' => $lines, 'quantity' => $quantity, 'grand_total' => '0.00',
                'currency' => (string) ($event->currency ?: 'EUR'), 'inventory_state' => 'available']];
    }

    /** @param mixed $value Submitted quantity. @return int Strict non-negative bounded integer. */
    private static function quantity(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]{0,4})$/D', (string) $value)) {
            throw new DomainException('COM_JEM_DESK_QUANTITY');
        }
        return (int) $value;
    }

    /**
     * Finish the reviewed operation in the reservation writer's transaction, under its event lock.
     * @param object $operation Owned operation. @param string $key Immutable review key.
     * @param object $actor Cashier. @param object $row Persisted reservation.
     * @return void
     */
    private function completeLocked(object $operation, string $key, object $actor, object $row): void
    {
        $fresh = $this->db->setQuery('SELECT * FROM #__jem_ticket_sales WHERE operation_reference='
            . $this->db->quote($operation->operation_reference) . ' FOR UPDATE')->loadObject();
        $this->assertHolder($fresh, $this->event((int) $fresh->event_id, $actor));
        $review = json_decode((string) $fresh->review_json, true, 512, JSON_THROW_ON_ERROR);
        if (!hash_equals($review['key'] ?? '', $key) || $key === '' || !empty($fresh->registration_id)) {
            throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
        $update = (object) ['operation_reference' => $fresh->operation_reference, 'registration_id' => (int) $row->id];
        $this->db->updateObject('#__jem_ticket_sales', $update, 'operation_reference');
    }

    /**
     * Recheck buyer visibility and invitation eligibility without borrowing the cashier's ACL.
     * @param object $operation Server-owned sale. @param object $event Fresh event.
     * @return object Actual existing or guest identity.
     */
    private function assertHolder(object $operation, object $event): object
    {
        $holder = $this->holder($operation);
        $this->assertBuyer($holder, $event);
        return $holder;
    }

    /** Load only the registered buyer's own response. Walk-in sales have no account to match. */
    private function deskRegistration(object $event, int $uid, bool $lock = false): ?object
    {
        if ($uid < 1) {
            return null;
        }
        $row = $this->db->setQuery('SELECT * FROM #__jem_register WHERE event=' . (int) $event->id
            . ' AND uid=' . $uid . ($lock ? ' FOR UPDATE' : ''))->loadObject() ?: null;
        JemRegistrationRebooking::assertDeskEligible($this->db, (int) $event->id, $uid, $row);
        if ($row && in_array($row->pricing_mode, ['single', 'multiple', 'priced'], true)
            && !in_array($event->pricing_mode, ['single', 'multiple', 'priced'], true)) {
            throw new DomainException('COM_JEM_DESK_EXISTING');
        }
        return $row;
    }

    /** @param object $holder Actual buyer. @param object $event Current event. @return void Check buyer policy before OTP and each write. */
    private function assertBuyer(object $holder, object $event): void
    {
        if ((new JemInvitationAccess($this->db))->identityMessage((int) $event->id, $holder) !== '') {
            throw new DomainException('JERROR_ALERTNOAUTHOR');
        }
        require_once __DIR__ . '/ageaccess.class.php';
        $age = JemAgeAccess::decorateEvent(clone $event, $holder);
        if (in_array($age->age_access_state ?? '', [JemAgeAccess::RESTRICTED, JemAgeAccess::UNKNOWN, JemAgeAccess::GUEST], true)) {
            throw new DomainException('COM_JEM_DESK_AGE_REQUIRED');
        }
        // Invitations are accepted in their own workflow; a desk sale must not bypass their scope.
        if (!empty($event->reginvitedonly)) {
            throw new DomainException('COM_JEM_INV_USE_RESPONSE');
        }
    }

    /**
     * Persist a free reservation and its desk reference under a single event transaction.
     * @param object $operation Owned sale. @param array $review Stored quantities. @param object $actor Cashier.
     * @return object Stored reservation, including an idempotent concurrent retry.
     */
    private function confirmFree(object $operation, array $review, object $actor): object
    {
        $this->db->transactionStart();
        try {
            $this->db->setQuery('SELECT id FROM #__jem_events WHERE id=' . (int) $operation->event_id . ' FOR UPDATE')->loadResult();
            $fresh = $this->load($operation->operation_reference, $actor);
            if ($fresh->registration_id) {
                $row = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $fresh->registration_id)->loadObject();
            } else {
                $event = $this->event((int) $operation->event_id, $actor);
                $this->assertHolder($operation, $event);
                if (in_array((string) $event->pricing_mode, ['single', 'multiple', 'priced'], true)) {
                    throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
                }
                $before = $this->deskRegistration($event, (int) $operation->user_id, true);
                if ((int) ($before->id ?? 0) !== (int) ($review['registration_id'] ?? 0)
                    || (int) ($before->revision ?? 0) !== (int) ($review['registration_revision'] ?? 0)) {
                    throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
                }
                $input = ['areas' => $review['areas'], 'places' => (string) $review['places'], 'comment' => $review['comment']];
                if ($review['seats'] !== null) {
                    $input['seats'] = json_encode($review['seats'], JSON_THROW_ON_ERROR);
                }
                $checked = $this->freeReview($event, $input);
                $data = ['event' => (int) $event->id, 'uid' => $operation->user_id, 'status' => 1, 'waiting' => 0,
                    'places' => $checked['places'], 'guest_name' => $operation->guest_name,
                    'guest_email' => $operation->guest_email, 'comment' => $checked['comment']];
                $options = ['actorId' => (int) $actor->id, 'source' => 'ticket.desk.sale', 'requireNew' => !$before,
                    'action' => $before ? 'reactivated' : 'created',
                    'respectPlaces' => true, 'allowWaiting' => false, 'deskWrite' => true,
                    'operationReference' => $operation->operation_reference, 'capacityAllocations' => $checked['areas']];
                if ($checked['seats'] !== null) {
                    $options['seatSelection'] = $checked['seats'];
                }
                $row = (new JemRegistrationService($this->db))->saveLocked($before, $data, $options)->after;
                $this->completeLocked($operation, $review['key'], $actor, $row);
            }
            $this->db->transactionCommit();
            return $row;
        } catch (Throwable $error) {
            $this->db->transactionRollback();
            throw $error;
        }
    }

    /** @param string $event Internal mailer event. @param array $arguments Trusted data. @return bool Mailer accepted delivery. */
    public function mail(string $event, array $arguments): bool
    {
        PluginHelper::importPlugin('jem');
        $results = JemFactory::getDispatcher()->triggerEvent($event, $arguments);
        return in_array(true, (array) $results, true);
    }
}
