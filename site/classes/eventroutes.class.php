<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Router\Route;

require_once __DIR__ . '/gpx.class.php';
require_once __DIR__ . '/featurepolicy.class.php';

/** Event-specific snapshots. Event zero is the editor's personal route library. */
final class JemEventRoutes
{
    public const MAX_ROUTES = 8;

    public const MARKER_SYMBOLS = ['Summit', 'Valley', 'Flag', 'Waypoint', 'Dot', 'Star', 'Number'];
    public const MARKER_SHAPES = ['round', 'rect', 'compact'];

    /** Presentation settings live in the existing route JSON, separate from the GPX source. */
    public static function markerSettings(array $values): array
    {
        $settings = [
            'marker_shape' => in_array($values['marker_shape'] ?? '', self::MARKER_SHAPES, true)
                ? $values['marker_shape'] : 'round',
            'km_colour' => is_string($values['km_colour'] ?? null) && preg_match('/^#[a-f0-9]{6}$/iD', $values['km_colour'])
                ? $values['km_colour'] : '#104581',
            'km_height' => (int) in_array($values['km_height'] ?? 1, [1, '1', true], true),
        ];
        foreach (['peak_icon' => 'Summit', 'valley_icon' => 'Valley', 'km_icon' => 'Flag'] as $field => $default) {
            $settings[$field] = in_array($values[$field] ?? '', self::MARKER_SYMBOLS, true) ? $values[$field] : $default;
        }

        return $settings;
    }

    public static function enabled(): bool
    {
        return JemFeaturePolicy::current()->isAdvanced();
    }

    private static function db(): object
    {
        return Factory::getContainer()->get('DatabaseDriver');
    }

    public static function defaults(): array
    {
        return [
            'visible' => 1, 'ends' => 1, 'meeting' => 1, 'stats' => 1, 'download' => 0,
            'access' => 0, 'download_access' => (int) self::db()->setQuery(
                "SELECT id FROM #__viewlevels WHERE title = 'Registered' OR id = 2 ORDER BY (title = 'Registered') DESC LIMIT 1"
            )->loadResult() ?: -1,
            'colour' => '#1557b0', 'difficulty' => '', 'duration' => '',
        ] + self::markerSettings([]);
    }

    public static function library(): array
    {
        $uid = (int) Factory::getApplication()->getIdentity()->id;

        $items = $uid ? self::db()->setQuery('SELECT id, title, settings FROM #__jem_event_routes WHERE event_id = 0'
            . ' AND created_by = ' . $uid . ' ORDER BY title, id')->loadAssocList() : [];
        foreach ($items as &$item) {
            $item['style'] = self::markerSettings((array) json_decode($item['settings'], true));
            unset($item['settings']);
        }

        return $items;
    }

    public static function editing(int $eventId): array
    {
        if ($eventId < 1) {
            return [];
        }
        $rows = self::db()->setQuery('SELECT id, title, settings FROM #__jem_event_routes WHERE event_id = '
            . $eventId . ' ORDER BY id')->loadAssocList();
        foreach ($rows as &$row) {
            $row += json_decode($row['settings'], true);
            unset($row['settings']);
        }

        return $rows;
    }

    /** Keep only editor fields. Never retain the upload, its temporary path or the original XML. */
    public static function retryChanges(mixed $input): array
    {
        if (!is_string($input) || strlen($input) > self::MAX_ROUTES * JemGpx::MAX_BYTES) {
            return [];
        }
        $changes = json_decode($input, true, 6);
        if (!is_array($changes) || count($changes) > self::MAX_ROUTES * 2) {
            return [];
        }

        $fields = array_flip([
            'id', 'title', 'library', 'remove', 'remove_library', 'archive', 'upload',
            'visible', 'ends', 'meeting', 'stats', 'download', 'access', 'download_access',
            'colour', 'difficulty', 'duration', 'marker_shape', 'km_colour', 'km_height',
            'peak_icon', 'valley_icon', 'km_icon',
        ]);
        $draft = [];
        foreach ($changes as $key => $change) {
            if (!is_numeric($key) || !is_array($change)) {
                continue;
            }
            $row = array_intersect_key($change, $fields);
            if (array_filter($row, 'is_scalar') !== $row || (isset($change['drawing']) && !is_string($change['drawing']))) {
                continue;
            }
            if (!empty($change['drawing'])) {
                $json = $change['drawing'];
                if (!is_string($json) || strlen($json) > JemGpx::MAX_BYTES) {
                    continue;
                }
                $drawing = json_decode($json, true, 8);
                $segments = $drawing['segments'] ?? null;
                $waypoints = $drawing['waypoints'] ?? [];
                if (!is_array($segments) || !$segments || !array_is_list($segments) || count($segments) > JemGpx::MAX_SEGMENTS
                    || !is_array($waypoints) || !array_is_list($waypoints) || count($waypoints) > JemGpx::MAX_WAYPOINTS) {
                    continue;
                }
                // A failed save can leave a segment unfinished. Keep it editable without accepting arbitrary objects.
                $count = 0;
                foreach ([...$segments, $waypoints] as $index => $points) {
                    if (!is_array($points) || !array_is_list($points)) {
                        continue 2;
                    }
                    $marker = $index === count($segments);
                    foreach ($points as $point) {
                        if (++$count > JemGpx::MAX_POINTS || !is_array($point) || !array_is_list($point)
                            || count($point) > ($marker ? 5 : 3) || !is_numeric($point[0] ?? null)
                            || !is_numeric($point[1] ?? null) || !is_numeric($point[$marker ? 3 : 2] ?? 0)
                            || ($marker && (!is_string($point[2] ?? '') || !is_string($point[4] ?? '')))) {
                            continue 3;
                        }
                    }
                }
                $row['drawing'] = json_encode(compact('segments', 'waypoints'));
                unset($row['upload']);
            }
            if (isset($row['id']) && (int) $row['id'] <= 0) {
                continue;
            }
            if ($row) {
                $draft[] = $row;
            }
        }

        return $draft;
    }

