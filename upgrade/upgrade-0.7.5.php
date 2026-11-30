<?php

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
