<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;

require_once __DIR__ . '/importsecurity.php';

/**
 * Apply the same Special Day rules to the preview, the remapped rows and both CSV forms.
 */
final class JemSpecialDayImport
{
    public const FIELDS = [
        'id', 'title', 'alias', 'day_type_id', 'day_type', 'start_date', 'end_date', 'weekdays',
        'country', 'region', 'city', 'description', 'article_id', 'url', 'show_dates', 'published',
        'access', 'ordering',
    ];

    private const ALIASES = [
        'name' => 'title',
        'summary' => 'title',
        'type' => 'day_type',
        'typeid' => 'day_type_id',
        'type_id' => 'day_type_id',
        'daytypeid' => 'day_type_id',
        'day_type_id' => 'day_type_id',
        'daytype' => 'day_type',
        'day_type' => 'day_type',
        'start' => 'start_date',
        'startdate' => 'start_date',
        'start_date' => 'start_date',
        'date' => 'start_date',
        'dtstart' => 'start_date',
        'end' => 'end_date',
        'enddate' => 'end_date',
        'end_date' => 'end_date',
        'dtend' => 'end_date',
        'weekday' => 'weekdays',
        'weekdays' => 'weekdays',
        'desc' => 'description',
        'text' => 'description',
        'description' => 'description',
        'showdays' => 'show_dates',
        'show_days' => 'show_dates',
        'showdates' => 'show_dates',
        'show_dates' => 'show_dates',
        'listdays' => 'show_dates',
        'list_days' => 'show_dates',
        'listdates' => 'show_dates',
        'list_dates' => 'show_dates',
        'accesslevel' => 'access',
        'access_level' => 'access',
        'viewlevel' => 'access',
        'view_level' => 'access',
    ];

    public static function header(array $header, array $mapping = []): array
    {
        $fields = [];
        foreach ($header as $column) {
            $key = strtolower(trim((string) $column));
            $key = trim(preg_replace('/[^a-z0-9_]+/', '_', $key), '_');
            $field = $mapping[$column] ?? self::ALIASES[$key] ?? $key;
            $fields[] = in_array($field, self::FIELDS, true) ? $field : null;
        }

        return array_filter($fields) ? $fields : [];
    }

