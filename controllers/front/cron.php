<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Tâche planifiée : vérifie auprès de ComNpay les paiements restés sans notification.
 * À appeler toutes les 5 à 15 minutes avec l'URL affichée dans la configuration du module.
 */
class ComnpayCronModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    /** @var Comnpay */
    public $module;

    public function postProcess()
    {
        $token = $this->module->settings()->cronToken();

        header('Content-Type: text/plain; charset=utf-8');
        if ($token === '' || !hash_equals($token, (string) Tools::getValue('token'))) {
            http_response_code(403);
            exit('forbidden');
        }

        try {
            $counts = $this->module->reconcileUnanswered();
        } catch (Throwable $e) {
            $this->module->logger()->error('reconcile', 'Tâche planifiée en échec : ' . $e->getMessage());
            http_response_code(500);
            exit('error');
        }

        $this->module->logger()->debug('reconcile', 'Tâche planifiée exécutée', $counts);

        $lines = [];
        foreach ($counts as $outcome => $count) {
            $lines[] = $outcome . '=' . $count;
        }
        exit('ok ' . ($lines ? implode(' ', $lines) : 'nothing to check'));
    }

    /** La tâche doit tourner même boutique en maintenance. */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }
}
