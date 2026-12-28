<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/** GPX interchange boundary. Only numeric geometry and plain waypoint names go to Leaflet. */
final class JemGpx
{
    public const MAX_BYTES = 2097152;
    public const MAX_SEGMENTS = 128;
    public const MAX_POINTS = 20000;
    public const MAX_WAYPOINTS = 100;
    private const NS = 'http://www.topografix.com/GPX/1/1';

    private static function check(bool $valid): void
    {
        if (!$valid) {
            throw new InvalidArgumentException('COM_JEM_GPX_INVALID');
        }
    }

    private static function number(mixed $value, float $limit): float
    {
        self::check(is_numeric($value) && is_finite((float) $value) && abs((float) $value) <= $limit);

        return (float) $value;
    }

    /** Parse GPX 1.0/1.1 with a bounded, non-validating, non-network XML reader. */
    public static function parse(string $xml): array
    {
        self::check($xml !== '' && strlen($xml) <= self::MAX_BYTES && !str_contains($xml, "\0")
            && preg_match('//u', $xml) === 1 && stripos($xml, '<!DOCTYPE') === false);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader();
        try {
            self::check($reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT));
            $stack = $segments = $waypoints = [];
            $ns = null;
            $points = 0;
            $point = null;
            $paths = ['gpx/trk/trkseg/trkpt', 'gpx/rte/rtept', 'gpx/wpt'];
            while ($reader->read()) {
                self::check($reader->depth < 32 && $reader->nodeType !== XMLReader::DOC_TYPE);
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                $name = $reader->localName;
                if (!$reader->depth) {
                    $ns = $reader->namespaceURI;
                    $version = $reader->getAttribute('version');
                    self::check($name === 'gpx' && in_array($version, ['1.0', '1.1'], true)
                        && $ns === 'http://www.topografix.com/GPX/' . str_replace('.', '/', $version));
                }
                $stack = array_slice($stack, 0, $reader->depth);
                $stack[] = $reader->namespaceURI === $ns ? $name : '-';
                $path = implode('/', $stack);
                if ($path === 'gpx/trk/trkseg' || $path === 'gpx/rte') {
                    self::check(count($segments) < self::MAX_SEGMENTS);
                    $segments[] = [];
                } elseif (in_array($path, $paths, true)) {
                    self::check(++$points <= self::MAX_POINTS);
                    $xy = [self::number($reader->getAttribute('lat'), 90), self::number($reader->getAttribute('lon'), 180)];
                    unset($point);
                    if ($path === 'gpx/wpt') {
                        self::check(count($waypoints) < self::MAX_WAYPOINTS);
                        $waypoints[] = [$xy[0], $xy[1], ''];
                        $point = &$waypoints[array_key_last($waypoints)];
                    } else {
                        $index = array_key_last($segments);
                        $segments[$index][] = $xy;
                        $point = &$segments[$index][array_key_last($segments[$index])];
                    }
                } elseif ($path === 'gpx/wpt/ele') {
                    // Keep the original [lat, lon, name] prefix for existing route snapshots.
                    $point[3] = self::number(trim($reader->readString()), 12000);
                } elseif ($path === 'gpx/wpt/sym') {
                    $point[3] ??= null;
                    $point[4] = mb_substr(trim($reader->readString()), 0, 100);
                } elseif ($path === 'gpx/wpt/name') {
                    $point[2] = mb_substr(trim($reader->readString()), 0, 100);
                } elseif ($path === $paths[0] . '/ele' || $path === $paths[1] . '/ele') {
                    $point[2] = self::number(trim($reader->readString()), 12000);
                }
            }
            // Pausing a recorder can leave empty or isolated points. Keep the
            // original input limits and never join tracks across these breaks.
            $segments = array_values(array_filter($segments, static fn (array $segment): bool => count($segment) >= 2));
            self::check(libxml_get_last_error() === false && $segments !== []);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return self::summarise($segments, $waypoints);
    }

    private static function distance(array $a, array $b): float
    {
        $h = sin(deg2rad($b[0] - $a[0]) / 2) ** 2
            + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin(deg2rad($b[1] - $a[1]) / 2) ** 2;

        return 12742000 * asin(sqrt(min(1, max(0, $h))));
    }

    private static function summarise(array $segments, array $waypoints): array
    {
        $distance = $ascent = $descent = 0;
        $low = $high = null;
        $complete = true;
        foreach ($segments as $segment) {
            self::check(count($segment) >= 2);
            $previous = null;
            foreach ($segment as $p) {
                if ($previous !== null) {
                    $distance += self::distance($previous, $p);
                    if (isset($p[2], $previous[2])) {
                        $delta = $p[2] - $previous[2];
                        $ascent += max(0, $delta);
                        $descent += max(0, -$delta);
                    }
                }
                if (isset($p[2])) {
                    $low = min($low ?? $p[2], $p[2]);
                    $high = max($high ?? $p[2], $p[2]);
                } else {
                    $complete = false;
                }
                $previous = $p;
            }
        }
        self::check($distance > 0);
        $last = end($segments);

        return [
            'segments' => $segments, 'waypoints' => $waypoints, 'metres' => (int) round($distance),
            'circular' => self::distance($segments[0][0], end($last)) <= 25,
            'elevation' => $complete ? array_map('round', compact('low', 'high', 'ascent', 'descent')) : null,
        ];
    }

    /** Generate a portable GPX 1.1 track from the manual editor. */
    public static function encode(array $geometry, string $title): string
    {
        $segments = $geometry['segments'] ?? null;
        $waypoints = $geometry['waypoints'] ?? [];
        self::check(is_array($segments) && count($segments) <= self::MAX_SEGMENTS && is_array($waypoints)
            && count($waypoints) <= self::MAX_WAYPOINTS);
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNS(null, 'gpx', self::NS);
        $writer->writeAttribute('version', '1.1');
        $writer->writeAttribute('creator', 'JEM');
        $count = 0;
        $writePoint = static function ($p, string $tag) use ($writer, &$count): void {
            self::check(is_array($p) && ++$count <= self::MAX_POINTS);
            $writer->startElement($tag);
            foreach (['lat' => 90, 'lon' => 180] as $attr => $limit) {
                $writer->writeAttribute($attr, sprintf('%.7F', self::number($p[$attr === 'lat' ? 0 : 1] ?? null, $limit)));
            }
            $height = $tag === 'wpt' ? 3 : 2;
            if (isset($p[$height])) {
                $writer->writeElement('ele', sprintf('%.2F', self::number($p[$height], 12000)));
            }
            if ($tag === 'wpt') {
                foreach ([2 => 'name', 4 => 'sym'] as $index => $element) {
                    if (isset($p[$index])) {
                        self::check(is_string($p[$index]));
                        $writer->writeElement($element, mb_substr($p[$index], 0, 100));
                    }
                }
            }
            $writer->endElement();
        };
        foreach ($waypoints as $p) {
            $writePoint($p, 'wpt');
        }
        $writer->startElement('trk');
        $writer->writeElement('name', $title);
        foreach ($segments as $segment) {
            self::check(is_array($segment) && count($segment) >= 2);
            $writer->startElement('trkseg');
            foreach ($segment as $p) {
                $writePoint($p, 'trkpt');
            }
            $writer->endElement();
        }
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();
        $xml = $writer->outputMemory();
        self::check(strlen($xml) <= self::MAX_BYTES);

        return $xml;
    }
}
