<?php

namespace App\Services\Comail;

use App\Services\MailCustomers\MailPasswordLinks;

/**
 * Creating a CoMail mailbox, shared by the CMS site API (SiteComailController)
 * and the ops/MCP route (SiteComailOpsController::storeMailbox): package limits
 * on the site that owns the domain, the mailcow write, the optional welcome mail.
 * The password goes to mailcow only; callers never echo, log or audit it.
 */
class ComailMailboxService
{
    public function __construct(
        private readonly ComailLimits $limits,
        private readonly ComailPackageLock $lock,
        private readonly MailPasswordLinks $passwordLinks,
    ) {}

    /**
     * The caller has checked that the domain is reachable and the address is free.
     *
     * @return array{row: array<string, mixed>, quota_mb: int, welcome_mail: bool}
     */
    public function create(
        ComailDirectory $directory,
        string $localPart,
        string $domain,
        ?string $name,
        string $password,
        ?int $quotaMb,
        bool $forcePasswordChange,
        bool $sendWelcome,
    ): array {
        $localPart = strtolower(trim($localPart));
        $domain = strtolower(trim($domain));
        $address = $localPart.'@'.$domain;

        $name = trim((string) $name);

        // Counted on the package of the site that owns the domain.
        $quota = $this->lock->run((string) $directory->forDomain($domain)->site->id, function () use ($directory, $localPart, $domain, $name, $password, $quotaMb, $forcePasswordChange): int {
            $directory->forget();
            $quota = $this->limits->quotaForNewMailbox($directory->forDomain($domain), $quotaMb);
            $directory->client->addMailbox([
                'local_part' => $localPart,
                'domain' => $domain,
                'name' => $name !== '' ? $name : $localPart,
                'quota' => $quota,
                'password' => $password,
                'password2' => $password,
                'active' => 1,
                'force_pw_update' => $forcePasswordChange ? 1 : 0,
                'tls_enforce_in' => 0,
                'tls_enforce_out' => 0,
            ]);

            return $quota;
        });
        $directory->forget();
        // A link made for an earlier mailbox of this name must not open the new one.
        $this->passwordLinks->cancel($address);

        // Setup guide to the new mailbox (queued, off unless switched on; never the password).
        $welcome = $sendWelcome && app(ComailWelcome::class)->queue($address, $name !== '' ? $name : null, $forcePasswordChange);

        $row = $directory->client->mailbox($address) ?? [
            'username' => $address,
            'local_part' => $localPart,
            'domain' => $domain,
            'name' => $name !== '' ? $name : $localPart,
            'quota' => $quota * 1048576,
            'active' => 1,
            'attributes' => ['force_pw_update' => $forcePasswordChange ? '1' : '0'],
        ];

        return ['row' => $row, 'quota_mb' => $quota, 'welcome_mail' => $welcome];
    }

    /**
     * 16 characters: upper, lower, digit and one of !#%*-_+= (H-Posta and mailcow both accept it).
     */
    public static function generatePassword(): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $special = '!#%*-_+=';
        $all = $upper.$lower.$digits;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $special[random_int(0, strlen($special) - 1)],
        ];
        while (count($chars) < 16) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
