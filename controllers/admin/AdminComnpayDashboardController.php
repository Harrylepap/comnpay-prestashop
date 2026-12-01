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
use Afone\Comnpay\Repository\StatsRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Tableau de bord : montants encaissés via ComNpay, taux d'acceptation, paiements à surveiller.
 */
class AdminComnpayDashboardController extends ModuleAdminController
{
    private const PERIODS = [1, 7, 30, 90];
    private const DEFAULT_PERIOD = 30;
    private const MAX_CUSTOM_DAYS = 366;

    /** @var Comnpay */
    public $module;

    public function __construct()
    {
        $this->bootstrap = true;
        parent::__construct();
    }

    public function initContent()
    {
        parent::initContent();

        $settings = $this->module->settings();
        $stats = new StatsRepository();

        $environment = (string) Tools::getValue('environment', $settings->environment());
        if (!in_array($environment, Settings::environments(), true)) {
            $environment = $settings->environment();
        }

        [$period, $from, $to] = $this->resolvePeriod();

        $summary = $stats->summaryByCurrency($environment, $from, $to);
        $currencies = array_column($summary, 'currency');
        $defaultCurrency = (new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT')))->iso_code;
        $currency = (string) Tools::getValue('currency');
        if (!in_array($currency, $currencies, true)) {
            $currency = in_array($defaultCurrency, $currencies, true) || !$currencies ? $defaultCurrency : $currencies[0];
        }

        $totals = [
            'paid_count' => 0, 'paid_amount' => 0.0, 'refused_count' => 0, 'error_count' => 0, 'pending_count' => 0,
            'abandoned_count' => 0, 'authorized_count' => 0, 'authorized_amount' => 0.0,
        ];
        foreach ($summary as &$row) {
            $row['paid_amount_formatted'] = $this->formatPrice((float) $row['paid_amount'], $row['currency']);
            if ($row['currency'] === $currency) {
                $totals = array_merge($totals, $row);
            }
        }
        unset($row);

        $refunded = $stats->refundedAmount($environment, $currency, $from, $to);
        $installments = $stats->installmentsOverview($environment, $currency);
        $paid = (int) $totals['paid_count'];
        $decided = $paid + (int) $totals['refused_count'];

        $daily = $stats->dailyPaid($environment, $currency, $from, $to);
        $max = max(array_merge([0.0], array_column($daily, 'amount')));
        $bars = [];
        foreach ($daily as $day => $values) {
            $bars[] = [
                'label' => date('d/m', strtotime($day)),
                'amount' => $this->formatPrice($values['amount'], $currency),
                'count' => $values['count'],
                'height' => $max > 0 ? round($values['amount'] / $max * 100, 2) : 0,
            ];
        }

        $recent = $stats->recent($environment);
        foreach ($recent as &$transaction) {
            $transaction['amount_formatted'] = $this->formatPrice((float) $transaction['amount'], $transaction['currency']);
            $transaction['order_url'] = (int) $transaction['id_order'] > 0
                ? $this->context->link->getAdminLink('AdminOrders', true, [], ['id_order' => (int) $transaction['id_order'], 'vieworder' => 1])
                : null;
        }
        unset($transaction);

        $this->context->smarty->assign([
            'comnpay_form_action' => $this->context->link->getAdminLink('AdminComnpayDashboard'),
            'comnpay_periods' => self::PERIODS,
            'comnpay_period' => $period,
            'comnpay_from' => $from,
            'comnpay_to' => $to,
            'comnpay_environment' => $environment,
            'comnpay_environments' => Settings::environments(),
            'comnpay_active_environment' => $settings->environment(),
            'comnpay_currency' => $currency,
            'comnpay_summary' => $summary,
            'comnpay_paid_amount' => $this->formatPrice((float) $totals['paid_amount'], $currency),
            'comnpay_refunded_amount' => $this->formatPrice($refunded, $currency),
            'comnpay_net_amount' => $this->formatPrice((float) $totals['paid_amount'] - $refunded, $currency),
            'comnpay_paid_count' => $paid,
            'comnpay_average' => $paid > 0 ? $this->formatPrice((float) $totals['paid_amount'] / $paid, $currency) : '--',
            'comnpay_acceptance' => $decided > 0 ? round($paid / $decided * 100, 1) : null,
            'comnpay_refused_count' => (int) $totals['refused_count'],
            'comnpay_pending_count' => (int) $totals['pending_count'],
            'comnpay_error_count' => (int) $totals['error_count'],
            'comnpay_abandoned_count' => (int) $totals['abandoned_count'],
            'comnpay_authorized_count' => (int) $totals['authorized_count'],
            'comnpay_authorized_amount' => $this->formatPrice((float) $totals['authorized_amount'], $currency),
            'comnpay_checked' => (string) Tools::getValue('comnpay_checked'),
            'comnpay_installments_outstanding' => $installments['outstanding'] > 0 ? $this->formatPrice($installments['outstanding'], $currency) : null,
            'comnpay_installments_failed' => $installments['failed'],
            'comnpay_cron_url' => $this->module->cronUrl(),
            'comnpay_stale_count' => $stats->countStale($environment),
            'comnpay_stale_minutes' => StatsRepository::STALE_MINUTES,
            'comnpay_last_notification' => $stats->lastNotificationDate(),
            'comnpay_bars' => $bars,
            'comnpay_max' => $this->formatPrice($max, $currency),
            'comnpay_recent' => $recent,
            'comnpay_transactions_url' => $this->context->link->getAdminLink('AdminComnpayTransactions'),
            'comnpay_logs_url' => $this->context->link->getAdminLink('AdminComnpayLogs'),
        ]);

        $this->content .= $this->context->smarty->fetch($this->getTemplatePath() . 'dashboard.tpl');
        $this->context->smarty->assign('content', $this->content);
    }

    /**
     * @return array{0: int|string, 1: string, 2: string} période choisie, date de début, date de fin (Y-m-d)
     */
    private function resolvePeriod(): array
    {
        $today = date('Y-m-d');
        $from = (string) Tools::getValue('from');
        $to = (string) Tools::getValue('to');

        if (Tools::getValue('period') === 'custom' && Validate::isDateFormat($from) && Validate::isDateFormat($to) && $from <= $to) {
            $earliest = date('Y-m-d', strtotime($to . ' -' . (self::MAX_CUSTOM_DAYS - 1) . ' days'));

            return ['custom', max($from, $earliest), $to];
        }

        $period = (int) Tools::getValue('period', self::DEFAULT_PERIOD);
        if (!in_array($period, self::PERIODS, true)) {
            $period = self::DEFAULT_PERIOD;
        }

        return [$period, date('Y-m-d', strtotime('-' . ($period - 1) . ' days')), $today];
    }

    private function formatPrice(float $amount, string $currencyIso): string
    {
        try {
            return $this->context->getCurrentLocale()->formatPrice($amount, $currencyIso);
        } catch (Throwable $e) {
            return number_format($amount, 2, ',', ' ') . ' ' . $currencyIso;
        }
    }
}
