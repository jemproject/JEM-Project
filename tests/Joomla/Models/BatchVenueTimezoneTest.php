<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseFactory;
use Joomla\DI\Container;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BatchVenueTimezoneTest extends TestCase
{
    public function testBatchUpdatesOnlyMovedVenueTimes(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1' || !is_file($root . '/configuration.php')) {
            self::markTestSkipped('Requires a local Joomla test site and temporary tables.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once $root . '/configuration.php';
        $config = new JConfig();
        $db = (new DatabaseFactory())->getDriver('mysqli', [
            'host' => $config->host,
            'user' => $config->user,
            'password' => $config->password,
            'database' => $config->db,
            'prefix' => 'batch_' . bin2hex(random_bytes(5)) . '_',
        ]);
        $container = new Container();
        $container->share('DatabaseDriver', $db);
        $container->alias(\Joomla\Database\DatabaseInterface::class, 'DatabaseDriver');
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ROOT', $root);
        define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        require_once JEM_TEST_ROOT . '/site/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/admin/models/event.php';
        require_once JEM_TEST_ROOT . '/tests/Support/event_utc_ordering_environment.php';
        Factory::$config = new \Joomla\Registry\Registry(['offset' => 'Europe/Madrid']);
        Factory::$language = new class {
            public function getTag(): string
            {
                return 'en-GB';
            }

            public function _($key, ...$args)
            {
                return $key;
            }
        };
        $user = new class extends JemUser {
            public function __construct()
            {
                $this->id = 7;
                $this->guest = 0;
            }

            public function authorise($action, $assetname = null)
            {
                return true;
            }
        };
        (new ReflectionProperty(JemUserAbstract::class, 'instances_jemuser'))->setValue(null, [7 => $user]);
        Factory::$application = new EventUtcOrderingApplication($user);
        $model = new class extends JemModelEvent {
            public function __construct()
            {
            }

            protected function cleanCache($group = null)
            {
            }

            public function getTable($type = 'Event', $prefix = 'JemTable', $config = [])
            {
                return new class {
                    public int $locid;

                    public function load($id): bool
                    {
                        return true;
                    }

                    public function check(): bool
                    {
                        return true;
                    }
                };
            }
        };
        $db->setQuery('CREATE TEMPORARY TABLE #__jem_config (keyname VARCHAR(64), value TEXT)')->execute();
        $db->setQuery('CREATE TEMPORARY TABLE #__jem_event_space_layouts (event_id INT)')->execute();
        $db->setQuery('CREATE TEMPORARY TABLE #__jem_venues (id INT PRIMARY KEY, timezone VARCHAR(64))')->execute();
        $db->setQuery("INSERT INTO #__jem_venues VALUES (1,'Europe/Amsterdam'),(2,'America/New_York'),(3,'')")->execute();
        $db->setQuery('CREATE TEMPORARY TABLE #__jem_events (
            id INT PRIMARY KEY, locid INT, dates DATE, enddates DATE, times TIME, endtimes TIME,
            start_utc DATETIME, end_utc DATETIME, timezone_mode VARCHAR(20), timezone VARCHAR(64),
            attribs TEXT, modified DATETIME, modified_by INT,
            CHECK (id <> 8 OR start_utc IS NULL)
        ) ENGINE=InnoDB')->execute();
        $db->setQuery("INSERT INTO #__jem_events (id,locid,dates,times,endtimes,timezone_mode,timezone) VALUES
            (1,1,'2027-01-15','11:00','12:30','venue',NULL),
            (2,1,'2027-07-15','11:00','12:30','venue',NULL),
            (3,1,'2027-01-15','11:00','12:30','custom','Asia/Tokyo'),
            (4,1,'2027-01-15','11:00','12:30','joomla',NULL),
            (5,2,'2027-01-15','11:00','12:30','venue',NULL),
            (6,2,'2027-01-15','11:00','12:30','venue',NULL),
            (7,1,'2027-01-15','11:00','12:30','venue',NULL),
            (8,1,'2027-01-15','11:00','12:30','custom',NULL),
            (9,NULL,'2027-07-15',NULL,NULL,'venue',NULL),
            (10,NULL,NULL,NULL,NULL,'venue',NULL)")->execute();
        $read = static fn ($id) => $db->setQuery('SELECT * FROM #__jem_events WHERE id = ' . (int) $id)->loadObject();
        JemFinderDeferral::begin();
        JemHelper::refreshVenueEventUtcDates(1, 'Europe/Amsterdam');
        self::assertSame('2027-01-15 10:00:00', $read(1)->start_utc);
        self::assertSame('2027-01-15 11:30:00', $read(1)->end_utc);
        $at = strtotime('2027-01-15 12:24 UTC');
        $inTeaser = static function () use ($db, $at): bool {
            $minutes = (int) round(($at - time()) / 60);
            $start = JemHelper::getEventDateTimeWhere('start', '>', $minutes, 'a', true);
            $end = JemHelper::getEventDateTimeWhere('end', '>', $minutes);
            return (bool) $db->setQuery("SELECT 1 FROM #__jem_events a WHERE a.id = 1 AND ($start OR $end)")->loadResult();
        };
        $before = $read(1);
        $before->registra = 1;
        self::assertSame('closed', JemHelper::getEventRegistrationWindowState($before, $at));
        self::assertFalse($inTeaser());
        $untouched = [$read(5), $read(6), $read(7)];
        self::assertTrue($model->moveToVenue([1, 2, 3, 4, 5, 9, 10], 2), (string) $model->getError());
        $pending = new ReflectionProperty(JemFinderDeferral::class, 'pending');
        self::assertEqualsCanonicalizing([1, 2, 3, 4, 9, 10], array_keys($pending->getValue()));
        $event = $read(1);
        self::assertSame(2, (int) $event->locid);
        self::assertSame('11:00:00', $event->times);
        self::assertSame('12:30:00', $event->endtimes);
        self::assertSame('2027-01-15 16:00:00', $event->start_utc);
        self::assertSame('2027-01-15 17:30:00', $event->end_utc);
        $event->registra = 1;
        self::assertSame('open', JemHelper::getEventRegistrationWindowState($event, $at));
        self::assertTrue($inTeaser());
        self::assertSame('2027-07-15 04:00:00', $read(9)->start_utc);
        self::assertSame('2027-07-16 03:59:59', $read(9)->end_utc);
        self::assertNull($read(10)->start_utc);
        self::assertNull($read(10)->end_utc);
        self::assertSame('2027-07-15 15:00:00', $read(2)->start_utc);
        self::assertSame('2027-07-15 16:30:00', $read(2)->end_utc);
        foreach ([3, 4] as $id) {
            self::assertSame(2, (int) $read($id)->locid);
            self::assertNull($read($id)->start_utc);
        }
        self::assertEquals($untouched, [$read(5), $read(6), $read(7)]);
        self::assertTrue($model->moveToVenue([1], 3));
        self::assertSame('2027-01-15 10:00:00', $read(1)->start_utc);
        self::assertFalse($model->moveToVenue([1], 0));
        self::assertSame(3, (int) $read(1)->locid);
        self::assertTrue($model->moveToVenue([5], 2));
        JemHelper::refreshVenueEventUtcDates(2, 'UTC', []);
        self::assertEquals($untouched, [$read(5), $read(6), $read(7)]);

        // A database rejection of one UTC update must roll back the entire move.
        $db->setQuery("UPDATE #__jem_events SET timezone_mode = 'venue' WHERE id = 8")->execute();
        $original = [$read(7), $read(8)];
        self::assertFalse($model->moveToVenue([7, 8], 2));
        self::assertEquals($original, [$read(7), $read(8)]);

        // A single assigned room still prevents the whole batch from changing venue.
        $db->setQuery('INSERT INTO #__jem_event_space_layouts VALUES (7)')->execute();
        $original = [$read(1), $read(7)];
        self::assertFalse($model->moveToVenue([1, 7], 2));
        self::assertSame('COM_JEM_EVENTS_MOVE_VENUE_ROOMS', $model->getError());
        self::assertEquals($original, [$read(1), $read(7)]);
        self::assertEqualsCanonicalizing([1, 2, 3, 4, 9, 10], array_keys($pending->getValue()));
        JemFinderDeferral::end(false);
    }
}
