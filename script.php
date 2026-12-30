<?php
/**
 * @version    5.0.0
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Uri\Uri;

use Joomla\CMS\Table\Menu;

use Joomla\CMS\Factory;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Access\Rules;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Table\Table;
use Joomla\Registry\Registry;
use Joomla\CMS\Version;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;
use Joomla\Filesystem\Path;


/**
 * Script file of JEM component
 */
class com_jemInstallerScript
{
    private $oldRelease = "";
    private $newRelease = "";
    private $useJemConfig = false; // set to true if we moved values from settings to config table

    /**
     * Method to install the component
     *
     * @return void
     */
    public function install($parent)
    {
        $this->loadInstallerLanguage();

        $error = array(
            'summary' => 0,
            'folders' => 0
        );

        $this->useJemConfig = true;

        $this->getHeader();
        ?>

        <h2><?php
            echo Text::_('COM_JEM_INSTALL_STATUS'); ?>:</h2>
        <h3><?php
            echo Text::_('COM_JEM_INSTALL_CHECK_FOLDERS'); ?>:</h3>

        <?php
        $imageDir = "/images/jem";
        $createDirs = array(
            $imageDir,
            $imageDir . '/categories',
            $imageDir . '/categories/small',
            $imageDir . '/events',
            $imageDir . '/events/small',
            $imageDir . '/links',
            $imageDir . '/links/small',
            $imageDir . '/venues',
            $imageDir . '/venues/small'
        );

        // Check for existance of /images/jem directory
        if (is_dir(JPATH_SITE . $createDirs[0])) {
            echo "<p><span style='color:green;'>" . Text::_('COM_JEM_INSTALL_SUCCESS') . ":</span> " .
                Text::sprintf('COM_JEM_INSTALL_DIRECTORY_EXISTS_SKIP', $createDirs[0]) . "</p>";
        } else {
            echo "<p><span style='color:orange;'>" . Text::_('COM_JEM_INSTALL_INFO') . ":</span> " .
                Text::sprintf('COM_JEM_INSTALL_DIRECTORY_NOT_EXISTS', $createDirs[0]) . "</p>";
            echo "<p>" . Text::_('COM_JEM_INSTALL_DIRECTORY_TRY_CREATE') . ":</p>";

            echo "<ul>";
            // Folder creation
            foreach ($createDirs as $directory) {
                if (Folder::create(JPATH_SITE . $directory)) {
                    echo "<li><span style='color:green;'>" . Text::_('COM_JEM_INSTALL_SUCCESS') . ":</span> " .
                        Text::sprintf('COM_JEM_INSTALL_DIRECTORY_CREATED', $directory) . "</li>";
                } else {
                    echo "<li><span style='color:red;'>" . Text::_('COM_JEM_INSTALL_ERROR') . ":</span> " .
                        Text::sprintf('COM_JEM_INSTALL_DIRECTORY_NOT_CREATED', $directory) . "</li>";
                    $error['folders']++;
                }
            }
            echo "</ul>";
        }

        if ($error['folders']) {
            echo "<p>" . Text::_('COM_JEM_INSTALL_DIRECTORY_CHECK_EXISTANCE') . "</p>";
        }

        echo "<h3>" . Text::_('COM_JEM_INSTALL_SETTINGS') . "</h3>";

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('*')->from('#__jem_config');
        $db->setQuery($query);
        $conf = $db->loadAssocList();

        if (count($conf)) {
            echo "<p><span style='color:green;'>" . Text::_('COM_JEM_INSTALL_SUCCESS') . ":</span> " .
                Text::_('COM_JEM_INSTALL_FOUND_SETTINGS') . "</p>";
        }

        echo "<h3>" . Text::_('COM_JEM_INSTALL_SUMMARY') . "</h3>";

        foreach ($error as $k => $v) {
            if ($k != 'summary') {
                $error['summary'] += $v;
            }
        }

        if ($error['summary']) {
            ?>
            <p style='color: red;'>
                <b><?php echo Text::_('COM_JEM_INSTALL_INSTALLATION_NOT_SUCCESSFUL'); ?></b>
            </p>
            <?php
        } else {
            ?>
            <p style='color: green;'>
                <b><?php echo Text::_('COM_JEM_INSTALL_INSTALLATION_SUCCESSFUL'); ?></b>
            </p> <?php
        }

        $param_array = array(
            "event_comunoption" => "0",
            "event_comunsolution" => "0",
            "event_show_attendeenames" => "2",
            "event_show_more_attendeedetails" => "0",
            "event_show_venue_name" => "1",
            "event_show_category" => "1",
            "event_link_category" => "1",
            "event_show_author" => "1",
            "event_lg" => "",
            "event_link_author" => "1",
            "event_show_contact" => "1",
            "event_link_contact" => "1",
            "event_show_description" => "1",
            "event_show_detailsadress" => "1",
            "event_show_detailstitle" => "1",
            "event_show_detlinkvenue" => "1",
            "event_show_hits" => "0",
            "event_show_publish_state" => "0",
            "event_show_locdescription" => "1",
            "event_show_mapserv" => "0",
            "event_show_print_icon" => "1",
            "event_show_email_icon" => "1",
            "event_show_ical_icon" => "1",
            "event_tld" => "",
            "editevent_show_meta_option" => "0",
            "editevent_show_attachment_tab" => "0",
            "editevent_show_other_tab" => "0",
            "global_display" => "1",
            "global_editevent_starttime_limit" => "0",
            "global_editevent_endtime_limit" => "23",
            "global_editevent_minutes_block" => "5",
            "global_regname" => "1",
            "global_show_archive_icon" => "1",
            "global_show_filter" => "1",
            "global_show_email_icon" => "1",
            "global_show_ical_icon" => "1",
            "global_show_icons" => "1",
            "global_show_locdescription" => "1",
            "global_show_print_icon" => "1",
            "global_show_timedetails" => "1",
            "global_show_detailsadress" => "1",
            "global_show_detlinkvenue" => "1",
            "global_show_listevents" => "1",
            "global_show_mapserv" => "0",
            "global_tld" => "",
            "global_lg" => "",
            "global_cleanup_db_on_uninstall" => "0",
            "global_cleanup_images_on_uninstall" => "0"
        );

        $this->setGlobalAttribs($param_array);
    }

    /**
     * method to uninstall the component
     *
     * @return void
     */
    function uninstall($parent)
    {
        $this->loadInstallerLanguage();

        $this->getHeader(); ?>
        <h2><?php echo Text::_('COM_JEM_UNINSTALL_STATUS'); ?>:</h2>
        <p><?php echo Text::_('COM_JEM_UNINSTALL_TEXT'); ?></p>
        <?php

        $this->useJemConfig = true; 
        $globalParams = $this->getGlobalParams();
        $cleanupDatabase = $globalParams->get('global_cleanup_db_on_uninstall', 0);
        $cleanupImages = $globalParams->get('global_cleanup_images_on_uninstall', 0);

        if (!empty($cleanupDatabase)) {
            // The administrator explicitly requested removal of JEM data.
            $this->removeJemMenuItems();
            $this->removeAllJemTables();
        } else {
            // prevent dead links on frontend
            $this->disableJemMenuItems();
        }

        if (!empty($cleanupImages)) {
            $imageDir = Path::clean(JPATH_SITE . '/images/jem');
            if (is_dir($imageDir)) {
                Folder::delete($imageDir);
            }
        }
    }

    /**
     * method to update the component
     *
     * @return void
     */
    function update($parent)
    {
        $this->loadInstallerLanguage();

        $this->getHeader(); ?>
        <h2><?php echo Text::_('COM_JEM_UPDATE_STATUS'); ?>:</h2>
        <p><?php echo Text::sprintf('COM_JEM_UPDATE_TEXT', $parent->getManifest()->version); ?></p>
        <?php
    }

    /**
     * method to run before an install/update/uninstall method
     * (it seams method is not called on uninstall)
     *
     * @return void
     */
    public function preflight($type, $parent)
    {
        $this->loadInstallerLanguage();

        $app = Factory::getApplication();
        
        // Verify that we are in Joomla 5.4 or Joomla 6.
        if (version_compare(JVERSION, '5.4.0', 'lt') || version_compare(JVERSION, '7.0.0', 'ge')) {
            $app->enqueueMessage(Text::sprintf('COM_JEM_PREFLIGHT_WRONG_JOOMLA_VERSION', '5.4.0 / 6.x', JVERSION), 'error');
            return false;
        }

        // Minimum required PHP version
        $minPhpVersion = "8.3.0";

        // Abort if PHP release is older than required version
        if (version_compare(PHP_VERSION, $minPhpVersion, '<')) {
            $app->enqueueMessage(Text::sprintf('COM_JEM_PREFLIGHT_WRONG_PHP_VERSION', $minPhpVersion, PHP_VERSION), 'error');
            return false;
        }

        $this->newRelease = (string)$parent->getManifest()->version;

        // abort if the release being installed is not newer than the currently installed version
        if (strtolower($type) == 'update') {
            // Installed component version
            $this->oldRelease = $this->getParam('version');

            $minUpgradeVersion = '4.4.0';

            if ($this->oldRelease !== '' && version_compare($this->oldRelease, $minUpgradeVersion, 'lt')) {
                $app->enqueueMessage(Text::sprintf('COM_JEM_PREFLIGHT_UNSUPPORTED_UPGRADE_VERSION', $minUpgradeVersion, $this->oldRelease), 'error');
                return false;
            }
            
            if ($this->oldRelease !== '' && version_compare($this->newRelease, $this->oldRelease, 'lt')) {
                $app->enqueueMessage(Text::sprintf('COM_JEM_PREFLIGHT_INCORRECT_VERSION_SEQUENCE', $this->oldRelease, $this->newRelease), 'error');
                return false;
            }

            if ($this->oldRelease !== '') {
                // Check and remove obsolete files and folder
                $this->deleteObsoleteFiles();
                $this->deleteObsoleteUpdateSqlFiles();

                // Check columns in database
                $this->checkColumnsIntoDatabase();

                // Ensure css files are (over)writable
                $this->makeFilesWritable();

                // Initialize schema table if necessary
                $this->initializeSchema($this->oldRelease);
            }
        }

        // $type is the type of change (install, update or discover_install)
        echo '<p>' . Text::_('COM_JEM_PREFLIGHT_' . strtoupper($type) . '_TEXT') . '</p>';
    }

