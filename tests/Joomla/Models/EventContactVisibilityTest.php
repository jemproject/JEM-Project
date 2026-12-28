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
final class EventContactVisibilityTest extends TestCase
{
    public function testEventContactsRespectBothPublicationAndViewingLevels(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!$root || getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires a Joomla test site and connection-local temporary tables.');
        }

        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        define('JPATH_SITE', $root);
        require_once $root . '/configuration.php';
        $config = new JConfig();
        $db = (new DatabaseFactory())->getDriver('mysqli', [
            'host' => $config->host,
            'user' => $config->user,
            'password' => $config->password,
            'database' => $config->db,
            'prefix' => 'jem_contacts_' . bin2hex(random_bytes(5)) . '_',
        ]);

        $container = new Container();
        $container->share('DatabaseDriver', $db);
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        class_alias(EventContactFixture::class, 'JemFactory');
        class_alias(EventContactFixture::class, 'JemHelper');
        require_once JEM_TEST_ROOT . '/site/models/event.php';

        $db->setQuery("CREATE TEMPORARY TABLE #__jem_events AS SELECT 1 AS id, '1,2,3,4,5,6,7,8' AS contactid")->execute();
        $db->setQuery("CREATE TEMPORARY TABLE #__categories AS
            SELECT 1 AS id, 'Contacts' AS title, 1 AS asset_id, 1 AS lft, 'com_contact' AS extension, 1 AS published, 1 AS access
            UNION ALL SELECT 2, 'Hidden', 2, 2, 'com_contact', 0, 1
            UNION ALL SELECT 3, 'Members', 3, 3, 'com_contact', 1, 7
            UNION ALL SELECT 4, 'Removed', 4, 4, 'com_contact', -2, 1")->execute();
        $db->setQuery("CREATE TEMPORARY TABLE #__contact_details AS
            SELECT c.*, CONCAT('Person ', c.id) AS name, '' AS con_position, '' AS telephone,
                '' AS mobile, '' AS email_to, '' AS address, '' AS suburb, '' AS state,
                '' AS country, '' AS webpage, '' AS misc
            FROM (
                SELECT 1 AS id, 1 AS catid, 1 AS published, 1 AS access
                UNION ALL SELECT 2, 1, 0, 1
                UNION ALL SELECT 3, 1, -2, 1
                UNION ALL SELECT 4, 1, 1, 7
                UNION ALL SELECT 5, 2, 1, 1
                UNION ALL SELECT 6, 3, 1, 1
                UNION ALL SELECT 7, 4, 1, 1
                UNION ALL SELECT 8, 3, 1, 9
            ) c")->execute();

        $model = (new ReflectionClass(JemModelEvent::class))->newInstanceWithoutConstructor();
        foreach ([
            [[1], [1]],
            [[1, 7], [1, 4, 6]],
            [[1, 9], [1]],
            [[1, 7, 9], [1, 4, 6, 8]],
            [[], []],
        ] as [$levels, $expected]) {
            EventContactFixture::$levels = $levels;
            self::assertSame($expected, array_map('intval', array_column($model->getContacts(1), 'conid')));
        }

        EventContactFixture::$enabled = false;
        self::assertSame([], $model->getContacts(1));
    }
}

final class EventContactFixture
{
    public static array $levels = [];
    public static bool $enabled = true;

    public static function isContactComponentEnabled(): bool
    {
        return self::$enabled;
    }

    public static function getUser(): self
    {
        return new self();
    }

    public function getAuthorisedViewLevels(): array
    {
        return self::$levels;
    }
}
