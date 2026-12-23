<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SearchConsoleSetting;
use App\Services\SearchConsole\GoogleOAuth;
use App\Services\SearchConsole\GoogleOAuthException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Plane's Google Search Console connection (docs/modules/search-console.md). */
class SearchConsoleSettingsController extends Controller
{
    private const STATE_KEY = 'search_console_oauth';

    private const STATE_SECONDS = 600;

    public function __construct(private readonly GoogleOAuth $oauth) {}

    public function edit(Request $request): View
    {
        return view('ops.search-console.edit', [
            'settings' => SearchConsoleSetting::current(),
            'canWrite' => $request->user()?->can('ops.write') ?? false,
            'canEdit' => $request->user()?->can('ops.danger') ?? false,
            'redirectUri' => GoogleOAuth::redirectUri(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        // This account reads the search data of every customer.
        $this->authorize('ops.danger');

        $validated = $request->validate([
            'client_id' => ['nullable', 'string', 'max:255', 'regex:/\A[A-Za-z0-9._-]+\z/'],
            'client_secret' => ['nullable', 'string', 'max:255', 'regex:/\A[\x21-\x7E]+\z/'],
        ], [], [
            'client_id' => __('search_console.fields.client_id'),
            'client_secret' => __('search_console.fields.client_secret'),
        ]);

        $settings = SearchConsoleSetting::current();
        $before = $settings->auditSnapshot();
        $clientId = ($validated['client_id'] ?? null) ?: null;

        // A refresh token only works with the client it was given to.
        $dropped = $settings->client_id !== $clientId && $settings->hasConnection();
        if ($dropped) {
            $settings->clearConnection();
        }
        $settings->client_id = $clientId;

        // Blank keeps the stored secret; it is never echoed back.
        if (filled($validated['client_secret'] ?? null)) {
            $settings->client_secret = $validated['client_secret'];
            if (in_array($settings->last_error, ['invalid_client', 'unauthorized_client'], true)) {
                $settings->forceFill(['broken_at' => null, 'last_error' => null, 'last_error_at' => null]);
            }
        }
        $settings->save();

        $this->audit($request, 'search_console.settings_updated', $settings, $before);

        return $this->back('status', $dropped ? 'saved_reconnect' : 'saved');
    }

    public function connect(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');

        if (! SearchConsoleSetting::current()->isConfigured()) {
            return $this->back('error', 'not_configured');
        }

        $state = Str::random(48);
        $request->session()->put(self::STATE_KEY, [
            'state' => $state,
            'user' => $request->user()?->getAuthIdentifier(),
            'expires' => now()->addSeconds(self::STATE_SECONDS)->getTimestamp(),
        ]);

        return redirect()->away($this->oauth->authorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');

        // Pulled, so a state works once, also when the answer is wrong.
        $expected = $request->session()->pull(self::STATE_KEY);
        $state = $request->query('state');
        if (! is_array($expected) || ! is_string($state)
            || ! hash_equals((string) $expected['state'], $state)
            || $expected['user'] !== $request->user()?->getAuthIdentifier()
            || $expected['expires'] < now()->getTimestamp()) {
            return $this->back('error', 'state_mismatch');
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->back('error', 'denied');
        }

        $before = SearchConsoleSetting::current()->auditSnapshot();
        try {
            $settings = $this->oauth->connect($code);
        } catch (GoogleOAuthException $exception) {
            $this->audit($request, 'search_console.connect_failed', SearchConsoleSetting::current(), $before, ['error' => $exception->getMessage()]);

            return redirect()->route('ops.search-console.edit')->with('error', self::errorText($exception->getMessage()));
        }
        $this->audit($request, 'search_console.connected', $settings, $before);

        return $this->back('status', 'connected');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');

        $before = SearchConsoleSetting::current()->auditSnapshot();
        $this->oauth->disconnect();
        $this->audit($request, 'search_console.disconnected', SearchConsoleSetting::current(), $before);

        return $this->back('status', 'disconnected');
    }

    /** Text of a stored or thrown error code. */
    public static function errorText(string $code): string
    {
        $key = 'search_console.errors.'.$code;
        $text = __($key);

        return is_string($text) && $text !== $key ? $text : (string) __('search_console.errors.other', ['code' => $code]);
    }

    private function back(string $level, string $flash): RedirectResponse
    {
        return redirect()->route('ops.search-console.edit')->with($level, __('search_console.flash.'.$flash));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $extra
     */
    private function audit(Request $request, string $action, SearchConsoleSetting $settings, array $before, array $extra = []): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'subject_type' => SearchConsoleSetting::class,
            'subject_id' => $settings->id,
            'before' => $before,
            'after' => $extra + $settings->auditSnapshot(),
            'ip' => $request->ip(),
        ]);
    }
}
