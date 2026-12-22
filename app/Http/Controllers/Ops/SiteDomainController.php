<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\StoreSiteDomainRequest;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\Sites\SiteDomainRedirect;
use App\Services\Sites\SiteDomainSync;
use App\Services\Sites\SiteLanding;
use App\Services\Sites\SitePrimaryDomain;
use App\Services\Sites\SiteProvisionException;
use App\Services\Turnstile\SiteTurnstileSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SiteDomainController extends Controller
{
    public function store(
        StoreSiteDomainRequest $request,
        Site $site,
        SiteDomainSync $sync,
        SiteLanding $landing,
    ): RedirectResponse|JsonResponse {
        $host = (string) $request->validated('domain');
        $outcome = SiteLanding::BIND_NO_APP;

        try {
            $sync->addAlias($site, $host);
            $site->refresh();
            $landing->applyAliasDns($site);
            $outcome = $landing->bindAndRedeploy($site, $request->user(), $request->ip());
        } catch (SiteProvisionException $exception) {
            return $this->failed($request, $site, $exception->getMessage(), $exception->getCode());
        }

        $site->refresh();
        // Bot koruması widget'ı yeni alan adını da kapsasın.
        app(SiteTurnstileSync::class)->queue($site);
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'site.domain_added',
            'after' => [
                'domain' => $host,
                'hosts' => $site->operatorHosts(),
                'redeploy' => $outcome,
            ],
            'ip' => $request->ip(),
        ]);

        $message = __('sites.flash.domain_added').SiteLanding::bindFlashSuffix($outcome);

        // A host on another apex got its own Cloudflare zone; hand the NS to the customer.
        $row = $site->domains()->where('domain', $host)->first();
        if ($row !== null && $row->zonePending()) {
            $ns = is_array($row->cloudflare_nameservers) ? $row->cloudflare_nameservers : [];
            $message .= ' '.__('sites.flash.domain_zone_pending', [
                'host' => $host,
                'ns' => implode(', ', array_filter($ns, is_string(...))),
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'type' => 'status',
                'hosts' => $site->operatorHosts(),
                'redeploy' => $outcome,
            ]);
        }

        return redirect()
            ->route('ops.sites.show', $site)
            ->with('status', $message);
    }

    public function destroy(
        Request $request,
        Site $site,
        SiteDomain $domain,
        SiteDomainSync $sync,
        SiteLanding $landing,
    ): RedirectResponse|JsonResponse {
        $this->authorize('update', $site);

        $host = (string) $domain->domain;
        $hostsBefore = $site->operatorHosts();

        try {
            $removed = $sync->removeAlias($site, $host);
        } catch (ValidationException $exception) {
            return $this->failed($request, $site, (string) collect($exception->errors())->flatten()->first(), 422);
        }

        $site->refresh();
        $dnsError = $landing->releaseHostDns($site, $removed);

        $outcome = SiteLanding::BIND_NO_APP;
        $bindError = null;
        try {
            $outcome = $landing->bindAndRedeploy($site, $request->user(), $request->ip());
        } catch (SiteProvisionException $exception) {
            $bindError = $exception->getMessage();
        }

        app(SiteTurnstileSync::class)->queue($site);

        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'site.domain_removed',
            'before' => ['hosts' => $hostsBefore],
            'after' => [
                'removed' => $removed,
                'hosts' => $site->operatorHosts(),
                'redeploy' => $outcome,
                'dns_error' => $dnsError,
                'coolify_error' => $bindError,
            ],
            'ip' => $request->ip(),
        ]);

        $message = __('sites.flash.domain_removed', ['host' => $host]).SiteLanding::bindFlashSuffix($outcome);
        $problem = $bindError ?? $dnsError;

        if ($problem !== null) {
            $message .= ' '.__('sites.flash.domain_removed_partial', ['reason' => $problem]);

            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => true,
                    'message' => $message,
                    'type' => 'warning',
                    'hosts' => $site->operatorHosts(),
                ]);
            }

            return redirect()->route('ops.sites.show', $site)->with('warning', $message);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'type' => 'status',
                'hosts' => $site->operatorHosts(),
                'redeploy' => $outcome,
            ]);
        }

        return redirect()->route('ops.sites.show', $site)->with('status', $message);
    }

    public function promote(
        Request $request,
        Site $site,
        SiteDomain $domain,
        SitePrimaryDomain $primary,
    ): RedirectResponse|JsonResponse {
        $this->authorize('update', $site);

        $host = (string) $domain->domain;

        try {
            $result = $primary->promote($site, $host, $request->user(), $request->ip());
        } catch (ValidationException $exception) {
            return $this->failed($request, $site, (string) collect($exception->errors())->flatten()->first(), 422);
        }

        $message = __('sites.flash.domain_promoted', ['host' => $host, 'previous' => $result['previous']])
            .SiteLanding::bindFlashSuffix($result['outcome']);

        if ($result['error'] !== null) {
            $message .= ' '.__('sites.flash.domain_promote_partial', ['reason' => $result['error']]);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true, 'message' => $message, 'type' => 'warning', 'redeploy' => $result['outcome']]);
            }

            return redirect()->route('ops.sites.show', $site)->with('warning', $message);
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message, 'type' => 'status', 'redeploy' => $result['outcome']]);
        }

        return redirect()->route('ops.sites.show', $site)->with('status', $message);
    }

    /**
     * "Birincile yönlendir (301)" for one extra host. Rewrites the Docker Image labels and
     * redeploys (paced) when the setting changes; a repeat of the current value is a no-op.
     */
    public function redirect(
        Request $request,
        Site $site,
        SiteDomain $domain,
        SiteDomainRedirect $redirects,
    ): RedirectResponse|JsonResponse {
        $this->authorize('update', $site);
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $host = (string) $domain->domain;

        try {
            $result = $redirects->set($site, $domain, $enabled, $request->user(), $request->ip());
        } catch (ValidationException $exception) {
            return $this->failed($request, $site, (string) collect($exception->errors())->flatten()->first(), 422);
        }

        $message = $result['changed']
            ? __($enabled ? 'sites.flash.domain_redirect_on' : 'sites.flash.domain_redirect_off', ['host' => $host])
                .SiteLanding::bindFlashSuffix($result['outcome'])
            : __('sites.flash.domain_redirect_unchanged', ['host' => $host]);
        $type = 'status';
        if ($result['error'] !== null) {
            $message .= ' '.__('sites.flash.domain_redirect_partial', ['reason' => $result['error']]);
            $type = 'warning';
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'type' => $type,
                'domain' => $host,
                'redirect_to_primary' => $result['enabled'],
                'effective' => $result['effective'],
                'reason' => $result['reason'],
                'twin_redirected' => $result['twin_redirected'],
                'changed' => $result['changed'],
                'redeploy' => $result['outcome'],
            ]);
        }

        return redirect()->route('ops.sites.show', $site)->with($type, $message);
    }

    private function failed(Request $request, Site $site, string $message, int $status = 422): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            $http = $status >= 400 && $status < 600 ? $status : 422;

            return response()->json([
                'ok' => false,
                'message' => $message,
                'type' => 'error',
            ], $http);
        }

        return redirect()
            ->route('ops.sites.show', $site)
            ->with('error', $message);
    }
}
