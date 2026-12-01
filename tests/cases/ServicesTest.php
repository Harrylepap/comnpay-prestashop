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
use Afone\Comnpay\Service\IpnProcessor;
use Afone\Comnpay\Service\ReconciliationService;
use Afone\Comnpay\Service\RefundService;

/**
 * Crée une transaction de test et la met dans l'état voulu.
 *
 * @return array<string, mixed>
 */
function comnpay_test_transaction(string $status = 'pending', float $amount = 50.0, string $type = 'D', int $idCart = 0): array
{
    $repository = new TransactionRepository();
    $reference = T::ref();
    $id = $repository->create(1, $idCart, 0, $reference, Settings::ENV_HOMOLOGATION, $amount, 'EUR', $type);
    if ($status !== 'pending') {
        Db::getInstance()->update('comnpay_transaction', ['status' => pSQL($status)], '`id_comnpay_transaction` = ' . (int) $id);
    }

    return $repository->findByReference($reference);
}

function comnpay_test_refund_service(FakeApiClient $api): RefundService
{
    return new RefundService($api, new RefundRepository(), new Logger('debug', 0), 0);
}

T::test('transaction : une seule requête peut la traiter', function () {
    $repository = new TransactionRepository();
    $transaction = comnpay_test_transaction();
    $id = (int) $transaction['id_comnpay_transaction'];

    T::ok($repository->claimForProcessing($id), 'première réservation');
    T::ok(!$repository->claimForProcessing($id), 'seconde réservation concurrente');
    T::ok($repository->release($id), 'libération après un échec technique');
    T::ok($repository->claimForProcessing($id), 'nouvelle réservation après libération');
    T::ok($repository->markPaid($id, 0));
    T::ok(!$repository->claimForProcessing($id), 'une transaction payée ne se retraite pas');
    T::ok(!$repository->markRefused($id), 'une transaction payée ne devient pas refusée');
    T::ok(!$repository->markAbandoned($id));
    T::same('paid', T::status($transaction['reference']));
});

T::test('transaction : un traitement interrompu est repris après 5 minutes', function () {
    $repository = new TransactionRepository();
    $transaction = comnpay_test_transaction();
    $id = (int) $transaction['id_comnpay_transaction'];

    $repository->claimForProcessing($id);
    T::age($transaction['reference'], 240, 'date_upd');
    T::ok(!$repository->claimForProcessing($id), 'encore trop récent');
    T::age($transaction['reference'], 360, 'date_upd');
    T::ok($repository->claimForProcessing($id), 'traitement interrompu repris');
});

T::test('notification : rejets et refus sans création de commande', function () use ($module) {
    $processor = $module->ipnProcessor();
    $gateway = $module->gateway();
    $transaction = comnpay_test_transaction('pending', 19.12);
    $reference = $transaction['reference'];
    $valid = $gateway->buildNotification(Settings::ENV_HOMOLOGATION, $reference, 19.12, true);

    T::same([400, 'missing reference'], $processor->process(['result' => 'OK']));
    T::same([404, 'unknown transaction'], $processor->process(['idTransaction' => 'TEST-INCONNUE', 'result' => 'OK', 'sec' => 'x']));
    T::same([403, 'invalid signature'], $processor->process(['sec' => str_repeat('0', 128)] + $valid));
    T::same([403, 'invalid signature'], $processor->process(['montant' => '0.01'] + $valid), 'montant modifié sans recalcul de signature');
    T::same('pending', T::status($reference), 'aucun rejet ne doit changer l\'état');

    $wrongAmount = $gateway->buildNotification(Settings::ENV_HOMOLOGATION, $reference, 1.00, true);
    T::same([400, 'amount mismatch'], $processor->process($wrongAmount), 'montant différent mais correctement signé');
    T::same('error', T::status($reference));

    $other = comnpay_test_transaction('pending', 30.0);
    $refusal = $gateway->buildNotification(Settings::ENV_HOMOLOGATION, $other['reference'], 30.0, false);
    T::same([200, 'ok'], $processor->process($refusal));
    T::same('refused', T::status($other['reference']));
    T::same([200, 'ok'], $processor->process($refusal), 'refus rejoué');
    T::same('refused', T::status($other['reference']));

    $acceptedAfterRefusal = $gateway->buildNotification(Settings::ENV_HOMOLOGATION, $other['reference'], 30.0, true);
    T::same(409, $processor->process($acceptedAfterRefusal)[0], 'un accord après un refus n\'est pas traité automatiquement');
    T::same('refused', T::status($other['reference']));
});

