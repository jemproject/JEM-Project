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
