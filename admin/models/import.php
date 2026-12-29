<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Table\Table;
use Joomla\Filesystem\Folder;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Filesystem\File;
use Joomla\Registry\Registry;
use Joomla\CMS\Log\Log;

require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importsecurity.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importpersistence.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importauthor.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importjournal.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/categoryimport.php';
require_once JPATH_SITE . '/components/com_jem/classes/registrationidentity.class.php';

/**
 * JEM Component Import Model
 * @package JEM
 */
class JemModelImport extends BaseDatabaseModel
{
    private ?int $importAuthor = null;
    private ?JemImportJournal $importJournal = null;

    /**
     * Validate the explicit author selected in the JEM CSV migration form.
     *
     * @param string $type Imported entity kind.
     * @param int $id Selected local user ID.
     * @return void
     * @throws RuntimeException When the author is not eligible.
     */
    public function setImportAuthor(string $type, int $id): void
    {
        JemImportAuthorHelper::validate($type, $id);
        $this->importAuthor = $id;
    }

    /**
     * Share deferred row outcomes with the controller that owns the transaction.
     *
     * @return JemImportJournal Request-local row journal.
     */
    public function getImportJournal(): JemImportJournal
    {
        return $this->importJournal ??= new JemImportJournal();
    }

    /**
     * Replace source user references while preserving existing local authorship.
     *
     * @param array $values Parsed source fields.
     * @param string $type Imported entity kind.
     * @param object $table Destination table with stored values loaded when present.
     * @param bool $loaded Whether an existing destination record was loaded.
     * @return array Normalised record fields.
     */
    private function applyImportAuthor(array $values, string $type, object $table, bool $loaded): array
    {
        $actor = (int) Factory::getApplication()->getIdentity()->id;
        // External imports use the executing user; JEM CSV requires an explicit selection.
        $normalised = JemImportAuthorHelper::normalise(
            $values,
            $type,
            $loaded ? (object) $table->getProperties() : null,
            $this->importAuthor ?? $actor,
            $actor,
            Factory::getDate()->toSql()
        );
        $dateField = $type === 'categories' ? 'created_time' : 'created';
        $sourceDate = trim((string) ($values[$dateField] ?? ''));
        if (!$loaded && $sourceDate !== '' && $normalised[$dateField] !== $sourceDate
            && $normalised[$dateField] !== $sourceDate . ' 00:00:00') {
            $this->getImportJournal()->record('warning', 0, 'Invalid source creation date; using the import time.');
        }

        return $normalised;
    }

    /**
     *  The table prefix of this site.
     *  @var string
     */
    private $jemprefix = '#__';

    /**
     *  The prefix to use for the eventlist tables data should be imported from.
     *  @var string
     */
    private $elprefix = '#__';

    /**
     *  Caches ids of all view access levels.
     *  @var array
     */
    protected static $_view_levels = null;

    /**
     *  Caches ids of all users of this site.
     *  @var array
     */
    protected static $_user_ids = null;

    /** @var boolean|null Whether the EventList source uses Joomla 1.5 access values. */
    private $legacyEventlistAccess = null;


    /**
     * Constructor
     */
    public function __construct()
    {
        $app = Factory::getApplication();
        $this->elprefix = $app->getUserStateFromRequest('com_jem.import.elimport.prefix', 'prefix', '#__', 'cmd');
        if ($this->elprefix == '') {
            $this->elprefix = '#__';
        }

        $this->jemprefix = '#__';

        parent::__construct();
    }

    /**
     * Get the table fields of the events table
     *
     * @return array An array with the fields of the events table
     */
    public function getEventFields()
    {
        return $this->getFields('#__jem_events');
    }

    /**
    * Get the table fields of the venues table
    *
    * @return array An array with the fields of the venues table
    */
    public function getVenueFields()
    {
        return $this->getFields('#__jem_venues');
    }

    /**
     * Get the table fields of the categories table
     *
     * @return array An array with the fields of the categories table
     */
    public function getCategoryFields()
    {
        return $this->getFields('#__jem_categories');
    }

    /**
     * Get the table fields of the cats_event_relations table
     *
     * @return array An array with the fields of the cats_event_relations table
     */
    public function getCateventsFields()
    {
        return $this->getFields('#__jem_cats_event_relations');
    }

    /**
     * Get the table fields of the attachments table
     *
     * @return array An array with the fields of the attachments table
     */
    public function getAttachmentFields()
    {
        return $this->getFields('#__jem_attachments');
    }

    /**
     * Get the table fields of the types table
     *
     * @return array An array with the fields of the types table
     */
    public function getTypeFields()
    {
        return $this->getFields('#__jem_types');
    }

    /**
     * Helper function to return table fields of a given table
     *
     * @param  string $tablename The name of the table we want to get fields from
     * @return array An array with the fields of the table
     */
    private function getFields($tablename)
    {
        return array_keys($this->_db->getTableColumns($tablename));
    }

