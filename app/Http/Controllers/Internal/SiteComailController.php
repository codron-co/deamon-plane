<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MailServer;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Billing\MailBilling;
use App\Services\Comail\ComailAutoreply;
use App\Services\Comail\ComailCollector;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailDns;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Comail\ComailException;
use App\Services\Comail\ComailForward;
use App\Services\Comail\ComailLimits;
use App\Services\Comail\ComailMailboxActions;
use App\Services\Comail\ComailMailboxService;
use App\Services\Comail\ComailPackageLock;
use App\Services\Comail\ComailSiteConfigurer;
use App\Services\Comail\ComailSmtpCredentials;
use App\Services\Comail\ComailWebmailHost;
use App\Services\Comail\ComailWebmailSso;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use App\Services\Comail\PublicMailHost;
use App\Services\Hostinger\HostingerMailClient;
use App\Services\Hostinger\HostingerMailException;
use App\Services\MailCustomers\MailActor;
use App\Services\MailCustomers\MailPasswordLinks;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * CMS → Plane CoMail API (`/internal/site/v1/comail/*`), signed per site like
 * the Hostinger proxy (EnsureSiteMailSignature). The mailcow key never leaves
 * Plane. Every object is checked against the calling site's CoMail domains
 * (its own plus, in a share group, those of the other sites in the group) and
 * every create/edit against the package of the site that owns the domain.
 * Domain management (add/remove, DNS, MX, H-Posta) stays with the owner. Errors: `{error, message}` with a
 * Turkish message; passwords are never echoed, logged or audited.
 */
class SiteComailController extends Controller
{
    private const LOCAL_PART = '/\A[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?\z/';

    /** IMAP, plain or STARTTLS, and IMAPS. */
    private const MIGRATION_PORTS = [143, 993];

    private const MIGRATIONS_PER_MAILBOX = 3;

    /** Lowest ceiling of active migrations for one customer, else twice the package's mailboxes. */
    private const MIGRATIONS_PER_SITE = 5;

    private const HOSTNAME = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/';

    public function __construct(
        private readonly ComailLimits $limits,
        private readonly ComailDns $dns,
        private readonly ComailDomainProvisioner $provisioner,
        private readonly ComailSiteConfigurer $configurer,
        private readonly ComailWebmailSso $sso,
        private readonly MailBilling $billing,
        private readonly ComailWebmailHost $webmailHost,
        private readonly ComailMailboxService $mailboxes,
        private readonly ComailCollector $collector,
        private readonly MailPasswordLinks $passwordLinks,
        private readonly ComailPackageLock $lock,
    ) {}

    // ── Overview ────────────────────────────────────────────────────────

