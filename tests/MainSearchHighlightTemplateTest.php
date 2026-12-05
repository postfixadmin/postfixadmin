<?php

/**
 * The global search on the front page (templates/main.tpl) highlights the search term in its results.
 */
class MainSearchHighlightTemplateTest extends \PHPUnit\Framework\TestCase
{
    public function testResultsHighlightTheSearchTermAndStayEscaped(): void
    {
        $savedSession = $_SESSION ?? [];
        $_SESSION = ['sessid' => ['roles' => ['global-admin'], 'username' => 'admin']];

        $smarty = PFASmarty::getInstance();
        $smarty->assign('q', 'EX<');
        $smarty->assign('domains', [['domain' => 'ex<ample.com']]);
        $smarty->assign('mailboxes', [['username' => 'bob@Ex<ample.com']]);
        $smarty->assign('aliases', [['address' => 'a@other.test']]);

        ob_start();
        try {
            $smarty->display('string:{config_load file="menu.conf" section="global"}{include file="main.tpl"}');
        } finally {
            $html = (string)ob_get_clean();
            $_SESSION = $savedSession;
        }

        $this->assertStringContainsString('domain=ex%3Cample.com"><mark class="searchresult">ex&lt;</mark>ample.com</a>', $html);
        $this->assertStringContainsString('edit=bob%40Ex%3Cample.com">bob@<mark class="searchresult">Ex&lt;</mark>ample.com</a>', $html);
        $this->assertStringContainsString('edit=a%40other.test">a@other.test</a>', $html);
        $this->assertStringNotContainsString('ex<ample', $html);
    }
}
