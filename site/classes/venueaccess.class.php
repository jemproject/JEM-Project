<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Access\Access;

/**
 * Authoritative permission for assigning a Venue to an Event.
 */
final class JemVenueAccess
{
    public static function canUse($user, $venueId)
    {
        if (class_exists('JemAclMigrationStatus', false) && JemAclMigrationStatus::pending()) {
            return false;
        }
        $venueId = (int) $venueId;
        if ($venueId === 0) {
            return true;
        }

        if (empty($user->id) || !empty($user->block) || $user->get('guest', 0)) {
            return false;
        }

        if ($user->authorise('core.admin', 'com_jem')) {
            return self::exists($venueId);
        }

        return self::exists($venueId)
            && ($user->authorise('jem.venues.use', 'com_jem.venue.' . $venueId)
                || (self::hasLegacyEventGroup($user) && self::allowsLegacyVenue($user, $venueId)));
    }

    /**
     * Check a venue assignment while allowing an unchanged stored association.
     *
     * The caller must independently authorise editing the event. The existing
     * event must come from the database, never from submitted form values.
     * Copies create a new association and always require venue-use permission.
     *
     * @param object $user Acting JEM user.
     * @param int $venueId Requested venue ID, or zero to clear the association.
     * @param object|null $storedEvent Successfully loaded event before this save.
     * @param bool $createsNewEvent Whether this operation creates or copies an event.
     * @return bool Whether the venue association may be saved.
     */
    public static function canAssignToEvent($user, int $venueId, ?object $storedEvent, bool $createsNewEvent): bool
    {
        $retainsVenue = !$createsNewEvent && !empty($storedEvent->id)
            && $venueId > 0 && $venueId === (int) ($storedEvent->locid ?? 0);

        if (!$retainsVenue) {
            return self::canUse($user, $venueId);
        }

        if (class_exists('JemAclMigrationStatus', false) && JemAclMigrationStatus::pending()) {
            return false;
        }

        if (empty($user->id) || !empty($user->block) || $user->get('guest', 0)) {
            return false;
        }

        // Unpublished venues may be retained; physically deleted rows may not.
        return self::exists($venueId);
    }

    public static function getAuthorisedIds($user, $publishedOnly = true)
    {
        if (class_exists('JemAclMigrationStatus', false) && JemAclMigrationStatus::pending()) {
            return array();
        }
        if (empty($user->id) || !empty($user->block) || $user->get('guest', 0)) {
            return array();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_venues'));
        if ($publishedOnly) {
            $query->where($db->quoteName('published') . ' = 1');
        }
        $db->setQuery($query);

        // Materialise the query before group/category lookups use the shared connection.
        $ids = array_map('intval', (array) $db->loadColumn());
        $legacy = self::hasLegacyEventGroup($user);

        return array_values(array_filter($ids, static function ($venueId) use ($user, $legacy) {
            return $user->authorise('core.admin', 'com_jem')
                || $user->authorise('jem.venues.use', 'com_jem.venue.' . $venueId)
                || ($legacy && self::allowsLegacyVenue($user, $venueId));
        }));
    }

    /**
     * Recognise active legacy event delegation without granting reservation or venue editing rights.
     * @param object $user Current JEM identity; membership is read again on each request.
     * @return bool Whether a published group grants an operation in an eligible category.
     */
    private static function hasLegacyEventGroup($user): bool
    {
        if (!empty($user->block) || !method_exists($user, 'getJemGroups')
            || !method_exists($user, 'getJemCategories') || !method_exists($user, 'getAuthorisedGroups')) {
            return false;
        }
        $groups = array_filter((array) $user->getJemGroups(), static function ($group) {
            return (int) ($group['published'] ?? 0) === 1
                && (!empty($group['addevent']) || !empty($group['editevent']));
        });
        if (!$groups) {
            return false;
        }
        // Explicit grants on venues indicate a native ACL allow-list; do not broaden it.
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)->select($db->quoteName('name'))->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' LIKE ' . $db->quote('com_jem.venue.%'))
            ->where($db->quoteName('rules') . ' LIKE ' . $db->quote('%"jem.venues.use"%'));
        $assets = (array) $db->setQuery($query)->loadColumn();
        foreach ($assets as $asset) {
            if ($user->authorise('jem.venues.use', $asset)) {
                return false;
            }
        }
        foreach (['add' => 'addevent', 'edit' => 'editevent'] as $action => $flag) {
            $eligible = array_filter($groups, static fn ($group) => !empty($group[$flag]));
            if (!$eligible) {
                continue;
            }
            foreach ((array) $user->getJemCategories($action, 'event') as $category) {
                if (empty($category->disable)
                    && ((int) $category->groupid === 0 || isset($eligible[(int) $category->groupid]))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Permit legacy selection only for visible published venues with no native Deny.
     * @param object $user Authenticated legacy event editor.
     * @param int $venueId Existing venue selected or submitted by the editor.
     * @return bool Whether the compatibility grant applies to this venue.
     */
    private static function allowsLegacyVenue($user, int $venueId): bool
    {
        $decision = Access::getAssetRules('com_jem.venue.' . $venueId, true, true)
            ->allow('jem.venues.use', $user->getAuthorisedGroups());
        if ($decision === false) {
            return false;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)->select('published, access')->from('#__jem_venues')
            ->where('id = ' . $venueId);
        $venue = $db->setQuery($query)->loadObject();

        return $venue && (int) $venue->published === 1
            && in_array((int) $venue->access, array_map('intval', $user->getAuthorisedViewLevels()), true);
    }

    private static function exists($venueId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->setQuery(
            $db->getQuery(true)
                ->select('1')
                ->from($db->quoteName('#__jem_venues'))
                ->where($db->quoteName('id') . ' = ' . (int) $venueId)
        );

        return (bool) $db->loadResult();
    }
}
