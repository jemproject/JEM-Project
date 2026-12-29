<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;

require_once __DIR__ . '/registrationaccesspolicy.class.php';

/**
 * Applies one waiting-list promotion policy to frontend and backend workflows.
 */
final class JemWaitingListPromotion
{
    public const MODE_AUTOMATIC = 'automatic';
    public const MODE_MANUAL = 'manual';
    public const STRATEGY_STRICT = 'strict';
    /** @deprecated Kept for callers using the former fill strategy. All automatic promotions now respect queue order. */
    public const STRATEGY_FILL = 'fill';

    /**
     * A pending request has priority even when there are free places.
     * Match automatic promotion eligibility and keep guest registrations in the queue.
     */
    public static function hasPriority($db, int $eventId): bool
    {
        $query = $db->getQuery(true)
            ->select('1')
            ->from($db->quoteName('#__jem_register') . ' AS q')
            ->where('q.event = ' . $eventId)
            ->where('q.status = 1 AND q.waiting = 1')
            ->where("(q.uid IS NULL OR q.uid = 0 OR EXISTS (SELECT 1 FROM #__users AS u"
                . " WHERE u.id = q.uid AND u.block = 0 AND TRIM(COALESCE(u.activation, '')) IN ('', '0')))");
        $db->setQuery($query, 0, 1);

        return (bool) $db->loadResult();
    }

