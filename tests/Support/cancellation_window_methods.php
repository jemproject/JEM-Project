<?php
declare(strict_types=1);

/** Execute the production cancellation policy without booting unrelated installed components. */
$jemCancellationFixtureSource = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
require_once JEM_TEST_ROOT . '/site/classes/eventschedule.class.php';
$jemCancellationFixtureMethods = [];
foreach (['isEventUnregistrationOpen', 'getEventUnregistrationWindowState', 'getEventStartTimestamp', 'isValidDate', 'setEventUtcDates',
    'isEventPublishedNow', 'getUtcTimestamp', 'getEventTimeZoneName', 'isValidTimeZone', 'getJoomlaTimeZoneName'] as $jemCancellationFixtureName) {
    if (!preg_match('/    (?:static public|public static) function ' . $jemCancellationFixtureName . '\(.*?^    }/ms', $jemCancellationFixtureSource, $jemCancellationFixtureMatch)) {
        throw new RuntimeException('Missing production cancellation method: ' . $jemCancellationFixtureName);
    }
    $jemCancellationFixtureMethods[] = $jemCancellationFixtureMatch[0];
}
eval('use Joomla\\CMS\\Factory; trait JemCancellationWindowFixtureMethods {' . implode("\n", $jemCancellationFixtureMethods) . '}');
