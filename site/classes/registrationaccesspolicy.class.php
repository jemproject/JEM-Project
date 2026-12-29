<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once __DIR__ . '/registrationtransition.class.php';

/**
 * Immutable result of a frontend self-registration access check.
 */
final class JemRegistrationAccessDecision
{
    private bool $allowed;
    private string $reason;
    private string $messageKey;

    public function __construct(bool $allowed, string $reason, string $messageKey = '')
    {
        $this->allowed = $allowed;
        $this->reason = $reason;
        $this->messageKey = $messageKey;
    }

    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getMessageKey(): string
    {
        return $this->messageKey;
    }
}

/**
 * Authoritative policy for a user changing their own event registration.
 *
 * Rendering a form is never treated as authorisation. Every selected event,
 * including each occurrence of a series, must pass this policy immediately
 * before the model prepares any database write.
 */
final class JemRegistrationAccessPolicy
{
    public const ALLOWED = 'allowed';
    public const INVALID_RESPONSE = 'invalid_response';
    public const AUTHENTICATION_REQUIRED = 'authentication_required';
    public const EVENT_NOT_VIEWABLE = 'event_not_viewable';
    public const REGISTRATION_DISABLED = 'registration_disabled';
    public const REGISTRATION_CLOSED = 'registration_closed';
    public const INVITATION_REQUIRED = 'invitation_required';
    public const REGISTRATION_NOT_FOUND = 'registration_not_found';
    public const CANCELLATION_CLOSED = 'cancellation_closed';
    public const AGE_UNKNOWN = 'age_unknown';
    public const AGE_RESTRICTED = 'age_restricted';

    /**
     * Return the explanation for an event whose bookings are suspended.
     *
     * @param object|array|null $event Authoritative event data.
     * @return string Language key, or an empty string when the status permits bookings.
     */
    public static function eventStatusMessage($event): string
    {
        $event = is_array($event) ? (object) $event : $event;
        $status = strtolower(trim((string) self::value($event, 'event_status', '')));

        return array(
            'cancelled' => 'COM_JEM_EVENT_REGISTRATION_CANCELLED',
            'postponed' => 'COM_JEM_EVENT_REGISTRATION_POSTPONED',
        )[$status] ?? '';
    }

    /**
     * Check publication before creating or delivering an invitation.
     *
     * @param object|array|null $event Authoritative event, or null before its first save.
     * @param string|null $now UTC SQL datetime; defaults to the current instant.
     * @return string Explanation key, or an empty string when invitations are allowed.
     */
    public static function invitationEventMessage($event, ?string $now = null): string
    {
        $message = self::reservationEventMessage($event, $now);
        return $message === 'COM_JEM_EVENT_REGISTRATION_UNPUBLISHED' ? 'COM_JEM_INVITATION_PUBLISH_FIRST' : $message;
    }

    /** New bookings require a live occurrence, including when an organiser adds the attendee. */
    public static function reservationEventMessage($event, ?string $now = null): string
    {
        $event = is_array($event) ? (object) $event : $event;
        $now = $now ?? gmdate('Y-m-d H:i:s');
        $up = (string) self::value($event, 'publish_up', '');
        $down = (string) self::value($event, 'publish_down', '');
        if ((int) self::value($event, 'published', 0) !== 1
            || ($up !== '' && $up !== '0000-00-00 00:00:00' && $up > $now)
            || ($down !== '' && $down !== '0000-00-00 00:00:00' && $down <= $now)) {
            return 'COM_JEM_EVENT_REGISTRATION_UNPUBLISHED';
        }

        return self::eventStatusMessage($event);
    }

    /**
     * Identify new invitations without blocking withdrawal or edits to existing records.
     *
     * @param object|null $before Stored registration.
     * @param object $after Proposed registration.
     * @return bool Whether this operation creates, reactivates or extends an invitation.
     */
    public static function addsInvitation($before, $after): bool
    {
        return (int) ($after->status ?? -1) === 0 && (!is_object($before)
            || (int) ($before->status ?? -1) !== 0
            || (int) ($before->uid ?? 0) !== (int) ($after->uid ?? 0)
            || (int) ($before->event ?? 0) !== (int) ($after->event ?? 0)
            || (int) ($after->places ?? 0) > (int) ($before->places ?? 0));
    }

