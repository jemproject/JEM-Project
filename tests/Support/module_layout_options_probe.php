<?php

declare(strict_types=1);

// Isolated presentation boundary: real layouts and action-formatting methods, no site or database.
namespace Joomla\CMS\Language {
    final class Text
    {
        /** @param string $key Language key. @return string Visible key for assertions. */
        public static function _(string $key): string
        {
            return $key;
        }

        /** @param string $key Key. @param mixed ...$args Values. @return string Fixture text. */
        public static function sprintf(string $key, mixed ...$args): string
        {
            return $key . ' ' . implode(' ', $args);
        }
    }
}

namespace Joomla\CMS\Uri {
    final class Uri
    {
        /** @return self Fixture URI service. */
        public static function getInstance(): self
        {
            return new self();
        }

        /** @param bool $pathOnly Unused fixture argument. @return string Test base URL. */
        public static function base(bool $pathOnly = false): string
        {
            return 'https://example.test/';
        }

        /** @param bool $pathOnly Unused fixture argument. @return string Test root URL. */
        public static function root(bool $pathOnly = false): string
        {
            return self::base($pathOnly);
        }
    }
}

namespace Joomla\CMS\Helper {
    final class ModuleHelper
    {
        /** @param string $module Module. @param string $layout Partial. @return string Real layout path. */
        public static function getLayoutPath(string $module, string $layout): string
        {
            return $GLOBALS['fixtureRoot'] . '/modules/' . $module . '/tmpl/' . $layout . '.php';
        }
    }
}

namespace Joomla\CMS {
    final class Factory
    {
        public static array $css = [];

        /** @return object Application with an in-memory style sink. */
        public static function getApplication(): object
        {
            return new class {
                /** @return object Document accepting both legacy and current CSS registration. */
                public function getDocument(): object
                {
                    return new class {
                        /** @param string $css CSS text. @return void Store layout styles. */
                        public function addStyleDeclaration(string $css): void
                        {
                            Factory::$css[] = $css;
                        }

                        /** @return object Web asset sink. */
                        public function getWebAssetManager(): object
                        {
                            return new class {
                                /** @param string $css CSS text. @return void Store layout styles. */
                                public function addInlineStyle(string $css): void
                                {
                                    Factory::$css[] = $css;
                                }
                            };
                        }
                    };
                }
            };
        }
    }
}

namespace {
    define('_JEXEC', 1);
    [$script, $fixtureRoot, $moduleName, $layout, $json] = $argv;
    $changes = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

    // Preserve real formatting/normalisation while excluding unrelated Joomla bootstrap dependencies.
    $source = file_get_contents($fixtureRoot . '/site/helpers/helper.php');
    $methods = '';
    foreach (['getMoreInformationDisplay', 'getMoreInformationClass', 'getModuleActionId', 'jemStringContains'] as $name) {
        if (!preg_match('/static public function ' . $name . '\(.*?\n    }/s', $source, $match)) {
            throw new RuntimeException('Missing helper method: ' . $name);
        }
        $methods .= $match[0];
    }
    eval('class JemHelper extends ModuleLayoutHelperBoundary {' . $methods . '}');

    class ModuleLayoutHelperBoundary
    {
        /** @return object Minimal image/flag settings consumed by the layouts. */
        public static function config(): object
        {
            return (object) ['flagicons_path' => 'images/flags-iso/', 'imagewidth' => 400];
        }

        /** @param mixed ...$args Asset names. @return void External styles are outside these tests. */
        public static function loadCss(mixed ...$args): void
        {
        }
    }

    final class JemOutput
    {
        public static function formattime(string $time, string $format = '', bool $suffix = true): string
        {
            return $format === '' ? $time : (new \DateTimeImmutable($time))->format($format);
        }

        public static function formatdate(string $date, string $format = ''): string
        {
            return $format === '' ? $date : (new \DateTimeImmutable($date))->format($format);
        }

        /** @param mixed ...$args Event data. @return string Status is tested separately. */
        public static function moduleEventStatusBadge(mixed ...$args): string
        {
            return '';
        }

        /** @param mixed ...$args Event data. @return string Status is tested separately. */
        public static function moduleEventStatusRibbon(mixed ...$args): string
        {
            return '';
        }

        /** @return string Lightbox asset loading is outside this layout regression. */
        public static function lightbox(): string
        {
            return '';
        }

        /** @param mixed ...$args Event data. @return string No recurrence icon in this fixture. */
        public static function recurrenceicon(mixed ...$args): string
        {
            return '';
        }

        /** @param mixed ...$args Event data. @return string No publication icon in this fixture. */
        public static function publishstateicon(mixed ...$args): string
        {
            return '';
        }
    }

