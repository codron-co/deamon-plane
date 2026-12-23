<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\InstagramLive\FacebookGraph;
use App\Services\InstagramLive\InstagramLive;
use App\Services\InstagramLive\InstagramLiveException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Crypt;

/**
 * Facebook Login for the live check, opened by the admin of a CMS site (no Plane login). Trust comes from the
 * one-time link the signing site got and from the state bound to this browser session. The person always
 * picks the account on a page that names the site, so a passed-on link cannot connect them unseen.
 */
class InstagramLiveLoginController extends Controller
{
    private const LOGIN = 'instagram_live_login';

    private const CHOICE = 'instagram_live_choice';

    private const MINUTES = 20;

    public function __construct(private readonly InstagramLive $live, private readonly FacebookGraph $graph) {}

    public function connect(Request $request, string $ticket): RedirectResponse|Response
    {
        $link = $this->live->redeem($ticket);
        if ($link === null) {
            return $this->errorPage($request, 403);
        }

        $state = bin2hex(random_bytes(20));
        $request->session()->put(self::LOGIN, [
            'hash' => self::hash($state),
            'site_id' => (string) $link['site']->id,
            'return' => $link['return'],
            'expires_at' => now()->addMinutes(self::MINUTES)->getTimestamp(),
        ]);

        return redirect()->away($this->graph->loginUrl($state));
    }

    public function callback(Request $request): RedirectResponse|Response
    {
        $login = $request->session()->pull(self::LOGIN);
        $state = $request->query('state');
        if (! is_array($login) || $login['expires_at'] < now()->getTimestamp() || ! is_string($state) || ! hash_equals($login['hash'], self::hash($state))) {
            return $this->errorPage($request, 400);
        }
        $code = $request->query('code');
        if ($request->filled('error') || ! is_string($code) || $code === '') {
            return $this->back($login['return'], 'denied');
        }

        try {
            $user = $this->graph->exchangeCode($code);
            if (! $this->graph->hasAllScopes($user['token'])) {
                return $this->back($login['return'], 'error', 'missing_permission');
            }
            $person = ['token' => $user['token'], 'expires_at' => $user['expires_at']?->toDateTimeString(), 'fb_user_id' => $this->graph->userId($user['token'])];
            $accounts = $this->graph->accounts($user['token']);
        } catch (InstagramLiveException $exception) {
            return $this->failed($login['return'], $exception);
        }
        if ($accounts === []) {
            return $this->back($login['return'], 'error', 'no_account');
        }

        // Tokens wait encrypted: a session row is plain text.
        $request->session()->put(self::CHOICE, Crypt::encrypt(['login' => $login, 'person' => $person, 'accounts' => $accounts]));

        return redirect()->route('instagram-live.select');
    }

    public function select(Request $request): Response
    {
        $choice = $this->choice($request);
        $site = $choice === null ? null : Site::query()->find($choice['login']['site_id']);
        if ($choice === null || ! $site instanceof Site) {
            return $this->errorPage($request, 400);
        }
        $this->speak($request);

        return response()->view('instagram-live.select', [
            'site' => $site,
            'cancelUrl' => self::returnUrl($choice['login']['return'], ['canli' => 'denied']),
            'accounts' => array_map(static fn (array $account): array => [
                'id' => $account['ig_user_id'], 'username' => $account['username'], 'page' => $account['page_name'],
            ], $choice['accounts']),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): RedirectResponse|Response
    {
        $choice = $this->choice($request);
        $site = $choice === null ? null : Site::query()->find($choice['login']['site_id']);
        if ($choice === null || ! $site instanceof Site) {
            return $this->errorPage($request, 400);
        }
        $this->speak($request);
        $picked = $request->input('account');
        $account = collect($choice['accounts'])->firstWhere('ig_user_id', is_string($picked) ? $picked : '');
        if ($account === null) {
            return redirect()->route('instagram-live.select')->withErrors(['account' => __('instagram_live.public.pick')]);
        }
        $request->session()->forget(self::CHOICE);

        try {
            $this->live->connect($site, $account, $choice['person']);
        } catch (InstagramLiveException $exception) {
            return $this->failed($choice['login']['return'], $exception);
        }
        $site->auditLogs()->create([
            'actor_user_id' => null,
            'action' => 'instagram_live.connected',
            'before' => null,
            'after' => ['username' => $account['username']],
            'ip' => $request->ip(),
        ]);

        return $this->back($choice['login']['return'], 'connected');
    }

    /** @return array{login: array<string, mixed>, person: array<string, mixed>, accounts: list<array<string, string>>}|null */
    private function choice(Request $request): ?array
    {
        $stored = $request->session()->get(self::CHOICE);
        $choice = is_string($stored) ? rescue(static fn (): mixed => Crypt::decrypt($stored), null, false) : null;
        if (! is_array($choice) || $choice['login']['expires_at'] < now()->getTimestamp()) {
            $request->session()->forget(self::CHOICE);

            return null;
        }

        return $choice;
    }

    private function failed(string $return, InstagramLiveException $exception): RedirectResponse
    {
        return $this->back($return, 'error', $exception->error === 'connection_lost' ? 'not_readable' : $exception->error);
    }

    private function back(string $return, string $result, ?string $reason = null): RedirectResponse
    {
        return redirect()->away(self::returnUrl($return, array_filter(['canli' => $result, 'reason' => $reason])));
    }

    /** @param  array<string, string>  $params */
    private static function returnUrl(string $return, array $params): string
    {
        $base = strtok($return, '#') ?: $return;

        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query($params);
    }

    private static function hash(string $state): string
    {
        return hash_hmac('sha256', $state, (string) config('app.key'));
    }

    /** Site admins and Meta's reviewers have no Plane account: their browser decides the language. */
    private function speak(Request $request): void
    {
        App::setLocale($request->getPreferredLanguage(['tr', 'en']) ?? 'tr');
    }

    private function errorPage(Request $request, int $status): Response
    {
        $this->speak($request);

        return response()->view('instagram-live.error', [], $status);
    }
}
