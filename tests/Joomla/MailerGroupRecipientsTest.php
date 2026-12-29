<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\Mysqli\MysqliDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the Mailer recipient query without creating a message or opening a mail transport. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailerGroupRecipientsTest extends TestCase
{
    private MysqliDriver $db;
    private plgJemMailer $mailer;

    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1' || !is_file($root . '/configuration.php')) {
            self::markTestSkipped('Requires a local Joomla root and JEM_TEST_TEMP_TABLES=1.');
        }

        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once $root . '/configuration.php';
        $config = new JConfig();
        self::assertContains($config->host, ['localhost', '127.0.0.1']);
        $this->db = new MysqliDriver([
            'host' => $config->host, 'user' => $config->user, 'password' => $config->password,
            'database' => $config->db, 'prefix' => 'jem_mail_' . bin2hex(random_bytes(6)) . '_',
        ]);
        $container = new Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);

        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        require_once JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php';
        $this->mailer = (new ReflectionClass(plgJemMailer::class))->newInstanceWithoutConstructor();

        foreach ([
            'CREATE TEMPORARY TABLE #__users (id INT, email VARCHAR(100), block INT)',
            'CREATE TEMPORARY TABLE #__jem_groups (id INT, published INT)',
            'CREATE TEMPORARY TABLE #__jem_groupmembers (group_id INT, member INT)',
            'CREATE TEMPORARY TABLE #__jem_categories (id INT, groupid INT)',
            'CREATE TEMPORARY TABLE #__jem_cats_event_relations (itemid INT, catid INT)',
            'CREATE TEMPORARY TABLE #__jem_events (id INT, locid INT)',
            "INSERT INTO #__users VALUES (1,'member@example.invalid',0),(2,'blocked@example.invalid',1)",
            'INSERT INTO #__jem_groups VALUES (10,1),(11,1)',
            'INSERT INTO #__jem_groupmembers VALUES (10,1),(10,2),(11,1)',
            'INSERT INTO #__jem_categories VALUES (20,10),(21,11)',
            'INSERT INTO #__jem_cats_event_relations VALUES (30,20),(31,21)',
            'INSERT INTO #__jem_events VALUES (30,40),(31,41)',
        ] as $sql) {
            $this->db->setQuery($sql)->execute();
        }
    }

    /** Install a small Joomla group tree with direct, inherited and overlapping memberships. */
    private function categoryFixture(): void
    {
        foreach ([
            'CREATE TEMPORARY TABLE #__usergroups (id INT PRIMARY KEY, parent_id INT, lft INT, rgt INT)',
            'CREATE TEMPORARY TABLE #__user_usergroup_map (user_id INT, group_id INT)',
            'CREATE TEMPORARY TABLE #__viewlevels (id INT PRIMARY KEY, rules TEXT)',
            'ALTER TABLE #__jem_categories ADD access INT, ADD emailacljl INT DEFAULT 1, ADD published INT DEFAULT 1',
            'ALTER TABLE #__jem_events ADD access INT DEFAULT 1, ADD published INT DEFAULT 1,'
                . ' ADD publish_up DATETIME NULL, ADD publish_down DATETIME NULL',
            'INSERT INTO #__usergroups VALUES (1,0,1,12),(2,1,2,7),(3,2,3,6),(4,3,4,5),(8,1,8,9),(9,1,10,11)',
            "INSERT INTO #__viewlevels VALUES (1,'[1]'),(2,'[2]'),(3,'[8]'),(4,'[3]'),(5,'[2,8]')",
            "INSERT INTO #__users VALUES (3,'author@example.invalid',0),(4,'editor@example.invalid',0),"
                . "(5,'super@example.invalid',0),(6,'both@example.invalid',0),(7,'other@example.invalid',0)",
            'INSERT INTO #__user_usergroup_map VALUES (1,2),(2,3),(3,3),(4,4),(5,8),(6,2),(6,8),(7,9),(7,1)',
            'UPDATE #__jem_categories SET access = CASE id WHEN 20 THEN 3 ELSE 2 END',
            'INSERT INTO #__jem_cats_event_relations VALUES (30,21)',
        ] as $sql) {
            $this->db->setQuery($sql)->execute();
        }
    }

    /** Resolve recipient reasons without submitting mail. */
    private function categoryRecipients(array $options = ['category_acl' => true], array $skip = []): array
    {
        $method = new ReflectionMethod($this->mailer, '_getRecipients');
        $all = $method->invoke($this->mailer, $options, $skip, 30, 1, 0)['all'];
        ksort($all);
        return $all;
    }

    public function testCategoryMailIncludesAllMatchingGroupsOnce(): void
    {
        $this->categoryFixture();
        $expected = array_fill_keys([
            'author@example.invalid', 'both@example.invalid', 'editor@example.invalid',
            'member@example.invalid', 'super@example.invalid',
        ], ['category_acl']);
        self::assertSame($expected, $this->categoryRecipients());
        self::assertSame([], $this->categoryRecipients(['category_acl' => false]));
        self::assertSame([], $this->categoryRecipients(['category_acl' => true], ['category_acl']));

        $this->db->setQuery('UPDATE #__jem_categories SET emailacljl=0 WHERE id=20')->execute();
        unset($expected['super@example.invalid']);
        self::assertSame($expected, $this->categoryRecipients());
        $this->db->setQuery('UPDATE #__jem_categories SET published=0 WHERE id=21')->execute();
        self::assertSame([], $this->categoryRecipients());
    }

    public function testEventLevelAndCategoryLevelCanMatchThroughDifferentMemberships(): void
    {
        $this->categoryFixture();
        $this->db->setQuery('UPDATE #__jem_categories SET access=1 WHERE id=20')->execute();
        $this->db->setQuery('UPDATE #__jem_events SET access=3')->execute();
        self::assertSame(['both@example.invalid' => ['category_acl']], $this->categoryRecipients());

        $this->db->setQuery('UPDATE #__jem_events SET access=4')->execute();
        self::assertSame(['author@example.invalid', 'editor@example.invalid'], array_keys($this->categoryRecipients()));
        $this->db->setQuery("UPDATE #__viewlevels SET rules='[-1]' WHERE id=4")->execute();
        self::assertSame(['member@example.invalid' => ['category_acl']], $this->categoryRecipients());
        $this->db->setQuery("UPDATE #__viewlevels SET rules='invalid' WHERE id=4")->execute();
        self::assertSame([], $this->categoryRecipients());
    }

    public function testPublicCategoryDoesNotMailTheSiteOrSuppressIndependentRoles(): void
    {
        $this->categoryFixture();
        $this->db->setQuery('UPDATE #__jem_categories SET access=1')->execute();
        self::assertSame([], $this->categoryRecipients());
        self::assertSame(['member@example.invalid' => ['creator']], $this->categoryRecipients([
            'category_acl' => true, 'creator' => true,
        ]));
        $this->db->setQuery("UPDATE #__viewlevels SET rules='[1]' WHERE id=5")->execute();
        $this->db->setQuery('UPDATE #__jem_categories SET access=5')->execute();
        self::assertSame([], $this->categoryRecipients());
    }

    public function testCategoryNoticesRequireAPublishedEvent(): void
    {
        $this->categoryFixture();
        foreach (['published=0', 'published=-2', "published=1, publish_up='2099-01-01'",
            "publish_up=NULL, publish_down='2000-01-01'"] as $change) {
            $this->db->setQuery('UPDATE #__jem_events SET ' . $change)->execute();
            self::assertSame([], $this->categoryRecipients(), $change);
        }
    }

    public static function contexts(): iterable
    {
        yield 'event' => [30, 0];
        yield 'venue' => [0, 40];
    }

    #[DataProvider('contexts')]
    public function testOnlyPublishedGroupsContributeRecipients(int $event, int $venue): void
    {
        $method = new ReflectionMethod($this->mailer, '_getRecipients');
        $recipients = function (bool $group = true, bool $creator = false) use ($method, $event, $venue): array {
            $options = ['group' => $group, 'creator' => $creator];

            return $method->invoke($this->mailer, $options, [], $event, 1, 0, $venue)['all'];
        };
        $member = ['member@example.invalid' => ['group']];
        self::assertSame($member, $recipients());
        self::assertSame([], $recipients(false));

        foreach ([0, 2, -2] as $state) {
            $this->db->setQuery('UPDATE #__jem_groups SET published = ' . $state . ' WHERE id = 10')->execute();
            self::assertSame([], $recipients(), 'Group state ' . $state);
            self::assertSame(['member@example.invalid' => ['creator']], $recipients(true, true));
        }

        $this->db->setQuery('INSERT INTO #__jem_cats_event_relations VALUES (30,21)')->execute();
        self::assertSame($member, $recipients(), 'Another published group still applies.');
        $this->db->setQuery('UPDATE #__jem_groups SET published = 1 WHERE id = 10')->execute();
        self::assertSame($member, $recipients(), 'Two eligible groups produce one recipient.');
        $this->db->setQuery('DELETE FROM #__jem_groups')->execute();
        self::assertSame([], $recipients(), 'Missing groups do not qualify.');
    }
}
