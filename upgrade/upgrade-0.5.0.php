<?php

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
