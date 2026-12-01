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
 * Tests automatisés du module ComNpay.
 *
 *   docker compose exec -u www-data prestashop php modules/comnpay/tests/run.php
 *   docker compose exec -u www-data prestashop php modules/comnpay/tests/run.php --with-orders
 *
 * Les tests s'exécutent dans la boutique de développement. Ils n'appellent jamais ComNpay :
 * l'API est remplacée par une doublure. Ils n'envoient aucun e-mail : ceux du module sont
 * interceptés, et l'envoi de PrestaShop est coupé le temps de l'exécution. Les lignes qu'ils créent portent une référence
 * « TEST-… » et sont supprimées à la fin. L'option --with-orders ajoute les tests qui créent
 * de vraies commandes PrestaShop (elles restent dans la boutique).
 */
if (PHP_SAPI !== 'cli') {
    exit;
}

chdir(dirname(__DIR__, 3));
require 'config/config.inc.php';
require_once dirname(__DIR__) . '/autoload.php';

use Afone\Comnpay\Gateway\ApiClient;
use Afone\Comnpay\Gateway\RestClient;

final class TestFailure extends Exception
{
}

/** Doublure de l'API ComNpay : renvoie les réponses programmées et mémorise les appels. */
final class FakeApiClient implements ApiClient
{
    /** @var array<string, array<int, array>> */
    public $queue = [];

    /** @var array<int, array> */
    public $calls = [];

    public function willReturn(string $method, array $response): self
    {
        $this->queue[$method][] = $response;

        return $this;
    }

    public static function operation(bool $ok, string $code = '200', string $message = 'Paiement accepte', ?string $gatewayReference = '900001'): array
    {
        return ['outcome' => RestClient::OUTCOME_ANSWERED, 'ok' => $ok, 'code' => $code, 'message' => $message, 'gateway_reference' => $ok ? $gatewayReference : null, 'raw' => '{}'];
    }

    public static function unknown(): array
    {
        return ['outcome' => RestClient::OUTCOME_UNKNOWN, 'ok' => false, 'code' => 'http-502', 'message' => 'Réponse illisible', 'gateway_reference' => null, 'rows' => [], 'raw' => ''];
    }

    public static function rows(array $rows): array
    {
        return ['outcome' => RestClient::OUTCOME_ANSWERED, 'ok' => true, 'code' => '', 'message' => '', 'rows' => $rows, 'raw' => '{}'];
    }

    public function refund(string $environment, string $reference, int $amountInCents): array
    {
        return $this->answer(__FUNCTION__, func_get_args());
    }

    public function findPayments(string $environment, string $reference): array
    {
        return $this->answer(__FUNCTION__, func_get_args());
    }

    public function findPreauthorizations(string $environment, string $reference): array
    {
        return $this->answer(__FUNCTION__, func_get_args());
    }

    public function closePreauthorization(string $environment, string $fileNumber, string $reference, int $amountInCents): array
    {
        return $this->answer(__FUNCTION__, func_get_args());
    }

    public function findInstallmentFiles(string $environment, string $reference): array
    {
        return $this->answer(__FUNCTION__, func_get_args());
    }

    public function callsTo(string $method): array
    {
        return array_values(array_filter($this->calls, static function ($call) use ($method) {
            return $call[0] === $method;
        }));
    }

    private function answer(string $method, array $arguments): array
    {
        $this->calls[] = [$method, $arguments];
        if (empty($this->queue[$method])) {
            throw new TestFailure('Appel inattendu à l\'API : ' . $method);
        }

        return array_shift($this->queue[$method]);
    }
}

final class T
{
    public static $tests = [];
    public static $assertions = 0;

    public static function test(string $name, callable $body): void
    {
        self::$tests[] = [$name, $body];
    }

    public static function ok($condition, string $message = 'condition fausse'): void
    {
        ++self::$assertions;
        if (!$condition) {
            throw new TestFailure($message);
        }
    }

    public static function same($expected, $actual, string $message = ''): void
    {
        ++self::$assertions;
        if ($expected !== $actual) {
            throw new TestFailure(($message !== '' ? $message . ' : ' : '') . 'attendu ' . var_export($expected, true) . ', obtenu ' . var_export($actual, true));
        }
    }

    /** Référence unique reconnaissable, supprimée par le nettoyage. */
    public static function ref(): string
    {
        return 'TEST-' . strtoupper(bin2hex(random_bytes(5)));
    }

