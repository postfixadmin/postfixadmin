<form name="edit_{$table}" method="post" action="" class="form">
    <!-- could really do with using https://getbootstrap.com/docs/5.3/forms/validation/#server-side here ? -->
    <div id="edit_form" class="card">
        <div class="card-header"><h4>{$formtitle}</h4></div>
        <div class="card-body enable-asterisk">
            <input class="flat" type="hidden" name="table" value="{$table}"/>

            {CSRF_Token}

            {if !isset($field_groups)}{assign var=field_groups value=['general' => $struct]}{/if}
            {foreach $field_groups as $group => $fields}
                {if !$fields}{continue}{/if}
                {if $group == 'connection'}
                    <fieldset class="mb-3" data-fetchmail-connection>
                        <legend class="h6 mb-2">{$PALANG.pFetchmail_connection}</legend>
                        <div class="row g-2">
                {elseif $table == 'fetchmail'}
                    <div class="row g-2 mb-3">
                {/if}
            {foreach key=key item=field from=$fields}
                {if $field.display_in_form == 1}

                    {if $table == 'foo' && $key == 'bar'}
                        <div class="mb-3">Special handling (complete table row) for {$table} / {$key}</div>
                    {else}
                        <div class="{if $table == 'fetchmail'}col-12{if $key != 'mailbox' && $key != 'src_server'} col-sm-6 col-md-4{/if}{else}mb-3{/if} {if $fielderror.{$key}}is-invalid{/if}">
                            <label class="{if $table == 'fetchmail'}form-label mb-1{else}col-md-4{/if}" for="{$key}">{$field.label}</label>
                            <div{if $table != 'fetchmail'} class="col-md-6 col-sm-8"{/if}>
                                {if $field.editable == 0}
                                    {if $field.type == 'totp'}
                                        {include file="_totp-action.tpl" has_totp=$value_{$key}}
                                    {elseif $field.type == 'enma'}
                                        {$struct.{$key}.options.{$value_{$key}}}
                                    {else}
                                        {$value_{$key}}
                                    {/if}
                                {else}
                                    {if $table == 'foo' && $key == 'bar'}
                                        Special handling (td content) for {$table} / {$key}
                                    {elseif $table == 'alias' && $key == 'goto_default'}
                                        {* the label next to the box states what ticking it does;
                                           saving replaces any previously stored value *}
                                        <div class="checkbox"><label>
                                                <input type="checkbox" value='1'
                                                       name="value[{$key}]"{if {$value_{$key}} == 1} checked="checked"{/if}/>
                                                {$PALANG.alias_goto_default_save}
                                            </label></div>
                                    {elseif $field.type == 'bool'}
                                        <div class="checkbox"><label>
                                                <input type="checkbox" value='1'
                                                       {if $table == 'fetchmail'}id="{$key}" class="form-check-input"{/if}
                                                       name="value[{$key}]"{if {$value_{$key}} == 1} checked="checked"{/if}/>
                                            </label></div>
                                    {elseif $field.type == 'enum'}
                                        <select class="form-select" name="value[{$key}]" id="{$key}">
                                            {html_options output=$struct.{$key}.options values=$struct.{$key}.options selected=$value_{$key}}
                                        </select>
                                    {elseif $field.type == 'enma'}
                                        <select class="form-select" name="value[{$key}]" id="{$key}">
                                            {html_options options=$struct.{$key}.options selected=$value_{$key}}
                                        </select>
                                    {elseif $field.type == 'list'}
                                        <input type="text" class="form-control" style="margin-bottom : 25px;"
                                               id="id_searchDomains" onkeyup="searchDomains()"
                                              placeholder="{$PALANG.search_domains}" title="{$PALANG.search_domains}">
                                        <ul id="domainsList" name="value[{$key}][]"
                                            style="max-height : 250px; overflow: auto;">
                                            {foreach from=$struct.{$key}.options item=domain}
                                                <li style="list-style-type: none">
                                                    {assign var=flag value=0}
                                                    {foreach from=$value_{$key} item=selectedDomain}
                                                        {if $domain == $selectedDomain }
                                                            <input type="checkbox" checked name="value[{$key}][]"
                                                                   value="{$domain}" id="{$domain}_id"/>
                                                            <label for="{$domain}_id">{$domain}</label>
                                                            {assign var=flag value=$flag+1}
                                                        {/if}
                                                    {/foreach}

                                                    {if $flag == 0 }
                                                        <input type="checkbox" name="value[{$key}][]" value="{$domain}"
                                                               id="{$domain}_id"/>
                                                        <label for="{$domain}_id">{$domain}</label>
                                                    {/if}
                                                </li>
                                            {/foreach}
                                        </ul>
                                    {elseif $field.type == 'pass' || $field.type == 'b64p'}
                                        <input class="form-control" type="password" name="value[{$key}]" {if $table == 'fetchmail'}id="{$key}" autocomplete="new-password"{/if}
                                               {if $key == 'password' || $key == 'password2'}autocomplete="new-password"{/if}/>
                                    {elseif $field.type == 'txtl'}
                                        <textarea class="form-control" rows="10" cols="35"
                                                  name="value[{$key}]">{foreach key=key2 item=field2 from=$value_{$key}}{$field2}&#10;{/foreach}</textarea>
                                    {elseif $field.type == 'txta'}
                                        <textarea class="form-control" rows="10" cols="35"
                                                  name="value[{$key}]">{$value_{$key}}</textarea>
                                    {else}
                                        <input class="form-control" type="text" name="value[{$key}]"
                                               {if $table == 'fetchmail'}id="{$key}"{/if}
                                               {if $table == 'fetchmail' && $key == 'src_folder' && $field.type == 'text'}placeholder="{$PALANG.pFetchmail_folder_example}" aria-describedby="fetchmail-folder-help"{/if}
                                               {if $group == 'connection' && $key == 'src_port' && $field.type == 'num'}inputmode="numeric" aria-describedby="fetchmail-port-help"{/if}
                                               value="{$value_{$key}}"/>
                                    {/if}
                                {/if}

                                {if $table == 'foo' && $key == 'bar'}
                                    <span class="form-text">Special handling (td content) for {$table} / {$key}</span>
                                {elseif $table == 'alias' && $key == 'goto_default'}
                                    {if $struct.goto_default.options.stored != ''}
                                        <span class="form-text">
                                            {$PALANG.alias_goto_default_current}: {$struct.goto_default.options.stored}
                                            {* submits the separate form at the end of this template -
                                               it cannot be nested inside the form we are in *}
                                            <button type="submit" form="delete_goto_default"
                                                    class="btn btn-sm btn-link text-danger p-0 align-baseline"
                                                    title="{$PALANG.alias_goto_default_delete}"
                                                    aria-label="{$PALANG.alias_goto_default_delete}"
                                                    onclick="return confirm('{$PALANG.alias_goto_default_delete_confirm|escape:"javascript"|escape:"force"}');">
                                                <span class="bi bi-x-lg" aria-hidden="true"></span>
                                            </button>
                                        </span>
                                    {/if}
                                {else}
                                    {if $table == 'fetchmail' && $key == 'src_folder' && $field.type == 'text'}
                                        <div class="form-text" id="fetchmail-folder-help">{$PALANG.pFetchmail_folder_help}</div>
                                    {/if}
                                    {if $fielderror.{$key}}
                                        <span class="form-text text-danger"{if $group == 'connection' && $key == 'src_port'} id="fetchmail-port-help"{/if}>{$fielderror.{$key}}</span>
                                    {elseif $table != 'fetchmail' || $key != 'src_folder' || $field.desc != $PALANG.pFetchmail_desc_src_folder}
                                        <span class="form-text"{if $group == 'connection' && $key == 'src_port'} id="fetchmail-port-help"{/if}>{$field.desc}{if $group == 'connection' && $key == 'src_port'}<span data-fetchmail-default-port></span>{/if}</span>
                                    {/if}
                                {/if}
                            </div>
                        </div>
                    {/if}

                {/if}
            {/foreach}
                {if $table == 'fetchmail'}</div>{/if}
                {if $group == 'connection'}</fieldset>{/if}
            {/foreach}

        </div>
        <div class="card-footer">
            <div class="btn-toolbar" role="toolbar">
                <div class="btn-group float-end">
                    <button class="btn btn-primary" type="submit" name="submit">
                        <span class="bi bi-pencil" aria-hidden="true"></span> {$submitbutton}
                    </button>
                    <a class="btn btn-secondary" href="{$cancel_url}">{$PALANG.cancel}</a>
                </div>
            </div>
        </div>

    </div>