    public static function draftForEvent(mixed $draft, int $eventId): array
    {
        return ($draft['event'] ?? null) === $eventId && is_array($draft['changes'] ?? null)
            ? $draft['changes'] : [];
    }

    private static function uploaded(array $file): string
    {
        $tmp = $file['tmp_name'] ?? '';
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)
            || strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'gpx'
            || filesize($tmp) > JemGpx::MAX_BYTES) {
            throw new InvalidArgumentException('COM_JEM_GPX_INVALID');
        }

        return (string) file_get_contents($tmp, false, null, 0, JemGpx::MAX_BYTES + 1);
    }

    private static function source(int $id, int $eventId): object
    {
        $uid = (int) Factory::getApplication()->getIdentity()->id;
        $row = self::db()->setQuery('SELECT original, geometry FROM #__jem_event_routes WHERE id = ' . $id
            . ' AND event_id = ' . $eventId . ($eventId ? '' : ' AND created_by = ' . $uid))->loadObject();
        if (!$uid || !$row) {
            throw new InvalidArgumentException('COM_JEM_GPX_INVALID');
        }

        // Earlier snapshots did not retain waypoint elevation or symbols. Recover those
        // fields from the owner's original on edit without rewriting the uploaded file.
        $geometry = json_decode($row->geometry, true);
        if (!empty($geometry['waypoints']) && max(array_map('count', $geometry['waypoints'])) === 3) {
            $xml = base64_decode($row->original, true);
            if ($xml !== false && (str_contains($xml, 'ele>') || str_contains($xml, 'sym>'))) {
                try {
                    $row->geometry = json_encode(JemGpx::parse($xml), JSON_THROW_ON_ERROR);
                } catch (InvalidArgumentException | JsonException $e) {
                    // A legacy upload can contain unsupported metadata. Keep its saved geometry.
                }
            }
        }

        return $row;
    }

    /** Discard any template or plugin whitespace before XML and JSON responses. */
    private static function startResponse(): void
    {
        while (ob_get_level() > 0) {
            if (!@ob_end_clean()) {
                break;
            }
        }
        JemHelper::setNoStoreHeaders();
    }

    /** Preview uses the same server-side parser as save. Never return the source XML. */
    public static function preview(bool $allowed, int $eventId): void
    {
        $app = Factory::getApplication();
        $input = $app->getInput();
        self::startResponse();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        try {
            if (!$allowed || !self::enabled() || !Session::checkToken('post')) {
                throw new RuntimeException();
            }
            $drawing = $input->post->get('drawing', '', 'raw');
            if (is_string($drawing) && $drawing !== '' && strlen($drawing) <= JemGpx::MAX_BYTES) {
                $xml = JemGpx::encode((array) json_decode($drawing, true, 8, JSON_THROW_ON_ERROR),
                    mb_substr($input->post->getString('title'), 0, 120));
                JemGpx::parse($xml);
                $app->setHeader('Content-Type', 'application/gpx+xml', true);
                $app->sendHeaders();
                echo $xml;
                $app->close();

                return;
            }
            $id = $input->post->getInt('route_id');
            if ($id > 0) {
                $row = self::source($id, $input->post->getInt('library') ? 0 : $eventId);
                $response = $row->geometry;
            } else {
                $xml = self::uploaded($input->files->get('track', [], 'array'));
                $response = json_encode(JemGpx::parse($xml), JSON_THROW_ON_ERROR);
            }
        } catch (Throwable $e) {
            $response = json_encode(['error' => Text::_('COM_JEM_GPX_INVALID')]);
        }
        $app->sendHeaders();
        echo $response;
        $app->close();
    }

    /** Copy stored tracks in order without loading GPX payloads into PHP. */
    private static function copyRoutes(int $sourceId, int $eventId, int $uid): array
    {
        $db = self::db();
        $ids = $db->setQuery('SELECT id FROM #__jem_event_routes WHERE event_id = ' . $sourceId
            . ' ORDER BY id FOR UPDATE')->loadColumn();
        $map = [];
        foreach ($ids as $id) {
            $db->setQuery('INSERT INTO #__jem_event_routes (event_id, created_by, title, settings, geometry, original)'
                . ' SELECT ' . $eventId . ', ' . $uid . ', title, settings, geometry, original'
                . ' FROM #__jem_event_routes WHERE event_id = ' . $sourceId . ' AND id = ' . (int) $id)->execute();
            $map[(int) $id] = (int) $db->insertid();
        }

        return $map;
    }

    /** Apply edits to the new, independently owned routes inside the event transaction. */
    public static function save(int $eventId, array $changes, array $files, int $copySource = 0): void
    {
        $app = Factory::getApplication();
        $uid = (int) $app->getIdentity()->id;
        if ($eventId <= 0 || !$uid || !self::enabled() || count($changes) > self::MAX_ROUTES * 2) {
            throw new InvalidArgumentException(Text::_('COM_JEM_GPX_INVALID'));
        }
        $db = self::db();
        $existing = $db->setQuery('SELECT id FROM #__jem_event_routes WHERE event_id = ' . $eventId . ' FOR UPDATE')->loadColumn();
        if ($copySource > 0) {
            if ($existing || $copySource === $eventId) {
                throw new InvalidArgumentException(Text::_('COM_JEM_GPX_INVALID'));
            }
            $map = self::copyRoutes($copySource, $eventId, $uid);
            $existing = array_values($map);
        }
        $levels = array_map('intval', $db->setQuery('SELECT id FROM #__viewlevels')->loadColumn());
        $processed = [];
        foreach ($changes as $key => $change) {
            if (!is_array($change) || !is_numeric($key)) {
                throw new InvalidArgumentException(Text::_('COM_JEM_GPX_INVALID'));
            }
            $id = (int) ($change['id'] ?? 0);
            if ($copySource > 0 && $id) {
                $id = $map[$id] ?? -1;
            }
            if ($id && (!in_array($id, $existing) || isset($processed[$id]))) {
                throw new InvalidArgumentException(Text::_('COM_JEM_GPX_INVALID'));
            }
            $processed[$id] = true;
            if (!empty($change['remove_library'])) {
                $db->setQuery('DELETE FROM #__jem_event_routes WHERE event_id = 0 AND created_by = '
                    . $uid . ' AND id = ' . (int) $change['remove_library'])->execute();
                continue;
            }
            if (!empty($change['remove'])) {
                $db->setQuery('DELETE FROM #__jem_event_routes WHERE event_id = ' . $eventId . ' AND id = ' . $id)->execute();
                continue;
            }
            $title = mb_substr(trim(strip_tags((string) ($change['title'] ?? ''))), 0, 120);
            $options = self::defaults();
            foreach (['visible', 'meeting', 'stats', 'download', 'ends'] as $name) {
                $options[$name] = (int) !empty($change[$name]);
            }
            foreach (['access', 'download_access'] as $name) {
                $level = (int) ($change[$name] ?? -1);
                if ($name === 'download_access' && $level === -1 && !$options['download']) {
                    continue;
                }
                if (($level !== 0 || $name !== 'access') && !in_array($level, $levels, true)) {
                    throw new InvalidArgumentException(Text::_('COM_JEM_GPX_INVALID'));
                }
                $options[$name] = $level;
            }
            foreach (['difficulty', 'duration'] as $name) {
                $options[$name] = mb_substr(trim(strip_tags((string) ($change[$name] ?? ''))), 0, 60);
            }
            if (!$title) {
                throw new InvalidArgumentException(Text::_('COM_JEM_GPX_TITLE_REQUIRED'));
            }
            if (!preg_match('/^#[a-f0-9]{6}$/iD', (string) ($change['colour'] ?? ''))) {
                throw new InvalidArgumentException(Text::_('COM_JEM_GPX_INVALID'));
            }
            $options['colour'] = $change['colour'];
            $options = self::markerSettings($change) + $options;
            $row = (object) ['id' => $id, 'event_id' => $eventId, 'title' => $title, 'settings' => json_encode($options, JSON_THROW_ON_ERROR)];
            try {
                $xml = null;
                if (!empty($change['drawing'])) {
                    $json = (string) $change['drawing'];
                    if (strlen($json) > JemGpx::MAX_BYTES) {
                        throw new InvalidArgumentException();
                    }
                    $xml = JemGpx::encode((array) json_decode($json, true, 8, JSON_THROW_ON_ERROR), $title);
                } elseif (!empty($change['upload'])) {
                    $xml = self::uploaded($files[$key] ?? []);
                } elseif (!empty($change['library'])) {
                    $source = self::source((int) $change['library'], 0);
                    $row->geometry = $source->geometry;
                    $row->original = $source->original;
                } elseif (!$id) {
                    throw new InvalidArgumentException();
                }
                if ($xml !== null) {
                    $row->geometry = json_encode(JemGpx::parse($xml), JSON_THROW_ON_ERROR);
                    $row->original = base64_encode($xml);
                }
            } catch (InvalidArgumentException | JsonException $e) {
                throw new InvalidArgumentException(Text::_('COM_JEM_GPX_INVALID'), 0, $e);
            }
            if ($id) {
                $db->updateObject('#__jem_event_routes', $row, 'id');
            } else {
                $row->created_by = $uid;
                $db->insertObject('#__jem_event_routes', $row, 'id');
            }
            if (!empty($change['archive'])) {
                $db->setQuery('INSERT INTO #__jem_event_routes (event_id, created_by, title, settings, geometry, original)'
                    . ' SELECT 0, ' . $uid . ', title, settings, geometry, original FROM #__jem_event_routes WHERE id = ' . (int) $row->id)->execute();
            }
        }
        if ((int) $db->setQuery('SELECT COUNT(*) FROM #__jem_event_routes WHERE event_id = ' . $eventId)->loadResult() > self::MAX_ROUTES) {
            throw new InvalidArgumentException(Text::_('COM_JEM_GPX_LIMIT'));
        }
    }

    public static function permitted(array $options, array $levels, bool $download): bool
    {
        return !empty($options['visible']) && (isset($options['access']) && ($options['access'] === 0
            || in_array($options['access'], $levels, true))) && (!$download || (!empty($options['download'])
            && in_array($options['download_access'] ?? -1, $levels, true)));
    }

    /** The event model has already filtered programme children by publication, age and ACL. */
    public static function visible(object $event): array
    {
        if (!self::enabled() || empty($event->id) || !$event->params->get('access-view')) {
            return [];
        }
        $events = [(int) $event->id => ''];
        foreach ($event->child_events ?? [] as $child) {
            $events[(int) $child->id] = $child;
        }
        $levels = array_map('intval', Factory::getApplication()->getIdentity()->getAuthorisedViewLevels());
        $db = self::db();
        $rows = $db->setQuery('SELECT id, event_id, title, settings FROM #__jem_event_routes WHERE event_id IN ('
            . implode(',', array_keys($events)) . ') ORDER BY id')->loadObjectList();
        $result = [];
        foreach ($rows as $row) {
            $options = json_decode($row->settings, true);
            if (!self::permitted($options, $levels, false)) {
                continue;
            }
            $options['url'] = self::permitted($options, $levels, true) ? Route::_(
                'index.php?option=com_jem&task=event.downloadGpx&event_id=' . (int) $row->event_id . '&route_id=' . (int) $row->id, false
            ) : '';
            $child = $events[(int) $row->event_id];
            $options['child'] = $child->title ?? '';
            $options['eventUrl'] = $child ? Route::_(JemHelperRoute::getEventRoute($child->slug), false) : '';
            $options['title'] = $row->title;
            $result[(int) $row->id] = $options;
        }
        if ($result) {
            $db->setQuery('SELECT id, geometry FROM #__jem_event_routes WHERE id IN (' . implode(',', array_keys($result)) . ')');
            foreach ($db->loadObjectList() as $row) {
                $result[$row->id] += json_decode($row->geometry, true);
            }
        }

        return array_values($result);
    }

    public static function download(object $model): void
    {
        $app = Factory::getApplication();
        $input = $app->getInput();
        $id = $input->getInt('event_id');
        $route = $input->getInt('route_id');
        $model->setState('event.id', $id);
        $event = $id > 0 && self::enabled() ? $model->getItem($id) : null;
        $levels = array_map('intval', $app->getIdentity()->getAuthorisedViewLevels());
        $row = $event && (int) $event->id === $id && $event->params->get('access-view')
            ? self::db()->setQuery('SELECT settings, original FROM #__jem_event_routes WHERE id = ' . $route
                . ' AND event_id = ' . $id)->loadObject() : null;
        if (!$row || !self::permitted(json_decode($row->settings, true), $levels, true)) {
            throw new RuntimeException(Text::_('JERROR_PAGE_NOT_FOUND'), 404);
        }

        self::startResponse();
        $app->setHeader('Content-Type', 'application/gpx+xml', true);
        $app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $app->setHeader('Content-Disposition', 'attachment; filename="jem-event-' . $id . '-route-' . $route . '.gpx"', true);
        $app->sendHeaders();
        echo base64_decode($row->original, true);
        $app->close();
    }
}
