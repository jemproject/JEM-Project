<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once JPATH_SITE . '/components/com_jem/classes/filterinput.class.php';

require_once __DIR__ . '/../classes/listlimit.class.php';
require_once __DIR__ . '/../classes/listorder.class.php';

use Joomla\CMS\Factory;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\String\StringHelper;

/**
 * JEM Component search Model
 *
 * @package JEM
 *
 */
class JemModelSearch extends BaseDatabaseModel
{
    private const ORDER_FIELDS = ['a.dates', 'a.title', 'l.venue', 'l.city', 'l.state', 'c.name', 'a.created'];

    /**
     * Events data array
     *
     * @var array
     */
    protected $_data = null;

    /**
     * Events total count
     *
     * @var integer
     */
    protected $_total = null;

    /**
     * Pagination object
     *
     * @var object
     */
    protected $_pagination = null;

    /**
     * the query
     *
     * @var string
     */
    protected $_query = null;

    /**
     * Constructor
     *
     */
    public function __construct()
    {
        parent::__construct();

        $app = Factory::getApplication();
        $jemsettings = JemHelper::config();
        $this->resetSearchFilters((int) $jemsettings->display_num);

        //get the number of events from database
        [$limit, $limitstart] = \JemListLimit::resolve(
            $app,
            'com_jem.search',
            $jemsettings->display_num,
            $this->isSearchFilterEnabled('limit')
        );

        $this->setState('limit', $limit);
        $this->setState('limitstart', $limitstart);

        $this->loadSearchState();
    }

    /**
     * Pagination only supplies an offset. Keep the field with the keyword and
     * isolate ordering by menu so archived searches retain their date default.
     */
    private function loadSearchState(): void
    {
        $app = Factory::getApplication();
        $field = strtolower((string) JemFilterInput::state($app, 'com_jem.search.filter_type', 'filter_type', 'title'));
        if (!in_array($field, ['title', 'venue', 'city'], true)) {
            $field = 'title';
        }
        $app->setUserState('com_jem.search.filter_type', $field);
        $this->setState('filter_type', $field);

        [$order, $direction] = JemListOrder::resolve(
            $app,
            'com_jem.search.' . (int) ($this->getSearchMenuItem()->id ?? 0),
            self::ORDER_FIELDS,
            'a.dates',
            'ASC',
            $this->getEventSearchScope() === 'archived'
        );
        $this->setState('filter_order', $order);
        $this->setState('filter_order_Dir', $direction);
    }

    /**
     * Resolve the event states allowed by the Search menu, never by visitor input.
     *
     * @return string Published, archived, or all (published and archived).
     */
    public function getEventSearchScope(): string
    {
        $menuitem = $this->getSearchMenuItem();
        $scope = $menuitem ? $menuitem->getParams()->get('search_event_scope', 'published') : 'published';

        return in_array($scope, array('published', 'archived', 'all'), true) ? $scope : 'published';
    }

    /**
     * Get the active menu only when it belongs to this component and view.
     *
     * @return \Joomla\CMS\Menu\MenuItem|null The Search menu or no applicable menu.
     */
    private function getSearchMenuItem()
    {
        $menuitem = Factory::getApplication()->getMenu()->getActive();

        return $menuitem
            && ($menuitem->query['option'] ?? '') === 'com_jem'
            && ($menuitem->query['view'] ?? '') === 'search'
            ? $menuitem
            : null;
    }

