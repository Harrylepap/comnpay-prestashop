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
use Afone\Comnpay\Log\Logger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * E-mails du module : alertes au commerçant quand un paiement demande son attention,
 * et messages au client pour les situations que PrestaShop ne couvre pas (pré-autorisation,
 * échéancier du paiement en 3 fois).
 *
 * Chaque message n'est envoyé qu'une fois : une clé unique est enregistrée avant l'envoi.
 * Un échec d'envoi n'interrompt jamais un paiement ; il est seulement journalisé.
 */
final class Notifier
{
    private const CHANNEL = 'mail';

    /** Objets des messages, par langue ; l'anglais sert de repli. */
    private const SUBJECTS = [
        'alert' => [
            'fr' => '[ComNpay] %s',
            'en' => '[ComNpay] %s',
        ],
        'comnpay_preauthorization' => [
            'fr' => 'Votre commande %s : paiement autorisé',
            'en' => 'Your order %s: payment authorised',
        ],
        'comnpay_installments' => [
            'fr' => 'Votre commande %s : échéancier de votre paiement en 3 fois',
            'en' => 'Your order %s: your 3-instalment payment schedule',
        ],
    ];

    /** Titres et textes des alertes au commerçant, par langue. */
    private const ALERTS = [
        'installment_failed' => [
            'fr' => ['Échéance de paiement en 3 fois en échec', 'L\'échéance n° %term% (%amount%) n\'a pas pu être débitée. Réponse de la banque : %detail%. ComNpay peut la représenter ; la suite relève du recouvrement auprès du client.'],
            'en' => ['3-instalment payment: instalment failed', 'Instalment no. %term% (%amount%) could not be debited. Bank response: %detail%. ComNpay may present it again; otherwise the amount has to be recovered from the customer.'],
        ],
        'amount_mismatch' => [
            'fr' => ['Paiement d\'un montant inattendu', 'ComNpay a encaissé un montant différent de celui de la commande (%detail%). Aucune commande n\'a été créée : vérifiez ce paiement dans le back-office ComNpay et traitez-le à la main.'],
            'en' => ['Payment with an unexpected amount', 'ComNpay collected an amount that differs from the order amount (%detail%). No order was created: check this payment in the ComNpay back office and handle it manually.'],
        ],
        'order_creation_failed' => [
            'fr' => ['Paiement accepté mais commande non créée', 'Le client a payé (%amount%) mais PrestaShop n\'a pas pu créer la commande : %detail%. Le module réessaiera à la prochaine vérification ; si le problème persiste, créez la commande à la main.'],
            'en' => ['Payment accepted but order not created', 'The customer paid (%amount%) but PrestaShop could not create the order: %detail%. The module will retry at the next check; if the problem persists, create the order manually.'],
        ],
        'refund_unknown' => [
            'fr' => ['Remboursement à vérifier', 'ComNpay n\'a pas répondu clairement à une demande de remboursement de %amount%. Il a peut-être été effectué. Vérifiez dans le back-office ComNpay, puis indiquez le résultat sur la fiche commande.'],
            'en' => ['Refund to be checked', 'ComNpay did not answer clearly to a refund request of %amount%. It may have been carried out. Check in the ComNpay back office, then record the outcome on the order page.'],
        ],
        'preauthorization_pending' => [
            'fr' => ['Pré-autorisation en attente d\'encaissement', 'Cette commande est autorisée depuis %detail% jours (%amount%) et n\'a été ni encaissée ni annulée. Une pré-autorisation expire au bout de quelques jours : passé ce délai, la carte du client ne peut plus être débitée. Encaissez-la ou annulez-la depuis la fiche commande.'],
            'en' => ['Pre-authorisation waiting to be captured', 'This order has been authorised for %detail% days (%amount%) and has been neither captured nor cancelled. A pre-authorisation expires after a few days: beyond that, the customer\'s card can no longer be charged. Capture or cancel it from the order page.'],
        ],
        'slip_refund_failed' => [
            'fr' => ['Avoir créé mais client non remboursé', 'Un avoir de %amount% a été créé dans PrestaShop, mais ComNpay n\'a pas remboursé le client : %detail%. Remboursez-le depuis l\'encart ComNpay de la fiche commande.'],
            'en' => ['Credit slip created but customer not refunded', 'A credit slip of %amount% was created in PrestaShop, but ComNpay did not refund the customer: %detail%. Refund them from the ComNpay panel on the order page.'],
        ],
    ];

    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    /** @var callable|null envoi réel, remplaçable dans les tests */
    private $sender;

