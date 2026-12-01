{**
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
 *}
<div class="panel">
  <div class="panel-heading"><i class="icon-info-circle"></i> {l s='ComNpay' mod='comnpay'}</div>
  <p>
    {l s='Active environment:' mod='comnpay'} <strong>{$comnpay_environment|escape:'html':'UTF-8'}</strong>
  </p>
  <p>
    {l s='Notification URL (IPN) sent to ComNpay with each payment:' mod='comnpay'}<br>
    <code>{$comnpay_ipn_url|escape:'html':'UTF-8'}</code><br>
    {l s='If ComNpay cannot reach it, the order is created when the customer returns or by the catch-up below.' mod='comnpay'}
  </p>
  <p>
    {l s='Catch-up URL, to be called every 5 to 15 minutes by a scheduled task (it checks with ComNpay the payments left without a notification):' mod='comnpay'}<br>
    <code>{$comnpay_cron_url|escape:'html':'UTF-8'}</code>
  </p>
  <a class="btn btn-default" href="{$comnpay_dashboard_url|escape:'html':'UTF-8'}"><i class="icon-bar-chart"></i> {l s='Dashboard' mod='comnpay'}</a>
  <a class="btn btn-default" href="{$comnpay_transactions_url|escape:'html':'UTF-8'}"><i class="icon-credit-card"></i> {l s='Transactions' mod='comnpay'}</a>
  <a class="btn btn-default" href="{$comnpay_logs_url|escape:'html':'UTF-8'}"><i class="icon-list"></i> {l s='Logs' mod='comnpay'}</a>
</div>
