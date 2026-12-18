<?php

declare(strict_types=1);

// Real toolbar methods/templates and raw view; no application boot, database or outgoing mail.
namespace Joomla\CMS {
    final class Factory
    {
        public static object $app;

        /** @return object Controlled application boundary. */
        public static function getApplication(): object
        {
            return self::$app;
        }
    }
}

namespace Joomla\CMS\Language {
    final class Text
    {
        /** @param string $key Language key. @return string Observable language key. */
        public static function _(string $key): string
        {
            return $key;
        }
    }
}

namespace Joomla\CMS\Router {
    final class Route
    {
        /** @param string $url URL. @param bool $escape Unused boundary flag. @return string URL. */
        public static function _(string $url, bool $escape = true): string
        {
            return $url;
        }
    }
}

namespace Joomla\CMS\Uri {
    final class Uri
    {
        /** @return self Fixed local request URI. */
        public static function getInstance(): self
        {
            return new self();
        }

        /** @param array $parts Requested components. @return string Test origin. */
        public function toString(array $parts = []): string
        {
            return 'https://example.test';
        }
    }
}

namespace Joomla\CMS\HTML {
    final class HTMLHelper
    {
        /** @param string $type Helper. @param mixed ...$args Arguments. @return string Minimal markup. */
        public static function _(string $type, mixed ...$args): string
        {
            return $type === 'link' ? '<a href="' . $args[0] . '">' . $args[1] . '</a>' : '<div></div>';
        }
    }
}

namespace Joomla\CMS\MVC\View {
    class HtmlView
    {
        public ?object $row = null;
        public array $children = [];
        public array $reads = [];

        /** @param string $key Model getter. @return mixed Fixture row or categories. */
        public function get(string $key): mixed
        {
            $this->reads[] = $key;
            return $key === 'Item' ? $this->row : [];
        }

        /** @return object Controlled programme lookup. */
        public function getModel(): object
        {
            return new class ($this->children) {
                /** @param array $children Programme fixtures. */
                public function __construct(private array $children)
                {
                }

                /** @param int $id Event ID. @return object|null Programme event. */
                public function getItem(int $id): ?object
                {
                    return $this->children[$id] ?? null;
                }

                /** @param int $id Event ID. @return array Empty fixture categories. */
                public function getCategories(int $id): array
                {
                    return [];
                }
            };
        }
    }
}

namespace {
    use Joomla\CMS\Factory;
    use Joomla\Registry\Registry;

    $root = $argv[1];
    $options = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    require rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\') . '/libraries/vendor/autoload.php';
    define('_JEXEC', 1);
    define('JPATH_COMPONENT_SITE', $root . '/site');
    require $root . '/site/views/event/view.raw.php';

    class EventIconBoundary
    {
        /** @param mixed ...$args Unused permission arguments. @return string No create button. */
        public static function submitbutton(mixed ...$args): string
        {
            return '';
        }
        /** @param mixed ...$args Unused permission arguments. @return string No create button. */
        public static function addvenuebutton(mixed ...$args): string
        {
            return '';
        }
        /** @param mixed ...$args Unused view arguments. @return bool PDF enabled independently. */
        public static function isPdfViewEnabled(mixed ...$args): bool
        {
            return true;
        }
        /** @param string $url Fixture URL. @return string PDF marker. */
        public static function pdfbutton(string $url): string
        {
            return '<a class="pdf">PDF</a>';
        }
        /** @param string $url Fixture URL. @return string Unchanged URL. */
        public static function buildPrintLink(string $url): string
        {
            return $url;
        }
        /** @param string $url Fixture URL. @return string Escaped URL. */
        public static function escapeLinkAttribute(string $url): string
        {
            return htmlspecialchars($url, ENT_QUOTES);
        }
        /** @param mixed ...$args Tooltip fields. @return string No presentation decoration. */
        public static function tooltip(mixed ...$args): string
        {
            return '';
        }
        /** @param mixed ...$args Sharing arguments. @return string Share marker. */
        public static function shareLinkButton(mixed ...$args): string
        {
            return '<a class="share">Share</a>';
        }
    }

    class JemMailtoHelper
    {
        /** @param mixed ...$args Link arguments. @return string Harmless mail fixture token. */
        public static function addLink(mixed ...$args): string
        {
            return 'fixture';
        }
    }

    class jemhtml
    {
        /** @param string $file Image. @param string $class Class. @param string $label Label. @param mixed ...$args Options. @return string Icon markup. */
        public static function icon(string $file, string $class, string $label, mixed ...$args): string
        {
            return '<i class="' . $class . '">' . $label . '</i>';
        }
    }

    class JemHelper
    {
        public static Registry $settings;
        public static array $events = [];
        public static string $filename = '';

