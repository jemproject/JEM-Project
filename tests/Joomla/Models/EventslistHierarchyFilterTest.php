<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Menu policy and SQL relationships; fixtures never write to the installed Joomla database. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventslistHierarchyFilterTest extends TestCase
{
    private object $db;
    private object $model;

    /** @return void Load current model code and create an in-memory event hierarchy. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires local Joomla libraries and pdo_sqlite.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        spl_autoload_register(static function (string $class) use ($root): void {
            if (str_starts_with($class, 'Joomla\\CMS\\')) {
                $path = $root . '/libraries/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ROOT', $root);
        define('JPATH_ADMINISTRATOR', $root . '/administrator');
        require_once JEM_TEST_ROOT . '/site/models/eventslist.php';
        require_once JEM_TEST_ROOT . '/tests/Support/eventslist_loading_environment.php';
        require_once JEM_TEST_ROOT . '/site/classes/loadmorerequestpolicy.class.php';
        $this->db = new EventslistLoadingDatabase(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']);
        $container = new Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        (new ReflectionProperty(Joomla\CMS\Factory::class, 'container'))->setValue(null, $container);
        $this->model = new class ($this->db) extends JemModelEventslist {
            /** @param object $db Disposable database. */
            public function __construct(object $db)
            {
                $this->state = new Joomla\CMS\MVC\Model\State();
                $this->__state_set = true;
                $this->setDatabase($db);
                $this->setState('list.limit', 2);
                $this->setState('list.start', 0);
            }

            /** @return object Minimal event query using the production hierarchy conditions. */
            protected function getListQuery()
            {
                $query = $this->getDatabase()->getQuery(true)->select('a.*')->from('#__jem_events as a')
                    ->where('a.published = 1')->where('a.access = 1')->where("a.dates >= '2026-01-01'")
                    ->group('a.id')->order('a.id');
                $this->applyEventTreeFilter($query, $this->getState('filter.event_tree', 'calendar'));

                return $query;
            }

            /** @return array Load rows through Joomla; display enrichment is outside this fixture. */
            public function getItems()
            {
                return (new ReflectionMethod(Joomla\CMS\MVC\Model\ListModel::class, 'getItems'))->invoke($this);
            }
        };
        $this->db->setQuery('CREATE TABLE t_jem_events (
            id INTEGER PRIMARY KEY, parent_event_id INTEGER DEFAULT 0, recurrence_first_id INTEGER DEFAULT 0,
            show_in_calendar INTEGER DEFAULT 0, inherit INTEGER DEFAULT 0, recurrence_type INTEGER DEFAULT 0,
            series_id INTEGER DEFAULT 0,
            published INTEGER DEFAULT 1, access INTEGER DEFAULT 1, dates TEXT DEFAULT "2026-11-19"
        )')->execute();
        $this->db->setQuery('CREATE TABLE t_jem_event_series (id INTEGER PRIMARY KEY, root_event_id INTEGER)')->execute();
        foreach ([
            ['id' => 1], // Independent event.
            ['id' => 2, 'recurrence_type' => 2], // Series root: must not be removed merely because it recurs.
            ['id' => 3, 'recurrence_first_id' => 2, 'inherit' => 1],
            ['id' => 4, 'recurrence_first_id' => 2, 'inherit' => 0], // Personalised child still belongs to the series.
            ['id' => 5, 'parent_event_id' => 1, 'show_in_calendar' => 1],
            ['id' => 6, 'parent_event_id' => 1],
            ['id' => 7, 'parent_event_id' => 1, 'recurrence_first_id' => 2, 'show_in_calendar' => 1],
            ['id' => 8], // Detached from both relationships.
            ['id' => 9, 'published' => 0],
            ['id' => 10, 'published' => 2],
            ['id' => 11, 'access' => 2],
            ['id' => 12, 'dates' => '2025-01-01', 'recurrence_type' => 2],
            ['id' => 13, 'recurrence_first_id' => 12], // Do not substitute a future child for a filtered-out root.
            ['id' => 14, 'parent_event_id' => null, 'recurrence_first_id' => null],
        ] as $event) {
            $row = (object) array_map(static fn ($value) => $value === null ? null : (string) $value, $event);
            $this->db->insertObject('#__jem_events', $row);
        }
    }

    /** @return iterable<string, array{string, array<int>}> Old behaviours and the new combined restriction. */
    public static function hierarchyModes(): iterable
    {
        yield 'calendar' => ['calendar', [1, 2, 3, 4, 5, 7, 8, 13, 14]];
        yield 'parents retains recurrences' => ['parents', [1, 2, 3, 4, 8, 13, 14]];
        yield 'parents without recurrences' => ['parents_no_recurrences', [1, 2, 8, 14]];
        yield 'programme only' => ['children', [5, 6, 7]];
        yield 'all relationships' => ['all', [1, 2, 3, 4, 5, 6, 7, 8, 13, 14]];
        yield 'legacy invalid fallback' => ['unsupported', [1, 2, 3, 4, 5, 7, 8, 13, 14]];
    }

    /** @return void SQL rows, totals, pages and AJAX must agree on the selected relationships. */
    #[DataProvider('hierarchyModes')]
    public function testRelationsCountsPaginationAndLoadMore(string $mode, array $expected): void
    {
        $this->model->setState('filter.event_tree', $mode);
        self::assertSame(count($expected), $this->model->getTotal());
        self::assertSame(array_slice($expected, 0, 2), array_map('intval', array_column($this->model->getItems(), 'id')));
        $this->model->setState('list.start', 2);
        self::assertSame(array_slice($expected, 2, 2), array_map('intval', array_column($this->model->getItems(), 'id')));
        $page = $this->model->getEventsAjax(0, 2);
        self::assertSame(array_slice($expected, 0, 2), array_map('intval', array_column($page['items'], 'id')));
        self::assertSame(count($expected) > 2, $page['hasMore']);
        self::assertSame(2, $this->model->getState('list.start'));
        $this->model->setState('list.start', 0);
        $this->model->setState('list.limit', 0);
        self::assertSame($expected, array_map('intval', array_column($this->model->getItems(), 'id')));
        $last = $this->model->getEventsAjax(count($expected) - 1, 2);
        self::assertFalse($last['hasMore']);
        self::assertNull($last['nextOffset']);
    }

    /** @return object Application fixture with real Joomla Input and isolated session state. */
    private function application(): object
    {
        return new class {
            public object $input;
            public array $session = [];

            public function __construct()
            {
                $this->input = new Joomla\Input\Input();
            }

            public function getUserState($key, $default = null)
            {
                return $this->session[$key] ?? $default;
            }

            public function setUserState($key, $value)
            {
                $this->session[$key] = $value;
            }
        };
    }

    /** @return void Hidden defaults ignore submitted and previously saved selections. */
    public function testHiddenAndVisibleDefaultsAndMenuIsolation(): void
    {
        $app = $this->application();
        $params = new Joomla\Registry\Registry(['event_tree_mode' => 'parents_no_recurrences']);
        $app->input->set('filter_event_tree', 'all');
        self::assertSame('parents_no_recurrences', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
        self::assertSame([], $app->session);
        $params->set('show_event_tree_filter', 1);
        $app->input->set('limitstart', 20);
        self::assertSame('all', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
        self::assertSame(0, $app->input->getInt('limitstart'));
        $app->input = new Joomla\Input\Input(); // Pagination/AJAX has no explicit filter value.
        self::assertSame('all', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
        self::assertSame('parents_no_recurrences', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:43'));
        $params->set('show_event_tree_filter', 0);
        self::assertSame('parents_no_recurrences', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
        $params->set('show_event_tree_filter', 1);
        $params->set('event_tree_mode', 'children');
        self::assertSame('children', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
    }

    /** @return void Unsupported request/state values cannot inject SQL or remove the menu default. */
    public function testMalformedValuesAndClearToDefault(): void
    {
        $app = $this->application();
        $params = new Joomla\Registry\Registry(['show_event_tree_filter' => 1, 'event_tree_mode' => 'parents_no_recurrences']);
        foreach (['bogus', "all' OR 1=1 --", ['all'], ''] as $invalid) {
            $app->input = new Joomla\Input\Input(['filter_event_tree' => $invalid]);
            self::assertSame('parents_no_recurrences', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
        }
        $app->input->set('filter_event_tree', 'children');
        self::assertSame('children', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
        $app->input->set('filter_event_tree', 'parents_no_recurrences'); // Clear submits the configured default.
        self::assertSame('parents_no_recurrences', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
        $params->set('event_tree_mode', ['all']);
        $app->input = new Joomla\Input\Input();
        self::assertSame('calendar', JemEventslistMenuPolicy::resolveEventTree($app, $params, '0:42'));
    }

    /** @return void Changing modes on the same model cannot reuse stale rows or totals. */
    public function testCacheSeparatesHierarchyModes(): void
    {
        $this->model->setState('filter.event_tree', 'all');
        self::assertSame(10, $this->model->getTotal());
        $this->model->setState('filter.event_tree', 'parents_no_recurrences');
        self::assertSame(4, $this->model->getTotal());
        $this->model->setState('filter.event_tree', 'children');
        self::assertSame([5, 6], array_map('intval', array_column($this->model->getItems(), 'id')));
    }

    /** @return void A clamped normal page must not become the cached final AJAX block. */
    public function testNumberedPageAndIncrementalOffsetsHaveSeparateCaches(): void
    {
        $this->model->setState('filter.event_tree', 'children');
        $this->model->setState('list.limit', 3);
        $this->model->setState('list.start', 2);
        self::assertSame([5, 6, 7], array_map('intval', array_column($this->model->getItems(), 'id')));
        $last = $this->model->getEventsAjax(2, 2);
        self::assertSame([7], array_map('intval', array_column($last['items'], 'id')));
        self::assertFalse($last['hasMore']);
        self::assertSame(0, $this->model->getStart());
    }

    /** @return void The menu exposes visibility separately and retains the existing default/values. */
    public function testMenuDefinitionAndTranslations(): void
    {
        $xml = simplexml_load_file(JEM_TEST_ROOT . '/site/views/eventslist/tmpl/default.xml');
        $visibility = $xml->xpath('//fieldset[@name="filters"]/field[@name="show_event_tree_filter"]');
        self::assertCount(1, $visibility);
        self::assertSame('0', (string) $visibility[0]['default']);
        $field = $xml->xpath('//field[@name="event_tree_mode"]')[0];
        self::assertSame('calendar', (string) $field['default']);
        $options = [];
        foreach ($field->option as $option) {
            $options[(string) $option['value']] = (string) $option;
        }
        self::assertSame(JemEventslistMenuPolicy::eventTreeOptions(), $options);
        foreach (['admin', 'site'] as $client) {
            $ini = parse_ini_file(JEM_TEST_ROOT . '/' . $client . '/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW);
            foreach ($options as $key) {
                self::assertArrayHasKey($key, $ini);
            }
        }
    }
}
