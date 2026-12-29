<?php

declare(strict_types=1);

use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\Component\Finder\Administrator\Indexer\Result;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the actual JEM plugin and native Joomla Finder/console classes without DB writes. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FinderCliContextTest extends TestCase
{
    private plgFinderJEM $plugin;
    private FinderContextRecorder $recorder;

    /** @return void Load native classes and isolate external plugin/index side effects. */
    protected function setUp(): void
    {
        $root = getenv('JEM_TEST_JOOMLA_ROOT');
        if (!$root || !is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to a Joomla 5 or 6 installation.');
        }

        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4(
            'Joomla\\Component\\Finder\\Administrator\\',
            $root . '/administrator/components/com_finder/src'
        );
        require_once JEM_TEST_ROOT . '/tests/Support/finder_context_environment.php';

        $this->plugin = (new ReflectionClass(plgFinderJEM::class))->newInstanceWithoutConstructor();
        $this->recorder = new FinderContextRecorder();
        (new ReflectionProperty($this->plugin, 'indexer'))->setValue($this->plugin, $this->recorder);
        (new ReflectionProperty($this->plugin, 'params'))->setValue($this->plugin, new Registry());
    }

    /** @return iterable<string, array{bool, ?array<int>}> CLI and web identity combinations. */
    public static function contexts(): iterable
    {
        yield 'CLI without identity' => [false, null];
        yield 'CLI with guest identity' => [false, [1]];
        yield 'CLI with explicit view levels' => [false, [1, 2, 7]];
        yield 'web without identity' => [true, null];
        yield 'web with guest identity' => [true, [1]];
        yield 'web with explicit view levels' => [true, [1, 2, 7]];
    }

    /**
     * Retain web routing and identity levels while allowing an uninitialised CLI user.
     * @param bool $web Whether the application offers a web menu.
     * @param array<int>|null $levels Explicit user levels, or no current identity.
     * @return void
     */
    #[DataProvider('contexts')]
    public function testIndexHandlesApplicationContext(bool $web, ?array $levels): void
    {
        $identity = $levels === null ? null : new FinderContextUser($levels);
        if ($web) {
            $application = new FinderContextWebApplication($identity);
        } else {
            $application = (new ReflectionClass(ConsoleApplication::class))->newInstanceWithoutConstructor();
            if ($identity !== null) {
                $application->loadIdentity($identity);
            }
        }
        Factory::$application = $application;
        $item = $this->event();

        (new ReflectionMethod($this->plugin, 'index'))->invoke($this->plugin, $item);

        self::assertSame([$item], $this->recorder->items);
        self::assertSame($levels ?? [1], JemHelper::$levels);
        self::assertSame($identity, $application->getIdentity(), 'Indexing must not replace the identity.');
        self::assertSame('index.php?option=com_jem&view=event&id=42', $item->url);
        self::assertSame(3, $item->access, 'The event access level must remain unchanged.');
        self::assertSame(1, $item->cat_access);
        self::assertSame(1, $item->state);
        self::assertSame('en-GB', $item->language);
        self::assertSame('CLI probe', $item->title);

        if ($web) {
            self::assertSame([['42:cli-probe', '7:demo']], JEMHelperRoute::$calls);
            self::assertSame(['site'], $application->menuCalls);
            self::assertSame(
                'index.php?option=com_jem&view=event&id=42:cli-probe&catid=7:demo&Itemid=99',
                $item->route
            );
        } else {
            self::assertFalse(method_exists($application, 'getMenu'));
            self::assertSame([], JEMHelperRoute::$calls);
            self::assertSame($item->url, $item->route);
        }
    }

    /** @return void Preserve caller filters without connecting to a database or writing the index. */
    public function testListQueryPreservesSuppliedFiltersAndCreatesFreshDefaults(): void
    {
        $db = new class ([]) extends \Joomla\Database\Mysqli\MysqliDriver {
            public function connect()
            {
                throw new LogicException('Finder query construction must stay offline.');
            }

            public function escape($text, $extra = false)
            {
                return addslashes($text);
            }
        };
        $container = new \Joomla\DI\Container();
        $container->set('DatabaseDriver', $db, true);
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);

        $method = new ReflectionMethod($this->plugin, 'getListQuery');
        $filtered = $db->createQuery()->where('a.id = 999');
        $result = $method->invoke($this->plugin, $filtered);

        self::assertSame($filtered, $result);
        self::assertStringContainsString('a.id = 999', (string) $result);
        self::assertStringContainsString('#__jem_events AS a', (string) $result);

        $default = $method->invoke($this->plugin);
        self::assertInstanceOf(\Joomla\Database\QueryInterface::class, $default);
        self::assertNotSame($filtered, $default);
        self::assertStringContainsString('#__jem_events AS a', (string) $default);
        self::assertStringNotContainsString('a.id = 999', (string) $default);
    }

    /** @return void Keep the early exit for disabled JEM, without consulting an application. */
    public function testDisabledComponentDoesNotIndex(): void
    {
        ComponentHelper::$enabled = false;
        Factory::$application = null;
        (new ReflectionMethod($this->plugin, 'index'))->invoke($this->plugin, $this->event());

        self::assertSame([], $this->recorder->items);
        self::assertSame([], JemHelper::$levels);
        self::assertSame([], JEMHelperRoute::$calls);
    }

    /** @return void Exercise full and incremental indexing on isolated MariaDB tables. */
    public function testIndexAndCategoryUpdatesUseOnePublishedRoute(): void
    {
        $root = getenv('JEM_TEST_JOOMLA_ROOT');
        if (!is_file($root . '/configuration.php')) {
            self::markTestSkipped('Requires a local Joomla configuration for MariaDB temporary tables.');
        }
        require_once $root . '/configuration.php';
        $config = new JConfig();
        $db = new \Joomla\Database\Mysqli\MysqliDriver([
            'host' => $config->host, 'user' => $config->user, 'password' => $config->password,
            'database' => $config->db, 'prefix' => 'jem_visibility_' . bin2hex(random_bytes(6)) . '_',
        ]);
        $container = new \Joomla\DI\Container();
        $container->set('DatabaseDriver', $db, true);
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        Factory::$application = new FinderContextWebApplication(new FinderContextUser([1, 2, 7]));
        Factory::$language = new class {
            public function _($key, ...$options): string
            {
                return $key;
            }
        };

        foreach ([
            'CREATE TEMPORARY TABLE #__jem_events (id INT PRIMARY KEY, access INT, published INT, title TEXT,
                alias TEXT, article_id INT, attribs TEXT, dates DATE, enddates DATE, times TIME, endtimes TIME,
                datimage TEXT, image_path TEXT, publish_up DATETIME, publish_down DATETIME, start_utc DATETIME,
                end_utc DATETIME, created_by INT, modified DATETIME, version INT, parent_event_id INT,
                event_tree_order INT, show_in_calendar INT, ' . $db->quoteName('fulltext') . ' TEXT, introtext TEXT, locid INT, type_id INT, recurrence_first_id INT)',
            'CREATE TEMPORARY TABLE #__jem_venues (id INT, venue TEXT, alias TEXT, city TEXT, state TEXT,
                url TEXT, street TEXT, published INT, country TEXT, access INT, parent_venue_id INT)',
            'CREATE TEMPORARY TABLE #__jem_types (id INT, entity INT, published INT, access INT)',
            'CREATE TEMPORARY TABLE #__jem_countries (iso2 TEXT, name TEXT)',
            'CREATE TEMPORARY TABLE #__jem_cats_event_relations (itemid INT, catid INT)',
            'CREATE TEMPORARY TABLE #__jem_categories (id INT PRIMARY KEY, published INT, access INT, catname TEXT, alias TEXT)',
            'CREATE TEMPORARY TABLE #__finder_links (url VARCHAR(255), state INT, access INT, md5sum VARCHAR(32))',
            "INSERT INTO #__jem_events (id,access,published,title,alias) VALUES (42,7,1,'Example','example')",
            "INSERT INTO #__jem_categories VALUES (9,1,1,'General','general'),(2,1,2,'Members','members')",
            'INSERT INTO #__jem_cats_event_relations VALUES (42,9)',
            "INSERT INTO #__finder_links VALUES ('index.php?option=com_jem&view=event&id=42',1,1,'old'),('other',1,1,'keep')",
        ] as $sql) {
            $db->setQuery($sql)->execute();
        }

        $plugin = new class ($db, $this->recorder) extends plgFinderJEM {
            public array $removed = [];

            public function __construct($db, $recorder)
            {
                $this->db = $db;
                $this->indexer = $recorder;
                $this->params = new Registry();
            }

            public function snapshot(): array
            {
                return $this->db->setQuery($this->getStateQuery())->loadObjectList();
            }

            public function reindex($id)
            {
                $item = $this->getItem($id);
                $item->language = 'en-GB';
                $item->metadata = '{}';
                $item->params = '{}';
                $this->index($item);
            }

            protected function remove($id, $removeTaxonomies = true)
            {
                $this->removed[] = (int) $id;

                return true;
            }
        };

        $category = (object) ['id' => 9, 'access' => 1, 'published' => 1];
        $plugin->onFinderCategoryChangeState('com_content', [9], 0);
        self::assertSame([], $this->recorder->items);
        foreach ([7, 1] as $level) {
            $plugin->onFinderBeforeSave('com_jem.category', $category, false);
            $category->access = $level;
            $db->setQuery('UPDATE #__jem_categories SET access = ' . $level . ' WHERE id = 9')->execute();
            $plugin->onFinderAfterSave('com_jem.category', $category, false);
            self::assertSame(7, (int) $plugin->snapshot()[0]->access);
            self::assertSame(7, array_pop($this->recorder->items)->access);
        }
        self::assertSame(['', 'keep'], $db->setQuery('SELECT md5sum FROM #__finder_links ORDER BY state')->loadColumn());

        $db->setQuery('UPDATE #__jem_events SET access = 1')->execute();
        self::assertSame(
            [0, 1],
            array_map('intval', $db->setQuery('SELECT access FROM #__finder_links ORDER BY state')->loadColumn())
        );
        $db->setQuery('UPDATE #__jem_categories SET access = 7 WHERE id = 9')->execute();
        $plugin->reindex(42);
        self::assertSame(7, array_pop($this->recorder->items)->access);
        $db->setQuery('UPDATE #__jem_categories SET published = 0 WHERE id = 9')->execute();
        $plugin->onFinderCategoryChangeState('com_jem', [9], 0);
        self::assertSame([42], $plugin->removed);
        self::assertSame([], $this->recorder->items);

        $db->setQuery('UPDATE #__jem_categories SET published = 1 WHERE id = 9')->execute();
        $plugin->onFinderCategoryChangeState('com_jem', [9], 1);
        self::assertSame(7, array_pop($this->recorder->items)->access);

        $db->setQuery('UPDATE #__jem_events SET access = 2')->execute();
        $plugin->reindex(42);
        self::assertSame([42, 42], $plugin->removed);
        self::assertSame([], $this->recorder->items);

        $db->setQuery('INSERT INTO #__jem_cats_event_relations VALUES (42,2)')->execute();
        self::assertCount(1, $plugin->snapshot());
        $plugin->onFinderCategoryChangeState('com_jem', [2, 9], 1);
        self::assertCount(1, $this->recorder->items);
        self::assertSame(2, array_pop($this->recorder->items)->access);

        $db->setQuery('UPDATE #__jem_events SET access = 1')->execute();
        $db->setQuery('UPDATE #__jem_categories SET access = 1 WHERE id = 9')->execute();
        $plugin->reindex(42);
        self::assertSame(1, array_pop($this->recorder->items)->access);

        // Editing a category in the form must also switch to the remaining published category.
        $plugin->onFinderBeforeSave('com_jem.category', $category, false);
        $category->published = -2;
        $db->setQuery('UPDATE #__jem_categories SET published = -2 WHERE id = 9')->execute();
        $plugin->onFinderAfterSave('com_jem.category', $category, false);
        self::assertSame(2, array_pop($this->recorder->items)->access);
        $plugin->onFinderBeforeSave('com_jem.category', $category, false);
        $plugin->onFinderAfterSave('com_jem.category', $category, false);
        self::assertSame([], $this->recorder->items);

        $db->setQuery('DELETE FROM #__jem_cats_event_relations')->execute();
        $plugin->reindex(42);
        self::assertSame([42, 42, 42], $plugin->removed);
        self::assertSame([], $this->recorder->items);

        $plugin->removed = [];
        $db->setQuery('INSERT INTO #__jem_cats_event_relations VALUES (42,9)')->execute();
        $db->setQuery('UPDATE #__jem_categories SET published = 1, access = 1')->execute();
        $db->setQuery('INSERT INTO #__jem_venues (id, published, access) VALUES (10,1,7),(11,1,1)')->execute();
        $db->setQuery('INSERT INTO #__jem_types VALUES (20,1,1,1)')->execute();
        $db->setQuery('UPDATE #__jem_events SET locid = 10, type_id = 20')->execute();
        $plugin->reindex(42);
        self::assertSame(7, array_pop($this->recorder->items)->access);

        $db->setQuery('UPDATE #__jem_types SET access = 2')->execute();
        $plugin->onFinderAfterSave('com_jem.type', (object) ['id' => 20], false);
        self::assertSame([42], $plugin->removed);
        self::assertSame([], $this->recorder->items);
        $db->setQuery('UPDATE #__jem_venues SET access = 1 WHERE id = 10')->execute();
        $plugin->onFinderAfterSave('com_jem.venue', (object) ['id' => 10], false);
        self::assertSame(2, array_pop($this->recorder->items)->access);
        $db->setQuery('UPDATE #__jem_types SET published = 0')->execute();
        $plugin->onFinderChangeState('com_jem.type', [20], 0);
        self::assertSame([42, 42], $plugin->removed);

        $db->setQuery('UPDATE #__jem_events SET published = 0, type_id = NULL')->execute();
        $plugin->refreshRecords('com_jem.event', [42, 42]);
        self::assertSame(0, (int) array_pop($this->recorder->items)->state);
        self::assertSame([], $this->recorder->items);
        $db->setQuery('UPDATE #__jem_events SET published = 1, access = 7')->execute();
        $plugin->refreshRecords('com_jem.event', [42]);
        self::assertSame(7, array_pop($this->recorder->items)->access);

        $db->setQuery('UPDATE #__jem_events SET access = 1')->execute();
        $db->setQuery('UPDATE #__jem_venues SET parent_venue_id = 11 WHERE id = 10')->execute();
        $db->setQuery('UPDATE #__jem_venues SET access = 2 WHERE id = 11')->execute();
        $plugin->refreshRecords('com_jem.venue', [11]);
        self::assertSame(2, array_pop($this->recorder->items)->access);
        $db->setQuery('UPDATE #__jem_venues SET published = 0 WHERE id = 11')->execute();
        $plugin->onFinderChangeState('com_jem.venue', [11], 0);
        self::assertSame([42, 42, 42], $plugin->removed);
        $db->setQuery('UPDATE #__jem_venues SET published = 1, access = 1 WHERE id = 11')->execute();
        $plugin->onFinderChangeState('com_jem.venue', [11], 1);
        self::assertSame(1, array_pop($this->recorder->items)->access);

        $db->setQuery("INSERT INTO #__jem_events (id,access,published,title,alias) VALUES (43,7,1,'Parent','parent')")->execute();
        $db->setQuery('INSERT INTO #__jem_cats_event_relations VALUES (43,9)')->execute();
        $db->setQuery('UPDATE #__jem_events SET parent_event_id = 43 WHERE id = 42')->execute();
        $plugin->reindex(42);
        self::assertSame(7, array_pop($this->recorder->items)->access);
        $db->setQuery('UPDATE #__jem_events SET access = 2 WHERE id = 43')->execute();
        $plugin->onFinderAfterSave('com_jem.event', (object) ['id' => 43, 'access' => 2], false);
        self::assertSame([43, 42], array_map(static fn ($row) => (int) $row->id, $this->recorder->items));
        self::assertSame([2, 2], array_map(static fn ($row) => $row->access, $this->recorder->items));
        $this->recorder->items = [];
    }

    /** @return Result A published event with restricted access, alias and category context. */
    private function event(): Result
    {
        $item = new Result();
        foreach ([
            'id' => 42, 'alias' => 'cli-probe', 'title' => 'CLI probe', 'article_id' => 0,
            'introtext' => 'Introduction', 'fulltext' => 'Body', 'params' => '{}', 'metadata' => '{}',
            'venue' => '', 'city' => '', 'countryname' => '', 'catslug' => '7:demo',
            'state' => 1, 'cat_state' => 1, 'cat_access' => 1, 'access' => 3,
            'category' => 'Demo', 'language' => 'en-GB',
        ] as $key => $value) {
            $item->$key = $value;
        }

        return $item;
    }
}
