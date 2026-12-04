<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Log\Log;
use Joomla\Utilities\ArrayHelper;

/**
 * Controller: Attendees
 */
class JemControllerAttendees extends BaseController
{
    /**
     * Constructor
     */
    public function __construct($config = array()) {
        parent::__construct($config);

        // Register Extra task
        $this->registerTask('add',   'edit');
        $this->registerTask('apply', 'save');

        $this->registerTask('onWaitinglist',  'toggleStatus');
        $this->registerTask('offWaitinglist', 'toggleStatus');

        $this->registerTask('setNotAttending','setStatus');
        $this->registerTask('setAttending',   'setStatus');
        $this->registerTask('setWaitinglist', 'setStatus');
    }

    /**
     * Check whether the current user can manage attendees in the backend.
     *
     * @return void
     */
    private function assertCanManageAttendees()
    {
        if (!JemHelperBackend::canManage('jem.attendees.manage')) {
            throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
    }

    /**
     * Keep registrations belonging to deferred priced events read-only.
     */
    private function assertCommerceMutationAllowedForEvent($eventId)
    {
        if (JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING)) {
            return;
        }

        $eventId = (int) $eventId;
        if ($eventId < 1) {
            return;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('pricing_mode'))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' = ' . $eventId);
        $db->setQuery($query);

