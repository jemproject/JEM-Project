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
use Joomla\Registry\Registry;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Utilities\ArrayHelper;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseQuery;
use Joomla\CMS\Date\Date;

// ensure JemFactory is loaded (because model is used by modules too)
require_once(JPATH_SITE.'/components/com_jem/factory.php');
require_once(JPATH_SITE.'/components/com_jem/classes/eventslistmenupolicy.class.php');
require_once(JPATH_SITE.'/components/com_jem/classes/eventfilterconfig.class.php');
require_once(JPATH_SITE.'/components/com_jem/classes/customfields.class.php');
require_once(JPATH_SITE.'/components/com_jem/classes/calendarschedule.class.php');

/**
 * Model-Eventslist
 **/
class JemModelEventslist extends ListModel
{
    protected $show_archived_events = 0;

    /** Keep AJAX offsets exact while fetching the additional has-more row. */
    private bool $loadingMore = false;

    /** Category filters and results belong to this model's current request context only. */
    private $categoryQueryContext;
    private $categoryQuery;
    private $allCategoryIds;

    private const CATEGORY_BATCH_SIZE = 500;

    /**
     * Constructor.
     */
    public function __construct($config = array())
    {
        if (empty($config['filter_fields']))
        {
            $config['filter_fields'] = array(
                'id', 'a.id',
                'title', 'a.title',
                'dates', 'a.dates',
                'times', 'a.times',
                'alias', 'a.alias',
                'venue', 'l.venue', 'venue_title',
                'city', 'l.city', 'venue_city',
                'checked_out', 'a.checked_out',
                'checked_out_time', 'a.checked_out_time',
                'c.catname', 'category_title',
                'state', 'a.state',
                'access', 'a.access', 'access_level',
                'created', 'a.created',
                'created_by', 'a.created_by',
                'event_status', 'a.event_status',
                'ticket_availability', 'a.ticket_availability',
                'ordering', 'a.ordering',
                'featured', 'a.featured',
                'language', 'a.language',
                'hits', 'a.hits',
                'publish_up', 'a.publish_up',
                'publish_down', 'a.publish_down',
            );
        }

        parent::__construct($config);
    }

    /** Keep trace calls harmless in isolated model tests without JEM logging. */
    private function traceEventslist(string $stage, array $metrics = array()): void
    {
        if (class_exists('JemLog', false) && method_exists('JemLog', 'traceEventslist')) {
            JemLog::traceEventslist($stage, $metrics);
        }
    }

    /**
     * Convert menu parameter values from fancy fields, arrays, or comma-separated text into integer ids.
     */
    protected function normaliseParamIds($value)
    {
        if (is_array($value)) {
            $ids = $value;
        } else {
            $value = trim((string) $value);
            $ids   = $value === '' ? array() : explode(',', $value);
        }

        $ids = array_map('intval', $ids);

        return array_values(array_filter($ids));
    }

    /**
     * Convert menu parameter values from fancy fields, arrays, or comma-separated text into strings.
     */
    protected function normaliseParamStrings($value)
    {
        if (is_array($value)) {
            $values = $value;
        } else {
            $value  = trim((string) $value);
            $values = $value === '' ? array() : explode(',', $value);
        }

        $values = array_map('trim', $values);

        return array_values(array_filter($values, static function ($entry) {
            return $entry !== '';
        }));
    }

    /**
     * Apply menu-level event filters shared by calendar-style views.
     */
    protected function applyMenuEventFilters($params)
    {
        if ((int) $params->get('onlyfeatured', 0) === 1) {
            $this->setState('filter.featured', 1);
        }

        $catswitch = $params->get('categoryswitch', '');
        $cats      = $this->normaliseParamIds($params->get('categoryswitchcats', array()));

        if ($cats) {
            if ($params->get('includesubcategories', 0)) {
                $listCats = array();

                foreach ($cats as $idcat) {
                    if (!in_array($idcat, $listCats, true)) {
                        $listCats[] = $idcat;
                        $childCat   = $this->getListChildCat($idcat, false);

                        if ($childCat) {
                            $listCats = array_unique(array_merge($listCats, $childCat));
                        }
                    }
                }
            } else {
                $listCats = $cats;
            }

            $this->setState('filter.category_id', $listCats);
            $this->setState('filter.category_id.include', (bool) $catswitch);
        }

        $venues = $this->normaliseParamIds($params->get('timeline_filter_venues', array()));
        if ($venues) {
            $this->setState('filter.venue_id', $venues);
            $this->setState('filter.venue_id.include', true);
        }

        $types = $this->normaliseParamIds($params->get('timeline_filter_types', array()));
        if ($types) {
            $this->setState('filter.type_id', $types);
        }

        $countries = $this->normaliseParamStrings($params->get('timeline_filter_countries', array()));
        if ($countries) {
            $this->setState('filter.country_id', $countries);
            $this->setState('filter.country_id.include', true);
        }

        $this->applyMenuContactFilters($params);
    }

    /**
     * Apply the predefined Joomla Contact filters used by calendar-style views.
     */
    protected function applyMenuContactFilters($params)
    {
        $contactCategoryId = (int) $params->get('calendar_contact_category', 0);
        $contactIds = $this->normaliseParamIds($params->get('calendar_contacts', array()));

        if ($contactCategoryId > 0) {
            $this->setState('filter.contact_category_id', $contactCategoryId);
        }

        if ($contactIds) {
            $this->setState('filter.contact_ids', $contactIds);
        }
    }

    /**
     * Resolve a calendar month in Joomla's timezone.
     *
     * The venue calendar may receive a legacy timestamp representing a civil
     * month rather than an instant. In that case, retain its PHP-local date.
     *
     * @param   mixed  $date            Calendar date or legacy Unix timestamp.
     * @param   bool   $civilTimestamp  Treat a timestamp as a civil date.
     *
     * @return  DateTimeImmutable
     */
    protected function getCalendarMonthDate($date, bool $civilTimestamp = false): DateTimeImmutable
    {
        $timeZone = new DateTimeZone(JemHelper::getJoomlaTimeZoneName());
        $dateType = gettype($date);
        $dateValue = is_scalar($date) ? substr((string) $date, 0, 64) : '';

        if (is_numeric($date)) {
            try {
                $timestamp = (int) $date;
                $selectedDate = $civilTimestamp
                    ? new DateTimeImmutable(date('Y-m-d', $timestamp), $timeZone)
                    : (new DateTimeImmutable('@' . $timestamp))->setTimezone($timeZone);
                $year = (int) $selectedDate->format('Y');

                if ($year >= 1 && $year <= 2100) {
                    return $selectedDate;
                }
            } catch (\Throwable $exception) {
                // Continue with the safe Joomla-date fallback below.
            }
        } elseif (is_string($date) && JemHelper::isValidCalendarDate($date)) {
            $selectedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timeZone);
            $year = $selectedDate instanceof DateTimeImmutable ? (int) $selectedDate->format('Y') : 0;

            if ($year >= 1 && $year <= 2100) {
                return $selectedDate;
            }
        }

        JemLog::warning(
            'JEM-W-0102',
            'Invalid calendar model date; using the current Joomla date.',
            array(
                'date_type' => $dateType,
                'date_value' => $dateValue,
            )
        );

