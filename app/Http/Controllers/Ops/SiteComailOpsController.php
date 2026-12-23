<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Jobs\ApplyComailPackageJob;
use App\Models\MailPackage;
use App\Models\MailServer;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailCollector;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailDns;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Comail\ComailException;
use App\Services\Comail\ComailLimits;
use App\Services\Comail\ComailMailboxService;
use App\Services\Comail\ComailRateLimits;
use App\Services\Comail\ComailShareGroup;
use App\Services\Comail\ComailSiteConfigurer;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Site detail → Infrastructure → CoMail card: package, domains, DNS, MX switch
 * and the CMS re-push. Every mutation is audited (never a password or key).
 */
class SiteComailOpsController extends Controller
{
    public function package(Request $request, Site $site): RedirectResponse
    {
        $this->authorize('update', $site);

        $validated = $request->validate([
            'mail_package_id' => ['nullable', 'string', Rule::exists('mail_packages', 'id')],
        ]);

        $before = $site->mail_package_id;
        $site->mail_package_id = filled($validated['mail_package_id'] ?? null) ? (string) $validated['mail_package_id'] : null;
        $site->save();

        $this->audit($site, $request, 'comail.package_changed', [
            'from' => $before,
            'to' => $site->mail_package_id,
            'package' => MailPackage::forSite($site)->slug,
        ]);

        if ($site->comailDomains()->exists()) {
            ApplyComailPackageJob::dispatch((string) $site->id);
        }

        return $this->back($site)->with('status', __('comail.site.flash.package_saved'));
    }

    public function addDomain(Request $request, Site $site, ComailDomainProvisioner $provisioner, ComailDns $dns, ComailLimits $limits, ComailSiteConfigurer $configurer): RedirectResponse
    {
        $this->authorize('update', $site);

        if (! MailServer::comail() instanceof MailServer) {
            return $this->back($site)->with('error', __('comail.site.errors.no_server'));
        }

        $validated = $request->validate([
            'domain' => ['required', 'string', Rule::in(ComailDomainProvisioner::eligibleHosts($site))],
        ]);
        $domain = strtolower((string) $validated['domain']);

        try {
            if ($site->comailDomains()->where('domain', $domain)->doesntExist()) {
                $limits->assertCanAddDomain($site);
            }
            $primary = $site->comailDomains()->where('is_primary', true)->doesntExist()
                && ComailDomainProvisioner::primaryHost($site) === $domain;
            $row = $provisioner->ensure($site, $domain, $primary, countPrimary: true);
            $dns->applyIfManaged($row);
        } catch (ComailException|MailcowException $exception) {
            return $this->back($site)->with('error', __('comail.site.errors.failed', ['message' => $this->message($exception)]));
        }

        $this->audit($site, $request, 'comail.domain_added', ['domain' => $domain]);
        $this->queueConfigure($site, $configurer);

        return $this->back($site)->with('status', __('comail.site.flash.domain_added', ['domain' => $domain]));
    }

    public function applyDns(Request $request, Site $site, SiteComailDomain $comailDomain, ComailDns $dns): RedirectResponse
    {
        $this->authorize('update', $site);
        $this->assertOwned($site, $comailDomain);

        try {
            $dns->apply($comailDomain);
        } catch (ComailException $exception) {
            return $this->back($site)->with('error', $exception->getMessage());
        }

        $this->audit($site, $request, 'comail.dns_applied', ['domain' => $comailDomain->domain]);

        return $this->back($site)->with('status', __('comail.site.flash.dns_applied', ['domain' => $comailDomain->domain]));
    }

    public function checkDns(Request $request, Site $site, SiteComailDomain $comailDomain, ComailDns $dns): RedirectResponse
    {
        $this->authorize('update', $site);
        $this->assertOwned($site, $comailDomain);

        $result = $dns->check($comailDomain);
        $ok = count(array_filter($result['records'], static fn (array $record): bool => ($record['status'] ?? null) === 'ok'));

        return $this->back($site)->with('status', __('comail.site.flash.dns_checked', [
            'domain' => $comailDomain->domain,
            'ok' => $ok,
            'total' => count($result['records']),
        ]));
    }

    public function activate(Request $request, Site $site, SiteComailDomain $comailDomain, ComailDns $dns): RedirectResponse
    {
        $this->authorize('update', $site);
        $this->assertOwned($site, $comailDomain);

        try {
            $dns->activate($comailDomain);
        } catch (ComailException $exception) {
            return $this->back($site)->with('error', $exception->getMessage());
        }

        $this->audit($site, $request, 'comail.mx_activated', ['domain' => $comailDomain->domain]);

        return $this->back($site)->with('status', __('comail.site.flash.activated', ['domain' => $comailDomain->domain]));
    }

