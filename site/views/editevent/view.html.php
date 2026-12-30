<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once JPATH_SITE . '/components/com_jem/classes/filterinput.class.php';

require_once JPATH_COMPONENT_SITE . '/classes/imagepublicationpolicy.class.php';

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Factory;
/**
 * Editevent-View
 */
class JemViewEditevent extends JemView
{
    public $form;
    public $item;
    protected $return_page;
    public $state;

    /**
     * Editevent-View
     */
    public function display($tpl = null)
    {
        $app  = Factory::getApplication();
        $user = JemFactory::getUser();

        // Fail closed before selector layouts can query venues, contacts, articles or users.
        if (JemFrontendAccess::redirectGuestToLogin($app)) {
            return false;
        }

        if ($this->getLayout() == 'choosevenue') {
            $this->_displaychoosevenue($tpl);
            return;
        }

        if ($this->getLayout() == 'choosecontact') {
            $this->_displaychoosecontact($tpl);
            return;
        }

        if ($this->getLayout() == 'choosearticle') {
            $this->_displaychoosearticle($tpl);
            return;
        }

        if ($this->getLayout() == 'chooseusers') {
            $this->_displaychooseusers($tpl);
            return;
        }

        // Initialise variables.
        $jemsettings = JemHelper::config();
        $settings    = JemHelper::globalattribs();
        $document    = $app->getDocument();
        $model       = $this->getModel();
        $menu        = $app->getMenu();
        $menuitem    = $menu->getActive();
        $pathway     = $app->getPathway();
        $url         = Uri::root();

        // Get model data.
        $this->state = $this->get('State');
        $this->item = $this->get('Item');
        $this->params = $this->state->get('params');

        // Create a shortcut for $item and params.
        $item = $this->item;
        $params = $this->params;

        $this->form = $this->get('Form');
        $this->featurePolicy = JemFeaturePolicy::current();
        $this->return_page = $this->get('ReturnPage');
        $this->invited = (array)$this->get('InvitedUsers');

        // check for data error
        if (empty($item)) {
            throw new Exception(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'), 500);
        }

        if (empty($item->id)) {
            // Check if the user has access to the form
            $authorised = JemFrontendAccess::canAddEventSomewhere(
                $user,
                Factory::getApplication()->input->getInt('catid', 0)
            );
        } else {
            // Check if user can edit
            $authorised = (bool)$item->params->get('access-edit');
        }

        $access = isset($item->access) ? $item->access : 0;
        if (!empty($item->id)) {
            $authorised = $authorised && JemFrontendAccess::canAssignViewLevel($user, $access);
        }

        if ($authorised !== true) {
            throw new Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        require_once JPATH_SITE . '/components/com_jem/classes/waitinglistpromotion.class.php';
        if (!empty($item->id) && JemWaitingListPromotion::hasInvalidCapacityConfiguration($item)) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_EVENT_PRICING_ERROR_EXACT_CAPACITY'), 'warning');
        }

        // Decide which parameters should take priority
        $useMenuItemParams = ($menuitem && $menuitem->query['option'] == 'com_jem'
            && ($menuitem->query['view']   == 'editevent')
            && (0 == $item->id) && (!isset($_GET['from_id']))); // menu item is always for new event

        $title = ($item->id == 0) ? Text::_('COM_JEM_EDITEVENT_ADD_EVENT')
            : Text::sprintf('COM_JEM_EDITEVENT_EDIT_EVENT', $item->title);

        if ($useMenuItemParams) {
            $pagetitle = $menuitem->title ? $menuitem->title : $title;
            $params->def('page_title', $pagetitle);
            $params->def('page_heading', $pagetitle);
            $pathwayKeys = array_keys($pathway->getPathway());
            $lastPathwayEntryIndex = end($pathwayKeys);
            $pathway->setItemName($lastPathwayEntryIndex, $menuitem->title);
            //$pathway->setItemName(1, $menuitem->title);

            // Load layout from menu item if one is set else from event if there is one set
            if (isset($menuitem->query['layout'])) {
                $this->setLayout($menuitem->query['layout']);
            } elseif ($layout = $item->params->get('event_layout')) {
                $this->setLayout($layout);
            }

            $item->params->merge($params);
        } else {
            $pagetitle = $title;

            $params->set('page_title', $pagetitle);
            $params->set('page_heading', $pagetitle);
            $params->set('introtext', ''); // there is definitely no introtext.
            $params->set('showintrotext', 0);
            $pathway->addItem($pagetitle, ''); // link not required here so '' is ok

            // Check for alternative layouts (since we are not in an edit-event menu item)
            // Load layout from event if one is set
            if ($layout = $item->params->get('event_layout')) {
                $this->setLayout($layout);
            }

            $temp = clone($params);
            $temp->merge($item->params);
            $item->params = $temp;
        }

        if (!empty($this->item) && isset($this->item->id)) {
            // $this->item->images = json_decode($this->item->images);
            // $this->item->urls = json_decode($this->item->urls);

            $tmp = new stdClass();

            // check for recurrence
            if (empty($this->item->series_id) && (($this->item->recurrence_type != 0) || ($this->item->recurrence_first_id != 0))) {
                $tmp->recurrence_type = 0;
                $tmp->recurrence_first_id = 0;
            }

            // $tmp->images = $this->item->images;
            // $tmp->urls = $this->item->urls;
            $this->form->bind($tmp);
        }

        if (empty($item->id)) {
            if (!empty($item->catid)) {
                $this->form->setFieldAttribute('cats', 'prefer', $item->catid);
            }
            if (!empty($item->locid)) {
                $tmp = new stdClass();
                $tmp->locid = $item->locid;
                $this->form->bind($tmp);
            }
        }

        // Check for errors.
        $errors = $this->get('Errors');
        if (is_array($errors) && count($errors)) {
            Factory::getApplication()->enqueueMessage(implode("\n", $errors), 'warning');
            return false;
        }

        if (empty($item->id)) {
            $access = $this->form->getValue('access');

            if (!JemFrontendAccess::canAssignViewLevel($user, $access)) {
                $access = 0;
                $app->enqueueMessage(Text::_('COM_JEM_FRONTEND_ACCESS_DEFAULT_UNAVAILABLE'), 'warning');
            }

            $item->access = $access;
        }

        $access2 = JemHelper::getAccesslevelOptions(true, $access);
        if (empty($item->id) && !$access) {
            array_unshift($access2, (object) array(
                'value' => '0',
                'text' => Text::_('COM_JEM_FRONTEND_ACCESS_CHOOSE'),
            ));
        }
        $this->access = $access2;

        // Load css
        JemHelper::loadCss('jem');
        JemHelper::loadCustomCss();
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        JemHelper::loadCss('jem-attachments');

        // Load scripts
        $wa->registerScript('jem.attachments', 'com_jem/attachments.js')->useScript('jem.attachments');
        // Keep the editor script and layout in sync across updates, including local builds.
        $wa->registerAndUseScript('jem.recurrence', 'com_jem/recurrence.js', [
            'version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/js/recurrence.js'),
        ]);
        $wa->usePreset('choicesjs')->useScript('webcomponent.field-fancy-select');
        $wa->registerAndUseStyle('jem.recurrence', 'com_jem/recurrence.css', [
            'version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/css/recurrence.css'),
        ]);
        Text::script('COM_JEM_RECURRENCE_WEEKLY_DAYS');
        Text::script('COM_JEM_RECURRENCE_WEEKLY_HELP');
        Text::script('JGLOBAL_SELECT_NO_RESULTS_MATCH');
        Text::script('JGLOBAL_SELECT_PRESS_TO_SELECT');
        $wa->registerScript('jem.seo', 'com_jem/seo.js')->useScript('jem.seo');
        $wa->registerScript('jem.unlimited', 'com_jem/unlimited.js')->useScript('jem.unlimited');
        $wa->registerScript('jem.other', 'com_jem/other.js')->useScript('jem.other');

