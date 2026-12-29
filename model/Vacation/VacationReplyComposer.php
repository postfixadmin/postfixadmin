<?php

declare(strict_types=1);

namespace PostfixAdmin\Model\Vacation;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

use DateTimeImmutable;

final class VacationReplyComposer
{
    /** @param array<string, mixed> $vacation @param array<string, mixed> $configuration */
    public function compose(
        array $vacation,
        MessageInspectionResult $incoming,
        array $configuration,
        string $accountName = '',
    ): string {
        $email = strtolower((string) $vacation['email']);
        $subject = str_replace('$SUBJECT', $this->decodeHeader($incoming->subject), (string) $vacation['subject']);
        $body = $this->replaceDates((string) $vacation['body'], $vacation, $configuration);
        $friendly = trim((string) ($configuration['reply_friendly_from'] ?? ''));
        if (! empty($configuration['reply_account_name']) && $accountName !== '') {
            $friendly = $accountName;
        }
        $from = $friendly === '' ? $email : $this->encodeHeader($friendly)." <{$email}>";
        $headers = [
            'To: '.$incoming->envelopeSender,
            'From: '.$from,
            'Subject: '.$this->encodeHeader($subject),
            'Precedence: junk',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            'MIME-Version: 1.0',
            'X-Loop: Postfix Admin Virtual Vacation',
            'Auto-Submitted: auto-replied',
        ];

        return implode("\r\n", $headers)."\r\n\r\n".quoted_printable_encode($this->normalizeBody($body))."\r\n";
    }

    /** @param array<string, mixed> $vacation @param array<string, mixed> $configuration */
    private function replaceDates(string $body, array $vacation, array $configuration): string
    {
        $format = (string) ($configuration['reply_date_format'] ?? 'Y-m-d');
        $from = new DateTimeImmutable((string) $vacation['activefrom']);
        $until = new DateTimeImmutable((string) $vacation['activeuntil']);

        return str_ireplace(
            [
                (string) ($configuration['reply_replace_from'] ?? '<%From_Date>'),
                (string) ($configuration['reply_replace_until'] ?? '<%Until_Date>'),
            ],
            [$from->format($format), $until->format($format)],
            $body,
        );
    }

    private function decodeHeader(string $value): string
    {
        $decoded = mb_decode_mimeheader($value);

        return $decoded !== '' ? $decoded : $value;
    }

    private function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], '', $value);

        return mb_encode_mimeheader($value, 'UTF-8', 'Q', "\r\n");
    }

    private function normalizeBody(string $body): string
    {
        return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $body));
    }
}
