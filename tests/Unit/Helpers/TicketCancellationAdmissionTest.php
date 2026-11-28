<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/ticketservice.class.php';

/** Exact admission identity, not the reservation's aggregate status, governs reductions. */
final class TicketCancellationAdmissionTest extends TestCase
{
    /** @return iterable<string,array> Retained seats/pools, consumed seats/pools and expected decision. */
    public static function reductions(): iterable
    {
        yield 'unused numbered ticket' => [[10], ['area:1'=>1], [], [10], ['area:1'=>1], 1, true];
        yield 'used numbered ticket' => [[11], ['area:1'=>1], [], [10], ['area:1'=>1], 1, false];
        yield 'legacy admission lacks seat identity' => [[11], ['area:1'=>1], [], [], ['area:1'=>1], 1, false];
        yield 'cannot omit retained seat identity' => [null, ['area:1'=>1], [], [10], ['area:1'=>1], 1, false];
        yield 'unused general place' => [null, [], [], [], ['general'=>1], 1, true];
        yield 'all general places used' => [null, [], [], [], ['general'=>2], 2, false];
        yield 'unused area place' => [null, ['area:1'=>1], [], [], ['area:1'=>1], 1, true];
        yield 'used area cannot be exchanged' => [null, ['area:2'=>1], [], [], ['area:1'=>1], 1, false];
        yield 'unused commercial pool place' => [null, [], [['line_kind'=>'admission','capacity_pool_id'=>3,'quantity'=>1]], [], ['pool:3'=>1], 1, true];
        yield 'wrong commercial pool' => [null, [], [['line_kind'=>'admission','capacity_pool_id'=>4,'quantity'=>1]], [], ['pool:3'=>1], 1, false];
    }

    /** @return void Preserve admitted seats and per-pool quantities while permitting unused-place reductions. */
    #[DataProvider('reductions')]
    public function testReduction(?array $retained, array $areas, array $lines, array $used, array $pools, int $entered, bool $allowed): void
    {
        $db = new class($used, $pools, $entered) {
            public function __construct(private array $used, private array $pools, private int $entered) {}
            public function quote(string $value): string { return "'fixture'"; }
            public function setQuery(string $query): self { return $this; }
            public function loadObjectList(): array
            {
                return [(object) ['id'=>1,'action'=>'admission','quantity'=>$this->entered,
                    'seat_ids'=>json_encode($this->used),'allocations'=>json_encode($this->pools),
                    'amount'=>'0.00','currency'=>'EUR','occurred'=>'2026-11-28 12:00:00','actor_user_id'=>9,'method'=>'']];
            }
        };
        $before = (object) ['uid'=>2,'places'=>2,'status'=>1,'waiting'=>0,'reference'=>'fixture'];
        $after = clone $before;
        $after->places = 1;
        if (!$allowed) {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('COM_JEM_TK_ADMITTED_LOCKED');
        }
        (new JemTicketService($db))->assertCancellationAdmissions($before, $after, $retained, $areas, $lines);
        self::assertTrue($allowed);
    }
}