    public static function prepare(array $data, array $options, int $line): array
    {
        $notes = [];
        $valid = true;
        $id = (int) ($data['id'] ?? 0);
        $supplied = null;

        // A missing column keeps its current value. An explicit empty cell resets it.
        if ($id > 0 && !empty($options['replace'])) {
            $current = Table::getInstance('jem_special_days', '');
            if ($current->load($id)) {
                $supplied = $data;
                if (array_key_exists('day_type_id', $data) || array_key_exists('day_type', $data)) {
                    // A change by either name or ID replaces the pair together.
                    $data += ['day_type_id' => '', 'day_type' => ''];
                    $supplied = $data;
                }
                if (array_key_exists('weekdays', $data) && trim((string) $data['weekdays']) === ''
                    && trim((string) $current->weekdays) !== '') {
                    $notes[] = Text::_('COM_JEM_SPECIAL_DAYS_IMPORT_ALL_WEEKDAYS');
                }
                foreach (self::FIELDS as $field) {
                    if (!array_key_exists($field, $data)) {
                        $data[$field] = $current->$field;
                    }
                }
            }
        }

        $title = trim((string) ($data['title'] ?? ''));
        $rawDayTypeId = trim((string) ($data['day_type_id'] ?? ''));
        $rawDayType = trim((string) ($data['day_type'] ?? ''));
        $dayTypeId = (int) ($options['day_type_id'] ?? 0);
        $dayType = trim((string) ($options['day_type'] ?? ''));
        $source = $rawDayType !== '' ? $rawDayType : $rawDayTypeId;
        $dayTypeStatus = [
            'state' => 'fallback',
            'source' => $source,
            'resolved' => $dayType,
            'fallback' => $dayType,
        ];

        if ($supplied !== null && !array_key_exists('day_type', $supplied)) {
            $dayTypeId = (int) $rawDayTypeId;
            $dayType = $rawDayType;
            $dayTypeStatus['state'] = 'ok';
        } elseif ($rawDayTypeId !== '' || $rawDayType !== '') {
            $hasId = $rawDayTypeId !== '' && $rawDayTypeId !== '0';
            $type = JemHelper::resolveCalendarSpecialDayType($hasId ? $rawDayTypeId : $rawDayType);
            if ($hasId && (!ctype_digit($rawDayTypeId) || !$type
                || ($rawDayType !== '' && strcasecmp($rawDayType, (string) $type['name']) !== 0))) {
                $valid = false;
                $dayTypeStatus['state'] = 'error';
                $notes[] = Text::_('COM_JEM_SPECIAL_DAYS_IMPORT_TYPE_CONFLICT');
            } elseif ($type) {
                $dayTypeId = (int) $type['id'];
                $dayType = (string) $type['name'];
                $dayTypeStatus['state'] = 'ok';
            } elseif ($dayType !== '') {
                $notes[] = Text::sprintf('COM_JEM_IMPORT_SPECIAL_DAYS_NOTE_TYPE_FALLBACK_USED', $source, $dayType);
                $dayTypeStatus['state'] = 'error';
            }
        }
        $dayTypeStatus['resolved'] = $dayType;

        $startDate = JemSpecialDayDate::fromCsv($data['start_date'] ?? '');
        $end = trim((string) ($data['end_date'] ?? ''));
        $endDate = $end === '' ? $startDate : JemSpecialDayDate::fromCsv($end);
        $weekdays = self::weekdays((string) ($data['weekdays'] ?? ''));
        if ($weekdays === null) {
            $valid = false;
            $notes[] = Text::_('COM_JEM_SPECIAL_DAYS_IMPORT_WEEKDAY_INVALID');
        }

        if ($title === '') {
            $valid = false;
            $notes[] = Text::_('COM_JEM_IMPORT_EXTERNAL_ERROR_MISSING_TITLE');
        }

        if ($dayType === '' && $dayTypeStatus['state'] !== 'error') {
            $valid = false;
            $notes[] = Text::_('COM_JEM_SPECIAL_DAY_ERROR_TYPE_REQUIRED');
        }

        if (!$startDate || !$endDate) {
            $valid = false;
            $notes[] = Text::_('COM_JEM_IMPORT_SPECIAL_DAYS_DATE_FORMAT_ERROR');
        }

        if ($startDate && $endDate && $endDate < $startDate) {
            if ($supplied !== null && !isset($supplied['start_date'], $supplied['end_date'])) {
                $valid = false;
                $notes[] = Text::_('COM_JEM_SPECIAL_DAYS_IMPORT_PARTIAL_RANGE');
            } else {
                [$startDate, $endDate] = [$endDate, $startDate];
                $notes[] = Text::_('COM_JEM_IMPORT_SPECIAL_DAYS_NOTE_DATE_RANGE_SWAPPED');
            }
        }

        $record = array(
            'id' => isset($data['id']) ? (int) $data['id'] : 0,
            'title' => $title,
            'alias' => trim((string) ($data['alias'] ?? '')),
            'day_type_id' => $dayTypeId,
            'day_type' => $dayType,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'weekdays' => $weekdays,
            'country' => trim((string) ($data['country'] ?? '')),
            'region' => trim((string) ($data['region'] ?? '')),
            'city' => trim((string) ($data['city'] ?? '')),
            'description' => trim((string) ($data['description'] ?? '')),
            'article_id' => isset($data['article_id']) ? max(0, (int) $data['article_id']) : 0,
            'url' => trim((string) ($data['url'] ?? '')),
            'show_dates' => self::boolean($data['show_dates'] ?? ($options['show_dates'] ?? 1), $options['show_dates'] ?? 1),
            'published' => isset($data['published']) && trim((string) $data['published']) !== '' ? (int) $data['published'] : 1,
            'access' => isset($data['access']) && trim((string) $data['access']) !== '' ? max(1, (int) $data['access']) : 1,
            'ordering' => isset($data['ordering']) ? (int) $data['ordering'] : 0,
        );
        $record = JemImportSecurityHelper::sanitiseRecord($record, 'specialdays', $line);
        $write = $record;
        if ($supplied !== null) {
            // Write only mapped columns and never re-create a deleted row from a partial update.
            $write = array_intersect_key($record, $supplied);
            $write['_existing'] = true;
        }

        return array(
            'valid' => $valid,
            'record' => $write,
            'preview' => array(
                'status' => $valid ? Text::_('COM_JEM_IMPORT_EXTERNAL_STATUS_OK') : Text::_('COM_JEM_IMPORT_EXTERNAL_STATUS_ERROR'),
                'title' => $title !== '' ? $title : Text::sprintf('COM_JEM_IMPORT_EXTERNAL_UNTITLED_ROW', $line),
                'date_label' => trim(($startDate ?: '-') . ($endDate && $endDate !== $startDate ? ' - ' . $endDate : '')),
                'day_type' => $dayType,
                'description' => $record['description'],
                'notes' => $notes,
                'import_data' => $record,
                'field_status' => array(
                    'day_type' => $dayTypeStatus,
                    'day_type_id' => $dayTypeStatus,
                ),
            ),
        );
    }

