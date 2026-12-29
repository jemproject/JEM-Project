<?php
/**
 * @package    JEM
 * @subpackage JEM Finder Plugin
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use Joomla\Component\Finder\Administrator\Indexer\Adapter;
use Joomla\Component\Finder\Administrator\Indexer\Helper;
use Joomla\Component\Finder\Administrator\Indexer\Indexer;
use Joomla\Component\Finder\Administrator\Indexer\Result;
use Joomla\Database\QueryInterface;
use Joomla\Registry\Registry;

/**
 * Finder adapter for com_jem.
 *
 * @package    Joomla
 * @subpackage Finder.jem
 *
 */

class plgFinderJEM extends Adapter
{
    /**
     * The plugin identifier.
     *
     * @var    string
     *
     */
    protected $context = 'JEM';

    /**
     * The extension name.
     *
     * @var    string
     *
     */
    protected $extension = 'com_jem';

    /**
     * The sublayout to use when rendering the results.
     *
     * @var    string
     *
     */
    protected $layout = 'event';

    /**
     * The type of content that the adapter indexes.
     *
     * @var    string
     *
     */
    protected $type_title = 'Event';

    /**
     * The table name.
     *
     * @var    string
     *
     */
    protected $table = '#__jem_events';

    /**
     * The state field.
     *
     * @var    string
     *
     */
    protected $state_field = 'published';

    /** @var int|null Publication state before a category form save. */
    private $oldCategoryState;

    /**
     * Indicates Joomla! version (2, 3, or 0).
     *
     * @var    integer
     *
     */
    protected $jVer = 0;

    /**
     * Constructor
     *
     * @param   object  &$subject  The object to observe
     * @param   array    $config   An array that holds the plugin configuration
     *
     */
    public function __construct(&$subject, $config)
    {
        parent::__construct($subject, $config);
        $this->loadLanguage(); // we don't use $this->autoloadLanguage available since 3.1

        if (empty($this->jVer)) {
            $this->jVer = (!empty($this->indexer) && method_exists($this->indexer, 'index')) ? 3 : 2;
        }
    }

    /**
     * Method to update the item link information when the item category is
     * changed. This is fired when the item category is published or unpublished
     * from the list view.
     *
     * @param   string   $extension  The extension whose category has been updated.
     * @param   array    $pks        A list of primary key ids of the content that has changed state.
     * @param   integer  $value      The value of the state that the content has been changed to.
     *
     * @return  void
     *
     */
    public function onFinderCategoryChangeState($extension, $pks, $value)
    {
        if ($extension === 'com_jem') {
            $this->refreshCategories($pks);
        }
    }

    /**
     * Method to remove the link information for items that have been deleted.
     *
     * @param   string  $context  The context of the action being performed.
     * @param   Table   $table    A Table object containing the record to be deleted
     *
     * @return  boolean  True on success.
     *
     */
    public function onFinderAfterDelete($context, $table)
    {
        if ($context === 'com_jem.event') {
            $id = $table->id;
        } elseif ($context === 'com_finder.index') {
            $id = $table->link_id;
        } else {
            return true;
        }

        // Remove item from the index.
        return $this->remove($id);
    }

