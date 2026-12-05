<head>
    <meta charset="utf-8">
    {if !$standalone}
        <meta http-equiv="X-UA-Compatible" content="IE=edge">
    {/if}
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {if !$standalone}
        <meta http-equiv="Content-Type" content="text/html; charset=UTF-8"/>

        {* see https://github.com/postfixadmin/postfixadmin/issues/497 *}
        <meta http-equiv='Content-Security-Policy'
              content="default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "/>
        <title>Postfix Admin - {$smarty.server.HTTP_HOST}</title>
    {else}
        <title>{$title} - Postfix Admin</title>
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
    {/if}
    {if !$standalone || $CONF.theme_favicon}
        <link rel="shortcut icon" href="{$CONF.theme_favicon}"/>
    {/if}
    <link rel="stylesheet" href="{$CONF.theme_css}"/>
    {if $CONF.theme_custom_css}
        <link rel="stylesheet" href="{$CONF.theme_custom_css}"/>
    {/if}
    {if !$standalone}
        <script src="{$rel_path}css/bootstrap-5.3.9-dist/js/bootstrap.bundle.min.js"></script>
    {/if}
</head>
