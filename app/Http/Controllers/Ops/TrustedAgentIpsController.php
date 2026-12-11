<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Jobs\DispatchTrustedIpsPushJob;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\TrustedAgentIpSetting;
use App\Services\TrustedIps\SiteTrustedIpsAgent;
use App\Services\TrustedIps\TrustedAgentIpList;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Platform-wide trusted agent IP list (Turnstile skip for the operator's own
 * agents). Super Admin edits it; saving pushes it to every live site in the
 * background. JSON answers serve the MCP tools get/set/sync_trusted_agent_ips.
 */
class TrustedAgentIpsController extends Controller
{
    public function edit(Request $request): View|JsonResponse
    {
        // The list says which networks skip bot protection: operators only.
        $this->authorize('ops.write');

        $setting = TrustedAgentIpSetting::current();

        if ($request->wantsJson()) {
            return response()->json(['ok' => true] + $this->state($setting));
        }

        return view('ops.trusted-ips.edit', [
            'setting' => $setting,
            'listText' => TrustedAgentIpList::toText($setting->entryList()),
            'summary' => TrustedAgentIpState::summary($setting),
            'canWrite' => $request->user()?->can('ops.write') ?? false,
            'canEdit' => $request->user()?->can('ops.danger') ?? false,
        ]);
    }

    public function update(Request $request): RedirectResponse|JsonResponse
    {
        // The list lifts bot protection for its addresses on every site.
        $this->authorize('ops.danger');

        if ($request->has('ips')) {
            $raw = $request->input('ips');
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['ips' => __('trusted_ips.errors.invalid_entry', ['line' => 1])]);
            }
            $entries = TrustedAgentIpList::normalize($raw, 'ips');
        } else {
            $validated = $request->validate(['list' => ['nullable', 'string', 'max:20000']]);
            $entries = TrustedAgentIpList::normalize(TrustedAgentIpList::parseText((string) ($validated['list'] ?? '')), 'list');
        }

        $setting = TrustedAgentIpSetting::saveEntries($entries, $request->user()?->id, function (TrustedAgentIpSetting $setting, ?array $before) use ($request, $entries): void {
            AuditLog::query()->create([
                'actor_user_id' => $request->user()?->id,
                'action' => 'trusted_ips.updated',
                'subject_type' => TrustedAgentIpSetting::class,
                'subject_id' => $setting->id,
                'before' => ['entries' => $before],
                'after' => ['entries' => $entries],
                'ip' => $request->ip(),
            ]);
        });

        DispatchTrustedIpsPushJob::dispatch();

        $sites = Site::query()->whereIn('status', TrustedAgentIpState::liveStatuses())->whereNotNull('agent_secret_encrypted')->count();
        $message = __('trusted_ips.flash.saved', ['count' => $sites]);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'message' => $message, 'queued_sites' => $sites] + $this->state($setting->refresh()));
        }

        return redirect()->route('ops.trusted-ips.edit')->with('status', $message);
    }

    /**
     * Re-push: one site synchronously (`site` slug or id), or every live site queued.
     */
    public function push(Request $request, SiteTrustedIpsAgent $agent): RedirectResponse|JsonResponse
    {
        $this->authorize('ops.write');

        $validated = $request->validate(['site' => ['nullable', 'string', 'max:255']]);
        $setting = TrustedAgentIpSetting::current();
        if (! $setting->exists) {
            throw ValidationException::withMessages(['site' => __('trusted_ips.errors.not_set')]);
        }

        $slug = trim((string) ($validated['site'] ?? ''));
        if ($slug !== '') {
            $site = Site::query()->where('slug', strtolower($slug))->orWhere('id', $slug)->firstOrFail();
            $ok = $agent->push($site, ignoreCapability: true);
            if ($ok === null) {
                $message = __('trusted_ips.flash.site_busy', ['site' => $site->slug]);
                if ($request->wantsJson()) {
                    return response()->json(['ok' => false, 'type' => 'error', 'error' => 'push_in_progress', 'message' => $message], 409);
                }

                return redirect()->back(fallback: route('ops.sites.show', $site))->with('error', $message);
            }
            $site->refresh();

            $this->audit($request, 'trusted_ips.push_site', $site->id, [
                'site' => $site->slug,
                'ok' => $ok,
                'error' => $site->getAttribute('trusted_ips_push_error'),
            ]);

            $message = $ok
                ? __('trusted_ips.flash.site_pushed', ['site' => $site->slug])
                : __('trusted_ips.flash.site_failed', ['site' => $site->slug, 'error' => (string) $site->getAttribute('trusted_ips_push_error')]);

            if ($request->wantsJson()) {
                return response()->json([
                    'ok' => $ok,
                    'type' => $ok ? 'status' : 'error',
                    'message' => $message,
                    'site_state' => TrustedAgentIpState::siteDetail($site, $setting),
                ], $ok ? 200 : 502);
            }

            return redirect()->back(fallback: route('ops.sites.show', $site))->with($ok ? 'status' : 'error', $message);
        }

        DispatchTrustedIpsPushJob::dispatch();
        $this->audit($request, 'trusted_ips.push_all', $setting->id, ['count' => count($setting->ips())]);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'message' => __('trusted_ips.flash.push_queued')] + $this->state($setting));
        }

        return redirect()->route('ops.trusted-ips.edit')->with('status', __('trusted_ips.flash.push_queued'));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(TrustedAgentIpSetting $setting): array
    {
        $time = static fn (mixed $value): ?string => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : null;

        return [
            'configured' => $setting->exists,
            'entries' => $setting->entryList(),
            'count' => count($setting->ips()),
            'updated_at' => $setting->exists ? $time($setting->updated_at) : null,
            'updated_by' => $setting->exists ? $setting->updatedBy?->email : null,
            'last_pushed_at' => $time($setting->last_pushed_at),
            'limits' => [
                'max_entries' => TrustedAgentIpList::MAX_ENTRIES,
                'min_prefix_v4' => TrustedAgentIpList::MIN_PREFIX_V4,
                'min_prefix_v6' => TrustedAgentIpList::MIN_PREFIX_V6,
            ],
            'sites' => TrustedAgentIpState::summary($setting),
        ];
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $action, string|int $subjectId, array $after): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'subject_type' => str_starts_with($action, 'trusted_ips.push_site') ? Site::class : TrustedAgentIpSetting::class,
            'subject_id' => (string) $subjectId,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }
}
