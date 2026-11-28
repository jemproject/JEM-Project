<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Admission between preview and confirmation must not release already occupied capacity. */
final class CancellationAdmissionBoundaryTest extends TestCase
{
    /** @return void Exercise free, priced and area reservations with full and partial cancellation. */
    public function testAdmissionWinsOverAStaleCancellationReview(): void
    {
        $root = (string) getenv('JEM_TEST_JOOMLA_ROOT');
        if (!$root || getenv('JEM_TEST_PRICED_CANCELLATION') !== '1') {
            self::markTestSkipped('Requires disposable SQL database opt-in and Joomla libraries.');
        }
        $process = proc_open([PHP_BINARY, JEM_TEST_ROOT . '/tests/Support/cancellation_admission_probe.php',
            $root, JEM_TEST_ROOT], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output . $error);
        $report = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(6, $report['cases']);
        foreach ($report['cases'] as $case => $result) {
            self::assertTrue($result['rejected'], $case . ': used ticket cancellation accepted');
            self::assertTrue($result['unchanged'], $case . ': reservation, items, allocation or history changed');
            self::assertNotEmpty($result['message'], $case . ': missing rejection explanation');
        }
    }
}
