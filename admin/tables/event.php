<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Access\Rules;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;
use Joomla\Filesystem\File;
use Joomla\Utilities\ArrayHelper;
require_once JPATH_SITE . '/components/com_jem/classes/eventimagepath.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/imagepublicationpolicy.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/imagefilenamepolicy.class.php';
require_once __DIR__ . '/../classes/frontendpublication.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/deletedobjectcleanup.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/ageaccess.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/eventschedule.class.php';
/**
 * JEM Event Table
 */
class JemTableEvent extends Table
{
    use JemFrontendPublication;

    private array $preservedEditFields = [];
    private bool $seriesCleanup = false;
    private ?string $deletionSnapshot = null;

    public function prepareReviewedDeletion(string $snapshot): void
    {
        $this->deletionSnapshot = $snapshot;
    }

    /** A confirmed rebuild does not exclude dates from the replacement schedule. */
    public function prepareSeriesCleanup(): void
    {
        $this->seriesCleanup = true;
    }

    /** Called only by the backend editor. Imports and direct table operations keep their own policy. */
    public function prepareBackendEdit(bool $canEditState, bool $canEditAuthor): void
    {
        $this->preservedEditFields = [];
        if (!$this->id) {
            if (!$canEditState) {
                $this->published = 0;
                $this->featured = 0;
                $this->publish_up = null;
                $this->publish_down = null;
            }
            if (!$canEditAuthor) {
                // The regular insert path assigns the current user.
                $this->created_by = 0;
                $this->created = null;
            }

            return;
        }

        if (!$canEditState) {
            $this->preservedEditFields = ['published', 'featured', 'publish_up', 'publish_down'];
        }
        if (!$canEditAuthor) {
            $this->preservedEditFields[] = 'created_by';
            $this->preservedEditFields[] = 'created';
        }
    }

    public function __construct(&$db)
    {
        parent::__construct('#__jem_events', 'id', $db);
    }

    protected $_supportNullValue = true;

    /**
     * Overloaded bind method for the Event table.
     */
    public function bind($array, $ignore = '')
    {
        // in here we are checking for the empty value of the checkbox

        if (!isset($array['registra'])) {
            $array['registra'] = 0 ;
        }
        if(isset($array['contactid'])){
            $array['contactid'] = $array['contactid'];
        }
        if (!isset($array['unregistra'])) {
            $array['unregistra'] = 0 ;
        }

        if (!isset($array['waitinglist'])) {
            $array['waitinglist'] = 0 ;
        }

        if (!isset($array['requestanswer'])) {
            $array['requestanswer'] = 0 ;
        }

        if (array_key_exists('type_id', $array) && $array['type_id'] === '') {
            $array['type_id'] = null;
        }
        if (array_key_exists('age_level_id', $array)) {
            $array['age_level_id'] = JemAgeAccess::normaliseLevelId($array['age_level_id']);
        }
        if (array_key_exists('created_by', $array)) {
            // 'created_by' is int(11) unsigned NOT NULL DEFAULT '0'; an empty
            // "Created by" selector submits '' which strict SQL modes reject.
            $array['created_by'] = (int) $array['created_by'];
        }
        if (array_key_exists('article_id', $array)) {
            $array['article_id'] = (int) $array['article_id'];
        }
        if (array_key_exists('online_meeting_url', $array)) {
            $array['online_meeting_url'] = trim((string) $array['online_meeting_url']);
        }
        if (array_key_exists('online_meeting_label', $array)) {
            $array['online_meeting_label'] = trim((string) $array['online_meeting_label']);
        }

        // Search for the {readmore} tag and split the text up accordingly.
        if (isset($array['articletext'])) {
            $array['articletext'] = preg_replace('/(\r\n)*<hr id=\'system-readmore\'>(\r\n)*/', '<hr id=\'system-readmore\'>', $array['articletext']);
            $pattern = '#<hr\s+id=("|\')system-readmore("|\')\s*\/*>#i';
            $tagPos = preg_match($pattern, $array['articletext']);

            if ($tagPos == 0) {
                $this->introtext = $array['articletext'];
                $this->fulltext = '';
            } else {
                list ($this->introtext, $this->fulltext) = preg_split($pattern, $array['articletext'], 2);
            }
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

        // Bind the rules.
        /*
        if (isset($array['rules']) && is_array($array['rules'])) {
            $rules = new Rules($array['rules']);
            $this->setRules($rules);
        }
        */

        return parent::bind($array, $ignore);
    }

    /**
     * overloaded check function
     */
    public function check()
    {
        $jinput = Factory::getApplication()->input;

        if ($this->attribs === null || $this->attribs === '') {
            $this->attribs = '{}';
        }

        $this->parent_event_id = empty($this->parent_event_id) ? null : (int) $this->parent_event_id;
        $this->event_tree_order = max(0, (int) ($this->event_tree_order ?? 0));
        $this->show_in_calendar = isset($this->show_in_calendar) ? (int) (bool) $this->show_in_calendar : 0;
        $this->created_by_alias = trim(strip_tags((string) ($this->created_by_alias ?? '')));

        if ($this->parent_event_id !== null) {
            if ((int) $this->id === $this->parent_event_id
                || $this->isHierarchyDescendant('#__jem_events', 'parent_event_id', $this->parent_event_id, (int) $this->id)) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_PARENT_CYCLE'));
                return false;
            }

            if (!$this->hierarchyRecordExists('#__jem_events', $this->parent_event_id)) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_PARENT_NOT_FOUND'));
                return false;
            }

            $parentEvent = $this->getHierarchyEvent($this->parent_event_id);
            if ($parentEvent && !empty($parentEvent->parent_event_id)) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_PARENT_IS_SUBEVENT'));
                return false;
            }

