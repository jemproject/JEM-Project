<?php

declare(strict_types=1);

use Joomla\CMS\MVC\Model\ListModel;
use Joomla\CMS\MVC\Model\State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise real JEM/Joomla pagination with deterministic rows; no site or database is changed. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventslistLoadMoreOffsetTest extends TestCase
{
    /** @return void Load the checkout model with the installed Joomla library implementation. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Requires JEM_TEST_JOOMLA_ROOT; no installed site is changed.');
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
        require_once JEM_TEST_ROOT . '/site/classes/loadmorerequestpolicy.class.php';
    }

    /** Menu-only archive mode must apply before the first query and survive incremental requests. */
    public function testArchiveOnlyMenuResolvesTheSameTaskForAllListPages(): void
    {
        $app = new class {
            public Joomla\Input\Input $input;
            public array $query = ['option' => 'com_jem', 'view' => 'eventslist'];
            public Joomla\Registry\Registry $params;

            public function getMenu(): self
            {
                return $this;
            }

            public function getActive(): self
            {
                return $this;
            }

            public function getParams(): Joomla\Registry\Registry
            {
                return $this->params;
            }
        };
        $app->input = new Joomla\Input\Input(['view' => 'eventslist']);
        $app->params = new Joomla\Registry\Registry(['show_archived_events' => '1']);
        Joomla\CMS\Factory::$application = $app;
        $model = (new ReflectionClass(JemModelEventslist::class))->newInstanceWithoutConstructor();

        self::assertSame('archive', $model->getEffectiveRequestTask());
        $app->input->set('task', 'loadmore');
        self::assertSame('archive', $model->getEffectiveRequestTask());
        self::assertSame('loadmore', $app->input->getCmd('task'));
        $app->input->set('task', '');
        self::assertSame('', $this->model(3)->getEffectiveRequestTask(), 'Derived list models keep their own rules.');
        $app->query['view'] = 'calendar';
        self::assertSame('', $model->getEffectiveRequestTask());
        $app->query['view'] = 'eventslist';
        $app->params->set('show_archived_events', '0');
        self::assertSame('', $model->getEffectiveRequestTask());
        $app->input->set('task', 'archive');
        self::assertSame('archive', $model->getEffectiveRequestTask());
        $app->input->set('task', 'loadmore');
        self::assertSame('', $model->getEffectiveRequestTask());
        $app->input->set('loadmore_context', 'archive');
        self::assertSame('archive', $model->getEffectiveRequestTask());
    }

    /** @param int $count Fixture rows. @return object Real model with only the data source replaced. */
    private function model(int $count): object
    {
        return new class ($count) extends JemModelEventslist {
            public int $totalCalls = 0;
            public bool $failNextRead = false;
            public array $reads = [];
            private array $rows = [];

            /** @param int $count Number of deterministic event rows. */
            public function __construct(int $count)
            {
                $this->state = new State();
                $this->__state_set = true;
                $this->context = 'eventslist.offset';
                $this->setState('list.start', 0);
                $this->setState('list.limit', 10);
                $this->setState('list.direction', 'ASC');
                for ($id = 1; $id <= $count; $id++) {
                    $this->rows[] = (object) ['id' => $id, 'title' => ($id % 2 ? 'event ' : 'copy ') . sprintf('%05d', $id)];
                }
            }

            /** @return array Fixture filter and order; production SQL and display decoration are outside this test. */
            public function matchingRows(): array
            {
                $search = (string) $this->getState('filter.filter_search', '');
                $rows = array_values(array_filter($this->rows, static fn ($row) => str_contains($row->title, $search)));
                return $this->getState('list.direction') === 'DESC' ? array_reverse($rows) : $rows;
            }

            /** @return string Placeholder query; ListModel still uses its real cache and offset logic. */
            protected function getListQuery()
            {
                return 'fixture rows';
            }

            /** @return int Count calls reveal when numbered-page clamping is used. */
            public function getTotal()
            {
                $this->totalCalls++;
                return count($this->matchingRows());
            }

            /** @return array Use the real Joomla loader without JEM presentation/ACL enrichment. */
            public function getItems()
            {
                return (new ReflectionMethod(ListModel::class, 'getItems'))->invoke($this);
            }

            /** @param mixed $query Fixture query. @param int $limitstart Offset. @param int $limit Row limit. @return array */
            protected function _getList($query, $limitstart = 0, $limit = 0)
            {
                if ($this->failNextRead) {
                    $this->failNextRead = false;
                    throw new LogicException('Fixture read failed.');
                }
                $this->reads[] = [(int) $limitstart, (int) $limit];
                return array_slice($this->matchingRows(), (int) $limitstart, $limit > 0 ? (int) $limit : null);
            }
        };
    }

    /** @return iterable<string, array{int, int, string, string}> Reported totals, boundaries, filtering and reverse order. */
    public static function listCases(): iterable
    {
        foreach ([0, 1, 10, 11, 20, 21, 33, 40] as $total) {
            foreach (['ASC', 'DESC'] as $direction) {
                yield "$total rows $direction" => [$total, 10, '', $direction];
            }
        }
        foreach (['ASC', 'DESC'] as $direction) {
            yield "nine filtered rows $direction" => [19, 5, 'copy', $direction];
        }
    }

    /** @return void Every matching row must appear exactly once and loading must terminate. */
    #[DataProvider('listCases')]
    public function testCompleteListHasNoGapsOrDuplicates(int $total, int $limit, string $filter, string $direction): void
    {
        $model = $this->model($total);
        $model->setState('list.limit', $limit);
        $model->setState('filter.filter_search', $filter);
        $model->setState('list.direction', $direction);
        $expected = array_column($model->matchingRows(), 'id');
        $ids = array_column($model->getItems(), 'id');
        $hasMore = count($ids) === $limit;
        $offset = $limit;
        $clicks = 0;
        while ($hasMore && $clicks++ < 12) {
            $page = $model->getEventsAjax($offset, $limit);
            $ids = array_merge($ids, array_column($page['items'], 'id'));
            $hasMore = $page['hasMore'];
            self::assertSame($hasMore ? $offset + $limit : null, $page['nextOffset']);
            $offset = $page['nextOffset'] ?? 0;
            self::assertSame(0, $model->getState('list.start'));
            self::assertSame($limit, $model->getState('list.limit'));
            self::assertSame($filter, $model->getState('filter.filter_search'));
            self::assertSame($direction, $model->getState('list.direction'));
        }
        self::assertFalse($hasMore, 'Load more must stop at the end of the matching list.');
        self::assertSame($expected, $ids, 'No matching event may be skipped or repeated.');
        self::assertSame(0, $model->totalCalls, 'Look-ahead loading must not invoke numbered-page total checks.');
    }

    /** @return iterable<string, array{int, int, int, array<int>}> Exact final batches from the report. */
    public static function tailCases(): iterable
    {
        yield 'forty events' => [40, 30, 10, range(31, 40)];
        yield 'thirty-three events' => [33, 30, 10, range(31, 33)];
        yield 'nine events' => [9, 5, 5, range(6, 9)];
    }

    /** @return void A last batch uses its requested offset, including when fewer than limit rows remain. */
    #[DataProvider('tailCases')]
    public function testLastBatchUsesTheExactOffset(int $total, int $offset, int $limit, array $expected): void
    {
        $model = $this->model($total);
        $page = $model->getEventsAjax($offset, $limit);
        self::assertSame($expected, array_column($page['items'], 'id'));
        self::assertSame([[$offset, $limit + 1]], $model->reads);
        self::assertFalse($page['hasMore']);
        self::assertNull($page['nextOffset']);
        self::assertSame(0, $model->totalCalls);
    }

    /** @return iterable<string, array{bool}> Both cache population orders. */
    public static function cacheOrders(): iterable
    {
        yield 'numbered first' => [true];
        yield 'incremental first' => [false];
    }

    /** @return void Normal navigation retains Joomla clamping without sharing the incremental row cache. */
    #[DataProvider('cacheOrders')]
    public function testNumberedAndIncrementalCachesStaySeparate(bool $numberedFirst): void
    {
        $model = $this->model(40);
        $model->setState('list.start', 30);
        $model->setState('list.limit', 11);
        $normal = static fn () => array_column($model->getItems(), 'id');
        $incremental = static fn () => array_column($model->getEventsAjax(30, 10)['items'], 'id');
        if ($numberedFirst) {
            self::assertSame(range(34, 40), $normal());
            self::assertSame(range(31, 40), $incremental());
        } else {
            self::assertSame(range(31, 40), $incremental());
            self::assertSame(range(34, 40), $normal());
        }
        self::assertSame(33, $model->getStart());
        self::assertSame(30, $model->getState('list.start'));
        self::assertSame(11, $model->getState('list.limit'));
    }

    /** @return void Exceptions restore the normal pagination mode and the caller's start and limit. */
    public function testFailedReadRestoresTheOriginalMode(): void
    {
        $model = $this->model(9);
        $model->setState('list.start', 7);
        $model->setState('list.limit', 5);
        $model->failNextRead = true;
        try {
            $model->getEventsAjax(5, 5);
            self::fail('The fixture exception must propagate.');
        } catch (LogicException $error) {
            self::assertSame('Fixture read failed.', $error->getMessage());
        }
        self::assertSame(7, $model->getState('list.start'));
        self::assertSame(5, $model->getState('list.limit'));
        self::assertSame(5, $model->getStart());
        self::assertSame(range(6, 9), array_column($model->getEventsAjax(5, 5)['items'], 'id'));
    }

    /** @return void An exhausted or stale offset yields an empty final batch rather than repeating the last page. */
    public function testOffsetPastTheEndDoesNotRepeatEvents(): void
    {
        $page = $this->model(33)->getEventsAjax(100, 10);
        self::assertSame([], $page['items']);
        self::assertFalse($page['hasMore']);
        self::assertNull($page['nextOffset']);
    }

    /** @return iterable<string, array{int, int, int, int, bool}> Existing resource bounds remain in force. */
    public static function boundedRequests(): iterable
    {
        yield 'negative and zero' => [-2, 0, 0, 1, true];
        yield 'limit cap' => [5, 101, 5, 100, true];
        yield 'offset cap' => [10001, 10, 10000, 10, false];
    }

    /** @return void Clamping requests still applies before exact incremental pagination. */
    #[DataProvider('boundedRequests')]
    public function testExistingRequestBoundsRemainEffective(int $offset, int $limit, int $start, int $size, bool $hasMore): void
    {
        $model = $this->model(10020);
        $page = $model->getEventsAjax($offset, $limit);
        self::assertSame([[$start, $size + 1]], $model->reads);
        self::assertSame(range($start + 1, $start + $size), array_column($page['items'], 'id'));
        self::assertSame($hasMore, $page['hasMore']);
        self::assertSame($hasMore ? $start + $size : null, $page['nextOffset']);
    }
}
