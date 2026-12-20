<?php

/** Mailbox reply intervals are stored in seconds, including legacy values. */
final class VacationReplyIntervals
{
    private const UNITS = ['hours' => 3600, 'days' => 86400];

    private const MAX_INTERVAL = 2147483647;

    /** @return array{selection: string, amount: string, unit: string, options: array<int|string,string>} */
    public static function form(int $seconds, array $presets): array
    {
        $options = array_map(static fn (string $key): string => Config::lang($key), $presets);
        $selection = (string) $seconds;
        $amount = '1';
        $unit = 'hours';
        if (! isset($options[$seconds])) {
            // Preserve intervals written by older clients, even fractions of an hour.
            if ($seconds % self::UNITS['hours'] !== 0) {
                $options[$seconds] = $seconds === 1 ? Config::lang('reply_every_mail') : Config::lang('pVacation_reply_delay_time_text').' ('.$seconds.')';
            } else {
                $selection = 'custom';
                $unit = $seconds % self::UNITS['days'] === 0 ? 'days' : 'hours';
                $amount = (string) intdiv($seconds, self::UNITS[$unit]);
            }
        }
        $options['custom'] = Config::lang('reply_custom');

        return compact('selection', 'amount', 'unit', 'options');
    }

    public static function seconds(string $selection, string $amount, string $unit, int $current, array $presets): ?int
    {
        if ($selection !== 'custom') {
            if (!ctype_digit($selection) || (int)$selection > self::MAX_INTERVAL) {
                return null;
            }
            return isset($presets[$selection]) || $selection === (string) $current ? (int) $selection : null;
        }
        $scale = self::UNITS[$unit] ?? null;
        if ($scale === null || ! preg_match('/^[1-9][0-9]*$/D', $amount) || (int) $amount > intdiv(self::MAX_INTERVAL, $scale)) {
            return null;
        }

        return (int) $amount * $scale;
    }
}
