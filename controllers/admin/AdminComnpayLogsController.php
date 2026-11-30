<?php

use Afone\Comnpay\Log\Logger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Consultation des journaux du module, avec purge manuelle selon la durée de conservation.
 */
class AdminComnpayLogsController extends ModuleAdminController
{
    /** @var Comnpay */
    public $module;

    public function __construct()
    {
        $this->bootstrap = true;
        $this->table = 'comnpay_log';
        $this->identifier = 'id_comnpay_log';
        $this->lang = false;
        $this->list_no_link = true;
        $this->_defaultOrderBy = 'id_comnpay_log';
        $this->_defaultOrderWay = 'DESC';

        parent::__construct();

        $levels = array_keys(Logger::LEVELS);

        $this->fields_list = [
            'id_comnpay_log' => ['title' => $this->l('ID'), 'class' => 'fixed-width-xs', 'align' => 'center'],
            'date_add' => ['title' => $this->l('Date'), 'type' => 'datetime'],
            'level' => [
                'title' => $this->l('Level'),
                'type' => 'select',
                'list' => array_combine($levels, $levels),
                'filter_key' => 'a!level',
            ],
            'channel' => ['title' => $this->l('Channel')],
            'reference' => ['title' => $this->l('Reference')],
            'message' => ['title' => $this->l('Message')],
            'context' => ['title' => $this->l('Context'), 'orderby' => false],
        ];
    }

    public function initToolbar()
    {
        parent::initToolbar();
        unset($this->toolbar_btn['new']);
    }

    public function initPageHeaderToolbar()
    {
        parent::initPageHeaderToolbar();

        $days = $this->module->settings()->logRetentionDays();
        if ($days > 0) {
            $this->page_header_toolbar_btn['purge'] = [
                'href' => self::$currentIndex . '&purgeComnpayLogs=1&token=' . $this->token,
                'desc' => sprintf($this->l('Purge logs older than %d days'), $days),
                'icon' => 'process-icon-eraser',
            ];
        }
    }

    public function postProcess()
    {
        if (Tools::isSubmit('purgeComnpayLogs')) {
            $days = $this->module->settings()->logRetentionDays();
            if ($days > 0) {
                $deleted = $this->module->logger()->purge($days);
                $this->confirmations[] = sprintf($this->l('%d entry(ies) deleted.'), $deleted);
            }
        }

        return parent::postProcess();
    }
}
