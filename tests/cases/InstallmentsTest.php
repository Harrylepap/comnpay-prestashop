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
use Afone\Comnpay\Repository\InstallmentRepository;
use Afone\Comnpay\Repository\StatsRepository;
use Afone\Comnpay\Repository\TransactionRepository;
use Afone\Comnpay\Service\InstallmentService;

/**
 * Dossier de paiement en 3 fois tel que ComNpay le renvoie (format relevé en homologation).
 *
 * @param array<int, array<string, mixed>> $terms échéances, complétées par des valeurs par défaut
 */
function comnpay_test_pnf_file(array $terms, string $status = 'PENDING'): array
{
    $rows = [];
    foreach ($terms as $index => $term) {
        $rows[] = $term + [
            'term' => $index + 1, 'amount' => 1720, 'ok' => 0, 'canceled' => 0,
            'plannedDate' => date('YmdHis', strtotime('+' . (30 * $index) . ' days')),
            'transactionDate' => null, 'message' => null, 'responseCode' => null, 'retries' => 0,
        ];
    }

    return ['fileNumber' => 'PNF-TEST-1', 'status' => $status, 'amount' => 5160, 'pnfTransactions' => $rows];
}

T::test('échéances : état déduit de la réponse de ComNpay', function () {
    T::same('paid', InstallmentService::statusOf(['ok' => 1, 'canceled' => 0, 'transactionDate' => '20261130114049']));
    T::same('pending', InstallmentService::statusOf(['ok' => 0, 'canceled' => 0, 'transactionDate' => null, 'responseCode' => null]));
    T::same('failed', InstallmentService::statusOf(['ok' => 0, 'canceled' => 0, 'transactionDate' => '20261230114030', 'responseCode' => '651']));
    T::same('failed', InstallmentService::statusOf(['ok' => 0, 'responseCode' => '207']), 'refus sans date');
    T::same('canceled', InstallmentService::statusOf(['ok' => 0, 'canceled' => 1]));
    T::same('canceled', InstallmentService::statusOf(['ok' => 1, 'canceled' => 1]), 'une annulation prime');

    T::same('2026-11-30 11:40:49', InstallmentService::parseDate('20261130114049'));
    T::same(null, InstallmentService::parseDate(null));
    T::same(null, InstallmentService::parseDate('pas une date'));
});

T::test('échéances : lecture de l\'échéancier, échec puis régularisation', function () {
    $transactions = new TransactionRepository();
    $installments = new InstallmentRepository();
    $transaction = comnpay_test_transaction('paid', 51.60, Settings::TYPE_THREE_TIMES);
    $id = (int) $transaction['id_comnpay_transaction'];
    $first = ['ok' => 1, 'transactionDate' => date('YmdHis'), 'responseCode' => '200', 'message' => 'Paiement accepte', 'retries' => 1];
    $api = new FakeApiClient();
    $service = new InstallmentService($api, $installments, $transactions, new Logger('debug', 0));

    $api->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$first, [], []])]));
    T::same(['synced' => true, 'failed' => 0, 'changed' => 3], $service->sync($transaction));
    $rows = $installments->findByTransaction($id);
    T::same(['paid', 'pending', 'pending'], array_column($rows, 'status'));
    T::same([17.2, 17.2, 17.2], array_map('floatval', array_column($rows, 'amount')), 'montants convertis depuis les centimes');
    $after = $transactions->findByReference($transaction['reference']);
    T::same('PNF-TEST-1', $after['file_number']);
    T::same('PENDING', $after['file_status']);

    // La deuxième échéance est présentée et refusée.
    $failed = ['ok' => 0, 'transactionDate' => date('YmdHis'), 'responseCode' => '651', 'message' => 'Provision insuffisante', 'retries' => 1];
    $api->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$first, $failed, []])]));
    T::same(['synced' => true, 'failed' => 1, 'changed' => 1], $service->sync($transaction));
    T::same('failed', $installments->findByTransaction($id)[1]['status']);
    T::same('651', $installments->findByTransaction($id)[1]['response_code']);
    T::same(1, (int) Db::getInstance()->getValue(
        'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'comnpay_log` WHERE `reference` = \'' . pSQL($transaction['reference']) . '\' AND `level` = \'error\' AND `channel` = \'installment\'',
        false
    ), 'l\'échec est signalé une fois dans le journal');

    // Relecture sans changement : rien de nouveau, pas de second signalement.
    $api->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$first, $failed, []])]));
    T::same(['synced' => true, 'failed' => 1, 'changed' => 0], $service->sync($transaction));
    T::same(1, (int) Db::getInstance()->getValue(
        'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'comnpay_log` WHERE `reference` = \'' . pSQL($transaction['reference']) . '\' AND `level` = \'error\' AND `channel` = \'installment\'',
        false
    ));

    // ComNpay la représente avec succès, puis encaisse la dernière : dossier clos.
    $paid = ['ok' => 1, 'transactionDate' => date('YmdHis'), 'responseCode' => '200', 'message' => 'Paiement accepte', 'retries' => 2];
    $api->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$first, $paid, $paid], 'CLOSED')]));
    T::same(['synced' => true, 'failed' => 0, 'changed' => 2], $service->sync($transaction));
    T::same(['paid', 'paid', 'paid'], array_column($installments->findByTransaction($id), 'status'));
    T::same('CLOSED', $transactions->findByReference($transaction['reference'])['file_status']);
    T::same(3, count($installments->findByTransaction($id)), 'une ligne par échéance, jamais de doublon');
});

