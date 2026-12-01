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

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.7.5 : nouveau réglage, le délai avant l'alerte pour une pré-autorisation non encaissée.
 * Il reçoit sa valeur par défaut sur les boutiques déjà installées.
 */
function upgrade_module_0_7_5($module)
{
    return $module->installSchemaAndDefaults();
}
