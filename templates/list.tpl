{* Print a list cell value, optionally wrapped in a link. All parameters are plain values and are escaped here. *}
{function name=list_cell_link href='' title='' text=''}{if $href != ''}<a href="{$href}"{if $title != ''} title="{$title}"{/if}>{$text}</a>{else}{$text}{/if}{/function}
{function name=list_status status=[]}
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
{/function}

{assign var="mailbox_overview" value=$mailbox_overview|default:false}
<div id="{$id_div}" class="card">

    {if ($admin_list|count > 1) || ($table == 'domain' && $dns_check_mode > 0)}
        <div class="card-header">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                {if ($admin_list|count > 1)}
                    <form name="frmOverview" method="post" action="" class="d-inline">
                        {html_options name='username' output=$admin_list values=$admin_list selected=$admin_selected onchange="this.form.submit();"}
                        <noscript><input class="button" type="submit" name="go" value="{$PALANG.go}"/></noscript>
                    </form>
                {/if}
                {if $table == 'domain' && $dns_check_mode > 0}
                    <form method="post" action="refresh-domain-dns.php" class="d-inline">
                        <input type="hidden" name="username" value="{$admin_selected}">
                        {if isset($search.dns_active) && $search.dns_active == 0}<input type="hidden" name="search_dns_active" value="0">{/if}
                        {CSRF_Token}
                        <button type="submit" class="btn btn-sm btn-secondary" title="{$PALANG.dns_refresh}" aria-label="{$PALANG.dns_refresh}">
                            <span class="bi bi-arrow-clockwise" aria-hidden="true"></span> DNS
                        </button>
                    </form>
                    {if $dns_inactive_count > 0}
                        <a class="btn btn-sm btn-danger" href="list.php?table=domain{if $admin_list|count > 1}&amp;username={$admin_selected|escape:'url'}{/if}&amp;search%5Bdns_active%5D=0">
                            <span class="bi bi-exclamation-triangle" aria-hidden="true"></span> DNS ({$dns_inactive_count})
                        </a>
                    {/if}
                    {if isset($search.dns_active) && $search.dns_active == 0}
                        <a class="btn btn-sm btn-outline-secondary" href="list.php?table=domain&amp;reset_search=1{if $admin_list|count > 1}&amp;username={$admin_selected|escape:'url'}{/if}">
                            <span class="bi bi-x-lg" aria-hidden="true"></span>
                        </a>
                    {/if}
                    <small class="text-muted">{$PALANG.dns_oldest_check}: {$dns_oldest_checked|default:$PALANG.dns_not_checked}</small>
                {/if}
            </div>
        </div>
    {/if}

    {if $msg.show_simple_search}
        {#form_search#|raw} {* trusted HTML from configs/menu.conf *}
    {/if}

    {if $msg.show_simple_search}
        {if ($search|count > 0)}
            <div class='searchparams'>
                <p>{$PALANG.searchparams}
                    {foreach key=key item=field from=$search}
                        <span>{if $struct.$key.label}{$struct.$key.label}{else}{$key}{/if}
                            {if isset($searchmode.$key)}{$searchmode.$key}{else}={/if} {$field}
                </span>
                    {/foreach}
                    <span><a href="list.php?table={$table}&reset_search=1">[x]</a></span>
            </div>
        {/if}
    {/if}

    {if $msg.list_header}
        <div class="card-header text-center fw-bold">
            {$PALANG.{$msg.list_header}}
        </div>
    {/if}

    <div class="card-body">
        {if isset($pagination) && $pagination}
            <div class="mb-3">
                {include file="_pagination.tpl" pagination=$pagination pagination_label=$pagination_label}
            </div>
        {/if}
        {if $table == 'domain'}
            <div class="domain-list-scroll">
        {elseif $mailbox_overview}
            <div class="mailbox-list-scroll">
        {elseif $table == 'alias' || $table == 'aliasdomain'}
            <div class="virtual-list-scroll">
        {/if}
        <table class="table table-hover table-sm table-striped align-middle" id="{if $mailbox_overview}mailbox_table{else}admin_table{/if}">
            <!-- TODO: 'admin_table' needed because of CSS for table header -->
            <thead>
            <tr{if $mailbox_overview} class="header"{/if}>
                {foreach key=key item=field from=$struct}
                    {if $field.display_in_list == 1 && ($field.label || ($mailbox_overview && $key == 'status'))}{* mailbox status has an intentionally blank header *}
                        <th scope="col" class="list-col-{$key}{if $mailbox_overview && $key == 'password_expiration'} text-center text-nowrap{/if}">{$field.label}</th>
                    {/if}
                {/foreach}
                {if $mailbox_overview}
                    {assign var="edit_mailbox_alias" value=(($authentication_has_role.global_admin && $CONF.alias_control === YES) || (!$authentication_has_role.global_admin && $CONF.alias_control_admin === YES))}
                    <th colspan="{if $edit_mailbox_alias}4{else}3{/if}">&nbsp;</th>
                {else}
                    <th class="list-col-action">&nbsp;</th>
                    <th class="list-col-action">&nbsp;</th>
                {/if}
            </tr>
            </thead>
            <tbody>
            {foreach key=itemkey from=$items item=item}
                <tr>

                    {foreach key=key item=field from=$struct}
                        {if $field.display_in_list == 1 && ($field.label || ($mailbox_overview && $key == 'status'))}

                            {* linktext/linkto/linktitle are plain (unescaped) values; list_cell_link escapes them on output *}
                            {assign "linktext" $item.$key}
                            {assign "linkto" ""}
                            {assign "linktitle" ""}
                            {if $field.linkto != '' && ($item.$id_field != '' || $item.$id_field > 0) }
                                {* unquoted on purpose: a modifier inside "{...}" would be auto-escaped here and again on output *}
                                {assign "linkto" $field.linkto|replace:'%s':($item.$id_field|escape:url)} {* TODO: use label field instead *}
                                {if $table == 'domain' && $key == 'domain'}
                                    {if isset($struct.maxquota) && $struct.maxquota.display_in_list == 0 && isset($item.maxquota)}
                                        {if $item.maxquota < 0}
                                            {assign "maxquota_text" "{$PALANG.quota_not_managed}"}
                                        {elseif $item.maxquota == 0}
                                            {assign "maxquota_text" "{$PALANG.pOverview_unlimited}"}
                                        {else}
                                            {assign "maxquota_text" "{$item.maxquota} MB"}
                                        {/if}
                                        {assign "linktitle" "{$PALANG.pAdminList_domain_maxquota}: {$maxquota_text}"}
                                    {/if}
                                    {if isset($struct.password_expiry) && $struct.password_expiry.display_in_list == 0 && isset($item.password_expiry)}
                                        {if $linktitle != ''}{assign "linktitle" "{$linktitle}\n"}{/if}
                                        {assign "linktitle" "{$linktitle}{$PALANG.password_expiration}: {$item.password_expiry}"}
                                    {/if}
                                {/if}
                            {/if}

                            {if $table == 'foo' && $key == 'bar'}
                                <td>Special handling (complete table row) for {$table} / {$key}</td>
                            {else}
                                <td class="list-col-{$key}{if $mailbox_overview}{if $key == 'status'} text-nowrap{elseif $key == 'password_expiration'} text-center{/if}{/if}">
                                    {if $table == 'foo' && $key == 'bar'}
                                        Special handling (td content) for {$table} / {$key}
                                    {elseif $table == 'aliasdomain' && $key == 'target_domain' && $struct.target_domain.linkto == 'target'}
                                        <a href="list-virtual.php?domain={$item.target_domain|escape:"url"}">{$item.target_domain}</a>
                                    {elseif $table == 'domain' && $key == 'domain'}
                                        {call list_cell_link href=$linkto title=$linktitle text=$linktext} {if isset($item.mfa) && $item.mfa}<span class="badge text-bg-success">{$PALANG.mfa}</span>{/if}
                                        {if $item.full_mailbox_count > 0}<span class="text-danger">({$item.full_mailbox_count})</span>{/if}
                                        {if $dns_check_mode > 0 && isset($item.dns_active) && $item.dns_active == 0}<span class="bi bi-exclamation-triangle text-danger" role="img" aria-label="Inactive DNS" title="Inactive DNS"></span>{/if}
                                        {*                    {elseif $table == 'domain' && $key == 'domain'}
                                                                <a href="list.php?table=domain&domain={$item.domain|escape:"url"}">{$item.domain}</a>
                                        *}
                                    {elseif $mailbox_overview && $key == 'username'}
                                        {$item.username|highlight:$mailbox_search}
                                    {elseif $mailbox_overview && $key == 'goto_other'}
                                        {if $item.goto_mailbox == 1}
                                            {$PALANG.To_Mailbox}
                                            <br/>
                                        {else}
                                            {$PALANG.To_Forward_Only}
                                            <br/>
                                        {/if}
                                        {foreach from=$item.goto_other item=item2 key=j}
                                            {$item2|highlight:$mailbox_search}
                                            <br/>
                                        {/foreach}
                                    {elseif $mailbox_overview && $key == 'password_expiration'}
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
                                    {elseif $mailbox_overview && $key == 'smtp_active'}
                                        <a class="btn btn-sm btn-{if ($item.smtp_active==0)}info{else}warning{/if} list-action-icon" title="{$PALANG.smtp_active}: {if $item.smtp_active==1}{$PALANG.YES}{else}{$PALANG.NO}{/if}" aria-label="{$PALANG.smtp_active}: {if $item.smtp_active==1}{$PALANG.YES}{else}{$PALANG.NO}{/if}"
                                        href="{#url_editactive#}mailbox&amp;id={$item.username|escape:"url"}&amp;active={if ($item.smtp_active==0)}1{else}0{/if}&amp;field=smtp_active&amp;token={CSRF_Token type="url"}"
                                        >{if $item.smtp_active==1}
                                                <span class="bi bi-check-lg" aria-hidden="true"></span>
                                                {else}
                                                <span class="bi bi-square" aria-hidden="true"></span>
                                                {/if}</a>
                                    {elseif $key == 'mfa'}
                                        {if $item.mfa}{$PALANG.YES}{else}{$PALANG.NO}{/if}
                                    {elseif $key == 'active'}
                                        {if $item._can_edit}
                                            <a class="btn btn-sm btn-{if ($item.active==0)}info{else}warning{/if} list-action-icon" title="{$field.label}: {$item._active}" aria-label="{$field.label}: {$item._active}"
                                            href="{#url_editactive#}{$table}&amp;id={$item.$id_field|escape:"url"}&amp;active={if ($item.active==0)}1{else}0{/if}&amp;token={CSRF_Token type="url"}">
                                                {if $item._active == $PALANG['YES']}
                                                    <span class="bi bi-check-lg" aria-hidden="true"></span>
                                                {else}
                                                    <span class="bi bi-square" aria-hidden="true"></span>
                                                {/if}
                                            </a>
                                        {else}
                                            {$item._active}
                                        {/if}
                                        {if $table == 'domain' && isset($item.smtp_status)}
                                            {assign var="smtp_count" value=$item.smtp_status}
                                            {assign var="smtp_total" value=$item.mailbox_count}
                                            {assign var="smtp_color" value="secondary"}
                                            {assign var="smtp_label" value=$PALANG.smtp_domain_empty}
                                            {if $smtp_total > 0}
                                                {if $smtp_count == 0}
                                                    {assign var="smtp_color" value="danger"}
                                                    {assign var="smtp_label" value=$PALANG.smtp_domain_none}
                                                {elseif $smtp_count == $smtp_total}
                                                    {assign var="smtp_color" value="success"}
                                                    {assign var="smtp_label" value=$PALANG.smtp_domain_all}
                                                {else}
                                                    {assign var="smtp_color" value="warning"}
                                                    {assign var="smtp_label" value=$PALANG.smtp_domain_some}
                                                {/if}
                                            {/if}
                                            {assign var="smtp_tooltip" value=$PALANG.smtp_domain_tooltip|replace:'%enabled%':$smtp_count|replace:'%total%':$smtp_total}
                                            <button type="button" class="btn btn-sm btn-{$smtp_color} list-action-icon ms-1"
                                                    aria-haspopup="dialog"
                                                    title="{$smtp_tooltip}"
                                                    aria-label="{$PALANG.smtp_active}: {$smtp_label}, {$smtp_count}/{$smtp_total}"
                                                    onclick="this.nextElementSibling.showModal();">
                                                <span class="bi bi-envelope" aria-hidden="true"></span>
                                            </button>
                                            <dialog class="p-0 border rounded shadow bg-body text-body"
                                                    aria-labelledby="smtp-title-{$itemkey}">
                                                <div class="modal-header gap-3 p-3 border-bottom">
                                                    <h2 class="modal-title h5" id="smtp-title-{$itemkey}">{$PALANG.smtp_active} · {$item.domain}</h2>
                                                    <form method="dialog">
                                                        <button type="submit" class="btn-close" aria-label="{$PALANG.cancel}" autofocus></button>
                                                    </form>
                                                </div>
                                                <div class="modal-body p-3">
                                                    <p class="mb-0">{$smtp_label} · {$smtp_count}/{$smtp_total}</p>
                                                    {if $smtp_total > 0}
                                                        <form class="d-flex flex-wrap gap-2 mt-3" method="post" action="domain-smtp.php"
                                                              data-confirm="{$PALANG.smtp_domain_confirm}"
                                                              onsubmit="return confirm(this.dataset.confirm);">
                                                            {CSRF_Token}
                                                            <input type="hidden" name="domain" value="{$item.domain}">
                                                            {if $smtp_count < $smtp_total}
                                                                <button type="submit" name="enabled" value="1" class="btn btn-sm btn-outline-success">{$PALANG.smtp_domain_enable}</button>
                                                            {/if}
                                                            {if $smtp_count > 0}
                                                                <button type="submit" name="enabled" value="0" class="btn btn-sm btn-outline-danger">{$PALANG.smtp_domain_disable}</button>
                                                            {/if}
                                                        </form>
                                                    {/if}
                                                </div>
                                            </dialog>
                                        {/if}
                                    {elseif $field.type == 'bool'}
                                        {assign "tmpkey" "_{$key}"}{$item.{$tmpkey}}
                                    {elseif $field.type == 'list'}
                                        {foreach key=key2 item=field2 from=$item.$key}{$field2}<br>{/foreach}
                                    {elseif $field.type == 'pass'}
                                        (hidden)
                                    {elseif $field.type == 'quot'}
                                        {assign "tmpkey" "_{$key}_percent"}
                                        {assign "quota_bar_key" "_{$key}_bar"}
                                        {assign "quota_border_key" "_{$key}_keep_border"}
                                        {assign "quota_percent" $item[$tmpkey]}
                                        {if isset($item[$quota_bar_key]) && !$item[$quota_bar_key]}
                                            {call list_cell_link href=$linkto title=$linktitle text=$linktext}
                                        {else}
                                            {assign var="quota_fill" value=($quota_percent > -1 || $quota_percent === '')}
                                            {if $quota_percent > $CONF.quota_level_high_pct}
                                                {assign var="quota_level" value="high"}
                                            {elseif $quota_percent > $CONF.quota_level_med_pct}
                                                {assign var="quota_level" value="mid"}
                                            {else}
                                                {assign var="quota_level" value="low"}
                                            {/if}
                                            {assign "quota_tooltip" ""}
                                            {if $table == 'domain' && $key == 'total_quot' && isset($item.total_quota_used)}
                                                {assign "quota_tooltip" "{$PALANG.quota_assigned}: {$linktext}\n{$PALANG.quota_used}: {$item.total_quota_used} MB"}
                                            {/if}
                                            <div class="quota_bar{if !$quota_fill && empty($item[$quota_border_key]) && !($table == 'domain' && (($key == 'aliases_quot' && $item.aliases == 0) || ($key == 'mailboxes_quot' && $item.mailboxes == 0) || ($key == 'total_quot' && $item.quota == 0)))} quota_no_border{/if}"{if $quota_tooltip != ''} title="{$quota_tooltip}"{/if}>
                                                {if $quota_fill}
                                                    <span class="quota_fill quota_{$quota_level}" style="width:{$quota_percent}%;"></span>
                                                    <span class="quota_label quota_text_{$quota_level}">{call list_cell_link href=$linkto title=$linktitle text=$linktext}</span>
                                                {else}
                                                    <span class="quota_label">{if $table == 'domain' && $key == 'total_quot' && $item.quota == 0 && $CONF.used_quotas === YES && isset($item.total_quota_used)}{$item.total_quota_used} / &infin;{else}{call list_cell_link href=$linkto title=$linktitle text=$linktext}{/if}</span>
                                                {/if}
                                            </div>
                                        {/if}

                                    {elseif $field.type == 'txtl'}
                                        {foreach key=key2 item=field2 from=$item.$key}{$field2}<br>{/foreach}
                                    {elseif $field.type == 'stat'}
                                        {call list_status status=$item.$key}
                                    {else}
                                        {call list_cell_link href=$linkto title=$linktitle text=$linktext}
                                    {/if}
                                </td>
                            {/if}
                        {/if}
                    {/foreach}

                    {if $mailbox_overview}
                        <td>
                            {if $CONF.vacation_control_admin === YES && $CONF.vacation === YES && $item.v_active !== -1}
                                {if $item.v_active==1}
                                    {assign var="v_active" value=$PALANG.pOverview_vacation_edit}
                                {else}
                                    {assign var="v_active" value=$PALANG.pOverview_vacation_option}
                                {/if}
                                <a class="btn btn-sm btn-{if ($item.v_active==0)}info{else}warning{/if} list-action-icon" title="{$v_active}" aria-label="{$v_active}"
                                    href="vacation.php?username={$item.username|escape:"url"}"><span class="bi bi-arrow-repeat" aria-hidden="true"></span></a>
                            {else}&nbsp;{/if}
                        </td>
                        {if $edit_mailbox_alias}
                            <td><a class="btn btn-sm btn-primary list-action-icon" title="{$PALANG.alias}" aria-label="{$PALANG.alias}" href="edit.php?table=alias&amp;edit={$item.username|escape:"url"}"><span
                                            class="bi bi-envelope" aria-hidden="true"></span></a></td>
                        {/if}
                    {/if}
                    <td class="list-col-action">{if $item._can_edit}
                            <a class="btn btn-sm btn-primary list-action-icon" title="{$PALANG.edit}" aria-label="{$PALANG.edit}"
                            href="edit.php?table={$table|escape:"url"}&amp;edit={$item.$id_field|escape:"url"}"><span
                                        class="bi bi-pencil" aria-hidden="true"></span></a>
                        {else}&nbsp;
                        {/if}
                    </td>
                    <td class="list-col-action">{if $item._can_delete}
                            <form method="post" action="{#url_delete#}">
                                <input type="hidden" name="table" value="{$table}">
                                <input type="hidden" name="delete" value="{$item.$id_field}">
                                {CSRF_Token}

                                <button class="btn btn-sm btn-danger list-action-icon" title="{$PALANG.del}" aria-label="{$PALANG.del}"
                                        onclick="return confirm('{$PALANG.{$msg.confirm_delete}|escape:'javascript'|replace:'%s':{$item.$id_field|escape:'javascript'}|escape:'force'}')">
                                    <span class="bi bi-trash" aria-hidden="true"></span>
                                </button>
                            </form>
                        {else}&nbsp;{/if}
                    </td>
                </tr>
            {/foreach}
            </tbody>
        </table>
        {if $table == 'domain' || $table == 'alias' || $table == 'aliasdomain' || $mailbox_overview}</div>{/if}
        {if isset($pagination) && $pagination}
            <div class="mt-3">
                {include file="_pagination.tpl" pagination=$pagination pagination_label=$pagination_label}
            </div>
        {/if}
    </div>

    <div class="card-footer{if $mailbox_overview} d-flex flex-wrap justify-content-between align-items-center gap-2{/if}">
        <div class="btn-group">
            {if $msg.can_create}
                {assign var=tmpdomain value=""}
                {if isset($fDomain)}
                    {assign var=tmpdomain value="&domain={$fDomain|escape:url}"} {* plain '&' - escaped on output *}
                {/if}
                <a href="edit.php?table={$table|escape:"url"}{$tmpdomain}" role="button"
                    class="btn btn-secondary"><span
                            class="bi bi-plus-circle"
                            aria-hidden="true"></span> {$PALANG.{$formconf.create_button}}</a>
            {/if}
            <a href="list.php?table={$table|escape:"url"}&amp;output=csv&amp;domain={$domain_selected|escape:url}"
                role="button"
                class="btn btn-secondary"><span class="bi bi-box-arrow-up-right"
                                                aria-hidden="true"></span> {$PALANG.download_csv}</a>
        </div>
    </div>
</div>
