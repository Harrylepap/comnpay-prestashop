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
 * 0.3.1 : motif et commentaire sur les remboursements.
 */
function upgrade_module_0_3_1($module)
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'comnpay_refund';

    foreach (['reason' => 'VARCHAR(32) NULL', 'comment' => 'VARCHAR(255) NULL'] as $column => $definition) {
        $exists = $db->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE \'' . pSQL($column) . '\'', true, false);
        if (!$exists && !$db->execute('ALTER TABLE `' . $table . '` ADD `' . bqSQL($column) . '` ' . $definition . ' AFTER `status`')) {
            return false;
        }
    }

    return true;
}
