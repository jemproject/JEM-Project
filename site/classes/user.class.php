<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\Access\Access;

require_once __DIR__ . '/accessdecision.class.php';
require_once __DIR__ . '/resourceacl.class.php';

/**
 * JEM user class with additional functions.
 * Because User::getInstance has different paramters on different versions
 *  we must split out class.
 *
 * @package JEM
 */
abstract class JemUserAbstract extends User
{
    /**
     * @var    array  JemUser instances container.
     */
    protected static $instances_jemuser = array();


    static protected function _getInstance($id = 0)
    {
        $id = (int)$id;

        // Check if the user ID is already cached.
        if (empty(self::$instances_jemuser[$id]) || !(self::$instances_jemuser[$id] instanceof JemUser))
        {
            $user = new JemUser($id);
            self::$instances_jemuser[$id] = $user;
        }

        return self::$instances_jemuser[$id];
    }

    /**
     * Checks access permissions of the user regarding on the groupid
     *
     * @param int $recurse
     * @param int $level
     * @return boolean True on success
     */
    public function validate_user($recurse, $level)
    {
        // Only check when user is logged in
        if ($this->id) {
            //open for superuser or registered and thats all what is needed
            //level = -1 all registered users
            //level = -2 disabled
            if ((($level == -1) && $this->id) || (($level == -2) && ($this->authorise('core.manage')))) {
                return true;
            }
        }

        // User has no permissions
        return false;
    }

    /**
     * Checks if the user is allowed to edit an item
     *
     *
     * @param int $allowowner
     * @param int $ownerid
     * @param int $recurse
     * @param int $level
     * @return boolean True on success
     */
    public function editaccess($allowowner, $ownerid, $recurse, $level)
    {
        $generalaccess = $this->validate_user($recurse, $level);

        if ((($allowowner == 1) || $this->authorise('core.edit.own','com_jem')) && ($this->id == $ownerid) && ($ownerid != 0)) {
            return true;
        } elseif (($generalaccess == 1) || $this->authorise('core.edit','com_jem')) {
            return true;
        }

        return false;
    }

