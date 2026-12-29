<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;

use Joomla\CMS\Table\ViewLevel;

use Joomla\CMS\Table\Usergroup;

use Joomla\CMS\Factory;
use Joomla\Archive\Archive;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;
use Joomla\Filesystem\Path;

require_once __DIR__ . '/../classes/sampledataimport.php';
require_once __DIR__ . '/../classes/sampledatafiles.php';

/**
 * Sampledata Model
 */
class JemModelSampledata extends BaseDatabaseModel
{

    /**
     * Sample data directory
     *
     * @var string
     */
    private $sampleDataDir = null;

    /**
     * Files data array
     *
     * @var array
     */
    private $filelist = array();
    private $defaultCategoryId = 0;
    private $existingTypeIds = array();
    private $extractionFolder;
    private $mediaFiles;

    /**
     * Constructor
     */
    public function __construct()
    {
        parent::__construct();

        $this->sampleDataDir = JPATH_COMPONENT_ADMINISTRATOR . '/assets/';
    }

    /**
     * Process sampledata
     *
     * @return boolean True on success
     */
    public function loadData()
    {
        $transactionStarted = false;
        $this->mediaFiles = null;
        $this->extractionFolder = null;
        try {
            if ($this->checkForJemData()) {
                $this->setError(Text::_('COM_JEM_SAMPLEDATA_DATA_ALREADY_INSTALLED'));
                return false;
            }

            // Schema repair may use DDL; complete it before the data transaction.
            $this->ensureSampleDataSchema();
            $buffer = @file_get_contents($this->sampleDataDir . 'sampledata.sql');
            if ($buffer === false) {
                throw new RuntimeException('Could not read the bundled sample SQL.');
            }
            $buffer = $this->prepareDateExpressions($buffer);
            $queries = $this->splitSql($buffer);
            $this->_db->setQuery("SELECT value FROM #__jem_config WHERE keyname = 'custom_fields_config'");
            $keepFields = JemSampleDataImport::hasFieldConfiguration($this->_db->loadResult());
            $this->_db->setQuery('SELECT id FROM #__jem_types');
            $this->existingTypeIds = array_map('intval', $this->_db->loadColumn());

            $settings = JemHelper::config();
            $this->mediaFiles = new JemSampleDataFiles(array(
                Path::clean(JPATH_ROOT . '/images/jem'),
                Path::clean(JPATH_ROOT . '/' . $settings->attachments_path),
            ));
            $this->filelist = $this->unpack();
            if (!is_array($this->filelist)) {
                throw new RuntimeException(Text::_('COM_JEM_SAMPLEDATA_UNABLE_TO_EXTRACT_ARCHIVE'));
            }

            $this->_db->transactionStart();
            $transactionStarted = true;
            if ($this->defaultCategoryId > 0) {
                $this->_db->setQuery('DELETE FROM #__jem_categories WHERE id = ' . (int) $this->defaultCategoryId);
                $this->_db->execute();
            }
            foreach ($queries as $query) {
                $query = trim($query);
                if ($query === '' || $query[0] === '#') {
                    continue;
                }
                foreach (JemSampleDataImport::queries($query, $keepFields) as $safeQuery) {
                    $this->_db->setQuery($safeQuery);
                    $this->_db->execute();
                }
            }

            if ($keepFields) {
                // No event or venue existed before this import. Do not put demo
                // values such as "Adults" into the site's own price/date fields.
                $emptyFields = array();
                for ($index = 1; $index <= 10; $index++) {
                    $emptyFields[] = $this->_db->quoteName('custom' . $index) . " = ''";
                }
                foreach (array('#__jem_events', '#__jem_venues') as $table) {
                    $this->_db->setQuery($this->_db->getQuery(true)->update($table)->set($emptyFields));
                    $this->_db->execute();
                }
            }
            $this->initialiseDemoClubTariffs();
            $this->initialiseEventCurrencies();
            require_once __DIR__ . '/../classes/samplemtb.php';
            JemSampleMtb::create($this->_db, (int) JemFactory::getUser()->get('id'));
            $this->rebuildEventUtcDates();
            $this->assignCurrentUserId();
            $this->moveImages();
            $this->moveAttachments();

            $this->_db->transactionCommit();
            $transactionStarted = false;
        } catch (\Throwable $error) {
            $recovered = true;
            if ($transactionStarted) {
                try {
                    $this->_db->transactionRollback();
                } catch (\Throwable $rollbackError) {
                    $recovered = false;
                    JemHelper::addLogEntry('Sample Data rollback failed: ' . $rollbackError->getMessage(), __METHOD__, Log::ERROR);
                }
            }
            if ($this->mediaFiles && !$this->mediaFiles->rollback()) {
                $recovered = false;
            }
            if (!$recovered) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_SAMPLEDATA_RECOVERY_INCOMPLETE'), 'warning');
            }
            $reason = htmlspecialchars(str_replace(JPATH_ROOT, '[ROOT]', $error->getMessage()), ENT_QUOTES, 'UTF-8');
            $this->setError(Text::sprintf('COM_JEM_SAMPLEDATA_FAILED_REASON', $reason));
            JemHelper::addLogEntry('Sample Data import failed: ' . $error->getMessage(), __METHOD__, Log::ERROR);
            return false;
        } finally {
            if ($this->extractionFolder && is_dir($this->extractionFolder) && !$this->deleteTmpFolder()) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_SAMPLEDATA_UNABLE_TO_DELETE_TMP_FOLDER'), 'warning');
            }
        }

        // The data and files are committed. Do not report a rollback for later
        // permission-asset repairs, which have their own warning handling.
        $this->repairCategoryAssets();
        $this->repairVenueAssets();
        if ($keepFields) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_SAMPLEDATA_FIELD_CONFIG_KEPT'), 'notice');
        }
        return true;
    }

    /**
     * Ensure tables touched by the demo SQL have the current 4.5 sample-data columns.
     *
     * This keeps sample data loading resilient on upgraded sites where Joomla may
     * already have the old 4.4.x types or attachments schema.
     *
     * @return void
     */
    private function ensureSampleDataSchema()
    {
        $this->ensureTypeAssignmentSchema();
        $this->ensureTypesSchema();
        $this->ensureAttachmentsSchema();
        $this->ensureLinksSchema();
        $this->ensureTimezoneSchema();
        $this->ensureCustomSeriesSchema();
        $this->ensureCategoryAclSchema();
        $this->ensureVenueAclSchema();
    }

    /**
     * Ensure Sample Data can assign Joomla ACL assets to its JEM categories.
     */
    private function ensureCategoryAclSchema()
    {
        require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/categoryasset.class.php';
        JemCategoryAsset::ensureSchema($this->_db);
    }

    private function ensureVenueAclSchema()
    {
        require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/venueasset.class.php';
        JemVenueAsset::ensureSchema($this->_db);
    }

    /**
     * Create the category assets only after the Sample Data transaction commits.
     * Joomla's nested asset writer uses table locks which must not split the
     * rollback boundary of the SQL and filesystem import.
     */
    private function repairCategoryAssets()
    {
        require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/categoryasset.class.php';

        try {
            foreach (JemCategoryAsset::repair($this->_db) as $categoryId) {
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('COM_JEM_SAMPLEDATA_CATEGORY_ASSET_FAILED', $categoryId),
                    'warning'
                );
            }
        } catch (\Throwable $error) {
            JemHelper::addLogEntry(
                'Unable to repair Sample Data category assets: ' . $error->getMessage(),
                __METHOD__,
                Log::ERROR
            );
            Factory::getApplication()->enqueueMessage(
                Text::_('COM_JEM_SAMPLEDATA_CATEGORY_ASSETS_FAILED'),
                'warning'
            );
        }
    }

    private function repairVenueAssets()
    {
        require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/venueasset.class.php';

        try {
            foreach (JemVenueAsset::repair($this->_db) as $venueId) {
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('COM_JEM_SAMPLEDATA_VENUE_ASSET_FAILED', $venueId),
                    'warning'
                );
            }
        } catch (\Throwable $error) {
            JemHelper::addLogEntry(
                'Unable to repair Sample Data venue assets: ' . $error->getMessage(),
                __METHOD__,
                Log::ERROR
            );
            Factory::getApplication()->enqueueMessage(
                Text::_('COM_JEM_SAMPLEDATA_VENUE_ASSETS_FAILED'),
                'warning'
            );
        }
    }

    private function ensureCustomSeriesSchema()
    {
        $eventColumns = $this->getTableColumns('#__jem_events');
        if (!empty($eventColumns) && !isset($eventColumns['series_id'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_events` ADD COLUMN `series_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `recurrence_bylastday`");
        }
        if (!empty($eventColumns) && !isset($eventColumns['series_order'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_events` ADD COLUMN `series_order` INT(11) UNSIGNED NOT NULL DEFAULT '0' AFTER `series_id`");
        }

        if (!empty($eventColumns)) {
            $eventTable = $this->_db->replacePrefix('#__jem_events');
            $keyNames = array();
            foreach ((array) $this->_db->getTableKeys($eventTable) as $name => $key) {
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
            if (!in_array('idx_series', $keyNames, true)) {
                $this->executeSchemaQuery("ALTER TABLE `#__jem_events` ADD INDEX `idx_series` (`series_id`, `series_order`)");
            }
        }

        $this->executeSchemaQuery("CREATE TABLE IF NOT EXISTS `#__jem_event_series` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT, `root_event_id` INT(11) UNSIGNED NOT NULL DEFAULT '0', `title` VARCHAR(255) NOT NULL DEFAULT '', `series_type` VARCHAR(20) NOT NULL DEFAULT 'custom', `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `created_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `modified` DATETIME NULL DEFAULT NULL, `modified_by` INT(11) UNSIGNED NOT NULL DEFAULT '0', `published` TINYINT(1) NOT NULL DEFAULT '1', PRIMARY KEY (`id`), KEY `idx_root_event` (`root_event_id`), KEY `idx_created_by` (`created_by`), KEY `idx_published` (`published`)) ENGINE=InnoDB");
    }

    /**
     * Ensure the timezone columns used by the sample data exist on upgraded sites.
     *
     * @return void
     */
    private function ensureTimezoneSchema()
    {
        $eventColumns = $this->getTableColumns('#__jem_events');

        if (!empty($eventColumns)) {
            $eventDefinitions = array(
                'timezone_mode' => "`timezone_mode` VARCHAR(10) NOT NULL DEFAULT 'joomla' AFTER `endtimes`",
                'timezone'      => "`timezone` VARCHAR(64) NOT NULL DEFAULT '' AFTER `timezone_mode`",
                'start_utc'     => "`start_utc` DATETIME NULL DEFAULT NULL AFTER `timezone`",
                'end_utc'       => "`end_utc` DATETIME NULL DEFAULT NULL AFTER `start_utc`",
            );

            foreach ($eventDefinitions as $name => $definition) {
                if (!isset($eventColumns[$name])) {
                    $this->executeSchemaQuery("ALTER TABLE `#__jem_events` ADD COLUMN " . $definition);
                    $eventColumns[$name] = true;
                }
            }
        }

        $venueColumns = $this->getTableColumns('#__jem_venues');

        if (!empty($venueColumns) && !isset($venueColumns['timezone'])) {
            $this->executeSchemaQuery(
                "ALTER TABLE `#__jem_venues` ADD COLUMN `timezone` VARCHAR(64) NOT NULL DEFAULT '' AFTER `country`"
            );
        }
    }

    /**
     * Resolve dynamic SQL dates without depending on the database server timezone.
     *
     * CURDATE() represents the Joomla calendar date used for local event dates.
     * NOW() represents a UTC control timestamp used for publication, creation,
     * registration and attachment metadata.
     *
     * @param  string  $sql
     * @return string
     */
    private function prepareDateExpressions($sql)
    {
        return str_replace(
            array('CURDATE()', 'NOW()'),
            array(
                $this->_db->quote(JemHelper::getJoomlaDate()),
                $this->_db->quote(Factory::getDate()->toSql()),
            ),
            $sql
        );
    }

    /**
     * Activate the optional Club Teatro showcase tariff with real Joomla group/access IDs.
     * No user is enrolled automatically and no component permissions are granted.
     * Existing non-demo groups and access levels are not modified.
     *
     * @return void
     */
    private function initialiseDemoClubTariffs(): void
    {
        $db = $this->_db;
        $codes = ['jem-demo-central-club', 'jem-demo-left-club', 'jem-demo-right-club'];
        $where = 'code IN (' . implode(',', array_map([$db, 'quote'], $codes)) . ')';
        if (!(int) $db->setQuery('SELECT COUNT(*) FROM #__jem_event_prices WHERE ' . $where)->loadResult()) {
            return;
        }
        $title = 'Club Teatro (JEM demo)';
        $groupId = (int) $db->setQuery('SELECT id FROM #__usergroups WHERE title=' . $db->quote($title))->loadResult();
        if (!$groupId) {
            $group = new Usergroup($db);
            $group->title = $title;
            $group->parent_id = (int) ComponentHelper::getParams('com_users')->get('new_usertype', 2);
            if (!$group->check() || !$group->store()) {
                throw new RuntimeException('Could not create the demo ticket group.');
            }
            $groupId = (int) $group->id;
        }
        $levelId = (int) $db->setQuery('SELECT id FROM #__viewlevels WHERE title=' . $db->quote($title)
            . ' AND rules=' . $db->quote(json_encode([$groupId])))->loadResult();
        if (!$levelId) {
            $level = new ViewLevel($db);
            $level->title = $title;
            $level->rules = json_encode([$groupId]);
            if (!$level->check() || !$level->store()) {
                throw new RuntimeException('Could not create the demo ticket access level.');
            }
            $levelId = (int) $level->id;
        }
        $db->setQuery('UPDATE #__jem_event_prices SET user_group_id=' . $groupId
            . ', access_level_id=' . $levelId . ', published=1 WHERE ' . $where)->execute();
    }

    /**
     * Apply the configured site-wide currency to every imported sample event.
     *
     * @return void
     */
    private function initialiseEventCurrencies()
    {
        require_once JPATH_SITE . '/components/com_jem/classes/config.class.php';

        $currency = strtoupper(trim((string) JemConfig::getInstance()->toRegistry()->get('defaultCurrency', 'EUR')));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $currency = 'EUR';
        }

        $query = $this->_db->getQuery(true)
            ->update($this->_db->quoteName('#__jem_events'))
            ->set($this->_db->quoteName('currency') . ' = ' . $this->_db->quote($currency));
        $this->_db->setQuery($query);
        $this->_db->execute();
    }

    /**
     * Calculate canonical UTC start and end values for every sample event.
     *
     * @return void
     */
    private function rebuildEventUtcDates()
    {
        $query = $this->_db->getQuery(true)
            ->select(array(
                'a.id',
                'a.locid',
                'a.dates',
                'a.enddates',
                'a.times',
                'a.endtimes',
                'a.timezone_mode',
                'a.timezone',
                'v.timezone AS venue_timezone',
            ))
            ->from($this->_db->quoteName('#__jem_events', 'a'))
            ->join(
                'LEFT',
                $this->_db->quoteName('#__jem_venues', 'v')
                . ' ON ' . $this->_db->quoteName('v.id') . ' = ' . $this->_db->quoteName('a.locid')
            );
        $this->_db->setQuery($query);

        foreach ((array) $this->_db->loadObjectList() as $event) {
            JemHelper::setEventUtcDates($event, $event->venue_timezone);

            $update = $this->_db->getQuery(true)
                ->update($this->_db->quoteName('#__jem_events'))
                ->set(
                    $this->_db->quoteName('start_utc') . ' = '
                    . ($event->start_utc === null ? 'NULL' : $this->_db->quote($event->start_utc))
                )
                ->set(
                    $this->_db->quoteName('end_utc') . ' = '
                    . ($event->end_utc === null ? 'NULL' : $this->_db->quote($event->end_utc))
                )
                ->where($this->_db->quoteName('id') . ' = ' . (int) $event->id);
            $this->_db->setQuery($update);
            $this->_db->execute();
        }
    }

    /**
     * @return void
     */
    private function ensureTypeAssignmentSchema()
    {
        $definitions = array(
            '#__jem_events' => "`type_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `ticket_availability`",
            '#__jem_venues' => "`type_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `language`",
            '#__jem_categories' => "`type_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `modified_user_id`",
        );

        foreach ($definitions as $table => $definition) {
            $columns = $this->getTableColumns($table);

            if (!empty($columns) && !isset($columns['type_id'])) {
                $this->executeSchemaQuery("ALTER TABLE `" . $table . "` ADD COLUMN " . $definition);
            }
        }
    }

    /**
     * @return void
     */
    private function ensureTypesSchema()
    {
        $columns = $this->getTableColumns('#__jem_types');

        if (empty($columns)) {
            return;
        }

        if (isset($columns['type']) && !isset($columns['entity'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_types` CHANGE `type` `entity` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=Event, 2=Category, 3=Venue'");
            unset($columns['type']);
            $columns['entity'] = true;
        }

        $definitions = array(
            'alias'                 => "`alias` VARCHAR(100) NOT NULL DEFAULT '' AFTER `name`",
            'description'           => "`description` TEXT DEFAULT NULL AFTER `alias`",
            'base_language'         => "`base_language` CHAR(7) NOT NULL DEFAULT '' AFTER `description`",
            'translation_languages' => "`translation_languages` VARCHAR(255) DEFAULT NULL AFTER `base_language`",
            'translations'          => "`translations` MEDIUMTEXT DEFAULT NULL AFTER `translation_languages`",
            'entity'                => "`entity` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=Event, 2=Category, 3=Venue' AFTER `translations`",
            'color'                 => "`color` VARCHAR(7) DEFAULT NULL AFTER `icon`",
            'published'             => "`published` TINYINT(1) NOT NULL DEFAULT 1 AFTER `color`",
            'ordering'              => "`ordering` INT(11) NOT NULL DEFAULT 0 AFTER `published`",
            'access'                => "`access` INT(10) UNSIGNED NOT NULL DEFAULT 1 AFTER `ordering`",
            'language'              => "`language` CHAR(7) NOT NULL DEFAULT '*' AFTER `access`",
            'checked_out'           => "`checked_out` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `language`",
            'checked_out_time'      => "`checked_out_time` DATETIME NULL DEFAULT NULL AFTER `checked_out`",
            'created'               => "`created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `checked_out_time`",
            'created_by'            => "`created_by` INT(11) UNSIGNED NOT NULL DEFAULT 0 AFTER `created`",
            'modified'              => "`modified` DATETIME NULL DEFAULT NULL AFTER `created_by`",
            'modified_by'           => "`modified_by` INT(11) UNSIGNED NOT NULL DEFAULT 0 AFTER `modified`",
            'attribs'               => "`attribs` TEXT DEFAULT NULL AFTER `modified_by`",
        );

        foreach ($definitions as $name => $definition) {
            if (!isset($columns[$name])) {
                $this->executeSchemaQuery("ALTER TABLE `#__jem_types` ADD COLUMN " . $definition);
                $columns[$name] = true;
            }
        }
    }

    /**
     * @return void
     */
    private function ensureAttachmentsSchema()
    {
        $columns = $this->getTableColumns('#__jem_attachments');

        if (empty($columns)) {
            return;
        }

        if (isset($columns['added']) && !isset($columns['created'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_attachments` CHANGE `added` `created` DATETIME NULL DEFAULT NULL");
            unset($columns['added']);
            $columns['created'] = true;
        }

        if (isset($columns['added_by']) && !isset($columns['created_by'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_attachments` CHANGE `added_by` `created_by` INT(11) NOT NULL DEFAULT 0");
            unset($columns['added_by']);
            $columns['created_by'] = true;
        }

        if (!isset($columns['created'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_attachments` ADD COLUMN `created` DATETIME NULL DEFAULT NULL AFTER `ordering`");
        }

        if (!isset($columns['created_by'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_attachments` ADD COLUMN `created_by` INT(11) NOT NULL DEFAULT 0 AFTER `created`");
        }
    }

    /**
     * @return void
     */
    private function ensureLinksSchema()
    {
        $columns = $this->getTableColumns('#__jem_links');

        if (empty($columns)) {
            return;
        }

        if (!isset($columns['created'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_links` ADD COLUMN `created` DATETIME DEFAULT CURRENT_TIMESTAMP AFTER `state`");
        }

        if (!isset($columns['created_by'])) {
            $this->executeSchemaQuery("ALTER TABLE `#__jem_links` ADD COLUMN `created_by` INT(11) NOT NULL DEFAULT 0 AFTER `created`");
        }
    }

    /**
     * @param  string  $table
     * @return array
     */
    private function getTableColumns($table)
    {
        try {
            return $this->_db->getTableColumns($table, false);
        } catch (\Exception $e) {
            return array();
        }
    }

    /**
     * @param  string  $query
     * @return void
     */
    private function executeSchemaQuery($query)
    {
        $this->_db->setQuery($query);
        $this->_db->execute();
    }

    /**
     * Unpack archive and build array of files
     *
     * @return boolean|array
     */
    private function unpack()
    {
        $archive = $this->sampleDataDir . 'sampledata.zip';

        // Temporary folder to extract the archive into
        $tmpdir = uniqid('sample_');

        // Clean the paths to use for archive extraction
        $extractdir = Path::clean(JPATH_ROOT . '/tmp/' . $tmpdir);
        $archive = Path::clean($archive);
        $this->extractionFolder = $extractdir;

        // extract archive

        try {
            $archiveObj = new Archive(array('tmp_path' => Factory::getApplication()->get('tmp_path')));
            $result = $archiveObj->extract($archive, $extractdir);
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_SAMPLEDATA_UNABLE_TO_EXTRACT_ARCHIVE'), 'warning');
            return false;
        }

        if ($result === false) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_JEM_SAMPLEDATA_UNABLE_TO_EXTRACT_ARCHIVE'), 'warning');
            return false;
        }

        // Restore independent files in the temporary tree before listing attachments or generating thumbnails.
        $extracted = new JemSampleDataFiles([$extractdir]);
        foreach (JemSampleDataFiles::MEDIA_COPIES as $target => $source) {
            $extracted->copy($extractdir . '/' . $source, $extractdir . '/' . $target);
        }

        // return the files found in the extract folder and also folder name
        $files = array();

        if ($handle = opendir($extractdir)) {
            while (false !== ($file = readdir($handle))) {
                if ($file != "." && $file != "..") {
                    $files[] = $file;
                    continue;
                }
            }
            closedir($handle);
        }
        $filelist['files'] = $files;
        $filelist['folder'] = $extractdir;

        return $filelist;
    }

    /**
     * Split sql to single queries
     *
     * @return array
     */
    private function splitSql($sql)
    {
        $sql = trim($sql);
        $sql = preg_replace("/\n\#[^\n]*/", '', "\n" . $sql);
        $buffer = array();
        $ret = array();
        $in_string = false;

        for ($i = 0; $i < strlen($sql) - 1; $i++) {
            if ($sql[$i] == ";" && !$in_string) {
                $ret[] = substr($sql, 0, $i);
                $sql = substr($sql, $i + 1);
                $i = 0;
            }

            if ($in_string && ($sql[$i] == $in_string) && $buffer[1] != "\\") {
                $in_string = false;
            }
            elseif (!$in_string && ($sql[$i] == '"' || $sql[$i] == "'") && (!isset($buffer[0]) || $buffer[0] != "\\")) {
                $in_string = $sql[$i];
            }
            if (isset($buffer[1])) {
                $buffer[0] = $buffer[1];
            }
            $buffer[1] = $sql[$i];
        }

        if (!empty($sql)) {
            $ret[] = $sql;
        }
        return ($ret);
    }

    /**
     * Copy images into the venues/events folder
     *
     * @return boolean True on success
     */
    private function moveImages()
    {
        $imagebase = JPATH_ROOT . '/images/jem';
        $structuredImageBase = Path::clean($this->filelist['folder'] . '/images/jem');

        if (is_dir($structuredImageBase)
            && !$this->copyDirectoryContents($structuredImageBase, Path::clean($imagebase))) {
            throw new RuntimeException(Text::_('COM_JEM_SAMPLEDATA_UNABLE_TO_COPY_IMAGE'));
        }

        // Keep only originals in sampledata.zip. JEM creates its configured
        // thumbnails after the structured media tree has been copied.
        $this->createStructuredImageThumbnails($structuredImageBase);

        foreach ($this->filelist['files'] as $file) {
            if (strpos($file, 'attachment-') === 0) {
                continue;
            }

            $subDirectory = "/";
            if (strpos($file, "event") !== false) {
                $subDirectory .= "events/";
            }
            elseif (strpos($file, "venue") !== false) {
                $subDirectory .= "venues/";
            }
            elseif (strpos($file, "category") !== false) {
                $subDirectory .= "categories/";
            }
            else {
                // Nothing matched. Skip this file
                continue;
            }
            if (strpos($file, "thumb") !== false) {
                $subDirectory .= "small/";
            }

            $this->mediaFiles->copy($this->filelist['folder'] . '/' . $file, $imagebase . $subDirectory . $file);
        }
        return true;
    }

    /**
     * Generate mirrored event and venue thumbnails from Sample Data originals.
     * Venue media includes venue, profile, space, layout and area images.
     *
     * @param  string  $structuredImageBase  Extracted images/jem directory.
     * @return void
     */
    private function createStructuredImageThumbnails($structuredImageBase)
    {
        $settings = JemHelper::config();

        if ((int) ($settings->gddisabled ?? 0) !== 1) {
            return;
        }

        foreach (array('events', 'venues') as $collection) {
            $sourceRoot = Path::clean($structuredImageBase . '/' . $collection);

            if (!is_dir($sourceRoot)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($sourceRoot, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (!$file->isFile() || !preg_match('/\.(?:gif|jpe?g|png|webp)$/i', $file->getFilename())) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($sourceRoot) + 1));
                if (strpos('/' . $relative, '/small/') !== false) {
                    continue;
                }

                $folder = dirname($relative);
                $folder = $folder === '.' ? '' : $folder;
                $filename = $file->getFilename();

                if ($collection === 'events') {
                    $original = Path::clean(JPATH_SITE . '/' . JemEventImagePath::imagePath($folder, $filename));
                    $target = Path::clean(JPATH_SITE . '/' . JemEventImagePath::thumbPath($folder, $filename));
                } else {
                    $original = Path::clean(JPATH_SITE . '/' . JemVenueImagePath::imagePath($folder, $filename));
                    $target = Path::clean(JPATH_SITE . '/' . JemVenueImagePath::thumbPath($folder, $filename));
                }
                $this->mediaFiles->generate($target, static function ($temporary) use ($original, $settings) {
                    return JemImage::thumb(
                        $original,
                        $temporary,
                        (int) $settings->imagewidth,
                        (int) $settings->imagehight,
                        JemImageProfilePolicy::displayMaxDimension($settings)
                    );
                });
            }
        }
    }

    /**
     * Copy an extracted Sample Data media tree while preserving its stable
     * event and venue ID folders.
     */
    private function copyDirectoryContents($source, $destination)
    {
        $source = Path::clean($source);
        $destination = Path::clean($destination);

        if (!is_dir($source)) {
            return false;
        }
        $entries = scandir($source);
        if ($entries === false) {
            return false;
        }
        foreach (array_diff($entries, array('.', '..')) as $entry) {
            $sourcePath = Path::clean($source . '/' . $entry);
            $destinationPath = Path::clean($destination . '/' . $entry);
            if (is_dir($sourcePath)) {
                if (!$this->copyDirectoryContents($sourcePath, $destinationPath)) {
                    return false;
                }
            } else {
                $this->mediaFiles->copy($sourcePath, $destinationPath);
            }
        }

        return true;
    }

    /**
     * Copy sample attachments into the configured attachments folder.
     *
     * Files in sampledata.zip must be named attachment-event1-filename.ext or
     * attachment-venue1-filename.ext. The prefix defines the attachment object,
     * and only filename.ext is stored/copied inside that object folder.
     *
     * @return boolean True on success
     */
    private function moveAttachments()
    {
        $jemsettings = JemHelper::config();
        $attachmentBase = Path::clean(JPATH_ROOT . '/' . $jemsettings->attachments_path);

        foreach ($this->filelist['files'] as $file) {
            if (!preg_match('/^attachment-((?:event|venue)\d+)-(.+)$/', $file, $matches)) {
                continue;
            }

            $object = $matches[1];
            $filename = File::makeSafe($matches[2]);

            if ($filename === '') {
                continue;
            }

            $destination = Path::clean($attachmentBase . '/' . $object);

            $this->mediaFiles->copy($this->filelist['folder'] . '/' . $file, $destination . '/' . $filename);
        }

        return true;
    }

    /**
     * Delete temporary folder
     *
     * @return boolean True on success
     */
    private function deleteTmpFolder()
    {
        if ($this->extractionFolder) {
            // Use native PHP function to recursively delete directory
            if (!$this->removeDirectory($this->extractionFolder)) {
                return false;
            }
            return true;
        }
        return false;
    }

    /**
     * Recursively remove directory using native PHP functions
     *
     * @param string $dir Directory path
     * @return boolean True on success
     */
    private function removeDirectory($dir)
    {
        if (is_link($dir)) {
            return @unlink($dir);
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            return false;
        }
        $complete = true;
        foreach (array_diff($entries, array('.', '..')) as $file) {
            $path = $dir . '/' . $file;
            $removed = is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : @unlink($path);
            $complete = $removed && $complete;
        }
        return $complete && @rmdir($dir);
    }

    /**
     * Checks if JEM data already exists
     *
     * @return boolean True if data exists
     */
    private function checkForJemData()
    {
        $this->defaultCategoryId = 0;
        $db = Factory::getContainer()->get('DatabaseDriver');

        // A previous reset or failed legacy import may have left rows in newer
        // child tables while events, venues and categories appear empty. Those
        // rows can collide with the explicit stable IDs used by Sample Data.
        foreach (array(
            '#__jem_event_routes',
            '#__jem_event_seats',
            '#__jem_seat_plan_seats',
            '#__jem_seat_plans',
            '#__jem_notifications_attempts',
            '#__jem_notifications',
            '#__jem_register_items',
            '#__jem_register_history',
            '#__jem_register',
            '#__jem_event_prices',
            '#__jem_capacity_pools',
            '#__jem_event_space_layouts',
            '#__jem_venue_capacity_areas',
            '#__jem_venue_profile_spaces',
            '#__jem_venue_layouts',
            '#__jem_venue_spaces',
            '#__jem_venue_capacity_profiles',
            '#__jem_cats_event_relations',
            '#__jem_event_series',
            '#__jem_attachments',
            '#__jem_links',
            '#__jem_events',
            '#__jem_groupmembers',
            '#__jem_groups',
            '#__jem_venues',
        ) as $table) {
            if ($this->tableHasRows($table)) {
                return true;
            }
        }

        $query = $db->getQuery(true);

        $query->select("id, catname");
        $query->from('#__jem_categories');
        $query->where('alias NOT LIKE "root"');
        $db->setQuery($query);
        $result = $db->loadObjectList();

        if ($result == null) {
            return false;
        }

        // Detect if JEM is installed by default (only Uncategorised category without events)
        if(count($result) == 1 && $result[0]->catname == 'Uncategorised') {
            // Check if category has any events
            $query = $db->getQuery(true);
            $query->select("id");
            $query->from('#__jem_cats_event_relations');
            $query->where('catid=' . $db->quote($result[0]->id));
            $db->setQuery($query);
            $events = $db->loadObjectList();

            if(empty($events)){
                $this->defaultCategoryId = (int) $result[0]->id;

                return false;
            }

            return true;
        }

        return true;
    }

    /**
     * Check whether an optional JEM content table contains at least one row.
     *
     * Upgrade paths can temporarily lack a newer table, so a missing table is
     * treated as empty here and will be created by the schema guard later.
     */
    private function tableHasRows($table)
    {
        if (!$this->getTableColumns($table)) {
            return false;
        }

        $query = $this->_db->getQuery(true)
            ->select('1')
            ->from($this->_db->quoteName($table));
        $this->_db->setQuery($query, 0, 1);

        return $this->_db->loadResult() !== null;
    }

    /**
     * Assign current user id to sample records.
     *
     * @return boolean True if data exists
     */
    private function assignCurrentUserId()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $user = JemFactory::getUser();
        $userId = (int) $user->get('id');

        if (!$userId || !JemHelperBackend::canManage('jem.tools.manage')) {
            return false;
        }

        foreach (array(
            '#__jem_events',
            '#__jem_event_series',
            '#__jem_venues',
            '#__jem_types',
            '#__jem_links',
            '#__jem_attachments',
            '#__jem_capacity_pools',
            '#__jem_event_prices',
            '#__jem_venue_capacity_profiles',
            '#__jem_venue_spaces',
            '#__jem_venue_layouts',
            '#__jem_event_space_layouts',
            '#__jem_venue_capacity_areas',
            '#__jem_seat_plans',
        ) as $table) {
            $query = $db->getQuery(true);
            $query->update($table);
            $query->set('created_by = ' . $db->quote($userId));
            $query->where(array('created_by = 62'));
            if ($table === '#__jem_types' && $this->existingTypeIds) {
                $query->where('id NOT IN (' . implode(',', $this->existingTypeIds) . ')');
            }
            $db->setQuery($query);
            $db->execute();
        }

        $query = $db->getQuery(true);
        $query->update($db->quoteName('#__jem_categories'));
        $query->set($db->quoteName('created_user_id') . ' = ' . $db->quote($userId));
        $query->where($db->quoteName('created_user_id') . ' IN (0, 62)');
        $query->where($db->quoteName('id') . ' > 1');
        $db->setQuery($query);
        $db->execute();

        return true;
    }
}
?>