    /**
     * Method to run after an install/update/uninstall method
     * (it seams method is not called on uninstall)
     *
     * @return void
     */
    function postflight($type, $parent)
    {
        $this->loadInstallerLanguage();

        // $type is the type of change (install, update or discover_install)
        echo '<p>' . Text::_('COM_JEM_POSTFLIGHT_' . strtoupper($type) . '_TEXT') . '</p>';

        $type = strtolower($type);

        if ($type == 'install') {
            $this->fixJemMenuItems();
        }

        if (in_array($type, array('install', 'update', 'discover_install'), true)) {
            $this->removeObsoleteAdminHelpMenuItem();
            $this->repairAdminMenuQuickTasks();
            $this->repairGeneratedTypeMenuItems();
            $this->repairDefaultWeekendRule();
            $this->repair501SchemaFallback();
            $this->repair502SchemaParity();
            $this->normaliseTypeLanguages();
            $this->repairDefaultDayTypes();
            $this->repairModuleStatusSettings();
            $this->migrateEventContactLink($type === 'install');
            $this->repairLegacyRecurrenceRoots();
            $this->rebuildEventUtcDates();
            $this->migrateBackendAcl($type === 'update');
        }
    }

    /**
     * Preserve the global behaviour of older templates once, including upgrades
     * from builds where only the unused Link Contact default was stored.
     */
    private function migrateEventContactLink(bool $install): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $marker = 'event_contact_link_migrated';
        $table = $db->quoteName('#__jem_config');
        $key = $db->quoteName('keyname');
        $value = $db->quoteName('value');
        $db->transactionStart();
        try {
            $settings = $db->setQuery(
                "SELECT $key, $value FROM $table WHERE $key IN ('globalattribs', " . $db->quote($marker) . ') FOR UPDATE'
            )->loadAssocList('keyname', 'value');
            $params = json_decode((string) ($settings['globalattribs'] ?? ''));
            if (!isset($settings[$marker]) && is_object($params)) {
                // Older views defaulted to no link when the form setting was absent.
                if (!$install || property_exists($params, 'event_show_contact_link')) {
                    $params->event_link_contact = !empty($params->event_show_contact_link) ? '1' : '0';
                    unset($params->event_show_contact_link);
                    $json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $db->setQuery("UPDATE $table SET $value = " . $db->quote($json) . " WHERE $key = 'globalattribs'")->execute();
                }
                $db->setQuery("INSERT INTO $table ($key, $value) VALUES (" . $db->quote($marker) . ", '1')")->execute();
            }
            $db->transactionCommit();
        } catch (Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
    }

    /**
     * Retain the legacy language column while making all Type entities language-neutral.
     *
     * Runs after schema repair, including reinstalls of the same prerelease version.
     * Does not alter base languages, translations, identities, publication or access.
     *
     * @return void
     */
    private function normaliseTypeLanguages()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        if (!in_array($db->replacePrefix('#__jem_types'), $db->getTableList(), true)) {
            return;
        }

