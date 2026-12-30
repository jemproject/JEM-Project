<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once __DIR__ . '/../../helpers/attendeeform.php';

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView;
/**
 * View class: Attendee
 */
class JemViewAttendee extends HtmlView {

    public function display($tpl = null)
    {
        if (!JemHelperBackend::canManage('jem.attendees.manage')) {
            throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        //initialise variables
        $app      = Factory::getApplication();
        $jinput   = $app->input;

        $this->jemsettings = JemHelper::config();
        $this->featurePolicy = JemFeaturePolicy::current();

        //get id register user for event
        $id = $jinput->getInt('id', 0);
        $this->event = $jinput->getInt('eventid', 0);

        //Get data from the model
        $row = $this->get('Data');
        $this->formDraft = JemAttendeeFormHelper::getDraft((int) ($row->event ?: $this->event), $id);
        // A failed save must not display a different holder on an existing guest or priced booking.
        $guest = !empty($row->id) && empty($row->uid) && trim((string) ($row->guest_name ?? '')) !== '';
        $pricedBooking = $id > 0 && in_array((string) ($row->event_pricing_mode ?? ''), ['single', 'multiple', 'priced'], true);
        if ($guest || $pricedBooking) {
            unset($this->formDraft['uid']);
        }
        if ($guest && (!empty($row->invitation_key) || $pricedBooking)) {
            unset($this->formDraft['places']);
        }
        $row = JemAttendeeFormHelper::restoreRow($row, $this->formDraft);
        $model = $this->getModel();

        //build selectlists
        $lists = array();
        if (!$guest) {
            $lists['users'] = HTMLHelper::_('list.users', 'uid', $row->uid, false, NULL, 'name', 0);
        }

        //assign data to template
        $this->lists     = $lists;
        $this->row        = $row;
        $this->pricing = $model->getPricingData(
            (int) ($row->event ?: $this->event),
            (int) $row->uid,
            (int) $row->id
        );
        $this->commerceReadOnly = !empty($this->pricing->is_priced)
            && !$this->featurePolicy->allows(JemFeaturePolicy::FEATURE_PRICING);
        $this->capacity = $model->getCapacityData(
            (int) ($row->event ?: $this->event),
            (int) $row->id
        );
        if ($this->formDraft) {
            foreach ($this->pricing->options as $option) {
                $option->quantity = (int) ($this->formDraft['admissions'][$option->id] ?? 0);
            }
            foreach ($this->capacity->options as &$option) {
                $option['current_quantity'] = (int) ($this->formDraft['capacity_areas'][$option['key']] ?? 0);
            }
            unset($option);
        }
        $this->registrationChanges = array();
        $this->notifications = array();
        $this->canNotificationResend = $this->featurePolicy->allows(JemFeaturePolicy::FEATURE_NOTIFICATION_AUTOMATION)
            && JemHelperBackend::canManage('jem.notifications.resend');

        if (!empty($row->id)) {
            $db = Factory::getContainer()->get('DatabaseDriver');
            if (JemHelperBackend::canManage('jem.registrations.history')) {
                $query = $db->getQuery(true)
                    ->select(array('h.*', 'u.name AS actor_name'))
                    ->from($db->quoteName('#__jem_register_history', 'h'))
                    ->join('LEFT', $db->quoteName('#__users', 'u') . ' ON u.id = h.actor_user_id')
                    ->where('h.registration_id = ' . (int) $row->id)
                    ->order('h.occurred DESC, h.id DESC');
                $db->setQuery($query, 0, 100);
                $this->registrationChanges = (array) $db->loadObjectList();
            }
            if (JemHelperBackend::canManage('jem.notifications.history')) {
                $this->notifications = (new JemNotificationService($db))->getRegistrationNotifications((int) $row->id, 100);
            }
        }

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerScript('jem.area-quantities', 'com_jem/area-quantities.js', array(), array('defer' => true), array('core'))
            ->useScript('jem.area-quantities');
        foreach (array('COM_JEM_CAPACITY_REGISTRATION_SELECTION_REQUIRED', 'COM_JEM_CAPACITY_REGISTRATION_INVALID_QUANTITY', 'COM_JEM_CAPACITY_REGISTRATION_BELOW_MINIMUM', 'COM_JEM_CAPACITY_REGISTRATION_ABOVE_MAXIMUM', 'COM_JEM_CAPACITY_REGISTRATION_TOTAL') as $key) {
            Text::script($key);
        }

        $wa->registerScript('jem.registration-relocation', 'com_jem/registration-relocation.js', [], ['defer' => true], ['core'])
            ->useScript('jem.registration-relocation');
        foreach (['AREA', 'BEFORE', 'AFTER', 'OLD', 'QUOTED', 'DIFFERENCE', 'ADJUSTMENT', 'TOTAL', 'PAID', 'DUE', 'REFUND', 'CONFIRM_NOTICE', 'FAILED'] as $key) {
            Text::script('COM_JEM_RELOCATION_' . $key);
        }

        // add toolbar
        $this->addToolbar();

        parent::display($tpl);
    }


    /**
     * Add Toolbar
     */
    protected function addToolbar()
    {
        Factory::getApplication()->input->set('hidemainmenu', true);

        //get vars
        $user       = JemFactory::getUser();
        $checkedOut = false; // don't know, table hasn't such a field
        $canManage  = JemHelperBackend::canManage('jem.attendees.manage');
        $isNew      = empty($this->row->id);

        if ($isNew) {
            ToolbarHelper::title(Text::_('COM_JEM_ADD_ATTENDEE'), 'users');
        } else {
            ToolbarHelper::title(Text::_('COM_JEM_EDIT_ATTENDEE'), 'users');
        }

        // If not checked out, can save the item.
        if (!$checkedOut && $canManage && empty($this->commerceReadOnly)) {
            ToolbarHelper::apply('attendee.apply');
            ToolbarHelper::save('attendee.save');
        }

        if (!$checkedOut && $canManage && empty($this->commerceReadOnly)) {
            ToolbarHelper::save2new('attendee.save2new');
        }

        // If an existing item, can save to a copy.
        if (!$isNew && !empty($this->row->uid) && $canManage && empty($this->pricing->is_priced)) {
            ToolbarHelper::save2copy('attendee.save2copy');
        }

        if ($isNew) {
            ToolbarHelper::cancel('attendee.cancel');
        } else {
            ToolbarHelper::cancel('attendee.cancel', 'JTOOLBAR_CLOSE');
        }

        ToolbarHelper::divider();
        ToolbarHelper::help('editattendee', true, 'https://www.joomlaeventmanager.net/documentation/backend/events/registered-users');
    }
}
