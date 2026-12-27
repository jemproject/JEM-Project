<?php

declare(strict_types=1);

namespace JemProject\Tests\CalendarModule;

use PHPUnit\Framework\TestCase;

/** Exercise the native navigation blocks without booting a site or calling com_ajax. */
final class CalendarNavigationButtonsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $helper = file_get_contents(JEM_TEST_ROOT . '/modules/mod_jem_cal/helper.php');
        self::assertSame(1, preg_match('/public static function navigationButton\(.*?^    \}/ms', $helper, $match));
        eval('namespace ' . __NAMESPACE__ . '; class ModJemCalHelper {' . $match[0] . '}');
    }

    public function testNativeMonthControlsKeepContextWithoutCreatingPageLinks(): void
    {
        foreach (['default' => 5, 'darkblue' => 5, 'grid' => 3] as $layout => $count) {
            $source = file_get_contents(JEM_TEST_ROOT . '/modules/mod_jem_cal/tmpl/' . $layout . '.php');
            $start = strpos($source, '// AJAX replaces this fallback');
            $block = substr($source, $start, strpos($source, '# If the day names', $start) - $start);
            $module = (object) ['id' => 9];
            $url_base_nojs = '/events?filter_search=A%26B+%2B+Jazz&filter_country%5B%5D=ES&filter_country%5B%5D=DE&modjemcal_id=9';
            $url_base_ajax = 'index.php?option=com_ajax&module=jem_cal&format=raw&modjemcal_id=9';
            $props_prev = $props_prev_year = $props_home = $props_next = $props_next_year = '&modjemcal_month=3&modjemcal_year=2027';
            $the_month = $the_month_prev = $the_month_today = $the_month_next = 'March';
            $prev_year = $next_year = $prev_month_year = $next_month_year = $today_year = 2027;
            $title = 'March&nbsp;2027';
            $disabledNavigation = ' aria-disabled="true"';

            foreach ([[false, false], [true, false], [true, true]] as [$use_ajax, $inAjax]) {
                $module->in_ajax_call = $inAjax;
                $calendar = '';
                eval('namespace ' . __NAMESPACE__ . ';' . $block);
                self::assertStringNotContainsString('href="/events', $calendar);
                self::assertSame($inAjax ? 0 : $count, substr_count($calendar, '<button type="submit"'));
                self::assertSame($use_ajax ? $count : 0, substr_count($calendar, 'option=com_ajax'));
                if (!$inAjax) {
                    self::assertSame($count, substr_count($calendar, 'name="filter_search" value="A&amp;B + Jazz"'));
                    self::assertSame(2 * $count, substr_count($calendar, 'name="filter_country[]"'));
                    self::assertSame($count, substr_count($calendar, 'name="modjemcal_month" value="3"'));
                    self::assertSame($count, substr_count($calendar, 'name="modjemcal_year" value="2027"'));
                }
            }

            $props_prev = '';
            $module->in_ajax_call = false;
            $calendar = '';
            eval('namespace ' . __NAMESPACE__ . ';' . $block);
            self::assertSame($count - 1, substr_count($calendar, '<button type="submit"'));
            self::assertSame($count - 1, substr_count($calendar, 'option=com_ajax'));
            self::assertStringContainsString('aria-disabled="true"', $calendar);
        }
    }
}