    public function overview(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory, MailServer $server): JsonResponse {
            $host = $server->comailHostname();
            $base = $server->comailBaseUrl();
            $domains = $site->comailDomains()->get();
            $taken = $domains->pluck('domain')->all();

            $package = $this->limits->package($site);
            $usage = $this->limits->usage($directory->own());
            $subscription = $this->billing->subscriptionState($site);

            return $this->ok([
                'package' => $package->toLimitsArray(),
                'usage' => $usage,
                // v2: more than the package allows (downgrade/expiry); new objects are refused.
                'over_limit' => $this->limits->overLimit($package, $usage),
                'subscription' => $subscription['status'] === null ? null : [
                    'status' => $subscription['status'],
                    'period' => $subscription['period'],
                    'period_end' => $subscription['period_end'],
                    'grace_ends_at' => $subscription['grace_ends_at'],
                ],
                // The web root opens Roundcube (the inbox); /?panel=1 is the mail
                // user panel (spam filter, app passwords, 2FA). The inbox link
                // prefers the primary domain's own mail.<domain> when usable.
                'webmail_url' => $this->overviewWebmailUrl($server, $domains),
                'panel_url' => $base.'/?panel=1',
                'client' => [
                    'imap' => ['host' => $host, 'port' => 993, 'security' => 'SSL'],
                    'pop3' => ['host' => $host, 'port' => 995, 'security' => 'SSL'],
                    'smtp' => ['host' => $host, 'port' => 465, 'security' => 'SSL'],
                    'smtp_alt' => ['host' => $host, 'port' => 587, 'security' => 'STARTTLS'],
                    'managesieve' => ['host' => $host, 'port' => 4190, 'security' => 'STARTTLS'],
                ],
                // Own domains, then the share group's (`shared: true`, managed by `owner_site`).
                'domains' => array_merge(
                    $domains->map(fn (SiteComailDomain $row): array => $this->domainRow($row))->values()->all(),
                    $this->sharedDomainRows($site),
                ),
                'available_domains' => array_values(array_diff(ComailDomainProvisioner::eligibleHosts($site), $taken)),
            ]);
        });
    }

    // ── Domains ─────────────────────────────────────────────────────────

    public function storeDomain(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): JsonResponse {
            $data = $this->validated($request, [
                'domain' => ['required', 'string', 'max:253'],
            ]);
            $domain = strtolower(trim((string) $data['domain']));
            if (ComailDirectory::sharedOwnerId($site, $domain) !== null) {
                throw ComailException::domainNotOwned();
            }

            $existing = $site->comailDomains()->where('domain', $domain)->first();
            if ($existing instanceof SiteComailDomain && $existing->isActive()) {
                return $this->ok($this->domainRow($existing));
            }

            if (! in_array($domain, ComailDomainProvisioner::eligibleHosts($site), true)) {
                throw ComailException::domainNotOwned();
            }
            if (! $existing instanceof SiteComailDomain) {
                $this->limits->assertCanAddDomain($site);
            }

            $primary = $site->comailDomains()->where('is_primary', true)->doesntExist()
                && ComailDomainProvisioner::primaryHost($site) === $domain;
            $row = $this->provisioner->ensure($site, $domain, $primary, countPrimary: true);
            $this->applyDnsQuietly($row);
            $this->configurer->queue($site);

            $this->audit($site, $request, 'comail.domain_added', ['domain' => $domain]);

            return $this->ok($this->domainRow($row->fresh() ?? $row), 201);
        });
    }

    public function destroyDomain(Request $request, string $domain): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory, MailServer $server) use ($request, $domain): JsonResponse {
            $row = $this->ownedDomain($site, $domain);
            if ($row->is_primary) {
                throw ComailException::validation('Birincil alan adı E-posta’dan kaldırılamaz.');
            }

            $client = $directory->client;
            if ($row->isActive() && $client->mailboxes($row->domain) !== []) {
                throw new ComailException('domain_has_mailboxes', 'Bu alan adında posta kutusu var; önce posta kutularını silin.');
            }

            $this->provisioner->remove($row, $client);
            $this->configurer->queue($site);
            $this->audit($site, $request, 'comail.domain_removed', ['domain' => $row->domain]);

            return $this->ok([]);
        });
    }

    public function dns(Request $request, string $domain): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($domain): JsonResponse {
            return $this->ok($this->dns->check($this->ownedDomain($site, $domain)));
        });
    }

    public function applyDns(Request $request, string $domain): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request, $domain): JsonResponse {
            $row = $this->ownedDomain($site, $domain);
            $result = $this->dns->apply($row);
            $this->audit($site, $request, 'comail.dns_applied', ['domain' => $row->domain]);

            return $this->ok($result);
        });
    }

    public function activate(Request $request, string $domain): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request, $domain): JsonResponse {
            $row = $this->ownedDomain($site, $domain);
            $result = $this->dns->activate($row);
            $this->audit($site, $request, 'comail.mx_activated', ['domain' => $row->domain]);

            return $this->ok($result);
        });
    }

    // ── Mailboxes ───────────────────────────────────────────────────────

    public function mailboxes(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory): JsonResponse {
            return $this->ok([
                'mailboxes' => array_map(fn (array $row): array => $this->mailboxRow($row), $directory->mailboxes()),
            ]);
        });
    }

    public function storeMailbox(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request): JsonResponse {
            $request->merge([
                'local_part' => strtolower(trim((string) $request->input('local_part', ''))),
                'domain' => strtolower(trim((string) $request->input('domain', ''))),
            ]);
            $data = $this->validated($request, [
                'local_part' => ['required', 'string', 'max:64', 'regex:'.self::LOCAL_PART],
                'domain' => ['required', 'string', 'max:253'],
                'name' => ['nullable', 'string', 'max:255'],
                'password' => ['required', 'string', 'min:6', 'max:128'],
                'quota_mb' => ['nullable', 'integer', 'min:1'],
                'force_password_change' => ['sometimes', 'boolean'],
                'send_welcome' => ['sometimes', 'boolean'],
            ]);
            $forceChange = filter_var($data['force_password_change'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if (! $directory->ownsDomain($data['domain'])) {
                throw ComailException::domainNotOwned();
            }

            $address = $data['local_part'].'@'.$data['domain'];
            if ($directory->mailbox($address) !== null) {
                throw ComailException::validation('Bu adresle bir posta kutusu zaten var.');
            }

            // H-Posta migrations create mailboxes elsewhere and send no welcome mail: those users already had mail.
            $created = $this->mailboxes->create(
                $directory,
                (string) $data['local_part'],
                (string) $data['domain'],
                isset($data['name']) ? (string) $data['name'] : null,
                (string) $data['password'],
                isset($data['quota_mb']) ? (int) $data['quota_mb'] : null,
                $forceChange,
                filter_var($data['send_welcome'] ?? true, FILTER_VALIDATE_BOOLEAN),
            );

            $this->audit($site, $request, 'comail.mailbox_created', ['address' => $address, 'quota_mb' => $created['quota_mb'], 'welcome_mail' => $created['welcome_mail']]);

            return $this->ok($this->mailboxRow($created['row']), 201, 'mailbox');
        });
    }

    public function updateMailbox(Request $request, string $address): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $address): JsonResponse {
            $mailbox = $this->ownedMailbox($directory, $address);
            $data = $this->validated($request, [
                'name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'password' => ['sometimes', 'string', 'min:6', 'max:128'],
                'quota_mb' => ['sometimes', 'integer', 'min:1'],
                'active' => ['sometimes', 'boolean'],
                'force_password_change' => ['sometimes', 'boolean'],
            ]);

            $attributes = [];
            $changed = [];
            if (array_key_exists('name', $data)) {
                $attributes['name'] = trim((string) $data['name']);
                $changed[] = 'name';
            }
            if (array_key_exists('password', $data)) {
                $attributes['password'] = $data['password'];
                $attributes['password2'] = $data['password'];
                $changed[] = 'password';
            }
            if (array_key_exists('quota_mb', $data)) {
                $attributes['quota'] = (int) $data['quota_mb'];
                $changed[] = 'quota_mb';
            }
            if (array_key_exists('active', $data)) {
                $attributes['active'] = filter_var($data['active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
                $changed[] = 'active';
            }
            if (array_key_exists('force_password_change', $data)) {
                $attributes['force_pw_update'] = filter_var($data['force_password_change'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
                $changed[] = 'force_password_change';
            }

            $username = (string) $mailbox['username'];
            if ($attributes !== []) {
                $write = static fn (): array => $directory->client->editMailbox($username, $attributes);
                if (isset($attributes['quota'])) {
                    $this->lock->run(self::ownerId($directory, $username), function () use ($directory, $username, $attributes, $write): void {
                        $directory->forget();
                        $this->limits->assertQuotaChange($directory->forDomain(ComailDirectory::domainOf($username)), $this->ownedMailbox($directory, $username), $attributes['quota']);
                        $write();
                    });
                } else {
                    $write();
                }
                if (isset($attributes['password'])) {
                    $this->passwordLinks->cancel($username);
                }
                $this->audit($site, $request, 'comail.mailbox_updated', [
                    'address' => $username,
                    'changed' => $changed,
                ] + (isset($attributes['quota']) ? ['quota_mb' => $attributes['quota']] : []));
            }

            return $this->ok($this->mailboxRow($directory->client->mailbox($username) ?? $mailbox), key: 'mailbox');
        });
    }

    public function destroyMailbox(Request $request, string $address): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $address): JsonResponse {
            $mailbox = $this->ownedMailbox($directory, $address);
            $directory->client->deleteMailbox((string) $mailbox['username']);
            $this->passwordLinks->cancel((string) $mailbox['username']);
            $this->audit($site, $request, 'comail.mailbox_deleted', ['address' => (string) $mailbox['username']]);

            return $this->ok([]);
        });
    }

    /**
     * `POST /mailboxes/bulk` (docs: CONTRACT-bulk-mailboxes): activate,
     * deactivate or delete `addresses`, give them all `quota_mb`, or set
     * `passwords` (optionally with `force_password_change`). A bad request
     * changes nothing; after that each address is done on its own and reported
     * in `results`. A quota goes through the same package check as a single
     * mailbox, counting the quotas already set earlier in the same request.
     */
    public function bulkMailboxes(Request $request, ComailMailboxActions $actions): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $actions): JsonResponse {
            $max = ComailMailboxActions::MAX_ITEMS;
            $data = $this->validated($request, [
                'action' => ['required', 'string', 'in:'.implode(',', ComailMailboxActions::ACTIONS)],
                'addresses' => ['exclude_if:action,password', 'required', 'array', 'min:1', 'max:'.$max],
                'addresses.*' => ['exclude_if:action,password', 'required', 'string', 'max:320'],
                'passwords' => ['exclude_unless:action,password', 'required', 'array', 'min:1', 'max:'.$max],
                'passwords.*.address' => ['exclude_unless:action,password', 'required', 'string', 'max:320'],
                'passwords.*.password' => ['exclude_unless:action,password', 'required', 'string', 'max:128'],
                'force_password_change' => ['sometimes', 'boolean'],
                'quota_mb' => ['exclude_unless:action,quota', 'required', 'integer', 'min:1'],
            ]);

            $action = (string) $data['action'];
            $quotaMb = $action === ComailMailboxActions::QUOTA ? (int) $data['quota_mb'] : null;
            $items = [];
            if ($action === ComailMailboxActions::PASSWORD) {
                foreach ($data['passwords'] as $row) {
                    $problem = ComailMailboxActions::passwordProblem((string) $row['password']);
                    if ($problem !== null) {
                        throw ComailException::validation($problem);
                    }
                    $items[strtolower(trim((string) $row['address']))] = (string) $row['password'];
                }
            } else {
                foreach ($data['addresses'] as $address) {
                    $items[strtolower(trim((string) $address))] = null;
                }
            }
            $force = array_key_exists('force_password_change', $data)
                ? filter_var($data['force_password_change'], FILTER_VALIDATE_BOOLEAN)
                : null;

            $apply = function () use ($site, $directory, $request, $actions, $items, $action, $force, $quotaMb): array {
                $results = [];
                foreach ($items as $address => $password) {
                    $mailbox = $directory->mailbox($address);
                    if ($mailbox === null) {
                        $this->denied($site, 'mailbox', $address);
                        $results[] = ['address' => $address, 'ok' => false, 'error' => 'not_found', 'message' => 'Posta kutusu bulunamadı.'];

                        continue;
                    }

                    $username = (string) $mailbox['username'];
                    try {
                        if ($quotaMb !== null) {
                            $owner = $directory->forDomain(ComailDirectory::domainOf($username));
                            $this->limits->assertQuotaChange($owner, $mailbox, $quotaMb);
                        }
                        $actions->apply($directory->client, $username, $action, $password, $action === ComailMailboxActions::PASSWORD ? $force : null, $quotaMb);
                    } catch (ComailException $exception) {
                        $results[] = ['address' => $address, 'ok' => false, 'error' => $exception->error, 'message' => $exception->getMessage()];

                        continue;
                    } catch (MailcowException $exception) {
                        if ($exception->isUnreachable()) {
                            throw $exception;
                        }
                        $results[] = ['address' => $address, 'ok' => false, 'error' => 'provider_error', 'message' => $exception->turkishMessage()];

                        continue;
                    }

                    if ($quotaMb !== null) {
                        // The next row's storage check must see this box's new quota.
                        $directory->rememberQuota($username, $quotaMb);
                    }
                    $this->audit($site, $request, ...self::bulkAudit($username, $action, $force, $quotaMb));
                    $results[] = ['address' => $address, 'ok' => true];
                }

                return $results;
            };
            if ($quotaMb === null) {
                $results = $apply();
            } else {
                // One lock for the whole request: the storage check counts the boxes done before.
                $owners = array_map(
                    static fn (string|int $address): string => self::ownerId($directory, (string) $address),
                    array_values(array_filter(array_keys($items), static fn (string|int $address): bool => $directory->ownsAddress((string) $address))),
                );
                $results = $this->lock->run($owners, static function () use ($directory, $apply): array {
                    $directory->forget();

                    return $apply();
                }, ComailPackageLock::BULK_SECONDS);
            }
            $directory->forget();

            return $this->ok(['results' => $results]);
        });
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function bulkAudit(string $username, string $action, ?bool $force, ?int $quotaMb = null): array
    {
        return match ($action) {
            ComailMailboxActions::DELETE => ['comail.mailbox_deleted', ['address' => $username, 'bulk' => true]],
            ComailMailboxActions::QUOTA => ['comail.mailbox_updated', [
                'address' => $username,
                'changed' => ['quota_mb'],
                'quota_mb' => $quotaMb,
                'bulk' => true,
            ]],
            ComailMailboxActions::PASSWORD => ['comail.mailbox_updated', [
                'address' => $username,
                'changed' => $force === null ? ['password'] : ['password', 'force_password_change'],
                'bulk' => true,
            ] + ($force === null ? [] : ['force_password_change' => $force])],
            default => ['comail.mailbox_updated', [
                'address' => $username,
                'changed' => ['active'],
                'active' => $action === ComailMailboxActions::ACTIVATE,
                'bulk' => true,
            ]],
        };
    }

    /**
     * `POST /mailboxes/{address}/password-link`: a one-time link with which the mailbox's user
     * sets the password. The url is in this response only. Every refusal carries an `error`
     * code: the CMS reads a 404 without one as a Plane that does not know this endpoint.
     */
    public function passwordLink(Request $request, string $address): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $address): JsonResponse {
            $username = strtolower((string) $this->ownedMailbox($directory, $address)['username']);
            $link = $this->passwordLinks->create($site, $username, MailActor::of($request)?->label ?? 'cms');
            $this->audit($site, $request, 'comail.password_link_created', ['address' => $username, 'expires_at' => $link['expires_at']]);

            return $this->ok($link, 201)->header('Cache-Control', 'no-store');
        });
    }

    // ── Auto-reply ──────────────────────────────────────────────────────

    public function autoreply(Request $request, string $address): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($address): JsonResponse {
            $mailbox = $this->ownedMailbox($directory, $address);

            return $this->ok($this->autoreplyState($directory->client, (string) $mailbox['username']));
        });
    }

    public function updateAutoreply(Request $request, string $address): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $address): JsonResponse {
            $mailbox = $this->ownedMailbox($directory, $address);
            $data = $this->validated($request, [
                'enabled' => ['required', 'boolean'],
                'subject' => ['required_if:enabled,true,1', 'nullable', 'string', 'max:200'],
                'body' => ['required_if:enabled,true,1', 'nullable', 'string', 'max:4000'],
                'starts_on' => ['nullable', 'date_format:Y-m-d'],
                'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            ]);

            $enabled = filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN);
            $username = (string) $mailbox['username'];
            $client = $directory->client;
            $script = ComailAutoreply::script([
                'subject' => (string) ($data['subject'] ?? ''),
                'body' => (string) ($data['body'] ?? ''),
                'starts_on' => $data['starts_on'] ?? null,
                'ends_on' => $data['ends_on'] ?? null,
            ]);

            $filter = $this->autoreplyFilter($client, $username);
            if ($filter !== null) {
                $client->editFilter((int) $filter['id'], [
                    'script_data' => $script,
                    'script_desc' => ComailAutoreply::DESCRIPTION,
                    'filter_type' => 'prefilter',
                    'active' => $enabled ? 1 : 0,
                ]);
            } elseif ($enabled) {
                $client->addFilter($username, ComailAutoreply::DESCRIPTION, $script, true);
            }

            $this->audit($site, $request, 'comail.autoreply_updated', ['address' => $username, 'enabled' => $enabled]);

            return $this->ok($this->autoreplyState($client, $username));
        });
    }

    // ── Webmail one-click login (v2) ────────────────────────────────────

    public function webmailLogin(Request $request, string $address): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory, MailServer $server) use ($request, $address): JsonResponse {
            $mailbox = $this->ownedMailbox($directory, $address);
            $username = (string) $mailbox['username'];

            $login = $this->sso->issue($server, $directory->client, $username);
            $this->audit($site, $request, 'comail.webmail_login', ['address' => strtolower($username)]);

            return $this->ok(['url' => $login['url'], 'expires_in' => $login['expires_in']]);
        });
    }

    // ── Site SMTP app password ──────────────────────────────────────────

    /**
     * `POST /smtp-credentials {address, from?}`: a NEW SMTP-only app password
     * (unique name) for one of the site's active mailboxes (own or share
     * group). Older ones stay: after storing this one the CMS calls
     * `/smtp-credentials/revoke` with `keep` = this `app_name`. The password is
     * in this response only: never logged, audited or cached.
     */
    public function smtpCredentials(Request $request, ComailSmtpCredentials $credentials): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory, MailServer $server) use ($request, $credentials): JsonResponse {
            $data = $this->validated($request, [
                'address' => ['required', 'string', 'max:320'],
                'from' => ['nullable', 'string', 'max:320'],
            ]);
            $mailbox = $this->ownedMailbox($directory, strtolower(trim((string) $data['address'])));
            if (! ComailDirectory::isActive($mailbox)) {
                throw new ComailException('mailbox_inactive', 'Bu posta kutusu pasif. Önce E-posta ekranından etkinleştirin.');
            }

            $username = strtolower((string) $mailbox['username']);
            $sendAs = ComailSmtpCredentials::sendAs($username, $directory->client->aliasDomains());
            $from = strtolower(trim((string) ($data['from'] ?? '')));
            if ($from === '') {
                $from = $username;
            } elseif (! in_array($from, $sendAs, true)) {
                throw new ComailException('sender_not_allowed', 'Bu kutu bu adresle gönderemez.');
            }

            $smtp = $credentials->issue($site, $server, $directory->client, $username);
            $this->audit($site, $request, 'comail.smtp_password_created', [
                'address' => $username,
                'app_name' => $smtp['app_name'],
            ]);

            return $this->ok([
                'host' => $smtp['host'],
                'port' => $smtp['port'],
                'encryption' => $smtp['encryption'],
                'username' => $smtp['username'],
                'password' => $smtp['password'],
                'app_name' => $smtp['app_name'],
                'from' => $from,
                'send_as' => $sendAs,
            ], 201)->header('Cache-Control', 'no-store');
        });
    }

    /**
     * `GET /smtp-senders`: the site's active mailboxes (own and share group)
     * with the addresses each may send as (`send_as`, alias domains included).
     * No password is created here.
     */
    public function smtpSenders(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory): JsonResponse {
            $aliasDomains = $directory->client->aliasDomains();
            $rows = [];
            foreach ($directory->mailboxes() as $mailbox) {
                if (! ComailDirectory::isActive($mailbox)) {
                    continue;
                }
                $address = strtolower((string) ($mailbox['username'] ?? ''));
                if ($address === '') {
                    continue;
                }
                $rows[$address] = [
                    'address' => $address,
                    'name' => (string) ($mailbox['name'] ?? ''),
                    'send_as' => ComailSmtpCredentials::sendAs($address, $aliasDomains),
                ];
            }
            ksort($rows);

            return $this->ok(['senders' => array_values($rows)]);
        });
    }

    /**
     * `POST /smtp-credentials/revoke {address, keep?}`: deletes this site's
     * SMTP app passwords on the mailbox, except the one named `keep` (the
     * password the CMS has stored). A mailbox that no longer exists (on a
     * domain the site still reaches) answers `revoked: 0`; a mailbox the site
     * does not reach answers 404.
     */
    public function revokeSmtpCredentials(Request $request, ComailSmtpCredentials $credentials): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $credentials): JsonResponse {
            $data = $this->validated($request, [
                'address' => ['required', 'string', 'max:320'],
                'keep' => ['nullable', 'string', 'max:255'],
            ]);
            $address = strtolower(trim((string) $data['address']));
            if (! $directory->ownsAddress($address)) {
                $this->denied($site, 'mailbox', $address);

                throw ComailException::notFound('Posta kutusu bulunamadı.');
            }

            $keep = isset($data['keep']) && $data['keep'] !== '' ? (string) $data['keep'] : null;
            if ($keep !== null && ! ComailSmtpCredentials::ownedBy($keep, (string) $site->id)) {
                throw ComailException::validation('Saklanacak şifre bu siteye ait değil.');
            }

            $revoked = $directory->mailbox($address) === null ? 0 : $credentials->revoke($site, $directory->client, $address, $keep);
            if ($revoked > 0) {
                $this->audit($site, $request, 'comail.smtp_password_revoked', [
                    'address' => $address,
                    'revoked' => $revoked,
                    'kept' => $keep,
                ]);
            }

            return $this->ok(['revoked' => $revoked]);
        });
    }

    // ── Aliases ─────────────────────────────────────────────────────────

    public function aliases(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory): JsonResponse {
            return $this->ok([
                'aliases' => array_map(fn (array $row): array => $this->aliasRow($directory, $row), $directory->aliases()),
            ]);
        });
    }

    public function storeAlias(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request): JsonResponse {
            $request->merge(['address' => strtolower(trim((string) $request->input('address', '')))]);
            $data = $this->validated($request, [
                'address' => ['required', 'string', 'max:320'],
                'goto' => ['required', 'array', 'min:1', 'max:20'],
                'goto.*' => ['required', 'string', 'email', 'max:320'],
            ]);

            $address = (string) $data['address'];
            $catchAll = str_starts_with($address, '@');
            $local = $catchAll ? '' : (string) strstr($address, '@', true);
            $domain = ComailDirectory::domainOf($address);
            if ($domain === '' || (! $catchAll && preg_match(self::LOCAL_PART, $local) !== 1)) {
                throw ComailException::validation('Adres "ad@alanadi" ya da tümünü yakalamak için "@alanadi" biçiminde olmalı.');
            }
            if (! $directory->ownsDomain($domain)) {
                throw ComailException::domainNotOwned();
            }

            $goto = ComailDirectory::gotoList($data['goto']);
            $this->lock->run(self::ownerId($directory, $address), function () use ($directory, $address, $domain, $catchAll, $goto): void {
                $directory->forget();
                foreach ($directory->aliases() as $existing) {
                    if (strtolower((string) ($existing['address'] ?? '')) === $address) {
                        throw ComailException::validation('Bu adres için zaten bir yönlendirme var.');
                    }
                }
                // A catch-all only delivers into the site's own mailboxes (Toplayıcı rule, 09.12).
                if ($catchAll) {
                    $this->collector->assertOwnTargets($directory, $goto);
                }
                $this->limits->assertCanAddAlias($directory->forDomain($domain));

                // A mailbox's own address: mailcow has no alias for that (see ComailForward).
                if (! $catchAll && $directory->mailbox($address) !== null) {
                    $this->assertForward($directory, $address, $goto);
                    $directory->client->addFilter($address, ComailForward::DESCRIPTION, ComailForward::script($address, $goto), true, ComailForward::FILTER_TYPE);
                } else {
                    $directory->client->addAlias($address, implode(',', $goto));
                }
            });
            $directory->forget();

            $created = null;
            foreach ($directory->aliases() as $row) {
                if (strtolower((string) ($row['address'] ?? '')) === $address) {
                    $created = $row;
                    break;
                }
            }
            // mailcow can answer "success" without storing anything: never report that as done.
            if ($created === null) {
                Log::warning('comail.alias_not_stored', ['site_id' => $site->id, 'address' => $address]);

                throw new ComailException('provider_error', 'Yönlendirme kaydedilemedi. Lütfen yeniden deneyin.', 502);
            }

            $this->audit($site, $request, 'comail.alias_created', ['address' => $address, 'goto' => $goto]);

            return $this->ok($this->aliasRow($directory, $created), 201, 'alias');
        });
    }

    public function updateAlias(Request $request, string $id): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $id): JsonResponse {
            $alias = $this->ownedAlias($directory, $id);
            $data = $this->validated($request, [
                'goto' => ['sometimes', 'array', 'min:1', 'max:20'],
                'goto.*' => ['required', 'string', 'email', 'max:320'],
                'active' => ['sometimes', 'boolean'],
            ]);

            $attributes = [];
            if (array_key_exists('goto', $data)) {
                $goto = ComailDirectory::gotoList($data['goto']);
                // A catch-all's new target must be the site's own mailbox; an older
                // catch-all to an outside address keeps it while only `active` changes.
                if (str_starts_with(strtolower((string) $alias['address']), '@')
                    && $goto !== ComailDirectory::gotoList($alias['goto'] ?? '')) {
                    $this->collector->assertOwnTargets($directory, $goto);
                }
                $attributes['goto'] = implode(',', $goto);
            }
            if (array_key_exists('active', $data)) {
                $attributes['active'] = filter_var($data['active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }

            if ($attributes !== []) {
                if (isset($alias['filter_id'])) {
                    $this->updateForward($directory, $alias, $attributes);
                } else {
                    $directory->client->editAlias((int) $alias['id'], $attributes);
                }
                $this->audit($site, $request, 'comail.alias_updated', ['alias_id' => $alias['id'], 'address' => (string) $alias['address']] + $attributes);
            }

            $directory->forget();

            return $this->ok($this->aliasRow($directory, $directory->alias((string) $alias['id']) ?? ($attributes + $alias)), key: 'alias');
        });
    }

    public function destroyAlias(Request $request, string $id): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $id): JsonResponse {
            $alias = $this->ownedAlias($directory, $id);
            if (isset($alias['filter_id'])) {
                $directory->client->deleteFilter((int) $alias['filter_id']);
            } else {
                $directory->client->deleteAlias((int) $alias['id']);
            }
            $this->audit($site, $request, 'comail.alias_deleted', ['alias_id' => $alias['id'], 'address' => (string) $alias['address']]);

            return $this->ok([]);
        });
    }

    // ── Toplayıcı: catch-all and outgoing copies (ComailCollector) ──────

    public function collector(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory): JsonResponse {
            return $this->ok($this->collector->state($directory));
        });
    }

    /**
     * `PUT /collector/catch-all {domain, target, enabled}`: only on the site's own
     * domain (a share-group domain answers domain_not_owned), target one of the
     * site's own mailboxes; an older outside target may only be switched on/off.
     */
    public function updateCatchAll(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request): JsonResponse {
            $data = $this->validated($request, [
                'domain' => ['required', 'string', 'max:253'],
                'target' => ['nullable', 'string', 'email', 'max:320'],
                'enabled' => ['required', 'boolean'],
            ]);

            $result = $this->collector->setCatchAll(
                $directory,
                (string) $data['domain'],
                isset($data['target']) ? (string) $data['target'] : null,
                filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN),
            );

            if ($result['action'] !== 'unchanged') {
                $this->audit($site, $request, 'comail.catch_all_updated', [
                    'domain' => strtolower(trim((string) $data['domain'])),
                    'action' => $result['action'],
                    'target' => $result['catch_all']['target'],
                    'active' => $result['catch_all']['active'],
                    'before' => $result['before'] === null ? null : [
                        'target' => $result['before']['target'],
                        'active' => $result['before']['active'],
                    ],
                ]);
            }

            return $this->ok(['catch_all' => $result['catch_all']]);
        });
    }

    public function storeCopy(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request): JsonResponse {
            $data = $this->validated($request, [
                'mailbox' => ['required', 'string', 'email', 'max:320'],
                'target' => ['required', 'string', 'email', 'max:320'],
            ]);

            $copy = $this->collector->addCopy($directory, (string) $data['mailbox'], (string) $data['target']);
            $this->audit($site, $request, 'comail.copy_created', [
                'copy_id' => $copy['id'],
                'mailbox' => $copy['mailbox'],
                'target' => $copy['target'],
                'active' => $copy['active'],
            ]);

            return $this->ok(['copy' => $copy], 201);
        });
    }

    public function updateCopy(Request $request, string $id): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $id): JsonResponse {
            $copy = $this->ownedCopy($directory, $id);
            $data = $this->validated($request, [
                'active' => ['sometimes', 'boolean'],
                'target' => ['sometimes', 'string', 'email', 'max:320'],
            ]);

            $result = $this->collector->updateCopy(
                $directory,
                $copy,
                array_key_exists('active', $data) ? filter_var($data['active'], FILTER_VALIDATE_BOOLEAN) : null,
                isset($data['target']) ? (string) $data['target'] : null,
            );

            if ($result['changed'] !== []) {
                $this->audit($site, $request, 'comail.copy_updated', [
                    'copy_id' => $result['copy']['id'],
                    'mailbox' => $result['copy']['mailbox'],
                    'target' => $result['copy']['target'],
                    'active' => $result['copy']['active'],
                    'changed' => $result['changed'],
                ]);
            }

            return $this->ok(['copy' => $result['copy']]);
        });
    }

    public function destroyCopy(Request $request, string $id): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $id): JsonResponse {
            $copy = $this->ownedCopy($directory, $id);
            $this->collector->deleteCopy($directory, $copy);
            $row = $this->collector->copyRow($copy);
            $this->audit($site, $request, 'comail.copy_deleted', [
                'copy_id' => $row['id'],
                'mailbox' => $row['mailbox'],
                'target' => $row['target'],
            ]);

            return response()->json(null, 204);
        });
    }

    // ── Migrations (imapsync) ───────────────────────────────────────────

    public function migrations(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory): JsonResponse {
            return $this->ok([
                'migrations' => array_map(fn (array $row): array => $this->migrationRow($row), $this->ownedSyncJobs($directory)),
            ]);
        });
    }

    public function storeMigration(Request $request, PublicMailHost $publicHost): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $publicHost): JsonResponse {
            $request->merge([
                'mailbox' => strtolower(trim((string) $request->input('mailbox', ''))),
                'host' => strtolower(trim((string) $request->input('host', ''))),
                'security' => strtoupper(trim((string) $request->input('security', 'SSL'))),
            ]);
            $data = $this->validated($request, [
                'mailbox' => ['required', 'string', 'email', 'max:320'],
                'host' => ['required', 'string', 'max:253', 'regex:'.self::HOSTNAME],
                'port' => ['required', 'integer', 'between:1,65535'],
                'user' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', 'max:255'],
                'security' => ['required', 'string', 'in:SSL,TLS,PLAIN'],
            ]);

            if (! $directory->ownsAddress((string) $data['mailbox'])) {
                throw ComailException::domainNotOwned();
            }
            $mailbox = $directory->mailbox((string) $data['mailbox']);
            if ($mailbox === null) {
                throw ComailException::notFound('Posta kutusu bulunamadı.');
            }

            if (! in_array((int) $data['port'], self::MIGRATION_PORTS, true)) {
                throw ComailException::validation('Port 993 (SSL/TLS) ya da 143 (STARTTLS) olmalı.');
            }
            // The mail server opens this connection from inside our network.
            $publicHost->assertPublic((string) $data['host']);

            $username = (string) $mailbox['username'];
            $this->lock->run(self::ownerId($directory, $username), function () use ($directory, $username, $data): void {
                $this->assertCanAddMigration($directory, $username);
                $directory->client->addSyncJob(self::syncJobAttributes(
                    $username,
                    (string) $data['host'],
                    (int) $data['port'],
                    (string) $data['user'],
                    (string) $data['password'],
                    (string) $data['security'],
                ));
            });
            $this->audit($site, $request, 'comail.migration_created', [
                'mailbox' => $username,
                'host' => $data['host'],
                'port' => (int) $data['port'],
                'security' => $data['security'],
            ]);

            $created = null;
            foreach ($this->ownedSyncJobs($directory) as $row) {
                if (strtolower((string) ($row['user2'] ?? '')) === $username
                    && strtolower((string) ($row['host1'] ?? '')) === $data['host']
                    && (string) ($row['user1'] ?? '') === (string) $data['user']
                    && ($created === null || (int) $row['id'] > (int) $created['id'])) {
                    $created = $row;
                }
            }

            return $this->ok($this->migrationRow($created ?? [
                'id' => 0,
                'user2' => $username,
                'host1' => $data['host'],
                'port1' => (int) $data['port'],
                'user1' => $data['user'],
                'enc1' => $data['security'],
                'active' => 1,
            ]), 201, 'migration');
        });
    }

    /**
     * Active jobs only: each keeps running every 20 minutes until it is deleted.
     */
    private function assertCanAddMigration(ComailDirectory $directory, string $username): void
    {
        $owner = $directory->forDomain(ComailDirectory::domainOf($username));
        $active = array_values(array_filter(
            $this->ownedSyncJobs($owner),
            static fn (array $row): bool => (int) ($row['active_int'] ?? $row['active'] ?? 0) === 1,
        ));
        $here = array_filter($active, static fn (array $row): bool => strtolower((string) ($row['user2'] ?? '')) === strtolower($username));
        if (count($here) >= self::MIGRATIONS_PER_MAILBOX) {
            throw new ComailException('limit_migrations', 'Bir posta kutusunda aynı anda en fazla '.self::MIGRATIONS_PER_MAILBOX.' taşıma olabilir. Biten bir taşımayı silip yeniden deneyin.');
        }

        $limit = max(self::MIGRATIONS_PER_SITE, 2 * (int) $this->limits->package($owner->site)->mailbox_limit);
        if (count($active) >= $limit) {
            throw new ComailException('limit_migrations', "Hesabınızda aynı anda en fazla {$limit} taşıma olabilir. Biten taşımaları silip yeniden deneyin.");
        }
    }

    public function destroyMigration(Request $request, string $id): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request, $id): JsonResponse {
            $wanted = ctype_digit($id) ? (int) $id : -1;
            foreach ($this->ownedSyncJobs($directory) as $row) {
                if ((int) ($row['id'] ?? 0) === $wanted) {
                    $directory->client->deleteSyncJob($wanted);
                    $this->audit($site, $request, 'comail.migration_deleted', ['migration_id' => $wanted, 'mailbox' => (string) ($row['user2'] ?? '')]);

                    return $this->ok([]);
                }
            }

            $this->denied($site, 'migration', $id);

            throw ComailException::notFound('Taşıma işi bulunamadı.');
        });
    }

    // ── H-Posta (Hostinger) one-click migration ─────────────────────────

    public function hpostaMailboxes(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory): JsonResponse {
            if (! $this->hasHposta($site)) {
                return $this->ok(['available' => false, 'mailboxes' => []]);
            }

            $jobs = $this->syncJobsByMailbox($directory);
            $out = [];
            foreach ($this->hpostaBoxes($site) as $box) {
                $email = strtolower((string) $box['email']);
                $out[] = [
                    'id' => (string) $box['id'],
                    'email' => $email,
                    'domain' => ComailDirectory::domainOf($email),
                    'in_comail' => $directory->mailbox($email) !== null,
                    'migration_id' => isset($jobs[$email]) ? (string) $jobs[$email] : null,
                ];
            }

            return $this->ok(['available' => true, 'mailboxes' => $out]);
        });
    }

    public function hpostaMigrate(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site, ComailDirectory $directory) use ($request): JsonResponse {
            $data = $this->validated($request, [
                'mailbox_ids' => ['required', 'array', 'min:1', 'max:50'],
                'mailbox_ids.*' => ['required', 'string', 'max:128'],
            ]);
            if (! $this->hasHposta($site)) {
                throw ComailException::validation('Bu sitede H-Posta (Hostinger) bağlı değil.');
            }

            $boxes = [];
            foreach ($this->hpostaBoxes($site) as $box) {
                $boxes[(string) $box['id']] = $box;
            }

            $selected = [];
            foreach (array_values(array_unique(array_map('strval', $data['mailbox_ids']))) as $id) {
                if (! isset($boxes[$id])) {
                    $this->denied($site, 'hposta_mailbox', $id);

                    throw ComailException::notFound('H-Posta kutusu bulunamadı.');
                }
                $selected[] = $boxes[$id];
            }

            // All or nothing on the domain rule: nothing changes when one box cannot move yet.
            // Only the site's own domains: a shared domain is migrated by its owner.
            foreach ($selected as $box) {
                if (! in_array(ComailDirectory::domainOf((string) $box['email']), $directory->ownDomains(), true)) {
                    throw new ComailException(
                        'domain_not_in_comail',
                        ComailDirectory::domainOf((string) $box['email']).' alan adı henüz E-posta’da açık değil; önce alan adını ekleyin.',
                    );
                }
            }

            $results = [];
            foreach ($selected as $box) {
                $results[] = $this->migrateHpostaBox($site, $directory, $request, $box);
            }

            return $this->ok(['results' => $results]);
        });
    }

    /**
     * One mailbox: new password on H-Posta and CoMail (the same one), CoMail
     * mailbox created if missing, imapsync job from imap.hostinger.com. The
     * password is returned once in the response and never stored or logged.
     *
     * @param  array<string, mixed>  $box
     * @return array<string, mixed>
     */
    private function migrateHpostaBox(Site $site, ComailDirectory $directory, Request $request, array $box): array
    {
        $email = strtolower((string) $box['email']);
        $password = null;

        try {
            $existing = $directory->mailbox($email);
            $changeHposta = static function () use ($site, $email, $box, &$password): void {
                $new = self::generatePassword();
                HostingerMailClient::forSite($site, ComailDirectory::domainOf($email))->changePassword((string) $box['id'], $new);
                $password = $new;
            };

            if ($existing === null) {
                $this->lock->run(self::ownerId($directory, $email), function () use ($directory, $email, $changeHposta, &$password): void {
                    // Limits first, so a full package never leaves a changed H-Posta password behind.
                    $directory->forget();
                    $quota = $this->limits->quotaForNewMailbox($directory->forDomain(ComailDirectory::domainOf($email)), null);
                    $changeHposta();
                    $local = (string) strstr($email, '@', true);
                    $directory->client->addMailbox([
                        'local_part' => $local,
                        'domain' => ComailDirectory::domainOf($email),
                        'name' => $local,
                        'quota' => $quota,
                        'password' => $password,
                        'password2' => $password,
                        'active' => 1,
                        'force_pw_update' => 0,
                        'tls_enforce_in' => 0,
                        'tls_enforce_out' => 0,
                    ]);
                });
                $directory->forget();
            } else {
                $changeHposta();
                $directory->client->editMailbox((string) $existing['username'], [
                    'password' => $password,
                    'password2' => $password,
                ]);
            }
            $this->passwordLinks->cancel($email);

            if (! isset($this->syncJobsByMailbox($directory)[$email])) {
                $directory->client->addSyncJob(self::syncJobAttributes($email, 'imap.hostinger.com', 993, $email, $password, 'SSL'));
            }
        } catch (ComailException $exception) {
            return $this->hpostaResult($site, $request, $email, false, $password, $exception->error, $exception->getMessage());
        } catch (MailcowException $exception) {
            return $this->hpostaResult($site, $request, $email, false, $password, $exception->isUnreachable() ? 'provider_unreachable' : 'provider_error', $exception->turkishMessage());
        } catch (HostingerMailException) {
            return $this->hpostaResult($site, $request, $email, false, null, 'provider_error', 'H-Posta parolası değiştirilemedi; bu kutuda hiçbir şey değişmedi.');
        }

        return $this->hpostaResult($site, $request, $email, true, $password);
    }

    /**
     * @return array<string, mixed>
     */
    private function hpostaResult(Site $site, Request $request, string $email, bool $ok, ?string $password, ?string $error = null, ?string $message = null): array
    {
        $this->audit($site, $request, 'comail.hposta_migrated', array_filter([
            'email' => $email,
            'ok' => $ok,
            'error' => $error,
            'password_changed' => $password !== null,
        ], static fn (mixed $value): bool => $value !== null));

        return array_filter([
            'email' => $email,
            'ok' => $ok,
            'error' => $error,
            'message' => $message,
            // Once: the new password of both H-Posta and CoMail. Also on a later failure,
            // because the H-Posta password has already changed by then.
            'password' => $password,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function hasHposta(Site $site): bool
    {
        $site->loadMissing(['mailServer', 'mailBindings']);

        return $site->mailServer instanceof MailServer
            && $site->mailServer->isHostingerReady()
            && $site->mailDomains() !== [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function hpostaBoxes(Site $site): array
    {
        try {
            $boxes = HostingerMailClient::listAllMailboxes($site);
        } catch (HostingerMailException) {
            throw new ComailException('provider_unreachable', 'H-Posta kutuları okunamadı. Biraz sonra tekrar deneyin.', 502);
        }

        return array_values(array_filter(
            $boxes,
            static fn (array $box): bool => $box['id'] !== '' && str_contains($box['email'], '@'),
        ));
    }

    /**
     * @return array<string, int> mailbox address => sync job id
     */
    private function syncJobsByMailbox(ComailDirectory $directory): array
    {
        $out = [];
        foreach ($this->ownedSyncJobs($directory) as $row) {
            $out[strtolower((string) ($row['user2'] ?? ''))] ??= (int) ($row['id'] ?? 0);
        }

        return $out;
    }

    /**
     * 16 characters: upper, lower, digit and one of !#%*-_+= (H-Posta and mailcow both accept it).
     */
    public static function generatePassword(): string
    {
        return ComailMailboxService::generatePassword();
    }

    /**
     * mailcow add/syncjob body (imapsync into `username`).
     *
     * @return array<string, mixed>
     */
    private static function syncJobAttributes(string $username, string $host, int $port, string $user, string $password, string $security): array
    {
        return [
            'username' => $username,
            'host1' => $host,
            'port1' => $port,
            'user1' => $user,
            'password1' => $password,
            'enc1' => $security,
            'mins_interval' => 20,
            'subfolder2' => '',
            'maxage' => 0,
            'maxbytespersecond' => 0,
            'timeout1' => 600,
            'timeout2' => 600,
            'exclude' => '(?i)spam|(?i)junk',
            'custom_params' => '',
            'delete2duplicates' => 1,
            'delete1' => 0,
            'delete2' => 0,
            'automap' => 1,
            'skipcrossduplicates' => 0,
            'subscribeall' => 1,
            'active' => 1,
        ];
    }

    // ── Plumbing ────────────────────────────────────────────────────────

    /**
     * @param  Closure(Site, ComailDirectory, MailServer): JsonResponse  $handler
     */
    private function run(Request $request, Closure $handler): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site) {
            abort(401);
        }

        try {
            $server = MailServer::comail();
            if (! $server instanceof MailServer) {
                throw ComailException::notConfigured();
            }

            return $handler($site, new ComailDirectory($site, MailcowClient::forServer($server), shared: true), $server);
        } catch (ComailException $exception) {
            return $this->error($exception->error, $exception->getMessage(), $exception->status);
        } catch (MailcowException $exception) {
            Log::warning('site.comail_failed', [
                'site_id' => $site->id,
                'error' => $exception->error,
                'provider_key' => $exception->providerKey,
            ]);

            return $exception->isUnreachable()
                ? $this->error('provider_unreachable', $exception->turkishMessage(), 502)
                : $this->error('provider_error', $exception->turkishMessage(), 422);
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules, self::MESSAGES, self::ATTRIBUTES);
        if ($validator->fails()) {
            throw ComailException::validation((string) $validator->errors()->first());
        }

        return $validator->validated();
    }

    private const ATTRIBUTES = [
        'domain' => 'Alan adı',
        'local_part' => 'Adres',
        'name' => 'Ad',
        'password' => 'Parola',
        'quota_mb' => 'Kota',
        'active' => 'Etkin',
        'enabled' => 'Etkin',
        'subject' => 'Konu',
        'body' => 'Mesaj',
        'starts_on' => 'Başlangıç tarihi',
        'ends_on' => 'Bitiş tarihi',
        'address' => 'Adres',
        'goto' => 'Hedef adresler',
        'goto.*' => 'Hedef adres',
        'mailbox' => 'Posta kutusu',
        'host' => 'Sunucu',
        'port' => 'Port',
        'user' => 'Kullanıcı adı',
        'security' => 'Güvenlik',
        'mailbox_ids' => 'Posta kutuları',
        'action' => 'İşlem',
        'addresses' => 'Adresler',
        'addresses.*' => 'Adres',
        'passwords' => 'Parolalar',
        'passwords.*.address' => 'Adres',
        'passwords.*.password' => 'Parola',
        'force_password_change' => 'İlk girişte şifre değiştirme',
        'from' => 'Gönderen adresi',
        'keep' => 'Saklanacak şifre',
        'target' => 'Hedef posta kutusu',
    ];

    private const MESSAGES = [
        'required' => ':attribute zorunlu.',
        'required_if' => ':attribute zorunlu.',
        'string' => ':attribute metin olmalı.',
        'array' => ':attribute bir liste olmalı.',
        'boolean' => ':attribute evet ya da hayır olmalı.',
        'integer' => ':attribute bir tam sayı olmalı.',
        'email' => ':attribute geçerli bir e-posta adresi olmalı.',
        'regex' => ':attribute biçimi geçersiz.',
        'in' => ':attribute geçersiz.',
        'between' => ':attribute :min ile :max arasında olmalı.',
        'date_format' => ':attribute YYYY-AA-GG biçiminde olmalı.',
        'after_or_equal' => ':attribute başlangıç tarihinden önce olamaz.',
        'min' => [
            'string' => ':attribute en az :min karakter olmalı.',
            'numeric' => ':attribute en az :min olmalı.',
            'array' => ':attribute en az :min öğe içermeli.',
        ],
        'max' => [
            'string' => ':attribute en fazla :max karakter olabilir.',
            'numeric' => ':attribute en fazla :max olabilir.',
            'array' => ':attribute en fazla :max öğe içerebilir.',
        ],
    ];

    private function ownedDomain(Site $site, string $domain): SiteComailDomain
    {
        $row = $site->comailDomains()->where('domain', strtolower(trim($domain)))->first();
        if (! $row instanceof SiteComailDomain) {
            // A share-group domain is reachable for mailboxes, managed only by its owner.
            if (ComailDirectory::sharedOwnerId($site, $domain) !== null) {
                throw ComailException::domainNotOwned();
            }

            throw ComailException::notFound('Alan adı bulunamadı.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function ownedMailbox(ComailDirectory $directory, string $address): array
    {
        $mailbox = $directory->mailbox(rawurldecode($address));
        if ($mailbox === null) {
            $this->denied($directory->site, 'mailbox', $address);

            throw ComailException::notFound('Posta kutusu bulunamadı.');
        }

        return $mailbox;
    }

    /**
     * @return array<string, mixed>
     */
    private function ownedAlias(ComailDirectory $directory, string $id): array
    {
        $alias = $directory->alias($id);
        if ($alias === null) {
            $this->denied($directory->site, 'alias', $id);

            throw ComailException::notFound('Yönlendirme bulunamadı.');
        }

        return $alias;
    }

    /**
     * At least one target besides the mailbox itself, and no other active
     * postfilter on it: mailcow would silently switch that one off.
     *
     * @param  list<string>  $goto
     */
    private function assertForward(ComailDirectory $directory, string $mailbox, array $goto, ?int $filterId = null): void
    {
        if (ComailForward::targets($mailbox, $goto) === []) {
            throw ComailException::validation('Kutunun kendisi dışında en az bir hedef adres girin.');
        }

        foreach ($directory->client->filters() as $filter) {
            if (strtolower((string) ($filter['username'] ?? '')) === $mailbox
                && (string) ($filter['filter_type'] ?? '') === ComailForward::FILTER_TYPE
                && (int) ($filter['active'] ?? 0) === 1
                && (int) ($filter['id'] ?? 0) !== $filterId) {
                throw ComailException::validation('Bu kutuda etkin başka bir posta kuralı var; yönlendirme onu kapatırdı. Önce o kuralı kaldırın.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $forward
     * @param  array{goto?: string, active?: int}  $attributes
     */
    private function updateForward(ComailDirectory $directory, array $forward, array $attributes): void
    {
        $mailbox = (string) $forward['address'];
        $goto = ComailDirectory::gotoList($attributes['goto'] ?? $forward['goto']);
        $active = $attributes['active'] ?? (int) $forward['active'];
        if ($active === 1 || isset($attributes['goto'])) {
            $this->assertForward($directory, $mailbox, $goto, (int) $forward['filter_id']);
        }

        $directory->client->editFilter((int) $forward['filter_id'], [
            'script_data' => ComailForward::script($mailbox, $goto),
            'script_desc' => ComailForward::DESCRIPTION,
            'filter_type' => ComailForward::FILTER_TYPE,
            'active' => $active,
        ]);
    }

    /**
     * An outgoing copy (sender BCC map) of one of the site's own mailboxes.
     *
     * @return array<string, mixed>
     */
    private function ownedCopy(ComailDirectory $directory, string $id): array
    {
        $copy = $this->collector->copy($directory, $id);
        if ($copy === null) {
            $this->denied($directory->site, 'copy', $id);

            throw ComailException::notFound('Giden kopya bulunamadı.');
        }

        return $copy;
    }

    /**
     * The site whose package an address counts against (ComailPackageLock).
     */
    private static function ownerId(ComailDirectory $directory, string $address): string
    {
        return (string) $directory->forDomain(ComailDirectory::domainOf($address))->site->id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ownedSyncJobs(ComailDirectory $directory): array
    {
        return array_values(array_filter(
            $directory->client->syncJobs(),
            static fn (array $row): bool => $directory->ownsAddress((string) ($row['user2'] ?? '')),
        ));
    }

    private function denied(Site $site, string $kind, string $reference): void
    {
        Log::notice('site.comail_foreign_object', ['site_id' => $site->id, 'kind' => $kind]);
        AuditLog::query()->create([
            'actor_user_id' => null,
            'action' => 'comail.access_denied',
            'subject_type' => $site->getMorphClass(),
            'subject_id' => $site->id,
            'after' => ['kind' => $kind, 'reference' => mb_substr($reference, 0, 120), 'site_id' => $site->id],
            'ip' => request()->ip(),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function autoreplyFilter(MailcowClient $client, string $username): ?array
    {
        foreach ($client->filters() as $filter) {
            if (strtolower((string) ($filter['username'] ?? '')) === $username
                && (string) ($filter['script_desc'] ?? '') === ComailAutoreply::DESCRIPTION) {
                return $filter;
            }
        }

        return null;
    }

    /**
     * @return array{enabled: bool, subject: string, body: string, starts_on: string|null, ends_on: string|null}
     */
    private function autoreplyState(MailcowClient $client, string $username): array
    {
        $filter = $this->autoreplyFilter($client, $username);
        if ($filter === null) {
            return ['enabled' => false, 'subject' => '', 'body' => '', 'starts_on' => null, 'ends_on' => null];
        }

        return ['enabled' => (int) ($filter['active'] ?? 0) === 1] + ComailAutoreply::read((string) ($filter['script_data'] ?? ''));
    }

    private function applyDnsQuietly(SiteComailDomain $row): void
    {
        try {
            $this->dns->applyIfManaged($row);
        } catch (Throwable $exception) {
            $row->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 500)])->save();
        }
    }

    /**
     * @return array{domain: string, is_primary: bool, status: string, mx_active: bool, dns_managed: bool, webmail_url: string|null, shared: bool}
     */
    private function domainRow(SiteComailDomain $row): array
    {
        return [
            'domain' => (string) $row->domain,
            'is_primary' => (bool) $row->is_primary,
            'status' => (string) $row->status,
            'mx_active' => $row->mxActive(),
            // False while the domain is closed in mailcow: senders get a temporary error.
            'mail_active' => $row->isMailcowActive(),
            'dns_managed' => $this->dns->isManaged($row),
            'webmail_url' => $this->domainWebmailUrl($row),
            'shared' => false,
        ];
    }

    /**
     * Active domains of the other sites in the share group. Mailboxes and
     * aliases on them are managed here; the domain itself only by `owner_site`.
     *
     * @return list<array<string, mixed>>
     */
    private function sharedDomainRows(Site $site): array
    {
        $siblings = ComailDirectory::groupSiblings($site)->keyBy(fn (Site $sibling): string => (string) $sibling->id);
        if ($siblings->isEmpty()) {
            return [];
        }

        return SiteComailDomain::query()
            ->whereIn('site_id', $siblings->keys()->all())
            ->where('status', SiteComailDomain::STATUS_ACTIVE)
            ->orderBy('domain')
            ->get()
            ->map(fn (SiteComailDomain $row): array => [
                'is_primary' => false,
                'shared' => true,
                'owner_site' => (string) ($siblings->get((string) $row->site_id)?->name ?? ''),
            ] + $this->domainRow($row))
            ->values()
            ->all();
    }

    /**
     * Site-level inbox link: the primary (else first) active CoMail domain's own
     * `https://mail.<domain>` when ComailWebmailHost finds it usable, else base_url.
     *
     * @param  iterable<SiteComailDomain>  $domains
     */
    private function overviewWebmailUrl(MailServer $server, iterable $domains): string
    {
        $pick = null;
        foreach ($domains as $row) {
            if (! $row->isActive()) {
                continue;
            }
            if ($row->is_primary) {
                $pick = $row;
                break;
            }
            $pick ??= $row;
        }

        return $pick instanceof SiteComailDomain
            ? $this->webmailHost->forDomain($server, (string) $pick->domain)
            : $server->comailBaseUrl();
    }

    /**
     * `https://mail.<domain>` once MX is on CoMail (mailcow serves that host with
     * its own certificate). Hidden only when the last DNS check explicitly saw
     * the mail.<domain> CNAME missing or pointing elsewhere (the link would break).
     */
    private function domainWebmailUrl(SiteComailDomain $row): ?string
    {
        if (! $row->mxActive()) {
            return null;
        }

        $records = is_array($row->dns_check['records'] ?? null) ? $row->dns_check['records'] : [];
        foreach ($records as $record) {
            if (is_array($record) && ($record['key'] ?? null) === 'cname_mail' && ($record['status'] ?? null) !== 'ok') {
                return null;
            }
        }

        return 'https://mail.'.$row->domain;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mailboxRow(array $row): array
    {
        $address = strtolower((string) ($row['username'] ?? ''));

        return [
            'address' => $address,
            'local_part' => (string) ($row['local_part'] ?? strstr($address, '@', true)),
            'domain' => (string) ($row['domain'] ?? ComailDirectory::domainOf($address)),
            'name' => (string) ($row['name'] ?? ''),
            'quota_mb' => ComailDirectory::bytesToMb($row['quota'] ?? 0),
            'used_bytes' => (int) ($row['quota_used'] ?? 0),
            'percent' => (int) ($row['percent_in_use'] ?? 0),
            'messages' => (int) ($row['messages'] ?? 0),
            'active' => ComailDirectory::isActive($row),
            'must_change_password' => ComailDirectory::mustChangePassword($row),
            'created_at' => self::isoDate($row['created'] ?? null),
            'last_login_at' => self::isoDate($row['last_imap_login'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: int|string, address: string, goto: list<string>, active: bool, kind: string}
     */
    private function aliasRow(ComailDirectory $directory, array $row): array
    {
        $address = strtolower((string) ($row['address'] ?? ''));
        $goto = ComailDirectory::gotoList($row['goto'] ?? '');
        $kind = match (true) {
            str_starts_with($address, '@') => 'catchall',
            in_array($address, $goto, true), $directory->mailbox($address) !== null => 'forward',
            default => 'alias',
        };

        return [
            'id' => isset($row['filter_id']) ? (string) $row['id'] : (int) ($row['id'] ?? 0),
            'address' => $address,
            'goto' => $goto,
            'active' => (int) ($row['active_int'] ?? $row['active'] ?? 1) === 1,
            'kind' => $kind,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function migrationRow(array $row): array
    {
        $success = $row['success'] ?? null;

        return [
            'id' => (int) ($row['id'] ?? 0),
            'mailbox' => strtolower((string) ($row['user2'] ?? '')),
            'host' => (string) ($row['host1'] ?? ''),
            'port' => (int) ($row['port1'] ?? 0),
            'user' => (string) ($row['user1'] ?? ''),
            'security' => (string) ($row['enc1'] ?? ''),
            'active' => (int) ($row['active_int'] ?? $row['active'] ?? 0) === 1,
            'running' => (int) ($row['is_running'] ?? 0) === 1,
            'last_run_at' => self::isoDate($row['last_run'] ?? null),
            'success' => $success === null || $success === '' ? null : (int) $success === 1,
            'exit_status' => isset($row['exit_status']) && $row['exit_status'] !== '' ? (string) $row['exit_status'] : null,
        ];
    }

    private static function isoDate(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }

        try {
            return is_numeric($value)
                ? Carbon::createFromTimestamp((int) $value)->toIso8601String()
                : Carbon::parse((string) $value)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Success body. Objects are returned flat and also under `key`, so a client
     * may read either `json.address` or `json.mailbox.address`.
     *
     * @param  array<string, mixed>  $data
     */
    private function ok(array $data, int $status = 200, ?string $key = null): JsonResponse
    {
        $body = ['ok' => true] + $data;
        if ($key !== null) {
            $body[$key] = $data;
        }

        return response()->json($body, $status);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $code, 'message' => $message], $status);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(Site $site, Request $request, string $action, array $after): void
    {
        // On a share-group mailbox the acting site keeps the record; the owner is noted.
        $address = $after['address'] ?? $after['mailbox'] ?? null;
        if (is_string($address)) {
            $owner = ComailDirectory::sharedOwnerId($site, ComailDirectory::domainOf($address));
            if ($owner !== null) {
                $after['owner_site_id'] = $owner;
            }
        }

        AuditLog::query()->create([
            'actor_user_id' => null,
            'action' => $action,
            'subject_type' => $site->getMorphClass(),
            'subject_id' => $site->id,
            'after' => $after + ['site_id' => $site->id, 'source' => 'cms'],
            'ip' => $request->ip(),
        ]);
    }
}
