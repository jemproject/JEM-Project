<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;

require_once JPATH_SITE . '/components/com_jem/classes/eventrelationshipfilter.class.php';

/**
 * Model-Events
 **/
class JemModelEvents extends ListModel
{
    /**
     * Constructor.
     */
    public function __construct($config = array())
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = array(
                    'alias', 'a.alias',
                    'title', 'a.title',
                    'state', 'a.state',
                    'times', 'a.times',
                    'venue','loc.venue',
                    'city','loc.city',
                    'dates', 'a.dates',
                    'created', 'a.created',
                    'hits', 'a.hits',
                    'last_visit', 'a.last_visit',
                    'event_status', 'a.event_status',
                    'ticket_availability', 'a.ticket_availability',
                    'type_name', 'jt.name',
                    'article_id', 'a.article_id',
                    'id', 'a.id',
                    'catname', 'c.catname',
                    'featured', 'a.featured',
                    'author', 'u.name',
                    'access', 'a.access', 'access_level',
                    'search', 'published', 'search_type',
                    'category_id', 'event_type_id', 'venue_id',
                    'begin', 'end', 'date_match', 'event_tree', 'event_series',
            );
        }

        parent::__construct($config);
    }

    /**
     * Method to auto-populate the model state.
     *
     * @Note  Calling getState in this method will result in recursion.
     */
    protected function populateState($ordering = null, $direction = null)
    {
        $app = Factory::getApplication();

        $search = $this->getUserStateFromRequest($this->context.'.filter_search', 'filter_search');
        $this->setState('filter_search', $search);
        $this->setState('filter.search', $search);

        $published = $this->getUserStateFromRequest($this->context.'.filter_state', 'filter_state', '', 'string');
        $this->setState('filter_state', $published);
        $this->setState('filter.published', $published);

        $filterfield = $this->getUserStateFromRequest($this->context.'.filter_type', 'filter_type', 0, 'int');
        $this->setState('filter_type', $filterfield);
        $this->setState('filter.search_type', $filterfield);

        $categoryId = $this->getUserStateFromRequest($this->context.'.filter_category_id', 'filter_category_id', 0, 'int');
        $this->setState('filter_category_id', $categoryId);
        $this->setState('filter.category_id', $categoryId);

        $eventTypeId = $this->getUserStateFromRequest($this->context.'.filter_event_type_id', 'filter_event_type_id', 0, 'int');
        $this->setState('filter_event_type_id', $eventTypeId);
        $this->setState('filter.event_type_id', $eventTypeId);

        $venueId = $this->getUserStateFromRequest($this->context.'.filter_venue_id', 'filter_venue_id', 0, 'int');
        $this->setState('filter_venue_id', $venueId);
        $this->setState('filter.venue_id', $venueId);

        $begin = $this->getUserStateFromRequest($this->context.'.filter_begin', 'filter_begin', '', 'string');
        $this->setState('filter_begin', $begin);
        $this->setState('filter.begin', $begin);

        $end = $this->getUserStateFromRequest($this->context.'.filter_end', 'filter_end', '', 'string');
        $this->setState('filter_end', $end);
        $this->setState('filter.end', $end);

        $dateMatch = $this->getUserStateFromRequest($this->context . '.filter_date_match', 'filter_date_match', '', 'cmd');
        $this->setState('filter_date_match', $dateMatch);
        $this->setState('filter.date_match', $dateMatch);

        $featured = $this->getUserStateFromRequest($this->context.'.filter_featured', 'filter_featured', '', 'string');
        $this->setState('filter_featured', $featured);
        $this->setState('filter.featured', $featured);

        $access = $this->getUserStateFromRequest($this->context.'.filter.access', 'filter_access', 0, 'int');
        $this->setState('filter_access', $access);
        $this->setState('filter.access', $access);

        foreach (array('event_tree', 'event_series') as $name) {
            $value = $this->getUserStateFromRequest($this->context . '.filter_' . $name, 'filter_' . $name, 'all', 'string');
            $this->setState('filter_' . $name, $value);
            $this->setState('filter.' . $name, $value);
        }

        // Load the parameters.
        $params = ComponentHelper::getParams('com_jem');
        $this->setState('params', $params);

        // List state information. The current session choice still takes precedence.
        $jemConfig        = JemConfig::getInstance()->toRegistry();
        $defaultOrdering  = (string) $jemConfig->get('backend_events_order', 'a.dates');
        $defaultDirection = strtoupper((string) $jemConfig->get('backend_events_direction', 'ASC'));

        if (!in_array($defaultOrdering, $this->filter_fields, true)) {
            $defaultOrdering = 'a.dates';
        }

        if (!in_array($defaultDirection, array('ASC', 'DESC'), true)) {
            $defaultDirection = 'ASC';
        }

        parent::populateState($defaultOrdering, $defaultDirection);

        $this->syncLegacyFilterState($app);

        // Search Tools submits nested raw values; validate before SQL and cache keys.
        foreach (array('event_tree', 'event_series') as $name) {
            $value = $this->state->get('filter.' . $name, 'all');
            $value = $name === 'event_tree'
                ? JemEventRelationshipFilter::normaliseTree($value, 'all')
                : JemEventRelationshipFilter::normaliseSeries($value);
            $this->setState('filter_' . $name, $value);
            $this->setState('filter.' . $name, $value);
            $app->setUserState($this->context . '.filter_' . $name, $value);
            $app->setUserState($this->context . '.filter.' . $name, $value);
        }

        // Search Tools input can bypass the legacy string filter.
        foreach (array('begin', 'end', 'date_match') as $name) {
            $value = $this->state->get('filter.' . $name, '');
            if ($name === 'date_match') {
                $value = $value === 'overlap' ? 'overlap' : '';
            } else {
                $value = is_string($value) ? trim($value) : ($value === null ? '' : 'invalid');
            }
            $this->setState('filter_' . $name, $value);
            $this->setState('filter.' . $name, $value);
            $app->setUserState($this->context . '.filter_' . $name, $value);
            $app->setUserState($this->context . '.filter.' . $name, $value);
        }
    }

    /**
     * Method to get a store id based on model configuration state.
     *
     * This is necessary because the model is used by the component and
     * different modules that might need different sets of data or different
     * ordering requirements.
     *
     * @param string $id A prefix for the store id.
     * @return string A store id.
     */
    protected function getStoreId($id = '')
    {
        // Compile the store id.
        $id .= ':' . $this->getState('filter_search');
        $id .= ':' . $this->getState('filter_state');
        $id .= ':' . $this->getState('filter_type');
        $id .= ':' . $this->getState('filter_category_id');
        $id .= ':' . $this->getState('filter_event_type_id');
        $id .= ':' . $this->getState('filter_venue_id');
        $id .= ':' . $this->getState('filter_begin');
        $id .= ':' . $this->getState('filter_end');
        $id .= ':' . $this->getState('filter_date_match');
        $id .= ':' . $this->getState('filter.event_tree', 'all');
        $id .= ':' . $this->getState('filter.event_series', 'all');
        $id .= ':' . $this->getState('filter_featured');
        $id .= ':' . $this->getState('filter.access');

        return parent::getStoreId($id);
    }

    /**
     * Build an SQL query to load the list data.
     *
     * @return JDatabaseQuery
     */
    protected function getListQuery()
    {
        // Create a new query object.
        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);

        // Select the required fields from the table.
        $query->select($this->getState('list.select', 'a.*'));

        $query->from($db->quoteName('#__jem_events').' AS a');

        // Join the programme parent for hierarchy context in the manager.
        $query->select('tree_parent.title AS parent_event_title, tree_parent.alias AS parent_event_alias');
        $query->join('LEFT', '#__jem_events AS tree_parent ON tree_parent.id = a.parent_event_id');

        // Join over the venue.
        $query->select('loc.venue, loc.city, loc.state, loc.created_by AS venue_created_by, loc.checked_out AS vchecked_out');
        $query->join('LEFT', '#__jem_venues AS loc ON loc.id = a.locid');

        // Join over the users for the checked out user.
        $query->select('uc.name AS editor');
        $query->join('LEFT', '#__users AS uc ON uc.id = a.checked_out');

        // Join over the user who modified the event.
        $query->select('um.name AS modified_by');
        $query->join('LEFT', '#__users AS um ON um.id = a.modified_by');

        // Join over the author & email.
        $query->select('u.email, u.name AS author');
        $query->join('LEFT', '#__users AS u ON u.id = a.created_by');

        // Join over the view access level.
        $query->select('vl.title AS access_level');
        $query->join('LEFT', '#__viewlevels AS vl ON vl.id = a.access');

        // Join over the country.
        $query->select('co.name AS country');
        $query->join('LEFT', '#__jem_countries AS co ON co.iso2 = loc.country');

        // Join over the event type.
        $query->select('jt.name AS type_name');
        $query->join('LEFT', '#__jem_types AS jt ON jt.id = a.type_id AND jt.entity = 1');

        // Filter by published state
        $published = $this->getState('filter_state');
        if (is_numeric($published)) {
            $query->where('a.published = '.(int) $published);
        } elseif ($published === '') {
            $query->where('(a.published IN (0, 1))');
        }

        $featured = $this->getState('filter_featured');
        if ($featured !== '' && is_numeric($featured)) {
            $query->where('a.featured = ' . (int) $featured);
        }

        // Filter by access level.
        if ($access = $this->getState('filter.access')) {
            $query->where('a.access = ' . (int) $access);
        }

        // Filter by exact JEM category.
        $categoryId = (int) $this->getState('filter_category_id');
        if ($categoryId > 0) {
            $query->join('INNER', '#__jem_cats_event_relations AS filter_rel ON filter_rel.itemid = a.id');
            $query->where('filter_rel.catid = ' . $categoryId);
        }

        // Filter by exact event type.
        $eventTypeId = (int) $this->getState('filter_event_type_id');
        if ($eventTypeId > 0) {
            $query->where('a.type_id = ' . $eventTypeId);
        }

        // Filter by exact venue.
        $venueId = (int) $this->getState('filter_venue_id');
        if ($venueId > 0) {
            $query->where('a.locid = ' . $venueId);
        }

        JemEventRelationshipFilter::applyTree($query, $this->getState('filter.event_tree', 'all'));
        JemEventRelationshipFilter::applySeries($query, $this->getState('filter.event_series', 'all'));
        $this->applyDateFilter($query, $db);

        // Filter by search in title
        $filter = $this->getState('filter_type');
        $search = $this->getState('filter_search');

        if (trim((string) $search) !== '') {
            if (stripos($search, 'id:') === 0) {
                $query->where('a.id = '.(int) substr($search, 3));
            } else {
                $search = $db->Quote('%'.$db->escape($search, true).'%');

                if ($search) {
                    switch ($filter) {
                        case 1:
                            /* search event-title or alias */
                            $query->where('(a.title LIKE '.$search.' OR a.alias LIKE '.$search.')');
                            break;
                        case 2:
                            /* search venue */
                            $query->where('loc.venue LIKE '.$search);
                            break;
                        case 3:
                            /* search city */
                            $query->where('loc.city LIKE '.$search);
                            break;
                        case 4:
                            /* search category */
                            /* we need to do that here to get correct counting */
                            $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.itemid = a.id');
                            $query->join('LEFT', '#__jem_categories AS c ON c.id = rel.catid');
                            $query->where('c.catname LIKE '.$search);
                            break;
                        case 5:
                            /* search state */
                            $query->where('loc.state LIKE '.$search);
                            break;
                        case 6:
                            /* search country */
                            $query->where('co.name LIKE '.$search);
                            break;
                        case 7:
                            /* search author */
                            $query->where('u.name LIKE '.$search);
                            break;
                        case 8:
                            /* search all */
                            $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.itemid = a.id');
                            $query->join('LEFT', '#__jem_categories AS c ON c.id = rel.catid');
                            $query->where('(a.title LIKE '.$search.' OR a.alias LIKE '.$search.' OR loc.city LIKE '.$search.' OR loc.state LIKE '.$search.' OR co.name LIKE '.$search.' OR loc.venue LIKE '.$search.' OR c.catname LIKE '.$search.' OR u.name LIKE '.$search.')');
                            break;
                        default:
                            /* search event and location (city, state, country)*/
                            $query->where('(a.title LIKE '.$search.' OR a.alias LIKE '.$search.' OR loc.city LIKE '.$search.' OR loc.state LIKE '.$search.' OR co.name LIKE '.$search.')');
                    }
                }
            }
        }
        $query->group('a.id');

        // Add the list ordering clause.
        $orderCol  = $this->state->get('list.ordering');
        $orderDirn = strtoupper($this->state->get('list.direction'));

        if (!in_array($orderCol, $this->filter_fields, true)) {
            $orderCol = 'a.dates';
        }

        if (!in_array($orderDirn, array('ASC', 'DESC'), true)) {
            $orderDirn = 'ASC';
        }

        $query->order($db->escape($orderCol.' '.$orderDirn));

        return $query;
    }

    /**
     * Restrict the administrator list by inclusive containment or overlap.
     *
     * Invalid input returns no matches; the view displays the validation warning.
     * No dates stored on events are modified.
     *
     * @param QueryInterface    $query Query receiving the date conditions.
     * @param DatabaseInterface $db    Database used to quote date boundaries.
     * @return void
     */
    private function applyDateFilter(QueryInterface $query, DatabaseInterface $db): void
    {
        $error = $this->getDateFilterError();
        $this->setState('filter.date_error', $error);
        if ($error !== '') {
            $query->where('1 = 0');
            return;
        }

        $startDate = $this->getState('filter_begin', '');
        $endDate = $this->getState('filter_end', '');
        if ($startDate === '' && $endDate === '') {
            return;
        }

        if ($this->getState('filter_date_match') === 'overlap') {
            // A missing/legacy-zero end means one day, not an unbounded event.
            $effectiveEndDate = "COALESCE(NULLIF(a.enddates, '0000-00-00'), a.dates)";
            $query->where("a.dates IS NOT NULL AND a.dates <> '0000-00-00'");
            if ($startDate !== '') {
                $query->where($effectiveEndDate . ' >= ' . $db->quote($startDate));
            }
            if ($endDate !== '') {
                $query->where('a.dates <= ' . $db->quote($endDate));
            }
            return;
        }

        // Preserve the existing containment and one-boundary undated policies.
        $effectiveEndDate = 'COALESCE(a.enddates, a.dates)';
        if ($startDate !== '' && $endDate !== '') {
            $query->where('a.dates >= ' . $db->quote($startDate));
            $query->where($effectiveEndDate . ' <= ' . $db->quote($endDate));
        } else {
            if ($startDate !== '') {
                $query->where('(a.dates IS NULL OR a.dates >= ' . $db->quote($startDate) . ')');
            }
            if ($endDate !== '') {
                $query->where(
                    '(' . $effectiveEndDate . ' IS NULL'
                    . ' OR ' . $effectiveEndDate . ' <= ' . $db->quote($endDate) . ')'
                );
            }
        }
    }

    /**
     * Validate optional YYYY-MM-DD boundaries without silently repairing input.
     *
     * @return string Translation key for invalid/reversed dates, or an empty string.
     */
    private function getDateFilterError(): string
    {
        $startDate = $this->getState('filter_begin', '');
        $endDate = $this->getState('filter_end', '');
        foreach (array($startDate, $endDate) as $date) {
            if ($date === '') {
                continue;
            }
            if (
                !is_string($date)
                || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $date)
                || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            ) {
                return 'COM_JEM_EVENTS_FILTER_DATE_INVALID';
            }
        }
        if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
            return 'COM_JEM_EVENTS_FILTER_DATE_REVERSED';
        }
        return '';
    }

    /**
     * Keep existing flat filter URLs compatible with Joomla Search Tools.
     *
     * @param  Joomla\CMS\Application\CMSApplication  $app  Application object.
     *
     * @return void
     */
    private function syncLegacyFilterState($app)
    {
        $filters = array(
            'search'        => array('filter_search', 'filter_search', ''),
            'published'     => array('filter_state', 'filter_state', ''),
            'search_type'   => array('filter_type', 'filter_type', 0),
            'category_id'   => array('filter_category_id', 'filter_category_id', 0),
            'event_type_id' => array('filter_event_type_id', 'filter_event_type_id', 0),
            'venue_id'      => array('filter_venue_id', 'filter_venue_id', 0),
            'begin'         => array('filter_begin', 'filter_begin', ''),
            'end'           => array('filter_end', 'filter_end', ''),
            'date_match'    => array('filter_date_match', 'filter_date_match', ''),
            'event_tree'    => array('filter_event_tree', 'filter_event_tree', 'all'),
            'event_series'  => array('filter_event_series', 'filter_event_series', 'all'),
            'featured'      => array('filter_featured', 'filter_featured', ''),
            'access'        => array('filter_access', 'filter_access', 0),
        );

        foreach ($filters as $name => $filter) {
            [$legacyState, $requestName, $default] = $filter;

            if ($app->getInput()->exists($requestName)) {
                $value = $this->state->get($legacyState, $default);
                $this->setState('filter.' . $name, $value);
                $app->setUserState($this->context . '.filter.' . $name, $value);
            }

            $this->setState($legacyState, $this->state->get('filter.' . $name, $default));
        }
    }

    /**
     * Method to get the userinformation of edited/submitted events
     *
     * @return object
     */
    public function getItems()
    {
        $items  = parent::getItems();

        $filter = $this->getState('filter_type');
        $search = $this->getState('filter_search');

        foreach ($items as $index => $item) {
            $item->categories = $this->getCategories($item->id);

            # check if the item-categories is empty
            # in case of filtering we will unset the items without the reqeusted category

            if (trim((string) $search) !== '') {
                if ($filter == 4) {
                    if (empty($item->categories)) {
                        unset ($items[$index]);
                    }
                }
            }
        }

        JemHelper::getAttendeesNumbers($items); // writes directly into $items

        if ($items) {
            return $items;
        }

        return array();
    }

    /**
     * Retrieve Categories
     *
     * Due to multi-cat this function is needed
     * filter-index (4) is pointing to the cats
     */
    public function getCategories($id)
    {
        $user   = JemFactory::getUser();
        $levels = $user->getAuthorisedViewLevels();

        # Query
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query  = $db->getQuery(true);

        $case_when_c  = ' CASE WHEN ';
        $case_when_c .= $query->charLength('c.alias');
        $case_when_c .= ' THEN ';
        $id_c = $query->castAs('CHAR', 'c.id');
        $case_when_c .= $query->concatenate(array($id_c, 'c.alias'), ':');
        $case_when_c .= ' ELSE ';
        $case_when_c .= $id_c.' END as catslug';

        $query->select(array('DISTINCT c.id','c.catname','c.access','c.path','c.checked_out AS cchecked_out','c.color',$case_when_c));
        $query->from('#__jem_categories as c');
        $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.catid = c.id');

        $query->select(array('a.id AS multi'));
        $query->join('LEFT','#__jem_events AS a ON a.id = rel.itemid');

        $query->where('rel.itemid ='.(int)$id);

        ###################
        ## FILTER-ACCESS ##
        ###################

        # Filter by access level.
        $access = $this->getState('filter.access');

        if ($access){
            $groups = implode(',', $levels);
            $query->where('c.access IN ('.$groups.')');
        }

        ###################
        ## FILTER-SEARCH ##
        ###################

        # define variables
        $filter = $this->getState('filter_type');
        $search = $this->getState('filter_search');

        if (trim((string) $search) !== '') {
            if (stripos($search, 'id:') === 0) {
                $query->where('c.id = ' . (int)substr($search, 3));
            } else {
            /* In case of a search string the db query had already filtered out
             *  all events without a matching caterory.
             * So we can here return all categories of the event
             *  which the user is allowed to see.
             */
            /*
                $search = $db->Quote('%'.$db->escape($search, true).'%');

                if($search) {
                    if ($filter == 4) {
                        $query->where('c.catname LIKE '.$search);
                    }
                }
             */
            }
        }

        $db->setQuery($query);
        $cats = $db->loadObjectList();

        return $cats;
    }
}
