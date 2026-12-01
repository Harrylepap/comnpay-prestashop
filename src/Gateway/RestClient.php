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
 * Client de l'API REST marchande ComNpay (https://docs.comnpay.com/api.html).
 * Appels en POST x-www-form-urlencoded, authentifiés par serialNumber + key, réponses en JSON.
 */
final class RestClient implements ApiClient
{
    /** L'appel n'a pas pu partir : il est certain que ComNpay n'a rien exécuté. */
    public const OUTCOME_NOT_SENT = 'not_sent';
    /** ComNpay a répondu en JSON. */
    public const OUTCOME_ANSWERED = 'answered';
    /** L'appel est parti mais la réponse est absente ou illisible : on ne sait pas si l'opération est faite. */
    public const OUTCOME_UNKNOWN = 'unknown';

    private const CONNECT_TIMEOUT = 10;
    private const TIMEOUT = 30;
    private const NOT_SENT_ERRORS = [CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR];

    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public function refund(string $environment, string $reference, int $amountInCents): array
    {
        return $this->operation($this->post($environment, '/rest/payment/refund', [
            'transactionRef' => $reference,
            'amount' => $amountInCents,
        ]));
    }

    public function findPayments(string $environment, string $reference): array
    {
        return $this->search($this->post($environment, '/rest/payment/find', ['transactionRef' => $reference]), 'transaction');
    }

    public function findPreauthorizations(string $environment, string $reference): array
    {
        // Format de réponse non documenté : la liste est cherchée sous les clés plausibles.
        return $this->search($this->post($environment, '/rest/preauthorization/find', ['preauthorizationRef' => $reference]), 'preauthorization');
    }

    public function findInstallmentFiles(string $environment, string $reference): array
    {
        return $this->search($this->post($environment, '/rest/pnfFile/find', ['transactionRef' => $reference]), 'pnfFile');
    }

    public function closePreauthorization(string $environment, string $fileNumber, string $reference, int $amountInCents): array
    {
        return $this->operation($this->post($environment, '/rest/preauthorization/close', array_filter([
            'fileNumber' => $fileNumber,
            'preauthorizationRef' => $reference,
        ], 'strlen') + ['amount' => $amountInCents]));
    }

    /**
     * @param array{outcome: string, code: string, message: string, json: ?array, raw: string} $response
     *
     * @return array{outcome: string, ok: bool, code: string, message: string, gateway_reference: ?string, raw: string}
     */
    private function operation(array $response): array
    {
        $json = $response['json'] ?? [];
        $transaction = isset($json['transaction']) && is_array($json['transaction']) ? $json['transaction'] : [];

        return [
            'outcome' => $response['outcome'],
            'ok' => !empty($json['ok']),
            'code' => $json ? (string) ($json['responseCode'] ?? ($transaction['responseCode'] ?? '')) : $response['code'],
            'message' => $json ? (string) ($json['message'] ?? ($transaction['message'] ?? '')) : $response['message'],
            'gateway_reference' => isset($transaction['transactionId']) ? (string) $transaction['transactionId'] : null,
            'raw' => $response['raw'],
        ];
    }

    /**
     * @param array{outcome: string, code: string, message: string, json: ?array, raw: string} $response
     *
     * @return array{outcome: string, ok: bool, code: string, message: string, rows: array<int, array<string, mixed>>, raw: string}
     */
    private function search(array $response, string $listKey): array
    {
        $json = $response['json'];
        $rows = [];
        $ok = false;

        if (is_array($json)) {
            $ok = true;
            $candidate = $json[$listKey] ?? ($json[$listKey . 's'] ?? null);
            if ($candidate === null) {
                foreach ($json as $value) {
                    if (is_array($value) && isset($value[0]) && is_array($value[0])) {
                        $candidate = $value;
                        break;
                    }
                }
            }
            if (is_array($candidate)) {
                // Un résultat unique peut être renvoyé comme objet plutôt que comme liste.
                $rows = isset($candidate[0]) || $candidate === [] ? array_values(array_filter($candidate, 'is_array')) : [$candidate];
            }
        }

        return [
            'outcome' => $response['outcome'],
            'ok' => $ok,
            'code' => $response['code'],
            'message' => $response['message'],
            'rows' => $rows,
            'raw' => $response['raw'],
        ];
    }

    /**
     * @param array<string, scalar> $params
     *
     * @return array{outcome: string, code: string, message: string, json: ?array, raw: string}
     */
    private function post(string $environment, string $path, array $params): array
    {
        $params = [
            'serialNumber' => $this->settings->tpeId($environment),
            'key' => $this->settings->secretKey($environment),
        ] + $params;

        $curl = curl_init($this->settings->apiUrl($environment) . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);

        $body = curl_exec($curl);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        $http = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($body === false) {
            return [
                'outcome' => in_array($errno, self::NOT_SENT_ERRORS, true) ? self::OUTCOME_NOT_SENT : self::OUTCOME_UNKNOWN,
                'code' => 'curl-' . $errno,
                'message' => $error,
                'json' => null,
                'raw' => '',
            ];
        }

        $json = json_decode((string) $body, true);
        if (!is_array($json)) {
            return [
                'outcome' => self::OUTCOME_UNKNOWN,
                'code' => 'http-' . $http,
                'message' => 'Réponse illisible de ComNpay',
                'json' => null,
                'raw' => substr((string) $body, 0, 4000),
            ];
        }

        return [
            'outcome' => self::OUTCOME_ANSWERED,
            'code' => (string) ($json['responseCode'] ?? ''),
            'message' => (string) ($json['message'] ?? ''),
            'json' => $json,
            'raw' => substr((string) $body, 0, 4000),
        ];
    }
}
