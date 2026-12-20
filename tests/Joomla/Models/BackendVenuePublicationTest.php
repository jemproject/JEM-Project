<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the backend venue editor and its real table against a disposable SQLite database. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BackendVenuePublicationTest extends TestCase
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
        class_alias(BackendVenueTestHelper::class, 'JemHelper');
        require_once JEM_TEST_ROOT . '/admin/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/admin/models/venue.php';
        require_once JEM_TEST_ROOT . '/admin/tables/venue.php';

        $this->db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends \Joomla\Database\Sqlite\SqliteDriver {
            public bool $failNextWrite = false;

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
        $this->db->setQuery('CREATE TABLE t_jem_venues (
            id INTEGER PRIMARY KEY, created_by INTEGER, created TEXT, modified TEXT, modified_by INTEGER,
            venue TEXT, published INTEGER, publish_up TEXT, publish_down TEXT, ordering INTEGER,
            version INTEGER, timezone TEXT, image_path TEXT, locimage TEXT, parent_venue_id INTEGER,
            latitude REAL, longitude REAL, image_metadata TEXT, locimage_alt TEXT
        )')->execute();
        $this->db->setQuery("INSERT INTO t_jem_venues (id, created_by, created, venue, published, ordering)
            VALUES (2, 17, '2026-03-01 10:00:00', 'Hall', 1, 4)")->execute();
        $container = new \Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        $container->alias(DatabaseInterface::class, 'DatabaseDriver');
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        Factory::$language = new class {
            public function getTag()
            {
                return 'en-GB';
            }
        };
        $this->user = new class extends JemUser {
            public array $grants = ['jem.venues.access', 'jem.venues.edit'];

            public function __construct()
            {
                $this->id = 17;
            }

            public function authorise($action, $assetname = null)
            {
                return $assetname === 'com_jem' && in_array($action, $this->grants, true);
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

        $this->model = new class extends JemModelVenue {
            public function __construct()
            {
            }

            public function prepareEdit($table): void
            {
                $this->prepareTable($table);
            }
        };
    }

    public function testRenamePreservesInterveningModerationAndAuthorChange(): void
    {
        $table = new JemTableVenue($this->db);
        self::assertTrue($table->load(2));
        self::assertTrue($table->bind(['venue' => 'New hall']));
        $this->model->prepareEdit($table);

        // A second editor saves between the initial load and Joomla's UPDATE.
        $this->db->setQuery("UPDATE t_jem_venues SET published = 0, ordering = 9, created_by = 23,
            publish_up = '2027-01-01 09:00:00', publish_down = '2027-01-31 18:00:00' WHERE id = 2")->execute();
        self::assertTrue($table->store(true));
        $row = $this->db->setQuery('SELECT * FROM t_jem_venues WHERE id = 2')->loadObject();
        self::assertSame('New hall', $row->venue);
        self::assertSame(0, (int) $row->published);
        self::assertSame(9, (int) $row->ordering);
        self::assertSame(23, (int) $row->created_by);
        self::assertSame('2027-01-01 09:00:00', $row->publish_up);
        self::assertSame('2027-01-31 18:00:00', $row->publish_down);
        foreach (['published', 'ordering', 'created_by', 'publish_up', 'publish_down'] as $field) {
            self::assertEquals($row->$field, $table->$field);
        }
    }

    public function testPublicationAndAuthorPermissionsAreIndependent(): void
    {
        $profiles = [
            [[], false, false],
            [['jem.venues.edit.state'], true, false],
            [['jem.venues.edit.created'], false, true],
            [['jem.venues.edit.state', 'jem.venues.edit.created'], true, true],
            [['core.admin'], true, true],
        ];
        foreach ($profiles as [$grants, $state, $author]) {
            $this->user->grants = array_merge(['jem.venues.access', 'jem.venues.edit'], $grants);
            foreach ([0, 1, 2, -2] as $before) {
                $next = $before === 1 ? 0 : 1;
                $this->db->setQuery("UPDATE t_jem_venues SET published = $before, ordering = 4,
                    created_by = 17, publish_up = NULL, publish_down = NULL WHERE id = 2")->execute();
                $table = new JemTableVenue($this->db);
                self::assertTrue($table->load(2));
                self::assertTrue($table->bind([
                    'venue' => 'Revised',
                    'published' => $next,
                    'ordering' => 8,
                    'created_by' => 23,
                    'publish_up' => '2027-01-01 09:00:00',
                    'publish_down' => '2027-01-31 18:00:00',
                ]));
                $this->model->prepareEdit($table);
                self::assertTrue($table->store());
                $row = $this->db->setQuery('SELECT * FROM t_jem_venues WHERE id = 2')->loadObject();
                self::assertSame('Revised', $row->venue);
                self::assertSame($state ? $next : $before, (int) $row->published);
                self::assertSame($state ? 8 : 4, (int) $row->ordering);
                self::assertSame($author ? 23 : 17, (int) $row->created_by);
                self::assertSame($state ? '2027-01-01 09:00:00' : null, $row->publish_up);
                self::assertSame($state ? '2027-01-31 18:00:00' : null, $row->publish_down);
            }
        }
    }

    public function testNewAndCopiedVenuesRespectInsertPermissions(): void
    {
        foreach ([false, true] as $copy) {
            foreach ([false, true] as $canPublish) {
                $this->user->grants = ['jem.venues.access', 'jem.venues.create'];
                if ($canPublish) {
                    $this->user->grants[] = 'jem.venues.edit.state';
                }
                $table = new JemTableVenue($this->db);
                if ($copy) {
                    self::assertTrue($table->load(2));
                    $table->id = null;
                }
                self::assertTrue($table->bind([
                    'venue' => $copy ? 'Hall (2)' : 'New venue',
                    'published' => 1,
                    'ordering' => 8,
                    'created_by' => 23,
                    'publish_up' => '2027-01-01 09:00:00',
                ]));
                $this->model->prepareEdit($table);
                self::assertTrue($table->store());
                $id = (int) $table->id;
                self::assertGreaterThan(2, $id);
                $row = $this->db->setQuery('SELECT * FROM t_jem_venues WHERE id = ' . $id)->loadObject();
                self::assertSame((int) $canPublish, (int) $row->published);
                self::assertSame($canPublish ? 8 : 0, (int) $row->ordering);
                self::assertSame(17, (int) $row->created_by);
                self::assertSame($canPublish ? '2027-01-01 09:00:00' : null, $row->publish_up);
            }
        }
        self::assertSame('Hall', $this->db->setQuery('SELECT venue FROM t_jem_venues WHERE id = 2')->loadResult());
    }

    public function testFailedWriteCanBeRetriedWithoutLosingModeration(): void
    {
        $table = new JemTableVenue($this->db);
        self::assertTrue($table->load(2));
        $table->venue = 'Revised';
        $this->model->prepareEdit($table);
        $this->db->failNextWrite = true;
        self::assertFalse($table->store());
        self::assertSame(1, (int) $table->published);
        self::assertSame('Hall', $this->db->setQuery('SELECT venue FROM t_jem_venues WHERE id = 2')->loadResult());

        $this->db->setQuery('UPDATE t_jem_venues SET published = 0, created_by = 23 WHERE id = 2')->execute();
        self::assertTrue($table->store());
        $row = $this->db->setQuery('SELECT * FROM t_jem_venues WHERE id = 2')->loadObject();
        self::assertSame('Revised', $row->venue);
        self::assertSame(0, (int) $row->published);
        self::assertSame(23, (int) $row->created_by);
    }

    public function testDirectTableOperationKeepsItsOwnSettings(): void
    {
        $table = new JemTableVenue($this->db);
        self::assertTrue($table->load(2));
        $table->created_by = 31;
        $table->published = 0;
        self::assertTrue($table->store());
        $row = $this->db->setQuery('SELECT * FROM t_jem_venues WHERE id = 2')->loadObject();
        self::assertSame(0, (int) $row->published);
        self::assertSame(31, (int) $row->created_by);
    }
}

/** No images or linked events are needed to check the stored venue row. */
final class BackendVenueTestHelper
{
    public static function config(): object
    {
        return (object) ['image_filetypes' => 'jpg,png,webp'];
    }

    public static function refreshVenueEventUtcDates($id, $timezone): void
    {
    }
}
