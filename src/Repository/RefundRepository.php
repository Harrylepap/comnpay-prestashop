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
 * Accès à la table comnpay_refund. Une ligne = une demande de remboursement.
 *
 * La ligne est créée AVANT l'appel à ComNpay : un montant demandé est réservé tant que
 * son issue n'est pas connue, pour ne jamais rembourser plus que le paiement.
 */
final class RefundRepository
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';
    /** Demande envoyée sans réponse exploitable : à vérifier dans le back-office ComNpay. */
    public const STATUS_UNKNOWN = 'unknown';

    /**
     * Enregistre la demande. Retourne null si cette clé de requête a déjà été utilisée
     * (formulaire soumis deux fois) : la demande n'est alors pas rejouée.
     */
    public function create(
        int $idTransaction,
        int $idOrder,
        int $idEmployee,
        float $amount,
        string $currency,
        string $requestKey,
        string $reason,
        string $comment
    ): ?int {
        $now = date('Y-m-d H:i:s');
        $db = \Db::getInstance();

        $db->insert('comnpay_refund', [
            'id_comnpay_transaction' => $idTransaction,
            'id_order' => $idOrder,
            'id_employee' => $idEmployee,
            'request_key' => pSQL($requestKey),
            'amount' => (float) $amount,
            'currency' => pSQL($currency),
            'status' => self::STATUS_PENDING,
            'reason' => pSQL(substr($reason, 0, 32)),
            'comment' => pSQL(substr($comment, 0, 255)),
            'date_add' => $now,
            'date_upd' => $now,
        ], false, true, \Db::INSERT_IGNORE);

        return $db->Affected_Rows() > 0 ? (int) $db->Insert_ID() : null;
    }

    public function finish(int $id, string $status, string $code, string $message, ?string $gatewayReference): bool
    {
        return $this->update($id, self::STATUS_PENDING, [
            'status' => $status,
            'response_code' => substr($code, 0, 32),
            'message' => substr($message, 0, 255),
            'gateway_reference' => $gatewayReference !== null ? substr($gatewayReference, 0, 64) : null,
        ]);
    }

    /**
     * Enregistre un remboursement fait hors du module (back-office ComNpay), découvert par le rattrapage.
     */
    public function createExternal(int $idTransaction, int $idOrder, float $amount, string $currency, string $gatewayReference): int
    {
        $now = date('Y-m-d H:i:s');
        $db = \Db::getInstance();

        $db->insert('comnpay_refund', [
            'id_comnpay_transaction' => $idTransaction,
            'id_order' => $idOrder,
            'id_employee' => 0,
            'request_key' => pSQL('external-' . $gatewayReference),
            'amount' => (float) $amount,
            'currency' => pSQL($currency),
            'status' => self::STATUS_SUCCESS,
            'reason' => 'external',
            'message' => pSQL('Remboursement saisi hors du module'),
            'gateway_reference' => pSQL(substr($gatewayReference, 0, 64)),
            'date_add' => $now,
            'date_upd' => $now,
        ], false, true, \Db::INSERT_IGNORE);

        return (int) $db->Insert_ID();
    }

    /**
     * Régularise une demande restée sans réponse dont on retrouve le crédit chez ComNpay.
     * Retourne false si aucune demande en attente de ce montant n'existe.
     */
    public function confirmUnknown(int $idTransaction, float $amount, string $gatewayReference): bool
    {
        $id = (int) \Db::getInstance()->getValue(
            'SELECT `id_comnpay_refund` FROM `' . _DB_PREFIX_ . 'comnpay_refund`
            WHERE `id_comnpay_transaction` = ' . $idTransaction . '
                AND `status` = \'' . self::STATUS_UNKNOWN . '\'
                AND ABS(`amount` - ' . (float) $amount . ') < 0.005
            ORDER BY `id_comnpay_refund`',
            false
        );

        return $id > 0 && $this->update($id, self::STATUS_UNKNOWN, [
            'status' => self::STATUS_SUCCESS,
            'message' => 'Confirmé par vérification auprès de ComNpay',
            'gateway_reference' => substr($gatewayReference, 0, 64),
        ]);
    }

    /**
     * Numéros d'opération ComNpay des remboursements déjà connus pour cette transaction.
     *
     * @return string[]
     */
    public function gatewayReferences(int $idTransaction): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT `gateway_reference` FROM `' . _DB_PREFIX_ . 'comnpay_refund`
            WHERE `id_comnpay_transaction` = ' . $idTransaction . ' AND `gateway_reference` IS NOT NULL',
            true,
            false
        ) ?: [];

        return array_map('strval', array_column($rows, 'gateway_reference'));
    }

    /** Tranche à la main une demande restée sans réponse, après vérification chez ComNpay. */
    public function resolve(int $id, string $status, string $message): bool
    {
        return $this->update($id, self::STATUS_UNKNOWN, ['status' => $status, 'message' => substr($message, 0, 255)]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_refund` WHERE `id_comnpay_refund` = ' . $id,
            false
        );

        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findByTransaction(int $idTransaction): array
    {
        return \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_refund` WHERE `id_comnpay_transaction` = ' . $idTransaction
            . ' ORDER BY `id_comnpay_refund` DESC',
            true,
            false
        ) ?: [];
    }

    /** Montant effectivement remboursé. */
    public function refundedAmount(int $idTransaction): float
    {
        return $this->sum($idTransaction, [self::STATUS_SUCCESS]);
    }

    /** Montant remboursé ou réservé par une demande dont l'issue n'est pas encore connue. */
    public function committedAmount(int $idTransaction): float
    {
        return $this->sum($idTransaction, [self::STATUS_SUCCESS, self::STATUS_PENDING, self::STATUS_UNKNOWN]);
    }

    /**
     * @param string[] $statuses
     */
    private function sum(int $idTransaction, array $statuses): float
    {
        return (float) \Db::getInstance()->getValue(
            'SELECT COALESCE(SUM(`amount`), 0) FROM `' . _DB_PREFIX_ . 'comnpay_refund`
            WHERE `id_comnpay_transaction` = ' . $idTransaction . '
                AND `status` IN (\'' . implode('\', \'', array_map('pSQL', $statuses)) . '\')',
            false
        );
    }

    /**
     * @param array<string, string|null> $values
     */
    private function update(int $id, string $fromStatus, array $values): bool
    {
        $set = ['`date_upd` = \'' . date('Y-m-d H:i:s') . '\''];
        foreach ($values as $column => $value) {
            $set[] = '`' . bqSQL($column) . '` = ' . ($value === null ? 'NULL' : '\'' . pSQL($value) . '\'');
        }

        $db = \Db::getInstance();
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'comnpay_refund` SET ' . implode(', ', $set)
            . ' WHERE `id_comnpay_refund` = ' . $id . ' AND `status` = \'' . pSQL($fromStatus) . '\''
        );

        return $db->Affected_Rows() > 0;
    }
}