T::test('notification : en 3 fois, le montant notifié est celui de la première échéance', function () use ($module) {
    T::ok(IpnProcessor::amountMatches('P3F', 57.44, 19.14), 'cas relevé en homologation : 57,44 € notifiés 19,14 €');
    T::ok(IpnProcessor::amountMatches('P3F', 57.44, 19.15), 'arrondi au plus proche');
    T::ok(IpnProcessor::amountMatches('P3F', 60.00, 20.00), 'division exacte');
    T::ok(IpnProcessor::amountMatches('P3F', 57.44, 57.44), 'montant complet');
    T::ok(!IpnProcessor::amountMatches('P3F', 57.44, 19.00), 'échéance trop faible');
    T::ok(!IpnProcessor::amountMatches('P3F', 57.44, 28.72), 'moitié de la commande');
    T::ok(!IpnProcessor::amountMatches('D', 57.44, 19.14), 'un débit immédiat exige le montant complet');
    T::ok(!IpnProcessor::amountMatches('PA', 57.44, 19.14), 'une pré-autorisation aussi');
    T::ok(IpnProcessor::amountMatches('D', 19.12, 19.12));

    $processor = $module->ipnProcessor();
    $gateway = $module->gateway();
    $transaction = comnpay_test_transaction('pending', 57.44, 'P3F');
    $wrong = $gateway->buildNotification(Settings::ENV_HOMOLOGATION, $transaction['reference'], 10.00, true);
    T::same([400, 'amount mismatch'], $processor->process($wrong), 'une échéance incohérente reste refusée');
    T::same('error', T::status($transaction['reference']));
});

T::test('pré-autorisation : clôture faite chez ComNpay reprise par le module', function () {
    $transactions = new TransactionRepository();
    $service = function (array $response) use ($transactions): CaptureService {
        return new CaptureService((new FakeApiClient())->willReturn('findPreauthorizations', $response), $transactions, new Logger('debug', 0), 0);
    };

    $partial = comnpay_test_transaction('authorized', 38.24, 'PA');
    $rows = FakeApiClient::rows([['fileNumber' => 'PA-EXT-1', 'amount' => 3824, 'status' => 'CLOSURE_OK', 'transactions' => [['ok' => 1, 'amount' => 2000]]]]);
    T::same(CaptureService::SYNC_CAPTURED, $service($rows)->syncWithGateway($partial));
    $after = $transactions->findByReference($partial['reference']);
    T::same('paid', $after['status']);
    T::same(20.0, (float) $after['amount'], 'le montant retenu est celui des débits, pas celui de l\'autorisation');
    T::same(38.24, (float) $after['authorized_amount']);
    T::same('PA-EXT-1', $after['file_number']);
    T::same(CaptureService::SYNC_OPEN, $service($rows)->syncWithGateway($after), 'une transaction déjà payée n\'est pas retraitée');

    $full = comnpay_test_transaction('authorized', 38.24, 'PA');
    $rows = FakeApiClient::rows([['fileNumber' => 'PA-EXT-2', 'amount' => 3824, 'status' => 'CLOSURE_OK', 'transactions' => []]]);
    T::same(CaptureService::SYNC_CAPTURED, $service($rows)->syncWithGateway($full));
    T::same(38.24, (float) $transactions->findByReference($full['reference'])['amount'], 'sans détail des débits, le montant autorisé est retenu');

    $cancelled = comnpay_test_transaction('authorized', 40.0, 'PA');
    T::same(CaptureService::SYNC_CANCELLED, $service(FakeApiClient::rows([['fileNumber' => 'PA-EXT-3', 'status' => 'ABORT']]))->syncWithGateway($cancelled));
    T::same('cancelled', T::status($cancelled['reference']));

    $open = comnpay_test_transaction('authorized', 40.0, 'PA');
    T::same(CaptureService::SYNC_OPEN, $service(FakeApiClient::rows([['fileNumber' => 'PA-EXT-4', 'status' => 'OPEN_OK']]))->syncWithGateway($open));
    T::same('authorized', T::status($open['reference']), 'un dossier encore ouvert ne change rien');

    T::same(CaptureService::SYNC_OPEN, $service(FakeApiClient::rows([['status' => 'CLOSURE_KO']]))->syncWithGateway($open), 'une clôture refusée laisse la pré-autorisation en attente');
    T::same('authorized', T::status($open['reference']));

    T::same(CaptureService::SYNC_UNAVAILABLE, $service(FakeApiClient::unknown())->syncWithGateway($open), 'sans réponse de ComNpay, rien ne change');
    T::same('authorized', T::status($open['reference']));
});

