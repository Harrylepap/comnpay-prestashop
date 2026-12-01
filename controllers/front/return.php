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

use Afone\Comnpay\Repository\TransactionRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Retour du client depuis la page ComNpay. L'état affiché vient de la transaction en base,
 * jamais des paramètres de l'URL. Si la notification (IPN) n'est pas encore arrivée, le
 * module demande lui-même à ComNpay ce qu'il est advenu du paiement.
 */
class ComnpayReturnModuleFrontController extends ModuleFrontController
{
    private const MAX_REFRESH = 10;

    public $ssl = true;

    /** @var Comnpay */
    public $module;

    /**
     * ComNpay renvoie le client par un POST venant d'un autre site : le navigateur n'y joint pas
     * le cookie de session (SameSite=Lax). Traiter ce POST ferait écrire un cookie vierge qui
     * déconnecterait le client. On ne touche donc pas au cookie et on rejoue la requête en GET,
     * que le navigateur accompagne cette fois de la session.
     */
    public function init()
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->context->cookie->disallowWriting();

            $reference = (string) Tools::getValue('ref');
            $this->module->logger()->info('return', 'Retour client en POST, rejoué en GET', ['champs' => $_POST], $reference ?: null);

            $path = '/' . ltrim((string) strtok($_SERVER['REQUEST_URI'], '?'), '/');
            $query = http_build_query([
                'status' => Tools::getValue('status') === 'ok' ? 'ok' : 'nok',
                'ref' => $reference,
            ]);

            header('Location: ' . $path . '?' . $query, true, 303);
            exit;
        }

        parent::init();
    }

    public function initContent()
    {
        parent::initContent();

        $reference = (string) Tools::getValue('ref');
        $transaction = $reference !== '' ? $this->module->transactions()->findByReference($reference) : null;

        if ($transaction === null || (int) $transaction['id_customer'] !== (int) $this->context->customer->id) {
            Tools::redirect($this->context->link->getPageLink('index', true));
        }

        $attempt = max(0, (int) Tools::getValue('n'));
        $returnedOk = Tools::getValue('status') === 'ok';

        if ($transaction['status'] === TransactionRepository::STATUS_PENDING) {
            // La notification n'est pas arrivée : le résultat est demandé directement à ComNpay.
            // Les premières secondes sont laissées à la notification, qui arrive d'ordinaire avant le client.
            if ($attempt >= 1 || !$returnedOk) {
                try {
                    $this->module->reconciliation()->reconcile($transaction);
                } catch (Throwable $e) {
                    $this->module->logger()->error('reconcile', 'Vérification au retour du client en échec : ' . $e->getMessage(), [], $reference);
                }
                $transaction = $this->module->transactions()->findByReference($reference);
            }

            // Homologation uniquement, si le réglage est activé et que ComNpay n'a rien confirmé :
            // le module joue lui-même la notification, par le même traitement que la vraie.
            if ($transaction['status'] === TransactionRepository::STATUS_PENDING
                && ($attempt >= 1 || !$returnedOk)
                && $this->module->settings()->simulatesIpn((string) $transaction['environment'])
            ) {
                $this->module->logger()->warning('ipn', 'IPN simulée par le module (homologation)', ['acceptee' => $returnedOk], $reference);
                $this->module->ipnProcessor()->process($this->module->gateway()->buildNotification(
                    (string) $transaction['environment'],
                    $reference,
                    (float) $transaction['amount'],
                    $returnedOk
                ), 'simulation en homologation');
                $transaction = $this->module->transactions()->findByReference($reference);
            }
        }

        if ((int) $transaction['id_order'] > 0) {
            Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, [
                'id_cart' => (int) $transaction['id_cart'],
                'id_module' => (int) $this->module->id,
                'id_order' => (int) $transaction['id_order'],
                'key' => $this->context->customer->secure_key,
            ]));
        }

        $status = (string) $transaction['status'];
        $awaitingNotification = $returnedOk
            && in_array($status, [TransactionRepository::STATUS_PENDING, TransactionRepository::STATUS_PROCESSING], true);

        if ($awaitingNotification) {
            $state = $attempt < self::MAX_REFRESH ? 'waiting' : 'delayed';
        } elseif (in_array($status, [TransactionRepository::STATUS_PENDING, TransactionRepository::STATUS_ABANDONED], true)) {
            $state = 'cancelled';
        } else {
            $state = 'failed';
        }

        $this->module->logger()->debug('return', 'Retour client : ' . $state, ['tentative' => $attempt], $reference);

        $this->context->smarty->assign([
            'comnpay_state' => $state,
            'comnpay_refresh_url' => $this->context->link->getModuleLink($this->module->name, 'return', [
                'status' => 'ok',
                'ref' => $reference,
                'n' => $attempt + 1,
            ], true),
            // Première vérification rapide, puis espacée.
            'comnpay_refresh_delay' => $attempt === 0 ? 1500 : 3000,
            'comnpay_order_url' => $this->context->link->getPageLink('order', true),
        ]);
        $this->setTemplate('module:comnpay/views/templates/front/return.tpl');
    }
}
