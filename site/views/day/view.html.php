<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once JPATH_SITE . '/components/com_jem/classes/filterinput.class.php';

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;

require_once __DIR__ . '/../../helpers/calendardaylink.php';

require_once __DIR__ . '/../../helpers/calendaragenda.php';
require_once __DIR__ . '/../../classes/venueboard.class.php';

/**
 * Day-View
 */
class JemViewDay extends JemView
{
    public $venueBoard = array();
    public $venueBoardAssignments = array();

    /** Determine visible board columns before the existing Day query runs. */
    private function prepareVenueBoard($model, $params, $user): array
    {
        $selectedIds = JemVenueBoard::selectedIds($params->get('timeline_filter_venues', array()));
        if (count($selectedIds) !== 1) {
            return array('mode' => 'venues', 'locations' => array());
        }

        $visibleIds = JemHelper::getVisibleVenueHierarchyIds($user->getAuthorisedViewLevels());
        $venueId = $selectedIds[0];
        if (!in_array($venueId, $visibleIds, true)) {
            return array('mode' => 'venues', 'locations' => array());
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName(array('id', 'venue', 'alias', 'parent_venue_id')))
            ->from($db->quoteName('#__jem_venues'))
            ->where($db->quoteName('id') . ' = ' . $venueId);
        $db->setQuery($query);
        $selectedVenue = $db->loadObject();

        if (!$selectedVenue) {
            return array('mode' => 'venues', 'locations' => array());
        }

        if ((int) $selectedVenue->parent_venue_id > 0) {
            $query = $db->getQuery(true)
                ->select($db->quoteName(array('id', 'name', 'color')))
                ->from($db->quoteName('#__jem_venue_spaces'))
                ->where($db->quoteName('venue_id') . ' = ' . $venueId)
                ->where($db->quoteName('published') . ' = 1')
                ->order($db->quoteName('ordering') . ' ASC, ' . $db->quoteName('name') . ' ASC');
            $db->setQuery($query);
            $spaces = $db->loadObjectList('id') ?: array();

            return $spaces
                ? array('mode' => 'spaces', 'locations' => $spaces)
                : array('mode' => 'venues', 'locations' => array($venueId => (object) array('id' => $venueId, 'name' => $selectedVenue->venue, 'alias' => $selectedVenue->alias)));
        }

        $query = $db->getQuery(true)
            ->select(array($db->quoteName('id'), $db->quoteName('venue', 'name'), $db->quoteName('alias')))
            ->from($db->quoteName('#__jem_venues'))
            ->where($db->quoteName('parent_venue_id') . ' = ' . $venueId)
            ->where($db->quoteName('id') . ' IN (' . implode(',', $visibleIds) . ')')
            ->order($db->quoteName('venue_tree_order') . ' ASC, ' . $db->quoteName('venue') . ' ASC');
        $db->setQuery($query);
        $children = $db->loadObjectList('id') ?: array();
        $venueIds = array_merge(array($venueId), array_map('intval', array_keys($children)));
        $model->setState('filter.venue_id', $venueIds);
        $model->setState('filter.venue_id.include', true);

        return array('mode' => 'venues', 'locations' => $children);
    }

    /** Load only assignments belonging to events already returned by the Day model. */
    private function getVenueBoardAssignments(array $rows): array
    {
        $eventIds = array_values(array_unique(array_filter(array_map(static function ($row) {
            return (int) ($row->id ?? 0);
        }, $rows))));
        if (!$eventIds) {
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName(array('event_id', 'venue_space_id')))
            ->from($db->quoteName('#__jem_event_space_layouts'))
            ->where($db->quoteName('event_id') . ' IN (' . implode(',', $eventIds) . ')');
        $db->setQuery($query);
        $assignments = array();

        foreach ($db->loadObjectList() ?: array() as $assignment) {
            $assignments[(int) $assignment->event_id][] = (int) $assignment->venue_space_id;
        }

        return $assignments;
    }

    public function __construct($config = array())
    {
        parent::__construct($config);

        // additional path for common templates + corresponding override path
        $this->addCommonTemplatePath();
    }

