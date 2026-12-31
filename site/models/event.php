<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\ItemModel;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;

require_once JPATH_SITE . '/components/com_jem/classes/filterinput.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/seriesattachments.class.php';

require_once dirname(__DIR__) . '/classes/registrationcancellation.class.php';
require_once dirname(__DIR__) . '/classes/registrationcomment.class.php';
require_once dirname(__DIR__) . '/classes/seriesperiod.class.php';
/**
 * Event-Model
 */
class JemModelEvent extends ItemModel
{
    /**
     * Model context string.
     *
     * @var string
     */
    protected $_context = 'com_jem.event';

    protected $_item = null;

    protected $_registers = null;

    protected $_registerid = null;

    /** @var array Committed cancellation results for the controller. */
    private array $cancellationResults = array();

    /**
     * Load existing plan images for the exact layouts assigned to a visible event.
     * Media is mutable; capacity and layout selection remain in the event snapshot.
     *
     * @param object $event Authorised event loaded by this model.
     * @return array Local plan images with snapshot room and layout labels.
     */
    public function getVenuePlans(object $event): array
    {
        require_once dirname(__DIR__) . '/classes/venuesnapshot.class.php';
        require_once dirname(__DIR__) . '/classes/venueimagepath.class.php';
        $snapshot = JemVenueSnapshot::decode($event);
        $venueId = (int) ($snapshot['venue_id'] ?? 0);
        if ($venueId < 1 || $venueId !== (int) ($event->locid ?? 0)) {
            return [];
        }

        $selected = [];
        foreach ((array) ($snapshot['spaces'] ?? []) as $space) {
            $spaceId = (int) ($space['id'] ?? 0);
            $layoutId = (int) ($space['layout']['id'] ?? 0);
            if ($spaceId > 0 && $layoutId > 0) {
                $selected[$layoutId] = $space;
            }
        }
        if (!$selected) {
            return [];
        }
        $db = $this->getDatabase();
        $query = $db->getQuery(true)->select('l.id, l.venue_space_id, l.image, l.image_alt')
            ->from($db->quoteName('#__jem_venue_layouts', 'l'))
            ->join('INNER', $db->quoteName('#__jem_venue_spaces', 's') . ' ON s.id = l.venue_space_id')
            ->where('s.venue_id = ' . $venueId)
            ->where('l.id IN (' . implode(',', array_keys($selected)) . ')');
        $plans = [];
        foreach ($db->setQuery($query)->loadObjectList() as $layout) {
            $space = $selected[(int) $layout->id];
            $filename = (string) $layout->image;
            if ((int) $space['id'] !== (int) $layout->venue_space_id
                || $filename !== basename(str_replace('\\', '/', $filename))
                || !preg_match('/\.(?:png|jpe?g|gif|webp|avif)$/iD', $filename)) {
                continue;
            }
            $path = JemVenueImagePath::imagePath(
                JemVenueImagePath::layoutFolder($venueId, (int) $space['id'], (int) $layout->id),
                $filename
            );
            if (!is_file(JPATH_SITE . '/' . $path)) {
                continue;
            }
            $plans[] = ['path' => $path, 'space' => (string) ($space['name'] ?? ''),
                'layout' => (string) ($space['layout']['name'] ?? ''), 'alt' => (string) $layout->image_alt];
        }

        return $plans;
    }

    /**
     * Method to auto-populate the model state.
     *
     * Note. Calling getState in this method will result in recursion.
     */
    protected function populateState()
    {
        $app = Factory::getApplication('site');

        // Load state from the request.
        $pk = $app->input->getInt('id', 0);
        $this->setState('event.id', $pk);

        $offset = (int) \JemFilterInput::read($app->input, 'limitstart', 0, 'int');
        $this->setState('list.offset', $offset);

        // Load the parameters.
        $params = $app->getParams('com_jem');
        $this->setState('params', $params);

        $this->setState('filter.language', Multilanguage::isEnabled());
    }

