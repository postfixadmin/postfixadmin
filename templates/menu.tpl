<!-- {$smarty.template} -->
{strip}
    {if !empty($smarty.get) && !empty($smarty.get.domain)}
        {*** zuweisung muss eleganter gehen ***}
        {assign var="url_domain" value=$smarty.get.domain}
        {* plain '&' here - auto-escaping turns it into &amp; when printed *}
        {assign var="url_domain" value="&domain={$url_domain|escape:url}"}
    {/if}
{/strip}

<button type="button" class="navbar-toggler" data-bs-toggle="collapse" data-bs-target="#navbarSupportedContent"
        aria-controls="navbarSupportedContent" aria-label="Toggle navigation" aria-expanded="false">
    <span class="navbar-toggler-icon"></span>
</button>
<div id="navbarSupportedContent" class="collapse navbar-collapse">
    <ul class="navbar-nav w-100 mb-2 mb-xl-0">
        {* list-admin *}
        {if $authentication_has_role.global_admin}
            {strip}
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown" role="button"
                        aria-haspopup="true"
                        aria-expanded="false">
                        <span class="bi bi-list"
                                aria-hidden="true"></span> {$PALANG.pAdminMenu_admin} <span
                                class="caret"></span></a>
                    <ul class="dropdown-menu">
                        <li class="nav-item">
                            <a class="dropdown-item" href="{#url_list_admin#}"><span class="bi bi-list"
                                                                                        aria-hidden="true"></span> {$PALANG.pAdminMenu_list_admin}
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="dropdown-item" href="{#url_create_admin#}"><span class="bi bi-plus"
                                                                                        aria-hidden="true"></span> {$PALANG.pAdminMenu_create_admin}
                            </a>
                        </li>
                    </ul>
                </li>
            {/strip}
        {else}
            <li>
                <a class="nav-link" href="{#url_main#}">
                    <span class="bi bi-house" aria-hidden="true"></span> {$PALANG.pMenu_main}
                </a>
            </li>
        {/if}
        {* list-domain *}
        {strip}
            <li class="dropdown">
                <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown" role="button"
                    aria-haspopup="true"
                    aria-expanded="false"><span
                            class="bi bi-list-task"
                            aria-hidden="true"></span> {$PALANG.pAdminMenu_domain} <span
                            class="caret"></span></a>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="{#url_list_domain#}"><span class="bi bi-list-task"
                                                                                    aria-hidden="true"></span> {$PALANG.pAdminMenu_list_domain}
                        </a></li>
                    {if $authentication_has_role.global_admin}
                        <li><a class="dropdown-item" href="{#url_edit_domain#}"><span class="bi bi-plus"
                                                                                        aria-hidden="true"></span> {$PALANG.pAdminMenu_create_domain}
                            </a></li>
                    {/if}
                    {if $boolconf_alias_domain}
                        <li>
                            <a class="dropdown-item" href="{#url_create_alias_domain#}{$url_domain}">
                                    <span class="bi bi-plus-circle"
                                            aria-hidden="true"></span> {$PALANG.add_alias_domain}</a>
                        </li>
                    {/if}
                </ul>
            </li>
        {/strip}
        {* list-virtual *}
        {strip}
            <li class="dropdown">
                <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown" role="button"
                    aria-haspopup="true"
                    aria-expanded="false"><span
                            class="bi bi-list-ul"
                            aria-hidden="true"></span> {$PALANG.pAdminMenu_virtual} <span
                            class="caret"></span></a>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="{#url_list_virtual#}"><span class="bi bi-list-ul"
                                                                                    aria-hidden="true"></span> {$PALANG.pAdminMenu_list_virtual}
                        </a></li>
                    <li><a class="dropdown-item" href="{#url_create_mailbox#}{$url_domain}"><span
                                    class="bi bi-inbox"
                                    aria-hidden="true"></span> {$PALANG.add_mailbox}</a></li>
                    <li><a class="dropdown-item" href="{#url_create_alias#}{$url_domain}"><span
                                    class="bi bi-plus-circle"
                                    aria-hidden="true"></span> {$PALANG.add_alias}</a></li>
                </ul>
            </li>
        {/strip}
        {if $CONF.fetchmail === 'YES' || $CONF.sendmail === 'YES' || $CONF.logging === 'YES' || $authentication_has_role.global_admin
            || ($CONF.dkim === 'YES' && ($CONF.dkim_all_admins|default:'NO') === 'YES')}
        {assign var="flatTools" value=(isset($CONF.admin_tools_menu) && $CONF.admin_tools_menu === 'flat')}
        <li class="nav-item dropdown">
            <button id="pfa-tools-toggle" class="nav-link dropdown-toggle" type="button"
                    data-bs-toggle="dropdown" {if !$flatTools}data-bs-auto-close="outside"{/if}
                    aria-expanded="false" aria-controls="pfa-tools-menu">
                <span class="bi bi-tools" aria-hidden="true"></span> {$PALANG.pMenu_tools}
            </button>
            <ul id="pfa-tools-menu" class="dropdown-menu" aria-labelledby="pfa-tools-toggle">
                {if $CONF.fetchmail==='YES'}
                    {if !$flatTools}
                    <li>
                        <details name="pfa-tools">
                            <summary class="dropdown-item d-flex align-items-center gap-2">
                                <span class="bi bi-list-ul" aria-hidden="true"></span> {$PALANG.pMenu_fetchmail_menu}
                                <span class="ms-auto" aria-hidden="true">&gt;</span>
                            </summary>
                            <ul class="pfa-tools-submenu list-unstyled mb-0">
                    {/if}
                                <li><a class="dropdown-item" href="{#url_fetchmail#}">
                                            <span class="bi bi-list-ul"
                                                    aria-hidden="true"></span> {$PALANG.pMenu_fetchmail}</a></li>
                                <li><a class="dropdown-item" href="{#url_fetchmail_new_entry#}">
                                                <span class="bi bi-plus-circle"
                                                    aria-hidden="true"></span> {$PALANG.pFetchmail_new_entry}</a></li>
                    {if !$flatTools}
                            </ul>
                        </details>
                    </li>
                    {/if}
                {/if}
                {if $CONF.sendmail==='YES'}
                    {if !$flatTools}
                    <li>
                        <details name="pfa-tools">
                            <summary class="dropdown-item d-flex align-items-center gap-2">
                                <span class="bi bi-send" aria-hidden="true"></span> {$PALANG.pMenu_sendmail_menu}
                                <span class="ms-auto" aria-hidden="true">&gt;</span>
                            </summary>
                            <ul class="pfa-tools-submenu list-unstyled mb-0">
                    {/if}
                                <li><a class="dropdown-item" href="{#url_sendmail#}"><span class="bi bi-send"
                                                                                            aria-hidden="true"></span> {$PALANG.pMenu_sendmail}
                                    </a></li>
                                {if $authentication_has_role.global_admin || (isset($CONF.sendmail_all_admins) && $CONF.sendmail_all_admins === 'YES') }
                                    <li>
                                        <a class="dropdown-item" href="{#url_broadcast_message#}"><span
                                                    class="bi bi-share"
                                                    aria-hidden="true"></span> {$PALANG.pAdminMenu_broadcast_message}
                                        </a>
                                    </li>
                                {/if}
                    {if !$flatTools}
                            </ul>
                        </details>
                    </li>
                    {/if}
                {/if}
                {if $CONF.dkim==='YES' && ($authentication_has_role.global_admin || (isset($CONF.dkim_all_admins) && $CONF.dkim_all_admins === 'YES'))}
                    {if !$flatTools}
                    <li>
                        <details name="pfa-tools">
                            <summary class="dropdown-item d-flex align-items-center gap-2">
                                <span class="bi bi-patch-check" aria-hidden="true"></span> {$PALANG.pMenu_dkim_menu}
                                <span class="ms-auto" aria-hidden="true">&gt;</span>
                            </summary>
                            <ul class="pfa-tools-submenu list-unstyled mb-0">
                    {else}
                        <li><hr class="dropdown-divider"></li>
                        <li><span class="dropdown-header">{$PALANG.pMenu_dkim_menu}</span></li>
                    {/if}
                                <li><a class="dropdown-item" href="{#url_dkim#}"><span class="bi bi-patch-check"
                                                                                        aria-hidden="true"></span> {$PALANG.pMenu_dkim}
                                    </a>
                                </li>
                                <li><a class="dropdown-item" href="{#url_dkim_signing#}"><span class="bi bi-list"
                                                                                                aria-hidden="true"></span> {$PALANG.pMenu_dkim_signing}
                                    </a></li>
                                <li><a class="dropdown-item" href="{#url_dkim_newkey#}"><span class="bi bi-plus"
                                                                                                aria-hidden="true"></span> {$PALANG.pDkim_new_key}
                                    </a></li>
                                <li><a class="dropdown-item" href="{#url_dkim_newsign#}"><span class="bi bi-plus"
                                                                                                aria-hidden="true"></span> {$PALANG.pDkim_new_sign}
                                    </a></li>
                    {if !$flatTools}
                            </ul>
                        </details>
                    </li>
                    {/if}
                {/if}
                {if $authentication_has_role.global_admin || $CONF.logging==='YES'}
                    {if !$flatTools}
                    <li>
                        <details name="pfa-tools">
                            <summary class="dropdown-item d-flex align-items-center gap-2">
                                <span class="bi bi-gear" aria-hidden="true"></span> {$PALANG.pMenu_maintenance}
                                <span class="ms-auto" aria-hidden="true">&gt;</span>
                            </summary>
                            <ul class="pfa-tools-submenu list-unstyled mb-0">
                    {else}
                        <li><hr class="dropdown-divider"></li>
                        <li><span class="dropdown-header">{$PALANG.pMenu_maintenance}</span></li>
                    {/if}
                                {if $CONF.logging==='YES'}
                                    <li><a class="dropdown-item" href="{#url_viewlog#}"><span class="bi bi-file-text" aria-hidden="true"></span> {$PALANG.pMenu_viewlog}</a></li>
                                {/if}
                                {if $authentication_has_role.global_admin && $CONF.database_type!=='pgsql' && $CONF.backup === 'YES'}
                                    <li><a class="dropdown-item" href="{#url_backup#}"><span class="bi bi-list" aria-hidden="true"></span> {$PALANG.pAdminMenu_backup}</a></li>
                                {/if}
                                {if $authentication_has_role.global_admin}
                                    <li><a class="dropdown-item" href="{#url_update_check#}"><span class="bi bi-arrow-repeat" aria-hidden="true"></span> {$PALANG.pUpdate_title}</a></li>
                                {/if}
                    {if !$flatTools}
                            </ul>
                        </details>
                    </li>
                    {/if}
                {/if}
            </ul>
        </li>
        {/if}
        <li class="nav-item dropdown ms-xl-auto">
            <button id="pfa-account-toggle" class="nav-link dropdown-toggle" type="button"
                    data-bs-toggle="dropdown" aria-expanded="false" aria-controls="pfa-account-menu">
                <span class="bi bi-person-circle" aria-hidden="true"></span>
                {$smarty.session.sessid.username|default:$PALANG.pMenu_security}
            </button>
            <ul id="pfa-account-menu" class="dropdown-menu dropdown-menu-end" aria-labelledby="pfa-account-toggle">
                <li><a class="dropdown-item" href="{#url_password#}"><span class="bi bi-lock" aria-hidden="true"></span> {$PALANG.pMenu_password}</a></li>
                {if $CONF.totp==='YES'}
                    <li><a class="dropdown-item" href="{#url_totp#}"><span class="bi bi-lock"
                                                                            aria-hidden="true"></span> {$PALANG.pMenu_totp}
                        </a>
                    </li>
                    <li><a class="dropdown-item" href="{#url_totp_exceptions#}"><span class="bi bi-lock"
                                                                                        aria-hidden="true"></span> {$PALANG.pMenu_totp_exceptions}
                        </a></li>
                    {if $CONF.app_passwords==='YES'}
                    <li><a class="dropdown-item" href="{#url_app_passwords#}"><span class="bi bi-lock"
                                                                                    aria-hidden="true"></span> {$PALANG.pMenu_app_passwords}
                        </a></li>
                    {/if}
                {/if}
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="{#url_logout#}">
                    <span class="bi bi-box-arrow-right" aria-hidden="true"></span> {$PALANG.pMenu_logout}
                </a></li>
            </ul>
        </li>
    </ul>
</div><!--/.nav-collapse -->
<!-- darkmode switch -->
