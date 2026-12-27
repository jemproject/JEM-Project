<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** First-weekday inheritance must agree across visible dates, queries and navigation. */
final class CalendarFirstWeekdayTest extends TestCase
{
    /** @return void Explicit choices win; invalid or absent choices inherit without casts to Sunday. */
    public function testPolicyAndCalendarConsumers(): void
    {
        $cases = [];
        $expected = [];
        foreach ([0, 1] as $global) {
            foreach ([null, '', 'bad', 2, -1, false, [], 0, '0', 1, '1'] as $value) {
                $cases[] = ['global' => $global, 'params' => ['firstweekday' => $value]];
                $expected[] = match ($value) {
                    0, '0' => 0,
                    1, '1' => 1,
                    default => $global,
                };
            }
        }
        $results = $this->probe($cases);
        foreach ($results as $index => $result) {
            $first = $expected[$index];
            self::assertSame($first, $result['resolved']);
            self::assertSame($first, $result['pdf']);
            self::assertSame($cases[$index]['global'], $result['globalOnly']);
            foreach ($result['consumers'] as $view => $actual) {
                self::assertSame($first, $actual, $view);
            }
            self::assertSame($first === 0 ? '2026-11-22' : '2026-11-23', $result['period']['start']);
            self::assertSame($first === 0 ? '2026-11-28' : '2026-11-29', $result['period']['end']);
            $html = $result['monthlyHtml'];
            self::assertStringContainsString('Sun', $html);
            self::assertStringContainsString('Mon', $html);
            self::assertTrue($first === 0 ? strpos($html, 'Sun') < strpos($html, 'Mon') : strpos($html, 'Mon') < strpos($html, 'Sun'));
        }
    }

    /** @return void Broken/missing global configuration keeps the Monday installation default. */
    public function testInvalidGlobalFallback(): void
    {
        $cases = [[], ['global' => null], ['global' => 'bad'], ['global' => 2], ['global' => ''], ['global' => false]];
        foreach ($this->probe($cases) as $result) {
            self::assertSame(1, $result['resolved']);
            self::assertSame(1, $result['pdf']);
            self::assertSame(1, $result['module']);
        }
    }

    /** @return void Preserve every supported explicit module day across all three module layouts. */
    public function testModuleSevenDaysAndInheritance(): void
    {
        $cases = [];
        $expected = [];
        foreach ([0, 1] as $global) {
            foreach ([null, '', 'bad', 7, -1, false, 0, '0', 1, '1', 2, '2', 3, '3', 4, '4', 5, '5', 6, '6'] as $day) {
                // An unrelated menu option must never replace this module's global fallback.
                $cases[] = ['global' => $global, 'params' => ['first_day' => $day, 'firstweekday' => 1 - $global]];
                $expected[] = in_array($day, [0, '0', 1, '1', 2, '2', 3, '3', 4, '4', 5, '5', 6, '6'], true) ? (int) $day : $global;
            }
        }
        $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        foreach ($this->probe($cases) as $index => $result) {
            self::assertSame($expected[$index], $result['module']);
            foreach ($result['moduleHeaders'] as $layout => $html) {
                preg_match('/<(?:th|li)[^>]*abbr="([^"]+)"/', $html, $match);
                self::assertSame($names[$expected[$index]], $match[1] ?? null, $layout);
            }
        }
    }

    /** @return void Changing the first visible day does not change the requested ISO week. */
    public function testIsoYearBoundaryPeriods(): void
    {
        $specs = [
            [2026, 53, 0, '2026-12-27', '2027-01-02'],
            [2026, 53, 1, '2026-12-28', '2027-01-03'],
            [2027, 1, 0, '2027-01-03', '2027-01-09'],
            [2027, 1, 1, '2027-01-04', '2027-01-10'],
            [2030, 1, 0, '2029-12-30', '2030-01-05'],
            [2030, 1, 1, '2029-12-31', '2030-01-06'],
        ];
        $cases = array_map(static fn ($s) => ['global' => $s[2], 'params' => ['firstweekday' => ''],
            'input' => ['yearID' => $s[0], 'weekID' => $s[1]]], $specs);
        foreach ($this->probe($cases) as $index => $result) {
            [$year, $week, $first, $start, $end] = $specs[$index];
            self::assertSame(['year' => $year, 'week' => $week, 'start' => $start, 'end' => $end], $result['period']);
        }
    }

