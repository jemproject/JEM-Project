<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/** Protect moderation decisions made while an existing record is being edited. */
trait JemFrontendPublication
{
    private function storeWithPublicationAccess($updateNulls, $app, $user, string $type)
    {
        if (!$this->id || !$app->isClient('site')
            || ($type === 'event' && ($this->_autocreate ?? false) === true)
            || $user->can('publish', $type, (int) $this->id, (int) $this->created_by)) {
            return parent::store($updateNulls);
        }

        $fields = ['published', 'publish_up', 'publish_down', $type === 'event' ? 'featured' : 'ordering'];

        return $this->storePreservingFields($updateNulls, $fields);
    }

    private function storePreservingFields($updateNulls, array $fields)
    {
        // Joomla writes all public properties, including stale values loaded before
        // a moderator's edit. Omit those columns from the UPDATE and refresh them.
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = $this->$field;
            unset($this->$field);
        }

        try {
            $saved = parent::store($updateNulls);
            if ($saved) {
                $db = $this->getDatabase();
                $query = $db->getQuery(true)
                    ->select($db->quoteName($fields))
                    ->from($db->quoteName($this->getTableName()))
                    ->where($db->quoteName('id') . ' = ' . (int) $this->id);
                $values = $db->setQuery($query)->loadAssoc() ?: $values;
            }

            return $saved;
        } finally {
            foreach ($values as $field => $value) {
                $this->$field = $value;
            }
        }
    }
}
