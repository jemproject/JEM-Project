<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once JPATH_SITE . '/components/com_jem/classes/attendeeeditoraccess.class.php';

require_once dirname(__DIR__, 2) . '/helpers/detailmenu.php';

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\String\StringHelper;

/**
 * Event-View
 */
class JemViewEvent extends JemView
{
    /** @var bool Prevent repeating a deadline already shown inside the cancellation action. */
    public $cancellationDeadlineRendered = false;
    public $item;
    public $params;
    public $print;
    public $state;
    public $user;
    public $eventStructuredDataAnalysis = array();

    public function __construct($config = array())
    {
        parent::__construct($config);

        // additional path for common templates + corresponding override path
        $this->addCommonTemplatePath();
    }

    /**
     * Creates the output for the Event view
     */
    public function display($tpl = null)
    {
        $jemsettings       = JemHelper::config();
        $settings          = JemHelper::globalattribs();
        $app               = Factory::getApplication();
        $user              = JemFactory::getUser();
        $userId            = $user->get('id');
        $dispatcher        = JemFactory::getDispatcher();
        $document            = $app->getDocument();
        $wa                  = $document->getWebAssetManager();
        $model             = $this->getModel();
        $menu              = $app->getMenu();
        $menuitem          = $menu->getActive();
        $pathway           = $app->getPathway();
        $edit_att            = new \stdClass();
        $this->params      = $app->getParams('com_jem');
        $this->item        = $this->get('Item');

        // Stop before reading or assigning event properties when the requested
        // event does not exist. Model errors remain server-side errors; an
        // empty result without model errors is a genuine not-found response.
        if (empty($this->item)) {
            $errors = $this->get('Errors');

            if (is_array($errors) && count($errors)) {
                $app->enqueueMessage(implode("\n", $errors), 'warning');
                return false;
            }

            throw new \Exception(Text::_('COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'), 404);
        }

        // Keep hierarchy data outside the content object. Content plugins may
        // replace or normalise that object, especially on newer Joomla APIs.
        $this->eventHierarchy = array(
            'parent_event_id' => (int) ($this->item->parent_event_id ?? 0),
            'parent_event_title' => (string) ($this->item->parent_event_title ?? ''),
            'parent_event_alias' => (string) ($this->item->parent_event_alias ?? ''),
            'child_events' => (array) ($this->item->child_events ?? array()),
        );

        $this->contacts    = $this->get('Contacts');
        $this->print       = $app->input->getBool('print', false);
        $this->state       = $this->get('State');
        $this->user        = $user;
        $this->jemsettings = $jemsettings;
        $this->settings    = $settings;

        $categories        = isset($this->item->categories) ? $this->item->categories : $this->get('Categories');
        $this->categories  = $categories;
        $this->item->categories = $categories;
        $this->registers   = null;

        $registration      = $this->get('UserRegistration');

        $this->regs['not_attending'] = $model->getRegisters($this->state->get('event.id'), -1);
        $this->regs['invited']       = $model->getRegisters($this->state->get('event.id'),  0);
        $this->regs['attending']     = $model->getRegisters($this->state->get('event.id'),  1);
        $this->regs['waiting']       = $model->getRegisters($this->state->get('event.id'),  2);
        $this->regs['all']           = $model->getRegisters($this->state->get('event.id'), 'all');

        // get number waiting places
        $this->numWaitingPlaces=0;
        if($this->regs['waiting']!= false){
            foreach ($this->regs['waiting'] as $regwaitinguser){
                $this->numWaitingPlaces = $this->numWaitingPlaces + $regwaitinguser->places;
            }
        }

        $this->waitingListPriority = !empty($this->item->waitinglist) && (int) $this->item->maxplaces > 0
            && JemWaitingListPromotion::hasPriority(Factory::getContainer()->get('DatabaseDriver'), (int) $this->item->id);

        // loop through attendees
        $registers_array = array();
        if($this->regs['all'])
        {
            $showAttendeeNames = (int) $this->settings->get('event_show_attendeenames', 2);
            $isAttending = is_object($registration) && (int) $registration->status === 1;

            if($userId && ($showAttendeeNames !== 2 || $isAttending)){
                if ($this->settings->get('event_show_more_attendeedetails', '0'))
                {
                    $this->registers = $this->regs['all'];
                }
                else
                {
                    $this->registers = $this->regs['attending'];
                }
            }else{
                if ($this->settings->get('event_show_attendeenames', '0')==3)
                {
                    $this->registers = $this->regs['attending'];
                }
            }
        }

        //JemHelper::addLogEntry("Attendees:\n" . print_r($this->registers, true), __METHOD__);
        //JemHelper::addLogEntry("Attendees:\n" . print_r($this->regs, true), __METHOD__);

        // Check for errors.
        $errors = $this->get('Errors');
        if (is_array($errors) && count($errors)) {
            Factory::getApplication()->enqueueMessage(implode("\n", $errors), 'warning');
            return false;
        }

        // Create a shortcut for $item and params.
        $item   = $this->item;
        $params = $this->params;

        // Decide which parameters should take priority
        $useMenuItemParams = ($menuitem && $menuitem->query['option'] == 'com_jem'
            && $menuitem->query['view']   == 'event'
            && JemDetailMenu::id($menuitem->query['id'] ?? null) === (int) $item->id);

        // Add router helpers.
        $item->slug = $item->alias ? ($item->id.':'.$item->alias) : $item->id;
        $item->venueslug = $item->localias ? ($item->locid.':'.$item->localias) : $item->locid;

        // Check to see which parameters should take priority
        if ($useMenuItemParams) {
            // Merge so that the menu item params take priority
            $pagetitle = $params->def('page_title', $menuitem->title ? $menuitem->title : $item->title);
            $params->def('page_heading', $pagetitle);
            $pathwayKeys = array_keys($pathway->getPathway());
            $lastPathwayEntryIndex = end($pathwayKeys);
            $pathway->setItemName($lastPathwayEntryIndex, $menuitem->title);
            //$pathway->setItemName(1, $menuitem->title);

            // Load layout from active query (in case it is an alternative menu item)
            if (isset($menuitem->query['layout'])) {
                $this->setLayout($menuitem->query['layout']);
            } else {
                // Single-event menu item layout takes priority over alt layout for an event
                if ($layout = $item->params->get('event_layout')) {
                    $this->setLayout($layout);
                }
            }
            $item->params->merge($params);
        } else {
            // Merge the menu item params with the event params so that the event params take priority
            $pagetitle = $item->title;
            $params->set('page_title', $pagetitle);
            $params->set('page_heading', $pagetitle);
            $pathway->addItem($pagetitle, Route::_(JemHelperRoute::getEventRoute($item->slug)));

            // Check for alternative layouts (since we are not in a single-event menu item)
            // Single-event menu item layout takes priority over alt layout for an event
            if ($layout = $item->params->get('event_layout')) {
                $this->setLayout($layout);
            }

            $temp = clone($params);
            $temp->merge($item->params);
            $item->params = $temp;
        }

        $offset = $this->state->get('list.offset');

        // Check the view access to the event (the model has already computed the values).
        if (!$item->params->get('access-view')) { // && !$item->params->get('show_noauth') &&  $user->get('guest')) { - not supported yet
            if ($user->get('guest') || !$user->get('id')) {
                $app->enqueueMessage(Text::_('COM_JEM_LOGIN_TO_ACCESS'), 'warning');
                $app->redirect(Route::_('index.php?option=com_users&view=login&return=' . base64_encode(Uri::getInstance()->toString()), false));

                return;
            }

            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        // Select the visible description before preparing content plugins.
        // Keep the same layout precedence as the default and responsive templates.
        $eventLayout = (string) $item->params->get('event_details_layout', '');
        if ($eventLayout === '') {
            $eventLayout = (string) $this->settings->get('event_details_layout', 'details');
        }
        if (!in_array($eventLayout, ['details', 'compact'], true)) {
            $eventLayout = 'details';
        }
        foreach (['jem_layout', 'jem_event_layout'] as $layoutParameter) {
            $layoutOverride = $app->input->getCmd($layoutParameter, '');
            if (in_array($layoutOverride, ['details', 'compact'], true)) {
                $eventLayout = $layoutOverride;
            }
        }

        $introHtml = trim((string) $item->introtext);
        $fullHtml = trim((string) $item->fulltext);
        if ($eventLayout === 'compact' || $fullHtml === '' || $fullHtml === '<br>') {
            $item->text = $introHtml;
        } else {
            $item->text = $item->params->get('event_show_intro')
                ? trim($introHtml . $fullHtml)
                : $fullHtml;
        }

        // Process the content plugins //
        PluginHelper::importPlugin('content');
        $results = $dispatcher->triggerEvent('onContentPrepare', array ('com_jem.event', &$item, &$this->params, $offset));

        $item->event = new stdClass();
        $results = $dispatcher->triggerEvent('onContentAfterTitle', array('com_jem.event', &$item, &$this->params, $offset));
        $item->event->afterDisplayTitle = trim(implode("\n", $results));

        $results = $dispatcher->triggerEvent('onContentBeforeDisplay', array('com_jem.event', &$item, &$this->params, $offset));
        $item->event->beforeDisplayContent = trim(implode("\n", $results));

        $results = $dispatcher->triggerEvent('onContentAfterDisplay', array('com_jem.event', &$item, &$this->params, $offset));
        $item->event->afterDisplayContent = trim(implode("\n", $results));

        //use temporary class var to triggerEvent content prepare plugin for venue description
        $tempVenue = new stdClass();
        $tempVenue->text = $item->locdescription ?? '';
        $tempVenue->title = $item->venue ?? '';
        $results = $dispatcher->triggerEvent('onContentPrepare', array ('com_jem.event', &$tempVenue, &$this->params, $offset));
        $item->locdescription = $tempVenue->text;
        $item->venue = $tempVenue->title;

        // Increment the hit counter of the event.
        if (!$this->params->get('intro_only') && $offset == 0) {
            $model->hit();
        }

        // Escape strings for HTML output
        $pageclass_sfx          =  $this->item->params->get('pageclass_sfx');
        $this->pageclass_sfx = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;


        $this->print_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getRoute($item->slug).'&print=1&tmpl=component'));
        $this->pdf_link = Route::_(JemOutput::prepareExportLink(JemHelperRoute::getRoute($item->slug).'&format=raw&layout=pdf'));

