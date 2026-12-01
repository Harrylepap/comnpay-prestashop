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

namespace Afone\Comnpay\Config;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Accès typé à la configuration du module (table ps_configuration).
 */
final class Settings
{
    public const ENV_HOMOLOGATION = 'homologation';
    public const ENV_PRODUCTION = 'production';

    public const KEY_ENV = 'COMNPAY_ENV';
    public const KEY_TITLE = 'COMNPAY_TITLE';
    public const KEY_TPE_HOMOLOGATION = 'COMNPAY_TPE_HOMOLOGATION';
    public const KEY_SECRET_HOMOLOGATION = 'COMNPAY_SECRET_HOMOLOGATION';
    public const KEY_URL_HOMOLOGATION = 'COMNPAY_URL_HOMOLOGATION';
    public const KEY_TPE_PRODUCTION = 'COMNPAY_TPE_PRODUCTION';
    public const KEY_SECRET_PRODUCTION = 'COMNPAY_SECRET_PRODUCTION';
    public const KEY_URL_PRODUCTION = 'COMNPAY_URL_PRODUCTION';
    public const KEY_OS_PAID = 'COMNPAY_OS_PAID';
    public const KEY_LOG_LEVEL = 'COMNPAY_LOG_LEVEL';
    public const KEY_LOG_RETENTION = 'COMNPAY_LOG_RETENTION_DAYS';
    public const KEY_SIMULATE_IPN = 'COMNPAY_SIMULATE_IPN';
    public const KEY_IPN_PUBLIC_URL = 'COMNPAY_IPN_PUBLIC_URL';
    public const KEY_API_URL_HOMOLOGATION = 'COMNPAY_API_URL_HOMOLOGATION';
    public const KEY_API_URL_PRODUCTION = 'COMNPAY_API_URL_PRODUCTION';
    public const KEY_OS_REFUNDED = 'COMNPAY_OS_REFUNDED';
    public const KEY_OS_AUTHORIZED = 'COMNPAY_OS_AUTHORIZED';
    public const KEY_OS_THREE_TIMES = 'COMNPAY_OS_THREE_TIMES';
    public const KEY_CAPTURE_MODE = 'COMNPAY_CAPTURE_MODE';
    public const KEY_P3F_ENABLED = 'COMNPAY_P3F_ENABLED';
    public const KEY_P3F_TITLE = 'COMNPAY_P3F_TITLE';
    public const KEY_P3F_MIN = 'COMNPAY_P3F_MIN';
    public const KEY_P3F_MAX = 'COMNPAY_P3F_MAX';
    public const KEY_SEND_CUSTOMER_DATA = 'COMNPAY_SEND_CUSTOMER_DATA';
    public const KEY_REFUND_PROFILES = 'COMNPAY_REFUND_PROFILES';
    public const KEY_REFUND_MAX = 'COMNPAY_REFUND_MAX';
    public const KEY_REFUND_ON_SLIP = 'COMNPAY_REFUND_ON_SLIP';
    public const KEY_CRON_TOKEN = 'COMNPAY_CRON_TOKEN';
    public const KEY_ALERTS_ENABLED = 'COMNPAY_ALERTS_ENABLED';
    public const KEY_ALERT_EMAIL = 'COMNPAY_ALERT_EMAIL';
    public const KEY_PREAUTH_ALERT_DAYS = 'COMNPAY_PREAUTH_ALERT_DAYS';
    public const KEY_CUSTOMER_EMAILS = 'COMNPAY_CUSTOMER_EMAILS';

    /** Libellés par défaut des moyens de paiement, par langue ; l'anglais sert de repli. */
    public const DEFAULT_TITLES = [
        'fr' => 'Payer par carte bancaire',
        'en' => 'Pay by card',
    ];
    public const DEFAULT_THREE_TIMES_TITLES = [
        'fr' => 'Payer en 3 fois par carte bancaire',
        'en' => 'Pay in 3 instalments by card',
    ];

    public const TYPE_DEBIT = 'D';
    public const TYPE_PREAUTHORIZATION = 'PA';
    public const TYPE_THREE_TIMES = 'P3F';