    /**
     * Identify new reservations, extra places, reactivations and promotions.
     * Cancellations, reductions and non-booking edits preserve existing records.
     *
     * @param object|null $before Stored registration before this operation.
     * @param object $after Normalised registration proposed by this operation.
     * @return bool Whether the change requires an event that accepts bookings.
     */
    public static function addsReservation($before, $after): bool
    {
        $newStatus = JemRegistrationTransition::logicalStatus($after);
        if (!in_array($newStatus, array(1, 2), true)) {
            return false;
        }

        $oldStatus = JemRegistrationTransition::logicalStatus($before);

        return !is_object($before)
            || !in_array($oldStatus, array(1, 2), true)
            || (int) ($before->uid ?? 0) !== (int) ($after->uid ?? 0)
            || max(1, (int) ($after->places ?? 1)) > max(1, (int) ($before->places ?? 1))
            || ($oldStatus === 2 && $newStatus === 1);
    }

    /**
     * Detect a changed date or time saved without confirming a postponed event.
     *
     * @param object|null $before Previously stored event.
     * @param array $after Normalised submitted fields; omitted fields retain their values.
     * @return bool Whether the editor needs a reminder to select Rescheduled.
     */
    public static function postponedScheduleChanged($before, array $after): bool
    {
        if (!is_object($before)) {
            return false;
        }
        $status = $after['event_status'] ?? self::value($before, 'event_status', '');
        if (strtolower(trim((string) $status)) !== 'postponed') {
            return false;
        }

        foreach (array('dates', 'enddates', 'times', 'endtimes') as $field) {
            if (!array_key_exists($field, $after)) {
                continue;
            }
            $oldValue = (string) self::value($before, $field, '');
            $newValue = (string) $after[$field];
            if (in_array($field, array('times', 'endtimes'), true)) {
                $oldValue = preg_match('/^\d{2}:\d{2}$/D', $oldValue) ? $oldValue . ':00' : $oldValue;
                $newValue = preg_match('/^\d{2}:\d{2}$/D', $newValue) ? $newValue . ':00' : $newValue;
            }
            if ($oldValue !== $newValue) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a registration window without trusting the rendered form.
     * The event start is always the final boundary, even in the unlimited mode.
     */
    public static function registrationWindowState(
        int $mode,
        int $eventStart,
        int $from,
        int $until,
        int $now
    ): string {
        if (!in_array($mode, array(1, 2), true)) {
            return 'disabled';
        }

        if ($eventStart > 0 && $now >= $eventStart) {
            return 'closed';
        }

        if ($mode === 1) {
            return 'open';
        }

        if ($from > 0 && $now < $from) {
            return 'not_started';
        }

        if ($until > 0 && $now >= $until) {
            return 'closed';
        }

        return 'open';
    }

    /** Return the effective frontend cancellation deadline in UTC seconds. */
    public static function unregistrationDeadline(int $mode, int $eventStart, int $until): int
    {
        if (!in_array($mode, [1, 2], true)) {
            return 0;
        }
        if ($mode === 2 && $until > 0) {
            return $eventStart > 0 ? min($eventStart, $until) : $until;
        }
        return $eventStart > 0 ? max(1, $eventStart - 3600) : 0;
    }

    /**
     * Resolve a cancellation window. A configured deadline can only shorten,
     * never extend, the time before the event starts.
     */
    public static function unregistrationWindowState(
        int $mode,
        int $eventStart,
        int $until,
        int $now
    ): string {
        if (!in_array($mode, array(1, 2), true)) {
            return 'disabled';
        }

        if ($eventStart > 0 && $now >= $eventStart) {
            return 'closed';
        }

        $deadline = self::unregistrationDeadline($mode, $eventStart, $until);
        if ($deadline > 0 && $now >= $deadline) {
            return 'closed';
        }

        return 'open';
    }

    /**
     * Decide whether a frontend user may register or cancel their own place.
     *
     * Positive responses and initial negative answers require
     * a currently published, viewable event plus all registration settings.
     * A cancellation only releases an existing row owned by the current user;
     * it remains possible after visibility changes so capacity is not trapped.
     */
    public static function decide(
        $user,
        $event,
        $settings,
        $registration,
        int $status,
        bool $publishedNow,
        bool $registrationOpen,
        bool $unregistrationOpen,
        string $ageState = 'unrestricted'
    ): JemRegistrationAccessDecision {
        if (!in_array($status, array(-1, 1), true)) {
            return self::deny(self::INVALID_RESPONSE, 'COM_JEM_ATTENDEES_STATUS_UNKNOWN');
        }

        $userId = (int) self::value($user, 'id', 0);
        $guest = (bool) self::value($user, 'guest', $userId < 1);
        $blocked = (bool) self::value($user, 'block', false);

        if ($userId < 1 || $guest || $blocked) {
            return self::deny(self::AUTHENTICATION_REQUIRED, 'JERROR_ALERTNOAUTHOR');
        }

        if ($status < 0 && self::hasOwnedRegistration($registration)) {
            $currentStatus = (int) self::value($registration, 'status', 0);
            if (in_array($currentStatus, array(1, 2), true) && !$unregistrationOpen) {
                return self::deny(self::CANCELLATION_CLOSED, 'COM_JEM_ERROR_ANNULATION_NOT_ALLOWED');
            }

            return self::allow();
        }

        // A first "not attending" answer is not a cancellation. It must be
        // explicitly requested by the event and pass the normal access checks.
        if ($status < 0 && !(bool) self::value($event, 'requestanswer', false)) {
            return self::deny(self::REGISTRATION_NOT_FOUND, 'COM_JEM_REGISTRATION_NOT_FOUND');
        }

        if (!$publishedNow || !self::eventIsViewable($event)) {
            return self::deny(self::EVENT_NOT_VIEWABLE, 'COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND');
        }

        if (!self::registrationIsEnabled($settings, $event)) {
            return self::deny(self::REGISTRATION_DISABLED, 'COM_JEM_EVENT_REGISTRATION_CLOSED');
        }

        $statusMessage = self::eventStatusMessage($event);
        if ($statusMessage !== '') {
            return self::deny(self::REGISTRATION_CLOSED, $statusMessage);
        }

        if ($status > 0 && self::needsRegistrationCapacity($settings, $event)) {
            return self::deny(self::REGISTRATION_CLOSED, 'COM_JEM_EVENT_REGISTRATION_CAPACITY_UNAVAILABLE');
        }

        if (!$registrationOpen) {
            return self::deny(self::REGISTRATION_CLOSED, 'COM_JEM_EVENT_REGISTRATION_CLOSED');
        }

        if ($ageState === 'unknown') {
            return self::deny(self::AGE_UNKNOWN, 'COM_JEM_AGE_ACCESS_DATE_OF_BIRTH_REQUIRED');
        }

        if ($ageState === 'restricted') {
            return self::deny(self::AGE_RESTRICTED, 'COM_JEM_AGE_ACCESS_REGISTRATION_DENIED');
        }

        $invitedOnly = (((int) self::value($event, 'reginvitedonly', 0)) & 1) !== 0;
        $invitationsEnabled = (int) self::value($settings, 'regallowinvitation', 0) > 0;
        if ($invitedOnly && $invitationsEnabled && !self::hasOwnedRegistration($registration)) {
            return self::deny(self::INVITATION_REQUIRED, 'COM_JEM_NOT_INVITED');
        }

        return self::allow();
    }

    private static function eventIsViewable($event): bool
    {
        $params = self::value($event, 'params');

        if (is_object($params) && method_exists($params, 'get')) {
            return (bool) $params->get('access-view', false);
        }

        return false;
    }

    /**
     * Check the effective capacity of an event that accepts registrations.
     *
     * @param object $settings JEM settings, including the global registration mode.
     * @param object $event Event with its registration mode and capacity.
     * @return bool Whether the organiser must set a positive maximum number of places.
     */
    public static function needsRegistrationCapacity($settings, $event): bool
    {
        return self::registrationIsEnabled($settings, $event) && (int) self::value($event, 'maxplaces', 0) < 1;
    }

    private static function registrationIsEnabled($settings, $event): bool
    {
        $globalMode = (int) self::value($settings, 'showfroregistra', 0);
        $eventMode = (int) self::value($event, 'registra', 0);

        return $globalMode === 1
            || ($globalMode === 2 && (($eventMode & 1) !== 0 || ($eventMode & 2) !== 0));
    }

    private static function hasOwnedRegistration($registration): bool
    {
        return is_object($registration) && (int) self::value($registration, 'id', 0) > 0;
    }

    private static function value($source, string $name, $default = null)
    {
        if (!is_object($source)) {
            return $default;
        }

        if (method_exists($source, 'get')) {
            return $source->get($name, $default);
        }

        return property_exists($source, $name) ? $source->$name : $default;
    }

    private static function allow(): JemRegistrationAccessDecision
    {
        return new JemRegistrationAccessDecision(true, self::ALLOWED);
    }

    private static function deny(string $reason, string $messageKey): JemRegistrationAccessDecision
    {
        return new JemRegistrationAccessDecision(false, $reason, $messageKey);
    }
}