        // Get images
        $detailImage = !empty($item->fullimage) ? $item->fullimage : $item->datimage;
        $this->dimage = JemImage::flyercreator($detailImage, 'event', $item->image_path ?? '');
        $this->limage = JemImage::flyercreator($item->locimage, 'venue', $item->venue_image_path ?? '');

        $articleUsage = (string) $item->params->get('article_usage', 'information');
        $associatedArticles = empty($item->article_content_applied) && $articleUsage !== 'none' ? JemHelper::getAssociatedArticles(array($item), $user->getAuthorisedViewLevels()) : array();
        $associatedArticle  = !empty($item->article_id) && isset($associatedArticles[$item->article_id]) ? $associatedArticles[$item->article_id] : null;
        $articleLink        = JemHelper::getAssociatedArticleLink($associatedArticle);
        $item->articlelink  = $articleLink['link'];
        $item->articletitle = $articleLink['title'];
        $item->articleeditlink = $articleLink['edit_link'] ?? '';
        $item->caneditarticle = !empty($articleLink['can_edit']);

        // Check if the user has permission to add things
        $permissions = new stdClass();
        $permissions->canAddEvent = JemFrontendAccess::canAddEventSomewhere($user);
        $permissions->canAddVenue = $user->can('add', 'venue');

        // Check if user can edit the event
        $permissions->canEditEvent = $user->can('edit', 'event', $item->id, $item->created_by);
        $permissions->canPublishEvent = $user->can('publish', 'event', $item->id, $item->created_by);