    /**
     * Reconcile or manually promote waiting registrations for one event.
     *
     * The result defines success, promoted IDs, capacity before/after,
     * waiting counts, notification state and a machine-readable reason.
     */
    public static function promote($eventId, array $options = array())
    {
        $eventId = (int) $eventId;
        $mode = ($options['mode'] ?? self::MODE_AUTOMATIC) === self::MODE_MANUAL
            ? self::MODE_MANUAL
            : self::MODE_AUTOMATIC;
        $result = self::newResult($eventId, $mode);

        if ($eventId < 1) {
            $result->reason = 'invalid_event';
            return $result;
        }

        $jemsettings = JemHelper::config();
        // Older sites may still store 'fill'. Only an explicit manual promotion can pass a group.
        $strategy = self::STRATEGY_STRICT;
        $result->strategy = $mode === self::MODE_AUTOMATIC ? $strategy : self::MODE_MANUAL;

        $selectedIds = self::normaliseIds($options['registrationIds'] ?? array());
        $excludedIds = self::normaliseIds($options['excludeIds'] ?? array());
        $notify = !array_key_exists('notify', $options) || (bool) $options['notify'];
        $force = !empty($options['force']);
        $actorId = (int) ($options['actorId'] ?? Factory::getApplication()->getIdentity()->id);
        $source = (string) ($options['source'] ?? ($mode === self::MODE_MANUAL ? 'manual' : 'automatic'));

        if ($mode === self::MODE_AUTOMATIC) {
            $source .= '.' . $strategy;
        }

        if ($mode === self::MODE_MANUAL && !$selectedIds) {
            $result->reason = 'no_selection';
            return $result;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        try {
            $db->transactionStart();

            $query = $db->getQuery(true)
                ->select(array(
                    'maxplaces', 'waitinglist', 'reservedplaces', 'event_status',
                    'dates', 'times', 'start_utc', 'timezone_mode', 'timezone', 'locid',
                    'published', 'publish_up', 'publish_down',
                    'registra', 'registra_from', 'registra_until',
                ))
                ->from($db->quoteName('#__jem_events'))
                ->where($db->quoteName('id') . ' = ' . $eventId);
            $db->setQuery((string) $query . ' FOR UPDATE');
            $event = $db->loadObject();

            if (!$event) {
                throw new RuntimeException('event_not_found');
            }

            $statusMessage = JemRegistrationAccessPolicy::eventStatusMessage($event);
            if ($statusMessage !== '') {
                $result->success = $mode === self::MODE_AUTOMATIC;
                $result->skipped = true;
                $result->reason = $statusMessage === 'COM_JEM_EVENT_REGISTRATION_CANCELLED'
                    ? 'event_cancelled' : 'event_postponed';
                self::loadAvailability($result);
                $db->transactionCommit();
                return $result;
            }

            // Automatic reconciliation must not change attendance after the event starts.
            // Use the event/venue/Joomla timezone policy; authorised manual corrections remain possible.
            if ($mode === self::MODE_AUTOMATIC && !empty($event->dates)) {
                $eventStart = JemHelper::getEventStartTimestamp($event);
                if ($eventStart > 0 && time() >= $eventStart) {
                    $result->success = true;
                    $result->skipped = true;
                    $result->reason = 'event_started';
                    self::loadAvailability($result);
                    $db->transactionCommit();
                    return $result;
                }
            }

            // Automatic reconciliation follows the stored UTC publication window.
            // Explicit manual corrections retain their existing permission and capacity checks.
            if ($mode === self::MODE_AUTOMATIC
                && JemRegistrationAccessPolicy::invitationEventMessage($event)
                    === 'COM_JEM_INVITATION_PUBLISH_FIRST') {
                $result->success = true;
                $result->skipped = true;
                $result->reason = 'event_not_published';
                self::loadAvailability($result);
                $db->transactionCommit();
                return $result;
            }

            if ($mode === self::MODE_AUTOMATIC
                && !(int) ($jemsettings->waitinglist_automatic ?? 1)) {
                $result->success = true;
                $result->skipped = true;
                $result->reason = 'automatic_disabled';
                self::loadAvailability($result);
                $db->transactionCommit();
                return $result;
            }

            // Automatic confirmation follows the signup window, including global Yes/No priority.
            // Existing queue rows are retained; authorised manual corrections remain unchanged.
            if ($mode === self::MODE_AUTOMATIC) {
                $registrationSetting = (int) ($jemsettings->showfroregistra ?? 0);
                $effectiveEvent = clone $event;
                if ($registrationSetting === 1) {
                    $effectiveEvent->registra = 1;
                } elseif ($registrationSetting !== 2) {
                    $effectiveEvent->registra = 0;
                }
                if (JemHelper::getEventRegistrationWindowState($effectiveEvent) !== 'open') {
                    $result->success = true;
                    $result->skipped = true;
                    $result->reason = 'registration_window_closed';
                    self::loadAvailability($result);
                    $db->transactionCommit();
                    return $result;
                }
            }

            // A closed waiting list still allows manual resolution of existing waiting rows.
            if (($mode === self::MODE_AUTOMATIC && !(int) $event->waitinglist)
                || (int) $event->maxplaces < 1) {
                $db->transactionCommit();
                $result->success = true;
                $result->skipped = true;
                $result->reason = 'waiting_list_unavailable';
                return $result;
            }

            $query = $db->getQuery(true)
                ->select(array('id', 'event', 'uid', 'status', 'waiting', 'places', 'uregdate'))
                ->from($db->quoteName('#__jem_register'))
                ->where($db->quoteName('event') . ' = ' . $eventId)
                ->where($db->quoteName('status') . ' = 1')
                ->order($db->quoteName('uregdate') . ' ASC')
                ->order($db->quoteName('id') . ' ASC');
            $db->setQuery((string) $query . ' FOR UPDATE');
            $registrations = (array) $db->loadObjectList();

            $registeredPlaces = (int) $event->reservedplaces;
            $waiting = array();

            foreach ($registrations as $registration) {
                $registration->places = max(1, (int) $registration->places);

                if ((int) $registration->waiting === 1) {
                    $waiting[(int) $registration->id] = $registration;
                } else {
                    $registeredPlaces += $registration->places;
                }
            }

            $available = max(0, (int) $event->maxplaces - $registeredPlaces);
            $result->availableBefore = $available;
            $result->waitingBefore = count($waiting);

            // Keep every stored waiting row in the counts; filter owner eligibility below.
            // uid=0 retains its existing guest/legacy behaviour.
            $eligibleWaiting = $waiting;
            $ownerIds = array_values(array_unique(array_filter(array_map(
                static fn ($registration): int => (int) $registration->uid,
                $waiting
            ), static fn (int $uid): bool => $uid > 0)));
            if ($ownerIds) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__users'))
                    ->whereIn($db->quoteName('id'), $ownerIds);
                // Skip inactive accounts only for automatic promotion; preserve queue/history and uid=0.
                if ($mode === self::MODE_AUTOMATIC) {
                    $query->where($db->quoteName('block') . ' = 0')
                        ->where('TRIM(COALESCE(' . $db->quoteName('activation') . ", '')) IN ('', '0')");
                }
                $db->setQuery($query);
                $existingOwners = array_fill_keys(array_map('intval', (array) $db->loadColumn()), true);
                foreach ($eligibleWaiting as $id => $registration) {
                    if ((int) $registration->uid > 0 && !isset($existingOwners[(int) $registration->uid])) {
                        unset($eligibleWaiting[$id]);
                    }
                }
            }

            if ($mode === self::MODE_MANUAL) {
                if (array_diff($selectedIds, array_keys($waiting))) {
                    throw new RuntimeException('selection_not_waiting');
                }

                if (array_diff($selectedIds, array_keys($eligibleWaiting))) {
                    throw new RuntimeException('selected_user_missing');
                }

                $candidates = array_values(array_intersect_key($eligibleWaiting, array_flip($selectedIds)));
                $required = array_sum(array_map(static function ($registration) {
                    return (int) $registration->places;
                }, $candidates));

                if (!$force && $required > $available) {
                    throw new RuntimeException('capacity_exceeded');
                }

                $promoted = $candidates;
            } else {
                $candidates = array_values(array_diff_key($eligibleWaiting, array_flip($excludedIds)));
                $promoted = self::selectForAvailablePlaces($candidates, $available, $strategy);
            }

            if (!$promoted) {
                $db->transactionCommit();
                $result->success = true;
                $result->availableAfter = $available;
                $result->waitingAfter = count($waiting);
                $result->reason = 'nothing_to_promote';
                return $result;
            }

            $promotedIds = array_map(static function ($registration) {
                return (int) $registration->id;
            }, $promoted);
            $usedPlaces = array_sum(array_map(static function ($registration) {
                return (int) $registration->places;
            }, $promoted));

            $query = $db->getQuery(true)
                ->update($db->quoteName('#__jem_register'))
                ->set($db->quoteName('waiting') . ' = 0')
                ->where($db->quoteName('event') . ' = ' . $eventId)
                ->where($db->quoteName('status') . ' = 1')
                ->where($db->quoteName('waiting') . ' = 1')
                ->where($db->quoteName('id') . ' IN (' . implode(',', $promotedIds) . ')');
            $db->setQuery($query);
            $db->execute();
            $db->transactionCommit();
            Factory::getCache('com_jem')->clean();

            // The state change is committed before external notifications.
            // A mailer failure must never report that the promotion was rolled back.
            $result->success = true;
            $result->promotedIds = $promotedIds;
            $result->promotedPlaces = $usedPlaces;
            $result->availableAfter = $force ? $available - $usedPlaces : max(0, $available - $usedPlaces);
            $result->waitingAfter = count($waiting) - count($promotedIds);
            $result->notified = $notify;
            $result->forced = $force;

            $transitions = array();

            foreach ($promoted as $before) {
                $after = clone $before;
                $after->waiting = 0;
                $transition = JemRegistrationTransition::create($before, $after, $actorId, $source);
                $transition->forced = $force;
                $transitions[] = $transition;
            }

            try {
                PluginHelper::importPlugin('jem');
                PluginHelper::importPlugin('actionlog', 'jem');
                $dispatcher = JemFactory::getDispatcher();

                if ($notify) {
                    foreach ($promoted as $index => $before) {
                        $after = clone $before;
                        $after->waiting = 0;
                        JemRegistrationTransition::dispatchStatusMail($dispatcher, $after, $transitions[$index]);
                    }
                }

                JemRegistrationTransition::dispatchAudit($dispatcher, $transitions);
            } catch (Throwable $notificationError) {
                $result->reason = 'notification_failed';
                $result->notificationError = $notificationError->getMessage();
            }

            return $result;
        } catch (Throwable $e) {
            try {
                $db->transactionRollback();
            } catch (Throwable $rollbackError) {
                // Preserve the original failure reason.
            }

            $result->reason = $e->getMessage();
            return $result;
        }
    }