    /**
     * Place PrestaShop dans la boutique d'une transaction avant de la traiter.
     *
     * En multiboutique, chaque boutique peut avoir son terminal et sa clé. Or une transaction
     * n'est pas toujours traitée depuis sa boutique : la tâche planifiée et le back-office
     * tournent dans une autre, ou dans « toutes les boutiques ». Sans ce changement de contexte,
     * les identifiants lus seraient ceux de la mauvaise boutique.
     *
     * Sans effet sur une boutique unique.
     */
    public static function enterShop(int $idShop): void
    {
        if ($idShop <= 0 || !\Shop::isFeatureActive()) {
            return;
        }
        if (\Shop::getContext() === \Shop::CONTEXT_SHOP && (int) \Shop::getContextShopID() === $idShop) {
            return;
        }

        $shop = new \Shop($idShop);
        if (!\Validate::isLoadedObject($shop)) {
            return;
        }
        \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
        \Context::getContext()->shop = $shop;
    }

    /** ComNpay n'encaisse qu'en euros : le module ne se propose pour aucune autre devise. */
    public const CURRENCY = 'EUR';

    public static function supportsCurrencyIso(string $isoCode): bool
    {
        return strtoupper(trim($isoCode)) === self::CURRENCY;
    }

    /**
     * Montant en dessous duquel ComNpay refuse un paiement en 3 fois (« Montant invalide »).
     * Constaté sur la page d'homologation le 30/11/2026 : refus à 49,99 €, accepté à 50,00 €.
     */
    public const THREE_TIMES_FLOOR = 50.0;

    public const DEFAULT_API_URL_HOMOLOGATION = 'https://secure-homologation.comnpay.com:60000';
    public const DEFAULT_API_URL_PRODUCTION = 'https://secure.comnpay.com:60000';

    public const DEFAULT_URL_HOMOLOGATION = 'https://secure-homologation.comnpay.com';
    public const DEFAULT_URL_PRODUCTION = 'https://secure.comnpay.com';

    /**
     * @return array<string, string|int>
     */
    public static function defaults(): array
    {
        return [
            self::KEY_ENV => self::ENV_HOMOLOGATION,
            self::KEY_TPE_HOMOLOGATION => '',
            self::KEY_SECRET_HOMOLOGATION => '',
            self::KEY_URL_HOMOLOGATION => self::DEFAULT_URL_HOMOLOGATION,
            self::KEY_TPE_PRODUCTION => '',
            self::KEY_SECRET_PRODUCTION => '',
            self::KEY_URL_PRODUCTION => self::DEFAULT_URL_PRODUCTION,
            self::KEY_OS_PAID => (int) \Configuration::get('PS_OS_PAYMENT'),
            self::KEY_LOG_LEVEL => 'info',
            self::KEY_LOG_RETENTION => 90,
            self::KEY_SIMULATE_IPN => 0,
            self::KEY_IPN_PUBLIC_URL => '',
            self::KEY_API_URL_HOMOLOGATION => self::DEFAULT_API_URL_HOMOLOGATION,
            self::KEY_API_URL_PRODUCTION => self::DEFAULT_API_URL_PRODUCTION,
            self::KEY_OS_REFUNDED => (int) \Configuration::get('PS_OS_REFUND'),
            self::KEY_CAPTURE_MODE => self::TYPE_DEBIT,
            self::KEY_P3F_ENABLED => 0,
            self::KEY_P3F_MIN => 100,
            self::KEY_P3F_MAX => 0,
            self::KEY_SEND_CUSTOMER_DATA => 1,
            self::KEY_REFUND_PROFILES => '',
            self::KEY_REFUND_MAX => 0,
            self::KEY_REFUND_ON_SLIP => 0,
            self::KEY_CRON_TOKEN => bin2hex(random_bytes(16)),
            self::KEY_ALERTS_ENABLED => 1,
            self::KEY_ALERT_EMAIL => '',
            self::KEY_PREAUTH_ALERT_DAYS => 5,
            self::KEY_CUSTOMER_EMAILS => 1,
        ];
    }

    /**
     * @return string[]
     */
    public static function environments(): array
    {
        return [self::ENV_HOMOLOGATION, self::ENV_PRODUCTION];
    }

    public function environment(): string
    {
        $env = (string) \Configuration::get(self::KEY_ENV);

        return in_array($env, self::environments(), true) ? $env : self::ENV_HOMOLOGATION;
    }