        if (empty($item->id)) {
            $publishableCategories = array();

            foreach ($user->getJemCategories('add', 'event', array('use_disable' => true)) as $category) {
                if (empty($category->disable)
                    && $user->can('publish', 'event', 0, (int) $user->id, array((int) $category->id))) {
                    $publishableCategories[] = (int) $category->id;
                }
            }

            $document->addScriptOptions('jem.eventPublishState', $publishableCategories);
            $wa->registerScript('jem.event-publish-state', 'com_jem/event-publish-state.js')
                ->useScript('jem.event-publish-state');
        }

        // Escape strings for HTML output
        $pageclass_sfx          = $item->params->get('pageclass_sfx');
        $this->pageclass_sfx = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;
        $this->dimage        = JemImage::flyercreator($this->item->datimage, 'event', $this->item->image_path ?? '');
        $this->dfullimage    = JemImage::flyercreator($this->item->fullimage ?? '', 'event', $this->item->image_path ?? '');
        $this->jemsettings   = $jemsettings;
        $this->settings      = $settings;
        $this->infoimage     = HTMLHelper::_('image', 'com_jem/icon-16-hint.webp', Text::_('COM_JEM_NOTES'), NULL, true);

        $this->user = $user;
        $permissions = new stdClass();
        $permissions->canAddVenue = $user->can('add', 'venue');
        require_once JPATH_SITE . '/components/com_jem/classes/guestbookingsettings.class.php';
        $permissions->canConfigureGuestBooking = JemGuestBookingSettings::canConfigure($user, $item);
        $this->permissions = $permissions;