    /**
     * Import data corresponding to fieldsname into events table
     *
     * @param  array   $fieldsname Name of the fields
     * @param  array   $data       The records
     * @param  boolean $replace    Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    public function eventsimport($fieldsname, &$data, $replace = true)
    {
        return $this->import('Event', 'JemTable', $fieldsname, $data, $replace);
    }

    /**
     * Import data corresponding to fieldsname into categories table
     *
     * @param  array   $fieldsname Name of the fields
     * @param  array   $data       The records
     * @param  boolean $replace    Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    public function categoriesimport($fieldsname, &$data, $replace = true)
    {
        $db = $this->getDatabase();
        $started = false;
        $result = $this->emptyImportResult();

        try {
            JemCategoryImportHelper::begin($db);
            $started = true;
            $result = $this->import('Category', 'JemTable', $fieldsname, $data, $replace);
            if ($result['error']) {
                throw new RuntimeException($this->getError() ?: 'The category import failed.');
            }
            $db->transactionCommit();
        } catch (Throwable $error) {
            if ($started) {
                $db->transactionRollback();
            }
            $result['added'] = $result['updated'] = 0;
            $result['error'] = max(1, count($data) - $result['ignored']);
            $this->setError($error->getMessage());
            $this->appendImportErrorDetail($result, null, $error->getMessage());
        }

        return $result;
    }

    /**
     * Import data corresponding to fieldsname into cats_event_relations table
     *
     * @param  array   $fieldsname Name of the fields
     * @param  array   $data       The records
     * @param  boolean $replace    Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    public function cateventsimport($fieldsname, &$data, $replace = true)
    {
        return $this->import('jem_cats_event_relations', '', $fieldsname, $data, $replace);
    }

    /**
     * Import data corresponding to fieldsname into venues table
     *
     * @param  array   $fieldsname Name of the fields
     * @param  array   $data       The records
     * @param  boolean $replace    Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    public function venuesimport($fieldsname, &$data, $replace = true)
    {
        return $this->import('Venue', 'JemTable', $fieldsname, $data, $replace);
    }

    /**
     * Import data corresponding to fieldsname into attachments table.
     * jem_attachments extends Table (not JemTable), so insertIgnore() is not available.
     *
     * @param  array   $fieldsname Name of the fields
     * @param  array   $data       The records
     * @param  boolean $replace    Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    public function attachmentsimport($fieldsname, &$data, $replace = true)
    {
        return $this->importSimpleTable('jem_attachments', '#__jem_attachments', $fieldsname, $data, $replace);
    }

    /**
     * Import data corresponding to fieldsname into types table.
     * jem_types extends Table (not JemTable), so insertIgnore() is not available.
     *
     * @param  array   $fieldsname Name of the fields
     * @param  array   $data       The records
     * @param  boolean $replace    Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    public function typesimport($fieldsname, &$data, $replace = true)
    {
        return $this->importSimpleTable('jem_types', '#__jem_types', $fieldsname, $data, $replace);
    }

    /**
     * Import helper for tables that extend bare Table (no insertIgnore()).
     * Uses select-then-update-or-insert logic for replace mode.
     *
     * @param  string  $tableclass  Table class name for Table::getInstance()
     * @param  string  $tablename   DB table name with #__ prefix
     * @param  array   $fieldsname  Name of the fields
     * @param  array   $data        The records
     * @param  boolean $replace     Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    private function importSimpleTable($tableclass, $tablename, $fieldsname, &$data, $replace = true)
    {
        $rec = $this->emptyImportResult();

        $db = Factory::getContainer()->get('DatabaseDriver');

        $hasIdField = in_array('id', $fieldsname);
        if (!$hasIdField) {
            $replace = false;
        }
        $pk = $replace ? false : 'id';

        foreach ($data as $row) {
            $sourceLine = $this->getImportSourceLine($row);
            $values = array();
            if (!$hasIdField) {
                $values['id'] = 0;
            }
            foreach ($fieldsname as $k => $field) {
                $values[$field] = ($field !== $pk) ? $row[$k] : 0;
            }

            $kind = $tableclass === 'jem_types' ? 'types' : 'attachments';
            $this->getImportJournal()->begin($kind, $sourceLine, (int) ($values['id'] ?? 0));
            $values = JemImportSecurityHelper::sanitiseRecord($values, $tablename, $sourceLine);

            $object = Table::getInstance($tableclass, '');
            $loaded = $replace && !empty($values['id']) && $object->load((int) $values['id']);
            $values = $this->applyImportAuthor($values, $kind, $object, $loaded);
            if ($kind === 'attachments') {
                $object->useImportAudit();
            }
            $object->bind($values);

            if (!$object->check()) {
                $this->setError($object->getError());
                echo Text::_('COM_JEM_IMPORT_ERROR_CHECK') . $object->getError() . "\n";
                $rec['error']++;
                $rec['errorids'] .= ($rec['errorids'] !== '' ? ',' : '') . $row[0];
                $this->appendImportErrorDetail($rec, $sourceLine, (string) $object->getError());
                continue;
            }

            try {
                // Do not let table defaults replace an unknown historical author on update.
                $object->created = $values['created'];
                $object->created_by = $values['created_by'];
                $outcome = JemImportPersistenceHelper::store($object, $db, (bool) $replace, 'store', true);
                $rec[$outcome]++;
                $this->getImportJournal()->record($outcome, (int) $object->id);
            } catch (\RuntimeException $e) {
                $this->setError($e->getMessage());
                echo Text::_('COM_JEM_IMPORT_ERROR_STORE') . $e->getMessage() . "\n";
                $rec['error']++;
                $rec['errorids'] .= ($rec['errorids'] !== '' ? ',' : '') . $row[0];
                $this->appendImportErrorDetail($rec, $sourceLine, $e->getMessage());
            }
        }

        return $rec;
    }


    /**
     * Create the complete result consumed by the CSV controller and row journal.
     *
     * @return array Counts, identifier lists and bounded validation details.
     */
    private function emptyImportResult(): array
    {
        return array(
            'added' => 0, 'updated' => 0, 'ignored' => 0, 'ignoredids' => '',
            'duplicated' => 0, 'duplicatedids' => '', 'replaced' => 0, 'replacedids' => '',
            'error' => 0, 'errorids' => '', 'error_details' => array(),
        );
    }

    /**
     * Validate an original relation ID before converting it to an integer.
     *
     * @param mixed $value Original CSV value or an already validated record ID.
     * @param string $field Reference field used in the validation message.
     * @return int Positive ID representable by the relation table's signed INT columns.
     * @throws RuntimeException When the value is not a valid positive integer ID.
     */
    private function normaliseRelationId($value, string $field): int
    {
        $digits = is_int($value) || is_string($value) ? trim((string) $value, " \t\r\n") : '';
        $number = ltrim($digits, '0');
        if (
            !ctype_digit($digits) || $number === '' || strlen($number) > 10
            || (strlen($number) === 10 && strcmp($number, '2147483647') > 0)
        ) {
            throw new RuntimeException(Text::sprintf('COM_JEM_IMPORT_RELATION_INVALID_ID', $field));
        }

        return (int) $number;
    }

