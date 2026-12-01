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

    /**
     * Traduit un texte de cet écran.
     *
     * PrestaShop 9 a retiré la méthode l() des contrôleurs d'administration. Celle-ci la rétablit
     * pour les deux versions, en lisant les traductions du module comme le faisait PrestaShop 8.
     *
     * @param string $string
     * @param string|null $class
     * @param bool $addslashes
     * @param bool $htmlentities
     *
     * @return string
     */
    protected function l($string, $class = null, $addslashes = false, $htmlentities = true)
    {
        $module = $this->module ?: Module::getInstanceByName('comnpay');
        $translated = Translate::getModuleTranslation($module, $string, strtolower(static::class), null, false, null, true, (bool) $htmlentities);

        return $addslashes ? addslashes($translated) : $translated;
    }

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
