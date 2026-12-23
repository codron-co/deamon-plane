<?php

namespace App\Services\MailCustomers;

use App\Models\MailServer;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use Illuminate\Support\Facades\Cache;

/**
 * When a mailbox last got a password, as mailcow writes it (`passwd_update`): wherever the password
 * changes, webmail included, the value changes. Its format differs, so it is only compared.
 */
final class MailboxPasswordStamp
{
    private const SECONDS = 60;

    /**
     * Null when mailcow does not say; an empty string when the mailbox is gone or was never stamped.
     */
    public function current(string $address, bool $fresh = false): ?string
    {
        if ($fresh) {
            self::forget($address);
        }

        // The array also remembers "no answer", so an outage does not slow every request down.
        return Cache::remember(self::key($address), self::SECONDS, fn (): array => [$this->read($address)])[0];
    }

    public static function forget(string $address): void
    {
        Cache::forget(self::key($address));
    }

    private function read(string $address): ?string
    {
        $server = MailServer::comail();
        if ($server === null) {
            return null;
        }
        try {
            $value = MailcowClient::forServer($server)->mailbox($address)['attributes']['passwd_update'] ?? '';
        } catch (MailcowException) {
            return null;
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private static function key(string $address): string
    {
        return 'mail-portal:passwd-update:'.hash('sha256', MailManagers::normalize($address));
    }
}
