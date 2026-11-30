<?php

use Afone\Comnpay\Config\Settings;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Repository\InstallmentRepository;
use Afone\Comnpay\Repository\RefundRepository;
use Afone\Comnpay\Repository\TransactionRepository;
use Afone\Comnpay\Service\InstallmentService;
use Afone\Comnpay\Service\Notifier;
use Afone\Comnpay\Service\RefundService;

/**
 * Notifier dont l'envoi est intercepté : $sent reçoit chaque message au lieu de le poster.
 */
function comnpay_test_notifier(array &$sent): Notifier
{
    return new Notifier(new Settings(), new Logger('debug', 0), static function ($idLang, $template, $subject, $vars, $to, $toName) use (&$sent) {
        $sent[] = ['lang' => $idLang, 'template' => $template, 'subject' => $subject, 'vars' => $vars, 'to' => $to, 'name' => $toName];

        return true;
    });
}

T::test('alertes : destinataire, contenu et envoi unique', function () {
    $sent = [];
    $notifier = comnpay_test_notifier($sent);
    $transaction = comnpay_test_transaction('paid', 87.0, Settings::TYPE_THREE_TIMES);

    T::withConfig([Settings::KEY_ALERTS_ENABLED => 1, Settings::KEY_ALERT_EMAIL => 'compta@exemple.test'], function () use ($notifier, $transaction, &$sent) {
        T::ok($notifier->alertMerchant('installment_failed', $transaction, ['term' => 2, 'amount' => '29,00 EUR', 'detail' => '[651] Provision insuffisante'], '2'));
        T::same(1, count($sent));
        T::same('compta@exemple.test', $sent[0]['to']);
        T::same('comnpay_alert', $sent[0]['template']);
        T::ok(strpos($sent[0]['subject'], '[ComNpay]') === 0);
        T::same($transaction['reference'], $sent[0]['vars']['{transaction_reference}']);
        T::ok(strpos($sent[0]['vars']['{alert_message}'], 'n° 2') !== false || strpos($sent[0]['vars']['{alert_message}'], 'no. 2') !== false, 'numéro d\'échéance dans le message');
        T::ok(strpos($sent[0]['vars']['{alert_message}'], 'Provision insuffisante') !== false, 'réponse de la banque dans le message');
        T::ok(strpos($sent[0]['vars']['{alert_message}'], '%') === false, 'toutes les variables du texte sont remplacées');

        T::ok(!$notifier->alertMerchant('installment_failed', $transaction, ['term' => 2], '2'), 'la même alerte ne part pas deux fois');
        T::ok($notifier->alertMerchant('installment_failed', $transaction, ['term' => 3], '3'), 'une autre échéance est une autre alerte');
        T::same(2, count($sent));
        T::ok(!$notifier->alertMerchant('type_inconnu', $transaction), 'type d\'alerte inconnu');
    });

    T::withConfig([Settings::KEY_ALERTS_ENABLED => 1, Settings::KEY_ALERT_EMAIL => ''], function () use ($notifier, &$sent) {
        $notifier->alertMerchant('amount_mismatch', comnpay_test_transaction('error', 10.0), ['detail' => '9.00 ≠ 10.00']);
        T::same((string) Configuration::get('PS_SHOP_EMAIL'), end($sent)['to'], 'sans adresse dédiée, l\'alerte va à l\'adresse de la boutique');
    });

    T::withConfig([Settings::KEY_ALERTS_ENABLED => 0], function () use ($notifier, &$sent) {
        $before = count($sent);
        T::ok(!$notifier->alertMerchant('amount_mismatch', comnpay_test_transaction('error', 10.0)));
        T::same($before, count($sent), 'alertes désactivées');
    });
});

T::test('alertes : échéance refusée et remboursement douteux préviennent le commerçant', function () {
    $sent = [];
    $notifier = comnpay_test_notifier($sent);
    $failed = ['ok' => 0, 'transactionDate' => date('YmdHis'), 'responseCode' => '651', 'message' => 'Provision insuffisante', 'retries' => 1];
    $first = ['ok' => 1, 'transactionDate' => date('YmdHis'), 'responseCode' => '200'];

    T::withConfig([Settings::KEY_ALERTS_ENABLED => 1, Settings::KEY_ALERT_EMAIL => 'alerte@exemple.test'], function () use ($notifier, $failed, $first, &$sent) {
        $transaction = comnpay_test_transaction('paid', 51.60, Settings::TYPE_THREE_TIMES);
        $api = (new FakeApiClient())
            ->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$first, $failed, []])]))
            ->willReturn('findInstallmentFiles', FakeApiClient::rows([comnpay_test_pnf_file([$first, $failed, []])]));
        $service = (new InstallmentService($api, new InstallmentRepository(), new TransactionRepository(), new Logger('debug', 0)))->setNotifier($notifier);

        $service->sync($transaction);
        T::same(1, count($sent), 'une alerte pour l\'échéance refusée');
        T::ok(strpos($sent[0]['vars']['{alert_message}'], '17,20 EUR') !== false, 'montant de l\'échéance, pas de la commande');
        $service->sync($transaction);
        T::same(1, count($sent), 'pas de nouvelle alerte à la relecture');

        $paid = comnpay_test_transaction('paid', 50.0);
        $refunds = (new RefundService((new FakeApiClient())->willReturn('refund', FakeApiClient::unknown()), new RefundRepository(), new Logger('debug', 0), 0))->setNotifier($notifier);
        $refunds->refund($paid, 12.5, 1, T::ref(), 'return');
        T::same(2, count($sent), 'une alerte pour le remboursement à vérifier');
        T::ok(strpos($sent[1]['vars']['{alert_message}'], '12,50 EUR') !== false);
    });
});

T::test('e-mails : les modèles existent dans chaque langue et n\'ont pas de variable orpheline', function () {
    $expected = [
        'comnpay_alert' => ['{alert_title}', '{alert_message}', '{transaction_reference}', '{order_name}', '{amount}', '{environment}'],
        'comnpay_preauthorization' => ['{firstname}', '{lastname}', '{order_name}', '{amount}'],
        'comnpay_installments' => ['{firstname}', '{lastname}', '{order_name}', '{amount}'],
    ];
    $provided = ['{shop_name}', '{shop_url}', '{shop_logo}', '{schedule_html}', '{schedule_txt}'];

    foreach (['fr', 'en'] as $iso) {
        foreach ($expected as $template => $variables) {
            foreach (['html', 'txt'] as $extension) {
                $file = _PS_MODULE_DIR_ . "comnpay/mails/$iso/$template.$extension";
                T::ok(is_file($file), "modèle manquant : $iso/$template.$extension");
                $content = (string) file_get_contents($file);
                foreach ($variables as $variable) {
                    T::ok(strpos($content, $variable) !== false, "$iso/$template.$extension n'utilise pas $variable");
                }
                preg_match_all('/\{[a-z_]+\}/', $content, $used);
                $unknown = array_diff(array_unique($used[0]), $variables, $provided);
                T::same([], array_values($unknown), "variable inconnue dans $iso/$template.$extension");
            }
        }
    }
});
