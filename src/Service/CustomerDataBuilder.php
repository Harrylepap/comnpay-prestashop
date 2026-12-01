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

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Données client transmises à ComNpay avec le paiement (champs customer, cardholderAccount, caddy).
 * Elles servent à l'authentification 3-D Secure v2 (moins de vérifications demandées au client),
 * préremplissent la page du paiement en 3 fois et permettent la relance par e-mail.
 */
final class CustomerDataBuilder
{
    /**
     * @return array<string, array<string, scalar>>
     */
    public static function build(\Cart $cart, \Customer $customer): array
    {
        $invoice = new \Address((int) $cart->id_address_invoice);
        $delivery = new \Address((int) $cart->id_address_delivery);
        $virtual = $cart->isVirtualCart();

        $customerData = [
            'lastName' => self::cut($customer->lastname, 100),
            'firstName' => self::cut($customer->firstname, 100),
            'email' => self::cut($customer->email, 100),
            'phone' => self::cut($invoice->phone_mobile ?: $invoice->phone, 20),
            'road' => self::cut($invoice->address1, 50),
            'road2' => self::cut($invoice->address2, 50),
            'zipCode' => self::cut($invoice->postcode, 10),
            'city' => self::cut($invoice->city, 50),
            'country' => self::cut(\Country::getIsoById((int) $invoice->id_country), 50),
            'customerRef' => (string) (int) $customer->id,
        ];

        if (!$virtual && \Validate::isLoadedObject($delivery)) {
            $customerData += [
                'shipRoad' => self::cut($delivery->address1, 50),
                'shipRoad2' => self::cut($delivery->address2, 50),
                'shipZipCode' => self::cut($delivery->postcode, 10),
                'shipCity' => self::cut($delivery->city, 50),
                'shipCountry' => self::cut(\Country::getIsoById((int) $delivery->id_country), 50),
            ];
        }

        $caddy = [
            'shipIndicator' => $virtual ? '05' : ((int) $cart->id_address_delivery === (int) $cart->id_address_invoice ? '01' : '03'),
            'deliveryTimeframe' => $virtual ? '01' : '04',
        ];
        if ($virtual) {
            $caddy['deliveryEmailAddress'] = self::cut($customer->email, 100);
        }

        $data = ['customer' => array_filter($customerData, 'strlen'), 'caddy' => $caddy];

        // Un invité n'a pas d'historique de compte à transmettre.
        if (!$customer->is_guest) {
            $data['cardholderAccount'] = array_filter([
                'chAccDate' => self::date($customer->date_add),
                'chAccChange' => self::date($customer->date_upd),
                'chAccPwChange' => self::date($customer->last_passwd_gen),
                'txnActivityDay' => self::countOrders((int) $customer->id, '-1 day', false),
                'txnActivityYear' => self::countOrders((int) $customer->id, '-1 year', false),
                'nbPurchaseAccount' => self::countOrders((int) $customer->id, '-6 months', true),
                'suspiciousAccActivity' => '01',
                'shipNameIndicator' => !$virtual && \Validate::isLoadedObject($delivery)
                    ? (self::sameName($customer, $delivery) ? '01' : '02')
                    : null,
            ], static function ($value) {
                return $value !== null && $value !== '';
            });
        }

        return $data;
    }

    private static function cut($value, int $length): string
    {
        return mb_substr(trim((string) $value), 0, $length);
    }

    private static function date($value): ?string
    {
        $time = $value ? strtotime((string) $value) : false;

        return $time && $time > 0 ? date('Ymd', $time) : null;
    }

    private static function sameName(\Customer $customer, \Address $address): bool
    {
        return mb_strtolower(trim($customer->firstname . ' ' . $customer->lastname)) === mb_strtolower(trim($address->firstname . ' ' . $address->lastname));
    }

    private static function countOrders(int $idCustomer, string $since, bool $validOnly): int
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders`
            WHERE `id_customer` = ' . $idCustomer . '
                AND `date_add` >= \'' . date('Y-m-d H:i:s', strtotime($since)) . '\''
            . ($validOnly ? ' AND `valid` = 1' : ''),
            false
        );
    }
}
