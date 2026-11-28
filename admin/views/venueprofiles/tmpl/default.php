<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$state = (string) $this->state->get('filter.state', '');
?>
<div id="jem-venue-profiles">
    <p><?php echo Text::_('COM_JEM_VENUE_PROFILES_INTRO'); ?></p>
    <form action="<?php echo Route::_('index.php?option=com_jem&view=venueprofiles'); ?>" method="post" name="adminForm" id="adminForm">
        <div class="d-flex flex-wrap align-items-end gap-3 mb-3">
            <div>
                <label for="profile-search"><?php echo Text::_('COM_JEM_VENUE_PROFILES_SEARCH'); ?></label>
                <input type="search" class="form-control" id="profile-search" name="filter_search" value="<?php echo $escape($this->state->get('filter.search')); ?>">
            </div>
            <div>
                <label for="profile-state"><?php echo Text::_('JSTATUS'); ?></label>
                <select class="form-select" id="profile-state" name="filter_state">
                    <option value=""><?php echo Text::_('JALL'); ?></option>
                    <option value="1"<?php echo $state === '1' ? ' selected' : ''; ?>><?php echo Text::_('COM_JEM_VENUE_PROFILE_ACTIVE'); ?></option>
                    <option value="0"<?php echo $state === '0' ? ' selected' : ''; ?>><?php echo Text::_('COM_JEM_VENUE_CAPACITY_PROFILE_ARCHIVED'); ?></option>
                </select>
            </div>
            <button class="btn btn-primary" type="submit"><?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?></button>
            <a class="btn btn-outline-secondary" href="<?php echo Route::_('index.php?option=com_jem&view=venueprofiles&filter_search=&filter_state=&limitstart=0'); ?>"><?php echo Text::_('JSEARCH_FILTER_CLEAR'); ?></a>
        </div>
        <div class="table-responsive">
            <table class="table table-striped">
                <caption class="visually-hidden"><?php echo Text::_('COM_JEM_VENUE_PROFILES_TITLE'); ?></caption>
                <thead><tr>
                    <th scope="col"><?php echo Text::_('COM_JEM_VENUE'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JEM_VENUE_CAPACITY_PROFILE'); ?></th>
                    <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JEM_VENUE_CAPACITY_PROFILE_DEFAULT'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JEM_VENUE_PROFILE_CAPACITY'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JEM_VENUE_PROFILES_SPACES'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JEM_VENUE_PROFILES_REVISION'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($this->items as $item) : ?>
                    <?php $venue = (object) ['id' => (int) $item->venue_id, 'created_by' => (int) $item->created_by]; ?>
                    <tr>
                        <td><?php echo $escape($item->venue); ?></td>
                        <td>
                            <?php if (JemHelperBackend::can('venue', 'edit', $venue)) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_jem&task=venue.edit&id=' . (int) $item->venue_id . '&profile_id=' . (int) $item->id . '&active_tab=capacity'); ?>"><?php echo $escape($item->name); ?></a>
                            <?php else : ?>
                                <?php echo $escape($item->name); ?>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge <?php echo (int) $item->published === 1 ? 'bg-success' : 'bg-secondary'; ?>"><?php echo Text::_((int) $item->published === 1 ? 'COM_JEM_VENUE_PROFILE_ACTIVE' : 'COM_JEM_VENUE_CAPACITY_PROFILE_ARCHIVED'); ?></span></td>
                        <td><?php echo Text::_($item->is_default ? 'JYES' : 'JNO'); ?></td>
                        <td><?php echo (int) $item->capacity; ?></td>
                        <td><?php echo (int) $item->space_count; ?></td>
                        <td><?php echo (int) $item->revision; ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$this->items) : ?>
                    <tr><td colspan="7"><?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php echo $this->pagination->getListFooter(); ?>
        <input type="hidden" name="option" value="com_jem">
        <input type="hidden" name="view" value="venueprofiles">
        <?php echo HTMLHelper::_('form.token'); ?>
</form>
</div>
