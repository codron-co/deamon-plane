<?php

namespace App\Services\MailCustomers;

use App\Models\AuditLog;
use App\Models\MailPasswordLink;
use App\Models\MailServer;
use App\Models\Site;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailException;
use App\Services\Comail\ComailMailboxActions;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * One-time links with which the user of a mailbox sets its password (docs/modules/mail-customers.md
 * "Password link"). For Deamon sites and mail-only customers alike. The token is only in the
 * returned url: Plane stores its SHA-256, and neither the token nor the password is logged or audited.
 */
final class MailPasswordLinks
{
    public const TTL_HOURS = 24;

    private const TOKEN_LENGTH = 40;

    /** New links for one mailbox per hour. */
    private const PER_MAILBOX_HOUR = 10;

    /**
     * A new link cancels the mailbox's earlier one. The caller audits.
     *
     * @return array{url: string, expires_at: string}
     *
     * @throws ComailException|MailcowException
     */
    public function create(Site $site, string $address, string $actor): array
    {
        if (MailPortal::host() === '') {
            throw ComailException::notConfigured();
        }
        $directory = $this->directory($site);
        $address = strtolower(trim($address));
        if (! $site->mailIsOpen() || $directory->mailbox($address) === null) {
            throw ComailException::notFound('Posta kutusu bulunamadı.');
        }

        $key = 'mail-password-link:'.hash('sha256', $address);
        if (RateLimiter::hit($key, 3600) > self::PER_MAILBOX_HOUR) {
            throw new ComailException('rate_limited', 'Bu kutu için çok fazla bağlantı oluşturuldu. Bir saat sonra yeniden deneyin.', 429);
        }

        $token = Str::random(self::TOKEN_LENGTH);
        $link = MailPasswordLink::query()->updateOrCreate(['address' => $address], [
            'site_id' => $site->id,
            'token_hash' => self::hash($token),
            'created_by' => mb_substr($actor, 0, 190),
            'expires_at' => now()->addHours(self::TTL_HOURS),
            'used_at' => null,
        ]);

        return ['url' => MailPortal::url('sifre/'.$token), 'expires_at' => $link->expires_at->toIso8601String()];
    }

    /**
     * The usable link behind a token, else null. Reads only: a link preview changes nothing.
     */
    public function find(string $token): ?MailPasswordLink
    {
        if (preg_match('/\A[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}\z/', $token) !== 1) {
            return null;
        }

        $link = MailPasswordLink::query()
            ->with('site')
            ->where('token_hash', self::hash($token))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        return $link instanceof MailPasswordLink && $link->site instanceof Site && $link->site->mailIsOpen() ? $link : null;
    }

    /**
     * Sets the mailbox password. The link is claimed first, so of two submits only one reaches
     * mailcow; when mailcow does not take the password the link becomes usable again.
     *
     * @throws ComailException `link_invalid` or `validation_failed`
     * @throws MailcowException
     */
    public function consume(string $token, string $password): void
    {
        $link = $this->find($token) ?? throw self::invalid();
        $problem = ComailMailboxActions::passwordProblem($password);
        if ($problem !== null) {
            throw ComailException::validation($problem);
        }

        $claimed = MailPasswordLink::query()
            ->whereKey($link->getKey())
            ->where('token_hash', $link->token_hash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]);
        if ($claimed !== 1) {
            throw self::invalid();
        }

        try {
            $directory = $this->directory($link->site);
            $mailbox = $directory->mailbox($link->address);
            if ($mailbox !== null) {
                $directory->client->editMailbox(
                    (string) $mailbox['username'],
                    ComailMailboxActions::passwordAttributes($password, false),
                );
            }
        } catch (Throwable $exception) {
            // Only this claim: a link made in the meantime has another hash.
            MailPasswordLink::query()->whereKey($link->getKey())->where('token_hash', $link->token_hash)->update(['used_at' => null]);

            throw $exception;
        }

        // Deleted, or its domain left the customer, after the link was made.
        if ($mailbox === null) {
            throw self::invalid();
        }

        MailManagers::mailboxPasswordChanged((string) $link->address);

        AuditLog::query()->create([
            'actor_user_id' => null,
            'action' => 'comail.password_link_used',
            'subject_type' => $link->site->getMorphClass(),
            'subject_id' => $link->site->id,
            'after' => ['address' => $link->address, 'site_id' => $link->site->id, 'source' => 'password_link'],
            'ip' => request()->ip(),
        ]);
    }

    /**
     * Cancels a mailbox's link: its password was set another way, or the mailbox is gone or new.
     * Ends the sessions of a manager who signs in with that mailbox, for the same reason.
     */
    public function cancel(string $address): void
    {
        MailPasswordLink::query()->where('address', strtolower(trim($address)))->delete();
        MailManagers::mailboxPasswordChanged($address);
    }

    public static function invalid(): ComailException
    {
        return new ComailException('link_invalid', 'Bu bağlantı artık kullanılamıyor.', 410);
    }

    private function directory(Site $site): ComailDirectory
    {
        $server = MailServer::comail() ?? throw ComailException::notConfigured();

        return new ComailDirectory($site, MailcowClient::forServer($server), shared: true);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
