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

use Afone\Comnpay\Config\Settings;
use Afone\Comnpay\Repository\TransactionRepository;
use Afone\Comnpay\Service\CaptureService;
use Afone\Comnpay\Service\ReconciliationService;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Liste des tentatives de paiement ComNpay, export CSV, vérification auprès de ComNpay,
 * et actions d'argent (remboursement, encaissement) appelées depuis la fiche commande.
 */
class AdminComnpayTransactionsController extends ModuleAdminController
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
        $this->table = 'comnpay_transaction';
        $this->identifier = 'id_comnpay_transaction';
        $this->lang = false;
        $this->list_no_link = true;
        $this->allow_export = true;
        $this->_defaultOrderBy = 'id_comnpay_transaction';
        $this->_defaultOrderWay = 'DESC';

        $this->_select = 'o.`reference` AS order_reference, CONCAT(c.`firstname`, " ", c.`lastname`) AS customer,
            (SELECT COALESCE(SUM(r.`amount`), 0) FROM `' . _DB_PREFIX_ . 'comnpay_refund` r
                WHERE r.`id_comnpay_transaction` = a.`id_comnpay_transaction` AND r.`status` = "success") AS refunded';
        $this->_join = 'LEFT JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = a.`id_order`)
            LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = a.`id_customer`)';

        parent::__construct();

        $types = [Settings::TYPE_DEBIT, Settings::TYPE_PREAUTHORIZATION, Settings::TYPE_THREE_TIMES];

        $this->fields_list = [
            'id_comnpay_transaction' => ['title' => $this->l('ID'), 'class' => 'fixed-width-xs', 'align' => 'center'],
            'date_add' => ['title' => $this->l('Created on'), 'type' => 'datetime', 'filter_key' => 'a!date_add'],
            'reference' => ['title' => $this->l('ComNpay transaction no.'), 'filter_key' => 'a!reference'],
            'order_reference' => [
                'title' => $this->l('Order'),
                'filter_key' => 'o!reference',
                'callback' => 'renderOrderLink',
            ],
            'customer' => ['title' => $this->l('Customer'), 'havingFilter' => true],
            'type' => [
                'title' => $this->l('Type'),
                'type' => 'select',
                'list' => array_combine($types, $types),
                'filter_key' => 'a!type',
                'class' => 'fixed-width-xs',
            ],
            'status' => [
                'title' => $this->l('Status'),
                'type' => 'select',
                'list' => array_combine(TransactionRepository::statuses(), TransactionRepository::statuses()),
                'filter_key' => 'a!status',
            ],
            'amount' => ['title' => $this->l('Amount'), 'type' => 'decimal', 'align' => 'text-right'],
            'refunded' => ['title' => $this->l('Refunded'), 'type' => 'decimal', 'align' => 'text-right', 'search' => false, 'orderby' => false],
            'currency' => ['title' => $this->l('Currency'), 'class' => 'fixed-width-xs'],
            'environment' => [
                'title' => $this->l('Environment'),
                'type' => 'select',
                'list' => array_combine(Settings::environments(), Settings::environments()),
                'filter_key' => 'a!environment',
            ],
            'id_cart' => ['title' => $this->l('Cart'), 'class' => 'fixed-width-xs'],
            'date_upd' => ['title' => $this->l('Updated on'), 'type' => 'datetime', 'filter_key' => 'a!date_upd'],
        ];

        $this->addRowAction('verify');
    }

    /** Lien « Vérifier » de chaque ligne : interroge ComNpay sur le sort du paiement. */
    public function displayVerifyLink($token, $id): string
    {
        $url = self::$currentIndex . '&verifyComnpayTransaction=' . (int) $id . '&token=' . ($token ?: $this->token);

        return '<a class="btn btn-default" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" title="'
            . htmlspecialchars($this->l('Ask ComNpay what happened to this payment'), ENT_QUOTES, 'UTF-8') . '">'
            . '<i class="icon-refresh"></i> ' . $this->l('Check') . '</a>';
    }

    public function postProcess()
    {
        if (Tools::isSubmit('verifyComnpayTransaction')) {
            return $this->verifyOne((int) Tools::getValue('verifyComnpayTransaction'));
        }
        if (Tools::isSubmit('submitComnpayReconcileAll')) {
            return $this->verifyAll();
        }

        $actions = ['submitComnpayRefund', 'submitComnpayRefundResolve', 'submitComnpayCapture', 'submitComnpayCancel'];
        $action = null;
        foreach ($actions as $candidate) {
            if (Tools::isSubmit($candidate)) {
                $action = $candidate;
                break;
            }
        }
        if ($action === null) {
            return parent::postProcess();
        }

        $transaction = $this->module->transactions()->find((int) Tools::getValue('id_comnpay_transaction'));
        if ($transaction === null || (int) $transaction['id_order'] <= 0) {
            $this->errors[] = $this->l('Transaction not found.');

            return false;
        }

        $employee = $this->context->employee;
        $idEmployee = (int) $employee->id;
        $reference = (string) $transaction['reference'];
        $amount = (float) str_replace([' ', ','], ['', '.'], (string) Tools::getValue('amount'));

        $denial = $this->access('edit')
            ? $this->module->moneyActionDenial($employee, in_array($action, ['submitComnpayRefund', 'submitComnpayCapture'], true) ? $amount : 0.0)
            : 'Vous n\'avez pas le droit de modification sur les transactions ComNpay.';

        if ($denial !== null) {
            $this->module->logger()->warning('refund', 'Opération refusée à l\'employé : ' . $denial, ['employe' => $idEmployee, 'action' => $action], $reference);

            return $this->backToOrder($transaction, 'denied');
        }

        switch ($action) {
            case 'submitComnpayRefund':
                [$ok, $message] = $this->module->refundService()->refund(
                    $transaction,
                    $amount,
                    $idEmployee,
                    (string) Tools::getValue('request_key'),
                    (string) Tools::getValue('reason'),
                    (string) Tools::getValue('comment')
                );
                if (!$ok) {
                    $this->module->logger()->warning('refund', 'Remboursement non effectué : ' . $message, ['employe' => $idEmployee], $reference);
                }
                $result = $ok ? 'ok' : 'ko';
                break;

            case 'submitComnpayRefundResolve':
                $refundRow = $this->module->refunds()->find((int) Tools::getValue('id_comnpay_refund'));
                $belongs = $refundRow !== null && (int) $refundRow['id_comnpay_transaction'] === (int) $transaction['id_comnpay_transaction'];
                $result = $belongs && $this->module->refundService()->resolveUnknown($transaction, (int) $refundRow['id_comnpay_refund'], Tools::getValue('outcome') === 'success', $idEmployee)
                    ? 'resolved'
                    : 'ko';
                break;

            case 'submitComnpayCapture':
                [$ok, $message] = $this->module->captureService()->capture($transaction, $amount, $idEmployee);
                if (!$ok) {
                    $this->module->logger()->warning('capture', 'Encaissement non effectué : ' . $message, ['employe' => $idEmployee], $reference);
                }
                $result = $ok ? 'captured' : 'ko';
                break;

            default:
                [$ok, $message] = $this->module->captureService()->cancel($transaction, $idEmployee);
                if (!$ok) {
                    $this->module->logger()->warning('capture', 'Annulation non effectuée : ' . $message, ['employe' => $idEmployee], $reference);
                }
                $result = $ok ? 'cancelled' : 'ko';
        }

        return $this->backToOrder($transaction, $result);
    }

    /**
     * @param string|null $reference
     * @param array<string, mixed> $row
     */
    public function renderOrderLink($reference, array $row): string
    {
        if (empty($row['id_order'])) {
            return '--';
        }

        $url = $this->context->link->getAdminLink('AdminOrders', true, [], ['id_order' => (int) $row['id_order'], 'vieworder' => 1]);

        return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars((string) $reference, ENT_QUOTES, 'UTF-8') . ' (#' . (int) $row['id_order'] . ')</a>';
    }

    public function initToolbar()
    {
        parent::initToolbar();
        unset($this->toolbar_btn['new']);
    }

    private function verifyOne(int $id)
    {
        $transaction = $this->module->transactions()->find($id);
        if ($transaction === null) {
            $this->errors[] = $this->l('Transaction not found.');

            return false;
        }

        // Une pré-autorisation en attente a pu être encaissée ou annulée dans l'espace marchand ComNpay.
        $outcome = $transaction['status'] === 'authorized'
            ? $this->module->captureService()->syncWithGateway($transaction)
            : $this->module->reconciliation()->reconcile($transaction);
        $after = $this->module->transactions()->find($id);
        $message = sprintf('%s : %s', $transaction['reference'], $this->outcomeLabel($outcome, (string) $after['status']));

        if (in_array($outcome, [ReconciliationService::OUTCOME_UNAVAILABLE, ReconciliationService::OUTCOME_MISMATCH, CaptureService::SYNC_UNAVAILABLE], true)) {
            $this->errors[] = $message;
        } else {
            $this->confirmations[] = $message;
        }

        return true;
    }

    private function verifyAll()
    {
        $counts = $this->module->reconcileUnanswered(0, 100);
        $parts = [];
        foreach ($counts as $outcome => $count) {
            $parts[] = $count . ' × ' . $this->outcomeLabel($outcome, '');
        }

        Tools::redirectAdmin($this->context->link->getAdminLink('AdminComnpayDashboard', true, [], [
            'comnpay_checked' => $parts ? implode(' ; ', $parts) : $this->l('no payment to check'),
        ]));
    }

    private function outcomeLabel(string $outcome, string $status): string
    {
        switch ($outcome) {
            case ReconciliationService::OUTCOME_PAID:
                return $this->l('payment confirmed by ComNpay, order created');
            case ReconciliationService::OUTCOME_REFUSED:
                return $this->l('payment refused according to ComNpay');
            case ReconciliationService::OUTCOME_ABANDONED:
                return $this->l('no trace at ComNpay, payment abandoned');
            case ReconciliationService::OUTCOME_PENDING:
                return $this->l('nothing final at ComNpay for now');
            case ReconciliationService::OUTCOME_MISMATCH:
                return $this->l('payment found with a different amount, to be handled manually');
            case ReconciliationService::OUTCOME_UNAVAILABLE:
            case CaptureService::SYNC_UNAVAILABLE:
                return $this->l('ComNpay did not answer');
            case CaptureService::SYNC_CAPTURED:
                return $this->l('pre-authorisation captured at ComNpay, order updated');
            case CaptureService::SYNC_CANCELLED:
                return $this->l('pre-authorisation cancelled at ComNpay, order cancelled');
            case CaptureService::SYNC_OPEN:
                return $this->l('pre-authorisation still waiting to be captured');
            case 'preauth_alerts':
                return $this->l('alert sent for a pre-authorisation waiting too long');
            default:
                return sprintf($this->l('nothing to do (status %s), refunds and schedule checked'), $status);
        }
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function backToOrder(array $transaction, string $result)
    {
        Tools::redirectAdmin($this->context->link->getAdminLink('AdminOrders', true, [], [
            'id_order' => (int) $transaction['id_order'],
            'vieworder' => 1,
            'comnpay_refund' => $result,
        ]) . '#comnpay-panel');
    }
}
