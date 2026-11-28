<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verify event-specific toolbar visibility and direct calendar responses in isolation. */
final class EventIconOptionsTest extends TestCase
{
    /** @return iterable<string, array{string}> Both shipped event-detail layouts. */
    public static function layouts(): iterable
    {
        yield 'default' => ['default.php'];
        yield 'responsive' => ['responsive/default.php'];
    }

    /**
     * Exercise every independent global/event toggle combination for guests and members.
     *
     * @param string $layout Event layout.
     * @return void
     */
    #[DataProvider('layouts')]
    public function testIndependentVisibility(string $layout): void
    {
        $cases = [];
        foreach ([false, true] as $guest) {
            for ($global = 0; $global < 8; $global++) {
                for ($event = 0; $event < 8; $event++) {
                    $settings = ['global_show_icons' => 1];
                    foreach (['print', 'email', 'ical'] as $bit => $name) {
                        $settings['global_show_' . $name . '_icon'] = (int) (($global & (1 << $bit)) !== 0);
                        $settings['event_show_' . $name . '_icon'] = (int) (($event & (1 << $bit)) !== 0);
                    }
                    $cases[] = compact('settings', 'guest');
                }
            }
        }
        $results = $this->probe(['mode' => 'toolbar', 'layout' => $layout, 'cases' => $cases]);
        foreach ($cases as $index => $case) {
            $html = $results[$index]['html'];
            $settings = $case['settings'];
            foreach (['print' => 'print', 'email' => 'mail', 'ical' => 'ical'] as $name => $button) {
                $enabled = $settings['global_show_' . $name . '_icon'] && $settings['event_show_' . $name . '_icon'];
                self::assertSame((bool) ($enabled && ($name !== 'email' || !$case['guest'])), str_contains($html, 'jem-' . $button . 'button'));
                if ($name === 'email') {
                    self::assertSame((bool) $enabled, str_contains($html, 'class="share"'));
                }
            }
            self::assertStringContainsString('class="pdf"', $html, 'PDF is independent of these icon switches.');
        }
    }

    /**
     * Verify Use Global, explicit overrides and text-only rendering with real Joomla Registry merging.
     *
     * @param string $layout Event layout.
     * @return void
     */
    #[DataProvider('layouts')]
    public function testInheritedOptions(string $layout): void
    {
        $cases = [];
        $expected = [];
        foreach ([0, 1] as $default) {
            foreach ([null, '', '0', '1'] as $override) {
                $settings = ['global_show_icons' => 0];
                $overrides = [];
                foreach (['print', 'email', 'ical'] as $name) {
                    $settings['global_show_' . $name . '_icon'] = 1;
                    $settings['event_show_' . $name . '_icon'] = $default;
                    if ($override !== null) {
                        $overrides['event_show_' . $name . '_icon'] = $override;
                    }
                }
                $cases[] = compact('settings', 'overrides');
                $expected[] = (bool) (($override === null || $override === '') ? $default : $override);
            }
        }
        $results = $this->probe(['mode' => 'toolbar', 'layout' => $layout, 'cases' => $cases]);
        foreach ($expected as $index => $enabled) {
            foreach (['COM_JEM_PRINT', 'COM_JEM_INVITE_BY_EMAIL', 'COM_JEM_EXPORT_ICS'] as $text) {
                self::assertSame($enabled, str_contains($results[$index]['html'], $text));
            }
        }
    }

    /** @return void Keep print-popup behaviour independent of mail/iCal actions. */
    public function testPrintPopup(): void
    {
        $settings = array_fill_keys(['global_show_print_icon', 'global_show_email_icon', 'global_show_ical_icon'], 1);
        $results = $this->probe(['mode' => 'toolbar', 'layout' => 'default.php', 'cases' => [
            ['settings' => $settings, 'print' => 1],
            ['settings' => $settings, 'print' => 1, 'overrides' => ['event_show_print_icon' => 0]],
        ]]);
        self::assertStringContainsString('window.print()', $results[0]['html']);
        self::assertStringNotContainsString('window.print()', $results[1]['html']);
        foreach ($results as $result) {
            self::assertStringNotContainsString('class="share"', $result['html']);
            self::assertStringNotContainsString('format=raw', $result['html']);
        }
    }

