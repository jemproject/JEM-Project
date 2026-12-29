<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Native field HTML, PHP form parsing and reminder validation without installed-site writes. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReminderSelectionTest extends TestCase
{
    /** @return void Load native Joomla libraries and an in-memory reminder catalogue. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite') || !class_exists('SQLite3')) {
            self::markTestSkipped('Requires JEM_TEST_JOOMLA_ROOT, pdo_sqlite and sqlite3; no installed site is modified.');
        }
        require JEM_TEST_ROOT . '/tests/Support/reminder_selection_environment.php';
    }

    /**
     * Load a production field, binding only its installed service path to the checkout.
     *
     * @param string $side Admin or frontend field.
     * @param array $value Selected IDs.
     * @return JFormFieldReminderDefinitions Native field with the actual fancy-select layout.
     */
    private function field(string $side, array $value): object
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/' . $side . '/models/fields/reminderdefinitions.php');
        $source = str_replace(
            "JPATH_SITE . '/components/com_jem/classes/reminderservice.class.php'",
            "JEM_TEST_ROOT . '/site/classes/reminderservice.class.php'",
            $source
        );
        eval('?>' . $source);
        $field = new class (new Form('test.reminders', ['control' => 'jform'])) extends JFormFieldReminderDefinitions {
            /** @param string $layoutId Native layout ID. @return object Native layout renderer with isolated paths. */
            protected function getRenderer($layoutId = 'default')
            {
                if ($layoutId !== 'joomla.form.field.list-fancy-select') {
                    throw new RuntimeException('Unexpected reminder layout: ' . $layoutId);
                }
                return new class {
                    /** @param mixed $value HTML value. @return string Escaped layout value. */
                    public function escape($value): string
                    {
                        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
                    }

                    /** @param array $displayData Native field data. @return string Actual Joomla layout output. */
                    public function render(array $displayData): string
                    {
                        ob_start();
                        try {
                            require JPATH_ROOT . '/layouts/joomla/form/field/list-fancy-select.php';
                            return ob_get_contents();
                        } finally {
                            ob_end_clean();
                        }
                    }
                };
            }
        };
        $xml = simplexml_load_file(JEM_TEST_ROOT . '/' . $side . '/models/forms/event.xml');
        self::assertTrue($field->setup($xml->xpath('//field[@name="reminder_ids"]')[0], $value));
        return $field;
    }

    /** @return object Exact production save-time validation, stopping before persistence. */
    private function validator(): object
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/admin/models/event.php');
        self::assertSame(1, preg_match('/(\$reminderSelectionSubmitted = .*?)\s*\$previousArticleContentEvent/s', $source, $match));
        eval('use Joomla\\CMS\\Language\\Text; class ReminderSelectionValidator {
            public $error = null;
            public function setError($error) { $this->error = $error; }
            public function run($data) {' . $match[1] . ' return $reminderIds; }
        }');
        return new ReminderSelectionValidator();
    }

    /** @return iterable<string, array{string, array, bool, bool}> Both forms and existing validation policies. */
    public static function submissions(): iterable
    {
        foreach (['admin', 'site'] as $side) {
            foreach ([[], [2], [2, 3], [1], [2, 2, 3]] as $ids) {
                foreach ([false, true] as $enabled) {
                    foreach ([false, true] as $allowed) {
                        yield $side . '/' . json_encode($ids) . '/' . (int) $enabled . '/' . (int) $allowed
                            => [$side, $ids, $enabled, $allowed];
                    }
                }
            }
        }
    }

    /**
     * Render native field names, parse a browser-shaped submission and validate it.
     * @param string $side Form side. @param array $ids Selection. @param bool $enabled Switch. @param bool $allowed Feature.
     * @return void
     */
    #[DataProvider('submissions')]
    public function testSubmission(string $side, array $ids, bool $enabled, bool $allowed): void
    {
        $field = $this->field($side, $ids);
        $html = $field->input;
        self::assertStringContainsString('<joomla-field-fancy-select', $html);
        $dom = new DOMDocument();
        $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $hidden = $dom->getElementsByTagName('input')->item(0)->getAttribute('name');
        $select = $dom->getElementsByTagName('select')->item(0)->getAttribute('name');
        self::assertSame('jform[reminder_ids][]', $select);
        self::assertSame($select, $hidden, 'The empty sentinel must not introduce another array dimension.');
        $selected = [];
        foreach ((new DOMXPath($dom))->query('//select/option[@selected]') as $option) {
            $selected[] = (int) $option->getAttribute('value');
        }
        self::assertSame(array_values(array_unique($ids)), $selected, 'Render exactly the explicit selection.');
        $body = urlencode($hidden) . '=';
        foreach ($ids as $id) {
            $body .= '&' . urlencode($select) . '=' . $id;
        }
        parse_str($body, $post);
        self::assertSame(array_merge([''], array_map('strval', $ids)), $post['jform']['reminder_ids']);
        JemFeaturePolicy::$allowed = $allowed;
        $validator = $this->validator();
        $expected = !$allowed || ($enabled && !$ids) ? false : ($enabled ? array_values(array_unique($ids)) : []);
        self::assertSame($expected, $validator->run($post['jform'] + ['event_reminders_enabled' => (int) $enabled]));
        self::assertSame(
            !$allowed ? 'COM_JEM_EVENT_FEATURE_NOTIFICATION_DISABLED'
                : ($enabled && !$ids ? 'COM_JEM_EVENT_REMINDERS_REQUIRE_INTERVAL' : null),
            $validator->error
        );
    }

    /** @return iterable<string, array{mixed, array}> Invalid shapes must not manufacture IDs. */
    public static function selections(): iterable
    {
        yield 'empty' => [[''], []];
        yield 'old nested sentinel' => [[['']], []];
        yield 'old sentinel and selected' => [[[''], '2'], [2]];
        yield 'duplicates' => [['', '2', 2, '3', 1], [2, 3, 1]];
        yield 'invalid types' => [[true, false, [], ['2'], -1, 0, '2junk', '1.5', 1.5, new stdClass()], []];
        yield 'overflow' => [[(string) PHP_INT_MAX . '0'], []];
        yield 'scalar ID' => ['2', [2]];
        yield 'missing' => [null, []];
        yield 'object container' => [(object) ['id' => 2], []];
    }

    /** @param mixed $values Submitted data. @param array $expected Valid IDs. @return void */
    #[DataProvider('selections')]
    public function testNormalizationAndModelValidation($values, array $expected): void
    {
        self::assertSame($expected, JemReminderService::normaliseDefinitionIds($values));
        $validator = $this->validator();
        self::assertSame($expected ?: false, $validator->run(['reminder_ids' => $values, 'event_reminders_enabled' => 1]));
        self::assertSame($expected ? null : 'COM_JEM_EVENT_REMINDERS_REQUIRE_INTERVAL', $validator->error);
        self::assertSame([], $validator->run(['reminder_ids' => $values, 'event_reminders_enabled' => 0]));
    }

    /** @return iterable<string, array{string}> Both duplicate field implementations. */
    public static function sides(): iterable
    {
        yield 'backend' => ['admin'];
        yield 'frontend' => ['site'];
    }

    /** @param string $side Field side. @return void A nested sentinel cannot expose unpublished interval 1. */
    #[DataProvider('sides')]
    public function testOptionLookupIgnoresNestedSentinel(string $side): void
    {
        $field = $this->field($side, [[''], '2']);
        self::assertSame([2, 3], array_map(static fn ($option) => (int) $option->value, $field->options));
    }

    /** @return void Service selection keeps event ownership and source/code deduplication. */
    public function testServiceLookupDoesNotManufactureIdsOrCrossEvents(): void
    {
        $reflection = new ReflectionClass(JemReminderService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($service, Factory::getContainer()->get('DatabaseDriver'));
        $method = $reflection->getMethod('loadSelectionDefinitions');
        self::assertSame([], $method->invoke($service, [['']], 42));
        $rows = $method->invoke($service, [[''], '2', '3', '4', '5', '2'], 42);
        self::assertSame([4, 3], array_map(static fn ($row) => (int) $row->id, $rows));
        $rows = $method->invoke($service, ['1'], 42);
        self::assertSame([1], array_map(static fn ($row) => (int) $row->id, $rows), 'An explicitly selected ID 1 remains valid.');
    }

    private function loadDeliveryServices(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/notificationservice.class.php';
        require_once JEM_TEST_ROOT . '/tests/Support/cancellation_window_methods.php';
        $helper = new class {
            use JemCancellationWindowFixtureMethods;
        };
        class_alias($helper::class, 'JemHelper');
    }

    /** Exercise both scheduler delivery and direct retry without a mail transport. */
    public function testReminderDeliveryRechecksCurrentEvent(): void
    {
        $this->loadDeliveryServices();
        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->setQuery('CREATE TABLE #__jem_config (keyname TEXT PRIMARY KEY, value TEXT)')->execute();
        Factory::$language = new class ('en-GB', false) extends \Joomla\CMS\Language\Language {
            public function getTag(): string
            {
                return 'en-GB';
            }
        };
        Factory::getContainer()->set(\Joomla\Database\DatabaseInterface::class, $db);
        $db->setQuery("INSERT INTO #__jem_config VALUES ('reminders_enabled','1'),('reminder_all_day_time','18:00')")->execute();
        $db->setQuery('CREATE TABLE #__jem_events (id, title, dates, times, start_utc, published, publish_up, publish_down,
            timezone_mode, timezone, locid, event_status, introtext, venue_snapshot, datimage, image_path)')->execute();
        $db->setQuery("INSERT INTO #__jem_events (id, dates, times, timezone_mode, timezone, event_status)
            VALUES (42,'2099-12-01','10:00:00','custom','Europe/Madrid','scheduled')")->execute();
        $db->setQuery('CREATE TABLE #__jem_venues (id, venue, city, timezone, locimage, image_path)')->execute();
        $db->setQuery('CREATE TABLE #__users (id, name, email, block, activation)')->execute();
        $db->setQuery("INSERT INTO #__users VALUES (1,'User','test@example.invalid',0,'')")->execute();
        $db->setQuery('CREATE TABLE #__jem_register (id, event, uid, status, waiting, places, reference, revision, modified)')->execute();
        $db->setQuery("INSERT INTO #__jem_register VALUES (7,42,1,1,0,1,'R',1,NULL)")->execute();
        $db->setQuery('CREATE TABLE #__jem_notifications (id, registration_id, event_id, reminder_definition_id,
            notification_type, state, attempt_count, max_attempts, next_attempt_at, queued_at, processing_started_at,
            scheduled_at, modified, cancelled_at, recipient_user_id, recipient_email)')->execute();
        $db->setQuery("INSERT INTO #__jem_notifications VALUES (9,7,42,4,'reminder','queued',0,3,NULL,NULL,NULL,NULL,NULL,NULL,1,'test@example.invalid')")->execute();
        $service = new JemReminderService($db);
        $journal = new JemNotificationService($db);
        foreach ([
            'published=0' => false,
            'published=-2' => false,
            'published=2' => false,
            "publish_up='2099-01-01 00:00:00'" => false,
            "publish_down='2000-01-01 00:00:00'" => false,
            "start_utc='2000-01-01 10:00:00'" => false,
            "start_utc='2099-12-01 09:00:00'" => true,
            "dates='2000-01-01'" => false,
            'dates=NULL' => false,
            "dates='0000-00-00'" => false,
            "start_utc='0000-00-00 00:00:00'" => true,
            "dates='2000-01-01', times=NULL" => false,
            'times=NULL' => true,
            'start_utc=NULL' => true,
        ] as $change => $allowed) {
            $db->setQuery("UPDATE #__jem_events SET published=1, publish_up=NULL, publish_down=NULL,
                dates='2099-12-01', times='10:00:00', start_utc=NULL")->execute();
            $db->setQuery('UPDATE #__jem_events SET ' . $change)->execute();
            $db->setQuery("UPDATE #__jem_notifications SET state='queued', cancelled_at=NULL")->execute();
            $result = $service->processDue(static fn (int $id): bool => $id === 9);
            self::assertSame((int) $allowed, $result->sent, $change);
            self::assertSame((int) !$allowed, $result->cancelled, $change);
            if (!$allowed) {
                $db->setQuery("UPDATE #__jem_notifications SET state='failed', cancelled_at=NULL")->execute();
                self::assertFalse($journal->retryStored(9, static fn (): bool => true), $change);
                self::assertSame('cancelled', $journal->getById(9)->state, $change);
            }
        }
    }

    /** Check the stored time before and after the Joomla time field adds seconds. */
    public function testAllDayReminderAcceptsBothSettingsTimeFormats(): void
    {
        $this->loadDeliveryServices();

        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->setQuery('CREATE TABLE #__jem_config (keyname TEXT PRIMARY KEY, value TEXT)')->execute();
        $service = new JemReminderService($db);
        $definition = (object) ['minutes' => 1440];
        $event = (object) ['dates' => '2027-01-24', 'times' => null,
            'timezone_mode' => 'custom', 'timezone' => 'Europe/Amsterdam'];

        foreach ([
            '18:00' => '2027-01-23 17:00:00',
            '18:00:00' => '2027-01-23 17:00:00',
            '18:30:59' => '2027-01-23 17:30:00',
            '00:00:00' => '2027-01-22 23:00:00',
            '23:59:00' => '2027-01-23 22:59:00',
            '24:00:00' => '2027-01-23 08:00:00',
            '18:60:00' => '2027-01-23 08:00:00',
            '18:00:60' => '2027-01-23 08:00:00',
            '18:00:00:00' => '2027-01-23 08:00:00',
            '' => '2027-01-23 08:00:00',
        ] as $stored => $utc) {
            $db->setQuery("INSERT OR REPLACE INTO #__jem_config VALUES ('reminder_all_day_time', "
                . $db->quote($stored) . ')')->execute();
            self::assertSame($utc, $service->calculateDueUtc($event, $definition), $stored);
        }

        $event->times = '12:30:15';
        self::assertSame('2027-01-23 11:30:15', $service->calculateDueUtc($event, $definition));
    }

    /** @return void Updates without reminder fields keep the existing feature-policy behaviour. */
    public function testMissingReminderFieldsDoNotRequireTheFeature(): void
    {
        JemFeaturePolicy::$allowed = false;
        $validator = $this->validator();
        self::assertSame([], $validator->run(['title' => 'Unrelated event update']));
        self::assertNull($validator->error);
    }
}
