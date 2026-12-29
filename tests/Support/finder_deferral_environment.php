<?php

declare(strict_types=1);

namespace Joomla\CMS {
    final class Factory
    {
        public static array $messages = [];
        public static bool $failWarning = false;
        public static array $refreshes = [];

        /** @return object Recording application; global plugin replay is forbidden. */
        public static function getApplication(): object
        {
            return new class {
                public function bootPlugin(string $name, string $type): object
                {
                    if ($type !== 'finder' || $name !== 'jem') {
                        throw new \LogicException('Unexpected plugin');
                    }

                    return new class {
                        public function refreshRecords(string $context, array $ids): void
                        {
                            Factory::$refreshes[] = [$context, $ids];
                        }
                    };
                }

                /** @return void Record a user warning or simulate a notification failure. */
                public function enqueueMessage($message, $type): void
                {
                    if (Factory::$failWarning) {
                        throw new \RuntimeException('Warning unavailable');
                    }
                    Factory::$messages[] = [$message, $type];
                }

                /** @return never Fail if deferred work redispatches all plugins. */
                public function triggerEvent(...$args): never
                {
                    throw new \LogicException('Unexpected global plugin replay');
                }
            };
        }
    }
}

namespace Joomla\CMS\Plugin {
    final class PluginHelper
    {
        public static bool $enabled = true;

        public static function isEnabled(string $type, string $name): bool
        {
            return self::$enabled && $type === 'finder' && $name === 'jem';
        }
    }
}

namespace Joomla\CMS\Language {
    final class Text
    {
        /** @return string Untranslated key for warning assertions. */
        public static function _($key): string
        {
            return $key;
        }
    }
}

namespace Joomla\CMS\Log {
    final class Log
    {
        public const ERROR = 8;
        public static array $entries = [];
        public static bool $fail = false;

        /** @return void Record a log entry or simulate logging failure. */
        public static function add($message, $level, $category): void
        {
            if (self::$fail) {
                throw new \RuntimeException('Log unavailable');
            }
            self::$entries[] = [$message, $level, $category];
        }
    }
}

namespace Joomla\Component\Finder\Administrator\Indexer {
    /** Substitute only Finder's database operations; execute the real JEM plugin. */
    class Adapter
    {
        protected $old_access;
        protected $old_cataccess;
        public static array $calls = [];
        public static array $storedAccess = [];
        public static ?\Closure $indexCallback = null;

        /** @return void Supply the pre-save access level to the real before-save handler. */
        protected function checkItemAccess($row): void
        {
            $this->old_access = self::$storedAccess[(int) $row->id] ?? 1;
        }

        /** @return void Record indexing and optionally execute a native SQL probe. */
        protected function reindex($id): void
        {
            self::$calls[] = ['index', (int) $id];
            if (self::$indexCallback !== null) {
                (self::$indexCallback)((int) $id);
            }
        }
    }
}

namespace {
    require_once JEM_TEST_ROOT . '/plugins/plg_finder_jem/jem.php';

    final class FinderDeferralPluginProbe extends plgFinderJEM
    {
        /** No related events in these transaction fixtures. */
        protected function dependentEvents(array $ids): array
        {
            return [];
        }

        /** Record link invalidation before deferred indexing. */
        protected function invalidateLinks(array $ids): void
        {
            self::$calls[] = ['invalidate', $ids];
        }

        /** Record immediate category updates outside event deferral. */
        protected function refreshCategories(array $ids): void
        {
            self::$calls[] = ['category', $ids];
        }

        /** Construct the real plugin without booting Joomla's application container. */
        public function __construct()
        {
        }
    }
}
