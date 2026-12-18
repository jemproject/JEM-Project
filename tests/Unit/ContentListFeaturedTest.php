<?php

declare(strict_types=1);

use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise actual defaults, tag parsing and featured state; isolate database and presentation boundaries. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ContentListFeaturedTest extends TestCase
{
    private object $plugin;

    /** @return void Load the complete plugin with controlled Joomla dependencies. */
    protected function setUp(): void
    {
        require_once JEM_TEST_ROOT . '/tests/Support/title_rendering_stubs.php';
        require_once JEM_TEST_ROOT . '/plugins/plg_content_jemlistevents/jemlistevents.php';
        $this->plugin = new class extends PlgContentJemlistevents {
            public object $params;
            public array $states = [];

            /** Avoid bootstrapping an installed Joomla application. */
            public function __construct()
            {
            }

            /** @param array $parameters Effective tag options. @return array IDs selected by the real featured filter. */
            protected function _load(array $parameters): array
            {
                BaseDatabaseModel::$states = [];
                $model = new BaseDatabaseModel();
                (new ReflectionMethod(PlgContentJemlistevents::class, 'filterFeatured'))->invoke($this, $model, $parameters);
                $state = BaseDatabaseModel::$states['filter.featured'] ?? null;
                $this->states[] = $state;
                $fixture = [101 => 1, 102 => 0, 103 => 1, 104 => 0, 105 => 0];
                return array_keys(array_filter($fixture, static fn ($featured): bool => $state === null || $featured === $state));
            }

            /** @param array $eventlist Selected IDs. @param array $parameters Options. @param int $listevents_id Tag index. @return string */
            protected function _display(array $eventlist, array $parameters, int $listevents_id): string
            {
                return implode(',', $eventlist);
            }
        };
    }

    /**
     * Check current/legacy defaults and explicit tag precedence, including invalid input.
     *
     * @param array $settings Stored plugin settings.
     * @param int|null $state Expected featured restriction without a valid tag override.
     * @return void
     */
    #[DataProvider('settings')]
    public function testDefaultsAndTagOverrides(array $settings, ?int $state): void
    {
        foreach (['', 'featured=on', 'featured=off', 'featured=only', 'featured=invalid', 'featured=0'] as $tag) {
            $expectedState = match ($tag) {
                'featured=on' => null,
                'featured=off' => 0,
                'featured=only' => 1,
                default => $state,
            };
            $expectedIds = match ($expectedState) {
                0 => '102,104,105',
                1 => '101,103',
                default => '101,102,103,104,105',
            };
            self::assertSame([$expectedIds, [$expectedState]], $this->render($settings, '{jemlistevents ' . $tag . '}'), $tag);
        }
    }

    /** @return void An explicit option must affect only its own tag within an article. */
    public function testMultipleTagsKeepIndependentDefaults(): void
    {
        $text = '{jemlistevents featured=only}|{jemlistevents}|{jemlistevents featured=on}';
        self::assertSame(
            ['101,103|102,104,105|101,102,103,104,105', [1, 0, null]],
            $this->render(['show_featured' => 'off'], $text)
        );
        self::assertSame(
            ['101,103|101,103|101,102,103,104,105', [1, 1, null]],
            $this->render(['show_featured' => 'only'], $text)
        );
    }

    /** @return iterable<string,array{array,?int}> Supported current/legacy values and invalid settings. */
    public static function settings(): iterable
    {
        foreach ([
            ['text on', 'on', null], ['text off', 'off', 0], ['text only', 'only', 1],
            ['legacy text 0', '0', 0], ['legacy text 1', '1', null], ['legacy text 2', '2', 1],
            ['legacy integer 0', 0, 0], ['legacy integer 1', 1, null], ['legacy integer 2', 2, 1],
            ['invalid text', 'unexpected', null], ['empty text', '', null], ['null', null, null],
            ['invalid array', ['off'], null], ['invalid object', (object) ['value' => 'off'], null],
        ] as [$label, $value, $state]) {
            yield $label => [['show_featured' => $value], $state];
        }
        yield 'missing setting' => [[], null];
    }

    /** @param array $settings Plugin settings. @param string $text Article text. @return array Processed text and model states. */
    private function render(array $settings, string $text): array
    {
        $this->plugin->params = new TitleRenderingParams($settings);
        $this->plugin->states = [];
        $row = (object) ['text' => $text];
        $regex = '/{jemlistevents\s*(.*?)}/i';
        preg_match_all($regex, $text, $matches);
        (new ReflectionMethod(PlgContentJemlistevents::class, '_process'))->invokeArgs($this->plugin, [&$row, &$matches, $regex]);
        return [$row->text, $this->plugin->states];
    }
}
