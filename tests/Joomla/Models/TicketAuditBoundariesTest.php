<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Real SQL and Joomla ACL regressions for the ticketing audit boundaries. */
final class TicketAuditBoundariesTest extends TestCase
{
    /** @return void Keep invalid drafts, financial denials, new locators and internal failures contained. */
    public function testAuditedBoundaries(): void
    {
        $root = (string) getenv('JEM_TEST_JOOMLA_ROOT');
        if (!$root || getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires local Joomla and disposable SQL opt-in.');
        }
        $process = proc_open([PHP_BINARY, JEM_TEST_ROOT . '/tests/Support/ticket_audit_boundaries_probe.php', $root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output . $errors);
        $data = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        foreach (['normal_area_unpublish', 'normal_area_delete'] as $case) {
            self::assertTrue($data[$case]['layout_revision_changed']);
            self::assertSame(0, $data[$case]['copied_orphan_seats']);
            self::assertSame(4, $data[$case]['old_event_inventory_count']);
        }
        foreach (['front_center', 'center_center'] as $mode) {
            self::assertSame('standard', $data['allocation'][$mode]['chosen_type']);
            self::assertFalse($data['allocation'][$mode]['same_position_after_swapping_types']);
        }
        self::assertSame(2, $data['draft_cleanup']['active_positions']);
        self::assertSame(4, $data['draft_cleanup']['published_positions']);
        self::assertSame(['a'], $data['draft_cleanup']['geometry_areas']);
        self::assertTrue($data['orphan_publish_rejected']);
        self::assertTrue($data['orphan_pin_rejected']);
        self::assertTrue($data['repaired_publish']);
        self::assertSame(['a'], $data['canonical_area_code']);
        self::assertSame(4, $data['old_snapshot_after_cleanup']);
        self::assertTrue($data['native_joomla_acl']['component_finance_check']);
        self::assertFalse($data['native_joomla_acl']['category_finance_check']);
        self::assertFalse($data['native_joomla_acl']['ticket_desk_check']);
        self::assertFalse($data['native_joomla_acl']['event_finance_check']);
        self::assertSame('XES', $data['seat_reference_prefix']['seat_prefix']);
        self::assertTrue($data['existing_reference_preserved']);
        self::assertSame('YES', $data['lazy_reference_prefix']);
        self::assertTrue($data['lazy_reference_valid']);
        self::assertTrue($data['lazy_reference_preserved']);
        self::assertFalse($data['json_error']['success']);
        self::assertNull($data['json_error']['data']);
        self::assertStringNotContainsString('SQLSTATE', $data['json_error']['message']);
        self::assertStringNotContainsString('private_token', json_encode($data['json_error']));
        self::assertStringNotContainsString('demo_person', json_encode($data['json_error']));
        self::assertCount(1, $data['json_error']['logs']);
        self::assertStringContainsString('RuntimeException', $data['json_error']['logs'][0]);
    }
}