T::test('pré-autorisation : la moins récemment vérifiée passe en premier', function () {
    $transactions = new TransactionRepository();
    $first = comnpay_test_transaction('authorized', 10.0, 'PA');
    $second = comnpay_test_transaction('authorized', 10.0, 'PA');
    T::age($first['reference'], 7200, 'date_upd');
    T::age($second['reference'], 5400, 'date_upd');

    $references = function (int $seconds) use ($transactions, $first, $second): array {
        $mine = [$first['reference'], $second['reference']];

        return array_values(array_filter(array_column($transactions->findAuthorized($seconds, 500), 'reference'), function ($reference) use ($mine) {
            return in_array($reference, $mine, true);
        }));
    };
    T::same([$first['reference'], $second['reference']], $references(3600));
    T::same([$first['reference']], $references(6000), 'vérifiée trop récemment : attendra le tour suivant');

    $transactions->touch((int) $first['id_comnpay_transaction']);
    T::same([$second['reference']], $references(3600), 'une fois vérifiée, elle laisse passer les autres');
});

T::test('remboursement : accepté, partiel puis solde', function () {
    $api = (new FakeApiClient())
        ->willReturn('refund', FakeApiClient::operation(true, '200', 'Paiement accepte', '900001'))
        ->willReturn('refund', FakeApiClient::operation(true, '200', 'Paiement accepte', '900002'));
    $service = comnpay_test_refund_service($api);
    $refunds = new RefundRepository();
    $transaction = comnpay_test_transaction('paid', 28.72);
    $id = (int) $transaction['id_comnpay_transaction'];

    T::same(28.72, $service->refundableAmount($transaction));
    T::same(true, $service->refund($transaction, 8.72, 1, T::ref(), 'customer_request')[0]);
    T::same([Settings::ENV_HOMOLOGATION, $transaction['reference'], 872], $api->calls[0][1], 'montant envoyé en centimes');
    T::same(8.72, $refunds->refundedAmount($id));
    T::same(20.0, $service->refundableAmount($transaction));

    T::same(true, $service->refund($transaction, 20.0, 1, T::ref(), 'return')[0]);
    T::same(0.0, $service->refundableAmount($transaction));
    T::same(false, $service->refund($transaction, 0.01, 1, T::ref(), 'return')[0], 'plus rien à rembourser');
    T::same(2, count($api->callsTo('refund')), 'le dépassement ne doit pas appeler ComNpay');
    $rows = $refunds->findByTransaction($id);
    T::same(['failed', 'success', 'success'], array_column($rows, 'status'), 'le dépassement est tracé comme non effectué');
    T::same([null, '900002', '900001'], array_column($rows, 'gateway_reference'));
});

