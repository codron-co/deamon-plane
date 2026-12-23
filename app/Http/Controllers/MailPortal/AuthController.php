<?php

namespace App\Http\Controllers\MailPortal;

use App\Http\Controllers\Controller;
use App\Models\MailManager;
use App\Models\MailManagerAccess;
use App\Services\Comail\ComailException;
use App\Services\MailCustomers\MailboxPasswordStamp;
use App\Services\MailCustomers\MailManagers;
use App\Services\MailCustomers\MailPortal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sign-in, invitation, forgotten password and customer choice on the customer host.
 * No answer tells whether an address has an account.
 */
class AuthController extends Controller
{
    public const SESSION_STAMP = 'mail_portal.stamp';

    public const SESSION_SITE = 'mail_portal.site';

    /** MailboxPasswordStamp at sign-in, for people who sign in with their mailbox password. */
    public const SESSION_MAILBOX = 'mail_portal.mailbox';

    /** Sign-in attempts on one account per hour from networks it is not known from. */
    private const ACCOUNT_ATTEMPTS = 50;

    /** How long a network stays known after a sign-in. */
    private const KNOWN_DAYS = 30;

    private const WRONG = 'E-posta adresi ya da şifre yanlış.';

    private const TOO_MANY = 'Çok fazla deneme yapıldı. Birkaç dakika bekleyip yeniden deneyin.';

    public function __construct(
        private readonly MailManagers $managers,
        private readonly MailboxPasswordStamp $mailboxStamp,
    ) {}

    // ── Sign-in ─────────────────────────────────────────────────────────

    public function login(): Response|RedirectResponse
    {
        return Auth::guard('mail')->check() ? redirect('/kutular') : $this->loginPage();
    }

    public function authenticate(Request $request): Response|RedirectResponse
    {
        $email = MailManagers::normalize($this->text($request, 'email'));
        if ($this->blocked($request, $email)) {
            return $this->loginPage($email, self::TOO_MANY, 429);
        }

        try {
            $manager = $this->managers->authenticate($email, $this->text($request, 'password'), $this->isKnown($request, $email));
        } catch (ComailException $exception) {
            return $this->loginPage($email, $exception->getMessage(), $exception->status);
        }
        if (! $manager instanceof MailManager) {
            return $this->loginPage($email, self::WRONG, 422);
        }

        $this->succeeded($request, $email);
        $this->signIn($request, $manager);

        return redirect($this->managers->usable($manager)->count() > 1 ? '/musteri' : '/kutular');
    }

    public function logout(Request $request): RedirectResponse
    {
        self::signOut($request);

        return redirect('/giris');
    }

    // ── Invitation ──────────────────────────────────────────────────────

    public function invite(string $token): Response
    {
        $access = $this->managers->findInvite($token);

        return $access === null ? $this->unusable('invite') : $this->invitePage($access);
    }

    public function accept(Request $request, string $token): Response|RedirectResponse
    {
        $access = $this->managers->findInvite($token);
        if ($access === null) {
            return $this->unusable('invite');
        }
        $email = (string) $access->manager->email;
        if ($this->blocked($request, $email)) {
            return $this->invitePage($access, self::TOO_MANY, 429);
        }

        $password = $this->text($request, 'password');
        if (! $this->hasPassword($access) && $password !== $this->text($request, 'password_confirmation')) {
            return $this->invitePage($access, 'İki şifre aynı değil. Yeniden yazın.', 422);
        }

        try {
            $access = $this->managers->accept($token, $password, $this->isKnown($request, $email));
        } catch (ComailException $exception) {
            return $exception->error === 'link_invalid'
                ? $this->unusable('invite')
                : $this->invitePage($access, $exception->getMessage(), $exception->status);
        }

        $this->succeeded($request, $email);
        $this->signIn($request, $access->manager, (string) $access->site_id);

        return redirect('/kutular');
    }

    // ── Forgotten password ──────────────────────────────────────────────

    public function forgot(): Response
    {
        return $this->forgotPage();
    }

    public function sendReset(Request $request): Response
    {
        $email = MailManagers::normalize($this->text($request, 'email'));
        if (RateLimiter::hit('mail-portal:forgot-ip:'.MailPortal::network($request), 600) > 10) {
            return $this->forgotPage($email, self::TOO_MANY, 429);
        }
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->forgotPage($email, 'Geçerli bir e-posta adresi yazın.', 422);
        }