        /** @return Registry Actual Joomla parameter bag. */
        public static function globalattribs(): Registry
        {
            return self::$settings;
        }
        /** @return object Calendar sink. */
        public static function getCalendarTool(): object
        {
            return new stdClass();
        }
        /** @param object $calendar Sink. @param object $event Event. @return void */
        public static function icalAddEvent(object $calendar, object $event): void
        {
            self::$events[] = $event->id;
        }
        /** @param object $calendar Sink. @param string $filename Download name. @return void */
        public static function sendCalendar(object $calendar, string $filename): void
        {
            self::$filename = $filename;
        }
    }

    class JemFrontendAccess
    {
        /** @param bool $allowed Computed permission. @param object $app Application. @return bool Access result. */
        public static function enforceViewAccess(bool $allowed, object $app): bool
        {
            $app->accessChecked = true;
            return $allowed;
        }
    }

    Factory::$app = new class {
        public object $input;
        public bool $guest = false;
        public bool $closed = false;
        public bool $accessChecked = false;

        /** Set up request inputs without changing the local Joomla installation. */
        public function __construct()
        {
            $this->input = new class {
                public string $layout = 'ics';
                public int $print = 0;
                /** @param mixed ...$args Request arguments. @return int Print mode. */
                public function get(mixed ...$args): int
                {
                    return $this->print;
                }
                /** @param mixed ...$args Request arguments. @return string Requested layout. */
                public function getCmd(mixed ...$args): string
                {
                    return $this->layout;
                }
            };
        }

        /** @param string $client Client. @return bool Whether site was requested. */
        public function isClient(string $client): bool
        {
            return $client === 'site';
        }
        /** @return object Fixture identity. */
        public function getIdentity(): object
        {
            return (object) ['guest' => $this->guest];
        }
        /** @return void Record the PDF-unavailable exit without sending a response. */
        public function close(): void
        {
            $this->closed = true;
        }
    };

    $imports = 'use Joomla\CMS\Factory; use Joomla\CMS\Language\Text; use Joomla\CMS\Router\Route;'
        . 'use Joomla\CMS\Uri\Uri; use Joomla\CMS\HTML\HTMLHelper;';
    $source = file_get_contents($root . '/site/classes/output.class.php');
    $methods = '';
    foreach (['createButtonBar', 'printbutton', 'mailbutton', 'icalbutton'] as $name) {
        if (!preg_match('/static public function\s+' . $name . '\(.*?\n    }/s', $source, $match)) {
            throw new RuntimeException('Missing output method: ' . $name);
        }
        $methods .= $match[0];
    }
    eval($imports . ' class JemOutput extends EventIconBoundary {' . $methods . '}');

    $results = [];
    foreach ($options['cases'] as $case) {
        JemHelper::$settings = new Registry($case['settings'] ?? []);
        $params = clone JemHelper::$settings;
        $params->merge(new Registry($case['overrides'] ?? []));
        Factory::$app->guest = (bool) ($case['guest'] ?? false);
        Factory::$app->input->print = (int) ($case['print'] ?? 0);
        if ($options['mode'] === 'toolbar') {
            $source = file_get_contents($root . '/site/views/event/tmpl/' . $options['layout']);
            if (!preg_match('/<div class="buttons jem-event-toolbar">\s*<\?php(.*?)\?>/s', $source, $match)) {
                throw new RuntimeException('Missing event toolbar');
            }
            $view = new class {
                public object $item;
                public string $print_link = '/print';
                public string $pdf_link = '/pdf';
                public object $permissions;
                /** @return string Actual view context. */
                public function getName(): string
                {
                    return 'event';
                }
            };
            $view->item = (object) ['slug' => '42:event', 'params' => $params];
            $view->permissions = new stdClass();
            ob_start();
            (function (string $code): void { eval($code); })->call($view, $match[1]);
            $results[] = ['html' => ob_get_clean()];
            continue;
        }

        $view = new JemViewEvent();
        $params->set('access-view', $case['access'] ?? true);
        $view->row = empty($case['missing']) ? (object) [
            'did' => 42, 'alias' => 'event', 'params' => $params,
            'parent_event_id' => 0, 'child_events' => [],
        ] : null;
        foreach (($case['children'] ?? []) as $id => $child) {
            $view->row->child_events[] = (object) ['id' => $id];
            $view->children[$id] = $child === null ? null : (object) [
                'did' => $id, 'alias' => 'child', 'params' => new Registry($child),
            ];
        }
        JemHelper::$events = [];
        JemHelper::$filename = '';
        Factory::$app->closed = false;
        Factory::$app->accessChecked = false;
        Factory::$app->input->layout = $case['layout'] ?? 'ics';
        $error = null;
        ob_start();
        try {
            $view->display();
        } catch (Exception $exception) {
            $error = ['code' => $exception->getCode(), 'message' => $exception->getMessage()];
        }
        $results[] = [
            'error' => $error, 'body' => ob_get_clean(), 'events' => JemHelper::$events,
            'filename' => JemHelper::$filename, 'reads' => $view->reads,
            'accessChecked' => Factory::$app->accessChecked, 'closed' => Factory::$app->closed,
        ];
    }
    echo json_encode($results, JSON_THROW_ON_ERROR);
}