    public static function status(string $reference): ?string
    {
        $status = Db::getInstance()->getValue('SELECT `status` FROM `' . _DB_PREFIX_ . 'comnpay_transaction` WHERE `reference` = \'' . pSQL($reference) . '\'', false);

        return $status === false ? null : (string) $status;
    }

    /** Vieillit une transaction, pour tester les délais sans attendre. */
    public static function age(string $reference, int $seconds, string $column = 'date_add'): void
    {
        Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'comnpay_transaction` SET `' . bqSQL($column) . '` = \''
            . date('Y-m-d H:i:s', time() - $seconds) . '\' WHERE `reference` = \'' . pSQL($reference) . '\'');
    }

    /** Modifie des réglages le temps d'un test, puis les rétablit. */
    public static function withConfig(array $values, callable $body): void
    {
        $previous = [];
        foreach ($values as $key => $value) {
            $previous[$key] = Configuration::get($key);
            Configuration::updateValue($key, $value);
        }
        try {
            $body();
        } finally {
            foreach ($previous as $key => $value) {
                Configuration::updateValue($key, $value === false ? '' : $value);
            }
        }
    }

    public static function cleanup(): void
    {
        $db = Db::getInstance();
        $db->execute('DELETE i FROM `' . _DB_PREFIX_ . 'comnpay_installment` i INNER JOIN `' . _DB_PREFIX_ . 'comnpay_transaction` t
            ON t.`id_comnpay_transaction` = i.`id_comnpay_transaction` WHERE t.`reference` LIKE \'TEST-%\'');
        $db->execute('DELETE r FROM `' . _DB_PREFIX_ . 'comnpay_refund` r INNER JOIN `' . _DB_PREFIX_ . 'comnpay_transaction` t
            ON t.`id_comnpay_transaction` = r.`id_comnpay_transaction` WHERE t.`reference` LIKE \'TEST-%\'');
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'comnpay_transaction` WHERE `reference` LIKE \'TEST-%\'');
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'comnpay_log` WHERE `reference` LIKE \'TEST-%\'');
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'comnpay_alert` WHERE `alert_key` LIKE \'%:TEST-%\'');
    }
}

$module = Module::getInstanceByName('comnpay');
if (!$module) {
    fwrite(STDERR, "Le module comnpay n'est pas installé.\n");
    exit(2);
}

$withOrders = in_array('--with-orders', $argv, true);
if ($withOrders) {
    // La création de commande a besoin du conteneur Symfony, absent d'un simple script en ligne de commande.
    global $kernel;
    if (!$kernel) {
        // PrestaShop 9 a scindé le noyau : AppKernel y est abstrait, le back-office a le sien.
        if (file_exists(_PS_ROOT_DIR_ . '/app/AdminKernel.php')) {
            require_once _PS_ROOT_DIR_ . '/app/AdminKernel.php';
            $kernel = new AdminKernel(_PS_ENV_, _PS_MODE_DEV_);
        } else {
            require_once _PS_ROOT_DIR_ . '/app/AppKernel.php';
            $kernel = new AppKernel(_PS_ENV_, _PS_MODE_DEV_);
        }
        $kernel->boot();
    }
}
T::cleanup();

// Aucun e-mail ne doit partir pendant les tests : ni ceux du module (alertes, messages au client),
// ni ceux que PrestaShop envoie à chaque commande créée.
$module->notifierOverride = new Afone\Comnpay\Service\Notifier(
    $module->settings(),
    new Afone\Comnpay\Log\Logger('error', 0),
    static function () {
        return true;
    }
);
$mailMethod = Configuration::get('PS_MAIL_METHOD');
Configuration::updateValue('PS_MAIL_METHOD', 3);
// Rétabli même si un test interrompt brutalement le script.
register_shutdown_function(static function () use ($mailMethod) {
    Configuration::updateValue('PS_MAIL_METHOD', $mailMethod);
});

foreach (glob(__DIR__ . '/cases/*Test.php') as $file) {
    require $file;
}

$failed = 0;
$skipped = 0;
foreach (T::$tests as [$name, $body]) {
    if (!$withOrders && strpos($name, '[commande]') !== false) {
        ++$skipped;
        continue;
    }
    try {
        $body();
        echo "  ok    $name\n";
    } catch (Throwable $e) {
        ++$failed;
        echo "  ÉCHEC $name\n        " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}

T::cleanup();

printf(
    "\n%d tests, %d vérifications, %d échec(s)%s\n",
    count(T::$tests) - $skipped,
    T::$assertions,
    $failed,
    $skipped ? ", $skipped ignoré(s) (ajouter --with-orders pour les exécuter)" : ''
);
exit($failed ? 1 : 0);
