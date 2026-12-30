<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;

require_once dirname(__DIR__, 3) . '/helpers/legalpolicy.php';

$ticketing = $this->featurePolicy->isTicketing();
$columns = [['legal_policy', 'legal_ip'], ['legal_periods']];
$periods = JemLegalPolicy::DAYS;
if ($ticketing) {
    $columns[1][] = 'legal_financial';
    $periods[] = 'legal_financial_years';
}
$action = match ($this->data->legal_review_action ?? '') {
    'anonymise' => 'COM_JEM_LEGAL_ACTION_ANONYMISE',
    'erase' => 'COM_JEM_LEGAL_ACTION_ERASE',
    default => 'COM_JEM_LEGAL_ACTION_REVIEW',
};
$country = (string) ($this->data->legal_country ?? '');
$protection = PluginHelper::isEnabled('user', 'jem');
$today = new DateTimeImmutable('today', new DateTimeZone(Factory::getApplication()->get('offset', 'UTC')));
?>
<div class="px-3 pt-3">
    <p class="mb-1"><?php echo Text::_('COM_JEM_LEGAL_INTRO'); ?></p>
    <div class="small <?php echo $protection ? 'text-body-secondary' : 'alert alert-warning my-2'; ?>">
        <?php echo Text::_($protection ? 'COM_JEM_LEGAL_GUARD_ENABLED' : 'COM_JEM_LEGAL_GUARD_DISABLED'); ?>
    </div>
</div>
<div class="row g-0 align-items-start">
    <?php foreach ($columns as $groups) : ?>
        <div class="col-12 col-xl-6">
            <?php foreach ($groups as $group) : ?>
                <div class="p-3">
                    <fieldset class="options-form mb-0">
                        <legend><?php echo Text::_('COM_JEM_' . strtoupper($group)); ?></legend>
                        <?php if ($group === 'legal_periods') : ?>
                            <p class="small"><?php echo Text::_('COM_JEM_LEGAL_ZERO'); ?></p>
                        <?php elseif ($group === 'legal_financial') : ?>
                            <p class="small"><?php echo Text::_('COM_JEM_LEGAL_FINANCIAL_NOTE'); ?></p>
                        <?php endif; ?>
                        <ul class="adminformlist">
                            <?php foreach ($this->form->getFieldset($group) as $field) : ?>
                                <li><div class="label-form"><?php echo $this->form->renderField($field->fieldname); ?></div></li>
                            <?php endforeach; ?>
                        </ul>
                    </fieldset>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</div>
<details class="mx-3 mb-3">
    <summary class="fw-semibold"><?php echo Text::_('COM_JEM_LEGAL_EXAMPLE'); ?></summary>
    <p class="mt-2 mb-1">
        <?php echo Text::_('COM_JEM_LEGAL_POLICY'); ?>
        <?php if ($country !== '') : ?>
            (<?php echo htmlspecialchars($country, ENT_QUOTES, 'UTF-8'); ?>)
        <?php endif; ?>
        &middot; <?php echo Text::_($action); ?>
    </p>
    <p class="small"><?php echo Text::sprintf('COM_JEM_LEGAL_EXAMPLE_DESC', $today->format('Y-m-d')); ?></p>
    <div class="table-responsive">
        <table class="table table-sm">
            <thead>
                <tr>
                    <th scope="col"><?php echo Text::_('COM_JEM_LEGAL_DATA'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JEM_LEGAL_FROM'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JEM_LEGAL_REVIEW_DATE'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($periods as $key) : ?>
                    <?php
                    $date = JemLegalPolicy::reviewDate($today, $key, (int) ($this->data->$key ?? 0));
                    $basis = $key === 'legal_ip_days' ? 'COM_JEM_LEGAL_COLLECTED' : 'COM_JEM_LEGAL_EVENT_END';
                    if ($key === 'legal_financial_years') {
                        $basis = match ($this->data->legal_financial_basis ?? '') {
                            'year_end' => 'COM_JEM_LEGAL_YEAR_END',
                            'document' => 'COM_JEM_LEGAL_DOCUMENT_DATE',
                            default => 'COM_JEM_LEGAL_LAST_ENTRY',
                        };
                    }
                    ?>
                    <tr>
                        <th scope="row"><?php echo Text::_('COM_JEM_' . strtoupper($key)); ?></th>
                        <td><?php echo Text::_($basis); ?></td>
                        <td><?php echo $date ? $date->format('Y-m-d') : Text::_('COM_JEM_LEGAL_MANUAL'); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</details>
