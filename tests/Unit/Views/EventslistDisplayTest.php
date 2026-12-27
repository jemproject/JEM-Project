<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventslistDisplayTest extends TestCase
{
    public function testInitialAndIncrementalLayoutsShareVisibleFieldsAndGrouping(): void
    {
        $fixture = new EventslistLayoutFixture();
        $html = $fixture->render();
        self::assertSame(4, substr_count($html, 'data-jem-results'));
        self::assertSame(3, substr_count($html, 'data-jem-layout='));
        self::assertSame(1, substr_count($html, 'data-jem-day='));
        self::assertSame(4, substr_count($html, 'class="jem-result-title"'));
        self::assertSame(4, substr_count($html, 'Music &amp; dance'));
        self::assertSame(4, substr_count($html, 'row-month'));
        self::assertStringNotContainsString('Private', $html);

        $batch = $fixture->render(false);
        self::assertSame(4, substr_count($batch, 'data-jem-batch='));
        self::assertStringNotContainsString('row-month', $batch);
        self::assertStringNotContainsString('data-jem-results', $batch);
        self::assertStringNotContainsString('Private', $batch);
        self::assertSame(4, substr_count($batch, 'Music &amp; dance'));

        $single = $fixture->render(true, ['cards']);
        self::assertStringContainsString('class="jem-cards"', $single);
        self::assertStringNotContainsString('data-jem-layout=', $single);
        self::assertStringNotContainsString('<table', $single);
        self::assertStringContainsString('COM_JEM_NO_EVENTS', $fixture->render(true, ['agenda'], true));
    }
}

final class EventslistLayoutFixture
{
    public function __construct()
    {
        require_once JEM_TEST_ROOT . '/site/classes/eventslistmenupolicy.class.php';
        foreach (['Joomla\CMS\Language\Text', 'Joomla\CMS\HTML\HTMLHelper', 'JemOutput'] as $name) {
            class_alias(self::class, $name);
        }
    }

    public function get(string $key, $default = null)
    {
        return in_array($key, ['showmonthrow', 'show_introtext_events'], true) ? 1 : $default;
    }

    public static function _($key, ...$args): string
    {
        return $key === 'grid.sort' ? $args[0] : $key;
    }

    public static function __callStatic($name, $args): string
    {
        return in_array($name, ['formatdate', 'formattime', 'formatShortDateTime'], true) ? $args[0] : '';
    }

    public function render(bool $first = true, array $modes = ['table', 'rows', 'cards', 'agenda'], bool $empty = false): string
    {
        $params = $settings = $this;
        $presentation = [
            'default' => $modes[0],
            'files' => array_intersect_key(JemEventslistMenuPolicy::layoutFiles([]), array_flip($modes)),
        ];
        $jemsettings = (object) [
            'showtitle' => 1, 'showeventimage' => 0, 'showdetails' => 0, 'showtime' => 1, 'showatte' => 0,
            'showlocate' => 1, 'showcity' => 1, 'showstate' => 0, 'showcat' => 0,
        ];
        $itemDisplay = JemEventslistMenuPolicy::prepareItemDisplay($params, $jemsettings);
        $previousYearMonth = $first ? '' : 'COM_JEM_JUNE 2026';
        if ($first) {
            $lists = ['order' => 'a.dates', 'order_Dir' => 'ASC'];
        }
        $items = $empty ? [] : [
            (object) ['user_has_access_category' => false, 'title' => 'Private event'],
            (object) [
                'user_has_access_category' => true, 'user_has_access_event' => false, 'user_has_access_venue' => false,
                'id' => 42, 'title' => 'Music & dance', 'dates' => '2026-06-08', 'times' => '12:00',
                'enddates' => null, 'endtimes' => null, 'introtext' => 'Private intro', 'locid' => 3,
                'venue' => 'Private venue', 'city' => 'Private city',
            ],
        ];

        ob_start();
        require JEM_TEST_ROOT . '/site/layouts/eventslist_results.php';

        return (string) ob_get_clean();
    }
}