        // Check if user can edit the venue
        $permissions->canEditVenue = $user->can('edit', 'venue', $item->locid, $item->venueowner);
        $permissions->canPublishVenue = $user->can('publish', 'venue', $item->locid, $item->venueowner);

        // Check if user can edit attendees
        $isAuthor = $userId && ($userId == $item->created_by);
        // Managing reservations is independent of authorship and event editing.
        $permissions->canEditAttendees = JemAttendeeEditorAccess::canManage($user);
        $edit_att->canEditAttendees = JemAttendeeEditorAccess::canManage($user);

        $this->permissions    = $permissions;
        $this->showeventstate = $permissions->canEditEvent || $permissions->canPublishEvent;
        $this->showvenuestate = $permissions->canEditVenue || $permissions->canPublishVenue;

        /** show attendees and registration form if registration globally allowed or optional and on event allowed
         *  but if on event limited to invited users and limitation globally allowed user must be invited
         *  (or event owner to see attendees)
         */
        $g_reg         = $this->jemsettings->showfroregistra;
        $g_inv         = $this->jemsettings->regallowinvitation;
        $e_dates       = $item->dates;
        $e_times       = $item->times;
        $e_reg         = $item->registra;
        $e_unreg       = $item->unregistra;
        $e_unreg_until = $item->unregistra_until;
        $e_invitedonly = $item->reginvitedonly;

