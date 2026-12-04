<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\Registry\Registry;

require_once __DIR__ . '/attendeeeditoraccess.class.php';

/** Guest booking settings for an already authorised frontend event editor. */
final class JemGuestBookingSettings
{
    /**
     * Decide who can change guest booking after the normal event create/edit check.
     * @param object $actor Authenticated editor.
     * @param object|null $event Stored event, or null/a new item for event creation.
     * @return bool Whether the editor is the organiser, a JEM administrator or a reservation manager.
     */
    public static function canConfigure(object $actor, ?object $event): bool
    {
        return !empty($actor->id) && empty($actor->block)
            && (empty($event->id) || (int) $actor->id === (int) $event->created_by
                || $actor->authorise('core.manage', 'com_jem') || JemAttendeeEditorAccess::canManage($actor));
    }

    /**
     * Apply the public booking mode and preserve the backend-only OTP request limit.
     * @param array $attributes Submitted event attributes.
     * @param object|null $event Stored event, or null for a new event.
     * @param bool $canConfigure Whether the current editor may change the mode.
     * @return array Attributes to persist.
     */
    public static function frontendAttributes(array $attributes, ?object $event, bool $canConfigure): array
    {
        $mode = $attributes['guest_booking'] ?? null;
        $stored = new Registry($event->attribs ?? []);
        foreach (['guest_booking', 'guest_booking_ip_limit'] as $key) {
            unset($attributes[$key]);
            if ($stored->exists($key)) {
                $attributes[$key] = $stored->get($key);
            }
        }
        if ($canConfigure && $mode !== null) {
            if (!in_array($mode, [0, 1, 2, '0', '1', '2'], true)) {
                throw new InvalidArgumentException('COM_JEM_GUEST_OPTION_INVALID');
            }
            $attributes['guest_booking'] = (int) $mode;
        }
        return $attributes;
    }
}
