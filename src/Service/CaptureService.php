<?php

namespace Afone\Comnpay\Service;

use Afone\Comnpay\Gateway\ApiClient;
use Afone\Comnpay\Gateway\RestClient;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\TransactionRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Encaissement ou annulation d'une pré-autorisation (API /rest/preauthorization/close).
 *
 * La documentation ne dit pas comment retrouver le numéro de dossier d'une pré-autorisation ouverte
 * par la page de paiement : le module le cherche par la référence de transaction
 * (/rest/preauthorization/find). Vérifié en homologation le 30/11/2026 : dossier retrouvé, encaissement
 * accepté (statut CLOSURE_OK). L'annulation et l'encaissement partiel n'ont pas été faits en réel.
 */
final class CaptureService
{
    private const CHANNEL = 'capture';

    /** @var ApiClient */
    private $client;

    /** @var TransactionRepository */
    private $transactions;

    /** @var Logger */
    private $logger;

    /** @var int */
    private $paidStateId;

    public function __construct(ApiClient $client, TransactionRepository $transactions, Logger $logger, int $paidStateId)
    {
        $this->client = $client;
        $this->transactions = $transactions;
        $this->logger = $logger;
        $this->paidStateId = $paidStateId;
    }

    /**
     * Encaisse tout ou partie du montant autorisé.
     *
     * @param array<string, mixed> $transaction
     *
     * @return array{0: bool, 1: string}
     */
    public function capture(array $transaction, float $amount, int $idEmployee): array
    {
        $amount = round($amount, 2);
        $authorized = round((float) $transaction['amount'], 2);

        if ($transaction['status'] !== TransactionRepository::STATUS_AUTHORIZED) {
            return [false, 'Seule une pré-autorisation acceptée peut être encaissée.'];
        }
        if ($amount <= 0 || $amount > $authorized + 0.001) {
            return [false, 'Le montant à encaisser doit être supérieur à zéro et au plus égal au montant autorisé.'];
        }

        [$ok, $message] = $this->close($transaction, (int) round($amount * 100), $idEmployee);
        if (!$ok) {
            return [false, $message];
        }

        $this->transactions->markCaptured((int) $transaction['id_comnpay_transaction'], $authorized, $amount);
        $this->changeOrderState((int) $transaction['id_order'], $this->paidStateId, $idEmployee, (string) $transaction['reference']);
        $this->recordCapturedPayment((int) $transaction['id_order'], $amount, (string) $transaction['reference']);

        return [true, 'Paiement encaissé.'];
    }

    /**
     * Annule la pré-autorisation sans rien encaisser.
     *
     * @param array<string, mixed> $transaction
     *
     * @return array{0: bool, 1: string}
     */
    public function cancel(array $transaction, int $idEmployee): array
    {
        if ($transaction['status'] !== TransactionRepository::STATUS_AUTHORIZED) {
            return [false, 'Seule une pré-autorisation acceptée peut être annulée.'];
        }

        [$ok, $message] = $this->close($transaction, 0, $idEmployee);
        if (!$ok) {
            return [false, $message];
        }

        $this->transactions->markCancelled((int) $transaction['id_comnpay_transaction']);
        $this->changeOrderState((int) $transaction['id_order'], (int) \Configuration::get('PS_OS_CANCELED'), $idEmployee, (string) $transaction['reference']);

        return [true, 'Pré-autorisation annulée.'];
    }

