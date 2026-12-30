<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Registry\Registry;

/** The original attachment and its download permissions belong to the series root. */
final class JemSeriesAttachments
{
    private const EXCLUSIONS = 'series_attachment_exclusions';

    public static function forDisplay(object $event): array
    {
        $own = JemAttachment::getAttachments('event' . (int) $event->did, false) ?: [];

        return array_merge(self::inherited($event, false), $own);
    }

    /** Only local files may be renamed, reordered or deleted from the occurrence editor. */
    public static function inherited(object $event, bool $editing): array
    {
        $id = (int) ($event->id ?? 0);
        $rootId = (int) ($event->recurrence_first_id ?? 0);
        $seriesId = (int) ($event->series_id ?? 0);
        if (!$id || (!$rootId && !$seriesId) || empty($event->inherit)) {
            return [];
        }

        if ($seriesId) {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $rootId = (int) $db->setQuery('SELECT root_event_id FROM #__jem_event_series WHERE id = ' . $seriesId)
                ->loadResult();
        }
        if (!$rootId || $rootId === $id) {
            return [];
        }

        $files = JemAttachment::getAttachments('event' . $rootId, false);
        if (!$files || !self::canReadRoot($rootId, $editing)) {
            return [];
        }

        $excluded = self::exclusions($event);
        $rows = [];
        foreach ($files as $file) {
            $file->excluded = in_array(self::key($file), $excluded, true);
            if ($editing || !$file->excluded) {
                $rows[] = $file;
            }
        }

        return $rows;
    }

    private static function canReadRoot(int $rootId, bool $editing): bool
    {
        if (!$editing) {
            return JemAttachment::canViewEvent($rootId);
        }

        // The frontend editor loads the administrator model under the same name as the site model.
        if (Factory::getApplication()->isClient('administrator')) {
            return JemHelperBackend::canAccessAttachment('event' . $rootId, 'edit');
        }

        require_once __DIR__ . '/frontendaccess.class.php';
        $db = Factory::getContainer()->get('DatabaseDriver');
        $root = $db->setQuery('SELECT id, created_by, access FROM #__jem_events WHERE id = ' . $rootId)->loadObject();

        return $root && JemFrontendAccess::canEdit(JemFactory::getUser(), 'event', $root);
    }

    /** A replacement uploaded with the same filename keeps the local exception. */
    private static function key(object $file): string
    {
        return hash('sha256', $file->object . '/' . $file->file);
    }

    private static function exclusions(object $event): array
    {
        return (array) (new Registry($event->attribs ?? []))->get(self::EXCLUSIONS, []);
    }

    /** Only change choices actually shown for this occurrence. Preserve hidden and omitted fields. */
    public static function apply(array &$attribs, ?object $stored, array $choices): void
    {
        unset($attribs[self::EXCLUSIONS]);
        if (!$stored || empty($stored->id) || (empty($stored->recurrence_first_id) && empty($stored->series_id))) {
            return;
        }

        $excluded = self::exclusions($stored);
        if ($choices) {
            foreach (self::inherited($stored, true) as $file) {
                $choice = $choices[(int) $file->id] ?? null;
                if ($choice === '0' && !$file->excluded) {
                    $excluded[] = self::key($file);
                } elseif ($choice === '1' && $file->excluded) {
                    $excluded = array_diff($excluded, [self::key($file)]);
                }
            }
        }
        if ($excluded) {
            $attribs[self::EXCLUSIONS] = array_values($excluded);
        }
    }
}
