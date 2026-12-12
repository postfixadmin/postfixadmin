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

    public function testAliasDomainSourceControlRequiresAnExplicitOptIn(): void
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
            'PALANG' => ['cancel' => 'Cancel', 'create_alias_domain_source' => 'Create source domain'],
            'create_alias_source' => false, 'new_alias_source' => '',
        ]);

        $smarty->assign('allow_new_alias_source', true);
        $html = $smarty->fetch('editform.tpl');
        self::assertStringContainsString('id="create-alias-source" value="1"/>', $html);
        self::assertStringContainsString('<select class="form-select" name="value[alias_domain]"', $html);
        self::assertMatchesRegularExpression('/name="new_alias_source"[^>]+hidden disabled/', $html);

        $smarty->assign('create_alias_source', true);
        $smarty->assign('new_alias_source', 'new.example');
        $html = $smarty->fetch('editform.tpl');
        self::assertStringContainsString('id="create-alias-source" value="1" checked', $html);
        self::assertMatchesRegularExpression('/name="value\[alias_domain\]"[^>]+hidden disabled/', $html);
        self::assertMatchesRegularExpression('/name="new_alias_source"[^>]+value="new.example"\s+required/', $html);
        self::assertStringContainsString('text-danger">Invalid domain', $html);

        $smarty->assign('allow_new_alias_source', false);
        $html = $smarty->fetch('editform.tpl');
        self::assertStringContainsString('<select class="form-select" name="value[alias_domain]"', $html);
        self::assertStringNotContainsString('name="create_alias_source"', $html);
        self::assertStringNotContainsString('name="new_alias_source"', $html);
    }

    public function testDomainAliasHandoffAppearsBetweenDomainAndNormalOptions(): void
    {
        $smarty = new \Smarty\Smarty();
        $smarty->setEscapeHtml(true);
        $smarty->setTemplateDir(__DIR__ . '/../templates');
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->registerPlugin('function', 'CSRF_Token', static fn (): string => '');
        $textField = ['type' => 'text', 'display_in_form' => 1, 'editable' => 1, 'desc' => ''];
        $smarty->assign([
            'table' => 'domain', 'formtitle' => 'Add Domain', 'submitbutton' => 'Add Domain',
            'struct' => [
                'domain' => ['label' => 'Domain'] + $textField,
                'description' => ['label' => 'Description'] + $textField,
            ],
            'fielderror' => ['domain' => '', 'description' => ''], 'cancel_url' => 'list.php?table=domain',
            'value_domain' => 'example.org', 'value_description' => 'Keep this',
            'PALANG' => ['cancel' => 'Cancel', 'create_domain_as_alias' => 'Create as domain alias', 'continue' => 'Continue'],
        ]);

        $smarty->assign('allow_domain_alias_handoff', true);
        $html = $smarty->fetch('editform.tpl');
        self::assertMatchesRegularExpression(
            '/name="value\[domain\]".*name="domain_as_alias".*data-domain-creation-option.*name="value\[description\]"/s',
            $html
        );
        self::assertStringContainsString('id="domain-as-alias" value="1"/>', $html);
        self::assertStringContainsString('id="domain-continue-caption" class="d-none">Continue', $html);

        $smarty->assign('allow_domain_alias_handoff', false);
        $html = $smarty->fetch('editform.tpl');
        self::assertStringNotContainsString('name="domain_as_alias"', $html);
        self::assertStringNotContainsString('id="domain-continue-caption"', $html);
        self::assertStringContainsString('value="Keep this"', $html);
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
