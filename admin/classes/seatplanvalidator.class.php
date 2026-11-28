<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

/** Validates non-executable seat geometry against an authoritative capacity area. */
final class JemSeatPlanValidator
{
    public const MAX_AREA_SEATS = 20000;
    public const MAX_DIMENSION = 20000;
    public const TYPES = ['standard', 'wheelchair', 'companion', 'stroller', 'child'];

    /**
     * Validate one area's drawing, including disabled positions in its physical capacity.
     *
     * Auxiliary stroller spaces do not count as admissions. Overlap checks use a spatial
     * grid rather than comparing every possible pair, so large areas remain practical.
     *
     * @param array $seats Submitted positions; IDs are stable across plan revisions.
     * @param int $capacity Configured area capacity, never supplied by the drawing.
     * @param array $canvas Width and height in plan units.
     * @param bool $complete Require an exact physical capacity match for publication.
     * @return array Normalised seats, totals and structured validation errors.
     */
    public static function validate(array $seats, int $capacity, array $canvas, bool $complete = false): array
    {
        $errors = [];
        $normal = [];
        $identities = [];
        $labels = [];
        $grid = [];
        $physical = 0;
        $disabled = 0;
        $auxiliary = 0;
        $width = self::number($canvas['width'] ?? null);
        $height = self::number($canvas['height'] ?? null);

        if ($capacity < 1 || $width === null || $height === null
            || $width < 100 || $height < 100
            || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            return self::result([], 0, 0, 0, [['code' => 'canvas', 'seats' => []]]);
        }
        if (count($seats) > self::MAX_AREA_SEATS) {
            return self::result([], 0, 0, 0, [['code' => 'limit', 'seats' => []]]);
        }

        foreach (array_values($seats) as $index => $seat) {
            if (count($errors) >= 100) {
                $errors[] = ['code' => 'too_many_errors', 'seats' => []];
                break;
            }
            if (!is_array($seat)) {
                $errors[] = ['code' => 'position', 'seats' => [$index]];
                continue;
            }
            $id = is_string($seat['key'] ?? null) ? $seat['key'] : '';
            $row = self::label($seat['row'] ?? null);
            $label = self::label($seat['label'] ?? null);
            $type = is_string($seat['type'] ?? null) ? $seat['type'] : '';
            $x = self::number($seat['x'] ?? null);
            $y = self::number($seat['y'] ?? null);
            $size = self::number($seat['size'] ?? 16);
            $angle = self::number($seat['angle'] ?? 0);
            $seatWidth = self::number($seat['width'] ?? $size);
            $seatHeight = self::number($seat['height'] ?? $size);
            $radians = deg2rad($angle ?? 0);
            $extentX = ($seatWidth ?? 0) / 2 * abs(cos($radians)) + ($seatHeight ?? 0) / 2 * abs(sin($radians));
            $extentY = ($seatWidth ?? 0) / 2 * abs(sin($radians)) + ($seatHeight ?? 0) / 2 * abs(cos($radians));
            $isDisabled = self::flag($seat['disabled'] ?? false);
            $counts = self::flag($seat['counts_capacity'] ?? true);

            if (!preg_match('/^[a-f0-9]{32}$/D', $id) || $row === null || $label === null
                || !in_array($type, self::TYPES, true) || $isDisabled === null || $counts === null
                || (!$counts && $type !== 'stroller')
                || $x === null || $y === null || $size === null || $size < 8 || $size > 64
                || $seatWidth === null || $seatHeight === null || $seatWidth < 8 || $seatWidth > 64 || $seatHeight < 8 || $seatHeight > 64
                || $angle === null || abs($angle) > 360
                || $x < $extentX || $y < $extentY || $x + $extentX > $width || $y + $extentY > $height) {
                $errors[] = ['code' => 'position', 'seats' => [$index]];
                continue;
            }

            $labelKey = mb_strtolower($row . "\0" . $label, 'UTF-8');
            if (isset($identities[$id])) {
                $errors[] = ['code' => 'identity', 'seats' => [$identities[$id], $index]];
            }
            if (isset($labels[$labelKey])) {
                $errors[] = ['code' => 'label', 'seats' => [$labels[$labelKey], $index]];
            }
            $identities[$id] = $index;
            $labels[$labelKey] = $index;

            $cellX = (int) floor($x / 128);
            $cellY = (int) floor($y / 128);
            for ($cx = $cellX - 1; $cx <= $cellX + 1; ++$cx) {
                for ($cy = $cellY - 1; $cy <= $cellY + 1; ++$cy) {
                    foreach ($grid[$cx . ':' . $cy] ?? [] as $other) {
                        $previous = $normal[$other];
                        if (self::overlaps($x, $y, $seatWidth, $seatHeight, $angle, $previous)) {
                            $errors[] = ['code' => 'overlap', 'seats' => [$previous['_index'], $index]];
                        }
                    }
                }
            }
            $grid[$cellX . ':' . $cellY][] = count($normal);
            $normal[] = [
                'key' => $id, 'row' => $row, 'label' => $label, 'type' => $type,
                'x' => $x, 'y' => $y, 'size' => max($seatWidth, $seatHeight),
                'width' => $seatWidth, 'height' => $seatHeight, 'angle' => $angle, 'disabled' => $isDisabled,
                'counts_capacity' => $counts, '_index' => $index,
            ];
            $physical += (int) $counts;
            $disabled += (int) ($counts && $isDisabled);
            $auxiliary += (int) !$counts;
        }

        if ($physical > $capacity || ($complete && $physical !== $capacity)) {
            $errors[] = ['code' => 'capacity', 'seats' => [], 'expected' => $capacity, 'actual' => $physical];
        }
        foreach ($normal as &$seat) {
            unset($seat['_index']);
        }
        unset($seat);

        return self::result($normal, $physical, $disabled, $auxiliary, $errors);
    }