    /**
     * Check a control's menu setting; Keywords are always available.
     *
     * @param string $name Request field name.
     * @return bool Whether this filter may affect Search.
     */
    public function isSearchFilterEnabled(string $name): bool
    {
        $menuitem = $this->getSearchMenuItem();
        $params = $menuitem ? $menuitem->getParams() : Factory::getApplication()->getParams();
        $options = [
            'filter_category' => 'category', 'filter_venue_id' => 'venue',
            'filter_type_id' => 'eventtype', 'filter_continent' => 'continent',
            'filter_country' => 'country', 'filter_state' => 'state',
            'filter_city' => 'city', 'filter_date_from' => 'date_from',
            'filter_date_to' => 'date_to', 'limit' => 'limit',
        ];
        if (!isset($options[$name])) {
            return $name === 'filter_search';
        }

        // Honor old menu settings until the new individual options are saved.
        $default = 1;
        if ($name === 'filter_date_from' || $name === 'filter_date_to') {
            $default = (int) $params->get('filter_show_dates', 1);
        } elseif ($name === 'filter_city' || $name === 'filter_state') {
            $default = (int) $params->get('filter_show_country', 1);
        }

        $value = $params->get('filter_show_' . $options[$name], '');

        return $value === '' ? (bool) $default : (bool) $value;
    }

    /**
     * Read enabled visitor filters, ignoring URL/session values for disabled controls.
     *
     * @param string $name Request field name.
     * @param mixed $default Unset/disabled fallback.
     * @param string $type Joomla input filter.
     * @return mixed Effective filter value; does not alter mandatory visibility rules.
     */
    public function getSearchFilter(string $name, $default = '', string $type = 'string')
    {
        if (!$this->isSearchFilterEnabled($name)) {
            Factory::getApplication()->setUserState('com_jem.search.' . $name, $default);
            return $default;
        }
        if (in_array($name, ['filter_country', 'filter_state', 'filter_city'], true)
            && !$this->isLocationFilterAvailable($name)
        ) {
            Factory::getApplication()->setUserState('com_jem.search.' . $name, $default);
            return $default;
        }

        return JemFilterInput::state(Factory::getApplication(), 'com_jem.search.' . $name, $name, $default, $type);
    }

    /**
     * Enable a geographic control only after all preceding enabled controls have values.
     *
     * @param string $name Geographic request field.
     * @return bool Whether the visitor may select this level.
     */
    public function isLocationFilterAvailable(string $name): bool
    {
        if (!$this->isSearchFilterEnabled($name)) {
            return false;
        }
        return $this->getLocationPrerequisite($name) === '';
    }

    /**
     * Find the first enabled geographic parent still awaiting a selection.
     *
     * @param string $name Geographic request field.
     * @return string Missing parent field name, or empty when selection is available.
     */
    public function getLocationPrerequisite(string $name): string
    {
        foreach (['filter_continent', 'filter_country', 'filter_state', 'filter_city'] as $parent) {
            if ($parent === $name) {
                break;
            }
            if ($this->isSearchFilterEnabled($parent) && $this->getSearchFilter($parent) === '') {
                return $parent;
            }
        }

        return '';
    }

    /**
     * Clear every visitor filter, including hidden controls, on an explicit Clear submission.
     *
     * @param int $defaultLimit Configured JEM page size.
     * @return void Menu settings, publication scope and permissions are not modified.
     */
    private function resetSearchFilters(int $defaultLimit): void
    {
        $app = Factory::getApplication();
        if (!$app->input->post->getBool('search_reset', false)) {
            return;
        }
        $defaults = [
            'filter_search' => '', 'filter_type' => 'title', 'filter_category' => 1,
            'filter_type_id' => 0, 'filter_venue_id' => 0, 'filter_continent' => '',
            'filter_country' => '', 'filter_state' => '', 'filter_city' => '',
            'filter_date_from' => '', 'filter_date_to' => '', 'limit' => $defaultLimit, 'limitstart' => 0,
        ];
        foreach ($defaults as $name => $value) {
            $app->input->set($name, $value);
            $app->setUserState('com_jem.search.' . $name, $value);
        }
    }

    /**
     * Build the shared event-state condition for Search results and filter options.
     *
     * Publication windows apply to published events, not to explicitly archived ones.
     *
     * @return string Parenthesized SQL predicate using the event alias a.
     */
    private function getSearchPublicationWhere(): string
    {
        $scope = $this->getEventSearchScope();
        if ($scope === 'archived') {
            return '(a.published = 2)';
        }

        $published = JemHelper::getEventPublicationWhere('a');

        return $scope === 'all'
            ? '((' . $published . ') OR a.published = 2)'
            : '(' . $published . ')';
    }

