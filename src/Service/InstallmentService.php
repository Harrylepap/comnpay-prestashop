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

namespace Afone\Comnpay\Service;

use Afone\Comnpay\Config\Settings;
use Afone\Comnpay\Gateway\ApiClient;
use Afone\Comnpay\Gateway\RestClient;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\InstallmentRepository;
use Afone\Comnpay\Repository\TransactionRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Suivi des échéances d'un paiement en 3 fois : relit l'échéancier chez ComNpay
 * (API /rest/pnfFile/find) et signale toute échéance en échec.
 *
 * Format vérifié en homologation le 30/11/2026 : un dossier « pnfFile » (fileNumber, status)
 * porte une liste « pnfTransactions » (term, amount en centimes, ok, canceled, plannedDate,
 * transactionDate, responseCode, message, retries).
 */
final class InstallmentService
{
    private const CHANNEL = 'installment';

    /** @var ApiClient */
    private $client;

    /** @var InstallmentRepository */
    private $installments;

    /** @var TransactionRepository */
    private $transactions;

    /** @var Logger */
    private $logger;

    /** @var int */
    private $threeTimesStateId;

    /** @var int */
    private $paidStateId;

    /** @var Notifier|null */
    private $notifier;

    public function setNotifier(?Notifier $notifier): self
    {
        $this->notifier = $notifier;

        return $this;
    }

    /**
     * @param int $threeTimesStateId état des commandes dont les échéances sont en cours ; 0 = ne jamais changer l'état
     * @param int $paidStateId état appliqué une fois toutes les échéances débitées
     */
    public function __construct(
        ApiClient $client,
        InstallmentRepository $installments,
        TransactionRepository $transactions,
        Logger $logger,
        int $threeTimesStateId = 0,
        int $paidStateId = 0
    ) {
        $this->threeTimesStateId = $threeTimesStateId;
        $this->paidStateId = $paidStateId;
        $this->client = $client;
        $this->installments = $installments;
        $this->transactions = $transactions;
        $this->logger = $logger;
    }

    /**
     * État d'une échéance d'après la ligne renvoyée par ComNpay. Fonction pure.
     *
     * @param array<string, mixed> $row
     */
    public static function statusOf(array $row): string
    {
        if (!empty($row['canceled'])) {
            return InstallmentRepository::STATUS_CANCELED;
        }
        if (!empty($row['ok'])) {
            return InstallmentRepository::STATUS_PAID;
        }

        // Présentée à la banque (date ou code de réponse renseigné) sans être acceptée : échec.
        return !empty($row['transactionDate']) || !empty($row['responseCode'])
            ? InstallmentRepository::STATUS_FAILED
            : InstallmentRepository::STATUS_PENDING;
    }

    /** Convertit une date ComNpay (yyyyMMddHHmmss) en date SQL ; null si absente ou illisible. */
    public static function parseDate($value): ?string
    {
        $date = \DateTime::createFromFormat('YmdHis', substr((string) $value, 0, 14));

        return $date ? $date->format('Y-m-d H:i:s') : null;
    }

