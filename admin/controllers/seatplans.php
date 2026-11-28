<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;

require_once JPATH_ADMINISTRATOR . '/components/com_jem/classes/seatplans.class.php';

/** Authenticated plan editor endpoints; mutations require a POST token. */
class JemControllerSeatplans extends BaseController
{
    /** @return void Return seats for one editable sector, without other sectors' payload. */
    public function area(): void
    {
        $this->respond(false, static function (JemSeatPlanService $service, $input): array {
            return $service->area($input->getInt('layout_id'), $input->getInt('plan_id'), $input->getString('area_code'));
        });
    }

    /** @return void Create or reopen the current draft. */
    public function draft(): void
    {
        $this->respond(true, static function (JemSeatPlanService $service, $input): array {
            return $service->draft($input->getInt('layout_id'));
        });
    }

    /** @return void Validate and save only the selected sector of a draft. */
    public function save(): void
    {
        $this->respond(true, static function (JemSeatPlanService $service, $input): array {
            $json = $input->get('document', '', 'RAW');
            if (!is_string($json) || strlen($json) > 8 * 1024 * 1024) {
                throw new InvalidArgumentException(Text::_('COM_JEM_SEATPLAN_INVALID'));
            }
            $document = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($document)) {
                throw new InvalidArgumentException(Text::_('COM_JEM_SEATPLAN_INVALID'));
            }

            return $service->saveArea($input->getInt('layout_id'), $input->getInt('plan_id'),
                $input->getInt('edit_version'), $input->getString('area_code'), $document);
        });
    }

    /** @return void Publish a complete drawing while preserving previous versions. */
    public function publish(): void
    {
        $this->respond(true, static function (JemSeatPlanService $service, $input): array {
            return $service->publish($input->getInt('layout_id'), $input->getInt('plan_id'), $input->getInt('edit_version'));
        });
    }

    /**
     * Execute an editor operation with stable JSON errors and no database details in output.
     * @param bool $mutation Require a POST and Joomla token.
     * @param callable $action Service operation, receiving service and scoped input.
     * @return void
     */
    private function respond(bool $mutation, callable $action): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->setHeader('Cache-Control', 'no-store', true);
        try {
            if ($mutation && ($app->input->getMethod() !== 'POST' || !Session::checkToken('post'))) {
                throw new RuntimeException(Text::_('JINVALID_TOKEN'), 403);
            }
            $data = $action(new JemSeatPlanService(), $mutation ? $app->input->post : $app->input->get);
            $response = new JsonResponse($data);
        } catch (Throwable $error) {
            $status = in_array((int) $error->getCode(), [403, 404, 409], true) ? (int) $error->getCode() : 400;
            $app->setHeader('status', (string) $status, true);
            $message = in_array($status, [403, 404, 409], true) ? $error->getMessage() : Text::_('COM_JEM_SEATPLAN_INVALID');
            $response = new JsonResponse(null, $message, true);
        }
        $app->sendHeaders();
        echo $response;
        $app->close();
    }
}
