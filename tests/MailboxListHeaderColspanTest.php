<?php

class MailboxListHeaderColspanTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @return array<string, array{0: bool, 1: string, 2: string, 3: string, 4: int}>
     */
    public static function colspanProvider(): array
    {
        return [
            'domain admin, no alias editing' => [false, 'NO', 'NO', 'NO', 3],
            'domain admin, vacation control only' => [false, 'YES', 'NO', 'NO', 3],
            'domain admin, alias control' => [false, 'NO', 'YES', 'NO', 4],
            'global admin, alias_control only' => [true, 'NO', 'NO', 'YES', 4],
            'global admin, alias_control_admin only' => [true, 'NO', 'YES', 'NO', 3],
        ];
    }

    /**
     * The last header cell must span the action columns the row renders:
     * vacation (or placeholder), edit, delete and, when shown, alias.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('colspanProvider')]
    public function testActionHeaderSpansRenderedActionColumns(bool $globalAdmin, string $vacationAdmin, string $aliasAdmin, string $aliasControl, int $expected): void
    {
        if (!defined('YES')) {
            define('YES', 'YES');
        }
        $smarty = new \Smarty\Smarty();
        $smarty->setEscapeHtml(true); // match PFASmarty
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->setTemplateDir(__DIR__ . '/../templates');
        $smarty->setConfigDir(__DIR__ . '/../configs');
        $smarty->configLoad('menu.conf');
        $smarty->registerPlugin('function', 'CSRF_Token', static fn (): string => 'test-token');
        $smarty->registerPlugin('modifiercompiler', 'highlight', static function (array $args, \Smarty\Compiler\Template $compiler): string {
            $compiler->setRawOutput(true);
            return '\PFASmarty::highlight(' . implode(', ', $args) . ')';
        });
        $smarty->assign([
            'id_div' => 'mailboxes',
            'table' => 'mailbox',
            'id_field' => 'username',
            'mailbox_overview' => true,
            'mailbox_search' => 'alice',
            'admin_list' => [],
            'msg' => ['show_simple_search' => false, 'list_header' => '', 'can_create' => false, 'confirm_delete' => 'confirm_delete_mailbox'],
            'domain_selected' => 'example.com',
            'PALANG' => ['edit' => 'Edit', 'del' => 'Delete', 'alias' => 'Alias', 'download_csv' => 'CSV',
                'confirm_delete_mailbox' => 'Delete %s?', 'To_Mailbox' => 'Deliver to mailbox'],
            'pagination' => [['url' => '?limit=10&search[_]=alice#mailboxes', 'label' => 'Next']],
            'pagination_label' => 'Mailboxes',
            'CONF' => [
                'vacation' => 'YES',
                'show_status_text' => 'S',
                'vacation_control_admin' => $vacationAdmin,
                'alias_control_admin' => $aliasAdmin,
                'alias_control' => $aliasControl,
            ],
            'authentication_has_role' => ['global_admin' => $globalAdmin],
            'struct' => [
                'status' => ['label' => '', 'display_in_list' => 1, 'type' => 'stat', 'linkto' => ''],
                'username' => ['label' => 'Mailbox', 'display_in_list' => 1, 'type' => 'text', 'linkto' => ''],
                'goto_other' => ['label' => 'To', 'display_in_list' => 1, 'type' => 'text', 'linkto' => ''],
            ],
            'items' => [[
                'username' => 'alice@example.com',
                'status' => [['color' => 'red', 'title' => 'Delivery delayed']],
                'goto_mailbox' => 1, 'goto_other' => ['alice+tag@example.net'],
                'v_active' => -1, '_can_edit' => true, '_can_delete' => true,
            ]],
        ]);
        $html = $smarty->fetch('list.tpl');
        self::assertStringContainsString('<th colspan="' . $expected . '">', $html);
        self::assertSame($expected + 3, substr_count($html, '<td'));
        self::assertStringContainsString('<mark class="searchresult">alice</mark>@example.com', $html);
        self::assertStringContainsString('<mark class="searchresult">alice</mark>+tag@example.net', $html);
        self::assertStringContainsString('aria-label="Delivery delayed"', $html);
        self::assertSame(2, substr_count($html, '?limit=10&amp;search[_]=alice#mailboxes'));
    }
}
