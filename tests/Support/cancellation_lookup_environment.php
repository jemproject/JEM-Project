<?php

declare(strict_types=1);

namespace Joomla\CMS {
    class Factory
    {
        public static $database;
        public static $application;

        /** @param string $value Date input. @return \DateTimeImmutable Isolated UTC clock. */
        public static function getDate($value = 'now'): \DateTimeImmutable
        {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        }

        public static function getContainer(): object
        {
            return new class {
                public function get(string $name): object
                {
                    return Factory::$database;
                }
            };
        }

        public static function getApplication(...$arguments): object
        {
            return self::$application;
        }
    }
}

namespace Joomla\CMS\MVC\Model {
    class ItemModel
    {
        protected $_db;
        private string $error = '';

        public function setError($error): void
        {
            $this->error = (string) $error;
        }

        public function getError(): string
        {
            return $this->error;
        }

        public function getState($key, $default = null)
        {
            return $default;
        }
    }
}

namespace Joomla\CMS\Language {
    class Text
    {
        public static function plural($key, ...$values): string
        {
            return $key . implode(',', $values);
        }

        public static function sprintf($key, ...$values): string
        {
            return $key . implode(',', $values);
        }

        public static function _($key): string
        {
            return $key;
        }
    }
}

namespace Joomla\CMS\Filter {
    class OutputFilter
    {
        public static function cleanText($text): string
        {
            return strip_tags((string) $text);
        }
    }
}

namespace {
    class CancellationValues
    {
        public $post;

        public function __construct(public array $values = [])
        {
            $this->post = $this;
        }

        public function get($name, $default = null, ...$arguments)
        {
            return $this->values[$name] ?? $default;
        }

        /** @param string $name Input key. @return bool Match Joomla input presence semantics. */
        public function exists($name): bool
        {
            return array_key_exists($name, $this->values);
        }

        public function getInt($name, $default = 0): int
        {
            return (int) $this->get($name, $default);
        }

        public function getString($name, $default = ''): string
        {
            return (string) $this->get($name, $default);
        }

        public function getAuthorisedViewLevels(): array
        {
            return [1, 2];
        }
    }

    class CancellationApplication
    {
        public array $messages = [];

        public function __construct(public CancellationValues $input)
        {
        }

        public function get($key, $default = null)
        {
            return $key === 'secret' ? 'test-only-cancellation-secret' : $default;
        }

        public function getIdentity(): object
        {
            return (object) JemFactory::$user->values;
        }

        public function enqueueMessage($message, $type): void
        {
            $this->messages[] = [$message, $type];
        }

        public function getLanguage(): object
        {
            return new class {
                public function getTag(): string
                {
                    return 'en-GB';
                }
            };
        }
    }

    class JemFactory
    {
        public static $user;

        public static function getUser(): object
        {
            return self::$user;
        }
    }

    class JemHelper
    {
        public static bool $cancellationOpen = true;
        public static array $settings = ['showfroregistra' => 1, 'regallowinvitation' => 0];

        public static function config(): object
        {
            return (object) self::$settings;
        }

        public static function globalattribs(): object
        {
            return new CancellationValues();
        }

        public static function isContactComponentEnabled(): bool
        {
            return false;
        }

        public static function isEventPublishedNow($event): bool
        {
            return JemRegistrationAccessPolicy::reservationEventMessage((object) [
                'published' => $event->published ?? 0,
                'publish_up' => $event->publish_up ?? null,
                'publish_down' => $event->publish_down ?? null,
            ]) === '';
        }

        public static function getEventTimeZoneName($event): string
        {
            return $event['timezone'] ?? 'UTC';
        }

        public static function isEventRegistrationOpen($event): bool
        {
            if (isset($event->testNow)) {
                return JemRegistrationAccessPolicy::registrationWindowState(
                    (int) $event->registra,
                    strtotime($event->dates . ' 17:00:00 UTC'),
                    strtotime($event->registra_from . ' UTC'),
                    strtotime($event->registra_until . ' UTC'),
                    $event->testNow
                ) === 'open';
            }
            return !empty($event->registration_open);
        }

        public static function isEventUnregistrationOpen($event): bool
        {
            return self::$cancellationOpen;
        }

        public static function getStoredIP(): string
        {
            return '';
        }
    }

    require_once JEM_TEST_ROOT . '/site/classes/ageaccess.class.php';

    class JemLog
    {
        public static array $entries = [];
        public static bool $fail = false;

        public static function error($code, $message, $context): void
        {
            if (self::$fail) {
                throw new RuntimeException('Log unavailable');
            }
            self::$entries[] = [$code, $message, $context];
        }
    }

    class CancellationQuery
    {
        public array $parts = [];

        public function __call($name, $arguments): self
        {
            $this->parts[] = [$name, $arguments];

            return $this;
        }

        public function __toString(): string
        {
            return json_encode($this->parts);
        }
    }

    class CancellationDatabase
    {
        public array $events = [];
        public array $registrations = [];
        public string $failureStage = '';
        public int $failureEvent = 0;
        public int $registrationFailureEvent = 0;
        public $query;

        public function getQuery($new = false): object
        {
            if ($this->failureStage === 'query') {
                throw new RuntimeException('Sensitive SQL query details', 1146);
            }

            return new CancellationQuery();
        }

        public function quoteName($name, $alias = null): string
        {
            return $name . ($alias ? ' AS ' . $alias : '');
        }

        public function quote($value): string
        {
            return "'" . $value . "'";
        }