    /**
     * Method to get the Events
     *
     * @access public
     * @return array
     */
    public function getData()
    {
        $pop = Factory::getApplication()->input->getBool('pop', false);

        // Lets load the content if it doesn't already exist
        if (empty($this->_data)) {
            $query = $this->_buildQuery();

            if ($pop) {
                $this->_data = $this->_getList($query);
            } else {
                $pagination = $this->getPagination();
                $this->_data = $this->_getList($query, $pagination->limitstart, $pagination->limit);
            }

            $user = JemFactory::getUser();
            $levels = $user->getAuthorisedViewLevels();

            foreach ($this->_data as $i => $item) {
                JemHelper::applyAssociatedArticleEventContentToEvents(array($item), $levels);

                $item->categories = $this->getCategories($item->id);

                //remove events without categories (users have no access to them)
                if (empty($item->categories)) {
                    unset($this->_data[$i]);
                    continue;
                }

                $canEdit = $user->can('edit', 'event', (int) $item->id, (int) $item->created_by);
                JemAgeAccess::decorateEvent($item, $user, $canEdit);
                if (!JemAgeAccess::canViewEvent($item)) {
                    unset($this->_data[$i]);
                }
            }
        }

        return $this->_data;
    }

    /**
     * Method to get a pagination object for the events
     *
     * @access public
     * @return integer
     */
    public function getPagination()
    {
        // Lets load the content if it doesn't already exist
        if (empty($this->_pagination)) {
            $this->_pagination = new Pagination($this->getTotal(), $this->getState('limitstart'), $this->getState('limit'));
            $this->_pagination->setAdditionalUrlParam('option', 'com_jem');
            $this->_pagination->setAdditionalUrlParam('view', 'search');
            $this->_pagination->setAdditionalUrlParam('task', null);
            $menuitem = $this->getSearchMenuItem();
            if ($menuitem) {
                $this->_pagination->setAdditionalUrlParam('Itemid', (int) $menuitem->id);
            }
        }

        return $this->_pagination;
    }