    /**
     * Hourly send limit of one domain; empty = the package value.
     */
    public function rateLimit(Request $request, Site $site, SiteComailDomain $comailDomain): RedirectResponse
    {
        $this->authorize('update', $site);
        $this->assertOwned($site, $comailDomain);

        $validated = $request->validate([
            'rate_limit_override' => ['nullable', 'integer', 'min:1', 'max:'.MailPackage::RATE_LIMIT_MAX],
        ], [], ['rate_limit_override' => __('comail.site.rate_limit.label')]);

        $before = $comailDomain->rate_limit_override;
        $after = isset($validated['rate_limit_override']) ? (int) $validated['rate_limit_override'] : null;
        if ($before !== $after) {
            $comailDomain->forceFill(['rate_limit_override' => $after])->save();
            $this->audit($site, $request, 'comail.rate_limit_changed', [
                'domain' => $comailDomain->domain,
                'from' => $before,
                'to' => $after,
            ]);
        }

        // Also without a change: saving again retries a write mailcow refused.
        if (ComailRateLimits::enforced()) {
            ApplyComailPackageJob::dispatch((string) $site->id);
        }

        return $this->back($site)->with('status', __(
            ComailRateLimits::enforced() ? 'comail.site.flash.rate_limit_saved' : 'comail.site.flash.rate_limit_stored',
            ['domain' => $comailDomain->domain],
        ));
    }

    public function configure(Request $request, Site $site, ComailSiteConfigurer $configurer): RedirectResponse
    {
        $this->authorize('update', $site);

        if (! $site->hasAgentSecret()) {
            return $this->back($site)->with('error', __('mail.flash.needs_secret'));
        }

        $configurer->queue($site);
        $this->audit($site, $request, 'comail.configure_requeued', []);

        return $this->back($site)->with('status', __('mail.flash.configure_queued'));
    }