        $this->showAttendees   = (($g_reg == 1) || (($g_reg == 2) && ($e_reg & 1 || $e_reg & 2))) && ((!(($e_invitedonly & 1) && ($g_inv > 0))) || (is_object($registration) || $isAuthor) || $edit_att);
        $this->showRegForm     = (($g_reg == 1) || (($g_reg == 2) && ($e_reg & 1 || $e_reg & 2))) && ((!(($e_invitedonly & 1) && ($g_inv > 0))) || (is_object($registration)));
        $this->e_reg = $e_reg;

        $timeNow = time();
        $this->dateRegistationFrom    = JemHelper::getUtcTimestamp($item->registra_from ?? '');
        $this->dateRegistationUntil   = JemHelper::getUtcTimestamp($item->registra_until ?? '');
        // A registration period cannot outlast the event's start, even without an explicit deadline.
        $registrationStartLimit = JemHelper::getEventStartTimestamp($item);
        if ($registrationStartLimit > 0 && (!$this->dateRegistationUntil || $this->dateRegistationUntil > $registrationStartLimit)) {
            $this->dateRegistationUntil = $registrationStartLimit;
        }
        $this->dateUnregistationUntil = JemHelper::getEventUnregistrationDeadline($item);
        $this->registrationStatusMessage = JemRegistrationAccessPolicy::eventStatusMessage($item);
        $this->registrationWindowState   = JemHelper::getEventRegistrationWindowState($item, $timeNow);
        $this->unregistrationWindowState = JemHelper::getEventUnregistrationWindowState($item, $timeNow);
        $anchor = JemSeriesPeriod::anchor(Factory::getContainer()->get('DatabaseDriver'), $item);
        if ($anchor && ($item->pricing_mode ?? 'classic') === 'classic') {
            $seriesOpen = JemSeriesPeriod::acceptsSeries($item, $anchor, $timeNow);
            $this->seriesRegistrationClosed = !$seriesOpen;
            $this->seriesCancellationClosed = (int) $anchor->unregistra !== 1
                && !JemHelper::isEventUnregistrationOpen($anchor, $timeNow);
            $this->seriesOnlyNow = $seriesOpen && $this->registrationWindowState === 'not_started';
            if ($this->seriesOnlyNow || (empty($item->singlebooking) && (int) $anchor->registra === 2)) {
                $this->registrationWindowState = $seriesOpen ? 'open' : 'closed';
                $this->dateRegistationFrom = JemHelper::getUtcTimestamp($anchor->registra_from ?? '');
                $this->dateRegistationUntil = JemHelper::getUtcTimestamp($anchor->registra_until ?? '');
                $start = JemHelper::getEventStartTimestamp($anchor);
                if ($start && (!$this->dateRegistationUntil || $this->dateRegistationUntil > $start)) {
                    $this->dateRegistationUntil = $start;
                }
            }
            if (empty($item->singlebooking) && (int) $anchor->unregistra === 2) {
                $this->dateUnregistationUntil = JemHelper::getEventUnregistrationDeadline($anchor);
            }
            if (empty($item->singlebooking) && $this->seriesCancellationClosed) {
                $this->unregistrationWindowState = 'closed';
            }
        }
        $ageAccessState = (string) ($item->age_access_state ?? JemAgeAccess::UNRESTRICTED);
        $this->ageRegistrationMessage = '';
        if ($userId > 0 && $ageAccessState === JemAgeAccess::UNKNOWN) {
            $this->ageRegistrationMessage = 'COM_JEM_AGE_ACCESS_DATE_OF_BIRTH_REQUIRED';
        } elseif ($userId > 0 && $ageAccessState === JemAgeAccess::RESTRICTED) {
            $this->ageRegistrationMessage = 'COM_JEM_AGE_ACCESS_REGISTRATION_DENIED';
        }
        $missingCapacity = JemRegistrationAccessPolicy::needsRegistrationCapacity($this->jemsettings, $item);
        if ($this->showRegForm && !$this->print && $this->registrationStatusMessage === '') {
            if ($missingCapacity) {
                $this->registrationStatusMessage = 'COM_JEM_EVENT_REGISTRATION_CAPACITY_UNAVAILABLE';
            } elseif ($this->registrationWindowState === 'closed') {
                $this->registrationStatusMessage = 'COM_JEM_EVENT_REGISTRATION_CLOSED';
            }
        }
        $this->allowRegistration = !$missingCapacity && $this->registrationWindowState === 'open'
            && $this->ageRegistrationMessage === '';
        $this->allowAnnulation           = $this->unregistrationWindowState === 'open';
        require_once JPATH_SITE . '/components/com_jem/classes/registrationrebooking.class.php';
        $this->selfCancellationCount = $this->showRegForm && $userId > 0
            ? JemRegistrationRebooking::cancellations(Factory::getContainer()->get('DatabaseDriver'), (int) $item->id, $userId) : 0;
        $this->hasCancellationHistory = is_object($registration) && (int) $registration->status === -1
            && JemRegistrationRebooking::cancellations(Factory::getContainer()->get('DatabaseDriver'), (int) $item->id, $userId, false) > 0;
        $this->rebookingBlocked = $this->selfCancellationCount >= JemRegistrationRebooking::LIMIT
            && (!is_object($registration) || (int) $registration->status === -1);
        if ($this->rebookingBlocked) {
            $this->allowRegistration = false;
        }

