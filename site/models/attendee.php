<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Language\Text;

/**
 * JEM Component attendee Model
 *
 * @package JEM
 *
 */
class JemModelAttendee extends BaseDatabaseModel
{
    protected $regname = 1;

    /**
     * Attendee id
     *
     * @var int
     */
    protected $_id = null;

    /**
     * Attendee data array
     *
     * @var array
     */
    protected $_data = null;

    /**
     * Constructor
     *
     */
    public function __construct()
    {
        parent::__construct();

        $settings = JemHelper::globalattribs();
        $this->regname = $settings->get('global_regname','1');

        $array = Factory::getApplication()->input->get('cid', array(0), 'array');
        $this->setId((int)$array[0]);
    }

    /**
     * Method to set the identifier
     *
     * @access public
     * @param  int attendee/registration identifier
     */
    public function setId($id)
    {
        // Set category id and wipe data
        $this->_id = $id;
        $this->_data = null;
    }

    /**
     * Method to get attendee data
     *
     * @access public
     * @return array
     */
    public function getData()
    {
        if (!$this->_loadData()) {
            $this->_initData();
        }

        return $this->_data;
    }

    /**
     * Method to load attendee data
     *
     * @access protected
     * @return boolean  True on success
     */
    protected function _loadData()
    {
        // Lets load the content if it doesn't already exist
        if (empty($this->_data))
        {
            $query = 'SELECT r.*, ' . ($this->regname ? 'u.name' : 'u.username') . ' AS username '
                   . ' FROM #__jem_register AS r '
                   . ' LEFT JOIN #__users AS u ON u.id = r.uid '
                   . ' WHERE r.id = '.$this->_db->quote($this->_id)
                   ;
            $this->_db->setQuery($query);
            $this->_data = $this->_db->loadObject();

            return (bool) $this->_data;
        }

        return true;
    }

    /**
     * Method to initialise attendee data
     *
     * @access protected
     * @return boolean  True on success
     */
    protected function _initData()
    {
        // Lets load the content if it doesn't already exist
        if (empty($this->_data)) {
            $data = Table::getInstance('jem_register', '');
            $data->username = null;
            $this->_data = $data;
        }

        return true;
    }

    public function toggle()
    {
        $attendee = $this->getData();

        if (!$attendee->id) {
            $this->setError(Text::_('COM_JEM_MISSING_ATTENDEE_ID'));
            return false;
        }

        if (!in_array(JemRegistrationTransition::logicalStatus($attendee), array(
            JemRegistrationTransition::ATTENDING,
            JemRegistrationTransition::WAITING_LIST,
        ), true)) {
            $this->setError(Text::_('COM_JEM_ATTENDEES_STATUS_UNKNOWN'));
            return false;
        }

        $after = clone $attendee;
        $after->waiting = $attendee->waiting ? 0 : 1;

        try {
            $result = (new JemRegistrationService($this->_db))->save($after, array(
                'actorId' => (int) Factory::getApplication()->getIdentity()->id,
                'source'  => 'site.attendee.toggle',
                'respectPlaces' => true,
            ));
        } catch (Throwable $e) {
            $this->setError($e->getMessage());
            return false;
        }

        $this->_data = $result->after;
        return true;
    }

    public function setRegistrationStatus($status)
    {
        $attendee = $this->getData();

        if (!$attendee->id) {
            $this->setError(Text::_('COM_JEM_MISSING_ATTENDEE_ID'));
            return false;
        }

        $status = (int) $status;

        if (!in_array($status, array(-1, 0, 1, 2), true)) {
            $this->setError(Text::_('COM_JEM_ATTENDEES_STATUS_UNKNOWN'));
            return false;
        }

        $after = clone $attendee;
        JemRegistrationTransition::applyLogicalStatus($after, $status);

        try {
            $result = (new JemRegistrationService($this->_db))->save($after, array(
                'actorId' => (int) Factory::getApplication()->getIdentity()->id,
                'source'  => 'site.attendee.status',
                'respectPlaces' => true,
            ));
        } catch (Throwable $e) {
            $this->setError($e->getMessage());
            return false;
        }

        $this->_data = $result->after;
        return true;
    }

    /**
     * Method to store the attendee
     *
     * @access public
     * @return boolean  True on success
     */
    public function store($data)
    {
        $row = $this->getTable('jem_register', '');

        // bind it to the table
        if (!$row->bind($data)) {
            $this->setError($row->getError() ?: Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));
            Factory::getApplication()->enqueueMessage($this->getError(), 'error');
            return false;
        }

        // sanitise id field
        $row->id = (int) $row->id;

        // Are we saving from an item edit?
        if (!$row->id) {
            $row->uregdate = gmdate('Y-m-d H:i:s');
        }

        // Make sure the data is valid
        if (!$row->check()) {
            $this->setError($row->getError());
            return false;
        }

        try {
            $result = (new JemRegistrationService($this->_db))->save($row, array(
                'actorId' => (int) Factory::getApplication()->getIdentity()->id,
                'source'  => $row->id ? 'site.attendee.edit' : 'site.attendee.add',
                'respectPlaces' => true,
                'allowWaiting'  => !$row->id,
                'requireExisting' => (bool) $row->id,
                'requireNew'      => !$row->id,
            ));
        } catch (Throwable $e) {
            $this->setError($e->getMessage());
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'error');
            return false;
        }

        $this->_data = $result->after;
        return $result->after;
    }
}
?>