    $xml = simplexml_load_file($fixtureRoot . '/modules/' . $moduleName . '/' . $moduleName . '.xml');
    $values = [];
    foreach ($xml->xpath('//field') as $field) {
        $values[(string) $field['name']] = isset($field['default']) ? (string) $field['default'] : '';
    }
    $values = array_replace($values, [
        'showtitle' => 1, 'showvenue' => 1, 'showcategory' => 1, 'showtype' => 1,
        'showdesc' => 1, 'showflyer' => 1, 'showcalendar' => 1, 'linkdet' => 2,
        'linkloc' => 1, 'linkevent' => 1, 'linkvenue' => 1, 'linktype' => 1,
        'highlight_featured' => 1, 'show_more_information' => 'link',
        'show_more_information_title' => 1, 'readmore' => 'link', 'flyer_link_type' => 0,
        'moduleclass_sfx' => '', 'datemethod' => 1, 'formatdate' => 'Y-m-d', 'formattime' => 'H:i',
    ], $changes);
    $params = new class ($values) {
        /** @param array $values XML defaults plus scenario overrides. */
        public function __construct(private array $values)
        {
        }

        /** @param string $key Parameter. @param mixed $default Fallback. @return mixed Stored value. */
        public function get(string $key, mixed $default = null): mixed
        {
            return $this->values[$key] ?? $default;
        }
    };

    $item = new stdClass();
    // Empty presentation fields allow the fixture to cover both maintained branches.
    foreach (glob($fixtureRoot . '/modules/' . $moduleName . '/tmpl/*.php') as $path) {
        preg_match_all('/\$item->([a-zA-Z_][a-zA-Z_0-9]*)/', file_get_contents($path), $matches);
        foreach ($matches[1] as $name) {
            $item->$name = '';
        }
    }
    $data = [
        'eventid' => 42, 'featured' => 1, 'published' => 1, 'title' => 'Test event', 'fulltitle' => 'Test event',
        'venue' => 'Test venue', 'city' => 'Test city', 'country' => 'ES', 'state' => 'Test region',
        'link' => '/event', 'eventlink' => '/event', 'venueurl' => '/venue',
        'venuelink' => $params->get('linkvenue') ? '/venue' : '',
        'typename' => 'Test type', 'typelink' => $params->get('linktype') ? '/type' : '',
        'articlelink' => '/article', 'articletitle' => 'Test article', 'catname' => 'Test category',
        'dates' => '2026-12-01', 'times' => '19:00', 'enddates' => '2026-12-02', 'endtimes' => '21:00',
        'date' => '1 December 2026', 'time' => '19:00 - 21:00', 'dateinfo' => '1 December 2026 19:00 - 21:00',
        'day' => '1', 'month' => 'December', 'year' => '2026', 'dayname' => 'Tuesday',
        'startdate' => ['day' => '1', 'month' => 'December', 'weekday' => 'Tuesday'],
        'eventimage' => '/poster.jpg', 'eventimageorig' => '/poster.jpg', 'eventimagedisplay' => '/poster.jpg',
        'venueimage' => '/venue.jpg', 'eventimagestyle' => '', 'eventimagecontainerstyle' => '',
        'flyerlink' => '/poster.jpg', 'eventdescription' => 'Test description', 'readmore' => 1,
        'colorclass' => 'category', 'color' => '#008844', 'color_is_dark' => 1,
        'registra' => 1, 'maxplaces' => 100, 'availableplaces' => 70, 'placespercent' => 70,
        'categories' => [], 'recurrence_type' => 0,
    ];
    foreach (array_replace($data, $changes['_item'] ?? []) as $key => $value) {
        $item->$key = $value;
    }
    $list = [];
    foreach ($changes['_items'] ?? [[]] as $overrides) {
        $list[] = (object) array_replace((array) $item, $overrides);
    }

    /** Convert template warnings into failures instead of silently producing partial HTML. */
    set_error_handler(static function ($number, $message, $file, $line): never {
        throw new ErrorException($message, 0, $number, $file, $line);
    });
    ob_start();
    try {
        foreach ($changes['_module_ids'] ?? [123] as $moduleId) {
            $module = (object) ['id' => $moduleId];
            include $fixtureRoot . '/modules/' . $moduleName . '/tmpl/' . $layout . '.php';
        }
        echo json_encode(['html' => ob_get_clean(), 'css' => \Joomla\CMS\Factory::$css], JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        ob_end_clean();
        echo json_encode(['error' => $error->getMessage(), 'file' => $error->getFile(), 'line' => $error->getLine()]);
        exit(1);
    }
}
