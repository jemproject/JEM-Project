<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Uri\Uri;

require_once JPATH_SITE . '/components/com_jem/classes/imagepublicationpolicy.class.php';

/**
 * Event View
 */
class JemViewEvent extends JemAdminView
{
    public $form;
    public $item;
    public $state;

    public function display($tpl = null)
    {
        // Initialise variables.
        $this->item  = $this->get('Item');

        $isNew = empty($this->item->id);
        $allowed = $isNew
            ? JemHelperBackend::canCreateEvent()
            : JemHelperBackend::can('event', 'edit', $this->item);

        if (!$allowed) {
            throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $this->form  = $this->get('Form');
        $this->state = $this->get('State');

        // Check for errors.
        $errors = $this->get('Errors');
        if (is_array($errors) && count($errors)) {
            Factory::getApplication()->enqueueMessage(implode("\n", $errors), 'error');
            return false;
        }

        require_once JPATH_SITE . '/components/com_jem/classes/waitinglistpromotion.class.php';
        if (!empty($this->item->id) && JemWaitingListPromotion::hasInvalidCapacityConfiguration($this->item)) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_PRICING_ERROR_EXACT_CAPACITY'), 'warning');
        }

        //initialise variables
        $jemsettings    = JemHelper::config();
        $app            = Factory::getApplication();
        $this->document = $app->getDocument();
        $user           = JemFactory::getUser();
        $this->settings = JemAdmin::config();
        $this->featurePolicy = JemFeaturePolicy::current();
        $this->showAdvancedData = !empty($this->item->parent_event_id)
            || !empty($this->item->venue_profile_id)
            || trim((string) ($this->item->venue_snapshot ?? '')) !== '';
        $task           = $app->input->get('task', '');
        $this->task     = $task;
        $uri            = Uri::getInstance();
        $url            = $uri->root();

        // Load css
        $wa = $app->getDocument()->getWebAssetManager();
        JemHelper::loadCss('jem-attachments');

        // Load scripts
        $wa->useScript('jquery');
        $wa->registerScript('jem.attachments', 'com_jem/attachments.js')->useScript('jem.attachments');
        $wa->registerAndUseStyle('jem.event-editor-panels', 'com_jem/event-editor-panels.css', [
            'version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/css/event-editor-panels.css'),
        ]);
        // Keep the editor script and layout in sync across updates, including local builds.
        $wa->registerAndUseScript('jem.recurrence', 'com_jem/recurrence.js', [
            'version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/js/recurrence.js'),
        ]);
        $wa->usePreset('choicesjs')->useScript('webcomponent.field-fancy-select');
        $wa->registerAndUseStyle('jem.recurrence', 'com_jem/recurrence.css', [
            'version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/css/recurrence.css'),
        ]);
        Text::script('COM_JEM_RECURRENCE_WEEKLY_DAYS');
        Text::script('COM_JEM_RECURRENCE_WEEKLY_HELP');
        Text::script('JGLOBAL_SELECT_NO_RESULTS_MATCH');
        Text::script('JGLOBAL_SELECT_PRESS_TO_SELECT');
        $wa->registerScript('jem.unlimited', 'com_jem/unlimited.js')->useScript('jem.unlimited');
        $wa->registerScript('jem.seo', 'com_jem/seo.js')->useScript('jem.seo');
        $wa->registerScript('jem.other', 'com_jem/other.js')->useScript('jem.other');
        $wa->registerAndUseScript(
            'com_jem.image-repair',
            'media/com_jem/js/image-repair.js',
            array('version' => 'auto'),
            array('defer' => true)
        );

        $access2           = JemHelper::getAccesslevelOptions();
        $this->access      = $access2;
        $this->jemsettings = $jemsettings;
        $this->imageIntroSummary = JemImage::profileSummary($jemsettings, JemImageProfilePolicy::EVENT_INTRO);
        $this->imageFullSummary = JemImage::profileSummary($jemsettings, JemImageProfilePolicy::EVENT_FULL);
        JemImagePublicationPolicy::configureEditingForm($this->form, 'event', $jemsettings);

        $this->addToolbar();
        parent::display($tpl);
    }


    /**
     * Add the page title and toolbar.
     */
    protected function addToolbar()
    {
        Factory::getApplication()->input->set('hidemainmenu', true);

        $user         = JemFactory::getUser();
        $isNew        = ($this->item->id == 0);
        $checkedOut   = !($this->item->checked_out == 0 || $this->item->checked_out == $user->get('id'));
        $canEdit      = !$isNew && JemHelperBackend::can('event', 'edit', $this->item);
        $canCreate    = JemHelperBackend::canCreateEvent();
        $canSave      = !$checkedOut && (($isNew && $canCreate) || $canEdit);
        $canSave2New  = !$checkedOut && $canCreate;
        $canSave2Copy = !$checkedOut && !$isNew && $canEdit && $canCreate;
        $cancelText   = $isNew ? 'JTOOLBAR_CANCEL' : 'JTOOLBAR_CLOSE';

        ToolBarHelper::title($isNew ? Text::_('COM_JEM_ADD_EVENT') : Text::_('COM_JEM_EDIT_EVENT'), 'eventedit');

        if ($canSave) {
            ToolBarHelper::apply('event.apply');

            $toolbar = Toolbar::getInstance('toolbar');
            $saveGroup = $toolbar->dropdownButton('save-group')
                ->toggleSplit(true)
                ->icon('icon-save')
                ->buttonClass('btn btn-success')
                ->listCheck(false);

            $childBar = $saveGroup->getChildToolbar();
            $childBar->save('event.save');

            if ($canSave2New) {
                $childBar->save2new('event.save2new');
            }

            if ($canSave2Copy) {
                $childBar->save2copy('event.save2copy');
            }
        }

        ToolBarHelper::cancel('event.cancel', $cancelText);

        ToolBarHelper::divider();
        ToolbarHelper::inlinehelp();
        ToolBarHelper::help('editevents', true, 'https://www.joomlaeventmanager.net/documentation/backend/events/add-event');
    }
}
