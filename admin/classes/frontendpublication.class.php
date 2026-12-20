<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/** Protect moderation decisions made while an existing frontend edit is being saved. */
trait JemFrontendPublication
{
    private function storeWithPublicationAccess($updateNulls, $app, $user, string $type)
    {
        if (!$this->id || !$app->isClient('site')
            || ($type === 'event' && ($this->_autocreate ?? false) === true)
            || $user->can('publish', $type, (int) $this->id, (int) $this->created_by)) {
            return parent::store($updateNulls);
        }

        // Joomla updates all public table properties, even those omitted by the model.
        // Omit moderation columns from the UPDATE even if a concurrent publisher
        // changes them between loading the row and writing the ordinary edits.
        $fields = ['published', 'publish_up', 'publish_down', $type === 'event' ? 'featured' : 'ordering'];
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
