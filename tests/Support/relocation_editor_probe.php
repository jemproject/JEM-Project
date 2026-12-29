<?php
/** Render the real editor partial for isolated browser interaction tests. */
namespace Joomla\CMS\Language {
    final class Text {
        public static function _($key) { static $labels; $labels ??= parse_ini_file($GLOBALS['root'] . '/admin/language/en-GB/com_jem.ini'); return $labels[$key] ?? $key; }
    }
}
namespace Joomla\CMS {
    final class Factory {
        public static function getContainer() { return new class { public function get($id) { return new class { public function setQuery($sql) { return $this; } public function loadResult() { return 1; }
            public function loadColumn(): array { return [1]; }
            public function loadObject(): object { return (object) ['id' => 7, 'venue_snapshot' => '{}']; } }; } }; }
        public static function getApplication() { return new class { public function isClient($client) { return $client === "administrator"; } public function getIdentity() { return new class { public int $id = 1; public function authorise($permission, $asset) { return true; } }; } }; }
    }
}
namespace {
    define('_JEXEC', 1);
    define('JPATH_SITE', (string) getenv('JEM_TEST_JOOMLA_ROOT'));
    $GLOBALS['root'] = $argv[1];
    final class JemHelperBackend { public static function canManage($permission) { return true; } }
    $view = new class {
        public object $row;
        public object $capacity;
        public bool $commerceReadOnly = false;
        public function render() {
            $this->row = (object) ['id' => 41, 'event' => 7, 'status' => 1, 'waiting' => 0, 'revision' => 1];
            $this->capacity = (object) ['enabled' => true, 'options' => []];
            require $GLOBALS['root'] . '/admin/views/attendee/tmpl/relocation.php';
        }
    };
    $view->render();
}
