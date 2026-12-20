<?php

declare(strict_types=1);

namespace PostfixAdmin\VirtualVacation;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use RuntimeException;

final class VacationRepository
{
    /** @var array<string, string> */
    private array $tables;

    /** @param array<string, string> $tables */
    public function __construct(private readonly PDO $database, array $tables, private readonly string $databaseType)
    {
        foreach (['vacation', 'vacation_notification', 'alias', 'alias_domain', 'mailbox'] as $key) {
            $identifier = (string) ($tables[$key] ?? $key);
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $identifier)) {
                throw new InvalidVacationConfiguration("Unsafe table identifier: {$identifier}");
            }
            $this->tables[$key] = $this->quoteIdentifier($identifier);
        }
    }

    /** @return array<string, mixed>|null */
    public function findActiveVacation(string $email, string $vacationDomain): ?array
    {
        return $this->resolveActiveVacation(strtolower($email), strtolower($vacationDomain), 0, []);
    }

    /** @return array<string, mixed>|null @param array<string, true> $visited */
    private function resolveActiveVacation(string $email, string $vacationDomain, int $depth, array $visited): ?array
    {
        if ($depth >= 20 || isset($visited[$email])) {
            throw new RuntimeException("Vacation alias resolution loop detected at {$email}");
        }
        $visited[$email] = true;
        $vacation = $this->activeVacation($email);
        if ($vacation !== null) {
            return $vacation;
        }

        $encodedVacation = strtolower(str_replace('@', '#', $email).'@'.$vacationDomain);
        $statement = $this->database->prepare("SELECT goto FROM {$this->tables['alias']} WHERE address = ?");
        $statement->execute([$email]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $targets) {
            $aliases = array_values(array_filter(array_map('trim', explode(',', strtolower((string) $targets)))));
            $hasVacationAlias = false;
            foreach ($aliases as $alias) {
                if ($alias === $encodedVacation) {
                    $hasVacationAlias = true;
                    break;
                }
            }
            if (! $hasVacationAlias) {
                continue;
            }
            foreach ($aliases as $alias) {
                $vacation = $this->activeVacation($alias);
                if ($vacation !== null) {
                    return $vacation;
                }
            }
        }

        if (! str_contains($email, '@')) {
            return null;
        }
        [$user, $domain] = explode('@', $email, 2);
        $statement = $this->database->prepare(
            "SELECT target_domain FROM {$this->tables['alias_domain']} WHERE alias_domain = ?"
        );
        $statement->execute([$domain]);
        $targetDomain = $statement->fetchColumn();
        if (is_string($targetDomain) && $targetDomain !== '') {
            return $this->resolveActiveVacation(
                "{$user}@".strtolower($targetDomain),
                $vacationDomain,
                $depth + 1,
                $visited,
            );
        }

        $statement = $this->database->prepare("SELECT goto FROM {$this->tables['alias']} WHERE address = ?");
        $statement->execute(["@{$domain}"]);
        $wildcard = $statement->fetchColumn();
        if (! is_string($wildcard) || $wildcard === '') {
            return null;
        }
        $wildcard = strtolower(trim(explode(',', $wildcard, 2)[0]));
        if (! str_contains($wildcard, '@')) {
            return null;
        }
        [$wildcardUser, $wildcardDomain] = explode('@', $wildcard, 2);
        $target = $wildcardUser !== '' ? $wildcard : "{$user}@{$wildcardDomain}";

        return $this->resolveActiveVacation($target, $vacationDomain, $depth + 1, $visited);
    }

    /** @return array<string, mixed>|null */
    private function activeVacation(string $email): ?array
    {
        $statement = $this->database->prepare(
            'SELECT email, subject, body, activefrom, activeuntil, interval_time, active '
            ."FROM {$this->tables['vacation']} WHERE email = ?"
        );
        $statement->execute([$email]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row) || ! $this->databaseBoolean($row['active'] ?? false)) {
            return null;
        }
        $now = time();
        $from = strtotime((string) ($row['activefrom'] ?? ''));
        $until = strtotime((string) ($row['activeuntil'] ?? ''));
        if ($from === false || $until === false || $from > $now || $until < $now) {
            return null;
        }

        return $row;
    }

    public function claimNotification(array $vacation, string $sender): bool
    {
        $email = strtolower((string) $vacation['email']);
        $sender = strtolower($sender);
        try {
            $insert = $this->database->prepare(
                "INSERT INTO {$this->tables['vacation_notification']} "
                .'(on_vacation, notified) VALUES (?, ?)'
            );
            $insert->execute([$email, $sender]);

            return true;
        } catch (PDOException $exception) {
            if (! in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw $exception;
            }
        }

        $interval = max(0, (int) ($vacation['interval_time'] ?? 0));
        $timestampStatement = $this->database->query('SELECT CURRENT_TIMESTAMP');
        $databaseTimestamp = $timestampStatement === false ? false : $timestampStatement->fetchColumn();
        if (! is_string($databaseTimestamp) || $databaseTimestamp === '') {
            throw new RuntimeException('The database did not return its current timestamp');
        }
        $databaseNow = new DateTimeImmutable($databaseTimestamp, new DateTimeZone('UTC'));
        $conditions = [];
        $parameters = [];
        $activeFrom = trim((string) ($vacation['activefrom'] ?? ''));
        if ($activeFrom !== '') {
            $conditions[] = 'notified_at < ?';
            $parameters[] = $activeFrom;
        }
        if ($interval > 0) {
            $conditions[] = 'notified_at < ?';
            $parameters[] = $databaseNow->modify("-{$interval} seconds")->format('Y-m-d H:i:s');
        }
        if ($conditions === []) {
            return false;
        }
        array_push($parameters, $email, $sender);
        $update = $this->database->prepare(
            "UPDATE {$this->tables['vacation_notification']} SET notified_at = CURRENT_TIMESTAMP "
            .'WHERE ('.implode(' OR ', $conditions).') AND on_vacation = ? AND notified = ?'
        );
        $update->execute($parameters);

        return $update->rowCount() === 1;
    }

    public function accountName(string $email): string
    {
        $statement = $this->database->prepare("SELECT name FROM {$this->tables['mailbox']} WHERE username = ?");
        $statement->execute([$email]);
        $name = $statement->fetchColumn();

        return is_string($name) ? trim($name) : '';
    }

    public function forgetNotification(string $vacationAddress, string $sender): void
    {
        $statement = $this->database->prepare(
            "DELETE FROM {$this->tables['vacation_notification']} WHERE on_vacation = ? AND notified = ?"
        );
        $statement->execute([strtolower($vacationAddress), strtolower($sender)]);
    }

    private function databaseBoolean(mixed $value): bool
    {
        return in_array(strtolower((string) $value), ['1', 't', 'true', 'y', 'yes'], true);
    }

    private function quoteIdentifier(string $identifier): string
    {
        return $this->databaseType === 'mysql' ? "`{$identifier}`" : '"'.$identifier.'"';
    }
}
