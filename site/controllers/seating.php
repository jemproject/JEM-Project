<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\Log\Log;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;

require_once JPATH_SITE . '/components/com_jem/classes/eventseating.class.php';

/** Read-only event seat drawing using the same visibility policy as Event Details. */
class JemControllerSeating extends BaseController
{
    /** @return void Backend event editor's organiser pool, fetched one sector at a time. */
    public function reservedarea(): void
    {
        $app = Factory::getApplication();
        $status = 200;
        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $id = $app->input->getInt('id');
            $event = $db->setQuery('SELECT id, created_by, venue_snapshot FROM #__jem_events WHERE id=' . $id)->loadObject();
            if (!$app->isClient('administrator') || !$event || !JemHelperBackend::can('event', 'edit', $event)) {
                throw new DomainException('JERROR_ALERTNOAUTHOR');
            }
            $snapshot = json_decode((string) $event->venue_snapshot, true, 64, JSON_THROW_ON_ERROR);
            $service = new JemEventSeating($db);
            if (empty($snapshot['seating'])) {
                $snapshot = $service->pin($snapshot);
            }
            $seats = $service->inventory($id, $snapshot, $app->input->getString('area'));
            foreach ($seats as &$seat) {
                $seat['occupied'] = (int) $seat['owner'] > 0;
                unset($seat['owner']);
            }
            unset($seat);
            $response = ['success' => true, 'data' => $seats];
        } catch (Throwable $error) {
            $status = $error->getMessage() === 'JERROR_ALERTNOAUTHOR' ? 403 : 400;
            $response = ['success' => false, 'message' => Text::_($status === 403 ? 'JERROR_ALERTNOAUTHOR' : 'COM_JEM_SEATING_LOAD_FAILED')];
        }
        http_response_code($status);
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->setHeader('Cache-Control', 'private, no-store', true);
        $app->sendHeaders();
        echo json_encode($response, JSON_THROW_ON_ERROR);
        $app->close();
    }

    /** @return void Return one authorised sector without revealing another visitor's reservation. */
    public function area(): void
    {
        $app = Factory::getApplication();
        $status = 200;
        try {
            $id = $app->input->getInt('id');
            $managedId = $app->input->getInt('registration_id');
            $db = Factory::getContainer()->get('DatabaseDriver');
            $registration = null;
            $deskReference = $app->input->getString('desk_sale', '');
            if ($deskReference !== '') {
                require_once JPATH_SITE . '/components/com_jem/classes/desksale.class.php';
                $desk = new JemDeskSale($db);
                $operation = $desk->load($deskReference, $app->getIdentity());
                $holder = $desk->holder($operation);
                $event = $desk->event((int) $operation->event_id, $app->getIdentity());
                if ($id !== (int) $event->id || !in_array((int) $event->access, array_map('intval', $holder->getAuthorisedViewLevels()), true)) {
                    throw new DomainException('JERROR_ALERTNOAUTHOR');
                }
            } elseif ($managedId > 0) {
                require_once JPATH_SITE . '/components/com_jem/classes/attendeeeditoraccess.class.php';
                $actor = JemFactory::getUser();
                $managedEvent = JemAttendeeEditorAccess::assertReservation($db, $actor, $managedId);
                if ($id !== $managedEvent) {
                    throw new DomainException('JERROR_ALERTNOAUTHOR');
                }
                $event = $db->setQuery('SELECT id, venue_snapshot FROM #__jem_events WHERE id=' . $id)->loadObject();
                $registration = $db->setQuery('SELECT id, invitation_kind FROM #__jem_register WHERE id=' . $managedId)->loadObject();
            } else {
                $model = $this->getModel('Event', 'JemModel', ['ignore_request' => true]);
                $event = $id > 0 ? $model->getItem($id) : null;
                if (!$event || empty($event->params) || !$event->params->get('access-view')) {
                    throw new DomainException('JERROR_ALERTNOAUTHOR');
                }
                $uid = (int) $app->getIdentity()->id;
                $registration = $uid > 0 ? $model->getUserRegistration($id, $uid, true) : null;
            }
            $snapshot = json_decode((string) ($event->venue_snapshot ?? ''), true);
            if (($snapshot['seating']['schema'] ?? '') !== 'jem-event-seating/v1') {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $service = new JemEventSeating($db);
            $data = $app->input->getBool('overview') ? $service->overview($snapshot)
                : $service->sector($id, $snapshot, $app->input->getString('area'),
                    (int) ($registration->id ?? 0), ($registration->invitation_kind ?? '') === 'reserved');
            $response = ['success' => true, 'data' => $data];
        } catch (DomainException | InvalidArgumentException $error) {
            $status = $error->getMessage() === 'JERROR_ALERTNOAUTHOR' ? 403 : 400;
            $response = ['success' => false, 'message' => Text::_($error->getMessage())];
        } catch (Throwable $error) {
            $status = 500;
            JemHelper::addLogEntry('Seat drawing failed: ' . get_class($error), __METHOD__, Log::ERROR);
            $response = ['success' => false, 'message' => Text::_('COM_JEM_SEATING_LOAD_FAILED')];
        }
        http_response_code($status);
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->setHeader('Cache-Control', 'private, no-store', true);
        $app->sendHeaders();
        echo json_encode($response, JSON_THROW_ON_ERROR);
        $app->close();
    }
}