T::test('remboursement : arrondi des centimes', function () {
    foreach ([[19.99, 1999], [0.07, 7], [1.005, 101], [100.0, 10000], [33.33, 3333]] as [$amount, $cents]) {
        $api = (new FakeApiClient())->willReturn('refund', FakeApiClient::operation(true));
        comnpay_test_refund_service($api)->refund(comnpay_test_transaction('paid', 200.0), $amount, 1, T::ref(), 'goodwill');
        T::same($cents, $api->calls[0][1][2], "centimes pour $amount");
    }
});

T::test('remboursement : contrôles avant tout appel à ComNpay', function () {
    $api = new FakeApiClient();
    $service = comnpay_test_refund_service($api);
    $paid = comnpay_test_transaction('paid', 50.0);

    T::same(false, $service->refund($paid, 10.0, 1, T::ref(), '')[0], 'motif obligatoire');
    T::same(false, $service->refund($paid, 10.0, 1, T::ref(), 'nimporte')[0], 'motif inconnu');
    T::same(false, $service->refund($paid, 10.0, 1, T::ref(), 'other', '  ')[0], '« autre » exige un commentaire');
    T::same(false, $service->refund($paid, 0.0, 1, T::ref(), 'return')[0], 'montant nul');
    T::same(false, $service->refund($paid, -5.0, 1, T::ref(), 'return')[0], 'montant négatif');
    T::same(false, $service->refund($paid, 50.01, 1, T::ref(), 'return')[0], 'montant supérieur au paiement');
    T::same(false, $service->refund($paid, 10.0, 1, '', 'return')[0], 'clé de requête absente');
    foreach (['pending', 'refused', 'authorized', 'abandoned'] as $status) {
        T::same(false, $service->refund(comnpay_test_transaction($status), 10.0, 1, T::ref(), 'return')[0], "transaction $status");
    }
    T::same([], $api->calls, 'aucun appel à ComNpay ne doit partir');
});

T::test('remboursement : une demande rejouée ne rembourse qu\'une fois', function () {
    $api = (new FakeApiClient())->willReturn('refund', FakeApiClient::operation(true));
    $service = comnpay_test_refund_service($api);
    $transaction = comnpay_test_transaction('paid', 50.0);
    $key = T::ref();

    T::same(true, $service->refund($transaction, 10.0, 1, $key, 'return')[0]);
    T::same(false, $service->refund($transaction, 10.0, 1, $key, 'return')[0], 'même clé de requête');
    T::same(1, count($api->callsTo('refund')));
    T::same(10.0, (new RefundRepository())->refundedAmount((int) $transaction['id_comnpay_transaction']));
});

T::test('remboursement : refus de ComNpay et réponse douteuse', function () {
    $refunds = new RefundRepository();
    $api = (new FakeApiClient())
        ->willReturn('refund', FakeApiClient::operation(false, '263', 'Solde journalier insuffisant'))
        ->willReturn('refund', FakeApiClient::unknown());
    $service = comnpay_test_refund_service($api);
    $transaction = comnpay_test_transaction('paid', 50.0);
    $id = (int) $transaction['id_comnpay_transaction'];

    [$ok, $message] = $service->refund($transaction, 10.0, 1, T::ref(), 'return');
    T::same(false, $ok);
    T::ok(strpos($message, 'Solde journalier insuffisant') !== false, 'le motif de ComNpay doit être restitué');
    T::same(50.0, $service->refundableAmount($transaction), 'un refus ne réserve rien');

    T::same(false, $service->refund($transaction, 15.0, 1, T::ref(), 'return')[0]);
    $unknown = $refunds->findByTransaction($id)[0];
    T::same('unknown', $unknown['status']);
    T::same(35.0, $service->refundableAmount($transaction), 'le montant douteux reste réservé');
    T::same(0.0, $refunds->refundedAmount($id), 'mais il n\'est pas compté comme remboursé');

    T::ok($service->resolveUnknown($transaction, (int) $unknown['id_comnpay_refund'], false, 1));
    T::same(50.0, $service->refundableAmount($transaction), 'tranché « non effectué » : le montant est libéré');
    T::ok(!$service->resolveUnknown($transaction, (int) $unknown['id_comnpay_refund'], true, 1), 'on ne tranche qu\'une fois');
});

