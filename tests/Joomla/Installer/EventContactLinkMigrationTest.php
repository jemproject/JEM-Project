<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseFactory;
use Joomla\DI\Container;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventContactLinkMigrationTest extends TestCase
{
    /** Run both installer paths on a temporary table and verify later Settings edits survive. */
    public function testContactLinkMigrationRunsOnce(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1' || !is_file($root . '/configuration.php')) {
            self::markTestSkipped('Requires a local Joomla test site and temporary tables.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once $root . '/configuration.php';
        $config = new JConfig();
        $db = (new DatabaseFactory())->getDriver('mysqli', [
            'host' => $config->host,
            'user' => $config->user,
            'password' => $config->password,
            'database' => $config->db,
            'prefix' => 'contact_' . bin2hex(random_bytes(5)) . '_',
        ]);
        $container = new Container();
        $container->share('DatabaseDriver', $db);
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        require_once JEM_TEST_ROOT . '/script.php';
        $installer = new com_jemInstallerScript();
        $migrate = new ReflectionMethod($installer, 'migrateEventContactLink');
        $db->setQuery('CREATE TEMPORARY TABLE #__jem_config (keyname VARCHAR(100) PRIMARY KEY, value TEXT) ENGINE=InnoDB')->execute();
        $read = "SELECT value FROM #__jem_config WHERE keyname='globalattribs'";
        foreach ([
            [true, '1', null, '1'],
            [false, '1', null, '0'],
            [false, '1', '0', '0'],
            [false, '0', '1', '1'],
            [false, '1', '1', '1'],
            [false, '0', '0', '0'],
        ] as [$install, $old, $legacy, $expected]) {
            $data = ['event_link_contact' => $old, 'contact_fields' => ['phone', 'country']];
            if ($legacy !== null) {
                $data['event_show_contact_link'] = $legacy;
            }
            $db->setQuery('DELETE FROM #__jem_config')->execute();
            $db->setQuery("INSERT INTO #__jem_config VALUES ('globalattribs', " . $db->quote(json_encode($data)) . ')')->execute();
            $migrate->invoke($installer, $install);
            $result = json_decode($db->setQuery($read)->loadResult(), true);
            self::assertSame($expected, $result['event_link_contact']);
            self::assertArrayNotHasKey('event_show_contact_link', $result);
            self::assertSame($data['contact_fields'], $result['contact_fields']);

            $result['event_link_contact'] = $expected === '1' ? '0' : '1';
            $db->setQuery('UPDATE #__jem_config SET value=' . $db->quote(json_encode($result))
                . " WHERE keyname='globalattribs'")->execute();
            $migrate->invoke($installer, false);
            self::assertSame($result, json_decode($db->setQuery($read)->loadResult(), true));
        }
    }
}
