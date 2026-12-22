<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\Cloudflare\CloudflareHostname;
use Illuminate\Validation\ValidationException;

/**
 * "Birincile yönlendir (301)" per extra host. The flag lives on site_domains; the 301
 * itself is a Traefik redirect router in the Docker Image labels (DockerImageLabels),
 * so a change rewrites the labels and redeploys the app (labels only apply to a new
 * container). Paced through the waiting-deploy queue like every domain change.
 */
class SiteDomainRedirect
{
    public function __construct(private readonly SiteLanding $landing) {}

    /**
     * @return array{changed: bool, enabled: bool, effective: bool, reason: ?string, twin_redirected: bool, outcome: string, error: ?string}
     *
     * @throws ValidationException when the host is the primary or the temporary preview
     */
    public function set(Site $site, SiteDomain $domain, bool $enabled, ?User $actor, ?string $ip): array
    {
        $host = CloudflareHostname::host((string) $domain->domain);
        if ($domain->is_temporary || $host === CloudflareHostname::normalize((string) $site->primary_domain)) {
            throw ValidationException::withMessages([
                'domain' => __('sites.form.domain_redirect_invalid'),
            ]);
        }

        $before = $domain->redirectsToPrimary();
        if ($before === $enabled) {
            return ['changed' => false, 'enabled' => $enabled, ...self::state($site, $host), 'outcome' => SiteLanding::BIND_NO_APP, 'error' => null];
        }

        $domain->redirect_to_primary = $enabled;
        $domain->save();
        $site->unsetRelation('domains');

        $outcome = SiteLanding::BIND_NO_APP;
        $error = null;
        try {
            $outcome = $this->landing->bindAndRedeploy($site, $actor, $ip);
        } catch (SiteProvisionException $exception) {
            $error = $exception->getMessage();
        }

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'site.domain_redirect_updated',
            'before' => ['domain' => $host, 'redirect_to_primary' => $before],
            'after' => [
                'domain' => $host,
                'redirect_to_primary' => $enabled,
                'redirect_hosts' => $site->primaryRedirectHosts(),
                'redeploy' => $outcome,
                'coolify_error' => $error,
            ],
            'ip' => $ip,
        ]);

        return ['changed' => true, 'enabled' => $enabled, ...self::state($site->refresh(), $host), 'outcome' => $outcome, 'error' => $error];
    }

    /**
     * The host's redirect state, and whether its www twin still goes to the primary
     * (so the panel can say "www.x keeps redirecting while x is off").
     *
     * @return array{effective: bool, reason: ?string, twin_redirected: bool}
     */
    public static function state(Site $site, string $host): array
    {
        $states = $site->primaryRedirectStates();
        $reason = array_key_exists($host, $states) ? $states[$host] : 'not_bound';
        $twin = str_starts_with($host, 'www.') ? '' : 'www.'.$host;

        return [
            'effective' => $reason === null,
            'reason' => $reason,
            'twin_redirected' => $twin !== '' && array_key_exists($twin, $states) && $states[$twin] === null,
        ];
    }

    /**
     * Write the site's current domains and redirect routers to Coolify without deploying
     * (bulk rollout: labels first, then one paced bulk deploy).
     */
    public function applyLabels(Site $site, ?User $actor, ?string $ip): void
    {
        $this->landing->syncCoolifyDomains($site);

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'site.domain_labels_applied',
            'after' => [
                'hosts' => $site->operatorHosts(),
                'redirect_hosts' => $site->primaryRedirectHosts(),
            ],
            'ip' => $ip,
        ]);
    }
}
