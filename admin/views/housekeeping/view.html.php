<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Pagination\Pagination;

require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/housekeepingdiagnostics.class.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/housekeepingreports.class.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/housekeepingdefaults.class.php';
require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/housekeepingfiles.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/log.class.php';

/**
 * Housekeeping-View
 */
class JemViewHousekeeping extends JemAdminView
{

    public function display($tpl = null) {

        $app = Factory::getApplication();

        if (!JemHelperBackend::canManage('jem.tools.manage')) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $this->totalcats = $this->get('Countcats');
        $this->tool = $app->input->getCmd('tool', '');
        if ($this->tool === '' && $app->input->getInt('imageaudit', 0) === 1) {
            $this->tool = 'images';
        }

        if ($this->tool === 'pastevents') {
            require_once JPATH_COMPONENT_ADMINISTRATOR . '/classes/housekeepingevents.class.php';
            $this->pastEvents = null;
            $this->pastNonce = '';
            $app->setUserState(JemHousekeepingEvents::SESSION, null);
            if ($app->input->getInt('preview')) {
                try {
                    $this->pastEvents = JemHousekeepingEvents::preview(
                        Factory::getContainer()->get('DatabaseDriver'),
                        $app->input->getString('from', ''),
                        $app->input->getString('to', ''),
                        $app->input->getInt('after', 0)
                    );
                    if (array_filter(array_column($this->pastEvents['items'], 'snapshot'))) {
                        $this->pastNonce = JemHelper::issueActionNonce(JemHousekeepingEvents::ACTION);
                        $app->setUserState(JemHousekeepingEvents::SESSION, [
                            'user' => (int) $app->getIdentity()->id,
                            'nonce' => $this->pastNonce,
                            'items' => $this->pastEvents['items'],
                        ]);
                    }
                } catch (InvalidArgumentException $error) {
                    $app->enqueueMessage(Text::_('COM_JEM_PAST_EVENTS_RANGE_ERROR'), 'warning');
                }
            }
            $this->setLayout('pastevents');
        } elseif ($this->tool === 'attachmentrecovery') {
            $this->prepareDeletedResources();
        } elseif ($this->tool === 'diagnostics') {
            $reports = new JemHousekeepingReports();
            $this->diagnosticImported = JemHousekeepingReports::consumeRequestPreview();
            $this->diagnosticDebugAll = JemLog::getConfiguredLevel() === 5;
            $this->diagnosticReportId = max(0, $app->input->getInt('report', 0));
            $this->diagnosticStored = $reports->load($this->diagnosticReportId);
            $this->diagnosticRecent = $reports->recent(8);
            $this->diagnosticReport = $this->diagnosticStored['data']['report'] ?? null;
            $this->diagnosticDeleteAllowed = $app->getIdentity()->authorise('core.admin');
            $this->diagnosticDeleteNonce = $this->diagnosticDeleteAllowed && $this->diagnosticRecent
                ? JemHelper::issueActionNonce('housekeeping.deleteDiagnosticReport') : '';
            $this->diagnosticPage = max(1, $app->input->getInt('page', 1));
            $severity = $app->input->getCmd('severity', '');
            $this->diagnosticSeverity = in_array($severity, array('notice', 'warning', 'error'), true)
                ? $severity
                : '';
            $this->overrideDeleteAllowed = $app->getIdentity()->authorise('core.admin');
            $this->overrideDeleteNonce = $this->overrideDeleteAllowed && $this->diagnosticReport
                ? JemHelper::issueActionNonce('housekeeping.deleteOverrides') : '';
            $this->setLayout('diagnostics');
        } elseif ($this->tool === 'restore') {
            if (!JemHelperBackend::canManage('core.options')) {
                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }
            $this->restoreScope = $app->input->getCmd('scope', 'component');
            if (!in_array($this->restoreScope, array('component', 'view', 'module', 'plugin'), true)) {
                $this->restoreScope = 'component';
            }
            if ($this->restoreScope !== 'component' && !$app->getIdentity()->authorise('core.admin')) {
                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }
            $this->restoreTargetId = max(0, $app->input->getInt('target', 0));
            $defaults = new JemHousekeepingDefaults();
            $this->restoreTargets = $defaults->targets($this->restoreScope);
            $this->restoreCatalog = null;
            $this->restoreError = '';
            if ($this->restoreScope === 'component' || $this->restoreTargetId > 0) {
                try {
                    $this->restoreCatalog = $defaults->catalog($this->restoreScope, $this->restoreTargetId);
                } catch (\Throwable $error) {
                    $this->restoreError = $error->getMessage();
                }
            }
            $this->restorePreview = $app->getUserState('com_jem.housekeeping.restore_preview', null);
            $this->restoreRun = $app->getUserState('com_jem.housekeeping.restore_run', null);
            $this->restoreNonce = JemHelper::issueActionNonce('housekeeping.applyDefaults');
            $this->setLayout('restore');
        } elseif ($this->tool === 'files') {
            $files = new JemHousekeepingFiles(null, $this->getModel());
            $areas = JemHousekeepingFiles::areas();
            $this->filesArea = $app->input->getCmd('area', 'events');
            if (!in_array($this->filesArea, $areas, true)) {
                $this->filesArea = 'events';
            }
            $this->filesCounts = array();
            $this->filesCandidates = array();
            $this->filesErrors = array();
            foreach ($areas as $area) {
                try {
                    $list = $files->candidates($area);
                } catch (JemHousekeepingImageReferenceException $error) {
                    $this->filesCounts[$area] = null;
                    $this->filesErrors[$area] = $error->getMessage();
                    continue;
                }
                $this->filesCounts[$area] = count($list);
                if ($area === $this->filesArea) {
                    $this->filesCandidates = $list;
                }
            }
            $this->filesBatchLimit = JemHousekeepingFiles::BATCH_LIMIT;
            $this->filesNonce = $this->filesCandidates ? JemHelper::issueActionNonce('housekeeping.deleteUnusedFiles') : '';
            $run = $app->getUserState('com_jem.housekeeping.files_run', null);
            $this->filesRun = is_array($run) && ($run['area'] ?? '') === $this->filesArea ? (array) $run['lines'] : array();
            $app->setUserState('com_jem.housekeeping.files_run', null);
            $this->setLayout('files');
        } elseif ($this->tool === 'registrations') {
            $model = $this->getModel();
            $this->registrationOrphans = $model->getOrphanRegistrations();
            $this->registrationDetails = $model->getOrphanRegistrationDetails();
            $this->registrationPurgeAllowed = $app->getIdentity()->authorise('core.admin');
            $this->registrationNonce = $this->registrationPurgeAllowed && $this->registrationOrphans
                ? JemHelper::issueActionNonce('housekeeping.purgeOrphanRegistrations') : '';
            $this->setLayout('registrations');
        } elseif ($this->tool === 'images') {
            $this->imageRun = $app->getUserState('com_jem.housekeeping.image_run', null);
            $this->setLayout('images');
        } elseif ($this->tool !== '') {
            throw new \Exception(Text::_('JERROR_LAYOUT_PAGE_NOT_FOUND'), 404);
        }

        $legacyReport = $app->getUserState('com_jem.housekeeping.image_profile_report', null);
        $auditActive = $this->tool === 'images' || is_array($legacyReport);
        $this->imageProfileReport = null;
        $this->imagePagination = null;
        $this->imageBatchLimit = 25;
        $this->truncateAllowed = $app->getIdentity()->authorise('core.admin');
        $this->truncateNonce = $this->truncateAllowed
            ? JemHelper::issueActionNonce('housekeeping.truncateAllData') : '';

        if ($auditActive) {
            $model = $this->getModel();
            $ordering = $app->getUserStateFromRequest(
                'com_jem.housekeeping.image_ordering',
                'filter_order',
                'file',
                'cmd'
            );
            $direction = $app->getUserStateFromRequest(
                'com_jem.housekeeping.image_direction',
                'filter_order_Dir',
                'asc',
                'cmd'
            );
            $limitstart = $app->input->getInt('limitstart', 0);
            $this->imageBatchLimit = $model::IMAGE_NORMALISE_BATCH_LIMIT;
            $this->imageProfileReport = $model->auditImageProfiles(
                $ordering,
                $direction,
                $limitstart,
                $model::IMAGE_CANDIDATE_PAGE_LIMIT
            );
            $this->imagePagination = new Pagination(
                (int) $this->imageProfileReport['candidate_total'],
                (int) $this->imageProfileReport['limitstart'],
                (int) $this->imageProfileReport['limit']
            );
            $app->setUserState('com_jem.housekeeping.image_profile_report', null);
        }

        // add toolbar
        $this->addToolbar();

        parent::display($tpl);
    }