    public function tpeId(?string $env = null): string
    {
        return trim((string) \Configuration::get($this->isProduction($env) ? self::KEY_TPE_PRODUCTION : self::KEY_TPE_HOMOLOGATION));
    }

    public function secretKey(?string $env = null): string
    {
        return (string) \Configuration::get($this->isProduction($env) ? self::KEY_SECRET_PRODUCTION : self::KEY_SECRET_HOMOLOGATION);
    }

    public function gatewayUrl(?string $env = null): string
    {
        $production = $this->isProduction($env);
        $url = trim((string) \Configuration::get($production ? self::KEY_URL_PRODUCTION : self::KEY_URL_HOMOLOGATION));

        if ($url === '') {
            $url = $production ? self::DEFAULT_URL_PRODUCTION : self::DEFAULT_URL_HOMOLOGATION;
        }

        return $url;
    }

    /** Adresse de l'API REST marchande (remboursements), sans barre oblique finale. */
    public function apiUrl(?string $env = null): string
    {
        $production = $this->isProduction($env);
        $url = trim((string) \Configuration::get($production ? self::KEY_API_URL_PRODUCTION : self::KEY_API_URL_HOMOLOGATION));

        if ($url === '') {
            $url = $production ? self::DEFAULT_API_URL_PRODUCTION : self::DEFAULT_API_URL_HOMOLOGATION;
        }

        return rtrim($url, '/');
    }

    /** État donné à la commande une fois le paiement intégralement remboursé ; 0 = ne pas changer l'état. */
    public function refundedStateId(): int
    {
        return max(0, (int) \Configuration::get(self::KEY_OS_REFUNDED));
    }

    public function isConfigured(?string $env = null): bool
    {
        return $this->tpeId($env) !== '' && $this->secretKey($env) !== '';
    }

    /**
     * Choisit dans un tableau indexé par code de langue le texte de cette langue, à défaut l'anglais.
     *
     * @param array<string, string> $byIso
     */
    public static function localized(array $byIso, int $idLang): string
    {
        $iso = strtolower((string) \Language::getIsoById($idLang));

        return $byIso[$iso] ?? $byIso['en'];
    }

    /** Libellé du paiement affiché au client, dans la langue demandée (par défaut celle du contexte). */
    public function title(?int $idLang = null): string
    {
        return $this->label(self::KEY_TITLE, self::DEFAULT_TITLES, $idLang);
    }

    /**
     * @param array<string, string> $defaults
     */
    private function label(string $key, array $defaults, ?int $idLang): string
    {
        $idLang = $idLang ?: (int) \Context::getContext()->language->id;
        $value = trim((string) \Configuration::get($key, $idLang));

        return $value !== '' ? $value : self::localized($defaults, $idLang);
    }

    public function paidStateId(): int
    {
        $id = (int) \Configuration::get(self::KEY_OS_PAID);

        return $id > 0 ? $id : (int) \Configuration::get('PS_OS_PAYMENT');
    }

    public function logLevel(): string
    {
        return (string) \Configuration::get(self::KEY_LOG_LEVEL) ?: 'info';
    }

    public function logRetentionDays(): int
    {
        return max(0, (int) \Configuration::get(self::KEY_LOG_RETENTION));
    }

    /**
     * Simulation de l'IPN au retour du client, pour développer sans être joignable par ComNpay.
     * Ne vaut que pour une transaction d'homologation : jamais vrai en production, quel que soit le réglage.
     */
    public function simulatesIpn(string $transactionEnvironment): bool
    {
        return $transactionEnvironment === self::ENV_HOMOLOGATION
            && $this->environment() === self::ENV_HOMOLOGATION
            && (bool) \Configuration::get(self::KEY_SIMULATE_IPN);
    }

    /**
     * Adresse publique à annoncer à ComNpay pour ses notifications, à la place du domaine de la
     * boutique. Sert à développer sur un poste que ComNpay ne peut pas joindre, derrière un tunnel.
     * Ne vaut qu'en homologation : toujours vide en production, quel que soit le réglage.
     */
    public function ipnPublicBaseUrl(): string
    {
        if ($this->environment() !== self::ENV_HOMOLOGATION) {
            return '';
        }

        return (string) self::normalizePublicBaseUrl((string) \Configuration::get(self::KEY_IPN_PUBLIC_URL));
    }

