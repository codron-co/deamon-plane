<?php

namespace App\Services\Comail;

use App\Models\MailServer;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Models\SiteDomain;
use App\Services\Cloudflare\CloudflareAccounts;
use App\Services\Cloudflare\CloudflareHostname;
use App\Services\Cloudflare\SharedDnsZones;
use Illuminate\Support\Facades\Log;

/**
 * Makes a site domain a CoMail domain: the mailcow domain with the package
 * limits, its DKIM key (selector `dkim`, 2048) and the Plane row. Idempotent.
 */
class ComailDomainProvisioner
{
    public function __construct(
        private readonly ComailLimits $limits,
        private readonly DnsResolver $resolver,
        private readonly ComailRateLimits $rateLimits,
        private readonly ComailPackageLock $lock,
    ) {}

    /**
     * Mail-capable hosts of the site: non-temporary, not www, not a preview host
     * under the Plane wildcard domain, not on a shared demo / test zone
     * (SharedDnsZones: demos send no mail and the zone's record quota is shared).
     * Primary first.
     *
     * @return list<string>
     */
    public static function eligibleHosts(Site $site): array
    {
        $rows = $site->domains()->get();
        $temporary = $rows->where('is_temporary', true)->pluck('domain')
            ->map(fn (mixed $host): string => CloudflareHostname::host((string) $host))
            ->all();
        if (filled($site->temporary_domain)) {
            $temporary[] = CloudflareHostname::host((string) $site->temporary_domain);
        }

        $wildcards = [];
        foreach (CloudflareAccounts::enabled() as $account) {
            $wildcards[] = $account->resolvedWildcardDomain();
        }
        $wildcards[] = CloudflareHostname::normalize((string) config('ops.cloudflare.wildcard_domain', 'codron.co'));
        array_push($wildcards, ...SharedDnsZones::all());
        $wildcards = array_values(array_unique(array_filter($wildcards)));

        $out = [];
        foreach ($site->operatorHosts() as $host) {
            $host = strtolower($host);
            if ($host === '' || in_array($host, $temporary, true) || str_starts_with($host, 'www.')) {
                continue;
            }
            $row = $rows->firstWhere('domain', $host);
            if ($row instanceof SiteDomain && $row->is_www) {
                continue;
            }
            foreach ($wildcards as $wildcard) {
                if ($host === $wildcard || str_ends_with($host, '.'.$wildcard)) {
                    continue 2;
                }
            }
            if (preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $host) !== 1) {
                continue;
            }
            if (SharedDnsZones::covers($host)) {
                continue;
            }
            $out[] = $host;
        }

