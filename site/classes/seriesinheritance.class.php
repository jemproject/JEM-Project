<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\Registry\Registry;

/** Prepare parent content changes without replacing occurrence identity or schedule. */
final class JemSeriesInheritance
{
    /** Only the presentation settings changed on the root belong to other dates. */
    public static function presentationChanges(array $before, array $submitted): array
    {
        $fields = [
            'metadata' => ['robots', 'author', 'rights'],
            'attribs' => [
                'event_details_layout', 'event_show_timezone', 'event_show_venue_name', 'event_show_category',
                'event_link_category', 'event_show_author', 'event_link_author', 'event_show_contact',
                'event_link_contact', 'event_show_contact_category', 'event_show_contact_description',
                'event_show_hits', 'event_show_publish_state', 'event_show_availability', 'event_show_print_icon',
                'event_show_email_icon', 'event_show_ical_icon', 'event_show_detailstitle', 'event_venue_layout',
                'event_show_locdescription', 'event_show_detailsadress', 'event_show_detlinkvenue',
                'event_show_mapserv', 'event_show_description', 'attachments_layout', 'attachments_icon_size',
                'attachments_frame', 'links_layout', 'links_order',
            ],
        ];
        $changes = [];
        foreach ($fields as $column => $keys) {
            $stored = (new Registry($before[$column] ?? []))->toArray();
            $values = (new Registry($submitted[$column] ?? []))->toArray();
            foreach ($keys as $key) {
                if (isset($values[$key]) && is_scalar($values[$key])
                    && (string) $values[$key] !== (string) ($stored[$key] ?? '')) {
                    $changes[$column][$key] = $values[$key];
                }
            }
        }

        return $changes;
    }

    /** Preserve each occurrence's import metadata, registration and meeting policies. */
    public static function mergePresentation(array $child, array $changes): array
    {
        foreach ($changes as $column => $values) {
            $child[$column] = array_replace((new Registry($child[$column] ?? []))->toArray(), $values);
        }

        return $child;
    }

    /**
     * Apply whitelisted content changes to a complete stored occurrence.
     *
     * @param array $child Complete stored occurrence, including its category IDs.
     * @param array $changes Content fields changed by the parent editor.
     * @return array Occurrence ready for normal validation and persistence.
     */
    public static function propagate(array $child, array $changes): array
    {
        $protected = ['id', 'alias', 'dates', 'enddates', 'times', 'endtimes', 'created', 'created_by',
            'author_ip', 'version', 'modified', 'modified_by', 'checked_out', 'checked_out_time',
            'recurrence_first_id', 'recurrence_type', 'recurrence_counter', 'series_id', 'series_order', 'attribs'];
        foreach ($changes as $field => $value) {
            if (!in_array($field, $protected, true) && array_key_exists($field, $child)) {
                $child[$field] = $value;
            }
        }
        return $child;
    }
}