</form>

{if isset($struct.goto_default) && $struct.goto_default.options.stored != ''}
    {* deleting the stored default must work without creating an alias, so it is its own
       form - placed outside the one above and referenced via the button's form attribute *}
    <form id="delete_goto_default" method="post" action="delete-preference.php">
        <input type="hidden" name="domain" value="{$value_domain}"/>
        {CSRF_Token}
    </form>
{/if}

{if $table == 'fetchmail' && $field_groups.connection}
    <script>
        (() => {
            const connection = document.querySelector('[data-fetchmail-connection]');
            const protocol = connection.querySelector('[name="value[protocol]"]');
            const ssl = connection.querySelector('[name="value[usessl]"][type="checkbox"]');
            const hint = connection.querySelector('[data-fetchmail-default-port]');
            if (!protocol || !ssl || !hint) {
                return;
            }

            const update = () => {
                const defaults = { POP3: [110, 995], IMAP: [143, 993] };
                const port = defaults[protocol.value.toUpperCase()]?.[ssl.checked ? 1 : 0];
                hint.textContent = port ? ' (0 → ' + port + ')' : '';
            };
            protocol.addEventListener('change', update);
            ssl.addEventListener('change', update);
            update();
        })();
    </script>
{/if}

<script type="text/javascript">
    function searchDomains() {
        input = document.getElementById("id_searchDomains").value.toLowerCase();
        ul = document.getElementById("domainsList");
        li = ul.getElementsByTagName("li");
        for (i = 0; i < li.length; i++) {
            //get domain
            domain = li[i].innerHTML.split('<label')[1].split('>')[1].split('</label')[0];

            //if domain = input
            if (domain.indexOf(input) > -1) {
                li[i].style.display = "";
            } else {
                li[i].style.display = "none";
            }

        }
    }
    {if (isset($struct.local_part) && $struct.local_part.options.legal_chars) }
    // If set: Check for illegal characters in local part of username

    var decoded = "{$struct.local_part.options.legal_char_warning|escape:"javascript"}";

    const local_part = document.getElementsByName("value[local_part]");
    if (local_part.length > 0) {
        local_part[0].tabIndex = -1
        local_part[0].addEventListener("keydown", function (event) {
            var regex = new RegExp("{$struct.local_part.options.legal_chars|escape:"javascript"}");
            if (!regex.test(event.key)) {
                event.preventDefault();
                alert(decoded + ": " + event.key);
                return false;
            }
        });
    }
    {/if}
</script>
