<?php

declare(strict_types=1);

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Component\ComponentRecord;
use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** #2583: real SQL restrictions and Joomla pagination; no installed site or database is changed. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventRelationshipFilterTest extends TestCase
{
    private object $db;

    /** @return void Load Joomla libraries without starting the installed application. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires local Joomla libraries and PDO SQLite.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        spl_autoload_register(static function (string $class) use ($root): void {
            if (str_starts_with($class, 'Joomla\\CMS\\')) {
                $file = $root . '/libraries/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ROOT', $root);
        define('JPATH_ADMINISTRATOR', $root . '/administrator');
    }

    /**
     * Build a real model with test application/permissions and an isolated SQL fixture.
     *
     * @param string $client FE or BE.
     * @return object Model using the production filter, count and pagination implementations.
     */
    private function model(string $client): object
    {
        if ($client === 'BE') {
            require_once JEM_TEST_ROOT . '/tests/Support/admin_search_environment.php';
            require_once JEM_TEST_ROOT . '/admin/models/events.php';
            $this->db = new AdminSearchDatabase(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']);
            Factory::$application = new AdminSearchApplication([]);
            (new ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, [
                'com_jem' => new ComponentRecord(['params' => '{}']),
            ]);
        } else {
            require_once JEM_TEST_ROOT . '/site/models/eventslist.php';
            require_once JEM_TEST_ROOT . '/site/classes/loadmorerequestpolicy.class.php';
            require_once JEM_TEST_ROOT . '/tests/Support/eventslist_loading_environment.php';
            $this->db = new EventslistLoadingDatabase(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']);
        }
        $container = new Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        $container->alias(Joomla\Database\DatabaseDriver::class, 'DatabaseDriver');
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);

        foreach ([
            'jem_events' => 'id INTEGER PRIMARY KEY, title TEXT, alias TEXT, dates TEXT DEFAULT "2026-12-01",
                enddates TEXT, parent_event_id INTEGER DEFAULT 0, recurrence_first_id INTEGER DEFAULT 0,
                recurrence_type INTEGER DEFAULT 0, series_id INTEGER DEFAULT 0, series_order INTEGER DEFAULT 0,
                inherit INTEGER DEFAULT 0, show_in_calendar INTEGER DEFAULT 0, published INTEGER DEFAULT 1,
                access INTEGER DEFAULT 1, locid INTEGER, created_by INTEGER, modified_by INTEGER,
                checked_out INTEGER, type_id INTEGER, featured INTEGER DEFAULT 0',
            'jem_event_series' => 'id INTEGER PRIMARY KEY, root_event_id INTEGER',
            'jem_venues' => 'id INTEGER, venue TEXT, city TEXT, state TEXT, country TEXT, created_by INTEGER, checked_out INTEGER',
            'users' => 'id INTEGER, name TEXT, email TEXT',
            'viewlevels' => 'id INTEGER, title TEXT',
            'jem_countries' => 'iso2 TEXT, name TEXT',
            'jem_types' => 'id INTEGER, name TEXT, entity INTEGER',
            'jem_cats_event_relations' => 'itemid INTEGER, catid INTEGER',
        ] as $name => $columns) {
            $this->db->setQuery('CREATE TABLE t_' . $name . ' (' . $columns . ')')->execute();
        }
        foreach ([
            ['id' => 1], // Independent event.
            ['id' => 2, 'recurrence_type' => 2], // Regular root.
            ['id' => 3, 'recurrence_first_id' => 2, 'inherit' => 1],
            ['id' => 4, 'recurrence_first_id' => 2, 'inherit' => 0],
            ['id' => 5, 'series_id' => 10, 'series_order' => 3], // Canonical custom root, not order 1.
            ['id' => 6, 'series_id' => 10, 'series_order' => 1, 'inherit' => 0],
            ['id' => 7, 'series_id' => 10, 'series_order' => 2, 'inherit' => 1],
            ['id' => 8, 'parent_event_id' => 1, 'show_in_calendar' => 1], // Programme child, no series.
            ['id' => 9, 'parent_event_id' => 1, 'recurrence_type' => 2], // Programme child and series root.
            ['id' => 10, 'parent_event_id' => 1, 'recurrence_first_id' => 9, 'show_in_calendar' => 1],
            ['id' => 11, 'recurrence_type' => 2, 'dates' => '2025-01-01'],
            ['id' => 12, 'recurrence_first_id' => 11],
            ['id' => 13, 'series_id' => 20, 'dates' => '2025-01-01'],
            ['id' => 14, 'series_id' => 20],
            ['id' => 15], // Disabled rule with existing children is still a root.
            ['id' => 16, 'recurrence_first_id' => 15],
            ['id' => 17, 'series_id' => 999], // Broken reference must not become an independent/root event.
            ['id' => 18, 'recurrence_first_id' => 998],
            ['id' => 19, 'recurrence_type' => 2, 'published' => 2],
            ['id' => 20, 'recurrence_type' => 2, 'published' => 0],
            ['id' => 21, 'recurrence_type' => 2, 'access' => 2],
            ['id' => 22, 'series_id' => null, 'recurrence_first_id' => null, 'recurrence_type' => null],
            ['id' => 23, 'parent_event_id' => 1, 'series_id' => 30, 'show_in_calendar' => 1],
            ['id' => 24, 'series_id' => 30, 'recurrence_type' => 2], // Stale regular rule cannot promote a custom child.
        ] as $data) {
            $data['title'] = 'Event ' . $data['id'];
            $data['locid'] = 1;
            $row = (object) array_map(static fn ($v) => $v === null ? null : (string) $v, $data);
            $this->db->insertObject('#__jem_events', $row);
        }
        $this->db->setQuery('INSERT INTO #__jem_event_series VALUES (10,5),(20,13),(30,23)')->execute();
        $this->db->setQuery('INSERT INTO #__jem_cats_event_relations VALUES (2,7),(5,7),(6,7)')->execute();

        if ($client === 'BE') {
            $model = new JemModelEvents(['dbo' => $this->db]);
            $model->getState();
            $model->setState('list.select', 'a.id');
            $model->setState('list.ordering', 'a.id');
            $model->setState('list.direction', 'ASC');
            $model->setState('filter_state', 1);
            $model->setState('filter.access', 1);
            $model->setState('filter_begin', '2026-01-01');
        } else {
            $model = new class ($this->db) extends JemModelEventslist {
                /** @param object $db Disposable SQL database. */
                public function __construct(object $db)
                {
                    $this->state = new Joomla\CMS\MVC\Model\State();
                    $this->__state_set = true;
                    $this->setDatabase($db);
                }

                /** @return object Real restrictions on a minimal event projection, avoiding display enrichment. */
                protected function getListQuery()
                {
                    $q = $this->getDatabase()->getQuery(true)->select('a.*')->from('#__jem_events as a')
                        ->where('a.published = 1')->where('a.access = 1')->where("a.dates >= '2026-01-01'")
                        ->group('a.id')->order('a.id');
                    $this->applyEventTreeFilter($q, $this->getState('filter.event_tree', 'all'));
                    JemEventRelationshipFilter::applySeries($q, $this->getState('filter.event_series', 'all'));
                    return $q;
                }

                /** @return array Rows through Joomla ListModel, without unrelated display enrichment. */
                public function getItems()
                {
                    return (new ReflectionMethod(Joomla\CMS\MVC\Model\ListModel::class, 'getItems'))->invoke($this);
                }
            };
        }
        $model->setState('list.limit', 2);
        $model->setState('list.start', 0);
        return $model;
    }

    /** @return iterable<string, array{string, string, string, array<int>}> Semantic cases for both clients. */
    public static function selections(): iterable
    {
        $cases = [
            ['all', 'all', [1,2,3,4,5,6,7,8,9,10,12,14,15,16,17,18,22,23,24]],
            ['all', 'roots', [2,5,9,15,23]],
            ['all', 'occurrences', [3,4,6,7,10,12,14,16,17,18,24]],
            ['all', 'standalone', [1,8,22]],
            ['parents_no_recurrences', 'all', [1,2,5,15,22]],
            ['parents_no_recurrences', 'roots', [2,5,15]],
            ['parents_no_recurrences', 'occurrences', []],
            ['parents_no_recurrences', 'standalone', [1,22]],
            ['children', 'roots', [9,23]],
            ['children', 'occurrences', [10]],
            ['children', 'standalone', [8]],
            ['parents', 'all', [1,2,3,4,5,6,7,12,14,15,16,17,18,22,24]],
            ['parents', 'roots', [2,5,15]],
            ['parents', 'standalone', [1,22]],
            ['children', 'all', [8,9,10,23]],
            ['calendar', 'all', [1,2,3,4,5,6,7,8,10,12,14,15,16,17,18,22,23,24]],
            ['calendar', 'occurrences', [3,4,6,7,10,12,14,16,17,18,24]],
            ['parents', 'occurrences', [3,4,6,7,12,14,16,17,18,24]],
            ['calendar', 'roots', [2,5,15,23]],
            ['calendar', 'standalone', [1,8,22]],
        ];
        foreach (['FE', 'BE'] as $client) {
            foreach ($cases as [$tree, $series, $ids]) {
                yield "$client $tree $series" => [$client, $tree, $series, $ids];
            }
        }
    }

    /** @return void Rows, totals, numbered pages and incremental loads agree; no writes occur. */
    #[DataProvider('selections')]
    public function testFiltersAndPages(string $client, string $tree, string $series, array $expected): void
    {
        $model = $this->model($client);
        $before = $this->db->setQuery('SELECT * FROM #__jem_events ORDER BY id')->loadAssocList();
        $model->setState('filter.event_tree', $tree);
        $model->setState('filter.event_series', $series);
        $query = (new ReflectionMethod($model, 'getListQuery'))->invoke($model);
        self::assertSame($expected, array_map('intval', $this->db->setQuery($query)->loadColumn()));
        self::assertSame(count($expected), $model->getTotal());
        $items = (new ReflectionMethod(Joomla\CMS\MVC\Model\ListModel::class, 'getItems'))->invoke($model);
        self::assertSame(array_slice($expected, 0, 2), array_map('intval', array_column($items, 'id')));
        if (count($expected) > 2) {
            $model->setState('list.start', 2);
            $items = (new ReflectionMethod(Joomla\CMS\MVC\Model\ListModel::class, 'getItems'))->invoke($model);
            self::assertSame(array_slice($expected, 2, 2), array_map('intval', array_column($items, 'id')));
        }
        if ($client === 'FE') {
            $offset = max(0, count($expected) - 1);
            $page = $model->getEventsAjax($offset, 2);
            self::assertSame(array_slice($expected, $offset, 2), array_map('intval', array_column($page['items'], 'id')));
            self::assertFalse($page['hasMore']);
            self::assertNull($page['nextOffset']);
        }
        $model->setState('filter.event_tree', 'all');
        $model->setState('filter.event_series', 'standalone');
        self::assertSame(3, $model->getTotal(), 'Changing modes must not reuse cached totals.');
        self::assertSame($before, $this->db->setQuery('SELECT * FROM #__jem_events ORDER BY id')->loadAssocList());
    }

    /** @return void Backend retains combined filters and can explicitly include historical roots. */
    public function testBackendPublicationDatesAndCategoryAreNotOverridden(): void
    {
        $model = $this->model('BE');
        $model->setState('filter.event_series', 'roots');
        $model->setState('filter_begin', '');
        $ids = function () use ($model): array {
            return array_map('intval', $this->db->setQuery((new ReflectionMethod($model, 'getListQuery'))->invoke($model))->loadColumn());
        };
        self::assertSame([2,5,9,11,13,15,23], $ids());
        $model->setState('filter_state', 2);
        self::assertSame([19], $ids());
        $model->setState('filter_state', 0);
        self::assertSame([20], $ids());
        $model->setState('filter_state', 1);
        $model->setState('filter.access', 2);
        self::assertSame([21], $ids());
        $model->setState('filter.access', 1);
        $model->setState('filter_category_id', 7);
        self::assertSame([2,5], $ids());
        $model->setState('filter_venue_id', 99);
        self::assertSame([], $ids());
    }

    /** @return void Nested Search Tools state, pagination, Clear and legacy links remain compatible. */
    public function testBackendRequestStateValidationAndClear(): void
    {
        $this->model('BE');
        foreach (['flat', 'nested'] as $format) {
            $request = $format === 'flat'
                ? ['filter_event_tree' => 'parents_no_recurrences', 'filter_event_series' => 'roots']
                : ['filter' => ['event_tree' => 'parents_no_recurrences', 'event_series' => 'roots']];
            Factory::$application = new AdminSearchApplication($request + ['limitstart' => 10]);
            $model = new JemModelEvents(['dbo' => $this->db]);
            self::assertSame('roots', $model->getState('filter.event_series'));
            self::assertSame('parents_no_recurrences', $model->getState('filter.event_tree'));
            self::assertSame(0, $model->getState('list.start'));
            Factory::$application->setRequest([]);
            $next = new JemModelEvents(['dbo' => $this->db]);
            self::assertSame('roots', $next->getState('filter.event_series'));
            Factory::$application->setRequest(['filter' => ['event_tree' => '', 'event_series' => '']]);
            $clear = new JemModelEvents(['dbo' => $this->db]);
            self::assertSame('all', $clear->getState('filter.event_series'));
            self::assertSame('all', $clear->getState('filter.event_tree'));
        }
        foreach ([['roots'], "roots' OR 1=1 --", 'unsupported'] as $invalid) {
            Factory::$application = new AdminSearchApplication(['filter' => ['event_tree' => $invalid, 'event_series' => $invalid]]);
            $model = new JemModelEvents(['dbo' => $this->db]);
            self::assertSame('all', $model->getState('filter.event_series'));
            self::assertSame('all', $model->getState('filter.event_tree'));
        }
    }

    /** @return void Hidden filters cannot be bypassed; editable state is isolated and Clear restores defaults. */
    public function testFrontendMenuPolicy(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/eventslistmenupolicy.class.php';
        require_once JEM_TEST_ROOT . '/site/classes/filterinput.class.php';
        $app = new class {
            public object $input;
            public array $session = [];
            public function getUserState($key, $default = null) { return $this->session[$key] ?? $default; }
            public function setUserState($key, $value) { $this->session[$key] = $value; }
        };
        $params = new Joomla\Registry\Registry(['event_series_mode' => 'roots']);
        $app->input = new Joomla\Input\Input(['filter_event_series' => 'all']);
        self::assertSame('roots', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        self::assertSame([], $app->session);
        $params->set('show_event_series_filter', 1);
        $app->input->set('limitstart', 20);
        self::assertSame('all', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        self::assertSame(0, $app->input->getInt('limitstart'));
        $app->input = new Joomla\Input\Input();
        self::assertSame('all', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        self::assertSame('roots', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:43'));
        $params->set('show_event_series_filter', 0);
        self::assertSame('roots', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        $params->set('show_event_series_filter', 1);
        $params->set('event_series_mode', 'standalone');
        self::assertSame('standalone', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        $app->input = new Joomla\Input\Input(['filter' => ['event_series' => 'occurrences']]);
        self::assertSame('occurrences', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        $app->input = new Joomla\Input\Input(['filter_event_series' => 'standalone']);
        self::assertSame('standalone', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        foreach ([['all'], "all' OR 1=1 --", 'unsupported'] as $invalid) {
            $app->input = new Joomla\Input\Input(['filter_event_series' => $invalid]);
            self::assertSame('standalone', JemEventslistMenuPolicy::resolveEventSeries($app, $params, '0:42'));
        }
    }

    /** @return void XML defaults preserve old behaviour and all new options have English translations. */
    public function testFormDefinitionsAndModelWiring(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/eventrelationshipfilter.class.php';
        $site = simplexml_load_file(JEM_TEST_ROOT . '/site/views/eventslist/tmpl/default.xml');
        $admin = simplexml_load_file(JEM_TEST_ROOT . '/admin/models/forms/filter_events.xml');
        self::assertSame('0', (string) $site->xpath('//field[@name="show_event_series_filter"]')[0]['default']);
        foreach ([[$site, 'event_series_mode'], [$admin, 'event_series']] as [$xml, $name]) {
            $field = $xml->xpath('//field[@name="' . $name . '"]')[0];
            self::assertSame('all', (string) $field['default']);
            $values = [];
            foreach ($field->option as $option) {
                $values[(string) $option['value']] = (string) $option;
            }
            self::assertSame(JemEventRelationshipFilter::seriesOptions(), $values);
        }
        self::assertSame('all', (string) $admin->xpath('//field[@name="event_tree"]')[0]['default']);
        foreach (['admin', 'site'] as $client) {
            $ini = parse_ini_file(JEM_TEST_ROOT . '/' . $client . '/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW);
            foreach (array_merge(JemEventRelationshipFilter::treeOptions(), JemEventRelationshipFilter::seriesOptions()) as $key) {
                self::assertArrayHasKey($key, $ini);
            }
        }
        $source = file_get_contents(JEM_TEST_ROOT . '/site/models/eventslist.php');
        self::assertStringContainsString("JemEventRelationshipFilter::applySeries($" . "query, $" . "this->getState('filter.event_series', 'all'))", $source);
        self::assertStringContainsString('JemEventslistMenuPolicy::resolveEventSeries', $source);
    }
}