    /**
     * Build the query
     *
     * @access private
     * @return string
     */
    protected function _buildQuery()
    {
        if (empty($this->_query)) {
            # Get the WHERE and ORDER BY clauses for the query
            $where   = $this->_buildWhere();
            $orderby = $this->_buildOrderBy();

            # Get Events from Database
            $this->_query = 'SELECT a.id, a.dates, a.enddates, a.times, a.endtimes, a.timezone_mode, a.timezone, a.start_utc, a.end_utc, a.title, a.event_status, a.ticket_availability, a.reservedplaces, a.registra_from, a.registra_until, a.created, a.created_by, a.created_by_alias, a.locid, a.published, a.access,'
                          . ' a.recurrence_type, a.recurrence_first_id, a.series_id, a.series_order, a.recurrence_byday, a.recurrence_counter, a.recurrence_limit, a.recurrence_limit_date, a.recurrence_number,'
                          . ' a.alias, a.attribs, a.article_id, a.checked_out ,a.checked_out_time, a.contactid, a.datimage, a.image_path, a.featured, a.hits, a.language, a.version,'
                          . ' a.custom1, a.custom2, a.custom3, a.custom4, a.custom5, a.custom6, a.custom7, a.custom8, a.custom9, a.custom10,'
                          . ' a.introtext, a.fulltext, a.registra, a.unregistra, a.maxplaces, a.waitinglist, a.metadata, a.meta_keywords, a.meta_description, a.modified, a.modified_by,'
                          . ' l.id AS l_id, l.venue, l.street, l.postalCode, l.city, l.state, l.country, l.url, l.timezone AS venue_timezone, l.published AS l_published,'
                          . ' l.alias AS l_alias, l.checked_out AS l_checked_out, l.checked_out_time AS l_checked_out_time, l.created AS l_created, l.created_by AS l_createdby,'
                          . ' l.custom1 AS l_custom1, l.custom2 AS l_custom2, l.custom3 AS l_custom3, l.custom4 AS l_custom4, l.custom5 AS l_custom5, l.custom6 AS l_custom6, l.custom7 AS l_custom7, l.custom8 AS l_custom8, l.custom9 AS l_custom9, l.custom10 AS l_custom10,'
                          . ' l.locdescription, l.locimage, l.image_path AS venue_image_path, l.locimage_alt, l.latitude, l.longitude, l.map, l.meta_description AS l_meta_description, l.meta_keywords AS l_meta_keywords, l.modified AS l_modified, l.modified_by AS l_modified_by,'
                          . ' l.publish_up AS l_publish_up, l.publish_down AS l_publish_down, l.version AS l_version,'
                          . ' eal.id AS event_age_id, eal.title AS event_age_title, eal.min_age AS event_age_minimum, eal.max_age AS event_age_maximum, eal.badge_label AS event_age_label, eal.badge_background AS event_age_background, eal.badge_text AS event_age_text,'
                          . ' val.id AS venue_age_id, val.title AS venue_age_title, val.min_age AS venue_age_minimum, val.max_age AS venue_age_maximum, val.badge_label AS venue_age_label, val.badge_background AS venue_age_background, val.badge_text AS venue_age_text,'
                          . ' c.name AS country_name,'
                          . ' CASE WHEN CHAR_LENGTH(a.alias) THEN CONCAT_WS(\':\', a.id, a.alias) ELSE a.id END as slug,'
                          . ' CASE WHEN CHAR_LENGTH(l.alias) THEN CONCAT_WS(\':\', a.locid, l.alias) ELSE a.locid END as venueslug'
                          . ' FROM #__jem_events AS a'
                          . ' INNER JOIN #__jem_cats_event_relations AS rel ON rel.itemid = a.id '
                          . ' LEFT JOIN #__jem_venues AS l ON l.id = a.locid'
                          . ' LEFT JOIN #__jem_age_levels AS eal ON eal.id = a.age_level_id'
                          . ' LEFT JOIN #__jem_age_levels AS val ON val.id = l.age_level_id'
                          . ' LEFT JOIN #__jem_countries AS c ON c.iso2 = l.country'
                          . $where
                          . ' GROUP BY a.id '
                          . $orderby
                          ;
        }

        return $this->_query;
    }

    /**
     * Build the order clause
     *
     * @access private
     * @return string
     */
    protected function _buildOrderBy()
    {
        $default_order_Dir = $this->getEventSearchScope() === 'archived' ? 'DESC' : 'ASC';
        $filter_order = JemListOrder::field($this->getState('filter_order'), self::ORDER_FIELDS, 'a.dates');
        $filter_order_Dir = JemListOrder::direction($this->getState('filter_order_Dir'), $default_order_Dir);

        if ($filter_order == 'a.dates') {
            $orderby = ' ORDER BY a.dates ' . $filter_order_Dir .', a.times ' . $filter_order_Dir
                     . ', a.created ' . $filter_order_Dir;
        } else {
            $orderby = ' ORDER BY ' . $filter_order . ' ' . $filter_order_Dir
                     . ', a.dates ' . $default_order_Dir . ', a.times ' . $default_order_Dir
                     . ', a.created ' . $default_order_Dir;
        }

        return $orderby;
    }

