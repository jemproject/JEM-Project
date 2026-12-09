<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise installer cleanup with real Joomla filesystem operations in a disposable directory. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ObsoleteFileCleanupTest extends TestCase
{
    /** @return void Removed package resources disappear; current files, translations and overrides survive. */
    public function testUpgradeRemovesOnlyKnownLegacyResources(): void
    {
        $joomla = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($joomla . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Requires Joomla filesystem library.');
        }
        require_once $joomla . '/libraries/vendor/autoload.php';
        $directory = sys_get_temp_dir() . '/jem-legacy-cleanup-' . bin2hex(random_bytes(8));
        mkdir($directory);
        define('JPATH_ROOT', $directory);
        require_once JEM_TEST_ROOT . '/script.php';
        $removed = [
            'media/com_jem/js/admin-table-columns.js',
            'administrator/components/com_jem/models/fields/customcolor.php',
            'administrator/components/com_jem/sql/updates/mysql/4.0b2.sql',
            'administrator/components/com_jem/sql/updates/mysql/4.0b4.sql',
            'components/com_jem/helpers/buttons.php',
            'components/com_jem/views/eventsmap/tmpl/eventsmap.css',
            'media/com_jem/images/download_16.webp',
            'media/com_jem/images/icon-16-info.webp',
            'media/com_jem/images/icon-16-warning.webp',
            'media/com_jem/images/user.webp',
            'media/com_jem/images/users.webp',
            'components/com_jem/classes/iCalcreator.class.php',
            'media/com_jem/css/backend-responsive.css', 'media/com_jem/css/colorpicker-responsive.css',
            'media/com_jem/css/colorpicker.css', 'media/com_jem/images/clear.webp',
            'media/com_jem/images/defaultcolor.webp', 'media/com_jem/js/colorpicker.js',
            'media/com_jem/js/osmreload.js', 'media/com_jem/js/settings.js',
        ];
        foreach (['jem', 'jem_banner', 'jem_cal', 'jem_jubilee', 'jem_map', 'jem_teaser', 'jem_wide'] as $module) {
            $removed[] = 'modules/mod_' . $module . '/language/index.html';
        }
        $kept = [
            'administrator/components/com_jem/sql/updates/mysql/5.0.2.sql',
            'components/com_jem/classes/icalcreator/autoload.php',
            'media/com_jem/css/custom.css', 'media/com_jem/images/events/my-event.webp',
            'modules/mod_jem/language/es-ES/mod_jem.ini',
            'media/com_jem/images/emailButton.webp',
            'media/com_jem/images/icon-48-editusers.svg',
            'media/com_jem/images/icon-48-typesedit.svg',
            'modules/mod_jem_map/tmpl/default.css',
            'templates/cassiopeia/html/com_jem/eventsmap/eventsmap.css',
            'templates/cassiopeia/html/mod_jem/default.php',
        ];
        try {
            foreach (array_merge($removed, $kept) as $relative) {
                if (!is_dir(dirname($directory . '/' . $relative))) {
                    mkdir(dirname($directory . '/' . $relative), 0777, true);
                }
                file_put_contents($directory . '/' . $relative, $relative);
            }
            $method = new ReflectionMethod(com_jemInstallerScript::class, 'deleteObsoleteFiles');
            $installer = new com_jemInstallerScript();
            foreach ([1, 2] as $pass) {
                $method->invoke($installer);
                foreach ($removed as $relative) {
                    self::assertFileDoesNotExist($directory . '/' . $relative);
                }
                foreach ($kept as $relative) {
                    self::assertSame($relative, file_get_contents($directory . '/' . $relative));
                }
            }
        } finally {
            self::assertStringStartsWith(sys_get_temp_dir() . '/jem-legacy-cleanup-', $directory);
            Joomla\Filesystem\Folder::delete($directory);
        }
    }
}
