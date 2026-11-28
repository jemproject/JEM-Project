<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Access\Access;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Native Joomla ACL with an isolated SQLite fixture; never reads the site's database. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LegacyGroupVenueUseTest extends TestCase
{
    private object $db;

    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires Joomla libraries and pdo_sqlite. No installed site is changed.');
        }
        defined('JDEBUG') || define('JDEBUG', false);
        require_once $root . '/libraries/vendor/autoload.php';
        spl_autoload_register(static function ($class) use ($root): void {
            if (str_starts_with($class, 'Joomla\\CMS\\')) {
                $file = $root . '/libraries/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
                if (is_file($file)) { require_once $file; }
            }
        });
        $this->db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends Joomla\Database\Sqlite\SqliteDriver {
            public static function isSupported() { return extension_loaded('pdo_sqlite'); }
            public function escape($text, $extra = false)
            {
                $this->connect();
                return substr($this->connection->quote((string) $text), 1, -1);
            }
        };
        $container = new Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db);
        $container->alias(Joomla\Database\DatabaseInterface::class, 'DatabaseDriver');
        Factory::$container = $container;
        (new ReflectionProperty(Joomla\CMS\Component\ComponentHelper::class, 'components'))
            ->setValue(null, ['com_jem' => (object) ['option' => 'com_jem', 'enabled' => 1]]);
        foreach ([
            'CREATE TABLE t_assets (id INTEGER PRIMARY KEY,parent_id INTEGER,lft INTEGER,rgt INTEGER,level INTEGER,name TEXT,title TEXT,rules TEXT)',
            'CREATE TABLE t_jem_venues (id INTEGER PRIMARY KEY,published INTEGER,access INTEGER)',
            'CREATE TABLE t_jem_groups (id INTEGER PRIMARY KEY,published INTEGER,addevent INTEGER,editevent INTEGER)',
            'CREATE TABLE t_jem_groupmembers (group_id INTEGER,member INTEGER)',
            'CREATE TABLE t_jem_categories (id INTEGER PRIMARY KEY,groupid INTEGER,published INTEGER)',
            "INSERT INTO t_assets VALUES(1,0,0,7,0,'root.1','Root','{}'),(2,1,1,6,1,'com_jem','JEM','{}'),(3,2,2,3,2,'com_jem.venue.10','A','{}'),(4,2,4,5,2,'com_jem.venue.20','B','{}')",
            'INSERT INTO t_jem_venues VALUES(10,1,1),(20,1,1)',
            'INSERT INTO t_jem_groups VALUES(1,1,1,0)',
            'INSERT INTO t_jem_groupmembers VALUES(1,100)',
            'INSERT INTO t_jem_categories VALUES(1,1,1)',
        ] as $sql) { $this->db->setQuery($sql)->execute(); }
        require_once JEM_TEST_ROOT . '/site/classes/venueaccess.class.php';
    }

    /** @return iterable Native permissions, memberships and venue visibility boundaries. */
    public static function cases(): iterable
    {
        yield 'legacy create' => ['', true];
        yield 'legacy edit' => ['UPDATE t_jem_groups SET addevent=0,editevent=1', true];
        yield 'group unpublished' => ['UPDATE t_jem_groups SET published=0', false];
        yield 'group archived' => ['UPDATE t_jem_groups SET published=2', false];
        yield 'group trashed' => ['UPDATE t_jem_groups SET published=-2', false];
        yield 'group has no delegation' => ['UPDATE t_jem_groups SET addevent=0', false];
        yield 'no matching category' => ['UPDATE t_jem_categories SET groupid=9', false];
        yield 'unpublished category' => ['UPDATE t_jem_categories SET published=0', false];
        yield 'membership revoked' => ['DELETE FROM t_jem_groupmembers', false];
        yield 'hidden venue' => ['UPDATE t_jem_venues SET access=3 WHERE id=10', false];
        yield 'unpublished venue' => ['UPDATE t_jem_venues SET published=0 WHERE id=10', false];
        yield 'trashed venue' => ['UPDATE t_jem_venues SET published=-2 WHERE id=10', false];
        yield 'venue deny' => ["UPDATE t_assets SET rules='{" . '"jem.venues.use":{"2":false}' . "}' WHERE id=3", false];
        yield 'component deny' => ["UPDATE t_assets SET rules='{" . '"jem.venues.use":{"2":false}' . "}' WHERE id=2", false];
        yield 'inherited root deny' => ["UPDATE t_assets SET rules='{" . '"jem.venues.use":{"2":false}' . "}' WHERE id=1", false];
        yield 'native allow-list' => ["UPDATE t_assets SET rules='{" . '"jem.venues.use":{"2":true}' . "}' WHERE id=4", false];
        yield 'native grant' => ["UPDATE t_assets SET rules='{" . '"jem.venues.use":{"2":true}' . "}' WHERE id=3", true];
    }

    /** @return void The chooser and assignment enforce the same native ACL boundary. */
    #[DataProvider('cases')]
    public function testChooserAndNewAssignment(string $sql, bool $expected): void
    {
        if ($sql !== '') { $this->db->setQuery($sql)->execute(); }
        Access::clearStatics();
        $actor = $this->actor();
        self::assertSame($expected, JemVenueAccess::canUse($actor, 10));
        self::assertSame($expected, in_array(10, JemVenueAccess::getAuthorisedIds($actor), true));
        self::assertSame($expected, JemVenueAccess::canAssignToEvent($actor, 10, null, true));
        self::assertFalse(JemVenueAccess::canUse($actor, 999));
    }

    /** @return void Group revocation is checked again before a submitted form is saved. */
    public function testRevocationAndExistingAssociation(): void
    {
        $actor = $this->actor();
        self::assertTrue(JemVenueAccess::canUse($actor, 10));
        $this->db->setQuery('DELETE FROM t_jem_groupmembers')->execute();
        self::assertFalse(JemVenueAccess::canAssignToEvent($actor, 10, null, true));
        $event = (object) ['id' => 8, 'locid' => 10];
        self::assertTrue(JemVenueAccess::canAssignToEvent($actor, 10, $event, false));
        self::assertFalse(JemVenueAccess::canAssignToEvent($actor, 10, $event, true));
    }

    /** @return object Isolated JEM identity: native ACL is real; group/category reads use the fixture. */
    private function actor(): object
    {
        return new class ($this->db) {
            public int $id = 100;
            public function __construct(private object $db) {}
            public function get($key, $default = null) { return $key === 'guest' ? false : $default; }
            public function getAuthorisedGroups(): array { return [2]; }
            public function getAuthorisedViewLevels(): array { return [1]; }
            public function authorise($action, $asset): bool { return Access::getAssetRules($asset, true, true)->allow($action, [2]) === true; }
            public function getJemGroups(): array
            {
                return $this->db->setQuery('SELECT g.* FROM t_jem_groups g JOIN t_jem_groupmembers m ON m.group_id=g.id WHERE m.member=100')->loadAssocList('id');
            }
            public function getJemCategories($action, $type): array
            {
                return $this->db->setQuery('SELECT * FROM t_jem_categories WHERE published=1')->loadObjectList('id');
            }
        };
    }
}