    /**
     * Build the where clause
     *
     * @access private
     * @return string
     */
    protected function _buildWhere()
    {
        $app = Factory::getApplication();

        // Get the paramaters of the active menu item
        $params       = $app->getParams();
        $user         = JemFactory::getUser();
        $levels       = $user->getAuthorisedViewLevels();
        $top_category = $params->get('top_category', 1);

        // First thing we need to do is to select only needed events
        $where = ' WHERE ' . $this->getSearchPublicationWhere();

        // filter by user's access levels
        $where .= ' AND a.access IN (' . implode(', ', $levels) .')';
        $where .= ' AND ' . JemHelper::getEventParentVisibilityWhere('a', $levels);
        $where .= ' AND ' . JemHelper::getVenueHierarchyVisibilityWhere('a', $levels);
        $where .= ' AND ' . JemAgeAccess::sqlVisibilityCondition($this->_db, 'a', 'eal', 'val', $user);

        switch ((string) $params->get('event_tree_mode', 'calendar')) {
            case 'parents':
                $where .= ' AND (a.parent_event_id IS NULL OR a.parent_event_id = 0)';
                break;
            case 'children':
                $where .= ' AND a.parent_event_id > 0';
                break;
            case 'all':
                break;
            case 'calendar':
            default:
                $where .= ' AND (a.parent_event_id IS NULL OR a.parent_event_id = 0 OR a.show_in_calendar = 1)';
                break;
        }

        //$filter            = $app->input->getString('filter', '');
        $filter            = $this->getSearchFilter('filter_search', '', 'string');
        $filter_type       = $this->getState('filter_type', 'title');
        $filter_continent  = $this->getSearchFilter('filter_continent', '', 'string');
        $filter_country    = $this->getSearchFilter('filter_country', '', 'string');
        $filter_city       = $this->getSearchFilter('filter_city', '', 'string');
        $filter_date_from  = $this->getSearchFilter('filter_date_from', '', 'string');
        $filter_date_to    = $this->getSearchFilter('filter_date_to', '', 'string');
        $filter_category   = $this->getSearchFilter('filter_category', 0, 'int');
        // "Please select..." entry has number 1 which must be interpreted as "not set" and replaced by top category (which maybe 1 ;-)
        $filter_category   = (($filter_category > 1) ? $filter_category : $top_category);
        $filter_type_id    = $this->getSearchFilter('filter_type_id', 0, 'int');
        $filter_venue_id   = $this->getSearchFilter('filter_venue_id', 0, 'int');

        // no result if no filter:
        if (!($filter || $filter_continent || $filter_country || $this->getRegionFilter() || $filter_city || $filter_date_from || $filter_date_to || $filter_category != $top_category || $filter_type_id || $filter_venue_id)) {
            return ' WHERE 0 ';
        }

        if ($filter) {
            // clean filter variables
            $filter      = StringHelper::strtolower($filter);
            $filter      = $this->_db->Quote('%'.$this->_db->escape($filter, true).'%', false);
            switch ($filter_type) {
                case 'title' :
                    $where .= ' AND LOWER(a.title) LIKE '.$filter;
                    break;
                case 'venue' :
                    $where .= ' AND LOWER(l.venue) LIKE '.$filter;
                    break;
                case 'city' :
                    $where .= ' AND LOWER(l.city) LIKE '.$filter;
                    break;
            }
        }

        // Parse each boundary once: timestamp zero is a valid date, not a parsing failure.
        $fromTimestamp = $filter_date_from ? strtotime($filter_date_from) : false;
        $toTimestamp = $filter_date_to ? strtotime($filter_date_to) : false;

        // filter date
        if ($params->get('date_filter_type', 0) == 1) // match on all events dates (between start and end)
        {
            if ($fromTimestamp !== false) {
                $filter_date_from = $this->_db->Quote(date('Y-m-d', $fromTimestamp));
                $where .= ' AND DATEDIFF(IF (a.enddates IS NOT NULL, a.enddates, a.dates), '. $filter_date_from .') >= 0';
            }
            if ($toTimestamp !== false) {
                $filter_date_to = $this->_db->Quote(date('Y-m-d', $toTimestamp));
                $where .= ' AND DATEDIFF(a.dates, '. $filter_date_to .') <= 0';
            }
        } else {
            // match only on start date
            if ($fromTimestamp !== false) {
                $filter_date_from = $this->_db->Quote(date('Y-m-d', $fromTimestamp));
                $where .= ' AND DATEDIFF(a.dates, '. $filter_date_from .') >= 0';
            }
            if ($toTimestamp !== false) {
                $filter_date_to = $this->_db->Quote(date('Y-m-d', $toTimestamp));
                $where .= ' AND DATEDIFF(a.dates, '. $filter_date_to .') <= 0';
            }
        }
        // filter continent
        if ($filter_continent) {
            $where .= ' AND c.continent = ' . $this->_db->Quote($filter_continent);
            $where .= ' AND c.published = 1';
        }
        // filter country
        if ($filter_country) {
            $where .= ' AND l.country = ' . $this->_db->Quote($filter_country);
            $where .= ' AND c.published = 1';
        }
        // filter city
        $filter_state = $this->getRegionFilter();
        if ($filter_state !== '') {
            $where .= ' AND l.state = ' . $this->_db->Quote($filter_state);
        }
        if ($filter_city !== '') {
            $where .= ' AND l.city = ' . $this->_db->Quote($filter_city);
        }
        // filter category
        if ($filter_category) {
            $cats = JemCategories::getChilds((int) $filter_category);
            $where .= ' AND rel.catid IN (' . implode(', ', $cats) .')';
        }
        // filter event type
        if ($filter_type_id) {
            $where .= ' AND a.type_id = ' . (int) $filter_type_id;
        }
        // filter venue
        if ($filter_venue_id) {
            $where .= ' AND a.locid = ' . (int) $filter_venue_id;
        }

        return $where;
    }

