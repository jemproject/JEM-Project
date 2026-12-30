<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Session\Session;

require_once JPATH_COMPONENT_SITE . '/classes/guestbooking.class.php';

/** The operation handle grants no access outside the browser session that requested the code. */
class JemControllerGuestbooking extends BaseController
{
    /** @return void Validate quantities and issue a code without holding inventory. */
    public function begin(): void
    {
        $this->respond('begin');
    }

    /** @return void Verify the code, reserve once and deliver the admission documents. */
    public function confirm(): void
    {
        $this->respond('confirm');
    }

    /** Send an email code before requesting any seats. */
    public function identify(): void
    {
        $this->respond('identify');
    }

    /** Verify email ownership for the current browser and event. */
    public function verify(): void
    {
        $this->respond('verify');
    }

    /** Review the selected quantities, seats and current tariffs. */
    public function review(): void
    {
        $this->respond('review');
    }

    /** Confirm the reviewed selection and send its ticket documents. */
    public function book(): void
    {
        $this->respond('book');
    }

    /** Execute a guest booking step and return a private JSON response. */
    private function respond(string $step): void
    {
        $app = Factory::getApplication();
        $status = 200;
        try {
            $guest = $app->getIdentity();
            if ($app->input->getMethod() !== 'POST' || !Session::checkToken('post') || !empty($guest->id)) {
                throw new DomainException('JERROR_ALERTNOAUTHOR');
            }
            $post = $app->input->post;
            $id = $post->getInt('event_id');
            $session = $app->getSession();
            $sessionKey = 'com_jem.guest_booking';
            $operations = array_filter((array) $session->get($sessionKey, []),
                static fn (array $item): bool => $item['expires'] >= time());
            $db = Factory::getContainer()->get('DatabaseDriver');
            $service = new JemGuestBooking($db);
            if ($step === 'identify' || $step === 'begin') {
                $pending = $service->begin($id, $guest, ['name' => $post->getString('guest_name'),
                    'email' => $post->getString('guest_email'), 'consent' => $post->getInt('consent') === 1,
                    'places' => $post->getString('places', '0'), 'areas' => $post->get('areas', [], 'array'),
                    'prices' => $post->get('prices', [], 'array')], $step === 'identify');
                $pending['staged'] = $step === 'identify';
                $pending['expires'] = time() + JemDeskVerification::LIFETIME;
                unset($operations[$id]);
                $operations = array_slice($operations, -4, null, true);
                $operations[$id] = $pending;
                $session->set($sessionKey, $operations);
                $data = ['operation' => $pending['operation'], 'message' => Text::_('COM_JEM_GUEST_CODE_SENT')];
                if (!$pending['staged']) {
                    $quote = $pending['review']['quote'];
                    $data['message'] = Text::sprintf('COM_JEM_GUEST_SENT', (int) $quote['quantity'], $quote['grand_total'], $quote['currency']);
                }
            } else {
                $pending = $operations[$id] ?? [];
                if (!$pending || !hash_equals($pending['operation'], $post->getString('operation'))) {
                    throw new DomainException('COM_JEM_GUEST_CODE_INVALID');
                }
                if (!empty($pending['staged']) !== ($step !== 'confirm')) {
                    throw new DomainException('COM_JEM_GUEST_CODE_INVALID');
                }
                if ($step === 'verify') {
                    $service->verifyEmail($pending, $guest, $post->getString('code'));
                    $data = ['message' => Text::_('COM_JEM_GUEST_VERIFIED')];
                } elseif ($step === 'review') {
                    $selection = ['places' => $post->getString('places', '0'), 'areas' => $post->get('capacity_areas', [], 'array'),
                        'prices' => $post->get('prices', [], 'array')];
                    if ($post->exists('seat_selection')) {
                        $selection['seats'] = $post->getString('seat_selection');
                        if ($post->exists('seat_prices')) {
                            $selection['seat_prices'] = $post->getString('seat_prices');
                        }
                    }
                    $pending = $service->select($pending, $guest, $selection);
                    $pending['review_key'] = bin2hex(random_bytes(16));
                    $operations[$id] = $pending;
                    $session->set($sessionKey, $operations);
                    $quote = $pending['review']['quote'];
                    $data = ['review' => $pending['review_key'], 'message' => Text::sprintf('COM_JEM_GUEST_REVIEW_TOTAL',
                        (int) $quote['quantity'], $quote['grand_total'], $quote['currency'])];
                    if (!empty($quote['management_fee'])) {
                        $data['message'] .= ' ' . Text::_('COM_JEM_ORDER_FEE') . ': '
                            . $quote['management_fee_gross'] . ' ' . $quote['currency'] . '. '
                            . Text::_($quote['management_fee']['refundable'] ? 'COM_JEM_ORDER_FEE_RETURNED' : 'COM_JEM_ORDER_FEE_RETAINED');
                    }
                    if (!empty($pending['review']['has_wheelchair_space'])) {
                        $data['message'] .= ' ' . Text::_('COM_JEM_SEATING_WHEELCHAIR_NOTICE');
                    }
                    if (!empty($pending['review']['has_restricted_view'])) {
                        $data['message'] .= ' ' . Text::_('COM_JEM_SEATING_RESTRICTED_NOTICE');
                    }
                } else {
                    if ($step === 'book' && (empty($pending['review_key']) || !hash_equals($pending['review_key'], $post->getString('review')))) {
                        throw new DomainException('COM_JEM_ORDER_REVIEW_CHANGED');
                    }
                    $row = $service->confirm($pending, $guest, $step === 'book' ? null : $post->getString('code'));
                    $sent = !empty($pending['sent']);
                    if (!$sent && (int) ($pending['last_delivery'] ?? 0) <= time() - 30) {
                        $operations[$id]['last_delivery'] = time();
                        $session->set($sessionKey, $operations);
                        try {
                            $ticket = (new JemTicketService($db))->guestBookingDocument($row);
                            $sent = (new JemDeskSale($db))->mail('onJemGuestBookingTickets', [$row->guest_email, $ticket]);
                        } catch (Throwable $mailError) {
                            JemHelper::addLogEntry('Guest ticket delivery failed: ' . get_class($mailError), __METHOD__, Log::WARNING);
                        }
                        $operations[$id]['sent'] = $sent;
                        $session->set($sessionKey, $operations);
                    }
                    $data = ['confirmed' => true, 'sent' => $sent, 'message' => Text::sprintf(
                        $sent ? 'COM_JEM_GUEST_RESERVED' : 'COM_JEM_GUEST_DELIVERY_FAILED', $row->reference)];
                }
            }
            $response = ['success' => true, 'data' => $data];
        } catch (Throwable $error) {
            $key = $error->getMessage();
            if (!($error instanceof DomainException || $error instanceof InvalidArgumentException)
                || !preg_match('/^(COM_JEM_[A-Z0-9_]+|JERROR_ALERTNOAUTHOR)$/D', $key)) {
                JemHelper::addLogEntry('Guest booking failed: ' . get_class($error), __METHOD__, Log::WARNING);
                $key = 'COM_JEM_GUEST_UNAVAILABLE';
            }
            $status = $key === 'JERROR_ALERTNOAUTHOR' ? 403 : ($key === 'COM_JEM_GUEST_LIMIT' ? 429 : 400);
            $response = ['success' => false, 'message' => Text::_($key),
                'restart' => $key === 'COM_JEM_GUEST_CODE_INVALID' && $step !== 'verify'];
            if ($error instanceof JemManualSeatSelectionRequired) {
                $response['manualSeatArea'] = $error->area;
            }
            if ($key === 'COM_JEM_GUEST_ACCOUNT_LOGIN') {
                unset($operations[$id]);
                $session->set($sessionKey, $operations);
                $response['loginRequired'] = true;
            }
        }
        http_response_code($status);
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->setHeader('Cache-Control', 'no-store, private', true);
        $app->sendHeaders();
        echo json_encode($response, JSON_THROW_ON_ERROR);
        $app->close();
    }
}
