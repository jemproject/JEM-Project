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

require_once __DIR__ . '/../../helpers/calendardaylink.php';

/**
 * Category-View
 */
class JemViewCategory extends JemView
{
    public $state;
    public $items;
    public $category;
    protected $children;
    public $pagination;


    public function __construct($config = array())
    {
        parent::__construct($config);

        // additional path for common templates + corresponding override path
        $this->addCommonTemplatePath();
    }

    /**
     * Creates the Category View
     */
    public function display($tpl = null)
    {
        if ($this->getLayout() == 'calendar')
        {
            ### Category Calendar view ###

            //initialize variables
            $app         = Factory::getApplication();
            $document    = $app->getDocument();
            $jemsettings = JemHelper::config();
            $settings    = JemHelper::globalattribs();
            $user        = JemFactory::getUser();
            $menu        = $app->getMenu();
            $menuitem    = $menu->getActive();
            $params      = $app->getParams();
            $uri         = Uri::getInstance();
            $pathway     = $app->getPathWay();
            $print       = $app->input->getBool('print', false);
            $url          = Uri::root();
            // Load css
            JemHelper::loadCss('jem');
            JemHelper::loadCss('calendar');
            JemHelper::loadCustomCss();
            JemHelper::loadCustomTag();

            if ($print) {
                JemHelper::loadCss('print');
                $document->setMetaData('robots', 'noindex, nofollow');
            }

            $evlinkcolor       = $params->get('eventlinkcolor');
            $evbackgroundcolor = $params->get('eventbackgroundcolor');
            $currentdaycolor   = $params->get('currentdaycolor');
            $eventandmorecolor = $params->get('eventandmorecolor');

            $style = '
            div#jem .eventcontentinner a {color: inherit;}
            div#jem .eventandmore a {color:' . $evlinkcolor . ';}
            .eventcontentinner {background-color:'.$evbackgroundcolor .';}
            .eventandmore {background-color:'.$eventandmorecolor .';}
            .today .daynum {background-color:'.$currentdaycolor.';}';
            $document->addStyleDeclaration($style);

            // add javascript (using full path - see issue #590)
            // HTMLHelper::_('script', 'media/com_jem/js/calendar.js');
            $calendarScript = JPATH_ROOT . '/media/com_jem/js/calendar.js';
            $document->addScript($url . 'media/com_jem/js/calendar.js' . (is_file($calendarScript) ? '?v=' . filemtime($calendarScript) : ''));

            // Retrieve date variables
            $currentDate    = explode('-', JemHelper::getJoomlaDate());
            $requestedYear  = $app->input->getInt('yearID', (int) $currentDate[0]);
            $requestedMonth = $app->input->getInt('monthID', (int) $currentDate[1]);
            list($year, $month, $validCalendarMonth) = JemHelper::normaliseCalendarMonth(
                $requestedYear,
                $requestedMonth
            );

            if (!$validCalendarMonth) {
                $app->enqueueMessage(Text::_('COM_JEM_INVALID_DATE_REQUESTED_USING_CURRENT'), 'notice');
            }

            $catid = $app->input->getInt('id', 0);
            if (empty($catid)) {
                $catid = $params->get('id');
            }
            $catid = (int) $catid;

            // get data from model and set the month
            $model = $this->getModel('CategoryCal');
            $model->setId($catid);
            $model->setDate(sprintf('%04d-%02d-01', $year, $month));

            $category = $this->get('Category', 'CategoryCal');
            $rows     = $this->get('Items', 'CategoryCal');

            if (empty($category)) {
                throw new \Exception(Text::_('JGLOBAL_CATEGORY_NOT_FOUND'), 404);
            } elseif (!$category->user_has_access_category) {
                if ($user->get('guest') || !$user->get('id')) {
                    $app->enqueueMessage(Text::_('COM_JEM_LOGIN_TO_ACCESS'), 'warning');
                    $app->redirect(Route::_('index.php?option=com_users&view=login&return=' . base64_encode($uri->toString()), false));

                    return;
                }

                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            // Set Page title
            $pagetitle = $params->def('page_title', $menuitem->title ?? $category->catname);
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

            // Check if the user has permission to add things
            $permissions = new stdClass();
            $permissions->canAddEvent = $user->can('add', 'event', false, false, $catid);
            $permissions->canAddVenue = $user->can('add', 'venue', false, false, $catid);

            $itemid = $app->input->getInt('Itemid', 0);
            $partItemid = ($itemid > 0) ? '&Itemid='.$itemid : '';
            $partCatid = ($catid > 0) ? '&id=' . $catid : '';
            $url_base = 'index.php?option=com_jem&view=category&layout=calendar' . $partCatid . $partItemid;
            $partDate = ($year ? ('&yearID=' . $year) : '') . ($month ? ('&monthID=' . $month) : '');

            $task = $app->input->getCmd('task', '');
            $partArchive = $task === 'archive' ? '&task=archive' : '';
            $requestedMode = $app->input->getCmd('mode', '');
            $partMode = in_array($requestedMode, array('calendar', 'agenda'), true) ? '&mode=' . $requestedMode : '';
            $url_base .= $partMode;
            $navigationBase = $url_base . $partArchive . ($print ? '&print=1&tmpl=component' : '');
            $print_link = Route::_(JemOutput::prepareExportLink(JemOutput::buildPrintLink($url_base . $partDate, $task === 'archive')));
            $archive_link = Route::_($url_base);

            // init calendar
            $cal = new JemCalendar($year, $month, 0);
            if ($params->get('show_year_navigation', 0)) {
                $cal->enableYearNav($navigationBase);
            }
            $cal->enableMonthNav($navigationBase);
            $cal->setFirstWeekDay(JemHelper::firstWeekDay($params));
            $cal->enableDayLinks(JemCalendarDayLink::build('index.php?option=com_jem&view=day&catid=' . $catid . $partItemid . $partArchive, (int) $itemid, $task));

            $this->rows          = $rows;
            $this->catid         = $catid;
            $this->params        = $params;
            $this->jemsettings   = $jemsettings;
            $this->settings      = $settings;
            $this->permissions   = $permissions;
            $this->cal           = $cal;
            $this->calendarYear  = $year;
            $this->calendarMonth = $month;
            $this->pageclass_sfx = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;

            $this->print_link    = $print_link;
            $this->print         = $print;
            $this->ical_link     = $catid . $partItemid . $partDate;
            $this->archive_link  = $archive_link;
            $this->task          = $task;

        }
        else
        {
            ### Category List view ###

            //initialize variables
            $app         = Factory::getApplication();
            $document    = $app->getDocument();
            $jemsettings = JemHelper::config();
            $settings    = JemHelper::globalattribs();
            $user        = JemFactory::getUser();
            $print       = $app->input->getBool('print', false);

            // get menu information
            $uri      = Uri::getInstance();
            $pathway  = $app->getPathWay();
            $menu     = $app->getMenu();
            $menuitem = $menu->getActive();

            // Load css
            JemHelper::loadCss('jem');
            JemHelper::loadCustomCss();
            JemHelper::loadCustomTag();

            if ($print) {
                JemHelper::loadCss('print');
                $document->setMetaData('robots', 'noindex, nofollow');
            }

            // get data from model
            $state    = $this->get('State');
            $params   = $state->params;
            $items    = $this->get('Items');
            $category = $this->get('Category');
            $children = $this->get('Children');
            $parent   = $this->get('Parent');

            if (empty($category)) {
                throw new \Exception(Text::_('JGLOBAL_CATEGORY_NOT_FOUND'), 404);
            } else if(!$category->user_has_access_category) {
                if ($user->get('guest') || !$user->get('id')) {
                    $app->enqueueMessage(Text::_('COM_JEM_LOGIN_TO_ACCESS'), 'warning');
                    $app->redirect(Route::_('index.php?option=com_users&view=login&return=' . base64_encode($uri->toString()), false));

                    return;
                }

                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            // are events available?
            $noevents = (!$items) ? 1 : 0;

            // Decide which parameters should take priority
            $useMenuItemParams = ($menuitem && $menuitem->query['option'] == 'com_jem'
                                            && $menuitem->query['view']   == 'category'
                                            && (!isset($menuitem->query['layout']) || $menuitem->query['layout'] == 'default')
                                            && JemDetailMenu::id($menuitem->query['id'] ?? null) === (int) $category->id);

            // get variables
            $itemid = $app->input->getInt('id', 0) . ':' . $app->input->getInt('Itemid', 0);

            $this->showsubcats      = (bool)$params->get('usecat', 1);
            $this->showemptysubcats = (bool)$params->get('showemptychilds', 1);
            $this->includechildevents = (bool)$params->get('includechildevents', 0);

            $filter_order = $this->getModel()->getState('list.ordering', 'a.dates');
            $filter_order_Dir = $this->getModel()->getState('list.direction', 'ASC');
            $filter_type      = JemFilterInput::state($app, 'com_jem.category.'.$itemid.'.filter_filtertype', 'filter_type', 0, 'int');
            $search           = JemFilterInput::state($app, 'com_jem.category.'.$itemid.'.filter_search', 'filter_search', '', 'string');
            $search_month     = JemFilterInput::state($app, 'com_jem.category.'.$itemid.'.filter_month', 'filter_month', '', 'string');
            $task             = $app->input->get('task', '');

            // table ordering
            $lists['order_Dir'] = $filter_order_Dir;
            $lists['order']     = $filter_order;

            // search filter
            $filters = array();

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
            $lists['filter'] = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'form-select'), 'value', 'text', $filter_type);

            // search filter
            $lists['search'] = $search;
            if(!empty($search_month)){
                $lists['month'] = $search_month;
            }

            // don't show column "Category" on Category view
            $lists['hide'] = array('category' => 1);

            // Add feed links
            $link = '&format=feed&id='.$category->id.'&limitstart=';
            $attribs = array('type' => 'application/rss+xml', 'title' => 'RSS 2.0');
            $this->document->addHeadLink(Route::_($link . '&type=rss'), 'alternate', 'rel', $attribs);
            $attribs = array('type' => 'application/atom+xml', 'title' => 'Atom 1.0');
            $this->document->addHeadLink(Route::_($link . '&type=atom'), 'alternate', 'rel', $attribs);

            // create the pathway
            $cats    = new JemCategories($category->id);
            $parents = $cats->getParentlist();

            foreach ($parents as $parent) {
                $pathway->addItem($this->escape($parent->catname), Route::_(JemHelperRoute::getCategoryRoute($parent->slug)) );
            }

            // Show page heading specified on menu item or category title as heading - idea taken from com_content.
            //
            // Check to see which parameters should take priority
            // If the current view is the active menuitem and an category view for this category, then the menu item params take priority
            if ($useMenuItemParams) {
                $pagetitle   = $params->get('page_title', $menuitem->title ? $menuitem->title : $category->catname);
                $pageheading = $params->get('page_heading', $pagetitle);
                $pathwayKeys = array_keys($pathway->getPathway());
                $lastPathwayEntryIndex = end($pathwayKeys);
                $pathway->setItemName($lastPathwayEntryIndex, $menuitem->title);
                //$pathway->setItemName(1, $menuitem->title);
            } else {
                $pagetitle   = $category->catname;
                $pageheading = $pagetitle;
                $pathway->addItem($category->catname, Route::_(JemHelperRoute::getCategoryRoute($category->slug)) );
            }
            $pageclass_sfx = $params->get('pageclass_sfx');

            if ($task == 'archive') {
                $pathway->addItem(Text::_('COM_JEM_ARCHIVE'), Route::_(JemHelperRoute::getCategoryRoute($category->slug).'&task=archive'));
                $print_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getCategoryRoute($category->id) .'&task=archive&print=1&tmpl=component'));
                $pagetitle   .= ' - '.Text::_('COM_JEM_ARCHIVE');
                $pageheading .= ' - '.Text::_('COM_JEM_ARCHIVE');
            } else {
                $print_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getCategoryRoute($category->id) .'&print=1&tmpl=component'));
            }
            $archive_link = Route::_(JemHelperRoute::getCategoryRoute($category->id));

            $params->set('page_heading', $pageheading);

            // Add site name to title if param is set
            if ($app->get('sitename_pagetitles', 0) == 1) {
                $pagetitle = Text::sprintf('JPAGETITLE', $app->get('sitename'), $pagetitle);
            }
            elseif ($app->get('sitename_pagetitles', 0) == 2) {
                $pagetitle = Text::sprintf('JPAGETITLE', $pagetitle, $app->get('sitename'));
            }

            // Set Page title & Meta data
            $this->document->setTitle($pagetitle);
            $document->setMetaData('title', $pagetitle);
            $document->setMetadata('keywords', (string) $category->meta_keywords);
            $document->setDescription(strip_tags($category->meta_description ?? ''));

            // Check if the user has permission to add things
            $permissions = new stdClass();
            $permissions->canAddEvent = $user->can('add', 'event', false, false, $category->id);
            $permissions->canAddVenue = $user->can('add', 'venue', false, false, $category->id);

            // Create the pagination object
            $pagination = $this->get('Pagination');
            $pagination->setAdditionalUrlParam('option', 'com_jem');
            $pagination->setAdditionalUrlParam('view', 'category');
            $pagination->setAdditionalUrlParam('layout', 'default');
            $pagination->setAdditionalUrlParam('id', (string) $category->slug);

            if ($menuitem && isset($menuitem->id)) {
                $pagination->setAdditionalUrlParam('Itemid', (int) $menuitem->id);
            }

            $category->title = $category->catname;

            // Generate Categorydescription
            if (empty ($category->description)) {
                $description = Text::_('COM_JEM_NO_DESCRIPTION');
            } else {
                // execute plugins
                $category->text  = $category->description;
                PluginHelper::importPlugin('content');
                $app->triggerEvent('onContentPrepare', array('com_jem.category', &$category, &$params, 0));
                $description = $category->text;
            }

            $cimage = JemImage::flyercreator(
                (string) $category->image,
                'category',
                (string) ($category->image_path ?? '')
            );

            $this->lists         = $lists;
            $this->action        = $uri->toString();
            $this->archive_link  = $archive_link;
            $this->cimage        = $cimage;
            $this->rows          = $items;
            $this->noevents      = $noevents;
            $this->print_link    = $print_link;
            $this->print         = $print;
            $this->params        = $params;
            $this->dellink       = $permissions->canAddEvent; // deprecated
            $this->permissions   = $permissions;
            $this->task          = $task;
            $this->description   = $description;
            $this->pagination    = $pagination;
            $this->jemsettings   = $jemsettings;
            $this->settings      = $settings;
            $this->pageclass_sfx = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;
            $this->maxLevel      = $params->get('maxLevel', -1);
            $this->category      = $category;
            $this->canEditCategory = JemFrontendCategoryAccess::canEdit($user, $category);
            $this->children      = array($category->id => $children);
            $this->parent        = $parent;
            $this->user          = $user;
        }

        parent::display($tpl);
    }
}
?>
