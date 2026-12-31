<div class="table-responsive">
    <table id="admin_table" class="table table-hover table-sm align-middle mb-0">
        <thead>
            <tr>
                <th scope="col">{$struct.mailbox.label|default:$PALANG.pFetchmail_field_mailbox}</th>
                <th scope="col">{$PALANG.pFetchmail_remote_account}</th>
                <th scope="col">{$PALANG.pFetchmail_status}</th>
                <th scope="col">{$PALANG.pFetchmail_last_attempt}</th>
                <th scope="col">{$PALANG.pFetchmail_actions}</th>
            </tr>
        </thead>
        <tbody>
            {foreach $items as $item}
                <tr>
                    <th scope="row" class="text-break">{if !empty($struct.mailbox.display_in_list)}{$item.mailbox}{/if}</th>
                    <td>
                        {if !empty($struct.src_user.display_in_list) && $item.src_user}
                            <div class="text-break">{$item.src_user}</div>
                        {/if}
                        <small class="d-flex flex-wrap gap-1 column-gap-2 text-body-secondary">
                            {if !empty($struct.src_server.display_in_list) && $item.src_server}
                                <span class="text-break">{$item.src_server}</span>
                            {/if}
                            <span class="text-nowrap">
                                {if !empty($struct.protocol.display_in_list)}{$item.protocol}{/if}
                                {if !empty($struct.usessl.display_in_list) && $item._usessl == $PALANG.YES} SSL{/if}
                            </span>
                        </small>
                    </td>
                    <td>
                        {if !empty($fetchmail_validation_enabled) && !$item._validation_passed}
                            <span class="small text-body-secondary">{$item._validation_label}</span>
                        {/if}
                        {if !empty($struct.active.display_in_list) && (empty($fetchmail_validation_enabled) || $item._validation_passed)}
                            {if !empty($fetchmail_validation_enabled) && $item._validation_passed && $item._can_edit}
                                <form method="get" action="editactive.php" class="m-0">
                                    <input type="hidden" name="table" value="fetchmail">
                                    <input type="hidden" name="id" value="{$item.$id_field}">
                                    <input type="hidden" name="active" value="{if $item._active == $PALANG.YES}0{else}1{/if}">
                                    <input type="hidden" name="token" value="{CSRF_Token type='url'}">
                                    <button type="submit" class="btn btn-sm btn-{if $item._active == $PALANG.YES}success{else}outline-secondary{/if}"
                                            title="{if $item._active == $PALANG.YES}{$PALANG.pFetchmail_deactivate}{else}{$PALANG.pFetchmail_activate}{/if}"
                                            aria-label="{if $item._active == $PALANG.YES}{$PALANG.pFetchmail_deactivate}{else}{$PALANG.pFetchmail_activate}{/if}">{if $item._active == $PALANG.YES}{$PALANG.active}{else}{$PALANG.inactive}{/if}</button>
                                </form>
                            {else}
                                <span class="badge rounded-pill text-bg-{if $item._active == $PALANG.YES}success{else}secondary{/if}">
                                    {if $item._active == $PALANG.YES}{$PALANG.active}{else}{$PALANG.inactive}{/if}
                                </span>
                            {/if}
                        {/if}
                    </td>
                    <td class="text-nowrap">
                        {if !empty($struct.date.display_in_list)}
                            {if !$item.date || $item.date == '2000-01-01' || $item.date == '2000-01-01 00:00:00'}&mdash;{else}{$item.date}{/if}
                        {/if}
                    </td>
                    <td>
                        <div class="d-flex flex-wrap align-items-center gap-1">
                            {if $item._can_edit}
                                <a class="btn btn-sm btn-outline-secondary list-action-icon" title="{$PALANG.edit}" aria-label="{$PALANG.edit}"
                                   href="edit.php?table=fetchmail&amp;edit={$item.$id_field|escape:'url'}">
                                    <span class="bi bi-pencil" aria-hidden="true"></span>
                                </a>
                            {/if}
                            {if !empty($fetchmail_validation_enabled) && $item._can_edit}
                                <form method="post" action="validate-fetchmail.php">
                                    {CSRF_Token}
                                    <input type="hidden" name="id" value="{$item.$id_field}">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{$PALANG.pFetchmail_validate_connection}</button>
                                </form>
                            {/if}
                            <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap"
                                    data-bs-toggle="collapse" data-bs-target="#fetchmail-detail-{$item@index}"
                                    aria-expanded="false" aria-controls="fetchmail-detail-{$item@index}">
                                {$PALANG.pFetchmail_details}
                            </button>
                            {if $item._can_delete}
                                <form method="post" action="{#url_delete#}">
                                    <input type="hidden" name="table" value="fetchmail">
                                    <input type="hidden" name="delete" value="{$item.$id_field}">
                                    {CSRF_Token}
                                    {assign var=destination value=$item.$id_field}
                                    {if !empty($struct.mailbox.display_in_list) && !empty($item.mailbox)}
                                        {assign var=destination value=$item.mailbox}
                                    {/if}
                                    {assign var=prompt value=$PALANG.{$msg.confirm_delete}|replace:'%s':$destination}
                                    {if !empty($struct.src_user.display_in_list) && $item.src_user}
                                        {assign var=prompt value=$prompt|cat:"\n"|cat:$PALANG.pFetchmail_remote_account|cat:": "|cat:$item.src_user}
                                    {/if}
                                    {if !empty($struct.src_server.display_in_list) && $item.src_server}
                                        {assign var=prompt value=$prompt|cat:"\n"|cat:$PALANG.pFetchmail_field_src_server|cat:": "|cat:$item.src_server}
                                    {/if}
                                    <button class="btn btn-sm btn-outline-danger list-action-icon" title="{$PALANG.del}" aria-label="{$PALANG.del}"
                                            data-confirm="{$prompt}" onclick="return confirm(this.dataset.confirm)">
                                        <span class="bi bi-trash" aria-hidden="true"></span>
                                    </button>
                                </form>
                            {/if}
                        </div>
                    </td>
                </tr>
                <tr class="collapse" id="fetchmail-detail-{$item@index}" style="transition: none">
                    <td colspan="5" class="p-0">
                        <div class="p-3 bg-body-tertiary">
                                <dl class="row g-2 g-md-3 mb-3 small">
                                    {if !empty($fetchmail_validation_enabled) && !$item._validation_passed}
                                        <div class="col-12">
                                            <dt>{$PALANG.pFetchmail_validation_diagnostic}</dt>
                                            <dd class="mb-0">{$item._validation_label}
                                                {if isset($item._validation_exit_code)}<span class="text-body-secondary">({$PALANG.pFetchmail_validation_exit_code}: {$item._validation_exit_code})</span>{/if}
                                                {if !empty($item._validation_help)}<p class="mb-0 mt-1">{$item._validation_help}</p>{/if}
                                            </dd>
                                        </div>
                                    {/if}
                                    {foreach $struct as $key => $field}
                                        {if $field.display_in_list && $field.label && $field.type != 'pass' && $field.type != 'b64p'
                                             && !in_array($key, ['mailbox', 'src_user', 'src_server', 'protocol', 'usessl', 'active', 'date', 'src_password'])
                                             && isset($item.$key) && $item.$key !== '' && ($key != 'src_port' || $item.$key > 0)}
                                            <div class="{if $key == 'returned_text'}col-12 order-last{else}col-12 col-sm-6 col-lg-4{/if}">
                                            <dt>{$field.label}</dt>
                                            <dd class="text-break mb-0">
                                                {if $key == 'returned_text'}
                                                    <pre class="text-break mb-1" style="white-space: pre-wrap; max-height: 12rem; overflow: auto">{$item.$key}</pre>
                                                {elseif $field.type == 'bool'}
                                                    {assign var="bool_key" value="_{$key}"}{$item.$bool_key}
                                                {elseif is_array($item.$key)}
                                                    {foreach $item.$key as $entry}<div>{$entry}</div>{/foreach}
                                                {else}
                                                    {$item.$key}
                                                {/if}
                                            </dd>
                                            </div>
                                        {/if}
                                    {/foreach}
                                </dl>
                        </div>
                    </td>
                </tr>
            {/foreach}
        </tbody>
    </table>
</div>
