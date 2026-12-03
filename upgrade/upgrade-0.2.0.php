<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.1.0 -> 0.2.0
 *
 * Zapis na newsletter ważny dopiero po kliknięciu w link z maila, razem
 * z Quince CMP 0.6.0: tabela próśb czekających na potwierdzenie, ustawienie
 * „ile dni czekać” i haki, którymi rozmawia z nami CMP.
 */
function upgrade_module_0_2_0(Module $module): bool
{
    if (!Quince\Notifuse\Source\Confirmation::installTable()) {
        return false;
    }

    foreach (Shop::getShops(false, null, true) as $idShop) {
        if (Configuration::get('QUINCE_NOTIFUSE_CONFIRM_DAYS', null, null, (int) $idShop) === false) {
            Configuration::updateValue('QUINCE_NOTIFUSE_CONFIRM_DAYS', '30', false, null, (int) $idShop);
        }
    }

    Quince_Notifuse::zalozHaki();

    return $module->registerHook(array_keys(Quince_Notifuse::HOOKS_CONFIRMATION));
}
