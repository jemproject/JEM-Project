<?php
/** @package JEM */
defined('_JEXEC') or die;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
require_once __DIR__ . '/desksale.class.php';

/** Shared desk-sale presentation for FE and BE; no responses may be cached. */
trait JemDeskSaleView
{
    public array $deskEvents = [];
    public ?object $deskSale = null;
    public string $deskOperation = '';
    public string $deskOrderEndpoint = '';
    public array $report = [];

    /** @return void Resolve only the authenticated cashier's operation and its verified buyer. */
    protected function prepareDeskSale(): void
    {
        $app = Factory::getApplication();
        $actor = $app->getIdentity();
        $app->setHeader('Cache-Control', 'no-store, private', true);
        $app->getLanguage()->load('com_jem', JPATH_SITE);
        $service = new JemDeskSale(Factory::getContainer()->get('DatabaseDriver'));
        $this->deskEvents = $service->events($actor);
        $this->deskOrderEndpoint = Uri::base(true) . '/index.php?option=com_jem&format=raw&task=ticketsale.';
        $this->jemsettings = JemHelper::config();
        Text::script('COM_JEM_DESK_UNAVAILABLE');
        $reference = $app->input->getString('sale', '');
        if ($reference !== '') {
            $this->deskSale = $service->load($reference, $actor);
            $this->deskOperation = $reference;
            if (!$this->deskSale->user_id || $this->deskSale->verified_at) {
                $this->user = $service->holder($this->deskSale);
                $this->item = $service->event((int) $this->deskSale->event_id, $actor, empty($this->deskSale->registration_id));
            }
            if ($this->deskSale->registration_id) {
                $this->report = ['ticketEvents' => [(int) $this->item->id => $this->item->title]];
            }
        }
        if (!$this->deskEvents && empty($this->deskSale->registration_id)) {
            throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        HTMLHelper::_('script', 'com_jem/ticket-sale.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
        JemHelper::loadCss('registration-status');
        if ($this->deskSale?->registration_id) {
            foreach (parse_ini_file(JPATH_SITE . '/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW) as $key => $value) {
                if (str_starts_with($key, 'COM_JEM_TK_') || $key === 'COM_JEM_RS_ENTERED') {
                    Text::script($key);
                }
            }
            $app->getDocument()->getWebAssetManager()->registerAndUseScript('com_jem.ticket-desk',
                'com_jem/ticket-desk.js', ['version' => 'auto'], ['type' => 'module']);
        }
    }
}
