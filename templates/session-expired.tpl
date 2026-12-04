<!doctype html>
<html lang="{$smarty.session.lang|default:'en'}" data-bs-theme="dark">
{include file='document-head.tpl' standalone=true}
<body class="page-session-expired">
    <header class="navbar navbar-expand-xl bg-body-secondary">
        <div class="container-fluid">
            <a class="navbar-brand" href="main.php">
                <img id="login_header_logo" src="{$CONF.theme_logo}" alt="Postfix Admin">
            </a>
        </div>
    </header>
    <main class="container-xl mt-3">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h1 class="h4 mb-0">
                            <span class="bi bi-exclamation-triangle text-warning me-2" aria-hidden="true"></span>{$title}
                        </h1>
                    </div>
                    <div class="card-body">
                        <p class="mb-0">{$message}</p>
                    </div>
                    <div class="card-footer text-end">
                        <a class="btn btn-primary" href="main.php">{$button}</a>
                    </div>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
