<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Language\Text;
use Joomla\Filesystem\File;
use Joomla\Registry\Registry;
use Joomla\String\StringHelper;

use Joomla\Utilities\ArrayHelper;
require_once JPATH_SITE . '/components/com_jem/classes/imagefilenamepolicy.class.php';
require_once __DIR__ . '/../classes/frontendpublication.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/deletedobjectcleanup.class.php';
/**
 * JEM Venue Table
 */
class JemTableVenue extends Table
{
    use JemFrontendPublication;

    private array $preservedEditFields = [];

    /** Called only by the backend editor. Imports and direct table operations keep their own policy. */
    public function prepareBackendEdit(bool $canEditState, bool $canEditAuthor): void
    {
        $this->preservedEditFields = [];
        if (!$this->id) {
            if (!$canEditState) {
                $this->published = 0;
                $this->ordering = 0;
                $this->publish_up = null;
                $this->publish_down = null;
            }
            if (!$canEditAuthor) {
                // The regular insert path assigns the current user.
                $this->created_by = 0;
            }

            return;
        }

        if (!$canEditState) {
            $this->preservedEditFields = ['published', 'ordering', 'publish_up', 'publish_down'];
        }
        if (!$canEditAuthor) {
            $this->preservedEditFields[] = 'created_by';
        }
    }

    public function __construct(&$db)
    {
        parent::__construct('#__jem_venues', 'id', $db);
    }

    /**
     * Delete the venue row, then clean only its own attachments after the commit.
     * Event ownership checks remain in the model; images are managed separately.
     * @param mixed $pk Optional primary key; otherwise use this row's ID.
     * @return bool Whether the venue deletion succeeded.
     */
    public function delete($pk = null)
    {
        $id = (int) ($pk ?: $this->id);
        $db = $this->getDatabase();
        $db->transactionStart(true);
        try {
            if (!parent::delete($pk)) {
                throw new RuntimeException($this->getError() ?: 'Could not delete the JEM venue.');
            }
            $db->transactionCommit(true);
            JemDeletedObjectCleanup::afterDelete($db, 'venue' . $id);
            return true;
        } catch (Throwable $error) {
            $db->transactionRollback(true);
            $this->setError($error->getMessage());
            return false;
        }
    }

    /**
     * Overloaded bind method for the Venue table.
     */
    public function bind($array, $ignore = '')
    {
        // in here we are checking for the empty value of the checkbox

        if (!isset($array['map'])) {
            $array['map'] = 0 ;
        }

        if (array_key_exists('type_id', $array) && $array['type_id'] === '') {
            $array['type_id'] = null;
        }

        if (array_key_exists('created_by', $array)) {
            // 'created_by' is int(11) unsigned NOT NULL DEFAULT '0'; an empty
            // "Created by" selector submits '' which strict SQL modes reject.
            $array['created_by'] = (int) $array['created_by'];
        }

        if (isset($array['attribs']) && is_array($array['attribs'])) {
            $registry = new Registry;
            $registry->loadArray($array['attribs']);
            $array['attribs'] = (string) $registry;
        }

        if (isset($array['metadata']) && is_array($array['metadata'])) {
            $registry = new Registry;
            $registry->loadArray($array['metadata']);
            $array['metadata'] = (string) $registry;
        }

        //don't override without calling base class
        return parent::bind($array, $ignore);
    }

    /**
     * overloaded check function
     */
    public function check()
    {
        $jinput = Factory::getApplication()->input;

        if (trim($this->venue) == '') {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_NAME'));
            return false;
        }

        // Set alias
        $this->alias = JemHelper::stringURLSafe($this->alias);
        if (empty($this->alias)) {
            $this->alias = JemHelper::stringURLSafe($this->venue);
            if (trim(str_replace('-', '', $this->alias)) == '') {
                $this->alias = Factory::getDate()->format('Y-m-d-H-i-s');
            }
        }

        if ($this->map && !$this->hasMappableLocation()) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_MAP_ADDRESS'));
            return false;
        }

