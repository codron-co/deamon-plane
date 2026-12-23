<?php

namespace App\Services\MailCustomers;

use App\Jobs\SendMailManagerInviteJob;
use App\Jobs\SendMailManagerResetJob;
use App\Models\AuditLog;
use App\Models\MailManager;
use App\Models\MailManagerAccess;
use App\Models\MailServer;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailException;
use App\Services\Comail\MailboxPasswordCheck;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Throwable;

/**
 * People who sign in on the customer host (docs/modules/mail-customers.md "Customer screen").
 *
 * One identity per e-mail address with one password, and an access row per customer: somebody
 * who manages two customers signs in once and picks, and no address can have two passwords of
 * which one is forgotten or weaker. Taking a customer away deletes the access row only.
 *
 * An address on a CoMail domain has the password of its mailbox: the mail server is asked
 * (MailboxPasswordCheck) and Plane stores none, so the two can never differ.
 */
final class MailManagers
{
    public const INVITE_DAYS = 7;

    public const RESET_MINUTES = 60;

    public const PASSWORD_MIN = 12;

    /** bcrypt ignores everything after 72 bytes. */
    public const PASSWORD_MAX = 72;

    private const TOKEN_LENGTH = 40;

    /** A refused sign-in takes this long, whether or not the mail server was asked. */
    private const REFUSAL_MICROSECONDS = 2_500_000;

    public function __construct(
        private readonly MailboxPasswordCheck $mailbox,
        private readonly MailboxLoginBudget $budget,
    ) {}

    /**
     * Whether this address signs in with the password of its mailbox. Says nothing about whether
     * anybody has it: which domains get their mail here is public (MX).
     */
    public function usesMailbox(string $email): bool
    {
        return SiteComailDomain::query()
            ->where('domain', ComailDirectory::domainOf(self::normalize($email)))
            ->where('mailcow_active', true)
            ->exists();
    }

    /**
     * The mailbox got another password through Plane: whoever signed in with the old one is out.
     */
    public static function mailboxPasswordChanged(string $address): void
    {
        MailManager::query()->where('email', self::normalize($address))->update(['session_key' => Str::random(40)]);
    }

    /**
     * Invites a person to a mail-only customer; a new invitation cancels the earlier one. The url
     * is returned once, so it can be handed over when platform mail is not set up (`mailed` false).
     *
     * @param  string  $actor  shown as "invited by"
     * @return array{manager: MailManager, url: string, mailed: bool}
     *
     * @throws ComailException
     */
    public function invite(Site $site, string $email, ?string $name, string $actor): array
    {
        $email = self::normalize($email);
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ComailException::validation('Geçerli bir e-posta adresi yazın.');
        }
        if (! $site->isMailOnly() || ! $site->mailIsOpen()) {
            throw new ComailException('customer_closed', 'Bu müşteri kapalı ya da Deamon sitesi; yönetici davet edilemez.');
        }

        $this->assertMailboxExists($email);

        $token = Str::random(self::TOKEN_LENGTH);
        $manager = DB::transaction(function () use ($site, $email, $name, $actor, $token): MailManager {
            $manager = MailManager::query()->firstOrCreate(['email' => $email]);
            if ($manager->disabled_at !== null) {
                throw new ComailException('manager_disabled', 'Bu kişinin girişi kapatılmış.');
            }
            // The name of somebody who already uses the account is theirs.
            if (filled($name) && ($manager->password === null || blank($manager->name))) {
                $manager->forceFill(['name' => mb_substr(trim((string) $name), 0, 160)])->save();
            }

            $access = MailManagerAccess::query()->firstOrNew(['mail_manager_id' => $manager->id, 'site_id' => $site->id]);
            if ($access->accepted_at !== null) {
                throw new ComailException('already_manager', 'Bu kişi zaten bu müşterinin yöneticisi.');
            }
            $access->fill([
                'invite_token_hash' => self::hash($token),
                'invite_expires_at' => now()->addDays(self::INVITE_DAYS),
                'invited_by' => mb_substr($actor, 0, 190),
            ])->save();

            return $manager;
        });

