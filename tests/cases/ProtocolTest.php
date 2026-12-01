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
use Afone\Comnpay\Gateway\HostedPage;
use Afone\Comnpay\Gateway\Signer;
use Afone\Comnpay\Log\Logger;
use Afone\Comnpay\Service\ReconciliationService as R;

T::test('signature : vecteur de référence', function () {
    // sha512(base64("12.50|DEMO|REF-1|DEMO")), calculé indépendamment du module.
    T::same(
        'd0f69c890e811f8e68442144c701236068720d7767e3a78302f4c78ac8a1bd0503ebd4145ae6b76d38faa9c397f5e2d2c884ab6848fed3d76bfc0b14b1e12e85',
        Signer::sign(['amount' => '12.50', 'serialNumber' => 'DEMO', 'transactionId' => 'REF-1'], 'DEMO')
    );
});

T::test('signature : vérification d\'une notification', function () {
    $payload = ['idTpe' => 'HOM-1', 'idTransaction' => 'REF-1', 'montant' => '19.12', 'result' => 'OK'];
    $sec = Signer::sign($payload, 'cle');

    T::ok(Signer::verify($payload + ['sec' => $sec], 'cle'), 'signature valide refusée');
    T::ok(Signer::verify($payload + ['sec' => strtoupper($sec)], 'cle'), 'ComNpay envoie la signature en majuscules');
    T::ok(!Signer::verify($payload + ['sec' => $sec], 'autre-cle'), 'mauvaise clé acceptée');
    T::ok(!Signer::verify(['montant' => '0.01'] + $payload + ['sec' => $sec], 'cle'), 'montant modifié accepté');
    T::ok(!Signer::verify($payload, 'cle'), 'notification sans signature acceptée');
    T::ok(!Signer::verify($payload + ['sec' => $sec], ''), 'clé vide acceptée');
    T::ok(!Signer::verify(['idTpe' => ['x']] + $payload + ['sec' => $sec], 'cle'), 'valeur tableau acceptée');
    // L'ordre des champs entre dans la signature.
    T::ok(!Signer::verify(array_reverse($payload, true) + ['sec' => $sec], 'cle'), 'ordre des champs ignoré');
});

T::test('formulaire de paiement : champs, ordre et signature', function () use ($module) {
    $settings = $module->settings();
    $fields = $module->gateway()->buildFields(
        Settings::ENV_HOMOLOGATION, Settings::TYPE_THREE_TIMES, 'REF-9', 150.5, 'eur', 'FR', 'Ma boutique',
        'https://shop/ok', 'https://shop/nok', 'https://shop/ipn',
        ['customer' => ['lastName' => 'Durand', 'email' => 'a@b.fr'], 'caddy' => [], 'inconnu' => ['x' => 1]]
    );

    T::same(
        ['amount', 'serialNumber', 'transactionId', 'commandId', 'currency', 'lang', 'productName', 'urlOK', 'urlNOK', 'urlIPN', 'transactionType', 'customer', 'sec'],
        array_keys($fields)
    );
    T::same('150.50', $fields['amount']);
    T::same('EUR', $fields['currency']);
    T::same('fr', $fields['lang']);
    T::same('P3F', $fields['transactionType']);
    T::same($settings->tpeId(Settings::ENV_HOMOLOGATION), $fields['serialNumber']);
    T::same(['lastName' => 'Durand', 'email' => 'a@b.fr'], json_decode(base64_decode($fields['customer']), true));

    $sec = $fields['sec'];
    unset($fields['sec']);
    T::same(Signer::sign($fields, $settings->secretKey(Settings::ENV_HOMOLOGATION)), $sec);
    T::ok(!in_array($settings->secretKey(Settings::ENV_HOMOLOGATION), $fields, true), 'la clé secrète ne doit jamais figurer dans le formulaire');
});

T::test('formulaire de paiement : langue inconnue et montants', function () use ($module) {
    $fields = $module->gateway()->buildFields(Settings::ENV_HOMOLOGATION, 'D', 'REF', 1999.999, 'EUR', 'zz', 'x', 'a', 'b', 'c');
    T::same('fr', $fields['lang']);
    T::same('2000.00', $fields['amount']);
    T::same('0.10', HostedPage::formatAmount(0.1));
    T::same('1234.50', HostedPage::formatAmount(1234.5));
});

