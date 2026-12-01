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
<div class="card mt-2" id="comnpay-panel">
  <div class="card-header">
    <h3 class="card-header-title">{l s='ComNpay' mod='comnpay'}</h3>
  </div>
  <div class="card-body">
    {if $comnpay_refund_notice == 'ok'}
      <div class="alert alert-success">{l s='Refund carried out.' mod='comnpay'}</div>
    {elseif $comnpay_refund_notice == 'resolved'}
      <div class="alert alert-success">{l s='Refund updated.' mod='comnpay'}</div>
    {elseif $comnpay_refund_notice == 'captured'}
      <div class="alert alert-success">{l s='Payment captured.' mod='comnpay'}</div>
    {elseif $comnpay_refund_notice == 'cancelled'}
      <div class="alert alert-success">{l s='Pre-authorisation cancelled: the customer will not be charged.' mod='comnpay'}</div>
    {elseif $comnpay_refund_notice == 'denied'}
      <div class="alert alert-danger">{l s='You are not allowed to carry out this operation, or the amount exceeds your ceiling.' mod='comnpay'}</div>
    {elseif $comnpay_refund_notice == 'ko'}
      <div class="alert alert-danger">{l s='The operation was not carried out. Details are shown below and in the ComNpay logs.' mod='comnpay'}</div>
    {/if}

    {if $comnpay_transactions}
      <table class="table">
        <thead>
          <tr>
            <th>{l s='ComNpay transaction no.' mod='comnpay'}</th>
            <th>{l s='Type' mod='comnpay'}</th>
            <th>{l s='Status' mod='comnpay'}</th>
            <th>{l s='Amount' mod='comnpay'}</th>
            <th>{l s='Refunded' mod='comnpay'}</th>
            <th>{l s='Environment' mod='comnpay'}</th>
            <th>{l s='Created on' mod='comnpay'}</th>
            <th>{l s='Updated on' mod='comnpay'}</th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$comnpay_transactions item=transaction}
            <tr>
              <td>{$transaction.reference|escape:'html':'UTF-8'}</td>
              <td>{$transaction.type|escape:'html':'UTF-8'}</td>
              <td>{$transaction.status|escape:'html':'UTF-8'}</td>
              <td>{$transaction.amount|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td>
              <td>{$transaction.refunded|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td>
              <td>{$transaction.environment|escape:'html':'UTF-8'}</td>
              <td>{$transaction.date_add|escape:'html':'UTF-8'}</td>
              <td>{$transaction.date_upd|escape:'html':'UTF-8'}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>

      {foreach from=$comnpay_transactions item=transaction}
        {if $transaction.status == 'authorized'}
          <h4 class="mt-3">{l s='Pre-authorisation' mod='comnpay'} {$transaction.reference|escape:'html':'UTF-8'}</h4>
          <p>{l s='The customer\'s card is authorised but not charged yet. Capture all or part of the amount, or cancel.' mod='comnpay'}</p>
          {if $comnpay_can_act}
            {assign var=captureId value="comnpay-capture-modal-`$transaction.id_comnpay_transaction`"}
            {assign var=cancelId value="comnpay-cancel-modal-`$transaction.id_comnpay_transaction`"}
            <button type="button" class="btn btn-primary mr-2" data-comnpay-preauth-open="{$captureId|escape:'html':'UTF-8'}">{l s='Capture' mod='comnpay'}</button>
            <button type="button" class="btn btn-outline-danger" data-comnpay-preauth-open="{$cancelId|escape:'html':'UTF-8'}">{l s='Cancel the pre-authorisation' mod='comnpay'}</button>

            <div class="modal fade" id="{$captureId|escape:'html':'UTF-8'}" tabindex="-1" role="dialog" aria-labelledby="{$captureId|escape:'html':'UTF-8'}-title" aria-hidden="true"
                 data-authorized="{$transaction.amount|string_format:'%.2f'}"
                 data-currency="{$transaction.currency|escape:'html':'UTF-8'}"
                 data-locale="{$comnpay_locale|escape:'html':'UTF-8'}"
                 data-customer="{$comnpay_customer.name|escape:'html':'UTF-8'}"
                 data-label="{l s='Capture %amount% from %customer%' mod='comnpay'}"
                 data-label-sending="{l s='Sending to ComNpay…' mod='comnpay'}"
                 data-error-amount="{l s='Enter an amount greater than zero and no more than the authorised amount.' mod='comnpay'}">
              <div class="modal-dialog" role="document">
                <form class="modal-content" method="post" action="{$comnpay_refund_action|escape:'html':'UTF-8'}" novalidate>
                  <input type="hidden" name="submitComnpayCapture" value="1">
                  <input type="hidden" name="id_comnpay_transaction" value="{$transaction.id_comnpay_transaction|intval}">

                  <div class="modal-header">
                    <h5 class="modal-title" id="{$captureId|escape:'html':'UTF-8'}-title">{l s='Capture a pre-authorisation' mod='comnpay'}</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="{l s='Close' mod='comnpay'}"><span aria-hidden="true">&times;</span></button>
                  </div>

                  <div class="modal-body">
                    <table class="table table-sm mb-3">
                      <tbody>
                        <tr><th scope="row">{l s='Customer' mod='comnpay'}</th><td><strong>{$comnpay_customer.name|escape:'html':'UTF-8'}</strong><br><span class="text-muted">{$comnpay_customer.email|escape:'html':'UTF-8'}</span></td></tr>
                        <tr><th scope="row">{l s='Order' mod='comnpay'}</th><td>{$comnpay_order_reference|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='ComNpay transaction no.' mod='comnpay'}</th><td>{$transaction.reference|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='Authorised amount' mod='comnpay'}</th><td>{$transaction.amount|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='Released, never charged' mod='comnpay'}</th><td data-comnpay-released>--</td></tr>
                      </tbody>
                    </table>

                    <div class="form-group mb-0">
                      <label class="form-control-label" for="{$captureId|escape:'html':'UTF-8'}-amount">{l s='Amount to capture' mod='comnpay'}</label>
                      <div class="input-group">
                        <input type="text" inputmode="decimal" class="form-control" id="{$captureId|escape:'html':'UTF-8'}-amount" name="amount" value="{$transaction.amount|string_format:'%.2f'}" autocomplete="off">
                        <div class="input-group-append"><span class="input-group-text">{$transaction.currency|escape:'html':'UTF-8'}</span></div>
                      </div>
                      <div class="invalid-feedback d-block" data-comnpay-error hidden></div>
                    </div>

                    <div class="alert alert-warning mt-3 mb-0" role="alert">
                      <p class="alert-text">{l s='The customer\'s card will be charged. The part you do not capture is released and can no longer be charged. This operation cannot be undone.' mod='comnpay'}</p>
                    </div>
                  </div>

                  <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">{l s='Cancel' mod='comnpay'}</button>
                    <button type="submit" class="btn btn-primary" data-comnpay-submit disabled>{l s='Capture' mod='comnpay'}</button>
                  </div>
                </form>
              </div>
            </div>

            <div class="modal fade" id="{$cancelId|escape:'html':'UTF-8'}" tabindex="-1" role="dialog" aria-labelledby="{$cancelId|escape:'html':'UTF-8'}-title" aria-hidden="true"
                 data-authorized="{$transaction.amount|string_format:'%.2f'}"
                 data-currency="{$transaction.currency|escape:'html':'UTF-8'}"
                 data-locale="{$comnpay_locale|escape:'html':'UTF-8'}"
                 data-customer="{$comnpay_customer.name|escape:'html':'UTF-8'}"
                 data-label="{l s='Cancel the pre-authorisation of %amount%' mod='comnpay'}"
                 data-label-sending="{l s='Sending to ComNpay…' mod='comnpay'}">
              <div class="modal-dialog" role="document">
                <form class="modal-content" method="post" action="{$comnpay_refund_action|escape:'html':'UTF-8'}" novalidate>
                  <input type="hidden" name="submitComnpayCancel" value="1">
                  <input type="hidden" name="id_comnpay_transaction" value="{$transaction.id_comnpay_transaction|intval}">

                  <div class="modal-header">
                    <h5 class="modal-title" id="{$cancelId|escape:'html':'UTF-8'}-title">{l s='Cancel a pre-authorisation' mod='comnpay'}</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="{l s='Close' mod='comnpay'}"><span aria-hidden="true">&times;</span></button>
                  </div>

                  <div class="modal-body">
                    <table class="table table-sm mb-3">
                      <tbody>
                        <tr><th scope="row">{l s='Customer' mod='comnpay'}</th><td><strong>{$comnpay_customer.name|escape:'html':'UTF-8'}</strong><br><span class="text-muted">{$comnpay_customer.email|escape:'html':'UTF-8'}</span></td></tr>
                        <tr><th scope="row">{l s='Order' mod='comnpay'}</th><td>{$comnpay_order_reference|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='ComNpay transaction no.' mod='comnpay'}</th><td>{$transaction.reference|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='Authorised amount' mod='comnpay'}</th><td>{$transaction.amount|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td></tr>
                      </tbody>
                    </table>

                    <div class="alert alert-warning mb-0" role="alert">
                      <p class="alert-text">{l s='Nothing will be charged: the authorisation is released and the order is cancelled. This operation cannot be undone.' mod='comnpay'}</p>
                    </div>
                  </div>

                  <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">{l s='Keep the pre-authorisation' mod='comnpay'}</button>
                    <button type="submit" class="btn btn-danger" data-comnpay-submit>{l s='Cancel the pre-authorisation' mod='comnpay'}</button>
                  </div>
                </form>
              </div>
            </div>
          {else}
            <p class="text-muted">{l s='Your profile is not allowed to capture or cancel.' mod='comnpay'}</p>
          {/if}
        {/if}
        {if $transaction.type == 'P3F' && $transaction.status == 'paid'}
          <h4 class="mt-3">{l s='3-instalment payment schedule' mod='comnpay'} {$transaction.reference|escape:'html':'UTF-8'}</h4>
          {if $transaction.installments}
            <table class="table">
              <thead>
                <tr>
                  <th>{l s='Instalment' mod='comnpay'}</th>
                  <th>{l s='Amount' mod='comnpay'}</th>
                  <th>{l s='Planned date' mod='comnpay'}</th>
                  <th>{l s='Status' mod='comnpay'}</th>
                  <th>{l s='Charged on' mod='comnpay'}</th>
                  <th>{l s='ComNpay response' mod='comnpay'}</th>
                </tr>
              </thead>
              <tbody>
                {foreach from=$transaction.installments item=installment}
                  <tr>
                    <td>{$installment.term|intval} / {$transaction.installments|count}</td>
                    <td>{$installment.amount|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td>
                    <td>{$installment.planned_date|truncate:10:''|escape:'html':'UTF-8'}</td>
                    <td>
                      {if $installment.status == 'paid'}<span class="badge badge-success">{l s='Charged' mod='comnpay'}</span>
                      {elseif $installment.status == 'failed'}<span class="badge badge-danger">{l s='Failed' mod='comnpay'}</span>
                      {elseif $installment.status == 'canceled'}<span class="badge badge-secondary">{l s='Cancelled' mod='comnpay'}</span>
                      {else}<span class="badge badge-info">{l s='Upcoming' mod='comnpay'}</span>{/if}
                    </td>
                    <td>{if $installment.transaction_date}{$installment.transaction_date|escape:'html':'UTF-8'}{else}--{/if}</td>
                    <td>{if $installment.response_code}[{$installment.response_code|escape:'html':'UTF-8'}] {/if}{$installment.message|escape:'html':'UTF-8'}{if $installment.retries > 1} ({l s='%d attempts' sprintf=[$installment.retries] mod='comnpay'}){/if}</td>
                  </tr>
                {/foreach}
              </tbody>
            </table>
            <p class="text-muted">{l s='ComNpay file:' mod='comnpay'} {$transaction.file_number|escape:'html':'UTF-8'} ({$transaction.file_status|escape:'html':'UTF-8'})</p>
          {else}
            <p class="text-muted">{l s='Schedule not read from ComNpay yet. Use "Check" in the transaction list.' mod='comnpay'}</p>
          {/if}
        {/if}
        {if $transaction.status == 'paid'}
          <h4 class="mt-3">{l s='Refunds of' mod='comnpay'} {$transaction.reference|escape:'html':'UTF-8'}</h4>

          {if $transaction.refunds}
            <table class="table">
              <thead>
                <tr>
                  <th>{l s='Date' mod='comnpay'}</th>
                  <th>{l s='Amount' mod='comnpay'}</th>
                  <th>{l s='Reason' mod='comnpay'}</th>
                  <th>{l s='Result' mod='comnpay'}</th>
                  <th>{l s='ComNpay response' mod='comnpay'}</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                {foreach from=$transaction.refunds item=refund}
                  <tr>
                    <td>{$refund.date_add|escape:'html':'UTF-8'}</td>
                    <td>{$refund.amount|string_format:'%.2f'} {$refund.currency|escape:'html':'UTF-8'}</td>
                    <td>
                      {if $refund.reason && isset($comnpay_reason_labels[$refund.reason])}{$comnpay_reason_labels[$refund.reason]|escape:'html':'UTF-8'}{else}--{/if}
                      {if $refund.comment}<br><span class="text-muted">{$refund.comment|escape:'html':'UTF-8'}</span>{/if}
                    </td>
                    <td>
                      {if $refund.status == 'success'}<span class="badge badge-success">{l s='Done' mod='comnpay'}</span>
                      {elseif $refund.status == 'failed'}<span class="badge badge-danger">{l s='Not done' mod='comnpay'}</span>
                      {elseif $refund.status == 'unknown'}<span class="badge badge-warning">{l s='To check' mod='comnpay'}</span>
                      {else}<span class="badge badge-secondary">{l s='In progress' mod='comnpay'}</span>{/if}
                    </td>
                    <td>{if $refund.response_code}[{$refund.response_code|escape:'html':'UTF-8'}] {/if}{$refund.message|escape:'html':'UTF-8'}</td>
                    <td>
                      {if $refund.status == 'unknown'}
                        <form method="post" action="{$comnpay_refund_action|escape:'html':'UTF-8'}" class="d-inline">
                          <input type="hidden" name="id_comnpay_transaction" value="{$transaction.id_comnpay_transaction|intval}">
                          <input type="hidden" name="id_comnpay_refund" value="{$refund.id_comnpay_refund|intval}">
                          <button type="submit" name="submitComnpayRefundResolve" value="1" class="btn btn-sm btn-outline-secondary" onclick="this.form.outcome.value='success'">{l s='It was carried out' mod='comnpay'}</button>
                          <button type="submit" name="submitComnpayRefundResolve" value="1" class="btn btn-sm btn-outline-secondary" onclick="this.form.outcome.value='failed'">{l s='It was not carried out' mod='comnpay'}</button>
                          <input type="hidden" name="outcome" value="failed">
                        </form>
                      {/if}
                    </td>
                  </tr>
                {/foreach}
              </tbody>
            </table>
          {/if}

          {if $transaction.refundable > 0 && !$comnpay_can_act}
            <p class="text-muted">{l s='Your profile is not allowed to refund.' mod='comnpay'}</p>
          {elseif $transaction.refundable > 0}
            {assign var=modalId value="comnpay-refund-modal-`$transaction.id_comnpay_transaction`"}
            <button type="button" class="btn btn-primary" data-comnpay-refund-open="{$modalId|escape:'html':'UTF-8'}">
              <i class="material-icons" aria-hidden="true">undo</i> {l s='Refund via ComNpay' mod='comnpay'}
            </button>
            <span class="ml-3 text-muted">{l s='Still refundable:' mod='comnpay'} {$transaction.refundable|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</span>

            <div class="modal fade" id="{$modalId|escape:'html':'UTF-8'}" tabindex="-1" role="dialog" aria-labelledby="{$modalId|escape:'html':'UTF-8'}-title" aria-hidden="true"
                 data-refundable="{if $comnpay_refund_ceiling > 0 && $comnpay_refund_ceiling < $transaction.refundable}{$comnpay_refund_ceiling|string_format:'%.2f'}{else}{$transaction.refundable|string_format:'%.2f'}{/if}"
                 data-currency="{$transaction.currency|escape:'html':'UTF-8'}"
                 data-locale="{$comnpay_locale|escape:'html':'UTF-8'}"
                 data-customer="{$comnpay_customer.name|escape:'html':'UTF-8'}"
                 data-reason-other="{$comnpay_reason_other|escape:'html':'UTF-8'}"
                 data-label="{l s='Refund %amount% to %customer%' mod='comnpay'}"
                 data-label-sending="{l s='Sending to ComNpay…' mod='comnpay'}"
                 data-error-amount="{l s='Enter an amount greater than zero and no more than the refundable balance.' mod='comnpay'}">
              <div class="modal-dialog" role="document">
                <form class="modal-content" method="post" action="{$comnpay_refund_action|escape:'html':'UTF-8'}" novalidate>
                  <input type="hidden" name="submitComnpayRefund" value="1">
                  <input type="hidden" name="id_comnpay_transaction" value="{$transaction.id_comnpay_transaction|intval}">
                  <input type="hidden" name="request_key" value="{$comnpay_request_key|escape:'html':'UTF-8'}-{$transaction.id_comnpay_transaction|intval}">

                  <div class="modal-header">
                    <h5 class="modal-title" id="{$modalId|escape:'html':'UTF-8'}-title">{l s='Refund a ComNpay payment' mod='comnpay'}</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="{l s='Close' mod='comnpay'}"><span aria-hidden="true">&times;</span></button>
                  </div>

                  <div class="modal-body">
                    <table class="table table-sm mb-3">
                      <tbody>
                        <tr><th scope="row">{l s='Customer' mod='comnpay'}</th><td><strong>{$comnpay_customer.name|escape:'html':'UTF-8'}</strong><br><span class="text-muted">{$comnpay_customer.email|escape:'html':'UTF-8'}</span></td></tr>
                        <tr><th scope="row">{l s='Order' mod='comnpay'}</th><td>{$comnpay_order_reference|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='ComNpay transaction no.' mod='comnpay'}</th><td>{$transaction.reference|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='Amount paid' mod='comnpay'}</th><td>{$transaction.amount|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td></tr>
                        {if $transaction.type == 'P3F'}
                          <tr><th scope="row">{l s='Charged to date' mod='comnpay'}</th><td>{$transaction.debited|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td></tr>
                        {/if}
                        <tr><th scope="row">{l s='Already refunded' mod='comnpay'}</th><td>{$transaction.refunded|string_format:'%.2f'} {$transaction.currency|escape:'html':'UTF-8'}</td></tr>
                        <tr><th scope="row">{l s='Remaining after this refund' mod='comnpay'}</th><td data-comnpay-remaining>--</td></tr>
                      </tbody>
                    </table>

                    <div class="form-group">
                      <label class="form-control-label" for="{$modalId|escape:'html':'UTF-8'}-amount">{l s='Amount to refund' mod='comnpay'}</label>
                      <div class="input-group">
                        <input type="text" inputmode="decimal" class="form-control" id="{$modalId|escape:'html':'UTF-8'}-amount" name="amount" value="{$transaction.refundable|string_format:'%.2f'}" autocomplete="off">
                        <div class="input-group-append"><span class="input-group-text">{$transaction.currency|escape:'html':'UTF-8'}</span></div>
                      </div>
                      <div class="invalid-feedback d-block" data-comnpay-error hidden></div>
                    </div>

                    <div class="form-group">
                      <label class="form-control-label" for="{$modalId|escape:'html':'UTF-8'}-reason">{l s='Reason' mod='comnpay'}</label>
                      <select class="custom-select" id="{$modalId|escape:'html':'UTF-8'}-reason" name="reason">
                        <option value="">{l s='Choose a reason…' mod='comnpay'}</option>
                        {foreach from=$comnpay_reasons key=code item=label}
                          <option value="{$code|escape:'html':'UTF-8'}">{$label|escape:'html':'UTF-8'}</option>
                        {/foreach}
                      </select>
                    </div>

                    <div class="form-group mb-0">
                      <label class="form-control-label" for="{$modalId|escape:'html':'UTF-8'}-comment">{l s='Internal comment' mod='comnpay'}</label>
                      <textarea class="form-control" id="{$modalId|escape:'html':'UTF-8'}-comment" name="comment" rows="2" maxlength="255"></textarea>
                    </div>

                    {if $transaction.type == 'P3F'}
                      <div class="alert alert-info mt-3 mb-0" role="alert">
                        <p class="alert-text">{l s='3-instalment payment: only instalments already charged can be refunded. A refund does not cancel the upcoming instalments; to stop them, cancel the file in the ComNpay back office.' mod='comnpay'}</p>
                      </div>
                    {/if}
                    <div class="alert alert-warning mt-3 mb-0" role="alert">
                      <p class="alert-text">{l s='The customer will be credited back on their card. This operation cannot be undone.' mod='comnpay'}</p>
                    </div>
                  </div>

                  <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">{l s='Cancel' mod='comnpay'}</button>
                    <button type="submit" class="btn btn-primary" data-comnpay-submit disabled>{l s='Refund' mod='comnpay'}</button>
                  </div>
                </form>
              </div>
            </div>
          {else}
            <p class="text-muted">{l s='Nothing left to refund on this payment.' mod='comnpay'}</p>
          {/if}
        {/if}
      {/foreach}
    {else}
      <p>{l s='No ComNpay transaction for this order.' mod='comnpay'}</p>
    {/if}

    <a class="btn btn-outline-secondary mt-3" href="{$comnpay_logs_url|escape:'html':'UTF-8'}">{l s='View logs' mod='comnpay'}</a>
  </div>
</div>

<script>
  (function () {
    function parseAmount(value) {
      var number = parseFloat(String(value).replace(/\s/g, '').replace(',', '.'));
      return isNaN(number) ? 0 : Math.round(number * 100) / 100;
    }

    // Encaissement et annulation d'une pré-autorisation : même principe que le remboursement,
    // le bouton de validation reprend le montant, et rien ne part au premier clic.
    document.querySelectorAll('[data-comnpay-preauth-open]').forEach(function (opener) {
      var modal = document.getElementById(opener.getAttribute('data-comnpay-preauth-open'));
      var form = modal.querySelector('form');
      var amount = form.querySelector('[name="amount"]');
      var submit = form.querySelector('[data-comnpay-submit]');
      var error = form.querySelector('[data-comnpay-error]');
      var released = form.querySelector('[data-comnpay-released]');
      var authorized = parseFloat(modal.dataset.authorized);
      var defaultLabel = submit.textContent;
      var sent = false;

      function money(value) {
        try {
          return new Intl.NumberFormat(modal.dataset.locale, { style: 'currency', currency: modal.dataset.currency }).format(value);
        } catch (e) {
          return value.toFixed(2) + ' ' + modal.dataset.currency;
        }
      }

      function refresh() {
        // La fenêtre d'annulation n'a pas de champ de montant : elle porte sur toute l'autorisation.
        var value = amount ? parseAmount(amount.value) : authorized;
        var amountOk = value > 0 && value <= authorized + 0.001;

        if (amount) {
          error.hidden = amountOk || amount.value.trim() === '';
          error.textContent = modal.dataset.errorAmount;
          amount.classList.toggle('is-invalid', !error.hidden);
          released.textContent = amountOk ? money(Math.max(0, authorized - value)) : '--';
        }
        submit.textContent = amountOk
          ? modal.dataset.label.replace('%amount%', money(value)).replace('%customer%', modal.dataset.customer)
          : defaultLabel;
        submit.disabled = sent || !amountOk;
      }

      if (amount) {
        amount.addEventListener('input', refresh);
        amount.addEventListener('change', refresh);
      }

      form.addEventListener('submit', function (event) {
        if (sent || submit.disabled) {
          event.preventDefault();
          return;
        }
        sent = true;
        submit.disabled = true;
        submit.textContent = modal.dataset.labelSending;
      });

      opener.addEventListener('click', function () {
        document.body.appendChild(modal);
        refresh();
        window.$(modal).modal('show');
      });
    });

    document.querySelectorAll('[data-comnpay-refund-open]').forEach(function (opener) {
      var modal = document.getElementById(opener.getAttribute('data-comnpay-refund-open'));
      var form = modal.querySelector('form');
      var amount = form.querySelector('[name="amount"]');
      var reason = form.querySelector('[name="reason"]');
      var comment = form.querySelector('[name="comment"]');
      var submit = form.querySelector('[data-comnpay-submit]');
      var error = form.querySelector('[data-comnpay-error]');
      var remaining = form.querySelector('[data-comnpay-remaining]');
      var refundable = parseFloat(modal.dataset.refundable);
      var defaultLabel = submit.textContent;
      var sent = false;

      function money(value) {
        try {
          return new Intl.NumberFormat(modal.dataset.locale, { style: 'currency', currency: modal.dataset.currency }).format(value);
        } catch (e) {
          return value.toFixed(2) + ' ' + modal.dataset.currency;
        }
      }

      // Le bouton reprend le montant et le nom du client : on valide ce qu'on lit, pas un simple « OK ».
      function refresh() {
        var value = parseAmount(amount.value);
        var amountOk = value > 0 && value <= refundable + 0.001;
        var reasonOk = reason.value !== '' && (reason.value !== modal.dataset.reasonOther || comment.value.trim() !== '');

        error.hidden = amountOk || amount.value.trim() === '';
        error.textContent = modal.dataset.errorAmount;
        amount.classList.toggle('is-invalid', !error.hidden);
        remaining.textContent = amountOk ? money(Math.max(0, refundable - value)) : '--';
        submit.textContent = amountOk
          ? modal.dataset.label.replace('%amount%', money(value)).replace('%customer%', modal.dataset.customer)
          : defaultLabel;
        submit.disabled = sent || !amountOk || !reasonOk;
      }

      [amount, reason, comment].forEach(function (field) {
        field.addEventListener('input', refresh);
        field.addEventListener('change', refresh);
      });

      form.addEventListener('submit', function (event) {
        if (sent || submit.disabled) {
          event.preventDefault();
          return;
        }
        sent = true;
        submit.disabled = true;
        submit.textContent = modal.dataset.labelSending;
      });

      opener.addEventListener('click', function () {
        document.body.appendChild(modal);
        refresh();
        window.$(modal).modal('show');
      });
    });
  })();
</script>
