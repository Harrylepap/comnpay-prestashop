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
 * 0.5.0 : suivi des échéances du paiement en 3 fois.
 */
function upgrade_module_0_5_0($module)
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'comnpay_transaction';

    $exists = $db->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE \'file_status\'', true, false);
    if (!$exists && !$db->execute('ALTER TABLE `' . $table . '` ADD `file_status` VARCHAR(16) NULL AFTER `file_number`')) {
        return false;
    }

    // Crée la table comnpay_installment.
    return $module->installSchemaAndDefaults();
}