    /**
     * @param array<string, mixed> $transaction
     *
     * @return array{0: bool, 1: string}
     */
    private function close(array $transaction, int $cents, int $idEmployee): array
    {
        $reference = (string) $transaction['reference'];
        $environment = (string) $transaction['environment'];
        $fileNumber = (string) $transaction['file_number'];

        if ($fileNumber === '') {
            $found = $this->client->findPreauthorizations($environment, $reference);
            foreach ($found['rows'] as $row) {
                if (!empty($row['fileNumber'])) {
                    $fileNumber = (string) $row['fileNumber'];
                    $this->transactions->setFileNumber((int) $transaction['id_comnpay_transaction'], $fileNumber);
                    break;
                }
            }
        }

        $this->logger->info(self::CHANNEL, $cents > 0 ? 'Demande d\'encaissement envoyée à ComNpay' : 'Demande d\'annulation envoyée à ComNpay', [
            'montant_centimes' => $cents,
            'dossier' => $fileNumber,
            'employe' => $idEmployee,
        ], $reference);

        $response = $this->client->closePreauthorization($environment, $fileNumber, $reference, $cents);
        $decoded = json_decode($response['raw'], true);
        $context = ['code' => $response['code'], 'message' => $response['message'], 'reponse' => is_array($decoded) ? $decoded : $response['raw']];

        if ($response['outcome'] !== RestClient::OUTCOME_ANSWERED) {
            $this->logger->error(self::CHANNEL, 'Clôture de pré-autorisation sans réponse exploitable de ComNpay', $context, $reference);

            return [false, 'ComNpay n\'a pas répondu clairement. Vérifiez l\'état du dossier dans le back-office ComNpay avant de réessayer.'];
        }
        if (!$response['ok']) {
            $this->logger->warning(self::CHANNEL, 'Clôture de pré-autorisation refusée', $context, $reference);

            return [false, 'Refusé par ComNpay : ' . ($response['message'] ?: 'erreur ' . $response['code']) . '.'];
        }

        $this->logger->info(self::CHANNEL, $cents > 0 ? 'Paiement encaissé' : 'Pré-autorisation annulée', $context, $reference);

        return [true, ''];
    }

    /**
     * Fait porter à la commande le montant réellement encaissé.
     *
     * En passant la commande à l'état payé, PrestaShop enregistre de lui-même un paiement du
     * montant total. Après un encaissement partiel ce serait faux : le paiement est ramené au
     * montant encaissé, et la fiche commande signale alors l'écart avec le total. Le total de
     * la commande, lui, ne change pas : c'est ce qui a été commandé et facturé.
     */
    private function recordCapturedPayment(int $idOrder, float $amount, string $reference): void
    {
        try {
            $order = new \Order($idOrder);
            if (!\Validate::isLoadedObject($order)) {
                return;
            }

            $payments = $order->getOrderPayments();
            if (count($payments) === 0) {
                $order->addOrderPayment($amount, null, $reference);

                return;
            }
            if (count($payments) > 1) {
                $this->logger->warning(self::CHANNEL, 'Plusieurs paiements enregistrés sur la commande : montant encaissé non reporté', ['paiements' => count($payments)], $reference);

                return;
            }

            $payment = $payments[0];
            if ((string) $payment->transaction_id === '') {
                $payment->transaction_id = $reference;
            }
            $payment->amount = $amount;
            $payment->update();

            if (abs((float) $order->total_paid_real - $amount) > 0.001) {
                $order->total_paid_real = $amount;
                $order->update();
            }
        } catch (\Throwable $e) {
            $this->logger->error(self::CHANNEL, 'Encaissement fait chez ComNpay mais montant non reporté sur la commande : ' . $e->getMessage(), [], $reference);
        }
    }

    private function changeOrderState(int $idOrder, int $stateId, int $idEmployee, string $reference): void
    {
        try {
            $order = new \Order($idOrder);
            if ($stateId <= 0 || !\Validate::isLoadedObject($order) || (int) $order->current_state === $stateId) {
                return;
            }

            $history = new \OrderHistory();
            $history->id_order = (int) $order->id;
            $history->id_employee = $idEmployee;
            $history->changeIdOrderState($stateId, $order);
            $history->addWithemail(true);
        } catch (\Throwable $e) {
            $this->logger->error(self::CHANNEL, 'Opération faite chez ComNpay mais changement d\'état de la commande en échec : ' . $e->getMessage(), [], $reference);
        }
    }
}