T::test('notification reconstituée : reconnue par la vérification', function () use ($module) {
    $gateway = $module->gateway();
    $accepted = $gateway->buildNotification(Settings::ENV_HOMOLOGATION, 'REF-1', 19.12, true);
    $refused = $gateway->buildNotification(Settings::ENV_HOMOLOGATION, 'REF-1', 19.12, false);

    T::same(['idTpe', 'idTransaction', 'montant', 'result', 'sec'], array_keys($accepted));
    T::same('OK', $accepted['result']);
    T::same('KO', $refused['result']);
    T::same('19.12', $accepted['montant']);
    T::ok($gateway->verifyNotification($accepted, Settings::ENV_HOMOLOGATION));
    T::ok($gateway->verifyNotification($refused, Settings::ENV_HOMOLOGATION));
    T::ok(!$gateway->verifyNotification(['result' => 'OK'] + $refused, Settings::ENV_HOMOLOGATION), 'un refus transformé en accord doit être rejeté');
});

T::test('journal : données sensibles masquées', function () {
    $masked = Logger::mask([
        'sec' => 'ABC', 'key' => 'k', 'montant' => '10.00',
        'champs' => ['customer' => 'base64', 'caddy' => 'x', 'cardholderAccount' => 'y', 'urlIPN' => 'https://x'],
        'reponse' => ['transaction' => ['cardAlias' => 'A', 'cardTruncatedNumber' => '2221XXXX', 'cardEndDate' => '2612', 'amount' => 100]],
    ]);

    T::same('***', $masked['sec']);
    T::same('***', $masked['key']);
    T::same('10.00', $masked['montant']);
    T::same('***', $masked['champs']['customer']);
    T::same('***', $masked['champs']['caddy']);
    T::same('***', $masked['champs']['cardholderAccount']);
    T::same('https://x', $masked['champs']['urlIPN']);
    T::same('***', $masked['reponse']['transaction']['cardAlias']);
    T::same('***', $masked['reponse']['transaction']['cardTruncatedNumber']);
    T::same('***', $masked['reponse']['transaction']['cardEndDate']);
    T::same(100, $masked['reponse']['transaction']['amount']);

    // Les codes de réponse et les mots voisins ne doivent pas être masqués par excès.
    $kept = Logger::mask(['responseCode' => '200', 'panier' => 12, 'nb_cles_modifiees' => 1, 'secretKey' => 'x', 'CVV' => '123']);
    T::same('200', $kept['responseCode'], '« responseCode » contient « sec » mais n\'est pas sensible');
    T::same(12, $kept['panier']);
    T::same(1, $kept['nb_cles_modifiees']);
    T::same('***', $kept['secretKey']);
    T::same('***', $kept['CVV']);
});

T::test('rattrapage : décision à partir de la réponse de ComNpay', function () {
    $debit = ['type' => 'D', 'ok' => 1, 'amount' => 1912, 'responseCode' => '200'];
    $failed = ['type' => 'D', 'ok' => 0, 'amount' => 1912, 'responseCode' => '207'];
    $credit = ['type' => 'C', 'ok' => 1, 'amount' => 500, 'responseCode' => '200'];
    $running = ['type' => 'D', 'ok' => 0, 'amount' => 1912, 'responseCode' => '299'];
    $minute = 60;
    $hour = 3600;

    T::same(R::OUTCOME_PAID, R::decide('D', [$debit], $minute, 1912), 'débit accepté');
    T::same(R::OUTCOME_PAID, R::decide('D', [$credit, $failed, $debit], $minute, 1912), 'accepté après un refus');
    T::same(R::OUTCOME_MISMATCH, R::decide('D', [$debit], $minute, 2000), 'montant différent');
    T::same(R::OUTCOME_PAID, R::decide('P3F', [['type' => 'P3F', 'ok' => 1, 'amount' => 5000]], $minute, 15000), 'première échéance du 3 fois');
    T::same(R::OUTCOME_PENDING, R::decide('D', [$failed], $minute, 1912), 'refus récent : le client peut retenter');
    T::same(R::OUTCOME_REFUSED, R::decide('D', [$failed], $hour, 1912), 'refus ancien');
    T::same(R::OUTCOME_PENDING, R::decide('D', [$running, $failed], $hour, 1912), 'transaction en cours chez ComNpay');
    T::same(R::OUTCOME_PENDING, R::decide('D', [], $hour, 1912), 'aucune trace, moins de 24 h');
    T::same(R::OUTCOME_ABANDONED, R::decide('D', [], 25 * $hour, 1912), 'aucune trace après 24 h');
    T::same(R::OUTCOME_ABANDONED, R::decide('D', [$credit], 25 * $hour, 1912), 'un crédit seul n\'est pas un paiement');

    T::same(R::OUTCOME_PAID, R::decide('PA', [['status' => 'OPEN_OK', 'fileNumber' => 'F1']], $minute, 1912), 'pré-autorisation ouverte');
    T::same(R::OUTCOME_PENDING, R::decide('PA', [['status' => 'OPEN_KO']], $minute, 1912), 'pré-autorisation refusée récemment');
    T::same(R::OUTCOME_REFUSED, R::decide('PA', [['status' => 'OPEN_KO']], $hour, 1912), 'pré-autorisation refusée');
    T::same(R::OUTCOME_ABANDONED, R::decide('PA', [], 25 * $hour, 1912), 'pré-autorisation jamais ouverte');
});

