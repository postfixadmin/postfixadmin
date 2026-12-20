<?php

declare(strict_types=1);

namespace PostfixAdmin\VirtualVacation;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

use RuntimeException;

final class VacationMessageInspector
{
    public const DEFAULT_NO_VACATION_PATTERN = 'info\@example\.org';

    private const DEFAULT_NOREPLY_PATTERN =
        '^(?:noreply|no-reply|do_not_reply|no_reply|postmaster|mailer-daemon|listserv|majordomo|owner-|request-|bounces-)'
        .'|(?:-(?:owner|request|bounces)@)';

    /**
     * @param  resource  $stream
     * @param  array<string, mixed>  $configuration
     */
    public function inspectStream(
        $stream,
        string $envelopeSender,
        string $envelopeRecipient,
        array $configuration,
    ): MessageInspectionResult {
        if (! extension_loaded('mailparse')) {
            throw new InvalidVacationConfiguration('The mailparse extension is required to inspect a message stream');
        }

        return $this->inspectHeaders(
            $this->parseHeaders($stream),
            $envelopeSender,
            $envelopeRecipient,
            $configuration,
        );
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     * @param  array<string, mixed>  $configuration
     */
    public function inspectHeaders(
        array $headers,
        string $envelopeSender,
        string $envelopeRecipient,
        array $configuration = [],
    ): MessageInspectionResult {
        $headers = $this->normalizeHeaders($headers);
        $rejection = $this->headerRejectionReason($headers);
        if ($rejection !== null) {
            return new MessageInspectionResult(false, $rejection);
        }

        $fromRaw = $this->firstHeader($headers, 'from');
        $toRaw = $this->firstHeader($headers, 'to');
        $ccRaw = $this->firstHeader($headers, 'cc');
        $replyToRaw = $this->firstHeader($headers, 'reply-to');
        $subject = $this->firstHeader($headers, 'subject');
        $messageId = $this->firstHeader($headers, 'message-id');
        $vacationDomain = trim((string) ($configuration['vacation_domain'] ?? ''));
        $delimiter = (string) ($configuration['recipient_delimiter'] ?? '');
        $envelopeSender = $this->normalizeEnvelopeAddress($envelopeSender);
        $envelopeRecipient = $this->normalizeEnvelopeAddress(
            $this->restoreVacationRecipient($envelopeRecipient, $vacationDomain, $delimiter)
        );

        if ($fromRaw === '' || $toRaw === '' || $messageId === ''
            || $envelopeSender === '' || $envelopeRecipient === ''
        ) {
            return new MessageInspectionResult(false, 'a required message or envelope field is missing');
        }

        $noVacationPattern = trim((string) (
            $configuration['message_no_vacation_pattern'] ?? self::DEFAULT_NO_VACATION_PATTERN
        ));
        if ($noVacationPattern !== '' && $this->matchesPattern($toRaw, $noVacationPattern)) {
            return new MessageInspectionResult(false, 'the To header matches no_vacation_pattern');
        }

        $from = $this->extractAddresses($fromRaw);
        $to = $this->extractAddresses($toRaw);
        $cc = $this->extractAddresses($ccRaw);
        $replyTo = $this->extractAddresses($replyToRaw);
        if ($from === [] || $to === []) {
            return new MessageInspectionResult(false, 'a required header contains no valid address');
        }
        if ($replyToRaw !== '' && $replyTo === []) {
            return new MessageInspectionResult(false, 'the Reply-To header contains no valid address');
        }

        $addressesToCheck = array_merge($from, $replyTo, [$envelopeSender, $envelopeRecipient]);
        foreach ($addressesToCheck as $address) {
            if ($this->isNoReplyAddress($address, $configuration)) {
                return new MessageInspectionResult(false, "no-reply address detected: {$address}");
            }
        }
        if ($envelopeSender === $envelopeRecipient) {
            return new MessageInspectionResult(false, 'envelope sender and recipient are the same');
        }
        if (in_array($envelopeSender, array_merge($to, $cc), true)) {
            return new MessageInspectionResult(false, 'the envelope sender is also a To or Cc recipient');
        }

        return new MessageInspectionResult(
            true,
            'message is eligible for Vacation processing',
            implode(', ', $from),
            implode(', ', $to),
            implode(', ', $cc),
            implode(', ', $replyTo),
            $subject,
            $messageId,
            $envelopeSender,
            $envelopeRecipient,
        );
    }

    public function restoreVacationRecipient(string $recipient, string $vacationDomain, string $delimiter = ''): string
    {
        $recipient = trim($recipient, "<> \t\n\r\0\x0B");
        $suffix = '@'.strtolower(trim($vacationDomain, '. '));
        if ($vacationDomain === '' || ! str_ends_with(strtolower($recipient), $suffix)) {
            return $recipient;
        }
        $encoded = substr($recipient, 0, -strlen($suffix));
        $restored = str_replace('#', '@', $encoded);
        $at = strrpos($restored, '@');
        if ($at === false) {
            return $restored;
        }
        $local = substr($restored, 0, $at);
        $domain = substr($restored, $at + 1);
        if ($delimiter !== '' && ($position = strpos($local, $delimiter)) !== false) {
            $local = substr($local, 0, $position);
        }

        return "{$local}@{$domain}";
    }

    /** @param resource $stream @return array<string, string|list<string>> */
    private function parseHeaders($stream): array
    {
        $message = call_user_func('mailparse_msg_create');
        try {
            $headerData = '';
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    throw new RuntimeException('Could not read the message stream');
                }
                $headerData .= $chunk;
                $separator = $this->headerSeparator($headerData);
                if ($separator !== null) {
                    $headerData = substr($headerData, 0, $separator);
                    break;
                }
            }
            if ($headerData !== '' && call_user_func('mailparse_msg_parse', $message, $headerData) === false) {
                throw new MessageDataException('mailparse could not parse the message headers');
            }
            $partData = call_user_func('mailparse_msg_get_part_data', $message);
            if (! isset($partData['headers']) || ! is_array($partData['headers'])) {
                throw new MessageDataException('mailparse did not return message headers');
            }
            $headers = [];
            foreach ($partData['headers'] as $name => $values) {
                if (! is_string($name)) {
                    continue;
                }
                $values = is_array($values) ? $values : [$values];
                foreach ($values as $value) {
                    if (is_scalar($value)) {
                        $headers[$name][] = (string) $value;
                    }
                }
            }

            return $headers;
        } finally {
            call_user_func('mailparse_msg_free', $message);
        }
    }

    private function headerSeparator(string $message): ?int
    {
        $positions = [];
        foreach (["\r\n\r\n", "\n\n", "\r\r"] as $separator) {
            $position = strpos($message, $separator);
            if ($position !== false) {
                $positions[] = $position + strlen($separator);
            }
        }

        return $positions === [] ? null : min($positions);
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     * @return array<string, list<string>>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $values) {
            $name = strtolower(trim($name));
            foreach (is_array($values) ? $values : [$values] as $value) {
                $value = preg_replace('/\r?\n[ \t]+/', ' ', (string) $value) ?? (string) $value;
                $value = preg_replace('/[\r\n]+/', ' ', $value) ?? $value;
                $normalized[$name][] = trim($value);
            }
        }

        return $normalized;
    }

    /** @param array<string, list<string>> $headers */
    private function headerRejectionReason(array $headers): ?string
    {
        $rules = [
            ['x-spam-flag', '/^\s*yes\b/i', 'X-Spam-Flag indicates spam'],
            ['x-spam-status', '/^\s*yes\b/i', 'X-Spam-Status indicates spam'],
            ['x-facebook-notify', '/.*/s', 'Facebook notification header found'],
            ['x-amazon-mail-relay-type', '/^\s*notification\b/i', 'Amazon notification header found'],
            ['precedence', '/^\s*(?:bulk|list|junk)\b/i', 'bulk or list Precedence header found'],
            ['x-loop', '/^\s*postfix admin virtual vacation\b/i', 'Vacation loop header found'],
            ['list-id', '/.*/s', 'List-Id header found'],
            ['list-post', '/.*/s', 'List-Post header found'],
            ['list-unsubscribe', '/.*/s', 'List-Unsubscribe header found'],
            ['x-barracuda-spam-status', '/^\s*yes\b/i', 'Barracuda spam status header found'],
            ['x-dspam-result', '/^\s*(?:spam|bl[ao]cklisted)\b/i', 'DSPAM rejection header found'],
            ['x-virus-status', '/^\s*infected\b/i', 'virus status header found'],
            ['x-antivirus-status', '/^\s*infected\b/i', 'antivirus status header found'],
            ['x-avas-virus-status', '/^\s*infected\b/i', 'AVAS virus status header found'],
            ['x-avas-spam-status', '/^\s*spam\b/i', 'AVAS spam status header found'],
            ['x-spamtest-status', '/^\s*spam\b/i', 'SpamTest status header found'],
            ['x-crm114-status', '/^\s*spam\b/i', 'CRM114 status header found'],
            ['x-razor-status', '/^\s*spam\b/i', 'Razor status header found'],
            ['x-pyzor-status', '/^\s*spam\b/i', 'Pyzor status header found'],
            ['x-osbf-lua-score', '/^[0-9\.\/\-+]+\s+\[[\-S]\]/i', 'OSBF-Lua spam score header found'],
            ['x-autogenerated', '/^\s*reply\b/i', 'automatic reply header found'],
            ['x-auto-response-suppress', '/^\s*(?:oof|all)\b/i', 'automatic response suppression header found'],
        ];
        foreach ($rules as [$name, $pattern, $reason]) {
            foreach ($headers[$name] ?? [] as $value) {
                if (preg_match($pattern, $value)) {
                    return $reason;
                }
            }
        }
        foreach ($headers['auto-submitted'] ?? [] as $value) {
            if (! preg_match('/^\s*no\b/i', $value)) {
                return 'Auto-Submitted indicates an automatically generated message';
            }
        }

        return null;
    }

    /** @param array<string, list<string>> $headers */
    private function firstHeader(array $headers, string $name): string
    {
        return $headers[$name][0] ?? '';
    }

    /** @return list<string> */
    private function extractAddresses(string $value): array
    {
        if ($value === '') {
            return [];
        }
        $addresses = [];
        if (extension_loaded('mailparse')) {
            $parsed = call_user_func('mailparse_rfc822_parse_addresses', $value);
            foreach ($parsed as $entry) {
                if (is_array($entry) && isset($entry['address'])) {
                    $addresses[] = (string) $entry['address'];
                }
            }
        } else {
            preg_match_all(
                "/[A-Z0-9.!#$%&'*+\\/=\?^_`{|}~-]+@[A-Z0-9.-]+/i",
                $value,
                $matches,
            );
            $addresses = $matches[0];
        }
        $valid = [];
        foreach ($addresses as $address) {
            $address = strtolower(trim($address, "<> \t\n\r\0\x0B"));
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === $address) {
                $valid[$address] = $address;
            }
        }

        return array_values($valid);
    }

    private function normalizeEnvelopeAddress(string $address): string
    {
        $address = strtolower(trim($address, "<> \t\n\r\0\x0B"));

        return filter_var($address, FILTER_VALIDATE_EMAIL) === $address ? $address : '';
    }

    /** @param array<string, mixed> $configuration */
    private function isNoReplyAddress(string $address, array $configuration): bool
    {
        $defaultPattern = (string) ($configuration['message_default_noreply_pattern']
            ?? self::DEFAULT_NOREPLY_PATTERN);
        if ($defaultPattern !== '' && $this->matchesPattern($address, $defaultPattern)) {
            return true;
        }
        $customEnabled = filter_var(
            $configuration['message_custom_noreply_pattern'] ?? false,
            FILTER_VALIDATE_BOOL,
        );
        $customPattern = trim((string) ($configuration['message_noreply_pattern'] ?? ''));

        return $customEnabled && $customPattern !== '' && $this->matchesPattern($address, $customPattern);
    }

    private function matchesPattern(string $value, string $pattern): bool
    {
        $result = @preg_match('~'.str_replace('~', '\\~', $pattern).'~i', $value);
        if ($result === false) {
            throw new InvalidVacationConfiguration("Invalid configured message pattern: {$pattern}");
        }

        return $result === 1;
    }
}