        if ($params->get('enable_category') == 1) {
            $this->form->setFieldAttribute('catid', 'default', $params->get('catid', 1));
            $this->form->setFieldAttribute('catid', 'readonly', 'true');
        }

        // A new event has no fixed category yet. Keep the field disabled until
        // the selected categories all grant publish permission.
        if (empty($item->id)) {
            $this->form->setFieldAttribute('published', 'disabled', 'true');
            $this->form->setFieldAttribute('featured', 'disabled', 'true');
        }

        // Preserve the existing-event permission check and safe default.
        if (empty($item->params) || !$item->params->get('access-change', false)) {
            $this->form->setFieldAttribute('published', 'default', 0);
            $this->form->setFieldAttribute('featured', 'disabled', 'true');

            if (!empty($item->id)) {
                $this->form->setFieldAttribute('published', 'readonly', 'true');
                $this->form->setFieldAttribute('publish_up', 'disabled', 'true');
                $this->form->setFieldAttribute('publish_down', 'disabled', 'true');
            }
        }

        // configure image field: show max. file size, and possibly mark field as required
        $introTip = Text::_('COM_JEM_UPLOAD_IMAGE');
        $fullTip = Text::_('COM_JEM_UPLOAD_IMAGE');
        if ((int)$jemsettings->sizelimit > 0) {
            $fileSizeTip = ' <br>' . Text::sprintf('COM_JEM_MAX_FILE_SIZE_1', (int)$jemsettings->sizelimit);
            $introTip .= $fileSizeTip;
            $fullTip .= $fileSizeTip;
        }
        $this->imageIntroSummary = JemImage::profileSummary($jemsettings, JemImageProfilePolicy::EVENT_INTRO);
        $this->imageFullSummary = JemImage::profileSummary($jemsettings, JemImageProfilePolicy::EVENT_FULL);
        $this->imageIntroRequired = JemImageProfilePolicy::isRequired($jemsettings, JemImageProfilePolicy::EVENT_INTRO);
        $this->imageFullRequired = JemImageProfilePolicy::isRequired($jemsettings, JemImageProfilePolicy::EVENT_FULL);
        $introTip .= ' <br>' . $this->imageIntroSummary;
        $fullTip .= ' <br>' . $this->imageFullSummary;
        $this->form->setFieldAttribute('userfile', 'description', $introTip);
        $this->form->setFieldAttribute('fulluserfile', 'description', $fullTip);
        if ($jemsettings->imageenabled == 2) {
            $this->form->setFieldAttribute('userfile', 'required', 'true');
        }

        JemImagePublicationPolicy::configureEditingForm($this->form, 'event', $jemsettings);

        // configure invited field
        if ($jemsettings->regallowinvitation == 1) {
            $this->form->setValue('invited', null, implode(',', $this->invited));
            $this->form->setFieldAttribute('invited', 'eventid', (int)$this->item->id);
        }

        if (!empty($this->item->event_links)) {
            $this->form->bind(array(
                'event_links' => $this->item->event_links,
            ));
        }

        if (!empty($this->item->attribs)) {
            $attribs = json_decode($this->item->attribs, true);

            if (is_array($attribs)) {
                $this->form->bind(array(
                    'attribs' => array_diff_key($attribs, (array) $this->form->getValue('attribs', null, [])),
                ));
            }
        }

