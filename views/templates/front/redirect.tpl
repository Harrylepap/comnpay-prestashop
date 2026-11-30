{extends file='page.tpl'}

{block name='page_title'}
  {l s='Redirecting to secure payment' mod='comnpay'}
{/block}

{block name='page_content'}
  <p>{l s='You are about to be redirected to the ComNpay secure payment page.' mod='comnpay'}</p>

  <form id="comnpay-redirect-form" action="{$comnpay_action}" method="post">
    {foreach from=$comnpay_fields key=name item=value}
      <input type="hidden" name="{$name}" value="{$value}">
    {/foreach}
    <button type="submit" class="btn btn-primary">{l s='Continue to payment' mod='comnpay'}</button>
  </form>

  <script>
    document.getElementById('comnpay-redirect-form').submit();
  </script>
{/block}
