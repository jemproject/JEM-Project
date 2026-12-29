<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** #2391: exercise both controller/model paths without changing an installed site. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FrontendPublicationResultTest extends TestCase
{
    private PublicationDatabase $db;
    private PublicationApplication $app;

    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires JEM_TEST_JOOMLA_ROOT and pdo_sqlite; no installed site is changed.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        if (!in_array('jemrecurrence', stream_get_wrappers(), true)) {
                stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        }
        if (!defined('JPATH_SITE')) {
                define('JPATH_SITE', 'jemrecurrence://site');
        }


        spl_autoload_register(static function (string $class) use ($root): void {
            $prefix = 'Joomla\\CMS\\';
            if (str_starts_with($class, $prefix)) {
                $path = $root . '/libraries/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        foreach (['myevents', 'myvenues'] as $view) {
            require_once JEM_TEST_ROOT . '/site/models/' . $view . '.php';
            require_once JEM_TEST_ROOT . '/site/controllers/' . $view . '.php';
        }
        require_once JEM_TEST_ROOT . '/tests/Support/frontend_publication_environment.php';
        $this->app = new PublicationApplication();
        Factory::$application = $this->app;
        Factory::$language = new class {
            private array $strings;

            public function __construct()
            {
                $this->strings = parse_ini_file(JEM_TEST_ROOT . '/site/language/en-GB/com_jem.ini');
            }

            public function _($key, ...$options)
            {
                return $this->strings[$key] ?? $key;
            }
        };
        $this->db = new PublicationDatabase(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']);
    }

    /** A moderator saves after the editor loaded the record, before Joomla writes it. */
    public function testEditorialSavePreservesCurrentPublicationFields(): void
    {
        require_once JEM_TEST_ROOT . '/admin/classes/frontendpublication.class.php';

        $site = new class {
            public function isClient(string $client): bool
            {
                return $client === 'site';
            }
        };

        foreach (['event' => 'featured', 'venue' => 'ordering'] as $type => $extra) {
            $name = '#__jem_' . $type . 's';
            $this->db->setQuery("CREATE TABLE $name (id INTEGER PRIMARY KEY, created_by INTEGER,
                title TEXT, published INTEGER, publish_up TEXT, publish_down TEXT, $extra INTEGER)")->execute();
            $this->db->setQuery("INSERT INTO $name VALUES (2, 7, 'Draft', 1, NULL, NULL, 0)")->execute();
            $table = new class ($name, 'id', $this->db, new \Joomla\Event\Dispatcher()) extends \Joomla\CMS\Table\Table {
                use JemFrontendPublication;

                public function saveEdit(object $site, string $type): bool
                {
                    return $this->storeWithPublicationAccess(true, $site, JemFactory::getUser(), $type);
                }
            };
            self::assertTrue($table->load(2));
            $table->title = 'Revised';

            $this->db->setQuery("UPDATE $name SET published = 0, publish_up = '2027-01-01 09:00:00',
                publish_down = '2027-01-31 18:00:00', $extra = 1 WHERE id = 2")->execute();
            self::assertTrue($table->saveEdit($site, $type));
            $row = $this->db->setQuery("SELECT * FROM $name WHERE id = 2")->loadObject();
            self::assertSame('Revised', $row->title);
            self::assertSame(0, (int) $row->published);
            self::assertSame(1, (int) $row->$extra);
            self::assertSame('2027-01-01 09:00:00', $row->publish_up);
            self::assertSame('2027-01-31 18:00:00', $row->publish_down);
            foreach (['published', 'publish_up', 'publish_down', $extra] as $field) {
                self::assertSame($row->$field, $table->$field);
            }
        }
    }

    public function testBlockedDateRejectsTheWholePublishSelectionOnly(): void
    {
        $model = $this->prepare('events', 'publish');
        $this->db->setQuery('ALTER TABLE t_jem_events ADD COLUMN dates TEXT')->execute();
        $this->db->setQuery('ALTER TABLE t_jem_events ADD COLUMN enddates TEXT')->execute();
        $this->db->setQuery("UPDATE t_jem_events SET dates='2027-03-17' WHERE id IN (1, 2, 3, 4)")->execute();
        $this->db->setQuery('CREATE TABLE t_jem_types (id INTEGER, name TEXT, entity INTEGER, published INTEGER, attribs TEXT)')->execute();
        $this->db->setQuery("INSERT INTO t_jem_types VALUES (101, 'Closed', 4, 1, '{\"block_events\":1}')")->execute();
        $this->db->setQuery('CREATE TABLE t_jem_special_days (day_type_id INTEGER, day_type TEXT, published INTEGER,
            start_date TEXT, end_date TEXT, weekdays TEXT)')->execute();
        $this->db->setQuery("INSERT INTO t_jem_special_days VALUES (101, 'Closed', 1, '2027-03-17', '2027-03-17', '')")->execute();
        $container = new Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        JemHelper::globalattribs()->set('calendar_special_days_enabled', 1);
        $before = $this->states('events');
        $ids = [1, 5];
        self::assertFalse($model->publish($ids, 1));
        self::assertSame($before, $this->states('events'));
        self::assertStringContainsString('2027-03-17', $model->getError());
        $ids = [2, 3, 4, 5];
        self::assertTrue($model->publish($ids, 1));
        self::assertSame(1, (int) $this->db->setQuery('SELECT published FROM t_jem_events WHERE id=5')->loadResult());
        $ids = [4];
        self::assertTrue($model->publish($ids, 0));
    }

    private function prepare(string $entity, string $task): object
    {
        $target = ['publish' => 1, 'unpublish' => 0, 'trash' => -2][$task];
        $this->db->setQuery('CREATE TABLE t_jem_' . $entity
            . ' (id INTEGER PRIMARY KEY, created_by INTEGER, published INTEGER, checked_out INTEGER)')->execute();
        foreach ([1 => 0, 2 => 0, 3 => 99, 4 => 0, 5 => 7, 6 => null, 7 => 0] as $id => $checkout) {
            $row = (object) ['id' => $id, 'created_by' => $id === 7 ? 99 : 7,
                'published' => $id === 4 ? $target : ($target === 1 ? 0 : 1), 'checked_out' => $checkout];
            $this->db->insertObject('#__jem_' . $entity, $row);
        }
        // Bypass unrelated list pagination setup; retain the real model state and DB methods.
        $model = (new ReflectionClass('JemModelMy' . $entity))->newInstanceWithoutConstructor();
        $model->setDatabase($this->db);
        return $model;
    }

    private function runAction(string $entity, string $task, object $model, array $ids, bool $token = true): array
    {
        $this->app->request($ids, $token);
        $controller = $entity === 'events' ? new PublicationEventsController($model) : new PublicationVenuesController($model);
        $controller->$task();
        return $controller->result();
    }

    public static function actions(): iterable
    {
        yield 'event publish' => ['events', 'publish'];
        yield 'event unpublish' => ['events', 'unpublish'];
        yield 'event trash' => ['events', 'trash'];
        yield 'venue publish' => ['venues', 'publish'];
        yield 'venue unpublish' => ['venues', 'unpublish'];
    }

    public static function selections(): iterable
    {
        foreach (self::actions() as $name => [$entity, $task]) {
            foreach ([
                'single' => [[1], 1, 0], 'mixed permissions' => [[1, 2], 1, 1],
                'checkout' => [[3], 0, 1], 'unchanged' => [[4], 0, 1],
                'combined' => [[1, 2, 3, 4, 5, 6, 7, 999], 3, 5],
                'duplicates' => [[1, 1], 1, 0], 'missing record' => [[1, 999], 1, 1],
            ] as $scenario => [$ids, $updated, $skipped]) {
                yield "$name $scenario" => [$entity, $task, $ids, $updated, $skipped];
            }
        }
    }

    #[DataProvider('selections')]
    public function testCountsMatchStoredChangesAndRedirects(string $entity, string $task, array $ids, int $updated, int $skipped): void
    {
        $model = $this->prepare($entity, $task);
        $before = $this->states($entity);
        [$message, $type, $url] = $this->runAction($entity, $task, $model, $ids);
        self::assertCount($updated, array_diff_assoc($this->states($entity), $before));
        if ($updated) {
            self::assertStringStartsWith($updated . ' ', $message);
        } else {
            self::assertStringContainsString('No items changed.', $message);
            self::assertStringNotContainsString('successfully', $message);
        }
        self::assertSame($updated, $model->getState('publish.updated'));
        self::assertSame($skipped, $model->getState('publish.skipped'));
        self::assertSame($skipped ? 'warning' : 'message', $type);
        self::assertSame('index.php?option=com_jem&view=my' . $entity, $url);
        if ($skipped) {
            self::assertStringContainsString('Not changed: ' . $skipped . '.', $message);
        }
    }

    #[DataProvider('actions')]
    public function testZeroAffectedRowsAreNotReportedAsSuccess(string $entity, string $task): void
    {
        $model = $this->prepare($entity, $task);
        $this->db->setQuery('CREATE TRIGGER skip_update BEFORE UPDATE ON t_jem_' . $entity
            . ' BEGIN SELECT RAISE(IGNORE); END;')->execute();
        [$message, $type] = $this->runAction($entity, $task, $model, [1]);
        self::assertSame(0, $model->getState('publish.updated'));
        self::assertSame(1, $model->getState('publish.skipped'));
        self::assertSame('warning', $type);
        self::assertStringContainsString('No items changed.', $message);
    }

    #[DataProvider('actions')]
    public function testSqlFailureNeverReportsSuccess(string $entity, string $task): void
    {
        $model = $this->prepare($entity, $task);
        $before = $this->states($entity);
        $this->db->setQuery('CREATE TRIGGER fail_update BEFORE UPDATE ON t_jem_' . $entity
            . " BEGIN SELECT RAISE(ABORT, 'synthetic SQL failure'); END;")->execute();
        [$message, $type] = $this->runAction($entity, $task, $model, [1]);
        self::assertSame($before, $this->states($entity));
        self::assertSame('error', $type);
        self::assertSame(0, $model->getState('publish.updated'));
        self::assertStringContainsString('could not be updated', $message);
        self::assertStringNotContainsString('synthetic SQL', $message);
    }

    #[DataProvider('actions')]
    public function testDeniedAndMissingSelectionsDoNotReusePreviousCounts(string $entity, string $task): void
    {
        $model = $this->prepare($entity, $task);
        $this->runAction($entity, $task, $model, [1]);
        foreach ([[2], [7], [999]] as $ids) {
            $before = $this->states($entity);
            [$message, $type] = $this->runAction($entity, $task, $model, $ids);
            self::assertSame($before, $this->states($entity));
            self::assertSame('error', $type);
            self::assertSame('JERROR_ALERTNOAUTHOR', $message);
            self::assertSame(0, $model->getState('publish.updated'));
        }
    }

    #[DataProvider('actions')]
    public function testInvalidTokenPreventsAnyChange(string $entity, string $task): void
    {
        $model = $this->prepare($entity, $task);
        $before = $this->states($entity);
        try {
            $this->runAction($entity, $task, $model, [1], false);
            self::fail('Invalid token accepted');
        } catch (RuntimeException $error) {
            self::assertSame('Invalid Token', $error->getMessage());
        }
        self::assertSame($before, $this->states($entity));
    }

    private function states(string $entity): array
    {
        $this->db->setQuery('SELECT id, published FROM t_jem_' . $entity . ' ORDER BY id');
        return $this->db->loadAssocList('id', 'published');
    }
}
