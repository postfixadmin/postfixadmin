{if isset($search._)}
    {assign var="search" value=$search._}
{else}
    {assign var="search" value=''}
{/if}

<div class="card-header text-center fw-bold">
    {$PALANG.pOverview_mailbox_title}
</div>

<div class="card-body">
    {if $pagination_mailbox}
        <div class="mb-3">
            {include file="_pagination.tpl" pagination=$pagination_mailbox pagination_label=$PALANG.pOverview_mailbox_title}
        </div>
    {/if}
    <div class="mailbox-list-scroll">
    <table class="table table-hover table-sm table-striped align-middle" id="mailbox_table">
        <thead>
        {#tr_header#|raw} {* trusted HTML from configs/menu.conf *}
        {if $CONF.show_status===YES}
            <th></th>
        {/if}
        <th>{$PALANG.pOverview_mailbox_username}</th>
        {if $display_mailbox_aliases==true}
            <th>{$PALANG.to}</th>
        {/if}
        <th>{$PALANG.name}</th>
        {if $CONF.quota===YES}
            <th>{$PALANG.pOverview_mailbox_quota}</th>{/if}
        <th>{$PALANG.last_modified}</th>
        {if $password_expiration}
            <th class="text-center text-nowrap">{$PALANG.password}</th>
        {/if}
        <th>{$PALANG.active}</th>
        {if $show_mailbox_mfa|default:false}<th>{$PALANG.mfa}</th>{/if}
        {if $CONF.smtp_active_flag===YES}
            <th>{$PALANG.smtp_active}</th>{/if}
        {assign var="colspan" value="`$colspan-6`"}
        <th colspan="{$colspan}">&nbsp;</th>
        </tr>
        </thead>
        <tbody>
        {foreach from=$tMailbox item=item key=i}
            <tr>
                {if $CONF.show_status===YES}
                    <td>{$gen_show_status_mailbox[$i]|raw}</td>
                {/if}
                <td>
                    {if $search eq ""}
                        {$item.username}
                    {else}
                        {$item.username|replace:$search:"<span class='searchresult'>$search</span>"}
                    {/if}
                </td>
                {if $display_mailbox_aliases==true}
                    <td>
                        {if $item.goto_mailbox == 1}
                            {$PALANG.To_Mailbox}
                            <br/>
                        {else}
                            {$PALANG.To_Forward_Only}
                            <br/>
                        {/if}
                        {foreach from=$item.goto_other item=item2 key=j}
                            {if $search eq ""}
                                {$item2}
                            {else}
                                {$item2|replace:$search:"<span class='searchresult'>$search</span>"}
                            {/if}
                            <br/>
                        {/foreach}
                    </td>
                {/if}
                <td>{$item.name}</td>
                {if $CONF.quota===YES}
                    <td>
                        {if $item.quota==0}
                            <div class="quota_bar">
                                <span class="quota_label">{if $boolconf_used_quotas}{$divide_quota.current[$i]} / &infin;{else}&infin;{/if}</span>
                            </div>
                        {elseif $item.quota<0}
                            {$PALANG.pOverview_disabled}
                        {else}
                            {if $boolconf_used_quotas}
                                {assign var="quota_level" value="low"}
                                {if $divide_quota.percent[$i] > $CONF.quota_level_high_pct}
                                    {assign var="quota_level" value="high"}
                                {elseif $divide_quota.percent[$i] > $CONF.quota_level_med_pct}
                                    {assign var="quota_level" value="mid"}
                                {/if}
                                <div class="quota_bar">
                                    <span class="quota_fill quota_{$quota_level}" style="width:{$divide_quota.percent[$i]}%;"></span>
                                    <span class="quota_label quota_text_{$quota_level}">{$divide_quota.current[$i]} / {$divide_quota.quota[$i]}</span>
                                </div>
                            {else}
                                {$divide_quota.quota[$i]}
                            {/if}
                        {/if}
                    </td>
                {/if}
                <td>{$item.modified}</td>
                {if $password_expiration}
                    <td class="text-center">
                        {if $item.password_expiration_never}
                            <span class="bi bi-key text-secondary" role="img"
                                title="{$password_expiration_never_label}"
                                aria-label="{$password_expiration_never_label}"></span>
                        {elseif $item.password_expiration_expired}
                            <span class="bi bi-key-fill text-danger" role="img"
                                title="{$PALANG.pStatus_expired}{$item.password_expiration}"
                                aria-label="{$PALANG.pStatus_expired}{$item.password_expiration}"></span>
                        {else}
                            <span class="bi bi-key-fill text-success" role="img"
                                title="{$password_expiration_on_label} {$item.password_expiration}"
                                aria-label="{$password_expiration_on_label} {$item.password_expiration}"></span>
                        {/if}
                    </td>
                {/if}
                <td><a class="btn btn-sm btn-{if ($item.active==0)}info{else}warning{/if} list-action-icon" title="{$PALANG.active}: {if $item.active==1}{$PALANG.YES}{else}{$PALANG.NO}{/if}" aria-label="{$PALANG.active}: {if $item.active==1}{$PALANG.YES}{else}{$PALANG.NO}{/if}"
                    href="{#url_editactive#}mailbox&amp;id={$item.username|escape:"url"}&amp;active={if ($item.active==0)}1{else}0{/if}&amp;token={CSRF_Token type="url"}"
                    >{if $item.active==1}
                            <span class="bi bi-check-lg" aria-hidden="true"></span>
                            {else}
                            <span class="bi bi-square" aria-hidden="true"></span>
                            {/if}</a></td>
                {if $show_mailbox_mfa|default:false}<td>{if $item.mfa}{$PALANG.YES}{else}{$PALANG.NO}{/if}</td>{/if}
                {if $CONF.smtp_active_flag===YES}
                    <td><a class="btn btn-sm btn-{if ($item.smtp_active==0)}info{else}warning{/if} list-action-icon" title="{$PALANG.smtp_active}: {if $item.smtp_active==1}{$PALANG.YES}{else}{$PALANG.NO}{/if}" aria-label="{$PALANG.smtp_active}: {if $item.smtp_active==1}{$PALANG.YES}{else}{$PALANG.NO}{/if}"
                        href="{#url_editactive#}mailbox&amp;id={$item.username|escape:"url"}&amp;active={if ($item.smtp_active==0)}1{else}0{/if}&amp;field=smtp_active&amp;token={CSRF_Token type="url"}"
                        >{if $item.smtp_active==1}
                                <span class="bi bi-check-lg" aria-hidden="true"></span>
                                {else}
                                <span class="bi bi-square" aria-hidden="true"></span>
                                {/if}</a></td>
                {/if}
                {if $CONF.vacation_control_admin===YES && $CONF.vacation===YES}
                    {if $item.v_active!==-1}
                        {if $item.v_active==1}
                            {assign var="v_active" value=$PALANG.pOverview_vacation_edit}
                        {else}
                            {assign var="v_active" value=$PALANG.pOverview_vacation_option}
                        {/if}
                        <td><a class="btn btn-sm btn-{if ($item.v_active==0)}info{else}warning{/if} list-action-icon" title="{$v_active}" aria-label="{$v_active}"
                            href="vacation.php?username={$item.username|escape:"url"}"><span class="bi bi-arrow-repeat" aria-hidden="true"></span></a></td>
                    {/if}
                {else}
                    <td>&nbsp;</td>
                {/if}
                {assign var="edit_aliases" value=0}
                {if $authentication_has_role.global_admin!==true && $CONF.alias_control_admin===YES}{assign var="edit_aliases" value=1}{/if}
                {if $authentication_has_role.global_admin==true && $CONF.alias_control===YES}{assign var="edit_aliases" value=1}{/if}
                {if $edit_aliases==1}
                    <td><a class="btn btn-sm btn-primary list-action-icon" title="{$PALANG.alias}" aria-label="{$PALANG.alias}" href="edit.php?table=alias&amp;edit={$item.username|escape:"url"}"><span
                                    class="bi bi-envelope" aria-hidden="true"></span></a></td>
                {/if}
                <td><a class="btn btn-sm btn-primary list-action-icon" title="{$PALANG.edit}" aria-label="{$PALANG.edit}" href="edit.php?table=mailbox&amp;edit={$item.username|escape:"url"}"><span
                                class="bi bi-pencil" aria-hidden="true"></span></a></td>
                <td>
                    <form method="post" action="delete.php">
                        <input type="hidden" name="table" value="mailbox">
                        <input type="hidden" name="delete" value="{$item.username}">
                        {CSRF_Token}
                        <button type="submit" class="btn btn-sm btn-danger list-action-icon" title="{$PALANG.del}" aria-label="{$PALANG.del}"
                                onclick="return confirm('{$PALANG.confirm_delete_mailbox|escape:'javascript'|replace:'%s':{$item.username|escape:'javascript'}|escape:'force'}')">
                            <span class="bi bi-trash" aria-hidden="true"></span>
                        </button>
                    </form>
                </td>
            </tr>
        {/foreach}
        </tbody>
    </table>
    </div>
    {if $pagination_mailbox}
        <div class="mt-3">
            {include file="_pagination.tpl" pagination=$pagination_mailbox pagination_label=$PALANG.pOverview_mailbox_title}
        </div>
    {/if}
</div>