        // Timecheck for registration
        $registrationEvent = $item;
        if (($item->timezone_mode ?? '') === 'joomla') {
            $registrationEvent = clone $item;
            JemHelper::setEventUtcDates($registrationEvent);
        }
        $eventStart = JemHelper::getUtcTimestamp($registrationEvent->start_utc ?? '');
        $eventEnd   = JemHelper::getUtcTimestamp($registrationEvent->end_utc ?? '');
        $date       = empty($item->dates) || !$eventStart ? $timeNow : $eventStart;
        $enddate    = !$eventEnd ? $date : $eventEnd;
        $timecheck  = $timeNow - $date; // on open date $timecheck is 0

        // let's build the registration handling
        $formhandler = 0; // too late to unregister
        $hasActiveRegistration = is_object($registration) && in_array((int) $registration->status, array(1, 2), true);
        $this->showRegistrationAction = $this->allowRegistration || $hasActiveRegistration;
        $this->showRegistrationAction = $this->showRegistrationAction
            || $this->ageRegistrationMessage !== '' || $this->rebookingBlocked;

        if (is_object($registration)){
            if($registration->status != 0) { // is the user already registered at the event
                if ($timeNow <= $enddate) { // allows registration changes on unfinished events
                    $formhandler = 4;
                }
            } else {
                if($e_invitedonly) {
                    $formhandler = 3; // invited user (no registration) in event for invited users only
                } else {
                    $formhandler = 4; // invited user (no registration) in event open for all users
                }
            }
        } elseif ($timecheck > 0) { // check if it is too late to register and overwrite $formhandler
            $formhandler = 1;
        } elseif (!$this->allowRegistration) {
            $formhandler = 1; // registration is not currently available
        } elseif (!$userId) { // user doesn't have an ID (mostly guest)
            $formhandler = 2;
        } else {
            $formhandler = 5; // allow registration, can be invited user
        }

