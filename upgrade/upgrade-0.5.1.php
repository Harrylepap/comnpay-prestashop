<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.5.1 : état de commande « Payé en 3 fois, échéances en cours ».
 */
function upgrade_module_0_5_1($module)
{
    return $module->installSchemaAndDefaults();
}
