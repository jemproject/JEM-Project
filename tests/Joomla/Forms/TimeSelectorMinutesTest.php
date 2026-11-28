<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\HTML\Helpers\Select;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real FE/BE time fields and Joomla forms, with configuration isolated from installed sites. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TimeSelectorMinutesTest extends TestCase
{
    private SimpleXMLElement $setting;

    /** @return void Load Joomla libraries and the unmodified production time-selector method. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires local Joomla libraries and pdo_sqlite; no installed database is used.');
        }
        define('JPATH_BASE', $root);
        require_once $root . '/includes/defines.php';
        require_once JPATH_LIBRARIES . '/vendor/autoload.php';
        spl_autoload_register(static function (string $class) use ($root): void {
            if (str_starts_with($class, 'Joomla\\CMS\\')) {
                $path = $root . '/libraries/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        Factory::$container = new Joomla\DI\Container();
        Factory::$container->set(
            Joomla\Database\DatabaseInterface::class,
            new Joomla\Database\Sqlite\SqliteDriver(['database' => ':memory:'])
        );
        Factory::$container->set(Joomla\CMS\HTML\Registry::class, new Joomla\CMS\HTML\Registry());
        Factory::$application = new class {
            /** @return Joomla\CMS\User\User Anonymous identity for form rendering. */
            public function getIdentity()
            {
                return new Joomla\CMS\User\User();
            }

            /** @return Joomla\CMS\Language\Language Core field labels; no site session is loaded. */
            public function getLanguage()
            {
                return new Joomla\CMS\Language\Language('en-GB');
            }
        };
        $source = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
        self::assertSame(1, preg_match('/static public function buildtimeselect\(.*?\n    \}/s', $source, $method));
        // Execute the actual helper method; unrelated helper bootstrap and settings persistence are outside this fixture.
        eval('use Joomla\\CMS\\HTML\\HTMLHelper; class JemHelper {
            public static $settings;
            /** @return object Controlled configuration supplied by this test. */
            public static function globalattribs() { return self::$settings; }
            ' . $method[0] . '}');
        eval('class JemConfig {
            /** @return self In-memory configuration service. */
            public static function getInstance() { return new self(); }
            /** @return Joomla\\Registry\\Registry Use unchanged 24-hour rendering. */
            public function toRegistry() { return new Joomla\\Registry\\Registry(); }
        }');
        $xml = simplexml_load_file(JEM_TEST_ROOT . '/admin/models/forms/settings.xml');
        $this->setting = $xml->xpath('//field[@name="global_editevent_minutes_block"]')[0];
    }

    /** @return iterable<string, array{string, string}> Both time fields in both editor clients. */
    public static function editors(): iterable
    {
        foreach (['admin', 'site'] as $client) {
            foreach (['starttime', 'endtime'] as $type) {
                yield $client . '-' . $type => [$client, $type];
            }
        }
    }

    /**
     * Keep every administrator choice, including one-minute and whole-hour intervals.
     *
     * @param string $client Editor client directory.
     * @param string $type   Production start/end field.
     * @return void
     */
    #[DataProvider('editors')]
    public function testConfiguredIntervalsArePreserved(string $client, string $type): void
    {
        require_once JEM_TEST_ROOT . '/' . $client . '/models/fields/' . $type . '.php';
        foreach ($this->setting->option as $option) {
            $step = (int) $option['value'];
            foreach ([$step, (string) $step] as $stored) {
                JemHelper::$settings = new Registry([
                    'global_editevent_starttime_limit' => 8,
                    'global_editevent_endtime_limit' => 20,
                    'global_editevent_minutes_block' => $stored,
                ]);
                $before = JemHelper::$settings->toString();
                foreach (['', '13:00:00'] as $time) {
                    $selectors = $this->render($type, $time);
                    $expected = $step === 60 ? ['00'] : array_map(static fn ($value) => sprintf('%02d', $value), range(0, 59, $step));
                    self::assertSame($expected, $selectors['minutes']);
                    self::assertSame(array_map(static fn ($value) => sprintf('%02d', $value), range(8, 20)), $selectors['hours']);
                    self::assertSame($time === '' ? '' : '00', $selectors['selected_minute']);
                    self::assertSame($time === '' ? '' : '13', $selectors['selected_hour']);
                }
                self::assertSame((string) $stored, (string) $this->settingsFormValue(JemHelper::$settings->toArray()));
                self::assertSame($before, JemHelper::$settings->toString(), 'Rendering Settings must not change saved preferences.');
            }
        }
    }

    /**
     * Missing or corrupt increments must remain bounded and use the form default.
     *
     * @param string $client Editor client directory.
     * @param string $type   Production start/end field.
     * @return void
     */
    #[DataProvider('editors')]
    public function testInvalidIntervalsUseFiveMinutes(string $client, string $type): void
    {
        require_once JEM_TEST_ROOT . '/' . $client . '/models/fields/' . $type . '.php';
        self::assertSame('5', (string) $this->settingsFormValue([]));
        foreach ([null, '', 0, '0', -1, 7, 61, '5minutes', '1.5', true, false, ['5'], (object) ['value' => 5]] as $invalid) {
            $settings = ['global_editevent_starttime_limit' => 0, 'global_editevent_endtime_limit' => 23];
            if ($invalid !== null) {
                $settings['global_editevent_minutes_block'] = $invalid;
            }
            JemHelper::$settings = new Registry($settings);
            $before = JemHelper::$settings->toString();
            $selectors = $this->render($type, '13:10:00');
            self::assertSame(['00', '05', '10', '15', '20', '25', '30', '35', '40', '45', '50', '55'], $selectors['minutes']);
            self::assertSame('10', $selectors['selected_minute']);
            self::assertCount(24, $selectors['hours']);
            self::assertSame($before, JemHelper::$settings->toString(), 'Runtime fallback must not write settings.');
        }
    }

    /** @return void Fresh installations and an unset form field must agree on five minutes. */
    public function testInstallerAndFormDefaultsAgree(): void
    {
        $script = file_get_contents(JEM_TEST_ROOT . '/script.php');
        self::assertSame(1, preg_match('/"global_editevent_minutes_block"\s*=>\s*"([0-9]+)"/', $script, $match));
        self::assertSame('5', (string) $this->setting['default']);
        self::assertSame((string) $this->setting['default'], $match[1]);
    }

    /**
     * Read the real settings definition through Joomla Form without storing anything.
     *
     * @param array $settings Supplied global attributes.
     * @return mixed Current form value or its declared default.
     */
    private function settingsFormValue(array $settings): mixed
    {
        $xml = new SimpleXMLElement('<form><fields name="globalattribs"><fieldset name="time"/></fields></form>');
        $node = dom_import_simplexml($xml->fields->fieldset);
        $node->appendChild($node->ownerDocument->importNode(dom_import_simplexml($this->setting), true));
        $form = new Form('com_jem.minute_probe');
        $form->load($xml);
        $form->bind(['globalattribs' => $settings]);

        return $form->getField('global_editevent_minutes_block', 'globalattribs')->value;
    }

    /**
     * Render a production editor field, with a bound to catch a non-progressing loop.
     *
     * @param string $type Field type.
     * @param string $time Existing value or empty for a new event.
     * @return array Hours, minutes and explicitly selected values.
     */
    private function render(string $type, string $time): array
    {
        $calls = 0;
        HTMLHelper::register('select.option', static function (...$args) use (&$calls) {
            if (++$calls > 100) {
                throw new RuntimeException('Minute selector did not terminate within the available minute options.');
            }

            return Select::option(...$args);
        });
        $class = 'JFormField' . ucfirst($type);
        $field = new $class();
        $field->setup(new SimpleXMLElement('<field name="time" type="' . $type . '"/>'), $time);
        $doc = new DOMDocument();
        @$doc->loadHTML($field->getInput());
        $xpath = new DOMXPath($doc);
        $prefix = $type === 'starttime' ? 'start' : 'end';
        $result = ['hours' => [], 'minutes' => [], 'selected_hour' => '', 'selected_minute' => ''];
        foreach (['hours', 'minutes'] as $unit) {
            foreach ($xpath->query('//select[@name="' . $prefix . $unit . '"]/option') as $option) {
                $value = $option->getAttribute('value');
                if ($value !== '') {
                    $result[$unit][] = $value;
                }
                if ($option->hasAttribute('selected')) {
                    $result['selected_' . rtrim($unit, 's')] = $value;
                }
            }
        }

        return $result;
    }
}