        $this->audit($site, 'mail_manager.invited', $manager);

        return [
            'manager' => $manager,
            'url' => $url = MailPortal::url('davet/'.$token),
            'mailed' => $this->queueInvite($manager, $site, $url),
        ];
    }

    /**
     * Ends one person's access to one customer; open sessions are out at their next request.
     */
    public function revoke(Site $site, MailManager $manager, string $actor): void
    {
        $deleted = MailManagerAccess::query()->where('site_id', $site->id)->where('mail_manager_id', $manager->id)->delete();
        if ($deleted > 0) {
            $this->audit($site, 'mail_manager.revoked', $manager, ['by' => mb_substr($actor, 0, 190)]);
        }
    }

    /**
     * The customer's people, invited ones included (MailManagerAccess::status()).
     *
     * @return Collection<int, MailManagerAccess>
     */
    public function forSite(Site $site): Collection
    {
        return MailManagerAccess::query()->with('manager')->where('site_id', $site->id)->orderBy('created_at')->get();
    }

    /**
     * The customers a person may open right now.
     *
     * @return Collection<int, MailManagerAccess>
     */
    public function usable(MailManager $manager): Collection
    {
        return MailManagerAccess::query()
            ->with(['manager', 'site'])
            ->where('mail_manager_id', $manager->id)
            ->whereNotNull('accepted_at')
            ->get()
            ->filter(static fn (MailManagerAccess $access): bool => $access->isUsable())
            ->sortBy(static fn (MailManagerAccess $access): string => mb_strtolower((string) $access->site->name))
            ->values();
    }

    /**
     * Invitations the person can still accept.
     *
     * @return Collection<int, MailManagerAccess>
     */
    private function invited(MailManager $manager): Collection
    {
        return MailManagerAccess::query()
            ->with(['manager', 'site'])
            ->where('mail_manager_id', $manager->id)
            ->whereNull('accepted_at')
            ->where('invite_expires_at', '>', now())
            ->get()
            ->filter(static fn (MailManagerAccess $access): bool => $access->isOpen())
            ->values();
    }

    /**
     * The person behind an address and password, else null. A refusal takes the same time in every
     * case, so it does not tell an unknown address from a wrong password.
     *
     * @throws ComailException `too_many_attempts` or `mail_unavailable`, for a mailbox password only
     */
    public function authenticate(string $email, #[\SensitiveParameter] string $password, bool $knownNetwork = false): ?MailManager
    {
        return (new Timebox)->call(function (Timebox $timebox) use ($email, $password, $knownNetwork): ?MailManager {
            $manager = $this->usesMailbox($email)
                ? $this->byMailbox($email, $password, $knownNetwork)
                : $this->byPassword($email, $password);
            if ($manager !== null) {
                $timebox->returnEarly();
            }

            return $manager;
        }, self::REFUSAL_MICROSECONDS);
    }

    /**
     * The mail server is asked only for somebody who may sign in, so strangers cannot use up the
     * attempts it allows Plane.
     */
    private function byMailbox(string $email, #[\SensitiveParameter] string $password, bool $knownNetwork): ?MailManager
    {
        $manager = MailManager::query()->where('email', self::normalize($email))->first();
        if (! $manager instanceof MailManager || $manager->disabled_at !== null || $this->usable($manager)->isEmpty()
            || ! $this->mailboxAccepts($manager, $password, $knownNetwork)) {
            return null;
        }
        // From before the address got its mailbox here.
        if ($manager->password !== null) {
            $manager->forceFill(['password' => null])->save();
        }

        return $manager;
    }

    /**
     * @throws ComailException
     */
    private function mailboxAccepts(MailManager $manager, #[\SensitiveParameter] string $password, bool $knownNetwork): bool
    {
        if ($password === '') {
            return false;
        }
        $attempt = $this->budget->take($knownNetwork)
            ?? throw new ComailException('too_many_attempts', 'Çok fazla deneme yapıldı. On dakika bekleyip yeniden deneyin.', 429);
        if (! $this->mailbox->matches((string) $manager->email, $password)) {
            return false;
        }
        $this->budget->giveBack($attempt);

        return true;
    }

    private function byPassword(string $email, #[\SensitiveParameter] string $password): ?MailManager
    {
        $manager = MailManager::query()->where('email', self::normalize($email))->first();
        $hash = $manager?->password;
        $matches = Hash::check($password, is_string($hash) ? $hash : self::decoyHash());

        return $matches && is_string($hash) && $manager->disabled_at === null && $this->usable($manager)->isNotEmpty()
            ? $manager
            : null;
    }

    public function findInvite(string $token): ?MailManagerAccess
    {
        if (! self::isToken($token)) {
            return null;
        }

        $access = MailManagerAccess::query()
            ->with(['manager', 'site'])
            ->where('invite_token_hash', self::hash($token))
            ->whereNull('accepted_at')
            ->where('invite_expires_at', '>', now())
            ->first();

        return $access instanceof MailManagerAccess && $access->isOpen() ? $access : null;
    }

    /**
     * Accepts an invitation. A new person chooses a password; somebody who already has one proves
     * it, so an invitation can never replace the password of an existing account. With a mailbox
     * here, the password is the mailbox's.
     *
     * @throws ComailException `link_invalid`, `validation_failed`, `wrong_password`, or as authenticate()
     */
    public function accept(string $token, #[\SensitiveParameter] string $password, bool $knownNetwork = false): MailManagerAccess
    {
        $access = $this->findInvite($token) ?? throw self::invalid();
        $mailbox = $this->usesMailbox((string) $access->manager->email);
        $known = $mailbox || $access->manager->password !== null;
        if ($mailbox
            ? ! $this->mailboxAccepts($access->manager, $password, $knownNetwork)
            : $known && ! Hash::check($password, (string) $access->manager->password)) {
            throw new ComailException('wrong_password', 'Şifre yanlış.');
        }
        if (! $known) {
            self::assertPassword($password);
        }

        DB::transaction(function () use ($access, $known, $password): void {
            $claimed = MailManagerAccess::query()
                ->whereKey($access->getKey())
                ->where('invite_token_hash', $access->invite_token_hash)
                ->whereNull('accepted_at')
                ->where('invite_expires_at', '>', now())
                ->update(['accepted_at' => now(), 'invite_token_hash' => null, 'invite_expires_at' => null]);
            // Another invitation accepted in the meantime has already set the password.
            $set = $known || MailManager::query()->whereKey($access->mail_manager_id)->whereNull('password')
                ->update(['password' => Hash::make($password)]) === 1;
            if ($claimed !== 1 || ! $set) {
                throw self::invalid();
            }
        });

        $access = MailManagerAccess::query()->with(['manager', 'site'])->findOrFail($access->getKey());
        $this->audit($access->site, 'mail_manager.accepted', $access->manager);

        return $access;
    }

    /**
     * Forgot password. The worker looks the address up, so the page answers the same, equally
     * fast, whether or not anybody has it.
     */
    public function requestReset(string $email): void
    {
        SendMailManagerResetJob::dispatch(self::normalize($email));
    }

    /**
     * Called by the worker: a fresh reset link (cancels the earlier one), or null when nobody
     * with this address can sign in or accept an open invitation with the password they had.
     *
     * @return array{manager: MailManager, url: string}|null
     */
    public function createReset(string $email): ?array
    {
        $manager = MailManager::query()->where('email', self::normalize($email))->first();
        if (! $manager instanceof MailManager || $manager->password === null || $manager->disabled_at !== null || $this->usesMailbox($email)
            || ($this->usable($manager)->isEmpty() && $this->invited($manager)->isEmpty())) {
            return null;
        }

        $token = Str::random(self::TOKEN_LENGTH);
        $manager->forceFill([
            'reset_token_hash' => self::hash($token),
            'reset_expires_at' => now()->addMinutes(self::RESET_MINUTES),
        ])->save();

        return ['manager' => $manager, 'url' => MailPortal::url('sifre-belirle/'.$token)];
    }

    public function findReset(string $token): ?MailManager
    {
        if (! self::isToken($token)) {
            return null;
        }

        $manager = MailManager::query()
            ->where('reset_token_hash', self::hash($token))
            ->where('reset_expires_at', '>', now())
            ->whereNull('disabled_at')
            ->first();

        return $manager !== null && $this->usesMailbox((string) $manager->email) ? null : $manager;
    }

    /**
     * Sets a new password with a reset link; every open session of the person ends
     * (MailManager::sessionStamp()).
     *
     * @throws ComailException `link_invalid` or `validation_failed`
     */
    public function resetPassword(string $token, string $password): void
    {
        $manager = $this->findReset($token) ?? throw self::invalid();
        self::assertPassword($password);

        $claimed = MailManager::query()
            ->whereKey($manager->getKey())
            ->where('reset_token_hash', $manager->reset_token_hash)
            ->where('reset_expires_at', '>', now())
            ->update(['password' => Hash::make($password), 'reset_token_hash' => null, 'reset_expires_at' => null]);
        if ($claimed !== 1) {
            throw self::invalid();
        }

        foreach ($this->usable($manager)->concat($this->invited($manager)) as $access) {
            $this->audit($access->site, 'mail_manager.password_reset', $manager);
        }
    }

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function invalid(): ComailException
    {
        return new ComailException('link_invalid', 'Bu bağlantı artık kullanılamıyor.', 410);
    }

    /**
     * An alias or a typo on our own domain could never sign in. When mailcow does not answer, the
     * invitation goes out: the sign-in asks the mail server anyway.
     */
    private function assertMailboxExists(string $email): void
    {
        $server = $this->usesMailbox($email) ? MailServer::comail() : null;
        if ($server === null) {
            return;
        }
        try {
            $mailboxes = MailcowClient::forServer($server)->mailboxes(ComailDirectory::domainOf($email));
        } catch (MailcowException) {
            return;
        }
        if (! in_array($email, array_map(static fn (array $row): string => strtolower((string) ($row['username'] ?? '')), $mailboxes), true)) {
            throw new ComailException('mailbox_missing', $email.' adında bir kutu yok. Önce kutuyu açın ya da başka bir adres yazın.');
        }
    }

    private static function assertPassword(string $password): void
    {
        if (mb_strlen($password) < self::PASSWORD_MIN) {
            throw ComailException::validation('Şifre en az '.self::PASSWORD_MIN.' karakter olmalı.');
        }
        if (strlen($password) > self::PASSWORD_MAX || str_contains($password, "\0")) {
            throw ComailException::validation('Şifre çok uzun; en fazla '.self::PASSWORD_MAX.' karakter yazın.');
        }
    }

    private function queueInvite(MailManager $manager, Site $site, string $url): bool
    {
        try {
            if (! PlatformMailSetting::current()->isReady()) {
                return false;
            }
            SendMailManagerInviteJob::dispatch((string) $manager->email, $manager->name, (string) $site->name, $url)->afterCommit();

            return true;
        } catch (Throwable $exception) {
            Log::warning('mail_manager.invite_mail_queue_failed', ['site_id' => $site->id, 'error' => $exception::class]);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(Site $site, string $action, MailManager $manager, array $extra = []): void
    {
        AuditLog::query()->create([
            // Staff only: a person of the customer host is never a Plane user.
            'actor_user_id' => Auth::guard('web')->id(),
            'action' => $action,
            'subject_type' => $site->getMorphClass(),
            'subject_id' => $site->id,
            'after' => ['email' => $manager->email, 'manager_id' => $manager->id, 'site_id' => $site->id] + $extra,
            'ip' => request()->ip(),
        ]);
    }

    /**
     * A real hash nobody's password matches, with the cost the real ones have.
     */
    private static function decoyHash(): string
    {
        return (string) Cache::remember(
            'mail-portal:decoy:'.config('hashing.driver').':'.config('hashing.bcrypt.rounds'),
            now()->addMonth(),
            static fn (): string => Hash::make(Str::random(40)),
        );
    }

    private static function isToken(string $token): bool
    {
        return preg_match('/\A[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}\z/', $token) === 1;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
