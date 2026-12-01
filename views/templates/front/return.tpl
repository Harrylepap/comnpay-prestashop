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
{extends file='page.tpl'}

{block name='page_title'}
  {l s='Your payment' mod='comnpay'}
{/block}

{block name='page_content'}
  {if $comnpay_state == 'waiting'}
    <p class="alert alert-info">{l s='Your payment is being confirmed, please wait a moment…' mod='comnpay'}</p>
    <script>
      setTimeout(function () { window.location.replace({$comnpay_refresh_url|json_encode nofilter}); }, {$comnpay_refresh_delay|intval});
    </script>
  {elseif $comnpay_state == 'delayed'}
    <p class="alert alert-info">{l s='Confirming your payment is taking longer than expected. You will receive an e-mail as soon as your order is validated. There is no need to pay a second time.' mod='comnpay'}</p>
  {elseif $comnpay_state == 'cancelled'}
    <p class="alert alert-warning">{l s='The payment did not go through. Your cart has been kept.' mod='comnpay'}</p>
    <a class="btn btn-primary" href="{$comnpay_order_url}">{l s='Choose a payment method' mod='comnpay'}</a>
  {else}
    <p class="alert alert-danger">{l s='Your payment was refused. Your cart has been kept.' mod='comnpay'}</p>
    <a class="btn btn-primary" href="{$comnpay_order_url}">{l s='Try again' mod='comnpay'}</a>
  {/if}
{/block}