        public function setQuery($query, ...$arguments): self
        {
            $this->query = $query;
            if (is_string($query) && $this->failureStage === 'registration_prepare') {
                throw new RuntimeException('Sensitive registration preparation details', 1054);
            }
            if ($this->failureStage === 'prepare') {
                throw new RuntimeException('Sensitive SQL preparation details', 1054);
            }

            return $this;
        }

        public function loadResult(): int
        {
            return 0;
        }

        public function loadObjectList($key = ''): array
        {
            // These model fixtures have no recorded payments or admissions. Run the real guard.
            if (str_contains((string) $this->query, '#__jem_ticket_operations')) {
                return [];
            }
            if (str_contains((string) $this->query, 'event_age_minimum')) {
                if ($this->failureStage === 'age_query') {
                    throw new RuntimeException('Sensitive age query details', 1054);
                }
                $rows = array();
                foreach ($this->events as $id => $event) {
                    $rows[$id] = clone $event;
                    $reg = $this->registrations[$id] ?? null;
                    $rows[$id]->registration_status = $reg && (int) $reg->uid === (int) JemFactory::$user->get('id')
                        ? $reg->status : null;
                }
                return $rows;
            }
            throw new RuntimeException('Sensitive series query details', 1054);
        }

        public function loadObject()
        {
            if (is_string($this->query)) {
                preg_match("/event = '(\d+)'/", $this->query, $match);
                $eventId = (int) ($match[1] ?? 0);
                if ($this->failureStage === 'registration_execute' || $eventId === $this->registrationFailureEvent) {
                    throw new RuntimeException('Sensitive registration execution details', 1146);
                }

                return isset($this->registrations[$eventId]) ? clone $this->registrations[$eventId] : null;
            }
            preg_match('/e.id = (\d+)/', (string) $this->query, $eventMatch);
            preg_match('/r.uid = (\d+)/', (string) $this->query, $userMatch);
            $eventId = (int) ($eventMatch[1] ?? 0);
            $userId = (int) ($userMatch[1] ?? 0);
            if ($this->failureStage === 'execute' || $eventId === $this->failureEvent) {
                throw new RuntimeException('Sensitive SQL execution details', 1146);
            }
            if ($userId !== 42 || !isset($this->registrations[$eventId], $this->events[$eventId])) {
                return null;
            }

            return clone $this->events[$eventId];
        }
    }

    class JemRegistrationService
    {
        public const CHANGE_UNAVAILABLE = 'registration_change_unavailable';
        public static ?string $failure = null;
        public static array $writes = [];
        public static array $writeOptions = [];
        public static array $capacities = [];

        public function capacityOptions($eventId, $registerId = 0): object
        {
            return (object) ['current' => self::$capacities[$eventId] ?? [], 'options' => []];
        }

        public function __construct($database)
        {
        }

        /** @param object $row Single proposed row. @param array $options Writer options. @return object Stored result. */
        public function save(object $row, array $options): object
        {
            return $this->saveMany([$row], $options)[0];
        }

        public function saveMany(array $rows, array $options): array
        {
            if (self::$failure !== null) {
                throw new RuntimeException(self::$failure);
            }
            self::$writes[] = $rows;
            self::$writeOptions[] = $options;

            return array_map(static function ($row) {
                $stored = clone $row;
                $stored->id = $stored->id ?? 1000 + $stored->event;
                \Joomla\CMS\Factory::$database->registrations[$stored->event] = $stored;

                return (object) ['after' => $stored];
            }, $rows);
        }
    }

    require_once JEM_TEST_ROOT . '/site/classes/registrationaccesspolicy.class.php';
    require_once JEM_TEST_ROOT . '/site/classes/registrationtransition.class.php';
    require_once JEM_TEST_ROOT . '/site/classes/registrationquantity.class.php';
    // Expose the checkout through Joomla's installation-shaped include paths, without loading an installed copy.
    require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
    if (!in_array('jemrecurrence', stream_get_wrappers(), true)) {
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
    }
    if (!defined('JPATH_SITE')) {
        define('JPATH_SITE', 'jemrecurrence://site');
    }
    require_once JEM_TEST_ROOT . '/site/models/event.php';

    class CancellationEventModel extends JemModelEvent
    {
        public bool $visible = true;
        public bool $realSeriesLoader = false;
        public bool $realRegistrationLoader = false;
        public array $series = [];

        public function __construct()
        {
            $this->_db = \Joomla\CMS\Factory::$database;
        }

        public function getItem($pk = null)
        {
            return $this->visible && isset($this->_db->events[$pk])
                ? clone $this->_db->events[$pk]
                : false;
        }

        public function getUserRegistration($eventId = null, $userid = 0, $failOnQueryError = false)
        {
            if ($this->realRegistrationLoader) {
                return parent::getUserRegistration($eventId, $userid, $failOnQueryError);
            }
            $userid = $userid ?: JemFactory::$user->get('id');

            return $userid === 42 ? ($this->_db->registrations[$eventId] ?? false) : false;
        }

        public function getListRecurrenceEventsbyId($id, $pk, $datetimeFrom, $iduser = null, $status = null, $failOnQueryError = false)
        {
            if ($this->realSeriesLoader) {
                return parent::getListRecurrenceEventsbyId($id, $pk, $datetimeFrom, $iduser, $status, $failOnQueryError);
            }

            return $this->series;
        }

        public function lookup(int $eventId, int $userId)
        {
            return $this->getOwnedCancellationEvent($eventId, $userId);
        }

        public function storeHiddenCancellation(&$error)
        {
            return $this->_doRegister(15, 42, '', -1, 0, '', $error, 91);
        }
    }
}
