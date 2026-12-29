<?php
declare(strict_types=1);

namespace Joomla\CMS {
    /** Only the application, configuration and cache boundaries are replaced. */
    final class Factory
    {
        public static $db;
        public static string $offset = 'UTC';

        /** @return object Container for the in-memory database. */
        public static function getContainer(): object
        {
            return new class {
                /** @param string $name Service name. @return object Isolated database service. */
                public function get($name)
                {
                    return Factory::$db;
                }
            };
        }

        /** @return object Fixed operator identity; no installed site session is read. */
        public static function getApplication(): object
        {
            return new class {
                /** @return object Fixed test operator. */
                public function getIdentity()
                {
                    return (object) ['id' => 100];
                }
            };
        }

        /** @return object Joomla timezone configuration for each scenario. */
        public static function getConfig(): object
        {
            return new class {
                /** @param string $name Setting. @param mixed $default Fallback. @return mixed Value. */
                public function get($name, $default = null)
                {
                    return $name === 'offset' ? Factory::$offset : $default;
                }
            };
        }

        /** @param string $name Cache group. @return object No-op cache, without installed-site side effects. */
        public static function getCache($name): object
        {
            return new class {
                /** @return void Never clear the installed site's cache. */
                public function clean(): void
                {
                }
            };
        }
    }
}

namespace Joomla\CMS\Plugin {
    final class PluginHelper
    {
        /** @param mixed ...$args Plugin filters. @return void Do not load or send external notifications. */
        public static function importPlugin(...$args): void
        {
        }
    }
}

namespace {
    /** Real SQL in memory; FOR UPDATE is omitted, so these tests do not claim concurrency coverage. */
    final class WaitingStartDriver extends \Joomla\Database\Sqlite\SqliteDriver
    {
        /** @return bool Whether the disposable driver is available. */
        public static function isSupported()
        {
            return extension_loaded('pdo_sqlite');
        }

        /** @param string $text SQL value. @param bool $extra Unused flag. @return string Escaped value. */
        public function escape($text, $extra = false)
        {
            return substr($this->getConnection()->quote((string) $text), 1, -1);
        }

        /** @param mixed $query SQL. @param int $offset Offset. @param int $limit Limit. @return self Driver. */
        public function setQuery($query, $offset = 0, $limit = 0)
        {
            return parent::setQuery(is_string($query) ? preg_replace('/ FOR UPDATE$/', '', $query) : $query, $offset, $limit);
        }
    }

    final class JemFactory
    {
        public static array $notifications = [];

        /** @return object Record actual service dispatches without invoking SMTP or action-log plugins. */
        public static function getDispatcher(): object
        {
            return new class {
                /** @param string $name Plugin event. @param array $args Payload. @return array No handlers. */
                public function triggerEvent($name, $args)
                {
                    JemFactory::$notifications[] = [$name, $args];
                    return [];
                }
            };
        }
    }

    final class JemRegistrationIdentity
    {
        /** @return string Fixed audit reference for the isolated promotion. */
        public static function generateOperationReference(): string
        {
            return 'waiting-start-test';
        }
    }

    /** 5.1 storage boundary only: the promotion service and its price-selection policy are real source. */
    final class JemRegistrationService
    {
        /** @param object $db Disposable database used for registration writes. */
        public function __construct(private $db)
        {
        }

        /**
         * Persist the selected row without bootstrapping the separate ticketing pipeline.
         * @param object $before Stored row.
         * @param object $after Promoted row.
         * @param array $options Actor and source for the actual transition.
         * @return object Stored row and transition.
         */
        public function saveLocked($before, $after, $options): object
        {
            $this->db->updateObject('#__jem_register', $after, 'id');
            return (object) ['changed' => true, 'after' => $after,
                'transition' => JemRegistrationTransition::create($before, $after, $options['actorId'], $options['source'])];
        }
    }

    /**
     * @param string $source Checkout source, never untrusted input.
     * @param string $name Method to execute without unrelated installed-site dependencies.
     * @return string Original method body and declaration.
     */
    function waitingStartSourceMethod(string $source, string $name): string
    {
        if (!preg_match('/    (?:static public|public static|public|private) function ' . $name . '\(.*?^    }/ms', $source, $match)) {
            throw new RuntimeException('Missing production method: ' . $name);
        }
        return $match[0];
    }

    // Execute the current date/time helpers, including their actual venue lookup and UTC precedence.
    $source = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
    require_once JEM_TEST_ROOT . '/site/classes/eventschedule.class.php';
    $methods = [];
    foreach (['getEventRegistrationWindowState', 'getEventStartTimestamp', 'isValidDate', 'setEventUtcDates', 'getUtcTimestamp', 'getEventTimeZoneName', 'isValidTimeZone', 'getJoomlaTimeZoneName'] as $name) {
        $methods[] = waitingStartSourceMethod($source, $name);
    }
    eval('use Joomla\\CMS\\Factory; class JemHelper { public static $settings; public static function config() { return self::$settings; }'
        . implode("\n", $methods) . '}');
    if (is_file(JEM_TEST_ROOT . '/site/classes/pricedregistration.class.php')) {
        $source = file_get_contents(JEM_TEST_ROOT . '/site/classes/pricedregistration.class.php');
        eval('class JemPricedRegistrationService { public function __construct(private $db) {}'
            . waitingStartSourceMethod($source, 'selectPromotableLocked')
            . waitingStartSourceMethod($source, 'loadCapacitiesLocked') . '}');
    }
    require_once JEM_TEST_ROOT . '/site/classes/waitinglistpromotion.class.php';
}
