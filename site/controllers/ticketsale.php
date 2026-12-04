<?php
/** @package JEM */
defined('_JEXEC') or die;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
require_once JPATH_SITE . '/components/com_jem/classes/desksale.class.php';

/** Private cashier endpoints: every operation checks effective event permission and CSRF. */
class JemControllerTicketsale extends BaseController
{
    /** @return void Start a new buyer verification or walk-in sale. */
    public function begin(): void
    {
        $this->respond('begin');
    }
    /** @return void Consume one verification attempt. */
    public function verify(): void
    {
        $this->respond('verify');
    }
    /** @return void Review seats, quantities and current authoritative prices. */
    public function preview(): void
    {
        $this->respond('preview');
    }
    /** @return void Reserve exactly the reviewed inventory once. */
    public function confirm(): void
    {
        $this->respond('confirm');
    }
    /** @return void Deliver the current paid/free tickets through JEM mailer. */
    public function notify(): void
    {
        $this->respond('notify');
    }

    /** @param string $action Internal route. @return void JSON response and application close. */
    private function respond(string $action): void
    {
        $app = Factory::getApplication();
        $status = 200;
        try {
            if ($app->input->getMethod() !== 'POST' || !Session::checkToken('post') || !(int) $app->getIdentity()->id) {
                throw new DomainException('JERROR_ALERTNOAUTHOR');
            }
            $actor = $app->getIdentity();
            $service = new JemDeskSale(Factory::getContainer()->get('DatabaseDriver'));
            $post = $app->input->post;
            if ($action === 'begin') {
                $operation = $service->begin(['event_id' => $post->getInt('event_id'), 'buyer' => $post->getCmd('buyer'),
                    'identity' => $post->getString('identity'), 'guest_name' => $post->getString('guest_name'),
                    'guest_email' => $post->getString('guest_email')], $actor);
            } else {
                $operation = $service->load($post->getString('sale'), $actor);
                if ($action === 'verify') {
                    $service->verify($operation->operation_reference, $post->getString('code'), $actor);
                } elseif ($action === 'preview') {
                    $input = ['areas' => $post->get('capacity_areas', [], 'array'), 'places' => $post->getString('places', '0'),
                        'prices' => $post->get('prices', [], 'array'), 'comment' => $post->get('reg_comment', '', 'raw')];
                    if ($post->exists('seat_selection')) {
                        $input['seats'] = $post->get('seat_selection', '', 'raw');
                    }
                    if ($post->exists('seat_prices')) {
                        $input['seat_prices'] = $post->get('seat_prices', '', 'raw');
                    }
                    $review = $service->preview($operation, $input, $actor);
                    $data = ['key' => $review['key'], 'quote' => $review['quote'], 'seats' => $review['seating']['after'] ?? []];
                } elseif ($action === 'confirm') {
                    $service->confirm($operation, $post->getString('review_key'), $actor);
                } elseif ($action === 'notify') {
                    $service->sendTickets($operation, $actor);
                    $app->enqueueMessage(Text::_('COM_JEM_DESK_SENT'));
                    $app->getSession()->set('application.queue', $app->getMessageQueue());
                }
            }
            $data ??= ['redirect' => Route::_('index.php?option=com_jem&view=ticketsale&sale='
                . rawurlencode($operation->operation_reference), false)];
            $response = ['success' => true, 'data' => $data];
        } catch (DomainException | InvalidArgumentException $error) {
            $key = $error->getMessage();
            $status = $key === 'JERROR_ALERTNOAUTHOR' ? 403 : 400;
            $response = ['success' => false, 'message' => Text::_(str_starts_with($key, 'COM_JEM_') || $status === 403
                ? $key : 'COM_JEM_DESK_UNAVAILABLE')];
            if ($error instanceof JemManualSeatSelectionRequired) {
                $response['manualSeatArea'] = $error->area;
            }
        } catch (Throwable $error) {
            $status = 400;
            $response = ['success' => false, 'message' => Text::_('COM_JEM_DESK_UNAVAILABLE')];
            JemHelper::addLogEntry('Desk sale failed: ' . get_class($error), __METHOD__, Log::WARNING);
        }
        http_response_code($status);
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->setHeader('Cache-Control', 'no-store, private', true);
        $app->sendHeaders();
        echo json_encode($response, JSON_THROW_ON_ERROR);
        $app->close();
    }
}