    /**
     * Method to determine if the access level of an item changed.
     *
     * @param   string   $context  The context of the content passed to the plugin.
     * @param   Table    $row      A Table object
     * @param   boolean  $isNew    If the content has just been created
     *
     * @return  boolean  True on success.
     *
     */
    public function onFinderAfterSave($context, $row, $isNew)
    {
        // We only want to handle events here
        if ($context === 'com_jem.event' || $context === 'com_jem.editevent') {
            $accessChanged = !$isNew && $this->old_access != $row->access;
            if (class_exists('JemFinderDeferral', false)) {
                // Capture each event before another save changes the plugin's old_access.
                $savedRow = (object) ['id' => (int) $row->id, 'access' => (int) $row->access];
                if (JemFinderDeferral::defer(
                    $savedRow->id,
                    function (bool $updateAccess) use ($savedRow): void {
                        $this->indexSavedEvent($savedRow, $updateAccess);
                    },
                    $accessChanged
                )) {
                    return true;
                }
            }

            $this->indexSavedEvent($row, $accessChanged);
        }

        if (in_array($context, ['com_jem.venue', 'com_jem.editvenue', 'com_jem.type'], true)) {
            $this->refreshRecords($context, [(int) $row->id]);
        }

        if (
            $context === 'com_jem.category' && !$isNew
            && ($this->old_cataccess != $row->access || $this->oldCategoryState !== (int) ($row->published ?? 0))
        ) {
            $this->refreshCategories([(int) $row->id]);
        }

        return true;
    }

    /**
     * Update this event's index using the final database state, without replaying plugin notifications.
     *
     * @param object $row Saved event identity and access level.
     * @param bool $accessChanged Whether access changed during this event's saves.
     * @return void
     */
    private function indexSavedEvent(object $row, bool $accessChanged): void
    {
        if ($accessChanged) {
            $this->invalidateLinks([(int) $row->id]);
        }

        $this->reindex((int) $row->id);
        $this->refreshEvents($this->dependentEvents([(int) $row->id]), false);
    }

    /**
     * Method to reindex the link information for an item that has been saved.
     * This event is fired before the data is actually saved so we are going
     * to queue the item to be indexed later.
     *
     * @param   string   $context  The context of the content passed to the plugin.
     * @param   Table    $row      A Table object
     * @param   boolean  $isNew    If the content is just about to be created
     *
     * @return  boolean  True on success.
     *
     */
    public function onFinderBeforeSave($context, $row, $isNew)
    {
        // We only want to handle events here
        if ($context === 'com_jem.event' || $context === 'com_jem.editevent') {
            // Query the database for the old access level if the item isn't new
            if (!$isNew) {
                $this->checkItemAccess($row);
            }
        }
        // Check for access levels from the category
        if ($context === 'com_jem.category') {
            // Query the database for the old access level if the item isn't new
            if (!$isNew) {
                $this->checkCategoryAccess($row);
            }
        }

        return true;
    }

    /**
     * Method to update the link information for items that have been changed
     * from outside the edit screen. This is fired when the item is published,
     * unpublished, archived, or unarchived from the list view.
     *
     * @param   string   $context  The context for the content passed to the plugin.
     * @param   array    $pks      A list of primary key ids of the content that has changed state.
     * @param   integer  $value    The value of the state that the content has been changed to.
     *
     * @return  void
     *
     */
    public function onFinderChangeState($context, $pks, $value)
    {
        // Reload the final state, including all related access levels.
        $this->refreshRecords($context, $pks);
        // Handle when the plugin is disabled
        if ($context === 'com_plugins.plugin' && $value === 0) {
            $this->pluginDisable($pks);
        }
    }

