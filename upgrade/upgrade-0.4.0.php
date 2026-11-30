<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.4.0 : rattrapage des paiements, pré-autorisation, paiement en 3 fois, droits de remboursement.
 */
function upgrade_module_0_4_0($module)
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'comnpay_transaction';
    $columns = [
        'type' => 'VARCHAR(8) NOT NULL DEFAULT \'D\' AFTER `id_order`',
        'authorized_amount' => 'DECIMAL(20,6) NULL AFTER `amount`',
        'file_number' => 'VARCHAR(64) NULL AFTER `authorized_amount`',
    ];

    foreach ($columns as $column => $definition) {
        $exists = $db->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE \'' . pSQL($column) . '\'', true, false);
        if (!$exists && !$db->execute('ALTER TABLE `' . $table . '` ADD `' . bqSQL($column) . '` ' . $definition)) {
            return false;
        }
    }

    // Nouveaux réglages, état de commande des pré-autorisations, nouveau point d'accroche.
    return $module->installSchemaAndDefaults() && $module->registerHook(Comnpay::HOOKS);
}
