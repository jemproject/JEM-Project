<?php

declare(strict_types=1);

namespace JemProject\Tests\Unit\Helpers\OsmDetailMap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OsmDetailMapTest extends TestCase
{
    public static array $requests = [];
    public static string|false $reply;
    public static bool $enabled;

    public static function setUpBeforeClass(): void
    {
        $source = \file_get_contents(JEM_TEST_ROOT . '/site/classes/output.class.php');
        $start = strpos($source, 'class JemOutput');
        self::assertNotFalse($start);
        eval('namespace ' . __NAMESPACE__ . ';' . substr($source, $start));
    }

    public static function detailHeights(): iterable
    {
        foreach ([2 => 'Google iframe', 3 => 'Google API', 5 => 'OpenStreetMap'] as $mode => $provider) {
            yield "$provider venue" => [null, $mode, '415', 270, 415];
            yield "$provider event" => ['event', $mode, 415, '270', 270];
            yield "$provider default" => ['event', $mode, 415, null, 350];
        }

        yield 'list retains its own height' => ['venues', 5, 410, 260, 250];
        yield 'minimum' => [null, 5, 100, 470, 100];
        yield 'maximum' => ['event', 2, 470, 1200, 1200];
        yield 'too small' => [null, 5, 99, 470, 350];
        yield 'too large' => ['event', 3, 470, 1201, 350];
        yield 'invalid style' => [null, 2, '330px;color:red', 400, 350];
    }

    #[DataProvider('detailHeights')]
    public function testEmbeddedMapHeights(?string $view, int $mode, mixed $venueHeight, mixed $eventHeight, int $expected): void
    {
        $venue = (object) [
            'map' => 1, 'venue' => 'Hall', 'latitude' => '52.37', 'longitude' => '4.89',
            'street' => '', 'city' => '', 'country' => '', 'postalCode' => '',
        ];
        $params = [
            'global_show_mapserv' => $mode, 'event_show_mapserv' => $mode, 'global_googleapi' => 'test',
            'venue_map_height' => $venueHeight, 'event_map_height' => $eventHeight,
        ];
        $html = JemOutput::mapicon($venue, $view, array_filter($params, static fn ($value) => $value !== null));
        self::assertStringContainsString([2 => '<iframe', 3 => 'jem-google-detail-map', 5 => 'jem-osm-map'][$mode], $html);
        self::assertStringContainsString('height:' . $expected . 'px', $html);
        self::assertStringNotContainsString('color:red', $html);
    }

    public static function responses(): iterable
    {
        foreach ([4, 5] as $mode) {
            foreach (['venue', 'event'] as $view) {
                foreach ([
                    'stored' => false,
                    'disabled' => false,
                    'offline' => false,
                    'empty' => '',
                    'malformed' => '{',
                    'error' => '{"error":"unavailable"}',
                    'no match' => '[]',
                    'missing' => '[{"lat":"52"}]',
                    'invalid' => '[{"lat":[],"lon":"4"}]',
                    'range' => '[{"lat":52,"lon":181}]',
                    'valid' => '[{"lat":"52.37","lon":"4.89"}]',
                ] as $case => $reply) {
                    yield "$mode $view $case" => [$mode, $view, $case, $reply];
                }
            }
        }
    }

    #[DataProvider('responses')]
    public function testOsmMap(int $mode, string $view, string $case, string|false $reply): void
    {
        self::$requests = [];
        self::$enabled = $case !== 'disabled';
        self::$reply = $reply;
        $venue = (object) [
            'map' => 1, 'venue' => 'A & B', 'street' => 'Café & Hall 1', 'city' => 'A+B',
            'country' => 'nl', 'postalCode' => '1000 AA',
            'latitude' => $case === 'stored' ? '52.37' : '',
            'longitude' => $case === 'stored' ? '4.89' : '',
        ];
        $key = $view === 'event' ? 'event_show_mapserv' : 'global_show_mapserv';
        $html = JemOutput::mapicon($venue, $view, [$key => (string) $mode], $view === 'event' ? '' : 'link_button');
        $address = ['street' => $venue->street, 'city' => 'A+B', 'country' => 'NL', 'postalcode' => '1000 AA'];
        self::assertCount(in_array($case, ['stored', 'disabled'], true) ? 0 : 1, self::$requests);
        if (self::$requests) {
            parse_str(parse_url(self::$requests[0], PHP_URL_QUERY), $query);
            self::assertSame($address + ['format' => 'jsonv2', 'limit' => '1'], $query);
        }

        if (in_array($case, ['valid', 'stored'], true)) {
            self::assertStringContainsString(
                $mode === 4 ? 'mlat=52.37&amp;mlon=4.89' : 'data-latitude="52.37" data-longitude="4.89"',
                $html
            );
            self::assertStringNotContainsString('/ui/search.html', $html);
        } else {
            self::assertStringContainsString('/ui/search.html?' . http_build_query($address, '', '&amp;'), $html);
            self::assertStringNotContainsString('jem-osm-map', $html);
        }
    }
}

// Intercept only this test namespace. No requests reach the public service.
function ini_get(string $key): string|false
{
    return $key === 'allow_url_fopen' ? (string) OsmDetailMapTest::$enabled : \ini_get($key);
}

function file_get_contents(string $url, bool $includePath, $context): string|false
{
    OsmDetailMapTest::$requests[] = $url;
    return OsmDetailMapTest::$reply;
}

final class Factory
{
    public static function getApplication(): self
    {
        return new self();
    }

    public function getDocument(): self
    {
        return $this;
    }

    public function getWebAssetManager(): self
    {
        return $this;
    }

    public function assetExists(): bool
    {
        return true;
    }

    public function useScript(): void
    {
    }
}

final class JemHelper
{
    public static function globalattribs(): object
    {
        return new \stdClass();
    }

    public static function loadCss(): void
    {
    }

    public static function getContrastTextColor(): string
    {
        return '#fff';
    }
}

final class Uri
{
    public static function root(): string
    {
        return 'https://example.test/';
    }
}

final class JemMapHelper
{
    public static function resolveMarkerUrl(string $marker): string
    {
        return $marker;
    }
}

final class jemhtml
{
    public static function icon(): string
    {
        return '';
    }
}

final class Text
{
    public static function _(string $key): string
    {
        return $key;
    }

    public static function sprintf(string $key, string $value): string
    {
        return $value;
    }
}

final class StringHelper
{
    public static function strtoupper(string $value): string
    {
        return strtoupper($value);
    }
}