    /**
     * Method to get event data.
     *
     * @param  int  The id of the event.
     * @return mixed  item data object on success, false on failure.
     */
    public function getItem($pk = null)
    {
        // Initialise variables.
        $pk = (!empty($pk)) ? $pk : (int) $this->getState('event.id');

        if ($this->_item === null) {
            $this->_item = array();
        }

        if (!isset($this->_item[$pk]))
        {
            try
            {
                $settings = JemHelper::globalattribs();
                $user     = JemFactory::getUser();
                $levels   = $user->getAuthorisedViewLevels();
                $jemsettings = JemHelper::config();

                $db    = Factory::getContainer()->get('DatabaseDriver');
                $query = $db->getQuery(true);

                # Event
                $query->select(
                    $this->getState('item.select',
                        'a.id, a.id AS did, a.title, a.alias, a.dates, a.enddates, a.times, a.endtimes, a.access, a.attribs, a.metadata, a.contactid,' .
                        'a.custom1, a.custom2, a.custom3, a.custom4, a.custom5, a.custom6, a.custom7, a.custom8, a.custom9, a.custom10, ' .
                        'a.created, a.created_by, a.published, a.publish_up, a.publish_down, a.registra, a.registra_from, a.registra_until, a.unregistra, a.unregistra_until, a.reginvitedonly, ' .
                        'CASE WHEN a.modified = 0 THEN a.created ELSE a.modified END as modified, a.modified_by, ' .
                        'a.checked_out, a.checked_out_time, a.datimage, a.fullimage, a.image_path, a.image_metadata, a.fullimage_layout, a.article_id, a.online_meeting_url, a.online_meeting_label, a.version, a.featured, ' .
                        'a.seriesbooking, a.singlebooking, a.meta_keywords, a.meta_description, a.created_by_alias, a.introtext, a.fulltext, a.maxplaces, a.reservedplaces, a.minbookeduser, a.maxbookeduser, a.waitinglist, a.requestanswer, ' .
                        'a.hits, a.language, a.event_status, a.ticket_availability, a.timezone_mode, a.timezone, a.start_utc, a.end_utc, a.recurrence_type, a.recurrence_first_id, a.series_id, a.series_order, a.inherit, ' .
                        'a.parent_event_id, a.event_tree_order, a.show_in_calendar, a.type_id, a.age_level_id, a.venue_allocation_mode, a.capacity_mode, a.venue_snapshot, a.pricing_mode, a.pricing_revision, a.currency, a.prices_include_tax'));
                $query->from('#__jem_events AS a');

                $query->select('pe.title AS parent_event_title, pe.alias AS parent_event_alias');
                $query->join('LEFT', '#__jem_events AS pe ON pe.id = a.parent_event_id');

                # Author
                $name = $settings->get('global_regname','1') ? 'u.name' : 'u.username';
                $query->select($name.' AS author');
                $query->join('LEFT', '#__users AS u on u.id = a.created_by');

                # Venue
                $query->select('l.custom1 AS venue1, l.custom2 AS venue2, l.custom3 AS venue3, l.custom4 AS venue4, l.custom5 AS venue5, ' .
                    'l.custom6 AS venue6, l.custom7 AS venue7, l.custom8 AS venue8, l.custom9 AS venue9, l.custom10 AS venue10, ' .
                    'l.id AS locid, l.alias AS localias, l.venue, l.city, l.district, l.region, l.state, l.url, l.locdescription, l.locimage, l.image_path AS venue_image_path, l.image_metadata AS venue_image_metadata, l.locimage_alt, ' .
                    'l.attribs AS venue_attribs, ' .
                    'l.postalCode, l.street, l.country, l.map, l.created_by AS venueowner, l.latitude, l.longitude, ' .
                    'l.checked_out AS vChecked_out, l.checked_out_time AS vChecked_out_time, l.published as locpublished, l.timezone AS venue_timezone, l.type_id AS venue_type_id, l.age_level_id AS venue_age_level_id, l.parent_venue_id');
                $query->join('LEFT', '#__jem_venues AS l ON a.locid = l.id');

                $query->select(array(
                    'eal.id AS event_age_id',
                    'eal.title AS event_age_title',
                    'eal.min_age AS event_age_minimum',
                    'eal.max_age AS event_age_maximum',
                    'eal.badge_label AS event_age_label',
                    'eal.badge_background AS event_age_background',
                    'eal.badge_text AS event_age_text',
                    'val.id AS venue_age_id',
                    'val.title AS venue_age_title',
                    'val.min_age AS venue_age_minimum',
                    'val.max_age AS venue_age_maximum',
                    'val.badge_label AS venue_age_label',
                    'val.badge_background AS venue_age_background',
                    'val.badge_text AS venue_age_text',
                ));
                $query->join('LEFT', '#__jem_age_levels AS eal ON eal.id = a.age_level_id');
                $query->join('LEFT', '#__jem_age_levels AS val ON val.id = l.age_level_id');

                # Join over the category tables
                $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.itemid = a.id');
                $query->join('LEFT', '#__jem_categories AS c ON c.id = rel.catid');

                # Type
                $query->select('jt.name AS type_name, jt.icon AS type_icon, jt.color AS type_color, jt.alias AS type_alias, jt.description AS type_description, jt.base_language AS type_base_language, jt.translation_languages AS type_translation_languages, jt.translations AS type_translations');
                $query->join('LEFT', '#__jem_types AS jt ON jt.id = a.type_id AND jt.entity = 1 AND jt.published = 1');

                # Venue Type
                $query->select('jtv.name AS venue_type_name, jtv.icon AS venue_type_icon, jtv.color AS venue_type_color, jtv.alias AS venue_type_alias, jtv.description AS venue_type_description, jtv.base_language AS venue_type_base_language, jtv.translation_languages AS venue_type_translation_languages, jtv.translations AS venue_type_translations');
                $query->join('LEFT', '#__jem_types AS jtv ON jtv.id = l.type_id AND jtv.entity = 3 AND jtv.published = 1');

                if (JemHelper::isContactComponentEnabled()) {
                    # Get contact id
                    $subQuery = $db->getQuery(true);
                    $subQuery->select('MAX(contact.id) AS id');
                    $subQuery->from('#__contact_details AS contact');
                    $subQuery->where('contact.published = 1');
                    $subQuery->where('contact.user_id = a.created_by');

                    # Filter contact by language
                    if ($this->getState('filter.language')) {
                        $subQuery->where('(contact.language in (' . $db->quote(Factory::getApplication()->getLanguage()->getTag()) . ',' . $db->quote('*') . ') OR contact.language IS NULL)');
                    }

                    $query->select('(' . $subQuery . ') as contactid2');
                } else {
                    $query->select('0 AS contactid2');
                }

                $case_when_a  = ' CASE WHEN ';
                $case_when_a .= " a.access IN (" . implode(',',$levels) . ")";
                $case_when_a .= ' THEN 1 ';
                $case_when_a .= ' ELSE 0 ';
                $case_when_a .= ' END as user_has_access_event';

                $case_when_c  = ' CASE WHEN ';
                $case_when_c .= " c.access IN (" . implode(',',$levels) . ")";
                $case_when_c .= ' THEN 1 ';
                $case_when_c .= ' ELSE 0 ';
                $case_when_c .= ' END as user_has_access_category';

                $case_when_l  = ' CASE WHEN ';
                $case_when_l .= " l.access IN (" . implode(',',$levels) . ")";
                $case_when_l .= ' THEN 1 ';
                $case_when_l .= ' ELSE 0 ';
                $case_when_l .= ' END as user_has_access_venue';

                $query->select(array($case_when_a, $case_when_c, $case_when_l));

                # Filter event by language
                /* commented out yet because it's incomplete
                if ($this->getState('filter.language')) {
                    $query->where('a.language in (' . $db->quote(Factory::getApplication()->getLanguage()->getTag()) . ',' . $db->quote('*') . ')');
                }
                */

                $query->where('a.id = ' . (int) $pk);

                ###################
                ## FILTER-ACCESS ##
                ###################

                # Filter by access level - public or with access_level_locked_events active.
                if($jemsettings->access_level_locked_events != "[\"1\"]") {
                    $accessLevels = json_decode($jemsettings->access_level_locked_events, true);
                    $newlevels = array_values(array_unique(array_merge($levels, $accessLevels)));
                    $query->where('a.access IN ('.implode(',', $newlevels).')');
                } else {
                    $query->where('a.access IN ('.implode(',', $levels).')');
                }

                # Filter by access level - public or with access_level_locked_venues active.
                if($jemsettings->access_level_locked_venues != "[\"1\"]") {
                    $accessLevels = json_decode($jemsettings->access_level_locked_venues, true);
                    $newlevels = array_values(array_unique(array_merge($levels, $accessLevels)));
                    $query->where('(l.id IS null OR l.access IN ('.implode(',', $newlevels).'))');
                } else {
                    $query->where('(l.id IS null OR l.access IN ('.implode(',', $levels).'))');
                }

                # Types have their own ACL; events assigned to an inaccessible or unpublished type are hidden.
                $query->where('(a.type_id IS NULL OR a.type_id = 0 OR (jt.id IS NOT NULL AND jt.access IN ('.implode(',', $levels).')))');

                # Filter by published state ==> later.
                //  It would result in too complicated query.
                //  It's easier to get data and check then e.g. for event owner etc.

                # Filter by categories
                $cats = $this->getCategories('all');
                if (!empty($cats)) {
                    $query->where('c.id  IN (' . implode(',', $cats) . ')');
                }

                # Get the item
                //$query->group('a.id');

                // if ($error = $db->getErrorMsg()) {
                //     throw new Exception($error);
                // }
                try
                {
                    $db->setQuery($query);
                    $data = $db->loadObject();

                }
                catch (RuntimeException $e)
                {
                    Factory::getApplication()->enqueueMessage($e->getMessage(), 'notice');
                }

                if (empty($data)) {
                    throw new Exception(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'), 404);
                }

                // A programme item must never expose content through a parent
                // event that the current user cannot view. Check the complete
                // ancestor chain because event trees may contain several levels.
                if (!empty($data->parent_event_id)
                    && !$this->canViewEventAncestors((int) $data->parent_event_id, $user, $levels)) {
                    throw new Exception(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'), 404);
                }

                if (!empty($data->parent_venue_id)
                    && !$this->canViewVenueAncestors((int) $data->parent_venue_id, $user, $levels)) {
                    throw new Exception(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'), 404);
                }

                # Convert parameter fields to objects.
                $registry = new Registry;
                $registry->loadString($data->attribs ?? '{}');
                $data->params = clone JemHelper::globalattribs(); // returns Registry object
                $data->params->merge($registry);

                $registry = new Registry;
                $registry->loadString($data->metadata);
                $data->metadata = $registry;

                JemHelper::applyAssociatedArticleEventContent($data, $levels);

                $registry = new Registry;
                $registry->loadString($data->venue_attribs ?? '{}');
                $data->venue_params = clone JemHelper::globalattribs();
                $data->venue_params->merge($registry);

                $data->categories = $this->getCategories($pk);

                # Compute selected asset permissions.
                $access_edit = $user->can('edit', 'event', $data->id, $data->created_by);
                $access_view = (JemHelper::isEventPublishedNow($data) || ($data->published == 2) || // active and archived event
                    ((in_array((int) $data->published, array(0, 1), true)) && $access_edit) || // unpublished/scheduled for editors,
                    $user->can('publish', 'event', $data->id, $data->created_by)); // all for publishers

                $data->params->set('access-edit', $access_edit);

                # Compute view access permissions.

                # event can be shown if
                #  - user has matching view access level and
                #  - there is at least one category attached user can see and
                #  - publishing state and user permissions allow that (e.g. unpublished event but user is editor, owner, or publisher)
                $data->params->set('access-view', $access_view && !empty($data->categories) && in_array($data->access, $levels));

                JemAgeAccess::decorateEvent($data, $user, $access_edit);
                if (!JemAgeAccess::canViewEvent($data)) {
                    throw new Exception(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'), 404);
                }

                $this->_item[$pk] = $data;
            }
            catch (Exception $e)
            {
                if ($e->getCode() == 404) {
                    // Need to go thru the error handler to allow Redirect to
                    // work.
                    Factory::getApplication()->enqueueMessage($e->getMessage(), 'error');
                    return false;
                }
                else {
                    $this->setError($e);
                    $this->_item[$pk] = false;
                    return false;
                }
            }
        }

        # Get event attachments
        $this->_item[$pk]->attachments = JemSeriesAttachments::forDisplay($this->_item[$pk]);

        # Get event links
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__jem_links'))
            ->where($db->quoteName('event_id') . ' = ' . (int) $this->_item[$pk]->did)
            ->order($db->quoteName('ordering') . ' ASC');
        $db->setQuery($query);
        $links = $db->loadObjectList();

        if ($links) {
            foreach ($links as &$link) {
                // Flatten JSON params into link properties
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
        $this->_item[$pk]->event_links = $links ?: array();

        # Get venue attachments
        $this->_item[$pk]->vattachments = JemAttachment::getAttachments('venue' . $this->_item[$pk]->locid);
        $this->_item[$pk]->child_events = $this->getChildEvents((int) $pk);

        // Define Booked
        $query = $db->getQuery(true);
        $query->select('SUM(places)');
        $query->from('#__jem_register');
        $query->where(array('event = ' . $db->quote($this->_item[$pk]->did), 'waiting = 0', 'status = 1'));
        $db->setQuery($query);
        try {
            $res = (int)$db->loadResult();
        }
        catch (Exception $e) {
            $res = 0;
        }
        $this->_item[$pk]->booked = $res;
        JemOnlineMeeting::prepare($this->_item[$pk]);

        return $this->_item[$pk];
    }

    /**
     * Load the visible programme items directly below an event.
     */
    public function getChildEvents($parentId)
    {
        $parentId = (int) $parentId;
        if ($parentId <= 0) {
            return array();
        }

        $user = JemFactory::getUser();
        $levels = array_map('intval', $user->getAuthorisedViewLevels());
        $levelsList = implode(',', $levels) ?: '0';
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array(
                'e.id', 'e.title', 'e.alias', 'e.dates', 'e.enddates', 'e.times', 'e.endtimes', 'e.created_by',
                'e.parent_event_id', 'e.event_tree_order', 'e.locid', 'e.event_status', 'e.type_id',
                'e.venue_allocation_mode', 'e.capacity_mode', 'e.venue_snapshot',
                'v.venue', 'v.alias AS venue_alias', 'v.parent_venue_id',
                'eal.id AS event_age_id', 'eal.title AS event_age_title', 'eal.min_age AS event_age_minimum',
                'eal.max_age AS event_age_maximum', 'eal.badge_label AS event_age_label',
                'eal.badge_background AS event_age_background', 'eal.badge_text AS event_age_text',
                'val.id AS venue_age_id', 'val.title AS venue_age_title', 'val.min_age AS venue_age_minimum',
                'val.max_age AS venue_age_maximum', 'val.badge_label AS venue_age_label',
                'val.badge_background AS venue_age_background', 'val.badge_text AS venue_age_text',
                "CASE WHEN CHAR_LENGTH(e.alias) THEN CONCAT_WS(':', e.id, e.alias) ELSE e.id END AS slug",
                "CASE WHEN CHAR_LENGTH(v.alias) THEN CONCAT_WS(':', v.id, v.alias) ELSE v.id END AS venueslug",
            ))
            ->from($db->quoteName('#__jem_events', 'e'))
            ->join('LEFT', $db->quoteName('#__jem_venues', 'v') . ' ON v.id = e.locid')
            ->join('LEFT', $db->quoteName('#__jem_age_levels', 'eal') . ' ON eal.id = e.age_level_id')
            ->join('LEFT', $db->quoteName('#__jem_age_levels', 'val') . ' ON val.id = v.age_level_id')
            ->join('LEFT', $db->quoteName('#__jem_types', 't') . ' ON t.id = e.type_id AND t.entity = 1')
            ->where('e.parent_event_id = ' . $parentId)
            ->where(JemHelper::getEventPublicationWhere('e'))
            ->where('e.access IN (' . $levelsList . ')')
            ->where('(v.id IS NULL OR (v.published = 1 AND v.access IN (' . $levelsList . ')))')
            ->where('(e.type_id IS NULL OR e.type_id = 0 OR (t.published = 1 AND t.access IN (' . $levelsList . ')))')
            ->where('EXISTS (SELECT 1 FROM #__jem_cats_event_relations AS hrel INNER JOIN #__jem_categories AS hc ON hc.id = hrel.catid WHERE hrel.itemid = e.id AND hc.published = 1 AND hc.access IN (' . $levelsList . '))')
            ->order(array('e.dates ASC', 'e.times ASC', 'e.event_tree_order ASC', 'e.title ASC'));
        $db->setQuery($query);

        $items = $db->loadObjectList() ?: array();

        return array_values(array_filter($items, function ($item) use ($user, $levels) {
            if (!empty($item->parent_venue_id)
                && !$this->canViewVenueAncestors((int) $item->parent_venue_id, $user, $levels)) {
                return false;
            }

            $canEdit = $user->can('edit', 'event', (int) $item->id, (int) $item->created_by);
            JemAgeAccess::decorateEvent($item, $user, $canEdit);

            return JemAgeAccess::canViewEvent($item);
        }));
    }

    /**
     * Verify visibility of every ancestor of a programme item.
     */
    protected function canViewEventAncestors($parentId, $user, array $levels)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $seen = array();
        $current = (int) $parentId;
        $levels = array_map('intval', $levels);

        while ($current > 0 && count($seen) < 100) {
            if (isset($seen[$current])) {
                return false;
            }
            $seen[$current] = true;

            $query = $db->getQuery(true)
                ->select(array('id', 'parent_event_id', 'created_by', 'access', 'published', 'publish_up', 'publish_down', 'locid', 'type_id'))
                ->from($db->quoteName('#__jem_events'))
                ->where($db->quoteName('id') . ' = ' . $current);
            $db->setQuery($query);
            $ancestor = $db->loadObject();

            if (!$ancestor || !in_array((int) $ancestor->access, $levels, true)) {
                return false;
            }

            $canManage = $user->can('edit', 'event', (int) $ancestor->id, (int) $ancestor->created_by)
                || $user->can('publish', 'event', (int) $ancestor->id, (int) $ancestor->created_by);
            $isVisible = JemHelper::isEventPublishedNow($ancestor) || (int) $ancestor->published === 2 || $canManage;

            if (!$isVisible || empty($this->getCategories((int) $ancestor->id))) {
                return false;
            }

            if (!$this->canViewHierarchyVenue((int) $ancestor->locid, $user, $levels)
                || !$this->canViewHierarchyType((int) $ancestor->type_id, $levels)) {
                return false;
            }

            $current = (int) $ancestor->parent_event_id;
        }

        return $current === 0;
    }

    /**
     * Verify visibility of every venue ancestor used by an event.
     * Public because direct attachment downloads apply the same rule.
     */
    public function canViewVenueAncestors($parentId, $user, array $levels)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $seen = array();
        $current = (int) $parentId;
        $levels = array_map('intval', $levels);

        while ($current > 0 && count($seen) < 100) {
            if (isset($seen[$current])) {
                return false;
            }
            $seen[$current] = true;

            $query = $db->getQuery(true)
                ->select(array('id', 'parent_venue_id', 'created_by', 'access', 'published'))
                ->from($db->quoteName('#__jem_venues'))
                ->where($db->quoteName('id') . ' = ' . $current);
            $db->setQuery($query);
            $venue = $db->loadObject();

            if (!$venue || !in_array((int) $venue->access, $levels, true)) {
                return false;
            }

            $canManage = $user->can('edit', 'venue', (int) $venue->id, (int) $venue->created_by)
                || $user->can('publish', 'venue', (int) $venue->id, (int) $venue->created_by);
            if ((int) $venue->published !== 1 && !$canManage) {
                return false;
            }

            $current = (int) $venue->parent_venue_id;
        }

        return $current === 0;
    }

    /**
     * Verify an event's physical venue and its parent chain.
     */
    protected function canViewHierarchyVenue($venueId, $user, array $levels)
    {
        $venueId = (int) $venueId;
        if ($venueId <= 0) {
            return true;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array('id', 'parent_venue_id', 'created_by', 'access', 'published'))
            ->from($db->quoteName('#__jem_venues'))
            ->where($db->quoteName('id') . ' = ' . $venueId);
        $db->setQuery($query);
        $venue = $db->loadObject();

        if (!$venue || !in_array((int) $venue->access, array_map('intval', $levels), true)) {
            return false;
        }

        $canManage = $user->can('edit', 'venue', (int) $venue->id, (int) $venue->created_by)
            || $user->can('publish', 'venue', (int) $venue->id, (int) $venue->created_by);

        return ((int) $venue->published === 1 || $canManage)
            && $this->canViewVenueAncestors((int) $venue->parent_venue_id, $user, $levels);
    }

    /**
     * Verify an optional event type used by an ancestor event.
     */
    protected function canViewHierarchyType($typeId, array $levels)
    {
        $typeId = (int) $typeId;
        if ($typeId <= 0) {
            return true;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jem_types'))
            ->where($db->quoteName('id') . ' = ' . $typeId)
            ->where($db->quoteName('entity') . ' = 1')
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('access') . ' IN (' . (implode(',', array_map('intval', $levels)) ?: '0') . ')');
        $db->setQuery($query);

        return (int) $db->loadResult() > 0;
    }

     /**
     * Method to get contact data of event.
     *
     * @param  int  The id of the event.
     * @return mixed  items data object on success, false on failure.
     */
    public function getContacts($id = null)
    {
        if (!JemHelper::isContactComponentEnabled()) {
            return array();
        }

        $id = (!empty($id)) ? (int) $id : (int) $this->getState('event.id');

        if (!$id){
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $levels = array_values(array_unique(array_filter(
            array_map('intval', JemFactory::getUser()->getAuthorisedViewLevels()),
            static function ($level) {
                return $level > 0;
            }
        )));
        $levelsList = $levels ? implode(',', $levels) : '0';

        // Get contacts of event
        $query = $db->getQuery(true);
        $query->select($db->quoteName('contactid'))
            ->from($db->quoteName('#__jem_events'))
            ->where($db->quoteName('id') . ' = ' . $id);
        $db->setQuery($query);
        $contactIdsPath = $db->loadResult();

        if (empty($contactIdsPath)) {
            return array();
        }

        // Get data of contacts
        $query = $db->getQuery(true);
        $query->select('con.id AS conid, con.name AS conname, con.con_position AS conposition, con.catid AS concatid, con.telephone AS contelephone, con.mobile AS conmobile,con.email_to AS conemail, con.address AS conaddress, con.suburb AS concity, con.state AS constate, con.country AS concountry, con.webpage AS conwebsite, con.misc as condescription');
        $query->select('cat.title AS category_name, cat.lft AS cat_ordering');
        $query->from($db->quoteName('#__contact_details', 'con'));
        $query->join('INNER', $db->quoteName('#__categories', 'cat') . ' ON ' . $db->quoteName('cat.id') . ' = ' . $db->quoteName('con.catid'));
        $query->where(
            'FIND_IN_SET(' . $db->quoteName('con.id') . ', REPLACE('
            . $db->quote($contactIdsPath) . ', ' . $db->quote(' ') . ', ' . $db->quote('') . ')) > 0'
        );
        $query->where($db->quoteName('con.published') . ' = 1');
        $query->where($db->quoteName('con.access') . ' IN (' . $levelsList . ')');
        $query->where($db->quoteName('cat.extension') . ' = ' . $db->quote('com_contact'));
        $query->where($db->quoteName('cat.published') . ' = 1');
        $query->where($db->quoteName('cat.access') . ' IN (' . $levelsList . ')');
        $query->order('cat_ordering ASC');
        $query->order('con.name ASC');
        $db->setQuery($query);

        try {
            $res = $db->loadObjectList();
        }
        catch (Exception $e) {
            $res = array();
        }

        return $res;
    }

    /**
     * Method to get list recurrence events data.
     *
     * @param  int  The id of the event.
     * @param  int  The id of the parent event.
     * @param  int|null  $status  ATTENDING selects candidate dates for a new series booking.
     * @param  bool  $failOnQueryError  Propagate query failures before registration writes.
     * @return mixed  item data object on success, false on failure.
     */
    public function getListRecurrenceEventsbyId($id, $pk, $datetimeFrom, $iduser = null, $status = null, $failOnQueryError = false)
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
                    'a.created, a.created_by, a.published, a.publish_up, a.publish_down, a.registra, a.registra_from, a.registra_until, a.unregistra, a.unregistra_until, ' .
                    'CASE WHEN a.modified = 0 THEN a.created ELSE a.modified END as modified, a.modified_by, ' .
                    'a.checked_out, a.checked_out_time, a.datimage, a.fullimage, a.image_path, a.image_metadata, a.fullimage_layout, a.online_meeting_url, a.online_meeting_label, a.version, a.featured, ' .
                    'a.seriesbooking, a.singlebooking, a.meta_keywords, a.meta_description, a.created_by_alias, a.introtext, a.fulltext, a.maxplaces, a.reservedplaces, a.minbookeduser, a.maxbookeduser, a.waitinglist, a.requestanswer, ' .
                    'a.hits, a.language, a.event_status, a.timezone_mode, a.timezone, a.start_utc, a.end_utc, a.recurrence_type, a.recurrence_first_id, a.series_id, a.series_order, a.inherit, a.type_id, a.venue_allocation_mode, a.capacity_mode, a.venue_snapshot, a.pricing_mode, a.pricing_revision, a.currency, a.prices_include_tax' . ($iduser? ', r.waiting, r.places, r.status':'')))    ;
            $query->from('#__jem_events AS a');

            # Author
            $name = $settings->get('global_regname','1') ? 'u.name' : 'u.username';
            $query->select($name.' AS author');
            $query->join('LEFT', '#__users AS u on u.id = a.created_by');

            # Contact
            if (JemHelper::isContactComponentEnabled()) {
                $query->select('con.id AS conid, con.name AS conname, con.telephone AS contelephone, con.email_to AS conemail');
                $query->join('LEFT', '#__contact_details AS con ON con.id = a.contactid');
            } else {
                $query->select('0 AS conid, NULL AS conname, NULL AS contelephone, NULL AS conemail');
            }

            # Venue
            $query->select('l.custom1 AS venue1, l.custom2 AS venue2, l.custom3 AS venue3, l.custom4 AS venue4, l.custom5 AS venue5, ' .
                'l.custom6 AS venue6, l.custom7 AS venue7, l.custom8 AS venue8, l.custom9 AS venue9, l.custom10 AS venue10, ' .
                'l.id AS locid, l.alias AS localias, l.venue, l.city, l.district, l.region, l.state, l.url, l.locdescription, l.locimage, l.image_path AS venue_image_path, l.image_metadata AS venue_image_metadata, l.locimage_alt, ' .
                'l.attribs AS venue_attribs, ' .
                'l.postalCode, l.street, l.country, l.map, l.created_by AS venueowner, l.latitude, l.longitude, ' .
                'l.checked_out AS vChecked_out, l.checked_out_time AS vChecked_out_time, l.published as locpublished, l.timezone AS venue_timezone, l.type_id AS venue_type_id');
            $query->join('LEFT', '#__jem_venues AS l ON a.locid = l.id');

            # Join over the category tables
            $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.itemid = a.id');
            $query->join('LEFT', '#__jem_categories AS c ON c.id = rel.catid');

            # Type
            $query->select('jt.name AS type_name, jt.icon AS type_icon, jt.color AS type_color, jt.alias AS type_alias, jt.description AS type_description, jt.base_language AS type_base_language, jt.translation_languages AS type_translation_languages, jt.translations AS type_translations');
            $query->join('LEFT', '#__jem_types AS jt ON jt.id = a.type_id AND jt.published = 1');

            # Venue Type
            $query->select('jtv.name AS venue_type_name, jtv.icon AS venue_type_icon, jtv.color AS venue_type_color, jtv.alias AS venue_type_alias, jtv.description AS venue_type_description, jtv.base_language AS venue_type_base_language, jtv.translation_languages AS venue_type_translation_languages, jtv.translations AS venue_type_translations');
            $query->join('LEFT', '#__jem_types AS jtv ON jtv.id = l.type_id AND jtv.entity = 3 AND jtv.published = 1');

            if (JemHelper::isContactComponentEnabled()) {
                # Get contact id
                $subQuery = $db->getQuery(true);
                $subQuery->select('MAX(contact.id) AS id');
                $subQuery->from('#__contact_details AS contact');
                $subQuery->where('contact.published = 1');
                $subQuery->where('contact.user_id = a.created_by');

                # Filter contact by language
                if ($this->getState('filter.language')) {
                    $subQuery->where('(contact.language in (' . $db->quote(Factory::getApplication()->getLanguage()->getTag()) . ',' . $db->quote('*') . ') OR contact.language IS NULL)');
                }
            }

            # If $iduser is defined, then the events list is filtered by registration of this user
            if($iduser) {
                $query->join('LEFT', '#__jem_register AS r ON r.event = a.id');
                $query->where("r.uid = " . $iduser );
            }

            // Not include the delete event
            $query->where("a.published != -2");

            if (JemHelper::isContactComponentEnabled()) {
                $query->select('(' . $subQuery . ') as contactid2');
            } else {
                $query->select('0 AS contactid2');
            }

            $dateFrom = gmdate('Y-m-d', $datetimeFrom);
            $timeFrom = gmdate('H:i:s', $datetimeFrom);
            $utcFrom = gmdate('Y-m-d H:i:s', $datetimeFrom);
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
            $query->where(
                '((a.start_utc IS NOT NULL AND a.start_utc >= ' . $db->quote($utcFrom) . ')' .
                ' OR (a.start_utc IS NULL AND (a.dates > ' . $db->quote($dateFrom) .
                ' OR (a.dates = ' . $db->quote($dateFrom) . ' AND (a.times IS NULL OR a.times >= ' . $db->quote($timeFrom) . ')))))'
            );
            $booking = !$iduser && $status === JemRegistrationTransition::ATTENDING;
            if ($booking) {
                // Return only the dates needed for the preview and subsequent full validation.
                $allowed = implode(',', array_map('intval', $levels)) ?: '0';
                $query->clear('select')
                    ->select('DISTINCT a.id, a.dates, a.times, a.event_status, a.published, a.publish_up, a.publish_down, a.access, a.parent_event_id, l.parent_venue_id')
                    ->where('c.published = 1 AND c.access IN (' . $allowed . ')')
                    ->where('(l.id IS NULL OR (l.published = 1 AND l.access IN (' . $allowed . ')))')
                    ->where('(a.type_id IS NULL OR a.type_id = 0 OR (jt.id IS NOT NULL AND jt.access IN (' . $allowed . ')))');
                if ($this->getState('filter.language')) {
                    $query->where('a.language IN (' . $db->quote(Factory::getApplication()->getLanguage()->getTag()) . ',' . $db->quote('*') . ')');
                }
            }
            $query->order('a.dates ASC, a.times ASC, a.id ASC');

            try
            {
                $db->setQuery($query);
                $data = $db->loadObjectList();
                if ($booking) {
                    // A partial series row must not replace the selected event in the item cache.
                    return $data;
                }
            }
            catch (RuntimeException $e)
            {
                if ($failOnQueryError) {
                    throw $e;
                }
                Factory::getApplication()->enqueueMessage($e->getMessage(), 'notice');
            }

            if (empty($data)) {
                if(!$iduser) {
                    throw new Exception(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'), 404);
                }else{
                    return false;
                }
            }

            # Convert parameter fields to objects.
            $registry = new Registry;
            $registry->loadString($data[0]->attribs ?? '{}');
            $data[0]->params = clone JemHelper::globalattribs(); // returns Registry object
            $data[0]->params->merge($registry);

            $registry = new Registry;
            $registry->loadString($data[0]->metadata);
            $data[0]->metadata = $registry;

            JemHelper::applyAssociatedArticleEventContent($data[0], $levels);

            $registry = new Registry;
            $registry->loadString($data[0]->venue_attribs ?? '{}');
            $data[0]->venue_params = clone JemHelper::globalattribs();
            $data[0]->venue_params->merge($registry);

            $data[0]->categories = $this->getCategories($pk);

            # Compute selected asset permissions.
            $access_edit = $user->can('edit', 'event', $data[0]->id, $data[0]->created_by);
            $access_view = (JemHelper::isEventPublishedNow($data[0]) || ($data[0]->published == 2) || // active and archived event
                ((in_array((int) $data[0]->published, array(0, 1), true)) && $access_edit) || // unpublished/scheduled for editors,
                $user->can('publish', 'event', $data[0]->id, $data[0]->created_by)); // all for publishers

            $data[0]->params->set('access-edit', $access_edit);

            # Compute view access permissions.

            # event can be shown if
            #  - user has matching view access level and
            #  - there is at least one category attached user can see and
            #  - publishing state and user permissions allow that (e.g. unpublished event but user is editor, owner, or publisher)
            $data[0]->params->set('access-view', $access_view && !empty($data[0]->categories) && in_array($data[0]->access, $levels));

            $this->_item[$pk] = $data[0];
        }
        catch (Exception $e)
        {
            if ($failOnQueryError && $e instanceof RuntimeException) {
                throw $e;
            }
            if ($e->getCode() == 404) {
                // Need to go thru the error handler to allow Redirect to
                // work.
                Factory::getApplication()->enqueueMessage($e->getMessage(), 'error');
                return false;
            }
            else {
                $this->setError($e);
                $this->_item[$pk] = false;
                return false;
            }
        }

        # Get event attachments
        $this->_item[$pk]->attachments = JemSeriesAttachments::forDisplay($this->_item[$pk]);

        # Get venue attachments
        $this->_item[$pk]->vattachments = JemAttachment::getAttachments('venue' . $this->_item[$pk]->locid);

        // Define Booked
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('SUM(places)');
        $query->from('#__jem_register');
        $query->where(array('event = ' . $db->quote($this->_item[$id]->did), 'waiting = 0', 'status = 1'));
        $db->setQuery($query);
        try {
            $res = (int) $db->loadResult();
        }
        catch (Exception $e) {
            $res = 0;
        }
        $this->_item[$id]->booked = $res;

        return $data;
    }

    /**
     * Increment the hit counter for the event.
     *
     * @param  int  Optional primary key of the event to increment.
     * @return boolean  if successful; false otherwise and internal error set.
     */
    public function hit($pk = 0)
    {
        $hitcount = Factory::getApplication()->input->getInt('hitcount', 1);

        if ($hitcount) {
            // Initialise variables.
            $pk = (!empty($pk)) ? $pk : (int) $this->getState('event.id');
            $db = Factory::getContainer()->get('DatabaseDriver');

            try {
                $db->setQuery(
                    'UPDATE #__jem_events'
                    . ' SET hits = hits + 1, last_visit = ' . $db->quote(Factory::getDate()->toSql())
                    . ' WHERE id = ' . (int) $pk
                );
                if ($db->execute() === false) {
                    throw new RuntimeException('Failed to update event hits.');
                }
            } catch (RuntimeException $e) {
                Log::add(__METHOD__ . ': ' . $e->getMessage(), Log::ERROR, 'JEM');
                $this->setError(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));

                return false;
            }
        }

        return true;
    }

