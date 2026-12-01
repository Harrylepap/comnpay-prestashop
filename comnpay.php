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

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/autoload.php';

use Afone\Comnpay\Config\Settings;
use Afone\Comnpay\Gateway\ApiClient;
use Afone\Comnpay\Gateway\HostedPage;
use Afone\Comnpay\Gateway\RestClient;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\InstallmentRepository;
use Afone\Comnpay\Repository\RefundRepository;
use Afone\Comnpay\Repository\TransactionRepository;
use Afone\Comnpay\Service\CaptureService;
use Afone\Comnpay\Service\InstallmentService;
use Afone\Comnpay\Service\IpnProcessor;
use Afone\Comnpay\Service\Notifier;
use Afone\Comnpay\Service\ReconciliationService;
use Afone\Comnpay\Service\RefundService;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

class Comnpay extends PaymentModule
{
    /** Noms des onglets et des états de commande, par langue ; l'anglais sert de repli. */
    public const TAB_NAMES = [
        'AdminComnpayDashboard' => ['fr' => 'Tableau de bord ComNpay', 'en' => 'ComNpay dashboard'],
        'AdminComnpayTransactions' => ['fr' => 'Transactions ComNpay', 'en' => 'ComNpay transactions'],
        'AdminComnpayLogs' => ['fr' => 'Journaux ComNpay', 'en' => 'ComNpay logs'],
    ];
    public const ORDER_STATE_NAMES = [
        Settings::KEY_OS_AUTHORIZED => [
            'fr' => 'Paiement autorisé, à encaisser (ComNpay)',
            'en' => 'Payment authorised, to be captured (ComNpay)',
        ],
        Settings::KEY_OS_THREE_TIMES => [
            'fr' => 'Payé en 3 fois, échéances en cours (ComNpay)',
            'en' => 'Paid in 3 instalments, instalments in progress (ComNpay)',
        ],
    ];

    public const HOOKS = ['paymentOptions', 'displayPaymentReturn', 'displayAdminOrderMainBottom', 'actionOrderSlipAdd'];

    /** Doublure de l'API ComNpay, posée par les tests automatisés uniquement. */
    public $apiClientOverride;

    /** Service d'e-mails de remplacement, posé par les tests automatisés pour ne rien envoyer. */
    public $notifierOverride;

    /** @var Settings|null */
    private $settings;

    /** @var Logger|null */
    private $logger;

