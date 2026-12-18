<?php

declare(strict_types=1);

use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the actual Joomla/JEM router output at the load-more request boundary. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LoadMoreRoutingTest extends TestCase
{
    /** @return void Load router libraries with a synthetic menu, without bootstrapping the site. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to Joomla libraries; no database is needed.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require JEM_TEST_ROOT . '/tests/Support/day_router_environment.php';
        require JEM_TEST_ROOT . '/site/router.php';
        require JEM_TEST_ROOT . '/site/classes/loadmorerequestpolicy.class.php';
    }

    /** @return iterable Normal/archive lists with both language and strict-routing modes. */
    public static function routingCases(): iterable
    {
        foreach ([false, true] as $multilanguage) {
            foreach ([false, true] as $strict) {
                foreach (['', 'archive'] as $context) {
                    yield [(bool) $multilanguage, (bool) $strict, $context];
                }
            }
        }
    }

    /** @return void SEF and plain endpoints normalise to exactly the same bounded request. */
    #[DataProvider('routingCases')]
    public function testRoutedRequestMatchesPlainRequest(bool $multilanguage, bool $strict, string $context): void
    {
        Multilanguage::$enabled = $multilanguage;
        PluginHelper::$strictRouting = $strict;
        $item = (object) ['id' => 42, 'component_id' => 42, 'component' => 'com_jem', 'language' => '*',
            'query' => ['option' => 'com_jem', 'view' => 'eventslist'], 'params' => new Registry()];
        $menu = new DayRouterMenu([42 => $item]);
        $menu->activeId = 42;
        $router = new JemRouter(new DayRouterApplication(), $menu);
        $plain = ['option' => 'com_jem', 'view' => 'eventslist', 'task' => 'loadmore', 'format' => 'json',
            'Itemid' => 42, 'offset' => 10, 'limit' => 10, 'loadmore_context' => $context];
        $query = $router->preprocess($plain);
        $segments = $router->build($query);
        self::assertSame(['eventslist'], $segments);
        $parsed = array_merge($router->parse($segments), $query);
        self::assertSame(0, $parsed['id']);
        self::assertSame(42, $parsed['Itemid']);
        $normalised = JemLoadMoreRequestPolicy::normaliseParameters($parsed);
        self::assertSame(JemLoadMoreRequestPolicy::normaliseParameters($plain), $normalised);
        self::assertSame(10, $normalised['offset']);
        self::assertSame(10, $normalised['limit']);
        self::assertSame($context, $normalised['context']);
        self::assertArrayNotHasKey('id', $normalised);
    }
}