    /**
     * Retrieve Categories
     *
     * Due to multi-cat this function is needed
     * filter-index (4) is pointing to the cats
     */
    public function getCategories($id = 0)
    {
        $id = (!empty($id)) ? $id : (int) $this->getState('event.id');

        $user      = JemFactory::getUser();
        //    $userid    = (int)$user->get('id');
        $levels    = $user->getAuthorisedViewLevels();
        //    $app       = Factory::getApplication();
        //    $params    = $app->getParams();
        //    $catswitch = $params->get('categoryswitch', '0');
        $settings  = JemHelper::globalattribs();

        // Query
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);

        $case_when_c  = ' CASE WHEN ';
        $case_when_c .= $query->charLength('c.alias');
        $case_when_c .= ' THEN ';
        $id_c = $query->castAs('CHAR', 'c.id');
        $case_when_c .= $query->concatenate(array($id_c, 'c.alias'), ':');
        $case_when_c .= ' ELSE ';
        $case_when_c .= $id_c.' END as catslug';

        $query->select(array('DISTINCT c.id','c.catname','c.access','c.checked_out AS cchecked_out','c.color',$case_when_c,'c.groupid'));
        $query->from('#__jem_categories as c');
        $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.catid = c.id');

        $query->select(array('ct.icon AS type_icon', 'ct.color AS type_color'));
        $query->join('LEFT', '#__jem_types AS ct ON ct.id = c.type_id AND ct.entity = 2 AND ct.published = 1 AND ct.access IN (' . implode(',', array_map('intval', $levels)) . ')');

