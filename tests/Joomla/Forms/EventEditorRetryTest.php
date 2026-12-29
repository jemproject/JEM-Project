<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the editor controls outside jform against a disposable Joomla user state. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventEditorRetryTest extends TestCase
{
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Requires Joomla libraries.');
        }

        define('JPATH_BASE', $root);
        require_once $root . '/includes/defines.php';
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        $source = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
        self::assertSame(2, preg_match_all(
            '/public static function (?:rememberEventEditorInputs|eventEditorMeta)\(.*?\n    \}/s',
            $source,
            $methods
        ));
        eval('use Joomla\\CMS\\Factory; class JemHelper {' . implode("\n", $methods[0]) . '}');

        Factory::$application = new class {
            public array $state = [];
            public object $input;

            public function getUserState(string $key, $default = null)
            {
                return $this->state[$key] ?? $default;
            }

            public function setUserState(string $key, array $value): void
            {
                $this->state[$key] = $value;
            }
        };
    }

    public function testFrontendEditPreservesOmittedSettingsAndAcceptsExplicitClears(): void
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/admin/models/event.php');
        $start = strpos($source, "        \$metadescription      = \$jinput->get('meta_description'");
        $end = strpos($source, "        \$registrationFooter   =", $start);
        self::assertIsInt($start);
        self::assertIsInt($end);
        $block = substr($source, $start, strpos($source, ';', $end) - $start + 1);
        $existingEvent = (object) [
            'id' => 14,
            'metadata' => '{"robots":"noindex","author":"Staff"}',
            'attribs' => '{"registration_intro":"Hello","registration_footer":"End","show_ical":0}',
        ];
        $backend = false;
        $new = false;
        $task = 'save';
        $jinput = new Input([]);
        $data = ['attribs' => ['show_title' => 1], 'registration_footer' => ''];
        eval('use Joomla\\Registry\\Registry;' . $block);
        self::assertSame($existingEvent->metadata, $data['metadata']);
        self::assertSame(0, $data['attribs']['show_ical']);
        self::assertSame(1, $data['attribs']['show_title']);
        self::assertSame('Hello', $registrationIntro);
        self::assertSame('', $registrationFooter);

        $new = true;
        $task = 'save2copy';
        $data = [];
        eval('use Joomla\\Registry\\Registry;' . $block);
        self::assertSame('', $data['metadata']);
        self::assertSame('', $registrationIntro);
    }

    public function testRetryKeepsMetadataTimesAndSubmittedFieldsTogether(): void
    {
        $app = Factory::getApplication();
        $key = 'com_jem.edit.event.data';
        $item = (object) ['meta_description' => 'Original'];
        $defaults = (object) ['meta_keywords' => 'Default'];
        $app->input = (object) ['post' => new Input([
            'starthours' => '19', 'startminutes' => '30',
            'endhours' => '22', 'endminutes' => '15',
            'meta_keywords' => 'A & B', 'meta_description' => '',
        ])];
        JemHelper::rememberEventEditorInputs();
        self::assertSame([], $app->state);
        $draft = ['id' => 17, 'cats' => [3], 'custom1' => 'Adults', 'attribs' => ['links_layout' => 'column']];
        $app->state[$key] = $draft;
        JemHelper::rememberEventEditorInputs();
        self::assertSame($draft + [
            'times' => '19:30', 'endtimes' => '22:15',
            'meta_keywords' => 'A & B', 'meta_description' => '',
        ], $app->state[$key]);
        self::assertSame('A &amp; B', JemHelper::eventEditorMeta('meta_keywords', $item, $defaults));
        self::assertSame('', JemHelper::eventEditorMeta('meta_description', $item, $defaults));

        $app->input->post = new Input(['starthours' => '00', 'startminutes' => '00', 'endhours' => '', 'endminutes' => '']);
        JemHelper::rememberEventEditorInputs();
        self::assertSame('00:00', $app->state[$key]['times']);
        self::assertSame('', $app->state[$key]['endtimes']);
        self::assertSame('A & B', $app->state[$key]['meta_keywords']);

        $app->state = [];
        self::assertSame('Default', JemHelper::eventEditorMeta('meta_keywords', $item, $defaults));
        self::assertSame('Original', JemHelper::eventEditorMeta('meta_description', $item, $defaults));
    }
}