        if (in_array((string) $db->loadResult(), array('single', 'multiple', 'priced'), true)) {
            throw new Exception(Text::_('COM_JEM_PRICED_REGISTRATION_COMMERCE_READ_ONLY'), 403);
        }
    }

    /**
     * Delete attendees
     *
     * @return true on sucess
     * @access private
     */
    public function remove() {
        // Check for request forgeries.
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));
        $this->assertCanManageAttendees();

        $jinput = Factory::getApplication()->input;
        $cid = $jinput->get('cid',  0, 'array');
        $eventid = $jinput->getInt('eventid');

        if (!is_array($cid) || count($cid) < 1) {
            throw new Exception(Text::_('COM_JEM_SELECT_ITEM_TO_DELETE'), 500);
        }

        ArrayHelper::toInteger($cid);
        $cid = array_filter($cid);

        if (empty($cid) || $eventid < 1) {
            throw new Exception(Text::_('COM_JEM_SELECT_ITEM_TO_DELETE'), 500);
        }
        $this->assertCommerceMutationAllowedForEvent($eventid);

        PluginHelper::importPlugin('jem');
        PluginHelper::importPlugin('actionlog', 'jem');
        $dispatcher = JemFactory::getDispatcher();

        $modelAttendeeList = $this->getModel('attendees');
        $modelAttendeeItem = $this->getModel('attendee');
        $removed = 0;
        $releasedCapacity = false;

        // We need information about every entry to delete for mailer.
        // But we should first delete the entry and than on success send the mails.
        foreach ($cid as $reg_id) {
            $modelAttendeeItem->setId($reg_id);
            $entry = $modelAttendeeItem->getData();
            if (empty($entry->event) || (int)$entry->event !== (int)$eventid) {
                $error = true;
                continue;
            }
            if ($modelAttendeeList->remove(array($reg_id), $eventid)) {
                $removed++;
                JemRegistrationTransition::dispatchDeletionMail($dispatcher, $entry);
                $dispatcher->triggerEvent('onJemAfterAttendeeDelete', array($entry));
                $releasedCapacity = $releasedCapacity || JemRegistrationTransition::releasesCapacity($entry);
            } else {
                $error = true;
            }
        }
        if (!empty($error)) {
            Factory::getApplication()->enqueueMessage($modelAttendeeList->getError() ?: Text::_('JERROR_AN_ERROR_HAS_OCCURRED'), 'warning');
        }

        if ($releasedCapacity) {
            JemHelper::reconcileWaitingList($eventid, array('source' => 'administrator.attendees.remove'));
        }

        $cache = Factory::getCache('com_jem');
        $cache->clean();

        $msg = $removed ? $removed . ' ' . Text::_('COM_JEM_REGISTERED_USERS_DELETED') : null;

        $this->setRedirect('index.php?option=com_jem&view=attendees&eventid=' . $eventid, $msg);
    }

    /**
     * Function to export
     */
    public function export() {
        // Check for request forgeries
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));
        $this->assertCanManageAttendees();

        header('Content-Description: File Transfer');
        header('Content-Type: text/csv; charset=utf-8');
        header('Expires: ' . gmdate('D, d M Y H:i:s') . ' GMT');
        header('Content-Disposition: attachment; filename="attendees_'.date('Y-m-d').'.csv"');
        header('Content-Transfer-Encoding: binary');
        header('Pragma: no-cache');

        echo "\xEF\xBB\xBF"; // Add BOM

        $model = $this->getModel('attendees');
        $model->getCsv();
        jexit();
    }

    /**
     * redirect to events page
     */
    public function back() {
        $this->setRedirect('index.php?option=com_jem&view=events');
    }

    /**
     * Function to change status
     */
    public function toggleStatus() {
        // Check for request forgeries
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));
        $this->assertCanManageAttendees();

        $app  = Factory::getApplication();
        $pks  = $app->input->get('cid', array(), 'array');
        $task = $this->getTask();
        $redirectEvent = $app->input->getInt('eventid', 0);

        if (empty($pks)) {
            Factory::getApplication()->enqueueMessage(Text::_('JERROR_NO_ITEMS_SELECTED'), 'warning');
        } else {
            ArrayHelper::toInteger($pks);
            $pks = array_filter($pks);
            $model = $this->getModel('attendee');

            PluginHelper::importPlugin('jem');
            PluginHelper::importPlugin('actionlog', 'jem');
            $dispatcher = JemFactory::getDispatcher();

            foreach ($pks AS $pk) {
                $model->setId($pk);
                $attendee = $model->getData();
                if (empty($attendee->event)) {
                    continue;
                }
                $this->assertCommerceMutationAllowedForEvent((int) $attendee->event);
                $redirectEvent = (int)$attendee->event;
                $after = clone $attendee;
                $after->status = JemRegistrationTransition::ATTENDING;
                $after->waiting = $attendee->waiting ? 0 : 1;
                $transition = JemRegistrationTransition::create(
                    $attendee,
                    $after,
                    (int) $app->getIdentity()->id,
                    'administrator.attendees.waitinglist'
                );
                unset($promotion);

                if ($attendee->waiting) {
                    $force = $app->input->getBool('waitinglist_force', false);

                    if ($force && !$app->getIdentity()->authorise('core.admin', 'com_jem')) {
                        throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
                    }

                    $promotion = JemWaitingListPromotion::promote((int) $attendee->event, array(
                        'mode' => JemWaitingListPromotion::MODE_MANUAL,
                        'registrationIds' => array((int) $attendee->id),
                        'notify' => $app->input->getBool('waitinglist_notify', true),
                        'force' => $force,
                        'actorId' => (int) $app->getIdentity()->id,
                        'source' => $force ? 'administrator.waitinglist.force' : 'administrator.attendees.manual',
                    ));
                    $res = $promotion->success && in_array((int) $attendee->id, $promotion->promotedIds, true);
                } else {
                    $res = $model->toggle();
                }

                if ($res && !$attendee->waiting) {
                    JemRegistrationTransition::dispatchStatusMail($dispatcher, $after, $transition);
                    JemRegistrationTransition::dispatchAudit($dispatcher, array($transition));

                    if (JemRegistrationTransition::releasesCapacity($attendee, $after)) {
                        JemHelper::reconcileWaitingList((int) $attendee->event, array(
                            'source' => 'administrator.attendees.waitinglist',
                            'excludeIds' => array($pk),
                        ));
                    }

                    $msg = Text::_('COM_JEM_ADDED_TO_WAITING');
                    $type = 'message';
                } elseif ($res) {
                    $msg = Text::_('COM_JEM_ADDED_TO_ATTENDING');
                    $type = 'message';
                } else {
                    $reason = isset($promotion)
                        && in_array($promotion->reason, array('capacity_exceeded', 'selected_user_missing', 'event_cancelled', 'event_postponed'), true)
                        ? self::promotionErrorMessage($promotion->reason)
                        : $model->getError();
                    $msg = Text::_('COM_JEM_WAITINGLIST_TOGGLE_ERROR') . ': ' . $reason;
                    $type = 'error';
                }

                if ($task !== 'toggleStatus') {
                    $app->enqueueMessage($msg, $type);
                }
            }
        }

        if ($task === 'toggleStatus') {
            # here we are selecting more rows so a general message would be better
            $msg = Text::_('COM_JEM_ATTENDEES_CHANGEDSTATUS');
            $type = "message";
            $app->enqueueMessage($msg, $type);
        }

        $this->setRedirect('index.php?option=com_jem&view=attendees&eventid=' . $redirectEvent);
        $this->redirect();
    }

    /**
     * logic to create the edit attendee view
     *
     * @access public
     * @return void
     *
     */
    public function edit() {
        // Check for request forgeries.
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));
        $this->assertCanManageAttendees();

        $jinput = Factory::getApplication()->input;
        $jinput->set('view', 'attendee');
        // 'attendee' expects event id as 'event' not 'id'
        $jinput->set('event', $jinput->getInt('eventid'));
        $cid = $jinput->get('cid', array(), 'array');
        $jinput->set('id', (int) ($cid[0] ?? 0));
        $jinput->set('hidemainmenu', '1');

        parent::display();
    }

    /**
     * Method to change status of selected rows.
     *
     * @return  void
     */
    public function setStatus() {
        // Check for request forgeries
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));
        $this->assertCanManageAttendees();

        $app = Factory::getApplication();
        $user = $app->getIdentity();

        $eventid = $app->input->getInt('eventid');
        $this->assertCommerceMutationAllowedForEvent($eventid);
        $ids     = $app->input->get('cid', array(), 'array');
        $values  = array('setWaitinglist' => 2, 'setAttending' => 1, 'setInvited' => 0, 'setNotAttending' => -1);
        $task    = $this->getTask();
        $value   = array_key_exists($task, $values) ? (int) $values[$task] : null;
        $messageType = 'message';

        if ($value === null || !JemRegistrationTransition::isValidStatus($value)) {
            throw new Exception(Text::_('COM_JEM_ATTENDEES_STATUS_UNKNOWN'), 400);
        }

        if (empty($ids)) {
            $message = Text::_('JERROR_NO_ITEMS_SELECTED');
            $messageType = 'warning';
        } else {
            ArrayHelper::toInteger($ids);
            $ids = array_filter($ids);

            // Get the model.
            $model = $this->getModel('attendee');
            $transitions = array();
            $changedIds = array();
            $changedRows = array();

            // Validate the complete selection before changing any row. This
            // prevents cross-event IDs from being updated or notified.
            foreach ($ids as $pk) {
                $model->setId($pk);
                $before = $model->getData();

                if (empty($before->id) || (int) $before->event !== (int) $eventid) {
                    throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
                }

                $after = clone $before;
                JemRegistrationTransition::applyLogicalStatus($after, $value);
                $transition = JemRegistrationTransition::create(
                    $before,
                    $after,
                    (int) $user->id,
                    'administrator.attendees.batch'
                );

                if ($transition->changed) {
                    $changedIds[] = (int) $pk;
                    $changedRows[(int) $pk] = $after;
                    $transitions[] = $transition;
                }
            }

            $waitingPromotionIds = array_map(static function ($transition) {
                return (int) $transition->registrationId;
            }, array_filter($transitions, static function ($transition) {
                return $transition->oldStatus === JemRegistrationTransition::WAITING_LIST
                    && $transition->newStatus === JemRegistrationTransition::ATTENDING;
            }));

            if ($waitingPromotionIds) {
                if (count($waitingPromotionIds) !== count($changedIds)) {
                    $message = Text::_('COM_JEM_WAITINGLIST_PROMOTION_SELECTION_INVALID');
                    $this->setRedirect(Route::_('index.php?option=com_jem&view=attendees&eventid=' . $eventid, false), $message, 'error');
                    return;
                }

                $force = $app->input->getBool('waitinglist_force', false);

                if ($force && !$user->authorise('core.admin', 'com_jem')) {
                    throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
                }

                $promotion = JemWaitingListPromotion::promote($eventid, array(
                    'mode' => JemWaitingListPromotion::MODE_MANUAL,
                    'registrationIds' => $waitingPromotionIds,
                    'notify' => $app->input->getBool('waitinglist_notify', true),
                    'force' => $force,
                    'actorId' => (int) $user->id,
                    'source' => $force ? 'administrator.waitinglist.force' : 'administrator.waitinglist.manual',
                ));
                $message = $promotion->success
                    ? Text::plural('COM_JEM_WAITINGLIST_PROMOTED_N', count($promotion->promotedIds))
                    : self::promotionErrorMessage($promotion->reason);

                if ($promotion->success && $promotion->reason === 'notification_failed') {
                    $app->enqueueMessage(Text::_('COM_JEM_WAITINGLIST_PROMOTION_NOTIFICATION_FAILED'), 'warning');
                }
                $this->setRedirect(
                    Route::_('index.php?option=com_jem&view=attendees&eventid=' . $eventid, false),
                    $message,
                    $promotion->success ? 'message' : 'error'
                );
                return;
            }

            // Publish the items.
            if ($changedIds && !$model->setStatus($changedIds, $value, $eventid)) {
                $message = Text::_($model->getError());
                JemHelper::addLogEntry($message, __METHOD__, Log::ERROR);
                $messageType = 'warning';
            } else {
                PluginHelper::importPlugin('jem');
                PluginHelper::importPlugin('actionlog', 'jem');
                $dispatcher = JemFactory::getDispatcher();

                switch ($value) {
                    case -1:
                        $message = Text::plural('COM_JEM_ATTENDEES_N_ITEMS_NOTATTENDING', count($changedIds));
                        break;
                    case 0:
                        $message = Text::plural('COM_JEM_ATTENDEES_N_ITEMS_INVITED', count($changedIds));
                        break;
                    case 1:
                        $message = Text::plural('COM_JEM_ATTENDEES_N_ITEMS_ATTENDING', count($changedIds));
                        break;
                    case 2:
                        $message = Text::plural('COM_JEM_ATTENDEES_N_ITEMS_WAITINGLIST', count($changedIds));
                        break;
                }

                foreach ($transitions as $transition) {
                    JemRegistrationTransition::dispatchStatusMail(
                        $dispatcher,
                        $changedRows[(int) $transition->registrationId],
                        $transition
                    );
                }

                JemRegistrationTransition::dispatchAudit($dispatcher, $transitions);

                $releasedCapacity = array_filter($transitions, static function ($transition) use ($changedRows) {
                    $after = $changedRows[(int) $transition->registrationId] ?? null;
                    return $transition->oldStatus === JemRegistrationTransition::ATTENDING
                        && JemRegistrationTransition::activePlaces($after) === 0;
                });

                if ($releasedCapacity) {
                    JemHelper::reconcileWaitingList($eventid, array(
                        'source' => 'administrator.attendees.batch',
                        'excludeIds' => $value === JemRegistrationTransition::WAITING_LIST ? $changedIds : array(),
                    ));
                }

                JemHelper::addLogEntry($message, __METHOD__, Log::DEBUG);
            }
        }

        $this->setRedirect(Route::_('index.php?option=com_jem&view=attendees&eventid=' . $eventid, false), $message, $messageType);
    }

    public function renotify()
    {
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));
        $this->assertCanManageAttendees();

        $app = Factory::getApplication();
        $eventid = $app->input->getInt('eventid', 0);
        $ids = $app->input->get('cid', array(), 'array');

        if (empty($ids)) {
            $message = Text::_('JERROR_NO_ITEMS_SELECTED');
            $type = 'warning';
        } else {
            ArrayHelper::toInteger($ids);
            $ids = array_unique(array_filter($ids));

            PluginHelper::importPlugin('jem');
            $dispatcher = JemFactory::getDispatcher();
            $model = $this->getModel('attendee');
            $sent = 0;
            $failed = 0;
            $mailerEnabled = PluginHelper::isEnabled('jem', 'mailer');

            foreach ($ids as $id) {
                $model->setId($id);
                $attendee = $model->getData();

                if (empty($attendee->id) || (int) $attendee->event !== (int) $eventid || !$mailerEnabled) {
                    continue;
                }

                $transition = JemRegistrationTransition::create(
                    $attendee,
                    $attendee,
                    (int) $app->getIdentity()->id,
                    'backend.renotify'
                );

                if (JemRegistrationTransition::dispatchStatusMail(
                    $dispatcher,
                    $attendee,
                    $transition,
                    true,
                    true,
                    true
                )) {
                    ++$sent;
                } else {
                    ++$failed;
                }
            }

            if (!$mailerEnabled) {
                $app->enqueueMessage(Text::_('COM_JEM_GLOBAL_MAILERPLUGIN_DISABLED'), 'notice');
            }

            $message = Text::plural('COM_JEM_ATTENDEE_REGISTRATION_RENOTIFIED_N', $sent);
            if ($failed > 0) {
                $message .= ' ' . Text::plural('COM_JEM_ATTENDEE_REGISTRATION_RENOTIFY_FAILED_N', $failed);
            }
            $type = $failed > 0 || $sent === 0 ? 'warning' : 'message';
        }

        $this->setRedirect(Route::_('index.php?option=com_jem&view=attendees&eventid=' . $eventid, false), $message, $type);
    }

    public function promoteWaitingList()
    {
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));
        $this->assertCanManageAttendees();

        $app = Factory::getApplication();
        $user = $app->getIdentity();
        $eventId = $app->input->getInt('eventid', 0);
        $this->assertCommerceMutationAllowedForEvent($eventId);
        $ids = $app->input->get('cid', array(), 'array');
        ArrayHelper::toInteger($ids);
        $ids = array_values(array_filter($ids));
        $force = $app->input->getBool('waitinglist_force', false);

        if ($force && !$user->authorise('core.admin', 'com_jem')) {
            throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $result = JemWaitingListPromotion::promote($eventId, array(
            'mode' => JemWaitingListPromotion::MODE_MANUAL,
            'registrationIds' => $ids,
            'notify' => $app->input->getBool('waitinglist_notify', true),
            'force' => $force,
            'actorId' => (int) $user->id,
            'source' => $force ? 'administrator.waitinglist.force' : 'administrator.waitinglist.manual',
        ));

        if (!$result->success) {
            $message = self::promotionErrorMessage($result->reason);
            $type = 'error';
        } else {
            $message = Text::plural('COM_JEM_WAITINGLIST_PROMOTED_N', count($result->promotedIds));
            $type = 'message';

            if ($result->reason === 'notification_failed') {
                $app->enqueueMessage(Text::_('COM_JEM_WAITINGLIST_PROMOTION_NOTIFICATION_FAILED'), 'warning');
            }
        }

        $this->setRedirect(
            Route::_('index.php?option=com_jem&view=attendees&eventid=' . $eventId, false),
            $message,
            $type
        );
    }

    private static function promotionErrorMessage($reason)
    {
        $keys = array(
            'invalid_capacity_configuration' => 'COM_JEM_EVENT_PRICING_ERROR_EXACT_CAPACITY',
            'capacity_exceeded' => 'COM_JEM_WAITINGLIST_PROMOTION_CAPACITY_EXCEEDED',
            'selection_not_waiting' => 'COM_JEM_WAITINGLIST_PROMOTION_SELECTION_INVALID',
            'selected_user_missing' => 'COM_JEM_WAITINGLIST_PROMOTION_USER_MISSING',
            'no_selection' => 'JERROR_NO_ITEMS_SELECTED',
            'event_not_found' => 'COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND',
            'event_cancelled' => 'COM_JEM_EVENT_REGISTRATION_CANCELLED',
            'event_postponed' => 'COM_JEM_EVENT_REGISTRATION_POSTPONED',
            'waiting_list_unavailable' => 'COM_JEM_NO_WAITINGLIST',
        );

        return Text::_($keys[(string) $reason] ?? 'COM_JEM_WAITINGLIST_PROMOTION_FAILED');
    }
}