        $query->select(array('a.id AS multi'));
        $query->join('LEFT','#__jem_events AS a ON a.id = rel.itemid');

        if ($id != 'all'){
            $query->where('rel.itemid ='.(int)$id);
        }

        $query->where('c.published = 1');

        ###################################
        ## FILTER - MAINTAINER/JEM GROUP ##
        ###################################

        # as maintainter someone who is registered can see a category that has special rights
        # let's see if the user has access to this category.

        //    $query3    = $db->getQuery(true);
        //    $query3 = 'SELECT gr.id'
        //            . ' FROM #__jem_groups AS gr'
        //            . ' LEFT JOIN #__jem_groupmembers AS g ON g.group_id = gr.id'
        //            . ' WHERE g.member = ' . (int) $user->get('id')
        //            //. ' AND ' .$db->quoteName('gr.addevent') . ' = 1 '
        //            . ' AND g.member NOT LIKE 0';
        //    $db->setQuery($query3);
        //    $groupnumber = $db->loadColumn();

        $groups = implode(',', $levels);
        //    $jemgroups = implode(',',$groupnumber);

        //    if ($jemgroups) {
        //        $query->where('(c.access IN ('.$groups.') OR c.groupid IN ('.$jemgroups.'))');
        //    } else {
        $query->where('(c.access IN ('.$groups.'))');
        //    }

        #######################
        ## FILTER - CATEGORY ##
        #######################

        # set filter for top_category
        $top_cat = $this->getState('filter.category_top');

        if ($top_cat) {
            $query->where($top_cat);
        }

        # filter set by day-view
        $requestCategoryId = (int)$this->getState('filter.req_catid');

        if ($requestCategoryId) {
            $query->where('c.id = '.$requestCategoryId);
        }

        # Filter by a single or group of categories.
        $categoryId = $this->getState('filter.category_id');

        if (is_numeric($categoryId)) {
            $type = $this->getState('filter.category_id.include', true) ? '= ' : '<> ';
            $query->where('c.id '.$type.(int) $categoryId);
        }
        elseif (is_array($categoryId) && count($categoryId)) {
            ArrayHelper::toInteger($categoryId);
            $categoryId = implode(',', $categoryId);
            $type = $this->getState('filter.category_id.include', true) ? 'IN' : 'NOT IN';
            $query->where('c.id '.$type.' ('.$categoryId.')');
        }

        ###################
        ## FILTER-SEARCH ##
        ###################

        # define variables
        $filter = $this->getState('filter.filter_type');
        $search = $this->getState('filter.filter_search'); // not escaped

        if (!empty($search)) {
            if (stripos($search, 'id:') === 0) {
                $query->where('c.id = '.(int) substr($search, 3));
            } else {
                $search = $db->Quote('%'.$db->escape($search, true).'%', false); // escape once

                if($search && $settings->get('global_show_filter')) {
                    if ($filter == 4) {
                        $query->where('c.catname LIKE '.$search);
                    }
                }
            }
        }

        $db->setQuery($query);

        try {
            if ($id == 'all'){
                $cats = $db->loadColumn(0);
                $cats = array_unique($cats);
            } else {
                $cats = $db->loadObjectList();
            }
        }
        catch (Exception $e) {
            $cats = false;
        }

