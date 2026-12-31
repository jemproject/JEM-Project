<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Registry\Registry;
use Joomla\CMS\Log\Log;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Path;
use Joomla\String\StringHelper;

use Joomla\Utilities\ArrayHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\LanguageFactoryInterface;

require_once __DIR__ . '/admin.php';
require_once JPATH_SITE . '/components/com_jem/classes/registrationaccesspolicy.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/seriesperiod.class.php';
require_once JPATH_ADMINISTRATOR . '/components/com_jem/helpers/helper.php';
require_once JPATH_SITE . '/components/com_jem/classes/customfields.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/seriesattachments.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/categorycustomfields.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/eventimagepath.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/categoryimagepath.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/eventseries.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/finderdeferral.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/deletedobjectcleanup.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/featurepolicy.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/reminderservice.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/recurrencevalidator.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/recurrencechange.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/seriesinheritance.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/recurrenceexclusions.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/venueaccess.class.php';
require_once JPATH_ADMINISTRATOR . '/components/com_jem/classes/eventpricingcapacity.class.php';
require_once JPATH_ADMINISTRATOR . '/components/com_jem/classes/spaceavailability.class.php';

/**
 * Event model.
 */
class JemModelEvent extends JemModelAdmin
{
    /**
     * Constructor
     */
    public function __construct($config = array(), $factory = null)
    {
        parent::__construct($config, $factory);
        
        // Set the dispatcher for Joomla 6 compatibility
        if (method_exists($this, 'setDispatcher')) {
            $this->setDispatcher(Factory::getApplication()->getDispatcher());
        }
    }

    /**
     * Method to change the published state of one or more records.
     *
     * @param  array   &$pks  A list of the primary keys to change.
     * @param  integer $value The value of the published state.
     *
     * @return boolean True on success.
     *
     * @since  2.2.2
     */
    public function publish(&$pks, $value = 1)
    {
        if ((int) $value === 1 && !$this->validateSpecialDayPublishEvents($pks)) {
            return false;
        }

        // Additionally include the JEM plugins for the onContentChangeState event.
        PluginHelper::importPlugin('jem');

        return parent::publish($pks, $value);
    }

    /** Execute a single, previously reviewed housekeeping deletion through the normal event lifecycle. */
    private ?string $deletionSnapshot = null;

    public function deleteReviewedEvent(int $id, string $snapshot): bool
    {
        require_once __DIR__ . '/../classes/housekeepingevents.class.php';
        $ids = [$id];
        $this->deletionSnapshot = $snapshot;
        try {
            return $this->delete($ids);
        } finally {
            $this->deletionSnapshot = null;
        }
    }

    /**
     * Method to test whether a record can be deleted.
     *
     * @param  object  A record object.
     * @return boolean True if allowed to delete the record. Defaults to the permission set in the component.
     */
    protected function canDelete($record)
    {
        if ($this->replacingRecurrence) {
            return $this->canReplaceRecurrenceChild('delete', (array) $record);
        }
        if ($this->deletionSnapshot !== null) {
            return JemHousekeepingEvents::allowed($record);
        }
        if (!empty($record->id) && ($record->published == -2)) {
            return JemHelperBackend::can('event', 'delete', $record);
        }

        return false;
    }

    /**
     * Method to delete one or more event records.
     *
     * @param   array  &$pks  An array of event record primary keys.
     *
     * @return  boolean
     */
    public function delete(&$pks)
    {
        $pks = (array) $pks;
        $db = Factory::getContainer()->get('DatabaseDriver');
        $seriesIds = array();
        if ($pks) {
            $query = $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__jem_events'))
                ->whereIn($db->quoteName('parent_event_id'), array_map('intval', $pks));
            $db->setQuery($query);
            if ((int) $db->loadResult() > 0) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_HAS_CHILDREN'));
                return false;
            }

            $query = $db->getQuery(true)
                ->select($db->quoteName('series_id'))
                ->from($db->quoteName('#__jem_events'))
                ->whereIn($db->quoteName('id'), array_map('intval', $pks))
                ->where($db->quoteName('series_id') . ' IS NOT NULL');
            $db->setQuery($query);
            $seriesIds = array_values(array_unique(array_filter(array_map('intval', $db->loadColumn() ?: array()))));
        }

        // Reject a mixed selection before Joomla starts deleting individual occurrences.
        // The table repeats the checks under lock at deletion time.
        if ($pks && !$this->replacingRecurrence) {
            require_once JPATH_SITE . '/components/com_jem/classes/eventretention.class.php';
            $rows = $db->setQuery('SELECT * FROM #__jem_events WHERE id IN ('
                . implode(',', array_map('intval', $pks)) . ')')->loadAssocList();
            foreach ($rows as $row) {
                if ($reason = JemEventRetention::deletionBlock($db, $row)) {
                    $this->setError(Text::_($reason));
                    return false;
                }
            }
        }

        if (!parent::delete($pks)) {
            return false;
        }

        $recurrenceCleaned = false;

        foreach ($pks as $pk) {
            if (JemHelper::dissolve_recurrence($pk)) {
                $recurrenceCleaned = true;
            }
        }

        if ($recurrenceCleaned) {
            $this->cleanCache();
        }

        foreach ($seriesIds as $seriesId) {
            $this->repairCustomSeriesAfterDelete($seriesId);
        }