    /** @return void A Sunday boundary routes to the matching displayed week and preserves scope. */
    public function testNavigationFollowsResolvedWeekday(): void
    {
        $cases = [
            ['global' => 0, 'redirect' => true],
            ['global' => 1, 'redirect' => true],
            ['global' => 0, 'params' => ['firstweekday' => 1], 'redirect' => true],
            ['global' => 1, 'params' => ['firstweekday' => 0], 'redirect' => true],
        ];
        foreach ($this->probe($cases) as $index => $result) {
            $sunday = in_array($index, [0, 3], true);
            self::assertSame($sunday ? '2027' : '2026', $result['redirect']['yearID']);
            self::assertSame($sunday ? '01' : '53', $result['redirect']['weekID']);
            self::assertSame('archive', $result['redirect']['task']);
            self::assertSame('17', $result['redirect']['Itemid']);
            self::assertArrayNotHasKey('modjemcal_month', $result['redirect']);
        }
    }

    /** @return void All menu/module forms expose inheritance without discarding saved choices. */
    public function testMenuAndModuleOptions(): void
    {
        $files = ['site/views/calendar/tmpl/default.xml', 'site/views/category/tmpl/calendar.xml',
            'site/views/venue/tmpl/calendar.xml', 'site/views/weekcal/tmpl/default.xml',
            'site/views/annualcalendar/tmpl/default.xml', 'modules/mod_jem_cal/mod_jem_cal.xml'];
        foreach ($files as $file) {
            $xml = simplexml_load_file(JEM_TEST_ROOT . '/' . $file);
            self::assertNotFalse($xml);
            $module = str_starts_with($file, 'modules/');
            $field = $xml->xpath('//field[@name="' . ($module ? 'first_day' : 'firstweekday') . '"]')[0];
            self::assertSame('', (string) $field['default']);
            self::assertSame('JGLOBAL_USE_GLOBAL', (string) $field->option[0]);
            self::assertSame('', (string) $field->option[0]['value']);
            $choices = array_map(static fn ($option) => (string) $option['value'], $field->xpath('option'));
            self::assertSame($module ? ['', '0', '1', '2', '3', '4', '5', '6'] : ['', '0', '1'], $choices);
        }
    }

    /** @return void Form and database defaults agree without a data migration. */
    public function testGlobalDefaultMatchesInstall(): void
    {
        $xml = simplexml_load_file(JEM_TEST_ROOT . '/admin/models/forms/settings.xml');
        self::assertSame('1', (string) $xml->xpath('//field[@name="weekdaystart"]')[0]['default']);
        self::assertMatchesRegularExpression("/\('weekdaystart',\\s*'1'\)/", file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql'));
    }

    /** @return void Calendar/agenda projections resolve the same Sunday flag in both layouts. */
    public function testWeekTemplateProjectionFlags(): void
    {
        foreach (['default.php', 'responsive/default.php'] as $layout) {
            $source = file_get_contents(JEM_TEST_ROOT . '/site/views/weekcal/tmpl/' . $layout);
            self::assertSame(2, substr_count($source, 'JemHelper::firstWeekDay($this->params) === 0'));
            self::assertStringNotContainsString("->get('firstweekday'", $source);
        }
    }

    /**
     * Exercise actual policies, query periods and rendering with isolated services.
     *
     * @param array $cases Local/global and request combinations.
     * @return array Outputs captured without HTTP or a database.
     */
    private function probe(array $cases): array
    {
        if (!is_file(rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\') . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to a Joomla library tree.');
        }
        $process = proc_open([PHP_BINARY, JEM_TEST_ROOT . '/tests/Support/calendar_first_weekday_probe.php', JEM_TEST_ROOT],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($cases, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . substr($output, 0, 600));
        $results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(count($cases), $results);
        return $results;
    }
}
