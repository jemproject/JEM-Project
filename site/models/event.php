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
require_once dirname(__DIR__) . '/classes/registrationcomment.class.php';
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
                        'a.checked_out, a.checked_out_time, a.datimage, a.fullimage, a.fullimage_layout, a.article_id, a.online_meeting_url, a.online_meeting_label, a.version, a.featured, ' .
                        'a.seriesbooking, a.singlebooking, a.meta_keywords, a.meta_description, a.created_by_alias, a.introtext, a.fulltext, a.maxplaces, a.reservedplaces, a.minbookeduser, a.maxbookeduser, a.waitinglist, a.requestanswer, ' .
                        'a.hits, a.language, a.event_status, a.ticket_availability, a.timezone_mode, a.timezone, a.start_utc, a.end_utc, a.recurrence_type, a.recurrence_first_id, a.series_id, a.series_order, a.type_id'));
                $query->from('#__jem_events AS a');

                # Author
                $name = $settings->get('global_regname','1') ? 'u.name' : 'u.username';
                $query->select($name.' AS author');
                $query->join('LEFT', '#__users AS u on u.id = a.created_by');

                # Venue
                $query->select('l.custom1 AS venue1, l.custom2 AS venue2, l.custom3 AS venue3, l.custom4 AS venue4, l.custom5 AS venue5, ' .
                    'l.custom6 AS venue6, l.custom7 AS venue7, l.custom8 AS venue8, l.custom9 AS venue9, l.custom10 AS venue10, ' .
                    'l.id AS locid, l.alias AS localias, l.venue, l.city, l.state, l.url, l.locdescription, l.locimage, ' .
                    'l.attribs AS venue_attribs, ' .
                    'l.postalCode, l.street, l.country, l.map, l.created_by AS venueowner, l.latitude, l.longitude, ' .
                    'l.checked_out AS vChecked_out, l.checked_out_time AS vChecked_out_time, l.published as locpublished, l.timezone AS venue_timezone, l.type_id AS venue_type_id');
                $query->join('LEFT', '#__jem_venues AS l ON a.locid = l.id');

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

                # Convert parameter fields to objects.
                $registry = new Registry;
                $registry->loadString($data->attribs);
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

        return $this->_item[$pk];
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

        $levels = array_filter(
            array_map('intval', JemFactory::getUser()->getAuthorisedViewLevels()),
            static fn (int $level): bool => $level > 0
        );
        if (!$levels) {
            return array();
        }

        $levelsList = implode(',', array_unique($levels));
        $db = Factory::getContainer()->get('DatabaseDriver');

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
        $query->select('cat.title AS category_name, cat.asset_id AS cat_ordering');
        $query->from($db->quoteName('#__contact_details', 'con'));
        $query->join('LEFT', $db->quoteName('#__categories', 'cat') . ' ON ' . $db->quoteName('cat.id') . ' = ' . $db->quoteName('con.catid'));
        $query->where('FIND_IN_SET(con.id, ' . $db->quote($contactIdsPath) . ')');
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
                    'a.checked_out, a.checked_out_time, a.datimage, a.fullimage, a.fullimage_layout, a.online_meeting_url, a.online_meeting_label, a.version, a.featured, ' .
                    'a.seriesbooking, a.singlebooking, a.meta_keywords, a.meta_description, a.created_by_alias, a.introtext, a.fulltext, a.maxplaces, a.reservedplaces, a.minbookeduser, a.maxbookeduser, a.waitinglist, a.requestanswer, ' .
                    'a.hits, a.language, a.event_status, a.timezone_mode, a.timezone, a.start_utc, a.end_utc, a.recurrence_type, a.recurrence_first_id, a.series_id, a.series_order, a.type_id' . ($iduser? ', r.waiting, r.places, r.status':'')))    ;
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
                'l.id AS locid, l.alias AS localias, l.venue, l.city, l.state, l.url, l.locdescription, l.locimage, ' .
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
                    ->select('DISTINCT a.id, a.dates, a.times, a.event_status, a.published, a.publish_up, a.publish_down, a.access')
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
            $registry->loadString($data[0]->attribs);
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
            $query = 'SELECT IF (status > 0, waiting + 1, status) AS status, id, comment, places'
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
                || (isset($row->access) && !in_array((int) $row->access, $levels, true))) {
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
            $events = $this->seriesBookingCandidates($event);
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
                    'e.recurrence_type', 'e.recurrence_first_id', 'e.series_id',
                    'e.seriesbooking', 'e.singlebooking', 'e.minbookeduser', 'e.maxbookeduser',
                    'e.maxplaces', 'e.reservedplaces', 'e.waitinglist',
                    'v.timezone AS venue_timezone',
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
    protected function _doRegister($eventId, $uid, $uip, $status, $places, $comment, &$errMsg, $regid = 0, $respectPlaces = true)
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

            $options = array(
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
     * @return int register id on success, else false
     */
    public function userregister()
    {
        $app = Factory::getApplication('site');
        $user = JemFactory::getUser();
        $jemsettings = JemHelper::config();

        $status  = $app->input->getInt('reg_check', 0);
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

            if(($event->seriesbooking && !$event->singlebooking) || ($event->singlebooking && $checkseries)) {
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

        // Validate every selected event before writing any series registration.
        // Cancellation skips absent rows so a partial series can be released
        // without creating forged "not attending" registrations.
        $registrations = array();
        $excludedSeriesEvents = 0;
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
                JemHelper::isEventRegistrationOpen($e),
                JemHelper::isEventUnregistrationOpen($e)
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

        $pending = array();
        $uip = JemHelper::getStoredIP();

        foreach ($events as $e) {
            $reg = $registrations[(int) $e->id];
            $eventStatus = $status;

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
                'respectPlaces' => true,
                'allowWaiting'  => true,
                'requireNew'    => $status < 0 && !$isCancellation,
            ));
        } catch (Throwable $e) {
            if ($e->getMessage() === JemRegistrationService::CHANGE_UNAVAILABLE) {
                $this->setError(Text::_('COM_JEM_REGISTRATION_CHANGE_UNAVAILABLE'));
                return false;
            }
            $this->setError(Text::_('COM_JEM_ERROR_REGISTRATION'));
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

        return $result;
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
    public function adduser($eventId, $uid, $status, $places, $comment, &$errMsg, $regid = 0, $respectPlaces = true)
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

        $result = $this->_doRegister($eventId, $uid, $uip, $status, $places, $comment, $errMsg, $regid, $respectPlaces);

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

        $query = 'DELETE FROM #__jem_register WHERE event = ' . $event . ' AND uid= ' . $userid;
        try {
            $this->_db->setQuery($query);
            if ($this->_db->execute() === false) {
                throw new RuntimeException('Failed to remove registration.');
            }
        } catch (RuntimeException $e) {
            Log::add(__METHOD__ . ': ' . $e->getMessage(), Log::ERROR, 'JEM');
            throw new Exception(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'), 500, $e);
        }

        return true;
    }
}
?>