        $language = $db->quoteName('language');
        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__jem_types'))
                ->set($language . ' = ' . $db->quote('*'))
                ->where('(' . $language . ' <> ' . $db->quote('*') . ' OR ' . $language . ' IS NULL)')
        )->execute();
    }

    /**
     * Merge equivalent default Day types left by reinstalls, preserving the oldest ID.
     *
     * References and duplicate rows change in one transaction per alias. Conflicting
     * settings or checked-out records are retained for an administrator to review.
     *
     * @return void
     */
    private function repairDefaultDayTypes(): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $tables = $db->getTableList();
        foreach (array('#__jem_types', '#__jem_special_days') as $table) {
            if (!in_array($db->replacePrefix($table), $tables, true)) {
                return;
            }
        }

        foreach (array('weekend', 'public-holiday') as $alias) {
            $started = false;
            try {
                $db->transactionStart();
                $started = true;
                $query = $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__jem_types'))
                    ->where($db->quoteName('entity') . ' = 4')
                    ->where($db->quoteName('alias') . ' = ' . $db->quote($alias))
                    ->order($db->quoteName('id') . ' ASC');
                $rows = $db->setQuery((string) $query . ' FOR UPDATE')->loadAssocList();
                if (count($rows) < 2) {
                    $db->transactionCommit();
                    continue;
                }

                foreach ($db->getTableCreate(array('#__jem_types', '#__jem_special_days')) as $definition) {
                    if (!preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $definition)) {
                        throw new RuntimeException('Day type repair requires transactional tables.');
                    }
                }

                $ids = array_map('intval', array_column($rows, 'id'));
                $original = $rows[0];
                $settings = $this->defaultDayTypeSettings($original);
                $conflict = false;
                foreach ($rows as $row) {
                    if (!empty($row['checked_out']) || $this->defaultDayTypeSettings($row) !== $settings) {
                        $conflict = true;
                        break;
                    }
                }

                // Do not invalidate an editor's selected type while its Special Day is open.
                $query = $db->getQuery(true)
                    ->select($db->quoteName('checked_out'))
                    ->from($db->quoteName('#__jem_special_days'))
                    ->where($db->quoteName('day_type_id') . ' IN (' . implode(',', $ids) . ')');
                $checkouts = $db->setQuery((string) $query . ' FOR UPDATE')->loadColumn();
                $conflict = $conflict || (bool) array_filter($checkouts);
                if ($conflict) {
                    $db->transactionRollback();
                    $started = false;
                    Factory::getApplication()->enqueueMessage(
                        Text::sprintf('COM_JEM_INSTALL_DAY_TYPES_CONFLICT', $alias, implode(', ', $ids)),
                        'warning'
                    );
                    continue;
                }

                $duplicateIds = implode(',', array_slice($ids, 1));
                $db->setQuery(
                    $db->getQuery(true)
                        ->update($db->quoteName('#__jem_special_days'))
                        ->set($db->quoteName('day_type_id') . ' = ' . (int) $original['id'])
                        ->where($db->quoteName('day_type_id') . ' IN (' . $duplicateIds . ')')
                )->execute();
                $db->setQuery(
                    $db->getQuery(true)
                        ->delete($db->quoteName('#__jem_types'))
                        ->where($db->quoteName('entity') . ' = 4')
                        ->where($db->quoteName('id') . ' IN (' . $duplicateIds . ')')
                )->execute();
                $db->transactionCommit();
            } catch (Throwable $error) {
                if ($started) {
                    $db->transactionRollback();
                }
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('COM_JEM_INSTALL_DAY_TYPES_REPAIR_FAILED', $alias),
                    'warning'
                );
            }
        }
    }

    /**
     * Compare Day type behaviour without treating creation/audit metadata as settings.
     *
     * JSON key order and omitted default flags do not make equivalent types different.
     * Unknown fields and attributes are retained so future settings are not discarded.
     *
     * @param array $type Stored type row.
     * @return array Normalised settings used only for comparison; stored values are unchanged.
     */
    private function defaultDayTypeSettings(array $type): array
    {
        foreach (array('id', 'created', 'created_by', 'modified', 'modified_by', 'checked_out', 'checked_out_time') as $field) {
            unset($type[$field]);
        }
        $type = array_map(static fn ($value) => (string) ($value ?? ''), $type);

        // Associative JSON objects can be serialized in a different key order.
        $sortKeys = static function (array $values) use (&$sortKeys): array {
            foreach ($values as &$value) {
                if (is_array($value)) {
                    $value = $sortKeys($value);
                }
            }
            unset($value);
            if (!array_is_list($values)) {
                ksort($values);
            }
            return $values;
        };
        foreach (array('attribs', 'translations') as $field) {
            $value = json_decode($type[$field] ?: '{}', true);
            if (is_array($value)) {
                if ($field === 'attribs') {
                    $value['block_events'] = (int) ($value['block_events'] ?? 0) === 1;
                    $value['show_dates_default'] = (int) ($value['show_dates_default'] ?? 1) !== 0;
                }
                $type[$field] = $sortKeys($value);
            }
        }

        return $type;
    }

    /**
     * Repair the shipped weekend rule when a prerelease already recorded the
     * 5.0.1 schema or an older installation retained an undated default row.
     *
     * @return void
     */
    private function repairDefaultWeekendRule()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        if (!in_array($db->replacePrefix('#__jem_special_days'), $db->getTableList(), true)) {
            return;
        }

        $startDate = $db->quoteName('start_date');
        $endDate = $db->quoteName('end_date');
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jem_special_days'))
            ->set($startDate . ' = ' . $db->quote('1900-01-01'))
            ->set($endDate . ' = ' . $db->quote('2100-12-31'))
            ->where($db->quoteName('alias') . ' = ' . $db->quote('weekend'))
            ->where($db->quoteName('weekdays') . ' IN (' . $db->quote('0,6') . ', ' . $db->quote('6,0') . ')')
            ->where('('
                . $startDate . ' IS NULL'
                . ' OR ' . $startDate . ' = ' . $db->quote('0000-00-00')
                . ' OR ' . $endDate . ' IS NULL'
                . ' OR ' . $endDate . ' = ' . $db->quote('0000-00-00')
                . ' OR (' . $startDate . ' = ' . $db->quote('2026-01-01')
                    . ' AND ' . $endDate . ' = ' . $db->quote('2030-12-31') . ')'
            . ')');
        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Ensure event status module defaults exist when a prerelease update has
     * already recorded the current numeric schema version.
     *
     * @return void
     */
    private function repairModuleStatusSettings()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        if (!in_array($db->replacePrefix('#__jem_config'), $db->getTableList(), true)) {
            return;
        }

        $defaults = array(
            'module_status_ribbons' => '1',
            'module_status_ribbon_position' => 'diagonal_ascending',
            'module_status_ribbon_scale' => '100',
            'module_status_ribbon_side_margin' => '0',
            'module_status_last_places_threshold' => '10',
            'module_status_new_days' => '7',
            'module_status_active_cancelled' => '1',
            'module_status_active_postponed' => '1',
            'module_status_active_rescheduled' => '1',
            'module_status_active_moved_online' => '1',
            'module_status_active_preorder' => '1',
            'module_status_active_soldout' => '1',
            'module_status_active_waitinglist' => '1',
            'module_status_active_last_places' => '1',
            'module_status_active_new' => '1',
            'module_status_active_open' => '0',
            'module_status_color_cancelled_bg' => '#b3261ee6',
            'module_status_color_cancelled_text' => '#ffffff',
            'module_status_color_postponed_bg' => '#b55b00e6',
            'module_status_color_postponed_text' => '#ffffff',
            'module_status_color_rescheduled_bg' => '#2456a5e6',
            'module_status_color_rescheduled_text' => '#ffffff',
            'module_status_color_moved_online_bg' => '#247a3de6',
            'module_status_color_moved_online_text' => '#ffffff',
            'module_status_color_preorder_bg' => '#b55b00e6',
            'module_status_color_preorder_text' => '#ffffff',
            'module_status_color_soldout_bg' => '#b3261ee6',
            'module_status_color_soldout_text' => '#ffffff',
            'module_status_color_waitinglist_bg' => '#b55b00e6',
            'module_status_color_waitinglist_text' => '#ffffff',
            'module_status_color_last_places_bg' => '#b55b00e6',
            'module_status_color_last_places_text' => '#ffffff',
            'module_status_color_new_bg' => '#2456a5e6',
            'module_status_color_new_text' => '#ffffff',
            'module_status_color_open_bg' => '#247a3de6',
            'module_status_color_open_text' => '#ffffff',
        );

        foreach ($defaults as $key => $value) {
            $query = $db->getQuery(true)
                ->insert($db->quoteName('#__jem_config'))
                ->columns($db->quoteName(array('keyname', 'value')))
                ->values($db->quote($key) . ', ' . $db->quote($value));
            $db->setQuery(str_replace('INSERT INTO', 'INSERT IGNORE INTO', (string) $query))->execute();
        }
    }

    /**
     * Repair legacy recurrence instances which point to an unrelated event.
     *
     * A root is changed only when one unique event matches the complete
     * recurrence definition and stable event identity. Ambiguous or genuinely
     * orphaned data is left untouched for an administrator to review.
     *
     * @return void
     */
    private function repairLegacyRecurrenceRoots()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        if (!in_array($db->replacePrefix('#__jem_events'), $db->getTableList(), true)) {
            return;
        }

        $query = $db->getQuery(true)
            ->select(array(
                'child.id', 'child.locid', 'child.title', 'child.alias', 'child.created_by', 'child.dates',
                'child.recurrence_number', 'child.recurrence_type', 'child.recurrence_limit_date',
                'child.recurrence_byday', 'child.recurrence_bylastday',
            ))
            ->from($db->quoteName('#__jem_events', 'child'))
            ->join(
                'LEFT',
                $db->quoteName('#__jem_events', 'parent')
                . ' ON ' . $db->quoteName('parent.id') . ' = ' . $db->quoteName('child.recurrence_first_id')
            )
            ->where($db->quoteName('child.recurrence_first_id') . ' > 0')
            ->where(
                '(' . $db->quoteName('parent.id') . ' IS NULL'
                . ' OR ' . $db->quoteName('parent.recurrence_first_id') . ' <> 0'
                . ' OR ' . $db->quoteName('parent.recurrence_type') . ' = 0'
                . ' OR ' . $db->quoteName('parent.recurrence_number') . ' = 0)'
            );
        $db->setQuery($query);

        foreach ((array) $db->loadObjectList() as $child) {
            $candidateQuery = $db->getQuery(true)
                ->select($db->quoteName('root.id'))
                ->from($db->quoteName('#__jem_events', 'root'))
                ->where($db->quoteName('root.recurrence_first_id') . ' = 0')
                ->where($db->quoteName('root.recurrence_type') . ' = ' . (int) $child->recurrence_type)
                ->where($db->quoteName('root.recurrence_number') . ' = ' . (int) $child->recurrence_number)
                ->where($db->quoteName('root.locid') . ' = ' . (int) $child->locid)
                ->where($db->quoteName('root.created_by') . ' = ' . (int) $child->created_by)
                ->where($db->quoteName('root.title') . ' = ' . $db->quote((string) $child->title))
                ->where($db->quoteName('root.alias') . ' = ' . $db->quote((string) $child->alias))
                ->where($db->quoteName('root.recurrence_byday') . ' = ' . $db->quote((string) $child->recurrence_byday))
                ->where($db->quoteName('root.recurrence_bylastday') . ' = ' . $db->quote((string) $child->recurrence_bylastday))
                ->where($db->quoteName('root.dates') . ' <= ' . $db->quote((string) $child->dates));

            if ($child->recurrence_limit_date === null) {
                $candidateQuery->where($db->quoteName('root.recurrence_limit_date') . ' IS NULL');
            } else {
                $candidateQuery->where(
                    $db->quoteName('root.recurrence_limit_date') . ' = '
                    . $db->quote((string) $child->recurrence_limit_date)
                );
            }

            $db->setQuery($candidateQuery);
            $candidateIds = array_map('intval', (array) $db->loadColumn());

            if (count($candidateIds) !== 1) {
                continue;
            }

            $update = $db->getQuery(true)
                ->update($db->quoteName('#__jem_events'))
                ->set($db->quoteName('recurrence_first_id') . ' = ' . $candidateIds[0])
                ->where($db->quoteName('id') . ' = ' . (int) $child->id);
            $db->setQuery($update);
            $db->execute();
        }
    }

    /**
     * Initialise the granular backend ACL without removing existing rules.
     *
     * @param   boolean  $preserveLegacyManage  True for an update.
     *
     * @return void
     */
    private function migrateBackendAcl($preserveLegacyManage)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $asset = Table::getInstance('Asset');

        if (!$asset->loadByName('com_jem')) {
            return;
        }

        $rules = new Rules((string) $asset->rules);
        $rulesData = $rules->getData();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__usergroups'));
        $db->setQuery($query);
        $groupIds = array_map('intval', (array) $db->loadColumn());

        $sourceActions = array(
            'core.options'          => 'core.options',
            'jem.events.access'     => 'core.manage',
            'jem.events.create'     => 'core.create',
            'jem.events.delete'     => 'core.delete',
            'jem.events.edit'         => 'core.edit',
            'jem.events.edit.state'   => 'core.edit.state',
            'jem.events.edit.own'     => 'core.edit.own',
            'jem.events.edit.created' => 'core.edit',
            'jem.venues.access'       => 'core.manage',
            'jem.venues.create'       => 'core.create',
            'jem.venues.delete'       => 'core.delete',
            'jem.venues.edit'         => 'core.edit',
            'jem.venues.edit.state'   => 'core.edit.state',
            'jem.venues.edit.own'     => 'core.edit.own',
            'jem.venues.edit.created' => 'core.edit',
            'jem.attendees.manage'  => 'core.edit',
            'jem.tools.manage'      => 'core.admin',
        );
        $changed = false;

        foreach ($groupIds as $groupId) {
            $legacyManager = $preserveLegacyManage
                && Access::checkGroup($groupId, 'core.manage', 'com_jem');

            foreach ($sourceActions as $targetAction => $sourceAction) {
                $existing = isset($rulesData[$targetAction])
                    ? $rulesData[$targetAction]->allow($groupId)
                    : null;

                if ($existing !== null) {
                    continue;
                }

                if (!$legacyManager && !Access::checkGroup($groupId, $sourceAction, 'com_jem')) {
                    continue;
                }

                $rules->mergeAction($targetAction, array($groupId => true));
                $changed = true;
            }
        }

        if (!$changed) {
            return;
        }

        $asset->rules = (string) $rules;

        if (!$asset->check() || !$asset->store()) {
            Factory::getApplication()->enqueueMessage(
                Text::_('COM_JEM_INSTALL_BACKEND_ACL_MIGRATION_FAILED'),
                'warning'
            );

            return;
        }

        Access::clearStatics();
        Factory::getApplication()->enqueueMessage(
            Text::_($preserveLegacyManage
                ? 'COM_JEM_INSTALL_BACKEND_ACL_MIGRATED'
                : 'COM_JEM_INSTALL_BACKEND_ACL_INITIALISED'),
            'notice'
        );
    }

    /**
     * Align known legacy schema variants when an RC/beta skips versioned SQL.
     *
     * Only JEM-owned columns and recognised legacy indexes are changed.
     * Preserve unknown creation dates and any custom indexes.
     *
     * @return void
     */
    private function repair502SchemaParity(): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $tables = $db->getTableList();

        foreach (['categories', 'types', 'special_days', 'register'] as $suffix) {
            $table = '#__jem_' . $suffix;

            if (!in_array($db->replacePrefix($table), $tables, true)) {
                continue;
            }

            $columns = $db->getTableColumns($table, false);
            $changes = [];

            if ($suffix === 'categories' && !isset($columns['image_as_default'])) {
                $changes[] = "ADD COLUMN `image_as_default` TINYINT(1) NOT NULL DEFAULT '0'";
            }

            if ($suffix === 'types' && isset($columns['name']) && $columns['name']->Default === null) {
                $changes[] = "ALTER COLUMN `name` SET DEFAULT ''";
            }

            if ($suffix === 'register') {
                // Stored IP hashes use 71 characters. Match author_ip without narrowing custom columns.
                $ip = $columns['uip'] ?? null;
                if (
                    !preg_match('/^varchar\((\d+)\)$/i', $ip->Type ?? '', $width)
                    || $ip->Null !== 'NO'
                    || $ip->Default !== ''
                    || $ip->Extra !== ''
                ) {
                    Log::add(
                        'Check the non-standard or missing jem_register.uip column for IP hash storage.',
                        Log::WARNING,
                        'com_jem'
                    );
                } elseif ((int) $width[1] < 80) {
                    $changes[] = "MODIFY `uip` VARCHAR(80) NOT NULL DEFAULT ''";
                }
            }

            if ($suffix === 'special_days') {
                if (isset($columns['weekdays']) && strtolower($columns['weekdays']->Type) === 'varchar(30)') {
                    $changes[] = "MODIFY `weekdays` VARCHAR(32) NOT NULL DEFAULT ''";
                }

                if (isset($columns['created']) && strtolower($columns['created']->Type) === 'datetime'
                    && ($columns['created']->Null !== 'YES'
                        || !in_array(strtolower((string) $columns['created']->Default), ['current_timestamp()', 'current_timestamp'], true))) {
                    $changes[] = 'MODIFY `created` DATETIME NULL DEFAULT CURRENT_TIMESTAMP';
                }

                $indexes = [];
                foreach ($db->getTableKeys($table) as $key) {
                    $indexes[$key->Key_name][(int) $key->Seq_in_index] = $key->Column_name;
                }

                foreach ([
                    'idx_day_type' => ['day_type'],
                    'idx_published_dates' => ['published', 'start_date', 'end_date'],
                    'idx_checkout' => ['checked_out'],
                ] as $name => $fields) {
                    if (!isset($indexes[$name])) {
                        $changes[] = 'ADD INDEX ' . $db->quoteName($name)
                            . ' (' . implode(', ', $db->quoteName($fields)) . ')';
                    }
                }

                foreach ([
                    'idx_type' => ['day_type'],
                    'idx_dates' => ['start_date', 'end_date'],
                    'idx_published' => ['published'],
                ] as $name => $fields) {
                    if (isset($indexes[$name])) {
                        ksort($indexes[$name]);
                        if (array_values($indexes[$name]) === $fields) {
                            $changes[] = 'DROP INDEX ' . $db->quoteName($name);
                        }
                    }
                }
            }

            if ($changes !== []) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ' . implode(', ', $changes))->execute();
            }
        }
    }

    /**
     * Secondary repair for a partially restored JEM 5.0.1 schema.
     *
     * Joomla owns the normal schema lifecycle through jem.xml,
     * install.mysql.utf8.sql and the versioned update SQL files. This fallback
     * restores explicitly listed missing fields, including attachment audit
     * fields introduced in 5.0.2, when a recorded newer/beta schema skips them.
     * Never replay complete historical SQL files here.
     *
     * @return void
     */
    private function repair501SchemaFallback()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $existingTables = $db->getTableList();
        $definitionsByTable = array(
            '#__jem_events' => array(
                'timezone_mode' => "VARCHAR(10) NOT NULL DEFAULT 'joomla' AFTER `endtimes`",
                'timezone'      => "VARCHAR(64) NOT NULL DEFAULT '' AFTER `timezone_mode`",
                'start_utc'     => "DATETIME NULL DEFAULT NULL AFTER `timezone`",
                'end_utc'       => "DATETIME NULL DEFAULT NULL AFTER `start_utc`",
                'last_visit'    => "DATETIME NULL DEFAULT NULL AFTER `hits`",
                'series_id'     => "INT(11) UNSIGNED NULL DEFAULT NULL AFTER `recurrence_bylastday`",
                'series_order'  => "INT(11) UNSIGNED NOT NULL DEFAULT '0' AFTER `series_id`",
            ),
            '#__jem_venues' => array(
                'district' => "VARCHAR(100) NOT NULL DEFAULT '' AFTER `city`",
                'level'    => "VARCHAR(100) NOT NULL DEFAULT '' AFTER `district`",
                'capacity' => "INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `level`",
                'timezone' => "VARCHAR(64) NOT NULL DEFAULT '' AFTER `country`",
                'email'    => "VARCHAR(254) NOT NULL DEFAULT '' AFTER `timezone`",
                'phone'    => "VARCHAR(50) NOT NULL DEFAULT '' AFTER `email`",
                'mobile'   => "VARCHAR(50) NOT NULL DEFAULT '' AFTER `phone`",
            ),
            '#__jem_attachments' => array(
                'modified'     => "DATETIME NULL DEFAULT NULL AFTER `created_by`",
                'modified_by'  => "INT(11) NOT NULL DEFAULT '0' AFTER `modified`",
                'downloads'     => "INT(11) UNSIGNED NOT NULL DEFAULT '0' AFTER `created_by`",
                'last_download' => "DATETIME NULL DEFAULT NULL AFTER `downloads`",
            ),
            '#__jem_types' => array(
                'language' => "CHAR(7) NOT NULL DEFAULT '*'",
            ),
        );

        foreach ($definitionsByTable as $table => $definitions) {
            $resolvedTable = $db->replacePrefix($table);
            if (!in_array($resolvedTable, $existingTables, true)) {
                continue;
            }

            $columns = array_change_key_case($db->getTableColumns($resolvedTable, false), CASE_LOWER);
            foreach ($definitions as $column => $definition) {
                if (!isset($columns[$column])) {
                    $db->setQuery(
                        'ALTER TABLE ' . $db->quoteName($table)
                        . ' ADD COLUMN ' . $db->quoteName($column) . ' ' . $definition
                    );
                    $db->execute();
                }
            }
        }

        $eventTable = $db->replacePrefix('#__jem_events');
        if (in_array($eventTable, $existingTables, true)) {
            $keys = $db->getTableKeys($eventTable);
            $keyNames = array();
            foreach ((array) $keys as $name => $key) {
                if (is_string($name)) {
                    $keyNames[] = $name;
                }
                if (is_object($key)) {
                    foreach (array('Key_name', 'key_name', 'name') as $property) {
                        if (isset($key->$property)) {
                            $keyNames[] = (string) $key->$property;
                        }
                    }
                }
            }
            if (!in_array('idx_start_utc', $keyNames, true)) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName('#__jem_events') . ' ADD INDEX ' . $db->quoteName('idx_start_utc') . ' (' . $db->quoteName('start_utc') . ')');
                $db->execute();
            }
            if (!in_array('idx_end_utc', $keyNames, true)) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName('#__jem_events') . ' ADD INDEX ' . $db->quoteName('idx_end_utc') . ' (' . $db->quoteName('end_utc') . ')');
                $db->execute();
            }
            if (!in_array('idx_series', $keyNames, true)) {
                $db->setQuery(
                    'ALTER TABLE ' . $db->quoteName('#__jem_events')
                    . ' ADD INDEX ' . $db->quoteName('idx_series')
                    . ' (' . $db->quoteName('series_id') . ', ' . $db->quoteName('series_order') . ')'
                );
                $db->execute();
            }
        }

        $db->setQuery(
            'CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__jem_event_series')
            . ' ('
            . $db->quoteName('id') . ' INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,'
            . $db->quoteName('root_event_id') . " INT(11) UNSIGNED NOT NULL DEFAULT '0',"
            . $db->quoteName('title') . " VARCHAR(255) NOT NULL DEFAULT '',"
            . $db->quoteName('series_type') . " VARCHAR(20) NOT NULL DEFAULT 'custom',"
            . $db->quoteName('created') . ' DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            . $db->quoteName('created_by') . " INT(11) UNSIGNED NOT NULL DEFAULT '0',"
            . $db->quoteName('modified') . ' DATETIME NULL DEFAULT NULL,'
            . $db->quoteName('modified_by') . " INT(11) UNSIGNED NOT NULL DEFAULT '0',"
            . $db->quoteName('published') . " TINYINT(1) NOT NULL DEFAULT '1',"
            . ' PRIMARY KEY (' . $db->quoteName('id') . '),'
            . ' KEY ' . $db->quoteName('idx_root_event') . ' (' . $db->quoteName('root_event_id') . '),'
            . ' KEY ' . $db->quoteName('idx_created_by') . ' (' . $db->quoteName('created_by') . '),'
            . ' KEY ' . $db->quoteName('idx_published') . ' (' . $db->quoteName('published') . ')'
            . ') ENGINE=InnoDB'
        );
        $db->execute();

        if (in_array($db->replacePrefix('#__jem_config'), $existingTables, true)) {
            $configDefaults = array(
                'event_timezone_default' => 'joomla',
                'image_event_intro_default_dimension' => '1200',
                'image_event_full_default_dimension' => '1920',
                'image_venue_default_dimension' => '1280',
                'image_category_default_dimension' => '800',
            );

            foreach ($configDefaults as $key => $value) {
                $query = $db->getQuery(true)
                    ->insert($db->quoteName('#__jem_config'))
                    ->columns(array($db->quoteName('keyname'), $db->quoteName('value')))
                    ->values($db->quote($key) . ', ' . $db->quote($value));
                $query = str_replace('INSERT INTO', 'INSERT IGNORE INTO', (string) $query);
                $db->setQuery($query);
                $db->execute();
            }
        }
    }

    /**
     * Backfill canonical UTC event boundaries after install or update.
     *
     * @return void
     */
    private function rebuildEventUtcDates()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $tables = $db->getTableList();

        if (!in_array($db->replacePrefix('#__jem_events'), $tables, true)
            || !in_array($db->replacePrefix('#__jem_venues'), $tables, true)) {
            return;
        }

        $joomlaTimeZone = trim((string) Factory::getConfig()->get('offset', 'UTC'));
        try {
            new \DateTimeZone($joomlaTimeZone);
        } catch (\Exception $e) {
            $joomlaTimeZone = 'UTC';
        }

        $query = $db->getQuery(true)
            ->select(array(
                'a.id', 'a.dates', 'a.enddates', 'a.times', 'a.endtimes',
                'a.timezone_mode', 'a.timezone', 'l.timezone AS venue_timezone',
            ))
            ->from($db->quoteName('#__jem_events', 'a'))
            ->join('LEFT', $db->quoteName('#__jem_venues', 'l') . ' ON ' . $db->quoteName('l.id') . ' = ' . $db->quoteName('a.locid'));
        $db->setQuery($query);

        foreach ((array) $db->loadObjectList() as $event) {
            $startUtc = null;
            $endUtc = null;

            if (!empty($event->dates) && $event->dates !== '0000-00-00') {
                $timeZoneName = $joomlaTimeZone;
                if ($event->timezone_mode === 'custom' && $this->isValidTimeZone($event->timezone)) {
                    $timeZoneName = $event->timezone;
                } elseif ($event->timezone_mode === 'venue' && $this->isValidTimeZone($event->venue_timezone)) {
                    $timeZoneName = $event->venue_timezone;
                }

                try {
                    $timeZone = new \DateTimeZone($timeZoneName);
                    $utc = new \DateTimeZone('UTC');
                    $start = new \DateTimeImmutable(
                        $event->dates . ' ' . ($event->times ?: '00:00:00'),
                        $timeZone
                    );
                    $end = new \DateTimeImmutable(
                        ($event->enddates ?: $event->dates) . ' ' . ($event->endtimes ?: '23:59:59'),
                        $timeZone
                    );
                    $startUtc = $start->setTimezone($utc)->format('Y-m-d H:i:s');
                    $endUtc = $end->setTimezone($utc)->format('Y-m-d H:i:s');
                } catch (\Exception $e) {
                    $startUtc = null;
                    $endUtc = null;
                }
            }

            $update = $db->getQuery(true)
                ->update($db->quoteName('#__jem_events'))
                ->set($db->quoteName('start_utc') . ' = ' . ($startUtc === null ? 'NULL' : $db->quote($startUtc)))
                ->set($db->quoteName('end_utc') . ' = ' . ($endUtc === null ? 'NULL' : $db->quote($endUtc)))
                ->where($db->quoteName('id') . ' = ' . (int) $event->id);
            $db->setQuery($update);
            $db->execute();
        }
    }

    /**
     * Validate a timezone identifier during installation.
     *
     * @param   string  $timeZone  Timezone identifier.
     *
     * @return boolean
     */
    private function isValidTimeZone($timeZone)
    {
        $timeZone = trim((string) $timeZone);

        if ($timeZone === '') {
            return false;
        }

        if (!in_array($timeZone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return false;
        }

        try {
            new \DateTimeZone($timeZone);

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get a parameter from the manifest file (actually, from the manifest cache).
     *
     * @param $name  The name of the parameter
     *
     * @return The parameter
     */
    public function getParam($name)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('manifest_cache')
              ->from('#__extensions')
              ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
              ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem'));
        $db->setQuery($query);
        $manifest = json_decode($db->loadResult(), true);
        return $manifest[$name] ?? '';
    }

    /**
     * Sets parameter values in the component's row of the extension table
     *
     * @param $param_array  An array holding the params to store
     */
    private function setParams($param_array)
    {
        if (is_array($param_array) && (count($param_array) > 0)) {
            // read the existing component value(s)
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);
            $query->select('params')
                  ->from('#__extensions')
                  ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                  ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem'));
            $db->setQuery($query);
            $params = json_decode($db->loadResult(), true);

            // add the new variable(s) to the existing one(s)
            foreach ($param_array as $name => $value) {
                $params[(string)$name] = (string)$value;
            }

            // store the combined new and existing values back as a JSON string
            $paramsString = json_encode($params);
            $query = $db->getQuery(true);
            $query->update('#__extensions')
                ->set('params = ' . $db->quote($paramsString))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem'));
            $db->setQuery($query);
            $db->execute();
        }
    }

    /**
     * Gets globalattrib values from the settings table
     *
     * @return Registry
     */
    private function getGlobalParams()
    {
        $registry = new Registry();
        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);
            if ($this->useJemConfig) {
                $query->select('value')->from('#__jem_config')
                    ->where($db->quoteName('keyname') . ' = ' . $db->quote('globalattribs'));
            } else {
                $query->select('globalattribs')->from('#__jem_settings')->where('id=1');
            }
            $db->setQuery($query);
            $registry->loadString($db->loadResult());
        } catch (Exception $ex) {
        }
        return $registry;
    }

    /**
     * Sets globalattrib values in the settings table
     *
     * @param $param_array  An array holding the params to store
     */
    private function setGlobalAttribs($param_array)
    {
        if (is_array($param_array) && (count($param_array) > 0)) {
            // read the existing component value(s)
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);
            if ($this->useJemConfig) {
                $query->select('value')->from('#__jem_config')
                    ->where($db->quoteName('keyname') . ' = ' . $db->quote('globalattribs'));
            } else {
                $query->select('globalattribs')->from('#__jem_settings');
            }
            $db->setQuery($query);
            $params = json_decode($db->loadResult(), true);

            // add the new variable(s) to the existing one(s)
            foreach ($param_array as $name => $value) {
                $params[(string)$name] = (string)$value;
            }

            // store the combined new and existing values back as a JSON string
            $paramsString = json_encode($params);
            $query = $db->getQuery(true);
            if ($this->useJemConfig) {
                $query->update('#__jem_config')
                    ->where($db->quoteName('keyname') . ' = ' . $db->quote('globalattribs'))
                    ->set($db->quoteName('value') . ' = ' . $db->quote($paramsString));
            } else {
                $query->update('#__jem_settings')
                    ->set('globalattribs = ' . $db->quote($paramsString));
            }
            $db->setQuery($query);
            $db->execute();
        }
    }

    /**
     * Helper method that outputs a short JEM header with logo and text
     */
    private function getHeader()
    {
        $this->loadInstallerLanguage();

        $logoDataUri = $this->getHeaderLogoDataUri();
        ?>
        <div style="display:flex;align-items:center;column-gap:40px;row-gap:16px;margin-bottom:24px;flex-wrap:wrap;">
            <div style="flex:0 0 300px;max-width:100%;">
                <img src="<?php echo $logoDataUri; ?>" alt="JEM - Joomla Event Manager" style="display:block;width:100%;height:auto;background-color:#fff;border-radius:8px;" />
            </div>
            <div style="flex:1 1 260px;min-width:260px;">
                <h1 style="margin-top:0;"><?php echo Text::_('COM_JEM'); ?></h1>
                <p class="small"><?php echo Text::_('COM_JEM_INSTALLATION_HEADER'); ?></p>
            </div>
        </div>
        <?php
    }

    /**
     * Loads JEM language strings before Joomla copies the component language files.
     */
    private function loadInstallerLanguage()
    {
        $language = Factory::getApplication()->getLanguage();
        $paths = array(
            JPATH_ADMINISTRATOR,
            JPATH_ADMINISTRATOR . '/components/com_jem',
            __DIR__,
            __DIR__ . '/admin',
        );

        foreach ($paths as $path) {
            if (is_dir($path)) {
                $language->load('com_jem.sys', $path, null, true, true);
                $language->load('com_jem', $path, null, true, true);
            }
        }
    }

    /**
     * Returns the JEM logo as a data URI so uninstall messages do not depend on media files.
     */
    private function getHeaderLogoDataUri()
    {
        $logo = __DIR__ . '/media/images/jemlogo.svg';

        if (!is_file($logo)) {
            return $this->getFallbackHeaderLogoDataUri();
        }

        $data = file_get_contents($logo);

        if ($data === false) {
            return $this->getFallbackHeaderLogoDataUri();
        }

        return 'data:image/svg+xml;base64,' . base64_encode($data);
    }

    /**
     * Returns a compact inline JEM mark used when package media is unavailable during uninstall.
     */
    private function getFallbackHeaderLogoDataUri()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="280" height="110" viewBox="0 0 280 110">'
            . '<rect width="280" height="110" rx="8" fill="#fff"/>'
            . '<g fill="none" stroke="#f69d00" stroke-width="8" stroke-linecap="round">'
            . '<path d="M28 34h48M28 55h48M28 76h48"/>'
            . '</g>'
            . '<circle cx="18" cy="34" r="5" fill="#5e7899"/><circle cx="18" cy="55" r="5" fill="#5e7899"/><circle cx="18" cy="76" r="5" fill="#5e7899"/>'
            . '<text x="92" y="55" font-family="Arial, Helvetica, sans-serif" font-size="34" font-weight="700" fill="#f69d00">JEM</text>'
            . '<text x="92" y="78" font-family="Arial, Helvetica, sans-serif" font-size="15" fill="#5e7899">Joomla Event Manager</text>'
            . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Checks if component is already registered in Joomlas schema table and adds an entry if
     * neccessary
     * @param string $versionId The JEM version to add to the schema table
     */
    private function initializeSchema($versionId)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Get extension ID of JEM
        $query = $db->getQuery(true);
        $query->select('extension_id')
              ->from('#__extensions')
              ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
              ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem'));
        $db->setQuery($query);
        $extensionId = $db->loadResult();

        if (!$extensionId) {
            // This is a fresh installation, return
            return;
        }

        // Check if an entry already exists in schemas table
        $query = $db->getQuery(true);
        $query->select('version_id')
              ->from('#__schemas')
              ->where('extension_id = ' . (int)$extensionId);
        $db->setQuery($query);

        if ($db->loadResult()) {
            // Entry exists, return
            return;
        }

        // Insert extension ID and old release version number into schemas table
        $query = $db->getQuery(true);
        $query->insert('#__schemas')
            ->columns($db->quoteName(array('extension_id', 'version_id')))
            ->values(implode(',', array((int)$extensionId, $db->quote($versionId))));

        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Remove owned frontend destinations while preserving foreign descendants and tree coordinates.
     *
     * @return void
     */
    private function removeJemMenuItems()
    {
        // Leave no selected link published even if a later physical removal fails.
        $this->disableJemMenuItems();
        $selection = $this->getJemMenuSelection();
        if (!$selection['items']) {
            return;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $table = new Menu($db);
        $rebuildPaths = [];
        foreach ($selection['items'] as $item) {
            foreach ($selection['all'] as $other) {
                if (!isset($selection['items'][(int) $other->id])
                    && (int) $other->lft > (int) $item->lft && (int) $other->rgt < (int) $item->rgt) {
                    $rebuildPaths[(int) $other->id] = true;
                }
            }
            if (!$table->delete((int) $item->id, false)) {
                throw new RuntimeException((string) $table->getError());
            }
        }
        foreach (array_keys($rebuildPaths) as $id) {
            if (!$table->rebuildPath($id)) {
                throw new RuntimeException((string) $table->getError());
            }
        }

        $ids = array_keys($selection['items']);
        $tables = $db->getTableList();
        if (in_array($db->getPrefix() . 'modules_menu', $tables, true)) {
            $assignments = array_merge($ids, array_map(static fn ($id) => -$id, $ids));
            $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__modules_menu'))
                ->where($db->quoteName('menuid') . ' IN (' . implode(',', $assignments) . ')'))->execute();
        }
        if (in_array($db->getPrefix() . 'associations', $tables, true)) {
            $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__associations'))
                ->where($db->quoteName('context') . ' = ' . $db->quote('com_menus.item'))
                ->where($db->quoteName('id') . ' IN (' . implode(',', $ids) . ')'))->execute();
        }
    }

    /**
     * Unpublish all identified frontend JEM destinations, preserving unpublished/trashed states.
     *
     * @return void
     */
    private function disableJemMenuItems()
    {
        $selection = $this->getJemMenuSelection();
        if (!$selection['items']) {
            return;
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->setQuery($db->getQuery(true)
            ->update($db->quoteName('#__menu'))
            ->set($db->quoteName('published') . ' = 0')
            ->where($db->quoteName('published') . ' > 0')
            ->where($db->quoteName('id') . ' IN (' . implode(',', array_keys($selection['items'])) . ')'))
            ->execute();
    }

    /**
     * Repair component references after reinstall without publishing menus or changing aliases/groups.
     *
     * @return void
     */
    private function fixJemMenuItems()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $newId = (int) $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem')))
            ->loadResult();
        if (!$newId) {
            return;
        }
        $selection = $this->getJemMenuSelection($newId);
        if ($selection['components']) {
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__menu'))
                ->set($db->quoteName('component_id') . ' = ' . $newId)
                ->where($db->quoteName('id') . ' IN (' . implode(',', $selection['components']) . ')'))
                ->execute();
        }
    }

    /**
     * Load the shared menu selector from either the installed component or installer source tree.
     *
     * @param int $componentId Known com_jem extension ID; zero loads it from Joomla.
     * @return array Selected destinations, component references and the original frontend tree.
     */
    private function getJemMenuSelection(int $componentId = 0): array
    {
        $helper = __DIR__ . '/helpers/menulifecycle.php';
        if (!is_file($helper)) {
            $helper = __DIR__ . '/admin/helpers/menulifecycle.php';
        }
        require_once $helper;
        $db = Factory::getContainer()->get('DatabaseDriver');
        $items = $db->setQuery($db->getQuery(true)->select('*')->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0'))->loadObjectList();
        if (!$componentId && $items) {
            $componentId = (int) $db->setQuery($db->getQuery(true)->select($db->quoteName('extension_id'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem')))->loadResult();
        }
        $siteRoot = '';
        try {
            $siteRoot = (string) Factory::getApplication()->get('live_site', '');
            if ($siteRoot === '') {
                $siteRoot = (string) Uri::root();
            }
        } catch (\Throwable $error) {
            // Relative entry points remain identifiable without guessing an external origin in CLI.
        }
        return JemMenuLifecycle::select($items ?: [], $siteRoot, $componentId);
    }

    /**
     * Remove the legacy Help entry from Joomla's administrator component menu.
     *
     * The Help view remains available from the JEM control panel, but it should
     * no longer be shown as a separate item in the Joomla Components menu.
     *
     * @return void
     */
    private function removeObsoleteAdminHelpMenuItem()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem'));

        $db->setQuery($query);
        $componentId = (int) $db->loadResult();

        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 1')
            ->where(
                '('
                . $db->quoteName('link') . ' = ' . $db->quote('index.php?option=com_jem&view=help')
                . ' OR ' . $db->quoteName('link') . ' = ' . $db->quote('option=com_jem&view=help')
                . ' OR ' . $db->quoteName('link') . ' LIKE ' . $db->quote('%option=com_jem%view=help%')
                . ')'
            );

        if ($componentId > 0) {
            $query->where($db->quoteName('component_id') . ' = ' . $componentId);
        }

        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Add Joomla administrator quick-create links to JEM manager menu items.
     */
    private function repairAdminMenuQuickTasks()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem'));

        $db->setQuery($query);
        $componentId = (int) $db->loadResult();

        if ($componentId <= 0) {
            return;
        }

        $quickTasks = array(
            'index.php?option=com_jem&view=events' => array(
                'link'  => 'index.php?option=com_jem&task=event.add',
                'title' => 'COM_JEM_MENU_ADD_EVENT',
            ),
            'index.php?option=com_jem&view=venues' => array(
                'link'  => 'index.php?option=com_jem&task=venue.add',
                'title' => 'COM_JEM_MENU_ADD_VENUE',
            ),
            'index.php?option=com_jem&view=categories' => array(
                'link'  => 'index.php?option=com_jem&task=category.add',
                'title' => 'COM_JEM_MENU_ADD_CATEGORY',
            ),
            'index.php?option=com_jem&view=types' => array(
                'link'  => 'index.php?option=com_jem&task=type.add',
                'title' => 'COM_JEM_MENU_ADD_TYPE',
            ),
        );

        foreach ($quickTasks as $menuLink => $quickTask) {
            $query = $db->getQuery(true)
                ->select($db->quoteName(array('id', 'params')))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 1')
                ->where($db->quoteName('component_id') . ' = ' . $componentId)
                ->where($db->quoteName('link') . ' = ' . $db->quote($menuLink));

            $db->setQuery($query);
            $items = $db->loadObjectList() ?: array();

            foreach ($items as $item) {
                try {
                    $params = new Registry((string) $item->params);
                } catch (RuntimeException $e) {
                    $params = new Registry();
                }

                $params->set('menu-quicktask', $quickTask['link']);
                $params->set('menu-quicktask-title', $quickTask['title']);
                $params->set('menu-quicktask-icon', 'plus');

                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__menu'))
                    ->set($db->quoteName('params') . ' = ' . $db->quote($params->toString()))
                    ->where($db->quoteName('id') . ' = ' . (int) $item->id);

                $db->setQuery($query);
                $db->execute();
            }
        }
    }

    /**
     * Repair generated frontend type menu items whose stored type id became stale.
     *
     * @return void
     */
    private function repairGeneratedTypeMenuItems()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_jem'));
        $db->setQuery($query);
        $componentId = (int) $db->loadResult();

        $items = array(
            'events-by-type' => array(
                'entity' => 1,
                'link'   => 'index.php?option=com_jem&view=typeevents&id=%d',
            ),
            'venues-by-type' => array(
                'entity' => 3,
                'link'   => 'index.php?option=com_jem&view=typevenues&id=%d',
            ),
            'categories-by-type' => array(
                'entity' => 2,
                'link'   => 'index.php?option=com_jem&view=categories&id=1&typeid=0',
            ),
        );

        foreach ($items as $alias => $item) {
            $query = $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__jem_types'))
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('entity') . ' = ' . (int) $item['entity'])
                ->order($db->quoteName('ordering') . ' ASC, ' . $db->quoteName('name') . ' ASC');
            $db->setQuery($query, 0, 1);
            $typeId = (int) $db->loadResult();

            $query = $db->getQuery(true)
                ->update($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('menutype') . ' = ' . $db->quote('jem-frontend-menu'))
                ->where($db->quoteName('alias') . ' = ' . $db->quote($alias));

            if ($typeId || $alias === 'categories-by-type') {
                $link = (strpos($item['link'], '%d') !== false) ? sprintf($item['link'], $typeId) : $item['link'];

                $query->set($db->quoteName('link') . ' = ' . $db->quote($link))
                    ->set($db->quoteName('type') . ' = ' . $db->quote('component'))
                    ->set($db->quoteName('published') . ' = 1')
                    ->set($db->quoteName('access') . ' = 1');

                if ($componentId) {
                    $query->set($db->quoteName('component_id') . ' = ' . $componentId);
                }
            } else {
                $query->set($db->quoteName('published') . ' = 0');
            }

            $db->setQuery($query);
            $db->execute();
        }
    }

    /**
     * Remove all obsolete files and folders of previous versions.
     *
     * Todo: Enhance the lists on each new version.
     *
     * @return void
     */
    private function deleteObsoleteFiles()
    {
        // obsolete files
        $files = array(
            // Removed 4.x resources retained by Joomla on an upgrade; leave user files and overrides alone.
            '/administrator/components/com_jem/models/fields/customcolor.php',
            '/administrator/components/com_jem/sql/updates/mysql/4.0b2.sql',
            '/administrator/components/com_jem/sql/updates/mysql/4.0b4.sql',
            '/components/com_jem/helpers/buttons.php',
            '/components/com_jem/views/eventsmap/tmpl/eventsmap.css',
            '/media/com_jem/images/download_16.webp',
            '/media/com_jem/images/icon-16-info.webp',
            '/media/com_jem/images/icon-16-warning.webp',
            '/media/com_jem/images/user.webp',
            '/media/com_jem/images/users.webp',
            '/components/com_jem/classes/iCalcreator.class.php',
            '/media/com_jem/css/backend-responsive.css',
            '/media/com_jem/css/colorpicker-responsive.css',
            '/media/com_jem/css/colorpicker.css',
            '/media/com_jem/images/clear.webp',
            '/media/com_jem/images/defaultcolor.webp',
            '/media/com_jem/js/colorpicker.js',
            '/media/com_jem/js/osmreload.js',
            '/media/com_jem/js/settings.js',
            '/modules/mod_jem/language/index.html',
            '/modules/mod_jem_banner/language/index.html',
            '/modules/mod_jem_cal/language/index.html',
            '/modules/mod_jem_jubilee/language/index.html',
            '/modules/mod_jem_map/language/index.html',
            '/modules/mod_jem_teaser/language/index.html',
            '/modules/mod_jem_wide/language/index.html',
            '/administrator/components/com_jem/help/images/administrator.gif',
            '/administrator/components/com_jem/help/images/checked_out.png',
            '/administrator/components/com_jem/help/images/icon-32-attention.png',
            '/administrator/components/com_jem/help/images/icon-32-hint.png',
            '/administrator/components/com_jem/help/images/manager.png',
            '/administrator/components/com_jem/help/images/publish_x.png',
            '/administrator/components/com_jem/help/images/super_administrator.gif',
            '/administrator/components/com_jem/help/images/tablemodern.jpg',
            '/administrator/components/com_jem/help/images/tick.png',
            '/administrator/components/com_jem/language/en-GB/en-GB.com_jem.ini',
            '/administrator/components/com_jem/language/en-GB/en-GB.com_jem.sys.ini',
            '/administrator/components/com_jem/sql/updates/1.9.sql',
            '/administrator/components/com_jem/sql/updates/1.9.1.sql',
            '/administrator/components/com_jem/sql/updates/1.9.2.sql',
            '/administrator/components/com_jem/sql/updates/1.9.3.sql',
            '/administrator/components/com_jem/sql/updates/1.9.4.sql',
            '/administrator/components/com_jem/sql/updates/1.9.5.sql',
            '/administrator/components/com_jem/sql/updates/1.9.6.sql',
            '/administrator/components/com_jem/sql/updates/1.9.7.sql',
            '/administrator/components/com_jem/sql/updates/1.9.8.sql',
            '/administrator/language/en-GB/en-GB.plg_content_jem.ini',
            '/administrator/language/en-GB/en-GB.plg_content_jem.sys.ini',
            '/administrator/language/en-GB/en-GB.plg_finder_jem.ini',
            '/components/com_jem/language/en-GB/en-GB.com_jem.ini',
            '/language/en-GB/en-GB.pkg_jem.sys.ini',
            '/media/com_jem/css/jem-alternative.css',
            '/media/com_jem/images/toolbar/icon-32-adduser.png',
            '/media/com_jem/images/toolbar/icon-32-alert.png',
            '/media/com_jem/images/toolbar/icon-32-apply.png',
            '/media/com_jem/images/toolbar/icon-32-archive.png',
            '/media/com_jem/images/toolbar/icon-32-article.png',
            '/media/com_jem/images/toolbar/icon-32-article-add.png',
            '/media/com_jem/images/toolbar/icon-32-back.png',
            '/media/com_jem/images/toolbar/icon-32-banner.png',
            '/media/com_jem/images/toolbar/icon-32-banner-categories.png',
            '/media/com_jem/images/toolbar/icon-32-banner-client.png',
            '/media/com_jem/images/toolbar/icon-32-banner-tracks.png',
            '/media/com_jem/images/toolbar/icon-32-calendar.png',
            '/media/com_jem/images/toolbar/icon-32-cancel.png',
            '/media/com_jem/images/toolbar/icon-32-checkin.png',
            '/media/com_jem/images/toolbar/icon-32-component.png',
            '/media/com_jem/images/toolbar/icon-32-config.png',
            '/media/com_jem/images/toolbar/icon-32-contacts.png',
            '/media/com_jem/images/toolbar/icon-32-contact-categories.png',
            '/media/com_jem/images/toolbar/icon-32-copy.png',
            '/media/com_jem/images/toolbar/icon-32-css.png',
            '/media/com_jem/images/toolbar/icon-32-default.png',
            '/media/com_jem/images/toolbar/icon-32-delete.png',
            '/media/com_jem/images/toolbar/icon-32-delete-style.png',
            '/media/com_jem/images/toolbar/icon-32-deny.png',
            '/media/com_jem/images/toolbar/icon-32-download.png',
            '/media/com_jem/images/toolbar/icon-32-edit.png',
            '/media/com_jem/images/toolbar/icon-32-error.png',
            '/media/com_jem/images/toolbar/icon-32-export.png',
            '/media/com_jem/images/toolbar/icon-32-extension.png',
            '/media/com_jem/images/toolbar/icon-32-featured.png',
            '/media/com_jem/images/toolbar/icon-32-forward.png',
            '/media/com_jem/images/toolbar/icon-32-help.png',
            '/media/com_jem/images/toolbar/icon-32-html.png',
            '/media/com_jem/images/toolbar/icon-32-inbox.png',
            '/media/com_jem/images/toolbar/icon-32-info.png',
            '/media/com_jem/images/toolbar/icon-32-links.png',
            '/media/com_jem/images/toolbar/icon-32-lock.png',
            '/media/com_jem/images/toolbar/icon-32-menu.png',
            '/media/com_jem/images/toolbar/icon-32-messaging.png',
            '/media/com_jem/images/toolbar/icon-32-module.png',
            '/media/com_jem/images/toolbar/icon-32-move.png',
            '/media/com_jem/images/toolbar/icon-32-new.png',
            '/media/com_jem/images/toolbar/icon-32-new-privatemessage.png',
            '/media/com_jem/images/toolbar/icon-32-new-style.png',
            '/media/com_jem/images/toolbar/icon-32-notice.png',
            '/media/com_jem/images/toolbar/icon-32-preview.png',
            '/media/com_jem/images/toolbar/icon-32-print.png',
            '/media/com_jem/images/toolbar/icon-32-publish.png',
            '/media/com_jem/images/toolbar/icon-32-purge.png',
            '/media/com_jem/images/toolbar/icon-32-read-privatemessage.png',
            '/media/com_jem/images/toolbar/icon-32-refresh.png',
            '/media/com_jem/images/toolbar/icon-32-remove.png',
            '/media/com_jem/images/toolbar/icon-32-revert.png',
            '/media/com_jem/images/toolbar/icon-32-save.png',
            '/media/com_jem/images/toolbar/icon-32-save-copy.png',
            '/media/com_jem/images/toolbar/icon-32-save-new.png',
            '/media/com_jem/images/toolbar/icon-32-search.png',
            '/media/com_jem/images/toolbar/icon-32-send.png',
            '/media/com_jem/images/toolbar/icon-32-stats.png',
            '/media/com_jem/images/toolbar/icon-32-trash.png',
            '/media/com_jem/images/toolbar/icon-32-unarchive.png',
            '/media/com_jem/images/toolbar/icon-32-unblock.png',
            '/media/com_jem/images/toolbar/icon-32-unpublish.png',
            '/media/com_jem/images/toolbar/icon-32-upload.png',
            '/media/com_jem/images/toolbar/icon-32-user-add.png',
            '/media/com_jem/images/toolbar/icon-32-xml.png',
            '/media/com_jem/images/addvenue.png',
            '/media/com_jem/images/ajax-loader.gif',
            '/media/com_jem/images/archive_front.png',
            '/media/com_jem/images/arrow-left.png',
            '/media/com_jem/images/arrow-middle.png',
            '/media/com_jem/images/arrow-right.png',
            '/media/com_jem/images/back.png',
            '/media/com_jem/images/blank.png',
            '/media/com_jem/images/calendar_copy.png',
            '/media/com_jem/images/calendar_edit.png',
            '/media/com_jem/images/category.png',
            '/media/com_jem/images/clear.png',
            '/media/com_jem/images/close.png',
            '/media/com_jem/images/closelabel.gif',
            '/media/com_jem/images/defaultcolor.jpg',
            '/media/com_jem/images/disabled.png',
            '/media/com_jem/images/download_16.png',
            '/media/com_jem/images/edit.png',
            '/media/com_jem/images/el.png',
            '/media/com_jem/images/emailButton.png',
            '/media/com_jem/images/export_excel.png',
            '/media/com_jem/images/featured.png',
            '/media/com_jem/images/iCal2.0.png',
            '/media/com_jem/images/icon-16-back.png',
            '/media/com_jem/images/icon-16-blank.png',
            '/media/com_jem/images/icon-16-hint.png',
            '/media/com_jem/images/icon-16-info.png',
            '/media/com_jem/images/icon-16-new.png',
            '/media/com_jem/images/icon-16-recurrence.png',
            '/media/com_jem/images/icon-16-recurrence-first.png',
            '/media/com_jem/images/icon-16-warning.png',
            '/media/com_jem/images/icon-32-contacts-categories.png',
            '/media/com_jem/images/icon-32-recurrence.png',
            '/media/com_jem/images/icon-32-recurrence-first.png',
            '/media/com_jem/images/icon-32-tableexport.png',
            '/media/com_jem/images/icon-48-archive.png',
            '/media/com_jem/images/icon-48-categories.png',
            '/media/com_jem/images/icon-48-categoriesedit.png',
            '/media/com_jem/images/icon-48-cleancategoryimag.png',
            '/media/com_jem/images/icon-48-cleancategoryimg.png',
            '/media/com_jem/images/icon-48-cleaneventimg.png',
            '/media/com_jem/images/icon-48-cleanvenueimg.png',
            '/media/com_jem/images/icon-48-cssedit.png',
            '/media/com_jem/images/icon-48-cssmanager.png',
            '/media/com_jem/images/icon-48-eventedit.png',
            '/media/com_jem/images/icon-48-events.png',
            '/media/com_jem/images/icon-48-globe.png',
            '/media/com_jem/images/icon-48-groupedit.png',
            '/media/com_jem/images/icon-48-groups.png',
            '/media/com_jem/images/icon-48-help.png',
            '/media/com_jem/images/icon-48-home.png',
            '/media/com_jem/images/icon-48-housekeeping.png',
            '/media/com_jem/images/icon-48-housekeeing.png',
            '/media/com_jem/images/icon-48-latest-version.png',
            '/media/com_jem/images/icon-48-plugins.png',
            '/media/com_jem/images/icon-48-sampledata.png',
            '/media/com_jem/images/icon-48-settings.png',
            '/media/com_jem/images/icon-48-tableexport.png',
            '/media/com_jem/images/icon-48-tableimport.png',
            '/media/com_jem/images/icon-48-truncatealldata.png',
            '/media/com_jem/images/icon-48-unknown-version.png',
            '/media/com_jem/images/icon-48-unknown-versino.png',
            '/media/com_jem/images/icon-48-update.png',
            '/media/com_jem/images/icon-48-users.png',
            '/media/com_jem/images/icon-48-venues.png',
            '/media/com_jem/images/icon-48-venuesedit.png',
            '/media/com_jem/images/icon-48-venuesedit_2.png',
            '/media/com_jem/images/invited.png',
            '/media/com_jem/images/jem.png',
            '/media/com_jem/images/jemlogo.png',
            '/media/com_jem/images/loading.png',
            '/media/com_jem/images/loading.gif',
            '/media/com_jem/images/map_icon.png',
            '/media/com_jem/images/mapsicon.png',
            '/media/com_jem/images/marker.png',
            '/media/com_jem/images/next.png',
            '/media/com_jem/images/noimage.png',
            '/media/com_jem/images/PayPal_DonateButton.png',
            '/media/com_jem/images/prev.png',
            '/media/com_jem/images/printButton.png',
            '/media/com_jem/images/publish.png',
            '/media/com_jem/images/publish_r.png',
            '/media/com_jem/images/publish_x.png',
            '/media/com_jem/images/publish_y.png',
            '/media/com_jem/images/submitevent.png',
            '/media/com_jem/images/tick.png',
            '/media/com_jem/images/trash.png',
            '/media/com_jem/images/unlimited.png',
            '/media/com_jem/images/unpublish.png',
            '/media/com_jem/images/user.png',
            '/media/com_jem/images/users.png',
            '/media/com_jem/images/venue.png',
            '/media/com_jem/images/venue_add_btn_left.png',
            '/media/com_jem/images/venue_reset_btn_left.png',
            '/media/com_jem/images/venue_select_btn_left.png',
            '/media/com_jem/images/venue_select_btn_right.png',
            '/modules/mod_jem/language/en-GB/en-GB.mod_jem.ini',
            '/modules/mod_jem/language/en-GB/en-GB.mod_jem.sys.ini',
            '/modules/mod_jem/tmpl/mod_jem.css',
            '/modules/mod_jem/tmpl/mod_jem_responsive.css',
            '/modules/mod_jem/tmpl/mod_jem_table.css',
            '/modules/mod_jem/tmpl/mod_jem_table-advanced.css',
            '/modules/mod_jem/tmpl/mod_jem_table-style.css',
            '/modules/mod_jem_banner/language/en-GB/en-GB.mod_jem_banner.ini',
            '/modules/mod_jem_banner/language/en-GB/en-GB.mod_jem_banner.sys.ini',
            '/modules/mod_jem_banner/tmpl/mod_jem_banner.css',
            '/modules/mod_jem_banner/tmpl/mod_jem_banner_cards.css',
            '/modules/mod_jem_banner/tmpl/mod_jem_banner_iconfont.css',
            '/modules/mod_jem_banner/tmpl/mod_jem_banner_iconimg.css',
            '/modules/mod_jem_banner/tmpl/mod_jem_banner_responsive.css',
            '/modules/mod_jem_banner/tmpl/mod_jem_banner_table-advanced.css',
            '/modules/mod_jem_banner/tmpl/img/building.png',
            '/modules/mod_jem_banner/tmpl/img/cal.png',
            '/modules/mod_jem_banner/tmpl/img/cal1.png',
            '/modules/mod_jem_banner/tmpl/img/calendar_alpha.png',
            '/modules/mod_jem_banner/tmpl/img/calendar_blue.png',
            '/modules/mod_jem_banner/tmpl/img/calendar_green.png',
            '/modules/mod_jem_banner/tmpl/img/calendar_orange.png',
            '/modules/mod_jem_banner/tmpl/img/calendar_red.png',
            '/modules/mod_jem_banner/tmpl/img/category.png',
            '/modules/mod_jem_banner/tmpl/img/date.png',
            '/modules/mod_jem_banner/tmpl/img/digg.png',
            '/modules/mod_jem_banner/tmpl/img/facebook.png',
            '/modules/mod_jem_banner/tmpl/img/flag_red.png',
            '/modules/mod_jem_banner/tmpl/img/time.png',
            '/modules/mod_jem_banner/tmpl/img/twitter.png',
            '/modules/mod_jem_banner/tmpl/img/venue.png',
            '/modules/mod_jem_cal/language/en-GB/en-GB.mod_jem_cal.ini',
            '/modules/mod_jem_cal/language/en-GB/en-GB.mod_jem_cal.sys.ini',
            '/modules/mod_jem_cal/tmpl/mod_jem_cal.css',
            '/modules/mod_jem_cal/tmpl/mod_jem_cal_darkblue.css',
            '/modules/mod_jem_jubilee/language/en-GB/en-GB.mod_jem_jubilee.ini',
            '/modules/mod_jem_jubilee/language/en-GB/en-GB.mod_jem_jubilee.sys.ini',
            '/modules/mod_jem_jubilee/tmpl/mod_jem_jubilee.css',
            '/modules/mod_jem_jubilee/tmpl/mod_jem_jubilee_iconfont.css',
            '/modules/mod_jem_jubilee/tmpl/mod_jem_jubilee_iconimg.css',
            '/modules/mod_jem_jubilee/tmpl/img/building.png',
            '/modules/mod_jem_jubilee/tmpl/img/cal.png',
            '/modules/mod_jem_jubilee/tmpl/img/calendar_alpha.png',
            '/modules/mod_jem_jubilee/tmpl/img/calendar_blue.png',
            '/modules/mod_jem_jubilee/tmpl/img/calendar_green.png',
            '/modules/mod_jem_jubilee/tmpl/img/calendar_orange.png',
            '/modules/mod_jem_jubilee/tmpl/img/calendar_red.png',
            '/modules/mod_jem_jubilee/tmpl/img/category.png',
            '/modules/mod_jem_jubilee/tmpl/img/date.png',
            '/modules/mod_jem_jubilee/tmpl/img/flag_red.png',
            '/modules/mod_jem_jubilee/tmpl/img/time.png',
            '/modules/mod_jem_jubilee/tmpl/img/venue.png',
            '/modules/mod_jem_teaser/language/en-GB/en-GB.mod_jem_teaser.ini',
            '/modules/mod_jem_teaser/language/en-GB/en-GB.mod_jem_teaser.sys.ini',
            '/modules/mod_jem_teaser/tmpl/mod_jem_teaser.css',
            '/modules/mod_jem_teaser/tmpl/mod_jem_teaser_iconfont.css',
            '/modules/mod_jem_teaser/tmpl/mod_jem_teaser_iconimg.css',
            '/modules/mod_jem_teaser/tmpl/img/building.png',
            '/modules/mod_jem_teaser/tmpl/img/cal.png',
            '/modules/mod_jem_teaser/tmpl/img/calendar_alpha.png',
            '/modules/mod_jem_teaser/tmpl/img/calendar_blue.png',
            '/modules/mod_jem_teaser/tmpl/img/calendar_green.png',
            '/modules/mod_jem_teaser/tmpl/img/calendar_orange.png',
            '/modules/mod_jem_teaser/tmpl/img/calendar_red.png',
            '/modules/mod_jem_teaser/tmpl/img/category.png',
            '/modules/mod_jem_teaser/tmpl/img/date.png',
            '/modules/mod_jem_teaser/tmpl/img/digg.png',
            '/modules/mod_jem_teaser/tmpl/img/facebook.png',
            '/modules/mod_jem_teaser/tmpl/img/flag_red.png',
            '/modules/mod_jem_teaser/tmpl/img/time.png',
            '/modules/mod_jem_teaser/tmpl/img/twitter.png',
            '/modules/mod_jem_teaser/tmpl/img/venue.png',
            '/modules/mod_jem_wide/language/en-GB/en-GB.mod_jem_wide.ini',
            '/modules/mod_jem_wide/language/en-GB/en-GB.mod_jem_wide.sys.ini',
            '/modules/mod_jem_wide/tmpl/mod_jem_wide_iconfont.css',
            '/modules/mod_jem_wide/tmpl/mod_jem_wide_iconimg.css',
            '/modules/mod_jem_wide/tmpl/img/building.png',
            '/modules/mod_jem_wide/tmpl/img/category.png',
            '/modules/mod_jem_wide/tmpl/img/date.png',
            '/modules/mod_jem_wide/tmpl/img/flag_red.png',
            '/modules/mod_jem_wide/tmpl/img/time.png',
            '/modules/mod_jem_wide/tmpl/img/venue.png',
            '/modules/mod_jem_wide/tmpl/mod_jem_wide.css',
            '/plugins/content/jem/language/en-GB/en-GB.plg_content_jem.ini',
            '/plugins/content/jem/language/en-GB/en-GB.plg_content_jem.sys.ini',
            '/plugins/content/jemlistevents/language/en-GB/en-GB.plg_content_jemlistevents.ini',
            '/plugins/content/jemlistevents/language/en-GB/en-GB.plg_content_jemlistevents.sys.ini',
            '/plugins/finder/jem/language/en-GB/en-GB.plg_finder_jem.ini',
            '/plugins/finder/jem/language/en-GB/en-GB.plg_finder_jem.sys.ini',
            '/plugins/jem/comments/language/en-GB/en-GB.plg_jem_comments.ini',
            '/plugins/jem/comments/language/en-GB/en-GB.plg_jem_comments.sys.ini',
            '/plugins/jem/mailer/language/en-GB/en-GB.plg_jem_mailer.ini',
            '/plugins/jem/mailer/language/en-GB/en-GB.plg_jem_mailer.sys.ini',
            '/plugins/search/jem/language/en-GB/en-GB.plg_search_jem.ini',
            '/plugins/search/jem/language/en-GB/en-GB.plg_search_jem.sys.ini',
        );

        // obsolete folders
        $folders = array(
            '/media/com_jem/FontAwesome',
            '/plugins/quickicon/jemquickicon',
            '/plugins/search/jem',
            '/media/com_jem/images/flags/w20-png',
            '/components/com_jem/common/views/tmpl/alternative',
            '/components/com_jem/views/attendees/tmpl/alternative',
            '/components/com_jem/views/categories/tmpl/alternative',
            '/components/com_jem/views/day/tmpl/alternative',
            '/components/com_jem/views/myattendances/tmpl/alternative',            
            '/components/com_jem/views/myevents/tmpl/alternative',
            '/components/com_jem/views/myvenues/tmpl/alternative',
            '/components/com_jem/views/search/tmpl/alternative',
            '/modules/mod_jem/tmpl/responsive',
            '/modules/mod_jem_banner/tmpl/responsive',
            '/modules/mod_jem_jubilee/tmpl/responsive',
            '/modules/mod_jem_wide/tmpl/responsive',
            '/modules/mod_jem_teaser/tmpl/responsive',
        );

        // delete files
        foreach ($files as $file) {
            if (is_file(JPATH_ROOT . $file) && !File::delete(JPATH_ROOT . $file)) {
                echo Text::sprintf('FILES_JOOMLA_ERROR_FILE_FOLDER', $file).'<br>';
            }
        }

        // delete folders
        foreach ($folders as $folder) {
            if (is_dir(JPATH_ROOT . $folder) && !Folder::delete(JPATH_ROOT . $folder)) {
                echo Text::sprintf('FILES_JOOMLA_ERROR_FILE_FOLDER', $folder).'<br>';
            }
        }
    }

    /**
     * Remove old SQL update files that no longer describe the current schema.
     *
     * Joomla's Database Check compares installed update files with the current
     * database structure, so leftovers from old JEM branches can report false
     * problems after a long upgrade path.
     *
     * @return void
     */
    private function deleteObsoleteUpdateSqlFiles()
    {
        $dirs = array(
            JPATH_ADMINISTRATOR . '/components/com_jem/sql/updates',
            JPATH_ADMINISTRATOR . '/components/com_jem/sql/updates/mysql',
        );

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $files = Folder::files($dir, '\.sql$', false, true);

            foreach ($files as $file) {
                $version = basename($file, '.sql');

                if (preg_match('/^\d+(?:\.\d+)+$/', $version) && version_compare($version, '4.4.1', 'lt')) {
                    File::delete($file);
                }
            }
        }
    }

    /**
     * Ensure some columns exist into JEM tables (database)
     *
     * @return void
     */
    private function checkColumnsIntoDatabase()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $existingTables = $db->getTableList();

        // Array the columns to check
        $columnsToCheck = [
            ['table' => '#__jem_venues',     'column' => 'attribs',       'definition' => 'VARCHAR(5120) DEFAULT NULL'],
            ['table' => '#__jem_types',      'column' => 'translations',  'definition' => 'MEDIUMTEXT DEFAULT NULL'],
            ['table' => '#__jem_categories', 'column' => 'emailacljl',    'definition' => "TINYINT NOT NULL DEFAULT '0' AFTER `email`"],
            ['table' => '#__jem_register',   'column' => 'places',        'definition' => "INT NOT NULL DEFAULT '1' AFTER `uid`"],
            ['table' => '#__jem_events',     'column' => 'requestanswer', 'definition' => "TINYINT(1) NOT NULL DEFAULT '0' AFTER `waitinglist`"],
            ['table' => '#__jem_attachments','column' => 'description',   'definition' => "VARCHAR(255) DEFAULT NULL AFTER `name`"],
            ['table' => '#__jem_attachments','column' => 'frontend',      'definition' => "TINYINT(1) NOT NULL DEFAULT '1' AFTER `icon`"],
            ['table' => '#__jem_attachments','column' => 'ordering',      'definition' => "INT(11) NOT NULL DEFAULT '0' AFTER `access`"]
        ];

        // check if the each column exists
        foreach ($columnsToCheck as $data) {
            $tableName = str_replace('#__', $db->getPrefix(), $data['table']);

            if (!in_array($tableName, $existingTables, true)) {
                continue;
            }

            $query = 'SHOW COLUMNS FROM ' . $db->quoteName($data['table']) . ' WHERE Field = ' . $db->quote($data['column']);
            $db->setQuery($query);
            $result = $db->loadResult();
            if (!$result) {
                // The column does not exist, so add it
                $alterQuery = 'ALTER TABLE ' . $db->quoteName($data['table']) . ' ADD COLUMN ' . $db->quoteName($data['column']) . ' ' . $data['definition'];
                $db->setQuery($alterQuery);
                $db->execute();
            }
        }

        if (in_array(str_replace('#__', $db->getPrefix(), '#__jem_special_days'), $existingTables, true)) {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__jem_special_days'))
                ->set($db->quoteName('show_dates') . ' = 0')
                ->where($db->quoteName('alias') . ' = ' . $db->quote('weekend'))
                ->where($db->quoteName('day_type') . ' = ' . $db->quote('Weekend'))
                ->where($db->quoteName('weekdays') . ' IN (' . $db->quote('0,6') . ', ' . $db->quote('6,0') . ')');
            $db->setQuery($query);
            $db->execute();
        }
    }

    /**
     * Ensure css files are writable.
     * (they maybe read-only caused by CSS Manager)
     *
     * @return void
     */
    private function makeFilesWritable()
    {
        $path = Path::clean(JPATH_ROOT . '/media/com_jem/css');
        $files = Folder::files($path, '.*\.css', false, true); // all css files, full path
        foreach ($files as $fullpath) {
            if (is_file($fullpath)) {
                Path::setPermissions($fullpath);
            }
        }
    }

    /**
     * Deletes all JEM tables on database if option says so.
     *
     * @return void
     */
    private function removeAllJemTables()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $tables = array(
            '#__jem_attachments',
            '#__jem_categories',
            '#__jem_cats_event_relations',
            '#__jem_countries',
            '#__jem_events',
            '#__jem_event_series',
            '#__jem_groupmembers',
            '#__jem_groups',
            '#__jem_import_profiles',
            '#__jem_links',
            '#__jem_register',
            '#__jem_special_days',
            '#__jem_settings',
            '#__jem_config',
            '#__jem_types',
            '#__jem_venues'
        );
        foreach ($tables as $table) {
            try {
                $db->dropTable($table);
            } catch (Exception $ex) {
                // simply continue with next table
            }
        }
    }
}
