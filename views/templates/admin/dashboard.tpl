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
<style>
  .comnpay-tiles { display: flex; flex-wrap: wrap; gap: 15px; margin-bottom: 15px; }
  .comnpay-tile { flex: 1 1 180px; background: #fff; border: 1px solid #dbe6e9; border-radius: 4px; padding: 15px; }
  .comnpay-tile-label { color: #6c868e; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; }
  .comnpay-tile-value { color: #363a41; font-size: 26px; font-weight: 600; line-height: 1.3; }
  .comnpay-tile-hint { color: #6c868e; font-size: 12px; }
  .comnpay-chart { display: flex; align-items: flex-end; gap: 2px; height: 200px; border-bottom: 1px solid #bbcdd2; }
  .comnpay-chart-col { flex: 1 1 0; height: 100%; display: flex; align-items: flex-end; min-width: 2px; }
  .comnpay-chart-col:hover { background: #f1f5f6; }
  .comnpay-chart-bar { width: 100%; background: #257de0; border-radius: 4px 4px 0 0; min-height: 0; }
  .comnpay-chart-col:hover .comnpay-chart-bar { background: #1757ac; }
  .comnpay-chart-axis { display: flex; justify-content: space-between; color: #6c868e; font-size: 12px; margin-top: 4px; }
  .comnpay-chart-max { color: #6c868e; font-size: 12px; margin-bottom: 4px; }
  .comnpay-filters .form-control { display: inline-block; width: auto; }
</style>

<div class="panel comnpay-filters">
  <form method="get" action="{$comnpay_form_action|escape:'html':'UTF-8'}" class="form-inline">
    <input type="hidden" name="controller" value="AdminComnpayDashboard">
    <input type="hidden" name="token" value="{$token|escape:'html':'UTF-8'}">

    <label for="comnpay-period">{l s='Period' mod='comnpay'}</label>
    <select id="comnpay-period" name="period" class="form-control">
      {foreach from=$comnpay_periods item=days}
        <option value="{$days|intval}"{if $comnpay_period == $days} selected{/if}>
          {if $days == 1}{l s='Today' mod='comnpay'}{else}{l s='Last %d days' sprintf=[$days] mod='comnpay'}{/if}
        </option>
      {/foreach}
      <option value="custom"{if $comnpay_period == 'custom'} selected{/if}>{l s='Custom dates' mod='comnpay'}</option>
    </select>

    <label for="comnpay-from">{l s='from' mod='comnpay'}</label>
    <input id="comnpay-from" type="date" name="from" class="form-control" value="{$comnpay_from|escape:'html':'UTF-8'}">
    <label for="comnpay-to">{l s='to' mod='comnpay'}</label>
    <input id="comnpay-to" type="date" name="to" class="form-control" value="{$comnpay_to|escape:'html':'UTF-8'}">

    <label for="comnpay-environment">{l s='Environment' mod='comnpay'}</label>
    <select id="comnpay-environment" name="environment" class="form-control">
      {foreach from=$comnpay_environments item=environment}
        <option value="{$environment|escape:'html':'UTF-8'}"{if $comnpay_environment == $environment} selected{/if}>{$environment|escape:'html':'UTF-8'}</option>
      {/foreach}
    </select>

    {if $comnpay_summary|count > 1}
      <label for="comnpay-currency">{l s='Currency' mod='comnpay'}</label>
      <select id="comnpay-currency" name="currency" class="form-control">
        {foreach from=$comnpay_summary item=row}
          <option value="{$row.currency|escape:'html':'UTF-8'}"{if $comnpay_currency == $row.currency} selected{/if}>{$row.currency|escape:'html':'UTF-8'}</option>
        {/foreach}
      </select>
    {/if}

    <button type="submit" class="btn btn-primary">{l s='Show' mod='comnpay'}</button>
  </form>
  <script>
    document.getElementById('comnpay-from').addEventListener('change', function () { document.getElementById('comnpay-period').value = 'custom'; });
    document.getElementById('comnpay-to').addEventListener('change', function () { document.getElementById('comnpay-period').value = 'custom'; });
  </script>
</div>

{if $comnpay_environment != $comnpay_active_environment}
  <div class="alert alert-info">{l s='You are viewing an environment that is not the module\'s active environment.' mod='comnpay'}</div>
{/if}
{if $comnpay_environment == 'homologation'}
  <div class="alert alert-warning">{l s='Test environment: these amounts are test payments, no money has been collected.' mod='comnpay'}</div>
{/if}
{if $comnpay_checked}
  <div class="alert alert-success">{l s='Check with ComNpay:' mod='comnpay'} {$comnpay_checked|escape:'html':'UTF-8'}</div>
{/if}
{if $comnpay_installments_failed > 0}
  <div class="alert alert-danger">
    {l s='%d instalment(s) of 3-instalment payments failed: the customer was not charged on the planned date.' sprintf=[$comnpay_installments_failed] mod='comnpay'}
    <a href="{$comnpay_transactions_url|escape:'html':'UTF-8'}">{l s='View transactions' mod='comnpay'}</a>
  </div>
{/if}
{if $comnpay_stale_count > 0}
  <div class="alert alert-danger">
    {l s='%1$d payment(s) without a notification from ComNpay for more than %2$d minutes. The customer may have paid without the order being created, or may have given up.' sprintf=[$comnpay_stale_count, $comnpay_stale_minutes] mod='comnpay'}
    <form method="post" action="{$comnpay_transactions_url|escape:'html':'UTF-8'}" style="display: inline">
      <button type="submit" name="submitComnpayReconcileAll" value="1" class="btn btn-default">
        <i class="icon-refresh"></i> {l s='Check with ComNpay' mod='comnpay'}
      </button>
    </form>
    <a href="{$comnpay_transactions_url|escape:'html':'UTF-8'}">{l s='View transactions' mod='comnpay'}</a>
  </div>
{/if}

<div class="comnpay-tiles">
  <div class="comnpay-tile">
    <div class="comnpay-tile-label">{l s='Amount collected' mod='comnpay'}</div>
    <div class="comnpay-tile-value">{$comnpay_paid_amount|escape:'html':'UTF-8'}</div>
    <div class="comnpay-tile-hint">{l s='Actually charged, before refunds' mod='comnpay'}</div>
  </div>
  {if $comnpay_installments_outstanding}
    <div class="comnpay-tile">
      <div class="comnpay-tile-label">{l s='Upcoming instalments' mod='comnpay'}</div>
      <div class="comnpay-tile-value">{$comnpay_installments_outstanding|escape:'html':'UTF-8'}</div>
      <div class="comnpay-tile-hint">{l s='3-instalment payments, all periods. Failed:' mod='comnpay'} {$comnpay_installments_failed|intval}</div>
    </div>
  {/if}
  <div class="comnpay-tile">
    <div class="comnpay-tile-label">{l s='Refunded' mod='comnpay'}</div>
    <div class="comnpay-tile-value">{$comnpay_refunded_amount|escape:'html':'UTF-8'}</div>
    <div class="comnpay-tile-hint">{l s='Net:' mod='comnpay'} {$comnpay_net_amount|escape:'html':'UTF-8'}</div>
  </div>
  <div class="comnpay-tile">
    <div class="comnpay-tile-label">{l s='Accepted payments' mod='comnpay'}</div>
    <div class="comnpay-tile-value">{$comnpay_paid_count|intval}</div>
    <div class="comnpay-tile-hint">{l s='Average cart:' mod='comnpay'} {$comnpay_average|escape:'html':'UTF-8'}</div>
  </div>
  <div class="comnpay-tile">
    <div class="comnpay-tile-label">{l s='Acceptance rate' mod='comnpay'}</div>
    <div class="comnpay-tile-value">{if $comnpay_acceptance === null}--{else}{$comnpay_acceptance|string_format:'%.1f'} %{/if}</div>
    <div class="comnpay-tile-hint">{l s='Accepted / (accepted + refused)' mod='comnpay'}</div>
  </div>
  <div class="comnpay-tile">
    <div class="comnpay-tile-label">{l s='Refused' mod='comnpay'}</div>
    <div class="comnpay-tile-value">{$comnpay_refused_count|intval}</div>
    <div class="comnpay-tile-hint">{l s='In error:' mod='comnpay'} {$comnpay_error_count|intval}</div>
  </div>
  <div class="comnpay-tile">
    <div class="comnpay-tile-label">{l s='No response' mod='comnpay'}</div>
    <div class="comnpay-tile-value">{$comnpay_pending_count|intval}</div>
    <div class="comnpay-tile-hint">{l s='Awaiting notification. Abandoned:' mod='comnpay'} {$comnpay_abandoned_count|intval}</div>
  </div>
  {if $comnpay_authorized_count > 0}
    <div class="comnpay-tile">
      <div class="comnpay-tile-label">{l s='To capture' mod='comnpay'}</div>
      <div class="comnpay-tile-value">{$comnpay_authorized_amount|escape:'html':'UTF-8'}</div>
      <div class="comnpay-tile-hint">{l s='Pending pre-authorisations:' mod='comnpay'} {$comnpay_authorized_count|intval}</div>
    </div>
  {/if}
</div>

<div class="panel">
  <div class="panel-heading">{l s='Amount collected per day' mod='comnpay'} ({$comnpay_currency|escape:'html':'UTF-8'})</div>
  {if $comnpay_paid_count > 0}
    <div class="comnpay-chart-max">{l s='Maximum:' mod='comnpay'} {$comnpay_max|escape:'html':'UTF-8'}</div>
    <div class="comnpay-chart" role="img" aria-label="{l s='Amount collected per day' mod='comnpay'}">
      {foreach from=$comnpay_bars item=bar}
        <div class="comnpay-chart-col" title="{$bar.label|escape:'html':'UTF-8'} : {$bar.amount|escape:'html':'UTF-8'} ({$bar.count|intval})">
          <div class="comnpay-chart-bar" style="height: {$bar.height|floatval}%"></div>
        </div>
      {/foreach}
    </div>
    <div class="comnpay-chart-axis">
      <span>{$comnpay_bars[0].label|escape:'html':'UTF-8'}</span>
      <span>{$comnpay_bars[$comnpay_bars|count - 1].label|escape:'html':'UTF-8'}</span>
    </div>
    <details style="margin-top: 10px">
      <summary>{l s='Show the daily breakdown' mod='comnpay'}</summary>
      <table class="table">
        <thead><tr><th>{l s='Day' mod='comnpay'}</th><th>{l s='Amount collected' mod='comnpay'}</th><th>{l s='Accepted payments' mod='comnpay'}</th></tr></thead>
        <tbody>
          {foreach from=$comnpay_bars item=bar}
            {if $bar.count > 0}
              <tr><td>{$bar.label|escape:'html':'UTF-8'}</td><td>{$bar.amount|escape:'html':'UTF-8'}</td><td>{$bar.count|intval}</td></tr>
            {/if}
          {/foreach}
        </tbody>
      </table>
    </details>
  {else}
    <p>{l s='No accepted payment over this period.' mod='comnpay'}</p>
  {/if}
</div>

{if $comnpay_summary|count > 1}
  <div class="panel">
    <div class="panel-heading">{l s='By currency' mod='comnpay'}</div>
    <table class="table">
      <thead><tr><th>{l s='Currency' mod='comnpay'}</th><th>{l s='Amount collected' mod='comnpay'}</th><th>{l s='Accepted' mod='comnpay'}</th><th>{l s='Refused' mod='comnpay'}</th><th>{l s='No response' mod='comnpay'}</th></tr></thead>
      <tbody>
        {foreach from=$comnpay_summary item=row}
          <tr><td>{$row.currency|escape:'html':'UTF-8'}</td><td>{$row.paid_amount_formatted|escape:'html':'UTF-8'}</td><td>{$row.paid_count|intval}</td><td>{$row.refused_count|intval}</td><td>{$row.pending_count|intval}</td></tr>
        {/foreach}
      </tbody>
    </table>
  </div>
{/if}

<div class="panel">
  <div class="panel-heading">{l s='Latest transactions' mod='comnpay'}</div>
  {if $comnpay_recent}
    <table class="table">
      <thead>
        <tr>
          <th>{l s='Date' mod='comnpay'}</th>
          <th>{l s='ComNpay transaction no.' mod='comnpay'}</th>
          <th>{l s='Status' mod='comnpay'}</th>
          <th>{l s='Amount' mod='comnpay'}</th>
          <th>{l s='Order' mod='comnpay'}</th>
        </tr>
      </thead>
      <tbody>
        {foreach from=$comnpay_recent item=transaction}
          <tr>
            <td>{$transaction.date_add|escape:'html':'UTF-8'}</td>
            <td>{$transaction.reference|escape:'html':'UTF-8'}</td>
            <td>{$transaction.status|escape:'html':'UTF-8'}</td>
            <td>{$transaction.amount_formatted|escape:'html':'UTF-8'}</td>
            <td>{if $transaction.order_url}<a href="{$transaction.order_url|escape:'html':'UTF-8'}">{$transaction.order_reference|escape:'html':'UTF-8'}</a>{else}--{/if}</td>
          </tr>
        {/foreach}
      </tbody>
    </table>
  {else}
    <p>{l s='No transaction in this environment.' mod='comnpay'}</p>
  {/if}
  <p style="margin-top: 10px">
    {l s='Last notification received from ComNpay:' mod='comnpay'}
    <strong>{if $comnpay_last_notification}{$comnpay_last_notification|escape:'html':'UTF-8'}{else}{l s='none' mod='comnpay'}{/if}</strong>
  </p>
  <p class="help-block">
    {l s='Automatic catch-up: have this address called every 5 to 15 minutes by a scheduled task.' mod='comnpay'}<br>
    <code>{$comnpay_cron_url|escape:'html':'UTF-8'}</code>
  </p>
  <a class="btn btn-default" href="{$comnpay_transactions_url|escape:'html':'UTF-8'}">{l s='All transactions' mod='comnpay'}</a>
  <a class="btn btn-default" href="{$comnpay_logs_url|escape:'html':'UTF-8'}">{l s='Logs' mod='comnpay'}</a>
</div>
