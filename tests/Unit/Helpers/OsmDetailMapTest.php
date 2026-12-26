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
