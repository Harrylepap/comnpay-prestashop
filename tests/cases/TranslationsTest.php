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

/**
 * Textes traduisibles relevés dans le code du module.
 *
 * @return array<int, array{source: string, text: string, file: string}>
 */
function comnpay_test_translatable_strings(): array
{
    $root = _PS_MODULE_DIR_ . 'comnpay/';
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        $relative = substr($path, strlen($root));
        $extension = $file->getExtension();
        if (!in_array($extension, ['php', 'tpl'], true)
            || $file->getFilename() === 'index.php'
            || preg_match('#^(tests|mails|translations|docs|\.git|\.github)/#', $relative)
        ) {
            continue;
        }

        $pattern = $extension === 'php' ? "/->l\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/" : "/\\{l s='((?:[^'\\\\]|\\\\.)*)'/";
        preg_match_all($pattern, (string) file_get_contents($path), $matches);
        foreach ($matches[1] as $raw) {
            $found[] = [
                // Même règle que PrestaShop : nom du fichier sans extension, en minuscules.
                'source' => strtolower($file->getBasename('.' . $extension)),
                'text' => str_replace("\\'", "'", $raw),
                'file' => $relative,
            ];
        }
    }

    return $found;
}

T::test('traductions : les textes du code sont en anglais', function () {
    $strings = comnpay_test_translatable_strings();
    T::ok(count($strings) > 200, 'trop peu de textes relevés : le relevé est probablement cassé');

    foreach ($strings as $string) {
        T::ok(
            !preg_match('/[éèêëàâùûçôîïÉÈÀÇ«»]/u', $string['text']),
            'texte source en français dans ' . $string['file'] . ' : ' . $string['text']
        );
    }
});

T::test('traductions : chaque texte a sa traduction française', function () {
    $identical = [];
    // Mots identiques dans les deux langues : il est normal qu'ils ne changent pas.
    $same = ['ComNpay', 'ID', 'Date', 'Type', 'Message', 'Production', 'Transactions', 'E-mails'];

    // Seul le français est interrogé ici : PrestaShop garde les traductions chargées pour toute la
    // durée du processus, si bien qu'une seconde langue ne peut pas être vérifiée dans le même script.
    foreach (comnpay_test_translatable_strings() as $string) {
        $french = Translate::getModuleTranslation('comnpay', $string['text'], $string['source'], null, false, 'fr-FR', true, false);
        if ($french === $string['text'] && !in_array($string['text'], $same, true)) {
            $identical[] = $string['file'] . ' : ' . $string['text'];
        }
    }

    T::same([], array_values(array_unique($identical)), 'textes sans traduction française');
});

T::test('traductions : les variables sont conservées dans la traduction', function () {
    foreach (comnpay_test_translatable_strings() as $string) {
        $french = Translate::getModuleTranslation('comnpay', $string['text'], $string['source'], null, false, 'fr-FR', true, false);
        $pattern = '/%(?:\d+\$)?[sd]|%[a-z]+%/';
        preg_match_all($pattern, $string['text'], $inEnglish);
        preg_match_all($pattern, $french, $inFrench);
        sort($inEnglish[0]);
        sort($inFrench[0]);
        T::same($inEnglish[0], $inFrench[0], 'variables différentes pour « ' . $string['text'] . ' »');
    }
});

T::test('traductions : libellés, onglets et états existent dans chaque langue', function () use ($module) {
    $settings = $module->settings();
    $languages = Language::getLanguages(false);
    T::ok(count($languages) >= 1);

    foreach ($languages as $language) {
        $idLang = (int) $language['id_lang'];
        $iso = strtolower($language['iso_code']);
        T::ok($settings->title($idLang) !== '', "libellé du paiement vide en $iso");
        T::ok($settings->threeTimesTitle($idLang) !== '', "libellé du 3 fois vide en $iso");

        foreach (array_keys(Comnpay::TAB_NAMES) as $className) {
            $name = Db::getInstance()->getValue('SELECT tl.`name` FROM `' . _DB_PREFIX_ . 'tab` t INNER JOIN `' . _DB_PREFIX_ . 'tab_lang` tl
                ON tl.`id_tab` = t.`id_tab` WHERE t.`class_name` = \'' . pSQL($className) . '\' AND tl.`id_lang` = ' . $idLang, false);
            T::same(Afone\Comnpay\Config\Settings::localized(Comnpay::TAB_NAMES[$className], $idLang), $name, "onglet $className en $iso");
        }
    }

    T::same('Pay by card', Afone\Comnpay\Config\Settings::localized(Afone\Comnpay\Config\Settings::DEFAULT_TITLES, 999999), 'langue inconnue : repli sur l\'anglais');
    T::same(8, count($module->refundReasonLabels()));
    T::same(10, count($module->refundReasonLabels(true)));
    T::same(array_keys(Afone\Comnpay\Service\RefundService::REASONS), array_keys($module->refundReasonLabels()), 'mêmes motifs dans le service et dans les libellés');
});
