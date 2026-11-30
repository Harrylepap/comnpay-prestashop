<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.2.0 : ajoute l'onglet « Tableau de bord ComNpay » aux installations existantes.
 */
function upgrade_module_0_2_0($module)
{
    if (Tab::getIdFromClassName('AdminComnpayDashboard')) {
        return true;
    }

    $tab = new Tab();
    $tab->class_name = 'AdminComnpayDashboard';
    $tab->module = $module->name;
    $tab->id_parent = (int) Tab::getIdFromClassName('AdminParentPayment');
    $tab->active = 1;
    foreach (Language::getLanguages(false) as $language) {
        $tab->name[(int) $language['id_lang']] = Afone\Comnpay\Config\Settings::localized(Comnpay::TAB_NAMES['AdminComnpayDashboard'], (int) $language['id_lang']);
    }

    return (bool) $tab->add();
}