        if (trim($this->url)) {
            $this->url = strip_tags($this->url);

            if (strlen($this->url) > 199) {
                $this->setError(Text::_('COM_JEM_VENUE_ERROR_URL_LENGTH'));
                return false;
            }

            // convert IDN Domain to punycode for validation
            $urlToValidate = $this->url;
            $parsed = parse_url($this->url);
            
            if (isset($parsed['host']) && function_exists('idn_to_ascii')) {
                // convert host to ASCII/punycode
                $asciiHost = idn_to_ascii($parsed['host'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                
                if ($asciiHost !== false) {
                    $urlToValidate = str_replace($parsed['host'], $asciiHost, $this->url);
                }
            }

            // validate with converted URL
            if (filter_var($urlToValidate, FILTER_VALIDATE_URL) === false) {
                $this->setError(Text::_('COM_JEM_VENUE_ERROR_URL_FORMAT'));
                return false;
            }

            // allow http/https only
            if (!isset($parsed['scheme']) || !in_array($parsed['scheme'], ['http', 'https'])) {
                $this->setError(Text::_('COM_JEM_VENUE_ERROR_URL_SCHEME'));
                return false;
            }
        }

        $this->street = strip_tags($this->street);
        $streetlength = StringHelper::strlen($this->street);
        if ($streetlength > 50) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_STREET'));
            return false;
        }

        $this->postalCode = strip_tags($this->postalCode);
        if (StringHelper::strlen($this->postalCode) > 10) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_POSTALCODE'));
            return false;
        }