T::test('échéances : cas sans effet', function () {
    $api = new FakeApiClient();
    $service = new InstallmentService($api, new InstallmentRepository(), new TransactionRepository(), new Logger('debug', 0));

    T::same(false, $service->sync(comnpay_test_transaction('paid', 50.0, 'D'))['synced'], 'paiement comptant');
    T::same(false, $service->sync(comnpay_test_transaction('pending', 60.0, Settings::TYPE_THREE_TIMES))['synced'], '3 fois pas encore payé');
    T::same([], $api->calls, 'aucun appel à ComNpay');

    $api->willReturn('findInstallmentFiles', FakeApiClient::unknown());
    T::same(false, $service->sync(comnpay_test_transaction('paid', 60.0, Settings::TYPE_THREE_TIMES))['synced'], 'ComNpay injoignable');
    $api->willReturn('findInstallmentFiles', FakeApiClient::rows([]));
    T::same(false, $service->sync(comnpay_test_transaction('paid', 60.0, Settings::TYPE_THREE_TIMES))['synced'], 'aucun dossier');
});

T::test('échéances : seuls les échéanciers arrivés à échéance sont relus', function () {
    $installments = new InstallmentRepository();
    $ids = function () use ($installments) {
        return array_map('intval', array_column(array_filter($installments->findTransactionsToSync(500), static function ($row) {
            return strpos($row['reference'], 'TEST-') === 0;
        }), 'id_comnpay_transaction'));
    };

    $never = comnpay_test_transaction('paid', 60.0, Settings::TYPE_THREE_TIMES);
    $due = comnpay_test_transaction('paid', 60.0, Settings::TYPE_THREE_TIMES);
    $future = comnpay_test_transaction('paid', 60.0, Settings::TYPE_THREE_TIMES);
    $closed = comnpay_test_transaction('paid', 60.0, Settings::TYPE_THREE_TIMES);
    $cash = comnpay_test_transaction('paid', 60.0, 'D');

    $yesterday = date('Y-m-d H:i:s', strtotime('-1 day'));
    $nextMonth = date('Y-m-d H:i:s', strtotime('+30 days'));
    $installments->upsert((int) $due['id_comnpay_transaction'], 2, 20.0, $yesterday, null, 'pending', null, null, 0);
    $installments->upsert((int) $future['id_comnpay_transaction'], 2, 20.0, $nextMonth, null, 'pending', null, null, 0);
    $installments->upsert((int) $closed['id_comnpay_transaction'], 2, 20.0, $yesterday, null, 'pending', null, null, 0);
    (new TransactionRepository())->setFile((int) $closed['id_comnpay_transaction'], 'PNF-X', 'CLOSED');

    $toSync = $ids();
    T::ok(in_array((int) $never['id_comnpay_transaction'], $toSync, true), 'échéancier jamais lu');
    T::ok(in_array((int) $due['id_comnpay_transaction'], $toSync, true), 'échéance arrivée à sa date');
    T::ok(!in_array((int) $future['id_comnpay_transaction'], $toSync, true), 'échéance à venir : inutile d\'interroger ComNpay');
    T::ok(!in_array((int) $closed['id_comnpay_transaction'], $toSync, true), 'dossier clos');
    T::ok(!in_array((int) $cash['id_comnpay_transaction'], $toSync, true), 'paiement comptant');
});

