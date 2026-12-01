<?php
/**
 * ComNpay pour PrestaShop
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.
 * It is also available at https://opensource.org/licenses/AFL-3.0
 *
 * @author    Bako Harry Rakotondratompo
 * @copyright 2026 Bako Harry Rakotondratompo
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */

use Afone\Comnpay\Config\Settings;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.7.0 : module multilingue. Les libellés du paiement deviennent une valeur par langue,
 * et les onglets et états de commande du module prennent un nom dans chaque langue.
 */
function upgrade_module_0_7_0($module)
{
    $titles = [
        Settings::KEY_TITLE => Settings::DEFAULT_TITLES,
        Settings::KEY_P3F_TITLE => Settings::DEFAULT_THREE_TIMES_TITLES,
    ];

    foreach ($titles as $key => $defaults) {
        // Ancienne valeur unique, lue en base : Configuration::get() ne distingue pas les deux formes.
        $old = trim((string) Db::getInstance()->getValue(
            'SELECT `value` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` = \'' . pSQL($key) . '\' ORDER BY `id_configuration`',
            false
        ));
        // Un libellé personnalisé par le commerçant est conservé partout ; le libellé d'origine est remplacé par celui de chaque langue.
        $customised = $old !== '' && !in_array($old, $defaults, true);

        $values = [];
        foreach (Language::getLanguages(false) as $language) {
            $idLang = (int) $language['id_lang'];
            $values[$idLang] = $customised ? $old : Settings::localized($defaults, $idLang);
        }
        if (!Configuration::updateValue($key, $values)) {
            return false;
        }
    }

    return $module->installSchemaAndDefaults() && $module->refreshLocalizedNames();
}
