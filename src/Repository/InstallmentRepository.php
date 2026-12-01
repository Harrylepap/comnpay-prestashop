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
 * Accès à la table comnpay_installment : échéances d'un paiement en 3 fois,
 * telles que ComNpay les connaît (une ligne par échéance).
 */
final class InstallmentRepository
{
    /** Échéance à venir, ou pas encore présentée à la banque. */
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    /** Présentée et refusée ; ComNpay peut la représenter. */
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELED = 'canceled';

    /**
     * Crée ou met à jour une échéance. Retourne l'état précédent (null si elle n'existait pas).
     */
    public function upsert(
        int $idTransaction,
        int $term,
        float $amount,
        ?string $plannedDate,
        ?string $transactionDate,
        string $status,
        ?string $responseCode,
        ?string $message,
        int $retries
    ): ?string {
        $db = \Db::getInstance();
        $where = '`id_comnpay_transaction` = ' . $idTransaction . ' AND `term` = ' . $term;
        $previous = $db->getValue('SELECT `status` FROM `' . _DB_PREFIX_ . 'comnpay_installment` WHERE ' . $where, false);

        $values = [
            'amount' => (float) $amount,
            'planned_date' => $plannedDate !== null ? pSQL($plannedDate) : null,
            'transaction_date' => $transactionDate !== null ? pSQL($transactionDate) : null,
            'status' => pSQL($status),
            'response_code' => $responseCode !== null ? pSQL(substr($responseCode, 0, 32)) : null,
            'message' => $message !== null ? pSQL(substr($message, 0, 255)) : null,
            'retries' => $retries,
            'date_upd' => date('Y-m-d H:i:s'),
        ];

        if ($previous === false) {
            $db->insert('comnpay_installment', ['id_comnpay_transaction' => $idTransaction, 'term' => $term] + $values, true);

            return null;
        }

        $db->update('comnpay_installment', $values, $where, 0, true);

        return (string) $previous;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findByTransaction(int $idTransaction): array
    {
        return \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_installment` WHERE `id_comnpay_transaction` = ' . $idTransaction . ' ORDER BY `term`',
            true,
            false
        ) ?: [];
    }

    /**
     * Paiements en 3 fois dont l'échéancier doit être relu chez ComNpay : jamais lu, ou comportant
     * une échéance non payée dont la date est atteinte.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findTransactionsToSync(int $limit): array
    {
        return \Db::getInstance()->executeS(
            'SELECT t.* FROM `' . _DB_PREFIX_ . 'comnpay_transaction` t
            WHERE t.`type` = \'P3F\' AND t.`status` = \'paid\'
                AND (t.`file_status` IS NULL OR t.`file_status` NOT IN (\'CLOSED\', \'CANCELED\', \'REFUSED\'))
                AND (
                    NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'comnpay_installment` i WHERE i.`id_comnpay_transaction` = t.`id_comnpay_transaction`)
                    OR EXISTS (
                        SELECT 1 FROM `' . _DB_PREFIX_ . 'comnpay_installment` i
                        WHERE i.`id_comnpay_transaction` = t.`id_comnpay_transaction`
                            AND i.`status` IN (\'pending\', \'failed\')
                            AND i.`planned_date` <= \'' . date('Y-m-d H:i:s') . '\'
                    )
                )
            ORDER BY t.`id_comnpay_transaction` DESC
            LIMIT ' . max(1, $limit),
            true,
            false
        ) ?: [];
    }
}