T::test('remboursement d\'un paiement en 3 fois : limité aux échéances débitées', function () {
    $installments = new InstallmentRepository();
    $refunds = new \Afone\Comnpay\Repository\RefundRepository();
    $transaction = comnpay_test_transaction('paid', 87.0, Settings::TYPE_THREE_TIMES);
    $id = (int) $transaction['id_comnpay_transaction'];
    $api = new FakeApiClient();
    $service = new \Afone\Comnpay\Service\RefundService($api, $refunds, new Logger('debug', 0), 0, $installments);

    T::same(87.0, $service->refundableAmount($transaction), 'échéancier inconnu : ComNpay tranchera');

    $installments->upsert($id, 1, 29.0, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), 'paid', '200', null, 1);
    $installments->upsert($id, 2, 29.0, date('Y-m-d H:i:s', strtotime('+30 days')), null, 'pending', null, null, 0);
    $installments->upsert($id, 3, 29.0, date('Y-m-d H:i:s', strtotime('+60 days')), null, 'pending', null, null, 0);
    T::same(29.0, $service->debitedAmount($transaction));
    T::same(29.0, $service->refundableAmount($transaction), 'une seule échéance débitée');

    [$ok, $message] = $service->refund($transaction, 30.0, 1, T::ref(), 'return');
    T::same(false, $ok, 'plus que le montant débité');
    T::ok(strpos($message, 'échéances déjà débitées') !== false, 'le message explique la règle du 3 fois');
    T::same([], $api->calls, 'ComNpay refuserait (code 261) : inutile de l\'appeler');

    $api->willReturn('refund', FakeApiClient::operation(true));
    T::same(true, $service->refund($transaction, 10.0, 1, T::ref(), 'return')[0]);
    T::same(19.0, $service->refundableAmount($transaction));

    $installments->upsert($id, 2, 29.0, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), 'paid', '200', null, 1);
    T::same(48.0, $service->refundableAmount($transaction), 'la deuxième échéance débitée devient remboursable');

    $cash = comnpay_test_transaction('paid', 87.0, 'D');
    T::same(87.0, $service->refundableAmount($cash), 'un paiement comptant reste remboursable en totalité');
});

T::test('tableau de bord : en 3 fois, seul le montant débité est compté comme encaissé', function () {
    $stats = new StatsRepository();
    $installments = new InstallmentRepository();
    $today = date('Y-m-d');
    $currency = 'XTS'; // devise de test, pour isoler ces lignes des vraies transactions
    $create = function (float $amount, string $type) use ($currency) {
        $transaction = comnpay_test_transaction('paid', $amount, $type);
        Db::getInstance()->update('comnpay_transaction', ['currency' => $currency], '`id_comnpay_transaction` = ' . (int) $transaction['id_comnpay_transaction']);

        return (int) $transaction['id_comnpay_transaction'];
    };
    $paidAmount = function () use ($stats, $today, $currency) {
        foreach ($stats->summaryByCurrency(Settings::ENV_HOMOLOGATION, $today, $today) as $row) {
            if ($row['currency'] === $currency) {
                return round((float) $row['paid_amount'], 2);
            }
        }

        return 0.0;
    };

    $create(40.0, 'D');
    $threeTimes = $create(60.0, Settings::TYPE_THREE_TIMES);
    T::same(100.0, $paidAmount(), 'échéancier inconnu : le montant de la commande est retenu');

    $installments->upsert($threeTimes, 1, 20.0, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), 'paid', '200', null, 1);
    $installments->upsert($threeTimes, 2, 20.0, date('Y-m-d H:i:s', strtotime('+30 days')), null, 'pending', null, null, 0);
    $installments->upsert($threeTimes, 3, 20.0, date('Y-m-d H:i:s', strtotime('+60 days')), null, 'failed', '651', null, 1);
    T::same(60.0, $paidAmount(), '40 comptant + 20 de première échéance');
    T::same(60.0, round($stats->dailyPaid(Settings::ENV_HOMOLOGATION, $currency, $today, $today)[$today]['amount'], 2), 'même règle pour le graphique');
    T::same(['outstanding' => 40.0, 'failed' => 1], $stats->installmentsOverview(Settings::ENV_HOMOLOGATION, $currency));
});