    public function getTotal()
    {
        // Lets load the total nr if it doesn't already exist
        if (empty($this->_total))
        {
            $query = $this->_buildQuery();
            $this->_total = $this->_getListCount($query);
        }
        return $this->_total;
    }

    public function getCategories($id)
    {
        $user = JemFactory::getUser();
        // Support Joomla access levels instead of single group id
        $levels = $user->getAuthorisedViewLevels();

        $query = 'SELECT c.id, c.catname, c.access, c.lft, c.checked_out AS cchecked_out,'
               . ' CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as catslug'
               . ' FROM #__jem_categories AS c'
               . ' INNER JOIN #__jem_cats_event_relations AS rel ON rel.catid = c.id'
               . ' WHERE rel.itemid = '.(int)$id
               . ' AND c.published = 1'
               . ' AND c.access IN (' . implode(',', $levels) . ')'
               ;

        $this->_db->setQuery($query);

        return $this->_db->loadObjectList();
    }

    public function getCountryOptions()
    {
        if (!$this->isLocationFilterAvailable('filter_country')) {
            return [];
        }
        $app = Factory::getApplication();

        $filter_continent = $this->getSearchFilter('filter_continent', '', 'string');

        $query = ' SELECT c.iso2 as value, c.name as text '
               . ' FROM #__jem_events AS a'
               . ' INNER JOIN #__jem_venues AS l ON l.id = a.locid'
               . ' INNER JOIN #__jem_countries as c ON c.iso2 = l.country '
               ;

        $query .= ' WHERE c.published = 1 AND ' . $this->getSearchPublicationWhere();

        if ($filter_continent) {
            $query .= ' AND c.continent = ' . $this->_db->Quote($filter_continent);
        }
        $query .= ' GROUP BY c.iso2 ';
        $query .= ' ORDER BY c.name ';
        $this->_db->setQuery($query);

        return $this->_db->loadObjectList();
    }

    public function getContinentFromCountry($country)
    {
        $app = Factory::getApplication();

        $query = ' SELECT c.continent as value FROM #__jem_countries as c WHERE c.published = 1 AND c.iso2 = ' . $this->_db->Quote($country);
        $this->_db->setQuery($query);

        return $this->_db->loadResult();
    }

