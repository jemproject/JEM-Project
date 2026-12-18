<?php
declare(strict_types=1);
define('JPATH_SITE', __DIR__ . '/no-installed-site');
$source = JEM_TEST_ROOT;
$legacy = !str_contains(file_get_contents($source . '/plugins/plg_jem_mailer/mailer.php'), 'private function _deliverPersistedNotification(');
define('RENOTIFY_PERSISTENT', !$legacy);

// Read actual methods without booting a site. Only data, translation and transport boundaries are simulated.
function sourceMethod(string $text, string $name): string
{
    if (!preg_match('/    (?:private static|public static|private|public) function ' . $name . '\(.*?^    }/ms', $text, $match)) {
        throw new RuntimeException('Missing source method ' . $name);
    }
    return $match[0];
}
final class Query
{
    public int $id = 0;
    public function __call($name, $args) { if ($name === 'where' && preg_match('/r\.id = (\d+)/', implode(' ', (array) $args[0]), $m)) { $this->id = (int) $m[1]; } return in_array($name, ['charLength', 'castAs', 'concatenate']) ? 'fixture' : $this; }
}
final class Database
{
    private int $id = 41;
    public function getQuery($new): Query { return new Query(); }
    public function quoteName($name): string { return $name; }
    public function setQuery($query): self { $this->id = $query instanceof Query ? $query->id : 41; return $this; }
    public function loadObject(): ?object { Factory::$currentId = $this->id; return isset(Factory::$events[$this->id]) ? clone Factory::$events[$this->id] : null; }
}
final class Factory
{
    public static array $events = [];
    public static int $currentId = 41;
    public static object $app;
    /** @return object Capturing transport; no network connection is made. */
    public static function getMailer(): object { return new FixtureMail(); }
    public static function getContainer(): object { return new class { public function get($key): object { return new Database(); } }; }
    public static function getApplication(): object { return self::$app; }
}
final class JemFactory
{
    public static object $dispatcher;
    public static function getDispatcher(): object { return self::$dispatcher; }
    public static function getUser($id = 9): object { return new class ($id) {
        public string $name = 'Test user';
        public string $username = 'test-user';
        public function __construct(public int $id) {}
        public function get($key) { return $this->$key; }
        public function can(...$args): bool { return false; }
    }; }
}
final class JemHelper { public static array $logs = []; public static function addLogEntry(...$args): void { self::$logs[] = $args; } }
final class JemVenueSnapshot { public static function summary(...$args): string { return ''; } }
final class JemOnlineMeeting { public static function restricted(...$args): bool { return false; } }
final class Log { public const WARNING = 'warning'; public const ERROR = 'error'; }
class_alias(Log::class, 'Joomla\\CMS\\Log\\Log');
final class Text { public static function plural($key, $count): string { return $key . ':' . $count; } public static function _($key): string { return $key; } public static function sprintf($key, ...$args): string { return $key; } }
final class OutputFilter { public static function cleanText($text): string { return strip_tags($text); } }
final class Multilanguage { public static function isEnabled(): bool { return false; } }
final class JEMHelperRoute
{
    public static function getEventRoute($id): string { return 'https://example.invalid/event/' . $id; }
    public static function getAbsoluteSiteRoute($route): string { return $route; }
}
final class JemNotificationTemplateCatalog { public static function findByLanguageKeys(...$args): array { return ['workflow' => 'registration']; } }
final class JemNotificationTemplateService
{
    public static function localiseEventValues($values, ...$args): array { return $values; }
    public static function formatEventDateTime(...$args): array { return []; }
}
final class JemNotificationService
{
    public const STATE_QUEUED = 'queued';
    public const STATE_SENT = 'sent';
    public static array $rows = [];
    public function resolveRecipientLanguage(...$args): object
    {
        return (object) ['user' => (object) ['id' => 17], 'resolved' => 'en-GB', 'requested' => 'en-GB', 'source' => 'fixture', 'fallback_reason' => ''];
    }
    public function create(array $data): object
    {
        $key = $data['idempotency_key'];
        if (isset(self::$rows[$key])) {
            $row = clone self::$rows[$key];
            $row->_created = false;
            return $row;
        }
        $row = (object) ($data + ['id' => count(self::$rows) + 1, '_created' => true, 'state' => 'queued', 'attachments_json' => '[]']);
        self::$rows[$key] = $row;
        return $row;
    }
    public function beginAttempt(...$args): object { return (object) ['id' => 1]; }
    public function finishAttempt($id, $attempt, $sent, $error): void
    {
        foreach (self::$rows as $row) {
            if ($row->id === $id) { $row->state = $sent ? 'sent' : 'failed'; }
        }
    }
}
class PipelineBoundary
{
    public object $params;
    public int $_UseLoginName = 0;
    public string $_MailFrom = 'sender@example.invalid';
    public string $_FromName = 'Test sender';
    public string $_SiteName = 'Test site';
    public static array $handoffs = [];
    public static array $failures = [];
    public static array $emails = [];
    public static bool $notifyUser = true;
    public static bool $notifyAdmin = false;
    public function __construct() { $this->params = new class { public function get($key, $default = null) { if (str_contains($key, 'admin')) { return (int) PipelineBoundary::$notifyAdmin; } if (str_contains($key, 'user')) { return (int) PipelineBoundary::$notifyUser; } return $default; } }; }
    protected function _applyAssociatedArticleContent(...$args): void {}
    protected function _formatEventMailDateTime(...$args): void {}
    protected function _formatEventMailBody($body, ...$args): string { return (string) $body; }
    protected function _appendParentEventContext(...$args): void {}
    protected function _appendOnlineMeetingInfo($url, ...$args): string { return $url; }
    protected function _reservationUrl($id): string { return 'https://example.invalid/reservation/' . $id; }
    protected function _getRecipients($sendTo, ...$args): array
    {
        return ['user' => $sendTo['user'] ? [self::$emails[Factory::$currentId] ?? 'attendee@example.invalid'] : [], 'all' => $sendTo['admin'] ? ['organiser@example.invalid' => ['admin']] : []];
    }
    protected function _renderNotification($subject, $body, $values, $event = null, $tag = null): object
    {
        return (object) ['subject' => $subject, 'body' => $body, 'htmlbody' => '', 'fallback_reason' => '', 'template_id' => $body];
    }
    protected function _recipientBecause(...$args): string { return ''; }
    protected function _ticketAttachments(...$args): array { return []; }
    protected function _notificationImageUrl(...$args): string { return ''; }
}
$mailer = file_get_contents($source . '/plugins/plg_jem_mailer/mailer.php');
$methods = '';
foreach ($legacy ? ['onEventUserRegistered', 'onUserOnOffWaitinglist', '_mailer', '_normaliseEmailList', '_send'] : ['onEventUserRegistered', 'onUserOnOffWaitinglist', '_attachNotificationContext', '_deliverPersistedNotification', '_mailer', '_normaliseEmailList', '_send'] as $method) {
    $methods .= sourceMethod($mailer, $method);
}
eval('class Pipeline extends PipelineBoundary {' . $methods . '}');
require $source . '/site/classes/registrationtransition.class.php';


