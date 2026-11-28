<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\String\StringHelper;

/**
 * View class: Attendees
 */
class JemViewAttendees extends JemAdminView
{
    public function display($tpl = null)
    {
        if (!JemHelperBackend::canManage('jem.attendees.manage')) {
            throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $app = Factory::getApplication();
        $db = Factory::getContainer()->get('DatabaseDriver');

        $this->jemsettings = JemHelper::config();

        if($this->getLayout() == 'print') {
            $this->_displayprint($tpl);
            return;
        }

        $filter_status    = $app->getUserStateFromRequest('com_jem.attendees.filter_status', 'filter_status', -2, 'int');
        $filter_type      = $app->getUserStateFromRequest('com_jem.attendees.filter_type',   'filter_type',    0, 'int');
        $filter_search    = $app->getUserStateFromRequest('com_jem.attendees.filter_search', 'filter_search', '', 'string');
        $filter_search    = $db->escape(trim(StringHelper::strtolower($filter_search)));

        // Get data from the model
        $event = $this->get('Event');

        $this->items      = $this->get('Items');
        $this->pagination = $this->get('Pagination');
        $this->state      = $this->get('State');
        $this->commercialBreakdowns = $this->get('CommercialBreakdowns');
        $this->poolAvailability = $this->get('PoolAvailability');
        $this->capacityBreakdowns = $this->get('CapacityBreakdowns');

        // Check for errors.
        $errors = $this->get('Errors');
        if (is_array($errors) && count($errors)) {
            Factory::getApplication()->enqueueMessage(implode("\n", $errors), 'error');
            return false;
        }

        // check for data error
        if (empty($event)) {
            $app->enqueueMessage(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'), 'error');
            return false;
        }

         if (JemHelper::isValidDate($event->dates)) {
            $event->dates = JemOutput::formatdate($event->dates);
        } else {
            $event->dates = Text::_('COM_JEM_OPEN_DATE');
        }

        //build filter selectlist
        $filters = array();
        $filters[] = HTMLHelper::_('select.option', '1', Text::_('COM_JEM_NAME'));
        $filters[] = HTMLHelper::_('select.option', '2', Text::_('COM_JEM_USERNAME'));
        $lists['filter'] = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'inputbox'), 'value', 'text', $filter_type);

        // search filter
        $lists['search'] = $filter_search;

        // registration status
        $options = array(HTMLHelper::_('select.option', -2, Text::_('COM_JEM_ATT_FILTER_ALL')),
                         HTMLHelper::_('select.option',  0, Text::_('COM_JEM_ATT_FILTER_INVITED')),
                         HTMLHelper::_('select.option', -1, Text::_('COM_JEM_ATT_FILTER_NOT_ATTENDING')),
                         HTMLHelper::_('select.option',  1, Text::_('COM_JEM_ATT_FILTER_ATTENDING')),
                         HTMLHelper::_('select.option',  2, Text::_('COM_JEM_ATT_FILTER_WAITING')));
        $lists['status'] = HTMLHelper::_('select.genericlist', $options, 'filter_status', array('onChange'=>'this.form.submit();'), 'value', 'text', $filter_status);

        //assign to template
        $this->lists         = $lists;
        $this->event         = $event;
        $this->waitingListStatus = JemWaitingListPromotion::availability((int) $event->id);
        if ($this->waitingListStatus->configurationError !== '') {
            $app->enqueueMessage(Text::_($this->waitingListStatus->configurationError), 'warning');
        }
        $this->isPriced = in_array(
            (string) ($event->pricing_mode ?? 'classic'),
            array('single', 'multiple', 'priced'),
            true
        );
        $this->commerceReadOnly = $this->isPriced
            && !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING);
        $this->isAreaCapacity = !$this->isPriced && (string) ($event->capacity_mode ?? 'classic') === 'areas';
        $this->capacityAvailability = $this->isAreaCapacity
            ? (new JemRegistrationService())->capacityOptions((int) $event->id)
            : null;
        $this->canForcePromotion = !$this->isPriced
            && $app->getIdentity()->authorise('core.admin', 'com_jem');

