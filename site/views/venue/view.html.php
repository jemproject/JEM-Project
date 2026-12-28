<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once dirname(__DIR__, 2) . '/helpers/detailmenu.php';

require_once JPATH_SITE . '/components/com_jem/classes/filterinput.class.php';

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\String\StringHelper;

require_once __DIR__ . '/../../helpers/calendardaylink.php';

/**
 * Venue-View
 */
class JemViewVenue extends JemView
{

    public function __construct($config = array())
    {
        parent::__construct($config);

        // additional path for common templates + corresponding override path
        $this->addCommonTemplatePath();
    }

    /**
     * Creates the Venue View
     */
    public function display($tpl = null)
    {
        if ($this->getLayout() == 'calendar')
        {
            ### Venue Calendar view ###

            // initialize variables
            $app         = Factory::getApplication();
            $document    = $app->getDocument();
            $menu        = $app->getMenu();
            $menuitem    = $menu->getActive();
            $jemsettings = JemHelper::config();
            $settings    = JemHelper::globalattribs();
            $params      = $app->getParams();
            $uri         = Uri::getInstance();
            $pathway     = $app->getPathWay();
            $jinput      = $app->input;
            $print       = $jinput->getBool('print', false);
            $user        = JemFactory::getUser();
            $url          = Uri::root();
            $task        = $jinput->getCmd('task', '');
            $idVenue     = $jinput->getCmd('id', '');

            // Load css
            JemHelper::loadCss('jem');
            JemHelper::loadCss('calendar');
            JemHelper::loadCustomCss();
            JemHelper::loadCustomTag();

            if ($print) {
                JemHelper::loadCss('print');
                $document->setMetaData('robots', 'noindex, nofollow');
            }

            $venue = $this->get('Venue');
            // check for data error
            if (empty($venue)) {
                throw new \Exception(Text::_('COM_JEM_VENUE_ERROR_VENUE_NOT_FOUND'), 404);
            }

            $this->venueHierarchy = $this->makeVenueHierarchyState($venue);

            if (empty($venue->user_has_access_venue)) {
                if ($user->get('guest') || !$user->get('id')) {
                    $app->enqueueMessage(Text::_('COM_JEM_LOGIN_TO_ACCESS'), 'warning');
                    $app->redirect(Route::_('index.php?option=com_users&view=login&return=' . base64_encode($uri->toString()), false));

                    return;
                }

                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            $evlinkcolor = $params->get('eventlinkcolor');
            $evbackgroundcolor = $params->get('eventbackgroundcolor');
            $currentdaycolor = $params->get('currentdaycolor');
            $eventandmorecolor = $params->get('eventandmorecolor');

            $style = '
            div#jem .eventcontentinner a {color: inherit;}
            div#jem .eventandmore a {color:' . $evlinkcolor . ';}
            .eventcontentinner {background-color:'.$evbackgroundcolor .';}
            .eventandmore {background-color:' . $eventandmorecolor . ';}
            .today .daynum {background-color:' . $currentdaycolor . ';}';
            $document->addStyleDeclaration ($style);

            // add javascript (using full path - see issue #590)
            $calendarScript = JPATH_ROOT . '/media/com_jem/js/calendar.js';
            $document->addScript($url . 'media/com_jem/js/calendar.js' . (is_file($calendarScript) ? '?v=' . filemtime($calendarScript) : ''));
            // Retrieve year/month variables
            $currentDate    = explode('-', JemHelper::getJoomlaDate());
            $requestedYear  = $jinput->getInt('yearID', (int) $currentDate[0]);
            $requestedMonth = $jinput->getInt('monthID', (int) $currentDate[1]);
            list($year, $month, $validCalendarMonth) = JemHelper::normaliseCalendarMonth(
                $requestedYear,
                $requestedMonth
            );

            if (!$validCalendarMonth) {
                $app->enqueueMessage(Text::_('COM_JEM_INVALID_DATE_REQUESTED_USING_CURRENT'), 'notice');
            }

            // get data from model and set the month
            $model = $this->getModel('VenueCal');
            $model->setDate(sprintf('%04d-%02d-01', $year, $month));
            $rows = $this->get('Items','VenueCal');

            $showVenueSelector = (bool) $params->get('show_venue_selector', 0);
            $venueOptions = $showVenueSelector ? $this->get('VenueOptions') : array();
            $useFancyVenueSelector = $showVenueSelector && !$print && count($venueOptions) >= 8;

            if ($useFancyVenueSelector) {
                $document->getWebAssetManager()
                    ->usePreset('choicesjs')
                    ->useScript('webcomponent.field-fancy-select');
            }

            // Set Page title
            $pagetitle = $params->def('page_title', $menuitem->title ?? $venue->venue);
            $params->def('page_heading', $params->get('page_title'));
            $pageclass_sfx = $params->get('pageclass_sfx');

            // Add site name to title if param is set
            if ($app->get('sitename_pagetitles', 0) == 1) {
                $pagetitle = Text::sprintf('JPAGETITLE', $app->get('sitename'), $pagetitle);
            }
            elseif ($app->get('sitename_pagetitles', 0) == 2) {
                $pagetitle = Text::sprintf('JPAGETITLE', $pagetitle, $app->get('sitename'));
            }

            $document->setTitle($pagetitle);
            $document->setMetaData('title', $pagetitle);

            // create the pathway
            if ($task == 'archive') {
                $print_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getVenueRoute($venue->slug).'&task=archive&print=1&tmpl=component'));
                $archive_link = Route::_('index.php?option=com_jem&view=venue&layout=calendar&id=' . $idVenue);
            } else {
                $print_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getVenueRoute($venue->slug).'&print=1&tmpl=component'));
                $archive_link = $uri->toString() . (str_contains($uri->toString() ?? '','?')?'&':'?') . 'id=' . $venue->id;
            }

            // Check if the user has permission to add things
            $permissions = new stdClass();
            $permissions->canAddEvent = JemFrontendAccess::canAddEventSomewhere($user);
            $permissions->canAddVenue = $user->can('add', 'venue');

            $itemid  = $jinput->getInt('Itemid', 0);
            $venueID = $jinput->getInt('id', $params->get('id'));

            $partItemid = ($itemid > 0) ? '&Itemid=' . $itemid : '';
            $partVenid = ($venueID > 0) ? '&id=' . $venueID : '';
            $partLocid = ($venueID > 0) ? '&locid=' . $venueID : '';
            $partDate = ($year ? ('&yearID=' . $year) : '') . ($month ? ('&monthID=' . $month) : '');
            $url_base = 'index.php?option=com_jem&view=venue&layout=calendar' . $partVenid . $partItemid;

            $partArchive = $task === 'archive' ? '&task=archive' : '';
            $requestedMode = $jinput->getCmd('mode', '');
            $partMode = in_array($requestedMode, array('calendar', 'agenda'), true) ? '&mode=' . $requestedMode : '';
            $url_base .= $partMode;
            $navigationBase = $url_base . $partArchive . ($print ? '&print=1&tmpl=component' : '');
            $print_link = Route::_(JemOutput::prepareExportLink(JemOutput::buildPrintLink($url_base . $partDate, $task === 'archive')));
            $pdf_link = Route::_(JemOutput::prepareExportLink('index.php?option=com_jem&view=venue&layout=pdf' . $partVenid
                . $partItemid . $partDate . $partArchive . '&venue_calendar_pdf=1&format=raw'));
            $archive_link = Route::_($url_base);

            // init calendar
            $cal = new JemCalendar($year, $month, 0);
            if ($params->get('show_year_navigation', 0)) {
                $cal->enableYearNav($navigationBase);
            }
            $cal->enableMonthNav($navigationBase);
            $cal->setFirstWeekDay(JemHelper::firstWeekDay($params));
            $cal->enableDayLinks(JemCalendarDayLink::build('index.php?option=com_jem&view=day' . $partLocid . $partItemid . $partArchive, (int) $itemid, $task));

            // map variables
            $this->rows          = $rows;
            $this->venue         = $venue;
            $this->venueOptions  = $venueOptions;
            $this->showVenueSelector = $showVenueSelector;
            $this->useFancyVenueSelector = $useFancyVenueSelector;
            $this->locid         = $venueID;
            $this->params        = $params;
            $this->jemsettings   = $jemsettings;
            $this->settings      = $settings;
            $this->permissions   = $permissions;
            $this->cal           = $cal;
            $this->calendarYear  = $year;
            $this->calendarMonth = $month;
            $this->pageclass_sfx = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;
            $this->print_link    = $print_link;
            $this->pdf_link      = $pdf_link;
            $this->archive_link  = $archive_link;
            $this->print         = $print;
            $this->ical_link     = (int) $venue->id . $partItemid . $partDate;
            $this->task          = $task;

        }
        else
        {
            ### Venue List view ###

            // initialize variables
            $app         = Factory::getApplication();
            $document    = $app->getDocument();
            $menu        = $app->getMenu();
            $menuitem    = $menu->getActive();
            $jemsettings = JemHelper::config();
            $settings    = JemHelper::globalattribs();
            $params      = $app->getParams('com_jem');
            $pathway     = $app->getPathWay ();
            $uri         = Uri::getInstance();
            $jinput      = $app->input;
            $task        = $jinput->getCmd('task', '');
            $print       = $jinput->getBool('print', false);
            $user        = JemFactory::getUser();
            $itemid      = $app->input->getInt('id', 0) . ':' . $app->input->getInt('Itemid', 0);

            // Load css
            JemHelper::loadCss('jem');
            JemHelper::loadCustomCss();
            JemHelper::loadCustomTag();

            if ($print) {
                JemHelper::loadCss('print');
                $document->setMetaData('robots', 'noindex, nofollow');
            }

            // get data from model
            $rows  = $this->get('Items');
            $venue = $this->get('Venue');

            // check for data error
            if (empty($venue)) {
                throw new \Exception(Text::_('COM_JEM_VENUE_ERROR_VENUE_NOT_FOUND'), 404);
            }

            $this->venueHierarchy = $this->makeVenueHierarchyState($venue);

            if (empty($venue->user_has_access_venue)) {
                if ($user->get('guest') || !$user->get('id')) {
                    $app->enqueueMessage(Text::_('COM_JEM_LOGIN_TO_ACCESS'), 'warning');
                    $app->redirect(Route::_('index.php?option=com_users&view=login&return=' . base64_encode($uri->toString()), false));

                    return;
                }

                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            // are events available?
            $noevents = (!$rows) ? 1 : 0;

            // Decide which parameters should take priority
            $useMenuItemParams = ($menuitem && $menuitem->query['option'] == 'com_jem'
                                            && $menuitem->query['view']   == 'venue'
                                            && (!isset($menuitem->query['layout']) || $menuitem->query['layout'] == 'default')
                                            && JemDetailMenu::id($menuitem->query['id'] ?? null) === (int) $venue->id);

            // get search & user-state variables
            $filter_order = $this->getModel()->getState('list.ordering', 'a.dates');
            $filter_order_Dir = $this->getModel()->getState('list.direction', 'ASC');
            $filter_type      = JemFilterInput::state($app, 'com_jem.venue.'.$itemid.'.filter_type', 'filter_type', 0, 'int');
            $search           = JemFilterInput::state($app, 'com_jem.venue.'.$itemid.'.filter_search', 'filter_search', '', 'string');
            $search_month     = JemFilterInput::state($app, 'com_jem.category.'.$itemid.'.filter_month', 'filter_month', '', 'string');

            // table ordering
            $lists['order_Dir'] = $filter_order_Dir;
            $lists['order']     = $filter_order;

            // Get image
            $limage = JemImage::flyercreator($venue->locimage, 'venue', $venue->image_path ?? '');

            // Add feed links
            $link = '&format=feed&id='.$venue->id.'&limitstart=';
            $attribs = array('type' => 'application/rss+xml', 'title' => 'RSS 2.0');
            $this->document->addHeadLink(Route::_($link . '&type=rss'), 'alternate', 'rel', $attribs);
            $attribs = array('type' => 'application/atom+xml', 'title' => 'Atom 1.0');
            $this->document->addHeadLink(Route::_($link . '&type=atom'), 'alternate', 'rel', $attribs);

            // pathway, page title, page heading
            if ($useMenuItemParams) {
                $pagetitle   = $params->get('page_title', $menuitem->title ? $menuitem->title : $venue->venue);
                $pageheading = $params->get('page_heading', $pagetitle);
                $pathwayKeys = array_keys($pathway->getPathway());
                $lastPathwayEntryIndex = end($pathwayKeys);
                $pathway->setItemName($lastPathwayEntryIndex, $menuitem->title);
                //$pathway->setItemName(1, $menuitem->title);
            } else {
                $pagetitle   = $venue->venue;
                $pageheading = $pagetitle;
                $pathway->addItem($pagetitle, Route::_(JemHelperRoute::getVenueRoute($venue->slug)));
            }
            $pageclass_sfx = $params->get('pageclass_sfx');

            // create the pathway
            if ($task == 'archive') {
                $pathway->addItem (Text::_('COM_JEM_ARCHIVE'), Route::_(JemHelperRoute::getVenueRoute($venue->slug).'&task=archive'));
                $print_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getVenueRoute($venue->slug).'&task=archive&print=1&tmpl=component'));
                $pagetitle   .= ' - ' . Text::_('COM_JEM_ARCHIVE');
                $pageheading .= ' - ' . Text::_('COM_JEM_ARCHIVE');
            } else {
                //$pathway->addItem($venue->venue, Route::_(JemHelperRoute::getVenueRoute($venue->slug)));
                $print_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getVenueRoute($venue->slug).'&print=1&tmpl=component'));
            }
            $archive_link = Route::_(JemHelperRoute::getVenueRoute($venue->slug));
            $pdf_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getVenueRoute($venue->slug) . ($task == 'archive' ? '&task=archive' : '') . '&format=raw&layout=pdf'));

            $params->set('page_heading', $pageheading);

            // Add site name to title if param is set
            if ($app->get('sitename_pagetitles', 0) == 1) {
                $pagetitle = Text::sprintf('JPAGETITLE', $app->get('sitename'), $pagetitle);
            }
            elseif ($app->get('sitename_pagetitles', 0) == 2) {
                $pagetitle = Text::sprintf('JPAGETITLE', $pagetitle, $app->get('sitename'));
            }

            // set Page title & Meta data
            $document->setTitle($pagetitle);
            $document->setMetaData('title', $pagetitle);
            $document->setMetadata('keywords', (string) ($venue->meta_keywords ?? ''));
            $document->setDescription(strip_tags((string) ($venue->meta_description ?? '')));

            // Check if the user has permission to add things
            $permissions = new stdClass();
            $permissions->canAddEvent = JemFrontendAccess::canAddEventSomewhere($user);
            $permissions->canAddVenue = $user->can('add', 'venue');

            // Check if the user has permission to edit-this venue
            $permissions->canEditVenue = $user->can('edit', 'venue', $venue->id, $venue->created_by);
            $permissions->canEditPublishVenue = $user->can(array('edit', 'publish'), 'venue', $venue->id, $venue->created_by);

            // Generate Venuedescription
            $venuedescription = (string) ($venue->locdescription ?? '');
            if (($venue->locdescription ?? '') !== '' && ($venue->locdescription ?? '') !== '<br>') {
                // execute plugins
                $venue->text = $venue->locdescription;
                $venue->title = $venue->venue;
                PluginHelper::importPlugin ('content');
                $app->triggerEvent ('onContentPrepare', array ('com_jem.venue', &$venue, &$params, 0));
                $venuedescription = $venue->text;
            }

            // build the url
            if (!empty($venue->url) && !preg_match('%^http(s)?://%', $venue->url)) {
                $venue->url = 'https://' . $venue->url;
            }

            // prepare the url for output
            if (StringHelper::strlen($venue->url) > 35) {
                $venue->urlclean = $this->escape(StringHelper::substr($venue->url, 0, 35)) . '...';
            } else {
                $venue->urlclean = $this->escape($venue->url);
            }

            // create flag
            if ($venue->country) {
                $venue->countryimg = JemHelperCountries::getCountryFlag($venue->country);
            }

            // Create the pagination object
            $pagination = $this->get('Pagination');
            $pagination->setAdditionalUrlParam('option', 'com_jem');
            $pagination->setAdditionalUrlParam('view', 'venue');
            $pagination->setAdditionalUrlParam('layout', 'default');
            $pagination->setAdditionalUrlParam('id', (string) $venue->slug);

            if ($menuitem && isset($menuitem->id)) {
                $pagination->setAdditionalUrlParam('Itemid', (int) $menuitem->id);
            }

            // filters
            $filters = array ();

            // ALL events have the same venue - so hide this from filter and list
            $jemsettings->showlocate = 0;

            if ($jemsettings->showtitle == 1) {
                $filters[] = HTMLHelper::_('select.option', '1', Text::_('COM_JEM_TITLE'));
            }
            if ($jemsettings->showlocate == 1) {
                $filters[] = HTMLHelper::_('select.option', '2', Text::_('COM_JEM_VENUE'));
            }
            if ($jemsettings->showcity == 1) {
                $filters[] = HTMLHelper::_('select.option', '3', Text::_('COM_JEM_CITY'));
            }
            if ($jemsettings->showcat == 1) {
                $filters[] = HTMLHelper::_('select.option', '4', Text::_('COM_JEM_CATEGORY'));
            }
            if ($jemsettings->showstate == 1) {
                $filters[] = HTMLHelper::_('select.option', '5', Text::_('COM_JEM_STATE'));
            }
            $lists['filter'] = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'inputbox'), 'value', 'text', $filter_type);

            // search filter
            $lists['search'] = $search;
            if(!empty($search_month)){
                $lists['month'] = $search_month;
            }

            // don't show venue-related columns on Venue view
            $lists['hide'] = array('venue' => 1);

            // mapping variables
            $this->lists            = $lists;
            $this->action           = $uri->toString();
            $this->rows             = $rows;
            $this->noevents         = $noevents;
            $this->venue            = $venue;
            $this->print_link       = $print_link;
            $this->pdf_link         = $pdf_link;
            $this->archive_link     = $archive_link;
            $this->print            = $print;
            $this->params           = $params;
            $this->limage           = $limage;
            $this->venuedescription = $venuedescription;
            $this->pagination       = $pagination;
            $this->jemsettings      = $jemsettings;
            $this->settings         = $settings;
            $this->permissions      = $permissions;
            $this->show_status      = $permissions->canEditPublishVenue;
            $this->item             = $menuitem;
            $this->pagetitle        = $pagetitle;
            $this->task             = $task;
            $this->pageclass_sfx    = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;
        }

        parent::display($tpl);
    }

    /**
     * Preserve hierarchy data independently of content-plugin mutations.
     */
    private function makeVenueHierarchyState($venue)
    {
        return array(
            'parent_venue_id' => (int) ($venue->parent_venue_id ?? 0),
            'parent_venue_name' => (string) ($venue->parent_venue_name ?? ''),
            'parent_venue_alias' => (string) ($venue->parent_venue_alias ?? ''),
            'child_venues' => (array) ($venue->child_venues ?? array()),
        );
    }
}
?>
