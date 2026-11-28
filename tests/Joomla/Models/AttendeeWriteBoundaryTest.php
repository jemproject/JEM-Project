<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Table;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Hostile backend form submissions against the real model, table and SQL writer. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AttendeeWriteBoundaryTest extends TestCase
{
    private object $db;
    private JemModelAttendee $model;

    /** @return void Create connection-local tables; installed site data and mail are never used. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/configuration.php') || getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires Joomla libraries and permission to create temporary SQL tables.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once $root . '/configuration.php';
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ROOT', $root);
        define('JPATH_ADMINISTRATOR', $root . '/administrator');
        define('JPATH_BASE', $root);
        define('JPATH_CACHE', sys_get_temp_dir());
        require_once JEM_TEST_ROOT . '/site/classes/registrationservice.class.php';
        require_once JEM_TEST_ROOT . '/site/classes/registrationrelocation.class.php';
        require_once JEM_TEST_ROOT . '/admin/models/attendee.php';
        $config = new JConfig();
        self::assertContains($config->host, ['localhost', '127.0.0.1'], 'Local SQL server required.');
        $this->db = new Joomla\Database\Mysqli\MysqliDriver([
            'host' => $config->host, 'user' => $config->user, 'password' => $config->password,
            'database' => $config->db, 'prefix' => 'qbound_' . bin2hex(random_bytes(4)) . '_',
        ]);
        $schema = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        foreach (['events', 'register', 'config', 'register_history', 'register_capacity_allocations',
            'ticket_operations', 'register_items', 'event_prices', 'capacity_pools', 'tax_rates'] as $name) {
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_' . $name . '`\s*\(.*?\)\s*ENGINE=[^;]+;/s', $schema, $matches));
            $this->db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $matches[0]))->execute();
        }
        $this->db->setQuery('CREATE TEMPORARY TABLE #__users (id INT PRIMARY KEY, block TINYINT, activation VARCHAR(100))')->execute();
        $this->db->setQuery("INSERT INTO #__users VALUES (42,0,'')")->execute();
        $this->db->setQuery("INSERT INTO #__jem_config(keyname,value) VALUES ('registration_schema_ready','1'),('operating_profile','ticketing')")->execute();
        $event = (object) ['id' => 7, 'title' => 'Boundary test', 'dates' => '2099-12-01', 'maxplaces' => 20,
            'unregistra' => 1, 'minbookeduser' => 1, 'maxbookeduser' => 5, 'published' => 1, 'registra' => 1,
            'introtext' => '', 'fulltext' => '', 'created_by_alias' => '', 'metadata' => '{}'];
        $this->db->insertObject('#__jem_events', $event);
        $row = (object) ['id' => 41, 'event' => 7, 'uid' => 42, 'places' => 2, 'status' => 1, 'waiting' => 0,
            'comment' => '', 'reference' => JemRegistrationIdentity::generateRegistrationReference(),
            'uregdate' => '2026-11-01 10:00:00', 'uip' => '127.0.0.1', 'revision' => 1];
        $this->db->insertObject('#__jem_register', $row);
        $container = new Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        $container->alias(Joomla\Database\DatabaseInterface::class, 'DatabaseDriver');
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        Factory::$config = new Joomla\Registry\Registry(['offset' => 'UTC']);
        Factory::$language = new Joomla\CMS\Language\Language('en-GB');
        Factory::$application = new class {
            public array $messages = [];
            /** @return Joomla\Registry\Registry Application timezone used by cancellation checks. */
            public function getConfig(): Joomla\Registry\Registry { return Factory::$config; }
            /** @return mixed Application option, without loading system plugins. */
            public function get($key, $default = null) { return $default; }
            /** @return object Actor may manage attendees but cannot record payments. */
            public function getIdentity(): object { return new class {
                public int $id = 99;
                public function authorise($action, $asset): bool { return $action === 'jem.attendees.manage'; }
            }; }
            /** @return object Native language service. */
            public function getLanguage(): object { return Factory::$language; }
            /** @return object Empty dispatcher; no notifications are delivered. */
            public function getDispatcher(): object { return new Joomla\Event\Dispatcher(); }
            /** @param string $message Message. @param string $type Severity. @return void */
            public function enqueueMessage($message, $type = 'message'): void { $this->messages[] = $message; }
        };
        Table::addIncludePath(JEM_TEST_ROOT . '/admin/tables');
        // Bypass only UI discovery; execute the actual model, Joomla table binding and writer.
        $this->model = (new ReflectionClass(JemModelAttendee::class))->newInstanceWithoutConstructor();
        $this->model->setDatabase($this->db);
    }

    /** @return array Forged values that ordinary attendee forms must never persist. */
    private function attack(): array
    {
        return ['id' => 41, 'event' => 7, 'uid' => 42, 'places' => 2, 'status' => 1,
            'comment' => 'Legitimate note', 'pricing_mode' => 'classic', 'currency' => 'USD',
            'subtotal_net' => '0.01', 'discount_total' => '500.00', 'tax_total' => '0.00',
            'management_fee_net' => '0.01', 'management_fee_tax' => '0.01', 'management_fee_gross' => '0.02',
            'grand_total' => '0.01', 'payment_state' => 'paid', 'external_payment_reference' => 'FORGED',
            'price_locked_at' => '1970-01-01 00:00:00', 'uregdate' => '1970-01-01 00:00:00',
            'uip' => 'forged', 'revision' => 999, 'reference' => str_repeat('a', 32),
            'invitation_key' => str_repeat('b', 32), 'invitation_free' => 1];
    }

    /** @return array Stored row, never values returned by the submitted form. */
    private function row(): array
    {
        return $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=41')->loadAssoc();
    }

    /** @return void Forging financial or audit fields cannot alter a legitimate existing booking. */
    public function testExistingClassicBookingIgnoresHiddenFinancialFields(): void
    {
        $before = $this->row();
        self::assertNotFalse($this->model->store($this->attack()), implode(';', Factory::$application->messages));
        $after = $this->row();
        foreach (array_diff(array_keys($this->attack()), ['id', 'event', 'uid', 'places', 'status', 'comment', 'revision']) as $field) {
            self::assertSame($before[$field], $after[$field], $field);
        }
        self::assertSame('Legitimate note', $after['comment']);
        self::assertSame(2, (int) $after['revision']);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_operations')->loadResult());
    }

    /** @return void A new free booking cannot acquire fabricated payment or identity metadata. */
    public function testNewClassicBookingIgnoresHiddenFinancialFields(): void
    {
        $this->db->setQuery('DELETE FROM #__jem_register')->execute();
        $input = $this->attack();
        $input['id'] = 0;
        $saved = $this->model->store($input);
        self::assertNotFalse($saved, implode(';', Factory::$application->messages));
        self::assertNotSame('paid', $saved->payment_state ?? null);
        self::assertEmpty($saved->grand_total ?? null);
        self::assertEmpty($saved->external_payment_reference ?? null);
        self::assertNotSame($input['uregdate'], $saved->uregdate);
        self::assertNotSame($input['reference'], $saved->reference);
    }

    /** @return void Cancelling an unpaid order cannot downgrade it to free or overwrite its financial history. */
    public function testPricedCancellationKeepsAuthoritativeFinancialFields(): void
    {
        $this->db->setQuery("UPDATE #__jem_events SET pricing_mode='multiple' WHERE id=7")->execute();
        $this->db->setQuery("UPDATE #__jem_register SET pricing_mode='multiple',currency='EUR',subtotal_net='20.00',grand_total='20.00' WHERE id=41")->execute();
        $line = (object) ['register_id' => 41, 'registration_revision' => 1, 'line_number' => 1,
            'line_kind' => 'admission', 'event_price_id' => 1, 'capacity_pool_id' => 1, 'item_code' => 'adult',
            'item_name' => 'Adult', 'quantity' => 2, 'currency' => 'EUR', 'unit_net' => '10.00',
            'unit_gross' => '10.00', 'line_net' => '20.00', 'line_gross' => '20.00', 'tax_type' => 'exempt'];
        $this->db->insertObject('#__jem_register_items', $line);
        $before = $this->row();
        $input = $this->attack();
        $input['status'] = -1;
        self::assertNotFalse($this->model->store($input), implode(';', Factory::$application->messages));
        $after = $this->row();
        foreach (['pricing_mode', 'currency', 'grand_total', 'subtotal_net', 'payment_state', 'external_payment_reference'] as $field) {
            self::assertSame($before[$field], $after[$field], $field);
        }
        self::assertSame(-1, (int) $after['status']);
        self::assertSame('20.00', $this->db->setQuery('SELECT line_gross FROM #__jem_register_items WHERE registration_revision=1')->loadResult());
    }
}