        $this->_prepareDocument();
        parent::display($tpl);
    }


    /**
     * Prepares the document
     */
    protected function _prepareDocument()
    {
        $app = Factory::getApplication();

        $title = $this->params->get('page_title');
        if ($app->get('sitename_pagetitles', 0) == 1) {
            $title = Text::sprintf('JPAGETITLE', $app->get('sitename'), $title);
        }
        elseif ($app->get('sitename_pagetitles', 0) == 2) {
            $title = Text::sprintf('JPAGETITLE', $title, $app->get('sitename'));
        }
        $this->document->setTitle($title);

        // TODO: Is it useful to have meta data in an edit view?
        //       Also shouldn't be "robots" set to "noindex, nofollow"?
        if ($this->params->get('menu-meta_description')) {
            $this->document->setDescription($this->params->get('menu-meta_description'));
        }

        if ($this->params->get('menu-meta_keywords')) {
            $this->document->setMetadata('keywords', $this->params->get('menu-meta_keywords'));
        }

        if ($this->params->get('robots')) {
            $this->document->setMetadata('robots', $this->params->get('robots'));
        }
    }


    /**
     * Creates the output for the venue select listing
     */
    protected function _displaychoosevenue($tpl)
    {
        $app         = Factory::getApplication();
        $jinput      = Factory::getApplication()->input;
        $jemsettings = JemHelper::config();
        //    $db          = Factory::getContainer()->get('DatabaseDriver');
        $document    = $app->getDocument();

        $filter_type      = JemFilterInput::state($app, 'com_jem.selectvenue.filter_type', 'filter_type', 0, 'int');
        $filter_state     = JemFilterInput::state($app, 'com_jem.selectvenue.filter_state', 'filter_state', '*', 'word');
        $search           = JemFilterInput::state($app, 'com_jem.selectvenue.filter_search', 'filter_search', '', 'string');

        // Get/Create the model
        $rows       = $this->get('Venues');
        $pagination = $this->get('VenuesPagination');

        // filter state
        $lists['state'] = HTMLHelper::_('grid.state', $filter_state);

        // table ordering
        $lists['order_Dir'] = $this->getModel()->getState('list.direction', 'ASC');
        $lists['order'] = $this->getModel()->getState('list.ordering');

        $document->setTitle(Text::_('COM_JEM_SELECT_VENUE'));
        JemHelper::loadCss('jem');
        JemHelper::loadCustomCss();

        $filters = array();
        $filters[] = HTMLHelper::_('select.option', '1', Text::_('COM_JEM_VENUE'));
        $filters[] = HTMLHelper::_('select.option', '2', Text::_('COM_JEM_CITY'));
        $filters[] = HTMLHelper::_('select.option', '3', Text::_('COM_JEM_STATE'));
        $filters[] = HTMLHelper::_('select.option', '4', Text::_('COM_JEM_COUNTRY'));
        $searchfilter = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'inputbox'), 'value', 'text', $filter_type);

        $this->rows         = $rows;
        $this->searchfilter = $searchfilter;
        $this->pagination   = $pagination;
        $this->lists        = $lists;
        $this->filter       = $search;
        $this->parentVenueId = $jinput->getInt('parent_venue_id', 0);

        parent::display($tpl);
    }


    /**
     * Creates the output for the contact select listing
     */
    protected function _displaychoosecontact($tpl)
    {
        $app         = Factory::getApplication();
        $jinput      = Factory::getApplication()->input;
        $jemsettings = JemHelper::config();
        //    $db          = Factory::getContainer()->get('DatabaseDriver');
        $document    = $app->getDocument();

        $filter_type      = JemFilterInput::state($app, 'com_jem.selectcontact.filter_type', 'filter_type', 0, 'int');
        $search           = JemFilterInput::state($app, 'com_jem.selectcontact.filter_search', 'filter_search', '', 'string');

        // Load css
        JemHelper::loadCss('jem');
        JemHelper::loadCustomCss();

        $document->setTitle(Text::_('COM_JEM_SELECT_CONTACT'));

        // Get/Create the model
        $rows       = $this->get('Contacts');
        $pagination = $this->get('ContactsPagination');

        // table ordering
        $lists['order_Dir'] = $this->getModel()->getState('list.direction', 'ASC');
        $lists['order'] = $this->getModel()->getState('list.ordering');

        //Build search filter
        $filters = array();
        $filters[] = HTMLHelper::_('select.option', '1', Text::_('COM_JEM_NAME'));
        /*    $filters[] = HTMLHelper::_('select.option', '2', Text::_('COM_JEM_ADDRESS')); */ // data security
        $filters[] = HTMLHelper::_('select.option', '3', Text::_('COM_JEM_CITY'));
        $filters[] = HTMLHelper::_('select.option', '4', Text::_('COM_JEM_STATE'));
        $filters[] = HTMLHelper::_('select.option', '5', Text::_('COM_JEM_COUNTRY'));
        $filters[] = HTMLHelper::_('select.option', '6', Text::_('COM_JEM_CATEGORY'));
        $searchfilter = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'inputbox'), 'value', 'text', $filter_type);

        // search filter
        $lists['search']= $search;

        //assign data to template
        $this->searchfilter = $searchfilter;
        $this->lists        = $lists;
        $this->rows         = $rows;
        $this->pagination   = $pagination;

        parent::display($tpl);
    }


    /**
     * Creates the output for the article select listing
     */
    protected function _displaychoosearticle($tpl)
    {
        $app         = Factory::getApplication();
        $jinput      = $app->input;
        $jemsettings = JemHelper::config();
        $document    = $app->getDocument();

        $filter_order     = JemFilterInput::state($app, 'com_jem.selectarticle.filter_order', 'filter_order', 'a.title', 'cmd');
        $filter_order_Dir = JemFilterInput::state($app, 'com_jem.selectarticle.filter_order_Dir', 'filter_order_Dir', 'ASC', 'word');
        $filter_type      = JemFilterInput::state($app, 'com_jem.selectarticle.filter_type', 'filter_type', 0, 'int');
        $search           = JemFilterInput::state($app, 'com_jem.selectarticle.filter_search', 'filter_search', '', 'string');

        JemHelper::loadCss('jem');
        JemHelper::loadCustomCss();

        $document->setTitle(Text::_('COM_JEM_SELECT_ARTICLE'));

        $rows       = $this->get('Articles');
        $pagination = $this->get('ArticlesPagination');

        $lists['order_Dir'] = $filter_order_Dir;
        $lists['order']     = $filter_order;
        $lists['search']    = $search;

        $filters = array();
        $filters[] = HTMLHelper::_('select.option', '1', Text::_('COM_JEM_TITLE'));
        $filters[] = HTMLHelper::_('select.option', '2', Text::_('JCATEGORY'));
        $searchfilter = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'inputbox'), 'value', 'text', $filter_type);

        $this->searchfilter = $searchfilter;
        $this->lists        = $lists;
        $this->rows         = $rows;
        $this->pagination   = $pagination;

        parent::display($tpl);
    }


    /**
     * Creates the output for the users select listing
     */
    protected function _displaychooseusers($tpl)
    {
        $app         = Factory::getApplication();
        $jinput      = $app->input;
        $jemsettings = JemHelper::config();
        //    $db          = Factory::getContainer()->get('DatabaseDriver');
        $document    = $app->getDocument();
        $model       = $this->getModel();

        // no filters, hard-coded
        $filter_order     = 'usr.name';
        $filter_order_Dir = '';
        $filter_type      = '';
        $search           = '';
        $limitstart       = 0;
        $limit            = 0;
        $eventId          = $jinput->getInt('a_id', 0);

        // Load css
        JemHelper::loadCss('jem');
        JemHelper::loadCustomCss();

        $document->setTitle(Text::_('COM_JEM_SELECT_USERS_TO_INVITE'));

        // Get/Create the model
        $model->setState('event.id', $eventId);
        $rows       = $this->get('Users');
        $pagination = $this->get('UsersPagination');

        // table ordering
        $lists['order_Dir'] = $filter_order_Dir;
        $lists['order']     = $filter_order;

        //Build search filter - unused
        $filters = array();
        $filters[] = HTMLHelper::_('select.option', '1', Text::_('COM_JEM_NAME'));
        $searchfilter = HTMLHelper::_('select.genericlist', $filters, 'filter_type', array('size'=>'1','class'=>'inputbox'), 'value', 'text', $filter_type);

        // search filter - unused
        $lists['search']= $search;

        //assign data to template
        $this->searchfilter = $searchfilter;
        $this->lists        = $lists;
        $this->rows         = $rows;
        $this->pagination   = $pagination;

        parent::display($tpl);
    }

}
?>