T::test('adresse publique de notification : saisie, et homologation uniquement', function () use ($module) {
    T::same('', Settings::normalizePublicBaseUrl('  '), 'saisie vide');
    T::same('https://exemple.trycloudflare.com', Settings::normalizePublicBaseUrl(' https://Exemple.TryCloudflare.com/ '), 'domaine nettoyé');
    T::same('https://exemple.test:8443', Settings::normalizePublicBaseUrl('https://exemple.test:8443'), 'port conservé');
    T::same(null, Settings::normalizePublicBaseUrl('http://exemple.test'), 'HTTP refusé');
    T::same(null, Settings::normalizePublicBaseUrl('exemple.test'), 'sans protocole');
    T::same(null, Settings::normalizePublicBaseUrl('https://exemple.test/chemin'), 'chemin refusé');
    T::same(null, Settings::normalizePublicBaseUrl('https://exemple.test/?a=1'), 'paramètres refusés');
    T::same(null, Settings::normalizePublicBaseUrl('https://utilisateur:secret@exemple.test'), 'identifiants refusés');

    $settings = new Settings();
    $shopUrl = '';
    T::withConfig([Settings::KEY_IPN_PUBLIC_URL => ''], function () use ($module, &$shopUrl) {
        $shopUrl = $module->ipnUrl();
    });
    T::ok($shopUrl !== '');
    T::ok(strpos($shopUrl, 'exemple.trycloudflare.com') === false);

    T::withConfig([Settings::KEY_ENV => Settings::ENV_HOMOLOGATION, Settings::KEY_IPN_PUBLIC_URL => 'https://exemple.trycloudflare.com'], function () use ($module, $settings, $shopUrl) {
        T::same('https://exemple.trycloudflare.com', $settings->ipnPublicBaseUrl());
        $url = $module->ipnUrl();
        T::ok(strpos($url, 'https://exemple.trycloudflare.com/') === 0, 'le domaine public remplace celui de la boutique');
        T::same(parse_url($shopUrl, PHP_URL_PATH), parse_url($url, PHP_URL_PATH), 'le chemin de la boutique est conservé');
        T::same(parse_url($shopUrl, PHP_URL_QUERY), parse_url($url, PHP_URL_QUERY), 'ses paramètres aussi');
    });
    T::withConfig([Settings::KEY_ENV => Settings::ENV_PRODUCTION, Settings::KEY_IPN_PUBLIC_URL => 'https://exemple.trycloudflare.com'], function () use ($module, $settings, $shopUrl) {
        T::same('', $settings->ipnPublicBaseUrl(), 'ignorée en production');
        T::same($shopUrl, $module->ipnUrl(), 'en production, toujours le domaine de la boutique');
    });
    T::withConfig([Settings::KEY_ENV => Settings::ENV_HOMOLOGATION, Settings::KEY_IPN_PUBLIC_URL => 'http://exemple.test/chemin'], function () use ($module, $settings, $shopUrl) {
        T::same('', $settings->ipnPublicBaseUrl(), 'une valeur invalide en base est ignorée');
        T::same($shopUrl, $module->ipnUrl());
    });
});

T::test('écrans d\'administration : la traduction ne dépend pas de la version de PrestaShop', function () {
    // PrestaShop 9 a retiré l() des contrôleurs d'administration : ceux du module doivent porter la leur.
    foreach (['Transactions', 'Logs', 'Dashboard'] as $screen) {
        $class = 'AdminComnpay' . $screen . 'Controller';
        $file = dirname(__DIR__, 2) . '/controllers/admin/' . $class . '.php';
        require_once $file;
        if (strpos((string) file_get_contents($file), '$this->l(') === false) {
            continue;
        }
        T::ok(method_exists($class, 'l'), $class . ' appelle l() sans la définir');
        T::same($class, (new ReflectionMethod($class, 'l'))->getDeclaringClass()->getName(), $class . ' doit définir sa propre méthode l()');
    }
});

