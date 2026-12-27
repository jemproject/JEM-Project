<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/eventslistmenupolicy.class.php';

final class EventslistMenuPolicyTest extends TestCase
{
    public function testLayoutGroupsKeepOnlyAvailableSelections(): void
    {
        $params = new class {
            public array $values = [];

            public function get(string $key, $fallback = null)
            {
                return $this->values[$key] ?? $fallback;
            }
        };
        self::assertSame([], JemEventslistMenuPolicy::presentation($params, 'default', []));
        $params->values = [
            'eventlist_modes' => ['cards', 'missing', 'cards', ['rows']],
            'eventlist_display' => 'table',
            'eventlist_columns' => '4',
            'eventlist_ratio' => 'square',
        ];
        self::assertSame([], JemEventslistMenuPolicy::presentation($params, 'other', []));
        $single = JemEventslistMenuPolicy::presentation($params, 'default', []);
        self::assertSame(['cards'], $single['modes']);
        self::assertSame('cards', $single['default']);
        self::assertSame(4, $single['columns']);
        self::assertSame('square', $single['ratio']);

        $params->values['eventlist_modes'] = ['rows', 'agenda'];
        $params->values['eventlist_display'] = 'agenda';
        $params->values['eventlist_remember'] = 0;
        $pair = JemEventslistMenuPolicy::presentation($params, 'default', []);
        self::assertSame(['rows', 'agenda'], $pair['modes']);
        self::assertSame('agenda', $pair['default']);
        self::assertFalse($pair['remember']);

        $params->values['eventlist_modes'] = ['missing'];
        self::assertSame([], JemEventslistMenuPolicy::presentation($params, 'default', []));
    }

    public function testTemplateCanExtendTheGroupAndOverrideOneLayout(): void
    {
        $template = str_replace('\\', '/', sys_get_temp_dir()) . '/jem-layouts-' . uniqid();
        $path = $template . '/html/layouts/com_jem/eventslist';
        mkdir($path, 0700, true);
        try {
            touch($path . '/calendar.php');
            touch($path . '/cards.php');
            touch($path . '/_helper.php');
            $files = JemEventslistMenuPolicy::layoutFiles([$template]);
            self::assertSame(['table', 'rows', 'cards', 'agenda', 'calendar'], array_keys($files));
            self::assertSame($path . '/cards.php', str_replace('\\', '/', $files['cards']));
            self::assertSame($path . '/calendar.php', str_replace('\\', '/', $files['calendar']));
        } finally {
            unlink($path . '/calendar.php');
            unlink($path . '/cards.php');
            unlink($path . '/_helper.php');
            foreach (['/html/layouts/com_jem/eventslist', '/html/layouts/com_jem', '/html/layouts', '/html', ''] as $suffix) {
                rmdir($template . $suffix);
            }
        }
    }

    #[DataProvider('dayLimitProvider')]
    public function testDayLimitsPreserveOnlySupportedStates($input, $expected): void
    {
        self::assertSame($expected, JemEventslistMenuPolicy::normaliseDayLimit($input));
    }

    /**
     * @return array<string, array{mixed, int|string}>
     */
    public static function dayLimitProvider(): array
    {
        return array(
            'null is unrestricted' => array(null, ''),
            'empty is unrestricted' => array('', ''),
            'legacy all is unrestricted' => array('all', ''),
            'zero means today' => array('0', 0),
            'integer zero means today' => array(0, 0),
            'positive offset' => array('30', 30),
            'whitespace is trimmed' => array(' 60 ', 60),
            'negative value is rejected' => array('-30', ''),
            'explicit plus sign is rejected' => array('+30', ''),
            'decimal is rejected' => array('1.5', ''),
            'mixed value is rejected' => array('30 days', ''),
            'array is rejected' => array(array('30'), ''),
        );
    }

