<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

/** Shared global reservation-management permission for both Joomla clients. */
final class JemAttendeeEditorAccess
{
    /**
     * Authorise reservation management across all JEM events, independently of content editing.
     * @param object $actor Current Joomla identity.
     * @return bool Whether the active identity may manage reservations globally.
     */
    public static function canManage(object $actor): bool
    {
        return !empty($actor->id) && empty($actor->block)
            && method_exists($actor, 'authorise')
            && ($actor->authorise('core.admin', 'com_jem')
                || $actor->authorise('jem.attendees.manage', 'com_jem'));
    }

    /**
     * Require global reservation management and an existing event.
     * @param object $db Database connection.
     * @param object $actor Authenticated JEM user.
     * @param int $eventId Authoritative event ID, never an alternative posted target.
     * @return void Throws before personal reservation data is returned.
     */
    public static function assertEvent(object $db, object $actor, int $eventId): void
    {
        if (!self::canManage($actor) || $eventId < 1) {
            throw new DomainException('JERROR_ALERTNOAUTHOR', 403);
        }
        $event = $db->setQuery('SELECT id FROM #__jem_events WHERE id=' . $eventId)->loadObject();
        if (!$event) {
            throw new DomainException('JERROR_ALERTNOAUTHOR', 403);
        }
    }

    /**
     * Resolve a reservation's event and check access before reading its details.
     * @param object $db Database connection.
     * @param object $actor Authenticated JEM user.
     * @param int $id Existing registration ID.
     * @return int Authoritative event ID.
     */
    public static function assertReservation(object $db, object $actor, int $id): int
    {
        if (!self::canManage($actor) || $id < 1) {
            throw new DomainException('JERROR_ALERTNOAUTHOR', 403);
        }
        $eventId = (int) $db->setQuery('SELECT event FROM #__jem_register WHERE id=' . $id)->loadResult();
        self::assertEvent($db, $actor, $eventId);
        return $eventId;
    }
}
