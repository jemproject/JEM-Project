<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseFactory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the production series selector with isolated Joomla SQL tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SeriesBookingPreviewTest extends TestCase
{
    public function testPreviewFiltersSiblingsAndKeepsTheSeriesWhenTheRootIsHidden(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1' || !is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Requires local Joomla and temporary tables.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        require_once $root . '/configuration.php';
        require_once JEM_TEST_ROOT . '/tests/Support/cancellation_lookup_environment.php';
        $config = new JConfig();
        self::assertContains($config->host, ['localhost', '127.0.0.1']);
        $db = (new DatabaseFactory())->getDriver('mysqli', [
            'host' => $config->host, 'user' => $config->user, 'password' => $config->password,
            'database' => $config->db, 'prefix' => 'q2660_' . bin2hex(random_bytes(5)) . '_',
        ]);
        Factory::$database = $db;
        Factory::$application = new CancellationApplication(new CancellationValues());
        JemFactory::$user = new CancellationValues(['id' => 42, 'guest' => 0]);
        $schema = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        $tables = ['events', 'venues', 'categories', 'cats_event_relations', 'types', 'register'];
        if (is_file(JEM_TEST_ROOT . '/site/classes/ageaccess.class.php')) {
            $tables[] = 'age_levels';
            (new ReflectionProperty(JemAgeAccess::class, 'birthDates'))->setValue(null, [42 => '1990-01-01']);
        }
        foreach ($tables as $name) {
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS \x60#__jem_' . $name . '\x60.*?;/s', $schema, $ddl));
            $db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $ddl[0]))->execute();
        }
        $db->setQuery('CREATE TEMPORARY TABLE #__users (id INT PRIMARY KEY)')->execute();
        $db->setQuery('INSERT INTO #__jem_categories (id, title, catname, published, access) VALUES (1,"Open","Open",1,1),(2,"Private","Private",1,9)')->execute();
        foreach (range(10, 14) as $id) {
            $row = (object) [
                'id' => $id, 'title' => 'Session', 'recurrence_first_id' => $id === 10 ? 0 : 10,
                'dates' => '2099-04-' . $id, 'times' => '16:00:00', 'registra' => 1,
                'published' => $id === 12 ? 0 : 1, 'access' => 1, 'created_by_alias' => '',
                'introtext' => '', 'fulltext' => '', 'metadata' => '{}', 'attribs' => '{}',
            ];
            $db->insertObject('#__jem_events', $row);
            $db->setQuery('INSERT INTO #__jem_cats_event_relations (itemid, catid) VALUES (' . $id . ',1)')->execute();
        }
        $row->params = new CancellationValues(['access-view' => true]);
        $model = new CancellationEventModel();
        $model->realSeriesLoader = true;
        $preview = $model->getSeriesBookingPreview($row, []);
        self::assertSame(['2099-04-10 16:00', '2099-04-11 16:00', '2099-04-13 16:00', '2099-04-14 16:00'], $preview['dates']);

        $db->setQuery('UPDATE #__jem_events SET series_id=55, published=1, access=IF(id=10,9,1)')->execute();
        $db->setQuery('UPDATE #__jem_cats_event_relations SET catid=2 WHERE itemid=11')->execute();
        $db->setQuery('INSERT INTO #__jem_cats_event_relations (itemid, catid) VALUES (12,2)')->execute();
        $owned = [(object) ['id' => 13, 'status' => 1, 'waiting' => 1]];
        self::assertSame(['2099-04-12 16:00', '2099-04-14 16:00'], $model->getSeriesBookingPreview($row, $owned)['dates']);
    }
}