T::test('devise : seul l\'euro est accepté', function () {
    T::ok(Settings::supportsCurrencyIso('EUR'));
    T::ok(Settings::supportsCurrencyIso(' eur '), 'casse et espaces ignorés');
    T::ok(!Settings::supportsCurrencyIso('USD'));
    T::ok(!Settings::supportsCurrencyIso('GBP'));
    T::ok(!Settings::supportsCurrencyIso('CHF'));
    T::ok(!Settings::supportsCurrencyIso(''));
});

T::test('multiboutique : sans effet sur une boutique unique', function () {
    if (Shop::isFeatureActive()) {
        return;
    }
    $context = Shop::getContext();
    $idShop = (int) Context::getContext()->shop->id;
    Settings::enterShop(1);
    Settings::enterShop(999);
    Settings::enterShop(0);
    T::same($context, Shop::getContext(), 'le contexte de boutique ne change pas');
    T::same($idShop, (int) Context::getContext()->shop->id);
});

T::test('simulation IPN : uniquement en homologation', function () {
    $settings = new Settings();

    T::withConfig([Settings::KEY_ENV => Settings::ENV_HOMOLOGATION, Settings::KEY_SIMULATE_IPN => 1], function () use ($settings) {
        T::ok($settings->simulatesIpn(Settings::ENV_HOMOLOGATION), 'devrait simuler en homologation');
        T::ok(!$settings->simulatesIpn(Settings::ENV_PRODUCTION), 'ne doit jamais simuler une transaction de production');
    });
    T::withConfig([Settings::KEY_ENV => Settings::ENV_PRODUCTION, Settings::KEY_SIMULATE_IPN => 1], function () use ($settings) {
        T::ok(!$settings->simulatesIpn(Settings::ENV_PRODUCTION), 'ne doit pas simuler en production');
        T::ok(!$settings->simulatesIpn(Settings::ENV_HOMOLOGATION), 'boutique en production : aucune simulation, même pour une ancienne transaction d\'homologation');
    });
    T::withConfig([Settings::KEY_ENV => Settings::ENV_HOMOLOGATION, Settings::KEY_SIMULATE_IPN => 0], function () use ($settings) {
        T::ok(!$settings->simulatesIpn(Settings::ENV_HOMOLOGATION), 'réglage désactivé');
    });
});

T::test('réglages : paiement en 3 fois et droits', function () use ($module) {
    $settings = new Settings();

    T::withConfig([Settings::KEY_P3F_ENABLED => 1, Settings::KEY_P3F_MIN => 100, Settings::KEY_P3F_MAX => 500], function () use ($settings) {
        T::ok(!$settings->offersThreeTimes(99.99), 'sous le minimum');
        T::ok($settings->offersThreeTimes(100.0));
        T::ok($settings->offersThreeTimes(500.0));
        T::ok(!$settings->offersThreeTimes(500.01), 'au-dessus du maximum');
    });
    T::withConfig([Settings::KEY_P3F_ENABLED => 0, Settings::KEY_P3F_MIN => 0, Settings::KEY_P3F_MAX => 0], function () use ($settings) {
        T::ok(!$settings->offersThreeTimes(200.0), 'désactivé');
    });
    T::withConfig([Settings::KEY_P3F_ENABLED => 1, Settings::KEY_P3F_MIN => 10, Settings::KEY_P3F_MAX => 0], function () use ($settings) {
        T::ok(!$settings->offersThreeTimes(49.99), 'ComNpay refuse le 3 fois sous 50 €, quel que soit le réglage');
        T::ok($settings->offersThreeTimes(50.0));
    });

    $admin = new Employee();
    $admin->id_profile = (int) _PS_ADMIN_PROFILE_;
    $clerk = new Employee();
    $clerk->id_profile = 4;

    T::withConfig([Settings::KEY_REFUND_PROFILES => '3', Settings::KEY_REFUND_MAX => 50], function () use ($module, $admin, $clerk) {
        T::same(null, $module->moneyActionDenial($admin, 9999.0), 'le SuperAdmin n\'est ni filtré ni plafonné');
        T::ok($module->moneyActionDenial($clerk, 10.0) !== null, 'profil non autorisé');
        $clerk->id_profile = 3;
        T::same(null, $module->moneyActionDenial($clerk, 50.0), 'profil autorisé, sous le plafond');
        T::ok($module->moneyActionDenial($clerk, 50.01) !== null, 'au-dessus du plafond');
    });
    T::withConfig([Settings::KEY_REFUND_PROFILES => '', Settings::KEY_REFUND_MAX => 0], function () use ($module, $clerk) {
        T::same(null, $module->moneyActionDenial($clerk, 9999.0), 'sans restriction configurée');
    });
});
