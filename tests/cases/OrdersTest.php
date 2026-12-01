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

use Afone\Comnpay\Config\Settings;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\RefundRepository;
use Afone\Comnpay\Repository\TransactionRepository;
use Afone\Comnpay\Service\CaptureService;
use Afone\Comnpay\Service\CustomerDataBuilder;
use Afone\Comnpay\Service\ReconciliationService;
use Afone\Comnpay\Service\RefundService;

/**
 * Tests qui créent de vraies commandes PrestaShop (option --with-orders).
 * Les commandes restent dans la boutique : elles ne peuvent pas être supprimées proprement.
 */
function comnpay_test_cart(): Cart
{
    $db = Db::getInstance();
    $customer = new Customer((int) $db->getValue('SELECT `id_customer` FROM `' . _DB_PREFIX_ . 'customer` WHERE `is_guest` = 0 AND `active` = 1 ORDER BY `id_customer` DESC'));
    $idAddress = (int) Address::getFirstCustomerAddressId((int) $customer->id);
    if (!Validate::isLoadedObject($customer) || !$idAddress) {
        throw new TestFailure('Aucun client avec adresse dans la boutique de test');
    }

    $cart = new Cart();
    $cart->id_customer = (int) $customer->id;
    $cart->secure_key = $customer->secure_key;
    $cart->id_address_delivery = $idAddress;
    $cart->id_address_invoice = $idAddress;
    $cart->id_currency = (int) Configuration::get('PS_CURRENCY_DEFAULT');
    $cart->id_lang = (int) Configuration::get('PS_LANG_DEFAULT');
    $cart->id_shop = 1;
    $cart->id_shop_group = 1;
    $cart->add();

    $context = Context::getContext();
    $context->cart = $cart;
    $context->customer = $customer;
    $context->currency = new Currency((int) $cart->id_currency);

    $idProduct = (int) $db->getValue('SELECT `id_product` FROM `' . _DB_PREFIX_ . 'product` WHERE `active` = 1 ORDER BY `id_product`');
    $cart->updateQty(1, $idProduct, (int) Product::getDefaultAttribute($idProduct));

    return $cart;
}

/**
 * @return array<string, mixed> transaction en attente rattachée à un vrai panier
 */
function comnpay_test_cart_transaction(string $type = 'D'): array
{
    $cart = comnpay_test_cart();
    $repository = new TransactionRepository();
    $reference = T::ref();
    $repository->create(1, (int) $cart->id, (int) $cart->id_customer, $reference, Settings::ENV_HOMOLOGATION, (float) $cart->getOrderTotal(true, Cart::BOTH), 'EUR', $type);

    return $repository->findByReference($reference);
}

