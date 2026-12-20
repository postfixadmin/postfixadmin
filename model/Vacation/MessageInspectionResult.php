<?php

declare(strict_types=1);

namespace PostfixAdmin\VirtualVacation;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

final class MessageInspectionResult
{
    public function __construct(
        public readonly bool $eligible,
        public readonly string $reason,
        public readonly string $from = '',
        public readonly string $to = '',
        public readonly string $cc = '',
        public readonly string $replyTo = '',
        public readonly string $subject = '',
        public readonly string $messageId = '',
        public readonly string $envelopeSender = '',
        public readonly string $envelopeRecipient = '',
    ) {
    }
}
