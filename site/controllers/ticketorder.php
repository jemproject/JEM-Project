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
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

require_once JPATH_SITE . '/components/com_jem/classes/frontendorder.class.php';

/** Public quote/confirmation endpoints; all identity and review data remain server-owned. */
class JemControllerTicketorder extends BaseController
{
    /** @return void Prepare a review without changing inventory or sending notifications. */
    public function preview(): void
    {
        $this->respond(false);
    }

    /** @return void Confirm a retained review and notify through the existing JEM plugins. */
    public function confirm(): void
    {
        $this->respond(true);
    }

    /** @param bool $confirm Whether to persist the retained review. @return void JSON response. */
    private function respond(bool $confirm): void
    {
        $app = Factory::getApplication();
        $status = 200;
        try {
            if (strtoupper($app->input->getMethod()) !== 'POST' || !Session::checkToken('post')) {
                throw new DomainException('JINVALID_TOKEN');
            }
            $user = JemFactory::getUser();
            $id = $app->input->post->getInt('rdid');
            $model = $this->getModel('Event', 'JemModel', ['ignore_request' => true]);
            $event = $id > 0 ? $model->getItem($id) : null;
            if (!$event || !$user->id || !$event->params->get('access-view')
                || !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING)) {
                throw new DomainException('JERROR_ALERTNOAUTHOR');
            }
            $registration = $model->getUserRegistration($id, (int) $user->id, true);
            $decision = JemRegistrationAccessPolicy::decide($user, $event, JemHelper::config(), $registration,
                JemRegistrationTransition::ATTENDING, JemHelper::isEventPublishedNow($event),
                JemHelper::isEventRegistrationOpen($event), JemHelper::isEventUnregistrationOpen($event),
                (string) ($event->age_access_state ?? JemAgeAccess::UNRESTRICTED));
            if (!$decision->isAllowed()) {
                throw new DomainException($decision->getMessageKey());
            }
            $service = new JemFrontendOrder(Factory::getContainer()->get('DatabaseDriver'));
            $sessionKey = 'com_jem.order.' . (int) $user->id . '.' . $id;
            if (!$confirm) {
                $input = ['prices' => $app->input->post->get('prices', [], 'array'),
                    'comment' => $app->input->post->get('reg_comment', '', 'raw')];
                if ($app->input->post->exists('seat_selection')) {
                    $input['seats'] = $app->input->post->get('seat_selection', '', 'raw');
                }
                if ($app->input->post->exists('seat_prices')) {
                    $input['seat_prices'] = $app->input->post->get('seat_prices', '', 'raw');
                }
                $review = $service->preview($event, $user, $input);
                $review['key'] = bin2hex(random_bytes(24));
                $app->getSession()->set($sessionKey, $review);
                $data = ['key' => $review['key'], 'quote' => $review['quote'],
                    'seats' => $review['seating']['after'] ?? []];
            } else {
                $review = $app->getSession()->get($sessionKey, []);
                if (!isset($review['key']) || !hash_equals($review['key'], $app->input->post->getString('review_key', ''))) {
                    throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
                }
                if (empty($review['completed'])) {
                    $result = $service->confirm($event, $user, $review);
                    $review['completed'] = (int) $result->after->id;
                    $review['completed_revision'] = (int) $result->after->revision;
                    $review['reference'] = (string) $result->after->reference;
                    $review['waiting'] = !empty($result->after->waiting) || (int) $result->after->status === 2;
                    // Mark completion before delivery so retrying a mail failure cannot duplicate the order.
                    $app->getSession()->set($sessionKey, $review);
                    try {
                        PluginHelper::importPlugin('jem');
                        PluginHelper::importPlugin('actionlog', 'jem');
                        $dispatcher = JemFactory::getDispatcher();
                        JemRegistrationTransition::dispatchStatusMail($dispatcher, $result->after, $result->transition, false, true);
                        JemRegistrationTransition::dispatchAudit($dispatcher, [$result->transition]);
                    } catch (Throwable $error) {
                        JemHelper::addLogEntry('Order saved; notification failed: ' . get_class($error), __METHOD__, Log::ERROR);
                    }
                    Factory::getCache('com_jem')->clean();
                }
                $app->enqueueMessage(Text::sprintf(!empty($review['waiting'])
                    ? 'COM_JEM_ORDER_WAITING_SAVED' : 'COM_JEM_ORDER_CONFIRMED', (string) ($review['reference'] ?? '')));
                try {
                    require_once JPATH_SITE . '/components/com_jem/classes/orderfeedback.class.php';
                    $notice = JemOrderFeedback::notification(Factory::getContainer()->get('DatabaseDriver'),
                        (int) $review['completed'], (int) ($review['completed_revision'] ?? 1), (int) $user->id);
                    $app->enqueueMessage(Text::_($notice), $notice === 'COM_JEM_ORDER_NOTIFICATION_FAILED' ? 'warning' : 'info');
                } catch (Throwable $error) {
                    $app->enqueueMessage(Text::_('COM_JEM_ORDER_EMAIL_UNKNOWN'), 'warning');
                }
                // This is an AJAX response: Joomla's redirect() normally persists this queue.
                // The browser follows the JSON URL, so retain the messages explicitly for that page.
                $app->getSession()->set('application.queue', $app->getMessageQueue());
                $data = ['redirect' => Route::_(JemHelperRoute::getEventRoute($id), false)];
            }
            $response = ['success' => true, 'data' => $data];
        } catch (DomainException | InvalidArgumentException | JemPricingQuoteException $error) {
            $status = 400;
            $key = $error->getMessage();
            $response = ['success' => false, 'message' => Text::_(str_starts_with($key, 'COM_JEM_') || str_starts_with($key, 'J')
                ? $key : 'COM_JEM_ORDER_UNAVAILABLE')];
            if ($error instanceof JemManualSeatSelectionRequired) {
                $response['manualSeatArea'] = $error->area;
            }
        } catch (Throwable $error) {
            $status = 400;
            $response = ['success' => false, 'message' => Text::_('COM_JEM_ORDER_REVIEW_CHANGED')];
            JemHelper::addLogEntry('Order review failed: ' . get_class($error), __METHOD__, Log::WARNING);
        }
        http_response_code($status);
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->setHeader('Cache-Control', 'private, no-store', true);
        $app->sendHeaders();
        echo json_encode($response, JSON_THROW_ON_ERROR);
        $app->close();
    }
}