    #[DataProvider('requestIdStateKeyProvider')]
    public function testRequestIdsProduceSafeStableStateKeys($input, string $expected): void
    {
        self::assertSame($expected, JemEventslistMenuPolicy::requestIdStateKey($input));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function requestIdStateKeyProvider(): array
    {
        return array(
            'integer JEM id' => array(42, '42'),
            'routed JEM id' => array('42:event-alias', '42'),
            'empty value' => array(null, '0'),
            'single Joomla tag id' => array(array('7'), 'tags-7902699be42c8a8e'),
            'multiple Joomla tag ids' => array(array('9', '3'), 'tags-f0ef0c371acf7acd'),
            'duplicate tag ids' => array(array('7', 7), 'tags-7902699be42c8a8e'),
            'invalid and nested tag ids' => array(array('invalid', array('8'), -2), '0'),
        );
    }

    #[DataProvider('dateWindowProvider')]
    public function testAllSupportedDateWindowScenarios(
        string $from,
        string $until,
        ?string $expectedFrom,
        ?string $expectedUntil
    ): void {
        $window = JemEventslistMenuPolicy::dateWindow(
            $from,
            $until,
            new DateTimeImmutable('2026-08-24')
        );

        self::assertSame($expectedFrom, $window['from_date']);
        self::assertSame($expectedUntil, $window['until_date']);
    }

    /**
     * The nine public scenarios documented for the Events List menu.
     *
     * @return array<string, array{string, string, ?string, ?string}>
     */
    public static function dateWindowProvider(): array
    {
        return array(
            '1 all history and future' => array('', '', null, null),
            '2 all history through today' => array('', '0', null, '2026-08-24'),
            '3 all history through a future offset' => array('', '30', null, '2026-09-23'),
            '4 today onwards' => array('0', '', '2026-08-24', null),
            '5 today only' => array('0', '0', '2026-08-24', '2026-08-24'),
            '6 today through a future offset' => array('0', '30', '2026-08-24', '2026-09-23'),
            '7 bounded past and future offsets' => array('60', '30', '2026-06-25', '2026-09-23'),
            '8 past offset through today' => array('60', '0', '2026-06-25', '2026-08-24'),
            '9 symmetric date window' => array('30', '30', '2026-07-25', '2026-09-23'),
        );
    }

    public function testMenuOrderingMapsZeroWithoutTreatingItAsEmpty(): void
    {
        self::assertSame('a.dates', JemEventslistMenuPolicy::orderField('0'));
        self::assertSame('a.title', JemEventslistMenuPolicy::orderField('1'));
        self::assertSame('c.catname', JemEventslistMenuPolicy::orderField('5'));
        self::assertSame('a.dates', JemEventslistMenuPolicy::orderField('invalid'));
    }

    public function testOrderDirectionIsRestrictedToAllowedValues(): void
    {
        self::assertSame('DESC', JemEventslistMenuPolicy::orderDirection('desc'));
        self::assertSame('ASC', JemEventslistMenuPolicy::orderDirection('invalid'));
        self::assertSame('DESC', JemEventslistMenuPolicy::orderDirection('invalid', 'DESC'));
    }

    public function testDateOrderingDoesNotRepeatThePrimaryField(): void
    {
        self::assertSame(
            array('a.dates DESC', 'a.times DESC', 'a.created DESC'),
            JemEventslistMenuPolicy::buildOrderBy('a.dates', 'DESC')
        );
    }

    public function testNonDateOrderingUsesChronologicalTieBreakers(): void
    {
        self::assertSame(
            array('a.title DESC', 'a.dates ASC', 'a.times ASC', 'a.created ASC'),
            JemEventslistMenuPolicy::buildOrderBy('a.title', 'DESC')
        );
        self::assertSame(
            array('a.title ASC', 'a.dates DESC', 'a.times DESC', 'a.created DESC'),
            JemEventslistMenuPolicy::buildOrderBy('a.title', 'ASC', true)
        );
    }

    public function testOrderContextChangesWhenMenuDefaultsOrArchiveModeChange(): void
    {
        $base = JemEventslistMenuPolicy::orderContext('0:42', 'a.dates', 'ASC');

        self::assertSame($base, JemEventslistMenuPolicy::orderContext('0:42', 'a.dates', 'ASC'));
        self::assertNotSame($base, JemEventslistMenuPolicy::orderContext('0:42', 'a.title', 'ASC'));
        self::assertNotSame($base, JemEventslistMenuPolicy::orderContext('0:42', 'a.dates', 'DESC'));
        self::assertNotSame($base, JemEventslistMenuPolicy::orderContext('0:42', 'a.dates', 'ASC', true));
    }
}