    /** @return void Disabled downloads fail clearly while valid and inherited exports still work. */
    public function testCalendarExportSwitches(): void
    {
        $cases = [];
        $expected = [];
        foreach ([0, 1] as $global) {
            foreach ([0, 1] as $default) {
                foreach ([null, '', '0', '1'] as $override) {
                    $cases[] = [
                        'settings' => ['global_show_ical_icon' => $global, 'event_show_ical_icon' => $default],
                        'overrides' => $override === null ? [] : ['event_show_ical_icon' => $override],
                    ];
                    $expected[] = (bool) ($global && (($override === null || $override === '') ? $default : $override));
                }
            }
        }
        $results = $this->probe(['mode' => 'raw', 'cases' => $cases]);
        foreach ($expected as $index => $enabled) {
            $result = $results[$index];
            self::assertSame($enabled ? [42] : [], $result['events']);
            self::assertSame($enabled ? 'event42.ics' : '', $result['filename']);
            self::assertSame($enabled ? null : ['code' => 404, 'message' => 'COM_JEM_ICAL_EXPORT_DISABLED'], $result['error']);
        }
        $language = parse_ini_file(JEM_TEST_ROOT . '/site/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW);
        self::assertNotEmpty($language['COM_JEM_ICAL_EXPORT_DISABLED']);
    }

    /** @return void Preserve missing-event, ACL and independent PDF boundaries. */
    public function testAccessAndPdfBoundaries(): void
    {
        $results = $this->probe(['mode' => 'raw', 'cases' => [
            ['settings' => ['global_show_ical_icon' => 1], 'missing' => true],
            ['settings' => ['global_show_ical_icon' => 1], 'access' => false],
            ['settings' => ['global_show_ical_icon' => 1, 'event_show_ical_icon' => 0], 'access' => false],
            ['settings' => ['global_show_ical_icon' => 0], 'layout' => 'pdf'],
        ]]);
        self::assertSame(['code' => 404, 'message' => 'COM_JEM_EVENT_ERROR_EVENT_NOT_FOUND'], $results[0]['error']);
        foreach ([1, 2] as $index) {
            self::assertNull($results[$index]['error']);
            self::assertTrue($results[$index]['accessChecked']);
            self::assertSame(['Item'], $results[$index]['reads']);
            self::assertSame([], $results[$index]['events']);
        }
        self::assertTrue($results[3]['closed'], 'The independent PDF path was reached.');
        self::assertNull($results[3]['error']);
        self::assertSame([], $results[3]['reads']);
    }

    /** @return void Programme exports keep excluding children without access or iCal enabled. */
    public function testProgrammeChildren(): void
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/site/views/event/view.raw.php');
        $hasProgramme = str_contains($source, '$row->child_events');
        $results = $this->probe(['mode' => 'raw', 'cases' => [[
            'settings' => ['global_show_ical_icon' => 1],
            'children' => [
                51 => ['access-view' => true, 'event_show_ical_icon' => 1],
                52 => ['access-view' => false, 'event_show_ical_icon' => 1],
                53 => ['access-view' => true, 'event_show_ical_icon' => 0],
                54 => null,
            ],
        ]]]);
        self::assertNull($results[0]['error']);
        self::assertSame($hasProgramme ? [42, 51] : [42], $results[0]['events']);
    }

    /**
     * Execute isolated rendering using Joomla libraries without booting a site.
     *
     * @param array $options Boundary scenarios.
     * @return array Observed output and side effects.
     */
    private function probe(array $options): array
    {
        $joomla = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($joomla . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to a Joomla library tree.');
        }
        $process = proc_open([
            PHP_BINARY, JEM_TEST_ROOT . '/tests/Support/event_icon_options_probe.php', JEM_TEST_ROOT,
        ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($options, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . substr($output, 0, 800));
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(count($options['cases']), $result);
        return $result;
    }
}