    /**
     * Method to index an item. The item must be a FResult object.
     *
     * @param   Result  $item    The item to index as a Result object.
     *
     * @return  void
     *
     */
    protected function index(Result $item)
    {
        // Check if the extension is enabled
        if (ComponentHelper::isEnabled($this->extension) === false) {
            return;
        }

        // Finder can store just one view level per URL. Different restricted
        // levels cannot be combined safely by sorting their numeric IDs.
        $levels = [(int) $item->access, (int) $item->cat_access];
        if (!empty($item->event_type)) {
            $levels[] = (int) $item->type_access;
        }
        $this->addVenueLevels($levels, (int) $item->locid);
        if (!empty($item->parent_event_id)) {
            $levels[] = (int) $item->programme_access;
            $levels[] = (int) $item->programme_category_access;
            $this->addVenueLevels($levels, (int) $item->programme_venue);
            if (!empty($item->programme_type)) {
                $levels[] = (int) $item->programme_type_access;
            }

            // A programme item cannot have a wider publication window than its parent.
            foreach (['publish_start_date', 'publish_end_date'] as $field) {
                $limit = $item->{'programme_' . $field};
                if ($limit && $limit !== '0000-00-00 00:00:00') {
                    $current = $item->$field;
                    $item->$field = !$current || $current === '0000-00-00 00:00:00'
                        ? $limit
                        : ($field === 'publish_start_date' ? max($current, $limit) : min($current, $limit));
                }
            }
        }
        $restricted = array_unique(array_diff($levels, [1]));
        if ((int) $item->cat_state !== 1 || min($levels) < 1 || count($restricted) > 1) {
            $this->remove((int) $item->id);

            return;
        }

        $item->access = $restricted ? reset($restricted) : 1;

        $identity = Factory::getApplication()->getIdentity();
        $levels = $identity !== null ? $identity->getAuthorisedViewLevels() : array(1);
        JemHelper::applyAssociatedArticleEventContent($item, $levels);

        $item->slug = !empty($item->alias) ? ((int) $item->id . ':' . $item->alias) : (int) $item->id;
        $item->summary = (string) ($item->introtext ?? $item->summary ?? '');
        $item->body = (string) ($item->fulltext ?? $item->body ?? '');

        $item->setLanguage();

        // Initialize the item parameters.
        $item->params = new Registry($item->params);
        $item->metadata = new Registry($item->metadata);

        // Trigger the onContentPrepare event.
        $item->summary = Helper::prepareContent($item->summary, $item->params);
        $item->body    = Helper::prepareContent($item->body, $item->params);
        $item->summary .= ' ' . trim(implode(' ', array_filter(array($item->venue, $item->city, $item->countryname))));
        if (!empty($item->parent_event_title)) {
            $item->summary .= ' ' . Text::_('COM_JEM_PARENT_EVENT') . ': ' . $item->parent_event_title;
        }

        // Build the necessary route and path information.
        $item->url   = $this->getURL($item->id, $this->extension, $this->layout);
        $application = Factory::getApplication();
        $item->route = method_exists($application, 'getMenu')
            ? JEMHelperRoute::getEventRoute($item->slug, $item->catslug)
            : $item->url;

        // Get the menu title if it exists.
        // $title = $this->getItemMenuTitle($item->url);

        // Adjust the title if necessary.
        if (!empty($title) && $this->params->get('use_menu_title', true)) {
            $item->title = $title;
        }

        // Add the meta-author.
        $item->metaauthor = $item->metadata->get('author', '');

        // Add the meta-data processing instructions.
        $item->addInstruction(Indexer::META_CONTEXT, 'metakey');
        $item->addInstruction(Indexer::META_CONTEXT, 'metadesc');
        $item->addInstruction(Indexer::META_CONTEXT, 'author');

        // Translate the state. Events should only be published if the category is published.
        $item->state = $this->translateState($item->state, $item->cat_state);

        // Add the type taxonomy data.
        $item->addTaxonomy('Type', 'Event');

        // Add the author taxonomy data.
        if (!empty($item->author) || !empty($item->created_by_alias)) {
            $item->addTaxonomy('Author', !empty($item->created_by_alias) ? $item->created_by_alias : $item->author);
        }

        // Add the category taxonomy data.
        $item->addTaxonomy('Category', $item->category, $item->cat_state, $item->cat_access);

        // Add the language taxonomy data.
        $item->addTaxonomy('Language', $item->language);

        // Add the venue taxonomy data.
        if (!empty($item->venue)) {
            $item->addTaxonomy('Venue', $item->venue, $item->loc_published);
        }

        // Get content extras.
        Helper::getContentExtras($item);

        // Index the item.
        $this->indexer->index($item);
    }