    /**
     * Check all relation references before deleting or updating any existing link.
     *
     * @param array $events Event IDs mapped to category IDs and ordering values.
     * @param array $sourceLines CSV line numbers indexed by event and category IDs.
     * @return array|null First invalid reference with its line and reason, or null.
     */
    private function findInvalidRelationReference(array $events, array $sourceLines): ?array
    {
        $references = array('itemid' => array(), 'catid' => array());
        foreach ($events as $itemid => $cats) {
            $lines = $sourceLines[$itemid] ?? array();
            $line = (int) (reset($lines) ?: 0);
            try {
                $eventId = $this->normaliseRelationId($itemid, 'itemid');
                $references['itemid'][$eventId] ??= $line;
                foreach (array_keys((array) $cats) as $catid) {
                    $line = (int) ($sourceLines[$itemid][$catid] ?? 0);
                    $categoryId = $this->normaliseRelationId($catid, 'catid');
                    $references['catid'][$categoryId] ??= $line;
                }
            } catch (RuntimeException $error) {
                return array('line' => $line, 'reason' => $error->getMessage());
            }
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        foreach (array('itemid' => '#__jem_events', 'catid' => '#__jem_categories') as $field => $table) {
            // Bound query size without issuing a separate lookup for every CSV row.
            foreach (array_chunk($references[$field], 500, true) as $ids) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName($table))
                    ->where($db->quoteName('id') . ' IN (' . implode(',', array_keys($ids)) . ')');
                $existing = array_fill_keys(array_map('intval', $db->setQuery($query)->loadColumn()), true);
                foreach ($ids as $id => $line) {
                    if (!isset($existing[$id])) {
                        return array(
                            'line' => $line,
                            'reason' => Text::sprintf('COM_JEM_IMPORT_RELATION_MISSING_ID', $field, $id),
                        );
                    }
                }
            }
        }

