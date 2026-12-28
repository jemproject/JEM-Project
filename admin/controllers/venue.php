<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Uri\Uri;

require_once (JPATH_COMPONENT_SITE.'/classes/controller.form.class.php');

/**
 * Controller: Venue
 */
class JemControllerVenue extends JemControllerForm
{
    /** @var int|null Profile selected by the model after a successful save. */
    private $savedCapacityProfileId = null;

    /**
     * @var    string  The prefix to use with controller messages.
     */
    protected $text_prefix = 'COM_JEM_VENUE';

    /** Preserve existing image credits when Joomla resets the copied record ID. */
    public function save($key = null, $urlVar = 'id')
    {
        $this->checkToken();
        $app = Factory::getApplication();
        $data = $app->input->post->get('jform', array(), 'array');
        $recordId = (int) ($data['id'] ?? $app->input->getInt('id'));
        if ($this->getTask() === 'save2copy' && $recordId > 0
            && $this->allowEdit(array('id' => $recordId))) {
            $this->getModel()->setState('image_metadata.copy_source', $recordId);
        }

        return parent::save($key, $urlVar);
    }


    /**
     * Constructor.
     *
     * @param    array An optional associative array of configuration settings.
     * @see        FormController
     */
    public function __construct($config = array()) {
        parent::__construct($config);
    }

    /**
     * Require the dedicated backend venue-create permission.
     */
    protected function allowAdd($data = array())
    {
        return JemHelperBackend::can('venue', 'create');
    }

    /**
     * Authorise editing from the venue owner stored in the database.
     */
    protected function allowEdit($data = array(), $key = 'id')
    {
        $recordId = isset($data[$key]) ? (int) $data[$key] : 0;

        if ($recordId <= 0) {
            return false;
        }

        $record = $this->getModel()->getItem($recordId);

        return is_object($record)
            && (int) ($record->id ?? 0) === $recordId
            && JemHelperBackend::can('venue', 'edit', $record);
    }

    /**
     * Keep the profile being edited selected after Save or Apply.
     */
    protected function getRedirectToItemAppend($recordId = null, $urlVar = 'id')
    {
        $append = parent::getRedirectToItemAppend($recordId, $urlVar);
        $formData = $this->input->post->get('jform', array(), 'array');
        $profileId = $this->savedCapacityProfileId
            ?? (int) ($formData['capacity_profile_id'] ?? $this->input->getInt('profile_id', 0));
        if ($profileId > 0) {
            $append .= '&profile_id=' . $profileId;
        }
        if ($this->input->getCmd('active_tab') === 'capacity') {
            $append .= '&active_tab=capacity';
        }

        return $append;
    }

    /**
     * Function that allows child controller access to model data
     * after the data has been saved.
     * Here used to trigger the jem plugins, mainly the mailer.
     *
     * @param   object          $model      The data model object.
     * @param   array           $validData  The validated data.
     *
     * @return  void
     */
    protected function _postSaveHook($model, $validData = array()) {
        $this->savedCapacityProfileId = (int) $model->getState('venue.capacity_profile_id', 0);
        if (in_array($this->getTask(), ['apply', 'save2copy'], true) && $this->savedCapacityProfileId > 0) {
            // Joomla builds its redirect before this hook; use the saved model's profile identity.
            $redirect = new Uri($this->redirect);
            $redirect->setVar('profile_id', $this->savedCapacityProfileId);
            if ($this->input->getCmd('active_tab') === 'capacity') {
                $redirect->setVar('active_tab', 'capacity');
            }
            $this->setRedirect((string) $redirect);
        }
        $isNew = $model->getState('venue.new');
        $id    = $model->getState('venue.id');

        // trigger all jem plugins
        PluginHelper::importPlugin('jem');
        $dispatcher = JemFactory::getDispatcher();
        $dispatcher->triggerEvent('onVenueEdited', array($id, $isNew));

        // but show warning if mailer is disabled
        if (!PluginHelper::isEnabled('jem', 'mailer')) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_GLOBAL_MAILERPLUGIN_DISABLED'), 'notice');
        }
    }

}