        if ($formhandler >= 3) {
            // user must click one of the radio buttons to enable Send button
            $js = "function check(box, send) {
                if(box.checked==true){
                    send.disabled = false;
                } else {
                    send.disabled = true;
                }}";
            $wa->addInlineScript($js);
        }

        $wa->registerScript('jem.registration-cancellation', 'com_jem/registration-cancellation.js', array(), array('defer' => true), array('core'))
            ->useScript('jem.registration-cancellation');
        $wa->registerAndUseStyle('jem.registration-cancellation', 'com_jem/registration-cancellation.css');
        foreach (array('COM_JEM_CANCELLATION_REVIEW_CHANGED', 'COM_JEM_CANCELLATION_FULL', 'COM_JEM_CANCELLATION_REMAINING') as $key) {
            Text::script($key);
        }

        $wa->registerScript('jem.area-quantities', 'com_jem/area-quantities.js', array(), array('defer' => true), array('core'))
            ->useScript('jem.area-quantities');
        foreach (array('COM_JEM_CAPACITY_REGISTRATION_SELECTION_REQUIRED', 'COM_JEM_CAPACITY_REGISTRATION_INVALID_QUANTITY', 'COM_JEM_CAPACITY_REGISTRATION_BELOW_MINIMUM', 'COM_JEM_CAPACITY_REGISTRATION_ABOVE_MAXIMUM', 'COM_JEM_CAPACITY_REGISTRATION_TOTAL') as $key) {
            Text::script($key);
        }

        if ($formhandler === 2 && $this->showRegForm && !$this->print && empty($this->seriesOnlyNow) && $item->params->get('guest_booking', 0)) {
            require_once JPATH_COMPONENT_SITE . '/classes/guestbooking.class.php';
            $service = new JemGuestBooking(Factory::getContainer()->get('DatabaseDriver'));
            try {
                $this->guestBookingOptions = $service->options((int) $item->id, $user);
            } catch (DomainException $unavailable) {
                $this->guestBookingOptions = [];
            }
        }
        $this->formhandler = $formhandler;

        // generate Metatags
        $meta_keywords = array();
        if (!empty($this->item->meta_keywords)) {
            $keywords = explode(",", $this->item->meta_keywords);
            foreach ($keywords as $keyword) {
                if (preg_match("/[\/[\/]/", $keyword)) {
                    $keyword = trim(str_replace("[", "", str_replace("]", "", $keyword)));
                    $buffer = $this->keyword_switcher($keyword, $this->item, $categories, $jemsettings->formattime, $jemsettings->formatdate);
                    if (!empty($buffer) || $buffer === '0') {
                        $meta_keywords[] = $buffer;
                    }
                } else {
                    $meta_keywords[] = $keyword;
                }
            }

            $document->setMetadata('keywords', implode(', ', $meta_keywords));
        }

        if (!empty($this->item->meta_description)) {
            $description = explode("[", $this->item->meta_description);
            $description_content = "";
            foreach ($description as $desc) {
                $endpos = StringHelper::strpos($desc, "]", 0);
                if ($endpos > 0) {
                    $keyword = StringHelper::substr($desc, 0, $endpos);
                    $description_content .= $this->keyword_switcher($keyword, $this->item, $categories, $jemsettings->formattime, $jemsettings->formatdate);
                    $description_content .= StringHelper::substr($desc, $endpos + 1);
                } else {
                    $description_content .= $desc;
                }
            }
        } else {
            $description_content = JemEventStructuredData::normaliseText($this->item->text, 320);
        }

        $document->setDescription(strip_tags($description_content));

        // load dispatcher for JEM plugins (comments)
        $item->pluginevent = new stdClass();
        if ($this->print) {
            $item->pluginevent->onEventEnd = false;
        } else {
            PluginHelper::importPlugin('jem', 'comments');
            $results = $dispatcher->triggerEvent('onEventEnd', array($item->did, $this->escape($item->title)));
            $item->pluginevent->onEventEnd = trim(implode("\n", $results));
        }

        // create flag
        if ($item->country) {
            $item->countryimg = JemHelperCountries::getCountryFlag($item->country);
        }

        /* a bit backwaard compatibility... */
        if (is_object($registration)) {
            $this->isregistered = $registration->status;
        } else {
            $this->isregistered = false;
        }
        $this->registration  = $registration;
        $this->commerceReadOnly = in_array(
            (string) ($item->pricing_mode ?? 'classic'),
            array('single', 'multiple', 'priced'),
            true
        ) && !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_PRICING);
        if ($this->commerceReadOnly) {
            $this->showRegForm = false;
            $this->showRegistrationAction = false;
        }
        $this->capacityRegistration = (new JemRegistrationService())->capacityOptions(
            (int) $item->id,
            is_object($registration) ? (int) $registration->id : 0
        );
        $this->ownPlaceBreakdown = (new JemRegistrationService())->ownPlaceBreakdown(
            is_object($registration) ? $registration : null,
            (int) $this->user->id
        );
        $showVenueConfiguration = (int) $item->params->get('event_show_venue_configuration', -1);
        if ($showVenueConfiguration < 0) {
            $showVenueConfiguration = (int) $settings->get('event_show_venue_configuration', 1);
        }
        $this->showVenueConfiguration = $showVenueConfiguration === 1;
        $this->venueConfiguration = $this->showVenueConfiguration
            ? JemVenueSnapshot::lines($item)
            : array();
        $this->venuePlans = $this->showVenueConfiguration ? $model->getVenuePlans($item) : [];
        $this->dispatcher    = $dispatcher;
        $pageclass_sfx          =  $item->params->get('pageclass_sfx');
        $this->pageclass_sfx = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;
        $this->itemid        = $menuitem ? $menuitem->id : false;

        //Get itemRoot if item is a recurrence event
        $this->item_root = 0;

        // Get event links from the item
        $this->event_links = $this->item->event_links ?? array();

        // Get itemRoot if item is a recurrence event
        $this->item_root = 0;

        // Check if this is a recurring event
        if (!empty($this->item->recurrence_type) && !empty($this->item->recurrence_first_id)) {

            // Only proceed if the current event has no attachments of its own
            if (empty($this->item->attachments)) {

                // Load the parent (root) event record
                $this->item_root = $model->getItem($this->item->recurrence_first_id);

                // Ensure root item exists and has attachments to inherit
                if ($this->item_root && !empty($this->item_root->attachments)) {
                    $this->item->attachments = $this->item_root->attachments;
                }
            }

            // Inherit links if the current instance is empty
            if (empty($this->event_links)) {

                // Load root item if not already loaded by attachments logic
                if (!$this->item_root) {
                    $this->item_root = $model->getItem($this->item->recurrence_first_id);
                }

                if ($this->item_root && !empty($this->item_root->event_links)) {
                    $this->event_links = JemOnlineMeeting::publicLinks($this->item, $this->item_root->event_links);
                }
            }
        }

        $this->_prepareDocument();
        $this->prepareEventStructuredData($item, $document, $app);

        parent::display($tpl);
    }

    /**
     * Add one canonical Event entity to the HTML detail response.
     *
     * The projection is based only on public facts rendered by this event
     * response. It intentionally does not inspect the active JEM profile.
     */
    protected function prepareEventStructuredData($item, $document, $app): void
    {
        $baseUrl = Uri::root();
        $canonicalUrl = JemEventStructuredData::absoluteUrl(
            Route::_(JemHelperRoute::getEventRoute($item->slug), false),
            $baseUrl
        );

        if ($canonicalUrl !== '') {
            $document->addHeadLink($canonicalUrl, 'canonical');
        }

        if ($this->print || $canonicalUrl === '') {
            return;
        }

        $params = $item->params;
        $description = '';
        if ((int) $params->get('event_show_description', 1) === 1) {
            // Match the plugin-prepared description actually rendered by this response.
            $description = (string) ($item->text ?? '');
        }

        $detailImageLayout = (string) ($item->fullimage_layout ?? 'global');
        if ($detailImageLayout === 'global' || $detailImageLayout === '') {
            $detailImageLayout = (string) $this->settings->get('event_detail_image_layout', 'right');
        }
        $imageUrls = array();
        if ($detailImageLayout !== 'hidden' && !empty($this->dimage['original'])) {
            $imageUrls[] = ltrim((string) $this->dimage['original'], '/');
        }

        $showVenue = !empty($item->locid)
            && trim((string) ($item->venue ?? '')) !== ''
            && (int) $params->get('event_show_venue', 1) === 1;
        $showVenueName = !empty($item->locid)
            && trim((string) ($item->venue ?? '')) !== ''
            && (int) $params->get('event_show_venue_name', 0) === 1;
        $showVenueAddress = $showVenue
            && !empty($item->user_has_access_venue)
            && (int) $params->get('event_show_detailsadress', 1) === 1;

        $onlineMeetingUrl = JemHelper::getOnlineMeetingUrl($item);
        $showOnlineMeeting = $onlineMeetingUrl !== ''
            && (int) $params->get('event_show_online_meeting', 1) === 1;

        $this->eventStructuredDataAnalysis = JemEventStructuredData::analyse($item, array(
            'canonical_url' => $canonicalUrl,
            'base_url' => $baseUrl,
            'timezone' => JemHelper::getEventTimeZoneName($item),
            'physical_location_visible' => $showVenue || $showVenueName,
            'physical_address_visible' => $showVenueAddress,
            'virtual_location_visible' => $showOnlineMeeting,
            'virtual_location_url' => $showOnlineMeeting ? $onlineMeetingUrl : '',
            'virtual_location_name' => $showOnlineMeeting ? JemHelper::getOnlineMeetingLabel($item) : '',
            'description' => $description,
            'image_urls' => $imageUrls,
            'general_public' => empty($item->reginvitedonly),
        ));

        $jsonLd = JemEventStructuredData::render($this->eventStructuredDataAnalysis['data']);
        if ($jsonLd !== '') {
            $document->addCustomTag($jsonLd);
        }
    }

    /**
     * structures the keywords
     */
    protected function keyword_switcher($keyword, $row, $categories, $formattime, $formatdate)
    {
        $content = '';

        switch ($keyword)
        {
            case 'categories':
                $catnames = array();
                foreach ($categories as $category) {
                    $name = (string) ($category->catname ?? '');
                    if ($name !== '') {
                        $catnames[] = $name;
                    }
                }
                $content = implode(', ', $catnames);
                break;

            case 'a_name':
                $content = $row->venue;
                break;

            case 'times':
            case 'endtimes':
                if (isset($row->$keyword)) {
                    $content = JemOutput::formattime($row->$keyword);
                }
                break;

            case 'dates':
            case 'enddates':
                if (isset($row->$keyword)) {
                    $content = JemOutput::formatdate($row->$keyword);
                }
                break;

            case 'title':
            default:
                if (isset($row->$keyword)) {
                    $content = $row->$keyword;
                }
                break;
        }

        return $content;
    }

    /**
     * Prepares the document
     */
    protected function _prepareDocument()
    {
        $app     = Factory::getApplication();
        //    $menus   = $app->getMenu();
        //    $pathway = $app->getPathway();

        // add css file
        JemHelper::loadCss('jem');
        JemHelper::loadCustomCss();
        JemHelper::loadCustomTag();

        if ($this->print) {
            JemHelper::loadCss('print');
            $this->document->setMetaData('robots', 'noindex, nofollow');
        }

        /*
            // Because the application sets a default page title,
            // we need to get it from the menu item itself
            $menu = $menus->getActive();

            if ($menu) {
                $this->params->def('page_heading', $this->params->get('page_title', $menu->title));
            } else {
                $this->params->def('page_heading', Text::_('JGLOBAL_JEM_EVENT'));
            }
        */
        $title = $this->params->get('page_title', '');
        /*
            $id = (int) @$menu->query['id'];

            // if the menu item does not concern this event
            if ($menu && ($menu->query['option'] != 'com_jem' || $menu->query['view'] != 'event' || $id != $this->item->id)) {
                // If this is not a single event menu item, set the page title to the event title
                if ($this->item->title) {
                    $title = $this->item->title;
                }
                $path = array(array('title' => $this->item->title, 'link' => ''));
                $category = JCategories::getInstance('JEM2')->get($this->item->catid);
                while ($category && ($menu->query['option'] != 'com_jem' || $menu->query['view'] == 'event'
                        || $id != $category->id) && $category->id > 1) {
                    $path[] = array('title' => $category->catname, 'link' => JemHelperRoute::getCategoryRoute($category->id));
                    $category = $category->getParent();
                }
                $path = array_reverse($path);
                foreach($path as $item) {
                    $pathway->addItem($item['title'], $item['link']);
                }
            }
        */
        // Check for empty title and add site name if param is set
        if (empty($title)) {
            $title = $app->get('sitename');
        } elseif ($app->get('sitename_pagetitles', 0) == 1) {
            $title = Text::sprintf('JPAGETITLE', $app->get('sitename'), $title);
        } elseif ($app->get('sitename_pagetitles', 0) == 2) {
            $title = Text::sprintf('JPAGETITLE', $title, $app->get('sitename'));
        }
        if (empty($title)) {
            $title = $this->item->title;
        }

        $showDateInTitle = $this->item->params->get('show_date_in_title', $this->jemsettings->show_date_in_title ?? 0);
        if ($showDateInTitle) {
            // add date to browser title
            if (!empty($this->item->dates)) {
                $startDate = JemOutput::formatdate($this->item->dates);
                $title .= ', ' . $startDate;
                // add end date to browser title, if available
                if (!empty($this->item->enddates) && $this->item->enddates != $this->item->dates) {
                    $endDate = JemOutput::formatdate($this->item->enddates);
                    $title .= ' - ' . $endDate;
                }
            } else {
                $title .= ', ' . Text::_('COM_JEM_OPEN_DATE');
            }
        }
        $this->document->setTitle($title);

        if ($this->params->get('robots')) {
            $this->document->setMetadata('robots', $this->params->get('robots'));
        }

        if ($app->get('MetaAuthor') == '1') {
            $this->document->setMetaData('author', $this->item->author);
        }

        $mdata = $this->item->metadata->toArray();
        foreach ($mdata as $k => $v) {
            if ($v && is_scalar($v) && !str_starts_with((string) $k, 'jem_ics_')) {
                $this->document->setMetadata($k, $v);
            }
        }

        // If there is a pagebreak heading or title, add it to the page title
        if (!empty($this->item->page_title)) {
            $this->item->title = $this->item->title . ' - ' . $this->item->page_title;
            $this->document->setTitle($this->item->page_title . ' - '
                . Text::sprintf('PLG_CONTENT_PAGEBREAK_PAGE_NUM', $this->state->get('list.offset') + 1));
        }
    }

}
?>
