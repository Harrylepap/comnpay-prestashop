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

namespace Afone\Comnpay\Log;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Journal du module : écrit dans la table comnpay_log (consultable en back-office).
 * Les erreurs sont aussi remontées dans les logs natifs de PrestaShop.
 * Ne lève jamais d'exception : un échec de journalisation ne doit pas casser un paiement.
 */
final class Logger
{
    public const LEVELS = ['debug' => 10, 'info' => 20, 'warning' => 30, 'error' => 40];

    /** Clés masquées quand le nom est exactement celui-ci (mots trop courts pour une recherche partielle). */
    private const MASKED_EXACT = ['sec', 'key', 'pan', 'cvv'];
    /** Clés masquées dès que le nom contient ce mot. */
    private const MASKED_KEYS = ['secret', 'password', 'card', 'customer', 'caddy'];

    /** @var string */
    private $minLevel;

    /** @var int */
    private $retentionDays;

    public function __construct(string $minLevel = 'info', int $retentionDays = 90)
    {
        $this->minLevel = isset(self::LEVELS[$minLevel]) ? $minLevel : 'info';
        $this->retentionDays = $retentionDays;
    }

    public function debug(string $channel, string $message, array $context = [], ?string $reference = null): void
    {
        $this->log('debug', $channel, $message, $context, $reference);
    }

    public function info(string $channel, string $message, array $context = [], ?string $reference = null): void
    {
        $this->log('info', $channel, $message, $context, $reference);
    }

    public function warning(string $channel, string $message, array $context = [], ?string $reference = null): void
    {
        $this->log('warning', $channel, $message, $context, $reference);
    }

    public function error(string $channel, string $message, array $context = [], ?string $reference = null): void
    {
        $this->log('error', $channel, $message, $context, $reference);
    }

    public function log(string $level, string $channel, string $message, array $context = [], ?string $reference = null): void
    {
        if (!isset(self::LEVELS[$level]) || self::LEVELS[$level] < self::LEVELS[$this->minLevel]) {
            return;
        }

        try {
            $json = $context ? json_encode(self::mask($context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : null;

            \Db::getInstance()->insert('comnpay_log', [
                'level' => pSQL($level),
                'channel' => pSQL(substr($channel, 0, 32)),
                'reference' => $reference !== null ? pSQL(substr($reference, 0, 64)) : null,
                'message' => pSQL(substr($message, 0, 255)),
                'context' => $json !== null && $json !== false ? pSQL($json, true) : null,
                'date_add' => date('Y-m-d H:i:s'),
            ], true);

            if ($level === 'error') {
                \PrestaShopLogger::addLog('[ComNpay] ' . $message . ($reference ? ' (ref. ' . $reference . ')' : ''), 3);
            }

            // Purge opportuniste : environ une écriture sur cent.
            if ($this->retentionDays > 0 && random_int(1, 100) === 1) {
                $this->purge($this->retentionDays);
            }
        } catch (\Throwable $e) {
            // Volontairement silencieux.
        }
    }

    /**
     * Supprime les entrées plus anciennes que $days jours. Retourne le nombre de lignes supprimées.
     */
    public function purge(int $days): int
    {
        $db = \Db::getInstance();
        $db->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'comnpay_log` WHERE `date_add` < DATE_SUB(NOW(), INTERVAL ' . max(0, $days) . ' DAY)'
        );

        return (int) $db->Affected_Rows();
    }

    /**
     * Masque les valeurs sensibles (clé secrète, signature, données carte) avant écriture.
     */
    public static function mask(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $context[$key] = self::mask($value);
                continue;
            }

            $lower = strtolower((string) $key);
            if (in_array($lower, self::MASKED_EXACT, true)) {
                $context[$key] = '***';
                continue;
            }
            foreach (self::MASKED_KEYS as $needle) {
                if (strpos($lower, $needle) !== false) {
                    $context[$key] = '***';
                    break;
                }
            }
        }

        return $context;
    }
}
