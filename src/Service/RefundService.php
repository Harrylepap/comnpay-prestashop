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

use Afone\Comnpay\Gateway\ApiClient;
use Afone\Comnpay\Gateway\RestClient;
use Afone\Comnpay\Config\Settings;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\InstallmentRepository;
use Afone\Comnpay\Repository\RefundRepository;
use Afone\Comnpay\Repository\TransactionRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Remboursement total ou partiel d'un paiement ComNpay.
 *
 * Idempotence : chaque demande porte une clé unique émise avec le formulaire ; la rejouer
 * (double clic, rechargement de page) ne déclenche pas de second remboursement.
 */
final class RefundService
{
    public const REASON_OTHER = 'other';

    /**
     * Motifs proposés à l'employé ; le motif est conservé avec le remboursement pour l'audit.
     * Les libellés affichés sont traduits par Comnpay::refundReasonLabels().
     */
    public const REASONS = [
        'customer_request' => 'Customer request',
        'return' => 'Returned goods',
        'cancelled' => 'Cancelled order',
        'duplicate' => 'Duplicate payment',
        'wrong_amount' => 'Wrong amount',
        'goodwill' => 'Goodwill gesture',
        'fraud' => 'Suspected fraud',
        self::REASON_OTHER => 'Other (please specify)',
    ];

    /** Motifs attribués par le module, non proposés à la saisie. */
    public const REASON_ORDER_SLIP = 'order_slip';
    public const AUTOMATIC_REASONS = [
        self::REASON_ORDER_SLIP => 'PrestaShop credit slip',
        'external' => 'Entered in the ComNpay back office',
    ];

    private const CHANNEL = 'refund';
    private const EPSILON = 0.001;

    /** @var ApiClient */
    private $client;

    /** @var RefundRepository */
    private $refunds;

    /** @var Logger */
    private $logger;

    /** @var int */
    private $refundedStateId;

    /** @var InstallmentRepository|null */
    private $installments;

    /** @var Notifier|null */
    private $notifier;

    public function setNotifier(?Notifier $notifier): self
    {
        $this->notifier = $notifier;

        return $this;
    }

    public function __construct(
        ApiClient $client,
        RefundRepository $refunds,
        Logger $logger,
        int $refundedStateId,
        ?InstallmentRepository $installments = null
    ) {
        $this->installments = $installments;
        $this->client = $client;
        $this->refunds = $refunds;
        $this->logger = $logger;
        $this->refundedStateId = $refundedStateId;
    }

    /** Montant encore remboursable, demandes en cours déduites. */
    public function refundableAmount(array $transaction): float
    {
        if ($transaction['status'] !== TransactionRepository::STATUS_PAID) {
            return 0.0;
        }

        return max(0.0, round($this->debitedAmount($transaction) - $this->refunds->committedAmount((int) $transaction['id_comnpay_transaction']), 2));
    }

    /**
     * Montant réellement débité au client, plafond de ce qui peut lui être remboursé.
     *
     * En 3 fois, ComNpay refuse (code 261) de rembourser plus que les échéances déjà débitées,
     * et un remboursement n'annule pas les échéances à venir. Constaté en homologation le 30/11/2026.
     *
     * @param array<string, mixed> $transaction
     */
    public function debitedAmount(array $transaction): float
    {
        $amount = (float) $transaction['amount'];
        if ($transaction['type'] !== Settings::TYPE_THREE_TIMES || $this->installments === null) {
            return $amount;
        }

        $rows = $this->installments->findByTransaction((int) $transaction['id_comnpay_transaction']);
        if (!$rows) {
            // Échéancier pas encore lu : on ne sait pas ce qui est débité, ComNpay tranchera.
            return $amount;
        }

        $debited = 0.0;
        foreach ($rows as $row) {
            if ($row['status'] === InstallmentRepository::STATUS_PAID) {
                $debited += (float) $row['amount'];
            }
        }

        return min($amount, round($debited, 2));
    }

