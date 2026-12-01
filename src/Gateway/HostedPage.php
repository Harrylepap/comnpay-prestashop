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

use Afone\Comnpay\Config\Settings;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Protocole de la page de paiement hébergée ComNpay (https://docs.comnpay.com/psp.html) :
 * champs du formulaire de redirection et lecture de la notification IPN.
 *
 * Tout ce qui dépend du protocole est ici et dans Signer.
 * - Formulaire : noms de champs de la documentation. Vérifié en homologation le 30/11/2026 :
 *   la page accepte ces champs, les types D, PA et P3F, et refuse une signature fausse.
 * - IPN : vérifiée en homologation le 27/11/2026 sur un paiement accepté ; elle porte, dans cet
 *   ordre, idTpe, idTransaction, montant (décimal, ex. "19.12"), result (OK / KO), [data], sec.
 */
final class HostedPage
{
    // Champs de la notification IPN.
    public const IPN_REFERENCE = 'idTransaction';
    public const IPN_RESULT = 'result';
    public const IPN_TPE = 'idTpe';
    public const IPN_AMOUNT = 'montant';

    public const RESULT_OK = 'OK';
    public const RESULT_KO = 'KO';

    /** Champs facultatifs transmis en JSON encodé en base64 (données client pour le 3-D Secure v2). */
    public const JSON_FIELDS = ['customer', 'cardholderAccount', 'caddy'];

    private const LANGUAGES = ['fr', 'en', 'es', 'de', 'it', 'nl', 'pt'];

    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public static function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /**
     * Champs du formulaire POST envoyé à ComNpay, signature incluse.
     *
     * @param array<string, array<string, scalar>> $jsonData données facultatives indexées par JSON_FIELDS
     *
     * @return array<string, string>
     */
    public function buildFields(
        string $environment,
        string $type,
        string $reference,
        float $amount,
        string $currencyIso,
        string $languageIso,
        string $label,
        string $urlOk,
        string $urlNok,
        string $urlIpn,
        array $jsonData = []
    ): array {
        $languageIso = strtolower($languageIso);

        $fields = [
            'amount' => self::formatAmount($amount),
            'serialNumber' => $this->settings->tpeId($environment),
            'transactionId' => $reference,
            // Sert à ComNpay pour relancer le client par e-mail si la transaction n'aboutit pas.
            'commandId' => $reference,
            'currency' => strtoupper($currencyIso),
            'lang' => in_array($languageIso, self::LANGUAGES, true) ? $languageIso : 'fr',
            'productName' => $label,
            'urlOK' => $urlOk,
            'urlNOK' => $urlNok,
            'urlIPN' => $urlIpn,
            'transactionType' => $type,
        ];

        foreach (self::JSON_FIELDS as $name) {
            if (!empty($jsonData[$name])) {
                $fields[$name] = base64_encode(json_encode($jsonData[$name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }

        $fields[Signer::FIELD_SIGNATURE] = Signer::sign($fields, $this->settings->secretKey($environment));

        return $fields;
    }

    /**
     * Fabrique une notification identique à celle que ComNpay envoie (mêmes champs, même ordre,
     * même signature). Sert à rejouer dans le traitement normal un résultat vérifié auprès de
     * l'API ComNpay (rattrapage) ou, en homologation seulement, un résultat simulé.
     *
     * @return array<string, string>
     */
    public function buildNotification(string $environment, string $reference, float $amount, bool $accepted): array
    {
        $payload = [
            self::IPN_TPE => $this->settings->tpeId($environment),
            self::IPN_REFERENCE => $reference,
            self::IPN_AMOUNT => self::formatAmount($amount),
            self::IPN_RESULT => $accepted ? self::RESULT_OK : self::RESULT_KO,
        ];

        $payload[Signer::FIELD_SIGNATURE] = strtoupper(Signer::sign($payload, $this->settings->secretKey($environment)));

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function verifyNotification(array $payload, string $environment): bool
    {
        return Signer::verify($payload, $this->settings->secretKey($environment));
    }
}
