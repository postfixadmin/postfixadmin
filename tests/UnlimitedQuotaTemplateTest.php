<?php

class UnlimitedQuotaTemplateTest extends \PHPUnit\Framework\TestCase
{
    private function renderQuota(string $file, string $start, string $end, array $variables): string
    {
        if (!defined('YES')) {
            define('YES', 'YES');
        }
        $source = file_get_contents(__DIR__ . '/../templates/' . $file);
        $offset = strpos($source, $start);
        self::assertNotFalse($offset);
        $length = strpos($source, $end, $offset) - $offset;
        $smarty = new \Smarty\Smarty();
        $smarty->setEscapeHtml(true); // match PFASmarty
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->assign($variables);
        $fragment = substr($source, $offset, $length);
        // list.tpl defines {function name=list_cell_link} at the top; include it so the fragment can {call} it
        if (preg_match('/^\{function name=list_cell_link.*?\{\/function\}\r?$/m', $source, $function)) {
            $fragment = $function[0] . $fragment;
        }
        return $smarty->fetch('string:' . $fragment);
    }

    public function testUnlimitedMailboxRetainsAvailableAndUnknownUsage(): void
    {
        foreach (['0', '256', 'N/D'] as $usage) {
            $html = $this->mailbox(0, true, $usage);
            self::assertStringContainsString($usage . ' / ∞', $html);
            self::assertStringContainsString('class="quota_bar"', $html);
            self::assertStringNotContainsString('quota_fill', $html);
        }
        $html = $this->mailbox(0, false, 'N/D');
        self::assertStringContainsString('∞', $html);
        self::assertStringNotContainsString('N/D', $html);
    }

    public function testLimitedAndDisabledMailboxBehaviorIsPreserved(): void
    {
        self::assertStringContainsString('quota_fill', $this->mailbox(1024, true, '256'));
        self::assertStringContainsString('256 / 1024', $this->mailbox(1024, true, '256'));
        $untracked = $this->mailbox(1024, false, '256');
        self::assertSame('1024', trim($untracked));
        self::assertStringContainsString('width:%;', $this->mailbox(1024, true, 'N/D'));
        self::assertStringContainsString('N/D / 1024', $this->mailbox(1024, true, 'N/D'));
        self::assertStringContainsString('Disabled', $this->mailbox(-1, true, '256'));
        self::assertStringNotContainsString('quota_bar', $this->mailbox(-1, true, '256'));
    }

    private function mailbox(int $quota, bool $tracking, string $usage): string
    {
        $label = match (true) {
            $quota < 0 => 'Disabled',
            $quota === 0 => $tracking ? "$usage / ∞" : '∞',
            $tracking => "$usage / 1024",
            default => '1024',
        };
        return $this->renderQuota('list.tpl', '{assign "tmpkey" "_{$key}_percent"}', "{elseif \$field.type == 'txtl'}", [
            'table' => 'mailbox', 'key' => 'quota', 'mailbox_overview' => true,
            'linkto' => '', 'linktitle' => '',
            'item' => [
                'quota_label' => $label,
                'quota_bar' => $quota === 0 || ($quota > 0 && $tracking),
                '_quota_percent' => $quota === 0 ? -1 : ($usage === 'N/D' ? '' : 25),
            ],
            'CONF' => ['quota_level_high_pct' => 90, 'quota_level_med_pct' => 80],
        ]);
    }

    public function testUnlimitedDomainCountersKeepNeutralBoxesAndActualUsage(): void
    {
        foreach (['aliases_quot', 'mailboxes_quot', 'total_quot'] as $key) {
            $html = $this->domain($key, 0, true);
            self::assertStringContainsString('class="quota_bar"', $html);
            self::assertStringNotContainsString('quota_fill', $html);
            self::assertStringContainsString($key == 'total_quot' ? '256 / &infin;' : '7 / infinity', $html);
        }
        $html = $this->domain('total_quot', 0, true);
        self::assertStringContainsString('Assigned: 7 / infinity', $html);
        self::assertStringContainsString('Used: 256 MB', $html);
        self::assertStringContainsString('7 / infinity', $this->domain('total_quot', 0, false));
    }

    public function testFiniteAndDisabledDomainCountersKeepTheirBehavior(): void
    {
        foreach (['aliases_quot', 'mailboxes_quot', 'total_quot'] as $key) {
            self::assertStringContainsString('quota_fill', $this->domain($key, 1024, true));
            self::assertStringContainsString('quota_no_border', $this->domain($key, -1, true));
        }
    }

    private function domain(string $key, int $limit, bool $tracking): string
    {
        return $this->renderQuota('list.tpl', '{assign "tmpkey" "_{$key}_percent"}', "{elseif \$field.type == 'txtl'}", [
            'key' => $key, 'table' => 'domain', 'mailbox_overview' => false, 'linktext' => '7 / infinity',
            'item' => ['aliases' => $limit, 'mailboxes' => $limit, 'quota' => $limit,
                '_' . $key . '_percent' => $limit > 0 ? 25 : -1, 'total_quota_used' => 256],
            'CONF' => ['used_quotas' => $tracking ? 'YES' : 'NO', 'quota_level_high_pct' => 90, 'quota_level_med_pct' => 80],
            'PALANG' => ['quota_assigned' => 'Assigned', 'quota_used' => 'Used'],
        ]);
    }
}
