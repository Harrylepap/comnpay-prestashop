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

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Point d'entrée de la notification serveur à serveur (IPN) de ComNpay.
 */
class ComnpayIpnModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    /** @var Comnpay */
    public $module;

    public function postProcess()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->respond(405, 'method not allowed');
        }

        try {
            // $_POST brut : l'ordre de réception des champs entre dans le calcul de la signature.
            [$code, $message] = $this->module->ipnProcessor()->process($_POST);
        } catch (Throwable $e) {
            $this->module->logger()->error('ipn', 'Erreur inattendue : ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            [$code, $message] = [500, 'internal error'];
        }

        $this->respond($code, $message);
    }

    /** L'IPN doit rester joignable quand la boutique est en maintenance. */
    protected function displayMaintenancePage()
    {
    }

    /** L'IPN vient des serveurs ComNpay : la restriction géographique ne s'applique pas. */
    protected function displayRestrictedCountryPage()
    {
    }

    private function respond(int $code, string $message): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        exit($message);
    }
}
