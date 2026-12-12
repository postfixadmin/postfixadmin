<form name="edit_{$table}" method="post" action="" class="form">
    <!-- could really do with using https://getbootstrap.com/docs/5.3/forms/validation/#server-side here ? -->
    <div id="edit_form" class="card">
        <div class="card-header"><h4>{$formtitle}</h4></div>
        <div class="card-body enable-asterisk">
            <input class="flat" type="hidden" name="table" value="{$table}"/>

            {CSRF_Token}

            {foreach key=key item=field from=$struct}
                {if $field.display_in_form == 1}

                    {if $table == 'foo' && $key == 'bar'}
                        <div class="mb-3">Special handling (complete table row) for {$table} / {$key}</div>
                    {else}
                        <div class="mb-3 {if $fielderror.{$key}}is-invalid{/if}{if $allow_domain_alias_handoff|default:false} row{/if}"
                             {if ($allow_domain_alias_handoff|default:false) && $key != 'domain'}data-domain-creation-option{/if}>
                            <label class="col-md-4" for="{if $key == 'alias_domain' && ($allow_new_alias_source|default:false) && $create_alias_source}new-alias-source{else}{$key}{/if}"{if $key == 'alias_domain' && ($allow_new_alias_source|default:false)} id="alias-domain-source-label"{/if}>{$field.label}</label>
                            <div class="col-md-6 col-sm-8">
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
                                                       name="value[{$key}]"{if {$value_{$key}} == 1} checked="checked"{/if}/>
                                            </label></div>
                                    {elseif $field.type == 'enum' && $key == 'alias_domain' && ($allow_new_alias_source|default:false)}
                                        <div class="form-check mb-2">
                                            <input class="form-check-input" type="checkbox" name="create_alias_source"
                                                   id="create-alias-source" value="1"{if $create_alias_source} checked{/if}/>
                                            <label class="form-check-label" for="create-alias-source">{$PALANG.create_alias_domain_source}</label>
                                        </div>
                                        <select class="form-select{if $create_alias_source} d-none{/if}" name="value[{$key}]" id="{$key}"
                                                aria-labelledby="alias-domain-source-label"{if $create_alias_source} hidden disabled{/if}>
                                            {html_options output=$field.options values=$field.options selected=$value_{$key}}
                                        </select>
                                        <input class="form-control{if !$create_alias_source} d-none{/if}" type="text" name="new_alias_source" id="new-alias-source"
                                               aria-labelledby="alias-domain-source-label" value="{$new_alias_source}"
                                               {if $create_alias_source}required{else}hidden disabled{/if}/>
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
                                        <input class="form-control" type="password" name="value[{$key}]"
                                               {if $key == 'password' || $key == 'password2'}autocomplete="new-password"{/if}/>
                                    {elseif $field.type == 'txtl'}
                                        <textarea class="form-control" rows="10" cols="35"
                                                  name="value[{$key}]">{foreach key=key2 item=field2 from=$value_{$key}}{$field2}&#10;{/foreach}</textarea>
                                    {elseif $field.type == 'txta'}
                                        <textarea class="form-control" rows="10" cols="35"
                                                  name="value[{$key}]">{$value_{$key}}</textarea>
                                    {else}
                                        <input class="form-control" type="text" name="value[{$key}]"
                                               {if ($allow_domain_alias_handoff|default:false) && $key == 'domain'}id="domain"{/if}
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
                                    {if $fielderror.{$key}}
                                        <span class="form-text text-danger">{$fielderror.{$key}}</span>
                                    {else}
                                        <span class="form-text">{$field.desc}</span>
                                    {/if}
                                {/if}
                            </div>
                        </div>
                    {/if}

                    {if ($allow_domain_alias_handoff|default:false) && $key == 'domain'}
                        <div class="row align-items-center mb-3">
                            <label class="col-md-4" for="domain-as-alias">{$PALANG.create_domain_as_alias}</label>
                            <div class="col-md-6 col-sm-8">
                                <input class="form-check-input" type="checkbox" name="domain_as_alias"
                                       id="domain-as-alias" value="1"/>
                            </div>
                        </div>
                    {/if}
                {/if}
            {/foreach}

        </div>
        <div class="card-footer">
            <div class="btn-toolbar" role="toolbar">
                <div class="btn-group float-end">
                    <button class="btn btn-primary" type="submit" name="submit">
                        <span class="bi bi-pencil" aria-hidden="true"></span>
                        {if $allow_domain_alias_handoff|default:false}
                            <span id="domain-save-caption">{$submitbutton}</span>
                            <span id="domain-continue-caption" class="d-none">{$PALANG.continue}</span>
                        {else}
                            {$submitbutton}
                        {/if}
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

<script type="text/javascript">
    {if $allow_new_alias_source|default:false}
    const createAliasSource = document.getElementById('create-alias-source');
    const existingAliasSource = document.getElementById('alias_domain');
    const newAliasSource = document.getElementById('new-alias-source');
    const aliasSourceLabel = document.getElementById('alias-domain-source-label');

    createAliasSource.addEventListener('change', () => {
        const create = createAliasSource.checked;
        existingAliasSource.hidden = existingAliasSource.disabled = create;
        newAliasSource.hidden = newAliasSource.disabled = !create;
        existingAliasSource.classList.toggle('d-none', create);
        newAliasSource.classList.toggle('d-none', !create);
        newAliasSource.required = create;
        aliasSourceLabel.htmlFor = create ? newAliasSource.id : existingAliasSource.id;
    });
    {/if}

    {if $allow_domain_alias_handoff|default:false}
    const domainAsAlias = document.getElementById('domain-as-alias');
    const domainOptions = domainAsAlias.form.querySelectorAll('[data-domain-creation-option]');
    const domainInputs = domainAsAlias.form.querySelectorAll(
        '[data-domain-creation-option] :is(input, select, textarea, button):enabled'
    );
    const domainSaveCaption = document.getElementById('domain-save-caption');
    const domainContinueCaption = document.getElementById('domain-continue-caption');

    const updateDomainForm = () => {
        const asAlias = domainAsAlias.checked;
        domainOptions.forEach(option => option.classList.toggle('d-none', asAlias));
        domainInputs.forEach(input => { input.disabled = asAlias; });
        domainSaveCaption.classList.toggle('d-none', asAlias);
        domainContinueCaption.classList.toggle('d-none', !asAlias);
    };
    domainAsAlias.addEventListener('change', updateDomainForm);
    updateDomainForm();
    {/if}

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