/** Mail transport boundary with configurable rejection/exception per reservation. */
final class FixtureMail
{
    private string $recipient = '';
    public function setSender($sender): void {}
    public function setSubject($subject): void {}
    public function setBody($body): void {}
    public function addRecipient($recipient): void { $this->recipient = $recipient; }
    public function send()
    {
        PipelineBoundary::$handoffs[] = $this->recipient;
        $failure = PipelineBoundary::$failures[Factory::$currentId] ?? '';
        if ($failure === 'throw') { throw new RuntimeException('Fixture transport unavailable.'); }
        if ($failure === 'error') { return new RuntimeException('Fixture transport rejected.'); }
        return $failure !== 'false';
    }
}

/** Build a reservation and its joined event data without touching a database. */
function fixtureRegistration(int $id, int $status = 1, int $waiting = 0, int $eventId = 42, int $uid = 17): object
{
    Factory::$events[$id] = (object) [
        'id' => $eventId, 'event' => $eventId, 'title' => 'Test event', 'created_by' => 9, 'uid' => $uid, 'status' => $status,
        'waiting' => $waiting, 'slug' => '42:test', 'text' => 'Description', 'comment' => '', 'places' => 1,
        'dates' => '2026-12-15', 'times' => '18:00', 'venue' => 'Test venue', 'city' => 'Test city',
        'registration_id' => $id, 'registration_reference' => 'TEST', 'registration_revision' => 1,
        'guest_name' => 'Test guest', 'guest_email' => $uid ? '' : 'guest@example.invalid',
    ];
    return (object) ['id' => $id, 'event' => $eventId, 'uid' => $uid, 'status' => $status, 'waiting' => $waiting, 'places' => 1];
}

