<?php

declare(strict_types=1);

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Component\ComponentRecord;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\Sqlite\SqliteDriver;
use Joomla\Event\Dispatcher;
use Joomla\Event\DispatcherInterface;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SpecialDayImportTest extends TestCase
{
    private SqliteDriver $db;
    private const OPTIONS = ['day_type' => 'Holiday', 'day_type_id' => 4, 'replace' => 1, 'title' => 'Test'];
    private const DAY = ['title' => 'Annual closure', 'day_type' => 'Closed', 'start_date' => '2028-02-29'];
    private const NOW = '2027-01-01 10:00:00';

    protected function setUp(): void
    {
        if (!is_file(getenv('JEM_TEST_JOOMLA_ROOT') . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires Joomla libraries and pdo_sqlite.');
        }
        require JEM_TEST_ROOT . '/tests/Support/specialday_calendar_bootstrap.php';
        (new ReflectionProperty(Factory::$language, 'metadata'))->setValue(Factory::$language, ['tag' => 'en-GB']);
        $this->db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends SqliteDriver {
            public static function isSupported()
            {
                return extension_loaded('pdo_sqlite');
            }

            public function insertObject($table, &$object, $key = null)
            {
                // SQLite needs null for MySQL's auto-increment-on-zero behaviour.
                if ($key === 'id' && (int) $object->id === 0) {
                    $object->id = null;
                }
                return parent::insertObject($table, $object, $key);
            }

            public function escape($text, $extra = false)
            {
                $this->connect();
                return substr($this->connection->quote((string) $text), 1, -1);
            }
        };
        $container = Factory::getContainer();
        $container->set('DatabaseDriver', $this->db);
        $container->set(DatabaseInterface::class, $this->db);
        $container->set(DatabaseDriver::class, $this->db);
        $container->set(DispatcherInterface::class, new Dispatcher());
        $container->set('dispatcher', $container->get(DispatcherInterface::class));
        Factory::$config = new Registry(['offset' => 'UTC']);
        (new ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, [
            'com_jem' => new ComponentRecord(['params' => '{}']),
        ]);
        Factory::$application = new class {
            public int $id = 23;
            public array $messages = [];

            public function getLanguage()
            {
                return Factory::$language;
            }

            public function getIdentity()
            {
                return $this;
            }

            public function getAuthorisedViewLevels()
            {
                return [1, 2];
            }

            public function get($key, $default = null)
            {
                return Factory::$config->get($key, $default);
            }

            public function getConfig()
            {
                return Factory::$config;
            }

            public function isClient($side)
            {
                return $side === 'administrator';
            }

            public function enqueueMessage($message, $type)
            {
                $this->messages[] = [$message, $type];
            }

            public function getDispatcher()
            {
                return Factory::getContainer()->get('dispatcher');
            }
        };

        foreach ([
            'CREATE TABLE t_jem_config (keyname TEXT, value TEXT)',
            'CREATE TABLE t_jem_types (id INTEGER PRIMARY KEY, entity INTEGER, name TEXT, base_language TEXT,
                translations TEXT, icon TEXT, color TEXT, ordering INTEGER, attribs TEXT, published INTEGER, access INTEGER)',
            "INSERT INTO t_jem_types VALUES (4,4,'Holiday','en-GB','{}','','',1,'{}',1,1),
                (5,4,'Closed','en-GB','{}','','',2,'{}',1,1)",
            'CREATE TABLE t_jem_special_days (id INTEGER PRIMARY KEY, title TEXT, alias TEXT, day_type_id INTEGER,
                day_type TEXT, start_date TEXT, end_date TEXT, weekdays TEXT, country TEXT, region TEXT, city TEXT,
                description TEXT, article_id INTEGER, url TEXT, show_dates INTEGER, published INTEGER, access INTEGER,
                ordering INTEGER, created TEXT, created_by INTEGER, modified TEXT, modified_by INTEGER,
                checked_out INTEGER, checked_out_time TEXT)',
        ] as $query) {
            $this->db->setQuery($query)->execute();
        }
        require_once JEM_TEST_ROOT . '/site/classes/config.class.php';
        require_once JEM_TEST_ROOT . '/site/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/admin/tables/jem_special_days.php';
        require_once JEM_TEST_ROOT . '/admin/controllers/import.php';
    }

    private function stored(): array
    {
        return $this->db->setQuery('SELECT * FROM t_jem_special_days ORDER BY id')->loadAssocList();
    }

    public function testIcsOnlyExcludesExactLocalMidnightFromSpecialDays(): void
    {
        Factory::$config->set('offset', 'Europe/Amsterdam');
        $controller = (new ReflectionClass(JemControllerImport::class))->newInstanceWithoutConstructor();
        $cases = [
            'date' => [';VALUE=DATE:20270405', ';VALUE=DATE:20270406', '2027-04-05'],
            'multiple' => [';VALUE=DATE:20270405', ';VALUE=DATE:20270408', '2027-04-07'],
            'midnight' => [';TZID=Europe/Amsterdam:20270405T000000', ';TZID=Europe/Amsterdam:20270406T000000', '2027-04-05'],
            'utc' => [':20270426T220000Z', ':20270427T220000Z', '2027-04-27'],
            'summer time' => [':20270327T230000Z', ':20270328T220000Z', '2027-03-28'],
            'winter time' => [':20271030T220000Z', ':20271031T230000Z', '2027-10-31'],
            'evening' => [':20270405T200000', ':20270406T000000', '2027-04-05'],
            'one second' => [':20270405T200000', ':20270406T000001', '2027-04-06'],
            'one minute' => [':20270405T200000', ':20270406T000100', '2027-04-06'],
            'whole hour' => [':20270405T200000', ':20270406T180000', '2027-04-06'],
            'same day' => [':20270405T000000', ':20270405T000000', '2027-04-05'],
            'no end' => [':20270405T200000', '', '2027-04-05'],
        ];
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//JEM//EN'];
        $expected = [];
        foreach ($cases as $name => [$start, $end, $lastDay]) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . count($lines) . '@example.org';
            $lines[] = 'SUMMARY:' . $name;
            $lines[] = 'DTSTART' . $start;
            if ($end !== '') {
                $lines[] = 'DTEND' . $end;
            }
            $lines[] = 'END:VEVENT';
            $expected[$name] = $lastDay;
        }
        $lines[] = 'END:VCALENDAR';
        $ics = implode("\r\n", $lines) . "\r\n";
        $file = tempnam(sys_get_temp_dir(), 'jem-ics-');
        try {
            file_put_contents($file, $ics);
            $preview = (new ReflectionMethod($controller, 'buildSpecialDaysIcsPreview'))
                ->invoke($controller, ['tmp_name' => $file], self::OPTIONS);
        } finally {
            unlink($file);
        }

        self::assertSame(0, $preview['error_count']);
        $store = new ReflectionMethod($controller, 'storeSpecialDaysRecords');
        self::assertSame(count($cases), $store->invoke($controller, $preview['records'], false)['added']);
        self::assertSame(count($cases), $store->invoke($controller, $preview['records'], false)['ignored']);
        self::assertSame($expected, array_column($this->stored(), 'end_date', 'title'));
        self::assertSame($expected, array_column($preview['source_records'], 'DTEND', 'SUMMARY'));
        $events = (new ReflectionMethod($controller, 'parseExternalIcsEvents'))->invoke($controller, $ics);
        $direct = new ReflectionMethod($controller, 'normaliseSpecialDaysIcsEvent');
        foreach ($events as $event) {
            $record = $direct->invoke($controller, $event, self::OPTIONS, 1)['record'];
            self::assertSame($expected[$record['title']], $record['end_date'], $record['title']);
        }
    }

    public function testInvalidRulesAreSkippedWithoutWideningTheDateRange(): void
    {
        foreach (['Sundey', '7', '1.7', 'Sun|oops', ';;;'] as $value) {
            $data = self::DAY + ['weekdays' => $value, 'end_date' => '2028-03-05'];
            self::assertSame('error', JemSpecialDayImport::importRow($data, false, 12, 23, self::NOW));
        }
        self::assertCount(5, Factory::$application->messages);
        self::assertStringContainsString('12', Factory::$application->messages[0][0]);
        self::assertSame([], $this->stored());

        $data = self::DAY + ['weekdays' => '0,Sun;Mon|Thursday 6', 'end_date' => ''];
        self::assertSame('added', JemSpecialDayImport::importRow($data, false, 13, 23, self::NOW));
        self::assertSame('0,1,4,6', $this->stored()[0]['weekdays']);
        self::assertSame('2028-02-29', $this->stored()[0]['end_date']);
    }

    public function testTypePairMustReferToOneConfiguredType(): void
    {
        foreach ([4, 99, '5.1'] as $id) {
            $row = JemSpecialDayImport::prepare(self::DAY + ['day_type_id' => $id], self::OPTIONS, 2);
            self::assertFalse($row['valid']);
            self::assertNotEmpty($row['preview']['notes']);
        }
        $row = JemSpecialDayImport::prepare(self::DAY + ['day_type_id' => 5], self::OPTIONS, 2);
        self::assertTrue($row['valid']);
        self::assertSame('Closed', $row['record']['day_type']);
        self::assertSame(5, (int) $row['record']['day_type_id']);
    }

    public function testDirectAndPreviewImportsShareFieldsAndDuplicateDetection(): void
    {
        $columns = JemSpecialDayImport::header(['Summary', 'Type', 'Date', 'List dates', 'View level', 'article_id', 'url', 'country']);
        $data = array_combine($columns, ['Day', 'Holiday', '2028-02-29', '0', '2', '8', 'https://example.org/a', 'es']);
        self::assertSame('added', JemSpecialDayImport::importRow($data, false, 2, 23, self::NOW));
        $row = JemSpecialDayImport::prepare($data, self::OPTIONS, 2);
        self::assertSame('ignored', JemSpecialDayImport::store($row['record'], false, 23, self::NOW));
        self::assertSame('ignored', JemSpecialDayImport::importRow($data, false, 3, 23, self::NOW));
        [$saved] = $this->stored();
        self::assertSame('ES', $saved['country']);
        self::assertSame(0, (int) $saved['show_dates']);
        self::assertSame(2, (int) $saved['access']);
        self::assertSame(8, (int) $saved['article_id']);
        self::assertSame($data['url'], $saved['url']);
        $data['url'] = 'https://example.org/b';
        self::assertSame('added', JemSpecialDayImport::importRow($data, false, 4, 23, self::NOW));
        self::assertCount(2, $this->stored());
    }

    public function testPartialUpdateDoesNotRecreateADeletedRowOrSwapAnUnmappedDate(): void
    {
        $data = self::DAY + ['end_date' => '2028-03-15'];
        self::assertSame('added', JemSpecialDayImport::importRow($data, false, 2, 23, self::NOW));
        $id = $this->stored()[0]['id'];
        $row = JemSpecialDayImport::prepare(['id' => $id, 'start_date' => '2028-03-10'], self::OPTIONS, 2);
        self::assertTrue($row['valid']);
        $this->db->setQuery("UPDATE t_jem_special_days SET end_date='2028-03-01'")->execute();
        self::assertSame('error', JemSpecialDayImport::store($row['record'], true, 23, self::NOW));
        self::assertSame('2028-02-29', $this->stored()[0]['start_date']);
        self::assertSame('2028-03-01', $this->stored()[0]['end_date']);

        $row = JemSpecialDayImport::prepare(['id' => $id] + $data, self::OPTIONS, 2);
        self::assertTrue($row['valid']);
        $this->db->setQuery('DELETE FROM t_jem_special_days')->execute();
        self::assertSame('error', JemSpecialDayImport::store($row['record'], true, 23, self::NOW));
        self::assertSame([], $this->stored());
    }

    public function testLaterRowsCannotSilentlyLoseTheirWeekdayFilter(): void
    {
        $controller = (new ReflectionClass(JemControllerImport::class))->newInstanceWithoutConstructor();
        $preview = new ReflectionMethod($controller, 'buildSpecialDaysPreviewFromRecords');
        $rows = [self::DAY, self::DAY + ['weekdays' => 'Sundey'], self::DAY + ['weekdays' => 'Sunday']];
        $result = $preview->invoke($controller, $rows, self::OPTIONS);
        self::assertSame(1, $result['error_count']);
        self::assertSame(['', '0'], array_column($result['records'], 'weekdays'));
    }

    public function testRemappedUpdateDistinguishesMissingColumnsFromEmptyCells(): void
    {
        $data = self::DAY + [
            'weekdays' => 'Sunday', 'country' => 'ES', 'end_date' => '2028-03-12', 'show_dates' => 0,
            'description' => 'First', 'access' => 2, 'url' => 'https://example.org/day',
        ];
        self::assertSame('added', JemSpecialDayImport::importRow($data, false, 2, 23, self::NOW));
        $id = $this->stored()[0]['id'];
        $controller = (new ReflectionClass(JemControllerImport::class))->newInstanceWithoutConstructor();
        $preview = new ReflectionMethod($controller, 'buildSpecialDaysPreviewFromRecords');
        $rows = [['id' => $id, 'title' => 'Updated', 'weekdays' => '', 'description' => '', 'published' => '0']];
        $result = $preview->invoke($controller, $rows, self::OPTIONS);
        self::assertSame(1, $result['valid_count']);
        self::assertNotEmpty($result['rows'][0]['notes']);
        $this->db->setQuery("UPDATE t_jem_special_days SET country='PT'")->execute();
        self::assertSame('updated', JemSpecialDayImport::store($result['records'][0], true, 23, self::NOW));
        [$saved] = $this->stored();
        self::assertSame('Updated', $saved['title']);
        self::assertSame('PT', $saved['country']);
        self::assertSame('Closed', $saved['day_type']);
        self::assertSame('2028-03-12', $saved['end_date']);
        self::assertSame('https://example.org/day', $saved['url']);
        self::assertSame(2, (int) $saved['access']);
        self::assertSame(0, (int) $saved['show_dates']);
        self::assertSame(0, (int) $saved['published']);
        self::assertSame('', $saved['weekdays']);
        self::assertSame('', $saved['description']);

        $partial = ['id' => $id, 'start_date' => '2028-04-01'];
        self::assertSame('error', JemSpecialDayImport::importRow($partial, true, 2, 23, self::NOW));
        self::assertSame([$saved], $this->stored());
        $partial['end_date'] = '';
        self::assertSame('updated', JemSpecialDayImport::importRow($partial, true, 3, 23, self::NOW));
        self::assertSame('2028-04-01', $this->stored()[0]['end_date']);
    }
}
