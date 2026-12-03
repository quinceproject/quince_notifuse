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
 *
 * Skrypt nie woła żadnej klasy modułu: w trakcie aktualizacji PrestaShop ma
 * jeszcze w pamięci stare klasy, bez nowych metod i stałych.
 */
function upgrade_module_0_2_0(Module $module): bool
{
    $ok = Db::getInstance()->execute(
        'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'quince_notifuse_pending` (
            `id_quince_notifuse_pending` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_shop` INT(11) UNSIGNED NOT NULL,
            `email` VARCHAR(255) NOT NULL,
            `id_lang` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `list_id` VARCHAR(64) NOT NULL DEFAULT "",
            `date_add` DATETIME NOT NULL,
            `next_check` DATETIME NOT NULL,
            `expires_at` DATETIME NOT NULL,
            PRIMARY KEY (`id_quince_notifuse_pending`),
            UNIQUE KEY `email_shop` (`email`, `id_shop`),
            KEY `next_check` (`next_check`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
    );

    if (!$ok) {
        return false;
    }

    foreach (Shop::getShops(false, null, true) as $idShop) {
        if (Configuration::get('QUINCE_NOTIFUSE_CONFIRM_DAYS', null, null, (int) $idShop) === false) {
            Configuration::updateValue('QUINCE_NOTIFUSE_CONFIRM_DAYS', '30', false, null, (int) $idShop);
        }
    }

    $haki = [
        'actionQuinceConsentNeedsConfirmation' => 'Quince: consent waits for an email confirmation',
        'actionQuinceConsentPending' => 'Quince: consent request waits for an email confirmation',
    ];

    foreach ($haki as $nazwa => $tytul) {
        if (!Hook::getIdByName($nazwa)) {
            $hak = new Hook();
            $hak->name = $nazwa;
            $hak->title = $tytul;

            if (!$hak->add()) {
                return false;
            }
        }
    }

    return $module->registerHook(array_keys($haki));
}
