<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Agent\SiteAgentPassAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Agent passes for a site (MCP issue_agent_pass / list_agent_passes / revoke_agent_pass).
 * JSON only, never a redirect: the issued url holds a one-time secret and must not
 * land in a session flash, a log or an audit row. Audit rows carry site, ttl,
 * label and pass id.
 */
class SiteAgentPassController extends Controller
{
    public function index(Request $request, Site $site, SiteAgentPassAgent $agent): JsonResponse
    {
        $this->authorize('view', $site);

        $result = $agent->list($site);
        if (! $result['ok']) {
            return $this->failed((string) $result['error']);
        }

        return response()->json(['ok' => true, 'passes' => $result['passes']]);
    }

    public function issue(Request $request, Site $site, SiteAgentPassAgent $agent): JsonResponse
    {
        $this->authorize('update', $site);

        $validated = $request->validate([
            'ttl_minutes' => ['nullable', 'integer', 'min:'.SiteAgentPassAgent::TTL_MIN, 'max:'.SiteAgentPassAgent::TTL_MAX],
            'label' => ['nullable', 'string', 'max:64'],
        ]);
        $ttl = (int) ($validated['ttl_minutes'] ?? SiteAgentPassAgent::TTL_DEFAULT);
        $label = trim((string) ($validated['label'] ?? '')) ?: null;

        $result = $agent->issue($site, $ttl, $label);
        if (! $result['ok'] || $result['pass'] === null) {
            return $this->failed((string) $result['error']);
        }

        $pass = $result['pass'];
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'site.agent_pass.issued',
            'after' => ['site' => $site->slug, 'ttl_minutes' => $ttl, 'label' => $label, 'pass_id' => $pass['id'], 'expires_at' => $pass['expires_at']],
            'ip' => $request->ip(),
        ]);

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
        $message = $error === 'cms_too_old'
            ? 'This site runs a CMS without agent passes (cms_too_old); deploy a newer CMS first.'
            : 'The site did not answer: '.$error;

        return response()->json(['ok' => false, 'type' => 'error', 'error' => $error, 'message' => $message], 502);
    }
}
