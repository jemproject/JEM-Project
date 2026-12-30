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
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\Filter\InputFilter;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;
use Joomla\String\StringHelper;

// Base this model on the backend version.
require_once JPATH_ADMINISTRATOR . '/components/com_jem/models/event.php';
require_once JPATH_SITE . '/components/com_jem/classes/customfields.class.php';

/**
 * Editevent Model
 */
class JemModelEditevent extends JemModelEvent
{
    public function save($data)
    {
        if (!JemFrontendAccess::canAssignViewLevel(JemFactory::getUser(), $data['access'] ?? null)) {
            $this->setError(Text::_('COM_JEM_FRONTEND_ACCESS_INVALID'));

            return false;
        }

        require_once dirname(__DIR__) . '/classes/eventparentpolicy.class.php';
        try {
            $copying = Factory::getApplication()->input->get('task', '', 'cmd') === 'save2copy';
            $data['parent_event_id'] = JemEventParentPolicy::resolveSubmission(
                JemFactory::getUser(), $copying ? 0 : (int) ($data['id'] ?? 0), $data['parent_event_id'] ?? null
            );
        } catch (RuntimeException $e) {
            $this->setError(Text::_($e->getMessage()));

            return false;
        }

        return parent::save($data);
    }

    protected function canEditCustomSeriesOccurrence($event, $backend)
    {
        return JemFrontendAccess::canEdit(JemFactory::getUser(), 'event', $event);
    }

    /**
     * Create a placeholder Joomla article from the front-end article selector and
     * return it so the event form can store the associated article id.
     *
     * @param   string        $title       Article title.
     * @param   integer       $targetId    Preferred Joomla article category id.
     * @param   array|string  $categories  Selected JEM category ids.
     *
     * @return  array  Article id and title.
     */
    public function createAssociatedArticlePlaceholder($title, $targetId = 0, $categories = array())
    {
        $title = trim((string) $title);

        if ($title === '') {
            $title = Text::_('COM_JEM_SELECT_ARTICLE');
        }

        $articleCategoryId = $this->resolveAssociatedArticleCategory($categories, 2, true, (int) $targetId);

        if (!$articleCategoryId && (int) $targetId > 0) {
            $articleCategoryId = $this->resolveAssociatedArticleCategory($categories, 1, true, (int) $targetId);
        }

        if (!$articleCategoryId) {
            return array();
        }

        $user = Factory::getApplication()->getIdentity();

        if (!$user->authorise('core.create', 'com_content.category.' . $articleCategoryId) && !$user->authorise('core.create', 'com_content')) {
            $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_NO_PERMISSION'));

            return array();
        }

        $articleId = $this->createAssociatedContentArticle(
            array(
                'title'     => $title,
                'alias'     => '',
                'introtext' => '',
                'fulltext'  => '',
                'language'  => '*',
                'attribs'   => array('article_usage' => 'content'),
            ),
            $articleCategoryId,
            0
        );

        if (!$articleId) {
            if (!$this->getError()) {
                $this->setError(Text::_('COM_JEM_EVENT_ARTICLE_CREATE_FAILED'));
            }

            return array();
        }

        return array(
            'id'    => (int) $articleId,
            'title' => $title,
        );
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
        $this->setState('event.id', $pk);

        $fromId = $app->input->getInt('from_id', 0);
        $this->setState('event.from_id', $fromId);

        $catid = JemFilterInput::read($app->input, 'catid', 0, 'int');
        $this->setState('event.catid', $catid);

        $locid = JemFilterInput::read($app->input, 'locid', 0, 'int');
        $this->setState('event.locid', $locid);

        $date = $app->input->getCmd('date', '');
        $this->setState('event.date', $date);

        $return = $app->input->get('return', '', 'base64');
        $decodedReturn = $return ? base64_decode($return, true) : false;
        $this->setState('return_page', ($decodedReturn && Uri::isInternal($decodedReturn)) ? $decodedReturn : '');

        // Load the parameters.
        $params = $app->getParams();
        $this->setState('params', $params);

        $this->setState('layout', $app->input->getCmd('layout', ''));
    }

