<?php
/** Isolated SQL and application boundaries; no installed site data or mail transport. */
declare(strict_types=1);

namespace Joomla\CMS {
    final class Factory
    {
        public static $db;
        public static array $messages = [];

        /** @return object Container exposing only the disposable database. */
        public static function getContainer(): object
        {
            return new class {
                public function get($name) { return Factory::$db; }
            };
        }

        /** @return object Actor and message queue for authorised management view snippets. */
        public static function getApplication(): object
        {
            return new class {
                public function getIdentity() { return (object) ['id' => 100]; }
                public function enqueueMessage($message, $type) { Factory::$messages[] = [$message, $type]; }
            };
        }
    }
}

namespace Joomla\CMS\Language {
    final class Text
    {
        public static array $strings = [];
        public static function _($key) { return self::$strings[$key] ?? $key; }
    }
}

namespace {
    /** PDO SQLite implementation of the Joomla SQL builder; locking/concurrency is not simulated. */
    final class WaitingCapacityDriver extends \Joomla\Database\Sqlite\SqliteDriver
    {
        public static function isSupported() { return extension_loaded('pdo_sqlite'); }
        public function escape($text, $extra = false) { return substr($this->getConnection()->quote((string) $text), 1, -1); }
        public function setQuery($query, $offset = 0, $limit = 0)
        {
            return parent::setQuery(is_string($query) ? preg_replace('/ FOR UPDATE$/', '', $query) : $query, $offset, $limit);
        }
    }

    final class JemHelper
    {
        /** @param object $event Open-date fixture. @return string Open window for capacity-only tests. */
        public static function getEventRegistrationWindowState(object $event): string { return 'open'; }
        public static function config() { return (object) ['showfroregistra' => 1, 'waitinglist_strategy' => 'strict', 'waitinglist_automatic' => 1]; }
    }

    require_once JEM_TEST_ROOT . '/site/classes/waitinglistpromotion.class.php';
}
