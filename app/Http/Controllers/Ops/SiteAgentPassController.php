<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Agent\SiteAgentPassAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Agent passes for a site (MCP issue_agent_pass / list_agent_passes / revoke_agent_pass).
 * JSON only, never a redirect: the issued url holds a one-time secret and must not
 * land in a session flash, a log or an audit row. Audit rows carry site, ttl,
 * label and pass id.
 *
 * Issuing lifts bot protection for a browser, so it needs the same role as the
 * trusted IP list (Super Admin, `ops.danger`); the MCP token ability stays
 * `write` so the operator's agents can issue passes on their own. Listing needs
 * `ops.write`; revoking stays open to operators who may update the site.
 */
class SiteAgentPassController extends Controller
{
    public function index(Request $request, Site $site, SiteAgentPassAgent $agent): JsonResponse
    {
        $this->authorize('ops.write');
        $this->authorize('view', $site);

        $result = $agent->list($site);
        if (! $result['ok']) {
            return $this->failed((string) $result['error']);
        }

        return response()->json(['ok' => true, 'passes' => $result['passes']]);
    }

    public function issue(Request $request, Site $site, SiteAgentPassAgent $agent): JsonResponse
    {
        $this->authorize('ops.danger');
        $this->authorize('update', $site);

        $validated = $request->validate([
            'ttl_minutes' => ['nullable', 'integer', 'min:'.SiteAgentPassAgent::TTL_MIN, 'max:'.SiteAgentPassAgent::TTL_MAX],
            'label' => ['nullable', 'string', 'max:64'],
        ]);
        $ttl = (int) ($validated['ttl_minutes'] ?? SiteAgentPassAgent::TTL_DEFAULT);
        $label = trim((string) ($validated['label'] ?? '')) ?: null;

        $existing = $agent->list($site);
        if (! $existing['ok']) {
            return $this->failed((string) $existing['error']);
        }

        if (SiteAgentPassAgent::activeCount($existing['passes']) >= SiteAgentPassAgent::MAX_ACTIVE) {
            return response()->json([
                'ok' => false,
                'type' => 'error',
                'error' => 'too_many_active_passes',
                'message' => 'The site already has '.SiteAgentPassAgent::MAX_ACTIVE.' active agent passes; revoke one (list_agent_passes, revoke_agent_pass) first.',
            ], 409);
        }

        // Written before the CMS call, so an issued pass is never without a trace.
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'site.agent_pass.requested',
            'after' => ['site' => $site->slug, 'ttl_minutes' => $ttl, 'label' => $label],
            'ip' => $request->ip(),
        ]);

        $result = $agent->issue($site, $ttl, $label);
        if (! $result['ok'] || $result['pass'] === null) {
            return $this->failed((string) $result['error']);
        }

        $pass = $result['pass'];

        try {
            $site->auditLogs()->create([
                'actor_user_id' => $request->user()?->id,
                'action' => 'site.agent_pass.issued',
                'after' => ['site' => $site->slug, 'ttl_minutes' => $ttl, 'label' => $label, 'pass_id' => $pass['id'], 'expires_at' => $pass['expires_at']],
                'ip' => $request->ip(),
            ]);
        } catch (Throwable $e) {
            // No audit row, no pass: end it on the site and hand nothing out.
            if ($pass['id'] !== null) {
                $agent->revoke($site, ['id' => $pass['id']]);
            }
            Log::warning('agent_pass.audit_failed', ['site' => $site->slug, 'pass_id' => $pass['id'], 'exception' => $e::class]);

            return response()->json(['ok' => false, 'type' => 'error', 'error' => 'audit_failed', 'message' => 'The pass could not be audited and was revoked; try again.'], 500);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Open the url once, in the browser that will do the work. The link is single use and expires at link_expires_at; the session ends at expires_at (counted from issuance, not from opening the link).',
            'pass' => $pass,
        ]);
    }

    public function revoke(Request $request, Site $site, SiteAgentPassAgent $agent): JsonResponse
    {
        $this->authorize('update', $site);

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:128'],
            'all' => ['nullable', 'boolean'],
        ]);
        $id = trim((string) ($validated['id'] ?? ''));
        $all = (bool) ($validated['all'] ?? false);
        if (($id === '') === ! $all) {
            throw ValidationException::withMessages(['id' => 'Give either `id` or `all: true`.']);
        }

        $result = $agent->revoke($site, $all ? ['all' => true] : ['id' => $id]);
        if (! $result['ok']) {
            return $this->failed((string) $result['error']);
        }

        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'site.agent_pass.revoked',
            'after' => ['site' => $site->slug, 'pass_id' => $all ? null : $id, 'all' => $all, 'revoked' => $result['revoked']],
            'ip' => $request->ip(),
        ]);

        return response()->json(['ok' => true, 'message' => $all ? 'Every agent pass of the site was revoked.' : 'Agent pass revoked.', 'revoked' => $result['revoked']]);
    }

    private function failed(string $error): JsonResponse
    {
        $message = match ($error) {
            'cms_too_old' => 'This site runs a CMS without agent passes (cms_too_old); deploy a newer CMS first.',
            'invalid_pass_url' => 'The site answered with a pass link outside its own domains (invalid_pass_url); the pass was revoked and no link is returned.',
            default => 'The site did not answer: '.$error,
        };

        return response()->json(['ok' => false, 'type' => 'error', 'error' => $error, 'message' => $message], 502);
    }
}
