<?php
declare(strict_types=1);

use JemProject\Tests\AttendeeBatch\StoredModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real 5.0.2 batch queries in SQLite; row locking and concurrent MySQL requests are not simulated. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AttendeeBatchCapacityTest extends TestCase
{
    private object $db;

    /** @return void Create only in-memory fixture tables, using Joomla's native query builder. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires JEM_TEST_JOOMLA_ROOT and pdo_sqlite.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require JEM_TEST_ROOT . '/tests/Support/attendee_batch_environment.php';
        JemProject\Tests\AttendeeBatch\bootstrap($root);
        $this->db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends Joomla\Database\Sqlite\SqliteDriver {
            public bool $failUpdate = false;

            /** @return bool PDO suffices for this isolated database. */
            public static function isSupported() { return extension_loaded('pdo_sqlite'); }
            /** @param string $text Literal. @param bool $extra LIKE flag. @return string */
            public function escape($text, $extra = false)
            {
                $this->connect();
                return substr($this->connection->quote((string) $text), 1, -1);
            }
            /** @param mixed $query Actual production SQL. @param int $offset Offset. @param int $limit Limit. @return static */
            public function setQuery($query, $offset = 0, $limit = 0)
            {
                if ($this->failUpdate && str_starts_with((string) $query, 'UPDATE #__jem_register')) {
                    throw new RuntimeException('Injected database failure');
                }
                // Only dialect adaptation: SQLite has scalar MAX but no row-level FOR UPDATE.
                return parent::setQuery(str_replace([' FOR UPDATE', 'GREATEST('], ['', 'MAX('], (string) $query), $offset, $limit);
            }
        };
        Factory::$container = new Joomla\DI\Container();
        Factory::$container->set('DatabaseDriver', $this->db);
        $this->sql('CREATE TABLE #__jem_events (id INTEGER PRIMARY KEY, event_status TEXT, maxplaces INTEGER, reservedplaces INTEGER)');
        $this->sql('CREATE TABLE #__jem_register (id INTEGER PRIMARY KEY, event INTEGER, uid INTEGER, status INTEGER, waiting INTEGER, places INTEGER)');
    }

    /** @param string $sql Fixture SQL. @return void */
    private function sql(string $sql): void { $this->db->setQuery($sql)->execute(); }

    /** @param int $maximum Capacity. @param int $reserved Organiser holds. @param int $places Third registration quantity. @return void */
    private function fixture(int $maximum = 2, int $reserved = 0, int $places = 1): void
    {
        $this->sql("INSERT INTO #__jem_events VALUES (1, 'scheduled', $maximum, $reserved), (2, 'scheduled', 100, 0)");
        $this->sql("INSERT INTO #__jem_register VALUES (1,1,101,1,0,1),(2,1,102,1,0,1),(3,1,103,-1,0,$places),(4,1,104,0,0,1),(5,2,105,1,0,90)");
    }

    /** @return array Exact persisted registration snapshot, including the other event. */
    private function rows(): array
    {
        return $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList();
    }

    /** @return iterable Capacity boundaries and mixed selections, measured in places rather than users. */
    public static function capacities(): iterable
    {
        yield 'full' => [2, 0, 1, [3], false, 2];
        yield 'exact fit' => [3, 0, 1, [3], true, 3];
        yield 'unlimited' => [0, 40, 1, [3,4], true, 4];
        yield 'organiser holds' => [3, 1, 1, [3], false, 2];
        yield 'organiser holds exact fit' => [4, 1, 1, [3], true, 3];
        yield 'whole batch rejected' => [3, 0, 1, [3,4], false, 2];
        yield 'whole batch exact fit' => [4, 0, 1, [3,4], true, 4];
        yield 'multiple places exceed limit' => [3, 0, 2, [3], false, 2];
        yield 'multiple places fit' => [4, 0, 2, [3], true, 4];
        yield 'confirmed selected once' => [3, 0, 1, [1,3], true, 3];
        yield 'duplicate selected once' => [3, 0, 1, [3,3], true, 3];
        yield 'legacy zero places means one' => [2, 0, 0, [3], false, 2];
        yield 'negative holds cannot increase capacity' => [2, -1, 1, [3], false, 2];
        yield 'retain existing overcapacity' => [1, 0, 1, [1,2], true, 2];
    }

    /** @param int $maximum Capacity. @param int $reserved Holds. @param int $places Quantity. @param array $ids Selection. @param bool $expected Success. @param int $used Final occupancy. @return void */
    #[DataProvider('capacities')]
    public function testCapacityIsCheckedBeforeAnyWrite(int $maximum, int $reserved, int $places, array $ids, bool $expected, int $used): void
    {
        $this->fixture($maximum, $reserved, $places);
        $before = $this->rows();
        $model = new StoredModel();
        self::assertSame($expected, $model->setStatus($ids, 1, 1), $model->getError());
        self::assertSame($used, (int) $this->db->setQuery('SELECT SUM(MAX(places,1)) FROM #__jem_register WHERE event=1 AND status=1 AND waiting=0')->loadResult());
        self::assertSame($before[4], $this->rows()[4], 'Another event must not be affected.');
        if (!$expected) {
            self::assertSame($before, $this->rows(), 'No selected registration may be partially confirmed.');
            self::assertSame(Text::_('COM_JEM_ATTENDEES_SETATTENDING_CAPACITY_EXCEEDED'), $model->getError());
        } else {
            self::assertSame('', $model->getError());
        }
    }

    /** @return iterable Non-confirmation actions remain possible when the event is full. */
    public static function otherStatuses(): iterable
    {
        yield 'cancel' => [-1, -1, 0];
        yield 'invite' => [0, 0, 0];
        yield 'waiting' => [2, 1, 1];
    }

    /** @param int $target Logical status. @param int $stored Stored status. @param int $waiting Waiting flag. @return void */
    #[DataProvider('otherStatuses')]
    public function testCapacityDoesNotBlockOtherActions(int $target, int $stored, int $waiting): void
    {
        $this->fixture();
        $model = new StoredModel();
        self::assertTrue($model->setStatus([1], $target, 1), $model->getError());
        $row = $this->rows()[0];
        self::assertSame($stored, (int) $row['status']);
        self::assertSame($waiting, (int) $row['waiting']);
    }

    /** @return void Waiting registrations do not consume confirmed capacity, but promotion does. */
    public function testWaitingPlacesAreCountedOnlyWhenConfirmed(): void
    {
        $this->fixture(3);
        $this->sql('UPDATE #__jem_register SET status=1, waiting=1, places=20 WHERE id=4');
        $model = new StoredModel();
        self::assertTrue($model->setStatus([3], 1, 1));
        $before = $this->rows();
        self::assertFalse($model->setStatus([4], 1, 1));
        self::assertSame($before, $this->rows());
    }

    /** @return iterable Suspended events must remain protected even with spare capacity. */
    public static function suspended(): iterable
    {
        yield ['cancelled'];
        yield ['postponed'];
    }

    /** @param string $status Event lifecycle. @return void */
    #[DataProvider('suspended')]
    public function testSuspensionStillBlocksNewConfirmations(string $status): void
    {
        $this->fixture(10);
        $this->sql("UPDATE #__jem_events SET event_status='$status' WHERE id=1");
        $before = $this->rows();
        $model = new StoredModel();
        self::assertFalse($model->setStatus([3], 1, 1));
        self::assertSame($before, $this->rows());
        self::assertNotSame('', $model->getError());
    }

    /** @return void A store failure rolls back and permits a later valid operation. */
    public function testDatabaseErrorLeavesSelectionUnchanged(): void
    {
        $this->fixture(4);
        $before = $this->rows();
        $model = new StoredModel();
        $this->db->failUpdate = true;
        self::assertFalse($model->setStatus([3,4], 1, 1));
        self::assertSame(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'), $model->getError());
        self::assertSame($before, $this->rows());
        $this->db->failUpdate = false;
        self::assertTrue((new StoredModel())->setStatus([3,4], 1, 1));
    }
}
