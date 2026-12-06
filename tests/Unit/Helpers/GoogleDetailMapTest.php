<?php

declare(strict_types=1);

namespace JemProject\Tests\Unit\Helpers\GoogleDetailMap;

use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoogleDetailMapTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/site/classes/output.class.php');
        $start = strpos($source, 'class JemOutput');
        self::assertNotFalse($start);
        eval('namespace ' . __NAMESPACE__ . ';' . substr($source, $start));
    }

    public static function locations(): iterable
    {
        $address = 'Caf' . "\u{00E9}" . ' & Grote Markt 1, 1000 AA A+B, NL';
        $coordinates = '52.3733488,-4.8939420';
        yield 'use address in the event iframe' => [
            'event', '2', 'co.uk', 'nl', [], $address, '14',
        ];
        yield 'use address in the venue iframe' => [
            null, 2, 'com', 'en', [], $address, '14',
        ];
        yield 'use only coordinates when the address is incomplete' => [
            'event', 2, 'com', 'en', ['postalCode' => ' '], $coordinates, '14',
        ];
        yield 'use only the address when coordinates are missing' => [
            null, 2, '', '', ['latitude' => '0', 'longitude' => '0'], $address, '15',
        ];
        yield 'external link with coordinates' => [
            'event', 1, 'nl', 'nl', [], $coordinates, null,
        ];
        yield 'external link with an address and an invalid domain' => [
            null, 1, 'com/path', 'fr', ['latitude' => '', 'longitude' => ''], $address, null,
        ];
    }

    #[DataProvider('locations')]
    public function testGoogleMapOutput(
        ?string $view,
        int|string $service,
        string $domain,
        string $language,
        array $venueOverrides,
        string $expectedQuery,
        ?string $zoom
    ): void {
        $venue = self::venue($venueOverrides);
        $prefix = $view === 'event' ? 'event_' : 'global_';
        $html = JemOutput::mapicon($venue, $view, [
            $prefix . 'show_mapserv' => $service,
            $prefix . 'tld' => $domain,
            $prefix . 'lg' => $language,
        ]);
        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML($html, LIBXML_NONET));
        $iframe = $dom->getElementsByTagName('iframe')->item(0);
        $link = $dom->getElementsByTagName('a')->item(0);
        $expectedDomain = in_array($domain, ['co.uk', 'nl'], true) ? $domain : 'com';
        $expectedLanguage = $language ?: 'en';

        if ($zoom === null) {
            self::assertNull($iframe);
            self::assertCount(1, $dom->getElementsByTagName('a'));
            self::assertNotNull($link);
            self::assertSame('_blank', $link->getAttribute('target'));
            self::assertSame('noopener', $link->getAttribute('rel'));
            self::assertStringContainsString('Hall "A" & B', $link->textContent);
            $url = parse_url($link->getAttribute('href'));
            self::assertSame('www.google.' . $expectedDomain, $url['host']);
            self::assertSame('/maps/search/', $url['path']);
            parse_str($url['query'], $parameters);
            self::assertSame(['api' => '1', 'query' => $expectedQuery, 'hl' => $expectedLanguage], $parameters);
            return;
        }

        self::assertNull($link);
        self::assertNotNull($iframe);
        self::assertSame('Show Hall "A" & B on Google Maps', $iframe->getAttribute('title'));
        $url = parse_url($iframe->getAttribute('src'));
        self::assertSame('maps.google.' . $expectedDomain, $url['host']);
        self::assertSame('/maps', $url['path']);
        parse_str($url['query'], $parameters);
        self::assertSame(['hl' => $expectedLanguage, 'q' => $expectedQuery, 'z' => $zoom, 'output' => 'embed'], $parameters);
    }

    public function testGoogleMapRequiresEnabledVenueAndLocation(): void
    {
        $params = ['event_show_mapserv' => 2];
        self::assertNull(JemOutput::mapicon(self::venue(['map' => 0]), 'event', $params));
        self::assertNull(JemOutput::mapicon(self::venue(['street' => '', 'latitude' => 91]), 'event', $params));
    }

    private static function venue(array $overrides): object
    {
        return (object) ($overrides + [
            'map' => 1,
            'venue' => 'Hall "A" & B',
            'street' => 'Caf' . "\u{00E9}" . ' & Grote Markt 1',
            'postalCode' => '1000 AA',
            'city' => 'A+B',
            'country' => 'nl',
            'latitude' => '52.3733488',
            'longitude' => '-4.8939420',
        ]);
    }
}

final class Factory
{
    public static function getApplication(): object
    {
        return new \stdClass();
    }
}

final class JemHelper
{
    public static function globalattribs(): object
    {
        return new \stdClass();
    }
}

final class jemhtml
{
    public static function icon(string ...$arguments): string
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
        return sprintf('Show %s on Google Maps', $value);
    }
}

final class StringHelper
{
    public static function strtoupper(string $value): string
    {
        return strtoupper($value);
    }
}
