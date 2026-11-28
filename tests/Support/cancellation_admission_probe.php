<?php
/** Cancellation/admission race regression: real services, disposable local SQL, no site-data writes. */
declare(strict_types=1);
if (getenv('JEM_TEST_PRICED_CANCELLATION') !== '1') { throw new RuntimeException('Disposable database opt-in required.'); }
define('_JEXEC', 1);
[$script, $joomla, $source] = $argv;
define('JEM_TEST_ROOT', $source);
require $source . '/tests/Support/recurrence_source_stream.php';
stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
define('JPATH_SITE', 'jemrecurrence://site');
define('JPATH_BASE', $joomla);
define('JPATH_ROOT', $joomla);
define('JPATH_ADMINISTRATOR', $joomla . '/administrator');
define('JPATH_CACHE', sys_get_temp_dir());
define('JPATH_LANGUAGES', $joomla . '/language');
require $joomla . '/libraries/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($joomla): void {
    if (str_starts_with($class, 'Joomla\\CMS\\')) {
        $file = $joomla . '/libraries/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
        if (is_file($file)) { require_once $file; }
    }
});
require $joomla . '/configuration.php';
$config = new JConfig();
if (!in_array($config->host, ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Local SQL server required.');
}
$server = new mysqli($config->host, $config->user, $config->password);
$database = 'jem_2489_' . bin2hex(random_bytes(7));
$server->query('CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4');
$db = null;
$results = [];
$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) { throw new RuntimeException($message); }
};
class JemFactory {
    public static function getUser(): object { return new Joomla\Registry\Registry(['id' => 42]); }
}
try {
    $db = new Joomla\Database\Mysqli\MysqliDriver([
        'host' => $config->host, 'user' => $config->user, 'password' => $config->password,
        'database' => $database, 'prefix' => 't_',
    ]);
    $container = new Joomla\DI\Container();
    $container->set('DatabaseDriver', $db, true);
    $container->alias(Joomla\Database\DatabaseInterface::class, 'DatabaseDriver');
    $container->alias(Joomla\Database\DatabaseDriver::class, 'DatabaseDriver');
    (new ReflectionProperty(Joomla\CMS\Factory::class, 'container'))->setValue(null, $container);
    Joomla\CMS\Factory::$language = new Joomla\CMS\Language\Language('en-GB');
    $strings = parse_ini_file($source . '/site/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW);
    (new ReflectionProperty(Joomla\CMS\Factory::$language, 'strings'))->setValue(Joomla\CMS\Factory::$language, $strings);
    Joomla\CMS\Factory::$application = new class {
        public $input;
        public function bootComponent($option): object { return new stdClass(); }
        public function getInput(): object { return $this->input ??= new Joomla\Input\Input(); }
        public function get($key, $default = null): mixed { return $key === 'secret' ? 'analysis-only-2489' : $default; }
        public function getLanguage(): object { return Joomla\CMS\Factory::$language; }
    };
    $app = Joomla\CMS\Factory::$application;
    $install = file_get_contents($source . '/admin/sql/install.mysql.utf8.sql');
    foreach (['events', 'register', 'register_items', 'register_capacity_allocations', 'register_history', 'config', 'ticket_operations', 'capacity_pools', 'event_prices', 'tax_rates'] as $table) {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_' . $table . '`.*?ENGINE=InnoDB;/s', $install, $match)) {
            throw new RuntimeException('Missing fixture schema');
        }
        $db->setQuery($match[0])->execute();
    }
    $db->setQuery("INSERT INTO #__jem_config (keyname, value) VALUES ('registration_schema_ready', '1')")->execute();
    require $source . '/site/classes/registrationidentity.class.php';
    require $source . '/site/classes/registrationtransition.class.php';
    require $source . '/site/classes/registrationservice.class.php';
    require $source . '/site/models/event.php';
    $method = new ReflectionMethod(JemModelEvent::class, 'cancelRegistrationResponse');
    $snapshot = static function () use ($db): string {
        $data = [];
        foreach (['register', 'register_items', 'register_capacity_allocations', 'register_history'] as $table) {
            $data[$table] = $db->setQuery('SELECT * FROM #__jem_' . $table . ' ORDER BY id')->loadAssocList();
        }
        return hash('sha256', json_encode($data));
    };

    foreach (['classic_full', 'classic_partial', 'priced_full', 'priced_partial', 'area_full', 'area_partial'] as $case) {
        foreach (['events', 'register', 'register_items', 'register_capacity_allocations', 'register_history', 'ticket_operations'] as $table) {
            $db->setQuery('TRUNCATE TABLE #__jem_' . $table)->execute();
        }
        $isPriced = str_starts_with($case, 'priced_');
        $mode = in_array($case, ['single', 'multiple', 'priced'], true) ? $case : ($isPriced ? 'multiple' : 'classic');
        $isArea = str_starts_with($case, 'area_');
        $events = $registrations = [];
        foreach (str_starts_with($case, 'series_') ? [11, 12] : [11] as $eventId) {
            $event = (object) ['id' => $eventId, 'title' => 'Test workshop', 'introtext' => '', 'fulltext' => '',
                'metadata' => '{}', 'created_by_alias' => '', 'dates' => '2030-01-01', 'minbookeduser' => 1,
                'maxbookeduser' => 10, 'maxplaces' => 20, 'waitinglist' => 1, 'pricing_mode' => $case === 'event_now_classic' ? 'classic' : ($case === 'unpriced_event_now_priced' ? 'multiple' : $mode),
                'capacity_mode' => $isArea ? 'areas' : 'classic'];
            if ($isArea) {
                $event->venue_snapshot = json_encode(['schema' => 'jem-venue-capacity/v1', 'spaces' => [[
                    'name' => 'Hall', 'code' => 'H', 'layout' => ['id' => 1, 'revision' => 1],
                    'capacity_areas' => [['id' => 1, 'code' => 'A', 'name' => 'A', 'published' => 1, 'capacity' => 10], ['id' => 2, 'code' => 'B', 'name' => 'B', 'published' => 1, 'capacity' => 10]],
                ]]]);
            }
            $db->insertObject('#__jem_events', $event);
            $places = $case === 'series_unequal' && $eventId === 12 ? 6 : 4;
            $registration = (object) ['id' => $eventId + 90, 'event' => $eventId, 'uid' => 42, 'places' => $places,
                'status' => 1, 'waiting' => $case === 'waiting' ? 1 : 0, 'revision' => 1,
                'reference' => JemRegistrationIdentity::generateRegistrationReference(), 'pricing_mode' => $mode,
                'currency' => 'EUR', 'subtotal_net' => $places * 12, 'tax_total' => '0.00', 'grand_total' => $places * 12, 'payment_state' => $case === 'external_payment_preserved' ? 'paid' : null];
            $db->insertObject('#__jem_register', $registration);
            if ($isPriced) {
                $item = (object) ['register_id' => $registration->id, 'registration_revision' => 1,
                    'line_number' => 1, 'line_kind' => 'admission', 'item_name' => 'Standard',
                    'quantity' => $places, 'currency' => 'EUR', 'unit_net' => '12.00', 'line_net' => $places * 12, 'tax_type' => 'exempt', 'unit_gross' => '12.00', 'line_gross' => $places * 12];
                $db->insertObject('#__jem_register_items', $item);
            }
            if ($isArea) {
                $allocation = (object) ['register_id' => $registration->id, 'registration_revision' => 1,
                    'event_id' => $eventId, 'venue_layout_id' => 1, 'venue_layout_revision' => 1,
                    'venue_capacity_area_id' => 1, 'area_code' => 'A', 'area_name' => 'A',
                    'space_name' => 'Hall', 'space_code' => 'H', 'quantity' => 2];
                $db->insertObject('#__jem_register_capacity_allocations', $allocation);
                $allocation->venue_capacity_area_id = 2;
                $allocation->area_code = $allocation->area_name = 'B';
                $db->insertObject('#__jem_register_capacity_allocations', $allocation);
            }
            $events[] = $event;
            $registrations[$eventId] = $db->setQuery('SELECT * FROM #__jem_register WHERE id = ' . $registration->id)->loadObject();
        }

        $before = $snapshot();
        $app->input = new Joomla\Input\Input();
        if ($isArea && str_ends_with($case, '_partial')) {
            $app->input->post->set('cancel_capacity_areas', ['area:1' => 1]);
        }
        $model = new JemModelEvent(); $model->setId(11);
        $quantity = str_ends_with($case, '_partial') ? 1 : 4;
        $preview = $method->invoke($model, $events, $registrations, $quantity, true);
        $assert(is_array($preview), 'Valid initial cancellation preview');
        // Admission occurs after the review: the commit must check under its own row lock.
        $operation = (object) ['operation_reference' => JemRegistrationIdentity::generateOperationReference(),
            'registration_reference' => $registrations[11]->reference, 'registration_id' => 101,
            'event_id' => 11, 'action' => 'admission', 'quantity' => 4,
            'allocations' => $isArea ? '{"area:1":2,"area:2":2}' : ($isPriced ? '{"pool:0":4}' : '{"general":4}'),
            'registration_revision' => 1, 'actor_user_id' => 99, 'occurred' => '2026-11-18 12:00:00',
            'fingerprint' => str_repeat('a', 64)];
        $db->insertObject('#__jem_ticket_operations', $operation);
        $app->input->post->set('jem_cancel_confirm', 1);
        $app->input->post->set('jem_cancel_fingerprint', $preview['fingerprint']);
        $saved = $method->invoke($model, $events, $registrations, $quantity, false);
        $results[$case] = ['rejected' => $saved === false, 'unchanged' => $snapshot() === $before,
            'message' => $model->getError()];
    }
    echo json_encode(['cases' => $results], JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    if ($db) { $db->disconnect(); }
    $server->query('DROP DATABASE ' . $database);
    $server->close();
}