    /**
     * Checks if the user is a superuser
     * A superuser will allways have access if the feature is activated
     *
     * @return boolean True on success
     *
     * @deprecated since version 2.1.5
     */
    static function superuser()
    {
        $user = Factory::getApplication()->getIdentity();

        if ($user->authorise('core.manage', 'com_jem')) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Checks if the user has the privileges to use the wysiwyg editor
     *
     * We could use the validate_user method instead of this to allow to set a groupid
     * Not sure if this is a good idea
     *
     * @return boolean True on success
     *
     * @deprecated since version 2.1.5
     */
    static function editoruser()
    {
        return false;
    }

    /**
     * Checks if the user is a maintainer of a category
     *
     * @return NULL int of maintained categories or null
     *
     * @deprecated Use JemUser::can($action, 'event', $eventid) instead.
     */
    public function ismaintainer($action, $eventid = false)
    {
        // lets look if the user is a maintainer
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = 'SELECT gr.id' . ' FROM #__jem_groups AS gr'
            . ' LEFT JOIN #__jem_groupmembers AS g ON g.group_id = gr.id'
            . ' WHERE gr.published = 1 AND g.member = ' . (int)$this->id
            . ' AND ' . $db->quoteName('gr.' . $action . 'event') . ' = 1 '
            . ' AND g.member NOT LIKE 0';
        $db->setQuery($query);
        $groupnumber = $db->loadColumn();

        // no results, the user is not within a group with the required right
        if (!$groupnumber) {
            return false;
        }

        // the user is in a group with the required right but is there a
        // published category where he is allowed to post in?

        $categories = implode(' OR groupid = ', $groupnumber);

        if ($action == 'edit') {
            $query = 'SELECT a.catid' . ' FROM #__jem_cats_event_relations AS a'
                . ' LEFT JOIN #__jem_categories AS c ON c.id = a.catid'
                . ' WHERE c.published = 1'
                . ' AND (c.groupid = ' . $categories . ')'
                . ' AND a.itemid = ' . $eventid;
            $db->setQuery($query);
        }
        else {
            $query = 'SELECT id' . ' FROM #__jem_categories'
                . ' WHERE published = 1'
                . ' AND (groupid = ' . $categories . ')';
            $db->setQuery($query);
        }

        $maintainer = $db->loadResult();

        if (!$maintainer) {
            return false;
        }
        else {
            return true;
        }
    }


    /**
     * Checks if an user is a groupmember and if so
     * if the group is allowed for $action on venues
     *
     */
    public function venuegroups($action)
    {
        /*
         * just a basic check to see if the current user is in an usergroup with
         * access for submitting venues. if a result then return true, otherwise false
         *
         * Actions: addvenue, publishvenue, editvenue
         *
         * views: venues, venue, editvenue
         */
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = 'SELECT gr.id'
            . ' FROM #__jem_groups AS gr'
            . ' LEFT JOIN #__jem_groupmembers AS g ON g.group_id = gr.id'
            . ' AND '.$db->quoteName('gr.'.$action.'venue').' = 1 '
            . ' WHERE gr.published = 1 AND g.member = ' . (int)$this->id
            . ' AND g.member NOT LIKE 0';
        ;
        $db->setQuery($query);

        $groupnumber = $db->loadResult();

        return !empty($groupnumber);
    }

    /**
     * Returns all JEM groups user is member of.
     * The array returned is keyed by group id where the value is
     * an assoziative array of ['field_name' => 'row_value'] pairs.
     *
     * @param  $asset mixed false, string or array of strings to restrict to groups
     *                      with at least one of this asset(s) set;
     *                      must be valid field names of #__jem_groups table. (optional)
     * @return mixed List of JEM groups or null
     */
    public function getJemGroups($asset = false)
    {
        $userId = (int)$this->id;

        // no registered user -> no groups
        if (empty($userId)) {
            return false;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        if (is_array($asset) && !empty($asset)) {
            array_walk($asset, function(&$v, $k, $db) { $v = $db->quoteName($v); }, $db);
            $field = ' AND (' . implode(' > 0 OR ', $asset) . ' > 0)';
        } else {
            $field = empty($asset) ? '' : ' AND ' . $db->quoteName($asset) . ' > 0';
        }

        $query = 'SELECT gr.*'
            . ' FROM #__jem_groups AS gr'
            . ' LEFT JOIN #__jem_groupmembers AS gm ON gm.group_id = gr.id'
            . ' WHERE gr.published = 1 AND gm.member = '. $userId . $field
            . ' GROUP BY gr.id';
        $db->setQuery($query);

        $groups = $db->loadAssocList('id');
        return $groups;
    }

    /**
     * Method to return a list of all JEM categories that a user has permission for a given action
     *
     * @param   mixed   $action  One or array of 'add', 'edit', 'publish'
     * @param   string  $type    One of 'event', 'venue'
     * @param   array   $options additional options as 'option' => value, supported are:
     *                           'ignore_access' (bool) true if access level should be ignored
     *                           'use_disable'   (bool) true to include non-allowed categories with attribute 'disable' set to true
     *                           'owner'         (bbol) true if 'edit.own' can be used
     *
     * @return  array   List of categories that this user can do this action (empty array if none).
     *                  Other categories will be returned too (with disable = true) if option 'disable' is set.
     */
    public function getJemCategories($action, $type, $options = array())
    {
        $action = (array)$action;
        $ignore_access = array_key_exists('ignore_access', $options) ? (bool)$options['ignore_access'] : false;
        $use_disable   = array_key_exists('use_disable',   $options) ? (bool)$options['use_disable']   : false;
        $owner         = array_key_exists('owner',         $options) ? (bool)$options['owner']         : false;

        $jemsettings = JemHelper::config();
        $asset = 'com_jem';

        // core.manage opens the backend; it is not an Event/Venue operation grant.
        $all = false;

        foreach ($action as $act) {
            switch ($act) {
                case 'add':
                    $all = $all || (bool) $this->authorise('core.create', $asset);
                    break;
                case 'edit':
                    $all = $all || (bool) $this->authorise('core.edit', $asset)
                        || ($owner && (bool) $this->authorise('core.edit.own', $asset));
                    break;
                case 'publish':
                    $all = $all || (bool) $this->authorise('core.edit.state', $asset);
                    break;
                default:
                    break;
            }
        }

        $jemgroups = array();
        if (!$all && (($type == 'event') || ($type == 'venue'))) {
            $fields = array();
            foreach ($action as $act) {
                switch ($act) {
                    case 'add':
                        $fields[] = $act . $type;
                        break;
                    case 'edit':
                        $fields[] = $act . $type;
                        break;
                    case 'publish':
                        $fields[] = $act . $type;
                        break;
                    default:
                        break;
                }
            }

            switch ($type) {
                case 'event':
                    $create   = ($jemsettings->delivereventsyes == -1);
                    $edit     = ($jemsettings->eventedit == -1);
                    $edit_own = ($jemsettings->eventowner == 1) && $owner;
                    break;
                case 'venue':
                    $create   = ($jemsettings->deliverlocsyes == -1);
                    $edit     = ($jemsettings->venueedit == -1);
                    $edit_own = ($jemsettings->venueowner == 1) && $owner;
                    break;
                default:
                    $create = $edit = $edit_own = false;
                    break;
            }

            // Get all JEM groups with requested permissions and user is member of.
            $jemgroups = empty($fields) ? array() : (array) $this->getJemGroups($fields);
            // If registered users are generally allowed (by JEM Settings) to edit events/venues
            // add JEM group 0 and make category check
            if (($create && in_array('add', $action)) || (($edit || $edit_own) && in_array('edit', $action))) {
                $jemgroups[0] = true;
            }
        }

        $disable = '';
        $where   = $ignore_access ? '' : ' AND c.access IN (' . implode(',', $this->getAuthorisedViewLevels()) . ')';

        // We have to check ALL categories, also those not seen by user.
        $orderBy = $jemsettings->categories_order;
        switch ($orderBy){
            case 3:
                $order = 'c.catname DESC, c.parent_id, c.lft';
                break;
            case 2:
                $order = 'c.catname ASC, c.parent_id, c.lft';
                break;
            case 1:
                $order = 'c.id DESC, c.parent_id ASC, c.lft';
                break;
            case 0:
                $order = 'c.id ASC, c.parent_id ASC, c.lft';
                break;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query  = 'SELECT DISTINCT c.*' . $disable
            . ' FROM #__jem_categories AS c'
            . ' WHERE c.published = 1'
            . $where
            . ' ORDER BY ' . $order;
        $db->setQuery( $query );
        $cats = $db->loadObjectList('id');

        foreach ($cats as $categoryId => $category) {
            $unrestrictedGroup = $type === 'event' && (int) $category->groupid === 0
                && $jemgroups && (in_array('add', $action, true) || in_array('edit', $action, true));
            $legacyAllowed = $all || $unrestrictedGroup || array_key_exists((int) $category->groupid, $jemgroups);
            if ($type === 'event' && $this->hasCategoryEventAclRules((int) $categoryId)) {
                $legacyAllowed = false;
            }
            $allowed = false;

            foreach ($action as $act) {
                $aclDecision = $this->getResourceAclDecision($type, $act, array((int) $categoryId));
                $ownAclDecision = $act === 'edit' && $owner
                    ? $this->getResourceAclDecision($type, 'edit.own', array((int) $categoryId))
                    : null;

                if ($aclDecision === true || $ownAclDecision === true) {
                    $allowed = true;
                    break;
                }

                if ($aclDecision === null && $ownAclDecision !== false && $legacyAllowed) {
                    $allowed = true;
                    break;
                }
            }

            if ($use_disable) {
                $category->disable = $allowed ? 0 : 1;
            } elseif (!$allowed) {
                unset($cats[$categoryId]);
            }
        }

        return $cats;
    }

    /**
     * Return the detailed result of a JEM permission evaluation.
     *
     * The evaluation order and allow/deny semantics intentionally match the
     * historical can() method. Existing callers therefore keep the same result,
     * while controllers and diagnostic tools can identify the stage and source
     * which granted or blocked an event or venue operation.
     *
     * Multiple requested actions retain the historical ANY semantic: the result
     * is allowed when at least one requested action is allowed.
     *
     * @param mixed $action      One action or an array of add, edit, publish, delete.
     * @param string $type       event or venue.
     * @param mixed $id          Record id, zero for a new record, or false.
     * @param mixed $created_by  Stored creator id, or false.
     * @param mixed $categoryIds Event category ids, or false.
     *
     * @return JemAccessDecision Structured result. See JemAccessDecision::toArray().
     */
    public function getAccessDecision($action, $type, $id = false, $created_by = false, $categoryIds = false)
    {
        if (class_exists('JemAclMigrationStatus', false) && JemAclMigrationStatus::pending()) {
            return JemAccessDecision::deny('ACL_MIGRATION_PENDING', 'migration', 'joomla_acl', $action, $type, 0);
        }
        $userId = (int) $this->id;
        $actions = array_values(array_unique(array_map('strval', (array) $action)));
        $resultAction = count($actions) === 1 ? $actions[0] : $actions;
        $validActions = array('add', 'edit', 'publish', 'delete');
        $recordId = ($id === false) ? 0 : (int) $id;
        $reasons = array();

        $reason = static function ($code, $stage, $source, $checkedAction = '', array $details = array()) {
            return array(
                'code'    => $code,
                'stage'   => $stage,
                'source'  => $source,
                'action'  => $checkedAction,
                'details' => $details,
            );
        };

        // Guests are rejected before resource details are evaluated or queried.
        if (empty($userId) || $this->get('guest', 0)) {
            return JemAccessDecision::deny(
                JemAccessDecision::AUTHENTICATION_REQUIRED,
                'authentication',
                'joomla_identity',
                $resultAction,
                $type,
                0
            );
        }

        if (!in_array($type, array('event', 'venue'), true)) {
            return JemAccessDecision::deny(
                JemAccessDecision::INVALID_RESOURCE_TYPE,
                'request',
                'jem',
                $resultAction,
                $type,
                0,
                array(),
                array('requestedType' => $type)
            );
        }

        if (!$actions || array_diff($actions, $validActions)) {
            return JemAccessDecision::deny(
                JemAccessDecision::INVALID_ACTION,
                'request',
                'jem',
                $resultAction,
                $type,
                $recordId,
                array(),
                array('requestedActions' => $actions)
            );
        }

        if (!empty($categoryIds)) {
            $categoryIds = array_values(array_unique(array_filter(array_map('intval', (array) $categoryIds))));
        } else {
            $categoryIds = array();
        }

        // Existing Events always use stored relations, never caller-supplied IDs.
        if ($type === 'event' && $recordId > 0) {
            $categoryIds = $this->getEventCategoryIdsForAcl($recordId);
        }

        $created_by = (int) $created_by;
        $id = ($id === false) ? $id : (int) $id;
        $asset = 'com_jem';
        $jemsettings = JemHelper::config();

        if ($type === 'event') {
            $create = ($jemsettings->delivereventsyes == -1);
            $edit = ($jemsettings->eventedit == -1);
            $edit_own = ($jemsettings->eventowner == 1);
            $autopubl = ($jemsettings->autopubl == -1);
        } else {
            $create = ($jemsettings->deliverlocsyes == -1);
            $edit = ($jemsettings->venueedit == -1);
            $edit_own = ($jemsettings->venueowner == 1);
            $autopubl = ($jemsettings->autopublocate == -1);
        }

        if ($this->authorise('core.admin', $asset)) {
            return JemAccessDecision::allow(
                'component_acl',
                'joomla_core_admin',
                $resultAction,
                $type,
                $recordId,
                $reasons,
                array('grantedPermission' => 'core.admin')
            );
        }

        $ownerGrantMismatch = false;
        $legacyActions = array();

        // Joomla component ACL and JEM User Control keep the historical OR
        // relationship. The first grant wins, while failed checks are retained
        // in reasons for administrator diagnostics.
        foreach ($actions as $act) {
            $aclDecision = $this->getResourceAclDecision($type, $act, $categoryIds);
            $ownAclDecision = null;

            if ($act === 'edit' && $created_by > 0 && $created_by === $userId) {
                $ownAclDecision = $this->getResourceAclDecision($type, 'edit.own', $categoryIds);
            }

            if ($aclDecision === true || $ownAclDecision === true) {
                return JemAccessDecision::allow(
                    'resource_acl',
                    'joomla_acl',
                    $act,
                    $type,
                    $recordId,
                    $reasons,
                    array('grantedPermission' => $aclDecision === true
                        ? JemResourceAclPolicy::getAction($type, $act)
                        : JemResourceAclPolicy::getAction($type, 'edit.own'))
                );
            }

            if ($aclDecision === false || $ownAclDecision === false) {
                $reasons[] = $reason(
                    JemAccessDecision::ACTION_NOT_ALLOWED,
                    'resource_acl',
                    'joomla_acl',
                    $act,
                    array('categoryIds' => $categoryIds)
                );
                continue;
            }

            // An ACL-managed category cannot be opened by any legacy grant.
            // Other categories may still use the compatible legacy policy.
            if ($type === 'event' && $categoryIds) {
                $managedCategoryDenied = false;

                foreach ($categoryIds as $categoryId) {
                    if (!$this->hasCategoryEventAclRules($categoryId)) {
                        continue;
                    }

                    $categoryAllowed = $this->getResourceAclDecision('event', $act, array($categoryId)) === true;
                    $ownCategoryAllowed = $act === 'edit' && $created_by > 0 && $created_by === $userId
                        && $this->getResourceAclDecision('event', 'edit.own', array($categoryId)) === true;

                    if (!$categoryAllowed && !$ownCategoryAllowed) {
                        $managedCategoryDenied = true;
                        break;
                    }
                }

                if ($managedCategoryDenied) {
                    $reasons[] = $reason(
                        JemAccessDecision::ACTION_NOT_ALLOWED,
                        'resource_acl',
                        'joomla_acl',
                        $act,
                        array('categoryIds' => $categoryIds)
                    );
                    continue;
                }
            }

            $legacyActions[] = $act;

            switch ($act) {
                case 'add':
                    if ($create) {
                        return JemAccessDecision::allow(
                            'user_control',
                            'jem_global_setting',
                            $act,
                            $type,
                            $recordId,
                            $reasons,
                            array('setting' => $type === 'event' ? 'delivereventsyes' : 'deliverlocsyes')
                        );
                    }
                    $reasons[] = $reason('JEM_GLOBAL_CREATE_NOT_GRANTED', 'user_control', 'jem_global_setting', $act);

                    if ($this->authorise('core.create', $asset)) {
                        return JemAccessDecision::allow(
                            'component_acl',
                            'joomla_acl',
                            $act,
                            $type,
                            $recordId,
                            $reasons,
                            array('grantedPermission' => 'core.create')
                        );
                    }
                    $reasons[] = $reason('JOOMLA_CREATE_NOT_GRANTED', 'component_acl', 'joomla_acl', $act);
                    break;

                case 'edit':
                    if ($this->authorise('core.edit', $asset)) {
                        return JemAccessDecision::allow(
                            'component_acl',
                            'joomla_acl',
                            $act,
                            $type,
                            $recordId,
                            $reasons,
                            array('grantedPermission' => 'core.edit')
                        );
                    }
                    $reasons[] = $reason('JOOMLA_EDIT_NOT_GRANTED', 'component_acl', 'joomla_acl', $act);

                    $joomlaEditOwn = (bool) $this->authorise('core.edit.own', $asset);
                    if ($edit_own || $joomlaEditOwn) {
                        if (!empty($created_by) && ($userId === $created_by)) {
                            return JemAccessDecision::allow(
                                'ownership',
                                $joomlaEditOwn ? 'joomla_acl' : 'jem_global_setting',
                                $act,
                                $type,
                                $recordId,
                                $reasons,
                                array(
                                    'grantedPermission' => $joomlaEditOwn ? 'core.edit.own' : 'edit_own',
                                    'ownerId' => $created_by,
                                )
                            );
                        }

                        $ownerGrantMismatch = true;
                        $reasons[] = $reason(
                            JemAccessDecision::NOT_RECORD_OWNER,
                            'ownership',
                            $joomlaEditOwn ? 'joomla_acl' : 'jem_global_setting',
                            $act
                        );
                    } else {
                        $reasons[] = $reason('EDIT_OWN_NOT_GRANTED', 'ownership', 'joomla_and_jem', $act);
                    }
                    break;

                case 'publish':
                    if ($this->authorise('core.edit.state', $asset)) {
                        return JemAccessDecision::allow(
                            'component_acl',
                            'joomla_acl',
                            $act,
                            $type,
                            $recordId,
                            $reasons,
                            array('grantedPermission' => 'core.edit.state')
                        );
                    }
                    $reasons[] = $reason('JOOMLA_EDIT_STATE_NOT_GRANTED', 'component_acl', 'joomla_acl', $act);

                    $canAutopublishNew = $autopubl && ($id === 0)
                        && (empty($created_by) || ($userId === $created_by));
                    $canAutopublishOwned = $autopubl && ($edit || $edit_own) && ($id !== 0)
                        && !empty($created_by) && ($userId === $created_by);

                    if ($canAutopublishNew || $canAutopublishOwned) {
                        return JemAccessDecision::allow(
                            'user_control',
                            'jem_autopublish',
                            $act,
                            $type,
                            $recordId,
                            $reasons,
                            array('setting' => $type === 'event' ? 'autopubl' : 'autopublocate')
                        );
                    }
                    $reasons[] = $reason('JEM_AUTOPUBLISH_NOT_GRANTED', 'user_control', 'jem_autopublish', $act);
                    break;

                case 'delete':
                    if ($this->authorise('core.delete', $asset)) {
                        return JemAccessDecision::allow(
                            'component_acl',
                            'joomla_acl',
                            $act,
                            $type,
                            $recordId,
                            $reasons,
                            array('grantedPermission' => 'core.delete')
                        );
                    }
                    $reasons[] = $reason('JOOMLA_DELETE_NOT_GRANTED', 'component_acl', 'joomla_acl', $act);
                    break;
            }
        }

        // JEM groups are the final historical grant path for add/edit/publish.
        $fields = array();
        foreach ($legacyActions as $act) {
            if (in_array($act, array('add', 'edit', 'publish'), true)) {
                $fields[] = $act . $type;
            }
        }

        $jemgroups = empty($fields) ? array() : (array) $this->getJemGroups($fields);
        if ($edit && in_array('edit', $legacyActions, true)) {
            $jemgroups[0] = true;
        }

        if (empty($jemgroups)) {
            $code = $ownerGrantMismatch
                ? JemAccessDecision::NOT_RECORD_OWNER
                : (empty($legacyActions) || empty($fields) ? JemAccessDecision::ACTION_NOT_ALLOWED : JemAccessDecision::JEM_GROUP_ACTION_DENIED);

            return JemAccessDecision::deny(
                $code,
                $ownerGrantMismatch ? 'ownership' : (empty($fields) ? 'component_acl' : 'jem_group'),
                $ownerGrantMismatch ? 'ownership' : (empty($fields) ? 'joomla_acl' : 'jem_group'),
                $resultAction,
                $type,
                $recordId,
                $reasons,
                array('requiredGroupFields' => $fields)
            );
        }

        // A group grant cannot open an empty new-Event form when no category
        // remains available after the category ACL policy is applied.
        if ($type === 'event' && !$recordId && !$categoryIds
            && in_array('add', $legacyActions, true)
            && !$this->getJemCategories('add', 'event')) {
            return JemAccessDecision::deny(
                JemAccessDecision::JEM_GROUP_ACTION_DENIED,
                'category_group',
                'jem_group',
                'add',
                $type,
                0,
                $reasons
            );
        }

        if ($type !== 'event' || (empty($categoryIds) && empty($id) && !in_array('publish', $legacyActions, true))) {
            return JemAccessDecision::allow(
                'jem_group',
                array_keys($jemgroups) === array(0) ? 'jem_global_setting' : 'jem_group',
                $resultAction,
                $type,
                $recordId,
                $reasons,
                array('groupIds' => array_keys($jemgroups))
            );
        }

        $whereCats = empty($categoryIds) ? '' : ' AND c.id IN (' . implode(',', $categoryIds) . ')';
        $levels = array_map('intval', $this->getAuthorisedViewLevels());
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = 'SELECT DISTINCT c.id, c.groupid, c.access, c.published FROM #__jem_categories AS c';

        if (!empty($id)) {
            $query .= ' LEFT JOIN #__jem_cats_event_relations AS rel ON rel.catid = c.id'
                . ' WHERE rel.itemid = ' . $id;
        } else {
            $query .= ' WHERE c.published = 1';
        }

        $query .= $whereCats;
        $db->setQuery($query);
        $cats = (array) $db->loadObjectList();

        $foundIds = array_map(static function ($cat) { return (int) $cat->id; }, $cats);

        if (empty($cats) || array_diff($categoryIds, $foundIds)) {
            $reasons[] = $reason(JemAccessDecision::CATEGORY_NOT_FOUND, 'category', 'jem_category', $resultAction);

            return JemAccessDecision::deny(
                JemAccessDecision::CATEGORY_NOT_FOUND,
                'category',
                'jem_category',
                $resultAction,
                $type,
                $recordId,
                $reasons,
                array('categoryIds' => $categoryIds)
            );
        }

        foreach ($legacyActions as $act) {
            if (!in_array($act, array('add', 'edit', 'publish'), true)) {
                continue;
            }

            $actionGroupIds = array();

            foreach ($jemgroups as $groupId => $group) {
                if ((int) $groupId === 0 && $act === 'edit' && $edit) {
                    $actionGroupIds[] = 0;
                } elseif ((int) $groupId > 0 && !empty($group[$act . 'event'])) {
                    $actionGroupIds[] = (int) $groupId;
                }
            }

            if (JemResourceAclPolicy::allowsLegacyEventCategories(
                $act,
                $cats,
                $actionGroupIds,
                $levels,
                function ($operation, $categoryId) {
                    return $this->getResourceAclDecision('event', $operation, array($categoryId));
                },
                function ($categoryId) {
                    return $this->hasCategoryEventAclRules($categoryId);
                }
            )) {
                $unrestricted = true;

                foreach ($cats as $cat) {
                    if ((int) $cat->groupid > 0 || $this->hasCategoryEventAclRules((int) $cat->id)) {
                        $unrestricted = false;
                        break;
                    }
                }

                return JemAccessDecision::allow(
                    'category_group',
                    $unrestricted ? 'jem_unrestricted_category' : 'jem_group',
                    $act,
                    $type,
                    $recordId,
                    $reasons,
                    array(
                        'categoryIds' => $foundIds,
                        'groupIds' => $actionGroupIds,
                    )
                );
            }
        }

        $inaccessibleCategory = false;
        $restrictedCategory = false;

        foreach ($cats as $cat) {
            $inaccessibleCategory = $inaccessibleCategory
                || !in_array((int) $cat->access, $levels, true);
            $restrictedCategory = $restrictedCategory || (int) $cat->groupid > 0;
        }

        $code = $inaccessibleCategory
            ? JemAccessDecision::CATEGORY_VIEW_DENIED
            : ($restrictedCategory ? JemAccessDecision::JEM_GROUP_REQUIRED : JemAccessDecision::JEM_GROUP_ACTION_DENIED);

        $reasons[] = $reason($code, 'category_group', 'jem_group', $resultAction);

        return JemAccessDecision::deny(
            $code,
            $inaccessibleCategory ? 'category_view_level' : 'category_group',
            $inaccessibleCategory ? 'joomla_view_level' : 'jem_group',
            $resultAction,
            $type,
            $recordId,
            $reasons,
            array(
                'categoryIds' => array_map(static function ($cat) { return (int) $cat->id; }, $cats),
                'groupIds' => array_keys($jemgroups),
            )
        );
    }

    /**
     * Backwards-compatible boolean permission API.
     *
     * All existing JEM, module and plugin calls keep the same signature and a
     * strict boolean result. New code that needs the blocking reason should call
     * getAccessDecision() instead.
     */
    public function can($action, $type, $id = false, $created_by = false, $categoryIds = false)
    {
        return $this->getAccessDecision($action, $type, $id, $created_by, $categoryIds)->isAllowed();
    }

    /**
     * Return the tri-state granular Joomla ACL result for one operation.
     */
    private function getResourceAclDecision($type, $operation, array $categoryIds)
    {
        $groups = array_map('intval', (array) $this->getAuthorisedGroups());

        return JemResourceAclPolicy::decide(
            $type,
            $operation,
            $categoryIds,
            static function ($action, $asset) use ($groups) {
                return Access::getAssetRules($asset, true, true)->allow($action, $groups);
            }
        );
    }

    /**
     * Category and ancestor Event rules take precedence over JEM Group fallback.
     * Component rules are intentionally excluded: they are handled by decide().
     */
    private function hasCategoryEventAclRules($categoryId)
    {
        $rules = Access::getAssetRules('com_jem.category.' . (int) $categoryId, true, false)->getData();

        foreach ($rules as $action => $identities) {
            if (strpos($action, 'jem.events.') === 0 && $identities->getData()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Load authoritative category relations for an existing Event.
     */
    private function getEventCategoryIdsForAcl($eventId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('catid'))
            ->from($db->quoteName('#__jem_cats_event_relations'))
            ->where($db->quoteName('itemid') . ' = ' . (int) $eventId);
        $db->setQuery($query);

        return array_values(array_unique(array_filter(array_map('intval', (array) $db->loadColumn()))));
    }

}

/**
 * JEM user class with additional functions.
 * Compatible with Joomla since 3.4.0.
 *
 * @package JEM
 *
 * @see JemUserAbstract
 */
class JemUser extends JemUserAbstract
{
    static function getInstance($id = 0, ?JUserWrapperHelper $userHelper = null)
    {
        // we don't need this helper
        return parent::_getInstance($id);
    }
}
