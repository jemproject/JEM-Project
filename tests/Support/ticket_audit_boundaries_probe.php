<?php
/** Drawing integrity, native Joomla ACL, locator and response tests in an isolated database. */
declare(strict_types=1);
define('_JEXEC', 1);
$source = dirname(__DIR__, 2);
$joomla = $argv[1] ?? 'C:/xampp/htdocs/jl602';
define('JPATH_SITE', $joomla);
define('JPATH_ROOT', $joomla);
define('JPATH_BASE', $joomla);
define('JPATH_COMPONENT_SITE', $source . '/site');
define('JPATH_ADMINISTRATOR', $joomla . '/administrator');
define('JPATH_CACHE', sys_get_temp_dir());
require $joomla . '/libraries/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($joomla): void {
    if (str_starts_with($class, 'Joomla\\CMS\\')) {
        $file = $joomla . '/libraries/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
        if (is_file($file)) { require_once $file; }
    }
});
require $joomla . '/configuration.php';
require $source . '/site/classes/ticketservice.class.php';
require $source . '/site/classes/registrationservice.class.php';
$config = new JConfig();
$connect = static fn ($name) => new Joomla\Database\Mysqli\MysqliDriver(['host' => $config->host, 'user' => $config->user,
    'password' => $config->password, 'database' => $name, 'prefix' => 't_']);
