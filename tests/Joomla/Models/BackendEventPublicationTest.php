<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the backend event editor and its real table against a disposable SQLite database. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BackendEventPublicationTest extends TestCase
{
    private DatabaseInterface $db;
    private object $user;
    private object $model;

    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires Joomla libraries and pdo_sqlite. No installation is modified.');
        }

        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        define('JPATH_ROOT', JPATH_SITE);
        define('JPATH_BASE', JPATH_ADMINISTRATOR);
        class_alias(BackendEventTestHelper::class, 'JemHelper');
        require_once JEM_TEST_ROOT . '/admin/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/admin/models/event.php';
        require_once JEM_TEST_ROOT . '/admin/tables/event.php';

        $this->db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends \Joomla\Database\Sqlite\SqliteDriver {
            public bool $failNextWrite = false;

            // SQLite does not implement row locks. Interleave edits explicitly before store().
            public function setQuery($query, $offset = 0, $limit = 0)
            {
                if (is_string($query)) {
                    $query = preg_replace('/ FOR UPDATE$/i', '', $query);
                }

                return parent::setQuery($query, $offset, $limit);
            }

            public function updateObject($table, &$object, $key, $nulls = false)
            {
                if ($this->failNextWrite) {
                    $this->failNextWrite = false;
                    throw new RuntimeException('Simulated write failure.');
                }

                return parent::updateObject($table, $object, $key, $nulls);
            }

            public static function isSupported()
            {
                return extension_loaded('pdo_sqlite');
            }

            public function escape($text, $extra = false)
            {
                $this->connect();

                return substr($this->connection->quote((string) $text), 1, -1);
            }
        };
        $this->db->setQuery('CREATE TABLE t_jem_config (keyname TEXT, value TEXT)')->execute();
        $this->db->setQuery('CREATE TABLE t_jem_register (event INTEGER, reserved_assigned INTEGER)')->execute();
        $this->db->setQuery('CREATE TABLE t_jem_events (
            id INTEGER PRIMARY KEY, created_by INTEGER, created TEXT, modified TEXT, modified_by INTEGER,
            title TEXT, published INTEGER, publish_up TEXT, publish_down TEXT, featured INTEGER,
            version INTEGER, image_path TEXT, datimage TEXT, fullimage TEXT, image_metadata TEXT,
            attribs TEXT, dates TEXT, enddates TEXT, times TEXT, endtimes TEXT, timezone TEXT,
            timezone_mode TEXT, created_by_alias TEXT, language TEXT, reservedplaces INTEGER DEFAULT 0,
            recurrence_first_id INTEGER, series_id INTEGER, registra INTEGER, unregistra INTEGER
        )')->execute();
        $this->db->setQuery('CREATE TABLE t_jem_cats_event_relations (itemid INTEGER, catid INTEGER, ordering INTEGER DEFAULT 0)')->execute();
        $this->db->setQuery('INSERT INTO t_jem_cats_event_relations (itemid, catid) VALUES (2, 5), (3, 5), (3, 6)')->execute();
        $this->db->setQuery("INSERT INTO t_jem_events
            (id, created_by, created, title, published, featured, dates, recurrence_first_id) VALUES
            (2, 17, '2026-03-01 10:00:00', 'Concert', 1, 0, '2030-07-01', 0),
            (3, 18, '2026-03-02 10:00:00', 'Encore', 0, 0, '2030-07-02', 2)")->execute();
        $container = new \Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        $container->alias(DatabaseInterface::class, 'DatabaseDriver');
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        Factory::$language = new class {
            public function _($key, ...$unused)
            {
                return $key;
            }

            public function getTag()
            {
                return 'en-GB';
            }
        };
        $this->user = new class extends JemUser {
            public array $grants = [
                'com_jem' => ['jem.events.access', 'jem.events.edit', 'jem.events.create'],
                'com_jem.category.5' => ['jem.events.edit', 'jem.events.create'],
                'com_jem.category.6' => ['jem.events.edit', 'jem.events.create'],
            ];

            public function __construct()
            {
                $this->id = 17;
            }

            public function authorise($action, $assetname = null)
            {
                return in_array($action, $this->grants[$assetname] ?? [], true);
            }
        };
        (new ReflectionProperty(JemUserAbstract::class, 'instances_jemuser'))->setValue(null, [17 => $this->user]);
        Factory::$application = new class ($this->user) {
            public \Joomla\Input\Input $input;

            public function __construct(private object $user)
            {
                $this->input = new \Joomla\Input\Input();
            }

            public function getSession()
            {
                return $this;
            }

            public function get($name, $default = null)
            {
                return $name === 'user' ? $this->user : $default;
            }

            public function getIdentity()
            {
                return $this->user;
            }

            public function isClient($name)
            {
                return $name === 'administrator';
            }

            public function getDispatcher()
            {
                return new \Joomla\Event\Dispatcher();
            }
        };

        $this->model = new class extends JemModelEvent {
            public function __construct()
            {
            }

            public function prepareInsert(array &$data, bool $copy): bool
            {
                return $this->protectBackendEventAclData($data, [5], !$copy, $copy ? 'save2copy' : 'save');
            }

            public function getTable($type = 'Event', $prefix = 'JemTable', $config = [])
            {
                $db = Factory::getContainer()->get('DatabaseDriver');

                return new JemTableEvent($db);
            }

            public function prepareOccurrence(array &$data): bool
            {
                return $this->protectBackendEventAclData($data, [5, 6], false, 'save');
            }

            public function prepareEdit($table): void
            {
                $this->prepareTable($table);
            }
        };
    }

    public function testRenamePreservesInterveningModerationAndAuthorChange(): void
    {
        $table = new JemTableEvent($this->db);
        self::assertTrue($table->load(2));
        self::assertTrue($table->bind(['title' => 'New title']));
        $this->model->prepareEdit($table);

        // A moderator saves after the event was loaded.
        $this->db->setQuery("UPDATE t_jem_events SET published = 0, featured = 1, created_by = 23,
            created = '2026-03-15 12:00:00', publish_up = '2027-01-01 09:00:00',
            publish_down = '2027-01-31 18:00:00' WHERE id = 2")->execute();
        self::assertTrue($table->store(true), (string) $table->getError());
        $row = $this->db->setQuery('SELECT * FROM t_jem_events WHERE id = 2')->loadObject();
        self::assertSame('New title', $row->title);
        self::assertSame(0, (int) $row->published);
        self::assertSame(1, (int) $row->featured);
        self::assertSame(23, (int) $row->created_by);
        self::assertSame('2026-03-15 12:00:00', $row->created);
        self::assertSame('2027-01-01 09:00:00', $row->publish_up);
        self::assertSame('2027-01-31 18:00:00', $row->publish_down);
        foreach (['published', 'featured', 'created_by', 'created', 'publish_up', 'publish_down'] as $field) {
            self::assertEquals($row->$field, $table->$field);
        }
    }

    public function testPublicationAndAuthorPermissionsAreIndependent(): void
    {
        $profiles = [
            [[], false, false],
            [['jem.events.edit.state'], true, false],
            [['jem.events.edit.created'], false, true],
            [['jem.events.edit.state', 'jem.events.edit.created'], true, true],
            [['core.admin'], true, true],
        ];
        foreach ($profiles as [$grants, $state, $author]) {
            $this->user->grants['com_jem'] = array_merge(['jem.events.access', 'jem.events.edit'], $grants);
            $this->user->grants['com_jem.category.5'] = array_merge(['jem.events.edit'], $grants);
            foreach ([0, 1, 2, -2] as $before) {
                $next = $before === 1 ? 0 : 1;
                $this->db->setQuery("UPDATE t_jem_events SET published = $before, featured = 0, created_by = 17,
                    created = '2026-03-01 10:00:00', publish_up = NULL, publish_down = NULL WHERE id = 2")->execute();
                $table = new JemTableEvent($this->db);
                self::assertTrue($table->load(2));
                self::assertTrue($table->bind([
                    'published' => $next, 'featured' => 1, 'created_by' => 23, 'created' => '2026-03-10 10:00:00',
                    'publish_up' => '2027-01-01 09:00:00', 'publish_down' => '2027-01-31 18:00:00',
                ]));
                $this->model->prepareEdit($table);
                self::assertTrue($table->store(true));
                $row = $this->db->setQuery('SELECT * FROM t_jem_events WHERE id = 2')->loadObject();
                self::assertSame($state ? $next : $before, (int) $row->published);
                self::assertSame((int) $state, (int) $row->featured);
                self::assertSame($author ? 23 : 17, (int) $row->created_by);
                self::assertSame($author ? '2026-03-10 10:00:00' : '2026-03-01 10:00:00', $row->created);
                self::assertSame($state ? '2027-01-01 09:00:00' : null, $row->publish_up);
                self::assertSame($state ? '2027-01-31 18:00:00' : null, $row->publish_down);
            }
        }
    }

    public function testCreationAndCopyUseTheCurrentEditorsPermissions(): void
    {
        foreach ([false, true] as $copy) {
            foreach ([false, true] as $canPublish) {
                $this->user->grants['com_jem.category.5'] = ['jem.events.access', 'jem.events.create'];
                if ($canPublish) {
                    $this->user->grants['com_jem.category.5'][] = 'jem.events.edit.state';
                }
                $data = [
                    'title' => $copy ? 'Concert (2)' : 'Recital', 'dates' => '2030-07-03',
                    'published' => 1, 'featured' => 1, 'created_by' => 23, 'created' => '2026-03-02 10:00:00',
                    'publish_down' => '2030-07-03 20:00:00',
                ];
                $table = new JemTableEvent($this->db);
                self::assertTrue($this->model->prepareInsert($data, $copy));
                self::assertTrue($table->bind($data));
                $this->model->prepareEdit($table);
                self::assertTrue($table->store());
                self::assertGreaterThan(3, (int) $table->id);
                $row = $this->db->setQuery('SELECT * FROM t_jem_events WHERE id = ' . (int) $table->id)->loadObject();
                self::assertSame((int) $canPublish, (int) $row->published);
                self::assertSame((int) $canPublish, (int) $row->featured);
                self::assertSame(17, (int) $row->created_by);
                self::assertNotSame('2026-03-02 10:00:00', $row->created);
                self::assertSame($canPublish ? '2030-07-03 20:00:00' : null, $row->publish_down);
            }
        }
        self::assertSame('Concert', $this->db->setQuery('SELECT title FROM t_jem_events WHERE id = 2')->loadResult());
    }

    public function testRecurringChildRetainsChangesMadeAfterSeriesPreparation(): void
    {
        $this->user->grants['com_jem.category.5'][] = 'jem.events.edit.state';
        $data = ['id' => 3, 'title' => 'New child title', 'published' => 1, 'featured' => 1, 'created_by' => 17];
        self::assertTrue($this->model->prepareOccurrence($data));
        self::assertSame(0, (int) $data['published']);
        self::assertSame(0, (int) $data['featured']);
        self::assertSame(18, (int) $data['created_by']);

        $table = $this->model->getTable();
        self::assertTrue($table->load(3));
        self::assertTrue($table->bind($data));
        $this->model->prepareEdit($table);
        $this->db->setQuery('UPDATE t_jem_events SET published = 2, featured = 1, created_by = 23 WHERE id = 3')->execute();
        self::assertTrue($table->store(true));

        $row = $this->db->setQuery('SELECT * FROM t_jem_events WHERE id = 3')->loadObject();
        self::assertSame('New child title', $row->title);
        self::assertSame(2, (int) $row->published);
        self::assertSame(1, (int) $row->featured);
        self::assertSame(23, (int) $row->created_by);
        self::assertSame(2, (int) $row->recurrence_first_id);
    }

    public function testCustomSeriesKeepsTheOccurrenceDecisionsAndResolvedTimes(): void
    {
        $store = new ReflectionMethod(JemModelEvent::class, 'storeCustomSeriesEvent');
        $root = new JemTableEvent($this->db);
        $child = new JemTableEvent($this->db);
        self::assertTrue($root->load(2));
        self::assertTrue($child->load(3));
        // The parent is in category 5. The occurrence also belongs to category 6.
        $this->user->grants['com_jem.category.5'][] = 'jem.events.edit.state';
        $data = ['title' => 'Tour', 'times' => '18:30:00', 'published' => 1, 'featured' => 1, 'created_by' => 23];
        self::assertTrue($store->invoke($this->model, $root, $data, [5]));
        self::assertTrue($store->invoke($this->model, $child, $data, [5]));
        self::assertSame(1, (int) $root->featured);
        $row = $this->db->setQuery('SELECT * FROM t_jem_events WHERE id = 3')->loadObject();
        self::assertSame('Tour', $row->title);
        self::assertSame('18:30:00', $row->times);
        self::assertSame(0, (int) $row->published);
        self::assertSame(0, (int) $row->featured);
        self::assertSame(18, (int) $row->created_by);

        $copy = new JemTableEvent($this->db);
        self::assertTrue($store->invoke($this->model, $copy, $data + ['dates' => '2030-07-04'], [5, 6]));
        self::assertSame(0, (int) $copy->published);
        self::assertSame(0, (int) $copy->featured);
        self::assertSame(17, (int) $copy->created_by);
    }

    public function testFailedWriteCanBeRetriedWithoutLosingModeration(): void
    {
        $table = new JemTableEvent($this->db);
        self::assertTrue($table->load(2));
        $table->title = 'Revised';
        $this->model->prepareEdit($table);
        $this->db->failNextWrite = true;
        self::assertFalse($table->store());
        self::assertSame(1, (int) $table->published);
        self::assertSame('Concert', $this->db->setQuery('SELECT title FROM t_jem_events WHERE id = 2')->loadResult());

        $this->db->setQuery('UPDATE t_jem_events SET published = 0, created_by = 23 WHERE id = 2')->execute();
        self::assertTrue($table->store());
        $row = $this->db->setQuery('SELECT * FROM t_jem_events WHERE id = 2')->loadObject();
        self::assertSame('Revised', $row->title);
        self::assertSame(0, (int) $row->published);
        self::assertSame(23, (int) $row->created_by);
    }

    public function testDirectTableOperationKeepsItsOwnSettings(): void
    {
        $table = new JemTableEvent($this->db);
        self::assertTrue($table->load(2));
        $table->created_by = 31;
        $table->published = 0;
        self::assertTrue($table->store());
        $row = $this->db->setQuery('SELECT * FROM t_jem_events WHERE id = 2')->loadObject();
        self::assertSame(0, (int) $row->published);
        self::assertSame(31, (int) $row->created_by);
    }
}

final class BackendEventTestHelper
{
    public static function config(): object
    {
        return (object) ['image_filetypes' => 'jpg,png,webp'];
    }

    public static function getEventTimeZoneName($event): string
    {
        return 'UTC';
    }

    public static function setEventUtcDates($event): void
    {
    }
}
