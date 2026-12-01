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
use Afone\Comnpay\Service\CustomerDataBuilder;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Enregistre la tentative de paiement puis envoie le client vers la page hébergée ComNpay.
 * Aucune commande n'est créée ici : elle le sera à la réception de l'IPN.
 */
class ComnpayRedirectModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    /** @var Comnpay */
    public $module;

    public function initContent()
    {
        parent::initContent();

        $cart = $this->context->cart;
        $settings = $this->module->settings();

        if (!$this->module->active
            || !$settings->isConfigured()
            || !Validate::isLoadedObject($cart)
            || !$cart->id_customer
            || !$cart->id_address_delivery
            || !$cart->id_address_invoice
            || !$cart->nbProducts()
            || !$this->isPaymentOptionAvailable()
            || !$this->module->supportsCurrency($cart)
        ) {
            Tools::redirect($this->context->link->getPageLink('order', true));
        }

        if ($cart->orderExists()) {
            Tools::redirect($this->context->link->getPageLink('history', true));
        }

        $environment = $settings->environment();
        $currency = new Currency((int) $cart->id_currency);
        $amount = (float) $cart->getOrderTotal(true, Cart::BOTH);

        // Le 3 fois n'est accepté que s'il est réellement proposé pour ce panier ; sinon paiement standard.
        $type = Tools::getValue('mode') === 'p3f' && $settings->offersThreeTimes($amount)
            ? Settings::TYPE_THREE_TIMES
            : $settings->captureMode();

        // Une référence par tentative : un client qui réessaie après un refus obtient une nouvelle transaction.
        $reference = sprintf('%d-%s', (int) $cart->id, strtoupper(bin2hex(random_bytes(4))));

        $this->module->transactions()->create(
            (int) $this->context->shop->id,
            (int) $cart->id,
            (int) $cart->id_customer,
            $reference,
            $environment,
            $amount,
            $currency->iso_code,
            $type
        );

        $link = $this->context->link;
        $fields = $this->module->gateway()->buildFields(
            $environment,
            $type,
            $reference,
            $amount,
            $currency->iso_code,
            $this->context->language->iso_code,
            sprintf('%s - panier %d', Configuration::get('PS_SHOP_NAME'), (int) $cart->id),
            $link->getModuleLink($this->module->name, 'return', ['status' => 'ok', 'ref' => $reference], true),
            $link->getModuleLink($this->module->name, 'return', ['status' => 'nok', 'ref' => $reference], true),
            $this->module->ipnUrl(),
            $settings->sendsCustomerData() ? CustomerDataBuilder::build($cart, new Customer((int) $cart->id_customer)) : []
        );

        $this->module->logger()->info('redirect', 'Redirection vers la page de paiement', [
            'environnement' => $environment,
            'type' => $type,
            'champs' => $fields,
        ], $reference);

        $this->context->smarty->assign([
            'comnpay_action' => $settings->gatewayUrl($environment),
            'comnpay_fields' => $fields,
        ]);
        $this->setTemplate('module:comnpay/views/templates/front/redirect.tpl');
    }

    private function isPaymentOptionAvailable(): bool
    {
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] === $this->module->name) {
                return true;
            }
        }

        return false;
    }
}