    /**
     * Method to setup the indexer to be run.
     *
     * @return  boolean  True on success.
     *
     */
    protected function setup()
    {
        require_once JPATH_SITE . '/components/com_jem/helpers/helper.php';
        require_once JPATH_SITE . '/components/com_jem/helpers/route.php';

        return true;
    }

    /**
     * Method to get the SQL query used to retrieve the list of events.
     *
     * @param   QueryInterface|null  $sql  Optional query to extend.
     *
     * @return  QueryInterface  The event list query.
     *
     */
    protected function getListQuery($sql = null)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        // Check if we can use the supplied SQL query.
        $sql = $sql instanceof QueryInterface ? $sql : $db->createQuery();

        $sql->select('a.id, a.access, a.title, a.alias, a.article_id, a.attribs, a.dates, a.enddates, a.times, a.endtimes, a.datimage, a.image_path');
        $sql->select('a.publish_up AS publish_start_date, a.publish_down AS publish_end_date, a.start_utc AS start_date, a.end_utc AS end_date');
        $sql->select('a.created_by, a.modified, a.version');
        $sql->select(
            'CASE WHEN a.parent_event_id IS NULL OR a.parent_event_id = 0 OR pe.published = 1'
            . ' THEN a.published ELSE 0 END AS state'
        );
        $sql->select('a.parent_event_id, a.event_tree_order, a.show_in_calendar, pe.title AS parent_event_title');
        $sql->select('a.fulltext, a.introtext, a.fulltext AS body, a.introtext AS summary');
        $sql->select('l.venue, l.city, l.state as loc_state, l.url, l.street');
        $sql->select('a.locid, l.published AS loc_published');
        $eventType = 'COALESCE(NULLIF(a.type_id, 0), series.type_id)';
        $sql->select($eventType . ' AS event_type, et.access AS type_access');
        $sql->join('LEFT', '#__jem_events AS series ON series.id = a.recurrence_first_id');
        $sql->join('LEFT', '#__jem_types AS et ON et.id = ' . $eventType . ' AND et.entity = 1 AND et.published = 1');
        $sql->select('ct.name AS countryname');
        $sql->select('c.catname AS category, c.published AS cat_state, c.access AS cat_access');

        // Handle the alias CASE WHEN portion of the query
        $case_when_item_alias = ' CASE WHEN ';
        $case_when_item_alias .= $sql->charLength('a.alias');
        $case_when_item_alias .= ' THEN ';
        $a_id                 = $sql->castAs('CHAR', 'a.id');
        $case_when_item_alias .= $sql->concatenate(array($a_id, 'a.alias'), ':');
        $case_when_item_alias .= ' ELSE ';
        $case_when_item_alias .= $a_id . ' END as slug';
        $sql->select($case_when_item_alias);

        $case_when_category_alias = ' CASE WHEN ';
        $case_when_category_alias .= $sql->charLength('c.alias');
        $case_when_category_alias .= ' THEN ';
        $c_id                     = $sql->castAs('CHAR', 'c.id');
        $case_when_category_alias .= $sql->concatenate(array($c_id, 'c.alias'), ':');
        $case_when_category_alias .= ' ELSE ';
        $case_when_category_alias .= $c_id . ' END as catslug';
        $sql->select($case_when_category_alias);

        $case_when_venue_alias = ' CASE WHEN ';
        $case_when_venue_alias .= $sql->charLength('l.alias');
        $case_when_venue_alias .= ' THEN ';
        $l_id                  = $sql->castAs('CHAR', 'l.id');
        $case_when_venue_alias .= $sql->concatenate(array($l_id, 'l.alias'), ':');
        $case_when_venue_alias .= ' ELSE ';
        $case_when_venue_alias .= $l_id . ' END as venueslug';
        $sql->select($case_when_venue_alias);

