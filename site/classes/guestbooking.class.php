<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;

require_once __DIR__ . '/desksale.class.php';
require_once __DIR__ . '/invitationaccess.class.php';
require_once __DIR__ . '/ageaccess.class.php';

/** Email-verified public booking. Only server-retained selections enter the ordinary reservation writers. */
final class JemGuestBooking
{
    /** @param object $db Joomla database connection. */
    public function __construct(private readonly object $db)
    {
    }

    /** @param int $id Event ID. @param object $guest Actual browser identity. @return object Eligible event with its guest policy. */
    private function event(int $id, object $guest): object
    {
        $event = $this->db->setQuery('SELECT e.*, ea.min_age AS event_age_minimum, ea.max_age AS event_age_maximum,'
            . ' va.min_age AS venue_age_minimum, va.max_age AS venue_age_maximum FROM #__jem_events e'
            . ' LEFT JOIN #__jem_venues v ON v.id=e.locid LEFT JOIN #__jem_age_levels ea ON ea.id=e.age_level_id'
            . ' LEFT JOIN #__jem_age_levels va ON va.id=v.age_level_id WHERE e.id=' . $id)->loadObject();
        $policy = json_decode((string) ($event->attribs ?? ''), true);
        $mode = (int) ($policy['guest_booking'] ?? 0);
        if (!$event || !in_array($mode, [1, 2], true) || !empty($guest->id) || empty($guest->guest)
            || !PluginHelper::isEnabled('jem', 'mailer') || JemAclMigrationStatus::pending()
            || !(int) JemHelper::config()->showfroregistra || (int) $event->maxplaces < 1
            || !JemHelper::isEventPublishedNow($event) || !JemHelper::isEventRegistrationOpen($event)
            || !empty($event->reginvitedonly) || (!empty($event->seriesbooking) && empty($event->singlebooking))
            || (new JemInvitationAccess($this->db))->identityMessage($id, $guest) !== ''
            || JemAgeAccess::decorateEvent($event, $guest)->age_access_state !== JemAgeAccess::UNRESTRICTED) {
            throw new DomainException('COM_JEM_GUEST_CLOSED');
        }
        $event->guestPriced = in_array($event->pricing_mode, ['single', 'multiple', 'priced'], true);
        if ($event->guestPriced && !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING)) {
            throw new DomainException('COM_JEM_GUEST_CLOSED');
        }
        $event->guestMode = $mode;
        $event->guestIpLimit = max(1, min(2000, (int) ($policy['guest_booking_ip_limit'] ?? 20)));
        return $event;
    }

    /** @param int $id Event ID. @param object $guest Browser identity. @return array Public quantity or tariff choices. */
    public function options(int $id, object $guest): array
    {
        $event = $this->event($id, $guest);
        $options = ['prices' => [], 'areas' => [], 'min' => max(1, (int) $event->minbookeduser),
            'max' => min((int) $event->maxplaces, (int) $event->maxbookeduser ?: (int) $event->maxplaces)];
        if ($event->guestPriced) {
            foreach ((new JemFrontendOrder($this->db))->options($id, $guest) as $price) {
                if ($event->guestMode === 2 || (float) $price['unit_gross'] === 0.0) {
                    $options['prices'][] = $price;
                }
            }
            if (!$options['prices']) {
                throw new DomainException('COM_JEM_GUEST_CLOSED');
            }
        } else {
            $capacity = (new JemRegistrationService($this->db))->capacityOptions($id);
            if ($capacity->enabled) {
                $options['areas'] = $capacity->options;
                if (!$options['areas']) {
                    throw new DomainException('COM_JEM_GUEST_CLOSED');
                }
            }
        }
        $snapshot = json_decode((string) $event->venue_snapshot, true);
        if (($snapshot['seating']['schema'] ?? '') === 'jem-event-seating/v1') {
            $options['seat_areas'] = $event->guestPriced
                ? (new JemRegistrationService($this->db))->capacityOptions($id)->options : $options['areas'];
        }
        return $options;
    }

    /** @param object $event Eligible event. @param object $guest Browser identity. @param array $input Requested quantities. @return array Authoritative quote. */
    private function review(object $event, object $guest, array $input): array
    {
        if (!$event->guestPriced) {
            return (new JemDeskSale($this->db))->freeReview($event, $input);
        }
        $context = JemPricingQuoteContext::forGuestBooking($guest, (int) $event->id, (int) $event->pricing_revision);
        $review = (new JemFrontendOrder($this->db))->preview($event, $guest, $input, $context);
        if ($review['quote']['inventory_state'] !== 'available'
            || ($event->guestMode === 1 && (float) $review['quote']['grand_total'] !== 0.0)) {
            throw new DomainException('COM_JEM_GUEST_UNAVAILABLE');
        }
        return $review;
    }

    /** @param int $id Event ID. @param object $guest Browser identity. @param array $input Name, email, consent and quantities. @return array Browser-session state. */
    public function begin(int $id, object $guest, array $input, bool $identityOnly = false): array
    {
        $event = $this->event($id, $guest);
        $name = trim($input['name']);
        $email = strtolower(trim($input['email']));
        if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name)
            || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || empty($input['consent'])) {
            throw new DomainException('COM_JEM_GUEST_INVALID');
        }
        $secret = (string) Factory::getApplication()->get('secret');
        $operation = (object) [
            'operation_reference' => JemRegistrationIdentity::generateOperationReference(), 'event_id' => $id,
            'email_hash' => hash_hmac('sha256', 'email:' . $email, $secret),
            'network_hash' => hash_hmac('sha256', 'ip:' . Factory::getApplication()->input->server->getString('REMOTE_ADDR', ''), $secret),
            'otp_attempts' => 0, 'otp_sent_at' => gmdate('Y-m-d H:i:s'),
            'otp_expires' => gmdate('Y-m-d H:i:s', time() + JemDeskVerification::LIFETIME),
        ];
        $code = JemDeskVerification::generate();
        $operation->otp_hash = JemDeskVerification::digest($code, $operation, $secret);
        $siteLimit = max(1, min(10000, (int) (JemHelper::config()->guest_booking_ip_limit ?? 200)));
        $this->issue($operation, $event->guestIpLimit, $siteLimit);
        $pending = ['event' => $id, 'name' => $name, 'email' => $email, 'operation' => $operation->operation_reference];
        try {
            if (!$identityOnly) {
                $pending = $this->withSelection($pending, $event, $guest, $input);
            }
            if (!(new JemDeskSale($this->db))->mail('onJemGuestBookingCode', [$email, $event->title, $code])) {
                throw new DomainException('COM_JEM_GUEST_MAIL_FAILED');
            }
        } catch (Throwable $failure) {
            $this->db->setQuery('UPDATE #__jem_guest_codes SET otp_hash=NULL WHERE operation_reference='
                . $this->db->quote($operation->operation_reference))->execute();
            throw $failure;
        }
        return $pending;
    }

    /** Verify the email code without holding any places. */
    public function verifyEmail(array $pending, object $guest, string $code): void
    {
        $this->event((int) $pending['event'], $guest);
        $this->verify($pending, $code);
    }

    /** Price the visitor's selection after email verification. Only the server retains the quote used for booking. */
    public function select(array $pending, object $guest, array $input): array
    {
        $operation = $this->verify($pending, null);
        if ($operation->registration_id) {
            throw new DomainException('COM_JEM_GUEST_EXISTS');
        }
        return $this->withSelection($pending, $this->event((int) $pending['event'], $guest), $guest, $input);
    }

    /** Validate quantities and retain the authoritative quote and any explicit seat and tariff selections. */
    private function withSelection(array $pending, object $event, object $guest, array $input): array
    {
        foreach (['areas', 'prices'] as $key) {
            if (!is_array($input[$key]) || count($input[$key]) > 200) {
                throw new DomainException('COM_JEM_GUEST_INVALID');
            }
            foreach ($input[$key] as $quantity) {
                if (!is_scalar($quantity) || !preg_match('/^(0|[1-9][0-9]{0,5})$/D', (string) $quantity)) {
                    throw new DomainException('COM_JEM_GUEST_INVALID');
                }
            }
        }
        $review = $this->review($event, $guest, $input);
        return array_replace($pending, ['input' => $input,
            'priced' => (bool) $event->guestPriced, 'review' => [
                'quote' => array_intersect_key($review['quote'], array_flip(['quantity', 'grand_total', 'currency', 'pricing_revision', 'quote_fingerprint'])),
                'has_wheelchair_space' => in_array('wheelchair', array_column($review['seating']['after'] ?? [], 'seat_type'), true),
                'has_restricted_view' => in_array(true, array_column($review['seating']['after'] ?? [], 'restricted_view'), true),
                'selections' => $review['selections'] ?? [], 'seats' => $review['seats'] ?? null, 'seat_prices' => $review['seat_prices'] ?? null,
            ]]);
    }

    /** @param object $operation Hashed challenge. @param int $eventLimit Event-specific IP quota. @param int $siteLimit Combined IP quota. @return void Serialise concurrent issuance across events before email delivery. */
    private function issue(object $operation, int $eventLimit, int $siteLimit): void
    {
        $db = $this->db;
        // A per-installation lock covers only the short quota check and INSERT, never pricing, PDF generation or email.
        $lock = $db->quote('jem-guest-' . substr(hash('sha256', (string) Factory::getApplication()->get('db') . ':' . $db->getPrefix()), 0, 40));
        if ((int) $db->setQuery("SELECT GET_LOCK($lock, 2)")->loadResult() !== 1) {
            throw new DomainException('COM_JEM_GUEST_LIMIT');
        }
        try {
            $since = $db->quote(gmdate('Y-m-d H:i:s', time() - 3600));
            $db->setQuery('DELETE FROM #__jem_guest_codes WHERE otp_sent_at<=' . $since . ' LIMIT 100')->execute();
            $mail = $db->setQuery('SELECT COUNT(*) AS sends,MAX(otp_sent_at) AS latest FROM #__jem_guest_codes'
                . ' WHERE email_hash=' . $db->quote($operation->email_hash) . ' AND otp_sent_at>' . $since)->loadObject();
            $network = $db->setQuery('SELECT COUNT(*) AS sends,COUNT(CASE WHEN event_id=' . (int) $operation->event_id
                . ' THEN 1 END) AS per_event FROM #__jem_guest_codes WHERE network_hash='
                . $db->quote($operation->network_hash) . ' AND otp_sent_at>' . $since)->loadObject();
            if ((int) $mail->sends >= 5 || ($mail->latest && strtotime($mail->latest . ' UTC') > time() - 60)
                || (int) $network->sends >= $siteLimit || (int) $network->per_event >= $eventLimit) {
                throw new DomainException('COM_JEM_GUEST_LIMIT');
            }
            $db->insertObject('#__jem_guest_codes', $operation);
        } finally {
            $db->setQuery("SELECT RELEASE_LOCK($lock)")->loadResult();
        }
    }

    /** @param array $pending Server-side session data. @param string $code Submitted code. @return object Verified challenge; failed attempts are committed. */
    private function verify(array $pending, ?string $code): object
    {
        $db = $this->db;
        $db->transactionStart();
        try {
            $row = $db->setQuery('SELECT * FROM #__jem_guest_codes WHERE operation_reference='
                . $db->quote($pending['operation']) . ' AND event_id=' . (int) $pending['event'] . ' FOR UPDATE')->loadObject();
            if (!$row || strtotime($row->otp_expires . ' UTC') <= time()) {
                throw new DomainException('COM_JEM_GUEST_CODE_INVALID');
            }
            $valid = !empty($row->verified_at);
            if (!$valid && $code !== null) {
                $valid = JemDeskVerification::verify($row, $code, (string) Factory::getApplication()->get('secret'), time());
                $db->updateObject('#__jem_guest_codes', $row, 'operation_reference', true);
            }
            $db->transactionCommit();
        } catch (Throwable $failure) {
            $db->transactionRollback();
            throw $failure;
        }
        if (!$valid) {
            throw new DomainException('COM_JEM_GUEST_CODE_INVALID');
        }
        // A verified email does not authenticate its Joomla account. Completed operations may still return their receipt.
        if (empty($row->registration_id) && $db->setQuery('SELECT id FROM #__users WHERE email='
            . $db->quote($pending['email']), 0, 1)->loadResult()) {
            throw new DomainException('COM_JEM_GUEST_ACCOUNT_LOGIN');
        }
        return $row;
    }

    /** @param array $pending Server-owned form and quote. @param object $guest Browser identity. @param string $code Submitted OTP. @return object Committed ordinary reservation. */
    public function confirm(array $pending, object $guest, ?string $code): object
    {
        $db = $this->db;
        $operation = $this->verify($pending, $code);
        if ($operation->registration_id) {
            return $this->reservation($operation);
        }
        if (!isset($pending['review'])) {
            throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
        $event = $this->event((int) $operation->event_id, $guest);
        if ((bool) $event->guestPriced !== $pending['priced']) {
            throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
        $data = ['event' => (int) $event->id, 'uid' => null, 'status' => 1, 'waiting' => 0,
            'guest_name' => $pending['name'], 'guest_email' => $pending['email'],
            'guest_verified_at' => $operation->verified_at];
        $options = ['actorId' => 0, 'source' => 'site.event.guest_booking', 'operationReference' => $pending['operation'],
            'guestVerifiedAt' => $operation->verified_at, 'requireNew' => true, 'respectPlaces' => true, 'allowWaiting' => false];
        $review = $pending['review'];
        if ($event->guestPriced) {
            $context = JemPricingQuoteContext::forGuestBooking($guest, (int) $event->id, (int) $review['quote']['pricing_revision']);
            $options['expectedInventoryState'] = 'available';
            if ($review['seats'] !== null) {
                $options['seatSelection'] = $review['seats'];
                $options['seatPriceSelection'] = $review['seat_prices'];
            }
            $this->checkDuplicate($event, $pending['email']);
            $result = (new JemPricedRegistrationService($db))->confirm((int) $event->id, $review['selections'], $context,
                $review['quote']['quote_fingerprint'], $pending['operation'], $data, $options,
                function (object $row) use ($event, $guest, $pending, $operation): void {
                    $current = $this->event((int) $event->id, $guest);
                    if (!$current->guestPriced || ($current->guestMode === 1 && (float) $row->grand_total !== 0.0)) {
                        throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
                    }
                    $this->checkDuplicate($event, $pending['email'], (int) $row->id);
                    $this->link($operation, $row);
                });
            return $result->after;
        }
        $db->transactionStart();
        try {
            $db->setQuery('SELECT id FROM #__jem_events WHERE id=' . (int) $event->id . ' FOR UPDATE')->loadResult();
            $current = $this->event((int) $event->id, $guest);
            $fresh = $db->setQuery('SELECT * FROM #__jem_guest_codes WHERE operation_reference='
                . $db->quote($pending['operation']) . ' FOR UPDATE')->loadObject();
            if (!$fresh || $current->guestPriced) {
                throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
            }
            if ($fresh->registration_id) {
                $row = $this->reservation($fresh);
            } else {
                $this->checkDuplicate($current, $pending['email']);
                $checked = $this->review($current, $guest, $pending['input']);
                $data['places'] = $checked['places'];
                $options['capacityAllocations'] = $checked['areas'];
                if ($checked['seats'] !== null) {
                    $options['seatSelection'] = $checked['seats'];
                }
                $row = (new JemRegistrationService($db))->saveLocked(null, $data, $options)->after;
                $this->link($fresh, $row);
            }
            $db->transactionCommit();
            return $row;
        } catch (Throwable $failure) {
            $db->transactionRollback();
            throw $failure;
        }
    }

    /** @param object $event Event. @param string $email Verified address. @param int $except New row in the same transaction. @return void Reject existing guest or account reservations. */
    private function checkDuplicate(object $event, string $email, int $except = 0): void
    {
        if ($this->db->setQuery('SELECT r.id FROM #__jem_register r LEFT JOIN #__users u ON u.id=r.uid WHERE r.event='
            . (int) $event->id . ' AND r.id<>' . $except . ' AND (r.guest_email=' . $this->db->quote($email)
            . ' OR u.email=' . $this->db->quote($email) . ')')->loadResult()) {
            throw new DomainException('COM_JEM_GUEST_EXISTS');
        }
    }

    /** @param object $operation Verified operation. @param object $row Newly saved reservation. @return void Bind the receipt inside the inventory transaction. */
    private function link(object $operation, object $row): void
    {
        $this->db->setQuery('UPDATE #__jem_guest_codes SET registration_id=' . (int) $row->id . ' WHERE operation_reference='
            . $this->db->quote($operation->operation_reference) . ' AND verified_at IS NOT NULL AND registration_id IS NULL')->execute();
        if (!$this->db->getAffectedRows()) {
            throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
        }
    }

    /** @param object $operation Verified operation belonging to this browser. @return object Its stored reservation. */
    private function reservation(object $operation): object
    {
        $row = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $operation->registration_id
            . ' AND event=' . (int) $operation->event_id)->loadObject();
        if (!$row) {
            throw new DomainException('COM_JEM_GUEST_CLOSED');
        }
        return $row;
    }
}
