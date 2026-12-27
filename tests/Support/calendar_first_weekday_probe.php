<?php

declare(strict_types=1);

namespace Joomla\CMS {
    final class Factory
    {
        public static object $app;

        /** @return object Controlled application. */
        public static function getApplication(): object
        {
            return self::$app;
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

namespace Joomla\CMS\Language {
    final class Text
    {
        /** @param string $key Language key. @return string Fixture label. */
        public static function _(string $key): string
        {
            return $key;
        }
    }
}

namespace Joomla\CMS\Uri {
    final class Uri
    {
        private array $query = ['view' => 'weekcal', 'Itemid' => 17, 'task' => 'archive', 'modjemcal_month' => 11];

        public function delVar(string $name): void
        {
            unset($this->query[$name]);
        }

        /** @return self Current fixture URL. */
        public static function getInstance(): self
        {
            return new self();
        }

        /** @param string $key Query key. @param mixed $value Value. @return void */
        public function setVar(string $key, mixed $value): void
        {
            $this->query[$key] = $value;
        }

        /** @param array $parts URL parts. @return string Navigation target. */
        public function toString(array $parts): string
        {
            return '/index.php?' . http_build_query($this->query);
        }
    }
}

namespace {
    use Joomla\CMS\Factory;
    use Joomla\CMS\Language\Text;
    use Joomla\Registry\Registry;

    define('_JEXEC', 1);
    define('JEM_TEST_ROOT', $argv[1]);
    require rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\') . '/libraries/vendor/autoload.php';
    require JEM_TEST_ROOT . '/tests/Support/calendar_weekday_fixture.php';
    require JEM_TEST_ROOT . '/site/helpers/calendarnavigation.php';

    final class JemHelper
    {
        use \JemProject\Tests\Support\CalendarWeekdayFixture;

        public static object $settings;

        /** @return object Controlled JEM configuration. */
        public static function config(): object
        {
            return self::$settings;
        }

        /** @return string Civil date, deliberately outside the ISO boundary fixture. */
        public static function getJoomlaDate(): string
        {
            return '2026-11-27';
        }
    }

    final class jemhtml
    {
        /** @return string Isolated icon label; assets are unrelated to weekday rendering. */
        public static function icon(string $image, string $icon, string $alt, array $attributes): string
        {
            return $alt;
        }
    }

    /** @param string $path Source. @param string $name Method. @return string Real source method. */
    function sourceMethod(string $path, string $name): string
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/' . $path);
        if (!preg_match('/    (?:private static|public static|public|) ?function ' . $name . '\(.*?^    }/ms', $source, $match)) {
            throw new RuntimeException('Method not found: ' . $name);
        }
        return $match[0];
    }

    eval('use Joomla\CMS\Factory; class WeekProbe { private ?array $calendarPeriod = null;'
        . sourceMethod('site/models/weekcal.php', 'getCalendarPeriod') . '}');
    eval('class PdfProbe {' . str_replace('private static', 'public static',
        sourceMethod('site/classes/pdfview.class.php', 'getCalendarFirstWeekday')) . '}');
    $calendarSource = file_get_contents(JEM_TEST_ROOT . '/site/classes/calendar.class.php');
    $calendarSource = preg_replace('/^<\?php|\?>\s*$/', '', $calendarSource);
    $calendarSource = preg_replace('/^require_once.*?;\s*$/m', '', $calendarSource);
    $calendarSource = str_replace('class JemCalendar', '#[\\AllowDynamicProperties] class JemCalendar', $calendarSource);
    eval($calendarSource);

    $moduleSource = file_get_contents(JEM_TEST_ROOT . '/modules/mod_jem_cal/mod_jem_cal.php');
    if (!preg_match('/\$first_day\s*=.*?(?=\$Year_length)/s', $moduleSource, $moduleMatch)) {
        throw new RuntimeException('Missing module first-day preparation');
    }
    $consumers = [];
    foreach (['calendar', 'category', 'venue', 'weekcal'] as $view) {
        $source = file_get_contents(JEM_TEST_ROOT . '/site/views/' . $view . '/view.html.php');
        preg_match('/\$cal->setFirstWeekDay\(.*?;/', $source, $match);
        $consumers[$view] = $match[0];
    }
    foreach (['tmpl/default.php', 'view.raw.php'] as $file) {
        $source = file_get_contents(JEM_TEST_ROOT . '/site/views/annualcalendar/' . $file);
        preg_match('/\$firstWeekDay\s*=.*?;/', $source, $match);
        $consumers['annual/' . $file] = $match[0];
    }

    $cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $results = [];
    foreach ($cases as $case) {
        JemHelper::$settings = (object) (array_key_exists('global', $case) ? ['weekdaystart' => $case['global']] : []);
        $params = new Registry();
        foreach (($case['params'] ?? []) as $key => $value) {
            $params->set($key, $value);
        }
        Factory::$app = new class ($params, $case['input'] ?? []) {
            public object $input;
            public string $redirected = '';

            /** @param Registry $params Menu settings. @param array $input Explicit request. */
            public function __construct(private Registry $params, array $input)
            {
                $this->input = new class ($input) extends Registry {
                    /** @param string $key Input. @param int $default Fallback. @return int */
                    public function getInt(string $key, int $default = 0): int
                    {
                        return (int) $this->get($key, $default);
                    }
                };
            }

            /** @return Registry Menu options. */
            public function getParams(): Registry
            {
                return $this->params;
            }

            /** @param string $url Target. @return void */
            public function redirect(string $url): void
            {
                $this->redirected = $url;
            }

            /** @return void No HTTP application to close. */
            public function close(): void
            {
            }
        };
        $row = ['resolved' => JemHelper::firstWeekDay($params), 'globalOnly' => JemHelper::firstWeekDay(),
            'pdf' => PdfProbe::getCalendarFirstWeekday($params), 'consumers' => []];
        foreach ($consumers as $key => $code) {
            $cal = new JemCalendar(2026, 11, 1);
            $data = new class ($params) {
                /** @param Registry $params Menu options supplied to a view. */
                public function __construct(public Registry $params)
                {
                }
            };
            $value = (function () use ($code, $params, $cal, $key) {
                eval($code);
                return str_starts_with($key, 'annual/') ? $firstWeekDay : ($cal->startOnSun ? 0 : 1);
            })->call($data);
            $row['consumers'][$key] = $value;
        }
        $cal = new JemCalendar(2026, 11, 1);
        $cal->setFirstWeekDay($row['consumers']['calendar']);
        $row['monthlyHtml'] = $cal->showMonth();
        $period = (new WeekProbe())->getCalendarPeriod();
        $row['period'] = ['year' => $period['year'], 'week' => $period['week'],
            'start' => $period['start']->format('Y-m-d'), 'end' => $period['end']->format('Y-m-d')];
        eval($moduleMatch[0]);
        $row['module'] = $first_day;
        $row['moduleHeaders'] = [];
        foreach (['default', 'darkblue', 'grid'] as $layout) {
            $template = file_get_contents(JEM_TEST_ROOT . '/modules/mod_jem_cal/tmpl/' . $layout . '.php');
            if (!preg_match('/if \(\$day_name_length\) \{.*?(?=# Today)/s', $template, $heading)) {
                throw new RuntimeException('Missing module weekday header: ' . $layout);
            }
            $calendar = '';
            $day_name_length = 4;
            $day_names_long = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            eval('use Joomla\\CMS\\Language\\Text;' . $heading[0]);
            $row['moduleHeaders'][$layout] = $calendar;
        }
        if (!empty($case['redirect'])) {
            Factory::$app->input = new Registry();
            JemCalendarNavigation::checkRequest(['start' => '2027-01-03', 'end' => '2027-01-31'],
                '2026-12-21', '2026-12-27', 'weekcal');
            parse_str(parse_url(Factory::$app->redirected, PHP_URL_QUERY), $row['redirect']);
        }
        $results[] = $row;
    }
    echo json_encode($results, JSON_THROW_ON_ERROR);
}