        return $cats;
    }

    /**
     * Method to get user registration data if available.
     *
     * @param  bool  $failOnQueryError  Propagate query failures before cancellation writes.
     * @throws RuntimeException When a strict cancellation lookup fails.
     * @access public
     * @return mixed false if not registered, object with id, status, comment else
     *               status -1 if not attending, 0 if invited,
     *               1 if attending, 2 if on waiting list
     */
    public function getUserRegistration($eventId = null, $userid = 0, $failOnQueryError = false)
    {
        // Initialize variables
        $userid = (int)$userid;
        if (empty($userid)) {
            $user = JemFactory::getUser();
            $userid = (int) $user->get('id', 0);
        }

        $eventId = (int)$eventId;
        if (empty($eventId)) {
            $eventId = $this->getState('event.id');
        }

        // usercheck
        // -1 if user will not attend, 0 if invened/unknown, 1 if registeredm 2 if on waiting list
        try {
            $query = 'SELECT IF (status > 0, waiting + 1, status) AS status, id, uid, event, comment, places, revision, pricing_mode, invitation_key'
                . ', reference, currency, subtotal_net, tax_total, grand_total, payment_state'
                . ' FROM #__jem_register'
                . ' WHERE uid = ' . $this->_db->quote($userid)
                . ' AND event = ' . $this->_db->quote($eventId);
            $this->_db->setQuery($query);
            $result = $this->_db->loadObject();
        }
        catch (Exception $e) {
            if ($failOnQueryError) {
                throw $this->cancellationLookupException($e, (int) $eventId);
            }
            $result = false;
        }

        return $result;
    }

    /**
     * Method to check if the user is already registered
     *
     * @access public
     * @return mixed false if not registered, -1 if not attending,
     *               0 if invited, 1 if attending, 2 if on waiting list
     */
    public function getUserIsRegistered($eventId = null)
    {
        $obj = $this->getUserRegistration($eventId);
        if (is_object($obj) && isset($obj->status)) {
            return $obj->status;
        } else {
            return false;
        }
    }

    /**
     * Method to get the registered users
     *
     * @access public
     * @return object
     */
    public function getRegisters($event = false, $status = 1)
    {
        if (empty($event)) {
            return false;
        }

        // avatars should be displayed
        $settings = JemHelper::globalattribs();
        $user     = JemFactory::getUser();
        $db       = Factory::getContainer()->get('DatabaseDriver');

        $avatar = '';
        $join = '';

        if ($settings->get('event_comunoption','0') == 1 && $settings->get('event_comunsolution','0') == 1 && JemHelper::isCommunityBuilderEnabled()) {
            $avatar = ', c.avatar';
            $join = ' LEFT JOIN #__comprofiler as c ON c.user_id = r.uid';
        }

        $name = ', ' . ($settings->get('global_regname','1') ? 'u.name' : 'u.username') . ' as name';

        $where[] = 'event = '. $db->quote($event);
        if (is_numeric($status)) {
            if ($status == 2) {
                $where[] = 'waiting = 1';
                $where[] = 'status = 1';
            } else {
                $where[] = 'waiting = 0';
                $where[] = 'status = ' . (int)$status;
            }
        } elseif ($status !== 'all') {
            $where[] = 'waiting = 0';
            $where[] = 'status = 1';
        }

        // seet order by
        $order = $settings->get('event_show_attendeenames_order','0');
        switch ($order) {
            case 0:
                $order = 'r.id ASC';
                break;
            case 1:
                $order = 'r.id DESC';
                break;
            case 2:
                $order = 'u.id ASC';
                break;
            case 3:
                $order = 'u.id DESC';
                break;
            case 4:
                $order = 'u.username ASC';
                break;
            case 5:
                $order = 'u.username DESC';
                break;
            case 6:
                $order = 'u.name ASC';
                break;
            case 7:
                $order = 'u.name DESC';
                break;
            case 8:
                $order = 'r.status ASC, r.waiting ASC, r.id ASC';
                break;
            case 9:
                $order = 'r.status DESC, r.waiting ASC, r.id ASC';
                break;
        }

        // Get registered users
        $query = $db->getQuery(true);
        $query = 'SELECT IF(r.status = 1 AND r.waiting = 1, 2, r.status) as status, r.uid, r.comment, r.places'
            . $name . $avatar
            . ' FROM #__jem_register AS r'
            . ' LEFT JOIN #__users AS u ON u.id = r.uid'
            . $join
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . $order;
        $db->setQuery($query);

        try {
            $registered = $db->loadObjectList();
        }
        catch (Exception $e) {
            $registered = false;
        }

        return $registered;
    }

    public function setId($id)
    {
        // Set new event ID and wipe data
        $this->_registerid = $id;
    }

    /**
     * Omit age-ineligible secondary dates before the normal visibility loader.
     * Age is assessed on each occurrence's own date, with its event and venue levels.
     * Retained dates still require the complete registration and access checks.
     *
     * @param array $candidates Selected series dates.
     * @param int $primaryId Date on which the participant submitted the form.
     * @param object $user Current participant, never the event creator.
     * @param int &$ageExcluded Count of new bookings excluded by age.
     * @param int &$suspendedExcluded Count excluded by suspension instead of age.
     * @return array Dates to load authoritatively; existing reservations are not changed.
     */
    protected function excludeSeriesAgeRestrictedEvents(
        array $candidates,
        int $primaryId,
        $user,
        int &$ageExcluded,
        int &$suspendedExcluded
    ): array
    {
        $ids = array();
        foreach ($candidates as $candidate) {
            $id = is_object($candidate) ? (int) ($candidate->id ?? 0) : 0;
            if ($id > 0 && $id !== $primaryId) {
                $ids[$id] = $id;
            }
        }
        if (!$ids) {
            return $candidates;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(array(
                'e.id', 'e.dates', 'e.event_status',
                'ea.min_age AS event_age_minimum', 'ea.max_age AS event_age_maximum',
                'va.min_age AS venue_age_minimum', 'va.max_age AS venue_age_maximum',
                'r.status AS registration_status',
            ))
            ->from($db->quoteName('#__jem_events', 'e'))
            ->join('LEFT', $db->quoteName('#__jem_venues', 'v') . ' ON v.id = e.locid')
            ->join('LEFT', $db->quoteName('#__jem_age_levels', 'ea') . ' ON ea.id = e.age_level_id')
            ->join('LEFT', $db->quoteName('#__jem_age_levels', 'va') . ' ON va.id = v.age_level_id')
            ->join('LEFT', $db->quoteName('#__jem_register', 'r') . ' ON r.event = e.id AND r.uid = ' . (int) $user->get('id'))
            ->where('e.id IN (' . implode(',', $ids) . ')');
        $db->setQuery($query);
        $levels = $db->loadObjectList('id');
        $included = $seen = array();
        foreach ($candidates as $candidate) {
            $id = is_object($candidate) ? (int) ($candidate->id ?? 0) : 0;
            if ($id > 0 && isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if ($id !== $primaryId && isset($levels[$id])) {
                $level = JemAgeAccess::decorateEvent($levels[$id], $user);
                if ($level->age_access_state === JemAgeAccess::RESTRICTED) {
                    // An existing confirmed/waiting booking is preserved, not a new exclusion.
                    if (!in_array((int) ($level->registration_status ?? -1), array(1, 2), true)) {
                        if (JemRegistrationAccessPolicy::eventStatusMessage($level) !== '') {
                            ++$suspendedExcluded;
                        } else {
                            ++$ageExcluded;
                        }
                    }
                    continue;
                }
            }
            // Keep the primary date, unknown birthdays and missing rows for ordinary validation.
            $included[] = $candidate;
        }

        return $included;
    }

    /** Select visible dates for a new reservation. Owned cancellations use their own lookup. */
    private function seriesBookingCandidates($event): array
    {
        if (!JemHelper::isEventPublishedNow($event) || !$event->params->get('access-view', false)) {
            return [];
        }

        $rows = $this->getListRecurrenceEventsbyId(
            $event->id,
            $event->recurrence_first_id,
            time(),
            null,
            JemRegistrationTransition::ATTENDING,
            true
        );
        if (!is_array($rows)) {
            throw new RuntimeException(Text::_('COM_JEM_ERROR_REGISTRATION'));
        }

        $user = JemFactory::getUser();
        $levels = array_map('intval', $user->getAuthorisedViewLevels());
        $dates = [];
        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            if ($id < 1) {
                throw new RuntimeException(Text::_('COM_JEM_ERROR_REGISTRATION'));
            }
            if ((isset($row->published) && !JemHelper::isEventPublishedNow($row))
                || (isset($row->access) && !in_array((int) $row->access, $levels, true))
                || (!empty($row->parent_event_id) && !$this->canViewEventAncestors($row->parent_event_id, $user, $levels))
                || (!empty($row->parent_venue_id) && !$this->canViewVenueAncestors($row->parent_venue_id, $user, $levels))) {
                continue;
            }
            $dates[$id] = $row;
        }

        return array_values($dates);
    }

    /** The submitted preview is only a change detector. It never selects the events to reserve. */
    private function seriesBookingSummary(array $events): array
    {
        $dates = [];
        foreach ($events as $event) {
            $dates[(int) $event->id] = trim(($event->dates ?? '') . ' ' . substr((string) ($event->times ?? ''), 0, 5));
        }

        return ['dates' => array_values($dates), 'revision' => hash('sha256', json_encode($dates))];
    }

    /** Show the dates a series response will add, separately from existing bookings. */
    public function getSeriesBookingPreview($event, array $owned): array
    {
        try {
            $anchor = JemSeriesPeriod::anchor($this->_db, $event);
            if ($anchor && !JemSeriesPeriod::acceptsSeries($event, $anchor, time())) {
                return $this->seriesBookingSummary([]);
            }
            $events = $this->seriesBookingCandidates($event);
            if (count($events) > 1) {
                $age = $suspended = 0;
                $events = $this->excludeSeriesAgeRestrictedEvents($events, (int) $event->id, JemFactory::getUser(), $age, $suspended);
            }
            $active = [];
            foreach ($owned as $row) {
                if (in_array(JemRegistrationTransition::logicalStatus($row), [JemRegistrationTransition::ATTENDING, JemRegistrationTransition::WAITING_LIST], true)) {
                    $active[(int) $row->id] = true;
                }
            }
            return $this->seriesBookingSummary(array_filter($events, static function ($row) use ($active, $event) {
                return JemRegistrationAccessPolicy::eventStatusMessage($row) === ''
                    && ((int) $row->id === (int) $event->id || !isset($active[(int) $row->id]));
            }));
        } catch (RuntimeException $exception) {
            return ['dates' => [], 'revision' => 'unavailable'];
        }
    }

    /**
     * Reload every selected occurrence through getItem() so the current user's
     * publication, category, type, venue and view-level decisions are present.
     * The recurrence query is a selector only and must never authorise writes.
     *
     * @param   array   $candidates    Events selected by the registration form.
     * @param   object  $primaryEvent  Fully loaded event used to render the form.
     *
     * @return array|false
     */
    protected function getAuthoritativeRegistrationEvents(array $candidates, $primaryEvent, $userId = 0, $allowOwnedCancellation = false)
    {
        $events = array();
        $seen = array();
        $primaryId = is_object($primaryEvent) ? (int) ($primaryEvent->id ?? 0) : 0;

        foreach ($candidates as $candidate) {
            $candidateId = is_object($candidate) ? (int) ($candidate->id ?? 0) : 0;
            if ($candidateId < 1 || isset($seen[$candidateId])) {
                continue;
            }
            $seen[$candidateId] = true;

            if ($allowOwnedCancellation) {
                $event = $this->getOwnedCancellationEvent($candidateId, (int) $userId);
                if (!$event) {
                    continue;
                }
            } elseif ($candidateId === $primaryId) {
                $event = $primaryEvent;
            } else {
                // getListRecurrenceEventsbyId() may populate this cache with a
                // partial row. Never reuse it for an authorisation decision.
                if (is_array($this->_item)) {
                    unset($this->_item[$candidateId]);
                }
                $event = $this->getItem($candidateId);
            }

            if (!is_object($event) || (int) ($event->id ?? 0) !== $candidateId) {
                return false;
            }

            $events[] = $event;
        }

        return $events ?: false;
    }

    /**
     * Load only the fields needed to release an existing registration which
     * belongs to the current user. This deliberately bypasses view visibility
     * without exposing protected event content.
     *
     * @return object|false False only when no matching registration exists or IDs are invalid.
     * @throws RuntimeException When the lookup fails.
     */
    protected function getOwnedCancellationEvent($eventId, $userId)
    {
        $eventId = (int) $eventId;
        $userId = (int) $userId;
        if ($eventId < 1 || $userId < 1) {
            return false;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select(array(
                    'e.id', 'e.id AS did', 'e.dates', 'e.enddates', 'e.times', 'e.endtimes',
                    'e.timezone_mode', 'e.timezone', 'e.start_utc', 'e.end_utc',
                    'e.registra', 'e.registra_from', 'e.registra_until',
                    'e.unregistra', 'e.unregistra_until', 'e.reginvitedonly',
                    'e.recurrence_type', 'e.recurrence_first_id', 'e.series_id', 'e.attribs',
                    'e.seriesbooking', 'e.singlebooking', 'e.minbookeduser', 'e.maxbookeduser',
                    'e.maxplaces', 'e.reservedplaces', 'e.waitinglist',
                    'e.capacity_mode', 'e.pricing_mode', 'e.venue_snapshot', 'v.timezone AS venue_timezone',
                ))
                ->from($db->quoteName('#__jem_events', 'e'))
                ->join('INNER', $db->quoteName('#__jem_register', 'r')
                    . ' ON r.event = e.id AND r.uid = ' . $userId)
                ->join('LEFT', $db->quoteName('#__jem_venues', 'v') . ' ON v.id = e.locid')
                ->where('e.id = ' . $eventId);
            $db->setQuery($query, 0, 1);
            return $db->loadObject() ?: false;
        } catch (RuntimeException $e) {
            throw $this->cancellationLookupException($e, $eventId);
        }
    }

    /**
     * Keep database details out of frontend messages while retaining a safe diagnostic.
     */
    protected function cancellationLookupException(\Throwable $exception, int $eventId): \RuntimeException
    {
        try {
            JemLog::error('JEM_CANCELLATION_LOOKUP_FAILED', 'Cancellation lookup failed.', [
                'event_id' => $eventId,
                'exception_class' => get_class($exception),
                'exception_code' => (int) $exception->getCode(),
            ]);
        } catch (\Throwable $logException) {
            // A logging failure must not turn a failed lookup into an absent registration.
        }

        return new \RuntimeException(Text::_('COM_JEM_CANCELLATION_LOAD_FAILED'), 0, $exception);
    }

    /**
     * Internal helper to store registration on database
     *
     * @param  int     $eventId  id of event
     * @param  int     $uid      id of user to register
     * @param  mixed   $uip      ip address or false
     * @param  int     $status   registration status
     * @param  int     $places   number to add/cancel places of registration
     * @param  string  $comment  optional comment
     * @param  string &$errMsg   gets a message in error cases
     * @param  int     $regid    id of registration record to change or 0 if new (default)
     * @param  bool    $respectPlaces  if true adapt status/waiting depending on event's free places,
     *                           may return error if no free places and no waiting list
     *
     * @access protected
     * @return int register id on success, else false
     */
    protected function _doRegister($eventId, $uid, $uip, $status, $places, $comment, &$errMsg, $regid = 0, $respectPlaces = true, array $options = array())
    {
        //    $app = Factory::getApplication('site');
        //    $user = JemFactory::getUser();
        //    $jemsettings = JemHelper::config();
        try {
            $registration = (empty($uid) || empty($eventId))
                ? false : $this->getUserRegistration($eventId, $uid, $status < 0);
        } catch (RuntimeException $e) {
            if ($status >= 0) {
                throw $e;
            }
            $errMsg = Text::_('COM_JEM_CANCELLATION_LOAD_FAILED');
            return false;
        }
        $onwaiting = 0;

        try {
            $event = $this->getItem($eventId);
        }
            // some gently error handling
        catch (Exception $e) {
            $event = false;
        }

        if (!$event && $status < 0 && is_object($registration)) {
            try {
                $event = $this->getOwnedCancellationEvent($eventId, $uid);
            } catch (RuntimeException $e) {
                $errMsg = Text::_('COM_JEM_CANCELLATION_LOAD_FAILED');
                return false;
            }
        }

        if (empty($event)) {
            $errMsg = Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND') . ' [id: ' . $eventId  .']';
            return false;
        }

        if (in_array((string) ($event->pricing_mode ?? 'classic'), array('single', 'multiple', 'priced'), true)
            && !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING)) {
            $errMsg = Text::_('COM_JEM_PRICED_REGISTRATION_COMMERCE_READ_ONLY') . ' [id: ' . $eventId . ']';
            return false;
        }

        if (in_array((string) ($event->pricing_mode ?? 'classic'), array('single', 'multiple', 'priced'), true)
            && (int) $status !== JemRegistrationTransition::NOT_ATTENDING) {
            $errMsg = Text::_('COM_JEM_PRICED_REGISTRATION_REQUIRES_ORDER') . ' [id: ' . $eventId . ']';
            return false;
        }

        $oldstat = is_object($registration)
            ? JemRegistrationTransition::logicalStatus($registration)
            : 0;

        // A waiting attendee cannot promote their own registration by posting
        // the attending value rendered by the response form. Keep the row on
        // the waiting list; only the central automatic/manual policy promotes it.
        if ($oldstat === JemRegistrationTransition::WAITING_LIST
            && $status === JemRegistrationTransition::ATTENDING) {
            $status = JemRegistrationTransition::WAITING_LIST;
        }

        if ($status == 2) {
            if ($respectPlaces && !$event->waitinglist) {
                $errMsg = Text::_('COM_JEM_NO_WAITINGLIST');
                return false;
            }
            $onwaiting = 1;
            $status = 1;
        }
        elseif ($respectPlaces && ($oldstat == 1) && ($status == -1) && !$event->unregistra) {
            $errMsg = Text::_('COM_JEM_ERROR_ANNULATION_NOT_ALLOWED') . ' [id: ' . $eventId  .']';
            return false;
        }

        $obj = new stdClass();
        $obj->event = (int)$eventId;
        $obj->status = (int)$status;
        $obj->places = (int)$places;
        $obj->waiting = $onwaiting;
        $obj->uid = (int)$uid;
        // Add users only changes places/status on an existing row. The writer merges
        // omitted fields from the locked registration, including its queue timestamp.
        if (!$regid) {
            $obj->uregdate = gmdate('Y-m-d H:i:s');
            $obj->uip = $uip;
            $obj->comment = $comment;
        }

        try {
            if ($regid) {
                $obj->id = $regid;
            }

            $options += array(
                'actorId' => (int) Factory::getApplication()->getIdentity()->id,
                'source'  => 'registration.model',
                'respectPlaces' => (bool) $respectPlaces,
                'allowWaiting'  => (bool) $respectPlaces,
            );
            if ($regid) {
                $options['requireExisting'] = true;
            } elseif (!is_object($registration)) {
                $options['requireNew'] = true;
            }
            $stored = (new JemRegistrationService($this->_db))->save($obj, $options);
            $result = (int) $stored->after->id;
        }
        catch (Throwable $e) {
            if ($e->getMessage() === JemRegistrationService::CHANGE_UNAVAILABLE) {
                $errMsg = Text::_('COM_JEM_REGISTRATION_CHANGE_UNAVAILABLE');
                return false;
            }
            if (in_array($e->getMessage(), ['COM_JEM_TK_PAID_CHANGE_PERMISSION', 'COM_JEM_TK_SETTLEMENT_REVIEW'], true)) {
                $errMsg = Text::_($e->getMessage());
                return false;
            }
            // we have a unique user-event key so registering twice will fail
            $errMsg = Text::_(($e->getCode() == 1062) ? 'COM_JEM_ALREADY_REGISTERED' : 'COM_JEM_ERROR_REGISTRATION') . ' [id: ' . $eventId  .']';
            return false;
        }

        return $result;
    }

    /**
     * Saves the registration to the database
     *
     * @access public
     * @param bool $previewCancellation Return a cancellation preview without writing.
     * @return int|array|false Registration ID, preview, or failure.
     */
    public function userregister(bool $previewCancellation = false)
    {
        $app = Factory::getApplication('site');
        $user = JemFactory::getUser();
        $jemsettings = JemHelper::config();

        $this->cancellationResults = array();
        $status  = $app->input->getInt('reg_check', 0);
        if ($previewCancellation && $status !== -1) {
            $this->setError(Text::_('COM_JEM_CANCELLATION_REVIEW_CHANGED'));
            return false;
        }
        //    $noreg   = ($status == -1) ? 'on' : 'off';//$app->input->getString('noreg_check', 'off');
        try {
            $comment = JemRegistrationComment::normalise($app->input->get('reg_comment', '', 'raw'));
        } catch (InvalidArgumentException $exception) {
            $this->setError(Text::_($exception->getMessage()));
            return false;
        }
        $regid   = $app->input->getInt('regid', 0);
        try {
            $addplaces = JemRegistrationQuantity::parseOptional($app->input->get('addplaces', null, 'raw'));
            $cancelplaces = JemRegistrationQuantity::parseOptional($app->input->get('cancelplaces', null, 'raw'));
        } catch (InvalidArgumentException $e) {
            $this->setError(Text::_('COM_JEM_ERROR_REGISTRATION'));
            return false;
        }
        $capacityAllocations = (array) $app->input->post->get('capacity_areas', array(), 'array');
        $seatSelection = null;
        if ($status === JemRegistrationTransition::ATTENDING && $app->input->post->exists('seat_selection')) {
            try {
                $seatJson = $app->input->post->get('seat_selection', '', 'raw');
                if (!is_string($seatJson) || strlen($seatJson) > 400000) {
                    throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
                }
                $seatSelection = json_decode($seatJson, true, 2, JSON_THROW_ON_ERROR);
                if (!is_array($seatSelection) || !array_is_list($seatSelection) || count($seatSelection) > 20000) {
                    throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
                }
            } catch (Throwable $error) {
                $this->setError(Text::_('COM_JEM_SEATING_INVALID_SELECTION'));
                return false;
            }
        }
        $checkseries = $app->input->getString('reg_check_series', '0');
        $checkseries = ($checkseries === 'true' || $checkseries === 'on' || $checkseries === '1');
        $uid = (int) $user->get('id');
        $eventId = (int) $this->_registerid;
        $events = array();

        // A visitor can only submit the two choices rendered by the event form.
        // Waiting-list state is calculated by JEM and invitation state is set by a manager.
        if (!in_array($status, array(
            JemRegistrationTransition::NOT_ATTENDING,
            JemRegistrationTransition::ATTENDING,
        ), true)) {
            $this->setError(Text::_('COM_JEM_ATTENDEES_STATUS_UNKNOWN'));
            return false;
        }

        if ($uid < 1) {
            $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));
            return false;
        }

        // Determine intent from the current user's stored response, never from
        // a posted registration ID. A first negative answer creates a zero-place
        // response; cancellation only changes responses that already exist.
        $isCancellation = false;
        if ($status < 0) {
            try {
                $isCancellation = is_object($this->getUserRegistration($eventId, $uid, true));
            } catch (RuntimeException $exception) {
                $this->setError(Text::_('COM_JEM_CANCELLATION_LOAD_FAILED'));
                return false;
            }
        }

        try {
            $event = $this->getItem($eventId);
        }
        catch (Exception $e) {
            $event = false;
        }

        if (!$event && $isCancellation) {
            try {
                $event = $this->getOwnedCancellationEvent($eventId, $uid);
            } catch (RuntimeException $e) {
                $this->setError(Text::_('COM_JEM_CANCELLATION_LOAD_FAILED'));
                return false;
            }
        }

        if (!$event) {
            $this->setError(Text::_($status < 0
                ? 'COM_JEM_REGISTRATION_NOT_FOUND'
                : 'COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND') . ' [id: ' . $eventId . ']');
            return false;
        }

        if (in_array((string) ($event->pricing_mode ?? 'classic'), array('single', 'multiple', 'priced'), true)
            && !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING)) {
            $this->setError(Text::_('COM_JEM_PRICED_REGISTRATION_COMMERCE_READ_ONLY') . ' [id: ' . $eventId . ']');
            return false;
        }

        if (in_array((string) ($event->pricing_mode ?? 'classic'), array('single', 'multiple', 'priced'), true)
            && $status !== JemRegistrationTransition::NOT_ATTENDING) {
            $this->setError(Text::_('COM_JEM_PRICED_REGISTRATION_REQUIRES_ORDER') . ' [id: ' . $eventId . ']');
            return false;
        }
        $isAreaCapacity = (string) ($event->capacity_mode ?? 'classic') === 'areas';

        // Do not bypass suspension on the event used to start the request.
        if ($status === JemRegistrationTransition::ATTENDING
            && JemRegistrationAccessPolicy::eventStatusMessage($event) !== '') {
            $this->setError(Text::sprintf('COM_JEM_EVENT_REGISTRATION_EVENT_MESSAGE', $eventId,
                Text::_(JemRegistrationAccessPolicy::eventStatusMessage($event))));
            return false;
        }

        $isSeriesBooking = false;
        // If event has 'seriesbooking' active and $checkseries is true then get all recurrence events of series from now (register or unregister)
        if($event->recurrence_type || !empty($event->series_id)){

            if ($event->seriesbooking && (!$event->singlebooking || $checkseries)) {
                $isSeriesBooking = true;
                try {
                    if ($status === JemRegistrationTransition::ATTENDING) {
                        $events = $this->seriesBookingCandidates($event);
                        if (!$events) {
                            $this->setError(Text::_('COM_JEM_EVENT_REGISTRATION_CLOSED'));
                            return false;
                        }
                    } else {
                        $events = $this->getListRecurrenceEventsbyId(
                            $event->id,
                            $event->recurrence_first_id,
                            time(),
                            null,
                            null,
                            $status < 0
                        );
                    }
                } catch (RuntimeException $e) {
                    if ($status === JemRegistrationTransition::ATTENDING) {
                        $this->setError(Text::_('COM_JEM_ERROR_REGISTRATION'));
                        return false;
                    }
                    if ($status >= 0) {
                        throw $e;
                    }
                    $this->setError($this->cancellationLookupException($e, $eventId)->getMessage());
                    return false;
                }
            }
        }

        if (!isset($events) || !count ($events)){
            $events [] = clone $event;
        }

        $ageExcluded = $excludedSeriesEvents = 0;
        if ($isSeriesBooking && $status === JemRegistrationTransition::ATTENDING && count($events) > 1) {
            try {
                $events = $this->excludeSeriesAgeRestrictedEvents($events, $eventId, $user, $ageExcluded, $excludedSeriesEvents);
            } catch (RuntimeException $exception) {
                $this->setError(Text::_('COM_JEM_ERROR_REGISTRATION'));
                return false;
            }
            if (!$events) {
                $this->setError(Text::_($ageExcluded > 0
                    ? 'COM_JEM_AGE_ACCESS_REGISTRATION_DENIED' : 'COM_JEM_EVENT_REGISTRATION_CLOSED'));
                return false;
            }
        }

        try {
            $events = $this->getAuthoritativeRegistrationEvents($events, $event, $uid, $isCancellation);
        } catch (RuntimeException $e) {
            if ($status >= 0) {
                throw $e;
            }
            $this->setError(Text::_('COM_JEM_CANCELLATION_LOAD_FAILED'));
            return false;
        }
        if ($events === false) {
            $this->setError(Text::_($status < 0
                ? 'COM_JEM_REGISTRATION_NOT_FOUND'
                : 'COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'));
            return false;
        }

        $now = time();
        $anchor = $isSeriesBooking ? JemSeriesPeriod::anchor($this->_db, $event) : null;
        if ($anchor && $isCancellation && (int) $anchor->unregistra !== 1
            && !JemHelper::isEventUnregistrationOpen($anchor, $now)) {
            $this->setError(Text::_('COM_JEM_ERROR_ANNULATION_NOT_ALLOWED'));
            return false;
        }

        // Validate every selected event before writing any series registration.
        // Cancellation skips absent rows so a partial series can be released
        // without creating forged "not attending" registrations.
        $registrations = array();
        $authorisedEvents = array();
        foreach ($events as $e) {
            if ($isSeriesBooking && $status === JemRegistrationTransition::ATTENDING
                && (int) $e->id !== $eventId
                && JemRegistrationAccessPolicy::eventStatusMessage($e) !== '') {
                ++$excludedSeriesEvents;
                continue;
            }

            try {
                $reg = $this->getUserRegistration($e->id, $uid, $status < 0);
            } catch (RuntimeException $exception) {
                if ($status >= 0) {
                    throw $exception;
                }
                $this->setError(Text::_('COM_JEM_CANCELLATION_LOAD_FAILED'));
                return false;
            }

            // A series request fills missing bookings; other active dates stay unchanged.
            if ($isSeriesBooking && $status === JemRegistrationTransition::ATTENDING
                && (int) $e->id !== $eventId && is_object($reg)
                && in_array(JemRegistrationTransition::logicalStatus($reg), array(
                    JemRegistrationTransition::ATTENDING,
                    JemRegistrationTransition::WAITING_LIST,
                ), true)) {
                continue;
            }

            if ($status === JemRegistrationTransition::ATTENDING && is_object($reg)
                && in_array((string) ($reg->pricing_mode ?? 'classic'), array('single', 'multiple', 'priced'), true)) {
                $this->setError(Text::_('COM_JEM_PRICED_REGISTRATION_REQUIRES_ORDER'));
                return false;
            }

            if ($isCancellation && !is_object($reg)) {
                continue;
            }
            if ($status < 0 && !$isCancellation && is_object($reg)) {
                // A first series answer must not cancel existing reservations
                // on other occurrences or overwrite previously saved answers.
                continue;
            }

            $decision = JemRegistrationAccessPolicy::decide(
                $user,
                $e,
                $jemsettings,
                $reg,
                $status,
                JemHelper::isEventPublishedNow($e),
                $anchor && $status === JemRegistrationTransition::ATTENDING
                    ? JemSeriesPeriod::acceptsSeries($e, $anchor, $now)
                    : JemHelper::isEventRegistrationOpen($e),
                JemHelper::isEventUnregistrationOpen($e),
                (string) ($e->age_access_state ?? JemAgeAccess::UNRESTRICTED)
            );
            if (!$decision->isAllowed()) {
                $message = Text::_($decision->getMessageKey());
                if (JemRegistrationAccessPolicy::eventStatusMessage($e) !== ''
                    && $decision->getReason() === JemRegistrationAccessPolicy::REGISTRATION_CLOSED) {
                    $message = Text::sprintf('COM_JEM_EVENT_REGISTRATION_EVENT_MESSAGE', (int) $e->id, $message);
                }
                $this->setError($message);
                return false;
            }

            $registrations[(int) $e->id] = $reg;
            $authorisedEvents[] = $e;
        }

        if (!$authorisedEvents) {
            $this->setError(Text::_($excludedSeriesEvents
                ? 'COM_JEM_EVENT_REGISTRATION_CLOSED' : 'COM_JEM_REGISTRATION_NOT_FOUND'));
            return false;
        }
        if ($isSeriesBooking && $status === JemRegistrationTransition::ATTENDING) {
            $preview = $app->input->getString('series_revision', '');
            if ($preview !== '' && $preview !== $this->seriesBookingSummary($authorisedEvents)['revision']) {
                $this->setError(Text::_('COM_JEM_SERIES_BOOKING_CHANGED'));
                return false;
            }
        }
        $events = $authorisedEvents;

        if ($isCancellation) {
            return $this->cancelRegistrationResponse($events, $registrations, $cancelplaces, $previewCancellation);
        }
        if ($previewCancellation) {
            return array('required' => false);
        }

        $pending = array();
        $uip = JemHelper::getStoredIP();

        foreach ($events as $e) {
            $reg = $registrations[(int) $e->id];
            $eventStatus = $status;


            if ($isAreaCapacity && $eventStatus > 0) {
                try {
                    $places = JemRegistrationQuantity::areaSelectionTotal($capacityAllocations, $e);
                } catch (InvalidArgumentException $exception) {
                    $this->setError(Text::sprintf(...JemRegistrationQuantity::areaSelectionMessage($exception, $e)));
                    return false;
                }
            } else {
                try {
                    $quantity = JemRegistrationQuantity::resolveResponse(
                        $eventStatus,
                        $addplaces,
                        $cancelplaces,
                        $reg,
                        $e
                    );
                } catch (InvalidArgumentException $exception) {
                    $this->setError(Text::_('COM_JEM_ERROR_REGISTRATION'));
                    return false;
                }

                $places = $quantity->places;
                $eventStatus = $quantity->status;
            }

            if (is_object($reg)
                && JemRegistrationTransition::logicalStatus($reg) === JemRegistrationTransition::WAITING_LIST
                && $eventStatus === JemRegistrationTransition::ATTENDING) {
                $eventStatus = JemRegistrationTransition::WAITING_LIST;
            }

            $row = (object) array(
                'event'    => (int) $e->id,
                'uid'      => $uid,
                'places'   => (int) $places,
                'uregdate' => gmdate('Y-m-d H:i:s'),
                'uip'      => $uip,
                'comment'  => $comment,
            );
            JemRegistrationTransition::applyLogicalStatus($row, $eventStatus);

            if ($reg) {
                $row->id = (int) $reg->id;
            }

            $pending[] = $row;
        }

        try {
            $stored = (new JemRegistrationService($this->_db))->saveMany($pending, array(
                'actorId'      => $uid,
                'source'       => 'site.event.registration_response',
                'respectPlaces'=> true,
                'allowWaiting' => true,
                'requireNew'   => $status < 0 && !$isCancellation,
                'capacityAllocations' => $status < 0 && !$isCancellation ? array() : $capacityAllocations,
                // A chosen physical seat belongs to this occurrence, not every plan in the series.
                'seatSelectionByEvent' => $seatSelection !== null ? [$eventId => $seatSelection] : [],
            ));
        } catch (Throwable $e) {
            if ($e->getMessage() === JemRegistrationService::CHANGE_UNAVAILABLE) {
                $this->setError(Text::_('COM_JEM_REGISTRATION_CHANGE_UNAVAILABLE'));
                return false;
            }
            if ($e instanceof JemManualSeatSelectionRequired) {
                $this->setState('registration.manualSeatArea', $e->area);
                $this->setState('registration.manualSeatEvent', $e->eventId);
                $this->setError(Text::_($e->getMessage()));
                return false;
            }
            if ($e->getMessage() === 'COM_JEM_INV_USE_RESPONSE') {
                $this->setError(Text::_('COM_JEM_INV_USE_RESPONSE'));

                return false;
            }
            $this->setError(Text::_('COM_JEM_ERROR_REGISTRATION') . ': ' . $e->getMessage());
            return false;
        }

        $result = 0;
        $seriesConfirmed = 0;
        $seriesWaiting = 0;
        foreach ($stored as $storedRegistration) {
            if ((int) $storedRegistration->after->event === $eventId || !$result) {
                $result = (int) $storedRegistration->after->id;
            }

            $logicalStatus = JemRegistrationTransition::logicalStatus($storedRegistration->after);
            if ($logicalStatus === JemRegistrationTransition::ATTENDING) {
                ++$seriesConfirmed;
            } elseif ($logicalStatus === JemRegistrationTransition::WAITING_LIST) {
                ++$seriesWaiting;
            }
            Factory::getApplication()->enqueueMessage(
                $logicalStatus === JemRegistrationTransition::NOT_ATTENDING
                    ? Text::_('COM_JEM_UNREGISTERED_USER_IN_EVENT')
                    : Text::_('COM_JEM_REGISTERED_USER_IN_EVENT'),
                'info'
            );
        }

        if ($excludedSeriesEvents > 0) {
            $app->enqueueMessage(Text::sprintf('COM_JEM_SERIES_BOOKING_RESULT',
                $seriesConfirmed, $seriesWaiting, $excludedSeriesEvents), 'notice');
        }
        if ($ageExcluded > 0) {
            $app->enqueueMessage(Text::plural('COM_JEM_SERIES_BOOKING_AGE_EXCLUDED', $ageExcluded), 'notice');
        }

        return $result;
    }

    /**
     * Preview or save the same cancellation quantity for every authorised occurrence.
     *
     * @param array $events Authorised occurrence rows.
     * @param array $registrations Owned registrations indexed by event ID.
     * @param int $quantity Places to cancel per occurrence.
     * @param bool $preview Return a confirmation summary without writing.
     * @return array|int|false Preview, primary registration ID, or failure.
     */
    protected function cancelRegistrationResponse(array $events, array $registrations, int $quantity, bool $preview)
    {
        $app = Factory::getApplication();
        $uid = (int) JemFactory::getUser()->get('id');
        $requestedAreas = (array) $app->input->post->get('cancel_capacity_areas', array(), 'array');
        try {
            $comment = JemRegistrationComment::normalise($app->input->get('reg_comment', '', 'raw'));
        } catch (InvalidArgumentException $exception) {
            $this->setError(Text::_($exception->getMessage()));
            return false;
        }
        $service = new JemRegistrationService($this->_db);
        $rows = $revisions = $allocations = $summary = $identity = $seatSelections = $commercialLines = array();
        $requestedItems = (array) $app->input->post->get('cancel_items', [], 'array');
        $unchangedResponseId = 0;
        try {
            foreach ($events as $event) {
                $id = (int) $event->id;
                $registration = $registrations[$id];
                // Repeating a zero-place negative answer releases no reservation.
                // Access was checked above; keep its row without cancellation writes.
                if ((int) $registration->status === -1 && (int) $registration->places === 0 && $quantity === 0) {
                    $unchangedResponseId = $unchangedResponseId ?: (int) $registration->id;
                    continue;
                }
                $capacity = $service->capacityOptions($id, (int) $registration->id);
                $commercial = null;
                $eventAreas = $requestedAreas;
                if (in_array((string) ($registration->pricing_mode ?? 'classic'), ['single', 'multiple', 'priced'], true)
                    && ($quantity < (int) $registration->places || $requestedItems)) {
                    require_once dirname(__DIR__) . '/classes/pricedcancellation.class.php';
                    $items = JemPricedCancellation::items($this->_db, $registration);
                    $eventItems = $requestedItems;
                    if ($id === (int) $this->_registerid && $app->input->post->getInt('cancel_seats_present') === 1) {
                        require_once dirname(__DIR__) . '/classes/seattariffs.class.php';
                        $eventItems = JemSeatTariffs::cancellation($items, $app->input->post->get('cancel_seats', [], 'array')) ?? $eventItems;
                    }
                    $commercial = JemPricedCancellation::reduce($registration,
                        $items, $quantity,
                        $eventItems, $requestedAreas, (array) $capacity->current);
                    $eventAreas = $commercial['cancelledAreas'];
                    if ($quantity < (int) $registration->places) {
                        $commercialLines[$id] = $commercial['lines'];
                    }
                }
                $reduction = JemRegistrationCancellation::reduce(
                    $event, $registration, $quantity, $eventAreas, (array) $capacity->current
                );
                $row = (object) array('id' => (int) $registration->id, 'event' => $id, 'uid' => $uid,
                    'places' => $reduction['places'],
                    'comment' => $comment);
                foreach ($commercial['fields'] ?? [] as $field => $value) {
                    $row->$field = $value;
                }
                JemRegistrationTransition::applyLogicalStatus($row, $reduction['status']);
                $rows[] = $row;
                $revisions[$id] = max(1, (int) ($registration->revision ?? 1));
                $allocations[$id] = $reduction['allocations'];
                $areas = $commercial['labels'] ?? [];
                if ($commercial && $reduction['remaining'] > 0) {
                    $areas[] = Text::sprintf('COM_JEM_PRICED_CANCELLATION_REMAINING_AMOUNT',
                        $commercial['fields']['grand_total'] . ' ' . $registration->currency);
                }
                foreach ($capacity->options as $option) {
                    $key = $option['key'];
                    if (!empty($reduction['cancelledAreas'][$key])) {
                        $areas[] = (string) $option['area_name'] . ': ' . $reduction['cancelledAreas'][$key];
                    }
                }
                $summary[] = array('eventId' => $id,
                    'label' => Text::sprintf('COM_JEM_CANCELLATION_EVENT', $id) . ' — ' . (string) $event->dates,
                    'quantity' => $quantity, 'remaining' => $reduction['remaining'], 'areas' => array_values(array_unique($areas)));
                if ($id === (int) $this->_registerid && $app->input->post->getInt('cancel_seats_present') === 1) {
                    require_once JPATH_SITE . '/components/com_jem/classes/eventseating.class.php';
                    $snapshot = json_decode((string) ($event->venue_snapshot ?? ''), true);
                    if (($snapshot['seating']['schema'] ?? '') !== 'jem-event-seating/v1') {
                        throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
                    }
                    $owned = (new JemEventSeating($this->_db))->ownedSeats($id, $snapshot, (int) $registration->id);
                    $cancelled = $app->input->post->get('cancel_seats', [], 'array');
                    $seatSelections[$id] = JemSeatAllocation::retainAfterCancellation($owned, $cancelled, $reduction['cancelledAreas']);
                    $cancelledMap = array_fill_keys(array_map('intval', $cancelled), true);
                    foreach ($owned as $seat) {
                        if (isset($cancelledMap[$seat['id']])) {
                            $summary[array_key_last($summary)]['areas'][] = (!empty($seat['zone']) ? $seat['zone'] . ' / ' : '')
                                . Text::_('COM_JEM_SEATING_ROW') . ' ' . $seat['row']
                                . ', ' . Text::_('COM_JEM_SEATING_SEAT') . ' ' . $seat['label'];
                        }
                    }
                }
                require_once JPATH_SITE . '/components/com_jem/classes/ticketservice.class.php';
                $remainingRow = (object) array_merge((array) $registration, (array) $row);
                (new JemTicketService($this->_db))->assertCancellationAdmissions($registration, $remainingRow,
                    $seatSelections[$id] ?? null, $reduction['allocations'], $commercial['lines'] ?? []);
                $identity[$id] = array($registration, $event, $reduction, $seatSelections[$id] ?? null, $commercial);
            }
            if (!$rows && $unchangedResponseId > 0) {
                return $preview ? array('required' => false) : $unchangedResponseId;
            }
            ksort($identity);
            $fingerprint = hash_hmac('sha256', json_encode(array($uid, (int) $this->_registerid, $identity), JSON_THROW_ON_ERROR),
                (string) $app->get('secret'));
            if ($preview) {
                return array('required' => true, 'fingerprint' => $fingerprint, 'events' => $summary,
                    'message' => Text::sprintf('COM_JEM_CANCELLATION_CONFIRM_MESSAGE',
                        Text::plural('COM_JEM_CANCELLATION_PLACES', $quantity),
                        Text::plural('COM_JEM_CANCELLATION_EVENTS', count($summary))));
            }
            if ($app->input->post->getInt('jem_cancel_confirm', 0) !== 1
                || !hash_equals($fingerprint, $app->input->post->getString('jem_cancel_fingerprint', ''))) {
                throw new RuntimeException('COM_JEM_CANCELLATION_REVIEW_CHANGED');
            }
            $this->cancellationResults = $service->saveMany($rows, array(
                'actorId' => $uid, 'source' => 'site.event.registration_response',
                'respectPlaces' => true, 'allowWaiting' => false, 'requireExisting' => true, 'protectAdmission' => true, 'cancellationWrite' => true,
                'expectedRevisions' => $revisions, 'capacityAllocationsByEvent' => $allocations,
                'seatSelectionByEvent' => $seatSelections, 'commercialLinesByEvent' => $commercialLines,
            ));
        } catch (Throwable $exception) {
            $key = $exception->getMessage();
            $this->setError(Text::_(str_starts_with($key, 'COM_JEM_') ? $key : 'COM_JEM_CANCELLATION_REVIEW_CHANGED'));
            return false;
        }
        $result = 0;
        foreach ($this->cancellationResults as $stored) {
            if (!$result || (int) $stored->after->event === (int) $this->_registerid) {
                $result = (int) $stored->after->id;
            }
        }
        return $result;
    }

    /**
     * Return committed cancellation results for notifications and waiting lists.
     *
     * @return array Results from the last successful cancellation batch.
     */
    public function getCancellationResults(): array
    {
        return $this->cancellationResults;
    }

    /**
     * Saves the registration to the database
     *
     * @param  int     $eventId  id of event
     * @param  int     $uid      id of user to register
     * @param  int     $status   registration status
     * @param  string  $comment  optional comment
     * @param  string &$errMsg   gets a message in error cases
     * @param  int     $regid    id of registration record to change or 0 if new (default)
     * @param  bool    $respectPlaces  if true adapt status/waiting depending on event's free places,
     *                           may return error if no free places and no waiting list
     *
     * @access public
     * @return int register id on success, else false
     */
    public function adduser($eventId, $uid, $status, $places, $comment, &$errMsg, $regid = 0, $respectPlaces = true, array $options = array())
    {
        //    $app = Factory::getApplication('site');
        $user = JemFactory::getUser();
        $jemsettings = JemHelper::config();

        // Acting user must be logged in
        if ($user->get('id') < 1) {
            Factory::getApplication()->enqueueMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            return false;
        }

        // IP
        $uip = JemHelper::getStoredIP();

        $options['attendeeOperator'] = $user;
        $result = $this->_doRegister($eventId, $uid, $uip, $status, $places, $comment, $errMsg, $regid, $respectPlaces, $options);

        return $result;
    }

    /**
     * Deletes a registered user
     *
     * @access public
     * @return true on success
     */
    public function delreguser()
    {
        $user   = JemFactory::getUser();
        $userid = (int)$user->get('id');
        $event  = (int)$this->_registerid;

        // Must be logged in
        if ($userid < 1) {
            Factory::getApplication()->enqueueMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            return;
        }

        $registration = $this->getUserRegistration($event);
        if (!$registration || empty($registration->id)) {
            return false;
        }

        try {
            $results = (new JemRegistrationService($this->_db))->cancelByIds(
                array((int) $registration->id),
                $event,
                array(
                    'actorId'   => $userid,
                    'source'    => 'site.event.unregister',
                    'reasonCode'=> 'booking_holder_cancelled',
                )
            );
        } catch (Throwable $e) {
            $this->setError($e->getMessage());
            return false;
        }

        return !empty($results);
    }
}
?>
