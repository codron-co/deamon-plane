<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\InstagramLiveConnection;
use App\Models\InstagramLiveSetting;
use App\Models\Site;
use App\Services\InstagramLive\FacebookGraph;
use App\Services\InstagramLive\InstagramLive;
use App\Support\PublicAppUrl;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Meta app of the live check and the sites that may use it (docs/modules/instagram-live.md). */
class InstagramLiveController extends Controller
{
    public function edit(Request $request): View|JsonResponse
    {
        $settings = InstagramLiveSetting::current();
        $connections = InstagramLiveConnection::query()->with('site')->whereHas('site')
            ->where(fn ($query) => $query->whereNotNull('allowed_at')->orWhere('state', '!=', InstagramLiveConnection::NONE))
            ->get()->sortBy('site.name')->values();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'app_id' => $settings->app_id,
                'configured' => $settings->isReady(),
                'open_to_all' => $settings->open_to_all,
                'sites' => $connections->map(static fn (InstagramLiveConnection $connection): array => [
                    'slug' => $connection->site?->slug,
                    'name' => $connection->site?->name,
                    'allowed' => $connection->allowed_at !== null,
                    'connection' => $connection->state,
                    'username' => $connection->username,
                    'connected_at' => $connection->connected_at?->toIso8601String(),
                    'lost_at' => $connection->lost_at?->toIso8601String(),
                    'lost_reason' => $connection->lost_reason,
                ])->all(),
            ]);
        }

        $base = PublicAppUrl::forAgents();

        return view('ops.instagram-live.edit', [
            'settings' => $settings,
            'connections' => $connections,
            'choices' => Site::query()->whereNotIn('id', $connections->whereNotNull('allowed_at')->pluck('site_id'))->orderBy('name')->get(['id', 'name']),
            'canEdit' => $request->user()?->can('ops.danger') ?? false,
            'addresses' => [
                'redirect' => FacebookGraph::redirectUri(),
                'deauthorize' => $base.'/webhooks/instagram-live/deauthorize',
                'deletion' => $base.'/webhooks/instagram-live/data-deletion',
                'privacy' => $base.'/instagram/gizlilik',
                'terms' => $base.'/instagram/kosullar',
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');
        $data = $request->validate([
            'app_id' => ['nullable', 'string', 'max:64', 'regex:/\A[0-9]+\z/'],
            'app_secret' => ['nullable', 'string', 'max:255', 'regex:/\A[0-9A-Za-z]+\z/'],
            'open_to_all' => ['required', 'boolean'],
        ], ['regex' => __('ops.invalid_format')], (array) __('instagram_live.fields'));

        $settings = InstagramLiveSetting::current();
        $before = self::snapshot($settings);
        $settings->fill(['app_id' => $data['app_id'] ?? null, 'open_to_all' => (bool) $data['open_to_all']]);
        // An empty secret keeps the saved one; it is never shown again.
        if (filled($data['app_secret'] ?? null)) {
            $settings->app_secret = $data['app_secret'];
        }
        $settings->save();
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'instagram_live.settings_updated',
            'subject_type' => InstagramLiveSetting::class,
            'subject_id' => '1',
            'before' => $before,
            'after' => self::snapshot($settings),
            'ip' => $request->ip(),
        ]);

        return redirect()->route('ops.instagram-live.edit')->with('status', __('instagram_live.flash.saved'));
    }

    /** Gives a site the permission to connect or takes it back, connection included. */
    public function site(Request $request, InstagramLive $live): RedirectResponse
    {
        $this->authorize('ops.danger');
        $data = $request->validate(['site' => ['required', 'string', 'max:64'], 'allowed' => ['required', 'boolean']], [], (array) __('instagram_live.fields'));
        $site = Site::query()->where('id', $data['site'])->orWhere('slug', $data['site'])->first()
            ?? throw ValidationException::withMessages(['site' => __('instagram_live.errors.site')]);
        $allowed = (bool) $data['allowed'];

        if (! $allowed) {
            $live->disconnect($site);
        }
        $connection = InstagramLiveConnection::forSite($site);
        $connection->forceFill(['allowed_at' => $allowed ? ($connection->allowed_at ?? now()) : null])->save();
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $allowed ? 'instagram_live.site_allowed' : 'instagram_live.site_removed',
            'before' => null,
            'after' => ['allowed' => $allowed],
            'ip' => $request->ip(),
        ]);

        return redirect()->route('ops.instagram-live.edit')->with('status', __('instagram_live.flash.'.($allowed ? 'allowed' : 'removed'), ['site' => $site->name]));
    }

    /** @return array{app_id: ?string, has_app_secret: bool, open_to_all: bool} */
    private static function snapshot(InstagramLiveSetting $settings): array
    {
        return ['app_id' => $settings->app_id, 'has_app_secret' => $settings->hasAppSecret(), 'open_to_all' => $settings->open_to_all];
    }
}
