<?php

declare(strict_types=1);
define('_JEXEC', 1);
define('JEM_TEST_ROOT', $argv[1]);
require rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\') . '/libraries/vendor/autoload.php';

use Joomla\Registry\Registry;
require_once JEM_TEST_ROOT . '/site/classes/mailtext.class.php';

/** SQLite executes the production article queries without reading the Joomla site database. */
final class ArticleMailDatabase extends Joomla\Database\Sqlite\SqliteDriver
{
    /** @return bool PDO SQLite is sufficient for this fixture. */
    public static function isSupported() { return extension_loaded('pdo_sqlite'); }

    /** @return string SQLite escaping through the available PDO connection. */
    public function escape($text, $extra = false)
    {
        $this->connect();
        return substr($this->connection->quote((string) $text), 1, -1);
    }
}

/** Controlled application identity/language, independent of notification recipients. */
final class Factory
{
    public static object $db;
    public static string $senderLanguage = 'en-GB';
    public static array $loadedUsers = [];
    public static array $userLevels = [1];
    public static array $guestLevels = [1];

    /** @return object Isolated database and user factory. */
    public static function getContainer(): object
    {
        return new class {
            public function get($key): object
            {
                return $key === 'DatabaseDriver' ? Factory::$db : new class {
                    public function loadUserById($id): object
                    {
                        Factory::$loadedUsers[] = $id;
                        return new class ($id) {
                            public function __construct(public int $id) {}
                            public function getAuthorisedViewLevels(): array
                            {
                                return $this->id > 0 ? Factory::$userLevels : Factory::$guestLevels;
                            }
                        };
                    }
                };
            }
        };
    }

    /** @return object Read-only language boundary; SQL errors fail the fixture. */
    public static function getApplication(): object
    {
        return new class {
            public function getLanguage(): object
            {
                return new class { public function getTag(): string { return Factory::$senderLanguage; } };
            }
            public function enqueueMessage($message, $level): void { throw new RuntimeException($message); }
        };
    }

    /** @return object Stable time for publication-window tests. */
    public static function getDate(): object
    {
        return new class { public function toSql(): string { return '2026-11-27 12:00:00'; } };
    }
}

final class ComponentHelper
{
    public static function getParams($component): Registry { return new Registry(['site' => 'en-GB']); }
}
final class Multilanguage { public static function isEnabled(): bool { return true; } }
final class JemFactory
{
    public static function getUser(): object
    {
        return new class { public function getAuthorisedViewLevels(): array { return [1, 3]; } };
    }
}
class ArticleMailHelperBoundary
{
    public static Registry $settings;
    public static function globalattribs(): Registry { return self::$settings; }
}
class ArticleMailTemplateBoundary
{
    /** @return string Deterministic recipient translation of the programme wrapper. */
    public static function translateWithEnglishFallback($key, $tag): string
    {
        return $tag === 'nl-NL' ? '%1$s (programma: %2$s)' : '%1$s (programme: %2$s)';
    }
    public static function formatEventDateTime(...$args): array { return []; }
}

/** Extract exact production methods while isolating unrelated application startup. */
function articleMailMethod(string $source, string $name): string
{
    if (!preg_match('/    (?:static public|static protected|private static|public static|private|public) function ' . $name . '\(.*?^    }/ms', $source, $match)) {
        throw new RuntimeException('Missing method: ' . $name);
    }
    return $match[0];
}

