<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

/** Read delivery evidence for the booking holder, independently of administrator mail. */
final class JemOrderFeedback
{
    /**
     * Report the mailer's recorded outcome for one completed registration revision.
     *
     * @param object $db Database connection.
     * @param int $registrationId Confirmed registration ID from the server-side review.
     * @param int $revision Revision that triggered the notification.
     * @param int $userId Authenticated booking holder.
     * @return string Translation key; sent means accepted by the configured mail transport.
     */
    public static function notification(object $db, int $registrationId, int $revision, int $userId): string
    {
        $states = (array) $db->setQuery('SELECT state FROM #__jem_notifications WHERE registration_id=' . $registrationId
            . ' AND registration_revision=' . $revision . ' AND recipient_user_id=' . $userId
            . " AND recipient_type='user' AND reminder_definition_id IS NULL ORDER BY id DESC")->loadColumn();
        if (in_array('sent', $states, true)) {
            return 'COM_JEM_ORDER_EMAIL_SENT';
        }
        if (array_intersect(['queued', 'processing', 'scheduled'], $states)) {
            return 'COM_JEM_ORDER_EMAIL_PENDING';
        }
        if (in_array('failed', $states, true)) {
            return 'COM_JEM_ORDER_NOTIFICATION_FAILED';
        }
        return 'COM_JEM_ORDER_EMAIL_NOT_CREATED';
    }
}