        // Its password is the mailbox's, and a link would go to the mailbox nobody can open.
        if ($this->managers->usesMailbox($email)) {
            return response()->view('mail-portal.message', [
                'title' => 'E-posta şifrenizle girin',
                'text' => 'Yönetim ekranının şifresi, '.$email.' kutusunun e-posta şifresiyle aynıdır. Hatırlamıyorsanız başka bir adresten support@codron.co adresine yazın; yeni şifre belirleyeceğiniz bağlantıyı verelim.',
                'link' => ['url' => '/giris', 'label' => 'Girişe dön'],
            ]);
        }

        // Three mails an hour per address; the page says the same either way.
        if (RateLimiter::hit('mail-portal:forgot:'.hash('sha256', $email), 3600) <= 3) {
            $this->managers->requestReset($email);
        }

        return response()->view('mail-portal.message', [
            'title' => 'E-postanıza bakın',
            'text' => $email.' adresi kayıtlıysa şifre yenileme bağlantısı gönderdik. Bağlantı 1 saat geçerlidir. Birkaç dakika içinde gelmezse önemsiz klasörüne bakın.',
            'link' => ['url' => '/giris', 'label' => 'Girişe dön'],
        ]);
    }

    public function reset(string $token): Response
    {
        $manager = $this->managers->findReset($token);

        return $manager === null ? $this->unusable('reset') : $this->resetPage($manager);
    }

    public function storeReset(Request $request, string $token): Response|RedirectResponse
    {
        $manager = $this->managers->findReset($token);
        if ($manager === null) {
            return $this->unusable('reset');
        }

        $password = $this->text($request, 'password');
        if ($password !== $this->text($request, 'password_confirmation')) {
            return $this->resetPage($manager, 'İki şifre aynı değil. Yeniden yazın.', 422);
        }

        try {
            $this->managers->resetPassword($token, $password);
        } catch (ComailException $exception) {
            return $exception->error === 'link_invalid'
                ? $this->unusable('reset')
                : $this->resetPage($manager, $exception->getMessage(), $exception->status);
        }

        self::signOut($request);

        return redirect('/giris')->with('mail_portal_status', $this->managers->usable($manager)->isNotEmpty()
            ? 'Şifreniz değişti. Yeni şifrenizle giriş yapın.'
            : 'Şifreniz değişti. Şimdi size gönderilen davet bağlantısını açıp daveti yeni şifrenizle kabul edin.');
    }

    // ── Which customer ──────────────────────────────────────────────────

    public function customers(Request $request): Response
    {
        return response()->view('mail-portal.customers', [
            'accesses' => $request->attributes->get('mailAccesses'),
            'current' => $request->session()->get(self::SESSION_SITE),
            'error' => $request->session()->get('mail_portal_error'),
        ]);
    }

    public function choose(Request $request): RedirectResponse
    {
        // The posted id only picks from the person's own access rows, read on this request.
        $access = $request->attributes->get('mailAccesses')->firstWhere('site_id', $this->text($request, 'customer'));
        if (! $access instanceof MailManagerAccess) {
            return redirect('/musteri')->with('mail_portal_error', 'Bu müşteriye erişiminiz yok.');
        }
        $request->session()->put(self::SESSION_SITE, (string) $access->site_id);

        return redirect('/kutular');
    }

    // ── Session ─────────────────────────────────────────────────────────

    public static function signOut(Request $request): void
    {
        Auth::guard('mail')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function signIn(Request $request, MailManager $manager, ?string $siteId = null): void
    {
        // Nothing of an earlier visitor survives, and the id known before sign-in is dead.
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Auth::guard('mail')->login($manager);
        $request->session()->put(self::SESSION_STAMP, $manager->sessionStamp());
        if ($this->managers->usesMailbox((string) $manager->email)) {
            $request->session()->put(self::SESSION_MAILBOX, $this->mailboxStamp->current((string) $manager->email, fresh: true));
        }
        if ($siteId !== null) {
            $request->session()->put(self::SESSION_SITE, $siteId);
        }
        $manager->forceFill(['last_login_at' => now()])->save();
        Cache::put($this->knownKey($request, (string) $manager->email), true, now()->addDays(self::KNOWN_DAYS));
    }

    // ── Throttle ────────────────────────────────────────────────────────

    /**
     * Counts this attempt first, so parallel guesses cannot slip under the limit.
     *
     * The third ceiling is per account, against guesses from many networks. It holds back only
     * networks nobody signed in to this account from lately, so it cannot be used to keep the
     * owner out. An address without an account is counted alike.
     */
    private function blocked(Request $request, string $email): bool
    {
        $person = RateLimiter::hit($this->personKey($request, $email), 300) > 5;
        $address = RateLimiter::hit('mail-portal:login-ip:'.MailPortal::network($request), 600) > 30;
        if ($person || $address) {
            return true;
        }

        return ! $this->isKnown($request, $email)
            && RateLimiter::hit($this->accountKey($email), 3600) > self::ACCOUNT_ATTEMPTS;
    }

    /**
     * Only failures count. An owner's own sign-ins must not use up the account's ceiling either:
     * it would then close sooner than for an address without an account, and tell the two apart.
     */
    private function succeeded(Request $request, string $email): void
    {
        RateLimiter::clear($this->personKey($request, $email));
        if (! $this->isKnown($request, $email)) {
            RateLimiter::decrement($this->accountKey($email), 3600);
        }
    }

    private function isKnown(Request $request, string $email): bool
    {
        return Cache::has($this->knownKey($request, $email));
    }

    /**
     * Whether the invited person already has a password, here or on the mailbox.
     */
    private function hasPassword(MailManagerAccess $access): bool
    {
        return $access->manager->password !== null || $this->managers->usesMailbox((string) $access->manager->email);
    }

    private function accountKey(string $email): string
    {
        return 'mail-portal:login-account:'.hash('sha256', $email);
    }

    private function knownKey(Request $request, string $email): string
    {
        return 'mail-portal:known:'.hash('sha256', $email.'|'.MailPortal::network($request));
    }

    private function personKey(Request $request, string $email): string
    {
        return 'mail-portal:login:'.hash('sha256', $email.'|'.MailPortal::network($request));
    }

    // ── Pages ───────────────────────────────────────────────────────────

    private function loginPage(string $email = '', ?string $error = null, int $status = 200): Response
    {
        return response()->view('mail-portal.login', [
            'email' => $email,
            'error' => $error ?? session('mail_portal_error'),
            'status' => session('mail_portal_status'),
        ], $status);
    }

    private function invitePage(MailManagerAccess $access, ?string $error = null, int $status = 200): Response
    {
        return response()->view('mail-portal.invite', [
            'customer' => (string) $access->site->name,
            'email' => (string) $access->manager->email,
            'known' => $this->hasPassword($access),
            'mailbox' => $this->managers->usesMailbox((string) $access->manager->email),
            'error' => $error ?? session('mail_portal_error'),
        ], $status);
    }

    private function forgotPage(string $email = '', ?string $error = null, int $status = 200): Response
    {
        return response()->view('mail-portal.forgot', ['email' => $email, 'error' => $error ?? session('mail_portal_error')], $status);
    }

    private function resetPage(MailManager $manager, ?string $error = null, int $status = 200): Response
    {
        return response()->view('mail-portal.reset', ['email' => (string) $manager->email, 'error' => $error ?? session('mail_portal_error')], $status);
    }

    private function unusable(string $kind): Response
    {
        return response()->view('mail-portal.message', $kind === 'invite' ? [
            'title' => 'Bu davet artık kullanılamıyor',
            'text' => 'Davet bir kez kullanılır ve '.MailManagers::INVITE_DAYS.' gün geçerlidir. Daveti daha önce kabul ettiyseniz giriş yapın, etmediyseniz support@codron.co adresinden yeni davet isteyin.',
            'link' => ['url' => '/giris', 'label' => 'Giriş yap'],
        ] : [
            'title' => 'Bu bağlantı artık kullanılamıyor',
            'text' => 'Bağlantı bir kez kullanılır ve 1 saat geçerlidir. Yeni bir bağlantı isteyebilirsiniz.',
            'link' => ['url' => '/sifremi-unuttum', 'label' => 'Yeni bağlantı iste'],
        ], 410);
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}
