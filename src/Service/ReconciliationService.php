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
use Afone\Comnpay\Gateway\HostedPage;
use Afone\Comnpay\Gateway\RestClient;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\RefundRepository;
use Afone\Comnpay\Repository\TransactionRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Rattrapage : quand la notification (IPN) n'est pas arrivée, interroge l'API ComNpay pour
 * connaître le sort réel du paiement, puis le fait passer par le traitement normal des notifications.
 * Reprend aussi les remboursements saisis directement dans le back-office ComNpay.
 */
final class ReconciliationService
{
    public const OUTCOME_PAID = 'paid';
    public const OUTCOME_REFUSED = 'refused';
    public const OUTCOME_ABANDONED = 'abandoned';
    /** Rien de définitif chez ComNpay pour l'instant : on réessaiera. */
    public const OUTCOME_PENDING = 'pending';
    /** Trace incohérente (montant différent) : intervention humaine nécessaire. */
    public const OUTCOME_MISMATCH = 'mismatch';
    /** La transaction n'attendait pas de réponse. */
    public const OUTCOME_UNCHANGED = 'unchanged';
    /** L'API ComNpay n'a pas pu être interrogée. */
    public const OUTCOME_UNAVAILABLE = 'unavailable';

    /** Un échec n'est définitif qu'après ce délai : le client peut retenter sur la même page de paiement. */
    public const REFUSAL_DELAY = 1800;
    /** Sans aucune trace chez ComNpay après ce délai, le paiement est considéré comme abandonné. */
    public const ABANDON_DELAY = 86400;

    private const CHANNEL = 'reconcile';
    private const IN_PROGRESS_CODES = ['299', '223', '219', '501'];
    private const PREAUTH_ACCEPTED = ['OPEN_OK', 'CLOSURE_OK', 'CLOSURE_KO'];

    /** @var ApiClient */
    private $client;

    /** @var HostedPage */
    private $gateway;

    /** @var IpnProcessor */
    private $ipn;

    /** @var TransactionRepository */
    private $transactions;

    /** @var RefundRepository */
    private $refunds;

    /** @var Logger */
    private $logger;