    /**
     * Build a paginated, read-only preview and bind its confirmation to this administrator.
     * @return void
     */
    protected function prepareDeletedResources(): void
    {
        $app = Factory::getApplication();
        if (!$app->getIdentity()->authorise('core.admin')) {
            throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        require_once JPATH_SITE . '/components/com_jem/classes/deletedobjectcleanup.class.php';
        $this->cleanupPage = max(1, $app->input->getInt('page', 1));
        $preview = JemDeletedObjectCleanup::preview(Factory::getContainer()->get('DatabaseDriver'), $this->cleanupPage);
        $this->cleanupEntries = $preview['entries'];
        $this->cleanupMore = $preview['more'];
        // Store only ownership fingerprints in the session, never filesystem paths.
        $entries = array_map(static fn (array $entry): array => [
            'status' => $entry['status'], 'snapshot' => $entry['snapshot'],
        ], $preview['entries']);
        $app->setUserState('com_jem.deleted_resources_preview', [
            'user' => (int) $app->getIdentity()->id, 'time' => time(), 'entries' => $entries,
        ]);
        $this->cleanupNonce = JemHelper::issueActionNonce('housekeeping.recoverDeletedResources');
        $this->cleanupRun = (array) $app->getUserState('com_jem.deleted_resources_run', []);
        $app->setUserState('com_jem.deleted_resources_run', null);
        $this->setLayout('attachmentrecovery');
    }


    /**
     * Add Toolbar
     */
    protected function addToolbar()
    {
        ToolbarHelper::title(Text::_('COM_JEM_HOUSEKEEPING'), 'housekeeping');

        ToolbarHelper::back(
            'JTOOLBAR_BACK',
            $this->tool === '' ? 'index.php?option=com_jem&view=main' : 'index.php?option=com_jem&view=housekeeping'
        );
        ToolbarHelper::divider();
        ToolBarHelper::help('housekeeping', true, 'https://www.joomlaeventmanager.net/documentation/backend/control-panel/housekeeping');
    }
}
?>