if (!in_array($config->host, ['localhost', '127.0.0.1'], true)) { throw new RuntimeException('Local database required'); }
$server = new mysqli($config->host, $config->user, $config->password);
$database = 'jem_ticket_' . bin2hex(random_bytes(7));
$server->query('CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4');
$checks = 0;
$check = static function (bool $yes, string $name) use (&$checks): void { ++$checks; if (!$yes) { throw new RuntimeException($name); } };
$reject = static function (callable $call, string $key) use ($check): void {
    try { $call(); throw new RuntimeException('Expected rejection: ' . $key); }
    catch (DomainException | InvalidArgumentException $error) { $check($error->getMessage() === $key, 'Unexpected rejection: ' . $error->getMessage()); }
};
try {
    $db = $connect($database);
    preg_match_all('/CREATE TABLE IF NOT EXISTS `#__jem_[^`]+`.*?ENGINE=InnoDB[^;]*;/s', file_get_contents($source . '/admin/sql/install.mysql.utf8.sql'), $schemas);
    foreach ($schemas[0] as $schema) { $db->setQuery($schema)->execute(); }
    $db->setQuery('CREATE TABLE t_users (id INT PRIMARY KEY,name VARCHAR(100),email VARCHAR(100),block INT DEFAULT 0,activation VARCHAR(100) DEFAULT NULL)')->execute();
    $db->setQuery("INSERT INTO t_users(id,name,email) VALUES (42,'QA owner','qa@example.invalid'),(43,'Other','other@example.invalid')")->execute();
    $db->setQuery("INSERT INTO #__jem_config(keyname,value) VALUES ('registration_schema_ready','1')")->execute();
    $container = new Joomla\DI\Container();
    $container->set('DatabaseDriver', $db, true);
    $container->alias(Joomla\Database\DatabaseInterface::class, 'DatabaseDriver');
    (new ReflectionProperty(Joomla\CMS\Factory::class, 'container'))->setValue(null, $container);
    Joomla\CMS\Factory::$language = new Joomla\CMS\Language\Language('en-GB');
    Joomla\CMS\Factory::$language->load('com_jem', $source . '/site', 'en-GB', true);
    Joomla\CMS\Factory::$application = new class {
        public function get($key, $default = null) { return $default; }
        public object $input;
        public function __construct() { $this->input = new Joomla\Input\Input(); }
        public function setHeader(...$args) {}
        public function sendHeaders() {}
        public function close() {}
        public function getIdentity() { return (object) ['id' => 42]; }
        public function getDispatcher() { return new Joomla\Event\Dispatcher(); }
        public function getLanguage() { return Joomla\CMS\Factory::$language; }
    };
    define('JDEBUG', false);
    // Permission stubs isolate drawing integrity from the separate native ACL test below.
    class JemHelperBackend { public static function can(...$args): bool { return true; } public static function canManage(...$args): bool { return true; } }
    class JemFeaturePolicy {
        public const FEATURE_VENUE_CAPACITY = 'capacity'; public const FEATURE_PRICING = 'pricing';
        public static function current(): self { return new self(); }
        public function allows(...$args): bool { return true; }
    }
    require_once $source . '/admin/classes/venuecapacity.class.php';
    require_once $source . '/admin/classes/seatplans.class.php';
    require_once $source . '/site/classes/eventseating.class.php';
    $results = [];
    $venue = (object) ['venue' => 'Disposable review', 'alias' => 'disposable-review', 'capacity' => 4, 'country' => 'ES', 'published' => 1];
    $db->insertObject('#__jem_venues', $venue, 'id');
    $configuration = JemVenueCapacityService::normaliseFormData(['spaces' => [[
        'space_name' => 'Room', 'space_code' => 'room', 'layout_name' => 'Rows', 'layout_code' => 'rows',
        'layout_capacity' => 4, 'areas' => [
            ['name' => 'Area A', 'code' => 'a', 'capacity' => 2, 'published' => 1],
            ['name' => 'Area B', 'code' => 'b', 'capacity' => 2, 'published' => 1],
        ],
    ]]], 4);
    JemVenueCapacityService::saveDefaultConfiguration((int) $venue->id, $configuration);
    $configuration = JemVenueCapacityService::getConfiguration((int) $venue->id);
    $layoutId = (int) $configuration['spaces'][0]['layout_id'];
    $plans = new JemSeatPlanService($db);
    $draft = $plans->draft($layoutId);
    foreach (['a', 'b'] as $area) {
        $document = ['canvas' => ['width' => 300, 'height' => 200], 'polygon' => [], 'seats' => []];
        foreach ([1, 2] as $number) {
            $document['seats'][] = ['key' => bin2hex(random_bytes(16)), 'row' => 'A', 'label' => (string) $number,
                'x' => $number * 60, 'y' => 50, 'size' => 20, 'type' => 'standard', 'disabled' => false, 'counts_capacity' => true];
        }
        $saved = $plans->saveArea($layoutId, (int) $draft['plan']['id'], (int) $draft['plan']['edit_version'], $area, $document);
        if (!$saved['saved']) { throw new RuntimeException(json_encode($saved)); }
        $draft = $saved['overview'];
    }
    $published = $plans->publish($layoutId, (int) $draft['plan']['id'], (int) $draft['plan']['edit_version']);
    $check($published['published'], 'Fixture plan publishes');
    $seating = new JemEventSeating($db);
    $oldSnapshot = $seating->pin(JemVenueCapacityService::buildEventSnapshot((int) $venue->id));
    $inventory = new ReflectionMethod(JemEventSeating::class, 'inventory');
    $check(count($inventory->invoke($seating, 500, $oldSnapshot)) === 4, 'Original inventory has four seats');
    $configuration['spaces'][0]['areas'][1]['published'] = 0;
    $configuration['spaces'][0]['layout_capacity'] = 2;
    $configuration['profile_capacity'] = 2;
    JemVenueCapacityService::saveProfileConfiguration((int) $venue->id, (int) $configuration['profile_id'], $configuration);
    $changed = JemVenueCapacityService::getConfiguration((int) $venue->id);
    $newLayout = (int) $changed['spaces'][0]['layout_id'];
    $newDraft = $plans->draft($newLayout);
    $newCount = (int) $db->setQuery("SELECT COUNT(*) FROM #__jem_seat_plan_seats WHERE area_code <> 'a' AND plan_id=" . (int) $newDraft['plan']['id'])->loadResult();
    $results['normal_area_unpublish'] = ['layout_revision_changed' => $newLayout !== $layoutId,
        'copied_orphan_seats' => $newCount, 'old_event_inventory_count' => count($inventory->invoke($seating, 500, $oldSnapshot))];
    try { $seating->pin(JemVenueCapacityService::buildEventSnapshot((int) $venue->id)); }
    catch (Throwable $error) { $results['normal_area_unpublish']['new_numbered_event'] = $error->getMessage(); }
    $changed['spaces'][0]['areas'] = array_values(array_filter($changed['spaces'][0]['areas'], static fn ($area): bool => $area['code'] !== 'b'));
    JemVenueCapacityService::saveProfileConfiguration((int) $venue->id, (int) $changed['profile_id'], $changed);
    $deleted = JemVenueCapacityService::getConfiguration((int) $venue->id);
    $deleteDraft = $plans->draft((int) $deleted['spaces'][0]['layout_id']);
    $results['normal_area_delete'] = ['layout_revision_changed' => (int) $deleted['spaces'][0]['layout_id'] !== $newLayout,
        'copied_orphan_seats' => (int) $db->setQuery("SELECT COUNT(*) FROM #__jem_seat_plan_seats WHERE area_code <> 'a' AND plan_id=" . (int) $deleteDraft['plan']['id'])->loadResult(),
        'old_event_inventory_count' => count($inventory->invoke($seating, 500, $oldSnapshot))];

    // Explicitly corrupt the old immutable layout to reproduce the reported inconsistent state.
    $db->setQuery('UPDATE #__jem_venue_capacity_areas SET published=0 WHERE venue_layout_id=' . $layoutId . " AND code='b'")->execute();
    $db->setQuery('UPDATE #__jem_venue_layouts SET capacity=2 WHERE id=' . $layoutId)->execute();
    $badDraft = $plans->draft($layoutId);
    $badPlanId = (int) $badDraft['plan']['id'];
    $results['draft_cleanup'] = [
        'active_positions' => (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_seat_plan_seats WHERE plan_id=' . $badPlanId)->loadResult(),
        'published_positions' => (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_seat_plan_seats WHERE plan_id=' . (int) $oldSnapshot['seating']['plans'][0]['plan_id'])->loadResult(),
        'geometry_areas' => array_keys($badDraft['plan']['geometry']['areas']),
    ];
    // Inject an obsolete position in a draft: publishing must reject it, then saving an active area repairs only the draft.
    $db->setQuery('INSERT INTO #__jem_seat_plan_seats (plan_id,area_code,seat_key,row_label,seat_label,position_x,position_y) VALUES ('
        . $badPlanId . ",'b','" . bin2hex(random_bytes(16)) . "','A','1',60,50)")->execute();
    $results['orphan_publish_rejected'] = false;
    try { $plans->publish($layoutId, $badPlanId, (int) $badDraft['plan']['edit_version']); }
    catch (DomainException $error) { $results['orphan_publish_rejected'] = true; }
    $oldSnapshotWithInactive = $oldSnapshot;
    foreach ($oldSnapshotWithInactive['spaces'][0]['capacity_areas'] as &$area) { if ($area['code'] === 'b') { $area['published'] = 0; } } unset($area);
    $results['orphan_pin_rejected'] = false;
    try { $seating->pin($oldSnapshotWithInactive); }
    catch (DomainException $error) { $results['orphan_pin_rejected'] = $error->getMessage() === 'COM_JEM_SEATING_PLAN_INACTIVE_AREA'; }
    $activeDocument = ['canvas' => ['width' => 300, 'height' => 200], 'polygon' => [], 'seats' => $plans->area($layoutId, $badPlanId, 'a')];
    $repaired = $plans->saveArea($layoutId, $badPlanId, (int) $badDraft['plan']['edit_version'], 'a', $activeDocument);
    $results['canonical_area_code'] = $db->setQuery('SELECT DISTINCT area_code FROM #__jem_seat_plan_seats WHERE plan_id=' . $badPlanId)->loadColumn();
    $results['repaired_publish'] = $plans->publish($layoutId, $badPlanId, (int) $repaired['overview']['plan']['edit_version'])['published'];
    $results['old_snapshot_after_cleanup'] = count($seating->inventory(500, $oldSnapshot));

    // Use Joomla's actual access engine with a valid miniature asset hierarchy.
    $db->setQuery('CREATE TABLE t_assets (id INT PRIMARY KEY, parent_id INT, lft INT, rgt INT, level INT, name VARCHAR(100), title VARCHAR(100), rules TEXT)')->execute();
    $db->setQuery('CREATE TABLE t_usergroups (id INT PRIMARY KEY,parent_id INT,lft INT,rgt INT,title VARCHAR(100))')->execute();
    $db->setQuery("INSERT INTO t_usergroups VALUES (1,0,1,4,'Public'),(7,1,2,3,'Booking manager')")->execute();
    $db->setQuery('CREATE TABLE t_user_usergroup_map (user_id INT,group_id INT)')->execute();
    $db->setQuery('INSERT INTO t_user_usergroup_map VALUES (42,7)')->execute();
    foreach ([[1, 0, 1, 6, 0, 'root.1', '{}'], [2, 1, 2, 5, 1, 'com_jem', '{"jem.tickets.pay":{"7":true}}'],
        [3, 2, 3, 4, 2, 'com_jem.category.2', '{"jem.tickets.pay":{"7":false}}']] as $asset) {
        $assetRow = (object) array_combine(['id', 'parent_id', 'lft', 'rgt', 'level', 'name', 'rules'], $asset);
        $db->insertObject('#__assets', $assetRow);
    }
    $usersComponent = new Joomla\CMS\Component\ComponentRecord();
    $usersComponent->setParams(new Joomla\Registry\Registry(['guest_usergroup' => 1]));
    (new ReflectionProperty(Joomla\CMS\Component\ComponentHelper::class, 'components'))->setValue(null, ['com_users' => $usersComponent]);
    $db->setQuery('INSERT INTO #__jem_cats_event_relations(catid,itemid) VALUES(2,700)')->execute();
    $actor = new Joomla\CMS\User\User(); $actor->id = 42; $actor->guest = false;
    $results['native_joomla_acl'] = ['component_finance_check' => $actor->authorise('jem.tickets.pay', 'com_jem'),
        'category_finance_check' => $actor->authorise('jem.tickets.pay', 'com_jem.category.2'),
        'ticket_desk_check' => JemTicketService::can($actor, 'pay', [2]),
        'event_finance_check' => method_exists(JemTicketService::class, 'canForEvent') ? (new JemTicketService($db))->canForEvent($actor, 'pay', 700) : true];

    // Prefix mismatch in the actual claim writer, with a custom prefix in the reservation.
    $db->setQuery("INSERT INTO #__jem_config(keyname,value) VALUES ('registration_reference_prefix','x')")->execute();
    $reference = JemRegistrationIdentity::generateEventRegistrationReference(500, 'X', 'ES');
    $registration = (object) ['id' => 500, 'event' => 500, 'reference' => $reference, 'revision' => 1];
    $seating->persist($registration, ['ids' => [1]]);
    $seatReference = $db->setQuery('SELECT ticket_reference FROM #__jem_event_seats WHERE register_id=500')->loadResult();
    $results['seat_reference_prefix'] = ['reservation_prefix' => substr($reference, 0, 3), 'seat_prefix' => substr($seatReference, 0, 3)];
    $db->setQuery("UPDATE #__jem_config SET value='Y' WHERE keyname='registration_reference_prefix'")->execute();
    $seating->persist($registration, ['ids' => [1]]);
    $results['existing_reference_preserved'] = $seatReference === $db->setQuery('SELECT ticket_reference FROM #__jem_event_seats WHERE register_id=500')->loadResult();
    $db->setQuery('UPDATE #__jem_event_seats SET ticket_reference=NULL WHERE register_id=500')->execute();
    $ticketService = new JemTicketService($db);
    $lazy = (new ReflectionMethod(JemTicketService::class, 'seatReferences'))->invoke($ticketService,
        (object) ['id' => 500, 'venue_snapshot' => json_encode($oldSnapshot)], $registration);
    $results['lazy_reference_prefix'] = substr($lazy[0]['reference'], 0, 3);
    $results['lazy_reference_valid'] = JemRegistrationIdentity::isRegistrationReference($lazy[0]['reference']);
    $db->setQuery("UPDATE #__jem_config SET value='Z' WHERE keyname='registration_reference_prefix'")->execute();
    $again = (new ReflectionMethod(JemTicketService::class, 'seatReferences'))->invoke($ticketService,
        (object) ['id' => 500, 'venue_snapshot' => json_encode($oldSnapshot)], $registration);
    $results['lazy_reference_preserved'] = $lazy[0]['reference'] === $again[0]['reference'];

    class JemHelper {
        public static array $logs = [];
        public static function setNoStoreHeaders(): void {}
        public static function addLogEntry($message, ...$args): void { self::$logs[] = $message; }
    }
    require_once $source . '/admin/controllers/attendee.php';
    $controller = new class extends JemControllerAttendee {
        public function __construct() {}
        public function getModel($name = '', $prefix = '', $config = []) {
            return new class { public function getPricingData(...$args) { throw new RuntimeException('SQLSTATE private_token demo_person@example.invalid'); } };
        }
    };
    ob_start(); $controller->pricingOptions(); $response = json_decode(ob_get_clean(), true, 32, JSON_THROW_ON_ERROR);
    $results['json_error'] = ['message' => $response['message'], 'success' => $response['success'], 'data' => $response['data'], 'logs' => JemHelper::$logs];

    require_once $source . '/site/classes/seatassignmentpolicy.class.php';
    foreach (['front_center', 'center_center'] as $mode) {
        $positions = [];
        foreach ([30, 60, 90] as $y) { foreach ([30, 60, 90] as $x) {
            $positions[] = ['id' => count($positions) + 1, 'area' => 'a', 'position_x' => $x, 'position_y' => $y,
                'row_label' => (string) $y, 'seat_label' => (string) $x, 'owner' => 0, 'reserved' => false,
                'disabled' => false, 'counts_capacity' => true, 'seat_type' => $x === 60 ? 'wheelchair' : 'standard'];
        } }
        $chosen = JemSeatAllocation::choose(JemSeatAssignmentPolicy::score($positions, ['mode' => $mode, 'front' => 0]), ['a' => 1], 0);
        $results['allocation'][$mode] = ['chosen_type' => $positions[$chosen[0] - 1]['seat_type']];
        foreach ($positions as &$position) { $position['seat_type'] = $position['seat_type'] === 'wheelchair' ? 'standard' : 'wheelchair'; } unset($position);
        $chosenAgain = JemSeatAllocation::choose(JemSeatAssignmentPolicy::score($positions, ['mode' => $mode, 'front' => 0]), ['a' => 1], 0);
        $results['allocation'][$mode]['same_position_after_swapping_types'] = $chosen === $chosenAgain;
    }
    echo json_encode($results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    if (isset($db)) { try { $db->disconnect(); } catch (Throwable $cleanupError) {} }
    if (!preg_match('/^jem_ticket_[a-f0-9]{14}$/D', $database)) { throw new RuntimeException('Invalid fixture database'); }
    $server->query('DROP DATABASE ' . $database); $server->close();
}
