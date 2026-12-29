<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SpecialDayPublicationJoomlaTest extends JoomlaTestCase
{
    private object $db;
    private object $controller;
    private array $options = [
        'mode' => 'standard', 'published' => 1, 'publish_up' => '', 'type_id' => 0,
        'locid' => 0, 'language' => '*', 'catid' => 1, 'category_label' => 'Tests',
        'type_label' => '', 'venue_label' => '', 'language_label' => 'All',
    ];

    protected function setUp(): void
    {
        if (defined('JPATH_SITE') && !defined('JPATH_ADMINISTRATOR')) {
            define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        }
        self::bootJoomlaSite();
        $app = Factory::getApplication();
        $app->setSession(Factory::getContainer()->get('session.cli'));
        $app->loadIdentity(new User(0));
        $app->getSession()->set('user', $app->getIdentity());
        $app->loadLanguage(new Language('en-GB'));
        Factory::$language = $app->getLanguage();
        $app->getLanguage()->load('com_jem', JEM_TEST_ROOT . '/admin');
        $app->input->set('option', 'com_jem');
        defined('JPATH_COMPONENT_ADMINISTRATOR') || define('JPATH_COMPONENT_ADMINISTRATOR', JEM_TEST_ROOT . '/admin');
        require_once JEM_TEST_ROOT . '/site/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/admin/controllers/import.php';
        require_once JEM_TEST_ROOT . '/admin/models/import.php';
        require_once JEM_TEST_ROOT . '/admin/models/event.php';
        JemHelper::globalattribs()->set('calendar_special_days_enabled', 1);
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        $this->db->transactionStart();
        foreach (['special_days', 'types', 'events', 'cats_event_relations'] as $table) {
            $definition = $this->db->setQuery("SHOW CREATE TABLE #__jem_$table")->loadRow()[1];
            $this->db->setQuery(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $definition))->execute();
        }
        $this->db->setQuery("INSERT INTO #__jem_types (id, name, entity, published, access, attribs)
            VALUES (101, 'Closed', 4, 1, 1, '{\"block_events\":1}')")->execute();
        $this->db->setQuery("INSERT INTO #__jem_special_days
            (id, title, day_type_id, day_type, published, access, start_date, end_date)
            VALUES (1, 'Maintenance', 101, 'Closed', 1, 1, '2027-03-17', '2027-03-17')")->execute();
        $this->controller = new class extends JemControllerImport {
            public function __construct()
            {
            }

            protected function addImportLogEntry($key, $message, $priority = Joomla\CMS\Log\Log::INFO, $normaliseHeader = true)
            {
            }

            protected function resolveExternalCategoryIds($value, $fallback, array &$notes, &$valid)
            {
                return (string) $fallback;
            }
        };
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
        }
    }

    private function preview(array $data): array
    {
        return (new ReflectionMethod($this->controller, 'normaliseExternalCsvRow'))
            ->invoke($this->controller, $data + ['title' => 'Concert', 'dates' => '2027-03-17'], $this->options, 3);
    }

    public function testPreviewRejectsOnlyPublishedRowsOverlappingAClosure(): void
    {
        self::assertTrue($this->preview(['dates' => '2027-03-18'])['valid']);
        self::assertTrue($this->preview(['published' => '0'])['valid']);
        $result = $this->preview([]);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('2027-03-17', implode(' ', $result['preview']['notes']));
        self::assertStringContainsString('Maintenance', implode(' ', $result['preview']['notes']));
        self::assertFalse($this->preview(['dates' => '2027-03-16', 'enddates' => '2027-03-18'])['valid']);
    }

    public function testIcsAndCsvAgree(): void
    {
        $event = [
            'DTSTART' => [['value' => '20270317T100000', 'raw' => '20270317T100000', 'params' => []]],
            'SUMMARY' => [['value' => 'Concert', 'raw' => 'Concert', 'params' => []]],
        ];
        $method = new ReflectionMethod($this->controller, 'normaliseExternalIcsEvent');
        self::assertFalse($method->invoke($this->controller, $event, $this->options, 2)['valid']);
        $this->options['published'] = 0;
        self::assertTrue($method->invoke($this->controller, $event, $this->options, 2)['valid']);
    }

    public function testPrivateClosuresDoNotRevealTheReason(): void
    {
        $this->db->setQuery('UPDATE #__jem_special_days SET access=99999')->execute();
        $model = (new ReflectionClass(JemModelEvent::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($model, 'validateSpecialDayEventDates');
        self::assertFalse($method->invoke($model, ['dates' => '2027-03-17', 'published' => 1]));
        self::assertStringContainsString('2027-03-17', $model->getError());
        self::assertStringNotContainsString('Maintenance', $model->getError());
        self::assertTrue($method->invoke($model, ['dates' => '2027-03-17', 'published' => 0]));
        self::assertSame([], JemHelper::calendarSpecialDays('2027-03-17', '2027-03-17'));
    }

    public function testInformationalAndInactiveDaysNeverBlock(): void
    {
        $this->db->setQuery("UPDATE #__jem_types SET attribs='{\"block_events\":0}'")->execute();
        self::assertTrue($this->preview([])['valid']);
        $this->db->setQuery("UPDATE #__jem_types SET attribs='{\"block_events\":1}'")->execute();
        $this->db->setQuery('UPDATE #__jem_special_days SET published=0')->execute();
        $policy = new JemSpecialDayPublication();
        self::assertSame('', $policy->blockedDate(['dates' => '2027-03-17']));
        $this->db->setQuery('UPDATE #__jem_special_days SET published=1')->execute();
        $this->db->setQuery('UPDATE #__jem_types SET published=0')->execute();
        self::assertSame('', (new JemSpecialDayPublication())->blockedDate(['dates' => '2027-03-17']));
    }

    public function testWeekdayMaskAndDisabledFeature(): void
    {
        $this->db->setQuery("UPDATE #__jem_special_days SET start_date='2027-03-01', end_date='2027-03-31', weekdays='0'")->execute();
        self::assertTrue($this->preview([])['valid']);
        self::assertFalse($this->preview(['dates' => '2027-03-20', 'enddates' => '2027-03-21'])['valid']);
        self::assertTrue($this->preview(['dates' => '2027-04-04'])['valid']);
        JemHelper::globalattribs()->set('calendar_special_days_enabled', 0);
        self::assertTrue($this->preview(['dates' => '2027-03-21'])['valid']);
    }

    public function testNewClosureBetweenPreviewAndStore(): void
    {
        self::assertTrue($this->preview(['dates' => '2027-03-18'])['valid']);
        $this->db->setQuery("UPDATE #__jem_special_days SET end_date='2027-03-18'")->execute();
        Table::addIncludePath(JEM_TEST_ROOT . '/admin/tables');
        $import = (new ReflectionClass(JemModelImport::class))->newInstanceWithoutConstructor();
        $import->setDatabase($this->db);
        $rows = [['Concert', '2027-03-18', '1']];
        ob_start();
        try {
            $result = $import->eventsimport(['title', 'dates', 'published'], $rows, false);
        } finally {
            ob_end_clean();
        }
        self::assertSame(1, $result['error']);
        self::assertStringContainsString('2027-03-18', (string) $import->getError());
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_events')->loadResult());
    }
}
