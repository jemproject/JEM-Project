<?php

declare(strict_types=1);

use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the actual module formatter with a controlled clock and real English language strings. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class JubileeRelativeDateTest extends TestCase
{
    private string $serverTimezone;
    private ReflectionMethod $formatter;

    /** @return void Load isolated boundaries and the complete production helper. */
    protected function setUp(): void
    {
        $this->serverTimezone = date_default_timezone_get();
        require_once JEM_TEST_ROOT . '/tests/Support/jubilee_relative_date_stubs.php';
        Text::$strings = parse_ini_file(
            JEM_TEST_ROOT . '/modules/mod_jem_jubilee/language/en-GB/mod_jem_jubilee.ini',
            false,
            INI_SCANNER_RAW
        );
        require_once JEM_TEST_ROOT . '/modules/mod_jem_jubilee/helper.php';
        $this->formatter = new ReflectionMethod(ModJemJubileeHelper::class, '_format_date_time');
    }

    /** @return void Restore the process timezone after every scenario. */
    protected function tearDown(): void
    {
        date_default_timezone_set($this->serverTimezone);
    }

    /**
     * Calendar-day differences must not depend on the PHP server zone or a user override.
     *
     * @param string $today Controlled local current date.
     * @param string $date Event start date, without timezone information.
     * @param string $expected Expected English relative label.
     * @return void
     */
    #[DataProvider('calendarDates')]
    public function testRelativeDatesUseOneCalendarTimezone(string $today, string $date, string $expected): void
    {
        Date::$today = $today;
        $row = (object) ['dates' => $date, 'enddates' => '2029-01-10', 'times' => '19:00:00', 'endtimes' => '21:00:00'];
        foreach (['UTC', 'Europe/Madrid', 'America/New_York'] as $serverZone) {
            date_default_timezone_set($serverZone);
            foreach (['UTC', 'Europe/Amsterdam', 'Europe/Madrid', 'America/New_York', 'Asia/Kolkata', 'Pacific/Kiritimati', 'Pacific/Honolulu'] as $localZone) {
                foreach ([false, true] as $userOverride) {
                    Factory::$siteZone = $userOverride ? 'UTC' : $localZone;
                    Factory::$userZone = $userOverride ? $localZone : null;
                    $context = $serverZone . ' / ' . $localZone . ' / override=' . (int) $userOverride;
                    self::assertSame([$expected, '19:00:00'], $this->formatter->invoke(null, $row, 2), $context);
                    // This fix must not change the absolute-date mode or its end-time output.
                    $absolute = Text::sprintf('MOD_JEM_JUBILEE_FROM_UNTIL', $date, $row->enddates);
                    self::assertSame([$absolute, '19:00:00&nbsp;-&nbsp;21:00:00'], $this->formatter->invoke(null, $row, 1), $context);
                }
            }
        }
    }

    /** @return iterable<string,array{string,string,string}> Past/future, plural, adjacent-day, leap-year and DST cases. */
    public static function calendarDates(): iterable
    {
        yield 'exact one year' => ['2026-11-15', '2025-11-15', '1 year ago'];
        yield 'exact three years' => ['2026-11-15', '2023-11-15', '3 years ago'];
        yield 'five months' => ['2026-11-15', '2026-06-01', '5 months ago'];
        yield '32 days' => ['2026-11-15', '2026-10-14', '32 days ago'];
        yield 'over two years' => ['2026-11-15', '2024-08-15', 'More than 2 years ago'];
        yield 'yesterday' => ['2026-11-15', '2026-11-14', 'Yesterday'];
        yield 'today' => ['2026-11-15', '2026-11-15', 'Today'];
        yield 'tomorrow' => ['2026-11-15', '2026-11-16', 'Tomorrow'];
        yield 'future one year' => ['2026-11-15', '2027-11-15', '1 year ahead'];
        yield 'future 32 days' => ['2026-11-15', '2026-12-17', '32 days ahead'];
        yield 'future five months' => ['2026-11-15', '2027-05-01', '5 months ahead'];
        yield 'nearly one year' => ['2026-11-15', '2025-12-15', 'Nearly 1 year ago'];
        yield 'nearly two years' => ['2026-11-15', '2024-12-15', 'Nearly 2 years ago'];
        yield 'two months' => ['2026-11-15', '2026-09-15', '2 months ago'];
        yield 'one month uses days' => ['2026-11-15', '2026-10-15', '31 days ago'];
        yield 'leap anniversary' => ['2028-02-29', '2024-02-29', '4 years ago'];
        yield 'DST spring yesterday' => ['2026-03-30', '2026-03-29', 'Yesterday'];
        yield 'DST autumn tomorrow' => ['2026-10-25', '2026-10-26', 'Tomorrow'];
    }
}
