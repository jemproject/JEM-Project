<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Uri\Uri;
require_once is_file(dirname(__DIR__, 2) . '/site/classes/seatassignmentpolicy.class.php')
    ? dirname(__DIR__, 2) . '/site/classes/seatassignmentpolicy.class.php'
    : JPATH_SITE . '/components/com_jem/classes/seatassignmentpolicy.class.php';

/** Non-executable visual metadata stored with an immutable seat-plan revision. */
final class JemSeatPlanDrawing
{
    /**
     * Validate the active area's presentation; capacity and identities remain separate.
     * @param array $document Submitted area document.
     * @return array Normalised visual data, safe to render using SVG DOM attributes.
     */
    public static function normalise(array $document): array
    {
        $width = self::number($document['canvas']['width'] ?? 1000, 100, 20000);
        $height = self::number($document['canvas']['height'] ?? 700, 100, 20000);
        $drawing = $document['drawing'] ?? [];
        if (!is_array($drawing)) {
            throw new InvalidArgumentException('Invalid drawing');
        }
        $floor = self::number($drawing['floor'] ?? 0, -99, 999);
        if ($floor !== floor($floor)) {
            throw new InvalidArgumentException('Invalid floor');
        }
        $result = [
            'floor' => (int) $floor,
            'assignment' => JemSeatAssignmentPolicy::normalise($drawing['assignment'] ?? []),
            'floor_label' => self::label($drawing['floor_label'] ?? '', 60),
            'outline' => self::path($drawing['outline'] ?? [], $width, $height),
            'overview_path' => self::path($drawing['overview_path'] ?? [], 1000, 700),
            'objects' => [],
            'appearance' => [],
        ];
        $objects = $drawing['objects'] ?? [];
        if (!is_array($objects) || count($objects) > 100) {
            throw new InvalidArgumentException('Invalid objects');
        }
        $seatKeys = array_fill_keys(array_column($document['seats'] ?? [], 'key'), true);
        foreach ($objects as $object) {
            if (!is_array($object) || !in_array($object['kind'] ?? '', ['label', 'stage', 'screen', 'rectangle', 'ellipse', 'line', 'stairs'], true)) {
                throw new InvalidArgumentException('Invalid object');
            }
            $key = $object['key'] ?? '';
            if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key) || isset($result['objects'][$key]) || isset($seatKeys[$key])) {
                throw new InvalidArgumentException('Invalid object identity');
            }
            $normal = [
                'key' => $key, 'kind' => $object['kind'],
                'label' => self::label($object['label'] ?? '', 100),
                'x' => self::number($object['x'] ?? null, 0, $width),
                'y' => self::number($object['y'] ?? null, 0, $height),
                'width' => self::number($object['width'] ?? 120, 8, $width),
                'height' => self::number($object['height'] ?? 40, 8, $height),
            ] + self::style($object);
            $result['objects'][$key] = $normal;
        }
        $result['objects'] = array_values($result['objects']);
        foreach ($document['seats'] ?? [] as $seat) {
            // Seat keys have already passed the authoritative seat validator.
            $symbol = $seat['symbol'] ?? 'none';
            if (!in_array($symbol, ['none', 'armchair', 'chair', 'stool', 'wheelchair', 'child'], true)) {
                throw new InvalidArgumentException('Invalid seat symbol');
            }
            $result['appearance'][$seat['key']] = self::style($seat) + [
                'zone' => self::label($seat['zone'] ?? '', 60),
                'symbol' => $symbol,
                'width' => self::number($seat['width'] ?? $seat['size'] ?? 16, 8, 64),
                'height' => self::number($seat['height'] ?? $seat['size'] ?? 16, 8, 64),
            ];
            if (($seat['restricted_view'] ?? false) === true) {
                $result['appearance'][$seat['key']]['restricted_view'] = true;
            }
        }

        return $result;
    }

    /**
     * Resolve a pinned, local raster background without exposing arbitrary paths or URLs.
     * @param mixed $path Relative image path recorded by the plan service.
     * @return string Existing site image URL, or empty for unavailable/invalid media.
     */
    public static function backgroundUrl(mixed $path): string
    {
        if (!is_string($path) || !preg_match('~^images/jem/venues/[a-z0-9_./-]+\.(?:png|jpe?g|webp|gif)$~iD', $path)
            || in_array('..', explode('/', $path), true) || !defined('JPATH_SITE')) {
            return '';
        }
        $root = realpath(JPATH_SITE . '/images/jem/venues');
        $file = realpath(JPATH_SITE . '/' . $path);
        if (!$root || !$file || !is_file($file)
            || !str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $root) . '/')) {
            return '';
        }

        return rtrim(Uri::root(), '/') . '/'
            . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** @param array $value Seat or decorative object. @return array Strict colours and rotation. */
    public static function style(array $value): array
    {
        $result = ['angle' => self::number($value['angle'] ?? 0, -360, 360)];
        foreach (['fill' => '#dcebf6', 'stroke' => '#315e7c'] as $name => $default) {
            $colour = $value[$name] ?? $default;
            if (!is_string($colour) || !preg_match('/^#[0-9a-f]{6}$/Di', $colour)) {
                throw new InvalidArgumentException('Invalid colour');
            }
            $result[$name] = strtolower($colour);
        }

        return $result;
    }

    /**
     * A closed path with a quadratic control point on each optional curved outgoing edge.
     * @param mixed $points Array of x/y and optional cx/cy, never submitted SVG markup.
     * @param float $width Canvas width.
     * @param float $height Canvas height.
     * @return array Bounded points; an empty path means no custom outline.
     */
    private static function path(mixed $points, float $width, float $height): array
    {
        if (!is_array($points) || (count($points) > 0 && count($points) < 3) || count($points) > 100) {
            throw new InvalidArgumentException('Invalid outline');
        }
        $result = [];
        foreach ($points as $point) {
            if (!is_array($point)) {
                throw new InvalidArgumentException('Invalid vertex');
            }
            $normal = ['x' => self::number($point['x'] ?? null, 0, $width),
                'y' => self::number($point['y'] ?? null, 0, $height)];
            if (isset($point['cx']) || isset($point['cy'])) {
                $normal['cx'] = self::number($point['cx'] ?? null, 0, $width);
                $normal['cy'] = self::number($point['cy'] ?? null, 0, $height);
            }
            $result[] = $normal;
        }

        return $result;
    }

    /** @param mixed $value Plain label. @param int $length Maximum length. @return string Safe text. */
    private static function label(mixed $value, int $length): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $length
            || preg_match('/[\x00-\x1f\x7f<>]/u', $value)) {
            throw new InvalidArgumentException('Invalid label');
        }

        return trim($value);
    }

    /** @param mixed $value Scalar. @param float $min Minimum. @param float $max Maximum. @return float Finite value. */
    private static function number(mixed $value, float $min, float $max): float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)
            || !is_finite((float) $value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('Invalid coordinate');
        }

        return round((float) $value, 2);
    }
}
