<?php

use PHPUnit\Framework\TestCase;

class EditFormNavigationTest extends TestCase
{
    public function testCancelRendersAsNavigationToHandlerList(): void
    {
        $smarty = new \Smarty\Smarty();
        $smarty->setEscapeHtml(true); // match PFASmarty
        $smarty->setTemplateDir(__DIR__ . '/../templates');
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->registerPlugin('function', 'CSRF_Token', static fn (): string => '');
        $smarty->assign([
            'table' => 'mailbox', 'formtitle' => 'Add mailbox', 'submitbutton' => 'Add mailbox',
            'struct' => [], 'fielderror' => [], 'PALANG' => ['cancel' => 'Cancel'],
        ]);
        $destination = 'list-virtual.php';
        $smarty->assign('cancel_url', $destination);
        $html = $smarty->fetch('editform.tpl');
        self::assertStringContainsString('href="' . $destination . '">Cancel</a>', $html);
        self::assertStringNotContainsString('name="return_to"', $html);
        self::assertStringContainsString('type="submit" name="submit"', $html);
    }

    public function testAliasDomainSourceControlUsesDatalistOnlyWhenCreationIsAllowed(): void
    {
        $smarty = new \Smarty\Smarty();
        $smarty->setEscapeHtml(true);
        $smarty->setTemplateDir(__DIR__ . '/../templates');
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->registerPlugin('function', 'CSRF_Token', static fn (): string => '');
        $source = [
            'label' => 'Source domain', 'type' => 'enum', 'display_in_form' => 1,
            'editable' => 1, 'desc' => 'Choose a source', 'options' => ['existing.example'],
        ];
        $smarty->assign([
            'table' => 'aliasdomain', 'formtitle' => 'Add domain alias', 'submitbutton' => 'Add',
            'struct' => ['alias_domain' => $source], 'fielderror' => ['alias_domain' => 'Invalid domain'],
            'value_alias_domain' => 'existing.example', 'cancel_url' => 'list-virtual.php',
            'PALANG' => ['cancel' => 'Cancel'],
        ]);

        $smarty->assign('allow_new_alias_source', true);
        $html = $smarty->fetch('editform.tpl');
        self::assertStringContainsString('list="alias-domain-sources"', $html);
        self::assertStringContainsString('<option value="existing.example">existing.example</option>', $html);
        self::assertStringContainsString('text-danger">Invalid domain', $html);

        $smarty->assign('allow_new_alias_source', false);
        $html = $smarty->fetch('editform.tpl');
        self::assertStringContainsString('<select class="form-select" name="value[alias_domain]"', $html);
        self::assertStringNotContainsString('<datalist', $html);
    }

    public function testMailComposersCanBeAbandonedWithoutSubmitting(): void
    {
        foreach (['sendmail.tpl', 'broadcast-message.tpl'] as $template) {
            $smarty = new \Smarty\Smarty();
            $smarty->setEscapeHtml(true); // match PFASmarty
            $smarty->setTemplateDir(__DIR__ . '/../templates');
            $smarty->setCompileDir(sys_get_temp_dir());
            $smarty->registerPlugin('function', 'CSRF_Token', static fn (): string => '');
            $source = file_get_contents(__DIR__ . '/../templates/' . $template);
            preg_match_all('/PALANG[.]([a-zA-Z_]+)/', $source, $keys);
            $language = array_fill_keys($keys[1], 'Label');
            $language['cancel'] = 'Cancel';
            $smarty->assign([
                'PALANG' => $language,
                'smtp_from_email' => 'admin@example.org', 'allowed_domains' => ['example.org'],
                'CONF' => ['welcome_text' => 'Welcome'],
            ]);
            $html = $smarty->fetch($template);
            self::assertStringContainsString('href="main.php">Cancel</a>', $html);
            self::assertStringNotContainsString('name="return_to"', $html);
        }
    }
}