$helper = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
$service = file_get_contents(JEM_TEST_ROOT . '/site/classes/notificationtemplateservice.class.php');
$mailer = file_get_contents(JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php');
$imports = 'use Joomla\\Registry\\Registry; use Joomla\\CMS\\User\\UserFactoryInterface;';
eval($imports . 'class JemHelper extends ArticleMailHelperBoundary {'
    . articleMailMethod($helper, 'applyAssociatedArticleEventContent')
    . articleMailMethod($helper, 'getAssociatedArticleForEventContent')
    . articleMailMethod($helper, 'getEventDisplayTitle')
    . articleMailMethod($helper, 'getAssociatedArticleImage') . '}');
$methods = articleMailMethod($service, 'localiseEventValues') . articleMailMethod($service, 'loadNotificationEvent');
// The real helper's three methods above replace its unrelated component bootstrap.
$methods = preg_replace('/^\h*require_once __DIR__ .*?;\r?$/m', '', $methods);
eval($imports . 'class JemNotificationTemplateService extends ArticleMailTemplateBoundary {' . $methods . '}');

final class JemNotificationService
{
    public static object $resolved;
    public static array $snapshots = [];
    public const STATE_QUEUED = 'queued';
    public const STATE_SENT = 'sent';
    public function resolveRecipientLanguage($id, $email): object { return self::$resolved; }
    public function create(array $data): object
    {
        self::$snapshots[] = $data;
        return (object) ($data + ['id' => 1, '_created' => true, 'attachments_json' => '[]']);
    }
    public function beginAttempt(...$args): object { return (object) ['id' => 1]; }
    public function finishAttempt(...$args): void {}
}
class ArticleMailPipelineBoundary
{
    public static array $rendered = [];
    protected function _renderNotification($subject, $body, $values, $event, $tag): object
    {
        self::$rendered[] = compact('values', 'tag');
        return (object) ['subject' => $values['event_title'], 'body' => $values['event_description'],
            'htmlbody' => '', 'fallback_reason' => '', 'template_id' => 'fixture'];
    }
    protected function _recipientBecause(...$args): string { return ''; }
    protected function _ticketAttachments(...$args): array { return []; }
    protected function _send(...$args): bool { return true; }
}
eval('class ArticleMailPipeline extends ArticleMailPipelineBoundary {'
    . articleMailMethod($mailer, '_deliverPersistedNotification')
    . 'public function deliver($data): bool { return $this->_deliverPersistedNotification($data, "fixture@example.invalid", "user"); }}');

$db = Factory::$db = new ArticleMailDatabase(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'qa_']);
foreach ([
    'CREATE TABLE qa_jem_events (id INTEGER, title TEXT, alias TEXT, article_id INTEGER, attribs TEXT, introtext TEXT, fulltext TEXT, datimage TEXT, parent_event_id INTEGER, access INTEGER)',
    'CREATE TABLE qa_content (id INTEGER, title TEXT, alias TEXT, introtext TEXT, fulltext TEXT, catid INTEGER, metakey TEXT, metadesc TEXT, metadata TEXT, images TEXT, language TEXT, created_by INTEGER, state INTEGER, access INTEGER, publish_up TEXT, publish_down TEXT)',
    'CREATE TABLE qa_categories (id INTEGER, extension TEXT, published INTEGER, access INTEGER)',
    'CREATE TABLE qa_associations (id INTEGER, key TEXT, context TEXT)',
    'CREATE TABLE qa_jem_categories (id INTEGER, published INTEGER, access INTEGER)',
    'CREATE TABLE qa_jem_cats_event_relations (itemid INTEGER, catid INTEGER)',
] as $sql) { $db->setQuery($sql)->execute(); }