    /** @var InstallmentService|null */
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
        HostedPage $gateway,
        IpnProcessor $ipn,
        TransactionRepository $transactions,
        RefundRepository $refunds,
        Logger $logger,
        ?InstallmentService $installments = null
    ) {
        $this->installments = $installments;
        $this->client = $client;
        $this->gateway = $gateway;
        $this->ipn = $ipn;
        $this->transactions = $transactions;
        $this->refunds = $refunds;
        $this->logger = $logger;
    }

    /**
     * Décide du sort d'une transaction à partir de ce que ComNpay connaît. Fonction pure.
     *
     * @param array<int, array<string, mixed>> $rows lignes renvoyées par l'API (paiements ou dossiers de pré-autorisation)
     */
    public static function decide(string $type, array $rows, int $ageSeconds, int $expectedCents): string
    {
        if ($type === Settings::TYPE_PREAUTHORIZATION) {
            $statuses = array_map(static function ($row) {
                return strtoupper((string) ($row['status'] ?? ''));
            }, $rows);

            if (array_intersect($statuses, self::PREAUTH_ACCEPTED)) {
                return self::OUTCOME_PAID;
            }
            if ($rows && $ageSeconds >= self::REFUSAL_DELAY) {
                return self::OUTCOME_REFUSED;
            }

            return !$rows && $ageSeconds >= self::ABANDON_DELAY ? self::OUTCOME_ABANDONED : self::OUTCOME_PENDING;
        }

        $debits = array_values(array_filter($rows, static function ($row) {
            return strtoupper((string) ($row['type'] ?? '')) !== 'C';
        }));

        foreach ($debits as $row) {
            if (!empty($row['ok'])) {
                // En 3 fois, le montant débité à la commande n'est que la première échéance.
                $sameAmount = $type === Settings::TYPE_THREE_TIMES || (int) ($row['amount'] ?? 0) === $expectedCents;

                return $sameAmount ? self::OUTCOME_PAID : self::OUTCOME_MISMATCH;
            }
        }

        foreach ($debits as $row) {
            if (in_array((string) ($row['responseCode'] ?? ''), self::IN_PROGRESS_CODES, true)) {
                return self::OUTCOME_PENDING;
            }
        }

        if ($debits) {
            return $ageSeconds >= self::REFUSAL_DELAY ? self::OUTCOME_REFUSED : self::OUTCOME_PENDING;
        }

        return $ageSeconds >= self::ABANDON_DELAY ? self::OUTCOME_ABANDONED : self::OUTCOME_PENDING;
    }

    /**
     * Vérifie une transaction auprès de ComNpay et applique le résultat.
     *
     * @param array<string, mixed> $transaction
     *
     * @return string une des constantes OUTCOME_*
     */
    public function reconcile(array $transaction): string
    {
        \Afone\Comnpay\Config\Settings::enterShop((int) ($transaction['id_shop'] ?? 0));
        $reference = (string) $transaction['reference'];
        $id = (int) $transaction['id_comnpay_transaction'];
        $environment = (string) $transaction['environment'];
        $type = (string) $transaction['type'];

        if ($transaction['status'] === TransactionRepository::STATUS_PAID) {
            $this->syncRefunds($transaction);
            $this->syncInstallments($transaction);

            return self::OUTCOME_UNCHANGED;
        }
        if ($transaction['status'] !== TransactionRepository::STATUS_PENDING) {
            return self::OUTCOME_UNCHANGED;
        }

        $response = $type === Settings::TYPE_PREAUTHORIZATION
            ? $this->client->findPreauthorizations($environment, $reference)
            : $this->client->findPayments($environment, $reference);

        if ($response['outcome'] !== RestClient::OUTCOME_ANSWERED || !$response['ok']) {
            $this->logger->warning(self::CHANNEL, 'Vérification impossible : ComNpay n\'a pas répondu', [
                'code' => $response['code'],
                'message' => $response['message'],
            ], $reference);

            return self::OUTCOME_UNAVAILABLE;
        }

        $age = max(0, time() - (int) strtotime((string) $transaction['date_add']));
        $outcome = self::decide($type, $response['rows'], $age, (int) round((float) $transaction['amount'] * 100));

        switch ($outcome) {
            case self::OUTCOME_PAID:
                $this->rememberGatewayData($id, $type, $response['rows']);
                // Le résultat vient de ComNpay lui-même : il suit le même chemin qu'une notification.
                [$code] = $this->ipn->process(
                    $this->gateway->buildNotification($environment, $reference, (float) $transaction['amount'], true),
                    'rattrapage après vérification auprès de ComNpay'
                );
                if ($code !== 200) {
                    return self::OUTCOME_PENDING;
                }
                $this->logger->warning(self::CHANNEL, 'Paiement rattrapé : la notification de ComNpay n\'était pas arrivée', [], $reference);
                $this->syncInstallments($this->transactions->findByReference($reference) ?: $transaction);
                break;

            case self::OUTCOME_REFUSED:
                $this->transactions->markRefused($id);
                $this->logger->info(self::CHANNEL, 'Paiement refusé d\'après ComNpay', ['lignes' => count($response['rows'])], $reference);
                break;

            case self::OUTCOME_ABANDONED:
                $this->transactions->markAbandoned($id);
                $this->logger->info(self::CHANNEL, 'Paiement abandonné : aucune trace chez ComNpay', [], $reference);
                break;

            case self::OUTCOME_MISMATCH:
                $this->transactions->markError($id);
                $this->logger->error(self::CHANNEL, 'Paiement trouvé chez ComNpay avec un montant différent de celui attendu', [
                    'attendu' => $transaction['amount'],
                    'lignes' => $response['rows'],
                ], $reference);
                if ($this->notifier !== null) {
                    $this->notifier->alertMerchant('amount_mismatch', $transaction, ['detail' => 'montant attendu ' . HostedPage::formatAmount((float) $transaction['amount'])]);
                }
                break;
        }

        return $outcome;
    }

    /**
     * Reprend les remboursements connus de ComNpay mais pas du module (saisis dans le back-office ComNpay).
     *
     * @param array<string, mixed> $transaction
     *
     * @return int nombre de remboursements ajoutés ou régularisés
     */
    public function syncRefunds(array $transaction): int
    {
        if ($transaction['status'] !== TransactionRepository::STATUS_PAID || $transaction['type'] === Settings::TYPE_PREAUTHORIZATION) {
            return 0;
        }

        $reference = (string) $transaction['reference'];
        $id = (int) $transaction['id_comnpay_transaction'];
        $response = $this->client->findPayments((string) $transaction['environment'], $reference);
        if ($response['outcome'] !== RestClient::OUTCOME_ANSWERED || !$response['ok']) {
            return 0;
        }

        $known = $this->refunds->gatewayReferences($id);
        $count = 0;

        foreach ($response['rows'] as $row) {
            $gatewayReference = (string) ($row['transactionId'] ?? '');
            if (strtoupper((string) ($row['type'] ?? '')) !== 'C' || empty($row['ok']) || $gatewayReference === '' || in_array($gatewayReference, $known, true)) {
                continue;
            }

            $amount = round((int) ($row['amount'] ?? 0) / 100, 2);

            // Une demande du module restée sans réponse correspond peut-être à ce crédit : on la régularise.
            if (!$this->refunds->confirmUnknown($id, $amount, $gatewayReference)) {
                $this->refunds->createExternal($id, (int) $transaction['id_order'], $amount, (string) $transaction['currency'], $gatewayReference);
            }

            $known[] = $gatewayReference;
            ++$count;
            $this->logger->warning(self::CHANNEL, 'Remboursement trouvé chez ComNpay et repris dans le module', [
                'montant' => $amount,
                'operation_comnpay' => $gatewayReference,
            ], $reference);
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function syncInstallments(array $transaction): void
    {
        if ($this->installments !== null && $transaction['type'] === Settings::TYPE_THREE_TIMES) {
            $this->installments->sync($transaction);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function rememberGatewayData(int $id, string $type, array $rows): void
    {
        foreach ($rows as $row) {
            if ($type === Settings::TYPE_PREAUTHORIZATION && !empty($row['fileNumber'])) {
                $this->transactions->setFileNumber($id, (string) $row['fileNumber']);

                return;
            }
            if ($type !== Settings::TYPE_PREAUTHORIZATION && !empty($row['ok']) && !empty($row['transactionId']) && strtoupper((string) ($row['type'] ?? '')) !== 'C') {
                $this->transactions->setGatewayReference($id, (string) $row['transactionId']);

                return;
            }
        }
    }
}