/** Dispatch to actual plugin methods and preserve their return values. */
final class Dispatcher
{
    public array $calls = [];
    public function triggerEvent($name, $args): array
    {
        $this->calls[] = [$name, $args];
        return [(new Pipeline())->$name(...$args)];
    }
}

/** Request, CSRF and authorisation boundaries for the unchanged controller gates. */
final class Input
{
    public array $values = [];
    public function get($key, $default = null, $type = null) { return $this->values[$key] ?? $default; }
    public function getInt($key, $default = 0): int { return (int) ($this->values[$key] ?? $default); }
}
final class Application
{
    public Input $input;
    public array $messages = [];
    public function __construct() { $this->input = new Input(); }
    public function getIdentity(): object { return (object) ['id' => 9]; }
    public function enqueueMessage($message, $level): void { $this->messages[] = [$message, $level]; }
}
final class PluginHelper
{
    public static bool $enabled = true;
    public static function importPlugin($group): void {}
    public static function isEnabled(...$args): bool { return self::$enabled; }
}
final class Session
{
    public static bool $valid = true;
    public static int $checks = 0;
    public static function checkToken(): bool { self::$checks++; return self::$valid; }
}
function jexit($message): never { throw new RuntimeException('Invalid token', 403); }
final class Route { public static function _($url, ...$args): string { return $url; } }
final class ArrayHelper { public static function toInteger(&$ids): void { $ids = array_map('intval', $ids); } }

class ControllerBoundary
{
    public static bool $allowed = true;
    public int $guardCalls = 0;
    public array $redirect = [];
    public array $rows = [];
    protected function assertCanManageAttendees(): void
    {
        $this->guardCalls++;
        if (!self::$allowed) { throw new RuntimeException('Forbidden', 403); }
    }
    protected function assertCanManageAttendeeRegistrations(): void { $this->assertCanManageAttendees(); }
    public function getModel(...$args): object
    {
        return new class ($this->rows) {
            private int $id = 0;
            public function __construct(private array $rows) {}
            public function setId($id): void { $this->id = $id; }
            public function getData(): object { return $this->rows[$this->id] ?? (object) []; }
        };
    }
    public function setRedirect($url, $message = '', $type = 'message'): void { $this->redirect = [$url, $message, $type]; }
}
eval('class BackendController extends ControllerBoundary {' . sourceMethod(file_get_contents(JEM_TEST_ROOT . '/admin/controllers/attendees.php'), 'renotify') . '}');
$frontendSource = file_get_contents(JEM_TEST_ROOT . '/site/controllers/attendeeregistrations.php');
eval('class FrontendController extends ControllerBoundary {' . sourceMethod($frontendSource, 'triggerRegistrationStatusMail') . sourceMethod($frontendSource, 'renotify') . '}');
Factory::$app = new Application();
JemFactory::$dispatcher = new Dispatcher();
