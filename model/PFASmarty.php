<?php

/**
 * Wrapper around Smarty with HTML auto-escaping enabled, so every {$var} is escaped on output.
 * Use {$var|raw} in a template only for trusted, already-safe HTML.
 */
class PFASmarty
{
    public static ?self $instance = null;

    protected \Smarty\Smarty $template;

    public static function getInstance()
    {
        if (self::$instance) {
            return self::$instance;
        }

        self::$instance = new PFASmarty();
        return self::$instance;
    }


    private function __construct()
    {
        $CONF = Config::getInstance()->getAll();

        $theme = '';
        if (isset($CONF['theme']) && is_dir(dirname(__FILE__) . "/../templates/" . $CONF['theme'])) {
            $theme = $CONF['theme'];
        }

        $this->template = new \Smarty\Smarty();
        // Escape all template output by default (see https://smarty-php.github.io/smarty/5.x/api/configuring/#enabling-auto-escaping)
        $this->template->setEscapeHtml(true);

        $this->template->registerPlugin('function', 'CSRF_Token', function (array $args): string {
            $token = CsrfToken::generate();

            $type = $args['type'] ?? 'html';

            if ($type == 'html') {
                return "<input type='hidden' name='CSRF_Token' value='{$token}' />";
            }

            if ($type == 'url') {
                return $token; // safe for embedding in urls etc.
            }

            throw new \InvalidArgumentException("Unknown CSRF_Token type: $type");
        });

        // {$text|highlight:$search} - escapes $text and wraps each (case-insensitive) match of $search in <mark>.
        // Compiled as a modifier so it can mark its own (already escaped) output as raw - no |raw needed in templates.
        $this->template->registerPlugin('modifiercompiler', 'highlight', function (array $params, \Smarty\Compiler\Template $compiler): string {
            $compiler->setRawOutput(true);
            return '\PFASmarty::highlight(' . $params[0] . ', ' . ($params[1] ?? "''") . ')';
        });

        $template_dir = __DIR__ . '/../templates/' . $theme;

        if (!is_dir($template_dir)) {
            $template_dir = __DIR__ . '/../templates/';
        }

        $this->template->setTemplateDir($template_dir);

        // if it's not present or writeable, smarty should just not cache.
        $templates_c = dirname(__FILE__) . '/../templates_c';
        if (is_dir($templates_c) && is_writeable($templates_c)) {
            $this->template->setCompileDir($templates_c);
        } else {
            # unfortunately there's no sane way to just disable compiling of templates
            clearstatcache(); // just incase someone just fixed it; on their next refresh it should work.
            error_log("ERROR: directory $templates_c doesn't exist or isn't writeable for the webserver");
            die("ERROR: the templates_c directory doesn't exist or isn't writeable for the webserver");
        }

        $this->configureTheme();
    }


    /**
     * HTML-escape $text and wrap every case-insensitive occurrence of $search in <mark class="searchresult">.
     * Used by the {$text|highlight:$search} template modifier; the result is safe to output as-is.
     */
    public static function highlight(mixed $text, mixed $search = ''): string
    {
        $text = (string) $text;
        $search = (string) $search;
        $escape = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        if ($search === '') {
            return $escape($text);
        }

        $parts = preg_split('/(' . preg_quote($search, '/') . ')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) { // e.g. invalid UTF-8
            return $escape($text);
        }

        $html = '';
        foreach ($parts as $i => $part) {
            // odd indexes are the captured matches
            $html .= ($i % 2) ? '<mark class="searchresult">' . $escape($part) . '</mark>' : $escape($part);
        }
        return $html;
    }

    /**
     * Return the path from the requested PHP page to the public asset directory.
     */
    public function getRelPath()
    {
        if (basename(dirname($_SERVER['SCRIPT_NAME'] ?? '')) !== 'users') {
            return '';
        }

        // The installation directory itself may be named users.
        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        if ($script !== '' && realpath(dirname($script)) === realpath(__DIR__ . '/../public')) {
            return '';
        }

        return '../';
    }

    public function configureTheme()
    {
        $rel_path = $this->getRelPath();
        $CONF = Config::getInstance()->getAll();

        // see: https://github.com/postfixadmin/postfixadmin/issues/410
        // ignore $CONF['theme_css'] if it points to css/default.css and we have css/bootstrap.css.
        if ($CONF['theme_css'] == 'css/default.css' && is_file(__DIR__ . '/../public/css/bootstrap.css')) {
            // silently upgrade to bootstrap, css/default.css does not exist.
            $CONF['theme_css'] = 'css/bootstrap.css';
        }

        if ($CONF['theme_css'] === 'css/bootstrap.css') {
            $CONF['theme_css'] .= '?v=5.3.9-1.13.2';
        }
        $CONF['theme_css'] = $rel_path . $CONF['theme_css'];
        if (!empty($CONF['theme_custom_css'])) {
            $CONF['theme_custom_css'] = $rel_path . $CONF['theme_custom_css'];
        }
        if (array_key_exists('theme_favicon', $CONF)) {
            $CONF['theme_favicon'] = $rel_path . $CONF['theme_favicon'];
        }

        $CONF['theme_logo'] = $rel_path . $CONF['theme_logo'];

        // show_status_text is configured with HTML entities (default '&nbsp;&nbsp;'); decode it so templates
        // can print it with normal auto-escaping.
        if (isset($CONF['show_status_text'])) {
            $CONF['show_status_text'] = html_entity_decode((string) $CONF['show_status_text'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $this->assign('rel_path', $rel_path);
        $this->assign('CONF', $CONF);
    }


    /**
     * Assign a value to the template. Output is HTML-escaped by Smarty when rendered.
     *
     * @param string $key
     * @param mixed $value
     */
    public function assign(string $key, mixed $value): void
    {
        $this->template->assign($key, $value);
    }

    /**
     * @param string $template
     * @return void
     */
    public function display($template)
    {
        $CONF = Config::getInstance()->getAll();

        $this->assign('PALANG', $CONF['__LANG'] ?? []);
        $this->assign('url_domain', '');
        $this->assign('version', $CONF['version'] ?? 'unknown');
        $this->assign('user_can_edit_mailbox_name', authentication_has_role('user')
            && MailboxnameHandler::userCanEditName($_SESSION['sessid']['username'] ?? ''));
        $this->assign('boolconf_alias_domain', Config::bool('alias_domain'));
        $this->assign('boolconf_dkim', Config::bool('dkim'));
        $this->assign('boolconf_dkim_all_admins', Config::bool('dkim_all_admins'));
        $this->assign('authentication_has_role', array('global_admin' => authentication_has_role('global-admin'), 'admin' => authentication_has_role('admin'), 'user' => authentication_has_role('user')));

        header("Expires: Sun, 16 Mar 2003 05:00:00 GMT");
        header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
        header("Cache-Control: no-store, no-cache, must-revalidate");
        header("Cache-Control: post-check=0, pre-check=0", false);
        header("Pragma: no-cache");
        header("Content-Type: text/html; charset=UTF-8");
        header("X-Robots-Tag: noindex");

        $this->template->setConfigDir(__DIR__ . '/../configs');
        $this->template->display($template);

        unset($_SESSION['flash']); # cleanup flash messages
    }
}