    public function __construct()
    {
        $this->name = 'comnpay';
        $this->tab = 'payments_gateways';
        $this->version = '0.7.7';
        $this->author = 'Bako Harry Rakotondratompo';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.99.99'];
        $this->controllers = ['redirect', 'ipn', 'return', 'cron'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->tabs = [
            [
                'class_name' => 'AdminComnpayDashboard',
                'name' => self::TAB_NAMES['AdminComnpayDashboard'],
                'parent_class_name' => 'AdminParentPayment',
                'visible' => true,
            ],
            [
                'class_name' => 'AdminComnpayTransactions',
                'name' => self::TAB_NAMES['AdminComnpayTransactions'],
                'parent_class_name' => 'AdminParentPayment',
                'visible' => true,
            ],
            [
                'class_name' => 'AdminComnpayLogs',
                'name' => self::TAB_NAMES['AdminComnpayLogs'],
                'parent_class_name' => 'AdminParentPayment',
                'visible' => true,
            ],
        ];

        parent::__construct();

        $this->displayName = $this->l('ComNpay');
        $this->description = $this->l('Card payment with ComNpay (Afone Paiement).');
        $this->confirmUninstall = $this->l('Uninstall ComNpay? The history of transactions and logs is kept in the database.');
    }

    public function install()
    {
        return parent::install()
            && $this->installSchemaAndDefaults()
            && $this->registerHook(self::HOOKS);
    }

    /**
     * Crée les tables manquantes et les réglages absents. Sans effet sur l'existant :
     * sert à l'installation comme aux mises à jour.
     */
    public function installSchemaAndDefaults(): bool
    {
        foreach (require __DIR__ . '/sql/install.php' as $query) {
            if (!Db::getInstance()->execute($query)) {
                return false;
            }
        }

        // Les valeurs déjà présentes (réinstallation) ne sont pas écrasées.
        foreach (Settings::defaults() as $key => $value) {
            if (Configuration::get($key) === false && !Configuration::updateValue($key, $value)) {
                return false;
            }
        }

        // Pré-autorisation : rien n'est encore encaissé. 3 fois : la commande est due et facturable.
        return $this->installLocalizedTitles()
            && $this->installOrderState(Settings::KEY_OS_AUTHORIZED, '#34209E', false)
            && $this->installOrderState(Settings::KEY_OS_THREE_TIMES, '#3498D8', true);
    }

    /**
     * Donne aux libellés du paiement une valeur dans chaque langue de la boutique, sans écraser l'existant.
     */
    private function installLocalizedTitles(): bool
    {
        $titles = [Settings::KEY_TITLE => Settings::DEFAULT_TITLES, Settings::KEY_P3F_TITLE => Settings::DEFAULT_THREE_TIMES_TITLES];

        foreach ($titles as $key => $defaults) {
            $values = [];
            $missing = false;
            foreach (Language::getLanguages(false) as $language) {
                $idLang = (int) $language['id_lang'];
                $current = trim((string) Configuration::get($key, $idLang));
                $missing = $missing || $current === '';
                $values[$idLang] = $current !== '' ? $current : Settings::localized($defaults, $idLang);
            }
            if ($missing && !Configuration::updateValue($key, $values)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Met les noms des onglets et des états de commande du module dans la langue de chaque boutique.
     * Sert aux mises à jour : les installations antérieures n'avaient que des noms français.
     */
    public function refreshLocalizedNames(): bool
    {
        $ok = true;
        $languages = Language::getLanguages(false);

        foreach (self::TAB_NAMES as $className => $names) {
            $tab = new Tab((int) Tab::getIdFromClassName($className));
            if (!Validate::isLoadedObject($tab)) {
                continue;
            }
            foreach ($languages as $language) {
                $tab->name[(int) $language['id_lang']] = Settings::localized($names, (int) $language['id_lang']);
            }
            $ok = $tab->update() && $ok;
        }

        foreach (self::ORDER_STATE_NAMES as $configurationKey => $names) {
            $state = new OrderState((int) Configuration::get($configurationKey));
            // Un état que le commerçant a remplacé par un état d'un autre module n'est pas renommé.
            if (!Validate::isLoadedObject($state) || $state->module_name !== $this->name) {
                continue;
            }
            foreach ($languages as $language) {
                $state->name[(int) $language['id_lang']] = Settings::localized($names, (int) $language['id_lang']);
            }
            $ok = $state->update() && $ok;
        }

        return $ok;
    }

    /**
     * Libellés traduits des motifs de remboursement.
     *
     * @return array<string, string>
     */
    public function refundReasonLabels(bool $withAutomatic = false): array
    {
        $labels = [
            'customer_request' => $this->l('Customer request'),
            'return' => $this->l('Returned goods'),
            'cancelled' => $this->l('Cancelled order'),
            'duplicate' => $this->l('Duplicate payment'),
            'wrong_amount' => $this->l('Wrong amount'),
            'goodwill' => $this->l('Goodwill gesture'),
            'fraud' => $this->l('Suspected fraud'),
            RefundService::REASON_OTHER => $this->l('Other (please specify)'),
        ];

        if ($withAutomatic) {
            $labels[RefundService::REASON_ORDER_SLIP] = $this->l('PrestaShop credit slip');
            $labels['external'] = $this->l('Entered in the ComNpay back office');
        }

        return $labels;
    }

    /**
     * Crée un état de commande propre au module, s'il n'existe pas déjà.
     */
    private function installOrderState(string $configurationKey, string $color, bool $paid): bool
    {
        if (Validate::isLoadedObject(new OrderState((int) Configuration::get($configurationKey)))) {
            return true;
        }

        $state = new OrderState();
        $state->module_name = $this->name;
        $state->color = $color;
        $state->logable = $paid;
        $state->paid = $paid;
        $state->invoice = $paid;
        $state->pdf_invoice = $paid;
        $state->send_email = false;
        $state->hidden = false;
        $state->delivery = false;
        $state->shipped = false;
        $state->unremovable = false;
        foreach (Language::getLanguages(false) as $language) {
            $state->name[(int) $language['id_lang']] = Settings::localized(self::ORDER_STATE_NAMES[$configurationKey], (int) $language['id_lang']);
        }

        return $state->add() && Configuration::updateValue($configurationKey, (int) $state->id);
    }

    public function uninstall()
    {
        // Tables et configuration sont conservées : une réinstallation retrouve l'historique et les réglages.
        return parent::uninstall();
    }

    public function settings(): Settings
    {
        return $this->settings ?: $this->settings = new Settings();
    }

    public function logger(): Logger
    {
        return $this->logger ?: $this->logger = new Logger($this->settings()->logLevel(), $this->settings()->logRetentionDays());
    }

    public function gateway(): HostedPage
    {
        return new HostedPage($this->settings());
    }

    public function transactions(): TransactionRepository
    {
        return new TransactionRepository();
    }

    public function refunds(): RefundRepository
    {
        return new RefundRepository();
    }

    public function notifier(): Notifier
    {
        return $this->notifierOverride ?: new Notifier($this->settings(), $this->logger());
    }

    public function apiClient(): ApiClient
    {
        return $this->apiClientOverride ?: new RestClient($this->settings());
    }

    public function refundService(): RefundService
    {
        return (new RefundService($this->apiClient(), $this->refunds(), $this->logger(), $this->settings()->refundedStateId(), $this->installments()))
            ->setNotifier($this->notifier());
    }

    public function captureService(): CaptureService
    {
        return new CaptureService($this->apiClient(), $this->transactions(), $this->logger(), $this->settings()->paidStateId());
    }

    public function reconciliation(): ReconciliationService
    {
        return (new ReconciliationService(
            $this->apiClient(),
            $this->gateway(),
            $this->ipnProcessor(),
            $this->transactions(),
            $this->refunds(),
            $this->logger(),
            $this->installmentService()
        ))->setNotifier($this->notifier());
    }

    public function installments(): InstallmentRepository
    {
        return new InstallmentRepository();
    }

    public function installmentService(): InstallmentService
    {
        return (new InstallmentService(
            $this->apiClient(),
            $this->installments(),
            $this->transactions(),
            $this->logger(),
            $this->settings()->threeTimesStateId(),
            $this->settings()->paidStateId()
        ))->setNotifier($this->notifier());
    }

    /**
     * Vérifie auprès de ComNpay les paiements restés sans notification.
     *
     * @return array<string, int> nombre de transactions par résultat
     */
    public function reconcileUnanswered(int $minAgeSeconds = 600, int $limit = 50): array
    {
        $counts = [];
        $service = $this->reconciliation();
        foreach ($this->transactions()->findUnanswered($minAgeSeconds, 7 * 86400, $limit) as $transaction) {
            $outcome = $service->reconcile($transaction);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        // Échéances des paiements en 3 fois arrivées à leur date.
        $installments = $this->installmentService()->syncDue($limit);
        if ($installments > 0) {
            $counts['installments'] = $installments;
        }

        // Pré-autorisations closes dans l'espace marchand ComNpay : au plus une vérification par heure
        // et par dossier, sauf vérification demandée à la main.
        $capture = $this->captureService();
        foreach ($this->transactions()->findAuthorized($minAgeSeconds > 0 ? 3600 : 0, $limit) as $transaction) {
            $outcome = $capture->syncWithGateway($transaction);
            if ($outcome === CaptureService::SYNC_CAPTURED || $outcome === CaptureService::SYNC_CANCELLED) {
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            }
        }

        $alerts = $this->alertStalePreauthorizations($limit);
        if ($alerts > 0) {
            $counts['preauth_alerts'] = $alerts;
        }

        return $counts;
    }

    /**
     * Signale au commerçant les pré-autorisations qui attendent depuis trop longtemps : une
     * autorisation expire, et la carte ne peut alors plus être débitée. Une alerte par commande.
     *
     * @return int nombre d'alertes envoyées
     */
    public function alertStalePreauthorizations(int $limit = 50): int
    {
        $days = $this->settings()->preauthorizationAlertDays();
        if ($days <= 0) {
            return 0;
        }

        $sent = 0;
        $notifier = $this->notifier();
        $capture = $this->captureService();
        foreach ($this->transactions()->findAuthorizedOlderThan($days * 86400, $limit) as $transaction) {
            if ($notifier->alreadyAlerted('preauthorization_pending', $transaction)) {
                continue;
            }
            // Dernière vérification avant d'alerter : le dossier a pu être clos chez ComNpay entre-temps.
            if ($capture->syncWithGateway($transaction) !== CaptureService::SYNC_OPEN) {
                continue;
            }
            $age = (int) floor((time() - (int) strtotime((string) $transaction['date_add'])) / 86400);
            if ($notifier->alertMerchant('preauthorization_pending', $transaction, ['detail' => $age])) {
                ++$sent;
            }
        }

        return $sent;
    }

    /**
     * Dit pourquoi cet employé ne peut pas rembourser (ou encaisser) ce montant ; null s'il le peut.
     */
    public function moneyActionDenial(Employee $employee, float $amount = 0.0): ?string
    {
        if ((int) $employee->id_profile === (int) _PS_ADMIN_PROFILE_) {
            return null;
        }

        $profiles = $this->settings()->refundProfiles();
        if ($profiles && !in_array((int) $employee->id_profile, $profiles, true)) {
            return 'Votre profil n\'est pas autorisé à effectuer cette opération.';
        }

        $ceiling = $this->settings()->refundCeiling();
        if ($ceiling > 0 && $amount > $ceiling + 0.001) {
            return sprintf('Le montant dépasse le plafond autorisé pour votre profil (%s).', number_format($ceiling, 2, ',', ' '));
        }

        return null;
    }

    public function cronUrl(): string
    {
        return $this->context->link->getModuleLink($this->name, 'cron', ['token' => $this->settings()->cronToken()], true);
    }

    /** URL de notification transmise à ComNpay. */
    public function ipnUrl(): string
    {
        $url = $this->context->link->getModuleLink($this->name, 'ipn', [], true);

        // En homologation, une adresse publique peut remplacer le domaine de la boutique.
        $base = $this->settings()->ipnPublicBaseUrl();
        if ($base === '') {
            return $url;
        }

        $query = (string) parse_url($url, PHP_URL_QUERY);

        return $base . (string) parse_url($url, PHP_URL_PATH) . ($query !== '' ? '?' . $query : '');
    }

    public function ipnProcessor(): IpnProcessor
    {
        return (new IpnProcessor(
            $this,
            $this->gateway(),
            $this->transactions(),
            $this->logger(),
            $this->settings()->paidStateId(),
            $this->settings()->authorizedStateId(),
            $this->settings()->threeTimesStateId()
        ))->setNotifier($this->notifier());
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active || !$this->settings()->isConfigured() || !$this->supportsCurrency($params['cart'])) {
            return [];
        }

        $settings = $this->settings();
        $this->context->smarty->assign('comnpay_preauthorization', $settings->captureMode() === Settings::TYPE_PREAUTHORIZATION);

        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($settings->title())
            ->setAction($this->context->link->getModuleLink($this->name, 'redirect', [], true))
            ->setAdditionalInformation($this->fetch('module:comnpay/views/templates/hook/payment_option.tpl'));
        $options = [$option];

        if ($settings->offersThreeTimes((float) $params['cart']->getOrderTotal(true, Cart::BOTH))) {
            $threeTimes = new PaymentOption();
            $threeTimes->setModuleName($this->name)
                ->setCallToActionText($settings->threeTimesTitle())
                ->setAction($this->context->link->getModuleLink($this->name, 'redirect', ['mode' => 'p3f'], true))
                ->setAdditionalInformation($this->fetch('module:comnpay/views/templates/hook/payment_option_p3f.tpl'));
            $options[] = $threeTimes;
        }

        return $options;
    }

    /**
     * Remboursement natif PrestaShop (avoir) : si le réglage est actif, le même montant est
     * remboursé au client par ComNpay. PrestaShop gère l'avoir et la remise en stock.
     */
    public function hookActionOrderSlipAdd($params)
    {
        $order = $params['order'] ?? null;
        if (!$this->settings()->refundsOnOrderSlip() || !Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return;
        }

        $slip = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'order_slip` WHERE `id_order` = ' . (int) $order->id . ' ORDER BY `id_order_slip` DESC',
            false
        );
        $transaction = $this->transactions()->findPaidByOrder((int) $order->id);
        if (!$slip || $transaction === null) {
            return;
        }

        $reference = (string) $transaction['reference'];
        $cancelForm = Tools::getValue('cancel_product');
        if (is_array($cancelForm) && !empty($cancelForm['voucher'])) {
            // Le marchand dédommage par un bon de réduction : pas de recrédit sur la carte en plus.
            $this->logger()->info('refund', 'Avoir avec bon de réduction : pas de remboursement ComNpay', ['avoir' => (int) $slip['id_order_slip']], $reference);

            return;
        }

        $amount = round((float) $slip['total_products_tax_incl'] + (float) $slip['total_shipping_tax_incl'], 2);
        $employee = $this->context->employee;
        $denial = Validate::isLoadedObject($employee) ? $this->moneyActionDenial($employee, $amount) : 'Employé inconnu.';

        if ($denial !== null) {
            [$ok, $message] = [false, $denial];
        } else {
            [$ok, $message] = $this->refundService()->refund(
                $transaction,
                $amount,
                (int) $employee->id,
                'slip-' . (int) $slip['id_order_slip'],
                RefundService::REASON_ORDER_SLIP,
                'Avoir n° ' . (int) $slip['id_order_slip']
            );
        }

        if (!$ok) {
            $this->logger()->error('refund', 'Avoir créé mais remboursement ComNpay non effectué : ' . $message, ['avoir' => (int) $slip['id_order_slip'], 'montant' => $amount], $reference);
            $this->notifier()->alertMerchant('slip_refund_failed', $transaction, [
                'amount' => number_format($amount, 2, ',', ' ') . ' ' . $transaction['currency'],
                'detail' => $message,
            ], (string) (int) $slip['id_order_slip']);
        }
        $this->flash($ok ? 'success' : 'error', $ok
            ? sprintf($this->l('ComNpay: %s refunded to the customer.'), number_format($amount, 2, ',', ' ') . ' ' . $transaction['currency'])
            : $this->l('ComNpay: the credit slip was created but the customer was NOT refunded.') . ' ' . $message);
    }

    /** Message affiché en haut de la page du back-office qui suit (pages Symfony). */
    private function flash(string $type, string $message): void
    {
        try {
            PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance()->get('session')->getFlashBag()->add($type, $message);
        } catch (Throwable $e) {
            // Sans session Symfony (appel hors back-office), le journal du module fait foi.
        }
    }

    public function hookDisplayPaymentReturn($params)
    {
        if (!$this->active || empty($params['order']) || $params['order']->module !== $this->name) {
            return '';
        }

        $this->context->smarty->assign('comnpay_order_reference', $params['order']->reference);

        return $this->fetch('module:comnpay/views/templates/hook/payment_return.tpl');
    }

    public function hookDisplayAdminOrderMainBottom($params)
    {
        $order = new Order((int) $params['id_order']);
        if (!Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }

        $refundService = $this->refundService();
        $denial = $this->moneyActionDenial($this->context->employee);
        $transactions = $this->transactions()->findByCart((int) $order->id_cart);
        foreach ($transactions as &$transaction) {
            $id = (int) $transaction['id_comnpay_transaction'];
            $transaction['refunds'] = $this->refunds()->findByTransaction($id);
            $transaction['refunded'] = $this->refunds()->refundedAmount($id);
            $transaction['refundable'] = $refundService->refundableAmount($transaction);
            $transaction['debited'] = $refundService->debitedAmount($transaction);
            $transaction['installments'] = $this->installments()->findByTransaction($id);
        }
        unset($transaction);

        // Résultat de la dernière action, transmis par le contrôleur dans l'URL de retour.
        $notice = (string) Tools::getValue('comnpay_refund');

        $this->context->smarty->assign([
            'comnpay_transactions' => $transactions,
            'comnpay_logs_url' => $this->context->link->getAdminLink('AdminComnpayLogs'),
            'comnpay_refund_action' => $this->context->link->getAdminLink('AdminComnpayTransactions'),
            // Clé à usage unique : soumettre deux fois le même formulaire ne rembourse qu'une fois.
            'comnpay_request_key' => bin2hex(random_bytes(16)),
            'comnpay_reasons' => $this->refundReasonLabels(),
            'comnpay_reason_labels' => $this->refundReasonLabels(true),
            'comnpay_can_act' => $denial === null,
            'comnpay_refund_ceiling' => (int) $this->context->employee->id_profile === (int) _PS_ADMIN_PROFILE_ ? 0.0 : $this->settings()->refundCeiling(),
            'comnpay_reason_other' => RefundService::REASON_OTHER,
            'comnpay_order_reference' => $order->reference,
            'comnpay_customer' => $this->customerLabel((int) $order->id_customer),
            'comnpay_locale' => str_replace('_', '-', (string) $this->context->language->locale),
            'comnpay_refund_notice' => in_array($notice, ['ok', 'ko', 'resolved', 'captured', 'cancelled', 'denied'], true) ? $notice : '',
        ]);

        return $this->display(__FILE__, 'views/templates/hook/admin_order.tpl');
    }

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submitComnpayConfig')) {
            $errors = $this->saveConfiguration();
            $output .= $errors
                ? $this->displayError($errors)
                : $this->displayConfirmation($this->l('Settings saved.'));
        }

        $settings = $this->settings();
        if (!$settings->isConfigured()) {
            $output .= $this->displayWarning(sprintf(
                $this->l('The terminal number and the secret key of the "%s" environment are not set: the payment method is not offered to customers.'),
                $settings->environment()
            ));
        }

        $euro = new Currency((int) Currency::getIdByIsoCode(Settings::CURRENCY));
        if (!Validate::isLoadedObject($euro) || !$euro->active || $euro->deleted) {
            $output .= $this->displayWarning($this->l('ComNpay only takes payments in euros. No active currency of this shop is the euro: the payment method is not offered to customers.'));
        }

        if ($settings->simulatesIpn($settings->environment())) {
            $output .= $this->displayWarning($this->l('Notification (IPN) simulation is on: in the test environment, orders are validated when the customer returns, without confirmation from ComNpay.'));
        }

        if ($settings->ipnPublicBaseUrl() !== '') {
            $output .= $this->displayWarning(sprintf(
                $this->l('A public notification URL is set: in the test environment, ComNpay is asked to notify %s instead of the shop domain.'),
                $settings->ipnPublicBaseUrl()
            ));
        }

        $this->context->smarty->assign([
            'comnpay_ipn_url' => $this->ipnUrl(),
            'comnpay_cron_url' => $this->cronUrl(),
            'comnpay_dashboard_url' => $this->context->link->getAdminLink('AdminComnpayDashboard'),
            'comnpay_transactions_url' => $this->context->link->getAdminLink('AdminComnpayTransactions'),
            'comnpay_logs_url' => $this->context->link->getAdminLink('AdminComnpayLogs'),
            'comnpay_environment' => $settings->environment(),
        ]);
        $output .= $this->display(__FILE__, 'views/templates/admin/configure.tpl');

        return $output . $this->renderConfigurationForm();
    }

    /**
     * @return string[] erreurs de validation (vide si la configuration a été enregistrée)
     */
    private function saveConfiguration(): array
    {
        $errors = [];

        $env = (string) Tools::getValue(Settings::KEY_ENV);
        if (!in_array($env, Settings::environments(), true)) {
            $errors[] = $this->l('Invalid environment.');
        }

        $level = (string) Tools::getValue(Settings::KEY_LOG_LEVEL);
        if (!isset(Logger::LEVELS[$level])) {
            $errors[] = $this->l('Invalid logging level.');
        }

        $retention = Tools::getValue(Settings::KEY_LOG_RETENTION);
        if (!Validate::isUnsignedInt($retention)) {
            $errors[] = $this->l('The log retention period must be a positive number of days.');
        }

        $urls = [Settings::KEY_URL_HOMOLOGATION, Settings::KEY_URL_PRODUCTION, Settings::KEY_API_URL_HOMOLOGATION, Settings::KEY_API_URL_PRODUCTION];
        foreach ($urls as $key) {
            $url = trim((string) Tools::getValue($key));
            if ($url !== '' && !Validate::isAbsoluteUrl($url)) {
                $errors[] = $this->l('One of the URLs entered is invalid.');
            }
        }

        $ipnPublicUrl = Settings::normalizePublicBaseUrl((string) Tools::getValue(Settings::KEY_IPN_PUBLIC_URL));
        if ($ipnPublicUrl === null) {
            $errors[] = $this->l('The public notification URL must start with https:// and contain only a domain, for example https://example.trycloudflare.com.');
        }

        if (!Validate::isLoadedObject(new OrderState((int) Tools::getValue(Settings::KEY_OS_PAID)))) {
            $errors[] = $this->l('Invalid order status.');
        }

        $refundedState = (int) Tools::getValue(Settings::KEY_OS_REFUNDED);
        if ($refundedState !== 0 && !Validate::isLoadedObject(new OrderState($refundedState))) {
            $errors[] = $this->l('Invalid order status after refund.');
        }

        $authorizedState = (int) Tools::getValue(Settings::KEY_OS_AUTHORIZED);
        if (!Validate::isLoadedObject(new OrderState($authorizedState))) {
            $errors[] = $this->l('Invalid order status for pre-authorisations.');
        }

        $threeTimesState = (int) Tools::getValue(Settings::KEY_OS_THREE_TIMES);
        if (!Validate::isLoadedObject(new OrderState($threeTimesState))) {
            $errors[] = $this->l('Invalid order status for 3-instalment payment.');
        }

        $amounts = [];
        foreach ([Settings::KEY_P3F_MIN, Settings::KEY_P3F_MAX, Settings::KEY_REFUND_MAX] as $key) {
            $value = str_replace([' ', ','], ['', '.'], (string) Tools::getValue($key, '0'));
            if ($value !== '' && (!is_numeric($value) || (float) $value < 0)) {
                $errors[] = $this->l('One of the amounts entered is invalid.');
            }
            $amounts[$key] = (float) $value;
        }

        if ($amounts[Settings::KEY_P3F_MIN] < Settings::THREE_TIMES_FLOOR) {
            $errors[] = sprintf($this->l('The minimum cart for 3-instalment payment cannot be lower than €%d: ComNpay refuses smaller amounts.'), Settings::THREE_TIMES_FLOOR);
        }

        $alertEmail = trim((string) Tools::getValue(Settings::KEY_ALERT_EMAIL));
        if ($alertEmail !== '' && !Validate::isEmail($alertEmail)) {
            $errors[] = $this->l('Invalid alert address.');
        }

        $preauthAlertDays = trim((string) Tools::getValue(Settings::KEY_PREAUTH_ALERT_DAYS));
        if (!ctype_digit($preauthAlertDays) || (int) $preauthAlertDays > 60) {
            $errors[] = $this->l('The delay before the pre-authorisation alert must be a number of days between 0 and 60.');
        }

        $captureMode = (string) Tools::getValue(Settings::KEY_CAPTURE_MODE);
        if (!in_array($captureMode, [Settings::TYPE_DEBIT, Settings::TYPE_PREAUTHORIZATION], true)) {
            $errors[] = $this->l('Invalid capture mode.');
        }

        if ($errors) {
            return $errors;
        }

        Configuration::updateValue(Settings::KEY_OS_REFUNDED, $refundedState);
        Configuration::updateValue(Settings::KEY_OS_AUTHORIZED, $authorizedState);
        Configuration::updateValue(Settings::KEY_OS_THREE_TIMES, $threeTimesState);
        Configuration::updateValue(Settings::KEY_CAPTURE_MODE, $captureMode);
        Configuration::updateValue(Settings::KEY_ALERT_EMAIL, $alertEmail);
        Configuration::updateValue(Settings::KEY_PREAUTH_ALERT_DAYS, (int) $preauthAlertDays);
        Configuration::updateValue(Settings::KEY_ALERTS_ENABLED, (int) (bool) Tools::getValue(Settings::KEY_ALERTS_ENABLED));
        Configuration::updateValue(Settings::KEY_CUSTOMER_EMAILS, (int) (bool) Tools::getValue(Settings::KEY_CUSTOMER_EMAILS));
        Configuration::updateValue(Settings::KEY_P3F_ENABLED, (int) (bool) Tools::getValue(Settings::KEY_P3F_ENABLED));
        Configuration::updateValue(Settings::KEY_SEND_CUSTOMER_DATA, (int) (bool) Tools::getValue(Settings::KEY_SEND_CUSTOMER_DATA));
        Configuration::updateValue(Settings::KEY_REFUND_ON_SLIP, (int) (bool) Tools::getValue(Settings::KEY_REFUND_ON_SLIP));
        Configuration::updateValue(Settings::KEY_REFUND_PROFILES, implode(',', array_filter(array_map('intval', (array) Tools::getValue(Settings::KEY_REFUND_PROFILES, [])))));
        foreach ($amounts as $key => $value) {
            Configuration::updateValue($key, $value);
        }

        Configuration::updateValue(Settings::KEY_ENV, $env);
        // Libellés du paiement : une valeur par langue ; une valeur vide revient au libellé par défaut.
        foreach ([Settings::KEY_TITLE, Settings::KEY_P3F_TITLE] as $key) {
            $labels = [];
            foreach (Language::getLanguages(false) as $language) {
                $labels[(int) $language['id_lang']] = trim((string) Tools::getValue($key . '_' . (int) $language['id_lang']));
            }
            Configuration::updateValue($key, $labels);
        }
        Configuration::updateValue(Settings::KEY_TPE_HOMOLOGATION, trim((string) Tools::getValue(Settings::KEY_TPE_HOMOLOGATION)));
        Configuration::updateValue(Settings::KEY_TPE_PRODUCTION, trim((string) Tools::getValue(Settings::KEY_TPE_PRODUCTION)));
        Configuration::updateValue(Settings::KEY_OS_PAID, (int) Tools::getValue(Settings::KEY_OS_PAID));
        // La simulation n'existe qu'en homologation : passer en production la désactive.
        Configuration::updateValue(
            Settings::KEY_SIMULATE_IPN,
            (int) ($env === Settings::ENV_HOMOLOGATION && Tools::getValue(Settings::KEY_SIMULATE_IPN))
        );
        Configuration::updateValue(Settings::KEY_IPN_PUBLIC_URL, (string) $ipnPublicUrl);
        Configuration::updateValue(Settings::KEY_LOG_LEVEL, $level);
        Configuration::updateValue(Settings::KEY_LOG_RETENTION, (int) $retention);

        foreach ($urls as $key) {
            Configuration::updateValue($key, trim((string) Tools::getValue($key)));
        }

        // Un champ clé secrète laissé vide conserve la clé déjà enregistrée.
        $secretsChanged = [];
        foreach ([Settings::KEY_SECRET_HOMOLOGATION, Settings::KEY_SECRET_PRODUCTION] as $key) {
            $secret = (string) Tools::getValue($key);
            if ($secret !== '') {
                Configuration::updateValue($key, $secret);
                $secretsChanged[] = $key;
            }
        }

        $this->settings = null;
        $this->logger = null;
        $this->logger()->info('config', 'Configuration modifiée', [
            'employe' => (int) $this->context->employee->id,
            'environnement' => $env,
            // Nom sans « secret » ni « key » : sinon le journal masquerait ce compteur.
            'nb_cles_modifiees' => count($secretsChanged),
        ]);

        return [];
    }

    private function renderConfigurationForm(): string
    {
        $secretHint = $this->l('Leave empty to keep the saved key.');
        $urlHint = $this->l('Change only if instructed by Afone Paiement. Empty = default URL.');

        $yesNo = function (string $id) {
            return [
                ['id' => $id . '_on', 'value' => 1, 'label' => $this->l('Yes')],
                ['id' => $id . '_off', 'value' => 0, 'label' => $this->l('No')],
            ];
        };
        $orderStates = OrderState::getOrderStates((int) $this->context->language->id);

        $forms = [
            ['form' => [
                'legend' => ['title' => $this->l('General'), 'icon' => 'icon-cogs'],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Active environment'),
                        'name' => Settings::KEY_ENV,
                        'options' => [
                            'query' => [
                                ['id' => Settings::ENV_HOMOLOGATION, 'name' => $this->l('Test (homologation)')],
                                ['id' => Settings::ENV_PRODUCTION, 'name' => $this->l('Production')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Label shown to the customer'),
                        'name' => Settings::KEY_TITLE,
                        'lang' => true,
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status of a paid order'),
                        'name' => Settings::KEY_OS_PAID,
                        'options' => [
                            'query' => $orderStates,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                ],
                'submit' => ['title' => $this->l('Save')],
            ]],
            ['form' => [
                'legend' => ['title' => $this->l('Payment types'), 'icon' => 'icon-credit-card'],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Capture mode'),
                        'name' => Settings::KEY_CAPTURE_MODE,
                        'desc' => $this->l('With pre-authorisation, the card is only authorised when the order is placed: you then capture (or cancel) from the order page.'),
                        'options' => [
                            'query' => [
                                ['id' => Settings::TYPE_DEBIT, 'name' => $this->l('Immediate debit')],
                                ['id' => Settings::TYPE_PREAUTHORIZATION, 'name' => $this->l('Pre-authorisation, manual capture')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status of a pre-authorised order'),
                        'name' => Settings::KEY_OS_AUTHORIZED,
                        'options' => ['query' => $orderStates, 'id' => 'id_order_state', 'name' => 'name'],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Offer 3-instalment payment'),
                        'name' => Settings::KEY_P3F_ENABLED,
                        'is_bool' => true,
                        'desc' => $this->l('3-instalment payment must be enabled on your ComNpay contract.'),
                        'values' => $yesNo('comnpay_p3f'),
                    ],
                    ['type' => 'text', 'label' => $this->l('Label of the 3-instalment payment'), 'name' => Settings::KEY_P3F_TITLE, 'lang' => true],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status of an order paid in 3 instalments'),
                        'name' => Settings::KEY_OS_THREE_TIMES,
                        'desc' => $this->l('Applied while instalments are still due. The order moves to the paid status when the last instalment is charged.'),
                        'options' => ['query' => $orderStates, 'id' => 'id_order_state', 'name' => 'name'],
                    ],
                    ['type' => 'text', 'label' => $this->l('Minimum cart for 3 instalments'), 'name' => Settings::KEY_P3F_MIN, 'class' => 'fixed-width-md', 'desc' => $this->l('At least 50: ComNpay refuses 3-instalment payments below €50.')],
                    ['type' => 'text', 'label' => $this->l('Maximum cart for 3 instalments'), 'name' => Settings::KEY_P3F_MAX, 'class' => 'fixed-width-md', 'desc' => $this->l('0 = no maximum.')],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Send customer data to ComNpay'),
                        'name' => Settings::KEY_SEND_CUSTOMER_DATA,
                        'is_bool' => true,
                        'desc' => $this->l('Name, e-mail, addresses and account age. They ease 3-D Secure authentication, pre-fill the 3-instalment payment page and let ComNpay e-mail the customer about an unfinished payment.'),
                        'values' => $yesNo('comnpay_customer_data'),
                    ],
                ],
                'submit' => ['title' => $this->l('Save')],
            ]],
            ['form' => [
                'legend' => ['title' => $this->l('Refunds and captures'), 'icon' => 'icon-undo'],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Status of a fully refunded order'),
                        'name' => Settings::KEY_OS_REFUNDED,
                        'desc' => $this->l('Applied when the total of ComNpay refunds reaches the amount paid.'),
                        'options' => [
                            'query' => array_merge([['id_order_state' => 0, 'name' => $this->l('Do not change the status')]], $orderStates),
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Refund via ComNpay when refunding in PrestaShop'),
                        'name' => Settings::KEY_REFUND_ON_SLIP,
                        'is_bool' => true,
                        'desc' => $this->l('When you create a credit slip (partial refund or product return) on an order paid with ComNpay, the amount of the credit slip is credited back to the customer\'s card. No effect if the credit slip is turned into a voucher.'),
                        'values' => $yesNo('comnpay_refund_slip'),
                    ],
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'label' => $this->l('Profiles allowed to refund and capture'),
                        'name' => Settings::KEY_REFUND_PROFILES . '[]',
                        'desc' => $this->l('No selection = every profile with access to ComNpay transactions. The SuperAdmin is always allowed.'),
                        'options' => [
                            'query' => Profile::getProfiles((int) $this->context->language->id),
                            'id' => 'id_profile',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Alert for an uncaptured pre-authorisation after'),
                        'name' => Settings::KEY_PREAUTH_ALERT_DAYS,
                        'class' => 'fixed-width-md',
                        'suffix' => $this->l('days'),
                        'desc' => $this->l('A pre-authorisation expires after a few days: beyond that, the card can no longer be charged. An e-mail alert is sent once for each order still waiting after this delay. 0 = no alert. Requires the scheduled task and the e-mail alerts.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Ceiling per refund'),
                        'name' => Settings::KEY_REFUND_MAX,
                        'class' => 'fixed-width-md',
                        'desc' => $this->l('0 = no ceiling. The SuperAdmin is never capped.'),
                    ],
                ],
                'submit' => ['title' => $this->l('Save')],
            ]],
            ['form' => [
                'legend' => ['title' => $this->l('E-mails'), 'icon' => 'icon-envelope'],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Alert the merchant by e-mail'),
                        'name' => Settings::KEY_ALERTS_ENABLED,
                        'is_bool' => true,
                        'desc' => $this->l('Refused instalment of a 3-instalment payment, payment with an unexpected amount, payment accepted without an order, refund to be checked, credit slip not refunded. Each alert is sent only once.'),
                        'values' => $yesNo('comnpay_alerts'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Alert address'),
                        'name' => Settings::KEY_ALERT_EMAIL,
                        'desc' => $this->l('Empty = shop e-mail address.'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Inform the customer by e-mail'),
                        'name' => Settings::KEY_CUSTOMER_EMAILS,
                        'is_bool' => true,
                        'desc' => $this->l('Pre-authorisation: the card is authorised and will be charged on shipping. 3-instalment payment: dates and amounts of the instalments. These messages come in addition to the PrestaShop order confirmation.'),
                        'values' => $yesNo('comnpay_customer_emails'),
                    ],
                ],
                'submit' => ['title' => $this->l('Save')],
            ]],
            ['form' => [
                'legend' => ['title' => $this->l('Test'), 'icon' => 'icon-flask'],
                'input' => [
                    ['type' => 'text', 'label' => $this->l('Terminal number'), 'name' => Settings::KEY_TPE_HOMOLOGATION],
                    ['type' => 'password', 'label' => $this->l('Secret key'), 'name' => Settings::KEY_SECRET_HOMOLOGATION, 'desc' => $secretHint],
                    ['type' => 'text', 'label' => $this->l('Payment page URL'), 'name' => Settings::KEY_URL_HOMOLOGATION, 'desc' => $urlHint],
                    ['type' => 'text', 'label' => $this->l('API URL (refunds)'), 'name' => Settings::KEY_API_URL_HOMOLOGATION, 'desc' => $urlHint],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Simulate the notification (IPN)'),
                        'name' => Settings::KEY_SIMULATE_IPN,
                        'is_bool' => true,
                        'desc' => $this->l('Test environment only, and only if the check with ComNpay returns nothing: when the customer returns, the module validates the order itself. Automatically disabled in production. Do not enable on a shop open to the public: a customer could get an order without paying.'),
                        'values' => [
                            ['id' => 'comnpay_simulate_ipn_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => 'comnpay_simulate_ipn_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Public notification URL (IPN)'),
                        'name' => Settings::KEY_IPN_PUBLIC_URL,
                        'desc' => $this->l('Test environment only, ignored in production. To be filled in when ComNpay cannot reach the domain of this shop, for example on a local machine opened through a tunnel: https://example.trycloudflare.com. The module then gives this address to ComNpay for its notifications. Leave empty otherwise.'),
                    ],
                ],
                'submit' => ['title' => $this->l('Save')],
            ]],
            ['form' => [
                'legend' => ['title' => $this->l('Production'), 'icon' => 'icon-lock'],
                'input' => [
                    ['type' => 'text', 'label' => $this->l('Terminal number'), 'name' => Settings::KEY_TPE_PRODUCTION],
                    ['type' => 'password', 'label' => $this->l('Secret key'), 'name' => Settings::KEY_SECRET_PRODUCTION, 'desc' => $secretHint],
                    ['type' => 'text', 'label' => $this->l('Payment page URL'), 'name' => Settings::KEY_URL_PRODUCTION, 'desc' => $urlHint],
                    ['type' => 'text', 'label' => $this->l('API URL (refunds)'), 'name' => Settings::KEY_API_URL_PRODUCTION, 'desc' => $urlHint],
                ],
                'submit' => ['title' => $this->l('Save')],
            ]],
            ['form' => [
                'legend' => ['title' => $this->l('Logging'), 'icon' => 'icon-list'],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Minimum level'),
                        'name' => Settings::KEY_LOG_LEVEL,
                        'options' => [
                            'query' => array_map(static function ($level) {
                                return ['id' => $level, 'name' => $level];
                            }, array_keys(Logger::LEVELS)),
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Retention (days)'),
                        'name' => Settings::KEY_LOG_RETENTION,
                        'desc' => $this->l('0 = keep forever.'),
                    ],
                ],
                'submit' => ['title' => $this->l('Save')],
            ]],
        ];

        $values = [];
        foreach (array_keys(Settings::defaults()) as $key) {
            $values[$key] = Tools::getValue($key, Configuration::get($key));
        }
        unset($values[Settings::KEY_CRON_TOKEN]);

        $defaultLanguage = (int) Configuration::get('PS_LANG_DEFAULT');
        $languages = Language::getLanguages(false);
        foreach ($languages as &$language) {
            $idLang = (int) $language['id_lang'];
            $language['is_default'] = (int) ($idLang === $defaultLanguage);
            $values[Settings::KEY_TITLE][$idLang] = Tools::getValue(Settings::KEY_TITLE . '_' . $idLang, $this->settings()->title($idLang));
            $values[Settings::KEY_P3F_TITLE][$idLang] = Tools::getValue(Settings::KEY_P3F_TITLE . '_' . $idLang, $this->settings()->threeTimesTitle($idLang));
        }
        unset($language);
        // Cet état est créé à l'installation : il n'a pas de valeur par défaut dans Settings::defaults().
        $values[Settings::KEY_OS_AUTHORIZED] = (int) Tools::getValue(Settings::KEY_OS_AUTHORIZED, $this->settings()->authorizedStateId());
        $values[Settings::KEY_OS_THREE_TIMES] = (int) Tools::getValue(Settings::KEY_OS_THREE_TIMES, $this->settings()->threeTimesStateId());
        $values[Settings::KEY_REFUND_PROFILES . '[]'] = Tools::getValue(Settings::KEY_REFUND_PROFILES, $this->settings()->refundProfiles());
        // Les clés secrètes ne sont jamais renvoyées au navigateur.
        $values[Settings::KEY_SECRET_HOMOLOGATION] = '';
        $values[Settings::KEY_SECRET_PRODUCTION] = '';

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->languages = $languages;
        $helper->default_form_language = $defaultLanguage;
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->submit_action = 'submitComnpayConfig';
        $helper->show_toolbar = false;
        $helper->tpl_vars = ['fields_value' => $values];

        return $helper->generateForm($forms);
    }

    /**
     * @return array{name: string, email: string}
     */
    private function customerLabel(int $idCustomer): array
    {
        $customer = new Customer($idCustomer);

        return Validate::isLoadedObject($customer)
            ? ['name' => trim($customer->firstname . ' ' . $customer->lastname), 'email' => (string) $customer->email]
            : ['name' => '', 'email' => ''];
    }

    /**
     * Le panier peut-il être payé par ComNpay ? Il doit être en euros, seule devise que ComNpay
     * encaisse, et cette devise doit être autorisée pour le module dans PrestaShop.
     */
    public function supportsCurrency(Cart $cart): bool
    {
        $cartCurrency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($cartCurrency) || !Settings::supportsCurrencyIso((string) $cartCurrency->iso_code)) {
            return false;
        }

        $currencies = $this->getCurrency((int) $cart->id_currency);
        if (!is_array($currencies)) {
            return false;
        }

        foreach ($currencies as $currency) {
            if ((int) $currency['id_currency'] === (int) $cart->id_currency) {
                return true;
            }
        }

        return false;
    }
}