        return true;
    }

    protected function repairCustomSeriesAfterDelete($seriesId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('series_id') . ' = ' . (int) $seriesId)
            ->order($db->quoteName('series_order') . ' ASC, ' . $db->quoteName('id') . ' ASC');
        $db->setQuery($query);
        $remaining = array_map('intval', $db->loadColumn() ?: array());

        try {
            $db->transactionStart(true);

            if (count($remaining) < 2) {
                if ($remaining) {
                    $query = $db->getQuery(true)
                        ->update($db->quoteName('#__jem_events'))
                        ->set($db->quoteName('series_id') . ' = NULL')
                        ->set($db->quoteName('series_order') . ' = 0')
                        ->where($db->quoteName('id') . ' = ' . $remaining[0]);
                    $db->setQuery($query)->execute();
                }
                $query = $db->getQuery(true)
                    ->delete($db->quoteName('#__jem_event_series'))
                    ->where($db->quoteName('id') . ' = ' . (int) $seriesId);
                $db->setQuery($query)->execute();
                $db->transactionCommit(true);
                return;
            }

            foreach ($remaining as $index => $eventId) {
                $event = (object) array(
                    'id' => $eventId,
                    'series_order' => $index + 1,
                );
                $db->updateObject('#__jem_events', $event, 'id');
            }

            $series = (object) array('id' => (int) $seriesId, 'root_event_id' => $remaining[0]);
            $db->updateObject('#__jem_event_series', $series, 'id');
            $db->transactionCommit(true);
        } catch (Throwable $error) {
            $db->transactionRollback(true);
            throw $error;
        }
    }

    /**
     * Method to test whether a record can be published/unpublished.
     *
     * @param  object  A record object.
     * @return boolean True if allowed to change the state of the record. Defaults to the permission set in the component.
     */
    protected function canEditState($record)
    {
        return JemHelperBackend::can('event', 'edit.state', $record);
    }

    /**
     * Returns a reference to the a Table object, always creating it.
     *
     * @param  type   The table type to instantiate
     * @param  string A prefix for the table class name. Optional.
     * @param  array  Configuration array for model. Optional.
     * @return Table A database object
     */
    public function getTable($type = 'Event', $prefix = 'JemTable', $config = array())
    {
        $table = Table::getInstance($type, $prefix, $config);
        if ($this->replacingRecurrence && $table instanceof JemTableEvent) {
            $table->prepareSeriesCleanup();
        } elseif ($this->deletionSnapshot !== null && $table instanceof JemTableEvent) {
            $table->prepareReviewedDeletion($this->deletionSnapshot);
        }

        return $table;
    }

    /**
     * Method to get the form.
     *
     * @param  array   $data     Data for the form.
     * @param  boolean $loadData True if the form is to load its own data (default case), false if not.
     * @return mixed   A JForm object on success, false on failure
     */
    public function getForm($data = array(), $loadData = true)
    {
        // Get the form.
        $form = $this->loadForm('com_jem.event', 'event', array('control' => 'jform', 'load_data' => $loadData));
        if (empty($form)) {
            return false;
        }

        $scope = Factory::getApplication()->isClient('administrator') ? 'backend' : 'frontend_edit';
        JemCustomFields::applyFormLabels($form, 'event', $scope);
        JemCategoryCustomFields::prepareEventForm($form, $data);

        if ((int) JemHelper::globalattribs()->get('event_use_associated_article', 1) !== 1) {
            $form->removeField('article_id');
            $form->removeField('article_target_category_id');
            $form->removeField('create_article');
            $form->removeField('article_auto_info');
        }

        if ($scope === 'backend') {
            $recordId = (int) $form->getValue('id');
            $categoryIds = array_values(array_unique(array_filter(array_map(
                'intval',
                (array) $form->getValue('cats')
            ))));
            $stateRecord = null;
            $canEditState = false;

            if ($recordId > 0) {
                $stateRecord = $this->getStoredEventAclRecord($recordId);

                if ($stateRecord !== null) {
                    $categoryIds = $stateRecord->cats;
                    $canEditState = JemHelperBackend::canEventCategories(
                        'edit.state',
                        $categoryIds,
                        $stateRecord
                    );
                }
            } else {
                $canEditState = JemHelperBackend::canManageAnyEvent('edit.state');
            }

            if (!$canEditState) {
                foreach (array('featured', 'ordering', 'publish_up', 'publish_down', 'published') as $fieldName) {
                    $form->setFieldAttribute($fieldName, 'disabled', 'true');
                    $form->setFieldAttribute($fieldName, 'filter', 'unset');
                }
            }

            if (!JemHelperBackend::can('event', 'edit.created')) {
                $form->setFieldAttribute('created_by', 'disabled', 'true');
                $form->setFieldAttribute('created_by', 'filter', 'unset');
            }
        }

        return $form;
    }

    /**
     * Method to get a single record.
     *
     * @param  integer The id of the primary key.
     *
     * @return mixed   Object on success, false on failure.
     */
    public function getItem($pk = null)
    {
        $jemsettings = JemAdmin::config();

        if ($item = parent::getItem($pk)) {
            // Convert the params field to an array.
            // (this may throw an exception - but there is nothings we can do)
            $registry = new Registry;
            $registry->loadString($item->attribs ?? '{}');
            $item->attribs = $registry->toArray();
            require_once JPATH_SITE . '/components/com_jem/classes/waitinglistpromotion.class.php';
            $item->waitinglist_promotion = empty($item->id) ? JemWaitingListPromotion::MODE_AUTOMATIC
                : JemWaitingListPromotion::eventMode($item, $jemsettings);
            $item->event_schedule = isset($item->attribs['event_schedule'])
                ? json_encode($item->attribs['event_schedule']) : '';
            $item->registration_intro = $item->attribs['registration_intro'] ?? '';
            $item->recurrence_exclusions = JemRecurrenceExclusions::fromAttribs($item->attribs);
            JemRecurrenceCount::bindEditor($item);
            $item->series_period = JemSeriesPeriod::editorValue($item);
            $item->registration_footer = $item->attribs['registration_footer'] ?? '';
            try {
                require_once JPATH_SITE . '/components/com_jem/factory.php';
                $reminderService = new JemReminderService();
                $item->reminder_ids = !empty($item->id)
                    ? $reminderService->getEventDefinitionIds((int) $item->id)
                    : $reminderService->getDefaultDefinitionIds();
            } catch (Throwable $error) {
                $item->reminder_ids = array();
            }
            $item->event_reminders_enabled = !empty($item->reminder_ids) ? 1 : 0;
            $item->apply_reminders_to_series = 0;

            // Convert the metadata field to an array.
            $registry = new Registry;
            $registry->loadString($item->metadata ?? '{}');
            $item->metadata = $registry->toArray();

            $item->articletext = ($item->fulltext && trim($item->fulltext) != '') ? $item->introtext . "<hr id=\"system-readmore\" />" . $item->fulltext : $item->introtext;

            $db = Factory::getContainer()->get('DatabaseDriver');
            $item->cats = $this->getEventCategoryIds((int) $item->id);

            $query = $db->getQuery(true);
            $query->select('SUM(places)');
            $query->from('#__jem_register');
            $query->where(array('event= ' . $db->quote($item->id), 'status=1', 'waiting=0'));

            $db->setQuery($query);
            $res = $db->loadResult();
            $item->booked = $res;

            $files = JemAttachment::getAttachments('event' . $item->id, true);
            $item->attachments = $files;
            $item->seriesAttachments = JemSeriesAttachments::inherited($item, true);

            // Load links of events
            if ($item->id) {
                $query = $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__jem_links'))
                    ->where($db->quoteName('event_id') . ' = ' . (int) $item->id)
                    ->order($db->quoteName('ordering') . ' ASC');

                $db->setQuery($query);
                $links = $db->loadObjectList();

                if ($links) {
                    foreach ($links as &$link) {
                        if (!empty($link->params)) {
                            $linkParams = json_decode($link->params, true);
                            if (is_array($linkParams)) {
                                foreach ($linkParams as $key => $value) {
                                    $link->$key = $value;
                                }
                            }
                        }
                    }
                }
                $item->event_links = $links;
            }
            

            if ($item->id) {
                // Store current recurrence values
                $item->recurr_bak = new stdClass;
                foreach (get_object_vars($item) as $k => $v) {
                    if (strncmp('recurrence_', $k, 11) === 0) {
                        $item->recurr_bak->$k = $v;
                    }
                }

                if (!empty($item->series_id)) {
                    $item->recurrence_type = 7;
                    $item->custom_series_is_root = $this->isCustomSeriesRoot((int) $item->series_id, (int) $item->id);
                    $item->custom_schedule_json = json_encode($this->getCustomSeriesSchedule((int) $item->series_id, (int) $item->id));
                }

            }

            $item->author_ip = JemHelper::getStoredIP();

            if (empty($item->id)){
                $item->attribs['event_show_author'] = 0;
                $item->country = $jemsettings->defaultCountry;
                if (empty($item->locid) && !empty($jemsettings->defaultVenue)) {
                    $item->locid = (int) $jemsettings->defaultVenue;
                }
                $item->timezone_mode = in_array(($jemsettings->event_timezone_default ?? 'joomla'), array('joomla', 'venue'), true)
                    ? $jemsettings->event_timezone_default
                    : 'joomla';
            }

            try {
                JemEventPricingCapacityService::populateFormItem($item);
            } catch (Throwable $error) {
                $item->capacity_pools = array();
                $item->event_prices = array();
                $item->pricing_requirements = array(
                    'venue_exists' => false,
                    'country_code' => '',
                    'suggested_currency' => '',
                    'venue_capacity' => 0,
                    'capacity_ready' => false,
                    'profile_revision' => 0,
                    'space_count' => 0,
                    'configured_capacity' => 0,
                    'pool_candidates' => array(),
                );
            }
        }

        return $item;
    }

    /**
     * Return the editable occurrence schedule for an explicitly managed series.
     *
     * @param   integer  $seriesId       Series identifier.
     * @param   integer  $excludeEventId Current occurrence represented by the main event fields.
     *
     * @return  array
     */
    public function getCustomSeriesSchedule($seriesId, $excludeEventId = 0)
    {
        $seriesId = (int) $seriesId;
        if ($seriesId <= 0) {
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array(
                $db->quoteName('id', 'event_id'),
                $db->quoteName('dates', 'date'),
                $db->quoteName('times', 'time'),
                $db->quoteName('enddates', 'end_date'),
                $db->quoteName('endtimes', 'end_time'),
            ))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('series_id') . ' = ' . $seriesId)
            ->order($db->quoteName('series_order') . ' ASC, ' . $db->quoteName('dates') . ' ASC, ' . $db->quoteName('times') . ' ASC');
        if ((int) $excludeEventId > 0) {
            $query->where($db->quoteName('id') . ' <> ' . (int) $excludeEventId);
        }
        $db->setQuery($query);

        return array_map(static function ($row) {
            foreach (array('time', 'end_time') as $field) {
                if (!empty($row[$field])) {
                    $row[$field] = substr((string) $row[$field], 0, 5);
                }
            }

            return $row;
        }, $db->loadAssocList() ?: array());
    }

    /**
     * Check whether an event is the authoritative root of a custom series.
     *
     * @param   integer  $seriesId  Series identifier.
     * @param   integer  $eventId   Event identifier.
     *
     * @return  boolean
     */
    protected function isCustomSeriesRoot($seriesId, $eventId)
    {
        if ((int) $seriesId <= 0 || (int) $eventId <= 0) {
            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('root_event_id'))
            ->from($db->quoteName('#__jem_event_series'))
            ->where($db->quoteName('id') . ' = ' . (int) $seriesId);
        $db->setQuery($query);

        return (int) $db->loadResult() === (int) $eventId;
    }

    /**
     * Method to get the data that should be injected in the form.
     */
    protected function loadFormData()
    {
        // Check the session for previously entered form data.
        $data = Factory::getApplication()->getUserState('com_jem.edit.event.data', array());

        if (empty($data)){
            $data = $this->getItem();
        }

        return $data;
    }

    protected function prepareTable($table)
    {
        parent::prepareTable($table);
        // New events and copies already use the target categories in protectBackendEventAclData().
        if ($table->id) {
            $this->prepareBackendEventEdit($table);
        }
    }

    private function prepareBackendEventEdit($table, array $newCategories = []): void
    {
        if (!Factory::getApplication()->isClient('administrator')) {
            return;
        }

        // Resolve each existing occurrence from its own stored categories, independently of the parent.
        $canEditState = $table->id
            ? JemHelperBackend::can('event', 'edit.state', (object) ['id' => (int) $table->id])
            : JemHelperBackend::canEventCategories('edit.state', $newCategories);
        $table->prepareBackendEdit($canEditState, JemHelperBackend::can('event', 'edit.created'));
    }

    /** Custom series keep their scheduled times and bypass Joomla's normal prepareTable() call. */
    private function storeCustomSeriesEvent($table, array $data, array $categories): bool
    {
        if (!$table->bind($data)) {
            return false;
        }

        $this->prepareBackendEventEdit($table, $categories);

        if (!$table->store()) {
            return false;
        }

        JemFinderDeferral::refresh('com_jem.event', [(int) $table->id]);

        return true;
    }

    /**
     * Prepare and sanitise the table data prior to saving.
     *
     * @param  $table Table-object.
     */
    protected function _prepareTable($table)
    {
        $jinput = Factory::getApplication()->input;

        $db = Factory::getContainer()->get('DatabaseDriver');
        $table->title = htmlspecialchars_decode($table->title, ENT_QUOTES);

        // Increment version number.
        $table->version = (int) ($table->version ?? 0) + 1;

        if ($this->preserveOccurrenceTimes) {
            // The bound occurrence already contains its resolved, validated hours.
            return;
        }

        //get time-values from time selectlist and combine them accordingly
        $starthours   = $jinput->get('starthours','','cmd');
        $startminutes = $jinput->get('startminutes','','cmd');
        $endhours     = $jinput->get('endhours','','cmd');
        $endminutes   = $jinput->get('endminutes','','cmd');

        // StartTime
        if ($starthours != '' && $startminutes != '') {
            $table->times = $starthours.':'.$startminutes;
        } else if ($starthours != '' && $startminutes == '') {
            $startminutes = "00";
            $table->times = $starthours.':'.$startminutes;
        } else if ($starthours == '' && $startminutes != '') {
            $starthours = "00";
            $table->times = $starthours.':'.$startminutes;
        } else {
            $table->times = "";
        }

        // EndTime
        if ($endhours != '' && $endminutes != '') {
            $table->endtimes = $endhours.':'.$endminutes;
        } else if ($endhours != '' && $endminutes == '') {
            $endminutes = "00";
            $table->endtimes = $endhours.':'.$endminutes;
        } else if ($endhours == '' && $endminutes != '') {
            $endhours = "00";
            $table->endtimes = $endhours.':'.$endminutes;
        } else {
            $table->endtimes = "";
        }
    }

    /** @var bool Keep resolved occurrence hours during one parent-model save. */
    protected bool $preserveOccurrenceTimes = false;

    /**
     * Save an occurrence without replacing its hours with another form's selectors.
     *
     * @param array $data Validated occurrence data after inheritance and scheduling.
     *
     * @return bool Whether the normal parent-model save succeeded.
     */
    protected function saveOccurrenceWithResolvedTimes(array $data): bool
    {
        $previous = $this->preserveOccurrenceTimes;
        $this->preserveOccurrenceTimes = true;
        try {
            return parent::save($data);
        } finally {
            $this->preserveOccurrenceTimes = $previous;
        }
    }

    /**
     * Repair one oversized image assigned to a stored event.
     *
     * The requested field is mapped to a trusted profile and the path is
     * rebuilt from the stored event record. No client-supplied filename or
     * directory is used.
     *
     * @param   integer  $eventId  Stored event id.
     * @param   string   $field    datimage or fullimage.
     * @param   string   $expected Fingerprint of the image shown in the editor.
     *
     * @return  array|false  Updated dimensions on success, false on failure.
     */
    public function repairStoredImage($eventId, $field, $expected)
    {
        $profiles = array(
            'datimage' => JemImageProfilePolicy::EVENT_INTRO,
            'fullimage' => JemImageProfilePolicy::EVENT_FULL,
        );
        $eventId = (int) $eventId;
        $field = (string) $field;
        $expected = strtolower((string) $expected);

        if ($eventId < 1 || !isset($profiles[$field]) || preg_match('/^[a-f0-9]{64}$/D', $expected) !== 1) {
            $this->setError(Text::_('COM_JEM_EVENT_IMAGE_REPAIR_INVALID'));

            return false;
        }

        $event = $this->getItem($eventId);
        $storedFilename = is_object($event) ? trim((string) ($event->$field ?? '')) : '';
        $normalisedFilename = str_replace('\\', '/', $storedFilename);
        $filename = File::makeSafe(basename($normalisedFilename));

        if (!is_object($event) || (int) ($event->id ?? 0) !== $eventId
            || $storedFilename === '' || $filename === '' || strpos($normalisedFilename, '/') !== false) {
            $this->setError(Text::_('COM_JEM_EVENT_IMAGE_REPAIR_NOT_FOUND'));

            return false;
        }

        $folder = JemEventImagePath::normaliseRelativeFolder($event->image_path ?? '');
        $relativeSource = JemEventImagePath::imagePath($folder, $filename);
        if (!hash_equals(hash('sha256', $field . "\0" . $relativeSource), $expected)) {
            $this->setError(Text::_('COM_JEM_EVENT_IMAGE_REPAIR_CHANGED'));

            return false;
        }

        $source = Path::clean(JPATH_SITE . '/' . $relativeSource);
        $thumbnail = Path::clean(JPATH_SITE . '/' . JemEventImagePath::thumbPath($folder, $filename));
        $base = Path::clean(JPATH_SITE . '/' . JemEventImagePath::BASE);
        $thumbBase = Path::clean(JPATH_SITE . '/' . JemEventImagePath::BASE . '/' . JemEventImagePath::THUMB);

        if (!JemEventImagePath::isInsideBase($source, $base)
            || !JemEventImagePath::isInsideBase($thumbnail, $thumbBase)
            || !File::exists($source)) {
            $this->setError(Text::_('COM_JEM_EVENT_IMAGE_REPAIR_NOT_FOUND'));

            return false;
        }

        $settings = JemHelper::config();
        $maximum = JemImageProfilePolicy::maxDimension($settings);
        $before = JemImage::analyseStoredImage(
            $source,
            $settings,
            $profiles[$field],
            true,
            $maximum,
            JemImageProfilePolicy::UPLOAD_RATIO_ORIGINAL,
            $maximum,
            $maximum
        );

        if (!$before['accepted'] || (int) $before['frames'] !== 1) {
            $this->setError(Text::_('COM_JEM_EVENT_IMAGE_REPAIR_UNSAFE'));

            return false;
        }

        if (!JemImage::resizeStoredImageToMaximum(
            $source,
            $thumbnail,
            $settings,
            $profiles[$field]
        )) {
            $this->setError(Text::_('COM_JEM_EVENT_IMAGE_REPAIR_FAILED'));

            return false;
        }

        $after = @getimagesize($source);
        if (!is_array($after) || (int) ($after[0] ?? 0) < 1 || (int) ($after[1] ?? 0) < 1) {
            $this->setError(Text::_('COM_JEM_EVENT_IMAGE_REPAIR_FAILED'));

            return false;
        }

        return array(
            'field' => $field,
            'width' => (int) $after[0],
            'height' => (int) $after[1],
            'maximum' => $maximum,
        );
    }

    /** Validate all explicit programmes before the first write in a series update. */
    private function validateEventScheduleBatch(array $events): bool
    {
        foreach ($events as $event) {
            try {
                $event = (object) $event;
                if (JemEventSchedule::definition($event) !== null) {
                    JemEventSchedule::intervals($event, JemHelper::getEventTimeZoneName($event));
                }
            } catch (InvalidArgumentException $error) {
                $this->setError(Text::_($error->getMessage()) . ' [ID:' . (int) ($event->id ?? 0) . ']');

                return false;
            }
        }

        return true;
    }

    /**
     * Enforce frontend publication permission for both status and Featured.
     *
     * Existing records use their stored owner and categories. Removing a denied
     * field preserves each occurrence's own value and excludes it from series
     * differences. New events and copies must start unfeatured without permission.
     *
     * @param   array   $data        Event data, updated in place.
     * @param   array   $categories  Validated categories for a new event or copy.
     * @param   string  $task        Controller task (save2copy creates a new record).
     *
     * @return  boolean  False when the existing record cannot be loaded.
     */
    protected function protectFrontendFeaturedData(array &$data, array $categories, $task = '')
    {
        $eventId = $task === 'save2copy' ? 0 : (int) ($data['id'] ?? 0);
        $publication = ['featured', 'published', 'publish_up', 'publish_down'];
        if ($eventId > 0 && !array_intersect_key($data, array_flip($publication))) {
            return true;
        }

        $user = JemFactory::getUser();
        if ($eventId > 0) {
            $stored = $this->getTable();
            if (!$stored->load($eventId)) {
                $this->setError(Text::_('JLIB_APPLICATION_ERROR_RECORD_NOT_FOUND'));

                return false;
            }

            $categories = $this->getEventCategoryIds($eventId);
            if (!$user->can('publish', 'event', $eventId, (int) $stored->created_by, $categories)) {
                foreach ($publication as $field) {
                    unset($data[$field]);
                }
            }
        } else {
            // Match the new-event publication selector: every category must allow it.
            $canPublish = !empty($categories);
            foreach ($categories as $categoryId) {
                if (!$user->can('publish', 'event', 0, (int) $user->id, array((int) $categoryId))) {
                    $canPublish = false;
                    break;
                }
            }
            if (!$canPublish) {
                // New events and copies use server defaults for the publication window.
                unset($data['publish_up'], $data['publish_down']);
                $data['featured'] = 0;
            }
        }

        return true;
    }

    /** @var bool Allow confirmed recurrence replacement through the normal delete hooks. */
    protected $replacingRecurrence = false;

    /**
     * Load the recurrence parent, independently of the programme hierarchy.
     *
     * @param array $event Stored occurrence.
     * @return array Parent and its categories, or an empty array for a root.
     */
    protected function inheritanceParent(array $event): array
    {
        $parentId = (int) ($event['recurrence_first_id'] ?? 0);
        if (!$parentId && !empty($event['series_id'])) {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $parentId = (int) $db->setQuery('SELECT root_event_id FROM #__jem_event_series WHERE id = '
                . (int) $event['series_id'])->loadResult();
        }
        if (!$parentId || $parentId === (int) ($event['id'] ?? 0)) {
            return [];
        }
        $parent = $this->getTable();
        if (!$parent->load($parentId)) {
            throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
        }
        $result = $parent->getProperties();
        $result['cats'] = $this->getEventCategoryIds($parentId);
        return $result;
    }

    /**
     * Resolve inheritance choices before venue, category and schedule validation.
     *
     * @param array $data Submitted editor values.
     * @param array $stored Current persisted event; empty when creating/copying.
     * @return array Validated policy metadata and effective editor values.
     */
    protected function prepareSeriesSubmission(array $data, array $stored): array
    {
        $attribs = new Registry($data['attribs'] ?? []);
        $previous = new Registry($stored['attribs'] ?? []);
        // Omitted policy fields in partial saves keep the existing meeting restrictions.
        foreach (['online_meeting_access', 'online_meeting_registered'] as $key) {
            if (!$attribs->exists($key) && $previous->exists($key)) {
                $attribs->set($key, $previous->get($key));
            }
        }
        // These keys cannot be written directly through attribs or an old override.
        foreach (['series_inheritance', 'series_detached_dates'] as $key) {
            $attribs->remove($key);
            if ($previous->exists($key)) {
                $attribs->set($key, $previous->get($key));
            }
        }
        $data['attribs'] = $attribs->toArray();
        $data['inherit'] = (int) ($stored['inherit'] ?? 0);
        $parent = $this->inheritanceParent($stored);
        if (!$parent) {
            $data['inherit'] = 0;
            unset($data['series_inheritance_present'], $data['series_inherit'], $data['series_inherit_fields']);
            return $data;
        }
        $stored['cats'] = $this->getEventCategoryIds((int) $stored['id']);
        if (isset($data['articletext'])) {
            $parts = preg_split('#<hr\s+id=["\x27]system-readmore["\x27]\s*/?>#i', $data['articletext'], 2);
            $data['introtext'] = $parts[0];
            $data['fulltext'] = $parts[1] ?? '';
        }
        $input = Factory::getApplication()->input;
        foreach (['start' => 'times', 'end' => 'endtimes'] as $prefix => $field) {
            if ($input->getString($prefix . 'hours', '__missing__') !== '__missing__') {
                $data[$field] = JemEventSchedule::editorTime(
                    $input->getString($prefix . 'hours', ''), $input->getString($prefix . 'minutes', '')
                );
            }
        }
        return JemSeriesInheritance::submission($data, $stored, $parent);
    }

    /** Both editors use the same rules as save. Return only the submitting editor's own dates. */
    public function previewVenueOccupancy(array $data): array
    {
        $app = Factory::getApplication();
        $post = $app->input->post;
        $stored = [];
        if (!empty($data['id'])) {
            $table = $this->getTable();
            if (!$table->load((int) $data['id'])) {
                throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
            }
            $stored = $table->getProperties();
        }
        $candidate = array_replace($stored, $data);
        unset($candidate['rooms']);
        $candidate['attribs'] = $stored['attribs'] ?? [];
        $candidate['venue_snapshot'] = $stored['venue_snapshot'] ?? null;
        $candidate['recurrence_first_id'] = $stored['recurrence_first_id'] ?? 0;
        $candidate['series_id'] = $stored['series_id'] ?? 0;
        $candidate['id'] = (int) ($stored['id'] ?? 0);
        if (!$this->normaliseEventDates($candidate)) {
            throw new InvalidArgumentException(Text::_('COM_JEM_OCCUPANCY_UNKNOWN'));
        }
        foreach (['start' => 'times', 'end' => 'endtimes'] as $prefix => $field) {
            $candidate[$field] = JemEventSchedule::editorTime(
                $post->getString($prefix . 'hours', ''), $post->getString($prefix . 'minutes', '')
            );
        }
        JemEventSchedule::mergeSubmission($candidate, $stored ? (object) $stored : null);
        $previous = JemRecurrenceExclusions::fromAttribs($stored['attribs'] ?? '');
        $selected = JemRecurrenceExclusions::normalise($data['recurrence_exclusions'] ?? $previous);
        $db = Factory::getContainer()->get('DatabaseDriver');
        if (array_diff($selected, $previous)) {
            $options = JemRecurrenceExclusions::options($db, $app->getIdentity()->getAuthorisedViewLevels());
            if (array_diff($selected, $previous, array_keys($options))) {
                throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_EXCLUDE_INVALID'));
            }
        }
        $candidate['recurrence_number'] = $post->getInt('recurrence_number', 0);
        $candidate['recurrence_byday'] = $post->getString('recurrence_byday', '');
        $candidate['recurrence_bylastday'] = $post->getString('recurrence_bylastday', '');
        $type = (int) ($candidate['recurrence_type'] ?? 0);
        if ($type === 2 && $post->exists('recurrence_weekly_days')) {
            $candidate['recurrence_byday'] = JemRecurrenceValidator::encodeWeeklyDays($post->getString('recurrence_weekly_days'));
        }
        if ($type >= 1 && $type <= 6) {
            JemRecurrenceCount::prepare($candidate, $stored);
        }
        $schedule = $type === 7 && (empty($stored['series_id']) || $post->getCmd('custom_series_scope') !== 'occurrence')
            ? JemEventSeriesSchedule::parse($post->get('custom_schedule_json', '', 'raw'), false, 249) : [];
        $context = null;
        if ($app->isClient('administrator') && isset($data['venue_allocation_mode'])) {
            $context = ['assignments' => []];
            if ($data['venue_allocation_mode'] !== 'none') {
                $saved = ($data['venue_configuration_key'] ?? '') === 'saved';
                if ($saved && !empty($stored['venue_snapshot'])) {
                    $context = null;
                } else {
                    $ids = json_decode((string) ($data['venue_assignment_ids'] ?? '[]'), true);
                    $snapshot = JemVenueCapacityService::buildEventSnapshot((int) $candidate['locid'], $ids ?: null);
                    foreach ($snapshot['spaces'] as $space) {
                        $context['assignments'][] = ['venue_space_id' => $space['id']];
                    }
                }
            }
        }
        $result = $this->reviewVenueSchedule($candidate, $context, $selected, $schedule, false);
        return ['status' => $result['status'], 'message' => $result['message']];
    }

    private function reviewVenueSchedule(
        array $event,
        ?array $context,
        array $excluded,
        array $custom,
        bool $lock,
        bool $replace = false,
        bool $delete = false
    ): array {
        if (empty($event['locid']) || empty($event['dates'])) {
            return ['status' => 'unknown', 'message' => ''];
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $id = (int) ($event['id'] ?? 0);
        $replaced = [];
        $rows = [$event];
        if ($custom) {
            $members = !empty($event['series_id']) ? $db->setQuery('SELECT id FROM #__jem_events WHERE series_id = '
                . (int) $event['series_id'])->loadColumn() : [];
            foreach ($custom as $row) {
                $copy = $event;
                $copy['id'] = in_array($row['event_id'], $members) ? (int) $row['event_id'] : 0;
                JemEventSeriesSchedule::apply($copy, $row);
                $rows[] = $copy;
            }
        } elseif (!empty($event['recurrence_type']) && empty($event['recurrence_first_id'])) {
            $rows = JemRecurrenceCount::sessions($event, JemRecurrenceExclusions::loadRows($db, $excluded));
            if ($id) {
                $children = $db->setQuery('SELECT id, dates, enddates, times, endtimes, inherit, attribs, '
                    . 'published, event_status, registra, reservedplaces FROM #__jem_events'
                    . ' WHERE recurrence_first_id = ' . $id)->loadAssocList();
                if ($replace) {
                    $replaced = $delete ? array_column($children, 'id') : [];
                } else {
                    // Stored sessions can be customised or precede the count cursor. Do not invent
                    // a replacement for removed dates, or let a projected date hide a real booking.
                    $last = $children ? max(array_column($children, 'dates')) : '';
                    foreach ($rows as $index => $session) {
                        if ($index && $session['dates'] <= $last) {
                            unset($rows[$index]);
                        }
                    }
                    foreach ($children as $child) {
                        $policy = JemSeriesInheritance::policy($child);
                        if (!$policy['inherit'] || in_array('venue', $policy['overrides'], true)) {
                            continue;
                        }
                        $child['registra'] = $event['registra'] ?? $child['registra'];
                        $rows[] = $child + $event;
                    }
                }
            }
        }

        return JemVenueOccupancy::review($rows, $context, $lock, $replaced);
    }

    /** Read-only estimate for both event editors, using the same exclusions as an actual save. */
    public function previewOccurrenceEnd(array $data): array
    {
        $type = (int) ($data['recurrence_type'] ?? 0);
        if ($type < 1 || $type > 6 || !$this->normaliseEventDates($data)) {
            throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_COUNT_RULE'));
        }
        if ($error = JemRecurrenceValidator::limitDateError($data)) {
            throw new InvalidArgumentException(Text::_($error));
        }

        $stored = [];
        if (!empty($data['id'])) {
            $table = $this->getTable();
            if (!$table->load((int) $data['id'])) {
                throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
            }
            $stored = $table->getProperties();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $app = Factory::getApplication();
        $post = $app->input->post;
        $previous = JemRecurrenceExclusions::fromAttribs($stored['attribs'] ?? '');
        $selected = JemRecurrenceExclusions::normalise($data['recurrence_exclusions'] ?? $previous);
        if (array_diff($selected, $previous)) {
            $options = JemRecurrenceExclusions::options($db, $app->getIdentity()->getAuthorisedViewLevels());
            if (array_diff($selected, $previous, array_keys($options))) {
                throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_EXCLUDE_INVALID'));
            }
        }

        $data['recurrence_number'] = $post->getInt('recurrence_number', 0);
        $data['recurrence_byday'] = $post->getString('recurrence_byday', '');
        $data['recurrence_bylastday'] = $post->getString('recurrence_bylastday', '');
        if ($type === 2 && $post->exists('recurrence_weekly_days')) {
            $data['recurrence_byday'] = JemRecurrenceValidator::encodeWeeklyDays($post->getString('recurrence_weekly_days'));
            if (!$data['recurrence_byday']) {
                throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_WEEKLY_INVALID'));
            }
        }
        $data['published'] = (int) ($data['published'] ?? $stored['published'] ?? 1);
        $data['attribs'] = ['recurrence_exclusions' => $selected];
        JemRecurrenceCount::prepare($data, $stored);
        // An unchanged schedule resumes from the actual last saved session. A new rule starts over.
        $before = JemRecurrenceChange::rule($stored);
        $after = JemRecurrenceChange::rule(array_replace($stored, $data));
        $continuing = $stored && empty($stored['recurrence_first_id']) && ($before === $after
            || (isset($before['occurrences'], $after['occurrences']) && $before['occurrences'] < $after['occurrences']
                && array_replace($before, ['occurrences' => $after['occurrences']]) === $after));
        if (!$continuing) {
            unset($data['attribs']['recurrence_cursor']);
        }
        require_once JPATH_SITE . '/components/com_jem/classes/recurrencepreview.class.php';

        return JemRecurrencePreview::build(
            $db,
            $data,
            JemRecurrenceExclusions::loadRows($db, $selected),
            $app->getIdentity()->getAuthorisedViewLevels(),
            $continuing
        );
    }

    /**
     * Prepare the effective rule from either editor without writing any data.
     *
     * @param array $data Submitted form fields.
     * @return array Candidate merged with the stored event.
     * @throws RuntimeException On invalid dates or a missing event.
     */
    protected function recurrenceChangeCandidate(array $data): array
    {
        $stored = $this->getTable();
        if (!$stored->load((int) ($data['id'] ?? 0))) {
            throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
        }
        $candidate = array_replace($stored->getProperties(), $data);
        JemRecurrenceCount::restoreOmittedMode($candidate, $stored->getProperties());
        if (!$this->normaliseEventDates($candidate)) {
            throw new RuntimeException($this->getError());
        }
        $cutoffError = JemRecurrenceValidator::limitDateError($candidate);
        if ($cutoffError !== null) {
            throw new RuntimeException(Text::_($cutoffError));
        }
        $input = Factory::getApplication()->input->post;
        $candidate['recurrence_number'] = $input->getInt('recurrence_number', (int) $stored->recurrence_number);
        $candidate['recurrence_byday'] = $input->getString('recurrence_byday', (string) $stored->recurrence_byday);
        if ((int) $candidate['recurrence_type'] === 2 && $input->exists('recurrence_weekly_days')) {
            $candidate['recurrence_byday'] = JemRecurrenceValidator::encodeWeeklyDays($input->getString('recurrence_weekly_days'));
            if (!$candidate['recurrence_byday']) {
                throw new InvalidArgumentException(Text::_('COM_JEM_RECURRENCE_WEEKLY_INVALID'));
            }
        }
        $candidate['recurrence_bylastday'] = $input->getString('recurrence_bylastday', (string) $stored->recurrence_bylastday);
        foreach (['start' => 'times', 'end' => 'endtimes'] as $prefix => $field) {
            $hour = $input->getString($prefix . 'hours', '__missing__');
            if ($hour !== '__missing__') {
                $candidate[$field] = $hour === '' ? null
                    : sprintf('%02d:%02d:00', (int) $hour, $input->getInt($prefix . 'minutes', 0));
            }
        }
        $attribs = new Registry($stored->attribs ?? '');
        if (class_exists('JemRecurrenceExclusions') && array_key_exists('recurrence_exclusions', $data)) {
            $attribs->set('recurrence_exclusions', JemRecurrenceExclusions::normalise($data['recurrence_exclusions']));
        } elseif (isset($data['attribs'])) {
            $submitted = new Registry($data['attribs']);
            if ($submitted->exists('recurrence_exclusions')) {
                $attribs->set('recurrence_exclusions', $submitted->get('recurrence_exclusions'));
            }
        }
        $candidate['attribs'] = $attribs->toArray();
        $candidate = $this->prepareSeriesSubmission($candidate, $stored->getProperties());
        JemRecurrenceCount::prepare($candidate, $stored->getProperties());
        return $candidate;
    }

    /**
     * Recheck the stored source at save time, including copies opened in the frontend.
     * The destination categories and the current field rules are applied afterwards.
     *
     * @return string[]|null Names of restored fields, or null if the source cannot be copied.
     */
    protected function restoreEventCopyFields(array &$data, int $sourceId, bool $backend): ?array
    {
        $table = $this->getTable();
        if (!$table->load($sourceId)) {
            return null;
        }

        $source = (object) $table->getProperties();
        $source->cats = $this->getEventCategoryIds($sourceId);
        $allowed = $backend
            ? JemHelperBackend::can('event', 'edit', $source)
            : JemFrontendAccess::canEdit(JemFactory::getUser(), 'event', $source);

        return $allowed ? JemCustomFields::copyHiddenEventValues($data, $source, $backend) : null;
    }

    /**
     * Authorise changes to each stored child, never from submitted ownership.
     *
     * @param string $operation edit or delete.
     * @param array $record Stored child event.
     * @return bool Whether this user may perform the operation.
     */
    protected function canReplaceRecurrenceChild(string $operation, array $record): bool
    {
        if (Factory::getApplication()->isClient('administrator') || $operation === 'delete') {
            return JemHelperBackend::can('event', $operation, (object) $record);
        }

        return JemFrontendAccess::canEdit(JemFactory::getUser(), 'event', (object) $record);
    }

    /**
     * Preview a recurrence replacement for the editor, or recheck it under locks.
     *
     * @param array $data Submitted event values.
     * @param bool $lock Whether the caller owns a transaction and requires row locks.
     * @return array Current confirmation and affected-event counts.
     */
    public function previewRecurrenceChange(array $data, bool $lock = false): array
    {
        require_once JPATH_SITE . '/components/com_jem/classes/recurrencechange.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/seriesinheritance.class.php';
        if (empty($data['id'])) {
            return ['required' => false];
        }
        $snapshot = JemRecurrenceChange::snapshot(Factory::getContainer()->get('DatabaseDriver'), (int) $data['id'], $lock);
        $candidate = $this->recurrenceChangeCandidate($data);

        return JemRecurrenceChange::plan(
            $snapshot,
            $candidate,
            fn (string $operation, array $record): bool => $this->canReplaceRecurrenceChild($operation, $record),
            JemHelper::getJoomlaDate()
        );
    }

    /**
     * Apply a freshly confirmed decision using the existing model deletion hooks.
     *
     * @param array $data Original form values used for the preview.
     * @return void
     * @throws RuntimeException For a stale choice, active registrations or failed deletion.
     */
    protected function applyRecurrenceChange(array $data): void
    {
        $plan = $this->previewRecurrenceChange($data, true);
        $input = Factory::getApplication()->input->post;
        $choice = $input->getCmd('jem_recurrence_choice', '');
        JemRecurrenceChange::assertDecision($plan, $choice, $input->getString('jem_recurrence_fingerprint', ''));
        if (!$plan['required'] || $choice !== 'delete') {
            return;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->setQuery('SELECT id FROM #__jem_events WHERE recurrence_first_id = ' . (int) $data['id'] . ' ORDER BY id');
        $ids = array_map('intval', $db->loadColumn());
        $this->replacingRecurrence = true;
        try {
            if (!$this->delete($ids)) {
                throw new RuntimeException($this->getError() ?: Text::_('COM_JEM_RECURRENCE_CHANGE_FAILED'));
            }
        } finally {
            $this->replacingRecurrence = false;
        }
    }


    /**
     * Apply one reviewed ICS change to its existing event, retaining local settings and bookings.
     *
     * @param array $record Normalised row from the private, user-bound import preview.
     * @return int Updated event ID.
     * @throws RuntimeException Conflict, changed permissions or failed validation/persistence.
     */
    public function saveReviewedIcsChange(array $record): int
    {
        require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importicsreview.php';
        $expected = (array) ($record['_jem_ics_review'] ?? []);
        $id = (int) ($expected['id'] ?? 0);
        if ($id < 1 || empty($expected['eligible'])) {
            throw new RuntimeException(Text::_('COM_JEM_IMPORT_ICS_REVIEW_NOT_ALLOWED'));
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->transactionStart();
        try {
            $db->setQuery('SELECT * FROM ' . $db->quoteName('#__jem_events') . ' WHERE id = ' . $id . ' FOR UPDATE');
            $stored = $db->loadAssoc();
            if (!$stored || !hash_equals((string) ($expected['fingerprint'] ?? ''), JemImportIcsReview::fingerprint($stored))) {
                throw new RuntimeException(Text::_('COM_JEM_IMPORT_ICS_REVIEW_CHANGED_SINCE_PREVIEW'));
            }
            if (!JemImportIcsReview::targets($record, JemImportIcsReview::index([$stored]))) {
                throw new RuntimeException(Text::_('COM_JEM_IMPORT_ICS_REVIEW_NOT_ALLOWED'));
            }
            $review = JemImportIcsReview::review($record, $stored);
            $userId = (int) Factory::getApplication()->getIdentity()->id;
            if (!$review['eligible'] || !JemHelperBackend::can('event', 'edit', (object) $stored)
                || (isset($review['changes']['event_status']) && !JemHelperBackend::can('event', 'edit.state', (object) $stored))
                || (!empty($stored['checked_out']) && (int) $stored['checked_out'] !== $userId)) {
                throw new RuntimeException(Text::_('COM_JEM_IMPORT_ICS_REVIEW_NOT_ALLOWED'));
            }
            $changes = [];
            foreach ($review['changes'] as $field => $values) {
                $changes[$field] = in_array($field, ['dates', 'enddates', 'times', 'endtimes'], true) && $values[1] === '' ? null : $values[1];
            }
            $data = array_replace($stored, $changes);
            if (array_intersect(['dates', 'enddates', 'times', 'endtimes'], array_keys($changes))
                && !$this->validateSpecialDayEventDates($data)) {
                throw new RuntimeException((string) $this->getError());
            }
            $metadata = JemImportIcsReview::metadata($stored['metadata']);
            $incomingMetadata = JemImportIcsReview::metadata($record[7]);
            // Cancellation messages need not repeat the dates or the original recurrence definition.
            $tracking = $metadata['jem_ics_import'];
            $tracking['sequence'] = $incomingMetadata['jem_ics_import']['sequence'];
            $tracking['stamp'] = $incomingMetadata['jem_ics_import']['stamp'];
            if (empty($record['_jem_ics_cancelled'])) {
                $metadata['jem_ics_time'] = $incomingMetadata['jem_ics_time'] ?? null;
            }
            $tracking['baseline'] = JemImportIcsReview::baseline($data);
            $metadata['jem_ics_import'] = $tracking;
            $data['metadata'] = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $table = $this->getTable();
            if (!$table->bind($data) || !$table->check()) {
                throw new RuntimeException((string) $table->getError());
            }
            // The normal table validates dates, hierarchy and UTC bounds. Only managed fields are written:
            // table::store/editor input also handle uploads, invitations and other unrelated local settings.
            $write = (object) ['id' => $id, 'metadata' => $data['metadata'], 'start_utc' => $table->start_utc,
                'end_utc' => $table->end_utc, 'modified' => Factory::getDate()->toSql(), 'modified_by' => $userId,
                'version' => (int) $stored['version'] + 1];
            foreach (array_keys($changes) as $field) {
                $write->$field = $table->$field;
            }
            $db->updateObject('#__jem_events', $write, 'id', true);
            $db->transactionCommit();
        } catch (Throwable $error) {
            $db->transactionRollback();
            throw $error;
        }
        // Rebuild pending snapshots only after the reviewed event has been committed.
        if (array_intersect(['dates', 'times', 'event_status'], array_keys($changes))) {
            try {
                (new JemReminderService($db))->syncEvent($id, true);
            } catch (Throwable $error) {
                try {
                    Log::add('ICS event ' . $id . ' saved, reminder refresh failed: ' . $error->getMessage(),
                        Log::WARNING, 'com_jem.import');
                } catch (Throwable $ignored) {
                    // Logging must not interrupt the remaining post-save work.
                }
            }
        }
        // Finder can implicitly commit SQL: notify it only after the event transaction has completed.
        try {
            PluginHelper::importPlugin('finder');
            JemFactory::getDispatcher()->triggerEvent('onFinderAfterSave', ['com_jem.event', $table, false]);
            $this->cleanCache();
        } catch (Throwable $error) {
            try {
                Log::add('ICS event ' . $id . ' saved; cache/index refresh failed: ' . $error->getMessage(),
                    Log::WARNING, 'com_jem.import');
            } catch (Throwable $ignored) {
                // A failed diagnostic must not report an already committed change as rolled back.
            }
        }
        return $id;
    }

    /**
     * Method to save the form data.
     *
     * @param  $data array
     */
    public function save($data)
    {
        $this->setState('event.series_changes', null);
        $recurrenceSubmission = $data;
        $recurrencePlan = ['required' => false];
        require_once JPATH_SITE . '/components/com_jem/classes/imagemetadata.class.php';
        JemImageMetadata::prepareSubmission($data, 'event', (int) $this->getState('image_metadata.copy_source', 0));
        // Variables
        $app         = Factory::getApplication();
        $jinput      = $app->input;
        $jemsettings = JemHelper::config();
        $table       = $this->getTable();

        // Check if we're in the front or back
        $backend = (bool)$app->isClient('administrator');
        $new     = (bool)empty($data['id']);
        $task    = $jinput->get('task', '', 'cmd');

        // Frontend forms must never control record provenance. Existing rows
        // retain their stored creator/date; new rows receive both in Table::store().
        if (!$backend) {
            unset($data['created'], $data['created_by']);
        }

        $reminderSelectionSubmitted = array_key_exists('reminder_ids', $data)
            || array_key_exists('event_reminders_enabled', $data);
        $eventRemindersEnabled = !empty($data['event_reminders_enabled']);
        $reminderIds = JemReminderService::normaliseDefinitionIds($data['reminder_ids'] ?? array());
        if (!$eventRemindersEnabled) {
            $reminderIds = array();
        }
        $applyRemindersToSeries = !empty($data['apply_reminders_to_series']);
        if ($reminderSelectionSubmitted
            && !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_NOTIFICATION_AUTOMATION)) {
            $this->setError(Text::_('COM_JEM_EVENT_FEATURE_NOTIFICATION_DISABLED'));

            return false;
        }
        unset($data['event_reminders_enabled'], $data['reminder_ids'], $data['apply_reminders_to_series']);
        if ($reminderSelectionSubmitted && $eventRemindersEnabled && !$reminderIds) {
            $this->setError(Text::_('COM_JEM_EVENT_REMINDERS_REQUIRE_INTERVAL'));

            return false;
        }
        $previousArticleContentEvent = !$new ? $this->getAssociatedArticleSyncEventData((int) $data['id']) : array();
        $previousImageEvent = !$new ? $this->getEventImageStorageData((int) $data['id']) : array();
        $customSeriesRequested = (int) ($data['recurrence_type'] ?? 0) === 7 && $task !== 'save2copy';
        $customSeriesScope = $jinput->post->getCmd('custom_series_scope', 'occurrence');
        if (!in_array($customSeriesScope, array('occurrence', 'schedule', 'all'), true)) {
            $customSeriesScope = 'occurrence';
        }
        $customSchedule = array();
        $existingSeriesId = 0;
        $customSeriesIsRoot = false;
        $existingEvent = null;

        if (!$new) {
            $existingEvent = $this->getTable();
            if ($existingEvent->load((int) $data['id'])) {
                $existingSeriesId = (int) ($existingEvent->series_id ?? 0);
                if ($existingSeriesId > 0) {
                    $customSeriesIsRoot = $this->isCustomSeriesRoot($existingSeriesId, (int) $data['id']);
                    $customSeriesScope = $customSeriesIsRoot ? 'all' : 'occurrence';
                }
            } else {
                $existingEvent = null;
            }
        }
        require_once JPATH_SITE . '/components/com_jem/classes/eventschedule.class.php';
        $seriesSourceBefore = $existingEvent ? $existingEvent->getProperties() : [];
        $usesOccurrenceTimes = $task !== 'save2copy'
            && (!empty($seriesSourceBefore['recurrence_first_id'])
                || (!empty($seriesSourceBefore['series_id']) && !$customSeriesIsRoot));
        if ($seriesSourceBefore) {
            $seriesSourceBefore['cats'] = $this->getEventCategoryIds((int) $data['id']);
        }
        try {
            $data = $this->prepareSeriesSubmission($data, $task === 'save2copy' ? [] : $seriesSourceBefore);
            if ($existingSeriesId > 0 && !$customSeriesIsRoot && !$customSeriesRequested && $task !== 'save2copy') {
                // The preview will require an explicit decision before this membership is removed.
                $data['series_id'] = null;
                $data['series_order'] = 0;
                $existingSeriesId = 0;
            }
        } catch (Throwable $error) {
            $this->setError($error->getMessage());
            return false;
        }
        $customSeriesCreate = $customSeriesRequested && ($new || $existingSeriesId === 0);

        if ($customSeriesRequested) {
            $customSchedule = $this->parseCustomSeriesSchedule(
                $jinput->post->get('custom_schedule_json', '', 'raw'),
                $customSeriesCreate || $customSeriesScope !== 'occurrence'
            );
            if ($customSchedule === false) {
                return false;
            }

            // Value 7 is only a form mode. Custom series never enter the
            // arithmetic recurrence generator stored in recurrence_type 1-6.
            $data['recurrence_type'] = 0;
            $data['recurrence_number'] = 0;
            $data['recurrence_counter'] = 0;
            $data['recurrence_first_id'] = 0;
            $data['recurrence_limit'] = 0;
            $data['recurrence_limit_date'] = null;
            $data['recurrence_byday'] = '';
            $data['recurrence_bylastday'] = '';
            $data['series_id'] = $existingSeriesId ?: null;

        } elseif ($task === 'save2copy') {
            $data['series_id'] = null;
            $data['series_order'] = 0;
            if ((int) ($data['recurrence_type'] ?? 0) === 7) {
                $data['recurrence_type'] = 0;
                $data['recurrence_number'] = 0;
                $data['recurrence_first_id'] = 0;
            }
        }

        if (!JemHelper::isContactComponentEnabled()) {
            if ($new) {
                $data['contactid'] = '';
            } else {
                unset($data['contactid']);
            }
        } elseif (empty($data['contactid'])) {
            $data['contactid'] = '';
        }

        // Variables
        $cats                 = $this->normaliseEventCategoryIds($data['cats'] ?? array());
        if (empty($cats) || !$this->validateEventCategoryIds($cats, $backend, $new, (int) ($data['id'] ?? 0))) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_STORE_CATEGORIES'));

            return false;
        }
        $data['cats']         = $cats;
        if (!$backend && !$this->protectFrontendFeaturedData($data, $cats, $task)) {
            return false;
        }
        if ($backend && !$this->protectBackendEventAclData($data, $cats, $new, $task)) {
            return false;
        }
        $requestedVenueId = (int) ($data['locid'] ?? $existingEvent->locid ?? 0);
        if (!JemVenueAccess::canAssignToEvent(
            JemFactory::getUser(), $requestedVenueId, $existingEvent, $new || $task === 'save2copy'
        )) {
            $error = $requestedVenueId > 0 && !$this->venueExists($requestedVenueId)
                ? 'COM_JEM_EVENT_ERROR_VENUE_MISSING' : 'COM_JEM_EVENT_ERROR_VENUE_NOT_ALLOWED';
            $this->setError(Text::_($error));

            return false;
        }

        $copiedFields = [];
        if ($new) {
            // Joomla resets the row ID for Save as Copy. The frontend copy form creates a new row.
            $sourceId = $task === 'save2copy'
                ? $jinput->getInt($backend ? 'id' : 'a_id', 0)
                : ($backend ? 0 : $jinput->post->getInt('from_id', 0));
            if ($sourceId > 0) {
                $copiedFields = $this->restoreEventCopyFields($data, $sourceId, $backend);
                if ($copiedFields === null) {
                    $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));

                    return false;
                }
            }
        }

        JemCategoryCustomFields::filterEventData($data, $cats);
        $invitedusers         = $data['invited'] ?? '';
        $recurrencenumber     = $jinput->get('recurrence_number', '', 'int');
        $recurrencebyday      = $jinput->get('recurrence_byday', '', 'string');
        // Only the new weekly control opts in. Legacy templates/rules retain their semantics.
        if ((int) ($data['recurrence_type'] ?? 0) === 2 && $jinput->exists('recurrence_weekly_days')) {
            $recurrencebyday = JemRecurrenceValidator::encodeWeeklyDays(
                $jinput->get('recurrence_weekly_days', '', 'string')
            );
            if ($recurrencebyday === false) {
                $this->setError(Text::_('COM_JEM_RECURRENCE_WEEKLY_INVALID'));

                return false;
            }
            // Include day changes in the existing recurrence-change detection.
            $data['recurrence_byday'] = $recurrencebyday;
        }
        if ((int) ($data['recurrence_type'] ?? 0) === 2
            && JemRecurrenceValidator::weeklyDays($recurrencebyday) !== null
            && (JemRecurrenceValidator::weeklyDays($recurrencebyday) === false || $recurrencenumber < 1 || $recurrencenumber > 52)
        ) {
            $this->setError(Text::_('COM_JEM_RECURRENCE_WEEKLY_INVALID'));

            return false;
        }
        $recurrencebylastday  = $jinput->get('recurrence_bylastday', '', 'string');
        if ((int) ($data['recurrence_type'] ?? 0) === 4) {
            $normalisedRecurrenceDays = JemRecurrenceValidator::normaliseWeekdays($recurrencebyday);
            if ($normalisedRecurrenceDays === false || $recurrencenumber < 1 || $recurrencenumber > 7) {
                $this->setError(Text::_('COM_JEM_WRONG_EVENTRECURRENCE_WEEKDAY'));

                return false;
            }
            $recurrencebyday = implode(',', $normalisedRecurrenceDays);
        }
        $metakeywords         = $jinput->get('meta_keywords', '', '');
        $metadescription      = $jinput->get('meta_description', '', '');
        // The frontend edits only part of the stored event settings.
        if (!$backend && $task !== 'save2copy' && !empty($existingEvent->id)) {
            $storedAttribs = new Registry($existingEvent->attribs ?? '');
            $data['metadata'] ??= $existingEvent->metadata ?? '';
            $data['attribs'] = array_replace(
                $storedAttribs->toArray(),
                (new Registry($data['attribs'] ?? []))->toArray()
            );
            $data['registration_intro'] ??= $storedAttribs->get('registration_intro', '');
            $data['registration_footer'] ??= $storedAttribs->get('registration_footer', '');
        }
        $data['metadata'] = $data['metadata'] ?? '';
        if (!$new && $task !== 'save2copy' && !empty($existingEvent->metadata)) {
            // Form metadata omits the calendar identity and last reviewed import baseline.
            $tracking = array_intersect_key(
                (new Registry($existingEvent->metadata))->toArray(),
                array_flip(['jem_ics_uid_hash', 'jem_ics_time', 'jem_ics_import'])
            );
            if ($tracking) {
                $data['metadata'] = $tracking + (new Registry($data['metadata']))->toArray();
            }
        }
        $data['attribs']      = $data['attribs'] ?? '';
        $data['ordering']     = $data['ordering'] ?? '';
        $registrationIntro    = $data['registration_intro'] ?? '';
        $registrationFooter   = $data['registration_footer'] ?? '';

        $eventFile = $jinput->files->get('userfile', array(), 'array');
        $eventFullFile = $jinput->files->get('fulluserfile', array(), 'array');
        $formFiles = $jinput->files->get('jform', array(), 'array');

        if (empty($eventFile) && !empty($formFiles['userfile'])) {
            $eventFile = $formFiles['userfile'];
        }
        if (empty($eventFullFile) && !empty($formFiles['fulluserfile'])) {
            $eventFullFile = $formFiles['fulluserfile'];
        }

        $hasEventImageUpload = !empty($eventFile['name']) || !empty($eventFullFile['name']);

        if (!is_array($data['attribs'])) {
            $registrationAttribs = new Registry((string) $data['attribs']);
            $data['attribs'] = $registrationAttribs->toArray();
        }

        require_once JPATH_SITE . '/components/com_jem/classes/waitinglistpromotion.class.php';
        try {
            if (!$backend) {
                require_once JPATH_SITE . '/components/com_jem/classes/guestbookingsettings.class.php';
                $canConfigure = !empty($jemsettings->showfroregistra)
                    && JemGuestBookingSettings::canConfigure(JemFactory::getUser(), $existingEvent);
                $data['attribs'] = JemGuestBookingSettings::frontendAttributes($data['attribs'], $existingEvent, $canConfigure);
            }
            JemWaitingListPromotion::mergeEventMode($data, $existingEvent ?: null);
        } catch (InvalidArgumentException $error) {
            $this->setError(Text::_($error->getMessage()));
            return false;
        }

        $data['attribs']['registration_intro'] = $registrationIntro;
        $data['attribs']['registration_footer'] = $registrationFooter;
        unset($data['registration_intro'], $data['registration_footer']);

        require_once JPATH_SITE . '/components/com_jem/classes/eventschedule.class.php';
        JemRecurrenceCount::restoreOmittedMode($data, $seriesSourceBefore);
        if (!$this->normaliseEventDates($data)) {
            return false;
        }
        $cutoffError = JemRecurrenceValidator::limitDateError(array_replace(
            isset($existingEvent) ? $existingEvent->getProperties() : [],
            $data
        ));
        if ($cutoffError !== null) {
            $this->setError(Text::_($cutoffError));

            return false;
        }
        $scheduleTimes = null;
        try {
            // Validate the submitted selectors, not stale hidden/general time values.
            if (!empty($data['event_schedule']) || ($existingEvent && JemEventSchedule::definition($existingEvent) !== null)) {
                $data['times'] = JemEventSchedule::editorTime($jinput->getString('starthours', ''), $jinput->getString('startminutes', ''));
                $data['endtimes'] = JemEventSchedule::editorTime($jinput->getString('endhours', ''), $jinput->getString('endminutes', ''));
            }
            JemEventSchedule::mergeSubmission($data, $existingEvent);
            if (JemEventSchedule::definition((object) $data) !== null) {
                $scheduledEvent = (object) $data;
                JemEventSchedule::synchroniseEnvelope($scheduledEvent);
                JemEventSchedule::intervals($scheduledEvent, JemHelper::getEventTimeZoneName($scheduledEvent));
                $scheduleTimes = ['times' => $scheduledEvent->times, 'endtimes' => $scheduledEvent->endtimes];
                $data = array_replace($data, $scheduleTimes);
            }
        } catch (InvalidArgumentException $error) {
            $this->setError(Text::_($error->getMessage()));
            return false;
        }

        // Apply after the schedule has merged stored attributes so the last exception can be cleared.
        JemSeriesAttachments::apply(
            $data['attribs'],
            $task === 'save2copy' ? null : ($existingEvent ?? null),
            ($backend || (int) ($jemsettings->attachmentenabled ?? 0) > 0)
                ? $jinput->post->get('jem_series_attachment', [], 'array') : []
        );

        // Keep this policy in existing event parameters: no schema migration is needed.
        $exclusionsSubmitted = array_key_exists('recurrence_exclusions', $data);
        try {
            $previousEvent = $this->getTable();
            if (!$new && !$previousEvent->load((int) $data['id'])) {
                throw new RuntimeException('Cannot load recurrence policy');
            }
            $previousExclusions = JemRecurrenceExclusions::fromAttribs($previousEvent->attribs ?? '');
            $exclusions = $exclusionsSubmitted
                ? JemRecurrenceExclusions::normalise($data['recurrence_exclusions']) : $previousExclusions;
            if (!$new && !empty($previousEvent->recurrence_first_id) && $exclusions !== $previousExclusions) {
                $this->setError(Text::_('COM_JEM_RECURRENCE_EXCLUDE_EDIT_ROOT'));
                return false;
            }
            if ($exclusionsSubmitted && array_diff($exclusions, $previousExclusions)) {
                $availableExclusions = JemRecurrenceExclusions::options(
                    Factory::getContainer()->get('DatabaseDriver'), $app->getIdentity()->getAuthorisedViewLevels()
                );
                if (array_diff($exclusions, $previousExclusions, array_keys($availableExclusions))) {
                    throw new InvalidArgumentException('Unavailable recurrence exclusion');
                }
            }
            $data['attribs']['recurrence_exclusions'] = $exclusions;
            unset($data['recurrence_exclusions']);
            if ($exclusions && !empty($data['dates']) && empty($previousEvent->recurrence_first_id)
                && in_array((int) ($data['recurrence_type'] ?? 0), [1, 2, 3, 4, 5, 6], true)
                && JemRecurrenceExclusions::matches(
                    JemRecurrenceExclusions::loadRows(Factory::getContainer()->get('DatabaseDriver'), $exclusions),
                    $data['dates'], $data['enddates'] ?? null
                )) {
                $app->enqueueMessage(Text::_('COM_JEM_RECURRENCE_EXCLUDE_ROOT_NOTICE'), 'warning');
            }
        } catch (Throwable $exception) {
            $this->setError(Text::_('COM_JEM_RECURRENCE_EXCLUDE_INVALID'));
            return false;
        }

        JemRecurrenceCount::prepare($data, $task === 'save2copy' ? [] : $seriesSourceBefore);

        if (array_key_exists('type_id', $data) && $data['type_id'] === '') {
            $data['type_id'] = null;
        }
        if (array_key_exists('article_id', $data)) {
            $data['article_id'] = (int) $data['article_id'];
        }
        $customFieldErrors = array();
        if (!JemCustomFields::validateAndSanitizeData('event', $data, $customFieldErrors)) {
            $this->setError(implode('<br>', $customFieldErrors));
            return false;
        }
        if (!$this->validateOnlineMeetingData($data)) {
            return false;
        }

        if (isset($data['event_links']) && !$this->validateLinkData($data['event_links'])) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_VALIDATE_LINKS'));

            return false;
        }
        $createArticleMode = isset($data['create_article']) ? (int) $data['create_article'] : 0;
        $articleTargetCategoryId = isset($data['article_target_category_id']) ? (int) $data['article_target_category_id'] : 0;
        unset($data['create_article']);
        unset($data['article_target_category_id']);
        $articleUsage = 'information';

        if (is_array($data['attribs'] ?? null)) {
            $articleUsage = (string) ($data['attribs']['article_usage'] ?? $articleUsage);
        } elseif (is_string($data['attribs'] ?? null) && trim($data['attribs']) !== '') {
            $articleAttribs = new Registry($data['attribs']);
            $articleUsage = (string) $articleAttribs->get('article_usage', $articleUsage);
        }

        $associatedArticlesEnabled = (int) JemHelper::globalattribs()->get('event_use_associated_article', 1) === 1;

        if ($associatedArticlesEnabled && $articleUsage === 'content' && empty($data['article_id']) && $createArticleMode === 0) {
            foreach ($this->getAssociatedArticleCategoryOptions($cats) as $articleCategoryOption) {
                if ((int) $articleCategoryOption->article_create_mode === 1) {
                    $createArticleMode = 2;
                    break;
                }
            }
        }

        if (!$associatedArticlesEnabled || $articleUsage === 'none') {
            $data['article_id'] = 0;
            $createArticleMode  = 0;
        } elseif ($articleUsage === 'content' && empty($data['article_id']) && $createArticleMode === 0) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_CONTENT_REQUIRES_ARTICLE'));

            return false;
        } elseif ($articleUsage === 'content' && empty($data['article_id']) && !$this->resolveAssociatedArticleCategory($cats, $createArticleMode, $new, $articleTargetCategoryId)) {
            return false;
        } elseif (!empty($data['article_id']) && !$this->validateAssociatedArticleSelection((int) $data['article_id'], $cats)) {
            return false;
        }

        $this->normaliseAssociatedArticleSyncMode($data, $task === 'save2copy' ? array() : $previousArticleContentEvent);
        $oldArticleAttribs = new Registry($existingEvent->attribs ?? array());
        $newArticleAttribs = new Registry($data['attribs']);
        $articlePolicyChanged = (int) ($data['article_id'] ?? 0) !== (int) ($existingEvent->article_id ?? 0)
            || $oldArticleAttribs->get('article_usage', 'information') !== $newArticleAttribs->get('article_usage', 'information')
            || $oldArticleAttribs->get('article_sync_mode', 'none') !== $newArticleAttribs->get('article_sync_mode', 'none');

        if (!$this->normaliseEventDates($data)) {
            return false;
        }

        if (!$this->validateSpecialDayEventDates($data)) {
            return false;
        }
        if ($customSeriesCreate && (int) ($data['published'] ?? 1) === 1 && JemSpecialDayPublication::enabled()) {
            $dates = array_map(static fn (array $row) => [
                'dates' => $row['date'],
                'enddates' => $row['end_date'],
            ], $customSchedule);
            $error = (new JemSpecialDayPublication())->customSeriesError($dates);
            if ($error !== '') {
                $this->setError($error);

                return false;
            }
        }

        if (JemEventImagePath::isSubfoldersEnabled()) {
            $data['image_path'] = $hasEventImageUpload
                ? JemEventImagePath::configuredFolderFromEvent($data)
                : JemEventImagePath::normaliseRelativeFolder(
                    $previousImageEvent['image_path'] ?? ($data['image_path'] ?? '')
                );
        } elseif (array_key_exists('image_path', $data)) {
            $data['image_path'] = JemEventImagePath::normaliseRelativeFolder($data['image_path']);
        }

        $pricingContext = null;
        $spaceConflictOverride = !empty($data['space_conflict_override']);
        $spaceConflictReason = (string) ($data['space_conflict_reason'] ?? '');
        unset($data['space_conflict_override'], $data['space_conflict_reason']);
        if ($backend) {
            if (!$this->enforceOperatingProfile($data, $existingEvent, $new, $task)) {
                return false;
            }

            $submittedPricingMode = (string) ($data['pricing_mode'] ?? JemEventPricingCapacityService::MODE_CLASSIC);
            if (($customSeriesRequested || $existingSeriesId > 0 || (int) ($data['recurrence_type'] ?? 0) > 0)
                && in_array($submittedPricingMode, array('priced', JemEventPricingCapacityService::MODE_SINGLE, JemEventPricingCapacityService::MODE_MULTIPLE), true)) {
                $this->setError(Text::_('COM_JEM_EVENT_PRICING_ERROR_SERIES'));

                return false;
            }

            try {
                if ($task === 'save2copy') {
                    // Joomla resets the form ID to zero before saving the copy.
                    $data['event_prices'] = JemEventPricingCapacityService::prepareCopiedPriceRows(
                        (array) ($data['event_prices'] ?? array()),
                        $jinput->getInt('id', (int) ($data['id'] ?? 0))
                    );
                }

                $pricingContext = JemEventPricingCapacityService::prepareEventData(
                    $data,
                    $task === 'save2copy' ? 0 : (int) ($data['id'] ?? 0)
                );
            } catch (Throwable $error) {
                $this->setError($error->getMessage());

                return false;
            }
        }

        // Load the event from the database, check if the event is the initial event (new, root, and not a recurrence).
        // In this case, the event only needs to be updated if the recurrence setting has not changed.
        $isInitialEvent = true;

        if(!$new && $data["recurrence_type"]) {
            // This event has recurrence, can be a root or child event because has ID (!new).
            $isInitialEvent = false;
            $this->eventid = $data["id"];

            // Get data event in DB
            $eventdb = (array)$this->getEventAllData();

            // Categories
            $eventdb ['cats'] = $this->getEventCats();
            if(isset($data['cats'][0])){
                $data['cats'] = implode(',', $data['cats']);
            }

            // Times
            $starthours = $jinput->get('starthours', 0, 'int');
            if ($starthours){
                $startminutes = $jinput->get('startminutes', 0, 'int');
                if ($startminutes){
                    $data['times'] = str_pad($starthours,2,'0', STR_PAD_LEFT) . ':' . str_pad($startminutes,2,'0', STR_PAD_LEFT) . ':00';
                } else {
                    $data['times'] = str_pad($starthours,2,'0', STR_PAD_LEFT) . ':00:00';
                }
            } else {
                $data['times'] = null;
            }

            //Endtimes
            $endhours = $jinput->get('endhours', 0, 'int');
            if ($endhours){
                $endminutes = $jinput->get('endminutes', 0, 'int');

                if ($endminutes){
                    $data['endtimes'] = str_pad($endhours,2,'0', STR_PAD_LEFT) . ':' . str_pad($endminutes,2,'0', STR_PAD_LEFT) . ':00';
                } else {
                    $data['endtimes'] = str_pad($endhours,2,'0', STR_PAD_LEFT) . ':00:00';
                }
            } else {
                $data['endtimes'] = null;
            }

            // Restore resolved child hours before time validation and comparison.
            if (!empty($seriesSourceBefore['recurrence_first_id'])) {
                $effective = $this->prepareSeriesSubmission($recurrenceSubmission, $seriesSourceBefore);
                foreach (['times', 'endtimes'] as $field) {
                    if (array_key_exists($field, $effective)) {
                        $data[$field] = $effective[$field];
                    }
                }
            }

            if ($scheduleTimes !== null) {
                // The legacy recurrence comparison treats hour 00 as empty.
                $data = array_replace($data, $scheduleTimes);
            }

            // Alias
            if(isset($data['alias'])) {
                if (!$data['alias']) {
                    $alias = strtolower($data['title']);
                    $alias = preg_replace('/[^a-z0-9]+/i', '-', $alias);
                    $alias = preg_replace('/-+/', '-', $alias);
                    $data['alias'] = trim($alias, '-');
                }
            }else{
                $data['alias'] = $eventdb['alias'];
            }

            // Introtext & Fulltext: Search for the {readmore} tag and split the text up accordingly.
            if (isset($data['articletext'])) {
                $pattern = '#<hr\s+id=("|\')system-readmore("|\')\s*\/*>#i';
                $tagPos = preg_match($pattern, $data['articletext']);

                if ($tagPos == 0) {
                    $data['introtext'] = $data['articletext'];
                    $data['fulltext'] = '';
                } else {
                    list ( $data['introtext'], $data['fulltext']) = preg_split($pattern, $data['articletext'], 2);
                }
            }else{
                $data['introtext'] = $data['articletext'];
            }

            // Contact
            if (JemHelper::isContactComponentEnabled() && empty($data['contactid'])) {
                $data['contactid'] = '';
            }

            // Times <= Endtimes
            if($data['enddates']!== null && $data['enddates'] != ''){
                if($data['dates'] > $data['enddates']){
                    Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ERROR_END_BEFORE_START_DATES') . ' [ID:' . $data['id'] . ']', 'error');
                    return false;
                } else {
                    if($data['dates'] == $data['enddates']){
                        if($data['endtimes'] !== null && $data['endtimes'] != '') {
                            if ($data['times'] > $data['endtimes']) {
                                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ERROR_END_BEFORE_START_TIMES') . ' [ID:' . $data['id'] . ']', 'error');
                                return false;
                            }
                        }
                    }
                }
            }

            // Get the fields changed
            // Parameters contain the exclusion selection; compare their serialised values.
            $comparisonData = $data;
            $comparisonData['attribs'] = (string) new Registry($data['attribs']);
            $diff = array_udiff_assoc($comparisonData, $eventdb, static function ($submitted, $stored): int {
                // Keep content differences for child inheritance without casting arrays to strings.
                return is_array($submitted) || is_array($stored)
                    ? $submitted <=> $stored
                    : strcmp((string) $submitted, (string) $stored);
            });

            //If $diff contains some of fields (Defined in $fieldNotAllow) then dissolve recurrence and save again serie
            //If not, update de field of this event (save=false).
            $fieldNotAllow = ['recurrence_first_id', 'recurrence_number', 'recurrence_type', 'recurrence_counter', 'recurrence_limit', 'recurrence_limit_date', 'recurrence_byday', 'recurrence_bylastday'];
            foreach ($diff as $d => $value) {
                if (in_array($d, $fieldNotAllow)) {
                    // This event must be updated its fields
                    $data[$d] =  $value;
                    // Mark the event as root or new
                    $isInitialEvent = true;
                }
            }

            // If $isInitialEvent is true and recurrence_first_id != 0 then this event must be the first event of a new recurrence (series)
            if($isInitialEvent){
                if($eventdb['recurrence_first_id'] != 0) {

                    // Convert to root event
                    $data['recurrence_first_id'] = 0;

                    // Copy the recurrence data if it doesn't exist
                    if (!isset($data['recurrence_number'])) {
                        $data['recurrence_number'] = $eventdb['recurrence_number'];
                    }
                    if (!isset($data['recurrence_type'])) {
                        $data['recurrence_type'] = $eventdb['recurrence_type'];
                    }
                    if (!isset($data['recurrence_counter'])) {
                        $data['recurrence_counter'] = $eventdb['recurrence_counter'];
                    }
                    if (!isset($data['recurrence_limit'])) {
                        $data['recurrence_limit'] = $eventdb['recurrence_limit'];
                    }
                    if (!array_key_exists('recurrence_limit_date', $data)) {
                        $data['recurrence_limit_date'] = $eventdb['recurrence_limit_date'];
                    }
                    if (!isset($data['recurrence_byday'])) {
                        $data['recurrence_byday'] = $eventdb['recurrence_byday'];
                    }
                    if (!isset($data['recurrence_bylastday'])) {
                        $data['recurrence_bylastday'] = $eventdb['recurrence_bylastday'];
                    }
                }
            }else{
                // Get the recurrence_first_id for this recurrence event
                $data['recurrence_first_id'] = $eventdb ['recurrence_first_id'];
            }
        }

        // An omitted field must not clear the moderator's end date.
        if (($new || array_key_exists('publish_down', $data)) && empty($data['publish_down'])) {
            $data['publish_down'] = null;
        }

        // A form can omit registration fields. Use the existing event or the new-event default.
        $data['registra'] ??= $existingEvent->registra ?? ((int) $jemsettings->showfroregistra === 1 ? 1 : 0);
        $registrationEvent = (object) [
            'registra' => $data['registra'],
            'maxplaces' => $data['maxplaces'] ?? $existingEvent->maxplaces ?? 0,
        ];
        if (JemRegistrationAccessPolicy::needsRegistrationCapacity($jemsettings, $registrationEvent)) {
            $this->setError(Text::_('COM_JEM_EVENT_REGISTRATION_CAPACITY_REQUIRED'));

            return false;
        }

        // A reduced editor may omit the period fields. It must not clear existing deadlines.
        foreach (JemSeriesPeriod::FIELDS as $boundary) {
            if (!array_key_exists($boundary, $data) && isset($seriesSourceBefore[$boundary])) {
                $data[$boundary] = $seriesSourceBefore[$boundary];
            }
        }

        // set to null if registration is empty
        if (empty($data['registra_from'])) {
            $data['registra_from'] = null;
        }
        if (empty($data['registra_until'])) {
            $data['registra_until'] = null;
        }
        if (empty($data['unregistra_until'])) {
            $data['unregistra_until'] = null;
        }
        if (empty($data['reginvitedonly'])) {
            $data['reginvitedonly'] = 0;
        }

        if (!$new && $task !== 'save2copy') {
            try {
                $recurrencePlan = $this->previewRecurrenceChange($recurrenceSubmission);
                JemRecurrenceChange::assertDecision(
                    $recurrencePlan,
                    $jinput->post->getCmd('jem_recurrence_choice', ''),
                    $jinput->post->getString('jem_recurrence_fingerprint', '')
                );
            } catch (Throwable $error) {
                $this->setError($error->getMessage());
                return false;
            }
            $storedRecurrence = $this->getTable();
            $storedRecurrence->load((int) $data['id']);
            if ($recurrencePlan['required']) {
                $isInitialEvent = true;
                $candidate = $this->recurrenceChangeCandidate($recurrenceSubmission);
                foreach (['dates', 'enddates', 'times', 'endtimes'] as $field) {
                    $data[$field] = $candidate[$field];
                }
            } elseif ((int) $storedRecurrence->recurrence_type > 0 || (int) $storedRecurrence->recurrence_first_id > 0) {
                // Counters and submitted parent IDs must not silently restart a series.
                $isInitialEvent = false;
                $data['recurrence_first_id'] = $storedRecurrence->recurrence_first_id;
            }
        }

        try {
            JemSeriesPeriod::prepare(
                $data,
                $task === 'save2copy' ? [] : $seriesSourceBefore,
                $customSeriesRequested,
                $usesOccurrenceTimes && !$recurrencePlan['required']
            );
        } catch (InvalidArgumentException $exception) {
            $this->setError($exception->getMessage());
            return false;
        }

        if (!$backend && (int) $jemsettings->regallowinvitation === 1
            && !$this->validateInvitationSubmission($data, $new || $task === 'save2copy')) {
            return false;
        }

        $counted = JemRecurrenceCount::target($data) > 0;
        if ($counted && ($isInitialEvent || !empty($recurrencePlan['extend']))) {
            // Validate reachability before replacing any existing sessions or saving the root.
            try {
                $rule = array_replace($data, [
                    'recurrence_number' => $recurrencenumber,
                    'recurrence_byday' => $recurrencebyday,
                    'recurrence_bylastday' => $recurrencebylastday,
                ]);
                if ($isInitialEvent) {
                    unset($data['attribs']['recurrence_cursor'], $rule['attribs']['recurrence_cursor']);
                }
                JemRecurrenceCount::project($rule, JemRecurrenceExclusions::loadRows(
                    Factory::getContainer()->get('DatabaseDriver'), $exclusions
                ));
            } catch (InvalidArgumentException $exception) {
                $this->setError($exception->getMessage());
                return false;
            }
        }

        // Route edits apply only to the event being edited, never implicitly to siblings.
        $routeCopySource = $new && $task === 'save2copy' && JemFeaturePolicy::current()->isAdvanced()
            ? (int) $this->getState('routes.copy_source', 0) : 0;
        $routeChanges = [];
        $routeInput = $jinput->post->get('jem_gpx_changes', '', 'raw');
        if ($routeInput !== '') {
            require_once JPATH_SITE . '/components/com_jem/classes/eventroutes.class.php';
            $routeChanges = is_string($routeInput) ? json_decode($routeInput, true, 6) : null;
            if (!is_array($routeChanges) || !JemEventRoutes::enabled()) {
                $this->setError(Text::_('COM_JEM_GPX_INVALID'));

                return false;
            }
        }

        $checkVenue = !empty($data['locid'] ?? $seriesSourceBefore['locid'] ?? null)
            && !empty($data['dates'] ?? $seriesSourceBefore['dates'] ?? null);
        $finderCommitted = false;
        $seriesDb = null;
        $seriesTransactionActive = false;
        $pricingDb = null;
        $pricingTransactionActive = false;
        // Commit the root, its category relations and all generated dates as one save.
        $generatesDates = !empty($data['dates']) && !empty($data['recurrence_type']) && $recurrencenumber > 0;
        if ($generatesDates || $counted || !$isInitialEvent || $recurrencePlan['required'] || $customSeriesCreate
            || ($existingSeriesId > 0 && $customSeriesScope !== 'occurrence')) {
            $seriesDb = Factory::getContainer()->get('DatabaseDriver');
            $seriesDb->transactionStart();
            $seriesTransactionActive = true;
        } elseif ($checkVenue || !empty($pricingContext['active']) || $routeChanges || $routeCopySource > 0) {
            $pricingDb = Factory::getContainer()->get('DatabaseDriver');
            $pricingDb->transactionStart();
            $pricingTransactionActive = true;
        }

        // A new event has no category relations when the parent save fires Finder.
        JemFinderDeferral::begin();

        try {
        $occupancy = null;
        if ($checkVenue) {
            $candidate = array_replace($seriesSourceBefore, $data);
            unset($candidate['rooms']);
            $candidate['recurrence_number'] = $recurrencenumber;
            $candidate['recurrence_byday'] = $recurrencebyday;
            $candidate['recurrence_bylastday'] = $recurrencebylastday;
            if ($task === 'save2copy' || $recurrencePlan['required']) {
                $candidate['recurrence_first_id'] = 0;
            }
            if ($task === 'save2copy') {
                $candidate['id'] = 0;
            }
            if (!$usesOccurrenceTimes && !$scheduleTimes) {
                foreach (['start' => 'times', 'end' => 'endtimes'] as $prefix => $field) {
                    if ($jinput->exists($prefix . 'hours')) {
                        $candidate[$field] = JemEventSchedule::editorTime(
                            $jinput->getString($prefix . 'hours', ''), $jinput->getString($prefix . 'minutes', '')
                        );
                    }
                }
            }
            if (!$backend && !empty($candidate['id'])) {
                // A reduced frontend form cannot replace the saved room selection.
                $candidate['venue_snapshot'] = $seriesSourceBefore['venue_snapshot'] ?? null;
                if (!empty($seriesSourceBefore['venue_allocation_mode'])
                    && $seriesSourceBefore['venue_allocation_mode'] !== 'none') {
                    if ((int) $candidate['locid'] !== (int) $seriesSourceBefore['locid']) {
                        throw new RuntimeException(Text::_('COM_JEM_EVENT_PRICING_ERROR_RELOAD_REQUIRED'));
                    }
                    $pricingContext = JemEventPricingCapacityService::storedRoomContext($seriesSourceBefore);
                }
            }
            $occupancy = $this->reviewVenueSchedule(
                $candidate,
                $pricingContext,
                $exclusions,
                $customSeriesCreate || $customSeriesScope !== 'occurrence' ? $customSchedule : [],
                true,
                $recurrencePlan['required'],
                $jinput->post->getCmd('jem_recurrence_choice', '') === 'delete'
            );
            JemVenueOccupancy::enforce($occupancy);
        }

        $seriesChanges = null;
        if ($seriesTransactionActive && !$new && $task !== 'save2copy' && !$recurrencePlan['required']
            && ($customSeriesIsRoot || (!$isInitialEvent && empty($data['recurrence_first_id'])))) {
            require_once JPATH_SITE . '/components/com_jem/classes/seriesregistrationchange.class.php';
            $seriesChanges = new JemSeriesRegistrationChange($seriesDb, (int) $data['id'], $existingSeriesId);
        }

        if ($recurrencePlan['required']) {
            $this->applyRecurrenceChange($recurrenceSubmission);
            JemRecurrenceChange::rememberRemovedDate($seriesDb, $seriesSourceBefore);
            // This event is now independent, or the root of a replacement series.
            unset(
                $data['attribs']['series_inheritance'],
                $data['attribs']['series_detached_dates'],
                $data['attribs']['series_attachment_exclusions']
            );
            $data['inherit'] = 0;
        }
        if($isInitialEvent) {
            // event maybe first of recurrence set -> dissolve complete set
            if ($recurrencePlan['required']) {
                $dissolved = JemHelper::dissolve_recurrence($data['id']);
                if (!$dissolved && $recurrencePlan['required']) {
                    throw new RuntimeException(Text::_('COM_JEM_RECURRENCE_CHANGE_FAILED'));
                }
                if ($dissolved) {
                    $this->cleanCache();
                }
            }

            if ($data['dates'] == null || $data['recurrence_type'] == '0') {
                $data['recurrence_number'] = '0';
                $data['recurrence_byday'] = '0';
                $data['recurrence_bylastday'] = '0';
                $data['recurrence_counter'] = '0';
                $data['recurrence_type'] = '0';
                $data['recurrence_limit'] = '0';
                $data['recurrence_limit_date'] = null;
                $data['recurrence_first_id'] = '0';
            } else {
                if (!$new) {
                    // edited event maybe part of a recurrence set
                    // -> drop event from set
                    $data['recurrence_first_id'] = '0';
                    $data['recurrence_counter'] = '0';
                }

                $data['recurrence_number'] = $recurrencenumber;
                $data['recurrence_byday'] = $recurrencebyday;
                $data['recurrence_bylastday'] = $recurrencebylastday;

                if (!empty($data['recurrence_limit_date']) && ($data['recurrence_limit_date'] != null)) {
                    $d = Factory::getDate($data['recurrence_limit_date'], 'UTC');
                    $data['recurrence_limit_date'] = $d->format('Y-m-d', true, false);
                }
            }

            $data['meta_keywords'] = $metakeywords;
            $data['meta_description'] = $metadescription;

            // Store IP of author only.
            if ($new) {
                $author_ip = $jinput->get('author_ip', '', 'string');
                $data['author_ip'] = $author_ip;
            }

            // Store as copy - reset creation date, modification fields, hit counter, version
            if ($task == 'save2copy') {
                // Event copies represent another occurrence of the same event concept.
                // Keep the title and alias; the new record ID distinguishes the copy.
                unset($data['created']);
                unset($data['modified']);
                unset($data['modified_by']);
                unset($data['version']);
                unset($data['hits']);
                $data['publish_up'] = Factory::getDate()->toSql();
            }

            // For new events with no image, use the first eligible category default.
            if (!$this->applyCategoryDefaultEventImage($data, $cats, $new)) {
                return false;
            }

            // Save the event
            $saved = $usesOccurrenceTimes
                ? $this->saveOccurrenceWithResolvedTimes($data)
                : parent::save($data);

            if ($saved && !empty($pricingContext['physical_active'])) {
                $savedEventId = (int) $this->getState($this->getName() . '.id');
                $savedEvent = $this->getTable();
                $savedEvent->load($savedEventId);
                $pricingContext['space_conflict_overrides'] = JemSpaceAvailabilityService::assertAvailable(
                    $savedEvent->getProperties(),
                    $pricingContext,
                    $task === 'save2copy' ? 0 : $savedEventId,
                    $spaceConflictOverride,
                    $spaceConflictReason,
                    Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_jem')
                );
            }

            if ($saved) {
                // At this point we do have an id.
                $pk = $this->getState($this->getName() . '.id');

                // Backend saves already handle featured on the table. Do not replay an older value.
                if (!$backend && isset($data['featured'])) {
                    $this->featured($pk, $data['featured']);
                }

                // on frontend attachment uploads maybe forbidden
                // so allow changing name or description only
                $allowed = $backend || ($jemsettings->attachmentenabled > 0);

                if ($allowed) {
                    // attachments, new ones first
                    $attachments = $jinput->files->get('attach', array(), 'array');
                    $attach_name = $jinput->post->get('attach-name', array(), 'array');
                    $attach_descr = $jinput->post->get('attach-desc', array(), 'array');
                    $attach_access = $jinput->post->get('attach-access', array(), 'array');
                    $attach_order = $jinput->post->get('attach-order', array(), 'array');
                    $attach_frontend = $jinput->post->get('attach-frontend', array(), 'array');
                    foreach ($attachments as $n => &$a) {
                        $a['customname'] = array_key_exists($n, $attach_access) ? $attach_name[$n] : '';
                        $a['description'] = array_key_exists($n, $attach_access) ? $attach_descr[$n] : '';
                        $a['access'] = array_key_exists($n, $attach_access) ? $attach_access[$n] : '';
                        $a['ordering'] = array_key_exists($n, $attach_order) ? $attach_order[$n] : 0;
                        $a['frontend'] = array_key_exists($n, $attach_frontend) ? $attach_frontend[$n] : 1;
                    }
                    JemAttachment::postUpload($attachments, 'event' . $pk);
                }

                // Update existing attachments, but only when they belong to this event.
                $old = array();
                $old['id'] = $jinput->post->get('attached-id', array(), 'array');
                $old['name'] = $jinput->post->get('attached-name', array(), 'array');
                $old['description'] = $jinput->post->get('attached-desc', array(), 'array');
                $old['access'] = $jinput->post->get('attached-access', array(), 'array');
                $old['ordering'] = $jinput->post->get('attached-order', array(), 'array');
                $old['frontend'] = $jinput->post->get('attached-frontend', array(), 'array');

                foreach ($old['id'] as $k => $id) {
                    $attach = array();
                    $attach['id'] = $id;
                    $attach['name'] = $old['name'][$k] ?? '';
                    $attach['description'] = $old['description'][$k] ?? '';
                    $attach['ordering'] = $old['ordering'][$k] ?? 0;
                    if (array_key_exists($k, $old['frontend'])) {
                        $attach['frontend'] = $old['frontend'][$k];
                    }
                    if ($allowed && array_key_exists($k, $old['access'])) {
                        $attach['access'] = $old['access'][$k];
                    } // else don't touch this field
                    JemAttachment::update($attach, 'event' . $pk);
                }

                // Store cats
                if (!$this->_storeCategoriesSelected($pk, $cats, !$backend, $new)) {
                    //    JemHelper::addLogEntry('Error storing categories for event ' . $pk, __METHOD__, Log::ERROR);
                    $this->setError(Text::_('COM_JEM_EVENT_ERROR_STORE_CATEGORIES'));
                    $saved = false;
                }

                if ($saved && !$this->syncEventImageFolder((int) $pk, $previousImageEvent)) {
                    $saved = false;
                }

                if ($saved) {
                    $table->load($pk);
                    $data['image_path'] = (string) $table->image_path;
                    $data['datimage'] = (string) $table->datimage;
                    $data['fullimage'] = (string) $table->fullimage;
                }

                // Store invited users (frontend only, on backend no attendees on editevent view)
                if (!$backend && ($jemsettings->regallowinvitation == 1) && array_key_exists('invited', $data)) {
                    if (!$this->_storeUsersInvited($pk, $invitedusers, !$backend, $new)) {
                        //    JemHelper::addLogEntry('Error storing users invited for event ' . $pk, __METHOD__, Log::ERROR);
                        $this->setError($this->getError() ?: Text::_('COM_JEM_EVENT_ERROR_STORE_INVITED_USERS'));
                        $saved = false;
                    }
                }

                // Store links event
                if (isset($data['event_links'])) {
                    if (!$this->saveLinks($pk, $data['event_links'])) {
                        $this->setError(Text::_('COM_JEM_EVENT_ERROR_SAVE_LINKS'));
                        return false;
                    }
                }

                // Generate recurrences only after the root links have been stored,
                // so every new occurrence can copy the current link set.
                $table->load($pk);
                if (($table->recurrence_number > 0) && ($table->dates != null)) {
                    JemHelper::cleanup(2, (int) $pk);
                }

                $this->createAssociatedArticleIfRequested($pk, $data, $cats, $createArticleMode, $new, $articleTargetCategoryId);
                $this->setAssociatedArticleSyncState($previousArticleContentEvent, $data, (int) $pk);
            }
        } else {
            // Prepare complete rows before saving: a projected list is not an event record.
            $fieldAllow = ['title', 'locid', 'cats', 'dates', 'enddates', 'times', 'endtimes', 'timezone_mode', 'timezone', 'parent_event_id', 'event_tree_order', 'show_in_calendar', 'alias', 'modified', 'modified_by', 'version', 'author_ip', 'created', 'introtext', 'meta_keywords', 'meta_description', 'datimage', 'fullimage', 'image_path', 'image_metadata', 'fullimage_layout', 'checked_out', 'checked_out_time', 'registra', 'registra_from', 'registra_until', 'reginvitedonly', 'unregistra', 'unregistra_until', 'maxplaces', 'minbookeduser', 'maxbookeduser', 'reservedplaces', 'waitinglist', 'requestanswer', 'seriesbooking', 'singlebooking', 'published', 'publish_up', 'publish_down', 'event_status', 'ticket_availability', 'type_id', 'age_level_id', 'article_id', 'online_meeting_url', 'online_meeting_label', 'contactid', 'custom1', 'custom2', 'custom3', 'custom4', 'custom5', 'custom6', 'custom7', 'custom8', 'custom9', 'custom10', 'fulltext', 'created_by_alias', 'access', 'featured', 'language'];
            $events = [$data];
            if (empty($data['recurrence_first_id'])) {
                $previousRoot = $this->getTable();
                if (!$previousRoot->load((int) $data['id'])) {
                    throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
                }
                $rootBefore = $previousRoot->getProperties();
                $rootBefore['cats'] = $this->getEventCategoryIds((int) $data['id']);
                // Use the normalised values (an empty finish date becomes null).
                $changes = array_intersect_key($data, $diff, array_flip($fieldAllow));
                $presentation = JemSeriesInheritance::presentationChanges($eventdb, $data);
                // The joining URL and its restrictions form one inherited online group.
                $changes['attribs'] = JemOnlineMeeting::settings($data);
                $allRecurrenceEvents = $this->getListRecurrenceEventsbyId($data['id'], $data['id'], time());
                if ($allRecurrenceEvents === false) {
                    throw new RuntimeException((string) $this->getError());
                }
                foreach ($allRecurrenceEvents as $row) {
                    if ((int) $row->id === (int) $data['id']) {
                        continue;
                    }
                    $occurrence = $this->getTable();
                    if (!$occurrence->load((int) $row->id)) {
                        throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
                    }
                    $event = $occurrence->getProperties();
                    if (JemSeriesInheritance::policy($event)['inherit']) {
                        if (!$this->canReplaceRecurrenceChild('edit', $event)) {
                            throw new RuntimeException(Text::_('COM_JEM_RECURRENCE_CHANGE_PERMISSION'));
                        }
                    }
                    $event['cats'] = $this->getEventCategoryIds((int) $row->id);
                    $event = JemSeriesInheritance::propagate($event, $rootBefore, $changes, true);
                    if (JemSeriesInheritance::policy($event)['inherit']) {
                        if (!empty($recurrencePlan['extend'])) {
                            $event['recurrence_limit'] = $data['recurrence_limit'];
                        }
                        $event = JemSeriesInheritance::mergePresentation($event, $presentation);
                        JemSeriesPeriod::inherit($event, $data + $rootBefore, $rootBefore, $occurrence->getProperties());
                        if (isset($data['event_links'])) {
                            $event['event_links'] = $data['event_links'];
                        }
                        $events[] = $event;
                    }
                }
            }
            if (!$this->validateEventScheduleBatch($events)) {
                throw new RuntimeException((string) $this->getError());
            }
            $saved = false;
            foreach ($events as $event) {
                // The frontend strips ownership from the form. Authorise the edited row
                // against its stored identity and view level, without writing them back.
                $editRecord = $event;
                if (!$backend && (int) $event['id'] === (int) $data['id']) {
                    $editRecord = isset($existingEvent->id) && (int) $existingEvent->id === (int) $event['id']
                        ? $existingEvent->getProperties()
                        : [];
                }
                $eventCats = $this->normaliseEventCategoryIds($event['cats'] ?? $cats);
                if (!$this->canReplaceRecurrenceChild('edit', $editRecord)
                    || !$this->validateEventCategoryIds($eventCats, $backend, false, (int) $event['id'])
                    || ($backend && !$this->protectBackendEventAclData($event, $eventCats, false, ''))
                    || (!$backend && !$this->protectFrontendFeaturedData($event, $eventCats))) {
                    throw new RuntimeException(Text::_('COM_JEM_RECURRENCE_CHANGE_PERMISSION'));
                }
                if (!$this->validateSpecialDayEventDates($event)) {
                    throw new RuntimeException((string) $this->getError());
                }
                $this->normaliseAssociatedArticleSyncMode(
                    $event, $this->getAssociatedArticleSyncEventData((int) $event['id'])
                );
                $occurrenceSaved = $usesOccurrenceTimes || (int) $event['id'] !== (int) $data['id']
                    ? $this->saveOccurrenceWithResolvedTimes($event)
                    : parent::save($event);
                if (!$occurrenceSaved
                    || !$this->_storeCategoriesSelected((int) $event['id'], $eventCats, !$backend, false)
                    || (isset($event['event_links']) && !$this->saveLinks((int) $event['id'], $event['event_links']))) {
                    throw new RuntimeException($this->getError() ?: Text::_('COM_JEM_EVENT_ERROR_EVENT_UPDATED'));
                }
                $saved = true;
            }

            $table->load($data['id']);
            if (isset($table->id)) {
                $this->setState($this->getName() . '.id', $table->id);
            }

            if ($saved) {
                $this->createAssociatedArticleIfRequested((int) $table->id, $data, $cats, $createArticleMode, $new, $articleTargetCategoryId);
                $this->setAssociatedArticleSyncState($previousArticleContentEvent, $data, (int) $table->id);
            }

            // Update  and new attachment file
            $allowed = $backend || ($jemsettings->attachmentenabled > 0);

            if ($allowed) {
                // attachments, new ones first
                $attachments = $jinput->files->get('attach', array(), 'array');
                $attach_name = $jinput->post->get('attach-name', array(), 'array');
                $attach_descr = $jinput->post->get('attach-desc', array(), 'array');
                $attach_access = $jinput->post->get('attach-access', array(), 'array');
                $attach_order = $jinput->post->get('attach-order', array(), 'array');
                $attach_frontend = $jinput->post->get('attach-frontend', array(), 'array');
                foreach ($attachments as $n => &$a) {
                    $a['customname'] = array_key_exists($n, $attach_access) ? $attach_name[$n] : '';
                    $a['description'] = array_key_exists($n, $attach_access) ? $attach_descr[$n] : '';
                    $a['access'] = array_key_exists($n, $attach_access) ? $attach_access[$n] : '';
                    $a['ordering'] = array_key_exists($n, $attach_order) ? $attach_order[$n] : 0;
                    $a['frontend'] = array_key_exists($n, $attach_frontend) ? $attach_frontend[$n] : 1;
                }
                JemAttachment::postUpload($attachments, 'event' . $this->eventid);
            }

            // and update old ones
            $old = array();
            $old['id'] = $jinput->post->get('attached-id', array(), 'array');
            $old['name'] = $jinput->post->get('attached-name', array(), 'array');
            $old['description'] = $jinput->post->get('attached-desc', array(), 'array');
            $old['access'] = $jinput->post->get('attached-access', array(), 'array');
            $old['ordering'] = $jinput->post->get('attached-order', array(), 'array');
            $old['frontend'] = $jinput->post->get('attached-frontend', array(), 'array');

            foreach ($old['id'] as $k => $id) {
                $attach = array();
                $attach['id'] = $id;
                $attach['name'] = $old['name'][$k] ?? '';
                $attach['description'] = $old['description'][$k] ?? '';
                $attach['ordering'] = $old['ordering'][$k] ?? 0;
                if (array_key_exists($k, $old['frontend'])) {
                    $attach['frontend'] = $old['frontend'][$k];
                }
                if ($allowed && array_key_exists($k, $old['access'])) {
                    $attach['access'] = $old['access'][$k];
                } // else don't touch this field
                JemAttachment::update($attach, 'event' . $this->eventid);
            }
        }

        if ($saved && !empty($recurrencePlan['extend'])) {
            JemHelper::cleanup(2, (int) $data['id']);
        }

        if ($saved && $customSeriesRequested) {
            $stateName = $this->getName();
            $savedId = (int) $this->getState($stateName . '.id');
            if (!$savedId && !empty($data['id'])) {
                $savedId = (int) $data['id'];
            }

            $completeCustomSchedule = array();
            if ($customSeriesCreate || ($existingSeriesId > 0 && $customSeriesScope !== 'occurrence')) {
                $completeCustomSchedule = $this->completeCustomSeriesSchedule($savedId, $customSchedule, $customSeriesCreate || $customSeriesIsRoot);
                if ($completeCustomSchedule === false) {
                    $saved = false;
                }
            }

            if ($saved && $customSeriesCreate) {
                $saved = $this->createCustomEventSeries($savedId, $completeCustomSchedule, $cats, $backend, false);
            } elseif ($saved && $existingSeriesId > 0 && $customSeriesScope !== 'occurrence') {
                // Compare the effective published dates inside the transaction. An occurrence
                // can retain its own dates or publication state when the series is edited.
                $checkDates = JemSpecialDayPublication::enabled();
                $beforeDates = $checkDates ? $this->publishedCustomDates($existingSeriesId) : [];
                $saved = $this->synchroniseCustomSeriesSchedule($existingSeriesId, $savedId, $completeCustomSchedule, $cats, $backend, false, $seriesSourceBefore);
                if ($saved && $customSeriesScope === 'all') {
                    $saved = $this->propagateCustomSeriesFields($existingSeriesId, $savedId, $data, $cats, $backend, $seriesSourceBefore);
                }
                if ($saved && $checkDates) {
                    $error = (new JemSpecialDayPublication())->customSeriesError(
                        $this->publishedCustomDates($existingSeriesId),
                        $beforeDates
                    );
                    if ($error !== '') {
                        $this->setError($error);
                        $saved = false;
                    }
                }
            }
        }

        if ($saved && ($routeChanges || $routeCopySource > 0)) {
            require_once JPATH_SITE . '/components/com_jem/classes/eventroutes.class.php';
            $routeEvent = (int) $this->getState($this->getName() . '.id');
            JemEventRoutes::save($routeEvent, $routeChanges, $jinput->files->get('jem_tracks', [], 'array'), $routeCopySource);
        }

        if ($saved && $pricingContext !== null) {
            $stateName = $this->getName();
            $savedId = (int) $this->getState($stateName . '.id');
            if (!$savedId && !empty($data['id'])) {
                $savedId = (int) $data['id'];
            }
            if ($savedId) {
                JemEventPricingCapacityService::saveChildren($savedId, $pricingContext, false);
                JemEventPricingCapacityService::assertProgrammeAllocation($savedId);
                JemSpaceAvailabilityService::saveOverrides(
                    $savedId,
                    (array) ($pricingContext['space_conflict_overrides'] ?? array())
                );
                if (!empty($pricingContext['physical_active'])) {
                    $this->synchronisePhysicalSeriesAllocation(
                        $savedId,
                        $pricingContext,
                        $spaceConflictOverride,
                        $spaceConflictReason
                    );
                }
            }
        }

        if ($seriesTransactionActive) {
            if ($saved) {
                $changes = $seriesChanges ? $seriesChanges->changes() : null;
                $seriesDb->transactionCommit();
                $this->setState('event.series_changes', $changes);
                $seriesTransactionActive = false;
                $finderCommitted = true;
                if ($recurrencePlan['required']) {
                    Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_RECURRENCE_CHANGE_SAVED'), 'success');
                } elseif ($customSeriesCreate) {
                    Factory::getApplication()->enqueueMessage(Text::sprintf('COM_JEM_CUSTOM_SERIES_CREATED', count($completeCustomSchedule)), 'success');
                } elseif ($existingSeriesId > 0) {
                    Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_CUSTOM_SERIES_SCHEDULE_UPDATED'), 'success');
                }
            } else {
                $seriesDb->transactionRollback();
            }
            $seriesTransactionActive = false;
        }

        if ($pricingTransactionActive) {
            if ($saved) {
                $pricingDb->transactionCommit();
                $pricingTransactionActive = false;
                $finderCommitted = true;
            } else {
                $pricingDb->transactionRollback();
            }
            $pricingTransactionActive = false;
        }

        if ($saved) {
            if (($occupancy['status'] ?? '') === 'warn') {
                $app->enqueueMessage($occupancy['message'], 'warning');
            }
            if (JemOnlineMeeting::settings($data) !== JemOnlineMeeting::settings($seriesSourceBefore)) {
                // Discard pages which may still contain the formerly public joining URL.
                $this->cleanCache('page');
            }
            $stateName = $this->getName();
            $savedId   = (int) $this->getState($stateName . '.id');

            if (!$savedId && !empty($data['id'])) {
                $savedId = (int) $data['id'];
            }

            if ($savedId) {
                $this->setState('event.id', $savedId);
                $this->setState($stateName . '.id', $savedId);

                require_once JPATH_SITE . '/components/com_jem/factory.php';
                $reminderService = new JemReminderService();
                if ($new && !$reminderSelectionSubmitted) {
                    $reminderIds = $reminderService->getDefaultDefinitionIds();
                    $reminderSelectionSubmitted = true;
                }
                if ($reminderSelectionSubmitted) {
                    $reminderService->storeEventDefinitions(
                        $savedId,
                        $reminderIds,
                        (int) Factory::getApplication()->getIdentity()->id,
                        $new || $applyRemindersToSeries
                    );
                } else {
                    $reminderService->syncEvent($savedId, true);
                }
            }

            if (!$new && $task !== 'save2copy'
                && JemRegistrationAccessPolicy::postponedScheduleChanged($existingEvent ?? null, $data)) {
                $app->enqueueMessage(Text::_('COM_JEM_EVENT_POSTPONED_DATE_CHANGED'), 'warning');
            }

            if ($copiedFields) {
                $count = count(array_filter(
                    $copiedFields,
                    static fn (string $field): bool => (string) ($data[$field] ?? '') !== ''
                ));
                if ($count > 0) {
                    $app->enqueueMessage(Text::plural('COM_JEM_EVENT_HIDDEN_FIELDS_COPIED', $count), 'info');
                }
            }

            $this->setState('event.new', $new);
            $this->setState($stateName . '.new', $new);
        }

        $finderCommitted = $finderCommitted || (bool) $saved;
        return $saved;
        } catch (Throwable $error) {
            if (!$seriesTransactionActive && !$pricingTransactionActive) {
                throw $error;
            }
            if ($seriesTransactionActive) {
                $seriesDb->transactionRollback();
                $seriesTransactionActive = false;
                $this->setError($customSeriesCreate || $existingSeriesId > 0
                    ? Text::sprintf('COM_JEM_CUSTOM_SERIES_SAVE_FAILED', $error->getMessage())
                    : $error->getMessage());
            }
            if ($pricingTransactionActive) {
                $pricingDb->transactionRollback();
                $pricingTransactionActive = false;
                $this->setError($error instanceof JemOccupancyConflict || (($routeChanges || $routeCopySource > 0) && $error instanceof InvalidArgumentException)
                    ? $error->getMessage() : Text::sprintf('COM_JEM_EVENT_VENUE_CAPACITY_SAVE_FAILED', $error->getMessage()));
            }
            return false;
        } finally {
            try {
                if ($seriesTransactionActive) {
                    $seriesDb->transactionRollback();
                }
                if ($pricingTransactionActive) {
                    $pricingDb->transactionRollback();
                }
            } finally {
                JemFinderDeferral::end($finderCommitted);
                JemDeletedObjectCleanup::flush(Factory::getContainer()->get('DatabaseDriver'));
            }
        }
    }

    /**
     * Copy one root occurrence's immutable Venue snapshot and assignments to
     * generated/custom occurrences, then validate every occurrence interval.
     */
    protected function synchronisePhysicalSeriesAllocation(
        int $sourceEventId,
        array $context,
        bool $override,
        string $reason
    ): void {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $source = $this->getTable();
        if (!$source->load($sourceEventId)) {
            return;
        }

        $query = $db->getQuery(true)
            ->select($db->quoteName('root_event_id'))
            ->from($db->quoteName('#__jem_event_series'))
            ->where($db->quoteName('root_event_id') . ' = ' . $sourceEventId);
        $db->setQuery($query);
        $customRoot = (int) $db->loadResult() === $sourceEventId;
        $conditions = array($db->quoteName('recurrence_first_id') . ' = ' . $sourceEventId);
        if ($customRoot && (int) ($source->series_id ?? 0) > 0) {
            $conditions[] = $db->quoteName('series_id') . ' = ' . (int) $source->series_id;
        }
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_events'))
            ->where('(' . implode(' OR ', $conditions) . ')')
            ->where($db->quoteName('id') . ' <> ' . $sourceEventId)
            ->order($db->quoteName('id') . ' ASC');
        $db->setQuery($query);
        $occurrenceIds = array_map('intval', (array) $db->loadColumn());
        if (!$occurrenceIds) {
            return;
        }

        $physicalFields = array(
            'locid', 'venue_allocation_mode', 'capacity_mode', 'maxplaces',
            'venue_profile_id', 'venue_profile_revision', 'venue_snapshot',
        );
        $authorisedOverride = Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_jem');
        foreach ($occurrenceIds as $occurrenceId) {
            $occurrence = $this->getTable();
            if (!$occurrence->load($occurrenceId)) {
                continue;
            }
            $policy = JemSeriesInheritance::policy($occurrence->getProperties());
            if (!$policy['inherit'] || in_array('venue', $policy['overrides'], true)) {
                continue;
            }
            $snapshotChanged = (string) ($occurrence->venue_snapshot ?? '') !== (string) ($source->venue_snapshot ?? '');
            if ($snapshotChanged && $this->eventHasRegistrations($occurrenceId)) {
                throw new RuntimeException(Text::_('COM_JEM_EVENT_VENUE_CAPACITY_SERIES_REGISTERED'));
            }
            $update = (object) array('id' => $occurrenceId);
            foreach ($physicalFields as $field) {
                $update->$field = $source->$field ?? null;
            }
            $overrides = JemSpaceAvailabilityService::assertAvailable(
                array_replace($occurrence->getProperties(), (array) $update),
                $context,
                $occurrenceId,
                $override,
                $reason,
                $authorisedOverride
            );
            $db->updateObject('#__jem_events', $update, 'id', true);
            JemEventPricingCapacityService::saveChildren($occurrenceId, $context, false);
            JemSpaceAvailabilityService::saveOverrides($occurrenceId, $overrides);
            JemEventPricingCapacityService::assertProgrammeAllocation($occurrenceId);
        }
    }

    protected function eventHasRegistrations(int $eventId): bool
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jem_register'))
            ->where($db->quoteName('event') . ' = ' . $eventId);
        $db->setQuery($query);

        return (int) $db->loadResult() > 0;
    }

    /**
     * Decode and validate the finite schedule submitted by the custom-dates UI.
     * Existing event ids are accepted only as identifiers; ownership is checked
     * again when synchronising the selected series.
     *
     * @param   mixed    $raw       JSON schedule.
     * @param   boolean  $required  Require at least one additional occurrence.
     *
     * @return  array|false
     */
    protected function parseCustomSeriesSchedule($raw, $required = true)
    {
        try {
            return JemEventSeriesSchedule::parse($raw, $required, 249);
        } catch (InvalidArgumentException $error) {
            $keys = array(
                'minimum' => 'COM_JEM_CUSTOM_DATES_MINIMUM',
                'duplicate' => 'COM_JEM_CUSTOM_DATES_DUPLICATE_ERROR',
                'end_before_start' => 'COM_JEM_EVENT_ERROR_END_BEFORE_START_DATES',
            );
            $this->setError(Text::_($keys[$error->getMessage()] ?? 'COM_JEM_CUSTOM_DATES_INVALID'));
            return false;
        }
    }

    /** Key by occurrence so a new date cannot be mistaken for an unchanged sibling. */
    private function publishedCustomDates(int $seriesId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        return $db->setQuery('SELECT id, dates, enddates FROM #__jem_events'
            . ' WHERE series_id = ' . $seriesId . ' AND published = 1 ORDER BY series_order')
            ->loadAssocList('id');
    }

    protected function applyCustomScheduleRow(array &$event, array $row)
    {
        JemEventSeriesSchedule::apply($event, $row);
    }

    /**
     * Combine the occurrence represented by the main event fields with the
     * additional dates submitted by the Custom dates editor.
     *
     * @param   integer  $primaryEventId       Current event identifier.
     * @param   array    $additionalSchedule   Other occurrences from the editor.
     * @param   boolean  $requirePrimaryFirst  Require later dates when creating a series.
     *
     * @return  array|false
     */
    protected function completeCustomSeriesSchedule($primaryEventId, array $additionalSchedule, $requirePrimaryFirst = false)
    {
        $event = $this->getTable();
        if (!(int) $primaryEventId || !$event->load((int) $primaryEventId)) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
            return false;
        }

        $primary = array(
            'event_id' => (int) $primaryEventId,
            'date' => (string) ($event->dates ?? ''),
            'time' => !empty($event->times) ? substr((string) $event->times, 0, 5) : '',
            'end_date' => (string) ($event->enddates ?? ''),
            'end_time' => !empty($event->endtimes) ? substr((string) $event->endtimes, 0, 5) : '',
        );

        try {
            return JemEventSeriesSchedule::combine($primary, $additionalSchedule, $requirePrimaryFirst, 250);
        } catch (InvalidArgumentException $error) {
            $keys = array(
                'minimum' => 'COM_JEM_CUSTOM_DATES_MINIMUM',
                'duplicate' => 'COM_JEM_CUSTOM_DATES_DUPLICATE_ERROR',
                'end_before_start' => 'COM_JEM_EVENT_ERROR_END_BEFORE_START_DATES',
                'before_primary' => 'COM_JEM_CUSTOM_DATES_AFTER_PRIMARY',
            );
            $this->setError(Text::_($keys[$error->getMessage()] ?? 'COM_JEM_CUSTOM_DATES_INVALID'));
            return false;
        }
    }

    /** Newly added dates inherit the series even when the root itself does not. */
    private function newCustomOccurrence(array $source): array
    {
        unset($source['id']);
        $source['inherit'] = 1;
        $attribs = new Registry($source['attribs'] ?? []);
        $attribs->set('series_inheritance', ['overrides' => []]);
        $source['attribs'] = (string) $attribs;

        return $source;
    }

    protected function createCustomEventSeries($rootEventId, array $schedule, $categories, $backend, $manageTransaction = true)
    {
        $rootEventId = (int) $rootEventId;
        if ($rootEventId <= 0 || count($schedule) < 2) {
            $this->setError(Text::_('COM_JEM_CUSTOM_DATES_INVALID'));
            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $root = $this->getTable();
        if (!$root->load($rootEventId)) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
            return false;
        }

        try {
            if ($manageTransaction) {
                $db->transactionStart();
            }
            $series = (object) array(
                'root_event_id' => $rootEventId,
                'title' => (string) $root->title,
                'series_type' => 'custom',
                'created' => Factory::getDate()->toSql(),
                'created_by' => (int) Factory::getApplication()->getIdentity()->id,
                'published' => 1,
            );
            $db->insertObject('#__jem_event_series', $series, 'id');
            $seriesId = (int) $series->id;

            $rootData = $root->getProperties(1);
            $this->applyCustomScheduleRow($rootData, $schedule[0]);
            $rootData['series_id'] = $seriesId;
            $rootData['series_order'] = 1;
            $rootData['recurrence_type'] = 0;
            $rootData['recurrence_number'] = 0;
            if (!$this->normaliseEventDates($rootData) || !$this->storeCustomSeriesEvent($root, $rootData, $categories)) {
                throw new RuntimeException($root->getError() ?: $this->getError());
            }

            $source = $root->getProperties(1);
            foreach (array_slice($schedule, 1) as $index => $row) {
                $copyData = $this->newCustomOccurrence($source);
                $copyData['alias'] = rtrim((string) $source['alias'], '-') . '-series-' . ($index + 2);
                $copyData['created'] = Factory::getDate()->toSql();
                $copyData['modified'] = null;
                $copyData['modified_by'] = 0;
                $copyData['version'] = 1;
                $copyData['hits'] = 0;
                $copyData['last_visit'] = null;
                $copyData['checked_out'] = null;
                $copyData['checked_out_time'] = null;
                $copyData['series_id'] = $seriesId;
                $copyData['series_order'] = $index + 2;
                $this->applyCustomScheduleRow($copyData, $row);
                JemSeriesPeriod::inherit($copyData, $source);
                if (!$this->normaliseEventDates($copyData)) {
                    throw new RuntimeException($this->getError());
                }

                $copy = $this->getTable();
                if (!$this->storeCustomSeriesEvent($copy, $copyData, $categories)) {
                    throw new RuntimeException($copy->getError());
                }
                if (!$this->_storeCategoriesSelected((int) $copy->id, $categories, !$backend, true)) {
                    throw new RuntimeException($this->getError());
                }
                if (!JemHelper::copyEventLinks($rootEventId, (int) $copy->id)) {
                    throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_SAVE_LINKS'));
                }
            }

            if ($manageTransaction) {
                $db->transactionCommit();
            }
            if ($manageTransaction) {
                Factory::getApplication()->enqueueMessage(Text::sprintf('COM_JEM_CUSTOM_SERIES_CREATED', count($schedule)), 'success');
            }
            return true;
        } catch (Throwable $error) {
            if ($manageTransaction) {
                $db->transactionRollback();
            }
            $this->setError(Text::sprintf('COM_JEM_CUSTOM_SERIES_SAVE_FAILED', $error->getMessage()));
            return false;
        }
    }

    protected function synchroniseCustomSeriesSchedule($seriesId, $sourceEventId, array $schedule, $categories, $backend, $manageTransaction = true, array $previousRoot = [])
    {
        $seriesId = (int) $seriesId;
        $sourceEventId = (int) $sourceEventId;
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('series_id') . ' = ' . $seriesId);
        $db->setQuery($query);
        $existingIds = array_map('intval', $db->loadColumn() ?: array());
        if (!$existingIds || !in_array($sourceEventId, $existingIds, true)) {
            $this->setError(Text::_('COM_JEM_CUSTOM_SERIES_ACCESS_ERROR'));
            return false;
        }
        $submittedIds = array_values(array_filter(array_map(static function ($row) {
            return (int) ($row['event_id'] ?? 0);
        }, $schedule)));
        sort($existingIds);
        sort($submittedIds);
        if ($submittedIds !== $existingIds) {
            $this->setError(Text::_('COM_JEM_CUSTOM_DATES_INVALID'));
            return false;
        }

        $source = $this->getTable();
        $source->load($sourceEventId);
        $sourceData = $source->getProperties(1);

        try {
            if ($manageTransaction) {
                $db->transactionStart();
            }
            foreach ($schedule as $index => $row) {
                $eventId = (int) $row['event_id'];
                if ($eventId && !in_array($eventId, $existingIds, true)) {
                    throw new RuntimeException(Text::_('COM_JEM_CUSTOM_SERIES_ACCESS_ERROR'));
                }

                $event = $this->getTable();
                if ($eventId) {
                    $event->load($eventId);
                    if (!$this->canEditCustomSeriesOccurrence($event, $backend)) {
                        throw new RuntimeException(Text::_('COM_JEM_RECURRENCE_CHANGE_PERMISSION'));
                    }
                    $eventData = $event->getProperties(1);
                } else {
                    $eventData = $this->newCustomOccurrence($sourceData);
                    $eventData['alias'] = rtrim((string) $sourceData['alias'], '-') . '-series-' . ($index + 1) . '-' . time();
                    $eventData['created'] = Factory::getDate()->toSql();
                    $eventData['modified'] = null;
                    $eventData['modified_by'] = 0;
                    $eventData['hits'] = 0;
                    $eventData['last_visit'] = null;
                    $eventData['checked_out'] = null;
                    $eventData['checked_out_time'] = null;
                }
                $eventData['series_id'] = $seriesId;
                $eventData['series_order'] = $index + 1;
                $policy = JemSeriesInheritance::policy($eventData);
                if ($eventId === $sourceEventId || $policy['inherit']) {
                    $ownTimes = array_intersect_key($eventData, array_flip(['times', 'endtimes']));
                    $this->applyCustomScheduleRow($eventData, $row);
                    if ($eventId !== $sourceEventId) {
                        JemSeriesPeriod::inherit($eventData, $sourceData, $previousRoot, $eventId ? $event->getProperties() : []);
                    }
                    if ($eventId !== $sourceEventId && in_array('times', $policy['overrides'], true)) {
                        $eventData = array_replace($eventData, $ownTimes);
                    }
                }
                if (!$backend && !$this->protectFrontendFeaturedData($eventData, $categories)) {
                    throw new RuntimeException($this->getError());
                }
                if (!$this->normaliseEventDates($eventData) || !$this->storeCustomSeriesEvent($event, $eventData, $categories)) {
                    throw new RuntimeException($event->getError() ?: $this->getError());
                }
                if (!$eventId && !$this->_storeCategoriesSelected((int) $event->id, $categories, !$backend, true)) {
                    throw new RuntimeException($this->getError());
                }
                if (!$eventId && !JemHelper::copyEventLinks($sourceEventId, (int) $event->id)) {
                    throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_SAVE_LINKS'));
                }
            }
            if ($manageTransaction) {
                $db->transactionCommit();
            }
            if ($manageTransaction) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_CUSTOM_SERIES_SCHEDULE_UPDATED'), 'success');
            }
            return true;
        } catch (Throwable $error) {
            if ($manageTransaction) {
                $db->transactionRollback();
            }
            $this->setError(Text::sprintf('COM_JEM_CUSTOM_SERIES_SAVE_FAILED', $error->getMessage()));
            return false;
        }
    }

    protected function propagateCustomSeriesFields($seriesId, $sourceEventId, array $data, $categories, $backend, array $sourceBefore = [])
    {
        $allowed = array(
            'title', 'published', 'event_status', 'ticket_availability', 'locid', 'timezone_mode', 'timezone', 'introtext', 'fulltext', 'article_id',
            'online_meeting_url', 'online_meeting_label', 'meta_keywords', 'meta_description',
            'datimage', 'fullimage', 'image_path', 'image_metadata', 'fullimage_layout', 'registra', 'registra_from', 'registra_until',
            'unregistra', 'unregistra_until', 'reginvitedonly', 'maxplaces', 'minbookeduser',
            'maxbookeduser', 'reservedplaces', 'waitinglist', 'requestanswer', 'seriesbooking',
            'singlebooking', 'contactid', 'access', 'featured', 'language', 'type_id', 'age_level_id', 'attribs',
            'custom1', 'custom2', 'custom3', 'custom4', 'custom5', 'custom6', 'custom7',
            'custom8', 'custom9', 'custom10'
        );
        // The schedule step already resolved the three deadlines for each individual date.
        $shared = array_intersect_key($data, array_flip(array_diff($allowed, JemSeriesPeriod::FIELDS)));
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('series_id') . ' = ' . (int) $seriesId)
            ->where($db->quoteName('id') . ' <> ' . (int) $sourceEventId);
        $db->setQuery($query);

        foreach (array_map('intval', $db->loadColumn() ?: array()) as $eventId) {
            $event = $this->getTable();
            if (!$event->load($eventId)) {
                continue;
            }
            if (!$this->canEditCustomSeriesOccurrence($event, $backend)) {
                $this->setError(Text::_('COM_JEM_RECURRENCE_CHANGE_PERMISSION'));
                return false;
            }
            $stored = $event->getProperties(1);
            $stored['cats'] = $this->getEventCategoryIds($eventId);
            $shared['cats'] = $categories;
            $eventData = JemSeriesInheritance::propagate($stored, $sourceBefore, $shared);
            if (!JemSeriesInheritance::policy($eventData)['inherit']) {
                continue;
            }
            $eventCategories = $this->normaliseEventCategoryIds($eventData['cats']);
            if (($backend && !$this->protectBackendEventAclData($eventData, $eventCategories, false, ''))
                || (!$backend && !$this->protectFrontendFeaturedData($eventData, $eventCategories))) {
                return false;
            }
            if (!$this->normaliseEventDates($eventData) || !$this->storeCustomSeriesEvent($event, $eventData, $categories)) {
                $this->setError($event->getError() ?: $this->getError());
                return false;
            }
            if (!$this->_storeCategoriesSelected($eventId, $eventCategories, !$backend, false)) {
                return false;
            }
            if (isset($data['event_links']) && !$this->saveLinks($eventId, $data['event_links'])) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_SAVE_LINKS'));

                return false;
            }
        }

        $seriesUpdate = (object) array(
            'id' => (int) $seriesId,
            'title' => (string) ($data['title'] ?? ''),
            'modified' => Factory::getDate()->toSql(),
            'modified_by' => (int) Factory::getApplication()->getIdentity()->id,
        );
        $db->updateObject('#__jem_event_series', $seriesUpdate, 'id');
        Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_CUSTOM_SERIES_ALL_UPDATED'), 'success');

        return true;
    }

    protected function canEditCustomSeriesOccurrence($event, $backend)
    {
        return $backend && JemHelperBackend::can('event', 'edit', $event);
    }

    /**
     * Load the fields needed to determine and safely relocate an event image folder.
     *
     * @param   integer  $eventId  Event id.
     *
     * @return  array
     */
    protected function getEventImageStorageData($eventId)
    {
        $eventId = (int) $eventId;

        if ($eventId <= 0) {
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $fields = array('id', 'alias', 'dates', 'created', 'locid', 'type_id', 'datimage', 'fullimage', 'image_path', 'article_id', 'attribs');
        $query = $db->getQuery(true)
            ->select($db->quoteName($fields))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' = ' . $eventId);

        try {
            $db->setQuery($query);
            $event = (array) $db->loadAssoc();
        } catch (Throwable $e) {
            return array();
        }

        if (!$event) {
            return array();
        }

        $event['cats'] = $this->getEventCategoryIds($eventId);
        $event['image_path'] = JemEventImagePath::normaliseRelativeFolder($event['image_path'] ?? '');

        return $event;
    }

    /**
     * Return the ordered category ids assigned to an event.
     *
     * @param   integer  $eventId  Event id.
     *
     * @return  array
     */
    protected function getEventCategoryIds($eventId)
    {
        $eventId = (int) $eventId;

        if ($eventId <= 0) {
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('catid'))
            ->from($db->quoteName('#__jem_cats_event_relations'))
            ->where($db->quoteName('itemid') . ' = ' . $eventId)
            ->order($db->quoteName('ordering') . ' ASC, ' . $db->quoteName('catid') . ' ASC');

        try {
            $db->setQuery($query);

            return array_map('intval', (array) $db->loadColumn());
        } catch (Throwable $e) {
            return array();
        }
    }

    /**
     * Load the stored Event properties which define its ACL context.
     *
     * @param   integer  $eventId  Event id.
     *
     * @return object|null
     */
    protected function getStoredEventAclRecord($eventId)
    {
        $eventId = (int) $eventId;

        if ($eventId < 1) {
            return null;
        }

        $table = $this->getTable();

        if (!$table->load($eventId)) {
            return null;
        }

        return (object) array(
            'id'           => $eventId,
            'created_by'   => (int) ($table->created_by ?? 0),
            'created'      => $table->created ?? null,
            'published'    => (int) ($table->published ?? 0),
            'featured'     => (int) ($table->featured ?? 0),
            'ordering'     => $table->ordering ?? null,
            'publish_up'   => $table->publish_up ?? null,
            'publish_down' => $table->publish_down ?? null,
            'cats'         => $this->getEventCategoryIds($eventId),
        );
    }

    /**
     * Re-authorize backend Event data against its stored ACL context.
     *
     * Submitted categories describe the requested mutation. They authorize a
     * new Event or copy, but they must never narrow the authorization context
     * of an existing Event.
     *
     * @param   array    $data        Submitted Event data, updated in place.
     * @param   array    $categories  Normalized submitted category ids.
     * @param   boolean  $new         True for a new Event.
     * @param   string   $task        Current controller task.
     *
     * @return boolean
     */
    protected function protectBackendEventAclData(array &$data, array $categories, $new, $task)
    {
        $isCopy = $task === 'save2copy';
        $createsNewRecord = $new || $isCopy;
        $storedEvent = null;
        $storedCategories = array();

        if ($createsNewRecord) {
            if (!JemHelperBackend::canEventCategories('create', $categories)) {
                $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));

                return false;
            }
        } else {
            $storedEvent = $this->getStoredEventAclRecord((int) ($data['id'] ?? 0));

            if ($storedEvent === null || !JemHelperBackend::can('event', 'edit', $storedEvent)) {
                $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));

                return false;
            }

            $storedCategories = $storedEvent->cats;
            $addedCategories = array_values(array_diff($categories, $storedCategories));

            if ($addedCategories && !JemHelperBackend::canEventCategories('create', $addedCategories)) {
                $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));

                return false;
            }
        }

        $authorizationCategories = $createsNewRecord ? $categories : $storedCategories;
        $canEditState = JemHelperBackend::canEventCategories(
            'edit.state',
            $authorizationCategories,
            $storedEvent
        );
        $categoriesChanged = !$createsNewRecord
            && (array_values(array_diff($storedCategories, $categories)) !== array()
                || array_values(array_diff($categories, $storedCategories)) !== array());

        if (!$createsNewRecord && (int) $storedEvent->published !== 0 && $categoriesChanged && !$canEditState) {
            $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));

            return false;
        }

        if (!$canEditState) {
            if ($createsNewRecord) {
                $data['published'] = 0;
                $data['featured'] = 0;
                unset($data['ordering'], $data['publish_up'], $data['publish_down']);
            } else {
                foreach (array('published', 'featured', 'ordering', 'publish_up', 'publish_down') as $field) {
                    $data[$field] = $storedEvent->$field;
                }
            }
        }

        if (!JemHelperBackend::can('event', 'edit.created')) {
            if ($createsNewRecord) {
                unset($data['created_by'], $data['created']);
            } else {
                $data['created_by'] = $storedEvent->created_by;
                $data['created'] = $storedEvent->created;
            }
        }

        return true;
    }

    /**
     * Normalize category ids received from an event form.
     *
     * @param   mixed  $categories  Submitted category ids.
     *
     * @return  array
     */
    protected function normaliseEventCategoryIds($categories)
    {
        $categories = is_array($categories)
            ? $categories
            : preg_split('/\s*,\s*/', (string) $categories, -1, PREG_SPLIT_NO_EMPTY);
        $categories = array_map('intval', $categories ?: array());

        return array_values(array_unique(array_filter($categories, static function ($categoryId) {
            return $categoryId > 0;
        })));
    }

    /**
     * Validate submitted category ids against the categories available to the actor.
     *
     * @param   array    $categories  Submitted category ids.
     * @param   boolean  $backend     True for administrator requests.
     * @param   boolean  $new         True when creating an event.
     * @param   integer  $eventId     Stored event id for an edit.
     *
     * @return  boolean
     */
    protected function validateEventCategoryIds(array $categories, $backend, $new, $eventId = 0)
    {
        if ($backend) {
            $allowedCategories = JemCategories::getCategoriesTree();
            $allowedIds = array();

            foreach ($allowedCategories as $category) {
                if (isset($category->id)) {
                    $allowedIds[] = (int) $category->id;
                }
            }
        } else {
            $user = JemFactory::getUser();
            // Existing associations are not new category assignments. Only
            // newly added categories need Create; unchanged hidden ones survive.
            if (!$new) {
                $categories = array_diff($categories, $this->getEventCategoryIds($eventId));
            }

            $allowedCategories = $user->getJemCategories('add', 'event');
            $allowedIds = array_map('intval', array_keys((array) $allowedCategories));
        }

        return empty(array_diff($categories, array_unique($allowedIds)));
    }

    /**
     * Reconcile stored event images with the folder calculated after saving.
     *
     * @param   integer  $eventId            Event id.
     * @param   array    $previousImageEvent Previous event image state.
     *
     * @return  boolean
     */
    protected function syncEventImageFolder($eventId, array $previousImageEvent = array())
    {
        $eventId = (int) $eventId;

        if ($eventId <= 0 || !JemEventImagePath::isSubfoldersEnabled()) {
            return true;
        }

        $eventData = $this->getEventImageStorageData($eventId);

        if (!$eventData) {
            return true;
        }

        $currentFolder = JemEventImagePath::normaliseRelativeFolder($eventData['image_path'] ?? '');
        $sourceFolder = JemEventImagePath::normaliseRelativeFolder($previousImageEvent['image_path'] ?? $currentFolder);
        $targetFolder = JemEventImagePath::configuredFolderFromEvent($eventData);

        if ($sourceFolder === $targetFolder && $currentFolder === $targetFolder) {
            return true;
        }

        if ($this->usesSharedCategoryDefaultImage($eventData) && $currentFolder === '' && $sourceFolder === '') {
            return true;
        }

        $images = array_unique(array_filter(array(
            (string) ($eventData['datimage'] ?? ''),
            (string) ($eventData['fullimage'] ?? '')
        )));
        $settings = JemHelper::config();

        foreach ($images as $image) {
            $move = !$this->isEventImageUsedOutsideEvent($eventId, $sourceFolder, $image)
                && !$this->isEventImageReferencedByContent($sourceFolder, $image, (int) ($eventData['article_id'] ?? 0));

            if (!JemEventImagePath::relocateEventImages($sourceFolder, $targetFolder, array($image), $settings, $move)) {
                $this->setError(Text::_('COM_JEM_UPLOAD_FAILED'));

                return false;
            }
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $update = (object) array('id' => $eventId, 'image_path' => $targetFolder);

        try {
            $db->updateObject('#__jem_events', $update, 'id');
        } catch (Throwable $e) {
            $this->setError($e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Apply the first configured category image to a new event.
     *
     * @param   array          $data        Event data.
     * @param   array|string   $categories  Selected category ids.
     * @param   boolean        $new         Whether this is a new event.
     *
     * @return  boolean
     */
    protected function applyCategoryDefaultEventImage(array &$data, $categories, $new)
    {
        if (!$new || !empty($data['datimage']) || empty($categories) || !is_array($categories)) {
            return true;
        }

        // A selected or camera-generated upload is the event image. Do not copy
        // a category default that would immediately be replaced during store().
        $jinput = Factory::getApplication()->input;
        $pendingImage = $jinput->files->get('userfile', array(), 'array');
        if (empty($pendingImage)) {
            $formFiles = $jinput->files->get('jform', array(), 'array');
            $pendingImage = $formFiles['userfile'] ?? array();
        }
        if (!empty($pendingImage['name'])) {
            return true;
        }

        $catIds = array_values(array_filter(array_map('intval', $categories)));

        if (!$catIds) {
            return true;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName(array('id', 'image', 'image_path', 'image_metadata', 'event_image_default_storage')))
            ->from($db->quoteName('#__jem_categories'))
            ->whereIn($db->quoteName('id'), $catIds)
            ->where($db->quoteName('image_as_default') . ' = 1')
            ->where($db->quoteName('image') . ' != ' . $db->quote(''));

        try {
            $db->setQuery($query);
            $catImageMap = $db->loadObjectList('id');
        } catch (Throwable $e) {
            // The updater can temporarily run before the new category column exists.
            return true;
        }

        foreach ($catIds as $catId) {
            if (!isset($catImageMap[$catId])) {
                continue;
            }

            $category = $catImageMap[$catId];
            $sourceFilename = File::makeSafe((string) $category->image);

            if ($sourceFilename === '') {
                continue;
            }

            $targetFilename = 'category_' . $sourceFilename;
            $storage = (string) ($category->event_image_default_storage ?? 'shared_root');
            $targetFolder = $storage === 'event_folder'
                ? JemEventImagePath::normaliseRelativeFolder($data['image_path'] ?? JemEventImagePath::configuredFolderFromEvent($data))
                : '';

            if (!$this->copyCategoryDefaultImage(
                $sourceFilename,
                $targetFilename,
                $targetFolder,
                (string) ($category->image_path ?? '')
            )) {
                return false;
            }

            $data['datimage'] = $targetFilename;
            $data['image_path'] = $targetFolder;
            JemImageMetadata::inheritCategory($data, $category);

            return true;
        }

        return true;
    }

    protected function copyCategoryDefaultImage(
        $sourceFilename,
        $targetFilename,
        $targetFolder,
        $sourceFolder = ''
    )
    {
        $sourceFilename = File::makeSafe((string) $sourceFilename);
        $targetFilename = File::makeSafe((string) $targetFilename);
        $targetFolder = JemEventImagePath::normaliseRelativeFolder($targetFolder);
        $sourceFolder = JemCategoryImagePath::normaliseRelativeFolder($sourceFolder);

        if ($sourceFilename === '' || $targetFilename === '') {
            return true;
        }

        $source = Path::clean(JPATH_SITE . '/' . JemCategoryImagePath::imagePath($sourceFolder, $sourceFilename));

        if (!File::exists($source)) {
            return true;
        }

        if (!JemEventImagePath::ensureEventFolders($targetFolder)) {
            $this->setError(Text::_('COM_JEM_UPLOAD_FAILED'));

            return false;
        }

        $target = Path::clean(JemEventImagePath::absoluteImageFolder($targetFolder) . $targetFilename);
        $thumbnail = Path::clean(JemEventImagePath::absoluteThumbFolder($targetFolder) . $targetFilename);
        $basePath = Path::clean(JPATH_SITE . '/' . JemEventImagePath::BASE);

        if (!JemEventImagePath::isInsideBase($target, $basePath)) {
            $this->setError(Text::_('COM_JEM_UPLOAD_FAILED'));

            return false;
        }

        if (!File::exists($target) && !JemImage::copyForProfile(
            $source,
            $target,
            $thumbnail,
            JemHelper::config(),
            JemImageProfilePolicy::EVENT_INTRO
        )) {
            $this->setError(Text::_('COM_JEM_UPLOAD_FAILED'));

            return false;
        }

        return true;
    }

    protected function usesSharedCategoryDefaultImage(array $eventData)
    {
        $datimage = File::makeSafe((string) ($eventData['datimage'] ?? ''));
        $fullimage = File::makeSafe((string) ($eventData['fullimage'] ?? ''));
        $folder = JemEventImagePath::normaliseRelativeFolder($eventData['image_path'] ?? '');

        return $folder === '' && $fullimage === '' && strpos($datimage, 'category_') === 0;
    }

    protected function isEventImageUsedOutsideEvent($eventId, $folder, $filename)
    {
        $eventId = (int) $eventId;
        $folder = JemEventImagePath::normaliseRelativeFolder($folder);
        $filename = File::makeSafe((string) $filename);

        if ($filename === '') {
            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' != ' . $eventId)
            ->where($db->quoteName('image_path') . ' = ' . $db->quote($folder))
            ->where('(' . $db->quoteName('datimage') . ' = ' . $db->quote($filename)
                . ' OR ' . $db->quoteName('fullimage') . ' = ' . $db->quote($filename) . ')');

        try {
            $db->setQuery($query);

            return (int) $db->loadResult() > 0;
        } catch (Throwable $e) {
            return true;
        }
    }

    protected function isEventImageReferencedByContent($folder, $filename, $associatedArticleId = 0)
    {
        $filename = File::makeSafe((string) $filename);

        if ($filename === '') {
            return false;
        }

        $path = JemEventImagePath::imagePath($folder, $filename);

        if ($path === '') {
            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('state') . ' != -2')
            ->where($db->quoteName('images') . ' LIKE ' . $db->quote('%' . $db->escape($path, true) . '%', false));

        $associatedArticleId = (int) $associatedArticleId;
        if ($associatedArticleId > 0) {
            $query->where($db->quoteName('id') . ' != ' . $associatedArticleId);
        }

        try {
            $db->setQuery($query);

            return (int) $db->loadResult() > 0;
        } catch (Throwable $e) {
            return true;
        }
    }

    /**
     * Create and associate an unpublished Joomla article when requested.
     *
     * @param   integer       $eventId     Event id.
     * @param   array         $eventData   Event data being saved.
     * @param   array|string  $categories  Selected JEM category ids.
     * @param   integer       $mode        0 disabled, 1 manual create, 2 category auto.
     * @param   boolean       $new         True when saving a new event.
     * @param   integer       $targetId    Selected Joomla category id.
     *
     * @return  boolean
     */
    protected function createAssociatedArticleIfRequested($eventId, array $eventData, $categories, $mode, $new, $targetId = 0)
    {
        $eventId = (int) $eventId;
        $mode    = (int) $mode;
        $targetId = (int) $targetId;

        if ($eventId <= 0 || $mode === 0 || !empty($eventData['article_id'])) {
            return true;
        }

        $articleCategoryId = $this->resolveAssociatedArticleCategory($categories, $mode, $new, $targetId);

        if (!$articleCategoryId) {
            return !$this->eventUsesAssociatedArticleAsContent($eventData);
        }

        $user = Factory::getApplication()->getIdentity();

        if (!$user->authorise('core.create', 'com_content.category.' . $articleCategoryId) && !$user->authorise('core.create', 'com_content')) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_NO_PERMISSION'), 'warning');

            return true;
        }

        $eventData = $this->prepareAssociatedArticleEventData($eventData, $eventId);
        $existingArticleId = $this->findAssociatedContentArticle($eventData, $articleCategoryId, $eventId);

        if ($existingArticleId) {
            $article = (object) array(
                'id'         => $eventId,
                'article_id' => $existingArticleId
            );

            Factory::getContainer()->get('DatabaseDriver')->updateObject('#__jem_events', $article, 'id');

            return true;
        }

        $articleId = $this->createAssociatedContentArticle($eventData, $articleCategoryId, $eventId);

        if (!$articleId) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_FAILED'), 'warning');

            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        // Only a newly generated article opts in automatically. Linking an
        // existing article (including alias matches above) must remain read-only.
        $articleAttribs = new Registry($eventData['attribs'] ?? array());
        $articleAttribs->set('article_sync_mode', 'settings');
        $article = (object) array(
            'id'         => $eventId,
            'article_id' => $articleId,
            'attribs'    => $articleAttribs->toString()
        );

        $db->updateObject('#__jem_events', $article, 'id');
        $this->applyRecurringAssociatedArticleMode($eventId, $articleId, $eventData, $articleCategoryId);
        Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATED'), 'message');
        $this->setAssociatedArticleCreationState($articleId, $eventData);

        return true;
    }

    /**
     * Validate and normalise event dates without accepting PHP date rollover.
     *
     * Joomla's calendar field returns a canonical date with an optional time
     * part after applying the local display format. JEM stores only the date.
     * Empty values remain empty because JEM supports open-date events.
     *
     * @param   array  &$data  Event data to validate and normalise.
     *
     * @return  boolean
     */
    protected function normaliseEventDates(array &$data)
    {
        $fields = array(
            'dates'                 => 'COM_JEM_STARTDATE',
            'enddates'              => 'COM_JEM_ENDDATE',
            'recurrence_limit_date' => 'COM_JEM_RECURRENCE_COUNTER',
        );

        foreach ($fields as $field => $labelKey) {
            if (!array_key_exists($field, $data) || $data[$field] === null || trim((string) $data[$field]) === '') {
                continue;
            }

            $value = trim((string) $data[$field]);
            $format = strlen($value) === 19 ? 'Y-m-d H:i:s' : 'Y-m-d';

            if (!JemHelper::isValidCalendarDate($value, $format)) {
                $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_INVALID_DATE', Text::_($labelKey)));

                return false;
            }

            $data[$field] = substr($value, 0, 10);
        }

        return true;
    }

    /**
     * Prevent event scheduling on configured blocking Special Days.
     */
    protected function validateSpecialDayEventDates(array $data)
    {
        require_once JPATH_SITE . '/components/com_jem/classes/specialdaypublication.class.php';
        $error = (new JemSpecialDayPublication())->error($data);
        if ($error === '') {
            return true;
        }

        $this->setError($error);

        return false;
    }

    /**
     * Prevent publishing existing events on configured blocking Special Days.
     *
     * @param   array  $pks  Event ids being published.
     *
     * @return  boolean
     */
    protected function validateSpecialDayPublishEvents($pks)
    {
        $pks = array_values(array_filter(array_map('intval', (array) $pks)));

        if (!$pks) {
            return true;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName(array('id', 'title', 'dates', 'enddates')))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' IN (' . implode(',', $pks) . ')');

        try {
            $db->setQuery($query);
            $events = $db->loadAssocList() ?: array();
        } catch (RuntimeException $e) {
            $this->setError($e->getMessage());

            return false;
        }

        foreach ($events as $event) {
            $event['published'] = 1;

            if (!$this->validateSpecialDayEventDates($event)) {
                $title = trim((string) ($event['title'] ?? ''));
                $prefix = $title !== '' ? $title . ' [ID:' . (int) $event['id'] . ']: ' : '[ID:' . (int) $event['id'] . ']: ';
                $this->setError($prefix . $this->getError());
                Factory::getApplication()->enqueueMessage(
                    htmlspecialchars((string) $this->getError(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    'error'
                );

                return false;
            }
        }

        return true;
    }

    /**
     * Store controller-facing state for a newly created associated article.
     *
     * @param   integer  $articleId  Created article id.
     * @param   array    $eventData  Event data being saved.
     *
     * @return  void
     */
    protected function setAssociatedArticleCreationState($articleId, array $eventData)
    {
        $articleId = (int) $articleId;

        if ($articleId <= 0 || !$this->eventUsesAssociatedArticleAsContent($eventData)) {
            return;
        }

        $globalAttribs = JemHelper::globalattribs();
        $createAction = (string) $globalAttribs->get('event_article_content_create_action', 'copy_description');
        $description = trim(strip_tags((string) ($eventData['introtext'] ?? '') . ' ' . (string) ($eventData['fulltext'] ?? '')));

        $this->setState('event.article_content_article_id', $articleId);
        $this->setState('event.article_content_create_action', $createAction);
        $this->setState('event.article_content_empty', $description === '');
        $this->setState('event.article_content_edit_url', 'index.php?option=com_content&task=article.edit&id=' . $articleId);
    }

    /**
     * Complete article creation data with the event values saved in the database.
     *
     * @param   array    $eventData  Event form data.
     * @param   integer  $eventId    Event id.
     *
     * @return  array
     */
    protected function prepareAssociatedArticleEventData(array $eventData, $eventId)
    {
        $eventId = (int) $eventId;

        if ($eventId <= 0) {
            return $eventData;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName(array('title', 'dates', 'times', 'enddates', 'endtimes', 'publish_up', 'publish_down', 'language', 'introtext', 'fulltext', 'attribs', 'datimage', 'fullimage', 'image_path')))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' = ' . $eventId);

        try {
            $db->setQuery($query);
            $savedEvent = (array) $db->loadAssoc();
        } catch (Throwable $e) {
            return $eventData;
        }

        if (empty($savedEvent)) {
            return $eventData;
        }

        foreach ($savedEvent as $field => $value) {
            if (!array_key_exists($field, $eventData) || $eventData[$field] === '' || $eventData[$field] === null) {
                $eventData[$field] = $value;
            }
        }

        return $eventData;
    }

    /**
     * Resolve the Joomla category that may receive the associated article.
     *
     * @param   array|string  $categories  Selected JEM category ids.
     * @param   integer       $mode        1 manual create, 2 category auto.
     * @param   boolean       $new         True when saving a new event.
     * @param   integer       $targetId    Selected Joomla category id.
     *
     * @return  integer
     */
    protected function resolveAssociatedArticleCategory($categories, $mode, $new, $targetId = 0)
    {
        $mode = (int) $mode;
        $targetId = (int) $targetId;
        $associations = $this->getAssociatedArticleCategoryOptions($categories);

        if ($mode === 2) {
            $autoConfigured = array_filter($associations, static function ($category) {
                return (int) $category->article_create_mode === 1;
            });
            $auto = array_filter($associations, static function ($category) {
                return (int) $category->article_create_mode === 1 && (int) $category->article_category_id > 0;
            });

            if ($autoConfigured && !$auto) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_NO_CATEGORY'), 'warning');

                return 0;
            }

            if (!$autoConfigured) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_AUTO_NOT_ENABLED'), 'warning');

                return 0;
            }

            return $this->resolveAssociatedArticleCategoryFromCandidates($auto, $targetId, true);
        }

        if ($mode === 1) {
            $manualConfigured = array_filter($associations, static function ($category) {
                return (int) $category->article_create_mode === 2;
            });
            $manual = array_filter($associations, static function ($category) {
                return (int) $category->article_create_mode === 2 && (int) $category->article_category_id > 0;
            });

            if ($manual) {
                return $this->resolveAssociatedArticleCategoryFromCandidates($manual, $targetId, false);
            }

            if (!$targetId) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_SELECT_CATEGORY'), 'warning');

                return 0;
            }

            if (!$this->contentCategoryExists($targetId)) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_SELECT_CATEGORY'), 'warning');

                return 0;
            }

            return $targetId;
        }

        return 0;
    }

    /**
     * Resolve one Joomla category from the selected JEM category associations.
     *
     * @param   array    $candidates  Candidate JEM categories.
     * @param   integer  $targetId    Selected Joomla category id.
     * @param   boolean  $auto        True when resolving automatic creation.
     *
     * @return  integer
     */
    protected function resolveAssociatedArticleCategoryFromCandidates(array $candidates, $targetId, $auto)
    {
        $articleCategoryIds = array_values(array_unique(array_map('intval', array_column($candidates, 'article_category_id'))));

        if (!$articleCategoryIds) {
            if (!$auto) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_NO_CATEGORY'), 'warning');
            }

            return 0;
        }

        if (count($articleCategoryIds) === 1) {
            return (int) $articleCategoryIds[0];
        }

        if ($targetId && in_array((int) $targetId, $articleCategoryIds, true)) {
            return (int) $targetId;
        }

        Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_SELECT_ASSOCIATION'), 'warning');

        return 0;
    }

    /**
     * Get selected JEM categories with their associated Joomla categories.
     *
     * @param   array|string  $categories  Selected JEM category ids.
     *
     * @return  array
     */
    protected function getAssociatedArticleCategoryOptions($categories)
    {
        if (is_string($categories)) {
            $categories = explode(',', $categories);
        }

        if (!is_array($categories)) {
            return array();
        }

        $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categories))));

        if (!$categoryIds) {
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array(
                $db->quoteName('id'),
                $db->quoteName('article_category_id'),
                $db->quoteName('article_create_mode')
            ))
            ->from($db->quoteName('#__jem_categories'))
            ->where($db->quoteName('id') . ' IN (' . implode(',', $categoryIds) . ')');

        try {
            $db->setQuery($query);
            $categoryMap = $db->loadObjectList('id') ?: array();
        } catch (RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');

            return array();
        }

        $categories = array();

        foreach ($categoryIds as $categoryId) {
            if (empty($categoryMap[$categoryId])) {
                continue;
            }

            $categories[] = $categoryMap[$categoryId];
        }

        return $categories;
    }

    /**
     * Check whether a selected existing article is valid for the selected JEM categories.
     *
     * @param   integer       $articleId   Joomla article id.
     * @param   array|string  $categories  Selected JEM category ids.
     *
     * @return  boolean
     */
    protected function validateAssociatedArticleSelection($articleId, $categories)
    {
        $articleId = (int) $articleId;

        if ($articleId <= 0) {
            return true;
        }

        $articleCategoryId = $this->getContentArticleCategoryId($articleId);

        if (!$articleCategoryId) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_CATEGORY_NOT_ALLOWED'));

            return false;
        }

        $associations = $this->getAssociatedArticleCategoryOptions($categories);
        $activeAssociations = array_filter($associations, static function ($category) {
            return (int) $category->article_create_mode !== 0 && (int) $category->article_category_id > 0;
        });
        if (!$activeAssociations) {
            return true;
        }

        $allowedCategoryIds = array_values(array_unique(array_map('intval', array_column($activeAssociations, 'article_category_id'))));

        if (!in_array($articleCategoryId, $allowedCategoryIds, true)) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_CATEGORY_NOT_ALLOWED'));

            return false;
        }

        return true;
    }

    /**
     * Get the category id of a Joomla article.
     *
     * @param   integer  $articleId  Joomla article id.
     *
     * @return  integer
     */
    protected function getContentArticleCategoryId($articleId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('catid'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = ' . (int) $articleId);

        try {
            $db->setQuery($query);

            return (int) $db->loadResult();
        } catch (RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
        }

        return 0;
    }

    /**
     * Check whether a Joomla article category exists.
     *
     * @param   integer  $categoryId  Joomla category id.
     *
     * @return  boolean
     */
    protected function contentCategoryExists($categoryId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('id') . ' = ' . (int) $categoryId)
            ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('published') . ' IN (0,1)');

        try {
            $db->setQuery($query);

            return (int) $db->loadResult() > 0;
        } catch (RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
        }

        return false;
    }

    /**
     * Find an existing Joomla article that matches the deterministic JEM alias.
     *
     * @param   array    $eventData          Event data.
     * @param   integer  $articleCategoryId  Joomla article category id.
     * @param   integer  $eventId            Event id.
     *
     * @return  integer
     */
    protected function findAssociatedContentArticle(array $eventData, $articleCategoryId, $eventId)
    {
        $eventTitle = trim((string) ($eventData['title'] ?? ''));
        $alias = $this->buildAssociatedArticleAlias($eventTitle, (int) $eventId);

        if ($alias === '') {
            return 0;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('catid') . ' = ' . (int) $articleCategoryId)
            ->where($db->quoteName('alias') . ' = ' . $db->quote($alias))
            ->where($db->quoteName('state') . ' != -2');

        try {
            $db->setQuery($query, 0, 1);

            return (int) $db->loadResult();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Create an unpublished com_content article through Joomla's content model.
     *
     * @param   array    $eventData          Event data.
     * @param   integer  $articleCategoryId  Joomla article category id.
     * @param   integer  $eventId            Event id.
     *
     * @return  integer
     */
    protected function createAssociatedContentArticle(array $eventData, $articleCategoryId, $eventId = 0, $recurrenceCounter = null)
    {
        $app = Factory::getApplication();

        try {
            $component = $app->bootComponent('com_content');
            $factory = $component->getMVCFactory();
            $model = $factory->createModel('Article', 'Administrator', array('ignore_request' => true));
        } catch (Throwable $e) {
            $this->setError($e->getMessage());

            return 0;
        }

        if (!$model) {
            return 0;
        }

        $user = $app->getIdentity();
        $eventTitle = trim((string) ($eventData['title'] ?? ''));
        $title = $this->buildAssociatedArticleTitle($eventData, $eventId, $recurrenceCounter);
        $categoryAccess = 1;
        $eventId = (int) $eventId;
        $articleText = $this->getAssociatedArticleInitialText($eventData);

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select($db->quoteName('access'))
                ->from($db->quoteName('#__categories'))
                ->where($db->quoteName('id') . ' = ' . (int) $articleCategoryId)
                ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'));
            $db->setQuery($query);
            $categoryAccess = (int) $db->loadResult() ?: 1;
        } catch (Throwable $e) {
            $categoryAccess = 1;
        }

        $articleAccess = $this->getAssociatedArticleAccess($eventData, $categoryAccess);

        $article = array(
            'id'          => 0,
            'catid'       => (int) $articleCategoryId,
            'title'       => $title,
            'alias'       => $this->buildAssociatedArticleAlias($eventTitle, $eventId),
            'introtext'   => $articleText['introtext'],
            'fulltext'    => $articleText['fulltext'],
            'state'       => 0,
            'access'      => $articleAccess,
            'language'    => !empty($eventData['language']) ? $eventData['language'] : '*',
            'created_by'  => (int) $user->id,
            'metadata'    => array(),
            'attribs'     => array()
        );
        $articleImages = $this->getAssociatedArticleInitialImages($eventData);

        if ($articleImages) {
            $article['images'] = $articleImages;
        }

        $created = $this->getAssociatedArticleCreatedDate($eventData);

        if ($created !== '') {
            $article['created'] = $created;
        }

        try {
            if (!$model->save($article)) {
                $this->setError($model->getError());

                return 0;
            }
        } catch (Throwable $e) {
            $this->setError($e->getMessage());

            return 0;
        }

        return (int) $model->getState($model->getName() . '.id');
    }

    /**
     * Resolve the access level used by newly-created associated Joomla articles.
     *
     * @param   array    $eventData       Event data.
     * @param   integer  $categoryAccess  Joomla category access level.
     *
     * @return  integer
     */
    protected function getAssociatedArticleAccess(array $eventData, $categoryAccess)
    {
        $access = (int) JemHelper::globalattribs()->get('event_associated_article_access', 0);

        if ($access <= 0) {
            return (int) $categoryAccess ?: 1;
        }

        return $access;
    }

    /**
     * Get initial Joomla article image fields for a newly-created associated article.
     *
     * @param   array  $eventData  Event data being saved.
     *
     * @return  array
     */
    protected function getAssociatedArticleInitialImages(array $eventData)
    {
        $mode = (string) JemHelper::globalattribs()->get('event_associated_article_image_mode', 'intro');

        if (!in_array($mode, array('intro', 'full', 'both'), true)) {
            return array();
        }

        $introImage = $this->getEventImagePathForArticle($eventData, 'datimage');
        $fullImage  = $this->getEventImagePathForArticle($eventData, 'fullimage');

        if ($introImage === '' && $fullImage === '') {
            return array();
        }

        if ($fullImage === '') {
            $fullImage = $introImage;
        }
        if ($introImage === '') {
            $introImage = $fullImage;
        }

        $images = array();

        if ($mode === 'intro' || $mode === 'both' || $this->getEventImagePathForArticle($eventData, 'datimage') !== '') {
            $images['image_intro'] = $introImage;
        }

        if ($mode === 'full' || $mode === 'both' || $this->getEventImagePathForArticle($eventData, 'fullimage') !== '') {
            $images['image_fulltext'] = $fullImage;
        }

        return $images;
    }

    /**
     * Convert a JEM event image value into a Joomla article image path.
     *
     * @param   array  $eventData  Event data being saved.
     *
     * @return  string
     */
    protected function getEventImagePathForArticle(array $eventData, $field = 'datimage')
    {
        $image = trim((string) ($eventData[$field] ?? ''));

        if ($image === '') {
            return '';
        }

        $image = ltrim(str_replace('\\', '/', $image), '/');

        if (strpos($image, '/') !== false) {
            return $image;
        }

        return JemEventImagePath::imagePath((string) ($eventData['image_path'] ?? ''), $image);
    }

    /**
     * Get initial Joomla article text for a newly-created associated article.
     *
     * @param   array  $eventData  Event data being saved.
     *
     * @return  array
     */
    protected function getAssociatedArticleInitialText(array $eventData)
    {
        $text = array(
            'introtext' => '',
            'fulltext'  => ''
        );

        if (!$this->eventUsesAssociatedArticleAsContent($eventData)) {
            return $text;
        }

        if ((string) JemHelper::globalattribs()->get('event_article_content_create_action', 'copy_description') !== 'copy_description') {
            return $text;
        }

        $text['introtext'] = (string) ($eventData['introtext'] ?? '');
        $text['fulltext'] = (string) ($eventData['fulltext'] ?? '');

        return $text;
    }

    /**
     * Load an existing event only when it currently uses an associated article as event content.
     *
     * @param   integer  $eventId  Event id.
     *
     * @return  array
     */
    protected function getAssociatedArticleSyncEventData($eventId)
    {
        $eventId = (int) $eventId;

        if ($eventId <= 0) {
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName(array(
                'id',
                'title',
                'alias',
                'introtext',
                'fulltext',
                'article_id',
                'meta_keywords',
                'meta_description',
                'metadata',
                'datimage',
                'fullimage',
                'image_path',
                'publish_up',
                'publish_down',
                'attribs',
                'dates',
                'times',
                'language'
            )))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' = ' . $eventId);

        try {
            $db->setQuery($query);
            $event = (array) $db->loadAssoc();
        } catch (Throwable $e) {
            return array();
        }

        if (!$event || empty($event['article_id']) || !$this->eventUsesAssociatedArticleAsContent($event)) {
            return array();
        }

        return $event;
    }

    /**
     * Store controller-facing state when an event-content article may need updating.
     *
     * @param   array    $oldEventData  Event data before save.
     * @param   array    $newEventData  Event data after save.
     * @param   integer  $eventId       Event id.
     *
     * @return  void
     */
    protected function setAssociatedArticleSyncState(array $oldEventData, array $newEventData, $eventId)
    {
        $eventId = (int) $eventId;

        if ($eventId <= 0 || empty($oldEventData['article_id'])) {
            return;
        }

        $newEventData = $this->prepareAssociatedArticleEventData($newEventData, $eventId);

        if ((int) ($newEventData['article_id'] ?? 0) !== (int) $oldEventData['article_id']
            || !$this->eventAllowsAssociatedArticleSync($newEventData)) {
            return;
        }

        $changes = $this->getAssociatedArticleSyncChanges($oldEventData, $newEventData);

        if (!$changes) {
            return;
        }

        $action = (string) JemHelper::globalattribs()->get('event_article_content_change_action', 'ask');

        if ($action === 'none') {
            return;
        }

        if ($action === 'auto') {
            if ($this->updateAssociatedArticleFromEvent($eventId, array_keys($changes))) {
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('COM_JEM_EVENT_ARTICLE_SYNC_AUTO_UPDATED', implode(', ', array_values($changes))),
                    'message'
                );
            }

            return;
        }

        $this->setState('event.article_sync_event_id', $eventId);
        $this->setState('event.article_sync_article_id', (int) $oldEventData['article_id']);
        $this->setState('event.article_sync_fields', implode(',', array_keys($changes)));
        $this->setState('event.article_sync_labels', implode(', ', array_values($changes)));
    }

    /**
     * Return event fields changed since the previous save and relevant for the associated article.
     *
     * @param   array  $oldEventData  Previous event data.
     * @param   array  $newEventData  Current event data.
     *
     * @return  array  Field => label.
     */
    protected function getAssociatedArticleSyncChanges(array $oldEventData, array $newEventData)
    {
        $fields = array(
            'title'            => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_TITLE'),
            'alias'            => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_ALIAS'),
            'introtext'        => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_INTROTEXT'),
            'fulltext'         => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_FULLTEXT'),
            'meta_keywords'    => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_METAKEYWORDS'),
            'meta_description' => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_METADESCRIPTION'),
            'datimage'         => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_IMAGE'),
            'fullimage'        => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_FULLIMAGE'),
            'image_path'       => Text::_('COM_JEM_EVENT_ARTICLE_SYNC_FIELD_IMAGE_PATH')
        );
        $changes = array();

        foreach ($fields as $field => $label) {
            $oldValue = $this->normaliseAssociatedArticleSyncValue($oldEventData[$field] ?? '');
            $newValue = $this->normaliseAssociatedArticleSyncValue($newEventData[$field] ?? '');

            if ($oldValue !== $newValue) {
                $changes[$field] = $label;
            }
        }

        return $changes;
    }

    /**
     * Normalise a field value before comparing event/article sync changes.
     *
     * @param   mixed  $value  Value.
     *
     * @return  string
     */
    protected function normaliseAssociatedArticleSyncValue($value)
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }

        return trim((string) $value);
    }

    /**
     * Update the associated Joomla article from the current JEM event fields.
     *
     * @param   integer       $eventId  Event id.
     * @param   array|string  $fields   Fields to update.
     *
     * @return  boolean
     */
    public function updateAssociatedArticleFromEvent($eventId, $fields)
    {
        $eventId = (int) $eventId;
        $eventData = $this->getAssociatedArticleSyncEventData($eventId);

        if ($eventId <= 0 || !$eventData || !$this->eventAllowsAssociatedArticleSync($eventData)) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_SYNC_NOT_AVAILABLE'));

            return false;
        }

        if (is_string($fields)) {
            $fields = explode(',', $fields);
        }

        $fields = array_values(array_unique(array_filter(array_map('trim', (array) $fields))));
        $allowed = array('title', 'alias', 'introtext', 'fulltext', 'meta_keywords', 'meta_description', 'datimage', 'fullimage', 'image_path');
        $fields = array_values(array_intersect($fields, $allowed));

        if (!$fields) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_SYNC_NOT_AVAILABLE'));

            return false;
        }

        $articleId = (int) $eventData['article_id'];
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = ' . $articleId)
            ->where($db->quoteName('state') . ' != -2');

        try {
            $db->setQuery($query);
            $article = (object) $db->loadAssoc();
        } catch (Throwable $e) {
            $this->setError($e->getMessage());

            return false;
        }

        if (empty($article->id)) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_SYNC_NOT_AVAILABLE'));

            return false;
        }

        $user = Factory::getApplication()->getIdentity();
        $articleAsset = 'com_content.article.' . (int) $article->id;
        $canEditArticle = $user->authorise('core.edit', $articleAsset)
            || ($user->authorise('core.edit.own', $articleAsset)
                && (int) $article->created_by === (int) $user->id);

        if ((int) $user->id < 1 || $user->get('guest', 0) || !$canEditArticle) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_SYNC_NO_PERMISSION'));

            return false;
        }

        if ((int) ($article->checked_out ?? 0) > 0
            && (int) $article->checked_out !== (int) $user->id) {
            $this->setError(Text::_('JLIB_APPLICATION_ERROR_CHECKIN_USER_MISMATCH'));

            return false;
        }

        // Content synchronisation must never publish, unpublish, reschedule, move,
        // reassign, or mutate business fields outside the explicit allowlist below.
        // Audit metadata is updated separately after the content changes are built.
        $update = (object) array('id' => $articleId);

        if (in_array('title', $fields, true)) {
            $titleData = array_replace($eventData, ['_jem_article_language' => (string) ($article->language ?? '*')]);
            $update->title = $this->buildAssociatedArticleTitle($titleData, $eventId);
        }

        if (in_array('alias', $fields, true)) {
            $update->alias = $this->buildAssociatedArticleAlias((string) ($eventData['title'] ?? ''), $eventId);
        }

        if (in_array('introtext', $fields, true)) {
            $update->introtext = (string) ($eventData['introtext'] ?? '');
        }

        if (in_array('fulltext', $fields, true)) {
            $update->fulltext = (string) ($eventData['fulltext'] ?? '');
        }

        if (in_array('meta_keywords', $fields, true)) {
            $update->metakey = (string) ($eventData['meta_keywords'] ?? '');
        }

        if (in_array('meta_description', $fields, true)) {
            $update->metadesc = (string) ($eventData['meta_description'] ?? '');
        }

        if (array_intersect(array('datimage', 'fullimage', 'image_path'), $fields)) {
            $update->images = $this->mergeAssociatedArticleImagesFromEvent((string) ($article->images ?? ''), $eventData);
        }

        $update->modified = Factory::getDate()->toSql();
        $update->modified_by = (int) $user->id;

        try {
            $db->updateObject('#__content', $update, 'id');
        } catch (Throwable $e) {
            $this->setError($e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Merge the event image into the Joomla article image JSON.
     *
     * @param   string  $articleImages  Current article images JSON.
     * @param   array   $eventData      Event data.
     *
     * @return  string
     */
    protected function mergeAssociatedArticleImagesFromEvent($articleImages, array $eventData)
    {
        $images = json_decode((string) $articleImages, true);

        if (!is_array($images)) {
            $images = array();
        }

        $mode = (string) JemHelper::globalattribs()->get('event_associated_article_image_mode', 'intro');
        $introImage = $this->getEventImagePathForArticle($eventData, 'datimage');
        $fullImage  = $this->getEventImagePathForArticle($eventData, 'fullimage');

        if ($fullImage === '') {
            $fullImage = $introImage;
        }
        if ($introImage === '') {
            $introImage = $fullImage;
        }

        if ($mode === 'intro' || $mode === 'both' || $this->getEventImagePathForArticle($eventData, 'datimage') !== '') {
            $images['image_intro'] = $introImage;
        }

        if ($mode === 'full' || $mode === 'both' || $this->getEventImagePathForArticle($eventData, 'fullimage') !== '') {
            $images['image_fulltext'] = $fullImage;
        }

        return json_encode($images);
    }

    /**
     * Reset write consent when the source changes. Legacy associations are read-only.
     */
    protected function normaliseAssociatedArticleSyncMode(array &$eventData, array $previous): void
    {
        $attribs = new Registry($eventData['attribs'] ?? array());
        $sameSource = !empty($eventData['article_id'])
            && (int) $eventData['article_id'] === (int) ($previous['article_id'] ?? 0)
            && $this->eventUsesAssociatedArticleAsContent($previous);

        if (!$sameSource || !$this->eventUsesAssociatedArticleAsContent($eventData)
            || $attribs->get('article_sync_mode', 'none') !== 'settings') {
            $attribs->set('article_sync_mode', 'none');
        }

        $eventData['attribs'] = $attribs->toArray();
    }

    /**
     * Reading an article is not consent to overwrite it, even with Joomla edit ACL.
     */
    protected function eventAllowsAssociatedArticleSync(array $eventData): bool
    {
        $attribs = new Registry($eventData['attribs'] ?? array());

        return $this->eventUsesAssociatedArticleAsContent($eventData)
            && $attribs->get('article_sync_mode', 'none') === 'settings'
            && (int) JemHelper::globalattribs()->get('event_use_associated_article', 1) === 1
            && JemHelper::globalattribs()->get('event_article_content_change_action', 'ask') !== 'none';
    }

    /**
     * Check whether this event opted in to use the associated article as event content.
     *
     * @param   array  $eventData  Event data being saved.
     *
     * @return  boolean
     */
    protected function eventUsesAssociatedArticleAsContent(array $eventData)
    {
        $attribs = $eventData['attribs'] ?? array();

        if ($attribs instanceof Registry) {
            return (string) $attribs->get('article_usage', 'information') === 'content';
        }

        if (is_string($attribs)) {
            $registry = new Registry();
            $registry->loadString($attribs);

            return (string) $registry->get('article_usage', 'information') === 'content';
        }

        if (is_array($attribs)) {
            return (string) ($attribs['article_usage'] ?? 'information') === 'content';
        }

        return false;
    }

    /**
     * Build the visible title for an associated Joomla article.
     *
     * @param   array    $eventData  Event data.
     * @param   integer  $eventId    Event id.
     *
     * @return  string
     */
    protected function buildAssociatedArticleTitle(array $eventData, $eventId, $recurrenceCounter = null)
    {
        $eventTitle = trim((string) ($eventData['title'] ?? ''));
        $formatKey = $recurrenceCounter === null
            ? 'event_associated_article_title_format'
            : 'event_associated_article_recurrence_title_format';
        $format = trim((string) JemHelper::globalattribs()->get($formatKey, '{title}'));

        if ($format === '') {
            $format = '{title}';
        }

        $date = trim((string) ($eventData['dates'] ?? ''));
        $time = trim((string) ($eventData['times'] ?? ''));
        $language = trim((string) ($eventData['language'] ?? ''));
        $languageCode = $language === '*' || $language === ''
            ? ''
            : strtolower(substr($language, 0, 2));
        $displayDate = str_contains($format, '{date}')
            ? $this->formatAssociatedArticleDate($date, (string) ($eventData['_jem_article_language'] ?? $language)) : $date;
        $title = str_replace(
            array('{title}', '{id}', '{date}', '{date_iso}', '{time}', '{lang}'),
            array($eventTitle, (int) $eventId, $displayDate, $date, $time, $languageCode),
            $format
        );
        if ($recurrenceCounter !== null) {
            $title = preg_replace_callback('/\{(#+)\}/', static function ($matches) use ($recurrenceCounter) {
                return str_pad((string) (int) $recurrenceCounter, strlen($matches[1]), '0', STR_PAD_LEFT);
            }, $title);
        }

        $title = trim(preg_replace('/\s+/', ' ', $title));

        return $title !== '' ? $title : $eventTitle;
    }

    /**
     * Format a calendar date for a persisted article title, independently of the editor's language.
     *
     * @param string $date Event date in database format.
     * @param string $language Destination content language; All uses the frontend default.
     * @return string Localised short date, or empty for an absent/invalid date.
     */
    protected function formatAssociatedArticleDate(string $date, string $language): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return '';
        }
        $siteLanguage = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        $key = $language . ':' . $siteLanguage;
        static $formats = [];
        if (!isset($formats[$key])) {
            $formats[$key] = 'Y-m-d';
            $factory = Factory::getContainer()->get(LanguageFactoryInterface::class);
            foreach (array_unique([$language, $siteLanguage, 'en-GB']) as $tag) {
                if (!preg_match('/^[a-z]{2,3}(?:-[a-zA-Z0-9]{2,8})+$/D', $tag)) {
                    continue;
                }
                $contentLanguage = $factory->createLanguage($tag);
                if ($contentLanguage->load('joomla', JPATH_SITE, $tag, false, false)
                    && $contentLanguage->hasKey('DATE_FORMAT_LC4')) {
                    $format = trim($contentLanguage->_('DATE_FORMAT_LC4'));
                    if ($format !== '') {
                        $formats[$key] = $format;
                        break;
                    }
                }
            }
        }
        // This is a date, not an instant: timezone conversion must never move the calendar day.
        $value = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        return $value->format($formats[$key]);
    }

    /**
     * Build a deterministic Joomla article alias for an associated event article.
     *
     * @param   string   $title    Event title.
     * @param   integer  $eventId  Event id.
     *
     * @return  string
     */
    protected function buildAssociatedArticleAlias($title, $eventId)
    {
        $alias = OutputFilter::stringURLSafe(trim((string) $title));

        if ($alias === '') {
            $alias = 'event';
        }

        $eventId = (int) $eventId;

        return $eventId > 0 ? $alias . '-' . $eventId : $alias;
    }

    /**
     * Return the created date to use for automatically generated articles.
     *
     * @param   array  $eventData  Event data.
     *
     * @return  string
     */
    protected function getAssociatedArticleCreatedDate(array $eventData)
    {
        if ((int) JemHelper::globalattribs()->get('event_associated_article_date_source', 0) !== 1) {
            return '';
        }

        $date = trim((string) ($eventData['dates'] ?? ''));

        if ($date === '') {
            return '';
        }

        $time = trim((string) ($eventData['times'] ?? ''));

        if ($time === '') {
            $time = '00:00:00';
        } elseif (preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            $time .= ':00';
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $time)) {
            return '';
        }

        try {
            return Factory::getDate($date . ' ' . $time, Factory::getApplication()->get('offset', 'UTC'))->toSql();
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * Apply the configured associated article behavior to generated recurring events.
     *
     * @param   integer       $eventId            Root event id.
     * @param   integer       $articleId          Root article id.
     * @param   array         $eventData          Root event data.
     * @param   integer       $articleCategoryId  Joomla article category id.
     *
     * @return  void
     */
    protected function applyRecurringAssociatedArticleMode($eventId, $articleId, array $eventData, $articleCategoryId)
    {
        $eventId = (int) $eventId;
        $articleId = (int) $articleId;
        $recurrenceMode = (int) JemHelper::globalattribs()->get('event_associated_article_recurrence_mode', 1);

        if ($eventId <= 0 || $articleId <= 0 || $recurrenceMode === 0 || empty($eventData['recurrence_type'])) {
            return;
        }

        $children = $this->getRecurringEventChildrenWithoutArticle($eventId);

        if (!$children) {
            return;
        }

        if ($recurrenceMode === 1) {
            $childIds = array_map(static function ($child) {
                return (int) $child->id;
            }, $children);

            $this->setAssociatedArticleForEvents($childIds, $articleId);

            return;
        }

        if ($recurrenceMode !== 2) {
            return;
        }

        $recurrenceCounter = 1;

        foreach ($children as $child) {
            $childData = array_merge($eventData, (array) $child);
            $childArticleId = $this->createAssociatedContentArticle($childData, $articleCategoryId, (int) $child->id, $recurrenceCounter);

            if ($childArticleId) {
                $this->setAssociatedArticleForEvents(array((int) $child->id), $childArticleId);
                // A distinct generated article belongs to this occurrence.
                // Shared articles above retain the child's read-only default.
                $childAttribs = new Registry($child->attribs ?? array());
                $childAttribs->set('article_sync_mode', 'settings');
                $childUpdate = (object) array('id' => (int) $child->id, 'attribs' => $childAttribs->toString());
                Factory::getContainer()->get('DatabaseDriver')->updateObject('#__jem_events', $childUpdate, 'id');
            }

            $recurrenceCounter++;
        }
    }

    /**
     * Get generated recurrence children that do not yet have an associated article.
     *
     * @param   integer  $eventId  Root event id.
     *
     * @return  array
     */
    protected function getRecurringEventChildrenWithoutArticle($eventId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('recurrence_first_id') . ' = ' . (int) $eventId)
            ->where('(' . $db->quoteName('article_id') . ' IS NULL OR ' . $db->quoteName('article_id') . ' = 0)')
            ->order(array($db->quoteName('dates') . ' ASC', $db->quoteName('times') . ' ASC', $db->quoteName('id') . ' ASC'));

        try {
            $db->setQuery($query);

            return $db->loadObjectList() ?: array();
        } catch (RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
        }

        return array();
    }

    /**
     * Set the same associated article for a list of events.
     *
     * @param   array    $eventIds   Event ids.
     * @param   integer  $articleId  Joomla article id.
     *
     * @return  void
     */
    protected function setAssociatedArticleForEvents(array $eventIds, $articleId)
    {
        $eventIds = array_values(array_unique(array_filter(array_map('intval', $eventIds))));
        $articleId = (int) $articleId;

        if (!$eventIds || $articleId <= 0) {
            return;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jem_events'))
            ->set($db->quoteName('article_id') . ' = ' . $articleId)
            ->where($db->quoteName('id') . ' IN (' . implode(',', $eventIds) . ')');

        try {
            $db->setQuery($query);
            $db->execute();
        } catch (RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
        }
    }


    /**
     * Security validation for online meeting fields.
     *
     * @param   array  &$data  Event data
     * @return  bool           True if valid
     */
    public function validateOnlineMeetingData(&$data)
    {
        $attributes = new Registry($data['attribs'] ?? []);
        $level = $attributes->get('online_meeting_access', 1);
        $confirmed = $attributes->get('online_meeting_registered', 0);
        if (!is_scalar($level) || !preg_match('/^[1-9][0-9]*$/D', (string) $level)
            || !in_array($confirmed, [0, 1, '0', '1'], true)) {
            $this->setError(Text::_('COM_JEM_ONLINE_MEETING_INVALID_ACCESS'));
            return false;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        if (!(int) $db->setQuery('SELECT id FROM #__viewlevels WHERE id=' . (int) $level)->loadResult()) {
            $this->setError(Text::_('COM_JEM_ONLINE_MEETING_INVALID_ACCESS'));
            return false;
        }

        $url = isset($data['online_meeting_url']) ? trim((string) $data['online_meeting_url']) : '';
        $label = isset($data['online_meeting_label']) ? trim((string) $data['online_meeting_label']) : '';

        $data['online_meeting_url'] = $url;
        $data['online_meeting_label'] = $label;

        if ($url === '') {
            return true;
        }

        $urlScheme = parse_url($url, PHP_URL_SCHEME);
        if (!$urlScheme || !in_array(strtolower($urlScheme), array('http', 'https'), true)) {
            $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_UNSAFE_PROTOCOL', $urlScheme ?: 'none'));
            return false;
        }

        if (!filter_var(JemHelper::encodeWebUrl($url), FILTER_VALIDATE_URL)) {
            $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_INVALID_URL', htmlspecialchars($url, ENT_QUOTES, 'UTF-8')));
            return false;
        }

        if (StringHelper::strlen($label) > 255) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_ONLINE_MEETING_LABEL_TOO_LONG'));
            return false;
        }

        return true;
    }

    /**
     * Security validation for the link data.
     *
     * @param   array  $data  The links data
     * @return  bool          True if valid
     */
    public function validateLinkData($data)
    {
        if (empty($data)) return true;

        $jemsettings = JemHelper::config();

        // Get allowed image extensions from global configuration (defaults: jpg,jpeg,png,gif,webp,svg)
        $allowedExts = explode(',', str_replace(' ', '', $jemsettings->globalattribs->allowed_link_extensions ?? 'jpg,jpeg,png,gif,webp,svg'));

        // Get allowed URL schemes from global configuration (defaults: http,https,mailto,tel)
        $allowedSchemes = explode(',', str_replace(' ', '', $jemsettings->globalattribs->allowed_link_schemes ?? 'http,https,mailto,tel'));

        // Iterate through each link in the data array
        foreach ($data as $link) {
            $url = trim($link['url'] ?? '');
            $title = isset($link['title']) ? trim((string) $link['title']) : '';
            $icon = isset($link['icon']) ? trim((string) $link['icon']) : '';
            $image = isset($link['image']) ? trim((string) $link['image']) : '';

            // Description size validation
            $description = isset($link['description']) ? trim((string) $link['description']) : '';
            if (StringHelper::strlen($description) > 255) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_LINK_DESCRIPTION_TOO_LONG'));
                return false;
            }

            if ($url === '' && $title === '' && $description === '' && $icon === '' && $image === '') {
                continue;
            }

            // Empty URL means "display without an active link".
            if ($url === '') {
                continue;
            }

            // URL scheme validation (check protocol is allowed)
            $urlScheme = parse_url($url, PHP_URL_SCHEME);
            if (!$urlScheme || !in_array(strtolower($urlScheme), $allowedSchemes)) {
                $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_UNSAFE_PROTOCOL', $urlScheme ?: 'none'));
                return false;
            }

            // Validate URL format using PHP's filter_var
            if (!filter_var(JemHelper::encodeWebUrl($url), FILTER_VALIDATE_URL)) {
                $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_INVALID_URL', htmlspecialchars($url)));
                return false;
            }

            // Image validation (only for local images, not external URLs)
            if (!empty($link['image'])) {
                $img = $image;

                // Extract only the path, removing Joomla media query strings (e.g., ?width=...)
                $imgCleanPath = parse_url($img, PHP_URL_PATH);
                $cleanPath = Path::clean($imgCleanPath);

                // Security: Prevent directory traversal attacks (../)
                if (strpos($cleanPath, '..') !== false) {
                    $this->setError(Text::_('COM_JEM_EVENT_ERROR_UNSAFE_PATH'));
                    return false;
                }

                // Validate that the file extension is allowed
                $ext = strtolower(File::getExt($cleanPath));
                if (!in_array($ext, $allowedExts)) {
                    $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_INVALID_EXTENSION', $ext));
                    return false;
                }
            }
        }

        return true;
    }


    /**
     * Enforce the selected JEM operating profile on authoritative save data.
     * Existing data from a richer profile is retained, but remains read-only.
     */
    private function enforceOperatingProfile(array &$data, $existingEvent, bool $new, string $task): bool
    {
        $policy = JemFeaturePolicy::current();
        $copying = $task === 'save2copy';

        if (!$policy->allows(JemFeaturePolicy::FEATURE_PROGRAMMES)) {
            $programmeFields = array('parent_event_id', 'event_tree_order', 'show_in_calendar');
            if (($new || $copying) && (int) ($data['parent_event_id'] ?? 0) > 0) {
                $this->setError(Text::_('COM_JEM_EVENT_FEATURE_PROGRAMMES_DISABLED'));

                return false;
            }
            foreach ($programmeFields as $field) {
                if ($existingEvent !== null) {
                    $data[$field] = $existingEvent->{$field} ?? ($field === 'show_in_calendar' ? 1 : 0);
                } else {
                    $data[$field] = $field === 'show_in_calendar' ? 1 : 0;
                }
            }
        }

        if (!$policy->allows(JemFeaturePolicy::FEATURE_VENUE_CAPACITY)) {
            $requestedAllocation = (string) ($data['venue_allocation_mode'] ?? 'none');
            $requestedCapacity = (string) ($data['capacity_mode'] ?? 'classic');
            if (($new || $copying) && ($requestedAllocation !== 'none' || $requestedCapacity !== 'classic')) {
                $this->setError(Text::_('COM_JEM_EVENT_FEATURE_VENUE_CAPACITY_DISABLED'));

                return false;
            }
            if ($existingEvent !== null) {
                foreach (array(
                    'venue_allocation_mode', 'capacity_mode', 'venue_profile_id',
                    'venue_profile_revision', 'venue_snapshot',
                ) as $field) {
                    $data[$field] = $existingEvent->{$field} ?? null;
                }
            } else {
                $data['venue_allocation_mode'] = 'none';
                $data['capacity_mode'] = 'classic';
                $data['venue_profile_id'] = null;
                $data['venue_profile_revision'] = 0;
                $data['venue_snapshot'] = null;
            }
            unset(
                $data['venue_configuration_key'],
                $data['venue_assignment_ids'],
                $data['reload_venue_capacity']
            );
        }

        if (!$policy->allows(JemFeaturePolicy::FEATURE_PRICING)) {
            $storedMode = (string) ($existingEvent->pricing_mode ?? JemEventPricingCapacityService::MODE_CLASSIC);
            $requestedMode = (string) ($data['pricing_mode'] ?? $storedMode);
            $submittedCommerceRows = array_key_exists('event_prices', $data)
                || array_key_exists('capacity_pools', $data);
            if (($new || $copying) && (
                !in_array($requestedMode, array('', JemEventPricingCapacityService::MODE_CLASSIC), true)
                || $submittedCommerceRows
                || (float) ($data['management_fee_value'] ?? 0) !== 0.0
            )) {
                $this->setError(Text::_('COM_JEM_EVENT_FEATURE_COMMERCE_DISABLED'));

                return false;
            }
            if (!$new && !$copying && ($requestedMode !== $storedMode || $submittedCommerceRows)) {
                $this->setError(Text::_('COM_JEM_EVENT_FEATURE_COMMERCE_READ_ONLY'));

                return false;
            }
            if ($existingEvent !== null) {
                foreach (array(
                    'pricing_mode', 'pricing_revision', 'currency', 'default_tax_rate_id', 'pricing_country_code',
                    'prices_include_tax', 'management_fee_mode', 'management_fee_value',
                    'management_fee_basis', 'management_fee_tax_rate_id',
                    'management_fee_refundable',
                ) as $field) {
                    $data[$field] = $existingEvent->{$field} ?? null;
                }
            } else {
                $data['pricing_mode'] = JemEventPricingCapacityService::MODE_CLASSIC;
            }
            unset($data['event_prices'], $data['capacity_pools']);
        }

        return true;
    }

    /**
     * Synchronizes links for an event: preserves 'created' and sets 'modified' only on updates.
     * Ordering is forced to integer to avoid SQL Error 1366.
     *
     * @param   int    $pk    The event ID
     * @param   array  $data  The links data from the subform
     * @return  bool          True on success
     */
    public function saveLinks($pk, $data)
    {
        $db   = $this->getDbo();
        $user = Factory::getUser();
        $now  = Factory::getDate()->toSql();

        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_links'))
            ->where($db->quoteName('event_id') . ' = ' . (int) $pk)
            ->order($db->quoteName('ordering') . ' ASC');

        $db->setQuery($query);
        $existingIds = $db->loadColumn() ?: [];
        $keptIds = [];

        if (!empty($data)) {
            $rowOrder = 0;

            foreach ($data as $item) {
                $url = isset($item['url']) ? trim((string) $item['url']) : '';
                $title = isset($item['title']) ? trim((string) $item['title']) : '';
                $description = isset($item['description']) ? trim((string) $item['description']) : '';
                $icon = trim((string) ($item['icon'] ?? ''));
                $image = trim((string) ($item['image'] ?? ''));

                if ($url === '' && $title === '' && $description === '' && $icon === '' && $image === '') {
                    continue;
                }

                $link = new stdClass();

                $link->event_id = (int) $pk;
                $link->type     = $item['type'] ?? 'info';
                $link->title    = $title;
                $link->url      = $url;
                $link->ordering = (int) $rowOrder++;
                $link->state    = 1;
                $link->description = StringHelper::substr($description, 0, 255);

                // Normalize additional link configuration.
                $target = $item['target'] ?? '_blank';
                $target = in_array($target, ['_blank', '_self'], true) ? $target : '_blank';

                $color = trim((string) ($item['color'] ?? ''));

                if ($color !== '' && !preg_match('/^#[0-9a-f]{3,8}$/i', $color)) {
                    $color = '';
                }

                $frame = isset($item['frame']) ? (int) $item['frame'] : 0;
                $frame = $frame === 1 ? 1 : 0;

                $maxWidth = isset($item['max_width']) ? (int) $item['max_width'] : 0;
                $maxHeight = isset($item['max_height']) ? (int) $item['max_height'] : 0;

                $maxWidth = max(0, min($maxWidth, 2000));
                $maxHeight = max(0, min($maxHeight, 2000));

                // Store additional link configuration in params.
                $link->params = json_encode([
                    'target'       => $target,
                    'icon'         => $icon,
                    'image'        => $image,
                    'color'        => $color,
                    'frame'        => $frame,
                    'max_width'    => $maxWidth,
                    'max_height'   => $maxHeight,
                    'custom_class' => $item['custom_class'] ?? ''
                ]);

                if (!empty($item['id']) && in_array($item['id'], $existingIds)) {
                    $link->id          = (int) $item['id'];
                    $link->modified_by = $user->id;
                    $link->modified    = $now;

                    $db->updateObject('#__jem_links', $link, 'id');
                    $keptIds[] = $link->id;
                } else {
                    $link->created_by  = $user->id;
                    $link->created     = $now;
                    $link->modified_by = null;
                    $link->modified    = null;

                    $db->insertObject('#__jem_links', $link);
                }
            }
        }

        $toDelete = array_diff($existingIds, $keptIds);
        if (!empty($toDelete)) {
            $query = $db->getQuery(true)
                ->delete($db->quoteName('#__jem_links'))
                ->where($db->quoteName('id') . ' IN (' . implode(',', array_map('intval', $toDelete)) . ')');
            $db->setQuery($query);
            $db->execute();
        }

        return true;
    }


    /**
     * Method to get list recurrence events data.
     *
     * @param  int  The id of the event.
     * @param  int  The id of the parent event.
     * @return mixed  item data object on success, false on failure.
     */
    public function getListRecurrenceEventsbyId ($id, $pk, $datetimeFrom, $iduser=null, $status=null)
    {
        // Initialise variables.
        $pk = (!empty($pk)) ? $pk : (int) $this->getState('event.id');

        if ($this->_item === null) {
            $this->_item = array();
        }

        try
        {
            $settings = JemHelper::globalattribs();
            $user     = JemFactory::getUser();
            $levels   = $user->getAuthorisedViewLevels();

            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);

            # Event
            $query->select(
                $this->getState('item.select',
                    'a.id, a.id AS did, a.title, a.alias, a.dates, a.enddates, a.times, a.endtimes, a.access, a.attribs, a.metadata, ' .
                    'a.custom1, a.custom2, a.custom3, a.custom4, a.custom5, a.custom6, a.custom7, a.custom8, a.custom9, a.custom10, ' .
                    'a.created, a.created_by, a.published, a.registra, a.registra_from, a.registra_until, a.unregistra, a.unregistra_until, ' .
                    'CASE WHEN a.modified = 0 THEN a.created ELSE a.modified END as modified, a.modified_by, ' .
                    'a.checked_out, a.checked_out_time, a.datimage, a.fullimage, a.image_path, a.image_metadata, a.fullimage_layout, a.version, a.featured, ' .
                    'a.seriesbooking, a.singlebooking, a.meta_keywords, a.meta_description, a.created_by_alias, a.introtext, a.fulltext, a.maxplaces, a.reservedplaces, a.minbookeduser, a.maxbookeduser, a.waitinglist, a.requestanswer, ' .
                    'a.hits, a.language, a.recurrence_type, a.recurrence_first_id, a.series_id, a.series_order' . ($iduser? ', r.waiting, r.places, r.status':'')))    ;
            $query->from('#__jem_events AS a');

            $dateFrom = date('Y-m-d', $datetimeFrom);
            $timeFrom = date('H:i:s', $datetimeFrom);
            $seriesLookup = $db->getQuery(true)
                ->select($db->quoteName('series_id'))
                ->from($db->quoteName('#__jem_events'))
                ->where($db->quoteName('id') . ' = ' . (int) $id);
            $db->setQuery($seriesLookup);
            $seriesId = (int) $db->loadResult();
            if ($seriesId > 0) {
                $query->where('a.series_id = ' . $seriesId);
            } else {
                $query->where('((a.recurrence_first_id = 0 AND a.id = ' . (int)($pk?$pk:$id) . ') OR a.recurrence_first_id = ' . (int)($pk?$pk:$id) . ')');
            }
            $query->where("(a.dates > '" . $dateFrom . "' OR a.dates = '" . $dateFrom . "' AND (a.times IS NULL OR a.times >= '" . $timeFrom . "'))");
            $query->order('a.dates ASC');

            $db->setQuery($query);
            $data = $db->loadObjectList();
        }
        catch (Exception $e)
        {
            $this->setError($e);
            return false;
        }

        return $data;
    }


    /**
     * Get event all data
     *
     * @access public
     * @return object
     */
    public function getEventAllData()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('*');
        $query->from('#__jem_events');
        $query->where('id = '.$db->Quote($this->eventid));
        $db->setQuery( $query );
        $event = $db->loadObject();

        return $event;
    }


    /**
     * Get categories of event
     *
     * @access public
     * @return string
     */
    public function getEventCats()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('GROUP_CONCAT(catid) as cats');
        $query->from('#__jem_cats_event_relations');
        $query->where('itemid = '.$db->Quote($this->eventid));
        $db->setQuery( $query );
        $cats = $db->loadResult();

        return $cats;
    }



    /**
     * Method to update cats_event_selections table.
     * Records of previously selected categories will be removed
     * and newly selected categories will be stored.
     * Because user may not have permissions for all categories on frontend
     * records with non-permitted categories will be untouched.
     *
     * @param  int     The event id.
     * @param  array   The categories user has selected.
     * @param  bool    Flag to indicate if we are on frontend
     * @param  bool    Flag to indicate new event
     *
     * @return boolean True on success.
     */
    protected function _storeCategoriesSelected($eventId, $categories, $frontend, $new)
    {
        $user = JemFactory::getUser();
        $db   = Factory::getContainer()->get('DatabaseDriver');

        $eventId = (int)$eventId;
        if (empty($eventId) || !is_array($categories)) {
            return false;
        }

        // get previous entries
        $query = $db->getQuery(true);
        $query->select('catid')
            ->from('#__jem_cats_event_relations')
            ->where('itemid = ' . $eventId)
            ->order('catid');
        $db->setQuery($query);
        $cur_cats = $db->loadColumn();

        if (!is_array($cur_cats)) {
            return false;
        }

        $ret = true;
        $del_cats = array_diff($cur_cats, $categories);
        $add_cats = array_diff($categories, $cur_cats);

        /* Attention!
         *  On frontend user maybe not permitted to see all categories attached.
         *  But these categories must not removed from this event!
         */
        if ($frontend) {
            $owner = false;

            if (!$new) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('created_by'))
                    ->from($db->quoteName('#__jem_events'))
                    ->where($db->quoteName('id') . ' = ' . $eventId);
                $db->setQuery($query);
                $storedOwner = (int) $db->loadResult();
                $owner = $storedOwner > 0 && $storedOwner === (int) $user->id;
            }

            $editableIds = array_keys($user->getJemCategories(
                array('add', 'edit'),
                'event',
                array('owner' => $owner)
            ));
            $creatableIds = array_keys($user->getJemCategories('add', 'event'));
            $del_cats = array_intersect($del_cats, $editableIds);
            $add_cats = array_intersect($add_cats, $creatableIds);
        }

        if (!empty($del_cats)) {
            $query = $db->getQuery(true);
            $query->delete($db->quoteName('#__jem_cats_event_relations'));
            $query->where('itemid = ' . $eventId);
            $query->where('catid IN (' . implode(',', $del_cats) . ')');
            $db->setQuery($query);
            $ret &= ($db->execute() !== false);
        }

        if (!empty($add_cats)) {
            $query = $db->getQuery(true);
            $query->insert($db->quoteName('#__jem_cats_event_relations'))
                ->columns($db->quoteName(array('catid', 'itemid','ordering')));
            foreach ($add_cats as $catid) {
                $query->values((int)$catid . ',' . $eventId.','.'0');
            }
            $db->setQuery($query);
            $ret &= ($db->execute() !== false);
        }

        return $ret;
    }

    /**
     * Reject new frontend invitations before saving an event awaiting publication.
     * Existing selections remain editable without creating or resending invitations.
     *
     * @param array $data Validated event form data.
     * @param bool $new Whether the operation creates a new event, including a copy.
     * @return bool Whether the invitation selection may be saved.
     */
    protected function validateInvitationSubmission(array $data, bool $new): bool
    {
        $users = $data['invited'] ?? array();
        $users = is_array($users) ? $users : explode(',', (string) $users);
        $users = array_filter(array_unique(array_map('intval', $users)));
        if (!$users) {
            return true;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $id = $new ? 0 : (int) ($data['id'] ?? 0);
        $regs = $id ? $db->setQuery('SELECT uid,status FROM #__jem_register WHERE event=' . $id)->loadObjectList('uid') : array();
        $added = array_filter($users, static function ($uid) use ($regs) {
            return !isset($regs[$uid]) || (int) $regs[$uid]->status === -1;
        });
        if (!$added) {
            return true;
        }
        $stored = $id ? $db->setQuery('SELECT * FROM #__jem_events WHERE id=' . $id)->loadObject() : null;
        $message = JemRegistrationAccessPolicy::invitationEventMessage($stored);
        if ($message === '') {
            $message = JemRegistrationAccessPolicy::invitationEventMessage(array_replace((array) $stored, $data));
        }
        if ($message !== '') {
            $this->setError(Text::_($message));
            return false;
        }

        require_once JPATH_SITE . '/components/com_jem/classes/invitationaccess.class.php';
        $access = new JemInvitationAccess($db);
        foreach ($added as $userId) {
            if ($access->message($id, (int) $userId) !== '') {
                $this->setError(Text::_(JemInvitationAccess::NO_ACCESS));
                return false;
            }
        }
        return true;
    }

    /**
     * Method to update cats_event_selections table.
     * Records of previously selected categories will be removed
     * and newly selected categories will be stored.
     * Because user may not have permissions for all categories on frontend
     * records with non-permitted categories will be untouched.
     *
     * @param  int     The event id.
     * @param  mixed   The user ids as array or comma separated string.
     * @param  bool    Flag to indicate if we are on frontend
     * @param  bool    Flag to indicate new event
     *
     * @return boolean True on success.
     */
    protected function _storeUsersInvited($eventId, $users, $frontend, $new)
    {
        $eventId = (int)$eventId;
        if (!is_array($users)) {
            $users = explode(',', $users);
        }
        $users = array_unique($users);
        $users = array_filter($users);

        if (empty($eventId)) {
            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        $event = $db->setQuery('SELECT published,publish_up,publish_down,event_status FROM #__jem_events WHERE id=' . $eventId)->loadObject();
        if (JemRegistrationAccessPolicy::invitationEventMessage($event) !== '') {
            return true; // Publication changes never remove or send existing invitations.
        }

        # Get current registrations
        $query = $db->getQuery(true);
        $query->select(array('reg.id, reg.uid, reg.status, reg.waiting'));
        $query->where('reg.invitation_key IS NULL');
        $query->from('#__jem_register As reg');
        $query->where('reg.event = ' . $eventId);
        $db->setQuery($query);
        $regs = $db->loadObjectList('uid');

        require_once JPATH_SITE . '/components/com_jem/classes/invitationaccess.class.php';
        $access = new JemInvitationAccess($db);
        // Event access/categories may have changed in the same edit submission.
        foreach ($users as $userId) {
            if ((!isset($regs[$userId]) || (int) $regs[$userId]->status === -1)
                && $access->message($eventId, (int) $userId) !== '') {
                $this->setError(Text::_(JemInvitationAccess::NO_ACCESS));
                return false;
            }
        }

        PluginHelper::importPlugin('jem');
        $dispatcher = JemFactory::getDispatcher();

        # Add new records, ignore users already registered
        foreach ($users AS $user)
        {
            if (!array_key_exists($user, $regs) || (int) $regs[$user]->status === -1) {
                try {
                    $data = (object) array(
                        'id'      => isset($regs[$user]) ? (int) $regs[$user]->id : 0,
                        'event'   => $eventId,
                        'uid'     => (int) $user,
                        'status'  => 0,
                        'waiting' => 0,
                        'places'  => 1,
                    );
                    $stored = (new JemRegistrationService($db))->save($data, array(
                        'actorId'    => (int) Factory::getApplication()->getIdentity()->id,
                        'attendeeOperator' => Factory::getApplication()->getIdentity(),
                        'source'     => 'administrator.event.invitation',
                        'action'     => 'invited',
                        'reasonCode' => isset($regs[$user]) ? 'invitation_reactivated' : 'invitation_created',
                    ));
                    $ret = true;
                    $id = (int) $stored->after->id;
                } catch (Throwable $e) {
                    JemHelper::addLogEntry('Exception: '. $e->getMessage(), __METHOD__, Log::ERROR);
                    $ret = false;
                }

                if ($ret !== false) {
                    $dispatcher->triggerEvent('onEventUserRegistered', array($id));
                }
            }
        }

        # Remove obsolete invitations
        foreach ($regs as $reg)
        {
            // Hidden candidates must not silently erase older invitations.
            if (($reg->status == 0) && (array_search($reg->uid, $users) === false)
                && $access->message($eventId, (int) $reg->uid) === '') {
                try {
                    $results = (new JemRegistrationService($db))->cancelByIds(
                        array((int) $reg->id),
                        $eventId,
                        array(
                            'actorId'    => (int) Factory::getApplication()->getIdentity()->id,
                            'attendeeOperator' => Factory::getApplication()->getIdentity(),
                            'source'     => 'administrator.event.invitation',
                            'action'     => 'invitation_removed',
                            'reasonCode' => 'invitation_removed',
                        )
                    );
                    $ret = !empty($results);
                } catch (Throwable $e) {
                    JemHelper::addLogEntry('Exception: '. $e->getMessage(), __METHOD__, Log::ERROR);
                    $ret = false;
                }

                if ($ret !== false) {
                    $dispatcher->triggerEvent('onEventUserUnregistered', array($eventId, $reg));
                }
            }
        }

        $cache = Factory::getCache('com_jem');
        $cache->clean();

        return true;
    }

    /**
     * Method to toggle the featured setting of articles.
     *
     * @param  array   The ids of the items to toggle.
     * @param  int     The value to toggle to.
     *
     * @return boolean True on success.
     */
    public function featured($pks, $value = 0)
    {
        // Sanitize the ids.
        $pks = (array)$pks;
        ArrayHelper::toInteger($pks);

        if (empty($pks)) {
            $this->setError(Text::_('COM_JEM_EVENTS_NO_ITEM_SELECTED'));
            return false;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');

            $db->setQuery(
                'UPDATE #__jem_events' .
                ' SET featured = '.(int) $value.
                ' WHERE id IN ('.implode(',', $pks).')'
            );
            $db->execute() ;

        } catch (Exception $e) {
            $this->setError($e->getMessage());
            return false;
        }

        $this->cleanCache();

        return true;
    }

    /**
     * Move the selected events to one JEM category, replacing existing category assignments.
     *
     * @param   array  $pks         Event ids.
     * @param   int    $categoryId  Target category id.
     *
     * @return  boolean
     */
    public function moveToCategory($pks, $categoryId)
    {
        $pks = (array) $pks;
        ArrayHelper::toInteger($pks);
        $pks = array_values(array_filter($pks));
        $categoryId = (int) $categoryId;

        if (empty($pks)) {
            $this->setError(Text::_('COM_JEM_EVENTS_NO_ITEM_SELECTED'));
            return false;
        }

        if ($categoryId <= 0 || !$this->categoryExists($categoryId)) {
            $this->setError(Text::_('COM_JEM_EVENTS_MOVE_CATEGORY_SELECT'));
            return false;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $userId = (int) JemFactory::getUser()->id;
            $now = Factory::getDate()->toSql();
            $ids = implode(',', $pks);

            $db->transactionStart();

            $query = $db->getQuery(true)
                ->delete($db->quoteName('#__jem_cats_event_relations'))
                ->where($db->quoteName('itemid') . ' IN (' . $ids . ')');
            $db->setQuery($query);
            $db->execute();

            $query = $db->getQuery(true)
                ->insert($db->quoteName('#__jem_cats_event_relations'))
                ->columns($db->quoteName(array('catid', 'itemid', 'ordering')));

            foreach ($pks as $pk) {
                $query->values($categoryId . ',' . (int) $pk . ',0');
            }

            $db->setQuery($query);
            $db->execute();

            $this->touchEvents($pks, $now, $userId);

            $db->transactionCommit();
        } catch (Exception $e) {
            if (isset($db)) {
                $db->transactionRollback();
            }

            $this->setError($e->getMessage());
            return false;
        }

        JemFinderDeferral::refresh('com_jem.event', $pks);
        $this->cleanCache();

        return true;
    }

    /**
     * Move the selected events to a venue.
     *
     * @param   array  $pks      Event ids.
     * @param   int    $venueId  Target venue id.
     *
     * @return  boolean
     */
    public function moveToVenue($pks, $venueId)
    {
        $venueId = (int) $venueId;

        if ($venueId <= 0 || !$this->venueExists($venueId)) {
            $this->setError(Text::_('COM_JEM_EVENTS_MOVE_VENUE_SELECT'));
            return false;
        }

        if (!JemVenueAccess::canUse(JemFactory::getUser(), $venueId)) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_VENUE_NOT_ALLOWED'));
            return false;
        }

        $pks = (array) $pks;
        ArrayHelper::toInteger($pks);
        $pks = array_values(array_filter($pks));

        // Room layouts belong to the source venue. Never detach seats or prices in a batch move.
        if ($pks) {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select('1')
                ->from($db->quoteName('#__jem_event_space_layouts', 's'))
                ->join('INNER', $db->quoteName('#__jem_events', 'e') . ' ON e.id = s.event_id')
                ->where('s.event_id IN (' . implode(',', $pks) . ')')
                ->where('(e.locid IS NULL OR e.locid <> ' . $venueId . ')');
            if ($db->setQuery($query, 0, 1)->loadResult()) {
                $this->setError(Text::_('COM_JEM_EVENTS_MOVE_VENUE_ROOMS'));
                return false;
            }
        }

        foreach ($pks as $pk) {
            $event = $this->getTable();

            if (!$event->load($pk)) {
                $this->setError($event->getError());
                return false;
            }

            $event->locid = $venueId;

            // Keep bulk operations subject to the same event/venue hierarchy
            // invariants as the regular edit form.
            if (!$event->check()) {
                $this->setError($event->getError());
                return false;
            }
        }

        return $this->updateEventsField($pks, 'locid', $venueId);
    }

    /**
     * Change the selected events to a JEM event type.
     *
     * @param   array  $pks     Event ids.
     * @param   int    $typeId  Target type id; 0 clears the type.
     *
     * @return  boolean
     */
    public function moveToType($pks, $typeId)
    {
        $typeId = (int) $typeId;

        if ($typeId > 0 && !$this->typeExists($typeId)) {
            $this->setError(Text::_('COM_JEM_EVENTS_MOVE_TYPE_SELECT'));
            return false;
        }

        return $this->updateEventsField($pks, 'type_id', $typeId > 0 ? $typeId : null);
    }

    /**
     * Change the access level for the selected events.
     *
     * @param   array  $pks       Event ids.
     * @param   int    $accessId  Target access level id.
     *
     * @return  boolean
     */
    public function changeAccess($pks, $accessId)
    {
        $accessId = (int) $accessId;

        if ($accessId <= 0) {
            $this->setError(Text::_('JLIB_HTML_BATCH_NOCHANGE'));
            return false;
        }

        return $this->updateEventsField($pks, 'access', $accessId);
    }

    /**
     * Update a field for multiple events and touch their modified metadata.
     */
    protected function updateEventsField($pks, $field, $value)
    {
        $pks = (array) $pks;
        ArrayHelper::toInteger($pks);
        $pks = array_values(array_filter($pks));

        if (empty($pks)) {
            $this->setError(Text::_('COM_JEM_EVENTS_NO_ITEM_SELECTED'));
            return false;
        }

        $venueTransaction = false;
        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $userId = (int) JemFactory::getUser()->id;
            $now = Factory::getDate()->toSql();

            if ($field === 'locid') {
                // Keep the venue and its derived UTC times together. Skip events already there.
                $db->transactionStart(true);
                $venueTransaction = true;
                $query = $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__jem_events'))
                    ->where($db->quoteName('id') . ' IN (' . implode(',', $pks) . ')')
                    ->where('(locid IS NULL OR locid <> ' . (int) $value . ')');
                $pks = array_map('intval', $db->setQuery((string) $query . ' FOR UPDATE')->loadColumn());

                if (!$pks) {
                    $db->transactionCommit(true);
                    return true;
                }
            }

            $fields = array(
                $db->quoteName($field) . ' = ' . ($value !== null ? $db->quote($value) : 'NULL'),
                $db->quoteName('modified') . ' = ' . $db->quote($now),
                $db->quoteName('modified_by') . ' = ' . $userId,
            );

            $query = $db->getQuery(true)
                ->update($db->quoteName('#__jem_events'))
                ->set($fields)
                ->where($db->quoteName('id') . ' IN (' . implode(',', $pks) . ')');
            $db->setQuery($query);
            $db->execute();

            if ($venueTransaction) {
                JemHelper::refreshVenueEventUtcDates($value, null, $pks);
                $db->transactionCommit(true);
            }
        } catch (\Throwable $e) {
            if ($venueTransaction) {
                $db->transactionRollback(true);
            }
            $this->setError($e->getMessage());
            return false;
        }

        JemFinderDeferral::refresh('com_jem.event', $pks);
        $this->cleanCache();

        return true;
    }

    /**
     * Update modified metadata after relation-only changes.
     */
    protected function touchEvents($pks, $now, $userId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jem_events'))
            ->set(array(
                $db->quoteName('modified') . ' = ' . $db->quote($now),
                $db->quoteName('modified_by') . ' = ' . (int) $userId,
            ))
            ->where($db->quoteName('id') . ' IN (' . implode(',', array_map('intval', $pks)) . ')');
        $db->setQuery($query);
        $db->execute();
    }

    protected function categoryExists($categoryId)
    {
        return $this->recordExists('#__jem_categories', $categoryId);
    }

    protected function venueExists($venueId)
    {
        return $this->recordExists('#__jem_venues', $venueId);
    }

    protected function typeExists($typeId)
    {
        return $this->recordExists('#__jem_types', $typeId, 'entity = 1');
    }

    protected function recordExists($table, $id, $extraWhere = null)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = ' . (int) $id);

        if ($extraWhere) {
            $query->where($extraWhere);
        }

        $db->setQuery($query);

        return (int) $db->loadResult() > 0;
    }

    /**
     * Method to update the field in the events table.
     *
     * @param  int     The id of event.
     * @param  string  The field of event table.
     * @param  string  The value of field (to update).
     *
     * @return boolean True on success.
     */
    public function updateField($eventid, $field, $value)
    {
        // Sanitize the ids.
        $eventid = (int)$eventid;

        if (empty($eventid)) {
            $this->setError(Text::_('COM_JEM_EVENTS_NO_ITEM_SELECTED'));
            return false;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            if($field == 'cats'){
                $cats = explode (',', $value);

                // Delete all old categories for id event
                $db->setQuery('DELETE FROM #__jem_cats_event_relations WHERE itemid = ' . $db->quote($eventid) );
                $db->execute();

                // Insert new categories for id event
                foreach($cats as $c){
                    $db->setQuery('INSERT INTO #__jem_cats_event_relations (catid, itemid, ordering) VALUES  (' . (int) $c . ',' . $db->quote($eventid) . ',0)');
                    $db->execute();
                }
            } else {
                // Update the value of field into events table
                $db->setQuery('UPDATE #__jem_events SET ' . $field . ' = ' . ($value!==null ? $db->quote($value) : 'null') . ' WHERE id = ' . $db->quote($eventid));
                $db->execute();
            }

        } catch (Exception $e) {
            $this->setError($e->getMessage());
            return false;
        }

        $this->cleanCache();
        return true;
    }
}