    /**
     * @param callable|null $sender fonction(int $idLang, string $template, string $subject, array $vars, string $to, ?string $toName): bool
     */
    public function __construct(Settings $settings, Logger $logger, ?callable $sender = null)
    {
        $this->settings = $settings;
        $this->logger = $logger;
        $this->sender = $sender;
    }

    /**
     * Alerte le commerçant. $key distingue deux alertes du même type sur la même transaction
     * (numéro d'échéance, identifiant de remboursement).
     *
     * @param array<string, mixed> $transaction
     * @param array<string, scalar> $details valeurs de %term%, %amount%, %detail%
     */
    public function alertMerchant(string $type, array $transaction, array $details = [], string $key = ''): bool
    {
        if (!isset(self::ALERTS[$type]) || !$this->settings->alertsEnabled()) {
            return false;
        }

        $reference = (string) $transaction['reference'];
        $to = $this->settings->alertEmail();
        if ($to === '' || !$this->claim('alert:' . $type . ':' . $reference . ':' . $key)) {
            return false;
        }

        $idLang = (int) \Configuration::get('PS_LANG_DEFAULT');
        [$title, $text] = $this->localized(self::ALERTS[$type], $idLang);
        $details += ['term' => '', 'amount' => self::amount($transaction), 'detail' => ''];
        foreach ($details as $name => $value) {
            $text = str_replace('%' . $name . '%', (string) $value, $text);
        }

        return $this->send($idLang, 'comnpay_alert', sprintf($this->localized(self::SUBJECTS['alert'], $idLang), $title), [
            '{alert_title}' => $title,
            '{alert_message}' => $text,
            '{transaction_reference}' => $reference,
            '{order_name}' => self::orderReference((int) ($transaction['id_order'] ?? 0)) ?: '-',
            '{amount}' => self::amount($transaction),
            '{environment}' => (string) $transaction['environment'],
        ], $to, null, $reference);
    }

