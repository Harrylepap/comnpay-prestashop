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
 * Accès à la table comnpay_transaction. Une ligne = une tentative de paiement.
 *
 * Les changements d'état passent par des UPDATE conditionnels (WHERE status = ...),
 * ce qui garantit qu'une notification rejouée ou concurrente n'est traitée qu'une fois.
 */
final class TransactionRepository
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PAID = 'paid';
    /** Pré-autorisation acceptée, en attente d'encaissement. */
    public const STATUS_AUTHORIZED = 'authorized';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_ERROR = 'error';
    /** Aucune trace du paiement chez ComNpay après le délai d'attente. */
    public const STATUS_ABANDONED = 'abandoned';
    /** Pré-autorisation annulée sans encaissement. */
    public const STATUS_CANCELLED = 'cancelled';

    /** Délai au-delà duquel un traitement resté "processing" est considéré comme interrompu. */
    private const PROCESSING_TIMEOUT_MINUTES = 5;

    /**
     * @return string[]
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_PAID, self::STATUS_AUTHORIZED,
            self::STATUS_REFUSED, self::STATUS_ERROR, self::STATUS_ABANDONED, self::STATUS_CANCELLED,
        ];
    }

    public function create(
        int $idShop,
        int $idCart,
        int $idCustomer,
        string $reference,
        string $environment,
        float $amount,
        string $currencyIso,
        string $type = 'D'
    ): int {
        $now = date('Y-m-d H:i:s');
        $db = \Db::getInstance();

        $db->insert('comnpay_transaction', [
            'id_shop' => $idShop,
            'id_cart' => $idCart,
            'id_customer' => $idCustomer,
            'type' => pSQL($type),
            'reference' => pSQL($reference),
            'environment' => pSQL($environment),
            'amount' => (float) $amount,
            'currency' => pSQL($currencyIso),
            'status' => self::STATUS_PENDING,
            'date_add' => $now,
            'date_upd' => $now,
        ]);

        return (int) $db->Insert_ID();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_transaction` WHERE `id_comnpay_transaction` = ' . $id,
            false
        );

        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByReference(string $reference): ?array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_transaction` WHERE `reference` = \'' . pSQL($reference) . '\'',
            false
        );

        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findByCart(int $idCart): array
    {
        return \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_transaction` WHERE `id_cart` = ' . $idCart . ' ORDER BY `id_comnpay_transaction` DESC',
            true,
            false
        ) ?: [];
    }

    /**
     * Paiement encaissé rattaché à une commande, s'il existe.
     *
     * @return array<string, mixed>|null
     */
    public function findPaidByOrder(int $idOrder): ?array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_transaction` WHERE `id_order` = ' . $idOrder
            . ' AND `status` = \'' . self::STATUS_PAID . '\' ORDER BY `id_comnpay_transaction` DESC',
            false
        );

        return $row ?: null;
    }

    /**
     * Transactions restées sans réponse : créées depuis au moins $minAgeSeconds et au plus $maxAgeSeconds.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findUnanswered(int $minAgeSeconds, int $maxAgeSeconds, int $limit, ?string $environment = null): array
    {
        return \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_transaction`
            WHERE `status` = \'' . self::STATUS_PENDING . '\'
                AND `date_add` <= \'' . date('Y-m-d H:i:s', time() - $minAgeSeconds) . '\'
                AND `date_add` >= \'' . date('Y-m-d H:i:s', time() - $maxAgeSeconds) . '\''
            . ($environment !== null ? ' AND `environment` = \'' . pSQL($environment) . '\'' : '') . '
            ORDER BY `id_comnpay_transaction` DESC
            LIMIT ' . max(1, $limit),
            true,
            false
        ) ?: [];
    }

    /**
     * Pré-autorisations acceptées et pas encore closes, la moins récemment vérifiée d'abord.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAuthorized(int $notCheckedForSeconds, int $limit): array
    {
        return \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_transaction`
            WHERE `status` = \'' . self::STATUS_AUTHORIZED . '\'
                AND `date_upd` <= \'' . date('Y-m-d H:i:s', time() - max(0, $notCheckedForSeconds)) . '\'
            ORDER BY `date_upd` ASC
            LIMIT ' . max(1, $limit),
            true,
            false
        ) ?: [];
    }

    /**
     * Pré-autorisations acceptées depuis plus longtemps que le délai donné, la plus ancienne d'abord.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAuthorizedOlderThan(int $ageSeconds, int $limit): array
    {
        return \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'comnpay_transaction`
            WHERE `status` = \'' . self::STATUS_AUTHORIZED . '\'
                AND `date_add` <= \'' . date('Y-m-d H:i:s', time() - max(0, $ageSeconds)) . '\'
            ORDER BY `date_add` ASC
            LIMIT ' . max(1, $limit),
            true,
            false
        ) ?: [];
    }

    /** Note qu'une pré-autorisation vient d'être vérifiée, pour que les autres passent avant elle au tour suivant. */
    public function touch(int $id): void
    {
        \Db::getInstance()->update('comnpay_transaction', ['date_upd' => date('Y-m-d H:i:s')], '`id_comnpay_transaction` = ' . (int) $id);
    }

    /**
     * Réserve la transaction pour traitement. Retourne false si une autre requête l'a déjà prise
     * ou si elle est dans un état final.
     */
    public function claimForProcessing(int $id): bool
    {
        return $this->transition(
            $id,
            self::STATUS_PROCESSING,
            '(`status` = \'' . self::STATUS_PENDING . '\' OR (`status` = \'' . self::STATUS_PROCESSING . '\''
            . ' AND `date_upd` < \'' . date('Y-m-d H:i:s', time() - self::PROCESSING_TIMEOUT_MINUTES * 60) . '\'))'
        );
    }

    /** Rend la main après un échec technique, pour qu'une nouvelle notification puisse être traitée. */
    public function release(int $id): bool
    {
        return $this->transition($id, self::STATUS_PENDING, $this->is(self::STATUS_PROCESSING));
    }

    public function markPaid(int $id, int $idOrder): bool
    {
        return $this->transition($id, self::STATUS_PAID, $this->is(self::STATUS_PROCESSING), ['id_order' => $idOrder]);
    }

    public function markAuthorized(int $id, int $idOrder): bool
    {
        return $this->transition($id, self::STATUS_AUTHORIZED, $this->is(self::STATUS_PROCESSING), ['id_order' => $idOrder]);
    }

    /** Encaissement d'une pré-autorisation : le montant payé devient le montant encaissé. */
    public function markCaptured(int $id, float $authorizedAmount, float $capturedAmount): bool
    {
        return $this->transition($id, self::STATUS_PAID, $this->is(self::STATUS_AUTHORIZED), [
            'authorized_amount' => self::decimal($authorizedAmount),
            'amount' => self::decimal($capturedAmount),
        ]);
    }

    public function markCancelled(int $id): bool
    {
        return $this->transition($id, self::STATUS_CANCELLED, $this->is(self::STATUS_AUTHORIZED));
    }

    public function markRefused(int $id): bool
    {
        return $this->transition($id, self::STATUS_REFUSED, $this->is(self::STATUS_PENDING));
    }

    public function markAbandoned(int $id): bool
    {
        return $this->transition($id, self::STATUS_ABANDONED, $this->is(self::STATUS_PENDING));
    }

    public function markError(int $id): bool
    {
        return $this->transition(
            $id,
            self::STATUS_ERROR,
            '`status` IN (\'' . self::STATUS_PENDING . '\', \'' . self::STATUS_PROCESSING . '\')'
        );
    }

    public function setFileNumber(int $id, string $fileNumber): void
    {
        \Db::getInstance()->update('comnpay_transaction', ['file_number' => pSQL(substr($fileNumber, 0, 64))], '`id_comnpay_transaction` = ' . $id);
    }

    /** Numéro et état du dossier de paiement en 3 fois chez ComNpay. */
    public function setFile(int $id, string $fileNumber, string $fileStatus): void
    {
        \Db::getInstance()->update('comnpay_transaction', [
            'file_number' => pSQL(substr($fileNumber, 0, 64)),
            'file_status' => pSQL(substr($fileStatus, 0, 16)),
        ], '`id_comnpay_transaction` = ' . $id);
    }

    public function setGatewayReference(int $id, string $gatewayReference): void
    {
        \Db::getInstance()->update('comnpay_transaction', ['gateway_reference' => pSQL(substr($gatewayReference, 0, 64))], '`id_comnpay_transaction` = ' . $id);
    }

    private function is(string $status): string
    {
        return '`status` = \'' . pSQL($status) . '\'';
    }

    private static function decimal(float $value): string
    {
        return number_format($value, 6, '.', '');
    }

    /**
     * @param array<string, int|string|null> $extra
     */
    private function transition(int $id, string $to, string $condition, array $extra = []): bool
    {
        // Heure PHP, comme date_add : l'horloge de la base peut être sur un autre fuseau.
        $set = ['`status` = \'' . pSQL($to) . '\'', '`date_upd` = \'' . date('Y-m-d H:i:s') . '\''];

        foreach ($extra as $column => $value) {
            if ($value === null) {
                continue;
            }
            $set[] = '`' . bqSQL($column) . '` = ' . (is_int($value) ? $value : '\'' . pSQL(substr($value, 0, 64)) . '\'');
        }

        $db = \Db::getInstance();
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'comnpay_transaction` SET ' . implode(', ', $set)
            . ' WHERE `id_comnpay_transaction` = ' . $id . ' AND ' . $condition
        );

        return $db->Affected_Rows() > 0;
    }
}
