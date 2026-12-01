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

namespace Afone\Comnpay\Repository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Agrégats du tableau de bord, calculés sur la table comnpay_transaction.
 * Seuls les remboursements faits depuis le module sont connus : ceux saisis
 * directement dans le back-office ComNpay ne le sont pas.
 */
final class StatsRepository
{
    /** Délai au-delà duquel un paiement sans notification est signalé. */
    public const STALE_MINUTES = 30;

    /**
     * Expression SQL du montant réellement encaissé d'une transaction payée : pour un paiement
     * en 3 fois dont l'échéancier est connu, la somme des échéances débitées ; sinon son montant.
     */
    private static function collected(string $alias): string
    {
        // L'alias est indispensable : sans lui, la sous-requête comparerait la colonne des échéances à elle-même.
        $t = $alias . '.';
        $installments = '`' . _DB_PREFIX_ . 'comnpay_installment` i WHERE i.`id_comnpay_transaction` = ' . $t . '`id_comnpay_transaction`';

        return 'IF(' . $t . '`type` = \'P3F\' AND EXISTS (SELECT 1 FROM ' . $installments . '),
            (SELECT COALESCE(SUM(i.`amount`), 0) FROM ' . $installments . ' AND i.`status` = \'paid\'),
            ' . $t . '`amount`)';
    }

    /**
     * Échéances des paiements en 3 fois : montant restant à percevoir et nombre d'échéances en échec.
     *
     * @return array{outstanding: float, failed: int}
     */
    public function installmentsOverview(string $environment, string $currency): array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT COALESCE(SUM(IF(i.`status` IN (\'pending\', \'failed\'), i.`amount`, 0)), 0) AS outstanding,
                COALESCE(SUM(i.`status` = \'failed\'), 0) AS failed
            FROM `' . _DB_PREFIX_ . 'comnpay_installment` i
            INNER JOIN `' . _DB_PREFIX_ . 'comnpay_transaction` t ON (t.`id_comnpay_transaction` = i.`id_comnpay_transaction`)
            WHERE t.`status` = \'paid\' AND t.`environment` = \'' . pSQL($environment) . '\' AND t.`currency` = \'' . pSQL($currency) . '\'',
            false
        ) ?: [];

        return ['outstanding' => (float) ($row['outstanding'] ?? 0), 'failed' => (int) ($row['failed'] ?? 0)];
    }

    /**
     * Totaux par devise sur la période.
     *
     * @return array<int, array<string, mixed>>
     */
    public function summaryByCurrency(string $environment, string $from, string $to): array
    {
        return \Db::getInstance()->executeS(
            'SELECT `currency`,
                SUM(`status` = \'paid\') AS paid_count,
                SUM(IF(`status` = \'paid\', ' . self::collected('tx') . ', 0)) AS paid_amount,
                SUM(`status` = \'refused\') AS refused_count,
                SUM(`status` = \'error\') AS error_count,
                SUM(`status` IN (\'pending\', \'processing\')) AS pending_count,
                SUM(`status` = \'abandoned\') AS abandoned_count,
                SUM(`status` = \'authorized\') AS authorized_count,
                SUM(IF(`status` = \'authorized\', `amount`, 0)) AS authorized_amount
            FROM `' . _DB_PREFIX_ . 'comnpay_transaction` tx
            WHERE ' . $this->periodFilter($environment, $from, $to) . '
            GROUP BY `currency`
            ORDER BY paid_amount DESC',
            true,
            false
        ) ?: [];
    }

    /**
     * Montant remboursé via le module sur la période (date du remboursement), pour une devise.
     */
    public function refundedAmount(string $environment, string $currency, string $from, string $to): float
    {
        return (float) \Db::getInstance()->getValue(
            'SELECT COALESCE(SUM(r.`amount`), 0)
            FROM `' . _DB_PREFIX_ . 'comnpay_refund` r
            INNER JOIN `' . _DB_PREFIX_ . 'comnpay_transaction` t ON (t.`id_comnpay_transaction` = r.`id_comnpay_transaction`)
            WHERE r.`status` = \'success\'
                AND t.`environment` = \'' . pSQL($environment) . '\'
                AND r.`currency` = \'' . pSQL($currency) . '\'
                AND r.`date_add` BETWEEN \'' . pSQL($from) . ' 00:00:00\' AND \'' . pSQL($to) . ' 23:59:59\'',
            false
        );
    }

    /**
     * Encaissements par jour pour une devise, jours sans paiement inclus.
     *
     * @return array<string, array{amount: float, count: int}> indexé par date (Y-m-d)
     */
    public function dailyPaid(string $environment, string $currency, string $from, string $to): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT DATE(`date_add`) AS day, SUM(' . self::collected('tx') . ') AS amount, COUNT(*) AS n
            FROM `' . _DB_PREFIX_ . 'comnpay_transaction` tx
            WHERE ' . $this->periodFilter($environment, $from, $to) . '
                AND `status` = \'paid\' AND `currency` = \'' . pSQL($currency) . '\'
            GROUP BY DATE(`date_add`)',
            true,
            false
        ) ?: [];

        $days = [];
        for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime('+1 day', $t)) {
            $days[date('Y-m-d', $t)] = ['amount' => 0.0, 'count' => 0];
        }
        foreach ($rows as $row) {
            if (isset($days[$row['day']])) {
                $days[$row['day']] = ['amount' => (float) $row['amount'], 'count' => (int) $row['n']];
            }
        }

        return $days;
    }

    /**
     * Paiements restés sans notification depuis plus de STALE_MINUTES, toutes périodes confondues.
     */
    public function countStale(string $environment): int
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'comnpay_transaction`
            WHERE `environment` = \'' . pSQL($environment) . '\'
                AND `status` IN (\'pending\', \'processing\')
                AND `date_add` < \'' . date('Y-m-d H:i:s', time() - self::STALE_MINUTES * 60) . '\'',
            false
        );
    }

    /** Date de la dernière notification (IPN) reçue, ou null. */
    public function lastNotificationDate(): ?string
    {
        $date = \Db::getInstance()->getValue(
            'SELECT MAX(`date_add`) FROM `' . _DB_PREFIX_ . 'comnpay_log` WHERE `channel` = \'ipn\'',
            false
        );

        return $date ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recent(string $environment, int $limit = 10): array
    {
        return \Db::getInstance()->executeS(
            'SELECT t.*, o.`reference` AS order_reference
            FROM `' . _DB_PREFIX_ . 'comnpay_transaction` t
            LEFT JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = t.`id_order`)
            WHERE t.`environment` = \'' . pSQL($environment) . '\'
            ORDER BY t.`id_comnpay_transaction` DESC
            LIMIT ' . max(1, $limit),
            true,
            false
        ) ?: [];
    }

    private function periodFilter(string $environment, string $from, string $to): string
    {
        return '`environment` = \'' . pSQL($environment) . '\''
            . ' AND `date_add` BETWEEN \'' . pSQL($from) . ' 00:00:00\' AND \'' . pSQL($to) . ' 23:59:59\'';
    }
}
