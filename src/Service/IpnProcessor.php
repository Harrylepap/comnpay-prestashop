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
use Afone\Comnpay\Gateway\HostedPage;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\TransactionRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Traite une notification IPN de ComNpay. C'est le seul endroit où une commande est créée.
 *
 * Idempotence : la transaction est réservée par un UPDATE conditionnel avant toute création
 * de commande ; une notification rejouée trouve un état final et reçoit un 200 sans effet.
 */
final class IpnProcessor
{
    private const CHANNEL = 'ipn';

    /** @var \PaymentModule */
    private $module;

    /** @var HostedPage */
    private $gateway;

    /** @var TransactionRepository */
    private $transactions;

    /** @var Logger */
    private $logger;

    /** @var int */
    private $paidStateId;

    /** @var int */
    private $authorizedStateId;

    /** @var int */
    private $threeTimesStateId;

    /** @var Notifier|null */
    private $notifier;

    public function setNotifier(?Notifier $notifier): self
    {
        $this->notifier = $notifier;

        return $this;
    }

    public function __construct(
        \PaymentModule $module,
        HostedPage $gateway,
        TransactionRepository $transactions,
        Logger $logger,
        int $paidStateId,
        int $authorizedStateId,
        int $threeTimesStateId = 0
    ) {
        $this->threeTimesStateId = $threeTimesStateId > 0 ? $threeTimesStateId : $paidStateId;
        $this->module = $module;
        $this->gateway = $gateway;
        $this->transactions = $transactions;
        $this->logger = $logger;
        $this->paidStateId = $paidStateId;
        $this->authorizedStateId = $authorizedStateId;
    }

