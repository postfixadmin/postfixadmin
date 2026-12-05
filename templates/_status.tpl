{* Status indicators for one alias/mailbox, as returned by gen_show_status().
   Parameters: status = list of ['color' => ?string, 'title' => ?string]; inactive entries (no color) keep the columns aligned. *}
{strip}
{foreach $status as $indicator}
    {if $indicator.color}
        <span class="status-indicator" role="img" title="{$indicator.title}" aria-label="{$indicator.title}" style="background-color:{$indicator.color}">{$CONF.show_status_text}</span>
    {else}
        <span class="status-indicator">{$CONF.show_status_text}</span>
    {/if}
    &nbsp;
{/foreach}
{/strip}
