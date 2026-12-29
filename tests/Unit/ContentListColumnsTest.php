<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ContentListColumnsTest extends TestCase
{
    /** Check the HTML produced by the plugin with Joomla services isolated. */
    public function testTableHeadersMatchEventCellsAndEmptyTableSpan(): void
    {
        require_once JEM_TEST_ROOT . '/tests/Support/title_rendering_stubs.php';
        define('JPATH_BASE', JPATH_SITE);
        require_once JEM_TEST_ROOT . '/plugins/plg_content_jemlistevents/jemlistevents.php';

        $class = new ReflectionClass(PlgContentJemlistevents::class);
        $plugin = $class->newInstanceWithoutConstructor();
        $display = $class->getMethod('_display');
        $defaults = $class->getStaticPropertyValue('optionDefaults');
        $event = (object) [
            'title' => 'Alternative Night',
            'event_status' => 'cancelled',
            'slug' => '1:alternative-night',
            'dates' => '2026-12-27',
            'times' => '12:20:00',
            'enddates' => '2026-12-27',
            'endtimes' => '14:00:00',
            'venue' => 'Crash',
            'venueslug' => '1:crash',
            'categories' => [],
        ];
        $headers = [
            'eventtitle' => 'COM_JEM_TITLE',
            'eventdate' => 'COM_JEM_DATE',
            'eventdatetime' => 'COM_JEM_DATE',
            'eventtime' => 'COM_JEM_STARTTIME_SHORT',
            'eventvenue' => 'COM_JEM_VENUE',
            'eventcategory' => 'COM_JEM_CATEGORY',
        ];

        foreach ($this->columnOptions() as $options) {
            $params = $options + $defaults;
            $context = http_build_query($options);
            $html = $display->invoke($plugin, [$event], $params, 0);
            preg_match_all('/<th>([^<]+)<\/th>/', $html, $labels);
            preg_match_all('/<td class="([^"]+)" data-label="([^"]+)"/', $html, $cells);
            $expected = array_map(static fn ($cell) => $headers[$cell], $cells[1]);
            self::assertSame($expected, $labels[1], $context);
            foreach ($cells[1] as $i => $cell) {
                if ($cell === 'eventdatetime') {
                    self::assertSame('COM_JEM_DATE', $cells[2][$i], $context);
                }
            }

            self::assertSame($expected ? 1 : 0, substr_count($html, 'COM_JEM_EVENT_STATUS_CANCELLED'), $context);
            if ($options['title'] === 'link') {
                self::assertStringContainsString('</a> <span>COM_JEM_EVENT_STATUS_CANCELLED</span></td>', $html, $context);
            }

            $empty = $display->invoke($plugin, [], $params, 0);
            self::assertStringContainsString('colspan="' . max(1, count($expected)) . '"', $empty, $context);
        }
    }

    /** @return iterable<array<string, string>> All supported column display options. */
    private function columnOptions(): iterable
    {
        $options = [[]];
        foreach (['title', 'show_date', 'show_venue', 'show_category', 'show_time', 'show_enddatetime'] as $key) {
            $values = in_array($key, ['show_time', 'show_enddatetime'], true) ? ['on', 'off'] : ['on', 'off', 'link'];
            $next = [];
            foreach ($options as $option) {
                foreach ($values as $value) {
                    $next[] = $option + [$key => $value];
                }
            }
            $options = $next;
        }

        return $options;
    }
}