    /**
     * @param array<string, mixed> $payload champs POST reçus, dans l'ordre de réception
     * @param string $origin d'où vient la notification, pour le journal (ComNpay, rattrapage, simulation)
     *
     * @return array{0: int, 1: string} code HTTP et message de réponse
     */
    public function process(array $payload, string $origin = 'ComNpay'): array
    {
        $reference = isset($payload[HostedPage::IPN_REFERENCE]) && is_scalar($payload[HostedPage::IPN_REFERENCE])
            ? (string) $payload[HostedPage::IPN_REFERENCE]
            : '';

        $this->logger->info(self::CHANNEL, 'Notification reçue (' . $origin . ')', ['payload' => $payload], $reference ?: null);

        if ($reference === '') {
            $this->logger->warning(self::CHANNEL, 'Notification sans référence de transaction');

            return [400, 'missing reference'];
        }

        $transaction = $this->transactions->findByReference($reference);
        if ($transaction === null) {
            $this->logger->warning(self::CHANNEL, 'Transaction inconnue', [], $reference);

            return [404, 'unknown transaction'];
        }

        // La clé qui vérifie la signature est celle de la boutique de la transaction.
        Settings::enterShop((int) ($transaction['id_shop'] ?? 0));

        if (!$this->gateway->verifyNotification($payload, (string) $transaction['environment'])) {
            $this->logger->warning(self::CHANNEL, 'Signature invalide, notification rejetée', [], $reference);

            return [403, 'invalid signature'];
        }

        $id = (int) $transaction['id_comnpay_transaction'];
        $result = isset($payload[HostedPage::IPN_RESULT]) ? strtoupper((string) $payload[HostedPage::IPN_RESULT]) : '';

        if ($result !== HostedPage::RESULT_OK) {
            if ($this->transactions->markRefused($id)) {
                $this->logger->info(self::CHANNEL, 'Paiement refusé', ['result' => $result], $reference);
            } else {
                $this->logger->info(self::CHANNEL, 'Refus ignoré : transaction déjà traitée', ['status' => $transaction['status']], $reference);
            }

            return [200, 'ok'];
        }

        if (isset($payload[HostedPage::IPN_AMOUNT])
            && !self::amountMatches((string) $transaction['type'], (float) $transaction['amount'], (float) $payload[HostedPage::IPN_AMOUNT])
        ) {
            $this->transactions->markError($id);
            $this->logger->error(self::CHANNEL, 'Montant notifié différent du montant attendu', [
                'attendu' => $transaction['amount'],
                'recu' => $payload[HostedPage::IPN_AMOUNT],
            ], $reference);
            if ($this->notifier !== null) {
                $this->notifier->alertMerchant('amount_mismatch', $transaction, [
                    'detail' => HostedPage::formatAmount((float) $payload[HostedPage::IPN_AMOUNT]) . ' ≠ ' . HostedPage::formatAmount((float) $transaction['amount']),
                ]);
            }

            return [400, 'amount mismatch'];
        }

        if (!$this->transactions->claimForProcessing($id)) {
            $current = $this->transactions->findByReference($reference);
            $status = $current ? (string) $current['status'] : '';

            if (in_array($status, [TransactionRepository::STATUS_PAID, TransactionRepository::STATUS_AUTHORIZED], true)) {
                $this->logger->info(self::CHANNEL, 'Notification rejouée : transaction déjà traitée, aucun effet', [], $reference);

                return [200, 'already processed'];
            }

            $this->logger->warning(self::CHANNEL, 'Notification non traitée : transaction dans l\'état ' . $status, [], $reference);

            return [409, 'transaction not processable'];
        }

        // Pré-autorisation : la carte est autorisée mais pas débitée, la commande attend l'encaissement.
        $authorizationOnly = $transaction['type'] === Settings::TYPE_PREAUTHORIZATION;

        try {
            if ($authorizationOnly) {
                $stateId = $this->authorizedStateId;
            } else {
                // En 3 fois, seule la première échéance est débitée à ce stade.
                $stateId = $transaction['type'] === Settings::TYPE_THREE_TIMES ? $this->threeTimesStateId : $this->paidStateId;
            }
            $idOrder = $this->createOrder($transaction, $stateId);

            if ($authorizationOnly) {
                $this->transactions->markAuthorized($id, $idOrder);
                $this->logger->info(self::CHANNEL, 'Pré-autorisation acceptée, commande ' . $idOrder . ' en attente d\'encaissement', ['id_order' => $idOrder], $reference);
                if ($this->notifier !== null) {
                    $this->notifier->preauthorizationAccepted($transaction, $idOrder);
                }
            } else {
                $this->transactions->markPaid($id, $idOrder);
                $this->logger->info(self::CHANNEL, 'Paiement accepté, commande ' . $idOrder, ['id_order' => $idOrder], $reference);
            }

            return [200, 'ok'];
        } catch (\Throwable $e) {
            $this->transactions->release($id);
            $this->logger->error(self::CHANNEL, 'Échec de création de la commande : ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ], $reference);
            if ($this->notifier !== null) {
                $this->notifier->alertMerchant('order_creation_failed', $transaction, ['detail' => $e->getMessage()]);
            }

            return [500, 'order creation failed'];
        }
    }

    /**
     * @param array<string, mixed> $transaction
     */
    /**
     * Le montant notifié correspond-il à la transaction ?
     *
     * Pour un débit ou une pré-autorisation, ComNpay notifie le montant de la commande.
     * Pour un paiement en 3 fois, il notifie le montant de la première échéance, seule débitée
     * à ce moment : le tiers de la commande, à l'arrondi près (57,44 € donnent 19,14 €).
     */
    public static function amountMatches(string $type, float $expected, float $notified): bool
    {
        $expectedCents = (int) round($expected * 100);
        $notifiedCents = (int) round($notified * 100);

        if ($notifiedCents === $expectedCents) {
            return true;
        }

        return $type === Settings::TYPE_THREE_TIMES && abs($notifiedCents * 3 - $expectedCents) <= 3;
    }

    private function createOrder(array $transaction, int $stateId): int
    {
        $idCart = (int) $transaction['id_cart'];

        // Une commande existe déjà pour ce panier (autre tentative, traitement interrompu) : on ne la recrée pas.
        $existing = (int) \Order::getIdByCartId($idCart);
        if ($existing > 0) {
            return $existing;
        }

        $cart = new \Cart($idCart);
        if (!\Validate::isLoadedObject($cart)) {
            throw new \RuntimeException('Panier ' . $idCart . ' introuvable');
        }

        $customer = new \Customer((int) $cart->id_customer);
        if (!\Validate::isLoadedObject($customer)) {
            throw new \RuntimeException('Client du panier ' . $idCart . ' introuvable');
        }

        // La notification arrive sans session : on reconstruit le contexte attendu par validateOrder.
        $context = \Context::getContext();
        $context->cart = $cart;
        $context->customer = $customer;
        $context->currency = new \Currency((int) $cart->id_currency);
        $context->language = new \Language((int) $cart->id_lang);

        $this->module->validateOrder(
            $idCart,
            $stateId,
            (float) $transaction['amount'],
            $this->module->displayName,
            null,
            // Même numéro que « Transaction number » dans le back-office ComNpay.
            ['transaction_id' => (string) $transaction['reference']],
            (int) $cart->id_currency,
            false,
            $customer->secure_key,
            // La commande appartient à la boutique du panier, quelle que soit celle qui traite le paiement.
            new \Shop((int) $cart->id_shop)
        );

        $idOrder = (int) $this->module->currentOrder;
        if ($idOrder <= 0) {
            throw new \RuntimeException('validateOrder n\'a pas créé de commande pour le panier ' . $idCart);
        }

        return $idOrder;
    }
}