    /**
     * @param array<string, mixed> $transaction ligne de comnpay_transaction
     *
     * @return array{0: bool, 1: string} succès et message destiné à l'employé
     */
    public function refund(array $transaction, float $amount, int $idEmployee, string $requestKey, string $reason, string $comment = ''): array
    {
        \Afone\Comnpay\Config\Settings::enterShop((int) ($transaction['id_shop'] ?? 0));
        $comment = trim($comment);
        if (!isset(self::REASONS[$reason]) && $reason !== self::REASON_ORDER_SLIP) {
            return [false, 'Le motif du remboursement est obligatoire.'];
        }
        if ($reason === self::REASON_OTHER && $comment === '') {
            return [false, 'Précisez le motif du remboursement dans le commentaire.'];
        }

        $reference = (string) $transaction['reference'];
        $idTransaction = (int) $transaction['id_comnpay_transaction'];
        $amount = round($amount, 2);

        if ($transaction['status'] !== TransactionRepository::STATUS_PAID) {
            return [false, 'Seul un paiement accepté peut être remboursé.'];
        }
        if ($amount <= 0) {
            return [false, 'Le montant à rembourser doit être supérieur à zéro.'];
        }
        if ($requestKey === '') {
            return [false, 'Demande invalide : rechargez la page de la commande.'];
        }

        $idRefund = $this->refunds->create($idTransaction, (int) $transaction['id_order'], $idEmployee, $amount, (string) $transaction['currency'], $requestKey, $reason, $comment);
        if ($idRefund === null) {
            $this->logger->warning(self::CHANNEL, 'Demande de remboursement rejouée, ignorée', ['montant' => $amount], $reference);

            return [false, 'Cette demande a déjà été envoyée : elle n\'a pas été rejouée.'];
        }

        // La demande est déjà enregistrée : ce contrôle tient compte des demandes concurrentes.
        if ($this->refunds->committedAmount($idTransaction) > $this->debitedAmount($transaction) + self::EPSILON) {
            $this->refunds->finish($idRefund, RefundRepository::STATUS_FAILED, 'local', 'Montant supérieur au reste remboursable', null);

            return [false, $transaction['type'] === Settings::TYPE_THREE_TIMES
                ? 'Le montant dépasse ce qui a été débité au client à ce jour : en 3 fois, seules les échéances déjà débitées sont remboursables.'
                : 'Le montant dépasse ce qu\'il reste à rembourser sur ce paiement.'];
        }

        $cents = (int) round($amount * 100);
        $this->logger->info(self::CHANNEL, 'Demande de remboursement envoyée à ComNpay', [
            'montant_centimes' => $cents,
            'motif' => $reason,
            'commentaire' => $comment,
            'employe' => $idEmployee,
        ], $reference);

        $response = $this->client->refund((string) $transaction['environment'], $reference, $cents);
        // Réponse décodée, pour que le journal masque les données de carte (alias, numéro tronqué, expiration).
        $decoded = json_decode($response['raw'], true);
        $context = ['code' => $response['code'], 'message' => $response['message'], 'reponse' => is_array($decoded) ? $decoded : $response['raw']];

        if ($response['outcome'] === RestClient::OUTCOME_UNKNOWN) {
            $this->refunds->finish($idRefund, RefundRepository::STATUS_UNKNOWN, $response['code'], $response['message'], null);
            $this->logger->error(self::CHANNEL, 'Remboursement sans réponse exploitable de ComNpay : issue inconnue', $context, $reference);
            if ($this->notifier !== null) {
                $this->notifier->alertMerchant('refund_unknown', $transaction, [
                    'amount' => number_format($amount, 2, ',', ' ') . ' ' . $transaction['currency'],
                ], (string) $idRefund);
            }

            return [false, 'ComNpay n\'a pas répondu clairement : le remboursement a peut-être été effectué. Vérifiez dans le back-office ComNpay puis indiquez le résultat ci-dessous.'];
        }

        if (!$response['ok']) {
            $this->refunds->finish($idRefund, RefundRepository::STATUS_FAILED, $response['code'], $response['message'], null);
            $this->logger->warning(self::CHANNEL, 'Remboursement refusé', $context, $reference);

            return [false, 'Remboursement refusé par ComNpay : ' . ($response['message'] ?: 'erreur ' . $response['code']) . '.'];
        }

        $this->refunds->finish($idRefund, RefundRepository::STATUS_SUCCESS, $response['code'], $response['message'], $response['gateway_reference']);
        $this->logger->info(self::CHANNEL, 'Remboursement effectué', $context, $reference);
        $this->markOrderRefundedIfComplete($transaction, $idEmployee);

        return [true, 'Remboursement effectué.'];
    }

    /**
     * Tranche une demande restée sans réponse, après vérification par l'employé chez ComNpay.
     *
     * @param array<string, mixed> $transaction
     */
    public function resolveUnknown(array $transaction, int $idRefund, bool $done, int $idEmployee): bool
    {
        \Afone\Comnpay\Config\Settings::enterShop((int) ($transaction['id_shop'] ?? 0));
        $resolved = $this->refunds->resolve(
            $idRefund,
            $done ? RefundRepository::STATUS_SUCCESS : RefundRepository::STATUS_FAILED,
            $done ? 'Confirmé manuellement après vérification' : 'Infirmé manuellement après vérification'
        );

        if ($resolved) {
            $this->logger->warning(self::CHANNEL, 'Remboursement à l\'issue inconnue tranché manuellement', [
                'id_remboursement' => $idRefund,
                'effectue' => $done,
                'employe' => $idEmployee,
            ], (string) $transaction['reference']);

            if ($done) {
                $this->markOrderRefundedIfComplete($transaction, $idEmployee);
            }
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function markOrderRefundedIfComplete(array $transaction, int $idEmployee): void
    {
        $refunded = $this->refunds->refundedAmount((int) $transaction['id_comnpay_transaction']);
        if ($this->refundedStateId <= 0 || $refunded + self::EPSILON < (float) $transaction['amount']) {
            return;
        }

        try {
            $order = new \Order((int) $transaction['id_order']);
            if (!\Validate::isLoadedObject($order) || (int) $order->current_state === $this->refundedStateId) {
                return;
            }

            $history = new \OrderHistory();
            $history->id_order = (int) $order->id;
            $history->id_employee = $idEmployee;
            $history->changeIdOrderState($this->refundedStateId, $order);
            $history->addWithemail(true);
        } catch (\Throwable $e) {
            // Le remboursement est fait : un échec de changement d'état ne doit pas le faire passer pour raté.
            $this->logger->error(self::CHANNEL, 'Remboursement effectué mais changement d\'état de la commande en échec : ' . $e->getMessage(), [], (string) $transaction['reference']);
        }
    }
}
