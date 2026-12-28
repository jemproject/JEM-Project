<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\Sqlite\SqliteDriver;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise JEM membership grants independently of Joomla ACL on disposable data. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupPublicationTest extends TestCase
{
    /** @return void Only active memberships may contribute permissions. */
    public function testMembershipFollowsGroupPublication(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires Joomla libraries and pdo_sqlite.');
        }

        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once JEM_TEST_ROOT . '/site/classes/user.class.php';
        $db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends SqliteDriver {
            public static function isSupported()
            {
                return extension_loaded('pdo_sqlite');
            }
        };
        $container = new Joomla\DI\Container();
        $container->set('DatabaseDriver', $db);
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        foreach ([
            'CREATE TABLE t_jem_groups (id INTEGER PRIMARY KEY, published INTEGER, addevent INTEGER, editevent INTEGER, addvenue INTEGER)',
            'CREATE TABLE t_jem_groupmembers (group_id INTEGER, member INTEGER)',
            'CREATE TABLE t_jem_categories (id INTEGER PRIMARY KEY, groupid INTEGER, published INTEGER)',
            'CREATE TABLE t_jem_cats_event_relations (catid INTEGER, itemid INTEGER)',
            'INSERT INTO t_jem_groups VALUES (1,1,1,1,1),(2,1,0,0,0),(3,1,1,1,1)',
            'INSERT INTO t_jem_groupmembers VALUES (1,17),(2,17),(3,18)',
            'INSERT INTO t_jem_categories VALUES (4,1,1),(5,3,1)',
            'INSERT INTO t_jem_cats_event_relations VALUES (4,12),(5,13)',
        ] as $sql) {
            $db->setQuery($sql)->execute();
        }

        $actor = (new ReflectionClass(JemUser::class))->newInstanceWithoutConstructor();
        $actor->id = 17;
        foreach ([1, 0, 2, -2, 1] as $state) {
            $db->setQuery('UPDATE t_jem_groups SET published = ' . $state . ' WHERE id = 1')->execute();
            $active = $state === 1;
            self::assertSame($active, $actor->ismaintainer('add'));
            self::assertSame($active, $actor->ismaintainer('edit', 12));
            self::assertFalse($actor->ismaintainer('edit', 13));
            self::assertSame($active, $actor->venuegroups('add'));
            self::assertSame($active ? [1] : [], array_keys($actor->getJemGroups('editevent')));
            self::assertSame($active ? [1] : [], array_keys($actor->getJemGroups(['addevent', 'editevent'])));
            self::assertEqualsCanonicalizing($active ? [1, 2] : [2], array_keys($actor->getJemGroups()));
        }
    }
}
