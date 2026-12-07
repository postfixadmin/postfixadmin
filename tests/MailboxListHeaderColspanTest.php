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
        $source = file_get_contents(__DIR__ . '/../templates/list-virtual_mailbox.tpl');
        $start = strpos($source, '<thead>');
        $header = substr($source, $start, strpos($source, '</thead>') - $start);
        $smarty = new \Smarty\Smarty();
        $smarty->setEscapeHtml(true); // match PFASmarty
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->setConfigDir(__DIR__ . '/../configs');
        $smarty->configLoad('menu.conf');
        $smarty->assign([
            'CONF' => [
                'show_status' => 'NO',
                'quota' => 'NO',
                'smtp_active_flag' => 'NO',
                'vacation_control_admin' => $vacationAdmin,
                'alias_control_admin' => $aliasAdmin,
                'alias_control' => $aliasControl,
            ],
            'authentication_has_role' => ['global_admin' => $globalAdmin],
            'display_mailbox_aliases' => false,
            'password_expiration' => false,
            'PALANG' => array_fill_keys(['pOverview_mailbox_username', 'name', 'last_modified', 'active', 'to', 'password', 'mfa', 'smtp_active'], ''),
        ]);
        $html = $smarty->fetch('string:' . $header);
        self::assertStringContainsString('<th colspan="' . $expected . '">', $html);
    }
}
