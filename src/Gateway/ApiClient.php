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

namespace Afone\Comnpay\Gateway;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Opérations de l'API marchande ComNpay utilisées par le module.
 * L'interface permet aux tests de remplacer l'API réelle par une doublure.
 *
 * Toutes les réponses portent au moins :
 *  - outcome : RestClient::OUTCOME_* (non envoyé, répondu, inconnu) ;
 *  - ok      : l'opération est faite (pour les recherches : la recherche a abouti) ;
 *  - code, message, raw.
 */
interface ApiClient
{
    /**
     * @return array{outcome: string, ok: bool, code: string, message: string, gateway_reference: ?string, raw: string}
     */
    public function refund(string $environment, string $reference, int $amountInCents): array;

    /**
     * Débits et crédits enregistrés par ComNpay pour une référence de transaction.
     *
     * @return array{outcome: string, ok: bool, code: string, message: string, rows: array<int, array<string, mixed>>, raw: string}
     */
    public function findPayments(string $environment, string $reference): array;

    /**
     * Dossiers de pré-autorisation pour une référence.
     *
     * @return array{outcome: string, ok: bool, code: string, message: string, rows: array<int, array<string, mixed>>, raw: string}
     */
    public function findPreauthorizations(string $environment, string $reference): array;

    /**
     * Dossiers de paiement en 3 fois pour une référence ; chaque ligne porte ses échéances (pnfTransactions).
     *
     * @return array{outcome: string, ok: bool, code: string, message: string, rows: array<int, array<string, mixed>>, raw: string}
     */
    public function findInstallmentFiles(string $environment, string $reference): array;

    /**
     * Clôture un dossier de pré-autorisation : encaisse le montant donné, ou annule le dossier si le montant est 0.
     *
     * @return array{outcome: string, ok: bool, code: string, message: string, gateway_reference: ?string, raw: string}
     */
    public function closePreauthorization(string $environment, string $fileNumber, string $reference, int $amountInCents): array;
}
