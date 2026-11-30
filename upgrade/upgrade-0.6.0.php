<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.6.0 : e-mails du module (alertes au commerçant, messages au client).
 */
function upgrade_module_0_6_0($module)
{
    // Crée la table comnpay_alert et les réglages des e-mails.
    return $module->installSchemaAndDefaults();
}
