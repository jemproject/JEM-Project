<?php
/** @package JEM */
defined('_JEXEC') or die;
require_once JPATH_SITE . '/components/com_jem/classes/desksaleview.class.php';
/** Cashier sale workflow using the shared client-independent service. */
class JemViewTicketsale extends JemAdminView
{
    use JemDeskSaleView;
    public $item = null;
    public $registration = null;
    /** @param string|null $tpl Layout suffix. @return void */
    public function display($tpl = null)
    {
        $this->prepareDeskSale();
        parent::display($tpl);
    }
}