    /**
     * Method to get event data.
     *
     * @param  integer The id of the event.
     *
     * @return mixed item data object on success, false on failure.
     */
    public function getItem($itemId = null)
    {
        $jemsettings = JemHelper::config();

        // Initialise variables.
        $itemId = (int) (!empty($itemId)) ? $itemId : $this->getState('event.id');

        $doCopy = false;
        if (!$itemId && $this->getState('event.from_id')) {
            $itemId = $this->getState('event.from_id');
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
        $value->cats = $itemId > 0
            ? $this->getEventCategoryIds($itemId)
            : array_filter(array((int) $this->getState('event.catid')));

        if ($doCopy) {
            if (!JemFrontendAccess::canEdit(JemFactory::getUser(), 'event', $value)) {
                throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            $value->id = 0;
            $value->author_ip = '';
            $value->created = '';
            $value->created_by = '';
            $value->created_by_alias = '';
            $value->modified = '';
            $value->modified_by = '';
            $value->version = '';
            $value->hits = '';
            $value->recurrence_type = 0;
            $value->recurrence_first_id = 0;
            $value->recurrence_counter = 0;
            $value->series_id = null;
            $value->series_order = 0;
        }

        // Backup current recurrence values
        if ($value->id) {
            $value->recurr_bak = new stdClass;
            foreach (get_object_vars($value) as $k => $v) {
                if (strncmp('recurrence_', $k, 11) === 0) {
                    $value->recurr_bak->$k = $v;
                }
            }

            if (!empty($value->series_id)) {
                $value->recurrence_type = 7;
                $value->custom_series_is_root = $this->isCustomSeriesRoot((int) $value->series_id, (int) $value->id);
                $value->custom_schedule_json = json_encode($this->getCustomSeriesSchedule((int) $value->series_id, (int) $value->id));
            }
        }

        // Convert attrib field to Registry.
        $registry = new Registry();
        $registry->loadString($value->attribs ?? '{}');
        if (empty($value->id)) {
            $registry->set('event_show_author', 0);
            $value->attribs = $registry->toString();
        }
        require_once dirname(__DIR__) . '/classes/waitinglistpromotion.class.php';
        $value->waitinglist_promotion = empty($value->id) ? JemWaitingListPromotion::MODE_AUTOMATIC
            : JemWaitingListPromotion::eventMode($value, JemHelper::config());
        $value->event_schedule = $registry->get('event_schedule') !== null
            ? json_encode($registry->get('event_schedule')) : '';
        $value->registration_intro = $registry->get('registration_intro', '');
        $value->registration_footer = $registry->get('registration_footer', '');
        $value->recurrence_exclusions = JemRecurrenceExclusions::fromAttribs($value->attribs ?? '');
        JemRecurrenceCount::bindEditor($value);
        $value->series_period = JemSeriesPeriod::editorValue($value);

        $globalregistry = JemHelper::globalattribs();

        $value->params = clone $globalregistry;
        $value->params->merge($registry);

        // Compute selected asset permissions.
        $user = JemFactory::getUser();
        //$userId = $user->get('id');
        //$asset = 'com_jem.event.' . $value->id;
        //$asset = 'com_jem';

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select(array('count(id)'));
        $query->from('#__jem_register');
        $query->where(array('event = ' . $db->quote($value->id), 'waiting = 0', 'status = 1'));

        $db->setQuery($query);
        $res = $db->loadResult();
        $value->booked = (int)$res;
        if (!empty($value->maxplaces)) {
            $value->avplaces = $value->maxplaces - $value->booked;
        }

        // Get attachments - but not on copied events
        $files = JemAttachment::getAttachments('event' . $value->id, true);
        $value->attachments = $files;
        $value->seriesAttachments = JemSeriesAttachments::inherited($value, true);

        // Preset values on new events
        if (!$itemId) {
            $catid = (int) $this->getState('event.catid');
            $locid = (int) $this->getState('event.locid');
            $date  = $this->getState('event.date');
            $value->timezone_mode = in_array(($jemsettings->event_timezone_default ?? 'joomla'), array('joomla', 'venue'), true)
                ? $jemsettings->event_timezone_default
                : 'joomla';

            if (empty($value->catid) && !empty($catid)) {
                $value->catid = $catid;
            }

            if (empty($value->locid) && !empty($locid)) {
                $value->locid = $locid;
            }

            if (empty($value->dates) && JemHelper::isValidDate($date)) {
                $value->dates = $date;
            }
        }

        // Check edit permission.
        $value->params->set('access-edit', $user->can('edit', 'event', $value->id, $value->created_by));

        // Check edit state permission.
        if (!$itemId && ($catId = (int) $this->getState('event.catid'))) {
            // New item.
            $cats = array($catId);
        } else {
            // Existing item (or no category)
            $cats = false;
        }
        $value->params->set('access-change', $user->can('publish', 'event', $value->id, $value->created_by, $cats));

        $value->author_ip = JemHelper::getStoredIP();

        $value->articletext = $value->introtext;
        if (!empty($value->fulltext)) {
            $value->articletext .= '<hr id="system-readmore" />' . $value->fulltext;
        }

        $value->event_links = array();

        if (!empty($value->id) && !$doCopy) {
            $db = Factory::getContainer()->get('DatabaseDriver');

            $query = $db->getQuery(true)
                ->select(array(
                    $db->quoteName('id'),
                    $db->quoteName('event_id'),
                    $db->quoteName('title'),
                    $db->quoteName('description'),
                    $db->quoteName('type'),
                    $db->quoteName('url'),
                    $db->quoteName('params'),
                    $db->quoteName('ordering')
                ))
                ->from($db->quoteName('#__jem_links'))
                ->where($db->quoteName('event_id') . ' = ' . (int) $value->id)
                ->order($db->quoteName('ordering') . ' ASC');

            $db->setQuery($query);
            $eventLinks = $db->loadAssocList();

            foreach ($eventLinks as $eventLink) {
                $params = array();

                if (!empty($eventLink['params'])) {
                    $decodedParams = json_decode($eventLink['params'], true);

                    if (is_array($decodedParams)) {
                        $params = $decodedParams;
                    }
                }

                $value->event_links[] = array(
                    'id'           => isset($eventLink['id']) ? (int) $eventLink['id'] : 0,
                    'title'        => $eventLink['title'] ?? '',
                    'description'  => $eventLink['description'] ?? '',
                    'type'         => $eventLink['type'] ?? 'info',
                    'url'          => $eventLink['url'] ?? '',
                    'target'       => $params['target'] ?? '_blank',
                    'icon'         => $params['icon'] ?? '',
                    'image'        => $params['image'] ?? '',
                    'color'        => $params['color'] ?? '#2f6f46',
                    'frame'        => isset($params['frame']) ? (int) $params['frame'] : 1,
                    'max_width'    => isset($params['max_width']) ? (int) $params['max_width'] : 120,
                    'max_height'   => isset($params['max_height']) ? (int) $params['max_height'] : 60,
                    'custom_class' => $params['custom_class'] ?? '',
                    'ordering'     => isset($eventLink['ordering']) ? (int) $eventLink['ordering'] : 0,
                );
            }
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

    ############
    ## VENUES ##
    ############

    /**
     * Get venues-data
     */
    public function getVenues()
    {
        $query      = $this->buildQueryVenues();
        $pagination = $this->getVenuesPagination();

        $rows = $this->_getList($query, $pagination->limitstart, $pagination->limit);

        return $rows;
    }

    /**
     * venues-query
     */
    protected function buildQueryVenues()
    {
        $app              = Factory::getApplication();
        $params           = JemHelper::globalattribs();
        $levels           = array_map('intval', JemFactory::getUser()->getAuthorisedViewLevels());

        [$filter_order, $filter_order_Dir] = JemListOrder::resolve(
            $app, 'com_jem.selectvenue',
            ['l.venue', 'l.city', 'l.state', 'l.country', 'l.id', 'l.ordering'],
            'l.venue'
        );
        $this->setState('list.ordering', $filter_order);
        $this->setState('list.direction', $filter_order_Dir);

        $filter_type      = JemFilterInput::state($app, 'com_jem.selectvenue.filter_type', 'filter_type', 0, 'int');
        $search           = JemFilterInput::state($app, 'com_jem.selectvenue.filter_search', 'filter_search', '', 'string');
        $search           = $this->_db->escape(trim(StringHelper::strtolower($search)));

        // Query
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select(array(
            'l.id', 'l.state', 'l.city', 'l.country', 'l.published', 'l.venue', 'l.ordering', 'l.access',
            'l.parent_venue_id',
            'CASE WHEN parent.published = 1 AND parent.access IN (' . implode(',', $levels) . ') '
                . 'THEN parent.venue ELSE NULL END AS parent_venue_name',
        ));
        $query->from('#__jem_venues as l');
        $query->join('LEFT', '#__jem_venues AS parent ON parent.id = l.parent_venue_id');

        // where
        $where = array();
        $where[] = 'l.published = 1';
        $where[] = 'l.access IN (' . implode(',', $levels) . ')';
        $venueIds = JemVenueAccess::getAuthorisedIds(JemFactory::getUser(), true);
        $where[] = 'l.id IN (' . (implode(',', $venueIds) ?: '0') . ')';
        $parentVenueId = $app->input->getInt('parent_venue_id', 0);
        if ($parentVenueId > 0) {
            $where[] = '(l.id = ' . $parentVenueId . ' OR l.parent_venue_id = ' . $parentVenueId . ')';
        }

        /* something to search for? (we like to search for "0" too) */
        if ($search || ($search === "0")) {
            switch ($filter_type) {
                case 1: /* Search venues */
                    $where[] = 'LOWER(l.venue) LIKE "%' . $search . '%"';
                    break;
                case 2: // Search city
                    $where[] = 'LOWER(l.city) LIKE "%' . $search . '%"';
                    break;
                case 3: // Search state
                    $where[] = 'LOWER(l.state) LIKE "%' . $search . '%"';
                    break;
                case 4: // Search country
                    $where[] = 'LOWER(l.country) LIKE "%' . $search . '%"';
            }
        }

        if ($params->get('global_show_ownedvenuesonly')) {
            $user = JemFactory::getUser();
            $userid = $user->get('id');
            $where[] = ' created_by = ' . (int) $userid;
        }

        $query->where($where);

        if (strtoupper($filter_order_Dir) !== 'DESC') {
            $filter_order_Dir = 'ASC';
        }

        // ordering
        if ($filter_order && $filter_order_Dir) {
            $orderby = $filter_order . ' ' . $filter_order_Dir;
        } else {
            $orderby = array('l.venue ASC','l.ordering ASC');
        }
        $query->order($orderby);

        return $query;
    }

    /**
     * venues-Pagination
     **/
    public function getVenuesPagination()
    {
        $jemsettings = JemHelper::config();
        $app         = Factory::getApplication();
        [$limit, $limitstart] = \JemListLimit::resolve($app, 'com_jem.selectvenue', $jemsettings->display_num);

        $query = $this->buildQueryVenues();
        $total = $this->_getListCount($query);

        // Create the pagination object
        $pagination = new Pagination($total, $limitstart, $limit);

        return $pagination;
    }

    ##############
    ## CONTACTS ##
    ##############

    /**
     * Get contacts-data
     */
    public function getContacts()
    {
        if (!JemHelper::isContactComponentEnabled()) {
            return array();
        }

        $query      = $this->buildQueryContacts();
        $pagination = $this->getContactsPagination();

        $rows = $this->_getList($query, $pagination->limitstart, $pagination->limit);

        return $rows;
    }

    /**
     * contacts-Pagination
     **/
    public function getContactsPagination()
    {
        $jemsettings = JemHelper::config();
        $app         = Factory::getApplication();
        [$limit, $limitstart] = \JemListLimit::resolve($app, 'com_jem.selectcontact', $jemsettings->display_num);

        if (!JemHelper::isContactComponentEnabled()) {
            return new Pagination(0, $limitstart, $limit);
        }

        $query = $this->buildQueryContacts();
        $total = $this->_getListCount($query);

        // Create the pagination object
        $pagination = new Pagination($total, $limitstart, $limit);

        return $pagination;
    }

    /**
     * contacts-query
     */
    protected function buildQueryContacts()
    {
        $app              = Factory::getApplication();
        $jemsettings      = JemHelper::config();
        $levels           = array_map('intval', JemFactory::getUser()->getAuthorisedViewLevels());

        [$filter_order, $filter_order_Dir] = JemListOrder::resolve(
            $app, 'com_jem.selectcontact',
            ['con.name' => 'con.name', 'con.suburb' => 'con.suburb', 'con.country' => 'con.country',
                'con.state' => 'con.state', 'con.id' => 'con.id', 'con.ordering' => 'con.ordering',
                'cat.title' => 'cat.title', 'c.title' => 'cat.title', 'category_title' => 'cat.title'],
            'con.ordering'
        );
        $this->setState('list.ordering', $filter_order);
        $this->setState('list.direction', $filter_order_Dir);

        $filter_type      = JemFilterInput::state($app, 'com_jem.selectcontact.filter_type', 'filter_type', 0, 'int');
        $search           = JemFilterInput::state($app, 'com_jem.selectcontact.filter_search', 'filter_search', '', 'string');
        $search           = $this->_db->escape(trim(StringHelper::strtolower($search)));

        // Query
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select(array('con.*'));
        $query->select($db->quoteName('cat.title', 'category_title'));
        $query->from('#__contact_details as con');
        $query->join('LEFT', $db->quoteName('#__categories', 'cat') . ' ON ' . $db->quoteName('cat.id') . ' = ' . $db->quoteName('con.catid') . ' AND cat.extension = "com_contact"');

        // where
        $where = array();
        $where[] = 'con.published = 1';
        $where[] = 'con.access IN (' . implode(',', $levels) . ')';
        $where[] = 'cat.published = 1';
        $where[] = 'cat.access IN (' . implode(',', $levels) . ')';

        /* something to search for? (we like to search for "0" too) */
        if ($search || ($search === "0")) {
            switch ($filter_type) {
                case 1: /* Search name */
                    $where[] = ' LOWER(con.name) LIKE \'%' . $search . '%\' ';
                    break;
                case 2: /* Search address (not supported yet, privacy) */
                    //$where[] = ' LOWER(con.address) LIKE \'%' . $search . '%\' ';
                    break;
                case 3: // Search city
                    $where[] = ' LOWER(con.suburb) LIKE \'%' . $search . '%\' ';
                    break;
                case 4: // Search state
                    $where[] = ' LOWER(con.state) LIKE \'%' . $search . '%\' ';
                    break;
                case 5: // Search country
                    $where[] = ' LOWER(con.country) LIKE \'%' . $search . '%\' ';
                    break;
                case 6: // Search category
                    $where[] = ' LOWER(cat.title) LIKE \'%' . $search . '%\' ';
                    break;
            }
        }
        $query->where($where);

        // ordering

        // ensure it's a valid order direction (asc, desc or empty)
        if (!empty($filter_order_Dir) && strtoupper($filter_order_Dir) !== 'DESC') {
            $filter_order_Dir = 'ASC';
        }

        if ($filter_order != '') {
            $orderby = $filter_order . ' ' . $filter_order_Dir;
            if ($filter_order != 'con.name') {
                $orderby = array($orderby, 'con.name'); // in case of city or state we should have a useful second ordering
            }
        } else {
            $orderby = 'con.name';
        }
        $query->order($orderby);

        return $query;
    }

    ##############
    ## ARTICLES ##
    ##############

    /**
     * Get article data.
     */
    public function getArticles()
    {
        $query      = $this->buildQueryArticles();
        $pagination = $this->getArticlesPagination();

        return $this->_getList($query, $pagination->limitstart, $pagination->limit);
    }

    /**
     * Articles pagination.
     */
    public function getArticlesPagination()
    {
        $jemsettings = JemHelper::config();
        $app         = Factory::getApplication();
        [$limit, $limitstart] = \JemListLimit::resolve($app, 'com_jem.selectarticle', $jemsettings->display_num);

        $query = $this->buildQueryArticles();
        $total = $this->_getListCount($query);

        return new Pagination($total, $limitstart, $limit);
    }

    /**
     * Articles query.
     */
    protected function buildQueryArticles()
    {
        $app              = Factory::getApplication();
        $user             = JemFactory::getUser();
        $db               = Factory::getContainer()->get('DatabaseDriver');
        $nullDate         = $db->quote($db->getNullDate());
        $nowDate          = $db->quote(Factory::getDate()->toSql());
        $levels           = array_map('intval', $user->getAuthorisedViewLevels());
        $filter_order     = JemFilterInput::state($app, 'com_jem.selectarticle.filter_order', 'filter_order', 'a.title', 'cmd');
        $filter_order_Dir = JemFilterInput::state($app, 'com_jem.selectarticle.filter_order_Dir', 'filter_order_Dir', 'ASC', 'word');
        $filter_type      = JemFilterInput::state($app, 'com_jem.selectarticle.filter_type', 'filter_type', 0, 'int');
        $search           = JemFilterInput::state($app, 'com_jem.selectarticle.filter_search', 'filter_search', '', 'string');
        $search           = $db->escape(trim(StringHelper::strtolower($search)));

        $filter_order     = InputFilter::getinstance()->clean($filter_order, 'cmd');
        $filter_order_Dir = InputFilter::getinstance()->clean($filter_order_Dir, 'word');

        $query = $db->getQuery(true)
            ->select(array(
                $db->quoteName('a.id'),
                $db->quoteName('a.title'),
                $db->quoteName('a.alias'),
                $db->quoteName('a.state'),
                $db->quoteName('cat.title', 'category_title')
            ))
            ->from($db->quoteName('#__content', 'a'))
            ->join(
                'LEFT',
                $db->quoteName('#__categories', 'cat')
                . ' ON ' . $db->quoteName('cat.id') . ' = ' . $db->quoteName('a.catid')
                . ' AND ' . $db->quoteName('cat.extension') . ' = ' . $db->quote('com_content')
            )
            ->where($db->quoteName('a.state') . ' = 1')
            ->where($db->quoteName('cat.published') . ' = 1')
            ->where($db->quoteName('a.access') . ' IN (' . implode(',', $levels) . ')')
            ->where($db->quoteName('cat.access') . ' IN (' . implode(',', $levels) . ')')
            ->where('(' . $db->quoteName('a.publish_up') . ' IS NULL OR ' . $db->quoteName('a.publish_up') . ' = ' . $nullDate . ' OR ' . $db->quoteName('a.publish_up') . ' <= ' . $nowDate . ')')
            ->where('(' . $db->quoteName('a.publish_down') . ' IS NULL OR ' . $db->quoteName('a.publish_down') . ' = ' . $nullDate . ' OR ' . $db->quoteName('a.publish_down') . ' >= ' . $nowDate . ')');

        if ($search || ($search === '0')) {
            switch ($filter_type) {
                case 2:
                    $query->where('LOWER(' . $db->quoteName('cat.title') . ') LIKE ' . $db->quote('%' . $search . '%'));
                    break;

                case 1:
                default:
                    $query->where('LOWER(' . $db->quoteName('a.title') . ') LIKE ' . $db->quote('%' . $search . '%'));
                    break;
            }
        }

        if (strtoupper($filter_order_Dir) !== 'DESC') {
            $filter_order_Dir = 'ASC';
        }

        $allowedOrder = array('a.title', 'cat.title', 'a.id');

        if (!in_array($filter_order, $allowedOrder, true)) {
            $filter_order = 'a.title';
        }

        $query->order($filter_order . ' ' . $filter_order_Dir);

        return $query;
    }

    ###########
    ## USERS ##
    ###########

    /**
     * Get users data
     */
    public function getUsers()
    {
        $query      = $this->buildQueryUsers();
        $pagination = $this->getUsersPagination();

        $rows       = $this->_getList($query, $pagination->limitstart, $pagination->limit);

        // Add registration status if available
        $itemId     = (int)$this->getState('event.id');
        $db         = Factory::getContainer()->get('DatabaseDriver');
        $qry        = $db->getQuery(true);
        // #__jem_register (id, event, uid, waiting, status, comment)
        $qry->select(array('reg.uid, reg.status, reg.waiting, reg.places'));
        $qry->from('#__jem_register As reg');
        $qry->where('reg.event = ' . $itemId);
        $db->setQuery($qry);
        $regs = $db->loadObjectList('uid');

    //    JemHelper::addLogEntry((string)$qry . "\n" . print_r($regs, true), __METHOD__);

        foreach ($rows AS &$row) {
            if (array_key_exists($row->id, $regs)) {
                $row->status = $regs[$row->id]->status;
                $row->places = $regs[$row->id]->places;
                if ($row->status == 1 && $regs[$row->id]->waiting) {
                    ++$row->status;
                }
            } else {
                $row->status = -99;
                $row->places = 0;
            }
        }

        return $rows;
    }

    /**
     * users-Pagination
     **/
    public function getUsersPagination()
    {
        $jemsettings = JemHelper::config();
        $app         = Factory::getApplication();
        $limit       = 0;//$app->getUserStateFromRequest('com_jem.selectusers.limit', 'limit', $jemsettings->display_num, 'int');
        $limitstart  = 0;//$app->input->getInt('limitstart', 0);
        // correct start value if required
        $limitstart  = $limit ? (int)(floor($limitstart / $limit) * $limit) : 0;

        $query = $this->buildQueryUsers();
        $total = $this->_getListCount($query);

        // Create the pagination object
        $pagination = new Pagination($total, $limitstart, $limit);

        return $pagination;
    }

    /**
     * users-query
     */
    protected function buildQueryUsers()
    {
        $app              = Factory::getApplication();
        $jemsettings      = JemHelper::config();

        // no filters, hard-coded
        $filter_order     = 'usr.name';
        $filter_order_Dir = '';
        $filter_type      = '';
        $search           = '';

        // Query
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select(array('usr.id, usr.name'));
        $query->from('#__users As usr');

        // where
        $where = array();
        $where[] = 'usr.block = 0';
        $where[] = 'NOT usr.activation > 0';
        require_once JPATH_SITE . '/components/com_jem/classes/invitationaccess.class.php';
        $candidates = $db->setQuery("SELECT id FROM #__users WHERE block=0 AND (activation IS NULL OR activation IN ('','0'))")->loadObjectList();
        $eligible = (new JemInvitationAccess($db))->filterUsers($candidates, [(int) $this->getState('event.id')]);
        $ids = array_map(static fn ($user) => (int) $user->id, $eligible);
        $where[] = $ids ? 'usr.id IN (' . implode(',', $ids) . ')' : '1=0';

        /* something to search for? (we like to search for "0" too) */
        if ($search || ($search === "0")) {
            switch ($filter_type) {
                case 1: /* Search name */
                    $where[] = ' LOWER(usr.name) LIKE \'%' . $search . '%\' ';
                    break;
            }
        }
        $query->where($where);

        // ordering

        // ensure it's a valid order direction (asc, desc or empty)
        if (!empty($filter_order_Dir) && strtoupper($filter_order_Dir) !== 'DESC') {
            $filter_order_Dir = 'ASC';
        }

        if ($filter_order != '') {
            $orderby = $filter_order . ' ' . $filter_order_Dir;
            if ($filter_order != 'usr.name') {
                $orderby = array($orderby, 'usr.name'); // in case of (???) we should have a useful second ordering
            }
        } else {
            $orderby = 'usr.name ' . $filter_order_Dir;
        }
        $query->order($orderby);

        return $query;
    }

    /**
     * Get list of invited users.
     */
    public function getInvitedUsers()
    {
        $itemId = (int)$this->getState('event.id');
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        // #__jem_register (id, event, uid, waiting, status, comment)
        $query->select(array('reg.uid'));
        $query->from('#__jem_register As reg');
        $query->where('reg.event = ' . $itemId);
        $query->where('reg.status = 0');
        $db->setQuery($query);
        $regs = $db->loadColumn();

    //    JemHelper::addLogEntry((string)$query . "\n" . implode(',', $regs), __METHOD__);
        return $regs;
    }

}