function comnpay_test_order_state(int $idOrder): int
{
    return (int) Db::getInstance()->getValue('SELECT `current_state` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . $idOrder, false);
}

T::test('[commande] devise : un panier qui n\'est pas en euros ne peut pas être payé par ComNpay', function () use ($module) {
    $cart = comnpay_test_cart();
    T::same('EUR', (new Currency((int) $cart->id_currency))->iso_code, 'la boutique de test est en euros');
    T::ok($module->supportsCurrency($cart), 'panier en euros accepté');

    // Un dollar autorisé pour le module dans PrestaShop : seul le contrôle du module doit l'écarter.
    $idDollar = (int) Currency::getIdByIsoCode('USD');
    $created = null;
    if (!$idDollar) {
        $created = new Currency();
        $created->iso_code = 'USD';
        $created->numeric_iso_code = '840';
        $created->precision = 2;
        $created->conversion_rate = 1.1;
        $created->active = 1;
        $created->name = array_fill_keys(Language::getIDs(false), 'Dollar');
        $created->symbol = array_fill_keys(Language::getIDs(false), '$');
        $created->add();
        $idDollar = (int) $created->id;
    }
    Db::getInstance()->insert('module_currency', ['id_module' => (int) $module->id, 'id_shop' => 1, 'id_currency' => $idDollar], false, true, Db::INSERT_IGNORE);

    try {
        T::ok($idDollar > 0, 'devise de test disponible');
        $allowed = array_column((array) $module->getCurrency($idDollar), 'id_currency');
        T::ok(in_array($idDollar, array_map('intval', $allowed), true), 'le dollar est bien autorisé pour le module côté PrestaShop');

        $cart->id_currency = $idDollar;
        T::ok(!$module->supportsCurrency($cart), 'panier en dollars refusé');
        T::same([], $module->hookPaymentOptions(['cart' => $cart]), 'aucun moyen de paiement ComNpay proposé');

        $cart->id_currency = 0;
        T::ok(!$module->supportsCurrency($cart), 'panier sans devise refusé');
    } finally {
        Db::getInstance()->delete('module_currency', '`id_module` = ' . (int) $module->id . ' AND `id_currency` = ' . (int) $idDollar . ($created ? '' : ' AND 0'));
        if ($created) {
            $created->delete();
        }
    }
});

T::test('[commande] notification acceptée : commande créée une seule fois', function () use ($module) {
    $transaction = comnpay_test_cart_transaction();
    $reference = $transaction['reference'];
    $payload = $module->gateway()->buildNotification(Settings::ENV_HOMOLOGATION, $reference, (float) $transaction['amount'], true);

    T::same([200, 'ok'], $module->ipnProcessor()->process($payload));
    $paid = $module->transactions()->findByReference($reference);
    T::same('paid', $paid['status']);
    T::ok((int) $paid['id_order'] > 0, 'commande rattachée');
    T::same($module->settings()->paidStateId(), comnpay_test_order_state((int) $paid['id_order']));
    T::same($reference, Db::getInstance()->getValue(
        'SELECT p.`transaction_id` FROM `' . _DB_PREFIX_ . 'order_payment` p INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`reference` = p.`order_reference` WHERE o.`id_order` = ' . (int) $paid['id_order'],
        false
    ), 'le n° de transaction ComNpay est l\'identifiant du paiement PrestaShop');

    T::same([200, 'already processed'], $module->ipnProcessor()->process($payload), 'notification rejouée');
    T::same(1, (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $paid['id_cart'], false));
});

T::test('[commande] rattrapage : paiement confirmé par ComNpay sans notification', function () use ($module) {
    $transaction = comnpay_test_cart_transaction();
    $cents = (int) round((float) $transaction['amount'] * 100);
    $api = (new FakeApiClient())->willReturn('findPayments', FakeApiClient::rows([
        ['type' => 'D', 'ok' => 1, 'amount' => $cents, 'responseCode' => '200', 'transactionId' => 777001],
    ]));
    $service = new ReconciliationService($api, $module->gateway(), $module->ipnProcessor(), new TransactionRepository(), new RefundRepository(), new Logger('debug', 0));

    T::same(ReconciliationService::OUTCOME_PAID, $service->reconcile($transaction));
    $paid = $module->transactions()->findByReference($transaction['reference']);
    T::same('paid', $paid['status']);
    T::ok((int) $paid['id_order'] > 0, 'commande créée par le rattrapage');
    T::same('777001', $paid['gateway_reference'], 'numéro d\'opération ComNpay conservé');

    $api->willReturn('findPayments', FakeApiClient::rows([]));
    T::same(ReconciliationService::OUTCOME_UNCHANGED, $service->reconcile($paid), 'second passage : rien à refaire');
    T::same(1, (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $paid['id_cart'], false));
});

T::test('[commande] pré-autorisation : commande en attente puis encaissement', function () use ($module) {
    $settings = $module->settings();
    $transaction = comnpay_test_cart_transaction(Settings::TYPE_PREAUTHORIZATION);
    $reference = $transaction['reference'];

    T::same([200, 'ok'], $module->ipnProcessor()->process(
        $module->gateway()->buildNotification(Settings::ENV_HOMOLOGATION, $reference, (float) $transaction['amount'], true)
    ));
    $authorized = $module->transactions()->findByReference($reference);
    T::same('authorized', $authorized['status']);
    T::same($settings->authorizedStateId(), comnpay_test_order_state((int) $authorized['id_order']), 'commande en attente d\'encaissement');
    T::ok($settings->authorizedStateId() !== $settings->paidStateId(), 'l\'état d\'attente doit différer de l\'état payé');

    $api = (new FakeApiClient())
        ->willReturn('findPreauthorizations', FakeApiClient::rows([['fileNumber' => 'PA-TEST', 'status' => 'OPEN_OK']]))
        ->willReturn('closePreauthorization', FakeApiClient::operation(true, '000', 'Traitement ok'));
    $capture = new CaptureService($api, new TransactionRepository(), new Logger('debug', 0), $settings->paidStateId());

    T::same(true, $capture->capture($authorized, (float) $authorized['amount'], 1)[0]);
    T::same('paid', T::status($reference));
    T::same($settings->paidStateId(), comnpay_test_order_state((int) $authorized['id_order']), 'commande passée à l\'état payé');
});

T::test('[commande] pré-autorisation : la commande porte le montant réellement encaissé', function () use ($module) {
    $settings = $module->settings();
    $payments = function (int $idOrder): array {
        $order = new Order($idOrder);

        return [array_map(function ($payment) { return round((float) $payment->amount, 2); }, $order->getOrderPayments()), round((float) $order->total_paid_real, 2), round((float) $order->total_paid, 2)];
    };
    $authorize = function () use ($module): array {
        $transaction = comnpay_test_cart_transaction(Settings::TYPE_PREAUTHORIZATION);
        $module->ipnProcessor()->process($module->gateway()->buildNotification(Settings::ENV_HOMOLOGATION, $transaction['reference'], (float) $transaction['amount'], true));

        return $module->transactions()->findByReference($transaction['reference']);
    };
    $service = function () use ($settings): CaptureService {
        $api = (new FakeApiClient())
            ->willReturn('findPreauthorizations', FakeApiClient::rows([['fileNumber' => 'PA-TEST', 'status' => 'OPEN_OK']]))
            ->willReturn('closePreauthorization', FakeApiClient::operation(true, '000', 'Traitement ok'));

        return new CaptureService($api, new TransactionRepository(), new Logger('debug', 0), $settings->paidStateId());
    };

    $partial = $authorize();
    $total = round((float) $partial['amount'], 2);
    T::same([[], 0.0, $total], $payments((int) $partial['id_order']), 'rien n\'est payé tant que rien n\'est encaissé');
    T::same(true, $service()->capture($partial, 10.0, 1)[0]);
    T::same([[10.0], 10.0, $total], $payments((int) $partial['id_order']), 'encaissement partiel : un paiement du montant encaissé, total de la commande inchangé');
    $payment = (new Order((int) $partial['id_order']))->getOrderPayments()[0];
    T::same($partial['reference'], $payment->transaction_id, 'le paiement porte la référence ComNpay');

    $full = $authorize();
    T::same(true, $service()->capture($full, (float) $full['amount'], 1)[0]);
    T::same([[$total], $total, $total], $payments((int) $full['id_order']), 'encaissement total : paiement du montant de la commande');
});

T::test('[commande] pré-autorisation close chez ComNpay : la commande suit', function () use ($module) {
    $settings = $module->settings();
    $authorize = function () use ($module): array {
        $transaction = comnpay_test_cart_transaction(Settings::TYPE_PREAUTHORIZATION);
        $module->ipnProcessor()->process($module->gateway()->buildNotification(Settings::ENV_HOMOLOGATION, $transaction['reference'], (float) $transaction['amount'], true));

        return $module->transactions()->findByReference($transaction['reference']);
    };
    $service = function (array $row) use ($settings): CaptureService {
        return new CaptureService((new FakeApiClient())->willReturn('findPreauthorizations', FakeApiClient::rows([$row])), new TransactionRepository(), new Logger('debug', 0), $settings->paidStateId());
    };

    $captured = $authorize();
    T::same(CaptureService::SYNC_CAPTURED, $service(['fileNumber' => 'PA-EXT', 'status' => 'CLOSURE_OK', 'transactions' => [['ok' => 1, 'amount' => 1000]]])->syncWithGateway($captured));
    $order = new Order((int) $captured['id_order']);
    T::same($settings->paidStateId(), (int) $order->current_state, 'commande passée à l\'état payé');
    T::same(10.0, round((float) $order->total_paid_real, 2), 'la commande porte le montant encaissé chez ComNpay');
    T::same([10.0], array_map(function ($payment) { return round((float) $payment->amount, 2); }, $order->getOrderPayments()));

    $cancelled = $authorize();
    T::same(CaptureService::SYNC_CANCELLED, $service(['fileNumber' => 'PA-EXT', 'status' => 'ABORT'])->syncWithGateway($cancelled));
    T::same((int) Configuration::get('PS_OS_CANCELED'), comnpay_test_order_state((int) $cancelled['id_order']), 'commande annulée');
});

T::test('[commande] remboursement total : la commande passe à l\'état remboursé', function () use ($module) {
    $settings = $module->settings();
    $transaction = comnpay_test_cart_transaction();
    $module->ipnProcessor()->process($module->gateway()->buildNotification(Settings::ENV_HOMOLOGATION, $transaction['reference'], (float) $transaction['amount'], true));
    $paid = $module->transactions()->findByReference($transaction['reference']);
    $refundedState = (int) Configuration::get('PS_OS_REFUND');

    $api = (new FakeApiClient())
        ->willReturn('refund', FakeApiClient::operation(true))
        ->willReturn('refund', FakeApiClient::operation(true, '200', 'Paiement accepte', '900002'));
    $service = new RefundService($api, new RefundRepository(), new Logger('debug', 0), $refundedState);

    T::same(true, $service->refund($paid, 1.0, 1, T::ref(), 'goodwill')[0]);
    T::same($settings->paidStateId(), comnpay_test_order_state((int) $paid['id_order']), 'remboursement partiel : l\'état ne change pas');
    T::same(true, $service->refund($paid, round((float) $paid['amount'] - 1.0, 2), 1, T::ref(), 'return')[0]);
    T::same($refundedState, comnpay_test_order_state((int) $paid['id_order']), 'tout est remboursé');
});

T::test('[commande] avoir PrestaShop : le montant est remboursé par ComNpay si le réglage est actif', function () use ($module) {
    $transaction = comnpay_test_cart_transaction();
    $module->ipnProcessor()->process($module->gateway()->buildNotification(Settings::ENV_HOMOLOGATION, $transaction['reference'], (float) $transaction['amount'], true));
    $paid = $module->transactions()->findByReference($transaction['reference']);
    $order = new Order((int) $paid['id_order']);
    $id = (int) $paid['id_comnpay_transaction'];
    $refunds = new RefundRepository();

    $addSlip = function (float $products, float $shipping) use ($order) {
        Db::getInstance()->insert('order_slip', [
            'conversion_rate' => 1, 'id_customer' => (int) $order->id_customer, 'id_order' => (int) $order->id,
            'total_products_tax_excl' => $products, 'total_products_tax_incl' => $products,
            'total_shipping_tax_excl' => $shipping, 'total_shipping_tax_incl' => $shipping,
            'amount' => $products, 'shipping_cost' => 0, 'shipping_cost_amount' => $shipping, 'partial' => 1,
            'date_add' => date('Y-m-d H:i:s'), 'date_upd' => date('Y-m-d H:i:s'),
        ]);
    };

    $context = Context::getContext();
    $previousEmployee = $context->employee;
    $context->employee = new Employee((int) Db::getInstance()->getValue('SELECT `id_employee` FROM `' . _DB_PREFIX_ . 'employee` WHERE `id_profile` = ' . (int) _PS_ADMIN_PROFILE_));
    $api = new FakeApiClient();
    $module->apiClientOverride = $api;

    try {
        T::withConfig([Settings::KEY_REFUND_ON_SLIP => 0], function () use ($module, $order, $addSlip, $api) {
            $addSlip(3.0, 0.0);
            $module->hookActionOrderSlipAdd(['order' => $order]);
            T::same([], $api->calls, 'réglage désactivé : aucun remboursement ComNpay');
        });

        T::withConfig([Settings::KEY_REFUND_ON_SLIP => 1], function () use ($module, $order, $addSlip, $api, $refunds, $id, $paid) {
            $api->willReturn('refund', FakeApiClient::operation(true));
            $addSlip(4.0, 1.5);
            $module->hookActionOrderSlipAdd(['order' => $order]);
            T::same([Settings::ENV_HOMOLOGATION, $paid['reference'], 550], $api->callsTo('refund')[0][1], 'produits + port de l\'avoir, en centimes');
            T::same(5.5, $refunds->refundedAmount($id));
            T::same('order_slip', $refunds->findByTransaction($id)[0]['reason']);

            $module->hookActionOrderSlipAdd(['order' => $order]);
            T::same(1, count($api->callsTo('refund')), 'le même avoir n\'est remboursé qu\'une fois');

            $_POST['cancel_product'] = ['voucher' => '1'];
            $addSlip(2.0, 0.0);
            $module->hookActionOrderSlipAdd(['order' => $order]);
            unset($_POST['cancel_product']);
            T::same(1, count($api->callsTo('refund')), 'avoir converti en bon de réduction : pas de recrédit sur la carte');
        });
    } finally {
        $module->apiClientOverride = null;
        $context->employee = $previousEmployee;
        Db::getInstance()->delete('order_slip', '`id_order` = ' . (int) $order->id);
    }
});

T::test('[commande] paiement en 3 fois : état « échéances en cours » puis payé à la dernière échéance', function () use ($module) {
    $settings = $module->settings();
    $transaction = comnpay_test_cart_transaction(Settings::TYPE_THREE_TIMES);
    $reference = $transaction['reference'];
    T::ok($settings->threeTimesStateId() !== $settings->paidStateId(), 'l\'état des échéances en cours doit différer de l\'état payé');

    T::same([200, 'ok'], $module->ipnProcessor()->process(
        $module->gateway()->buildNotification(Settings::ENV_HOMOLOGATION, $reference, (float) $transaction['amount'], true)
    ));
    $paid = $module->transactions()->findByReference($reference);
    T::same('paid', $paid['status']);
    T::same($settings->threeTimesStateId(), comnpay_test_order_state((int) $paid['id_order']), 'échéances en cours');
    T::same(1, (int) Db::getInstance()->getValue('SELECT `valid` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int) $paid['id_order'], false), 'la commande compte comme une vente');

    $api = new FakeApiClient();
    $service = new \Afone\Comnpay\Service\InstallmentService(
        $api, new \Afone\Comnpay\Repository\InstallmentRepository(), new TransactionRepository(), new Logger('debug', 0),
        $settings->threeTimesStateId(), $settings->paidStateId()
    );
    $done = ['ok' => 1, 'transactionDate' => date('YmdHis'), 'responseCode' => '200'];

    $api->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$done, [], []])]));
    $service->sync($paid);
    T::same($settings->threeTimesStateId(), comnpay_test_order_state((int) $paid['id_order']), 'il reste des échéances');

    $api->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$done, $done, $done], 'CLOSED')]));
    $service->sync($paid);
    T::same($settings->paidStateId(), comnpay_test_order_state((int) $paid['id_order']), 'dernière échéance débitée');
});

T::test('[commande] données client transmises pour le 3-D Secure', function () {
    $cart = comnpay_test_cart();
    $customer = new Customer((int) $cart->id_customer);
    $data = CustomerDataBuilder::build($cart, $customer);

    T::same(['customer', 'caddy', 'cardholderAccount'], array_keys($data));
    T::same($customer->email, $data['customer']['email']);
    T::same((string) (int) $customer->id, $data['customer']['customerRef']);
    T::ok(!in_array('', $data['customer'], true), 'aucun champ vide ne doit être transmis');
    foreach (['lastName' => 100, 'firstName' => 100, 'road' => 50, 'zipCode' => 10, 'city' => 50] as $field => $max) {
        T::ok(isset($data['customer'][$field]) && mb_strlen($data['customer'][$field]) <= $max, "champ $field absent ou trop long");
    }
    T::ok(in_array($data['caddy']['shipIndicator'], ['01', '03', '05'], true));
    T::ok((bool) preg_match('/^\d{8}$/', $data['cardholderAccount']['chAccDate']), 'date d\'ouverture du compte au format AAAAMMJJ');
    T::ok(is_int($data['cardholderAccount']['txnActivityYear']));
    T::ok(json_encode($data) !== false);
});