        return null;
    }

    /**
     * Return source position metadata added by the import controller.
     *
     * @param   array|object  $row  Imported row.
     *
     * @return integer|null
     */
    private function getImportSourceLine($row)
    {
        $line = is_array($row)
            ? ($row['_jem_source_line'] ?? null)
            : ($row->_jem_source_line ?? null);

        return is_numeric($line) && (int) $line > 0 ? (int) $line : null;
    }

    /** Keep only a few bounded row errors for the import result message. */
    private function appendImportErrorDetail(array &$result, $sourceLine, string $reason): void
    {
        $this->getImportJournal()->record('error', 0, $reason);
        if (count($result['error_details']) >= 3) {
            return;
        }

        $result['error_details'][] = array(
            'line' => (int) $sourceLine,
            'reason' => substr(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', strip_tags($reason))), 0, 300),
        );
    }

    /**
     * Import data corresponding to fieldsname into events table
     *
     * @param  string  $tablename  Name of the table where to add the data
     * @param  string  $prefix     Table class prefix
     * @param  array   $fieldsname Name of the fields
     * @param  array   $data       The records
     * @param  boolean $replace    Replace if ID already exists
     *
     * @return array   Number of records inserted and updated
     */
    private function import($tablename, $prefix, $fieldsname, &$data, $replace = true)
    {
        $rec = $this->emptyImportResult();

        // cats_event_relations table requires different handling
        if (strcasecmp($tablename, 'jem_cats_event_relations') == 0) {
            $events = array();
            $sourceLines = array();
            $itemidx = $catidx = $orderidx = false;

            foreach ($fieldsname as $k => $field) {
                switch ($field) {
                case 'itemid':   $itemidx  = $k; break;
                case 'catid':    $catidx   = $k; break;
                case 'ordering': $orderidx = $k; break;
                }
            }
            if (($itemidx === false) || ($catidx === false)) {
                $rec['error'] = 1;
                $this->appendImportErrorDetail($rec, 1, Text::_('COM_JEM_IMPORT_RELATION_REQUIRED_FIELDS'));
                return $rec;
            }

            // parse each row
            foreach ($data as $row) {
                $sourceLine = $this->getImportSourceLine($row);
                try {
                    $itemid = $this->normaliseRelationId($row[$itemidx] ?? null, 'itemid');
                    $catid = $this->normaliseRelationId($row[$catidx] ?? null, 'catid');
                } catch (RuntimeException $error) {
                    $rec['error']++;
                    $this->getImportJournal()->begin('catevents', $sourceLine, 0);
                    $this->appendImportErrorDetail($rec, $sourceLine, $error->getMessage());
                    continue;
                }
                $values = array(
                    'itemid' => $itemid,
                    'catid' => $catid,
                    'ordering' => ($orderidx !== false) ? $row[$orderidx] : 0,
                );
                $values = JemImportSecurityHelper::sanitiseRecord(
                    $values,
                    $tablename,
                    $this->getImportSourceLine($row)
                );

                // collect categories for each event; we get array( itemid => array( catid => ordering ) )
                $events[$itemid][$catid] = $values['ordering'];
                $sourceLines[$itemid][$catid] = $sourceLine;
            }

            // Reject the entire file before touching any existing category assignment.
            return $rec['error'] ? $rec : $this->storeCatsEventRelations($events, $replace, $sourceLines);
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        // in case imported data has no key field explicitely add it with value 0 and don't try to replace
        $presetkey = in_array('id', $fieldsname) ? false : 'id';
        if (!empty($presetkey)) {
            $replace = false; // useless without imported key values
        }

        // we MUST reset key 'id' ourself
        $pk = $replace ? false : 'id';

        // retrieve the specified table
        $object = Table::getInstance($tablename, $prefix);
        $objectname = get_class($object);
        $kind = array('JemTableEvent' => 'events', 'JemTableVenue' => 'venues', 'JemTableCategory' => 'categories')[$objectname] ?? $tablename;
        $rootkey = $this->_rootkey();

        if ($kind === 'events') {
            require_once JPATH_SITE . '/components/com_jem/classes/specialdaypublication.class.php';
            $publication = new JemSpecialDayPublication();
        }

        $events = []; // collects cat event relations
        $relationSourceLines = array();
        $categoryIds = array();

        // parse each row
        foreach ($data as $row) {
            $sourceLine = $this->getImportSourceLine($row);
            $values = [];

            if ($presetkey) {
                $values[$presetkey] = 0;
            }

            // parse each specified field and retrieve corresponding value for the record
            foreach ($fieldsname as $k => $field) {
                $values[$field] = ($field !== $pk) ? $row[$k] : 0; // set key to given value or 0 depending on $replace
            }

            $this->getImportJournal()->begin($kind, $sourceLine, (int) ($values['id'] ?? 0));
            // Preserve the original category IDs for validation, before text sanitisation.
            $rawCategories = $values['categories'] ?? null;
            $values = JemImportSecurityHelper::sanitiseRecord($values, $kind, $sourceLine);

            if (strcasecmp($objectname, 'JemTableCategory') == 0) {
                // Asset IDs belong to this Joomla installation, never to the source CSV.
                unset($values['asset_id']);
                if ((int) ($values['id'] ?? 0) === 1 || strtolower(trim($values['catname'] ?? '')) === 'root') {
                    $rec['ignored']++;
                    $this->getImportJournal()->record('ignored', 0, 'The local root category is preserved.');
                    continue;
                }

                // check if column "parent_id" exists
                if (array_key_exists('parent_id', $values)) {
                    // when not in replace mode the parent_id is set to the rootkey
                    if (!$replace){
                        $values['parent_id'] = $rootkey;
                    } else {
                        // when replacing and value is null or 0 the rootkey is assigned
                        if ($values['parent_id'] == null || $values['parent_id'] == 0) {
                            $values['parent_id'] = $rootkey;
                            //$parentid = $values['parent_id'];
                        } else {
                        // in replace mode and value
                            //$parentid = $values['parent_id'];
                        }
                    }
                } else {
                    // column parent_id is not detected
                    $values['parent_id'] = $rootkey;
                    //$parentid = $values['parent_id'];
                }

                // check if column "lft" exists
                if (array_key_exists('lft', $values)) {
                    if ($values['lft'] == '0') {
                        $values['lft'] = '';
                    }
                }
            } // if 'JemTableCategory'


            // Bind the data
            $object->reset(); // clear old data first - which does NOT reset 'id' !
            $loaded = $replace && !empty($values['id']) && $object->load((int) $values['id']);
            $values = $this->applyImportAuthor($values, $kind, $object, $loaded);
            $object->bind($values);

            // check/store function for the Category Table
            if (strcasecmp($objectname, 'JemTableCategory') == 0) {
                // Make sure the data is valid
                if (!$object->checkCsvImport()) {
                    $this->setError($object->getError());
                    echo Text::_('COM_JEM_IMPORT_ERROR_CHECK') . $object->getError() . "\n";
                    $rec['error']++;
                    $rec['errorids'] .= ($rec['errorids'] !== '' ? ',' : '') . $row[0];
                    $this->appendImportErrorDetail($rec, $sourceLine, (string) $object->getError());
                    continue;
                }
            } else {
                // Check/Store of tables other then Category

                // Make sure the data is valid
                if (!$object->check()) {
                    $this->setError($object->getError());
                    echo Text::_('COM_JEM_IMPORT_ERROR_CHECK') . $object->getError() . "\n";
                    $rec['error']++;
                    $rec['errorids'] .= ($rec['errorids']!=""?',':'') . $row[0];
                    $this->appendImportErrorDetail($rec, $sourceLine, (string) $object->getError());
                    continue;
                }

            }

            try {
                // A closure may have changed since preview. Check the final bound event.
                if ($kind === 'events') {
                    $error = $publication->error((array) $object);
                    if ($error !== '') {
                        throw new RuntimeException($error);
                    }
                }

                $storeMethod = strcasecmp($objectname, 'JemTableCategory') === 0 ? 'storeCsvImport' : 'store';
                $outcome = JemImportPersistenceHelper::store($object, $db, (bool) $replace, $storeMethod, true);
                $rec[$outcome]++;
                $this->getImportJournal()->record($outcome, (int) $object->id);
                if (strcasecmp($objectname, 'JemTableCategory') === 0) {
                    $categoryIds[] = (int) $object->id;
                }
            } catch (\RuntimeException $e) {
                $this->setError($e->getMessage());
                echo Text::_('COM_JEM_IMPORT_ERROR_STORE') . $e->getMessage() . "\n";
                $rec['error']++;
                $rec['errorids'] .= ($rec['errorids'] !== '' ? ',' : '') . $row[0];
                $this->appendImportErrorDetail($rec, $sourceLine, $e->getMessage());
                continue;
            }

            if (strcasecmp($objectname, 'JemTableEvent') == 0) {
                // we need to update the categories-events table too
                // store cat relations
                if (isset($values['categories'])) {
                    $cats = explode(',', (string) $rawCategories);
                    foreach ($cats as $cat) {
                        try {
                            $catid = $this->normaliseRelationId($cat, 'catid');
                            $events[$object->id][$catid] = 0;
                            $relationSourceLines[$object->id][$catid] = $sourceLine;
                        } catch (RuntimeException $error) {
                            $rec['error']++;
                            $this->getImportJournal()->begin($kind, $sourceLine, (int) $object->id);
                            $this->appendImportErrorDetail($rec, $sourceLine, $error->getMessage());
                        }
                    }
                }
            }
        } // foreach

        // Specific actions outside the foreach loop

        if (strcasecmp($objectname, 'JemTableCategory') == 0) {
            if (!$rec['error']) {
                JemCategoryImportHelper::complete($object, $db, $categoryIds);
            }
        }

        if (strcasecmp($objectname, 'JemTableEvent') == 0) {
            // store cat event relations
            if (!empty($events) && !$rec['error']) {
                $relations = $this->storeCatsEventRelations($events, $replace, $relationSourceLines);
                $rec['error'] += $relations['error'];
                $rec['error_details'] = array_slice(array_merge($rec['error_details'], $relations['error_details']), 0, 3);
            }

            // force the cleanup to update the imported events status
            JemConfig::getInstance()->set('lastupdate', 0);
        }

        return $rec;
    }

    /**
     * Stores category event relations in cats_event_relations table
     *
     * @param  array   $events  event ids with categories and ordering
     *                          format: array(itemid => array(catid => ordering))
     * @param  boolean $replace Replace if event-cat pair already exists
     * @param  array $sourceLines Source lines indexed by event and category IDs.
     *
     * @return array Complete import result, including any reference validation failure.
     */
    private function storeCatsEventRelations(array $events, $replace = true, array $sourceLines = array())
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $columns = array('catid', 'itemid', 'ordering');
        $result = $this->emptyImportResult();
        $invalid = $this->findInvalidRelationReference($events, $sourceLines);
        if ($invalid !== null) {
            $result['error'] = 1;
            $this->getImportJournal()->begin('catevents', $invalid['line'], 0);
            $this->appendImportErrorDetail($result, $invalid['line'], $invalid['reason']);
            return $result;
        }

        // store data
        foreach ($events as $itemid => $cats) {
            $itemid = (int) $itemid;
            // remove "old", unneeded relations of this event
            $query = $db->getQuery(true);
            $query->delete($db->quoteName('#__jem_cats_event_relations'));
            $query->where($db->quoteName('itemid') . '=' . $db->quote($itemid));
            if ($replace && is_array($cats) && count($cats)) { // keep records we can update
                $query->where('NOT catid IN ('.implode(',', $db->quote(array_keys($cats))).')');
            }
            $db->setQuery($query);
            $db->execute();

            if (is_array($cats) && count($cats)) {
                $values = array();
                foreach($cats as $catid => $order)
                {
                    $catid = (int) $catid;
                    if ($replace) { // search for record to update
                        $query_id = $db->getQuery(true);
                        $query_id->select($db->quoteName('id'));
                        $query_id->from($db->quoteName('#__jem_cats_event_relations'));
                        $query_id->where($db->quoteName('itemid') . '=' . $db->quote($itemid));
                        $query_id->where($db->quoteName('catid') . '=' . $db->quote($catid));
                        $db->setQuery($query_id);
                        $id = $db->loadResult();
                    } else { // all records are deleted so always insert new records
                        $id = 0;
                    }

                    if ($id > 0) {
                        // record found: update
                        $query_upd = $db->getQuery(true);
                        $query_upd->update($db->quoteName('#__jem_cats_event_relations'));
                        $query_upd->set($db->quoteName('ordering') . '=' . $db->quote($order));
                        $query_upd->where($db->quoteName('id') . '=' . $db->quote($id));
                        $db->setQuery($query_upd);
                        if ($db->execute() !== false) {
                            $result['updated']++;
                        }
                    } else {
                        // not found: add new record
                        $values[] = implode(',', array($catid, $itemid, (int) $order));
                    }
                }

                // some new records to add?
                if (count($values)) {
                    $query = $db->getQuery(true);
                    $query->insert($db->quoteName('#__jem_cats_event_relations'));
                    $query->columns($db->quoteName($columns));
                    $query->values($values);
                    $db->setQuery($query);
                    if ($db->execute() !== false) {
                        $result['added'] += count($values);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Detect an installation of Eventlist.
     *
     * @return string The version string of the detected Eventlist component or false
     */
    public function getEventlistVersion()
    {
        $db = $this->_db;
        $query = $db->getQuery('true');
        $query->select('manifest_cache')
              ->from('#__extensions')
              ->where("type='component' AND (name='eventlist' AND element='com_eventlist')");

        $db->setQuery($query);
        $result = $db->loadObject();

        // Eventlist not found in extension table
        if (is_null($result)) {
            return false;
        }

        try {
            $par = $result->manifest_cache;
            $params = new Registry;
            $params->loadString($par, 'JSON');
            return $params->get('version', false);
        }
        catch(Exception $e) {
            JemHelper::addLogEntry($e->getMessage(), __METHOD__, Log::ERROR);
            return false;
        }
    }

    /**
     * Returns a list of Eventlist data tables and the number of rows or null
     * if the table does not exist.
     *
     * @return array The list of tables
     */
    public function getEventlistTablesCount()
    {
        $tables = array(
            'eventlist_attachments' => '',
            'eventlist_categories' => '',
            'eventlist_cats_event_relations' => '',
            'eventlist_events' => '',
            'eventlist_groupmembers' => '',
            'eventlist_groups' => '',
            'eventlist_register' => '',
            'eventlist_venues' => '');

        return $this->getTablesCount($tables, $this->elprefix);
    }

    /**
     * Returns a list of JEM data tables and the number of rows or null if the
     * table does not exist.
     *
     * @return array The list of tables
     */
    public function getJemTablesCount()
    {
        $tables = array(
                'jem_attachments' => '',
                'jem_categories' => '',
                'jem_cats_event_relations' => '',
                'jem_events' => '',
                'jem_groupmembers' => '',
                'jem_groups' => '',
                'jem_register' => '',
                'jem_venues' => '');

        return $this->getTablesCount($tables, $this->jemprefix);
    }

    /**
     * Returns a list of tables and the number of rows or null if the
     * table does not exist.
     *
     * @param  array  $tables An array of table names without prefix
     * @param  string $prefix The table prefix (JEM and EL tables can have a different prefix!)
     * @return array  The list of tables
     */
    public function getTablesCount($tables, $prefix)
    {
        $db = $this->_db;
        $db_tables = $db->setQuery('SHOW TABLES')->loadColumn();
        $resolvedPrefix = $prefix === '#__' ? $db->getPrefix() : $prefix;

        if (!preg_match('/^[A-Za-z0-9_]+$/', $resolvedPrefix)) {
            throw new RuntimeException('Invalid import table prefix.');
        }

        foreach ($tables as $table => $value) {
            if (in_array($resolvedPrefix . $table, $db_tables, true)) {
                $query = $db->getQuery('true');

                $query->select('COUNT(*)')
                    ->from($db->quoteName($prefix.$table));

                $db->setQuery($query);

                try {
                    $tables[$table] = $db->loadResult();
                    // Don't count the root category
                    if (strcasecmp($table, 'jem_categories') === 0) {
                        $tables[$table] = max(0, (int) $tables[$table] - 1);
                    }
                } catch (Exception $e) {
                    $tables[$table] = null;
                }
            }else{
                $tables[$table] = null;
            }

        }

        return $tables;
    }

    /**
     * Returns the number of rows of an eventlist table or null if the table does not exist.
     *
     * @param  string $table The name of the table without prefix
     * @return mixed  The number of rows or null
     */
    public function getEventlistTableCount($table)
    {
        $tables = array($table => '');
        $tablesCount = $this->getTablesCount($tables, $this->elprefix);
        return $tablesCount[$table];
    }


    /**
     * Returns the data of a table.
     *
     * @param  string $tablename  The name of the table without prefix
     * @param  int    $limitStart The limit start of the query
     * @param  int    $limit      The limit of the query
     * @return array  The data
     */
    public function getEventlistData($tablename, $limitStart = null, $limit = null)
    {
        $db = $this->_db;
        $query = $db->getQuery('true');

        $query->select('*')
              ->from($this->elprefix.$tablename);

        if ($limitStart !== null && $limit !== null) {
            $db->setQuery($query, $limitStart, $limit);
        } else {
            $db->setQuery($query);
        }

        return $db->loadObjectList();
    }

    /**
     * Changes old Eventlist data to fit the JEM standards.
     *
     * @param  string $tablename The name of the table
     * @param  array  $data      The data to work with
     * @return array  The changed data
     *
     * @Todo   potentially dangerous references to "foreign" objects:
     *         user id: creator/editor, attendee (!), group member (!)
     *         contact id: contact for events
     *         access id: view access level for events, categories
     */
    public function transformEventlistData($tablename, &$data)
    {
        // attachments - MUST be transformed after potential objects are stored!
        if (strcasecmp($tablename, 'attachments') === 0) {
            $default_view_level = Factory::getConfig()->get('access', 1);
            $valid_view_levels  = $this->_getViewLevels();
            $current_user_id    = JemFactory::getUser()->get('id');
            $valid_user_ids     = $this->_getUserIds();

            foreach ($data as $row) {
                if (isset($row->access) && $this->usesLegacyEventlistAccess()) {
                    $row->access = (int) $row->access + 1;
                }

                $this->assertEventlistAccess($row->access ?? null, $valid_view_levels);

                if (empty($row->access) || !in_array($row->access, $valid_view_levels)) {
                    $row->access = $this->_getObjectViewLevel($row->object, $default_view_level);
                }

                // Check user id
                $addedBy = isset($row->added_by) ? $row->added_by : (isset($row->created_by) ? $row->created_by : null);
                if (empty($addedBy) || !in_array($addedBy, $valid_user_ids)) {
                    $addedBy = $current_user_id;
                }
                // Map EL field names to JEM field names
                $row->created_by = $addedBy;
                if (isset($row->added)) {
                    $row->created = $row->added;
                }
            }
        }
        // categories
        elseif (strcasecmp($tablename, 'categories') === 0) {
            $default_view_level = Factory::getConfig()->get('access', 1);
            $valid_view_levels  = $this->_getViewLevels();
            $current_user_id    = JemFactory::getUser()->get('id');
            $valid_user_ids     = $this->_getUserIds();

            foreach ($data as $row) {
                // JEM now has a root category, so we shift IDs by 1
                $row->id++;
                $row->parent_id++;
                $row->title = (string) ($row->catname ?? '');

                // Description field has been renamed
                if ($row->catdescription) {
                    $row->description = $row->catdescription;
                }

                // Ensure category has a valid view access level
                if (isset($row->access) && $this->usesLegacyEventlistAccess()) {
                    // move from old (0, 1, 2) to (1, 2, 3)
                    ++$row->access;
                }
                $this->assertEventlistAccess($row->access ?? null, $valid_view_levels);
                if (empty($row->access) || !in_array($row->access, $valid_view_levels)) {
                    $row->access = $default_view_level;
                }

                // Check user id
                if (empty($row->created_user_id) || !in_array($row->created_user_id, $valid_user_ids)) {
                    $row->created_user_id = $current_user_id;
                }
            }
        }
        // cats_event_relations
        elseif (strcasecmp($tablename, 'cats_event_relations') === 0) {
            $dataNew = array();
            foreach ($data as $row) {
                // Category-event relations is now stored in seperate table
                if (isset($row->catsid)) { // events table of EL 1.0.2
                    $rowNew = new stdClass();
                    $rowNew->catid = $row->catsid;
                    $rowNew->itemid = $row->id;
                    $rowNew->ordering = 0;
                    // JEM now has a root category, so we shift IDs by 1
                    $rowNew->catid++;
                    $dataNew[] = $rowNew;
                } else { // cats_event_relations table of EL 1.1
                    $row->catid++;
                    $dataNew[] = $row;
                }
            }

            return $dataNew;
        }
        // events
        elseif (strcasecmp($tablename, 'events') === 0) {
            $default_view_level = Factory::getConfig()->get('access', 1);
            $valid_view_levels  = $this->_getViewLevels();
            $cat_levels         = $this->_getCategoryViewLevels();
            $current_user_id    = JemFactory::getUser()->get('id');
            $valid_user_ids     = $this->_getUserIds();

            foreach ($data as $row) {
                // No start date is now represented by a NULL value
                if ($row->dates == '0000-00-00') {
                    $row->dates = null;
                }

                // Recurrence fields have changed meaning between EL 1.0.2 and EL 1.1
                // Also on EL 1.0.2 we don't know first event of recurrence set
                //  so we MUST ignore archived events (there will be only one published event of each set)
                if (!isset($row->recurrence_limit_date)) {
                    // EL 1.0.x
                    if ($row->published == -1) {
                        // archived: clear recurrence parameters
                        $row->recurrence_number = 0;
                        $row->recurrence_type = 0;
                    }
                    elseif ($row->recurrence_counter != '0000-00-00') {
                        $row->recurrence_limit_date = $row->recurrence_counter;
                    }
                    $row->recurrence_counter = 0;
                } else {
                    // EL 1.1 - nothings to adapt
                }

                // Published/state values have changed meaning
                if ($row->published == -1) {
                    $row->published = 2; // archived
                }

                // Check if author_ip contains crap
                if (strpos($row->author_ip, 'COM_EVENTLIST') === 0) {
                    $row->author_ip = "";
                }

                // Description field has been renamed
                if ($row->datdescription) {
                    $row->introtext = $row->datdescription;
                }

                // Set view access level to category's view level or default view level
                if (isset($row->access) && $this->usesLegacyEventlistAccess()) {
                    // move from old (0, 1, 2) to (1, 2, 3)
                    ++$row->access;
                }
                $this->assertEventlistAccess($row->access ?? null, $valid_view_levels);
                if (empty($row->access) || !in_array($row->access, $valid_view_levels)) {
                    if (isset($row->catsid)) {
                        $row->access = (empty($row->catsid) || !array_key_exists($row->catsid, $cat_levels))
                                       ? $default_view_level : $cat_levels[$row->catsid];
                    } else {
                        // no catsid field, so we should have cats_event_relations table
                        // try to find unique level
                        $row->access = $this->_getEventViewLevelFromCats($row->id, $default_view_level);
                        if (!in_array($row->access, $valid_view_levels)) {
                            $row->access = $default_view_level;
                        }
                    }
                }

                // Check user id
                if (empty($row->created_by) || !in_array($row->created_by, $valid_user_ids)) {
                    $row->created_by = $current_user_id;
                }
            }
        }
        // groupmembers
        elseif (strcasecmp($tablename, 'groupmembers') === 0) {
            $valid_user_ids = $this->_getUserIds();

            foreach ($data as $k => $row) {
                // Check user id - REMOVE unknown users
                if (empty($row->member) || !in_array($row->member, $valid_user_ids)) {
                    //$row->member = 0;
                    unset($data[$k]);
                    continue;
                }
            }
        }
        // groups
        elseif (strcasecmp($tablename, 'groups') === 0) {
        }
        // register
        elseif (strcasecmp($tablename, 'register') === 0) {
            $valid_user_ids = $this->_getUserIds();

            foreach ($data as $k => $row) {
                // Check if uip contains crap
                if (strpos($row->uip, 'COM_EVENTLIST') === 0) {
                    $row->uip = '';
                }

                // Check user id - REMOVE unknown users - !!!
                if (empty($row->uid) || !in_array($row->uid, $valid_user_ids)) {
                    //$row->uid = 0;
                    unset($data[$k]);
                    continue;
                }

                $row->reference = JemRegistrationIdentity::generateRegistrationReference();
            }
        }
        // venues
        elseif (strcasecmp($tablename, 'venues') === 0) {
            $current_user_id = JemFactory::getUser()->get('id');
            $valid_user_ids  = $this->_getUserIds();

            foreach ($data as $row) {
                // Column name has changed
                $row->postalCode = $row->plz;

                // Check if author_ip contains crap
                if (strpos($row->author_ip, 'COM_EVENTLIST') === 0) {
                    $row->author_ip = "";
                }

                // Country changes
                if (strcasecmp($row->country, 'AN') === 0) {
                    $row->country = 'NL'; // Netherlands Antilles to Netherlands
                }

                // Check user id
                if (empty($row->created_by) || !in_array($row->created_by, $valid_user_ids)) {
                    $row->created_by = $current_user_id;
                }
            }
        }

        return $data;
    }

    /**
     * EventList 1.0.x stores category IDs directly on events and uses the
     * Joomla 1.5 access values 0/1/2. EventList 1.1 uses a relation table.
     */
    private function usesLegacyEventlistAccess(): bool
    {
        if ($this->legacyEventlistAccess === null) {
            $columns = $this->_db->getTableColumns($this->elprefix . 'eventlist_events');
            $this->legacyEventlistAccess = array_key_exists('catsid', $columns);
        }

        return $this->legacyEventlistAccess;
    }

    private function assertEventlistAccess($access, array $validLevels): void
    {
        if ($access !== null && $access !== '' && !in_array((int) $access, array_map('intval', $validLevels), true)) {
            throw new RuntimeException('EventList access level has no matching Joomla view level.');
        }
    }

    /**
     * Saves the data to the database
     * @param  string $tablename The name of the table
     * @param  array  $data      The data to save
     */
    public function storeJemData($tablename, &$data)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $replace = true;
        if ((strcasecmp($tablename, 'jem_groupmembers') === 0) ||
            (strcasecmp($tablename, 'jem_cats_event_relations') === 0) ||
            (strcasecmp($tablename, 'jem_attachments') === 0)) {
            $replace = false;
        }

        $ignore = array ();
        if (!$replace) {
            $ignore[] = 'id'; // we MUST ignore id field to ensure it's inserted. otherwise it will be silently (not) updated!
         }
        $rec = array ('added' => 0, 'updated' => 0, 'error' => 0);

        foreach ($data as $row) {
            $object = Table::getInstance($tablename, ''); // don't optimise this, you get trouble with 'id'...
            $sourceLine = $this->getImportSourceLine($row);
            $row = (object) JemImportSecurityHelper::sanitiseRecord(get_object_vars($row), $tablename, $sourceLine);
            unset($row->_jem_source_line);
            $object->bind($row, $ignore);

            // Make sure the data is valid
            if (!$object->check()) {
                $this->setError($object->getError());
                echo Text::_('COM_JEM_IMPORT_ERROR_CHECK').$object->getError()."\n";
                $rec['error']++;
                continue ;
            }

            try {
                $rec[JemImportPersistenceHelper::store($object, $db, $replace)]++;
            } catch (\RuntimeException $e) {
                $this->setError($e->getMessage());
                echo Text::_('COM_JEM_IMPORT_ERROR_STORE') . $e->getMessage() . "\n";
                $rec['error']++;
            }
        }

        return $rec;
    }

    /**
     * Returns true if the tables already contain JEM data
     * @return boolean  True if data exists
     */
    public function getExistingJemData()
    {
        $tablesCount = $this->getJemTablesCount();

        foreach ($tablesCount as $tableCount) {
            if ($tableCount !== null && $tableCount > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copies the Eventlist images to JEM folder
     */
    public function copyImages()
    {

        $folders = array('categories', 'events', 'venues');

        // Add the thumbnail folders to the folders list
        foreach ($folders as $folder) {
            $folders[] = $folder.'/small';
        }

        foreach ($folders as $folder) {
            $fromFolder = JPATH_SITE.'/images/eventlist/'.$folder.'/';
            $toFolder   = JPATH_SITE.'/images/jem/'.$folder.'/';

            if (is_dir($fromFolder) && is_dir($toFolder)) {
                $files = Folder::files($fromFolder, null, false, false);

                foreach ($files as $file) {
                    if (!is_file($toFolder.$file)) {
                        File::copy($fromFolder.$file, $toFolder.$file);
                    }
                }
            }
        }
    }

    /**
     * Copies the Eventlist (v1.1) attachments to JEM folder
     */
    public function copyAttachments()
    {
        $jemsettings = JemHelper::config();

        $fromFolder = JPATH_SITE.'/media/com_eventlist/attachments/';
        $toFolder   = JPATH_SITE.'/'.$jemsettings->attachments_path.'/';

        if (!is_dir($toFolder)) {
            Folder::create($toFolder);
        }

        if (is_dir($fromFolder) && is_dir($toFolder)) {
            $files = Folder::files($fromFolder, null, false, false);
            foreach ($files as $file) {
                if (!is_file($toFolder.$file)) {
                    File::copy($fromFolder.$file, $toFolder.$file);
                }
            }

            // attachments are stored in folders like "event123"
            // so we need to walk through all these subfolders
            $folders = Folder::folders($fromFolder, null, false, false);
            foreach ($folders as $folder) {
                if (!is_dir($toFolder.$folder)) {
                    Folder::create($toFolder.$folder);
                }

                $files = Folder::files($fromFolder.$folder, null, false, false);
                $folder .= '/';
                foreach ($files as $file) {
                    if (!is_file($toFolder.$folder.$file)) {
                        File::copy($fromFolder.$folder.$file, $toFolder.$folder.$file);
                    }
                }
            }
        }
    }

    /**
     * Returns all valid user ids.
     *
     * @return array All known user ids
     */
    protected function _getUserIds()
    {
        if (empty(static::$_user_ids))
        {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);
            $query->select('a.id')
                  ->from($db->quoteName('#__users') . ' AS a')
                  ->order('a.id');

            $db->setQuery($query);
            static::$_user_ids = $db->loadColumn();
        }

        return static::$_user_ids;
    }

    /**
     * Returns all view level ids.
     *
     * @return array All known view level ids
     */
    protected function _getViewLevels()
    {
        if (empty(static::$_view_levels))
        {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);
            $query->select('a.id')
                  ->from($db->quoteName('#__viewlevels') . ' AS a')
                  ->order('a.id');

            $db->setQuery($query);
            static::$_view_levels = $db->loadColumn();
        }

        return static::$_view_levels;
    }

    /**
     * Returns view level of all JEM categories.
     *
     * @return array Assoziative array with category-id => view-level-id
     */
    protected function _getCategoryViewLevels()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('a.id, a.access')
              ->from($db->quoteName('#__jem_categories') . ' AS a')
              ->order('a.id');

        $db->setQuery($query);
        return $db->loadAssocList('id', 'access');
    }

    /**
     * Tries to find a unique view level for given event using EL tables.
     *
     * @param  int     $eventId      ID of the event
     * @param  int     $defaultLevel Level returned if no one found
     * @return int     The view level found or $defaultLevel.
     */
    protected function _getEventViewLevelFromCats($eventId, $defaultLevel)
    {
        $ret = $defaultLevel;

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('c.access')
              ->from($db->quoteName($this->elprefix.'eventlist_categories') . ' AS c')
              ->from($db->quoteName($this->elprefix.'eventlist_cats_event_relations') . ' AS rel')
              ->where(array('rel.itemid = '.(int)$eventId, 'rel.catid = c.id'));
        $db->setQuery($query);
        $result = $db->loadColumn();

        if (is_array($result)) {
            $result = array_unique($result);
            if (count($result) == 1) {
                $ret = array_pop($result);
            }
        }

        return $ret;
    }

    /**
     * Gets view level of the object an attachment refers to.
     *
     * @param  string $object  object in form 'typeid' as taken from attachments table,
     *                         type = (event, venue, category), id = a number; e.g. 'event42'
     * @param  int    $default view level to return if no one found
     *
     * @return int    The view level found or $defaultLevel.
     */
    protected function _getObjectViewLevel($object, $default)
    {
        $result = $default;

        $ok = preg_match('/([^0-9]+)([0-9]+)/', $object, $matches);
        if ($ok && (count($matches) == 3)) {
            $id = $matches[2];
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);

            switch ($matches[1]) {
            case 'event':
                $query->select('access')->from($db->quoteName('#__jem_events'))->where('id = ' . $db->quote($id));
                $db->setQuery($query);
                $res = $db->loadResult();
                if (!empty($res)) {
                    $result = $res;
                }
                break;
            case 'category':
                $query->select('access')->from($db->quoteName('#__jem_categories'))->where('id = ' . $db->quote($id));
                $db->setQuery($query);
                $res = $db->loadResult();
                if (!empty($res)) {
                    $result = $res;
                }
                break;
            case 'venue':
            default:
                // return default value
                break;
            }
        }

        return $result;
    }

    /**
     * Get id of root-category
     */
    private function _rootkey()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select('c.id');
        $query->from('#__jem_categories AS c');
        $query->where('c.alias LIKE "root"');
        $db->setQuery($query);


        // Check for DB error.
        try
        {
            $key = $db->loadResult();
            return $key;
        }
        catch (RuntimeException $e)
        {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
        }
    }
}
?>