    /**
     * Separating-axis test for rotated rectangular footprints; touching edges are allowed.
     * @param float $x Centre x.
     * @param float $y Centre y.
     * @param float $width Seat width.
     * @param float $height Seat height.
     * @param float $angle Orientation in degrees.
     * @param array $other Previously validated seat.
     * @return bool True when the interiors overlap.
     */
    private static function overlaps(float $x, float $y, float $width, float $height, float $angle, array $other): bool
    {
        $a = deg2rad($angle);
        $b = deg2rad($other['angle']);
        $axes = [[cos($a), sin($a)], [-sin($a), cos($a)], [cos($b), sin($b)], [-sin($b), cos($b)]];
        foreach ($axes as [$nx, $ny]) {
            $radius = $width / 2 * abs($nx * cos($a) + $ny * sin($a)) + $height / 2 * abs(-$nx * sin($a) + $ny * cos($a))
                + $other['width'] / 2 * abs($nx * cos($b) + $ny * sin($b)) + $other['height'] / 2 * abs(-$nx * sin($b) + $ny * cos($b));
            if (abs(($x - $other['x']) * $nx + ($y - $other['y']) * $ny) >= $radius - 0.000001) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $value Scalar coordinate. @return float|null Finite rounded value. */
    private static function number(mixed $value): ?float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) ? round($number, 2) : null;
    }

    /** @param mixed $value Submitted flag. @return bool|null Strict boolean or invalid. */
    private static function flag(mixed $value): ?bool
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => null,
        };
    }

    /** @param mixed $value User-visible row or seat name. @return string|null Safe plain text. */
    private static function label(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = trim($value);

        return $value !== '' && mb_strlen($value, 'UTF-8') <= 32
            && !preg_match('/[\x00-\x1F\x7F<>]/u', $value) ? $value : null;
    }

    /**
     * Build the validation result without deriving public availability from physical capacity.
     * @param array $seats Normalised positions.
     * @param int $physical Positions that count towards capacity, including disabled seats.
     * @param int $disabled Unusable capacity positions.
     * @param int $auxiliary Positions that do not represent admissions.
     * @param array $errors Structured error codes and affected indexes.
     * @return array Validation data for editor and publication workflows.
     */
    private static function result(array $seats, int $physical, int $disabled, int $auxiliary, array $errors): array
    {
        return [
            'seats' => $seats, 'physical' => $physical, 'disabled' => $disabled,
            'usable' => $physical - $disabled, 'auxiliary' => $auxiliary, 'errors' => $errors,
        ];
    }
}