        return new DateTimeImmutable(JemHelper::getJoomlaDate(), $timeZone);
    }

    /**
     * Apply the shared contact and custom-field configuration used by Eventslist.
     *
     * Only visible and editable rows may read visitor input. Fixed rows always
     * use their configured preselection, including when a request attempts to
     * replace it.
     */
    protected function applyConfiguredEventFilters($params, string $stateContext)
    {
        $configuration = JemEventFilterConfig::fromParams($params);
        $enabledCustomFields = $this->getEnabledEventCustomFields();
        $configuration['rows'] = array_values(array_filter(
            $configuration['rows'],
            static function (array $row) use ($enabledCustomFields): bool {
                return !JemEventFilterConfig::isCustomKey($row['key'])
                    || isset($enabledCustomFields[$row['key']]);
            }
        ));
        $configuration = JemEventFilterConfig::normalise($configuration);
        $fingerprint = JemEventFilterConfig::fingerprint($configuration);
        $categoryRow = JemEventFilterConfig::row(
            $configuration,
            JemEventFilterConfig::CONTACT_CATEGORY
        );
        $contactRow = JemEventFilterConfig::row(
            $configuration,
            JemEventFilterConfig::CONTACT
        );
        $categoryId = (int) $this->resolveConfiguredFilterValue(
            $categoryRow,
            'filter_contact_category',
            'com_jem.eventslist.' . $stateContext . '.' . $fingerprint . '.contact_category',
            false
        );
        $contactIds = $this->resolveConfiguredFilterValue(
            $contactRow,
            'filter_contacts',
            'com_jem.eventslist.' . $stateContext . '.' . $fingerprint . '.contacts',
            true
        );
        $customFilters = $this->resolveConfiguredCustomFilters(
            $configuration,
            $enabledCustomFields,
            $stateContext,
            $fingerprint
        );

        $this->setState('filter.event_filter_config', $configuration);
        $this->setState('filter.event_filter_fingerprint', $fingerprint);
        $this->setState('filter.contact_category_id', $categoryId);
        $this->setState('filter.contact_category.include_children', $categoryRow['condition'] === 'descendants');
        $this->setState('filter.contact_ids', $contactIds);
        $this->setState('filter.custom_fields', $customFilters);
        $this->setState('filter.enabled_custom_fields', array_keys($enabledCustomFields));

        $this->traceEventslist('applyConfiguredEventFilters.return', array(
            'configured_filter_count' => count($configuration['rows']),
            'active_custom_filter_count' => count($customFilters),
            'contact_ids_count' => count((array) $contactIds),
            'contact_category_active' => $categoryId > 0,
        ));
    }

    /**
     * Return globally enabled JEM event custom fields keyed by physical column.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function getEnabledEventCustomFields(): array
    {
        $fields = array();

        foreach (JemCustomFields::getOrderedFields('event') as $key) {
            if (!JemEventFilterConfig::isCustomKey($key)) {
                continue;
            }

            $config = JemCustomFields::getFieldConfig('event', $key);

            if (empty($config['enabled'])) {
                continue;
            }

            $fields[$key] = array(
                'type' => (string) ($config['type'] ?? JemCustomFields::TYPE_TEXT),
                'options' => JemCustomFields::parseOptions($config['options'] ?? ''),
            );
        }

        return $fields;
    }

    /**
     * Resolve the effective values of the optional custom-field rows.
     *
     * @param   array<string, mixed>                        $configuration  Normalised filter configuration.
     * @param   array<string, array<string, mixed>>         $definitions    Enabled custom fields.
     * @param   string                                      $stateContext   Menu-specific state context.
     * @param   string                                      $fingerprint    Configuration fingerprint.
     *
     * @return array<string, array{condition: string, value: string}>
     */
    protected function resolveConfiguredCustomFilters(
        array $configuration,
        array $definitions,
        string $stateContext,
        string $fingerprint
    ): array {
        $app = Factory::getApplication();
        $requestExists = $app->input->exists('filter_custom');
        $requestedValues = $requestExists
            ? $app->input->get('filter_custom', array(), 'array')
            : array();
        $filters = array();

        foreach ($configuration['rows'] as $row) {
            $key = $row['key'];

            if (!JemEventFilterConfig::isCustomKey($key) || !isset($definitions[$key])) {
                continue;
            }

            $configured = $row['active']
                ? $this->normaliseConfiguredCustomValue($row['value'], $definitions[$key])
                : '';
            $value = $configured;
            $stateName = 'com_jem.eventslist.' . $stateContext . '.' . $fingerprint . '.' . $key;

            if ($row['visible'] && $row['editable']) {
                if ($requestExists) {
                    $value = $this->normaliseConfiguredCustomValue(
                        $requestedValues[$key] ?? '',
                        $definitions[$key]
                    );
                    $app->setUserState($stateName, $value);
                } else {
                    $value = $this->normaliseConfiguredCustomValue(
                        $app->getUserState($stateName, $configured),
                        $definitions[$key]
                    );
                }
            }

            $filters[$key] = array(
                'condition' => $definitions[$key]['type'] === JemCustomFields::TYPE_LIST
                    ? 'exact'
                    : $row['condition'],
                'value' => $value,
            );
        }

        return $filters;
    }

    /**
     * Validate one value against its configured event custom-field type.
     *
     * @param   mixed                 $value       Submitted or configured value.
     * @param   array<string, mixed>  $definition  Enabled custom-field definition.
     */
    protected function normaliseConfiguredCustomValue($value, array $definition): string
    {
        $value = JemEventFilterConfig::normaliseCustomValue($value);

        if ($definition['type'] !== JemCustomFields::TYPE_LIST) {
            return $value;
        }

        return $value !== '' && array_key_exists($value, $definition['options']) ? $value : '';
    }

    /**
     * Resolve a configured default or an authorised visitor override.
     *
     * @param   array<string, mixed>  $row          Normalised filter row.
     * @param   string                $requestName  Frontend request field.
     * @param   string                $stateName    Isolated user-state key.
     * @param   bool                  $multiple     Whether the filter stores ids.
     *
     * @return int|array<int, int>
     */
    protected function resolveConfiguredFilterValue(
        array $row,
        string $requestName,
        string $stateName,
        bool $multiple
    ) {
        $empty = $multiple ? array() : 0;
        $configured = $row['active'] ? $row['value'] : $empty;

        if (!$row['visible'] || !$row['editable']) {
            return $configured;
        }

        $app = Factory::getApplication();

        if ($app->input->exists($requestName)) {
            $requested = $multiple
                ? $this->normaliseParamIds($app->input->get($requestName, array(), 'array'))
                : max(0, JemFilterInput::read($app->input, $requestName, 0, 'int'));
            $app->setUserState($stateName, $requested);

            return $requested;
        }

        $stored = $app->getUserState($stateName, $configured);

        return $multiple
            ? $this->normaliseParamIds($stored)
            : max(0, (int) $stored);
    }

    /**
     * Resolve the same archive context for the query, list controls and incremental pages.
     */
    public function getEffectiveRequestTask(): string
    {
        $app = Factory::getApplication();
        $input = $app->input;
        $task = $input->getCmd('task', '');

        // Calendar models share this query but use the option to include archived events.
        if (static::class === self::class && $input->getCmd('view', 'eventslist') === 'eventslist') {
            $menu = $app->getMenu()->getActive();
            if (($menu->query['option'] ?? '') === 'com_jem'
                && ($menu->query['view'] ?? '') === 'eventslist'
                && $menu->getParams()->get('show_archived_events', 0)) {
                return 'archive';
            }
        }

        if ($task === 'loadmore') {
            return $input->getCmd('loadmore_context', '') === 'archive' ? 'archive' : '';
        }

        return $task;
    }

    /**
     * Get events for AJAX load more functionality
     */
    public function getEventsAjax(int $offset = 0, int $limit = 10)
    {
        $offset = max(0, min(JemLoadMoreRequestPolicy::MAX_OFFSET, $offset));
        $limit = max(1, min(JemLoadMoreRequestPolicy::MAX_LIMIT, $limit));

        // Keep current filters and sorting.
        $currentStart = $this->getState('list.start', 0);
        $currentLimit = $this->getState('list.limit', 10);
        $previousLoadingMore = $this->loadingMore;
        $this->loadingMore = true;

        // Fetch one additional row instead of executing a separate COUNT query.
        $this->setState('list.start', $offset);
        $this->setState('list.limit', $limit + 1);

        try {
            $items = (array) $this->getItems();
        } finally {
            $this->loadingMore = $previousLoadingMore;
            $this->setState('list.start', $currentStart);
            $this->setState('list.limit', $currentLimit);
        }

        $hasMore = count($items) > $limit;

        if ($hasMore) {
            array_pop($items);
        }

        $nextOffset = $offset + $limit;

        if ($nextOffset > JemLoadMoreRequestPolicy::MAX_OFFSET) {
            $hasMore = false;
        }

        $this->traceEventslist('getEventsAjax.return', array(
            'page_count' => count($items),
            'has_more' => $hasMore,
        ));

        return [
            'items' => $items,
            'hasMore' => $hasMore,
            'nextOffset' => $hasMore ? $nextOffset : null,
        ];
    }

    /**
     * Preserve the exact incremental offset instead of clamping it to a numbered page.
     *
     * @return int Row offset; normal page navigation retains Joomla's behaviour.
     */
    public function getStart()
    {
        return ($this->loadingMore || $this->getState('list.pdf_batch', false)) ? (int) $this->getState('list.start', 0) : parent::getStart();
    }

    /**
     * Method to auto-populate the model state.
     */
    protected function populateState($ordering = null, $direction = null)
    {
        $app         = Factory::getApplication();
        $jemsettings = JemHelper::config();
        $task        = $this->getEffectiveRequestTask();
        $format      = $app->input->getCmd('format', false);
        $requestId   = JemEventslistMenuPolicy::requestIdStateKey($app->input->get('id', 0, 'raw'));
        $activeMenu = $app->getMenu()->getActive();
        $params = $activeMenu ? $activeMenu->getParams() : $app->getParams();
        $db = Factory::getContainer()->get('DatabaseDriver');
        $currentItemid = $activeMenu ? $activeMenu->id : $app->input->getInt('Itemid', 0);
        $itemid        = $requestId . ':' . $currentItemid;

        $this->show_archived_events = (bool) $params->get('show_archived_events', 0);
        $this->setState('filter.show_archived_events', $this->show_archived_events);
        $this->setState('filter.event_tree', JemEventslistMenuPolicy::resolveEventTree($app, $params, $itemid));
        $this->setState('filter.event_series', JemEventslistMenuPolicy::resolveEventSeries($app, $params, $itemid));
        $this->applyConfiguredEventFilters($params, $itemid);

        # limit/start
        if (empty($format) || ($format == 'html')) {
            [$limit, $limitstart] = \JemListLimit::resolve($app, 'com_jem.eventslist.' . $itemid, $jemsettings->display_num);
            $this->setState('list.limit', $limit);
            $this->setState('list.start', $limitstart);
        }

        # Search - variables
        $search     = JemFilterInput::state($app, 'com_jem.eventslist.' . $itemid . '.filter_search', 'filter_search', '', 'string');
        $this->setState('filter.filter_search', $search);

        $filtertype = JemFilterInput::state($app, 'com_jem.eventslist.' . $itemid . '.filter_type', 'filter_type', 0, 'int');
        $this->setState('filter.filter_type', $filtertype);

        $filtermonth = JemFilterInput::state($app, 'com_jem.eventslist.' . $itemid . '.filter_month', 'filter_month', 0, 'string');
        $this->setState('filter.filter_month', $filtermonth);

        # Search - Filter by setting menu
        $today = new Date('now', $app->get('offset'));

        $dateWindow = JemEventslistMenuPolicy::dateWindow(
            $params->get('tablefiltereventfrom', ''),
            $params->get('tablefiltereventuntil', ''),
            $today
        );
        $filterDaysBefore = $dateWindow['from_days'];
        $filterDaysAfter  = $dateWindow['until_days'];

        // Persist these values in the User State for pagination
        $app->setUserState('com_jem.eventslist.' . $itemid . '.tablefiltereventfrom', $filterDaysBefore);
        $app->setUserState('com_jem.eventslist.' . $itemid . '.tablefiltereventuntil', $filterDaysAfter);
        $this->setState('filter.tablefiltereventfrom', $filterDaysBefore);
        $this->setState('filter.tablefiltereventuntil', $filterDaysAfter);

        // Define From logic
        $where_from = '';
        if ($dateWindow['from_date'] !== null) {
            $where_from = '(COALESCE(a.enddates, a.dates) >= ' . $db->quote($dateWindow['from_date']) . ')';
        }
        $this->setState('filter.calendar_from', $where_from);

        $whereTo = '';
        if ($dateWindow['until_date'] !== null) {
            $whereTo = '(a.dates <= ' . $db->quote($dateWindow['until_date']) . ')';
        }
        $this->setState('filter.calendar_to', $whereTo ?: null);

        # publish state
        $this->_populatePublishState($task);

        $params = $app->getParams();
        $this->setState('params', $params);

        ###############
        ## opendates ##
        ###############

        $this->setState('filter.opendates', $params->get('showopendates', 0));

        ###########
        ## ORDER ##
        ###########

        $isArchive = $task == 'archive';
        $tableInitialorderby = JemEventslistMenuPolicy::orderField($params->get('tableorderby', '0'));
        $filter_order_DirDefault = JemEventslistMenuPolicy::orderDirection(
            $params->get('tabledirectionorder', 'ASC')
        );

        if ($isArchive && $tableInitialorderby === 'a.dates') {
            $filter_order_DirDefault = 'DESC';
        }

        $orderContext = JemEventslistMenuPolicy::orderContext(
            $itemid,
            $tableInitialorderby,
            $filter_order_DirDefault,
            $isArchive
        );
        $filter_order = JemFilterInput::state($app,
            $orderContext . '.filter_order',
            'filter_order',
            $tableInitialorderby,
            'cmd'
        );

        // Finalize order direction from request/session, falling back to determined default
        $filter_order_Dir = JemFilterInput::state($app,
            $orderContext . '.filter_order_Dir',
            'filter_order_Dir',
            $filter_order_DirDefault,
            'word'
        );

        $filter_order = JemListOrder::field($filter_order, JemListOrder::eventFields(), 'a.dates');

        $filter_order_Dir = JemEventslistMenuPolicy::orderDirection(
            $filter_order_Dir,
            $filter_order_DirDefault
        );

        if ($isArchive && $filter_order === 'a.dates') {
            $filter_order_Dir = 'DESC';
        }

        $app->setUserState($orderContext . '.filter_order', $filter_order);
        $app->setUserState($orderContext . '.filter_order_Dir', $filter_order_Dir);

        $orderby = JemEventslistMenuPolicy::buildOrderBy(
            $filter_order,
            $filter_order_Dir,
            $isArchive
        );

        $this->setState('filter.orderby', $orderby);
        $this->setState('list.ordering', $filter_order);
        $this->setState('list.direction', $filter_order_Dir);

        ################################
        ## EXCLUDE/INCLUDE CATEGORIES ##
        ################################

        $catswitch = $params->get('categoryswitch', '');
        $cats      = $this->normaliseParamIds($params->get('categoryswitchcats', array()));
        $list_cats = [];

        if ($cats) {
            if ($params->get('includesubcategories', 0)) {
                // Get subcategories
                foreach ($cats as $idcat) {
                    if (!in_array($idcat, $list_cats, true)) {
                        $list_cats[] = $idcat;
                        $child_cat   = $this->getListChildCat($idcat, false);

                        if ($child_cat) {
                            $list_cats = array_unique(array_merge($list_cats, $child_cat));
                        }
                    }
                }
            } else {
                $list_cats = $cats;
            }

            if ($catswitch) {
                # set included categories
                $this->setState('filter.category_id', $list_cats);
                $this->setState('filter.category_id.include', true);
            } else {
                # set excluded categories
                $this->setState('filter.category_id', $list_cats);
                $this->setState('filter.category_id.include', false);
            }
        }
        $this->setState('filter.groupby', array('a.id'));

        $this->traceEventslist('populateState.return', array(
            'category_filter_count' => count($list_cats),
            'search_active' => $search !== '',
            'featured_only' => (int) $params->get('onlyfeatured', 0) === 1,
            'date_from_active' => $where_from !== '',
            'date_to_active' => $whereTo !== '',
            'page_limit' => isset($limit) ? (int) $limit : 0,
            'page_offset' => isset($limitstart) ? (int) $limitstart : 0,
        ));
    }



    /**
     * Resolve the view levels used by this model.
     *
     * Internal consumers such as public data feeds may explicitly constrain the
     * model to guest levels without replacing Joomla's current session user.
     */
    protected function getViewAccessLevels(): array
    {
        // This helper is also called while populateState() expands menu category filters.
        // Read only state explicitly set by internal consumers to avoid re-entering populateState().
        $forcedLevels = $this->state !== null
            ? $this->state->get('filter.access_levels', null)
            : null;

        if ($forcedLevels !== null) {
            $forcedLevels = is_array($forcedLevels) ? $forcedLevels : array($forcedLevels);
            $forcedLevels = array_values(array_unique(array_filter(
                array_map('intval', $forcedLevels),
                static function ($level) {
                    return $level > 0;
                }
            )));

            $levels = $forcedLevels ?: array(0);
            $this->traceEventslist('getViewAccessLevels.return', array(
                'level_count' => count($levels),
                'access_level_ids' => $levels,
            ));

            return $levels;
        }

        $levels = array_values(array_map('intval', JemFactory::getUser()->getAuthorisedViewLevels()));
        $this->traceEventslist('getViewAccessLevels.return', array(
            'level_count' => count($levels),
            'access_level_ids' => $levels,
        ));

        return $levels;
    }

    /**
     * Method to get a all list of children categories (subtree) by $id category.
     */
    public function getListChildCat(int $id, bool $reset)
    {
        $levels   = $this->getViewAccessLevels();
        $settings = JemHelper::globalattribs();
        $db = Factory::getContainer()->get('DatabaseDriver');

        static $catchildlist = [];

        if ($reset) {
            $catchildlist = [];
        }

        // Query
        $query = $db->getQuery(true)
            ->select('DISTINCT c.id')
            ->from('#__jem_categories as c')
            ->where('c.published = 1')
            ->where('c.access IN (' . implode(',', $levels) . ')')
            ->where('c.parent_id = ' . $id);

        $db->setQuery($query);
        $cats = $db->loadColumn();

        if ($cats) {
            foreach ($cats as $catid) {
                $catchildlist[] = (int) $catid;
                $this->getListChildCat((int) $catid, false);
            }
        }

        return array_unique($catchildlist);
    }

    /**
     * set limit
     */
    public function setLimit(int $value)
    {
        $this->setState('list.limit', $value);
    }

    /**
     * set limitstart
     */
    public function setLimitStart(int $value)
    {
        $this->setState('list.start', $value);
    }

    /**
     * set limits for infinite scroll
     */
    public function getMoreEvents(int $limitstart)
    {
        $this->setLimitStart($limitstart);

        // make sure a limit is set
        if (!$this->getState('list.limit')) {
            $this->setLimit(10);
        }

        return $this->getItems();
    }

    /**
     * Method to get a store id based on model configuration state.
     */
    protected function getStoreId($id = '')
    {
        // Compile the store id.
        $id .= ':' . serialize($this->getState('filter.published'));
        $id .= ':' . $this->getState('filter.opendates');
        $id .= ':' . $this->getState('filter.featured');
        $id .= ':' . serialize($this->getState('filter.event_id'));
        $id .= ':' . $this->getState('filter.event_id.include');
        $id .= ':' . serialize($this->getState('filter.type_id'));
        $id .= ':' . serialize($this->getState('filter.category_id'));
        $id .= ':' . $this->getState('filter.category_id.include');
        $id .= ':' . serialize($this->getState('filter.venue_id'));
        $id .= ':' . $this->getState('filter.venue_id.include');
        $id .= ':' . serialize($this->getState('filter.country_id'));
        $id .= ':' . $this->getState('filter.country_id.include');
        $id .= ':' . (int) $this->getState('filter.contact_category_id');
        $id .= ':' . serialize($this->getState('filter.contact_ids'));
        $id .= ':' . (int) $this->getState('filter.contact_category.include_children', true);
        $id .= ':' . $this->getState('filter.event_filter_fingerprint');
        $id .= ':' . serialize($this->getState('filter.custom_fields'));
        $id .= ':' . serialize($this->getState('filter.enabled_custom_fields'));
        $id .= ':' . (int) $this->getState('filter.show_contact_names', false);
        $id .= ':' . $this->getState('filter.venue_state');
        $id .= ':' . $this->getState('filter.venue_state.mode');
        $id .= ':' . $this->getState('filter.filter_search');
        $id .= ':' . $this->getState('filter.filter_type');
        $id .= ':' . $this->getState('list.start');
        $id .= ':' . $this->getState('list.limit');
        $id .= ':' . serialize($this->getState('filter.groupby'));
        $id .= ':' . serialize($this->getState('filter.orderby'));
        $id .= ':' . $this->getState('filter.category_top');
        $id .= ':' . $this->getState('filter.calendar_multiday');
        $id .= ':' . $this->getState('filter.calendar_startdayonly');
        $id .= ':' . $this->getState('filter.show_archived_events');
        $id .= ':' . $this->getState('filter.req_venid');
        $id .= ':' . $this->getState('filter.req_catid');
        $id .= ':' . $this->getState('filter.unpublished');
        $id .= ':' . serialize($this->getState('filter.unpublished.events.on_groups'));
        $id .= ':' . serialize($this->getState('filter.unpublished.events.on_categories'));
        $id .= ':' . serialize($this->getState('filter.unpublished.events.own_categories'));
        $id .= ':' . $this->getState('filter.unpublished.venues');
        $id .= ':' . $this->getState('filter.unpublished.on_user');
        $id .= ':' . $this->getState('filter.event_tree', 'calendar');
        $id .= ':' . $this->getState('filter.event_series', 'all');
        $id .= ':' . (int) $this->loadingMore;
        $id .= ':' . serialize($this->getState('filter.access_levels'));
        $id .= ':' . (int) $this->getState('filter.strict_access', false);
        $id .= ':' . serialize($this->getState('list.select'));
        $id .= ':' . (int) $this->getState('list.compact_select', false);
        $id .= ':' . (int) $this->getState('list.content_limit', 0);
        $id .= ':' . (int) $this->getState('list.skip_attendee_numbers', false);

        return parent::getStoreId($id);
    }

    /**
     * Find navigation bounds using this calendar's ACL, publication and menu filters.
     *
     * Only the displayed date window and ordering are removed on an isolated model.
     * The aggregate does not load event descriptions or expand recurring/multi-day items.
     *
     * @return array{start: string, end: string} Inclusive first/last navigable months.
     */
    public function getCalendarNavigationRange(): array
    {
        require_once __DIR__ . '/../helpers/calendarnavigation.php';
        $this->getState();
        $scope = clone $this;
        $scope->state = clone $this->state;
        $scope->setState('filter.calendar_bounds', true);
        $scope->setState('filter.calendar_from', '1 = 1');
        $scope->setState('filter.calendar_to', null);
        $scope->setState('filter.orderby', null);
        $scope->setState('list.compact_select', true);
        $query = $scope->getListQuery();
        // The annual template omits locked event announcements altogether.
        if (strtolower($this->getName()) === 'annualcalendar') {
            $levels = array_map('intval', JemFactory::getUser()->getAuthorisedViewLevels());
            $query->where($levels ? 'a.access IN (' . implode(',', $levels) . ')' : '1 = 0');
        }
        // getItems also removes rows with no visible categories after loading.
        // Mirror that step even when the category query returns an empty set.
        $categories = array_map('intval', $scope->getCategories('all'));
        $query->where($categories ? 'c.id IN (' . implode(',', $categories) . ')' : '1 = 0');
        $eventEnd = $scope->getState('filter.calendar_startdayonly', false)
            ? 'a.dates' : 'IF(a.enddates >= a.dates, a.enddates, a.dates)';
        $query->clear('select')->clear('group')->clear('order')
            ->select('MIN(a.dates) AS first_date, MAX(' . $eventEnd . ') AS last_date')
            ->where('a.dates IS NOT NULL AND a.dates > ' . $this->_db->quote('0000-00-00'));
        $bounds = $this->_db->setQuery($query)->loadObject();
        $settings = JemHelper::config();
        return JemCalendarNavigation::bounds(
            $bounds->first_date ?? null,
            $bounds->last_date ?? null,
            JemHelper::getJoomlaDate(),
            (int) ($settings->calendar_empty_months ?? 3),
            (int) ($settings->calendar_past_months ?? 0),
            (int) ($settings->calendar_future_months ?? 0)
        );
    }

    /**
     * Prepare bounded navigation and validate the requested period before loading items.
     *
     * @param string $start First displayed civil date.
     * @param string $end Last displayed civil date.
     * @return void Throws HTTP 404 for an explicit date outside the calendar's interval.
     */
    protected function prepareCalendarNavigation(string $start, string $end): void
    {
        require_once __DIR__ . '/../helpers/calendarnavigation.php';
        JemCalendarNavigation::checkRequest($this->getCalendarNavigationRange(), $start, $end, strtolower($this->getName()));
    }

    /**
     * @return JDatabaseQuery
     */
    protected function getListQuery()
    {
        $app         = Factory::getApplication();
        $task        = $this->getEffectiveRequestTask();
        $params      = $app->getParams();
        $settings    = JemHelper::globalattribs();
        $jemsettings = JemHelper::config();
        $levels      = $this->getViewAccessLevels();
        $levelsList  = implode(',', array_map('intval', $levels));
        $visibleUserVenueIds = JemHelper::getVisibleVenueHierarchyIds($levels);
        $visibleUserVenueList = $visibleUserVenueIds ? implode(',', $visibleUserVenueIds) : '0';
        $compactSelect = (bool) $this->getState('list.compact_select', false);

        # Query
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);

        # Event
        $query->select(
            $this->getState('list.select',
                'a.access,a.alias,a.attribs,a.checked_out,a.checked_out_time,a.contactid,a.created,a.created_by,a.created_by_alias,a.custom1,a.custom2,a.custom3,a.custom4,a.custom5,a.custom6,a.custom7,a.custom8,a.custom9,a.custom10,a.dates,a.datimage,a.fullimage,a.fullimage_layout,a.image_path,a.image_metadata,a.enddates,a.endtimes,a.featured,' .
                'a.fulltext,a.hits,a.id,a.introtext,a.article_id,a.online_meeting_url,a.online_meeting_label,a.language,a.locid,a.maxplaces,a.reservedplaces,a.minbookeduser,a.maxbookeduser,a.metadata,a.meta_keywords,a.meta_description,a.modified,a.modified_by,a.published,a.registra,a.registra_from,a.registra_until,a.times,a.title,a.event_status,a.ticket_availability,a.timezone_mode,a.timezone,a.start_utc,a.end_utc,a.unregistra,a.unregistra_until,a.waitinglist,a.requestanswer,a.seriesbooking,a.singlebooking, DAYOFMONTH(a.dates) AS created_day, YEAR(a.dates) AS created_year, MONTH(a.dates) AS created_month,' .
                'a.recurrence_byday,a.recurrence_counter,a.recurrence_first_id,a.recurrence_limit,a.recurrence_limit_date,a.recurrence_number, a.recurrence_type,a.series_id,a.series_order,a.parent_event_id,a.event_tree_order,a.show_in_calendar,a.version,a.type_id'
            )
        );
        $query->from('#__jem_events as a');
        $query->join('LEFT', '#__jem_events AS parent ON parent.id = a.recurrence_first_id');
        $effectiveTypeId = 'COALESCE(NULLIF(a.type_id, 0), parent.type_id)';

        # Author
        $name = $settings->get('global_regname', '1') ? 'u.name' : 'u.username';
        $query->select($name.' AS author');
        $query->join('LEFT', '#__users AS u on u.id = a.created_by');

        # Venue
        if ($compactSelect) {
            $query->select(array('l.alias AS l_alias', 'l.city', 'l.country', 'l.state', 'l.venue'));
        } else {
            $query->select(array('l.alias AS l_alias', 'l.color AS venuecolor', 'l.checked_out AS l_checked_out', 'l.checked_out_time AS l_checked_out_time', 'l.city', 'l.country', 'l.created AS l_created', 'l.created_by AS l_createdby'));
            $query->select(array('l.custom1 AS l_custom1', 'l.custom2 AS l_custom2', 'l.custom3 AS l_custom3', 'l.custom4 AS l_custom4', 'l.custom5 AS l_custom5', 'l.custom6 AS l_custom6', 'l.custom7 AS l_custom7', 'l.custom8 AS l_custom8', 'l.custom9 AS l_custom9', 'l.custom10 AS l_custom10'));
            $query->select(array('l.id AS l_id', 'l.latitude', 'l.locdescription', 'l.locimage', 'l.image_path AS venue_image_path', 'l.image_metadata AS venue_image_metadata', 'l.locimage_alt', 'l.longitude', 'l.map', 'l.meta_description AS l_meta_description', 'l.meta_keywords AS l_meta_keywords', 'l.modified AS l_modified', 'l.modified_by AS l_modified_by', 'l.postalCode'));
            $query->select(array('l.publish_up AS l_publish_up', 'l.publish_down AS l_publish_down', 'l.published AS l_published', 'l.state', 'l.street', 'l.url', 'l.color AS l_color', 'l.venue', 'l.timezone AS venue_timezone', 'l.version AS l_version'));
        }
        $query->join('LEFT', '#__jem_venues AS l ON l.id = a.locid');

        # Effective event and venue age classification.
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
        $query->where(JemAgeAccess::sqlVisibilityCondition($db, 'a', 'eal', 'val', JemFactory::getUser()));
        
        

        # Country
        $query->select(array('ct.name AS countryname'));
        $query->join('LEFT', '#__jem_countries AS ct ON ct.iso2 = l.country');

        # Joomla Contacts displayed in event items
        if ($this->getState('filter.show_contact_names', false) && JemHelper::isContactComponentEnabled()) {
            $contactCategoryMode = min(2, max(0, (int) $this->getState('filter.contact_category_mode', 1)));
            $contactLabel = $db->quoteName('jem_item_contact.name');
            $contactOrder = $db->quoteName('jem_item_contact.name');

            if ($contactCategoryMode === 1) {
                $contactLabel = 'CONCAT('
                    . $db->quoteName('jem_item_contact_category.title') . ', ' . $db->quote(': ') . ', '
                    . $db->quoteName('jem_item_contact.name') . ')';
                $contactOrder = $db->quoteName('jem_item_contact_category.title') . ', ' . $contactOrder;
            } elseif ($contactCategoryMode === 2) {
                $contactCategoryPathQuery = $db->getQuery(true)
                    ->select(
                        'GROUP_CONCAT(' . $db->quoteName('jem_item_contact_category_path.title')
                        . ' ORDER BY ' . $db->quoteName('jem_item_contact_category_path.lft')
                        . ' SEPARATOR ' . $db->quote(' / ') . ')'
                    )
                    ->from($db->quoteName('#__categories', 'jem_item_contact_category_path'))
                    ->where($db->quoteName('jem_item_contact_category_path.extension') . ' = ' . $db->quote('com_contact'))
                    ->where($db->quoteName('jem_item_contact_category_path.level') . ' > 0')
                    ->where(
                        $db->quoteName('jem_item_contact_category_path.lft')
                        . ' <= ' . $db->quoteName('jem_item_contact_category.lft')
                    )
                    ->where(
                        $db->quoteName('jem_item_contact_category_path.rgt')
                        . ' >= ' . $db->quoteName('jem_item_contact_category.rgt')
                    )
                    ->where($db->quoteName('jem_item_contact_category_path.published') . ' = 1')
                    ->where($db->quoteName('jem_item_contact_category_path.access') . ' IN (' . $levelsList . ')');
                $contactLabel = 'CONCAT(('
                    . $contactCategoryPathQuery . '), ' . $db->quote(': ') . ', '
                    . $db->quoteName('jem_item_contact.name') . ')';
                $contactOrder = $db->quoteName('jem_item_contact_category.title') . ', ' . $contactOrder;
            }

            $contactNamesQuery = $db->getQuery(true)
                ->select(
                    'GROUP_CONCAT(DISTINCT ' . $contactLabel
                    . ' ORDER BY ' . $contactOrder
                    . ' SEPARATOR ' . $db->quote(', ') . ')'
                )
                ->from($db->quoteName('#__contact_details', 'jem_item_contact'))
                ->join(
                    'INNER',
                    $db->quoteName('#__categories', 'jem_item_contact_category')
                    . ' ON ' . $db->quoteName('jem_item_contact_category.id')
                    . ' = ' . $db->quoteName('jem_item_contact.catid')
                    . ' AND ' . $db->quoteName('jem_item_contact_category.extension')
                    . ' = ' . $db->quote('com_contact')
                )
                ->where(
                    'FIND_IN_SET(' . $db->quoteName('jem_item_contact.id')
                    . ', REPLACE(' . $db->quoteName('a.contactid') . ', '
                    . $db->quote(' ') . ', ' . $db->quote('') . ')) > 0'
                )
                ->where($db->quoteName('jem_item_contact.published') . ' = 1')
                ->where($db->quoteName('jem_item_contact.access') . ' IN (' . $levelsList . ')')
                ->where($db->quoteName('jem_item_contact_category.published') . ' = 1')
                ->where($db->quoteName('jem_item_contact_category.access') . ' IN (' . $levelsList . ')');
            $query->select('(' . $contactNamesQuery . ') AS ' . $db->quoteName('contact_labels'));
        } else {
            $query->select($db->quote('') . ' AS ' . $db->quoteName('contact_labels'));
        }

        # Type
        if (!$compactSelect) {
            $query->select(array(
                'jt.name AS type_name',
                'jt.icon AS type_icon',
                'jt.color AS type_color',
                'jt.alias AS type_alias',
                'jt.description AS type_description',
                'jt.base_language AS type_base_language',
                'jt.translation_languages AS type_translation_languages',
                'jt.translations AS type_translations',
            ));
        }
        $query->join('LEFT', '#__jem_types AS jt ON jt.id = ' . $effectiveTypeId . ' AND jt.entity = 1 AND jt.published = 1');

        # the rest
        $case_when_e = ' CASE WHEN ';
        $case_when_e .= $query->charLength('a.alias', '!=', '0');
        $case_when_e .= ' THEN ';
        $id_e = $query->castAs('CHAR', 'a.id');
        $case_when_e .= $query->concatenate(array($id_e, 'a.alias'), ':');
        $case_when_e .= ' ELSE ';
        $case_when_e .= $id_e . ' END as slug';

        $case_when_l = ' CASE WHEN ';
        $case_when_l .= $query->charLength('l.alias', '!=', '0');
        $case_when_l .= ' THEN ';
        $id_l = $query->castAs('CHAR', 'a.locid');
        $case_when_l .= $query->concatenate(array($id_l, 'l.alias'), ':');
        $case_when_l .= ' ELSE ';
        $case_when_l .= $id_l . ' END as venueslug';

        $case_when_a = ' CASE WHEN ';
        $case_when_a .= " a.access IN (" . $levelsList . ")";
        $case_when_a .= ' THEN 1 ';
        $case_when_a .= ' ELSE 0 ';
        $case_when_a .= ' END as user_has_access_event';

        $case_when_v = ' CASE WHEN ';
        $case_when_v .= " (l.id IS NULL OR a.locid IN (" . $visibleUserVenueList . "))";
        $case_when_v .= ' THEN 1 ';
        $case_when_v .= ' ELSE 0 ';
        $case_when_v .= ' END as user_has_access_venue';

        $case_when_c  = ' CASE WHEN ';
        $case_when_c .= " c.access IN (" . $levelsList . ")";
        $case_when_c .= ' THEN 1 ';
        $case_when_c .= ' ELSE 0 ';
        $case_when_c .= ' END as user_has_access_category';

        $case_when_t  = ' CASE WHEN ';
        $case_when_t .= " (" . $effectiveTypeId . " IS NULL OR " . $effectiveTypeId . " = 0 OR (jt.id IS NOT NULL AND jt.access IN (" . $levelsList . ")))";
        $case_when_t .= ' THEN 1 ';
        $case_when_t .= ' ELSE 0 ';
        $case_when_t .= ' END as user_has_access_type';

        $query->select(array($case_when_e, $case_when_l, $case_when_a, $case_when_v, $case_when_c, $case_when_t));

        # join over the category-tables
        $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.itemid = a.id');
        $query->join('LEFT', '#__jem_categories AS c ON c.id = rel.catid');

        #############
        ## FILTERS ##
        #############

        // Root events are always calendar entries. Programme items are shown
        // independently only when requested or enabled on the child event.
        $eventTree = (string) $this->getState('filter.event_tree', 'calendar');
        $this->applyEventTreeFilter($query, $eventTree);
        JemEventRelationshipFilter::applySeries($query, $this->getState('filter.event_series', 'all'));

        $query->where(JemHelper::getEventParentVisibilityWhere('a', $levels));

        ###################
        ## FILTER - TASK ##
        ###################

        #####################
        ## FILTER - EVENTS ##
        #####################

        # Filter by a single or group of events.
        $eventId = $this->getState('filter.event_id');

        if (is_numeric($eventId)) {
            $type = $this->getState('filter.event_id.include', true) ? '= ' : '<> ';
            $query->where('a.id ' . $type . (int) $eventId);
        } elseif (is_array($eventId) && !empty($eventId)) {
            ArrayHelper::toInteger($eventId);
            $eventId = implode(',', $eventId);
            $type    = $this->getState('filter.event_id.include', true) ? 'IN' : 'NOT IN';
            $query->where('a.id ' . $type . ' (' . $eventId . ')');
        }

        ###################
        ## FILTER-ACCESS ##
        ###################

        # Filter by access level - public or with access_level_locked_events active.
        $strictAccess = (bool) $this->getState('filter.strict_access', false);

        if (!$strictAccess && $jemsettings->access_level_locked_events != "[\"1\"]") {
            $accessLevels = json_decode($jemsettings->access_level_locked_events, true);
            $newlevels    = array_values(array_unique(array_merge($levels, $accessLevels ?? [])));
            $query->where('a.access IN (' . implode(',', $newlevels) . ')');
        } else {
            $query->where('a.access IN (' . $levelsList . ')');
        }

        # Filter by venue access level - public or with access_level_locked_venues active.
        if (!$strictAccess && $jemsettings->access_level_locked_venues != "[\"1\"]") {
            $accessLevels = json_decode($jemsettings->access_level_locked_venues, true);
            $newlevels    = array_values(array_unique(array_merge($levels, $accessLevels ?? [])));
            $visibleVenueIds = JemHelper::getVisibleVenueHierarchyIds($newlevels);
            $query->where('(l.id IS NULL OR a.locid IN (' . ($visibleVenueIds ? implode(',', $visibleVenueIds) : '0') . '))');
        } else {
            $query->where('(l.id IS NULL OR a.locid IN (' . $visibleUserVenueList . '))');
        }

        # Types have their own ACL; events assigned to an inaccessible or unpublished type are hidden.
        $query->where('(' . $effectiveTypeId . ' IS NULL OR ' . $effectiveTypeId . ' = 0 OR (jt.id IS NOT NULL AND jt.access IN (' . $levelsList . ')))');

        ####################
        ## FILTER-TYPE_ID ##
        ####################

        $filterTypeId = $this->getState('filter.type_id');
        if (is_array($filterTypeId)) {
            ArrayHelper::toInteger($filterTypeId);
            $filterTypeId = array_filter($filterTypeId);
            if ($filterTypeId) {
                $query->where($effectiveTypeId . ' IN (' . implode(',', $filterTypeId) . ')');
            }
        } elseif (!empty($filterTypeId)) {
            $query->where($effectiveTypeId . ' = ' . (int) $filterTypeId);
        }

        ################################
        ## FILTER - JOOMLA CONTACTS  ##
        ################################

        $contactCategoryId = (int) $this->getState('filter.contact_category_id', 0);
        $includeContactCategoryChildren = (bool) $this->getState(
            'filter.contact_category.include_children',
            true
        );
        $contactIds = $this->getState('filter.contact_ids', array());
        $contactIds = is_array($contactIds) ? $contactIds : explode(',', (string) $contactIds);
        ArrayHelper::toInteger($contactIds);
        $contactIds = array_values(array_unique(array_filter($contactIds)));

        if ($contactCategoryId > 0 || $contactIds) {
            if (!JemHelper::isContactComponentEnabled()) {
                $query->where('1 = 0');
            } else {
                $contactQuery = $db->getQuery(true)
                    ->select('1')
                    ->from($db->quoteName('#__contact_details', 'jem_contact'))
                    ->join(
                        'INNER',
                        $db->quoteName('#__categories', 'jem_contact_category')
                        . ' ON ' . $db->quoteName('jem_contact_category.id') . ' = ' . $db->quoteName('jem_contact.catid')
                        . ' AND ' . $db->quoteName('jem_contact_category.extension') . ' = ' . $db->quote('com_contact')
                    )
                    ->where('FIND_IN_SET(' . $db->quoteName('jem_contact.id') . ', REPLACE(' . $db->quoteName('a.contactid') . ', ' . $db->quote(' ') . ', ' . $db->quote('') . ')) > 0')
                    ->where($db->quoteName('jem_contact.published') . ' = 1')
                    ->where($db->quoteName('jem_contact.access') . ' IN (' . $levelsList . ')')
                    ->where($db->quoteName('jem_contact_category.published') . ' = 1')
                    ->where($db->quoteName('jem_contact_category.access') . ' IN (' . $levelsList . ')');

                if ($contactIds) {
                    $contactQuery->where($db->quoteName('jem_contact.id') . ' IN (' . implode(',', $contactIds) . ')');
                }

                if ($contactCategoryId > 0 && $includeContactCategoryChildren) {
                    $contactQuery->join(
                        'INNER',
                        $db->quoteName('#__categories', 'jem_contact_root')
                        . ' ON ' . $db->quoteName('jem_contact_root.id') . ' = ' . $contactCategoryId
                        . ' AND ' . $db->quoteName('jem_contact_root.extension') . ' = ' . $db->quote('com_contact')
                    )
                        ->where($db->quoteName('jem_contact_root.published') . ' = 1')
                        ->where($db->quoteName('jem_contact_root.access') . ' IN (' . $levelsList . ')')
                        ->where($db->quoteName('jem_contact_category.lft') . ' >= ' . $db->quoteName('jem_contact_root.lft'))
                        ->where($db->quoteName('jem_contact_category.rgt') . ' <= ' . $db->quoteName('jem_contact_root.rgt'));
                } elseif ($contactCategoryId > 0) {
                    $contactQuery->where($db->quoteName('jem_contact.catid') . ' = ' . $contactCategoryId);
                }

                $query->where('EXISTS (' . $contactQuery . ')');
            }
        }

        ################################
        ## FILTER - EVENT CUSTOM DATA ##
        ################################

        $customFilters = $this->getState('filter.custom_fields', array());
        $customFilters = is_array($customFilters) ? $customFilters : array();
        $enabledCustomFields = $this->getState('filter.enabled_custom_fields', array());
        $enabledCustomFields = array_fill_keys(
            is_array($enabledCustomFields) ? $enabledCustomFields : array(),
            true
        );

        foreach ($customFilters as $key => $customFilter) {
            if (!JemEventFilterConfig::isCustomKey((string) $key)
                || !isset($enabledCustomFields[$key])
                || !is_array($customFilter)
            ) {
                continue;
            }

            $value = JemEventFilterConfig::normaliseCustomValue($customFilter['value'] ?? '');

            if ($value === '') {
                continue;
            }

            $column = $db->quoteName('a.' . $key);

            if (($customFilter['condition'] ?? 'contains') === 'exact') {
                $query->where($column . ' = ' . $db->quote($value));
            } else {
                $query->where($column . ' LIKE ' . $db->quote('%' . $db->escape($value, true) . '%', false));
            }
        }

        ####################
        ## FILTER-PUBLISH ##
        ####################

        # Filter by published state.
        $where_pub = $this->_getPublishWhere();

        if (!empty($where_pub)) {
            if ($this->getState('filter.published') == 2) {
                $ispublished = implode(' OR ', $where_pub);
            } else {
                $ispublished = '(' . implode(' OR ', $where_pub) . ') AND (' . JemHelper::getEventPublicationWhere('a', false) . ')';
            }
            $query->where($ispublished);
        } else {
            // something wrong - fallback to published events
            $query->where(JemHelper::getEventPublicationWhere('a'));
        }

        #####################
        ## FILTER-FEATURED ##
        #####################

        # Filter by featured flag.
        $featured = $this->getState('filter.featured');

        if (is_numeric($featured)) {
            $query->where('a.featured = ' . (int) $featured);
        } elseif (is_array($featured) && !empty($featured)) {
            ArrayHelper::toInteger($featured);
            $featured = implode(',', $featured);
            $query->where('a.featured IN (' . $featured . ')');
        }

        #############################
        ## FILTER - OPEN_DATES     ##
        #############################
        $opendates = $this->getState('filter.opendates');
        $opendates_query = "";

        switch ($opendates) {
            case 0: // don't show events without start date
            default:
                $opendates_query = "a.dates IS NOT NULL";
                break;
            case 1: // show all events, with or without start date
                $opendates_query = "";
                break;
            case 2: // show only events without startdate
                $opendates_query = "a.dates IS NULL";
                break;
        }

        #############################
        ## FILTER - CALENDAR_DATES ##
        #############################
        $calendar_from    = $this->getState('filter.calendar_from');
        $calendar_to      = $this->getState('filter.calendar_to');
        $cal_month = $this->getState('filter.filter_month');
        $today     = new Date('now', $app->get('offset'));
        $jubilee_filter = $this->getState('filter.jubilee_date_match');
        $jubilee_show_past = $this->getState('filter.jubilee_show_past', 0);
        $published = $this->getState('filter.published', 1);

        // An explicit calendar period also bounds archive queries and raw exports.
        // Do not enable Events List's relative date filters merely because it is archived.
        $hasCalendarPeriod = $this->getState('filter.date.from') && $this->getState('filter.date.to');
        $applyCalendarDateFilters = $hasCalendarPeriod || !is_numeric($published)
            || (int) $published < 2 || (bool) $this->getState('filter.show_archived_events', false);

        if($opendates != 2 && $applyCalendarDateFilters) {

            // Check if calendar_from or calendar_to is set
            if ($calendar_from != '' || $calendar_to != '') {
                if ($calendar_from != '') {
                    $query->where($calendar_from);
                }
                if ($calendar_to != '') {
                    $query->where($calendar_to);
                }
            } else {
                if($applyCalendarDateFilters) {
                    if (empty($jubilee_filter) || !$jubilee_show_past) {
                        if ($cal_month) {
                            // Apply Month filter
                            $filter_date_from = $cal_month . '-01';
                            $filter_date_to = date("Y-m-t", strtotime($filter_date_from));

                            // Check if event ENDS after or on the start date
                            $where_from = 'DATEDIFF(IF(a.enddates IS NOT NULL, a.enddates, a.dates), ' . $db->quote($filter_date_from) . ') >= 0';
                            if (!empty($opendates_query)) {
                                $where_from = '(' . $where_from . ' AND ' . $opendates_query . ')';
                            } else {
                                $where_from = '(' . $where_from . ')';
                            }
                            $query->where($where_from);
                            $this->setState('filter.calendar_from', $where_from);

                            // Check if event STARTS before or on the end date
                            $where_to = 'DATEDIFF(a.dates, ' . $db->quote($filter_date_to) . ') <= 0';
                            if (!empty($opendates_query)) {
                                $where_to = '(' . $where_to . ' AND ' . $opendates_query . ')';
                            } else {
                                $where_to = '(' . $where_to . ')';
                            }
                            $query->where($where_to);
                            $this->setState('filter.calendar_to', $where_to);
                        } else {
                            // Apply menu parameters date filters
                            // Retrieve from State to maintain consistency during pagination
                            $filterDaysBefore = $this->getState('filter.tablefiltereventfrom');
                            if ($filterDaysBefore === null) {
                                $filterDaysBefore = isset($params) ? $params->get('tablefiltereventfrom', '') : '';
                            }

                            $filterDaysAfter = $this->getState('filter.tablefiltereventuntil');
                            if ($filterDaysAfter === null) {
                                $filterDaysAfter = isset($params) ? $params->get('tablefiltereventuntil', '') : '';
                            }

                            $dateWindow = JemEventslistMenuPolicy::dateWindow(
                                $filterDaysBefore,
                                $filterDaysAfter,
                                $today
                            );
                            $filterDaysBefore = $dateWindow['from_days'];
                            $filterDaysAfter  = $dateWindow['until_days'];

                            $taskValue = isset($task) ? $task : '';

                            // Apply from filter
                            if ($filterDaysBefore !== '') {
                                if (empty($taskValue) || ($taskValue == 'archive' && (int)$filterDaysBefore > 0)) {
                                    $where_from = 'COALESCE(a.enddates, a.dates) >= ' . $db->quote($dateWindow['from_date']);
                                    if (!empty($opendates_query)) {
                                        $where_from = '(' . $where_from . ' AND ' . $opendates_query . ')';
                                    } else {
                                        $where_from = '(' . $where_from . ')';
                                    }

                                    $query->where($where_from);
                                    $this->setState('filter.calendar_from', $where_from);
                                    $this->setState('filter.tablefiltereventfrom', $filterDaysBefore);
                                }
                            }

                            // Apply until filter
                            if ($filterDaysAfter !== '') {
                                $where_to = 'a.dates <= ' . $db->quote($dateWindow['until_date']);
                                if (!empty($opendates_query)) {
                                    $where_to = '(' . $where_to . ' AND ' . $opendates_query . ')';
                                } else {
                                    $where_to = '(' . $where_to . ')';
                                }

                                $query->where($where_to);
                                $this->setState('filter.calendar_to', $where_to);
                                $this->setState('filter.tablefiltereventuntil', $filterDaysAfter);
                            }
                        }
                    }
                }
            }
        } else {
            // Only open day events
            if (!empty($opendates_query)) {
                $query->where($opendates_query);
            }
        }

        #############################
        ## FILTER - JUBILEE        ##
        #############################
        # Custom filter for Jubilee module to filter events by month/day (ignoring year)
        # This allows matching events on specific calendar dates across all years
        # Filter format: SQL WHERE condition using DATE_FORMAT on a.dates and a.enddates

        if (!empty($jubilee_filter)) {
            $query->where($jubilee_filter);
        }

        #####################
        ### FILTER - BYCAT ##
        #####################

        $filter_catid = $this->getState('filter.filter_catid');
        if ($filter_catid) { // categorycal
            $query->where('c.id = ' . (int) $filter_catid);
        } else {
            $cats = $this->getCategories('all');
            if (!empty($cats)) {
                $query->where('c.id  IN (' . implode(',', $cats) . ')');
            }
        }

        // Exclusion applies to the event, not just one of its category relations.
        if (!$this->getState('filter.category_id.include', true)) {
            $excludedCategories = array_unique(array_filter(
                $this->normaliseParamIds($this->getState('filter.category_id')),
                static function ($id) {
                    return $id > 0;
                }
            ));
            if ($excludedCategories) {
                $query->where('NOT EXISTS (SELECT 1 FROM #__jem_cats_event_relations AS excluded_rel'
                    . ' WHERE excluded_rel.itemid = a.id AND excluded_rel.catid IN ('
                    . implode(',', $excludedCategories) . '))');
            }
        }

        ####################
        ## FILTER - BYLOC ##
        ####################
        $filter_locid = $this->getState('filter.filter_locid');
        if ($filter_locid) {
            $query->where('a.locid = ' . (int) $filter_locid);
        }

        ####################
        ## FILTER - VENUE ##
        ####################

        $venueId = $this->getState('filter.venue_id');

        if (is_numeric($venueId)) {
            $type = $this->getState('filter.venue_id.include', true) ? '= ' : '<> ';
            $query->where('l.id ' . $type . (int) $venueId);
        } elseif (is_array($venueId) && !empty($venueId)) {
            ArrayHelper::toInteger($venueId);
            $venueId = implode(',', $venueId);
            $type    = $this->getState('filter.venue_id.include', true) ? 'IN' : 'NOT IN';
            $query->where('l.id ' . $type . ' (' . $venueId . ')');
        }

        ##########################
        ## FILTER - VENUE STATE ##
        ##########################

        $venueState = $this->getState('filter.venue_state');

        if (!empty($venueState)) {
            $venueState = explode(',', $venueState);

            $venueStateMode = $this->getState('filter.venue_state.mode', 0);
            switch ($venueStateMode) {
                case 0: # complete match: venue's state must be equal (ignoring upper/lower case) one of the strings given by filter
                default:
                    array_walk($venueState, function(&$v,$k,$db) { $v = $db->quote(trim($v)); }, $db);
                    $query->where('l.state IN ('.implode(',', $venueState).')');
                    break;
                case 1: # contain: venue's state must contain one of the strings given by filter
                    array_walk($venueState, function(&$v,$k,$db) { $v = quotemeta($db->escape(trim($v), true)); }, $db);
                    $query->where('l.state REGEXP '.$db->quote(implode('|', $venueState)));
                    break;
            }
        }

        ############################
        ## FILTER - VENUE COUNTRY ##
        ############################

        $venueCountry = $this->getState('filter.country_id');

        if (!empty($venueCountry) && !is_array($venueCountry)) {
            $venueCountry = array($venueCountry);
        }

        if (!empty($venueCountry) && array_filter($venueCountry)) {
            $venueCountry = array_map([$db, 'quote'], $venueCountry);
            $operator = $this->getState('filter.country_id.include', 0) ? 'IN' : 'NOT IN';
            $query->where('l.country ' . $operator . ' (' . implode(',', $venueCountry) . ')');
        }

        ###################
        ## FILTER-SEARCH ##
        ###################

        # define variables
        $filter = $this->getState('filter.filter_type');
        $search = $this->getState('filter.filter_search'); // not escaped

        if (!empty($search)) {
            if (stripos($search, 'id:') === 0) {
                $query->where('a.id = ' . (int) substr($search, 3));
            } else {
                $search = $db->Quote('%'.$db->escape($search, true).'%', false); // escape once

                if ($search && $settings->get('global_show_filter')) {
                    switch ($filter) {
                        # case 4 is category, so it is omitted
                        case 1:
                            $query->where('a.title LIKE '.$search);
                            break;
                        case 2:
                            $query->where('l.venue LIKE '.$search);
                            break;
                        case 3:
                            $query->where('l.city LIKE '.$search);
                            break;
                        case 5:
                            $query->where('l.state LIKE '.$search);
                            break;
                    }
                }
            }
        }

        # Group
        $group = $this->getState('list.pdf_batch') ? ['a.id'] : $this->getState('filter.groupby');
        if ($group) {
            $query->group($group);
        }

        # ordering
        $orderby = $this->getState('filter.orderby');
        if ($this->getState('list.pdf_batch')) {
            // Keep equal sort values in a deterministic order across SQL pages.
            $orderby = array_merge((array) $orderby, ['a.id ASC']);
        }
        if ($orderby) {
            $query->order($this->getEventOrdering($query, (array) $orderby));
        }

        $this->traceEventslist('getListQuery.return', array(
            'where_count' => $query->where === null ? 0 : count($query->where->getElements()),
            'join_count' => count((array) $query->join),
            'category_filter_active' => !empty($this->getState('filter.category_id')),
            'venue_filter_active' => !empty($this->getState('filter.venue_id')),
            'type_filter_active' => !empty($this->getState('filter.type_id')),
            'country_filter_active' => !empty($this->getState('filter.country_id')),
            'featured_filter_active' => !empty($this->getState('filter.featured')),
            'search_active' => !empty($this->getState('filter.filter_search')),
            'event_tree' => $eventTree,
            'strict_access' => $strictAccess,
            'category_filter_ids' => $this->normaliseParamIds($this->getState('filter.category_id')),
            'venue_filter_ids' => $this->normaliseParamIds($this->getState('filter.venue_id')),
            'type_filter_ids' => $this->normaliseParamIds($this->getState('filter.type_id')),
            'published_states' => array_map('intval', (array) $this->getState('filter.published', 1)),
        ));

        if (class_exists('JemLog', false) && method_exists('JemLog', 'traceEventslistSql')
            && JemLog::getConfiguredLevel() === 5) {
            JemLog::traceEventslistSql((string) $query);
        }

        return $query;
    }

    /** Avoid materialising all grouped rows in Joomla's pagination count. */
    public function getPdfEventCount(): int
    {
        $this->getState();
        $scope = clone $this;
        $scope->state = clone $this->state;
        $scope->setState('filter.orderby', null);
        $query = $scope->getListQuery();
        $query->clear('select')->clear('group')->clear('order')->select('COUNT(DISTINCT a.id)');

        return (int) $this->getDatabase()->setQuery($query)->loadResult();
    }

    /** Export every filtered page, independently of the current HTML page. */
    public function getPdfEvents(): Generator
    {
        require_once __DIR__ . '/../classes/pdfexportnotice.class.php';

        yield from JemPdfExportNotice::eventRows($this, $this->getPdfEventCount());
    }

    /**
     * Order missing UTC values in the event timezone, before applying the limit.
     *
     * Only legacy candidates without UTC need conversion. Reuse the complete
     * filtered query so hidden/unrelated events do not enter the fallback. PHP
     * supplies historical/future DST rules without MySQL timezone tables. This
     * is read-only; the installer already rebuilds persisted UTC values.
     */
    protected function getEventOrdering($query, array $ordering): array
    {
        $utcOrders = array_intersect($ordering, array('a.start_utc ASC', 'a.start_utc DESC'));
        if (!$utcOrders) {
            $this->traceEventslist('getEventOrdering.return', array('legacy_utc_count' => 0));

            return $ordering;
        }

        $db = $this->getDatabase();
        $missing = clone $query;
        $missing->clear('select')->clear('order')->clear('limit')->clear('offset')
            ->select(array('a.id', 'a.dates', 'a.times', 'a.enddates', 'a.endtimes', 'a.attribs',
                'a.timezone_mode', 'a.timezone', 'l.timezone AS venue_timezone'))
            ->where('a.start_utc IS NULL')
            ->where('a.dates IS NOT NULL');
        $db->setQuery($missing);
        $cases = array();

        foreach ($db->loadObjectList() as $event) {
            JemHelper::setEventUtcDates($event, $event->venue_timezone);
            if ($event->start_utc !== null) {
                $cases[] = 'WHEN ' . (int) $event->id . ' THEN ' . $db->quote($event->start_utc);
            }
        }

        if ($cases) {
            $expression = 'COALESCE(a.start_utc, CASE a.id ' . implode(' ', $cases) . ' END)';
            foreach ($utcOrders as $key => $order) {
                $ordering[$key] = $expression . (substr($order, -4) === 'DESC' ? ' DESC' : ' ASC');
            }
        }

        $this->traceEventslist('getEventOrdering.return', array('legacy_utc_count' => count($cases)));

        return $ordering;
    }

    /**
     * Method to get a list of events.
     */
    public function getItems()
    {
        $items = parent::getItems();

        if ($items === false) {
            $error = (string) $this->getError();
            $this->traceEventslist('getItems.query_failed', array('query_error_present' => $error !== ''));
            if (class_exists('JemLog', false) && method_exists('JemLog', 'traceEventslistSqlError')) {
                JemLog::traceEventslistSqlError($error);
            }

            return array();
        }

        $this->traceEventslist('getItems.query_return', array(
            'page_count' => count($items),
            'event_ids' => array_map(static function ($item) {
                return (int) $item->id;
            }, $items),
        ));

        if (empty($items)) {
            $this->traceEventslist('getItems.return', array('page_count' => 0));

            return array();
        }

        $user = JemFactory::getUser();
        $levels = $this->getViewAccessLevels();
        $calendarMultiday = $this->getState('filter.calendar_multiday');
        $stateParams = $this->getState('params');
        $contentLimit = (int) $this->getState('list.content_limit', 0);
        $itemIds = array_map(static function ($item) {
            return (int) $item->id;
        }, $items);
        try {
            $categoriesByItem = $this->getCategoriesForItems($itemIds);
        } catch (\RuntimeException $e) {
            if (class_exists('JemLog', false) && method_exists('JemLog', 'traceEventslistSqlError')) {
                JemLog::traceEventslistSqlError($e->getMessage());
            }

            throw $e;
        }
        $this->traceEventslist('getItems.categories_loaded', array(
            'page_count' => count($items),
            'with_categories_count' => count($categoriesByItem),
            'event_ids' => array_keys($categoriesByItem),
        ));
        // ACL must see every relation, not just published/visible menu categories.
        $aclCategoryIds = !empty($user->id) && !$user->get('guest', 0)
            ? $this->getAclCategoryIdsForItems(array_keys($categoriesByItem))
            : array();

        $withoutCategories = 0;
        $blockedByAge = 0;
        $withoutCategoryIds = array();
        $ageRestrictedIds = array();

        # Convert the parameter fields into objects.
        foreach ($items as $index => $item)
        {
            $eventParams = new Registry;
            $eventParams->loadString($item->attribs ?? '{}');

            if (empty($stateParams)) {
                $item->params = new Registry;
                $item->params->merge($eventParams);
            } else {
                $item->params = clone $stateParams;
                $item->params->merge($eventParams);
            }

            JemHelper::applyAssociatedArticleEventContentToEvents(
                array($item),
                $levels,
                null,
                $contentLimit > 0 ? $contentLimit : null
            );

            # adding categories
            $item->categories = $categoriesByItem[(int) $item->id] ?? array();

            # check if the item-categories is empty, if so the user has no access to that event at all.
            if (empty($item->categories)) {
                unset ($items[$index]);
                $withoutCategories++;
                $withoutCategoryIds[] = (int) $item->id;
                continue;
            } else {
                # write access permissions.
                $canEdit = $user->can(
                    'edit', 'event', $item->id, $item->created_by,
                    $aclCategoryIds[(int) $item->id] ?? false
                );
                $item->params->set('access-edit', $canEdit);
                JemAgeAccess::decorateEvent($item, $user, $canEdit);

                if (!JemAgeAccess::canViewEvent($item)) {
                    unset($items[$index]);
                    $blockedByAge++;
                    $ageRestrictedIds[] = (int) $item->id;
                    continue;
                }
            }
        } // foreach

        $this->traceEventslist('getItems.visibility_return', array(
            'without_categories_count' => $withoutCategories,
            'age_restricted_count' => $blockedByAge,
            'remaining_count' => count($items),
            'without_category_ids' => $withoutCategoryIds,
            'age_restricted_ids' => $ageRestrictedIds,
            'event_ids' => array_map(static function ($item) {
                return (int) $item->id;
            }, $items),
        ));

        if ($items) {
            if (!(bool) $this->getState('list.skip_attendee_numbers', false)) {
                /*$items =*/ JemHelper::getAttendeesNumbers($items);
            }

            if ($calendarMultiday) {
                $items = self::calendarMultiday($items);
            }
        }

        $this->traceEventslist('getItems.return', array(
            'page_count' => count($items),
            'event_ids' => array_map(static function ($item) {
                return (int) $item->id;
            }, $items),
        ));

        return $items;
    }

    /**
     * Retrieve Categories
     *
     * Due to multi-cat this function is needed
     * filter-index (4) is pointing to the cats
     */
    public function getCategories($id)
    {
        if ($id !== 'all') {
            return $this->getCategoriesForItems(array((int) $id))[(int) $id] ?? array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $this->getCategoryQuery();

        if ($this->allCategoryIds !== null) {
            return $this->allCategoryIds;
        }

        $query->clear('select')->select('DISTINCT c.id');

        // A top-category condition may reference relation/event aliases. Keep
        // those joins in that case; otherwise include empty categories too.
        if (!$this->getState('filter.category_top')) {
            $query->clear('join');
        }

        $query->order('c.id');
        $db->setQuery($query);
        $this->allCategoryIds = $db->loadColumn();

        return $this->allCategoryIds;
    }

    /** Load only the current page's categories, keeping assignment order per event. */
    public function getCategoriesForItems(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static function ($id) {
            return $id > 0;
        })));
        $categories = array();

        if (!$itemIds) {
            $this->traceEventslist('getCategoriesForItems.return', array(
                'input_count' => 0,
                'with_categories_count' => 0,
            ));

            return $categories;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $baseQuery = $this->getCategoryQuery();

        foreach (array_chunk($itemIds, self::CATEGORY_BATCH_SIZE) as $batch) {
            $query = clone $baseQuery;
            $query->select('rel.itemid AS category_item_id, rel.id AS category_relation_id')
                ->where('rel.itemid IN (' . implode(',', $batch) . ')')
                ->order('rel.itemid, rel.id');
            $db->setQuery($query);

            foreach ($db->loadObjectList() as $category) {
                $itemId = (int) $category->category_item_id;
                $categoryId = (int) $category->id;
                unset($category->category_item_id, $category->category_relation_id);
                $categories[$itemId][$categoryId] = $category;
            }
        }

        $this->traceEventslist('getCategoriesForItems.return', array(
            'input_count' => count($itemIds),
            'with_categories_count' => count($categories),
        ));

        return array_map('array_values', $categories);
    }

    /** Preload relation IDs without applying display filters or changing ACL decisions. */
    protected function getAclCategoryIdsForItems(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static function ($id) {
            return $id > 0;
        })));
        $categories = array();
        $db = Factory::getContainer()->get('DatabaseDriver');

        foreach (array_chunk($itemIds, self::CATEGORY_BATCH_SIZE) as $batch) {
            $query = $db->getQuery(true)
                ->select('itemid, catid')
                ->from('#__jem_cats_event_relations')
                ->where('itemid IN (' . implode(',', $batch) . ')')
                ->order('itemid, id');
            $db->setQuery($query);

            foreach ($db->loadObjectList() as $relation) {
                $categories[(int) $relation->itemid][] = (int) $relation->catid;
            }
        }

        return $categories;
    }

    /**
     * Filter programme/recurrence relationships before counts and pagination.
     *
     * @param DatabaseQuery $query Event query using alias a; other restrictions are retained.
     * @param string $mode Selected hierarchy mode; unknown values retain calendar behaviour.
     * @return void
     */
    protected function applyEventTreeFilter(DatabaseQuery $query, string $mode): void
    {
        JemEventRelationshipFilter::applyTree($query, $mode);
    }

    /** Count event groups in SQL; retain Joomla's fallback for custom aggregations. */
    protected function _getListCount($query)
    {
        if (
            $query instanceof DatabaseQuery
            && $query->type === 'select'
            && $query->having === null
            && $query->merge === null
            && $query->querySet === null
            && !$query->getBounded()
            && $query->group !== null
            && $query->group->getElements() === array('a.id')
            && $query->from !== null
            && $query->from->getElements() === array('#__jem_events as a')
            && !array_filter((array) $query->join, static function ($join) {
                // A right/full join could introduce a NULL event group which
                // COUNT(DISTINCT a.id) would omit. Only optimise our usual joins.
                return !in_array($join->getName(), array('LEFT JOIN', 'INNER JOIN', 'JOIN'), true);
            })
        ) {
            $countQuery = clone $query;
            $countQuery->clear('select')->clear('order')->clear('limit')->clear('offset')->clear('group')
                ->select('COUNT(DISTINCT a.id)');
            $db = $this->getDatabase();
            $db->setQuery($countQuery);

            $count = (int) $db->loadResult();
            $this->traceEventslist('_getListCount.return', array('total_count' => $count));

            return $count;
        }

        $count = parent::_getListCount($query);
        $this->traceEventslist('_getListCount.return', array('total_count' => (int) $count));

        return $count;
    }

    /** Build the same visibility/menu filters once, before querying any batches. */
    protected function getCategoryQuery()
    {
        $app         = Factory::getApplication();
        $user        = JemFactory::getUser();
        $levels      = $this->getViewAccessLevels();
        $settings    = JemHelper::globalattribs();
        $jemsettings = JemHelper::config();
        $params      = $app->getParams();

        $includechildevents = (bool)$params->get('includechildevents', 0);

        // Query
        $db = Factory::getContainer()->get('DatabaseDriver');
        $context = serialize(array(
            spl_object_id($db), $levels, $user->getAuthorisedViewLevels(),
            $includechildevents, $jemsettings->access_level_locked_categories,
            $settings->get('global_show_filter'),
            $this->getState('filter.strict_access', false),
            $this->getState('filter.category_top'),
            $this->getState('filter.category_id'),
            $this->getState('filter.category_id.include', true),
            $this->getState('filter.req_catid'),
            $this->getState('filter.filter_type'),
            $this->getState('filter.filter_search'),
        ));

        if ($context === $this->categoryQueryContext) {
            return clone $this->categoryQuery;
        }

        $query = $db->getQuery(true);

        $case_when_c  = ' CASE WHEN ';
        $case_when_c .= $query->charLength('c.alias');
        $case_when_c .= ' THEN ';
        $id_c = $query->castAs('CHAR', 'c.id');
        $case_when_c .= $query->concatenate(array($id_c, 'c.alias'), ':');
        $case_when_c .= ' ELSE ';
        $case_when_c .= $id_c.' END as catslug';

        $case_when_a  = ' CASE WHEN ';
        $case_when_a .= " c.access IN (" . implode(',',$levels) . ")";
        $case_when_a .= ' THEN 1 ';
        $case_when_a .= ' ELSE 0 ';
        $case_when_a .= ' END as user_has_access_category';
        $query->select(array('DISTINCT c.id','c.catname','c.access','c.checked_out AS cchecked_out','c.color',$case_when_c,$case_when_a));
        $query->from('#__jem_categories as c');
        $query->join('LEFT', '#__jem_cats_event_relations AS rel ON rel.catid = c.id');

        $query->select(array('a.id AS multi'));
        $query->join('LEFT','#__jem_events AS a ON a.id = rel.itemid');

        $query->where('c.published = 1');

        ###################
        ## FILTER-ACCESS ##
        ###################

        # Filter by access level - public or with access_level_locked_categories active.
        if (!(bool) $this->getState('filter.strict_access', false)
            && $jemsettings->access_level_locked_categories != "[\"1\"]") {
            $accessLevels = json_decode($jemsettings->access_level_locked_categories, true);
            $newlevels = array_values(array_unique(array_merge($levels, $accessLevels ?? [])));
            $query->where('c.access IN ('.implode(',', $newlevels).')');
        } else {
            $query->where('c.access IN ('.implode(',', $levels).')');
        }

        ###################################
        ## FILTER - MAINTAINER/JEM GROUP ##
        ###################################

        # -as maintainter someone who is registered can see a category that has special rights-
        # -let's see if the user has access to this category.-
        # ==> No. On frontend everybody needs proper access levels to see things. No exceptions.

        //    $query3    = $db->getQuery(true);
        //    $query3 = 'SELECT gr.id'
        //            . ' FROM #__jem_groups AS gr'
        //            . ' LEFT JOIN #__jem_groupmembers AS g ON g.group_id = gr.id'
        //            . ' WHERE g.member = ' . (int) $user->get('id')
        //            //. ' AND ' .$db->quoteName('gr.addevent') . ' = 1 '
        //            . ' AND g.member NOT LIKE 0';
        //    $db->setQuery($query3);
        //    $groupnumber = $db->loadColumn();

        //    $jemgroups = implode(',',$groupnumber);

        // JEM groups doesn't overrule view access levels!
        //    if ($jemgroups) {
        //        $query->where('(c.access IN ('.$groups.') OR c.groupid IN ('.$jemgroups.'))');
        //    } else {
        //    $query->where('(c.access IN ('.implode(',', $levels).'))');
        //    }

        #######################
        ## FILTER - CATEGORY ##
        #######################

        # set filter for top_category
        $top_cat = $this->getState('filter.category_top');

        if ($top_cat) {
            $query->where($top_cat);
        }

        # Filter by a single or group of categories.
        $categoryId = $this->getState('filter.category_id');

        if (is_numeric($categoryId)) {
            $type = $this->getState('filter.category_id.include', true) ? '= ' : '<> ';
            $query->where('c.id '.$type.(int) $categoryId);
        }
        elseif (is_array($categoryId) && !empty($categoryId)) {
            ArrayHelper::toInteger($categoryId);
            $categoryId = implode(',', $categoryId);
            $type = $this->getState('filter.category_id.include', true) ? 'IN' : 'NOT IN';
            $query->where('c.id '.$type.' ('.$categoryId.')');
        }

        # filter set by day-view
        $requestCategoryId = $this->getState('filter.req_catid');

        if (!empty($requestCategoryId)) {
            $idsCat = array_map('intval', explode(',', $requestCategoryId));

            if ($includechildevents) {
                foreach ($idsCat as $idCat) {
                    $children = JemCategories::getChilds($idCat);
                    if (!empty($children)) {
                        $idsCat = array_merge($idsCat, array_map('intval', $children));
                    }
                }
                $idsCat = array_unique($idsCat);
            }

            if (count($idsCat) > 1) {
                $query->where('c.id IN (' . implode(',', $idsCat) . ')');
            } else {
                $query->where('c.id = ' . (int)reset($idsCat));
            }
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

                if ($search && $settings->get('global_show_filter')) {
                    if ($filter == 4) {
                        $query->where('c.catname LIKE '.$search);
                    }
                }
            }
        }

        $this->categoryQueryContext = $context;
        $this->categoryQuery = clone $query;
        $this->allCategoryIds = null;

        return $query;
    }

    /**
     * Expand additional event days within any supplied calendar bounds.
     *
     * Keep the original row, legacy day metadata and ordering; absent bounds remain open.
     *
     * @param array $items Selected event rows.
     * @return array Event rows and their visible additional days.
     */
    protected function calendarMultiday($items)
    {
        if (empty($items)) {
            return array();
        }

        $startdayonly = $this->getState('filter.calendar_startdayonly');
        $rangeStart   = (string) $this->getState('filter.date.from', '');
        $rangeEnd     = (string) $this->getState('filter.date.to', '');
        $items = $this->projectCalendarSchedules($items, $rangeStart, $rangeEnd, (bool) $startdayonly);

        if (!$items) {
            return array();
        }

        if (!$startdayonly) {
            $rangeStartDate = $rangeStart !== '' ? new DateTimeImmutable($rangeStart) : null;
            $rangeEndDate = $rangeEnd !== '' ? new DateTimeImmutable($rangeEnd) : null;

            foreach ($items as $item)
            {
                if (!is_null($item->enddates) && ($item->enddates != $item->dates)) {
                    try {
                        $startDate = new DateTimeImmutable((string) $item->dates);
                        $endDate   = new DateTimeImmutable((string) $item->enddates);
                    } catch (Exception $e) {
                        continue;
                    }

                    if ($endDate <= $startDate) {
                        continue;
                    }

                    $datesdiff = isset($item->datesdiff)
                        ? (int) $item->datesdiff
                        : (int) $startDate->diff($endDate)->days;
                    $multi = array();

                    # it's multiday regardless if other days are on next month
                    $item->multi = 'first';
                    $item->multitimes = $item->times;
                    $item->multiname = $item->title;
                    $item->sort = 'zlast';

                    // Skip off-screen offsets before doing date arithmetic or cloning rows.
                    $firstOffset = $rangeStartDate === null
                        ? 1 : max(1, (int) $startDate->diff($rangeStartDate)->format('%r%a'));
                    $lastOffset = $rangeEndDate === null
                        ? $datesdiff : min($datesdiff, (int) $startDate->diff($rangeEndDate)->format('%r%a'));

                    for ($counter = $firstOffset - 1; $counter < $lastOffset; $counter++)
                    {
                        # next day:
                        $nextday = $startDate->modify('+' . ($counter + 1) . ' days')->format('Y-m-d');

                        // Generate only days inside the calendar's selected range.
                        if (($rangeStart === '' || $nextday >= $rangeStart)
                            && ($rangeEnd === '' || $nextday <= $rangeEnd)) {
                            $multi[$counter] = clone $item;
                            $multi[$counter]->dates = $nextday;

                            if ($multi[$counter]->dates < $item->enddates) {
                                $multi[$counter]->multi = 'middle';
                                $multi[$counter]->multistartdate = $item->dates;
                                $multi[$counter]->multienddate = $item->enddates;
                                $multi[$counter]->multitimes = $item->times;
                                $multi[$counter]->multiname = $item->title;
                                $multi[$counter]->times = $item->times;
                                $multi[$counter]->endtimes = $item->endtimes;
                                $multi[$counter]->sort = 'middle';
                            } elseif ($multi[$counter]->dates == $item->enddates) {
                                $multi[$counter]->multi = 'zlast';
                                $multi[$counter]->multistartdate = $item->dates;
                                $multi[$counter]->multienddate = $item->enddates;
                                $multi[$counter]->multitimes = $item->times;
                                $multi[$counter]->multiname = $item->title;
                                $multi[$counter]->sort = 'first';
                                $multi[$counter]->times = $item->times;
                                $multi[$counter]->endtimes = $item->endtimes;
                            }
                        }
                    } // for

                    # add generated days to data
                    $items = array_merge($items, $multi);
                    # unset temp array holding generated days before working on the next multiday event
                    unset($multi);
                }
            } // foreach
        }

        # Sort the items
        foreach ($items as $item) {
            $time[] = $item->times;
            $title[] = $item->title;
        }

        array_multisort($time, SORT_ASC, $title, SORT_ASC, $items);

        return $items;
    }

    /** Keep legacy expansion unchanged; only explicit per-day programmes need slot rows. */
    protected function projectCalendarSchedules($items, string $from, string $to, bool $startDayOnly): array
    {
        $rows = [];

        foreach ($items as $item) {
            $definition = JemEventSchedule::definition($item);

            if (($definition['mode'] ?? null) !== 'per_day') {
                $rows[] = $item;
                continue;
            }

            foreach (JemCalendarSchedule::projectPerDay(
                $item,
                JemHelper::getEventTimeZoneName($item),
                $from,
                $to,
                $startDayOnly
            ) as $occurrence) {
                $rows[] = $occurrence;
            }
        }

        return $rows;
    }

    /**
     * Helper method to auto-populate publishing related model state.
     * Can be called in populateState()
     */
    protected function _populatePublishState($task)
    {
        $app         = Factory::getApplication();
        $user        = JemFactory::getUser();
        $userId      = $user->id ?? null;

        # publish state
        $format = $app->input->getCmd('format', '');

        if ($task == 'archive') {
            $this->setState('filter.published', 2);
        } elseif (($format == 'raw') || ($format == 'feed')) {
            $this->setState('filter.published', 1);
        } else {
            $this->setState('filter.published', 1);
            $this->setState('filter.unpublished', 0);

            // Apply the same ALL-category rule to list visibility as the
            // controllers use for mutations. An explicit category ACL Deny
            // must not be bypassed by a legacy JEM Group or Edit Own grant.
            if ($userId !== 0) {
                $manageableCategories = array_keys($user->getJemCategories(
                    array('edit', 'publish'),
                    'event'
                ));

                if ($manageableCategories) {
                    $this->setState('filter.unpublished.events.on_categories', array_map('intval', $manageableCategories));
                }

                $ownedCategories = array_keys($user->getJemCategories(
                    'edit',
                    'event',
                    array('owner' => true)
                ));

                if ($ownedCategories) {
                    $this->setState('filter.unpublished.events.own_categories', array_map('intval', $ownedCategories));
                    $this->setState('filter.unpublished.on_user', $userId);
                }
            }
        }

        $this->traceEventslist('_populatePublishState.return', array(
            'published_state' => $task === 'archive' ? 2 : 1,
            'manageable_category_count' => count((array) ($manageableCategories ?? array())),
            'owned_category_count' => count((array) ($ownedCategories ?? array())),
        ));
    }

    /**
     * Helper method to create publishing related where clauses.
     * Can be called in getListQuery()
     *
     * @param  $tbl   table alias to use
     *
     * @return array  where clauses related to publishing state and user permissons
     *                to combine with OR
     */
    protected function _getPublishWhere($tbl = 'a')
    {
        $tbl = empty($tbl) ? '' : $this->_db->quoteName($tbl) . '.';
        $where_pub = array();

        # Filter by published state.
        $published = $this->getState('filter.published');
        $strictAccess = (bool) $this->getState('filter.strict_access', false);
        $show_archived_events = $strictAccess ? false : $this->getState('filter.show_archived_events');

        if (is_numeric($published)) {
            $where_pub[] = '(' . $tbl . 'published ' . ($show_archived_events? '>=':'=') . (int)$published . ')';
        }
        elseif (is_array($published) && !empty($published)) {
            ArrayHelper::toInteger($published);
            $published = implode(',', $published);
            $where_pub[] = '(' . $tbl . 'published IN (' . $published . '))';
        }

        if ($strictAccess) {
            $this->traceEventslist('_getPublishWhere.return', array('clause_count' => count($where_pub)));

            return $where_pub;
        }

        # Filter by specific conditions
        $unpublished = $this->getState('filter.unpublished');
        if (is_numeric($unpublished))
        {
            $manageableCategories = (array) $this->getState('filter.unpublished.events.on_categories', array());
            ArrayHelper::toInteger($manageableCategories);

            if ($manageableCategories) {
                $where_pub[] = $this->getCategoryPermissionWhere(
                    $tbl,
                    (int) $unpublished,
                    $manageableCategories
                );
            }

            $unpublished_on_user = (int)$this->getState('filter.unpublished.on_user');
            $ownedCategories = (array) $this->getState('filter.unpublished.events.own_categories', array());
            ArrayHelper::toInteger($ownedCategories);

            if ($unpublished_on_user > 0 && $ownedCategories) {
                $where_pub[] = $this->getCategoryPermissionWhere(
                    $tbl,
                    (int) $unpublished,
                    $ownedCategories,
                    $unpublished_on_user
                );
            }
        }

        $this->traceEventslist('_getPublishWhere.return', array('clause_count' => count($where_pub)));

        return $where_pub;
    }

    /**
     * Build an unpublished-event clause which requires every assigned category
     * to be in the effective permission set.
     */
    private function getCategoryPermissionWhere($tbl, $published, array $categoryIds, $ownerId = 0)
    {
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds))));

        if (!$categoryIds) {
            return '(1 = 0)';
        }

        $eventId = $tbl . 'id';
        $ownerWhere = $ownerId > 0 ? ' AND ' . $tbl . 'created_by = ' . (int) $ownerId : '';

        return '(' . $tbl . 'published = ' . (int) $published . $ownerWhere
            . ' AND EXISTS (SELECT 1 FROM #__jem_cats_event_relations AS acl_rel'
            . ' WHERE acl_rel.itemid = ' . $eventId . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM #__jem_cats_event_relations AS acl_rel_denied'
            . ' WHERE acl_rel_denied.itemid = ' . $eventId
            . ' AND acl_rel_denied.catid NOT IN (' . implode(',', $categoryIds) . '))'
            . ')';
    }
}
?>
