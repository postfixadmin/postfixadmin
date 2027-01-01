<?php

require_once dirname(__DIR__) . '/model/VacationReplyIntervals.php';

class VacationReplyChoicesTest extends \PHPUnit\Framework\TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('replyChoices')]
    public function testConfigurationPreservesNumericLocalOverrides(?array $local, array $expected): void
    {
        global $CONF;
        $original = $CONF;
        $directory = tempnam(sys_get_temp_dir(), 'pfa-reply-choices-');
        unlink($directory);
        mkdir($directory);

        try {
            copy(__DIR__ . '/../config.inc.php', $directory . '/config.inc.php');
            if ($local !== null) {
                file_put_contents(
                    $directory . '/config.local.php',
                    "<?php\n\$CONF['vacation_choice_of_reply'] = " . var_export($local, true) . ";\n"
                );
            }
            require $directory . '/config.inc.php';
            $choices = $CONF['vacation_choice_of_reply'];
            $this->assertSame($expected, $choices);
        } finally {
            $CONF = $original;
            if (file_exists($directory . '/config.local.php')) {
                unlink($directory . '/config.local.php');
            }
            rmdir($directory);
        }
    }

    public function testCustomIntervalsAndLegacyValues(): void
    {
        $presets = [0 => 'reply_once', 86400 => 'reply_once_per_day', 604800 => 'reply_once_per_week'];
        $this->assertSame(7200, VacationReplyIntervals::seconds('custom', '2', 'hours', 0, $presets));
        $this->assertSame(172800, VacationReplyIntervals::seconds('custom', '2', 'days', 0, $presets));
        $this->assertSame('custom', VacationReplyIntervals::form(7200, $presets)['selection']);
        $this->assertSame('days', VacationReplyIntervals::form(172800, $presets)['unit']);
        $this->assertSame('75', VacationReplyIntervals::form(75, $presets)['selection']);
        $this->assertSame(75, VacationReplyIntervals::seconds('75', '', '', 75, $presets));
        $this->assertNull(VacationReplyIntervals::seconds('1', '', '', 0, $presets));
        foreach (['', '0', '-1', '1.5', '596524', '999999999999999999999'] as $value) {
            $this->assertNull(VacationReplyIntervals::seconds('custom', $value, 'hours', 0, $presets));
        }
        $this->assertNull(VacationReplyIntervals::seconds('custom', '1', 'weeks', 0, $presets));
    }

    public static function replyChoices(): array
    {
        return [
            'defaults include daily but not every mail' => [
                null,
                [0 => 'reply_once', 86400 => 'reply_once_per_day', 604800 => 'reply_once_per_week'],
            ],
            'legacy local choices are not expanded' => [
                [0 => 'reply_once', 60 * 60 * 24 * 7 => 'reply_once_per_week'],
                [0 => 'reply_once', 604800 => 'reply_once_per_week'],
            ],
            'numeric expressions and custom intervals' => [
                [0 => 'reply_once', 1 => 'reply_every_mail', 60 * 60 * 24 => 'reply_once_per_day', 3600 => 'x_hour'],
                [0 => 'reply_once', 1 => 'reply_every_mail', 86400 => 'reply_once_per_day', 3600 => 'x_hour'],
            ],
            'empty local choices remain empty' => [[], []],
        ];
    }
}
