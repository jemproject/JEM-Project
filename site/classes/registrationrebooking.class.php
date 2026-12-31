<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

/** Self-service rebooking limits derived from durable registration history. */
final class JemRegistrationRebooking
{
    public const LIMIT = 3;

    /** Only an email-verified public booking can be restored without a Joomla account. */
    public static function isCancelledGuest(?object $row): bool
    {
        return $row && (int) $row->status === -1 && empty($row->waiting) && $row->uid === null
            && !empty($row->guest_verified_at) && !empty($row->guest_email) && !empty($row->guest_name)
            && empty($row->invitation_key);
    }

    /** Resolve a freshly verified address while the free or priced booking owns the event lock. */
    public static function guestForUpdate(object $db, int $eventId, string $email): ?object
    {
        $rows = $db->setQuery('SELECT r.* FROM #__jem_register r LEFT JOIN #__users u ON u.id=r.uid'
            . ' WHERE r.event=' . $eventId . ' AND (r.guest_email=' . $db->quote($email)
            . ' OR u.email=' . $db->quote($email) . ') FOR UPDATE')->loadObjectList();
        if (!$rows) {
            return null;
        }
        if (count($rows) !== 1 || !self::isCancelledGuest($rows[0])) {
            throw new DomainException('COM_JEM_GUEST_EXISTS');
        }

        return $rows[0];
    }

    /** A desk sale can reactivate an inactive response, never replace an active order or an invitation. */
    public static function assertDeskEligible(object $db, int $eventId, int $uid, ?object $row): void
    {
        if ($row && ((int) $row->status !== -1 || !empty($row->waiting) || !empty($row->invitation_key))) {
            throw new DomainException('COM_JEM_DESK_EXISTING');
        }
        if (self::cancellations($db, $eventId, $uid) >= self::LIMIT) {
            throw new DomainException('COM_JEM_DESK_REBOOKING_LIMIT');
        }
        self::assertNoTicketActivity($db, $row);
    }

    /** A staff extension can leave a balance due even after a payment was recorded. */
    public static function hasTicketActivity(object $db, object $row): bool
    {
        return in_array((string) ($row->payment_state ?? ''), ['paid', 'refund_pending'], true)
            || (bool) $db->setQuery('SELECT id FROM #__jem_ticket_operations WHERE registration_reference='
                . $db->quote((string) ($row->reference ?? '')) . ' LIMIT 1')->loadResult();
    }

    /** Rebooking and self-service extensions cannot reuse a payment, pending refund or admission. */
    public static function assertNoTicketActivity(object $db, ?object $row): void
    {
        if ($row && self::hasTicketActivity($db, $row)) {
            throw new DomainException('COM_JEM_TK_SETTLEMENT_REVIEW');
        }
    }

    /**
     * Count completed cancellations by the holder, never partial reductions or declined invitations.
     * @param object $db Database connection. @param int $eventId Event. @param int $uid Holder.
     * @param bool $holderOnly Restrict to self-service cancellations for the limit.
     * @return int Number of committed full cancellations across registration revisions.
     */
    public static function cancellations(object $db, int $eventId, int $uid, bool $holderOnly = true): int
    {
        if ($eventId < 1 || $uid < 1) {
            return 0;
        }
        return (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_register_history WHERE event_id=' . $eventId
            . ' AND old_user_id=' . $uid
            . ' AND old_status IN (1,2) AND old_places>0 AND new_status=-1'
            . ($holderOnly ? ' AND actor_user_id=' . $uid
                . " AND source IN ('site.event.registration_response','site.event.unregister')" : ''))->loadResult();
    }

    /**
     * Reject a new self-service booking once the holder has cancelled three times.
     * Called again inside the event transaction so concurrent requests cannot bypass the limit.
     * @param object $db Database connection. @param int $eventId Event. @param int $uid Holder.
     * @return void
     */
    public static function assertAllowed(object $db, int $eventId, int $uid): void
    {
        if (self::cancellations($db, $eventId, $uid) >= self::LIMIT) {
            throw new DomainException('COM_JEM_REBOOKING_LIMIT');
        }
    }
}
