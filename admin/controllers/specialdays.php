<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Session\Session;
use Joomla\Utilities\ArrayHelper;

require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importencoding.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importbudget.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/helpers/importspecialdays.php';
require_once JPATH_SITE . '/components/com_jem/helpers/helper.php';
require_once JPATH_SITE . '/components/com_jem/classes/specialdaydate.class.php';

class JemControllerSpecialdays extends AdminController
{
    protected $text_prefix = 'COM_JEM_SPECIAL_DAYS';
    protected static $importLoggerAdded = false;

    public function getModel($name = 'Specialday', $prefix = 'JemModel', $config = array('ignore_request' => true))
    {
        return parent::getModel($name, $prefix, $config);
    }

    public function saveOrderAjax()
    {
        JemHelper::requirePostToken();

        $app = Factory::getApplication();
        $user = $app->getIdentity();

        if (!$user->authorise('core.edit.state', 'com_jem') && !$user->authorise('core.admin', 'com_jem')) {
            echo '0';
            $app->close();
        }

        $cid = $app->input->post->get('cid', array(), 'array');
        $order = $app->input->post->get('order', array(), 'array');
        ArrayHelper::toInteger($cid);
        ArrayHelper::toInteger($order);

        if (empty($cid) || count($cid) !== count($order)) {
            echo '0';
            $app->close();
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        foreach ($cid as $index => $id) {
            if ($id <= 0) {
                continue;
            }

            $query = $db->getQuery(true)
                ->update($db->quoteName('#__jem_special_days'))
                ->set($db->quoteName('ordering') . ' = ' . (int) ($order[$index] ?? ($index + 1)))
                ->where($db->quoteName('id') . ' = ' . (int) $id);
            $db->setQuery($query);
            $db->execute();
        }

        echo '1';
        $app->close();
    }

    public function remove()
    {
        Session::checkToken() or jexit(Text::_('COM_JEM_GLOBAL_INVALID_TOKEN'));

        $app = Factory::getApplication();
        $user = $app->getIdentity();

        if (!$user->authorise('core.delete', 'com_jem')) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $cid = $app->input->get('cid', array(), 'array');
        ArrayHelper::toInteger($cid);
        $cid = array_filter($cid);

        if (empty($cid)) {
            throw new \Exception(Text::_('COM_JEM_SELECT_AN_ITEM_TO_DELETE'), 500);
        }

        $model = $this->getModel('specialday');

        if ($model->delete($cid)) {
            $app->enqueueMessage(Text::plural('COM_JEM_SPECIAL_DAYS_N_ITEMS_DELETED', count($cid)));
        } else {
            $app->enqueueMessage($model->getError(), 'error');
        }

        $this->setRedirect('index.php?option=com_jem&view=specialdays');
    }

    public function importCsv()
    {
        Session::checkToken() or jexit(Text::_('COM_JEM_GLOBAL_INVALID_TOKEN'));

        $app = Factory::getApplication();
        $user = $app->getIdentity();

        if (!$user->authorise('core.create', 'com_jem')) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $file = $app->input->files->get('FileSpecialDays', array(), 'array');
        $replace = $app->input->post->getInt('replace_specialdays', 0);
        $redirect = $app->input->getInt('return_import', 0)
            ? 'index.php?option=com_jem&view=import#special-days'
            : 'index.php?option=com_jem&view=specialdays';

        if (empty($file['name'])) {
            $this->addSpecialDaysImportLog(Text::_('COM_JEM_IMPORT_SELECT_FILE'), Log::WARNING);
            $this->setRedirect($redirect, Text::_('COM_JEM_IMPORT_SELECT_FILE'), 'error');
            return;
        }

        if (!empty($file['error']) || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv' || !is_uploaded_file($file['tmp_name'])) {
            $this->addSpecialDaysImportLog(Text::_('COM_JEM_IMPORT_PARSE_ERROR') . ' File: ' . ($file['name'] ?? ''), Log::WARNING);
            $this->setRedirect($redirect, Text::_('COM_JEM_IMPORT_PARSE_ERROR'), 'error');
            return;
        }

        try {
            JemImportBudgetHelper::assertFileSize($file['tmp_name']);
        } catch (RuntimeException $e) {
            $this->addSpecialDaysImportLog($e->getMessage(), Log::WARNING);
            $this->setRedirect($redirect, $e->getMessage(), 'error');
            return;
        }

        $jemconfig = JemConfig::getInstance()->toRegistry();
        $separator = $jemconfig->get('csv_separator', ';');
        $delimiter = $jemconfig->get('csv_delimiter', '"');
        $handle = fopen($file['tmp_name'], 'r');

        if (!$handle) {
            $this->addSpecialDaysImportLog(Text::_('COM_JEM_IMPORT_OPEN_FILE_ERROR') . ' File: ' . $file['name'], Log::WARNING);
            $this->setRedirect($redirect, Text::_('COM_JEM_IMPORT_OPEN_FILE_ERROR'), 'error');
            return;
        }

        $bom = pack('CCC', 0xEF, 0xBB, 0xBF);
        $firstChars = fread($handle, 3);
        if (strncmp($firstChars, $bom, 3) !== 0) {
            fseek($handle, 0);
        }

        $header = fgetcsv($handle, JemImportBudgetHelper::MAX_LINE_BYTES + 1, $separator, $delimiter, '');
        if (is_array($header) && count($header) === 1 && strpos((string) $header[0], ',') !== false && $separator !== ',') {
            $separator = ',';
            fseek($handle, (strncmp($firstChars, $bom, 3) === 0) ? 3 : 0);
            $header = fgetcsv($handle, JemImportBudgetHelper::MAX_LINE_BYTES + 1, $separator, $delimiter, '');
        } elseif (is_array($header) && count($header) === 1 && strpos((string) $header[0], ';') !== false && $separator !== ';') {
            $separator = ';';
            fseek($handle, (strncmp($firstChars, $bom, 3) === 0) ? 3 : 0);
            $header = fgetcsv($handle, JemImportBudgetHelper::MAX_LINE_BYTES + 1, $separator, $delimiter, '');
        }
        if ($header === false) {
            fclose($handle);
            $this->addSpecialDaysImportLog(Text::_('COM_JEM_IMPORT_PARSE_ERROR') . ' File: ' . $file['name'], Log::WARNING);
            $this->setRedirect($redirect, Text::_('COM_JEM_IMPORT_PARSE_ERROR'), 'error');
            return;
        }

        array_walk($header, 'jem_normalise_csv_utf8');
        $totalValueBytes = 0;

        try {
            JemImportBudgetHelper::assertTabularRow($header, $totalValueBytes);
        } catch (RuntimeException $e) {
            fclose($handle);
            $this->addSpecialDaysImportLog($e->getMessage(), Log::WARNING);
            $this->setRedirect($redirect, $e->getMessage(), 'error');
            return;
        }

        $fields = JemSpecialDayImport::header($header);

        if (!$fields) {
            fclose($handle);
            $this->addSpecialDaysImportLog(Text::_('COM_JEM_IMPORT_PARSE_ERROR') . ' File: ' . $file['name'], Log::WARNING);
            $this->setRedirect($redirect, Text::_('COM_JEM_IMPORT_PARSE_ERROR'), 'error');
            return;
        }

        $result = array('added' => 0, 'updated' => 0, 'ignored' => 0, 'error' => 0);
        $rowNumber = 1;
        $now = Factory::getDate()->toSql();
        $userId = (int) $user->id;

        while (($row = fgetcsv($handle, JemImportBudgetHelper::MAX_LINE_BYTES + 1, $separator, $delimiter, '')) !== false) {
            $rowNumber++;

            try {
                JemImportBudgetHelper::assertRecordCount($rowNumber - 1);
                JemImportBudgetHelper::assertTabularRow($row, $totalValueBytes);
            } catch (RuntimeException $e) {
                fclose($handle);
                $this->addSpecialDaysImportLog($e->getMessage(), Log::WARNING);
                $this->setRedirect($redirect, $e->getMessage(), 'error');
                return;
            }

            array_walk($row, 'jem_normalise_csv_utf8');

            if ($row === array(null) || count(array_filter($row, 'strlen')) === 0) {
                continue;
            }

            if (count($row) !== count($header)) {
                $result['error']++;
                $message = Text::sprintf('COM_JEM_IMPORT_CSV_COLUMN_COUNT', $rowNumber, count($header), count($row));
                $this->addSpecialDaysImportLog($message, Log::WARNING);
                $app->enqueueMessage($message, 'warning');
                continue;
            }

            $data = array();
            foreach ($fields as $index => $field) {
                if ($field === null) {
                    continue;
                }
                $data[$field] = $row[$index] ?? '';
            }

            $result[JemSpecialDayImport::importRow($data, (bool) $replace, $rowNumber, $userId, $now)]++;
        }

        fclose($handle);

        $message = Text::sprintf('COM_JEM_SPECIAL_DAYS_IMPORT_RESULT', $result['added'], $result['updated'], $result['ignored'], $result['error']);
        $this->addSpecialDaysImportLog(
            'Special Days CSV import from file "' . $file['name'] . '" completed. '
            . 'Added: ' . $result['added'] . ', updated: ' . $result['updated']
            . ', ignored: ' . $result['ignored'] . ', errors: ' . $result['error'] . '.',
            $result['error'] ? Log::WARNING : Log::INFO
        );
        $this->setRedirect($redirect, $message, $result['error'] ? 'warning' : 'message');
    }

    /**
     * Add a message to the Special Days import log file.
     *
     * @param   string   $message   Log message.
     * @param   integer  $priority  Joomla log priority.
     *
     * @return void
     */
    protected function addSpecialDaysImportLog($message, $priority = Log::INFO)
    {
        if (!self::$importLoggerAdded) {
            Log::addLogger(
                array(
                    'text_file' => 'jem-import-specialdays.log.php',
                    'text_entry_format' => '{DATE} {TIME} | {PRIORITY} | {CATEGORY} | {MESSAGE}',
                ),
                Log::ALL,
                array('JEM_IMPORT_SPECIAL_DAYS')
            );
            self::$importLoggerAdded = true;
        }

        Log::add($message, $priority, 'JEM_IMPORT_SPECIAL_DAYS');
    }
}
