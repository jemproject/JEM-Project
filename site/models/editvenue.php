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
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;

// Base this model on the backend version.
require_once JPATH_ADMINISTRATOR . '/components/com_jem/models/venue.php';
require_once JPATH_SITE . '/components/com_jem/classes/customfields.class.php';

/**
 * Editvenue Model
 */
class JemModelEditvenue extends JemModelVenue
{
    /**
     * Keep the stored publication state and map preference when the editor cannot change them.
     *
     * @param array $data Validated form data; the controller checks create/edit permission.
     * @return bool True on success, false on access, loading or validation failure.
     */
    public function save($data)
    {
        $user = JemFactory::getUser();
        if (!JemFrontendAccess::canAssignViewLevel($user, $data['access'] ?? null)) {
            $this->setError(Text::_('COM_JEM_FRONTEND_ACCESS_INVALID'));

            return false;
        }

        $mapService = (int) JemHelper::globalattribs()->get('global_show_mapserv', 0);
        $mapHidden = !in_array($mapService, [1, 2, 3, 4, 5], true);
        $venueId = (int) ($data['id'] ?? 0);
        if ($venueId > 0 && ($mapHidden || array_key_exists('published', $data))) {
            $table = $this->getTable();
            if (!$table->load($venueId)) {
                $this->setError(Text::_('COM_JEM_VENUE_ERROR_VENUE_NOT_FOUND'));

                return false;
            }

            if (array_key_exists('published', $data) && !$user->can('publish', 'venue', $venueId, (int) $table->created_by)) {
                unset($data['published']);
            }
        }

        if ($mapHidden) {
            // Copies have a new record ID and follow the same default as new venues.
            $data['map'] = $venueId > 0 ? (int) $table->map : 0;
        }

        return parent::save($data);
    }

    /**
     * Model typeAlias string. Used for version history.
     * @var        string
     */
    public $typeAlias = 'com_jem.venue';

    public function getForm($data = array(), $loadData = true)
    {
        $form = parent::getForm($data, $loadData);

        if ($form) {
            JemCustomFields::applyFormLabels($form, 'venue', 'frontend_edit');
        }

        return $form;
    }

    /**
     * Method to auto-populate the model state.
     *
     * Note. Calling getState in this method will result in recursion.
     */
    protected function populateState()
    {
        $app = Factory::getApplication();

        // Load state from the request.
        $pk = $app->input->getInt('a_id', 0);
        $this->setState('venue.id', $pk);

        $fromId = $app->input->getInt('from_id', 0);
        $this->setState('venue.from_id', $fromId);

        $return = $app->input->get('return', '', 'base64');
        $decodedReturn = $return ? base64_decode($return, true) : false;
        $this->setState('return_page', ($decodedReturn && Uri::isInternal($decodedReturn)) ? $decodedReturn : '');

        // Load the parameters.
        $params = $app->getParams();
        $this->setState('params', $params);

        $this->setState('layout', $app->input->getCmd('layout', ''));
    }

    /**
     * Method to get venue data.
     *
     * @param  integer The id of the venue.
     * @return mixed item data object on success, false on failure.
     */
    public function getItem($itemId = null)
    {
        $jemsettings = JemHelper::config();
        $user = JemFactory::getUser();

        // Initialise variables.
        $itemId = (int) (!empty($itemId)) ? $itemId : $this->getState('venue.id');

        $doCopy = false;
        if (!$itemId && $this->getState('venue.from_id')) {
            $itemId = $this->getState('venue.from_id');
            $doCopy = true;
        }

        // Get a row instance.
        $table = $this->getTable();

        // Attempt to load the row.
        $return = $table->load($itemId);

        // Check for a table object error.
        if ($return === false) {
            if ($table->getError()) {
                $this->setError($table->getError());
            }

            return false;
        }

        $properties = $table->getProperties(1);
        $value = ArrayHelper::toObject($properties, 'stdClass');

        if ($doCopy) {
            $value->id = 0;
            $value->author_ip = '';
            $value->created = '';
            $value->created_by = '';
            $value->modified = '';
            $value->modified_by = '';
            $value->version = '';
        }

        // Convert attrib field to Registry.
        $registry = new Registry();
        $registry->loadString($value->attribs ?? '{}');
        $value->attribs = $registry->toArray();

        $globalregistry = JemHelper::globalattribs();

        $value->params = clone $globalregistry;
        $value->params->merge($registry);

        // Compute selected asset permissions.
        //  Check edit permission.
        $value->params->set('access-edit', $user->can('edit', 'venue', $value->id, $value->created_by));
        //  Check edit state permission.
        $value->params->set('access-change', $user->can('publish', 'venue', $value->id, $value->created_by));

        $value->author_ip = JemHelper::getStoredIP();

        // Get attachments - but not on copied venues
        $files = JemAttachment::getAttachments('venue' . $value->id, true);
        $value->attachments = $files;

        // Preset values on new venues.
        if (empty($itemId)) {
            if (isset($jemsettings->defaultCountry)) {
                $value->country = $jemsettings->defaultCountry;
            }

            $value->map = (int) JemHelper::globalattribs()->get('global_show_mapserv', 0) > 0 ? 1 : 0;
        }

        return $value;
    }

    protected function loadForm($name, $source = null, $options = array(), $clear = false, $xpath = false)
    {
    //    JForm::addFieldPath(JPATH_COMPONENT_ADMINISTRATOR . '/models/fields');

        return parent::loadForm($name, $source, $options, $clear, $xpath);
    }

    /**
     * Get the return URL.
     *
     * @return string return URL.
     */
    public function getReturnPage()
    {
        return base64_encode($this->getState('return_page'));
    }

}
