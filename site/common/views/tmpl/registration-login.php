<?php
/** Inline Joomla sign-in for event registration. @package JEM */
defined('_JEXEC') or die;

use Joomla\CMS\Helper\ModuleHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

// Render Joomla's own login fields, plugin buttons and return handling. The page can also have a published Login module.
$login = clone ModuleHelper::getModule('mod_login', 'jem-event-registration');
$login->id = 'jem-event-' . (int) $this->item->id;
$login->params = '{"usetext":1,"cache":0}';
$login->content = '';
unset($login->contentRendered);
$returnUrl = Uri::getInstance()->toString();
$urlLogin = Route::_('index.php?option=com_users&view=login', false);
$urlLogin .= (str_contains($urlLogin, '?') ? '&' : '?') . 'return=' . rawurlencode(base64_encode($returnUrl));
?>
<details name="jem-registration-method" class="jem-registration-account">
    <summary class="btn btn-outline-primary"><?php echo Text::_('COM_JEM_LOGIN'); ?></summary>
    <?php echo ModuleHelper::renderModule($login, ['contentOnly' => true]); ?>
    <a data-jem-account-login href="<?php echo htmlspecialchars($urlLogin, ENT_QUOTES, 'UTF-8'); ?>"><?php echo Text::_('COM_JEM_GUEST_JOOMLA_LOGIN'); ?></a>
</details>