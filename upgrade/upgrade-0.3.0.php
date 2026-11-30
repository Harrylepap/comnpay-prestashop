<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.3.0 : remboursements. Crée la table comnpay_refund et les nouveaux réglages.
 */
function upgrade_module_0_3_0($module)
{
    return $module->installSchemaAndDefaults();
}