        $sql->from($this->table . ' AS a');
        $sql->join('LEFT', '#__jem_venues AS l ON l.id = a.locid');
        $sql->join('LEFT', '#__jem_events AS pe ON pe.id = a.parent_event_id');
        $sql->select('pe.access AS programme_access, pc.access AS programme_category_access, pe.locid AS programme_venue');
        $sql->select('pe.publish_up AS programme_publish_start_date, pe.publish_down AS programme_publish_end_date');
        $sql->select('pe.type_id AS programme_type, pt.access AS programme_type_access');
        $sql->join('LEFT', '#__jem_types AS pt ON pt.id = pe.type_id AND pt.entity = 1 AND pt.published = 1');
        $this->joinIndexCategory($sql, 'pe', 'pc');
        $sql->join('LEFT', '#__jem_countries AS ct ON ct.iso2 = l.country');
        $this->joinIndexCategory($sql);

        return $sql;
    }

    /**
     * Pick a single published route to the event, preferring a public category.
     * With several restricted routes the lowest category ID breaks ties, never the level ID.
     * Keep the event row if none qualify so index() can remove an obsolete link.
     */
    private function joinIndexCategory(QueryInterface $sql, string $event = 'a', string $category = 'c'): void
    {
        $sql->join(
            'LEFT',
            "#__jem_categories AS $category ON $category.id = ("
            . 'SELECT cat.id FROM #__jem_cats_event_relations AS rel'
            . ' INNER JOIN #__jem_categories AS cat ON cat.id = rel.catid'
            . " WHERE rel.itemid = $event.id AND cat.published = 1 AND cat.access > 0"
            . " AND ($event.access = 1 OR cat.access = 1 OR cat.access = $event.access)"
            . ' ORDER BY CASE WHEN cat.access = 1 THEN 0 ELSE 1 END, cat.id LIMIT 1)'
        );
    }

    /** Re-evaluate the entire event, including its other categories, once per affected URL. */
    protected function refreshCategories(array $ids): void
    {
        $ids = array_filter(array_map('intval', $ids));
        if (!$ids) {
            return;
        }

        $query = $this->db->getQuery(true)
            ->select('DISTINCT itemid')
            ->from('#__jem_cats_event_relations')
            ->where('catid IN (' . implode(',', $ids) . ')');
        $events = array_map('intval', $this->db->setQuery($query)->loadColumn());

        $this->refreshEvents($events);
    }

    /** Refresh direct model writes and changes to related records. */
    public function refreshRecords($context, $ids): void
    {
        if (!in_array($context, ['com_jem.event', 'com_jem.editevent', 'com_jem.venue', 'com_jem.editvenue', 'com_jem.type'], true)) {
            return;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids))));
        if (!$ids) {
            return;
        }

        if ($context === 'com_jem.event' || $context === 'com_jem.editevent') {
            $this->refreshEvents($ids);

            return;
        }

        $field = $context === 'com_jem.type' ? 'type_id' : 'locid';
        if ($field === 'locid') {
            $this->venues = null;
            $ids = $this->includeRooms($ids);
        }
        $query = $this->db->getQuery(true)
            ->select('id')->from('#__jem_events')
            ->where($field . ' IN (' . implode(',', $ids) . ')');
        $this->refreshEvents($this->db->setQuery($query)->loadColumn());
    }

    /** @var array|null Venue topology for this indexing run. Never use the indexer's own view levels. */
    private ?array $venues = null;

    private function venueTree(): array
    {
        if ($this->venues === null) {
            $query = $this->db->getQuery(true)
                ->select('id, parent_venue_id, access, published')->from('#__jem_venues');
            $this->venues = $this->db->setQuery($query)->loadObjectList('id');
        }

        return $this->venues;
    }

    private function addVenueLevels(array &$levels, int $id): void
    {
        $seen = [];
        while ($id !== 0) {
            $venue = $this->venueTree()[$id] ?? null;
            if (!$venue || isset($seen[$id]) || (int) $venue->published !== 1) {
                $levels[] = 0;

                return;
            }

            $seen[$id] = true;
            $levels[] = (int) $venue->access;
            $id = (int) $venue->parent_venue_id;
        }
    }

    private function includeRooms(array $ids): array
    {
        $rooms = [];
        foreach ($this->venueTree() as $venue) {
            $rooms[(int) $venue->parent_venue_id][] = (int) $venue->id;
        }

        $seen = array_fill_keys($ids, true);
        for ($i = 0; $i < count($ids); ++$i) {
            foreach ($rooms[$ids[$i]] ?? [] as $room) {
                if (!isset($seen[$room])) {
                    $seen[$room] = true;
                    $ids[] = $room;
                }
            }
        }

        return $ids;
    }

    /** Include dates inheriting the series type and items inheriting programme visibility. */
    protected function dependentEvents(array $ids): array
    {
        $list = implode(',', $ids);
        $query = $this->db->getQuery(true)
            ->select('id')->from('#__jem_events')
            ->where('((type_id IS NULL OR type_id = 0) AND recurrence_first_id IN (' . $list . ')) OR parent_event_id IN (' . $list . ')');

        return $this->db->setQuery($query)->loadColumn();
    }

    private function refreshEvents(array $events, bool $includeDependents = true): void
    {
        $events = array_values(array_unique(array_filter(array_map('intval', $events))));
        if (!$events) {
            return;
        }

        if ($includeDependents) {
            $events = array_unique(array_merge($events, $this->dependentEvents($events)));
        }

        $this->invalidateLinks($events);
        foreach ($events as $id) {
            $this->reindex($id);
        }
    }

    /**
     * Hide old entries before rebuilding. Clear the signature so Finder also refreshes
     * unchanged content and a failed refresh cannot leave stale results published.
     */
    protected function invalidateLinks(array $ids): void
    {
        foreach (array_chunk($ids, 250) as $batch) {
            $urls = [];
            foreach ($batch as $id) {
                $urls[] = $this->db->quote($this->getUrl($id, $this->extension, $this->layout));
            }

            $query = $this->db->getQuery(true)
                ->update('#__finder_links')
                ->set($this->db->quoteName('state') . ' = 0')
                ->set($this->db->quoteName('access') . ' = 0')
                ->set($this->db->quoteName('md5sum') . ' = ' . $this->db->quote(''))
                ->where($this->db->quoteName('url') . ' IN (' . implode(',', $urls) . ')');
            $this->db->setQuery($query)->execute();
        }
    }

    protected function getStateQuery()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        // Check if we can use the supplied SQL query.
        $sql = $db->getQuery(true);

        // Item ID
        $sql->select('a.id');
        // Item and category published state
        $sql->select(
            'CASE WHEN a.parent_event_id IS NULL OR a.parent_event_id = 0 OR pe.published = 1'
            . ' THEN ' . $db->quoteName('a.' . $this->state_field) . ' ELSE 0 END AS state'
        );
        $sql->select('COALESCE(c.published, 0) AS cat_state');
        // Item and category access levels
        $sql->select('a.access, c.access AS cat_access');
        $sql->from($db->quoteName($this->table, 'a'));
        $sql->join('LEFT', '#__jem_events AS pe ON pe.id = a.parent_event_id');
        $this->joinIndexCategory($sql);

        return $sql;
    }

    /**
     * Method to check the existing access level for categories
     *
     * @param   object  $row  The category row object.
     *
     * @return  void
     *
     */
    protected function checkCategoryAccess($row)
    {
        $query = $this->db->getQuery(true);
        $query->select($this->db->quoteName(['access', 'published']));
        $query->from($this->db->quoteName('#__jem_categories'));
        $query->where($this->db->quoteName('id') . ' = ' . (int)$row->id);
        $this->db->setQuery($query);

        $category = $this->db->loadObject();
        $this->old_cataccess = $category->access ?? null;
        $this->oldCategoryState = (int) ($category->published ?? 0);
    }
}