    public static function selectForAvailablePlaces(array $registrations, $available, $strategy = self::STRATEGY_STRICT)
    {
        $available = max(0, (int) $available);
        $selected = array();

        foreach ($registrations as $registration) {
            $places = max(1, (int) ($registration->places ?? 1));

            if ($places <= $available) {
                $selected[] = $registration;
                $available -= $places;
            } else {
                // Preserve FIFO fairness: do not let a later registration
                // overtake the first waiting request that cannot yet be met.
                break;
            }
        }

        return $selected;
    }

    public static function availability($eventId)
    {
        $result = self::newResult((int) $eventId, 'status');
        self::loadAvailability($result);
        $result->success = (int) $eventId > 0;
        return $result;
    }

    private static function loadAvailability($result)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array(
                'e.maxplaces',
                'e.waitinglist',
                'e.reservedplaces',
                'COUNT(CASE WHEN r.status = 1 AND r.waiting = 1 THEN 1 END) AS waiting_count',
                'COALESCE(SUM(CASE WHEN r.status = 1 AND r.waiting = 0 THEN r.places ELSE 0 END), 0) AS registered_places',
            ))
            ->from($db->quoteName('#__jem_events', 'e'))
            ->join('LEFT', $db->quoteName('#__jem_register', 'r') . ' ON r.event = e.id')
            ->where('e.id = ' . (int) $result->eventId)
            ->group(array('e.maxplaces', 'e.waitinglist', 'e.reservedplaces'));
        $db->setQuery($query);
        $row = $db->loadObject();

        if ($row) {
            $result->availableBefore = max(0, (int) $row->maxplaces - (int) $row->reservedplaces - (int) $row->registered_places);
            $result->availableAfter = $result->availableBefore;
            $result->waitingBefore = (int) $row->waiting_count;
            $result->waitingAfter = $result->waitingBefore;
            $result->waitingListEnabled = (bool) $row->waitinglist;
            $result->maxPlaces = (int) $row->maxplaces;
        }
    }

    private static function normaliseIds($ids)
    {
        $ids = array_map('intval', (array) $ids);
        return array_values(array_unique(array_filter($ids)));
    }

    private static function newResult($eventId, $mode)
    {
        return (object) array(
            'success' => false,
            'eventId' => (int) $eventId,
            'mode' => (string) $mode,
            'promotedIds' => array(),
            'promotedPlaces' => 0,
            'availableBefore' => 0,
            'availableAfter' => 0,
            'waitingBefore' => 0,
            'waitingAfter' => 0,
            'notified' => false,
            'forced' => false,
            'skipped' => false,
            'reason' => '',
            'waitingListEnabled' => false,
            'maxPlaces' => 0,
            'strategy' => self::STRATEGY_STRICT,
        );
    }
}
