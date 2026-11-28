<?php

declare(strict_types=1);

namespace JemProject\Tests\Support;

// Execute the production policy in isolated calendar fixtures without booting Joomla.
$source = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
if (!preg_match('/    public static function firstWeekDay\(.*?^    }/ms', $source, $match)) {
    throw new \RuntimeException('Missing calendar first-weekday policy.');
}
eval('namespace ' . __NAMESPACE__ . '; trait CalendarWeekdayFixture {' . $match[0] . '
    /** @return object Installation defaults for fixtures without their own configuration. */
    public static function config(): object
    {
        return (object) ["weekdaystart" => 1];
    }
}');