        return array_values(array_unique($out));
    }

    public static function primaryHost(Site $site): ?string
    {
        $primary = CloudflareHostname::normalize((string) $site->primary_domain);
        $eligible = self::eligibleHosts($site);

        return in_array($primary, $eligible, true) ? $primary : null;
    }

    /**
     * Create (or re-sync) the mailcow domain and DKIM; returns the stored row.
     *
     * With `$adopt` (always for a mail-only customer) a domain mailcow already has is
     * taken over as it is: Plane reads its state and DKIM key and sends no active flag,
     * limits, rate limit, routing or DKIM key. A missing DKIM key is reported in
     * `last_error`. Limits follow when the operator applies the package.
     *
     * A new domain is counted against the package under the site's lock. Not for a primary
     * domain, which Plane enrols on its own, unless the caller asks with `$countPrimary`.
     */
    public function ensure(Site $site, string $domain, bool $primary, bool $adopt = false, bool $countPrimary = false): SiteComailDomain
    {
        $adopt = $adopt || $site->isMailOnly();
        $domain = strtolower(trim($domain));
        $server = MailServer::comail();
        if (! $server instanceof MailServer) {
            throw ComailException::notConfigured();
        }

        $row = SiteComailDomain::query()->where('domain', $domain)->first();
        if ($row instanceof SiteComailDomain && (string) $row->site_id !== (string) $site->id) {
            throw ComailException::domainNotOwned();
        }

        $taken = ! $row instanceof SiteComailDomain;
        if (! $row instanceof SiteComailDomain) {
            $create = static fn (): SiteComailDomain => SiteComailDomain::query()->create([
                'site_id' => $site->id,
                'domain' => $domain,
                'is_primary' => $primary,
                'status' => SiteComailDomain::STATUS_PENDING,
            ]);
            $row = $primary && ! $countPrimary ? $create() : $this->lock->run((string) $site->id, function () use ($site, $create): SiteComailDomain {
                $this->limits->assertCanAddDomain($site);

                return $create();
            });
        } elseif ($primary && ! $row->is_primary) {
            $row->is_primary = true;
            $row->save();
        }

        $client = MailcowClient::forServer($server);

        $adopted = false;

        try {
            $existing = $client->domain($domain);
            if ($existing === null) {
                $attributes = $this->limits->domainAttributes($this->limits->package($site));
                // add/domain also creates the DKIM key (selector dkim, 2048) and
                // answers with two success elements (dkim_added, domain_added).
                // Hourly send limit: the domain's override, else the package.
                $rateLimit = $this->rateLimits->effective($row, $this->limits->package($site));
                $client->addDomain($domain, $attributes + [
                    'description' => mb_substr('Deamon '.$site->slug, 0, 255),
                    'active' => 1,
                    'rl_value' => (string) $rateLimit,
                    'rl_frame' => ComailRateLimits::FRAME,
                    'restart_sogo' => 1,
                ] + self::routingAttributes($this->relayFor($row)));
                $row->rate_limit_applied = $rateLimit;
                $row->mailcow_active = true;
            } elseif ($adopt) {
                $adopted = true;
                $row->mailcow_active = (int) ($existing['active_int'] ?? $existing['active'] ?? 0) === 1;
            } else {
                $safe = $this->limits->safeDomainAttributes($this->limits->package($site), $client, $domain);
                // A domain adopted or closed as inactive stays so until setActive().
                $active = $row->isMailcowActive() ? ['active' => 1] : [];
                $client->editDomain($domain, $safe + $active + self::routingAttributes($this->relayFor($row)));
                $this->rateLimits->applyIfEnforced($row, $client, $this->limits->package($site));
            }

            if ($existing !== null && $taken) {
                // The mailcow domain outlived its previous Plane owner: that site's SMTP passwords must not keep sending.
                $this->revokeForeignSmtp($site, $client, $domain);
            }

            $dkim = $adopted ? ($client->dkim($domain) ?? []) : $this->ensureDkim($client, $domain);
        } catch (MailcowException $exception) {
            $row->forceFill([
                'status' => $row->mailcow_synced_at !== null ? $row->status : SiteComailDomain::STATUS_FAILED,
                'last_error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            throw $exception;
        }

        if ($adopted && $dkim === []) {
            $row->forceFill([
                'status' => SiteComailDomain::STATUS_ACTIVE,
                'mailcow_synced_at' => now(),
                'dkim_selector' => null,
                'dkim_txt' => null,
                'last_error' => 'Alan adının posta sunucusunda DKIM anahtarı yok; anahtar oluşturulmadı.',
            ])->save();

            return $row;
        }

        $row->forceFill([
            'status' => SiteComailDomain::STATUS_ACTIVE,
            'mailcow_synced_at' => now(),
            'dkim_selector' => is_string($dkim['dkim_selector'] ?? null) && $dkim['dkim_selector'] !== ''
                ? $dkim['dkim_selector']
                : (string) config('ops.comail.dkim_selector', 'dkim'),
            'dkim_txt' => is_string($dkim['dkim_txt'] ?? null) ? trim($dkim['dkim_txt']) : $row->dkim_txt,
            'last_error' => null,
        ])->save();

        return $row;
    }

    /**
     * Switch the domain on or off in mailcow: the only place that turns on an adopted or
     * closed domain. An inactive domain answers senders with a temporary error; an active
     * one without an active mailbox would reject their mail for good, so that is refused.
     *
     * @throws ComailException|MailcowException
     */
    public function setActive(SiteComailDomain $row, bool $active): void
    {
        $server = MailServer::comail();
        if (! $server instanceof MailServer) {
            throw ComailException::notConfigured();
        }

        $client = MailcowClient::forServer($server);
        $attributes = ['active' => 0];
        if ($active) {
            if (array_filter($client->mailboxes($row->domain), ComailDirectory::isActive(...)) === []) {
                throw new ComailException('domain_without_mailboxes', 'Bu alan adında açık posta kutusu yok; önce posta kutusu açın.');
            }
            $attributes = ['active' => 1] + self::routingAttributes($this->relayFor($row));
        }

        $client->editDomain($row->domain, $attributes);
        $row->forceFill(['mailcow_active' => $active])->save();
    }

    /**
     * Point the mailcow domain at local delivery (MX on CoMail) or relay mode.
     *
     * While the domain's MX is still at another provider, mailcow must not treat the
     * domain as purely local: mail from CoMail users to addresses that only exist at the
     * old provider would bounce with "user unknown". Relay mode delivers existing CoMail
     * mailboxes locally and hands every other recipient to the domain's real MX.
     */
    public function syncRouting(SiteComailDomain $row, ?bool $mxOnComail = null): void
    {
        $server = MailServer::comail();
        if (! $server instanceof MailServer || $row->mailcow_synced_at === null) {
            return;
        }

        $relay = $mxOnComail === null ? $this->relayFor($row) : ! $mxOnComail;

        try {
            MailcowClient::forServer($server)->editDomain($row->domain, self::routingAttributes($relay));
        } catch (MailcowException $exception) {
            Log::warning('comail.routing_sync_failed', ['domain' => $row->domain, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Relay while the domain has MX records and none of them points at CoMail.
     * No MX at all means nothing to relay to: CoMail is (or becomes) the destination.
     */
    public function relayFor(SiteComailDomain $row): bool
    {
        if ($row->mx_active_at !== null) {
            return false;
        }

        $targets = array_values(array_filter(array_map(
            static fn (array $answer): string => strtolower(rtrim((string) ($answer['target'] ?? ''), '.')),
            $this->resolver->lookup($row->domain, 'MX'),
        )));
        if ($targets === []) {
            return false;
        }

        return ! in_array(ComailDns::mailHost(), $targets, true);
    }

    /**
     * @return array{backupmx: int, relay_all_recipients: int, relay_unknown_only: int}
     */
    public static function routingAttributes(bool $relay): array
    {
        return [
            'backupmx' => $relay ? 1 : 0,
            // mailcow stores relay_all_recipients = 1 whenever relay_unknown_only is on.
            'relay_all_recipients' => $relay ? 1 : 0,
            'relay_unknown_only' => $relay ? 1 : 0,
        ];
    }

    /**
     * Re-apply the package limits to every CoMail domain of the site. The hourly
     * send limit follows only with ops.comail.rate_limits_enforced on.
     */
    public function applyLimits(Site $site): void
    {
        $server = MailServer::comail();
        if (! $server instanceof MailServer) {
            return;
        }

        $client = MailcowClient::forServer($server);
        $package = $this->limits->package($site);
        $rows = $site->comailDomains()->where('status', SiteComailDomain::STATUS_ACTIVE)->get();
        if ($rows->isEmpty()) {
            return;
        }

        try {
            $aliases = $client->aliases();
        } catch (MailcowException) {
            $aliases = null;
        }

        foreach ($rows as $row) {
            try {
                // max(usage, limit) per ceiling: a smaller package never fails nor deletes anything.
                $client->editDomain($row->domain, $this->limits->safeDomainAttributes($package, $client, $row->domain, $aliases));
            } catch (MailcowException $exception) {
                Log::warning('comail.domain_limits_failed', [
                    'site_id' => $site->id,
                    'domain' => $row->domain,
                    'error' => $exception->providerKey ?? $exception->error,
                ]);
                $row->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 500)])->save();
            }
            $this->rateLimits->applyIfEnforced($row, $client, $package);
        }
    }

    private function revokeForeignSmtp(Site $site, MailcowClient $client, string $domain): void
    {
        $credentials = app(ComailSmtpCredentials::class);
        try {
            foreach ($client->mailboxes($domain) as $mailbox) {
                $address = strtolower((string) ($mailbox['username'] ?? ''));
                if ($address !== '' && ComailDirectory::domainOf($address) === $domain) {
                    $credentials->revokeForeign($site, $client, $address);
                }
            }
        } catch (MailcowException $exception) {
            Log::warning('comail.smtp_revoke_failed', [
                'site_id' => $site->id,
                'domain' => $domain,
                'reason' => 'domain_taken_over',
                'error' => $exception->providerKey ?? $exception->error,
            ]);
        }
    }

    /**
     * Remove a non-primary domain without mailboxes from mailcow and Plane.
     */
    public function remove(SiteComailDomain $row, MailcowClient $client): void
    {
        if ($client->domain($row->domain) !== null) {
            $client->deleteDomain($row->domain);
        }

        // mailcow drops the domain's MTA-STS policy with it; the DMARC report
        // authorization lives in Plane's zone.
        app(ComailSecurity::class)->removeReportAuthorization($row);
        $row->delete();
    }

    /**
     * mailcow normally made the key with the domain; a later add/dkim for the same
     * domain answers danger (`dkim_domain_or_sel_invalid`), so read first.
     *
     * @return array<string, mixed>
     */
    private function ensureDkim(MailcowClient $client, string $domain): array
    {
        $dkim = $client->dkim($domain);
        if ($dkim !== null) {
            return $dkim;
        }

        $client->addDkim(
            $domain,
            (string) config('ops.comail.dkim_selector', 'dkim'),
            (int) config('ops.comail.dkim_key_size', 2048),
        );

        return $client->dkim($domain) ?? [];
    }
}
