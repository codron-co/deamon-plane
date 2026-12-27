<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\CmsPublishStatus;
use App\Enums\CoolifyGitSourceKind;
use App\Enums\DeployGate;
use App\Enums\DeploymentStatus;
use App\Enums\SiteImportance;
use App\Enums\SiteStatus;
use App\Jobs\RevokeComailSmtpPasswordsJob;
use App\Models\Scopes\CmsSitesScope;
use App\Services\Agent\AgentHealthReason;
use App\Services\Agent\AgentHealthStatus;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\AutomationMarket\AutomationMarket;
use App\Services\Cloudflare\CloudflareHostname;
use App\Services\Coolify\CoolifyAppGuard;
use App\Services\Coolify\CoolifyDomainParser;
use App\Services\Sites\SiteAppHealthReport;
use App\Services\Sites\SiteAppOwnership;
use App\Services\Sites\SiteFilterVerdict;
use App\Support\IdentityMark;
use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Route;
use LogicException;

/**
 * Site assistant (docs/modules/site-assistant.md):
 *
 * @property bool $assistant_enabled
 * @property int $assistant_revision
 * @property int|null $assistant_pushed_revision
 * @property string|null $assistant_push_error
 */
class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory, HasUlids, SoftDeletes;

    /** A Deamon site: Coolify app, site agent, theme. */
    public const KIND_CMS = 'cms';

    /** A customer who only buys corporate mail; none of the CMS columns are used. */
    public const KIND_MAIL = 'mail';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'slug',
        'name',
        'primary_domain',
        'temporary_domain',
        'channel',
        'desired_channel',
        'status',
        'cms_site_status',
        'cms_site_status_at',
        'coolify_app_uuid',
        'coolify_connection_id',
        'coolify_server_uuid',
        'coolify_project_uuid',
        'coolify_environment_uuid',
        'coolify_git_source_uuid',
        'coolify_git_source_kind',
        'coolify_auto_deploy',
        'coolify_pinned_sha',
        'coolify_pin_held',
        'coolify_deploy_settings_at',
        'deploy_gate',
        'deploy_canary',
        'channel_needs_review',
        'git_repository',
        'app_key_encrypted',
        'agent_secret_encrypted',
        'agent_base_url',
        'notes',
        'importance',
        'last_health_at',
        'last_health_payload',
        'last_live_http_status',
        'last_live_checked_at',
        'last_live_favicon_url',
        'cms_canonical_host',
        'cms_canonical_checked_at',
        'last_app_health_at',
        'last_app_health_payload',
        'cloudflare_zone_id',
        'cloudflare_nameservers',
        'cloudflare_zone_status',
        'cloudflare_setting_id',
        'dns_applied_at',
        'mail_server_id',
        'hostinger_order_id',
        'mail_domain',
        'mail_configured_at',
        'mail_configure_failed_at',
        'mail_configure_error',
        'mail_configure_message',
        'mail_package_id',
        'comail_configured_at',
        'comail_configure_failed_at',
        'comail_configure_error',
        'comail_configure_message',
        'platform_notification_overrides',
        'platform_mail_recipient',
        'platform_mail_pushed_at',
        'platform_mail_push_failed_at',
        'platform_mail_push_error',
        'last_notified_deamon_version',
        'last_health_notify_status',
        'health_fail_streak',
        'last_health_notify_at',
        'database_server_id',
        'db_database',
        'db_username',
        'redis_server_id',
        'redis_db',
        'redis_username',
        'redis_shared',
    ];

    /**
     * Secrets must never appear in arrays, JSON, or logs.
     *
     * @var list<string>
     */
    protected $hidden = [
        'app_key_encrypted',
        'agent_secret_encrypted',
        'db_password_encrypted',
        'mysql_root_password_encrypted',
        'redis_password_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'desired_channel' => Channel::class,
            'coolify_git_source_kind' => CoolifyGitSourceKind::class,
            'channel_needs_review' => 'boolean',
            'comail_usage_at' => 'datetime',
            'coolify_auto_deploy' => 'boolean',
            'coolify_pin_held' => 'boolean',
            'coolify_deploy_settings_at' => 'datetime',
            'deploy_gate' => DeployGate::class,
            'deploy_canary' => 'boolean',
            'status' => SiteStatus::class,
            'importance' => SiteImportance::class,
            'cms_site_status' => CmsPublishStatus::class,
            'cms_site_status_at' => 'datetime',
            'app_key_encrypted' => 'encrypted',
            'agent_secret_encrypted' => 'encrypted',
            'db_password_encrypted' => 'encrypted',
            'mysql_root_password_encrypted' => 'encrypted',
            'redis_password_encrypted' => 'encrypted',
            'redis_db' => 'integer',
            'redis_shared' => 'boolean',
            'last_health_at' => 'datetime',
            'last_health_payload' => 'array',
            'trusted_ips_pushed_at' => 'datetime',
            'trusted_ips_push_failed_at' => 'datetime',
            'bot_shield_pushed_at' => 'datetime',
            'bot_shield_push_failed_at' => 'datetime',
            'assistant_enabled' => 'boolean',
            'assistant_revision' => 'integer',
            'assistant_pushed_revision' => 'integer',
            'assistant_waiting_at' => 'datetime',
            'assistant_retry_at' => 'datetime',
            'theme_data_fill_pending_at' => 'datetime',
            'theme_data_filled_at' => 'datetime',
            'health_unhealthy' => 'boolean',
            'health_verdict_at' => 'datetime',
            'last_live_http_status' => 'integer',
            'last_live_checked_at' => 'datetime',
            'cms_canonical_checked_at' => 'datetime',
            'last_app_health_at' => 'datetime',
            'last_app_health_payload' => 'array',
            'app_has_issues' => 'boolean',
            'app_health_issue_count' => 'integer',
            'app_health_verdict_at' => 'datetime',
            'cloudflare_nameservers' => 'array',
            'dns_applied_at' => 'datetime',
            'platform_notification_overrides' => 'array',
            'platform_mail_pushed_at' => 'datetime',
            'platform_mail_push_failed_at' => 'datetime',
            'mail_configured_at' => 'datetime',
            'mail_configure_failed_at' => 'datetime',
            'comail_configured_at' => 'datetime',
            'comail_configure_failed_at' => 'datetime',
            'last_health_notify_at' => 'datetime',
            'health_fail_streak' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Every query sees Deamon sites only; mail code asks for more with withMail().
        static::addGlobalScope(new CmsSitesScope);

        static::creating(function (Site $site): void {
            $site->kind ??= self::KIND_CMS;

            if ($site->status === null) {
                $site->status = SiteStatus::Draft;
            }

            if (blank($site->git_repository)) {
                $site->git_repository = config('ops.deamon.repository')
                    ?: 'https://github.com/codron-co/deamon.git';
            }
        });

        // Purge ends the site's CoMail access (its passwords, and the group's on its
        // domains). Archive does not: the site keeps running and sending; restore needs nothing.
        static::deleting(function (Site $site): void {
            if ($site->isForceDeleting()) {
                // The row is the only thing Plane has on a pooled site: without it the tenant,
                // its schema and its files are left behind unseen.
                if ($site->isPooled()) {
                    app(CoolifyAppGuard::class)->assertSite($site);
                }
                RevokeComailSmtpPasswordsJob::dispatchForPurge($site);
                if (! $site->isMailOnly()) {
                    app(AutomationMarket::class)->siteIsGoing($site);
                }
            }
        });

        static::forceDeleted(function (Site $site): void {
            app(SiteAppOwnership::class)->forget($site);
        });

        static::saving(function (Site $site): void {
            if ($site->channel instanceof Channel) {
                Channel::assertAllowed($site->channel);
            }

            if ($site->desired_channel instanceof Channel) {
                Channel::assertAllowed($site->desired_channel);
            }

            // A mail customer has no agent, health or app: its verdicts stay clear.
            if ($site->isMailOnly()) {
                return;
            }

            // ADR-10: stamp the list-filter columns on the same save as the
            // payload / status they are derived from. Never walk the fleet.
            if ($site->isDirty(['status', 'last_health_at', 'last_health_payload', 'agent_secret_encrypted'])) {
                SiteFilterVerdict::applyHealth($site);
            }

            if ($site->isDirty([
                'last_app_health_payload',
                'last_app_health_at',
                'last_health_payload',
                'last_health_at',
                'agent_secret_encrypted',
                'notes',
                'coolify_app_uuid',
            ])) {
                SiteFilterVerdict::applyApp($site);
            }
        });
    }

    /**
     * One Coolify application, one site: checked and mirrored onto `app_instances` in the
     * same transaction. In save() and not in an event, so saveQuietly() cannot skip it.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        $ownership = app(SiteAppOwnership::class);
        if (! $ownership->touches($this)) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($ownership, $options): bool {
            $ownership->assertAllowed($this);
            $saved = parent::save($options);
            if ($saved) {
                $ownership->sync($this);
            }

            return $saved;
        });
    }

    /**
     * Where the site runs: its own Coolify application or a pool.
     *
     * @return BelongsTo<AppInstance, $this>
     */
    public function appInstance(): BelongsTo
    {
        return $this->belongsTo(AppInstance::class);
    }

    /**
     * The site runs in a shared pool and has no Coolify application of its own.
     */
    public function isPooled(): bool
    {
        return $this->appInstance?->isPool() ?? false;
    }

    /**
     * Deamon sites and mail-only customers.
     *
     * @return Builder<Site>
     */
    public static function withMail(): Builder
    {
        return self::query()->withoutGlobalScope(CmsSitesScope::class);
    }

    /**
     * Mail-only customers.
     *
     * @return Builder<Site>
     */
    public static function mailOnly(): Builder
    {
        return self::withMail()->where((new self)->qualifyColumn('kind'), self::KIND_MAIL);
    }

    public function isMailOnly(): bool
    {
        return $this->kind === self::KIND_MAIL;
    }

    /**
     * Whether people outside Plane may still act on this customer's mail (password links, the
     * customer screen): not deleted or archived, and a mail customer not closed.
     */
    public function mailIsOpen(): bool
    {
        return ! $this->trashed()
            && ($this->isMailOnly() ? $this->status === SiteStatus::Active : $this->status !== SiteStatus::Archived);
    }

    /**
     * The mail-only customer (archived included) that owns a host: its primary
     * domain or one of its CoMail domains. Mail customers have no `site_domains` rows.
     */
    public static function mailCustomerHolding(string $host): ?self
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return null;
        }

        return self::mailOnly()
            ->withTrashed()
            ->where(static fn (Builder $query): Builder => $query
                ->where('primary_domain', $host)
                ->orWhereHas('comailDomains', static fn (Builder $domains): Builder => $domains->where('domain', $host)))
            ->first();
    }

    /**
     * Detail page in the ops panel; null for a mail customer while its page does not exist.
     */
    public function opsUrl(string $fragment = ''): ?string
    {
        if (! $this->isMailOnly()) {
            return route('ops.sites.show', $this).$fragment;
        }

        return Route::has('ops.mail-customers.show') ? route('ops.mail-customers.show', $this) : null;
    }

    public function coolifyConnection(): BelongsTo
    {
        return $this->belongsTo(CoolifyConnection::class);
    }

    public function mailServer(): BelongsTo
    {
        return $this->belongsTo(MailServer::class);
    }

    /**
     * Shared MySQL server holding this site's database; null = the `mysql`
     * service inside the site's own compose stack.
     */
    public function databaseServer(): BelongsTo
    {
        return $this->belongsTo(DatabaseServer::class);
    }

    public function usesSharedDatabase(): bool
    {
        return filled($this->database_server_id)
            && filled($this->db_database)
            && filled($this->db_username);
    }

    /**
     * Shared Redis server holding (or reserving) this site's DB pair and ACL user;
     * whether the site actually uses it is `redis_shared` (see usesSharedRedis()).
     *
     * @return BelongsTo<RedisServer, $this>
     */
    public function redisServer(): BelongsTo
    {
        return $this->belongsTo(RedisServer::class);
    }

    public function usesSharedRedis(): bool
    {
        return (bool) $this->redis_shared
            && filled($this->redis_server_id)
            && $this->redis_db !== null
            && filled($this->redis_username);
    }

    /**
     * Operator labels; Plane metadata, never pushed to the site.
     *
     * @return BelongsToMany<SiteTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(SiteTag::class, 'site_tag_assignments')->orderBy('site_tags.name');
    }

    public function importanceLevel(): SiteImportance
    {
        // A model created in this request has no `importance` attribute until it is re-read.
        $importance = $this->getAttribute('importance');

        return $importance instanceof SiteImportance ? $importance : SiteImportance::Normal;
    }

    /**
     * @return HasMany<SiteMailBinding, $this>
     */
    public function mailBindings(): HasMany
    {
        return $this->hasMany(SiteMailBinding::class)->orderBy('mail_domain');
    }

    /**
     * CoMail package (null = default package, see MailPackage::forSite()).
     *
     * @return BelongsTo<MailPackage, $this>
     */
    public function mailPackage(): BelongsTo
    {
        return $this->belongsTo(MailPackage::class);
    }

    /**
     * Paid CoMail period (none = default package).
     *
     * @return HasOne<MailSubscription, $this>
     */
    public function mailSubscription(): HasOne
    {
        return $this->hasOne(MailSubscription::class);
    }

    /**
     * @return HasMany<MailOrder, $this>
     */
    public function mailOrders(): HasMany
    {
        return $this->hasMany(MailOrder::class);
    }

    /**
     * Mail domains on the shared CoMail (mailcow) server, primary first.
     *
     * @return HasMany<SiteComailDomain, $this>
     */
    public function comailDomains(): HasMany
    {
        return $this->hasMany(SiteComailDomain::class)->orderByDesc('is_primary')->orderBy('domain');
    }

    /**
     * @return HasMany<SiteMailboxRequest, $this>
     */
    public function mailboxRequests(): HasMany
    {
        return $this->hasMany(SiteMailboxRequest::class)->latest();
    }

    /**
     * Search Console / GA4 / GTM desired state pushed over POST /search-integrations.
     *
     * @return HasOne<SiteSearchIntegration, $this>
     */
    public function searchIntegration(): HasOne
    {
        return $this->hasOne(SiteSearchIntegration::class);
    }

    public function cloudflareAccount(): BelongsTo
    {
        return $this->belongsTo(CloudflareSetting::class, 'cloudflare_setting_id');
    }

    /**
     * Cloudflare Turnstile bot koruması: mod, formlar ve widget ataması (POST /turnstile).
     *
     * @return HasOne<SiteTurnstile, $this>
     */
    public function turnstile(): HasOne
    {
        return $this->hasOne(SiteTurnstile::class);
    }

    /**
     * Scraping credit wallet (created on first use by ScraperLedger::wallet()).
     *
     * @return HasOne<ScraperWallet, $this>
     */
    public function scraperWallet(): HasOne
    {
        return $this->hasOne(ScraperWallet::class);
    }

    /**
     * Package, add-ons and terms of this site (docs/modules/site-packages.md). No row or
     * a row without a package = Plane limits nothing.
     *
     * @return HasOne<SiteAgreement, $this>
     */
    public function agreement(): HasOne
    {
        return $this->hasOne(SiteAgreement::class);
    }

    /**
     * Package state the CMS reported in its last health; null when the CMS is older than
     * site packages or no health arrived yet.
     *
     * @return array{assigned: bool, revision: int, mode: string|null, package: string|null}|null
     */
    public function reportedEntitlements(): ?array
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $entitlements = $payload['entitlements'] ?? null;
        if (! is_array($entitlements)) {
            return null;
        }

        return [
            'assigned' => ($entitlements['assigned'] ?? false) === true,
            'revision' => is_int($entitlements['revision'] ?? null) ? $entitlements['revision'] : 0,
            'mode' => is_string($entitlements['mode'] ?? null) ? $entitlements['mode'] : null,
            'package' => is_string($entitlements['package'] ?? null) ? $entitlements['package'] : null,
        ];
    }

    /**
     * A CMS that knows site packages reports `entitlements` in health (capability flag).
     */
    public function supportsEntitlements(): bool
    {
        return $this->reportedEntitlements() !== null;
    }

    /** The CMS takes Plane's address and its own Plane id with the entitlements. */
    public function supportsPlaneConnection(): bool
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $features = $payload['entitlements']['features'] ?? null;

        return is_array($features) && in_array('plane_connection', $features, true);
    }

    /**
     * Counts the CMS reported in its last health, per limit (`custom_pages` is extra
     * information). A count the CMS could not work out is null.
     *
     * @return array<string, int|null>|null
     */
    public function reportedUsage(): ?array
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $usage = $payload['usage'] ?? null;
        if (! is_array($usage)) {
            return null;
        }

        return array_map(static fn (mixed $count): ?int => is_int($count) && $count >= 0 ? $count : null, $usage);
    }

    /**
     * CMS'in son health'te bildirdiği Turnstile durumu ; yoksa null (eski CMS ya da health henüz gelmedi).
     *
     * @return array{enabled: bool, mode: string|null, source: string|null, ready: bool, sitekeys: array<string, string>}|null
     */
    public function reportedTurnstile(): ?array
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $turnstile = $payload['turnstile'] ?? null;
        if (! is_array($turnstile)) {
            return null;
        }

        return [
            'enabled' => ($turnstile['enabled'] ?? false) === true,
            'mode' => is_string($turnstile['mode'] ?? null) ? $turnstile['mode'] : null,
            'source' => is_string($turnstile['source'] ?? null) ? $turnstile['source'] : null,
            'ready' => ($turnstile['ready'] ?? false) === true,
            'sitekeys' => array_filter((array) ($turnstile['sitekeys'] ?? []), 'is_string'),
        ];
    }

    /**
     * Turnstile'ı bilen CMS health'te `turnstile` alanını bildirir. Sürüm numarasına
     * bağlanmaz: özellik hangi toplu deploy turunda çıkarsa çıksın doğru kalır.
     */
    public function supportsTurnstile(): bool
    {
        return $this->reportedTurnstile() !== null;
    }

    /**
     * Trusted agent IP list the CMS reported in its last health; null when the CMS is older
     * than the feature or no health arrived yet.
     *
     * @return array{count: int, updated_at: string|null}|null
     */
    public function reportedTrustedIps(): ?array
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $trusted = $payload['trusted_ips'] ?? null;
        if (! is_array($trusted)) {
            return null;
        }

        $count = $trusted['count'] ?? null;

        return [
            'count' => is_int($count) && $count >= 0 ? $count : 0,
            'updated_at' => is_string($trusted['updated_at'] ?? null) ? $trusted['updated_at'] : null,
        ];
    }

    /**
     * A CMS that knows the trusted agent IP list reports `trusted_ips` in health
     * (capability flag, like `turnstile`), whatever its version number.
     */
    public function supportsTrustedIps(): bool
    {
        return $this->reportedTrustedIps() !== null;
    }

    /**
     * Site requests module and its assistant in the last health; null when the CMS is older than the
     * assistant or was never asked.
     *
     * @return array{module_enabled: bool, assistant: array{enabled: bool, revision: int, waiting: int}|null}|null
     */
    public function reportedSiteRequests(): ?array
    {
        $reported = is_array($this->last_health_payload) ? ($this->last_health_payload['site_requests'] ?? null) : null;

        return is_array($reported) ? $reported : null;
    }

    /**
     * State of the theme-data volume in the last health; null when the CMS image is older
     * than the volume and would leave it root-owned (see ThemeDataVolume).
     *
     * @return array{mounted: bool, writable: bool, package: string|null}|null
     */
    public function reportedThemeData(): ?array
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $themeData = $payload['theme_data'] ?? null;
        if (! is_array($themeData)) {
            return null;
        }

        return [
            'mounted' => ($themeData['mounted'] ?? false) === true,
            'writable' => ($themeData['writable'] ?? false) === true,
            'package' => is_string($themeData['package'] ?? null) ? $themeData['package'] : null,
        ];
    }

    /**
     * A CMS that can issue agent passes reports `agent_pass` in health.
     */
    public function supportsAgentPass(): bool
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];

        return is_array($payload['agent_pass'] ?? null);
    }

    /**
     * E-ticaret durumu (CMS'in son health'te bildirdiği `commerce`); eski CMS ya da health yoksa null.
     *
     * @return array{module_enabled: bool, checkout_ready: bool, priced_products: int|null}|null
     */
    public function reportedCommerce(): ?array
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $commerce = $payload['commerce'] ?? null;
        if (! is_array($commerce)) {
            return null;
        }

        $priced = $commerce['priced_products'] ?? null;

        return [
            'module_enabled' => ($commerce['module_enabled'] ?? false) === true,
            'checkout_ready' => ($commerce['checkout_ready'] ?? false) === true,
            'priced_products' => is_int($priced) ? $priced : null,
        ];
    }

    /**
     * Satış yapan site: E-Ticaret modülü açık ve en az bir yayında, fiyatı gösterilen ürün var.
     * Modülü açık ama fiyatsız katalog siteleri (teklif iste) e-ticaret sayılmaz.
     */
    public function isEcommerce(): bool
    {
        $commerce = $this->reportedCommerce();

        return $commerce !== null && $commerce['module_enabled'] && ($commerce['priced_products'] ?? 0) > 0;
    }

    /**
     * `shop` | `catalog` (modül açık, fiyatlı ürün yok) | `none` (modül kapalı) | `unknown` (CMS bildirmiyor).
     */
    public function commerceState(): string
    {
        $commerce = $this->reportedCommerce();

        return match (true) {
            $commerce === null => 'unknown',
            $this->isEcommerce() => 'shop',
            $commerce['module_enabled'] => 'catalog',
            default => 'none',
        };
    }

    /**
     * Coolify UI deep link. Path uses project + environment uuids, never the env/channel name.
     */
    public function coolifyUiUrl(): ?string
    {
        $connection = $this->coolifyConnection ?: CoolifyConnection::default();
        if ($connection instanceof CoolifyConnection) {
            return $connection->applicationUiUrl(
                $this->coolify_app_uuid,
                $this->coolify_project_uuid,
                $this->coolify_environment_uuid,
            );
        }

        return CoolifySetting::current()->applicationUiUrl(
            $this->coolify_app_uuid,
            null,
            $this->coolify_project_uuid,
            $this->coolify_environment_uuid,
        );
    }

    public function domains(): HasMany
    {
        return $this->hasMany(SiteDomain::class);
    }

    public function primaryDomainRecord(): HasOne
    {
        return $this->hasOne(SiteDomain::class)->where('is_primary', true);
    }

    public function isWaitingOnDns(): bool
    {
        return filled($this->temporary_domain)
            || ! CloudflareHostname::zoneIsReady($this->cloudflare_zone_status);
    }

    /**
     * Operator hostnames (no temporary preview). Primary first, then www, then aliases.
     *
     * @return list<string>
     */
    public function operatorHosts(): array
    {
        $rows = $this->relationLoaded('domains') ? $this->domains : $this->domains()->get();
        $stored = $rows
            ->where('is_temporary', false)
            ->pluck('domain')
            ->filter(fn (mixed $domain): bool => is_string($domain) && $domain !== '')
            ->map(fn (string $domain): string => CloudflareHostname::host($domain))
            ->unique()
            ->values();

        $primary = CloudflareHostname::normalize((string) $this->primary_domain);
        if ($stored->isEmpty() && $primary !== '') {
            $stored = collect([$primary, CloudflareHostname::wwwHost($primary)])->filter()->values();
        }

        $wwwOfPrimary = $primary !== '' ? CloudflareHostname::wwwHost($primary) : '';
        $ordered = [];
        if ($primary !== '' && $stored->contains($primary)) {
            $ordered[] = $primary;
        }
        if ($wwwOfPrimary !== '' && $stored->contains($wwwOfPrimary)) {
            $ordered[] = $wwwOfPrimary;
        }

        foreach ($stored as $host) {
            if (! in_array($host, $ordered, true)) {
                $ordered[] = $host;
            }
        }

        return $ordered;
    }

    /**
     * Coolify `app` domain list: comma-separated https hosts.
     */
    /**
     * Alias hosts on their own Cloudflare zone that still waits for nameservers,
     * one entry per zone so the detail page can show the NS to hand the customer.
     *
     * @return list<array{host: string, zone_status: ?string, nameservers: list<string>}>
     */
    public function aliasZonesPending(): array
    {
        $rows = $this->relationLoaded('domains') ? $this->domains : $this->domains()->get();
        $out = [];

        foreach ($rows->where('is_temporary', false)->sortBy('is_www') as $row) {
            if (! $row->zonePending()) {
                continue;
            }

            $zoneId = (string) $row->cloudflare_zone_id;
            if (isset($out[$zoneId])) {
                continue;
            }

            $ns = is_array($row->cloudflare_nameservers) ? array_values($row->cloudflare_nameservers) : [];
            $out[$zoneId] = [
                'host' => (string) $row->domain,
                'zone_status' => $row->cloudflare_zone_status,
                'nameservers' => array_values(array_filter($ns, is_string(...))),
            ];
        }

        return array_values($out);
    }

    /**
     * Last CMS mail configure outcome: none | needs_secret | failed | configured | not_pushed.
     */
    public function mailConfigureState(): string
    {
        if (blank($this->mail_server_id)) {
            return 'none';
        }

        if (! $this->hasAgentSecret()) {
            return 'needs_secret';
        }

        if ($this->mail_configure_failed_at !== null) {
            return 'failed';
        }

        if ($this->mail_configured_at !== null) {
            return 'configured';
        }

        return 'not_pushed';
    }

    /**
     * Last CMS CoMail configure outcome: none | needs_secret | failed | configured | not_pushed.
     */
    public function comailConfigureState(): string
    {
        $hasDomains = $this->relationLoaded('comailDomains')
            ? $this->comailDomains->isNotEmpty()
            : $this->comailDomains()->exists();
        if (! $hasDomains) {
            return 'none';
        }

        if (! $this->hasAgentSecret()) {
            return 'needs_secret';
        }

        if ($this->comail_configure_failed_at !== null) {
            return 'failed';
        }

        if ($this->comail_configured_at !== null) {
            return 'configured';
        }

        return 'not_pushed';
    }

    public function coolifyDomainBinding(): string
    {
        $hosts = $this->isWaitingOnDns() && filled($this->temporary_domain)
            ? [CloudflareHostname::host((string) $this->temporary_domain)]
            : $this->operatorHosts();

        return implode(',', array_values(array_filter($hosts)));
    }

    /**
     * Bound hosts that answer with a 301 to the primary (DockerImageLabels redirect routers).
     * Every operator host but the primary, unless its row turned the redirect off. Never
     * redirected: the temporary preview (and every host while the site waits on DNS: the
     * binding is then the preview alone), a host whose own Cloudflare zone still waits for
     * nameservers and Coolify's generated wildcard hosts. Nothing at all with the kill switch
     * (`ops.deamon.domain_redirects` off) or when the CMS sends the primary elsewhere
     * (canonical_host ≠ primary: Traefik and the CMS would bounce a request between them).
     * While the CMS canonical is not known yet, the www twin of the primary is left to the
     * CMS (its own twin 301). Plane's site agent keeps working on a redirected
     * agent_base_url: its paths are under `/internal/`, which the labels leave served.
     *
     * @return list<string>
     */
    public function primaryRedirectHosts(): array
    {
        return array_keys(array_filter(
            $this->primaryRedirectStates(),
            static fn (?string $reason): bool => $reason === null,
        ));
    }

    public static function domainRedirectsEnabled(): bool
    {
        return ! in_array(strtolower(trim((string) config('ops.deamon.domain_redirects', 'on'))), ['off', 'false', '0', 'no'], true);
    }

    /**
     * The CMS sends the primary to another host (its canonical_host), so no host may redirect.
     */
    public function canonicalMismatch(): bool
    {
        $canonical = CloudflareHostname::host((string) $this->cms_canonical_host);
        $primary = CloudflareHostname::normalize((string) $this->primary_domain);

        return $canonical !== '' && $primary !== '' && $canonical !== $primary;
    }

    /**
     * Every non-primary operator host => null when it is redirected, else the reason:
     * off | kill_switch | site_waiting_on_dns | canonical_mismatch | canonical_unknown |
     * zone_pending | temporary | generated | primary_not_first.
     *
     * @return array<string, string|null>
     */
    public function primaryRedirectStates(): array
    {
        $primary = CloudflareHostname::normalize((string) $this->primary_domain);
        if ($primary === '') {
            return [];
        }

        $operatorHosts = $this->operatorHosts();
        $rows = $this->relationLoaded('domains') ? $this->domains : $this->domains()->get();
        $byHost = $rows
            ->filter(static fn (mixed $row): bool => $row instanceof SiteDomain)
            ->keyBy(static fn (SiteDomain $row): string => CloudflareHostname::host((string) $row->getAttribute('domain')))
            ->all();
        $temporary = CloudflareHostname::host((string) $this->temporary_domain);

        $siteReason = match (true) {
            ! self::domainRedirectsEnabled() => 'kill_switch',
            $this->isWaitingOnDns() => 'site_waiting_on_dns',
            // The labels send redirects to the first bound host; only redirect when that is the primary.
            ($operatorHosts[0] ?? '') !== $primary => 'primary_not_first',
            $this->canonicalMismatch() => 'canonical_mismatch',
            default => null,
        };
        $canonicalKnown = CloudflareHostname::host((string) $this->cms_canonical_host) !== '';

        $states = [];
        foreach ($operatorHosts as $host) {
            if ($host === $primary) {
                continue;
            }
            $row = $byHost[$host] ?? null;
            $states[$host] = match (true) {
                $row instanceof SiteDomain && ! $row->redirectsToPrimary() => 'off',
                $host === $temporary, $row instanceof SiteDomain && $row->is_temporary => 'temporary',
                CoolifyDomainParser::isGeneratedWildcardHost($host) => 'generated',
                $siteReason !== null => $siteReason,
                $row instanceof SiteDomain && $row->zonePending() => 'zone_pending',
                ! $canonicalKnown && $host === 'www.'.$primary => 'canonical_unknown',
                default => null,
            };
        }

        return $states;
    }

    /**
     * Extra operator hosts shown on the form (not primary, not www, not temp).
     *
     * @return list<string>
     */
    public function aliasHosts(): array
    {
        $primary = CloudflareHostname::normalize((string) $this->primary_domain);

        return array_values(array_filter(
            $this->operatorHosts(),
            static function (string $host) use ($primary): bool {
                return $host !== $primary && ! str_starts_with($host, 'www.');
            },
        ));
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    public function latestDeployment(): HasOne
    {
        return $this->hasOne(Deployment::class)->latestOfMany();
    }

    /**
     * Last Coolify/Cloudflare failure, redacted. Empty when the latest deployment has no error.
     */
    public function appHealth(): SiteAppHealthReport
    {
        return SiteAppHealthReport::forDisplay($this);
    }

    public function lastFailureMessage(): ?string
    {
        $deployment = $this->relationLoaded('latestDeployment')
            ? $this->latestDeployment
            : ($this->relationLoaded('deployments')
                ? $this->deployments->sortByDesc('id')->first()
                : $this->deployments()->latest('id')->first());

        // Finished rows can still carry a stale poll-timeout message; only surface real failures.
        if (
            $deployment !== null
            && in_array($deployment->status, [DeploymentStatus::Failed, DeploymentStatus::Cancelled], true)
            && filled($deployment->error_message)
        ) {
            return trim((string) $deployment->error_message);
        }

        // A successful latest deploy means the site recovered; ignore older audit errors for the banner.
        if ($deployment?->status === DeploymentStatus::Finished) {
            return null;
        }

        $audit = $this->auditLogs()
            ->whereIn('action', ['site.provision_failed', 'site.channel_switch_failed'])
            ->latest('id')
            ->first();

        $detail = is_array($audit?->after) ? trim((string) ($audit->after['error'] ?? '')) : '';

        return $detail !== '' ? $detail : null;
    }

    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject');
    }

    public function themeInstallations(): HasMany
    {
        return $this->hasMany(SiteThemeInstallation::class);
    }

    public function activeThemeInstallation(): HasOne
    {
        return $this->hasOne(SiteThemeInstallation::class)->where('is_active', true);
    }

    public function allowedThemes(): BelongsToMany
    {
        return $this->belongsToMany(Theme::class, 'theme_site_access')->withTimestamps();
    }

    public function canTransitionTo(SiteStatus $next): bool
    {
        $current = $this->status ?? SiteStatus::Draft;

        return $current->canTransitionTo($next);
    }

    public function transitionTo(SiteStatus $next): void
    {
        if (! $this->canTransitionTo($next)) {
            $from = ($this->status ?? SiteStatus::Draft)->value;

            throw new LogicException("Cannot transition site status from [{$from}] to [{$next->value}].");
        }

        $this->status = $next;
    }

    public function canBeProvisioned(): bool
    {
        return in_array($this->status, [SiteStatus::Draft, SiteStatus::Error], true);
    }

    public function canBeActivated(): bool
    {
        return $this->canStartCoolify();
    }

    public function canBeDeactivated(): bool
    {
        return $this->canStopCoolify();
    }

    public function canSwitchChannel(): bool
    {
        if (blank($this->coolify_app_uuid)) {
            return false;
        }

        return in_array($this->status, [SiteStatus::Active, SiteStatus::Error], true);
    }

    public function canStartCoolify(): bool
    {
        return filled($this->coolify_app_uuid) && $this->status === SiteStatus::Stopped;
    }

    public function canStopCoolify(): bool
    {
        return filled($this->coolify_app_uuid) && $this->status === SiteStatus::Active;
    }

    /**
     * Coolify accepts docker_compose_domains only after compose is loaded from a
     * real deploy. Draft / provisioning / failed-provision sites must not PATCH.
     */
    public function canBindCoolifyDomains(): bool
    {
        if (blank($this->coolify_app_uuid)) {
            return false;
        }

        $status = $this->status instanceof SiteStatus
            ? $this->status
            : SiteStatus::tryFrom((string) $this->status);

        return in_array($status, [
            SiteStatus::Active,
            SiteStatus::Deploying,
            SiteStatus::Stopped,
        ], true);
    }

    /**
     * Plane deploys this site after a green CI run; Coolify auto-deploy is off.
     */
    public function usesCiGate(): bool
    {
        return $this->deploy_gate === DeployGate::Ci;
    }

    /**
     * Coolify builds a fixed commit instead of the branch HEAD (last known mirror).
     */
    public function hasPinnedCommit(): bool
    {
        return trim((string) $this->coolify_pinned_sha) !== '';
    }

    /**
     * The pin is an operator's choice (Commite geç, rollback to the last good
     * commit), not a release pin: CI rollouts leave the site alone.
     */
    public function holdsPinnedCommit(): bool
    {
        return $this->hasPinnedCommit() && (bool) $this->coolify_pin_held;
    }

    public function hasAgentSecret(): bool
    {
        $raw = $this->getRawOriginal('agent_secret_encrypted');
        if (is_string($raw) && $raw !== '') {
            return true;
        }

        $attribute = $this->attributes['agent_secret_encrypted'] ?? null;

        return is_string($attribute) && $attribute !== '';
    }

    public function hasHostingerMailOrder(): bool
    {
        if ($this->relationLoaded('mailBindings') && $this->mailBindings->isNotEmpty()) {
            return true;
        }

        return filled($this->hostinger_order_id) && filled($this->mail_domain);
    }

    /**
     * @return list<string>
     */
    public function mailDomains(): array
    {
        if ($this->relationLoaded('mailBindings') && $this->mailBindings->isNotEmpty()) {
            return $this->mailBindings
                ->pluck('mail_domain')
                ->filter()
                ->map(static fn (mixed $domain): string => strtolower(trim((string) $domain)))
                ->unique()
                ->values()
                ->all();
        }

        $domain = strtolower(trim((string) ($this->mail_domain ?? '')));

        return $domain === '' ? [] : [$domain];
    }

    public function resolvedAgentBaseUrl(): ?string
    {
        $base = trim((string) ($this->agent_base_url ?? ''));
        if ($base !== '') {
            return rtrim($base, '/');
        }

        $host = trim((string) ($this->primary_domain ?? ''));
        if ($host === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $host) === 1) {
            return rtrim($host, '/');
        }

        return 'https://'.rtrim($host, '/');
    }

    public function identityMarkLetter(): string
    {
        $source = trim((string) $this->name);
        if ($source === '') {
            $source = trim((string) $this->primary_domain);
        }

        return IdentityMark::letter($source);
    }

    public function liveHttpLabel(): string
    {
        if ($this->last_live_checked_at === null || $this->last_live_http_status === null) {
            return __('ops.none');
        }

        $status = (int) $this->last_live_http_status;
        if ($status === 0) {
            return __('sites.live.down');
        }

        return (string) $status;
    }

    public function liveHttpTone(): string
    {
        $status = $this->last_live_http_status;
        if ($this->last_live_checked_at === null || $status === null) {
            return 'unknown';
        }

        $status = (int) $status;
        if ($status >= 200 && $status < 400) {
            return 'ok';
        }
        if ($status === 404) {
            return 'needs_secret';
        }

        return 'unhealthy';
    }

    /**
     * CMS publish state, or null when the agent has never reported one.
     */
    public function publishStatus(): ?CmsPublishStatus
    {
        return $this->cms_site_status instanceof CmsPublishStatus
            ? $this->cms_site_status
            : CmsPublishStatus::tryFrom((string) $this->cms_site_status);
    }

    public function publishLabel(): string
    {
        return $this->publishStatus()?->label() ?? __('sites.publish.states.unknown');
    }

    public function publishTone(): string
    {
        return $this->publishStatus()?->tone() ?? 'unknown';
    }

    /**
     * Publish state can only be changed through the signed agent, so a site with
     * no secret has no write path — the operator has to inject one first.
     */
    public function canChangePublishStatus(): bool
    {
        return $this->hasAgentSecret() && $this->resolvedAgentBaseUrl() !== null;
    }

    /**
     * True when the reported CMS keeps site edits on theme merge and accepts overwrite.
     * An unknown version is treated as old: a wrong "yes" loses the owner's edits.
     */
    public function supportsEditSafeThemeSync(): bool
    {
        $reported = $this->reportedDeamonVersion();
        if ($reported === null) {
            return false;
        }

        return version_compare(
            ltrim($reported, 'vV'),
            ControlPlaneAgentContract::THEME_SYNC_EDIT_SAFE_VERSION,
            '>=',
        );
    }

    /**
     * True when the reported CMS keeps site-edited theme files on `/themes/update`.
     * Unknown version counts as old, same as supportsEditSafeThemeSync().
     */
    public function keepsThemeFileCustomizationsOnUpdate(): bool
    {
        $reported = $this->reportedDeamonVersion();
        if ($reported === null) {
            return false;
        }

        return version_compare(
            ltrim($reported, 'vV'),
            ControlPlaneAgentContract::THEME_UPDATE_KEEPS_CUSTOMIZATIONS_VERSION,
            '>=',
        );
    }

    public function reportedDeamonVersion(): ?string
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $version = $payload['deamon_version'] ?? $payload['version'] ?? null;
        if (! is_string($version) || trim($version) === '') {
            return null;
        }

        return trim($version);
    }

    /**
     * Plane installation wins; otherwise the last signed health payload.
     */
    public function reportedActiveThemeId(): ?string
    {
        $installed = $this->activeThemeInstallation?->theme?->theme_id;
        if (is_string($installed) && trim($installed) !== '') {
            return trim($installed);
        }

        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $reported = $payload['active_theme_id'] ?? null;
        if (! is_string($reported) || trim($reported) === '') {
            return null;
        }

        return trim($reported);
    }

    /**
     * @return 'installation'|'health'|null
     */
    public function reportedThemeSource(): ?string
    {
        $installed = $this->activeThemeInstallation?->theme?->theme_id;
        if (is_string($installed) && trim($installed) !== '') {
            return 'installation';
        }

        return $this->reportedActiveThemeId() !== null ? 'health' : null;
    }

    /**
     * What the Sites list shows beside a Git theme: the catalog tag when the pin is
     * the tagged head, a version-shaped ref as is, otherwise ref plus short SHA.
     */
    public function activeThemeVersionLabel(): ?string
    {
        $installation = $this->activeThemeInstallation;
        if ($installation === null) {
            return null;
        }

        $theme = $installation->theme;
        $sha = trim((string) $installation->pinned_sha);
        $ref = trim((string) $installation->ref);

        if ($theme !== null && filled($theme->latest_tag) && $sha !== '' && $sha === (string) $theme->latest_sha) {
            return (string) $theme->latest_tag;
        }

        if (preg_match('/^v?\d+(\.\d+)*/', $ref) === 1) {
            return $ref;
        }

        if ($sha !== '') {
            return ($ref !== '' ? $ref.'@' : '').substr($sha, 0, 7);
        }

        return $ref !== '' ? $ref : null;
    }

    /**
     * The catalog head moved past the commit this site is pinned to.
     */
    public function hasThemeUpdate(): bool
    {
        $installation = $this->activeThemeInstallation;
        $latest = (string) ($installation?->theme?->latest_sha ?? '');

        // latest_sha is the default branch's head; a branch/tag/commit install is not behind it.
        return $latest !== ''
            && $installation?->tracksDefaultRef() === true
            && $latest !== (string) $installation->pinned_sha;
    }

    public function healthReportedThemeId(): ?string
    {
        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        $reported = $payload['active_theme_id'] ?? null;
        if (! is_string($reported) || trim($reported) === '') {
            return null;
        }

        return trim($reported);
    }

    public const DOCKERFILE_BUILD_PACK_MARKER = 'dockerfile_build_pack';

    /**
     * Deploy-state list filters. `failed` is the set the fleet failed-deploy card
     * counts, so «Tümünü gör» lands on exactly the sites behind that number.
     *
     * @var list<string>
     */
    public const DEPLOY_FILTERS = ['failed'];

    /**
     * Agent-secret list filters. `missing` / `unverified` / `ok` are the three
     * buckets the fleet card counts, so «Tümünü gör» lands on exactly those sites.
     *
     * @var list<string>
     */
    public const AGENT_FILTERS = ['missing', 'unverified', 'ok'];

    /**
     * Build-pack list filters. `dockerfile` is the leftover set the fleet
     * attention card lists, so the built-in «Dockerfile kalanları» view lands
     * on exactly those sites.
     *
     * @var list<string>
     */
    public const PACK_FILTERS = ['dockerfile'];

    /**
     * Agent-health list filters. `unhealthy` is the set the fleet unhealthy
     * card counts, so «Tümünü gör» lands on exactly those sites.
     *
     * @var list<string>
     */
    public const HEALTH_FILTERS = ['unhealthy'];

    /**
     * App-health list filters. `issues` is the set the header Fix App issues
     * menu can drill into — sites with at least one needed fix.
     *
     * @var list<string>
     */
    public const APP_FILTERS = ['issues'];

    /**
     * Theme-source list filters. `git` is a Plane-managed install from the Git
     * catalog, `outdated` the subset whose pinned commit trails the catalog head,
     * `reported` a theme the CMS reports that Plane did not install, `none` no theme.
     *
     * @var list<string>
     */
    public const THEME_FILTERS = ['git', 'outdated', 'reported', 'none'];

    /**
     * A single catalog theme id (`themes.theme_id`) or a CMS-reported
     * `active_theme_id`. Free-form, so only the shape is checked.
     */
    public const THEME_ID_FILTER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/';

    /**
     * CMS-version list filters. `outdated` is a reported Deamon version below the
     * newest version reported anywhere in the fleet; `unknown` no version reported.
     *
     * @var list<string>
     */
    public const CMS_FILTERS = ['outdated', 'unknown'];

    /**
     * Coolify auto-deploy mirror filters (`sites.coolify_auto_deploy`, null is
     * unknown). `pinned` is a site Coolify builds from a fixed commit.
     *
     * @var list<string>
     */
    public const AUTO_DEPLOY_FILTERS = ['on', 'off', 'unknown', 'pinned'];

    /**
     * A Coolify server uuid (`sites.coolify_server_uuid`).
     */
    public const SERVER_FILTER_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /**
     * Health-freshness list filters. `stale` is no signed health result, or none
     * newer than STALE_HEALTH_HOURS.
     *
     * @var list<string>
     */
    public const STALE_FILTERS = ['stale'];

    /**
     * Arama & Analitik (Plane desired state in `site_search_integrations`):
     * no Search Console verification, no GA4/GTM, or the last push failed.
     *
     * @var list<string>
     */
    public const ANALYTICS_FILTERS = ['gsc_missing', 'measurement_missing', 'push_failed'];

    /**
     * A site tag id (`site_tags.id`), or `none` for sites without any tag.
     */
    public const TAG_FILTER_PATTERN = '/^(none|[0-9a-z]{26})$/';

    /**
     * Importance list filters: the SiteImportance keys plus `flagged`, every
     * site above normal — the set the "important sites" tile counts.
     *
     * @var list<string>
     */
    public const IMPORTANCE_FILTERS = ['flagged', 'critical', 'important', 'normal'];

    /**
     * E-ticaret list filters, the values of commerceState(): `shop` sells priced
     * products, `catalog` has the module on without prices, `none` module off,
     * `unknown` the CMS does not report it yet.
     *
     * @var list<string>
     */
    public const COMMERCE_FILTERS = ['shop', 'catalog', 'none', 'unknown'];

    public const STALE_HEALTH_HOURS = 24;

    /**
     * Coolify fleet import writes this marker into notes when build_pack is dockerfile.
     */
    public function hasDockerfileBuildPackWarning(): bool
    {
        return str_contains((string) $this->notes, self::DOCKERFILE_BUILD_PACK_MARKER);
    }

    /**
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeWithDockerfileBuildPackWarning(Builder $query): Builder
    {
        return $query->where('notes', 'like', '%'.self::DOCKERFILE_BUILD_PACK_MARKER.'%');
    }

    /**
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeMatchingListFilters(
        Builder $query,
        string $search = '',
        string $channel = '',
        string $status = '',
        string $publish = '',
        string $deploy = '',
        string $agent = '',
        string $pack = '',
        string $health = '',
        string $app = '',
        string $theme = '',
        string $themeId = '',
        string $cms = '',
        string $autoDeploy = '',
        string $server = '',
        string $stale = '',
        string $analytics = '',
        string $tag = '',
        string $importance = '',
        string $commerce = '',
    ): Builder {
        $allowedChannels = config('ops.channels', []);
        $channel = in_array($channel, $allowedChannels, true) ? $channel : '';
        $status = in_array($status, SiteStatus::values(), true) ? $status : '';
        $publish = in_array($publish, [...CmsPublishStatus::values(), 'unknown'], true) ? $publish : '';
        $deploy = in_array($deploy, self::DEPLOY_FILTERS, true) ? $deploy : '';
        $agent = in_array($agent, self::AGENT_FILTERS, true) ? $agent : '';
        $pack = in_array($pack, self::PACK_FILTERS, true) ? $pack : '';
        $health = in_array($health, self::HEALTH_FILTERS, true) ? $health : '';
        $app = in_array($app, self::APP_FILTERS, true) ? $app : '';
        $theme = in_array($theme, self::THEME_FILTERS, true) ? $theme : '';
        $themeId = preg_match(self::THEME_ID_FILTER_PATTERN, $themeId) === 1 ? $themeId : '';
        $cms = in_array($cms, self::CMS_FILTERS, true) ? $cms : '';
        $autoDeploy = in_array($autoDeploy, self::AUTO_DEPLOY_FILTERS, true) ? $autoDeploy : '';
        $server = preg_match(self::SERVER_FILTER_PATTERN, $server) === 1 ? $server : '';
        $stale = in_array($stale, self::STALE_FILTERS, true) ? $stale : '';
        $analytics = in_array($analytics, self::ANALYTICS_FILTERS, true) ? $analytics : '';
        $tag = preg_match(self::TAG_FILTER_PATTERN, $tag) === 1 ? $tag : '';
        $importance = in_array($importance, self::IMPORTANCE_FILTERS, true) ? $importance : '';
        $commerce = in_array($commerce, self::COMMERCE_FILTERS, true) ? $commerce : '';

        if ($commerce !== '') {
            $query->whereIn('id', self::idsMatchingCommerceFilter($commerce));
        }

        if ($tag === 'none') {
            $query->whereDoesntHave('tags');
        } elseif ($tag !== '') {
            $query->whereHas('tags', static fn (Builder $tags): Builder => $tags->where('site_tags.id', $tag));
        }

        if ($importance === 'flagged') {
            $query->where('importance', '>', SiteImportance::Normal->value);
        } elseif ($importance !== '') {
            $query->where('importance', (SiteImportance::fromKey($importance) ?? SiteImportance::Normal)->value);
        }

        if ($search !== '') {
            $term = addcslashes($search, '%_\\');
            /*
             * The operator pastes whatever they have in hand: a www host, an alias, the
             * temporary preview host, or the Coolify app uuid. `site_domains` carries every
             * host, so it is reached with an exists subquery — a join would return the same
             * site once per matching alias.
             */
            $query->where(function (Builder $builder) use ($term, $search): void {
                $builder->where('name', 'like', "%{$term}%")
                    ->orWhere('slug', 'like', "%{$term}%")
                    ->orWhere('primary_domain', 'like', "%{$term}%")
                    ->orWhereHas('domains', function (Builder $domains) use ($term): void {
                        $domains->where('domain', 'like', "%{$term}%");
                    })
                    ->orWhere('coolify_app_uuid', $search);
            });
        }

        if ($channel !== '') {
            $query->where('channel', $channel);
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($publish === 'unknown') {
            $query->whereNull('cms_site_status');
        } elseif ($publish !== '') {
            $query->where('cms_site_status', $publish);
        }

        if ($deploy === 'failed') {
            // `whereHas`, not a join: a site with five failed retries is one row.
            $query->whereHas('deployments', static fn (Builder $deployments): Builder => $deployments->failedInWindow());
        }

        if ($agent === 'missing') {
            $query->missingAgentSecret();
        } elseif ($agent === 'unverified') {
            $query->unverifiedAgentSecret();
        } elseif ($agent === 'ok') {
            $query->verifiedAgentSecret();
        }

        if ($pack === 'dockerfile') {
            $query->withDockerfileBuildPackWarning();
        }

        if ($health === 'unhealthy') {
            $query->unhealthy();
        }

        if ($app === 'issues') {
            $query->withAppIssues();
        }

        if ($theme === 'git') {
            $query->whereHas('activeThemeInstallation');
        } elseif ($theme === 'outdated') {
            $query->whereHas('activeThemeInstallation', static function (Builder $installation): void {
                $installation->whereHas('theme', static function (Builder $themes): void {
                    $themes->whereNotNull('themes.latest_sha')
                        ->where(static function (Builder $behind): void {
                            $behind->whereNull('site_theme_installations.pinned_sha')
                                ->orWhereColumn('themes.latest_sha', '!=', 'site_theme_installations.pinned_sha');
                        });
                });
            });
        } elseif ($theme === 'reported') {
            $query->whereDoesntHave('activeThemeInstallation')
                ->whereNotNull('last_health_payload->active_theme_id');
        } elseif ($theme === 'none') {
            $query->whereDoesntHave('activeThemeInstallation')
                ->whereNull('last_health_payload->active_theme_id');
        }

        if ($themeId !== '') {
            // Either source counts: the Plane install, or what the CMS says is active.
            $query->where(static function (Builder $uses) use ($themeId): void {
                $uses->whereHas('activeThemeInstallation.theme', static function (Builder $themes) use ($themeId): void {
                    $themes->where('themes.theme_id', $themeId);
                })->orWhere('last_health_payload->active_theme_id', $themeId);
            });
        }

        if ($cms !== '') {
            $query->whereIn('id', self::idsMatchingCmsFilter($cms));
        }

        if ($autoDeploy === 'on') {
            $query->where('coolify_auto_deploy', true);
        } elseif ($autoDeploy === 'off') {
            $query->where('coolify_auto_deploy', false);
        } elseif ($autoDeploy === 'unknown') {
            $query->whereNull('coolify_auto_deploy');
        } elseif ($autoDeploy === 'pinned') {
            $query->whereNotNull('coolify_pinned_sha');
        }

        if ($server !== '') {
            // Coolify server uuids are random per instance, so the uuid alone
            // identifies the server even with several Coolify connections.
            $query->where('coolify_server_uuid', $server);
        }

        if ($analytics === 'gsc_missing') {
            $query->whereDoesntHave('searchIntegration', static function (Builder $search): void {
                $search->where(static function (Builder $has): void {
                    $has->where('google_verification', '!=', '')->orWhere('google_file_token', '!=', '');
                });
            });
        } elseif ($analytics === 'measurement_missing') {
            $query->whereDoesntHave('searchIntegration', static function (Builder $search): void {
                $search->where(static function (Builder $measures): void {
                    $measures->where(static fn (Builder $ga4): Builder => $ga4->where('google_mode', 'ga4')->where('ga4_id', '!=', ''))
                        ->orWhere(static fn (Builder $gtm): Builder => $gtm->where('google_mode', 'gtm')->where('gtm_id', '!=', ''));
                });
            });
        } elseif ($analytics === 'push_failed') {
            $query->whereHas('searchIntegration', static function (Builder $search): void {
                $search->whereNotNull('push_failed_at')
                    ->where(static function (Builder $after): void {
                        $after->whereNull('pushed_at')->orWhereColumn('push_failed_at', '>', 'pushed_at');
                    });
            });
        }

        if ($stale === 'stale') {
            $query->where(static function (Builder $old): void {
                $old->whereNull('last_health_at')
                    ->orWhere('last_health_at', '<', now()->subHours(self::STALE_HEALTH_HOURS));
            });
        }

        return $query;
    }

    /**
     * The commerce state lives in the health JSON (booleans and a count), which
     * SQLite and MySQL compare differently; the fleet is small, so read it in PHP
     * with commerceState() and the badge and the filter always agree.
     *
     * @return list<string>
     */
    private static function idsMatchingCommerceFilter(string $commerce): array
    {
        $ids = [];
        // withTrashed: the archived list filters too; the outer query decides what is shown.
        foreach (self::withTrashed()->get(['id', 'last_health_payload']) as $site) {
            if ($site->commerceState() === $commerce) {
                $ids[] = (string) $site->id;
            }
        }

        return $ids;
    }

    /**
     * Reported Deamon version per site plus the newest one in the fleet, from a
     * single query. The version sits in a JSON string ("1.2.32", "v1.2.32"), so
     * SQL cannot order it; `version_compare` in PHP can. Reads the same payload
     * keys as reportedDeamonVersion(), so the filter agrees with the version pill.
     *
     * @return array{newest: ?string, versions: array<string, ?string>}
     */
    public static function reportedDeamonVersions(): array
    {
        $versions = [];
        $channels = [];
        $newest = null;
        $newestByChannel = [];

        foreach (self::query()->get(['id', 'channel', 'last_health_payload']) as $site) {
            $version = $site->reportedDeamonVersion();
            $version = $version === null ? null : ltrim($version, 'vV');
            $channel = (string) ($site->channel?->value ?? $site->channel ?? '');
            $versions[(string) $site->getKey()] = $version;
            $channels[(string) $site->getKey()] = $channel;

            if ($version === null) {
                continue;
            }
            if ($newest === null || version_compare($version, $newest, '>')) {
                $newest = $version;
            }
            if (! isset($newestByChannel[$channel]) || version_compare($version, $newestByChannel[$channel], '>')) {
                $newestByChannel[$channel] = $version;
            }
        }

        return [
            'newest' => $newest,
            'newest_by_channel' => $newestByChannel,
            'versions' => $versions,
            'channels' => $channels,
        ];
    }

    /**
     * `outdated` compares each site with the newest version on its own branch:
     * an alpha release must not mark every main site as behind.
     *
     * @return list<string>
     */
    private static function idsMatchingCmsFilter(string $cms): array
    {
        $fleet = self::reportedDeamonVersions();

        $ids = [];
        foreach ($fleet['versions'] as $id => $version) {
            $baseline = $fleet['newest_by_channel'][$fleet['channels'][$id]] ?? null;
            $matches = $cms === 'unknown'
                ? $version === null
                : $version !== null && $baseline !== null && version_compare($version, $baseline, '<');

            if ($matches) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * Fleet unhealthy KPI and `/sites?health=unhealthy`. One SQL predicate:
     * persisted verdict, status=error, stored agent-fail signals, or stale.
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeUnhealthy(Builder $query): Builder
    {
        return SiteFilterVerdict::constrainUnhealthy($query);
    }

    /**
     * Sites whose last inspect/health write left at least one needed App fix.
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeWithAppIssues(Builder $query): Builder
    {
        return $query->where('app_has_issues', true);
    }

    /**
     * Plane has no CONTROL_PLANE_AGENT_SECRET stored for this site.
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeMissingAgentSecret(Builder $query): Builder
    {
        // Encrypted column: a stored secret is ciphertext, never ''. Null is the
        // only "no secret" row import and draft-create leave behind.
        return $query->whereNull('agent_secret_encrypted');
    }

    /**
     * An HTTP 200 that proves nothing about the secret: the proxy or the CMS
     * answered with a web page, not the signed agent route.
     *
     * @var list<string>
     */
    public const UNVERIFIED_200_REASONS = [
        AgentHealthReason::AgentNotRegistered,
        AgentHealthReason::ProxyFallback,
        AgentHealthReason::HttpError,
    ];

    /**
     * A stored secret the CMS has accepted: status=ok, or a JSON 200 from the
     * signed agent route (a web page answering 200 does not count).
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeVerifiedAgentSecret(Builder $query): Builder
    {
        return $query->whereNotNull('agent_secret_encrypted')
            ->where(function (Builder $verified): void {
                $verified->where('last_health_payload->status', AgentHealthStatus::Ok)
                    ->orWhere(function (Builder $http): void {
                        $http->where('last_health_payload->http_status', 200)
                            ->where(function (Builder $reason): void {
                                $reason->whereNull('last_health_payload->reason')
                                    ->orWhereNotIn('last_health_payload->reason', self::UNVERIFIED_200_REASONS);
                            });
                    });
            });
    }

    /**
     * A stored secret the CMS has not accepted yet (see scopeVerifiedAgentSecret).
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeUnverifiedAgentSecret(Builder $query): Builder
    {
        return $query->whereNotNull('agent_secret_encrypted')
            ->where(function (Builder $status): void {
                $status->whereNull('last_health_payload->status')
                    ->orWhere('last_health_payload->status', '!=', AgentHealthStatus::Ok);
            })
            ->where(function (Builder $unverified): void {
                $unverified->whereNull('last_health_payload->http_status')
                    ->orWhere('last_health_payload->http_status', '!=', 200)
                    ->orWhereIn('last_health_payload->reason', self::UNVERIFIED_200_REASONS);
            });
    }

    /**
     * @return 'missing'|'unverified'|'ok'
     */
    public function agentSecretFleetState(): string
    {
        if (! $this->hasAgentSecret()) {
            return 'missing';
        }

        return $this->agentSecretIsVerified() ? 'ok' : 'unverified';
    }

    /**
     * The CMS accepted this secret: status=ok, or a JSON 200 from the agent
     * route. A web page answering 200 (agent route missing, proxy placeholder)
     * does not verify anything.
     */
    public function agentSecretIsVerified(): bool
    {
        if (! $this->hasAgentSecret()) {
            return false;
        }

        $payload = is_array($this->last_health_payload) ? $this->last_health_payload : [];
        if (($payload['status'] ?? null) === AgentHealthStatus::Ok) {
            return true;
        }

        return (int) ($payload['http_status'] ?? 0) === 200
            && ! in_array($payload['reason'] ?? null, self::UNVERIFIED_200_REASONS, true);
    }

    /**
     * Why this row is in a search result when its visible identity does not contain
     * the term: an alias host, or the Coolify app uuid that was pasted. Returns
     * `null` when the match is already on screen, so the row stays quiet.
     *
     * @return array{type: 'alias'|'uuid', value: string}|null
     */
    public function searchMatchReason(string $search): ?array
    {
        $term = mb_strtolower(trim($search));
        if ($term === '') {
            return null;
        }

        foreach ([$this->name, $this->slug, $this->primary_domain] as $visible) {
            if (str_contains(mb_strtolower((string) $visible), $term)) {
                return null;
            }
        }

        if (filled($this->coolify_app_uuid) && mb_strtolower((string) $this->coolify_app_uuid) === $term) {
            return ['type' => 'uuid', 'value' => (string) $this->coolify_app_uuid];
        }

        $rows = $this->relationLoaded('domains') ? $this->domains : $this->domains()->get();
        foreach ($rows as $row) {
            $host = (string) $row->domain;
            if ($host !== '' && str_contains(mb_strtolower($host), $term)) {
                return ['type' => 'alias', 'value' => $host];
            }
        }

        return null;
    }

    public function clearDockerfileBuildPackWarning(): void
    {
        $notes = (string) $this->notes;
        $pattern = '/(?:^|\n)\[import\]\s*'.preg_quote(self::DOCKERFILE_BUILD_PACK_MARKER, '/').':[^\n]*/';
        $cleaned = trim((string) preg_replace($pattern, '', $notes));
        $this->notes = $cleaned === '' ? null : $cleaned;
    }
}