    public function getEventTypeOptions()
    {
        $app    = Factory::getApplication();
        $user   = JemFactory::getUser();
        $levels = $user->getAuthorisedViewLevels();
        $params = $app->getParams();
        $top_category = $params->get('top_category', 1);

        $filter_continent = $this->getSearchFilter('filter_continent', '', 'string');
        $filter_country   = $this->getSearchFilter('filter_country', '', 'string');
        $filter_category  = $this->getSearchFilter('filter_category', 0, 'int');
        $filter_category  = ($filter_category > 1) ? $filter_category : $top_category;

        $needsLocation = $filter_continent || $filter_country;
        $needsCategory = $filter_category > 1;

        $query = $this->_db->getQuery(true)
            ->select('DISTINCT t.id AS value, t.name, t.base_language, t.translations')
            ->from($this->_db->quoteName('#__jem_types') . ' AS t')
            ->where('t.entity = 1')
            ->where('t.published = 1')
            ->where('t.access IN (' . implode(',', $levels) . ')');

        $query->join('INNER', $this->_db->quoteName('#__jem_events') . ' AS a ON a.type_id = t.id AND ' . $this->getSearchPublicationWhere() . ' AND a.access IN (' . implode(',', $levels) . ')');

        if ($needsLocation) {
            $query->join('LEFT', $this->_db->quoteName('#__jem_venues') . ' AS lv ON lv.id = a.locid');
            $query->join('LEFT', $this->_db->quoteName('#__jem_countries') . ' AS co ON co.iso2 = lv.country');
            $query->where('co.published = 1');
            if ($filter_continent) {
                $query->where('co.continent = ' . $this->_db->Quote($filter_continent));
            }
            if ($filter_country) {
                $query->where('lv.country = ' . $this->_db->Quote($filter_country));
            }
        }

        if ($needsCategory) {
            $cats = JemCategories::getChilds((int) $filter_category);
            $query->join('INNER', $this->_db->quoteName('#__jem_cats_event_relations') . ' AS rel ON rel.itemid = a.id');
            $query->where('rel.catid IN (' . implode(', ', $cats) . ')');
        }

        $query->order('t.ordering ASC, t.name ASC');
        $this->_db->setQuery($query);
        $types = $this->_db->loadObjectList() ?: array();
        require_once JPATH_SITE . '/components/com_jem/classes/output.class.php';
        foreach ($types as $type) {
            $type->text = JemOutput::getTypeTranslationValue($type, '', 'name');
        }

        return $types;
    }

    /**
     * Resolve the optional county/region filter independently of other controls.
     *
     * @return string Existing venue region, or empty when disabled.
     */
    public function getRegionFilter(): string
    {
        return $this->getSearchFilter('filter_state');
    }

    /**
     * Restrict dependent location options to an enabled continent selection.
     *
     * @return string SQL fragment using the country alias c.
     */
    private function getContinentOptionWhere(): string
    {
        $continent = $this->getSearchFilter('filter_continent');

        return $continent !== '' ? ' AND c.continent = ' . $this->_db->Quote($continent) : '';
    }

    /**
     * List nonempty venue counties/regions for the selected country and event scope.
     *
     * @return object[] Distinct value/text options using stored venue values.
     */
    public function getStateOptions(): array
    {
        if (!$this->isLocationFilterAvailable('filter_state')) {
            return [];
        }
        $app = Factory::getApplication();
        $country = $this->getSearchFilter('filter_country', '', 'string');

        $query = 'SELECT DISTINCT l.state AS value, l.state AS text'
            . ' FROM #__jem_events AS a'
            . ' INNER JOIN #__jem_venues AS l ON l.id = a.locid'
            . ' INNER JOIN #__jem_countries AS c ON c.iso2 = l.country'
            . ' WHERE ' . $this->getSearchPublicationWhere()
            . ' AND l.published = 1 AND c.published = 1'
            . ($country !== '' ? ' AND l.country = ' . $this->_db->Quote($country) : '')
            . $this->getContinentOptionWhere()
            . " AND l.state IS NOT NULL AND TRIM(l.state) <> ''"
            . ' ORDER BY l.state';

        return $this->_db->setQuery($query)->loadObjectList();
    }

