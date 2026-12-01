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
<p>{l s='You will be redirected to the ComNpay secure payment page to enter your card details.' mod='comnpay'}</p>
{if $comnpay_preauthorization}
  <p>{l s='Your card will be charged when your order is shipped.' mod='comnpay'}</p>
{/if}