    /**
     * Launch step (MCP create_site_mailbox): a mailbox, `info@<primary CoMail
     * domain>` by default, on one of the site's own domains. Only for a site with
     * a paid package (the default "Ücretsiz" package answers 422 free_package).
     * Plane makes a 16-character password, writes it to mailcow with
     * force_pw_update=1 and forgets it: never in the answer, a flash, a log or
     * the audit row. The site admin sets a password in the CMS (Mail > Posta
     * kutuları > Şifre sıfırla). An existing mailbox answers `created: false`.
     */
    public function storeMailbox(Request $request, Site $site, ComailMailboxService $mailboxes, ComailLimits $limits): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $site);

        $validated = $request->validate([
            'local_part' => ['nullable', 'string', 'max:64', 'regex:/\A[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?\z/i'],
            'domain' => ['nullable', 'string', 'max:253'],
            'name' => ['nullable', 'string', 'max:255'],
            'quota_mb' => ['nullable', 'integer', 'min:1'],
        ]);

        $local = strtolower(trim((string) ($validated['local_part'] ?? ''))) ?: 'info';
        $domain = strtolower(trim((string) ($validated['domain'] ?? '')));

        try {
            $directory = $this->directory($site);
            if ($domain === '') {
                $domain = (string) $site->comailDomains()->where('is_primary', true)->value('domain');
            }
            if ($domain === '' || ! in_array($domain, $directory->ownDomains(), true)) {
                throw new ComailException('domain_not_owned', __('comail.site.errors.mailbox_domain', ['domain' => $domain !== '' ? $domain : '-']));
            }

            $address = $local.'@'.$domain;
            $existing = $directory->mailbox($address);
            if ($existing !== null) {
                return $this->answer($request, $site, [
                    'created' => false,
                    'mailbox' => $this->mailboxSummary($existing),
                ], __('comail.site.flash.mailbox_exists', ['address' => $address]));
            }

            $package = $limits->package($site);
            if ($package->isFree()) {
                throw new ComailException('free_package', __('comail.site.errors.free_package'));
            }

            $name = trim((string) ($validated['name'] ?? ''));
            // Generated, used once for mailcow and dropped: nobody knows it.
            $created = $mailboxes->create(
                $directory,
                $local,
                $domain,
                $name !== '' ? $name : (string) $site->name,
                ComailMailboxService::generatePassword(),
                isset($validated['quota_mb']) ? (int) $validated['quota_mb'] : null,
                forcePasswordChange: true,
                sendWelcome: true,
            );
        } catch (ComailException|MailcowException $exception) {
            return $this->failed($request, $site, $exception);
        }

        $this->audit($site, $request, 'comail.mailbox_created', [
            'address' => $address,
            'quota_mb' => $created['quota_mb'],
            'welcome_mail' => $created['welcome_mail'],
            'source' => 'ops',
        ]);

        return $this->answer($request, $site, [
            'created' => true,
            'mailbox' => $this->mailboxSummary($created['row']),
            'next' => 'Nobody knows the password. The site admin sets it in the CMS: Mail > Posta kutuları > Şifre sıfırla.',
        ], __('comail.site.flash.mailbox_created', ['address' => $address]), 201);
    }

    /**
     * Launch step (MCP set_catch_all): the `@domain` catch-all of one of the
     * site's own domains into one of its own mailboxes, on or off.
     */
    public function catchAll(Request $request, Site $site, ComailCollector $collector): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $site);

        $validated = $request->validate([
            'domain' => ['required', 'string', 'max:253'],
            'target' => ['nullable', 'string', 'email', 'max:320'],
            'enabled' => ['required', 'boolean'],
        ]);

        try {
            $result = $collector->setCatchAll(
                $this->directory($site),
                (string) $validated['domain'],
                isset($validated['target']) ? (string) $validated['target'] : null,
                (bool) $validated['enabled'],
            );
        } catch (ComailException|MailcowException $exception) {
            return $this->failed($request, $site, $exception);
        }

        $domain = strtolower(trim((string) $validated['domain']));
        if ($result['action'] !== 'unchanged') {
            $this->audit($site, $request, 'comail.catch_all_updated', [
                'domain' => $domain,
                'action' => $result['action'],
                'target' => $result['catch_all']['target'],
                'active' => $result['catch_all']['active'],
                'before' => $result['before'] === null ? null : [
                    'target' => $result['before']['target'],
                    'active' => $result['before']['active'],
                ],
                'source' => 'ops',
            ]);
        }

        return $this->answer($request, $site, [
            'domain' => $domain,
            'action' => $result['action'],
            'catch_all' => $result['catch_all'],
        ], __('comail.site.flash.catch_all_saved', ['domain' => $domain]));
    }

    /**
     * Shared CoMail group (Super Admin): `share_with` puts this site in one group
     * with that site; `leave` takes it out (docs/modules/comail.md).
     */
    public function shareGroup(Request $request, Site $site, ComailShareGroup $groups): RedirectResponse
    {
        $this->authorize('ops.danger');

        if ($request->boolean('leave')) {
            $groups->leave($site, $request->user(), 'ops', $request->ip());

            return $this->back($site)->with('status', __('comail.site.share.flash.left'));
        }

        $validated = $request->validate([
            'share_with' => ['required', 'string', 'max:255'],
        ]);
        $needle = strtolower(trim((string) $validated['share_with']));
        $other = Site::query()
            ->where('slug', $needle)
            ->orWhere('primary_domain', $needle)
            ->first();
        if (! $other instanceof Site || (string) $other->id === (string) $site->id) {
            return $this->back($site)->with('error', __('comail.site.share.errors.not_found', ['site' => $needle]));
        }

        try {
            $groups->join([$site, $other], $request->user(), 'ops', $request->ip());
        } catch (ComailException $exception) {
            return $this->back($site)->with('error', $exception->getMessage());
        }

        return $this->back($site)->with('status', __('comail.site.share.flash.joined', ['site' => $other->name]));
    }

    /**
     * The site's shared view (own domains + share group's mailboxes), like the CMS sees it.
     */
    private function directory(Site $site): ComailDirectory
    {
        $server = MailServer::comail();
        if (! $server instanceof MailServer) {
            throw new ComailException('comail_not_configured', __('comail.site.errors.no_server'));
        }

        return new ComailDirectory($site, MailcowClient::forServer($server), shared: true);
    }

    /**
     * JSON for MCP / fetch callers, else back to the site card with the message.
     * Never a password: the panel flash is read back into MCP answers (`once`).
     *
     * @param  array<string, mixed>  $data
     */
    private function answer(Request $request, Site $site, array $data, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message] + $data, $status);
        }

        return $this->back($site)->with('status', $message);
    }

    private function failed(Request $request, Site $site, ComailException|MailcowException $exception): JsonResponse|RedirectResponse
    {
        $message = $this->message($exception);
        if ($request->expectsJson()) {
            $code = $exception->error;
            $status = $exception instanceof ComailException ? $exception->status : ($exception->isUnreachable() ? 502 : 422);

            return response()->json([
                'ok' => false,
                'type' => $code === 'validation_failed' ? 'validation_error' : 'error',
                'error' => $code,
                'message' => $message,
            ], $status);
        }

        return $this->back($site)->with('error', __('comail.site.errors.failed', ['message' => $message]));
    }

    /**
     * @param  array<string, mixed>  $row  mailcow mailbox
     * @return array{address: string, domain: string, name: string, quota_mb: int, active: bool, must_change_password: bool}
     */
    private function mailboxSummary(array $row): array
    {
        $address = strtolower((string) ($row['username'] ?? ''));

        return [
            'address' => $address,
            'domain' => ComailDirectory::domainOf($address),
            'name' => (string) ($row['name'] ?? ''),
            'quota_mb' => ComailDirectory::bytesToMb($row['quota'] ?? 0),
            'active' => ComailDirectory::isActive($row),
            'must_change_password' => ComailDirectory::mustChangePassword($row),
        ];
    }

    private function queueConfigure(Site $site, ComailSiteConfigurer $configurer): void
    {
        if ($site->hasAgentSecret()) {
            $configurer->queue($site);
        }
    }

    private function assertOwned(Site $site, SiteComailDomain $row): void
    {
        abort_unless((string) $row->site_id === (string) $site->id, 404);
    }

    private function message(ComailException|MailcowException $exception): string
    {
        return $exception instanceof MailcowException ? $exception->turkishMessage() : $exception->getMessage();
    }

    private function back(Site $site): RedirectResponse
    {
        return redirect()->to(route('ops.sites.show', $site).'#site-comail');
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(Site $site, Request $request, string $action, array $after): void
    {
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }
}