    private static function weekdays(string $weekdays): ?string
    {
        if (trim($weekdays) === '') {
            return '';
        }

        $map = array(
            'sun' => 0, 'sunday' => 0,
            'mon' => 1, 'monday' => 1,
            'tue' => 2, 'tues' => 2, 'tuesday' => 2,
            'wed' => 3, 'wednesday' => 3,
            'thu' => 4, 'thur' => 4, 'thurs' => 4, 'thursday' => 4,
            'fri' => 5, 'friday' => 5,
            'sat' => 6, 'saturday' => 6,
        );
        $values = preg_split('/[,|;\s]+/', strtolower($weekdays), -1, PREG_SPLIT_NO_EMPTY);
        $result = [];
        foreach ($values as $value) {
            $weekday = preg_match('/^[0-6]$/', $value) ? (int) $value : ($map[$value] ?? null);
            if ($weekday === null) {
                return null;
            }
            $result[$weekday] = $weekday;
        }

        return $result ? implode(',', $result) : null;
    }

    public static function boolean($value, int $default = 1): int
    {
        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return (int) $default;
        }

        if (in_array($value, array('1', 'yes', 'y', 'true', 'on', 'si', 'sí'), true)) {
            return 1;
        }

        if (in_array($value, array('0', 'no', 'n', 'false', 'off'), true)) {
            return 0;
        }

        return (int) $default;
    }

    public static function importRow(array $data, bool $replace, int $line, int $userId, string $now): string
    {
        try {
            $row = self::prepare($data, ['replace' => $replace], $line);
            $notes = $row['preview']['notes'];
            $result = $row['valid'] ? self::store($row['record'], $replace, $userId, $now) : 'error';
        } catch (RuntimeException $exception) {
            $notes = [];
            $result = 'error';
        }

        if ($result === 'error' && !$notes) {
            $notes[] = Text::_('COM_JEM_SPECIAL_DAYS_IMPORT_ROW_FAILED');
        }
        if ($notes) {
            Factory::getApplication()->enqueueMessage(
                Text::sprintf('COM_JEM_SPECIAL_DAYS_IMPORT_ROW_NOTICE', $line, implode(' ', $notes)),
                'warning'
            );
        }

        return $result;
    }

    public static function store(array $record, bool $replace, int $userId, string $now): string
    {
        $updateOnly = !empty($record['_existing']);
        unset($record['_existing']);
        $record = JemImportSecurityHelper::sanitiseRecord($record, 'specialdays');
        $table = Table::getInstance('jem_special_days', '');
        $id = (int) ($record['id'] ?? 0);
        $exists = $replace && $id > 0 && $table->load($id);

        if ($updateOnly && !$exists) {
            return 'error';
        }
        if ($exists) {
            // Recheck the other endpoint in case it changed since preview. Table::check swaps dates.
            $start = $record['start_date'] ?? $table->start_date;
            $end = $record['end_date'] ?? $table->end_date;
            if ($end < $start && !isset($record['start_date'], $record['end_date'])) {
                return 'error';
            }
            $record['modified'] = $now;
            $record['modified_by'] = $userId;
        } else {
            $record['id'] = 0;
            $record['created'] = $now;
            $record['created_by'] = $userId;
        }

        if (!$table->bind($record) || !$table->check()) {
            return 'error';
        }

        // Compare the values Joomla will actually store, including normalised country codes.
        if (!$exists && self::duplicate($table)) {
            return 'ignored';
        }

        if (!$table->store()) {
            return 'error';
        }

        return $exists ? 'updated' : 'added';
    }

    private static function duplicate(Table $table): bool
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_special_days'));

        foreach (['title', 'day_type', 'start_date', 'end_date', 'weekdays', 'country', 'region', 'city', 'description', 'url'] as $field) {
            $column = $db->quoteName($field);
            if ($field === 'description') {
                $column = 'COALESCE(' . $column . ", '')";
            }
            $query->where($column . ' = ' . $db->quote((string) $table->$field));
        }

        foreach (['day_type_id', 'show_dates', 'published', 'access', 'article_id'] as $field) {
            $query->where($db->quoteName($field) . ' = ' . (int) $table->$field);
        }

        return (bool) $db->setQuery($query, 0, 1)->loadResult();
    }
}
