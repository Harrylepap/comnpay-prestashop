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
 * Signature des échanges ComNpay (champ "sec").
 *
 * SHA-512 du base64 des valeurs jointes par "|" suivies de la clé secrète.
 * Vérifié en homologation le 27/11/2026 dans les deux sens : ComNpay accepte le
 * formulaire signé ainsi, et la signature d'une IPN réelle (hexadécimal en
 * majuscules, d'où la comparaison insensible à la casse) est reconnue.
 */
final class Signer
{
    public const FIELD_SIGNATURE = 'sec';

    /**
     * @param array<string, scalar> $values valeurs dans l'ordre d'envoi, sans le champ "sec"
     */
    public static function sign(array $values, string $secretKey): string
    {
        return hash('sha512', base64_encode(implode('|', $values) . '|' . $secretKey));
    }

    /**
     * @param array<string, scalar> $payload champs reçus, dans l'ordre de réception, champ "sec" inclus
     */
    public static function verify(array $payload, string $secretKey): bool
    {
        if ($secretKey === '' || empty($payload[self::FIELD_SIGNATURE]) || !is_string($payload[self::FIELD_SIGNATURE])) {
            return false;
        }

        $received = strtolower($payload[self::FIELD_SIGNATURE]);
        unset($payload[self::FIELD_SIGNATURE]);

        foreach ($payload as $value) {
            if (!is_scalar($value)) {
                return false;
            }
        }

        return hash_equals(self::sign($payload, $secretKey), $received);
    }
}