    /**
     * Creates the Day View
     */
    public function display($tpl = null)
    {
        // Initialize variables
        $app         = Factory::getApplication();
        $jemsettings = JemHelper::config();
        $settings    = JemHelper::globalattribs();
        $menu        = $app->getMenu();
        $menuitem    = $menu->getActive();
        $document    = $app->getDocument();
        $params      = $app->getParams();
        $uri         = clone Uri::getInstance();
        foreach (['modjemcal_id', 'modjemcal_month', 'modjemcal_year'] as $name) {
            $uri->delVar($name);
        }
        $jinput      = $app->input;
        $task        = $jinput->getCmd('task', '');
        $print       = $jinput->getBool('print', false);
        $pathway     = $app->getPathWay();
        $user        = JemFactory::getUser();
        $itemid      = $jinput->getInt('id', 0) . ':' . $jinput->getInt('Itemid', 0);

        if ($menuitem
            && isset($menuitem->query['option'], $menuitem->query['view'])
            && $menuitem->query['option'] === 'com_jem'
            && $menuitem->query['view'] === 'day'
            && method_exists($menuitem, 'getParams')) {
            foreach ($menuitem->getParams()->toArray() as $key => $value) {
                $params->set($key, $value);
            }
        }

        // Decide which parameters should take priority
        $useMenuItemParams = ($menuitem && ($menuitem->query['option'] ?? '') === 'com_jem'
                                        && ($menuitem->query['view'] ?? '') === 'day');

        // Retrieving data
        $requestVenueId = $jinput->getInt('locid', 0);
        $requestCategoryId = $jinput->getInt('catid', 0);
        $requestDate = $jinput->getCmd('id', '');
        $isVenueBoard = $this->getLayout() === 'venueboard';
        $isHourGrid = !in_array($this->getLayout(), array('timetable', 'timeline', 'venueboard'), true)
            && JemCalendarAgendaHelper::getDayMode($params) === 'timetable';

        // Load css
        JemHelper::loadCss('jem');
        JemHelper::loadCss('calendar');
        if (in_array($this->getLayout(), array('timetable', 'timeline'), true)) {
            JemHelper::loadCss('timetable');
        }
        if ($isVenueBoard) {
            JemHelper::loadCss('venueboard');
        }
        if ($isHourGrid) {
            JemHelper::loadCss('calendar-hourgrid');
        }
        JemHelper::loadCustomCss();
        JemHelper::loadCustomTag();

        $calendarScript = JPATH_ROOT . '/media/com_jem/js/calendar.js';
        $document->addScript(Uri::root() . 'media/com_jem/js/calendar.js'
            . (is_file($calendarScript) ? '?v=' . filemtime($calendarScript) : ''));

        if ($print) {
            JemHelper::loadCss('print');
            $document->setMetaData('robots', 'noindex, nofollow');
        }

        // get variables
        $filter_type      = JemFilterInput::state($app, 'com_jem.day.'.$itemid.'.filter_type', 'filter_type', 0, 'int');
        $search           = JemFilterInput::state($app, 'com_jem.day.'.$itemid.'.filter_search', 'filter_search', '', 'string');

        // Ensure menu date parameters are applied before loading events.
        $model = $this->getModel();
        $model->setDate($requestDate, $isVenueBoard ? 1 : null);
        $venueBoard = array('mode' => 'venues', 'locations' => array());
        if ($isVenueBoard) {
            $model->getState();
            $venueBoard = $this->prepareVenueBoard($model, $params, $user);
        }

        $isTimetableLayout = in_array($this->getLayout(), array('timetable', 'timeline'), true);
        if ($isTimetableLayout || $isHourGrid || $isVenueBoard) {
            // These layouts have no pagination: load the complete, date-bounded range.
            // Initialise request state first so it cannot restore a saved limit/offset.
            $model->getState();
            $model->setLimit(0);
            $model->setLimitStart(0);
        }

        // Get data from model
        $rows = $this->get('Items');
        $lists['order_Dir'] = $model->getState('list.direction', 'ASC');
        $lists['order'] = $model->getState('list.ordering', 'a.dates');
        $day  = $this->get('Day');
        $venueBoardAssignments = $isVenueBoard && $venueBoard['mode'] === 'spaces'
            ? $this->getVenueBoardAssignments($rows ?: array()) : array();

        $daydate     = JemOutput::formatdate($day);
        $showdaydate = true; // show by default

        // Are events available?
        $noevents = (!$rows) ? 1 : 0;

        // Show page heading specified on menu item or TODAY as heading - idea taken from com_content.
        if ($useMenuItemParams) {
            $pagetitle   = $params->get('page_title', $menuitem->title);
            $params->def('page_heading', $pagetitle);
      $pathwayKeys = array_keys($pathway->getPathway());
      $lastPathwayEntryIndex = end($pathwayKeys);
      $pathway->setItemName($lastPathwayEntryIndex, $menuitem->title);
      //$pathway->setItemName(1, $menuitem->title);
        } else {
            // TODO: If we can integrate $daydate into page_heading we should set $showdaydate to false.
            if ($isVenueBoard) {
                $pagetitle = Text::_('COM_JEM_DAY_VIEW_VENUEBOARD_TITLE');
            } elseif ($this->getLayout() === 'timeline') {
                $pagetitle = Text::_('COM_JEM_DAY_VIEW_TIMELINE_TITLE');
            } elseif ($isTimetableLayout) {
                $pagetitle = Text::_('COM_JEM_DAY_VIEW_TIMETABLE_TITLE');
            } else {
                $pagetitle = Text::_('COM_JEM_DEFAULT_PAGE_TITLE_DAY');
            }
            $params->set('page_heading', $pagetitle);
            $pathway->addItem($pagetitle);
        }

        if ($isTimetableLayout && $params->get('page_heading') === Text::_('COM_JEM_DEFAULT_PAGE_TITLE_DAY')) {
            $params->set('page_heading', $this->getLayout() === 'timeline' ? Text::_('COM_JEM_DAY_VIEW_TIMELINE_TITLE') : Text::_('COM_JEM_DAY_VIEW_TIMETABLE_TITLE'));
        }
        $pageclass_sfx = $params->get('pageclass_sfx');

        // Add site name to title if param is set
        if ($app->get('sitename_pagetitles', 0) == 1) {
            $pagetitle = Text::sprintf('JPAGETITLE', $app->get('sitename'), $pagetitle);
        }
        elseif ($app->get('sitename_pagetitles', 0) == 2) {
            $pagetitle = Text::sprintf('JPAGETITLE', $pagetitle, $app->get('sitename'));
        }

        // Set Page title
        $document->setTitle($pagetitle);

        $print_link = $this->buildDayPrintLink($model, $params, (string) $day);

        // Check if the user has permission to add things
        $permissions = new stdClass();
        $permissions->canAddEvent = JemFrontendAccess::canAddEventSomewhere($user);
        $permissions->canAddVenue = $user->can('add', 'venue');

        // add alternate feed link (w/o specific date)
        $link    = 'index.php?option=com_jem&view=day&format=feed' . '&id=' . str_replace('-', '', (string) $day);
        $attribs = array('type' => 'application/rss+xml', 'title' => 'RSS 2.0');
        $document->addHeadLink(Route::_($link.'&type=rss'), 'alternate', 'rel', $attribs);
        $attribs = array('type' => 'application/atom+xml', 'title' => 'Atom 1.0');
        $document->addHeadLink(Route::_($link.'&type=atom'), 'alternate', 'rel', $attribs);

        // search filter
        $filters = array();

        if ($jemsettings->showtitle == 1) {
            $filters[] = HTMLHelper::_('select.option', '1', Text::_('COM_JEM_TITLE'));
        }
        if ($jemsettings->showlocate == 1 && !($requestVenueId)) {
            $filters[] = HTMLHelper::_('select.option', '2', Text::_('COM_JEM_VENUE'));
        }
        if ($jemsettings->showcity == 1 && !($requestVenueId)) {
            $filters[] = HTMLHelper::_('select.option', '3', Text::_('COM_JEM_CITY'));
        }
        if ($jemsettings->showcat == 1 && !($requestCategoryId)) {
            $filters[] = HTMLHelper::_('select.option', '4', Text::_('COM_JEM_CATEGORY'));
        }
        if ($jemsettings->showstate == 1 && !($requestVenueId)) {
            $filters[] = HTMLHelper::_('select.option', '5', Text::_('COM_JEM_STATE'));
        }
        $lists['filter'] = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'form-select'), 'value', 'text', $filter_type);
        $lists['search'] = $search;

        // Create the pagination object
        $pagination = $this->get('Pagination');
        // The PDF covers the full selection, including events on earlier pages.
        $permissions->canExportPdf = !empty($rows) || (!empty($pagination->limitstart) && !empty($pagination->total));
        // Joomla builds page URLs from these explicit values, not the current URI.
        foreach ($this->buildDayLinkQuery($model, $params, (string) $day) as $key => $value) {
            // Only omit menu defaults. Search, ordering and page size can override saved state.
            if ($key === 'limitstart'
                || ($key === 'mode' && $value === JemCalendarAgendaHelper::getDayMode($params, false))
                || ($key === 'timeline_days_to_show' && $value === max(1, min(30, (int) $params->get($key, 1))))
                || ($key === 'show_archived_events' && $value === (int) (bool) $params->get($key, 0))) {
                continue;
            }
            $pagination->setAdditionalUrlParam($key, $value);
        }

        $this->lists         = $lists;
        $this->rows          = $rows;
        $this->noevents      = $noevents;
        $this->print_link    = $print_link;
        $this->params        = $params;
        $this->dellink       = $permissions->canAddEvent; // deprecated
        $this->pagination    = $pagination;
        $this->action        = $uri->toString();
        $this->task          = $task;
        $this->jemsettings   = $jemsettings;
        $this->settings      = $settings;
        $this->permissions   = $permissions;
        $this->day           = $day;
        $this->dayEnd        = $model->getDayEnd();
        $this->daydate       = $daydate;
        $this->venueBoard    = $venueBoard;
        $this->venueBoardAssignments = $venueBoardAssignments;
        $this->showdaydate   = $showdaydate; // if true daydate will be shown as h2 sub heading
        $this->pageclass_sfx =$pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;

        // Doesn't really help - each view has less or more specific needs.
        //$this->prepareDocument();

        parent::display($tpl);
    }

    /**
     * Freeze the effective Day display/filter context for the existing print action.
     *
     * The resolved date may replace a menu's empty/zero Today id, changing its
     * session-state key. Include effective search/order/pagination values too.
     * Only known display inputs are carried; never copy arbitrary tasks or tokens.
     *
     * @param JemModelDay $model Initialized model that supplied the displayed rows.
     * @param \Joomla\Registry\Registry $params Effective Day menu parameters.
     * @param string $day Resolved civil date (YYYY-MM-DD).
     * @return string Routed internal print URL; request and model remain unchanged.
     */
    private function buildDayPrintLink($model, $params, string $day): string
    {
        $query = $this->buildDayLinkQuery($model, $params, $day);
        $link = 'index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return Route::_(JemOutput::buildPrintLink($link, ($query['task'] ?? '') === 'archive'));
    }

    /**
     * Share the resolved Day context between print and pagination.
     *
     * @param JemModelDay $model Model supplying the displayed rows.
     * @param object $params Effective menu parameters.
     * @param string $day Resolved date in YYYY-MM-DD format.
     * @return array Whitelisted URL parameters, without print flags.
     */
    private function buildDayLinkQuery($model, $params, string $day): array
    {
        $app = Factory::getApplication();
        $input = $app->input;
        $menuitem = $app->getMenu()->getActive();
        $layout = $this->getLayout();

        $start = new \DateTimeImmutable($day);
        $end = new \DateTimeImmutable($model->getDayEnd());
        $query = [
            'option' => 'com_jem',
            'view' => 'day',
            'id' => $start->format('Ymd'),
            'layout' => $layout,
            'mode' => JemCalendarAgendaHelper::getDayMode($params),
            'timeline_days_to_show' => max(1, min(30, (int) $start->diff($end)->format('%r%a') + 1)),
            'show_archived_events' => (int) (bool) $model->getState('filter.show_archived_events', false),
            'filter_search' => (string) $model->getState('filter.filter_search', ''),
            'filter_type' => (int) $model->getState('filter.filter_type', 0),
            'filter_order' => (string) $model->getState('filter.filter_ordering', 'a.dates'),
            'filter_order_Dir' => (string) $model->getState('filter.filter_direction', 'ASC'),
            'limit' => (int) $model->getState('list.limit', 0),
            'limitstart' => (int) $model->getState('list.start', 0),
        ];

        $itemid = $input->getInt('Itemid', (int) ($menuitem->id ?? 0));
        if ($itemid > 0) {
            $query['Itemid'] = $itemid;
        }
        foreach (['locid', 'catid', 'topcat'] as $key) {
            $value = JemFilterInput::read($input, $key, 0, 'int');
            if ($value !== 0) {
                $query[$key] = $value;
            }
        }
        foreach (['locids', 'catids', 'pub'] as $key) {
            $value = JemFilterInput::read($input, $key, '');
            if ($value !== '') {
                $query[$key] = $value;
            }
        }
        $language = $input->getCmd('lang', '');
        if ($language !== '') {
            $query['lang'] = $language;
        }
        if ($this->getLayout() === 'timeline') {
            $configured = (string) $params->get('timeline_card_layout', 'compact');
            $cardLayout = in_array($configured, ['details', 'compact'], true) ? $configured : 'details';
            $requested = $input->getCmd('jem_timeline_layout', '');
            $query['jem_timeline_layout'] = in_array($requested, ['details', 'compact'], true) ? $requested : $cardLayout;
        }

        if ($input->getCmd('task', '') === 'archive') {
            $query['task'] = 'archive';
        }

        return $query + JemCalendarDayLink::context($input);
    }
}
?>