    /**
     * Cette alerte est-elle déjà partie ? Permet d'éviter un travail inutile avant de la préparer.
     *
     * @param array<string, mixed> $transaction
     */
    public function alreadyAlerted(string $type, array $transaction, string $key = ''): bool
    {
        $alertKey = substr('alert:' . $type . ':' . $transaction['reference'] . ':' . $key, 0, 191);

        return (bool) \Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'comnpay_alert` WHERE `alert_key` = \'' . pSQL($alertKey) . '\'',
            false
        );
    }

    /**
     * Prévient le client que sa carte est autorisée mais pas encore débitée.
     *
     * @param array<string, mixed> $transaction
     */
    public function preauthorizationAccepted(array $transaction, int $idOrder): bool
    {
        return $this->toCustomer('comnpay_preauthorization', $transaction, $idOrder, []);
    }

    /**
     * Envoie au client l'échéancier de son paiement en 3 fois.
     *
     * @param array<string, mixed> $transaction
     * @param array<int, array<string, mixed>> $installments lignes de comnpay_installment
     */
    public function installmentSchedule(array $transaction, array $installments): bool
    {
        $html = '';
        $text = '';
        foreach ($installments as $row) {
            $date = $row['planned_date'] ? date('d/m/Y', strtotime((string) $row['planned_date'])) : '-';
            $amount = self::format((float) $row['amount'], (string) $transaction['currency']);
            $html .= '<tr><td style="padding:6px 12px;border-bottom:1px solid #e5e5e5;">' . (int) $row['term'] . '</td>'
                . '<td style="padding:6px 12px;border-bottom:1px solid #e5e5e5;">' . $date . '</td>'
                . '<td style="padding:6px 12px;border-bottom:1px solid #e5e5e5;text-align:right;">' . htmlspecialchars($amount, ENT_QUOTES, 'UTF-8') . '</td></tr>';
            $text .= (int) $row['term'] . '. ' . $date . ' : ' . $amount . "\n";
        }

        return $this->toCustomer('comnpay_installments', $transaction, (int) $transaction['id_order'], [
            '{schedule_html}' => $html,
            '{schedule_txt}' => $text,
        ]);
    }

    /**
     * @param array<string, mixed> $transaction
     * @param array<string, string> $vars
     */
    private function toCustomer(string $template, array $transaction, int $idOrder, array $vars): bool
    {
        if (!$this->settings->customerEmailsEnabled()) {
            return false;
        }

        $order = new \Order($idOrder);
        $customer = new \Customer((int) ($order->id_customer ?: $transaction['id_customer']));
        if (!\Validate::isLoadedObject($order) || !\Validate::isLoadedObject($customer) || !\Validate::isEmail($customer->email)) {
            return false;
        }

        $reference = (string) $transaction['reference'];
        if (!$this->claim('customer:' . $template . ':' . $reference)) {
            return false;
        }

        $idLang = (int) $order->id_lang;

        return $this->send($idLang, $template, sprintf($this->localized(self::SUBJECTS[$template], $idLang), $order->reference), $vars + [
            '{firstname}' => $customer->firstname,
            '{lastname}' => $customer->lastname,
            '{order_name}' => $order->reference,
            '{amount}' => self::amount($transaction),
        ], $customer->email, trim($customer->firstname . ' ' . $customer->lastname), $reference);
    }

    /**
     * Réserve l'envoi d'un message. Retourne false s'il a déjà été envoyé.
     */
    private function claim(string $key): bool
    {
        try {
            $db = \Db::getInstance();
            $db->insert('comnpay_alert', ['alert_key' => pSQL(substr($key, 0, 191)), 'date_add' => date('Y-m-d H:i:s')], false, true, \Db::INSERT_IGNORE);

            return $db->Affected_Rows() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param array<string, string> $vars
     */
    private function send(int $idLang, string $template, string $subject, array $vars, string $to, ?string $toName, string $reference): bool
    {
        try {
            $sent = $this->sender !== null
                ? (bool) call_user_func($this->sender, $idLang, $template, $subject, $vars, $to, $toName)
                : (bool) \Mail::Send(
                    $idLang,
                    $template,
                    $subject,
                    $vars,
                    $to,
                    $toName,
                    null,
                    null,
                    null,
                    null,
                    _PS_MODULE_DIR_ . 'comnpay/mails/',
                    false
                );
        } catch (\Throwable $e) {
            $sent = false;
            $this->logger->warning(self::CHANNEL, 'Envoi d\'e-mail en échec : ' . $e->getMessage(), ['modele' => $template], $reference);
        }

        if ($sent) {
            $this->logger->info(self::CHANNEL, 'E-mail envoyé : ' . $subject, ['modele' => $template], $reference);
        } else {
            $this->logger->warning(self::CHANNEL, 'E-mail non envoyé : ' . $subject, ['modele' => $template], $reference);
        }

        return $sent;
    }

    /**
     * @param array<string, mixed> $byLanguage
     *
     * @return mixed
     */
    private function localized(array $byLanguage, int $idLang)
    {
        $iso = strtolower((string) \Language::getIsoById($idLang));

        return $byLanguage[$iso] ?? $byLanguage['en'];
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private static function amount(array $transaction): string
    {
        return self::format((float) $transaction['amount'], (string) $transaction['currency']);
    }

    private static function format(float $amount, string $currency): string
    {
        return number_format($amount, 2, ',', ' ') . ' ' . $currency;
    }

    private static function orderReference(int $idOrder): string
    {
        return $idOrder > 0
            ? (string) \Db::getInstance()->getValue('SELECT `reference` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . $idOrder, false)
            : '';
    }
}