    /**
     * Relit l'échéancier d'un paiement en 3 fois.
     *
     * @param array<string, mixed> $transaction
     *
     * @return array{synced: bool, failed: int, changed: int} échéances en échec et échéances dont l'état a changé
     */
    public function sync(array $transaction): array
    {
        \Afone\Comnpay\Config\Settings::enterShop((int) ($transaction['id_shop'] ?? 0));
        $result = ['synced' => false, 'failed' => 0, 'changed' => 0];
        if ($transaction['type'] !== Settings::TYPE_THREE_TIMES || $transaction['status'] !== TransactionRepository::STATUS_PAID) {
            return $result;
        }

        $reference = (string) $transaction['reference'];
        $id = (int) $transaction['id_comnpay_transaction'];
        $response = $this->client->findInstallmentFiles((string) $transaction['environment'], $reference);

        if ($response['outcome'] !== RestClient::OUTCOME_ANSWERED || !$response['ok']) {
            $this->logger->warning(self::CHANNEL, 'Échéancier illisible : ComNpay n\'a pas répondu', ['code' => $response['code']], $reference);

            return $result;
        }
        if (!$response['rows']) {
            $this->logger->warning(self::CHANNEL, 'Aucun dossier de paiement en 3 fois chez ComNpay pour cette transaction', [], $reference);

            return $result;
        }

        $file = $response['rows'][0];
        $this->transactions->setFile($id, (string) ($file['fileNumber'] ?? ''), strtoupper((string) ($file['status'] ?? '')));
        $result['synced'] = true;

        foreach ((array) ($file['pnfTransactions'] ?? []) as $row) {
            if (!is_array($row) || empty($row['term'])) {
                continue;
            }

            $term = (int) $row['term'];
            $status = self::statusOf($row);
            $amount = round((int) ($row['amount'] ?? 0) / 100, 2);
            $previous = $this->installments->upsert(
                $id,
                $term,
                $amount,
                self::parseDate($row['plannedDate'] ?? null),
                self::parseDate($row['transactionDate'] ?? null),
                $status,
                isset($row['responseCode']) ? (string) $row['responseCode'] : null,
                isset($row['message']) ? (string) $row['message'] : null,
                (int) ($row['retries'] ?? 0)
            );

            if ($status === InstallmentRepository::STATUS_FAILED) {
                ++$result['failed'];
            }
            if ($previous === $status) {
                continue;
            }
            ++$result['changed'];

            $context = ['echeance' => $term, 'montant' => $amount, 'code' => $row['responseCode'] ?? null, 'message' => $row['message'] ?? null];
            if ($status === InstallmentRepository::STATUS_FAILED) {
                $this->logger->error(self::CHANNEL, sprintf('Échéance %d du paiement en 3 fois en échec', $term), $context, $reference);
                if ($this->notifier !== null) {
                    $this->notifier->alertMerchant('installment_failed', $transaction, [
                        'term' => $term,
                        'amount' => number_format($amount, 2, ',', ' ') . ' ' . $transaction['currency'],
                        'detail' => trim('[' . ($row['responseCode'] ?? '') . '] ' . ($row['message'] ?? '')),
                    ], (string) $term);
                }
            } elseif ($status === InstallmentRepository::STATUS_CANCELED) {
                $this->logger->warning(self::CHANNEL, sprintf('Échéance %d du paiement en 3 fois annulée', $term), $context, $reference);
            } elseif ($status === InstallmentRepository::STATUS_PAID && $previous !== null) {
                $this->logger->info(self::CHANNEL, sprintf('Échéance %d du paiement en 3 fois encaissée', $term), $context, $reference);
            }
        }

        $this->markOrderFullyPaid($transaction);

        // L'échéancier est envoyé au client une seule fois, dès qu'il est connu.
        if ($this->notifier !== null && (int) $transaction['id_order'] > 0) {
            $this->notifier->installmentSchedule($transaction, $this->installments->findByTransaction($id));
        }

        return $result;
    }

    /**
     * Une fois toutes les échéances débitées, la commande quitte l'état « échéances en cours ».
     *
     * @param array<string, mixed> $transaction
     */
    private function markOrderFullyPaid(array $transaction): void
    {
        $rows = $this->installments->findByTransaction((int) $transaction['id_comnpay_transaction']);
        $allPaid = $rows && !array_filter($rows, static function ($row) {
            return $row['status'] !== InstallmentRepository::STATUS_PAID;
        });

        if (!$allPaid || $this->threeTimesStateId <= 0 || $this->paidStateId <= 0 || $this->threeTimesStateId === $this->paidStateId) {
            return;
        }

        try {
            $order = new \Order((int) $transaction['id_order']);
            // On ne touche qu'à une commande encore dans l'état « échéances en cours » : elle peut avoir été expédiée entre-temps.
            if (!\Validate::isLoadedObject($order) || (int) $order->current_state !== $this->threeTimesStateId) {
                return;
            }

            $history = new \OrderHistory();
            $history->id_order = (int) $order->id;
            $history->changeIdOrderState($this->paidStateId, $order);
            $history->add();
            $this->logger->info(self::CHANNEL, 'Toutes les échéances sont débitées : commande passée à l\'état payé', [], (string) $transaction['reference']);
        } catch (\Throwable $e) {
            $this->logger->error(self::CHANNEL, 'Changement d\'état de la commande en échec : ' . $e->getMessage(), [], (string) $transaction['reference']);
        }
    }

    /**
     * Relit les échéanciers qui le nécessitent (échéance arrivée à sa date, ou échéancier jamais lu).
     *
     * @return int nombre d'échéanciers relus
     */
    public function syncDue(int $limit = 50): int
    {
        $count = 0;
        foreach ($this->installments->findTransactionsToSync($limit) as $transaction) {
            if ($this->sync($transaction)['synced']) {
                ++$count;
            }
        }

        return $count;
    }
}