T::test('rattrapage : refus, abandon, attente et indisponibilité', function () use ($module) {
    $build = function (FakeApiClient $api) use ($module) {
        return new ReconciliationService($api, $module->gateway(), $module->ipnProcessor(), new TransactionRepository(), new RefundRepository(), new Logger('debug', 0));
    };
    $failed = ['type' => 'D', 'ok' => 0, 'amount' => 5000, 'responseCode' => '207', 'transactionId' => 1];

    $recent = comnpay_test_transaction();
    T::same(ReconciliationService::OUTCOME_PENDING, $build((new FakeApiClient())->willReturn('findPayments', FakeApiClient::rows([$failed])))->reconcile($recent));
    T::same('pending', T::status($recent['reference']), 'refus récent : on attend');

    $old = comnpay_test_transaction();
    T::age($old['reference'], 2000);
    $old = (new TransactionRepository())->findByReference($old['reference']);
    T::same(ReconciliationService::OUTCOME_REFUSED, $build((new FakeApiClient())->willReturn('findPayments', FakeApiClient::rows([$failed])))->reconcile($old));
    T::same('refused', T::status($old['reference']));

    $lost = comnpay_test_transaction();
    T::age($lost['reference'], 90000);
    $lost = (new TransactionRepository())->findByReference($lost['reference']);
    T::same(ReconciliationService::OUTCOME_ABANDONED, $build((new FakeApiClient())->willReturn('findPayments', FakeApiClient::rows([])))->reconcile($lost));
    T::same('abandoned', T::status($lost['reference']));

    $down = comnpay_test_transaction();
    T::age($down['reference'], 90000);
    $down = (new TransactionRepository())->findByReference($down['reference']);
    T::same(ReconciliationService::OUTCOME_UNAVAILABLE, $build((new FakeApiClient())->willReturn('findPayments', FakeApiClient::unknown()))->reconcile($down));
    T::same('pending', T::status($down['reference']), 'ComNpay injoignable : rien ne change');

    $mismatch = comnpay_test_transaction('pending', 50.0);
    $wrong = ['type' => 'D', 'ok' => 1, 'amount' => 4000, 'responseCode' => '200', 'transactionId' => 2];
    T::same(ReconciliationService::OUTCOME_MISMATCH, $build((new FakeApiClient())->willReturn('findPayments', FakeApiClient::rows([$wrong])))->reconcile($mismatch));
    T::same('error', T::status($mismatch['reference']), 'montant différent : pas de commande, intervention humaine');

    $done = comnpay_test_transaction('refused');
    $api = new FakeApiClient();
    T::same(ReconciliationService::OUTCOME_UNCHANGED, $build($api)->reconcile($done));
    T::same([], $api->calls, 'une transaction déjà tranchée n\'interroge pas ComNpay');
});