            if ((int) $this->id > 0 && $this->hasHierarchyChildren((int) $this->id)) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_PARENT_HAS_PROGRAMME'));
                return false;
            }

            if ($parentEvent && !$this->isInsideParentSchedule($parentEvent)) {
                $this->setError(Text::_('COM_JEM_EVENT_ERROR_OUTSIDE_PARENT_DATES'));
                return false;
            }

            if ($parentEvent && (int) $parentEvent->locid > 0) {
                if ((int) ($this->locid ?? 0) < 1) {
                    $this->setError(Text::_('COM_JEM_EVENT_ERROR_SUBVENUE_REQUIRED'));
                    return false;
                }
                if (!$this->isVenueInHierarchy((int) $this->locid, (int) $parentEvent->locid)) {
                    $this->setError(Text::_('COM_JEM_EVENT_ERROR_UNRELATED_PARENT_VENUE'));
                    return false;
                }
            }
        } elseif ((int) $this->id > 0 && !$this->childrenRemainInsideParent()) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_PARENT_CONFLICTS_CHILDREN'));
            return false;
        }

        if (trim($this->title) == '') {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_NAME'));
            return false;
        }

        if (trim($this->alias) == '') {
            $this->alias = $this->title;
        }

        $this->alias = JemHelper::stringURLSafe($this->alias);
        if (empty($this->alias)) {
            $this->alias = JemHelper::stringURLSafe($this->title);
            if (trim(str_replace('-', '', $this->alias)) == '') {
                $this->alias = Factory::getDate()->format('Y-m-d-H-i-s');
            }
        }


        if (empty($this->times)) {
            $this->times = null;
        }

        if (empty($this->endtimes)) {
            $this->endtimes = null;
        }

        $this->timezone_mode = isset($this->timezone_mode) ? trim((string) $this->timezone_mode) : 'joomla';
        if (!in_array($this->timezone_mode, array('joomla', 'venue', 'custom'), true)) {
            $this->timezone_mode = 'joomla';
        }

        $this->timezone = isset($this->timezone) ? trim(strip_tags((string) $this->timezone)) : '';
        if ($this->timezone_mode === 'custom' && !JemHelper::isValidTimeZone($this->timezone)) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_TIMEZONE'));
            return false;
        }

        if ($this->timezone_mode !== 'custom') {
            $this->timezone = '';
        }

        $validEventStatuses = array('scheduled', 'cancelled', 'postponed', 'rescheduled', 'moved_online');
        if (empty($this->event_status) || !in_array($this->event_status, $validEventStatuses, true)) {
            $this->event_status = 'scheduled';
        }

        $validTicketAvailabilities = array('instock', 'limited', 'preorder', 'soldout');
        if (empty($this->ticket_availability) || !in_array($this->ticket_availability, $validTicketAvailabilities, true)) {
            $this->ticket_availability = 'instock';
        }


        // Dates
        $db = Factory::getContainer()->get('DatabaseDriver');
        $nullDate = $db->getNullDate();

        if (empty($this->enddates) || ($this->enddates == $nullDate)) {
            $this->enddates = null;
        }

        if (empty($this->dates) || ($this->dates == $nullDate)) {
            $this->dates = null;
        }

        if (empty($this->recurrence_limit_date) || ($this->recurrence_limit_date == $nullDate)) {
            $this->recurrence_limit_date = null;
        }

        $dateFields = array(
            'dates'                 => 'COM_JEM_STARTDATE',
            'enddates'              => 'COM_JEM_ENDDATE',
            'recurrence_limit_date' => 'COM_JEM_RECURRENCE_COUNTER',
        );

        foreach ($dateFields as $field => $labelKey) {
            if ($this->$field !== null && !JemHelper::isValidCalendarDate((string) $this->$field)) {
                $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_INVALID_DATE', Text::_($labelKey)));

                return false;
            }
        }

        // check startDate - don't delete other fields; it's ok to know a time but not the day
        //if ($this->dates == NULL) {
        //    $this->times = NULL;
        //    $this->enddates = NULL;
        //    $this->endtimes = NULL;
        //}

        if (!$this->checkEventSchedule()) {
            return false;
        }

        // Check begin date is before end date

        // Check if end date is set
        if ($this->enddates == null) {
            // Check if end time is set
            if ($this->endtimes == null) {
                $date1 = new DateTime('00:00');
                $date2 = new DateTime('00:00');
            } else {
                $date1 = new DateTime($this->times);
                $date2 = new DateTime($this->endtimes);
            }
        } else {
            // Check if end time is set
            if ($this->endtimes == null) {
                $date1 = new DateTime($this->dates);
                $date2 = new DateTime($this->enddates);
            } else {
                $date1 = new DateTime($this->dates.' '.$this->times);
                $date2 = new DateTime($this->enddates.' '.$this->endtimes);
            }
        }

        if ($date1 > $date2) {
            $this->setError(Text::_('COM_JEM_EVENT_ERROR_END_BEFORE_START_DATES'));
            return false;
        }

        JemHelper::setEventUtcDates($this);

        // If publish_up does not exist, is empty, or is the unresolved form default 'now'
        if (empty($this->publish_up) || $this->publish_up === 'now') {
            $this->publish_up = !empty($this->created)
                ? $this->created
                : Factory::getDate()->toSql();
        }

        return true;
    }

    private function checkEventSchedule(bool $generated = false): bool
    {
        try {
            JemEventSchedule::validate($this);
            $timezone = JemHelper::getEventTimeZoneName($this);
            if ($generated) {
                JemEventSchedule::adjustGeneratedBounds($this, $timezone);
            }
            JemEventSchedule::synchroniseEnvelope($this);
            if (JemEventSchedule::definition($this) !== null) {
                JemEventSchedule::intervals($this, $timezone, null, null, $generated);
            } else {
                JemEventSchedule::validateLocalBounds($this, $timezone);
            }
            return true;
        } catch (InvalidArgumentException $error) {
            $this->setError(Text::_($error->getMessage()));
            return false;
        }
    }

    protected function hierarchyRecordExists($table, $id)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = ' . (int) $id);
        $db->setQuery($query);

        return (bool) $db->loadResult();
    }

    protected function getHierarchyEvent($id)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array('id', 'parent_event_id', 'dates', 'enddates', 'times', 'endtimes', 'locid'))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' = ' . (int) $id);
        $db->setQuery($query);

        return $db->loadObject();
    }

    protected function hasHierarchyChildren($eventId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('parent_event_id') . ' = ' . (int) $eventId);
        $db->setQuery($query);

        return (int) $db->loadResult() > 0;
    }

    protected function isInsideParentSchedule($parent)
    {
        return $this->isScheduleInside((object) array(
            'dates' => $this->dates,
            'enddates' => $this->enddates,
            'times' => $this->times,
            'endtimes' => $this->endtimes,
        ), $parent);
    }

    protected function isScheduleInside($child, $parent)
    {
        if (empty($parent->dates) || empty($child->dates)) {
            return false;
        }

        [$parentStart, $parentEnd] = $this->getScheduleBounds($parent, true);
        [$childStart, $childEnd] = $this->getScheduleBounds($child, false);

        return $childStart >= $parentStart && $childEnd <= $parentEnd;
    }

    /**
     * Return comparable local schedule boundaries.
     *
     * A programme item with a start time but no explicit end is an instantaneous
     * occurrence. A date-only item occupies its complete day. A parent without
     * an explicit end keeps the complete final day available for its programme.
     */
    protected function getScheduleBounds($event, $isParent)
    {
        $startTime = $this->normaliseScheduleTime(!empty($event->times) ? $event->times : '00:00:00');
        $endDate = !empty($event->enddates) ? $event->enddates : $event->dates;

        if (!empty($event->endtimes)) {
            $endTime = $event->endtimes;
        } elseif (!$isParent && empty($event->enddates) && !empty($event->times)) {
            $endTime = $event->times;
        } else {
            $endTime = '23:59:59';
        }

        return array(
            $event->dates . ' ' . $startTime,
            $endDate . ' ' . $this->normaliseScheduleTime($endTime),
        );
    }

    /**
     * The form stores times as HH:MM, the database returns HH:MM:SS. The bounds
     * are compared as strings, so both sides must use the same format.
     *
     * @param string $time Local schedule time.
     * @return string Time with seconds, preserving existing precision.
     */
    protected function normaliseScheduleTime($time)
    {
        $time = trim((string) $time);

        return preg_match('/^\d{2}:\d{2}$/', $time) ? $time . ':00' : $time;
    }

    /**
     * Prevent edits to a parent from leaving existing programme items outside
     * its schedule or physical venue tree.
     */
    protected function childrenRemainInsideParent()
    {
        if (!$this->hasHierarchyChildren((int) $this->id)) {
            return true;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array('id', 'dates', 'enddates', 'times', 'endtimes', 'locid'))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('parent_event_id') . ' = ' . (int) $this->id);
        $db->setQuery($query);

        foreach ($db->loadObjectList() ?: array() as $child) {
            if (!$this->isScheduleInside($child, $this)) {
                return false;
            }

            if ((int) ($this->locid ?? 0) > 0 && (int) $child->locid > 0
                && !$this->isVenueInHierarchy((int) $child->locid, (int) $this->locid)) {
                return false;
            }
        }

        return true;
    }

    protected function isVenueInHierarchy($venueId, $rootVenueId)
    {
        if ((int) $venueId === (int) $rootVenueId) {
            return true;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('parent_venue_id'))
            ->from($db->quoteName('#__jem_venues'))
            ->where($db->quoteName('id') . ' = ' . (int) $venueId);
        $db->setQuery($query);

        return (int) $db->loadResult() === (int) $rootVenueId;
    }

    protected function isHierarchyDescendant($table, $parentColumn, $candidateId, $recordId)
    {
        if ($candidateId <= 0 || $recordId <= 0) {
            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $seen = array();
        $current = (int) $candidateId;

        while ($current > 0 && count($seen) < 100) {
            if ($current === $recordId || isset($seen[$current])) {
                return true;
            }

            $seen[$current] = true;
            $query = $db->getQuery(true)
                ->select($db->quoteName($parentColumn))
                ->from($db->quoteName($table))
                ->where($db->quoteName('id') . ' = ' . $current);
            $db->setQuery($query);
            $current = (int) $db->loadResult();
        }

        return false;
    }

    /**
     * store method for the Event table.
     */
    public function store($updateNulls = true)
    {
        // Background recurrence and custom-series saves bypass check().
        if ($this->attribs === null || $this->attribs === '') {
            $this->attribs = '{}';
        }

        $generated = empty($this->id) && ($this->_autocreate ?? false) === true;
        if (!$this->checkEventSchedule($generated)) {
            return false;
        }

        $date        = Factory::getDate();
        $user        = JemFactory::getUser();
        $userid      = $user->get('id');
        $app         = Factory::getApplication();
        $jinput      = $app->input;
        $jemsettings = JemHelper::config();
        $db          = Factory::getContainer()->get('DatabaseDriver');

        // Check if we're in the front or back
        if ($app->isClient('administrator')) {
            $backend = true;
        } else {
            $backend = false;
        }
        if ($this->id) {
            // Existing event
            $this->modified = $date->toSql();
            $this->modified_by = $userid;
        } else {
            $this->modified = null;
            if(empty($this->created_by_alias))
                $this->created_by_alias='';
            if(empty($this->language))
                $this->language='';

            // New event
            if (!intval($this->created)) {
                $this->created = $date->toSql();
            }
            if (empty($this->created_by)) {
                $this->created_by = $userid;
            }
        }

        // Check if image was selected
        $previousImagePath = '';
        if ((int) $this->id > 0) {
            $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('image_path'))
                    ->from($db->quoteName('#__jem_events'))
                    ->where($db->quoteName('id') . ' = ' . (int) $this->id)
            );
            $previousImagePath = JemEventImagePath::normaliseRelativeFolder($db->loadResult());
        }
        $this->image_path = JemEventImagePath::normaliseRelativeFolder($this->image_path ?? '');
        $image_dir = JemEventImagePath::absoluteImageFolder($this->image_path);
        $filetypes = $jemsettings->image_filetypes ?: 'jpg,gif,png,webp';
        $allowable = explode(',', strtolower($filetypes));
        array_walk($allowable, function(&$v){$v = trim($v);});
        $images_to_delete = array();
        $uploadedImages = array();
        $replacedImages = array();

        // Process direct uploads in both editors. The frontend upload setting
        // does not restrict authorised administrator image management.
        if ($backend || $jemsettings->imageenabled == 2 || $jemsettings->imageenabled == 1) {
            $file = $jinput->files->get('userfile', array(), 'array');
            $fullFile = $jinput->files->get('fulluserfile', array(), 'array');
            $removeimage = $jinput->getInt('removeimage', 0);
            $removefullimage = $jinput->getInt('removefullimage', 0);
            $imageMaxDimension = $jinput->getInt(
                'image_max_dimension',
                JemImageProfilePolicy::defaultUploadMaxDimension(
                    $jemsettings,
                    JemImageProfilePolicy::EVENT_INTRO
                )
            );
            $fullImageMaxDimension = $jinput->getInt(
                'fullimage_max_dimension',
                JemImageProfilePolicy::defaultUploadMaxDimension(
                    $jemsettings,
                    JemImageProfilePolicy::EVENT_FULL
                )
            );
            $imageRatio = $jinput->getCmd('image_ratio', '');
            $fullImageRatio = $jinput->getCmd('fullimage_ratio', '');
            $datimage = $jinput->getCmd('datimage', '');
            $fullimage = $jinput->getCmd('fullimage', '');

            if (empty($file)) {
                $file2 = $jinput->files->get('jform', array(), 'array');
                if (!empty($file2['userfile'])) {
                    $file = $file2['userfile'];
                }
                if (!empty($file2['fulluserfile'])) {
                    $fullFile = $file2['fulluserfile'];
                }
            }

            if (!empty($file['name']) || !empty($fullFile['name'])) {
                $resolvedImagePath = JemEventImagePath::normaliseRelativeFolder($this->image_path ?? '');
                $this->image_path = $resolvedImagePath !== '' ? $resolvedImagePath : JemEventImagePath::configuredFolderFromEvent($this);

                if (!JemEventImagePath::ensureEventFolders($this->image_path)) {
                    $this->setError(Text::_('COM_JEM_UPLOAD_FAILED'));

                    return false;
                }

                $image_dir = JemEventImagePath::absoluteImageFolder($this->image_path);
            }
            if (!empty($file['name'])) {
                // only on first event, skip on recurrence events
                //if (empty($this->recurrence_first_id)) {
                    $filename = JemImageFilenamePolicy::uploadProfile(
                        $file,
                        $image_dir,
                        JemEventImagePath::absoluteThumbFolder($this->image_path),
                        $jemsettings,
                        JemImageProfilePolicy::EVENT_INTRO,
                        $imageMaxDimension,
                        $imageRatio,
                        'userfile',
                        $uploadedImages,
                        $replacedImages,
                        ['title' => $this->title, 'dates' => $this->dates]
                    );
                    if ($filename === false) {
                        return false;
                    }

                    $images_to_delete[] = $this->datimage; // delete previous image
                    $this->datimage = $filename;
                //}
            } elseif (!empty($removeimage)) {
                // if removeimage is non-zero remove image from event
                // (file will be deleted later (e.g. housekeeping) if unused)
                $images_to_delete[] = $this->datimage;
                $this->datimage = '';
            } elseif (!$this->id && is_null($this->datimage) && !empty($datimage)) {
                // event is a copy so copy datimage too
                if (is_file($image_dir . $datimage)) {
                    // if it's already within image folder it's safe
                    $this->datimage = $datimage;
                }
            }

            if (!empty($fullFile['name'])) {
                $filename = JemImageFilenamePolicy::uploadProfile(
                    $fullFile,
                    $image_dir,
                    JemEventImagePath::absoluteThumbFolder($this->image_path),
                    $jemsettings,
                    JemImageProfilePolicy::EVENT_FULL,
                    $fullImageMaxDimension,
                    $fullImageRatio,
                    'fulluserfile',
                    $uploadedImages,
                    $replacedImages,
                    ['title' => $this->title, 'dates' => $this->dates]
                );
                if ($filename === false) {
                    JemImageFilenamePolicy::finish($uploadedImages, $replacedImages, false);

                    return false;
                }

                $images_to_delete[] = $this->fullimage;
                $this->fullimage = $filename;
            } elseif (!empty($removefullimage)) {
                $images_to_delete[] = $this->fullimage;
                $this->fullimage = '';
            } elseif (!$this->id && is_null($this->fullimage) && !empty($fullimage)) {
                if (is_file($image_dir . $fullimage)) {
                    $this->fullimage = $fullimage;
                }
            }
        }

        foreach (array('datimage', 'fullimage') as $imageField) {
            if (!property_exists($this, $imageField)) {
                continue;
            }

            $image = trim((string) $this->$imageField);
            $safeImage = File::makeSafe(basename($image));
            $format = strtolower(File::getExt($safeImage));
            $currentPath = $image_dir . $safeImage;
            $previousPath = JemEventImagePath::absoluteImageFolder($previousImagePath) . $safeImage;

            if ($image !== ''
                && ($safeImage !== $image
                    || !in_array($format, $allowable, true)
                    || (!File::exists($currentPath) && !File::exists($previousPath)))) {
                $this->$imageField = '';
            }
        }

        if (property_exists($this, 'fullimage_layout') && !in_array($this->fullimage_layout, array('global', 'right', 'header', 'poster', 'hidden'), true)) {
            $this->fullimage_layout = 'global';
        }

        // user check on frontend but not if caused by cleanup function (recurrence)
        if (!$backend && !(isset($this->_autocreate) && ($this->_autocreate === true))) {
            if (!$this->id) {
                $formData = $jinput->post->get('jform', array(), 'array');
                $categories = array_values(array_unique(array_filter(array_map(
                    'intval',
                    (array) ($formData['cats'] ?? array())
                ))));
                $canPublish = !empty($categories);

                // A legacy group may grant one category in a mixed selection.
                foreach ($categories as $categoryId) {
                    if (!$user->can('publish', 'event', 0, $this->created_by, array($categoryId))) {
                        $canPublish = false;
                        break;
                    }
                }

                if (!$canPublish) {
                    $this->published = 0;
                }
            }
        }

        if (!(isset($this->_autocreate) && ($this->_autocreate === true))) {
            $missingImages = JemImagePublicationPolicy::missingForRecord('event', $this, $jemsettings);
            if ($missingImages) {
                JemImageFilenamePolicy::finish($uploadedImages, $replacedImages, false);
                $this->setError(JemImagePublicationPolicy::recordFailureMessage((string) $this->title, $missingImages));

                return false;
            }
        }

        // Recurrence generation calls store() directly, without check(). Never
        // persist UTC values copied from the source event's previous dates.
        JemHelper::setEventUtcDates($this);

        // item must be stored BEFORE image deletion
        require_once JPATH_SITE . '/components/com_jem/classes/imagemetadata.class.php';
        JemImageMetadata::prepareStore($this, 'event');

        $db->transactionStart(true);
        try {
            if ((int) $this->id > 0) {
                $db->setQuery('SELECT id FROM #__jem_events WHERE id=' . (int) $this->id . ' FOR UPDATE')->loadResult();
                if (!in_array('published', $this->preservedEditFields, true) && isset($this->published) && (int) $this->published !== 1) {
                    require_once JPATH_SITE . '/components/com_jem/classes/eventretention.class.php';
                    JemEventRetention::checkDeactivation($db, [(int) $this->id], (int) $this->published);
                }
                $assigned = (int) $db->setQuery('SELECT COALESCE(SUM(reserved_assigned),0) FROM #__jem_register WHERE event='
                    . (int) $this->id)->loadResult();
                if ((int) $this->reservedplaces < $assigned) {
                    throw new DomainException(Text::_('COM_JEM_INV_POOL_IN_USE'));
                }
            }
            $ret = $backend && $this->id && $this->preservedEditFields
                ? $this->storePreservingFields($updateNulls, $this->preservedEditFields)
                : $this->storeWithPublicationAccess($updateNulls, $app, $user, 'event');
            $ret ? $db->transactionCommit(true) : $db->transactionRollback(true);
        } catch (Throwable $error) {
            $db->transactionRollback(true);
            JemImageFilenamePolicy::finish($uploadedImages, $replacedImages, false);
            $this->setError($error->getMessage());
            return false;
        }
        JemImageFilenamePolicy::finish($uploadedImages, $replacedImages, (bool) $ret);
        if ($ret) {
            $this->preservedEditFields = [];
        }
        if ($ret && $images_to_delete) {
            foreach (array_filter(array_unique($images_to_delete)) as $image_to_delete) {
                JemHelper::delete_unused_image_files('event', $image_to_delete, $previousImagePath);
            }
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

        if ($state === 1) {
            $invalidImages = JemImagePublicationPolicy::invalidPublishRecords('event', $pks, JemHelper::config());
            if ($invalidImages) {
                $this->setError(JemImagePublicationPolicy::failureMessage($invalidImages));

                return false;
            }
        }

        $checkin = property_exists($this, 'checked_out') && property_exists($this, 'checked_out_time');
        require_once __DIR__ . '/../classes/spaceavailability.class.php';
        // Joomla's list controller reports success for unpublish/archive on a false return.
        // Let it catch the translated validation exception, but never expose SQL errors.
        try {
            $updated = JemSpaceAvailabilityService::updatePublication(
                $this->_db,
                $pks,
                $state,
                $checkin ? $userId : null
            );
        } catch (RuntimeException $error) {
            throw new RuntimeException(Text::_('COM_JEM_STATUS_UPDATE_FAILED'), 0, $error);
        }

        if ($checkin && count($pks) === $updated) {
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
     * Method to delete a row from the database table by primary key value.
     * After deletion all category relations are deleted from jem_cats_event_relations table.
     *
     * @param  mixed  $pk  An optional primary key value to delete.  If not set the instance property value is used.
     *
     * @param  array  $context  Internal registration audit context; defaults to administrator deletion.
     * @return boolean  True on success.
     *
     * @note   Keep this table-level hook for JEM relation cleanup.
     */
    public function delete($pk = null, array $context = [])
    {
        $id = (int) ($pk ?: $this->id);
        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->transactionStart(true);

        try {
            if (!$this->seriesCleanup && isset($this->getFields()['recurrence_first_id'])) {
                require_once JPATH_SITE . '/components/com_jem/classes/eventretention.class.php';
                $stored = $db->setQuery('SELECT * FROM #__jem_events WHERE id = ' . $id . ' FOR UPDATE')->loadAssoc();
                if (!$stored) {
                    throw new RuntimeException(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
                }
                if ($this->deletionSnapshot !== null) {
                    require_once __DIR__ . '/../classes/housekeepingevents.class.php';
                    if (!hash_equals($this->deletionSnapshot, JemHousekeepingEvents::snapshot($stored))
                        || !JemHousekeepingEvents::allowed((object) $stored)) {
                        throw new DomainException(Text::_('COM_JEM_PAST_EVENTS_REVIEW'));
                    }
                    $reason = JemHousekeepingEvents::blocked($db, $stored, true);
                } else {
                    $reason = JemEventRetention::deletionBlock($db, $stored, true);
                }
                if ($reason !== '') {
                    throw new DomainException(Text::_($reason));
                }
                if (!empty($stored['recurrence_first_id']) && ($this->deletionSnapshot !== null || (int) $stored['published'] === -2)) {
                    require_once JPATH_SITE . '/components/com_jem/classes/recurrencechange.class.php';
                    JemRecurrenceChange::rememberRemovedDate($db, $stored, true);
                }
            }

            (new JemRegistrationService($db))->purgeForEventLocked($id, $context + array(
                'actorId'    => (int) Factory::getApplication()->getIdentity()->id,
                'source'     => 'administrator.event.delete',
                'reasonCode' => 'event_deleted',
            ));
            (new JemNotificationService($db))->cancelPendingReminders(0, $id);

            foreach (array('#__jem_event_prices', '#__jem_capacity_pools', '#__jem_event_space_layouts', '#__jem_event_routes') as $ownedTable) {
                $query = $db->getQuery(true)
                    ->delete($db->quoteName($ownedTable))
                    ->where($db->quoteName('event_id') . ' = ' . $id);
                $db->setQuery($query)->execute();
            }

            if (!parent::delete($pk)) {
                throw new RuntimeException($this->getError() ?: 'Could not delete the JEM event.');
            }

            $query = $db->getQuery(true);
            $query->delete($db->quoteName('#__jem_cats_event_relations'));
            $query->where('itemid = '.$db->quote($id));
            $db->setQuery($query);
            $db->execute();

            $query = $db->getQuery(true)
                ->delete($db->quoteName('#__jem_reminders'))
                ->where($db->quoteName('event_id') . ' = ' . $id);
            $db->setQuery($query)->execute();

            $query = $db->getQuery(true)->delete($db->quoteName('#__jem_links'))
                ->where($db->quoteName('event_id') . ' = ' . $id);
            if (!$db->setQuery($query)->execute()) {
                throw new RuntimeException('Could not delete the event links.');
            }

            $db->transactionCommit(true);
            JemDeletedObjectCleanup::afterDelete($db, 'event' . $id);

            return true;
        } catch (Throwable $e) {
            $db->transactionRollback(true);
            $this->setError($e->getMessage());

            return false;
        }
    }
}
?>