    /**
     * Ramène une saisie à « https://domaine » ou « https://domaine:port ».
     * Renvoie une chaîne vide pour une saisie vide, et null pour une saisie invalide :
     * seul un domaine en HTTPS est accepté, sans chemin, identifiants ni paramètres.
     */
    public static function normalizePublicBaseUrl(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $parts = parse_url($value);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        if (trim($parts['path'] ?? '', '/') !== '') {
            return null;
        }

        return 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
    }

    /** Type de la transaction pour le paiement standard : débit immédiat ou pré-autorisation. */
    public function captureMode(): string
    {
        return \Configuration::get(self::KEY_CAPTURE_MODE) === self::TYPE_PREAUTHORIZATION ? self::TYPE_PREAUTHORIZATION : self::TYPE_DEBIT;
    }

    /** Le paiement en 3 fois est proposé pour ce montant de panier. */
    public function offersThreeTimes(float $amount): bool
    {
        $min = max(self::THREE_TIMES_FLOOR, (float) \Configuration::get(self::KEY_P3F_MIN));
        $max = (float) \Configuration::get(self::KEY_P3F_MAX);

        return (bool) \Configuration::get(self::KEY_P3F_ENABLED) && $amount >= $min && ($max <= 0 || $amount <= $max);
    }

    public function threeTimesTitle(?int $idLang = null): string
    {
        return $this->label(self::KEY_P3F_TITLE, self::DEFAULT_THREE_TIMES_TITLES, $idLang);
    }

    public function sendsCustomerData(): bool
    {
        return (bool) \Configuration::get(self::KEY_SEND_CUSTOMER_DATA);
    }

    /** État de la commande dont le paiement est autorisé mais pas encore encaissé (pré-autorisation). */
    public function authorizedStateId(): int
    {
        $id = (int) \Configuration::get(self::KEY_OS_AUTHORIZED);

        return $id > 0 ? $id : $this->paidStateId();
    }

    /** État de la commande payée en 3 fois tant que toutes les échéances ne sont pas débitées. */
    public function threeTimesStateId(): int
    {
        $id = (int) \Configuration::get(self::KEY_OS_THREE_TIMES);

        return $id > 0 ? $id : $this->paidStateId();
    }

    /**
     * Profils d'employés autorisés à rembourser et à encaisser ; liste vide = tous ceux qui ont accès à l'écran.
     *
     * @return int[]
     */
    public function refundProfiles(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) \Configuration::get(self::KEY_REFUND_PROFILES)))));
    }

    /** Montant maximal d'un remboursement pour un employé non administrateur ; 0 = pas de plafond. */
    public function refundCeiling(): float
    {
        return max(0.0, (float) \Configuration::get(self::KEY_REFUND_MAX));
    }

    public function refundsOnOrderSlip(): bool
    {
        return (bool) \Configuration::get(self::KEY_REFUND_ON_SLIP);
    }

    public function alertsEnabled(): bool
    {
        return (bool) \Configuration::get(self::KEY_ALERTS_ENABLED);
    }

    /** Nombre de jours après lequel une pré-autorisation ni encaissée ni annulée est signalée ; 0 = jamais. */
    public function preauthorizationAlertDays(): int
    {
        return max(0, (int) \Configuration::get(self::KEY_PREAUTH_ALERT_DAYS));
    }

    /** Destinataire des alertes : l'adresse réglée dans le module, sinon celle de la boutique. */
    public function alertEmail(): string
    {
        $email = trim((string) \Configuration::get(self::KEY_ALERT_EMAIL));

        return $email !== '' ? $email : trim((string) \Configuration::get('PS_SHOP_EMAIL'));
    }

    public function customerEmailsEnabled(): bool
    {
        return (bool) \Configuration::get(self::KEY_CUSTOMER_EMAILS);
    }

    public function cronToken(): string
    {
        return (string) \Configuration::get(self::KEY_CRON_TOKEN);
    }

    private function isProduction(?string $env): bool
    {
        return ($env ?? $this->environment()) === self::ENV_PRODUCTION;
    }
}