    /**
     * List cities for the effective country and optional county/region.
     *
     * @return object[] Distinct value/text options, excluding empty cities.
     */
    public function getCityOptions()
    {
        if (!$this->isLocationFilterAvailable('filter_city')) {
            return [];
        }
        $app = Factory::getApplication();
        $country = $this->getSearchFilter('filter_country', '', 'string');
        $query = ' SELECT DISTINCT l.city as value, l.city as text '
               . ' FROM #__jem_events AS a'
               . ' INNER JOIN #__jem_venues AS l ON l.id = a.locid'
               . ' INNER JOIN #__jem_countries as c ON c.iso2 = l.country '
               . ' WHERE ' . $this->getSearchPublicationWhere() . ' AND c.published = 1'
               . ($country !== '' ? ' AND l.country = ' . $this->_db->Quote($country) : '')
               . $this->getContinentOptionWhere()
               . " AND l.published = 1 AND l.city IS NOT NULL AND TRIM(l.city) <> ''";
        $state = $this->getRegionFilter();
        if ($state !== '') {
            $query .= ' AND l.state = ' . $this->_db->Quote($state);
        }
        $query .= ' ORDER BY l.city ';

        $this->_db->setQuery($query);
        return $this->_db->loadObjectList();
    }

    public function getVenueOptions()
    {
        $app = Factory::getApplication();
        $filter_continent = $this->getSearchFilter('filter_continent', '', 'string');
        $filter_country   = $this->getSearchFilter('filter_country', '', 'string');

        $query = ' SELECT DISTINCT l.id AS value, l.venue AS text'
               . ' FROM #__jem_events AS a'
               . ' INNER JOIN #__jem_venues AS l ON l.id = a.locid'
               . ' LEFT JOIN #__jem_countries AS c ON c.iso2 = l.country'
               . ' WHERE ' . $this->getSearchPublicationWhere() . ' AND l.published = 1 AND c.published = 1';

        if ($filter_continent) {
            $query .= ' AND c.continent = ' . $this->_db->Quote($filter_continent);
        }
        if ($filter_country) {
            $query .= ' AND l.country = ' . $this->_db->Quote($filter_country);
        }

        $state = $this->getRegionFilter();
        if ($state !== '') {
            $query .= ' AND l.state = ' . $this->_db->Quote($state);
        }
        $city = $this->getSearchFilter('filter_city', '', 'string');
        if ($city !== '') {
            $query .= ' AND l.city = ' . $this->_db->Quote($city);
        }
        $query .= ' ORDER BY l.venue';
        $this->_db->setQuery($query);
        return $this->_db->loadObjectList();
    }

    /**
     * logic to get the categories
     *
     * @access public
     * @return void
     */
    public function getCategoryTree()
    {
        $app = Factory::getApplication();
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Get the paramaters of the active menu item
        $params = $app->getParams('com_jem');
        $top_id = max(1, $params->get('top_category', 1)); // not below 'root'

        $user = JemFactory::getUser();
        // Support Joomla access levels instead of single group id
        $levels = $user->getAuthorisedViewLevels();

        $where = ' WHERE c.published = 1 AND c.access IN (' . implode(',', $levels) . ')';

        //get the maintained categories and the categories whithout any group
        //or just get all if somebody have edit rights
        $query = 'SELECT c.*'
               . ' FROM #__jem_categories AS c'
               . $where
               . ' ORDER BY c.lft'
               ;


        try
        {
            $db->setQuery($query);
            $mitems = $db->loadObjectList();
        }
        catch (RuntimeException $e)
        {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'notice');
        }

        // Check for a database error.
        // if ($db->getErrorNum())
        // {
        //     Factory::getApplication()->enqueueMessage($db->getErrorMsg(), 'notice');
        // }

        if (!$mitems) {
            $mitems = array();
            $children = array();
        } else {
            $children = array();
            // First pass - collect children
            foreach ($mitems as $v)
            {
                $pt = $v->parent_id;
                $list = isset($children[$pt]) ? $children[$pt] : array();
                array_push($list, $v);
                $children[$pt] = $list;
            }
        }

        //get list of the items
        $list = JemCategories::treerecurse($top_id, '', array(), $children, 9999, 0, 0);

        return $list;
    }
}
?>