        // add toolbar
        $this->addToolbar();

        parent::display($tpl);
    }

    /**
     * Prepares the print screen
     */
    protected function _displayprint($tpl = null)
    {
        $rows = $this->get('AllItems');
        $event = $this->get('Event');
        $this->commercialBreakdowns = $this->get('CommercialBreakdowns');
        $this->capacityBreakdowns = $this->get('CapacityBreakdowns');
        $this->isPriced = in_array(
            (string) ($event->pricing_mode ?? 'classic'),
            array('single', 'multiple', 'priced'),
            true
        );
        $this->isAreaCapacity = !$this->isPriced && (string) ($event->capacity_mode ?? 'classic') === 'areas';

        if (JemHelper::isValidDate($event->dates)) {
            $event->dates = JemOutput::formatdate($event->dates);
        } else {
            $event->dates = Text::_('COM_JEM_OPEN_DATE');
        }

        //assign data to template
        $this->rows = $rows;
        $this->event = $event;

        parent::display($tpl);
    }


    /**
     * Add Toolbar
     */
    protected function addToolbar()
    {
        ToolbarHelper::title(Text::_('COM_JEM_REGISTERED_USERS'), 'users');

        if (empty($this->commerceReadOnly)) {
            ToolbarHelper::addNew('attendees.add');
            ToolbarHelper::editList('attendees.edit');
            ToolbarHelper::custom('attendees.setNotAttending', 'loop', 'loop', Text::_('COM_JEM_ATTENDEES_SETNOTATTENDING'), true);
            if (!$this->isPriced) {
                ToolbarHelper::custom('attendees.setAttending', 'loop', 'loop', Text::_('COM_JEM_ATTENDEES_SETATTENDING'), true);
            }
            if ($this->event->waitinglist) {
                if (!$this->isPriced) {
                    ToolbarHelper::custom('attendees.setWaitinglist', 'loop', 'loop', Text::_('COM_JEM_ATTENDEES_SETWAITINGLIST'), true);
                }
            }
            if ($this->event->waitinglist
                || ((int) $this->waitingListStatus->waitingBefore > 0 && (int) $this->event->maxplaces > 0)) {
                ToolbarHelper::custom('attendees.promoteWaitingList', 'arrow-up', 'arrow-up', Text::_('COM_JEM_WAITINGLIST_PROMOTE_SELECTED'), true);
            }
        }
        ToolbarHelper::custom('attendees.renotify', 'envelope', 'envelope', Text::_('COM_JEM_ATTENDEE_REGISTRATION_RENOTIFY_SELECTED'), true);
        ToolbarHelper::spacer();
        ToolbarHelper::custom('attendees.export', 'download', 'download', Text::_('COM_JEM_EXPORT'), false);

        $eventid     = $this->event->id;
        $link_print = 'index.php?option=com_jem&amp;view=attendees&amp;layout=print&amp;tmpl=component&amp;eventid='.$eventid;

        $bar = ToolBar::getInstance('toolbar');
        $bar->appendButton('Popup', 'print', 'COM_JEM_PRINT', $link_print, 600, 300);

        if (empty($this->commerceReadOnly)) {
            ToolbarHelper::deleteList('COM_JEM_CONFIRM_DELETE', 'attendees.remove', 'COM_JEM_ATTENDEES_DELETE');
        }
        ToolbarHelper::spacer();
        ToolbarHelper::custom('attendees.back', 'back', 'back', Text::_('COM_JEM_ATT_BACK'), false);
        ToolbarHelper::divider();
        ToolbarHelper::help('registereduser', true, 'https://www.joomlaeventmanager.net/documentation/backend/events/registered-users');
    }
}