T::test('rattrapage : remboursements saisis hors du module', function () use ($module) {
    $refunds = new RefundRepository();
    $transaction = comnpay_test_transaction('paid', 50.0);
    $id = (int) $transaction['id_comnpay_transaction'];
    $rows = [
        ['type' => 'D', 'ok' => 1, 'amount' => 5000, 'transactionId' => 100],
        ['type' => 'C', 'ok' => 1, 'amount' => 1000, 'transactionId' => 101],
        ['type' => 'C', 'ok' => 1, 'amount' => 500, 'transactionId' => 102],
        ['type' => 'C', 'ok' => 0, 'amount' => 700, 'transactionId' => 103],
    ];

    // Un remboursement du module resté sans réponse (5,00) correspond au crédit 102.
    $unknownApi = (new FakeApiClient())->willReturn('refund', FakeApiClient::unknown());
    comnpay_test_refund_service($unknownApi)->refund($transaction, 5.0, 1, T::ref(), 'return');

    $api = (new FakeApiClient())
        ->willReturn('findPayments', FakeApiClient::rows($rows))
        ->willReturn('findPayments', FakeApiClient::rows($rows));
    $service = new ReconciliationService($api, $module->gateway(), $module->ipnProcessor(), new TransactionRepository(), $refunds, new Logger('debug', 0));

    T::same(2, $service->syncRefunds($transaction), 'deux crédits acceptés inconnus du module');
    T::same(15.0, $refunds->refundedAmount($id));
    T::same(15.0, $refunds->committedAmount($id), 'le remboursement douteux est régularisé, pas compté deux fois');
    $byReference = array_column($refunds->findByTransaction($id), null, 'gateway_reference');
    T::same('external', $byReference['101']['reason']);
    T::same('return', $byReference['102']['reason'], 'la demande du module garde son motif');
    T::ok(!isset($byReference['103']), 'un crédit refusé n\'est pas repris');

    T::same(0, $service->syncRefunds($transaction), 'une seconde vérification n\'ajoute rien');
    T::same(15.0, $refunds->refundedAmount($id));
});

T::test('pré-autorisation : encaissement partiel et annulation', function () {
    $transactions = new TransactionRepository();

    $api = (new FakeApiClient())
        ->willReturn('findPreauthorizations', FakeApiClient::rows([['fileNumber' => 'PA2026-1', 'status' => 'OPEN_OK']]))
        ->willReturn('closePreauthorization', FakeApiClient::operation(true, '000', 'Traitement ok'));
    $service = new CaptureService($api, $transactions, new Logger('debug', 0), 0);
    $authorized = comnpay_test_transaction('authorized', 80.0, 'PA');

    T::same(false, $service->capture($authorized, 80.01, 1)[0], 'plus que le montant autorisé');
    T::same(false, $service->capture($authorized, 0.0, 1)[0], 'montant nul');
    T::same([], $api->calls);

    T::same(true, $service->capture($authorized, 60.0, 1)[0]);
    T::same([Settings::ENV_HOMOLOGATION, 'PA2026-1', $authorized['reference'], 6000], $api->callsTo('closePreauthorization')[0][1]);
    $after = $transactions->findByReference($authorized['reference']);
    T::same('paid', $after['status']);
    T::same(60.0, (float) $after['amount'], 'le montant payé devient le montant encaissé');
    T::same(80.0, (float) $after['authorized_amount']);
    T::same('PA2026-1', $after['file_number']);
    T::same(false, $service->capture($after, 10.0, 1)[0], 'on n\'encaisse qu\'une fois');

    $api = (new FakeApiClient())
        ->willReturn('findPreauthorizations', FakeApiClient::rows([['fileNumber' => 'PA2026-2']]))
        ->willReturn('closePreauthorization', FakeApiClient::operation(true, '000', 'Traitement ok'));
    $toCancel = comnpay_test_transaction('authorized', 40.0, 'PA');
    T::same(true, (new CaptureService($api, $transactions, new Logger('debug', 0), 0))->cancel($toCancel, 1)[0]);
    T::same(0, $api->callsTo('closePreauthorization')[0][1][3], 'annulation = clôture à 0');
    T::same('cancelled', T::status($toCancel['reference']));

    $api = (new FakeApiClient())
        ->willReturn('findPreauthorizations', FakeApiClient::rows([]))
        ->willReturn('closePreauthorization', FakeApiClient::operation(false, '241', 'Dossier inconnu'));
    $refused = comnpay_test_transaction('authorized', 40.0, 'PA');
    [$ok, $message] = (new CaptureService($api, $transactions, new Logger('debug', 0), 0))->capture($refused, 40.0, 1);
    T::same(false, $ok);
    T::ok(strpos($message, 'Dossier inconnu') !== false);
    T::same('authorized', T::status($refused['reference']), 'un refus laisse la pré-autorisation en l\'état');
});
