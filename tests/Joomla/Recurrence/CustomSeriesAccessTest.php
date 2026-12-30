<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;
use Joomla\Database\Sqlite\SqliteDriver;
use Joomla\Event\Dispatcher;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CustomSeriesAccessTest extends TestCase
{
    private array $levels = [1];

    protected function setUp(): void
    {
        if (!is_file((string) getenv('JEM_TEST_JOOMLA_ROOT') . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to a Joomla 5/6 tree.');
        }

        require JEM_TEST_ROOT . '/tests/Support/specialday_calendar_bootstrap.php';
        require_once JEM_TEST_ROOT . '/site/factory.php';
        require_once JEM_TEST_ROOT . '/site/classes/frontendaccess.class.php';
        require_once JEM_TEST_ROOT . '/site/models/editevent.php';

        $user = $this->getMockBuilder(JemUser::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAuthorisedViewLevels', 'getAccessDecision'])
            ->getMock();
        $user->id = 17;
        $user->guest = 0;
        $user->method('getAuthorisedViewLevels')->willReturnCallback(fn () => $this->levels);
        $user->method('getAccessDecision')->willReturnCallback(
            static fn ($action, $type, $id, $owner) => $action === 'edit' && $type === 'event' && $owner === 17
                ? JemAccessDecision::allow('test', 'test', $action, $type, $id)
                : JemAccessDecision::deny(JemAccessDecision::NOT_RECORD_OWNER, 'test', 'test', $action, $type, $id)
        );
        (new ReflectionProperty(JemUserAbstract::class, 'instances_jemuser'))->setValue(null, [17 => $user]);
        Factory::$application = new class ($user) {
            public function __construct(private object $user)
            {
            }

            public function isClient(string $client): bool
            {
                return $client === 'site';
            }

            public function getLanguage(): object
            {
                return Factory::$language;
            }

            public function getSession(): object
            {
                return $this;
            }

            public function get(string $key): ?object
            {
                return $key === 'user' ? $this->user : null;
            }

            public function enqueueMessage(string $message, string $type): void
            {
            }
        };
    }

    public function testBothSeriesTypesRequireViewAndEditAccess(): void
    {
        $model = (new ReflectionClass(JemModelEditevent::class))->newInstanceWithoutConstructor();
        $custom = new ReflectionMethod($model, 'canEditCustomSeriesOccurrence');
        $regular = new ReflectionMethod($model, 'canReplaceRecurrenceChild');

        foreach ([[17, 1, true], [18, 1, false], [17, 3, false]] as [$owner, $access, $allowed]) {
            $record = ['id' => 3, 'created_by' => $owner, 'access' => $access];
            self::assertSame($allowed, $regular->invoke($model, 'edit', $record));
            self::assertSame($allowed, $custom->invoke($model, (object) $record, false));
        }
    }

    public function testSharedFieldsRespectTheStoredAccessOfTheOccurrence(): void
    {
        [$model, $db] = $this->series([1, 3]);
        $propagate = new ReflectionMethod($model, 'propagateCustomSeriesFields');
        $shared = ['title' => 'New title', 'access' => 1];

        self::assertFalse($propagate->invoke($model, 7, 1, $shared, [1], false));
        self::assertSame(Text::_('COM_JEM_RECURRENCE_CHANGE_PERMISSION'), $model->getError());
        $child = $db->setQuery('SELECT title, access FROM t_jem_events WHERE id = 2')->loadObject();
        self::assertSame('Concert', $child->title);
        self::assertSame(3, (int) $child->access);
    }

    public function testScheduleRollsBackEarlierDatesWhenLastOccurrenceIsRestricted(): void
    {
        [$model, $db] = $this->series([1, 1, 3]);
        $schedule = [];
        foreach ([1, 2, 3] as $id) {
            $schedule[] = ['event_id' => $id, 'date' => "2030-02-0$id", 'time' => '', 'end_date' => '', 'end_time' => ''];
        }

        $sync = new ReflectionMethod($model, 'synchroniseCustomSeriesSchedule');
        $read = static fn () => $db->setQuery('SELECT * FROM t_jem_events ORDER BY id')->loadAssocList();
        $before = $read();

        self::assertFalse($sync->invoke($model, 7, 1, $schedule, [1], false));
        self::assertStringContainsString(Text::_('COM_JEM_RECURRENCE_CHANGE_PERMISSION'), $model->getError());
        self::assertSame($before, $read());

        $this->levels[] = 3;
        self::assertTrue($sync->invoke($model, 7, 1, $schedule, [1], false));
        self::assertSame(array_column($schedule, 'date'), array_column($read(), 'dates'));
        self::assertSame(array_column($before, 'access'), array_column($read(), 'access'));
    }

    public function testAddedDateInheritsTheScheduleEvenIfTheRootDoesNot(): void
    {
        $model = (new ReflectionClass(JemModelEditevent::class))->newInstanceWithoutConstructor();
        $newDate = new ReflectionMethod(JemModelEvent::class, 'newCustomOccurrence');
        $root = [
            'id' => 1,
            'inherit' => 0,
            'attribs' => '{"series_inheritance":{"overrides":["times"]},"layout":"standard"}',
        ];
        $child = $newDate->invoke($model, $root);

        self::assertArrayNotHasKey('id', $child);
        self::assertSame(['inherit' => true, 'overrides' => []], JemSeriesInheritance::policy($child));
        self::assertSame('standard', json_decode($child['attribs'], true)['layout']);
    }

    /** @return array{JemModelEditevent, SqliteDriver} */
    private function series(array $levels): array
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The schedule transaction test requires pdo_sqlite.');
        }

        $db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends SqliteDriver {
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
        Factory::getContainer()->set('DatabaseDriver', $db);
        $db->setQuery('CREATE TABLE t_jem_events (
            id INTEGER PRIMARY KEY, created_by INTEGER, access INTEGER, series_id INTEGER,
            series_order INTEGER, inherit INTEGER, title TEXT, dates TEXT
        )')->execute();
        foreach ($levels as $index => $access) {
            $id = $index + 1;
            $db->setQuery("INSERT INTO t_jem_events VALUES ($id, 17, $access, 7, $id, 1, 'Concert', '2030-01-0$id')")
                ->execute();
        }

        $model = $this->getMockBuilder(JemModelEditevent::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTable', 'protectFrontendFeaturedData', 'normaliseEventDates'])
            ->getMock();
        $model->method('getTable')->willReturnCallback(
            static fn () => new class ('#__jem_events', 'id', $db, new Dispatcher()) extends Table {
            }
        );
        $model->method('protectFrontendFeaturedData')->willReturn(true);
        $model->method('normaliseEventDates')->willReturn(true);

        return [$model, $db];
    }
}
