{function name=error_field errors=[] key=''}
    {if isset($errors[$key])}
        <span class="text-danger">{$errors[$key]}</span>
    {/if}
{/function}
{assign "todo" '<span class="fw-bold text-warning">TODO</span>'}
{assign "tick" ' ✅ '}
<!doctype html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Postfix Admin - Setup</title>
    {literal}
    <script>
        try {
            if (localStorage.getItem('bsTheme') === 'light') {
                document.documentElement.dataset.bsTheme = 'light';
            }
        } catch {
            // Keep the default theme when browser storage is unavailable.
        }
    </script>
    {/literal}
    {if $CONF.theme_favicon}
        <link rel="shortcut icon" href="{$CONF.theme_favicon}">
    {/if}
    <link rel="stylesheet" href="{$CONF.theme_css}">
    {if $CONF.theme_custom_css}
        <link rel="stylesheet" href="{$CONF.theme_custom_css}">
    {/if}
</head>
<body class="page-setup">

<header class="navbar navbar-expand-xl bg-body-secondary">
    <div class="container-fluid">
        <a class="navbar-brand" href="main.php">
            <img id="login_header_logo" src="{$CONF.theme_logo}" alt="Logo"> PostfixAdmin - setup
        </a>
    </div>
</header>

<main class="container mt-3">
    <div class="row">
        <h1 class="h1">Configure and Setup Postfixadmin</h1>

        <p>This page helps you setup PostfixAdmin. For further help see <a
                    href="https://github.com/postfixadmin/postfixadmin/tree/master/DOCUMENTS">the documentation</a>.
        </p>

        {if $insecure_connection}
            <p class="text-danger">Warning: browser connection not secure, switch to https if possible</p>
        {/if}

        <div class="col-12">
            <ul>
                <li>
                    {if $setup_password_configured}
                        {$tick} setup_password configured
                    {else}
                        {$todo|raw} You need to have a setup_password hash configured in a <code>config.local.php</code> file
                    {/if}
                </li>
                <li>
                    {if $authenticated}
                        {$tick} You are logged in with the setup_password, some environment and hosting checks are displayed below.
                    {else}
                        {$todo|raw} You need to authenticate using the setup_password before you can perform some environment and hosting checks.
                    {/if}
                </li>
            </ul>

            {if !$authenticated}
                <p> One you have logged in with the setup_password, this page will ... </p>
                <ul>
                    <li> run some simple hosting/environment checks which may help identify problems with your
                        environment
                    </li>
                    <li> create/update your database of choice,</li>
                    <li> allow you to list / add super user accounts</li>
                </ul>
            {/if}
        </div>
    </div>

    <div class="row">
        {if $setup_password_configured && !$authenticated}
            <div class="col-12 col-md-6">
                <h2 class="h2">Login with setup_password</h2>

                <form name="authenticate" class="col-12" method="post">
                    <div class="form-group">
                        <label for="setup_password" class="col-sm-4 control-label">Setup password</label>
                        <div class="col-sm-4">
                            <input class="form-control" type="password" name="setup_password" minlength=5
                                   required="required"
                                   id="setup_password" value=""/>
                            {call error_field errors=$errors key='setup_login_password'}
                        </div>

                        <button class="btn btn-primary" type="submit" name="submit" value="setuppw">Login with setup_password </button>
                    </div>
                </form>
            </div>
        {/if}

        {if !$authenticated}
            <div class="col-12 col-md-6 bg-body-tertiary p-3 rounded">
                <h3 class="h3">Generate setup_password</h3>

                <p><strong>For a new installation, you must generate a 'setup_password' to go into your config.local.php
                        file.</strong></p>
                <p>You can use the form below, or run something like the following in a shell - <code>php -r 'echo
                        password_hash("password", PASSWORD_DEFAULT);'</code></p>

                {if $old_setup_password}
                    <p class="text-danger"><strong>Your setup_password is in an obsolete format. As of PostfixAdmin 3.3 it needs regenerating.</strong></p>
                {/if}

                {if !$setup_password_configured}
                    <form name="setuppw" method="post" class="form-horizontal" action="setup.php">
                        <input type="hidden" name="form" value="setuppw"/>

                        <div class="form-group {if $setup_password_form_error}has-error{/if}">
                            <label for="setup_password" class="col-sm-4">Setup password</label>
                            <div class="col-sm-4">
                                <input class="form-control" type="password" name="setup_password" minlength=5
                                       id="setup_password"
                                       autocomplete="new-password"
                                       value=""/>
                                {call error_field errors=$errors key='setup_password'}
                            </div>
                        </div>

                        <div class="form-group {if $setup_password_form_error}has-error{/if}">
                            <label for="setup_password2" class="col-sm-4">Setup password (again)</label>
                            <div class="col-sm-4">
                                <input class="form-control" type="password" name="setup_password2"
                                       minlength=5 id="setup_password2"
                                       autocomplete="new-password"
                                       value=""/>
                                {call error_field errors=$errors key='setup_password2'}
                            </div>
                        </div>

                        <div class="form-group">
                            <div class="offset-sm-4 col-sm-4">
                                <button class="btn btn-primary" type="submit" name="submit" value="setuppw">
                                    Generate setup_password hash
                                </button>
                            </div>
                        </div>
                    </form>

                    {if $setup_password_hash}
                        <p>If you want to use the password you entered as setup password, edit your config file (config.local.php) and set</p>
                        <code>$CONF['setup_password'] = '{$setup_password_hash}';</code>
                        <p>After updating your configuration you should be able to login with the &quot;Login with setup_password&quot; form.</p>
                    {/if}
                {/if}
            </div>
        {/if}
    </div>

    <div class="row">
        <div class="col-12">
            <h2 class="h2">Hosting Environment Check</h2>

            {* environment check messages are generated by setup.php and contain trusted HTML (e.g. <code>) *}
            {if $authenticated}
                {if !empty($check.info)}
                    <h3>Information</h3>
                    <ul>
                        {foreach $check.info as $msg}
                            <li>{$tick} {$msg|raw}</li>
                        {/foreach}
                    </ul>
                {/if}
                {if !empty($check.warn)}
                    <h3>Warnings</h3>
                    <ul>
                        {foreach $check.warn as $msg}
                            <li class="text-warning">⚠ {$msg|raw}</li>
                        {/foreach}
                    </ul>
                {/if}
                {if !empty($check.error)}
                    <h3>Errors (MUST be fixed)</h3>
                    <ul>
                        {foreach $check.error as $msg}
                            <li class="text-danger">⛔{$msg|raw}</li>
                        {/foreach}
                    </ul>
                {/if}
            {else}
                {if !empty($check.error)}
                    <p class="text-danger">Hosting Environment errors found. Login to see details.</p>
                {/if}
                {if !empty($check.warn)}
                    <p class="text-warning">Hosting Environment warnings found. Login to see details.</p>
                {/if}
                {if empty($check.warn) && empty($check.error)}
                    <p>{$tick} No problems detected.</p>
                {/if}
            {/if}
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <h2 class="h2">Database</h2>

            <ul>
                {if $db_connected}
                    <li>{$tick} Database - connection works</li>
                    {if $db_update_output !== null}
                        {* output from upgrade.php, which is HTML *}
                        <li>{$tick} Database update check - {$db_update_output|raw}</li>
                    {/if}
                    {if $db_update_failed}
                        {if $authenticated}
                            <li class="h3 text-danger">Exception message: {$db_update_exception} - check logs!</li>
                        {/if}
                        <li class="h3 text-danger">Something went wrong while trying to apply database updates, a message should be logged - check PHP's error_log ({$php_error_log})</li>
                    {/if}
                {else}
                    <li class="text-danger">Something went wrong while trying to connect to the database. A message should be logged - check PHP's error_log ({$php_error_log|default:'maybe /var/log/apache2/error.log'})</li>
                    <li class="text-danger">Could not connect to database to perform updates; check PHP error log.</li>
                {/if}
            </ul>

            {if $authenticated}
                <h3 class="h3">Database integrity</h3>

                <p>
                    Check for records that reference missing mailboxes, domains, or administrators.
                    This read-only check does not modify the database.
                </p>

                {if !$integrity_checked}
                    <form name="check_database_integrity" class="form-inline" method="post">
                        <div class="form-group mb-2">
                            <label for="integrity_setup_password">Setup password</label>
                            <input class="form-control" type="password" required="required"
                                   name="setup_password" minlength="5"
                                   id="integrity_setup_password" value=""/>
                        </div>
                        <button class="btn btn-secondary" type="submit" name="submit"
                                value="check_integrity">
                            Check database integrity
                        </button>
                    </form>
                {elseif $integrity_failed}
                    <p class="mt-3 text-danger">The database integrity check failed; check PHP's error log.</p>
                {elseif empty($integrity_problems)}
                    <p class="mt-3 text-success">No orphaned records found.</p>
                {else}
                    <div class="mt-3">
                        <p class="text-warning"><strong>Orphaned records found.</strong> Review the records and make a database backup before correcting them manually.</p>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered">
                                <thead>
                                <tr>
                                    <th>Relation</th>
                                    <th>Rows</th>
                                    <th>Sample identifiers</th>
                                    <th>Recommendation</th>
                                </tr>
                                </thead>
                                <tbody>
                                {foreach $integrity_problems as $problem}
                                    <tr>
                                        <td><code>{$problem.child_table}.{$problem.child_column} &rarr; {$problem.parent_table}.{$problem.parent_column}</code></td>
                                        <td>{$problem.orphan_count}</td>
                                        <td>
                                            {foreach $problem.sample_values as $value}
                                                <code>{$value}</code>{if !$value@last}<br>{/if}
                                            {/foreach}
                                        </td>
                                        <td>{$problem.recommendation}</td>
                                    </tr>
                                {/foreach}
                                </tbody>
                            </table>
                        </div>
                        <p class="text-muted">Up to 20 distinct identifiers are shown for each relation. No data was changed.</p>
                    </div>
                {/if}
            {/if}
        </div>
    </div>

    {if $authenticated}
        {if $admin_create_failed}
            <div class="row">
                <div class="col-12">
                    <p class="text-danger">Admin addition failed; check field error messages or server logs.</p>
                </div>
            </div>
        {/if}

        {if !empty($admins)}
            <div class="row">
                <div class="col-12">
                    <h2 class="h2">Super admins</h2>
                    <p>The following 'super-admin' accounts have already been added to the database.</p>
                    <ul>
                        {foreach $admins as $row}
                            <li>{$row.username}</li>
                        {/foreach}
                    </ul>
                </div>
            </div>
        {/if}

        <div class="row">
            <div class="col-12">
                <h2>Add Superadmin Account</h2>

                <form name="create_admin" class="form-horizontal" method="post">
                    <div class="form-group">
                        <label for="create_admin_setup_password" class="col-sm-4 control-label">Setup password</label>
                        <div class="col-sm-4">
                            <input class="form-control" type="password" required="required"
                                   name="setup_password"
                                   id="create_admin_setup_password"
                                   minlength=5
                                   value=""/>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="username" class="col-sm-4 control-label">{$PALANG.admin}</label>
                        <div class="col-sm-4">
                            <input class="form-control" type="text" required="required" name="username"
                                   minlength=5
                                   id="username"
                                   value=""/>
                            {call error_field errors=$errors key='username'}
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="password" class="col-sm-4 control-label">{$PALANG.password}</label>
                        <div class="col-sm-4">
                            <input class="form-control" type="password" required=required
                                   name="password" minlength=5
                                   id="password" autocomplete="new-password"
                                   value=""/>
                            {call error_field errors=$errors key='password'}
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="password2"
                               class="col-sm-4 control-label">{$PALANG.password_again}</label>
                        <div class="col-sm-4">
                            <input class="form-control" type="password" required=required
                                   name="password2" minlength=5
                                   id="password2" autocomplete="new-password"
                                   value=""/>
                            {call error_field errors=$errors key='password2'}
                        </div>
                    </div>

                    <div class="form-group">
                        <div class="col-sm-4 mt-4">
                            <button class="btn btn-primary" type="submit" name="submit"
                                    value="createadmin">{$PALANG.pAdminCreate_admin_button}
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        {if $setup_message}
            <div class="row">
                <div class="col-12 text-success">
                    <p>{$setup_message}</p>
                    {if $admin_created}
                        <p>You are done with your basic setup. <b>You can now <a href="login.php">login to PostfixAdmin</a> using the account you just created.</b></p>
                    {/if}
                </div>
            </div>
        {/if}
    {/if}
</main>

<footer class="footer mt-5">
    <div class="container text-center">
        <a target="_blank" rel="noopener"
           href="https://github.com/postfixadmin/postfixadmin/blob/master/DOCUMENTS/">Documentation</a>
        //
        <a target="_blank" rel="noopener"
           href="https://github.com/postfixadmin/postfixadmin/">Postfix Admin</a>
    </div>
</footer>

</body>
</html>
