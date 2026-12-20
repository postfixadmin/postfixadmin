<?php

declare(strict_types=1);

namespace PostfixAdmin\VirtualVacation;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

use Closure;
use Throwable;

final class VacationTransport
{
    /** @param Closure():VacationRepository $openRepository */
    public function __construct(
        private readonly Closure $openRepository,
        private readonly VacationReplyComposer $composer = new VacationReplyComposer(),
    ) {
    }

    /**
     * Callers provide an inspected envelope and trusted transport configuration.
     * Delivery must throw on failure so a retry can claim the notification again.
     *
     * @param  callable(string,string,string):void  $deliver
     * @param  callable(string,string):void  $log
     */
    public function process(MessageInspectionResult $incoming, array $configuration, callable $deliver, callable $log): void
    {
        if (! $incoming->eligible) {
            $log('debug', 'Message ignored: '.$incoming->reason);

            return;
        }

        $repository = ($this->openRepository)();
        $recipient = $incoming->envelopeRecipient;
        $sender = $incoming->envelopeSender;
        $vacation = $repository->findActiveVacation($recipient, (string) $configuration['vacation_domain']);
        if ($vacation === null) {
            $log('debug', "No active Vacation record for {$recipient}");

            return;
        }

        $address = strtolower((string) $vacation['email']);
        if (! $repository->claimNotification($vacation, $sender)) {
            $log('debug', "Notification interval has not elapsed for {$address} and {$sender}");

            return;
        }

        try {
            $message = $this->composer->compose($vacation, $incoming, $configuration, $repository->accountName($address));
            $deliver($address, $sender, $message);
        } catch (Throwable $error) {
            try {
                $repository->forgetNotification($address, $sender);
            } catch (Throwable) {
                // Keep the original failure available to the transport.
            }
            throw $error;
        }

        $log('info', "Vacation response sent from {$address} to {$sender}");
    }
}
