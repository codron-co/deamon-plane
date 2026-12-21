<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpSetting;
use App\Services\DeamonMcp\DeamonMcpConnections;
use App\Services\DeamonMcp\DeamonMcpOAuthServer;
use App\Services\DeamonMcp\DeamonMcpUrls;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Staff view of the Deamon MCP gateway: linked sites, revoke, and the settings
 * (public base URL, OpenAI domain verification tokens; Super Admin).
 */
class DeamonMcpController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('ops.write');

        $connections = DeamonMcpConnection::query()
            ->with(['site:id,name,slug,primary_domain', 'client:id,name,redirect_uris'])
            ->orderByRaw("case when status = 'active' then 0 else 1 end")
            ->latest()
            ->limit(200)
            ->get();

        $settings = DeamonMcpSetting::current();
        $tokenLines = collect($settings->challengeTokens())
            ->map(fn (string $token, string $key): string => $key.'='.$token)
            ->implode("\n");

        return view('ops.deamon-mcp.index', [
            'redirectLines' => implode("\n", $settings->extraRedirectUris()),
            'knownRedirects' => array_keys(DeamonMcpOAuthServer::KNOWN_REDIRECT_URIS),
            'connections' => $connections,
            'settings' => $settings,
            'tokenLines' => $tokenLines,
            'endpoint' => DeamonMcpUrls::resource(),
            'canEdit' => $request->user()?->can('ops.danger') ?? false,
        ]);
    }

    public function revoke(Request $request, string $connection, DeamonMcpConnections $connections): RedirectResponse
    {
        $this->authorize('ops.write');

        $row = DeamonMcpConnection::query()->findOrFail($connection);
        $connections->revoke($row, 'staff_revoked', $request->user(), $request->ip());

        return redirect()->route('ops.deamon-mcp.index')->with('status', __('deamon_mcp.connections.revoked'));
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');

        $validated = $request->validate([
            'public_base_url' => ['nullable', 'string', 'max:255'],
            'openai_challenge_tokens' => ['nullable', 'string', 'max:4000'],
            'extra_redirect_uris' => ['nullable', 'string', 'max:6000'],
        ]);

        $redirects = self::parseRedirectUris((string) ($validated['extra_redirect_uris'] ?? ''));
        if ($redirects === null) {
            return back()->withErrors(['extra_redirect_uris' => __('deamon_mcp.settings.invalid_redirects')])->withInput();
        }

        $base = trim((string) ($validated['public_base_url'] ?? ''));
        $normalized = null;
        if ($base !== '') {
            $normalized = DeamonMcpSetting::normalizeBaseUrl($base);
            if ($normalized === null) {
                return back()->withErrors(['public_base_url' => __('deamon_mcp.settings.invalid_base_url')])->withInput();
            }
        }

        $tokens = self::parseChallengeTokens((string) ($validated['openai_challenge_tokens'] ?? ''));
        if ($tokens === null) {
            return back()->withErrors(['openai_challenge_tokens' => __('deamon_mcp.settings.invalid_challenge')])->withInput();
        }

        $fields = ['public_base_url', 'openai_challenge_tokens', 'extra_redirect_uris'];
        $before = DeamonMcpSetting::current()->only($fields);
        $settings = DeamonMcpSetting::put([
            'public_base_url' => $normalized,
            'openai_challenge_tokens' => $tokens === [] ? null : $tokens,
            'extra_redirect_uris' => $redirects === [] ? null : $redirects,
        ]);

        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'deamon_mcp.settings_updated',
            'subject_type' => DeamonMcpSetting::class,
            'subject_id' => (string) $settings->id,
            'before' => $before,
            'after' => $settings->only($fields),
            'ip' => $request->ip(),
        ]);

        return redirect()->route('ops.deamon-mcp.index')->with('status', __('deamon_mcp.settings.saved'));
    }

    /**
     * One `key=token` per line (a bare token means `deamon`). Null when a line is malformed.
     *
     * @return array<string, string>|null
     */
    public static function parseChallengeTokens(string $text): ?array
    {
        $tokens = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            [$key, $token] = str_contains($line, '=')
                ? array_map('trim', explode('=', $line, 2))
                : [DeamonMcpSetting::CHALLENGE_KEY, $line];

            if (! self::validChallenge($key, $token)) {
                return null;
            }

            $tokens[$key] = $token;
        }

        return $tokens;
    }

    /**
     * Exact https redirect URIs, one per line (at most 20). Null when one is unusable.
     *
     * @return list<string>|null
     */
    public static function parseRedirectUris(string $text): ?array
    {
        $uris = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (! str_starts_with($line, 'https://') || ! DeamonMcpOAuthServer::isAcceptableRedirectUri($line) || DeamonMcpOAuthServer::isLoopbackRedirect($line)) {
                return null;
            }

            $uris[] = $line;
        }

        $uris = array_values(array_unique($uris));

        return count($uris) > 20 ? null : $uris;
    }

    public static function validChallenge(string $key, string $token): bool
    {
        return preg_match('/\A[a-z0-9_-]{1,32}\z/', $key) === 1
            && preg_match('/\A[\x21-\x7E]{1,255}\z/', $token) === 1;
    }
}