        $this->city = strip_tags($this->city);
        if (StringHelper::strlen($this->city) > 50) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_CITY'));
            return false;
        }

        $this->district = trim(strip_tags((string) $this->district));
        if (StringHelper::strlen($this->district) > 100) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_DISTRICT'));
            return false;
        }

        $this->level = trim(strip_tags((string) $this->level));
        if (StringHelper::strlen($this->level) > 100) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_LEVEL'));
            return false;
        }

        $this->capacity = ($this->capacity === '' || $this->capacity === null) ? 0 : $this->capacity;
        if (filter_var($this->capacity, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => 4294967295))) === false) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_CAPACITY'));
            return false;
        }
        $this->capacity = (int) $this->capacity;

        $this->state = strip_tags($this->state);
        if (StringHelper::strlen($this->state) > 50) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_STATE'));
            return false;
        }

        $this->country = strip_tags($this->country);
        if (StringHelper::strlen($this->country) > 2) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_COUNTRY'));
            return false;
        }

        $this->timezone = trim(strip_tags((string) ($this->timezone ?? '')));
        if ($this->timezone !== '' && !JemHelper::isValidTimeZone($this->timezone)) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_TIMEZONE'));
            return false;
        }

        $this->email = trim(strip_tags((string) $this->email));
        if (StringHelper::strlen($this->email) > 254) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_EMAIL_LENGTH'));
            return false;
        }
        if ($this->email !== '' && filter_var($this->email, FILTER_VALIDATE_EMAIL) === false) {
            $this->setError(Text::_('COM_JEM_VENUE_ERROR_EMAIL_FORMAT'));
            return false;
        }

        foreach (array('phone', 'mobile') as $contactField) {
            $this->{$contactField} = trim(strip_tags((string) $this->{$contactField}));
            if (StringHelper::strlen($this->{$contactField}) > 50) {
                $this->setError(Text::_($contactField === 'phone' ? 'COM_JEM_VENUE_ERROR_PHONE' : 'COM_JEM_VENUE_ERROR_MOBILE'));
                return false;
            }
        }

        return true;
    }

    /**
     * Overloaded store method for the Venue table.
     */
    public function store($updateNulls = false)
    {
        $date        = Factory::getDate();
        $user        = JemFactory::getUser();
        $userid      = $user->get('id');
        $app         = Factory::getApplication();
        $jinput      = $app->input;
        $jemsettings = JemHelper::config();

        // Check if we're in the front or back
        if ($app->isClient('administrator')) {
            $backend = true;
        } else {
            $backend = false;
        }

        if ($this->id) {
            // Existing venue
            $this->modified = $date->toSql();
            $this->modified_by = $userid;
        } else {
            // New venue
            if (!intval($this->created)) {
                $this->created = $date->toSql();
            }
            if (empty($this->created_by)) {
                $this->created_by = $userid;
            }
        }

        // Check if image was selected
        $image_dir = JPATH_SITE.'/images/jem/venues/';
        $filetypes = $jemsettings->image_filetypes ?: 'jpg,gif,png,webp';
        $allowable = explode(',', strtolower($filetypes));
        array_walk($allowable, function(&$v){$v = trim($v);});
        $image_to_delete = false;
        $uploadedImages = array();
        $replacedImages = array();

        // get image (frontend) - allow "removal on save" (Hoffi, 2014-06-07)
        if (!$backend) {
            if (($jemsettings->imageenabled == 2 || $jemsettings->imageenabled == 1)) {
                $file = $jinput->files->get('userfile', array(), 'array');
                $removeimage = $jinput->getInt('removeimage', 0);
                $locimage = $jinput->getCmd('locimage', '');

                if (empty($file)) {
                    $file2 = $jinput->files->get('jform', array(), 'array');
                    if (!empty($file2['userfile'])) {
                        $file = $file2['userfile'];
                    }
                }

                if (!empty($file['name'])) {
                    $filename = JemImageFilenamePolicy::upload(
                        $file, $image_dir, $jemsettings, 'userfile', $uploadedImages, $replacedImages
                    );
                    if ($filename === false) {
                        return false;
                    }
                    $image_to_delete = $this->locimage;
                    $this->locimage = $filename;
                } elseif (!empty($removeimage)) {
                    // if removeimage is non-zero remove image from venue
                    // (file will be deleted later (e.g. housekeeping) if unused)
                    $image_to_delete = $this->locimage;
                    $this->locimage = '';
                } elseif (!$this->id && is_null($this->locimage) && !empty($locimage)) {
                    // venue is a copy so copy locimage too
                    if (is_file($image_dir . $locimage)) {
                        // if it's already within image folder it's safe
                        $this->locimage = $locimage;
                    }
                }
            } // end image if
        } // if (!backend)

        $format = File::getExt($image_dir . $this->locimage);
        if (!in_array($format, $allowable))
        {
            $this->locimage = '';
        }

        if (!$backend) {
            // check if the user has the required rank to publish this venue
            if (!$this->id && !$user->can('publish', 'venue', $this->id, $this->created_by)) {
                $this->published = 0;
            }
        }

        // item must be stored BEFORE image deletion
        $ret = $backend && $this->id && $this->preservedEditFields
            ? $this->storePreservingFields($updateNulls, $this->preservedEditFields)
            : $this->storeWithPublicationAccess($updateNulls, $app, $user, 'venue');
        if ($ret) {
            $this->preservedEditFields = [];
        }
        JemImageFilenamePolicy::finish($uploadedImages, $replacedImages, (bool) $ret);
        if ($ret) {
            JemHelper::refreshVenueEventUtcDates($this->id, $this->timezone);
        }
        if ($ret && $image_to_delete) {
            JemHelper::delete_unused_image_files('venue', $image_to_delete);
        }

        return $ret;
    }

    /**
     * try to insert first, update if fails
     *
     * Can be overloaded/supplemented by the child class
     *
     * @access public
     * @param  boolean If false, null object variables are not updated
     * @return null|string null if successful otherwise returns and error message
     */
    public function insertIgnore($updateNulls = false)
    {

        try {
            $ret = $this->_insertIgnoreObject($this->_tbl, $this, $this->_tbl_key);
        } catch (RuntimeException $e){
            $this->setError(get_class($this).'::store failed - '.$e->getMessage());
            return false;
        }
        return true;
    }

    /**
     * Inserts a row into a table based on an objects properties, ignore if already exists
     *
     * @access protected
     * @param  string  The name of the table
     * @param  object  An object whose properties match table fields
     * @param  string  The name of the primary key. If provided the object property is updated.
     * @return int number of affected row
     */
    protected function _insertIgnoreObject($table, &$object, $keyName = NULL)
    {
        $fmtsql = 'INSERT IGNORE INTO '.$this->_db->quoteName($table).' (%s) VALUES (%s) ';
        $fields = array();

        foreach (get_object_vars($object) as $k => $v) {
            if (is_array($v) or is_object($v) or $v === NULL) {
                continue;
            }
            if ($k[0] == '_') { // internal field
                continue;
            }
            $fields[] = $this->_db->quoteName($k);
            $values[] = $this->_db->quote($v);
        }

        $this->_db->setQuery(sprintf($fmtsql, implode(",", $fields), implode(",", $values)));
        if ($this->_db->execute() === false) {
            return false;
        }
        $id = $this->_db->insertid();
        if ($keyName && $id) {
            $object->$keyName = $id;
        }

        return $this->_db->getAffectedRows();
    }

    /**
     * Method to set the publishing state for a row or list of rows in the database
     * table. The method respects checked out rows by other users and will attempt
     * to checkin rows that it can after adjustments are made.
     *
     * @param  mixed    $pks     An array of primary key values to update. If not set
     *                           the instance property value is used. [optional]
     * @param  integer  $state   The publishing state. eg. [0 = unpublished, 1 = published] [optional]
     * @param  integer  $userId  The user id of the user performing the operation. [optional]
     *
     * @return boolean  True on success.
     */
    public function publish($pks = null, $state = 1, $userId = 0)
    {
        // Initialise variables.
        $k = $this->_tbl_key;

        // Sanitize input.
        ArrayHelper::toInteger($pks);
        $userId = (int) $userId;
        $state = (int) $state;

        // If there are no primary keys set check to see if the instance key is set.
        if (empty($pks)) {
            if ($this->$k) {
                $pks = array((int)$this->$k);
            } else {
                // Nothing to set publishing state on, return false.
                $this->setError(Text::_('JLIB_DATABASE_ERROR_NO_ROWS_SELECTED'));
                return false;
            }
        }

        // Build the WHERE clause for the primary keys.
        $where = $this->_db->quoteName($k) . ' IN (' . implode(',', $pks) . ')';

        // Determine if there is checkin support for the table.
        if (!property_exists($this, 'checked_out') || !property_exists($this, 'checked_out_time')) {
            $checkin = '';
        } else {
            $checkin = ' AND (checked_out IS null OR checked_out = 0 OR checked_out = ' . (int) $userId . ')';
        }

        // Update the publishing state for rows with the given primary keys.
        $query = $this->_db->getQuery(true);
        $query->update($this->_db->quoteName($this->_tbl));
        $query->set($this->_db->quoteName('published') . ' = ' . (int) $state);
        $query->where($where);


        // Check for a database error.
        // TODO: use exception handling
        // if ($this->_db->getErrorNum()) {
        //     $this->setError($this->_db->getErrorMsg());
        //     return false;
        // }

        try
        {
            $this->_db->setQuery($query . $checkin);
            $this->_db->execute();
        }
        catch (RuntimeException $e)
        {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'notice');
        }

        // If checkin is supported and all rows were adjusted, check them in.
        if ($checkin && (count($pks) == $this->_db->getAffectedRows())) {
            // Checkin the rows.
            foreach ($pks as $pk) {
                $this->checkin($pk);
            }
        }

        // If the Table instance value is in the list of primary keys that were set, set the instance.
        if (in_array($this->$k, $pks)) {
            $this->published = $state;
        }

        $this->setError('');

        return true;
    }

    /**
     * A venue can expose a map link only when it has a full address or valid coordinates.
     */
    protected function hasMappableLocation(): bool
    {
        $hasAddress = trim((string) $this->street) !== ''
            && trim((string) $this->city) !== ''
            && trim((string) $this->country) !== ''
            && trim((string) $this->postalCode) !== '';

        if ($hasAddress) {
            return true;
        }

        $latitude = trim((string) $this->latitude);
        $longitude = trim((string) $this->longitude);

        if ($latitude === '' || $longitude === '' || !is_numeric($latitude) || !is_numeric($longitude)) {
            return false;
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        return $latitude >= -90.0 && $latitude <= 90.0
            && $longitude >= -180.0 && $longitude <= 180.0
            && $latitude !== 0.0
            && $longitude !== 0.0;
    }
}
?>