$results = [];
$cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
foreach ($cases as $case) {
    foreach (['jem_events', 'content', 'associations', 'categories', 'jem_categories', 'jem_cats_event_relations'] as $table) {
        $db->setQuery('DELETE FROM qa_' . $table)->execute();
    }
    Factory::$senderLanguage = $case['sender'] ?? 'en-GB';
    Factory::$userLevels = $case['levels'] ?? [1];
    Factory::$guestLevels = $case['guest_levels'] ?? [1];
    Factory::$loadedUsers = [];
    JemHelper::$settings = new Registry(($case['settings'] ?? []) + ['event_article_content_language_fallback' => $case['fallback'] ?? 'article']);
    $category = (object) ['id' => 1, 'extension' => 'com_content', 'published' => $case['category_published'] ?? 1, 'access' => $case['category_access'] ?? 1];
    $db->insertObject('#__categories', $category);
    $jemCategory = (object) ['id' => 1, 'published' => 1, 'access' => $case['parent_category_access'] ?? 1];
    $db->insertObject('#__jem_categories', $jemCategory);
    foreach ([1, 3] as $id) {
        $event = (object) ['id' => $id, 'title' => $id === 1 ? 'Native event' : 'Native programme',
            'alias' => 'native', 'article_id' => $case['linked'] ?? $id,
            'attribs' => json_encode(['article_usage' => $case['usage'] ?? 'content']),
            'introtext' => 'Native intro', 'fulltext' => ' Native full', 'datimage' => '',
            'parent_event_id' => $id === 1 && !empty($case['parent']) ? 3 : 0,
            'access' => $id === 3 ? ($case['parent_access'] ?? 1) : 1];
        $db->insertObject('#__jem_events', $event);
        $relation = (object) ['itemid' => $id, 'catid' => 1];
        $db->insertObject('#__jem_cats_event_relations', $relation);
        foreach (['en-GB' => 0, 'nl-NL' => 1] as $tag => $offset) {
            $articleId = $id + $offset;
            $article = (object) ['id' => $articleId, 'title' => $tag . ($id === 1 ? ' title' : ' programme'),
                'alias' => $tag, 'introtext' => $case['article_intro'] ?? $tag . ' intro', 'fulltext' => ' full', 'catid' => 1,
                'metakey' => '', 'metadesc' => '', 'metadata' => '{}', 'images' => '{}', 'language' => $tag,
                'created_by' => 1, 'state' => ($case['published'] ?? 1) && ($offset === 0 || ($case['translation'] ?? true)) ? 1 : 0,
                'access' => $case['article_access'] ?? 1, 'publish_up' => $case['publish_up'] ?? null,
                'publish_down' => $case['publish_down'] ?? null];
            $db->insertObject('#__content', $article);
            $association = (object) ['id' => $articleId, 'key' => 'pair' . $id, 'context' => 'com_content.item'];
            $db->insertObject('#__associations', $association);
        }
    }
    $values = $case['values'] ?? ['event_title' => 'Sender title', 'event_description' => 'Sender description', 'places' => 2, 'event_url' => '', 'reservation_url' => '', 'comment' => 'Unchanged'];
    $user = !empty($case['guest']) ? null : (object) ['id' => 17, 'name' => 'Fixture'];
    $outputs = [];
    foreach (($case['languages'] ?? ['nl-NL']) as $language) {
        $outputs[] = JemNotificationTemplateService::localiseEventValues($values, $case['event_id'] ?? 1, $language, $user);
    }
    $result = ['outputs' => $outputs, 'input' => $values, 'loaded_users' => Factory::$loadedUsers, 'sender' => Factory::$senderLanguage];
    if (!empty($case['producer'])) {
        $producer = $case['producer'];
        $source = $producer === 'createReminder'
            ? file_get_contents(JEM_TEST_ROOT . '/site/classes/reminderservice.class.php') : $mailer;
        $code = articleMailMethod($source, $producer);
        preg_match_all('/\$(?:values|sessionValues) = JemNotificationTemplateService::localiseEventValues\(.*?\);/s', $code, $calls);
        $language = $resolved = (object) ['user' => $user, 'resolved' => 'nl-NL'];
        $recipientUser = $user;
        $row = (object) ['event' => 1];
        $date = $item = (object) ['id' => 1, 'title' => 'Unresolved title'];
        $registration = (object) ['event_id' => 1];
        $spec = (object) ['values' => $values, 'event_id' => 1];
        foreach ($calls[0] as $call) { eval($call); }
        $result['producer'] = ['calls' => count($calls[0]), 'values' => $values, 'session' => $sessionValues ?? null];
        unset($sessionValues);
    }
    if (!empty($case['pipeline'])) {
        JemNotificationService::$resolved = (object) ['user' => $user, 'resolved' => 'nl-NL', 'requested' => 'nl-NL', 'source' => 'user_profile', 'fallback_reason' => ''];
        JemNotificationService::$snapshots = [];
        ArticleMailPipelineBoundary::$rendered = [];
        $spec = (object) ['values' => $values, 'event_id' => 1, 'recipient_user_id' => 17, 'registration_id' => 7,
            'registration_reference' => 'fixture', 'revision' => 2, 'subject_key' => 'fixture', 'body_key' => 'fixture',
            'notification_type' => 'registration', 'source' => 'test', 'created_by' => 9, 'resend_of' => 0];
        $result['delivered'] = (new ArticleMailPipeline())->deliver((object) ['notification' => $spec]);
        $result['snapshot'] = JemNotificationService::$snapshots[0];
        $result['shared_after'] = $spec->values;
    }
    $results[] = $result;
}
echo json_encode($results, JSON_THROW_ON_ERROR);
