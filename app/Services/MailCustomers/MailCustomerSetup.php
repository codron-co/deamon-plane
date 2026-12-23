<?php

namespace App\Services\MailCustomers;

use App\Models\MailPackage;
use App\Models\MailServer;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailDns;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Comail\ComailException;
use App\Services\Comail\ComailLimits;
use App\Services\Comail\ComailMailboxService;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Everything the operator's "new mail customer" form does around MailCustomerCreator: first
 * mailboxes with a password link each, the manager's invitation, the first DNS check. The
 * customer exists once create() returned; what failed after that is reported row by row.
 */
final class MailCustomerSetup
{
    public const CREATED = 'created';

    public const EXISTS = 'exists';

    public const FAILED = 'failed';

    public function __construct(
        private readonly MailCustomerCreator $creator,
        private readonly ComailMailboxService $mailboxes,
        private readonly MailPasswordLinks $passwordLinks,
        private readonly MailManagers $managers,
        private readonly ComailDomainProvisioner $provisioner,
        private readonly ComailLimits $limits,
        private readonly ComailDns $dns,
        private readonly MailCustomerUsage $usage,
    ) {}

    /**
     * The urls in the result are shown once; they are not stored, logged or audited.
     *
     * @param  list<array{local_part: string, quota_mb?: int|null}>  $mailboxes
     * @param  array{email: string, name?: string|null}|null  $manager
     * @param  callable(Site, string, array<string, mixed>): void  $audit
     * @return array{
     *     site: Site,
     *     adopted: bool,
     *     found: array{mailboxes: list<string>, aliases: int}|null,
     *     mailboxes: list<array{address: string, status: string, message: string|null, url: string|null, expires_at: string|null}>,
     *     manager: array{email: string, status: string, message: string|null, url: string|null, mailed: bool}|null,
     *     complete: bool,
     * }
     *
     * @throws ComailException|MailcowException when there is no customer
     */
    public function create(string $name, string $domain, MailPackage $package, array $mailboxes, ?array $manager, string $actor, callable $audit): array
    {
        $domain = self::normalize($domain);
        $server = MailServer::comail() ?? throw ComailException::notConfigured();
        $client = MailcowClient::forServer($server);
        MailCustomerCreator::assertFree($domain);
        $adopted = $client->domain($domain) !== null;

        $site = $this->creator->create($name, $domain, $package);
        $directory = new ComailDirectory($site, $client);

        // Null when mailcow stopped answering after the customer was made.
        $found = null;
        if ($adopted) {
            try {
                $found = [
                    'mailboxes' => array_map(static fn (array $row): string => strtolower((string) $row['username']), $directory->mailboxes()),
                    'aliases' => count($directory->aliases()),
                ];
            } catch (MailcowException) {
                $directory->forget();
            }
        }
        $audit($site, 'mail_customer.created', [
            'domain' => $domain,
            'package' => $package->slug,
            'adopted' => $adopted,
        ] + ($found === null ? [] : ['found_mailboxes' => count($found['mailboxes'])]));

        $rows = array_map(fn (array $box): array => $this->mailbox($directory, $domain, $box, $actor, $audit), $mailboxes);
        $managerRow = $manager === null ? null : $this->manager($site, $manager, $actor);

        $this->checkDns($site->comailDomains()->get());
        $this->usage->refreshQuietly($site);

        return [
            'site' => $site->refresh(),
            'adopted' => $adopted,
            'found' => $found,
            'mailboxes' => $rows,
            'manager' => $managerRow,
            'complete' => collect($rows)->every(static fn (array $row): bool => $row['message'] === null)
                && ($managerRow === null || $managerRow['message'] === null),
        ];
    }

    /**
     * A further domain of an existing customer: added, or adopted as it is when mailcow has it.
     *
     * @return array{row: SiteComailDomain, adopted: bool}
     *
     * @throws ComailException|MailcowException
     */
    public function addDomain(Site $site, string $domain): array
    {
        $domain = self::normalize($domain);
        // The same rule as for a first domain: no www, preview, demo or test hosts.
        if (ComailDomainProvisioner::primaryHost(new Site(['primary_domain' => $domain])) !== $domain) {
            throw ComailException::validation('Bu alan adı E-posta için kullanılamaz.');
        }
        MailCustomerCreator::assertFree($domain);
        $this->limits->assertCanAddDomain($site);

        $server = MailServer::comail() ?? throw ComailException::notConfigured();
        $adopted = MailcowClient::forServer($server)->domain($domain) !== null;
        // All or nothing in Plane, as for a new customer.
        $row = DB::transaction(fn (): SiteComailDomain => $this->provisioner->ensure($site, $domain, primary: false, adopt: true));

        $this->checkDns([$row]);
        $this->usage->refreshQuietly($site);

        return ['row' => $row->refresh(), 'adopted' => $adopted];
    }

    /**
     * @param  iterable<SiteComailDomain>  $rows
     * @return bool false when a check could not run
     */
    public function checkDns(iterable $rows): bool
    {
        $done = true;
        foreach ($rows as $row) {
            try {
                $this->dns->check($row);
            } catch (Throwable $exception) {
                Log::warning('mail_customer.dns_check_failed', ['domain' => $row->domain, 'error' => $exception::class]);
                $done = false;
            }
        }

        return $done;
    }

    /**
     * @param  array{local_part: string, quota_mb?: int|null}  $box
     * @param  callable(Site, string, array<string, mixed>): void  $audit
     * @return array{address: string, status: string, message: string|null, url: string|null, expires_at: string|null}
     */
    private function mailbox(ComailDirectory $directory, string $domain, array $box, string $actor, callable $audit): array
    {
        $site = $directory->site;
        $local = strtolower(trim($box['local_part']));
        $address = $local.'@'.$domain;
        $result = ['address' => $address, 'status' => self::FAILED, 'message' => null, 'url' => null, 'expires_at' => null];

        try {
            if ($directory->mailbox($address) !== null) {
                return ['status' => self::EXISTS] + $result;
            }

            // Nobody learns this password: the user sets one with the link.
            $created = $this->mailboxes->create($directory, $local, $domain, null, ComailMailboxService::generatePassword(), $box['quota_mb'] ?? null, false, true);
            $result['status'] = self::CREATED;
            $this->passwordLinks->cancel($address);
            $audit($site, 'comail.mailbox_created', ['address' => $address, 'quota_mb' => $created['quota_mb'], 'welcome_mail' => $created['welcome_mail']]);

            $link = $this->passwordLinks->create($site, $address, $actor);
            $audit($site, 'comail.password_link_created', ['address' => $address, 'expires_at' => $link['expires_at']]);

            return $link + $result;
        } catch (ComailException|MailcowException $exception) {
            return ['message' => MailCustomerState::message($exception)] + $result;
        }
    }

    /**
     * @param  array{email: string, name?: string|null}  $manager
     * @return array{email: string, status: string, message: string|null, url: string|null, mailed: bool}
     */
    private function manager(Site $site, array $manager, string $actor): array
    {
        try {
            $invite = $this->managers->invite($site, $manager['email'], $manager['name'] ?? null, $actor);
        } catch (ComailException $exception) {
            return ['email' => $manager['email'], 'status' => self::FAILED, 'message' => $exception->getMessage(), 'url' => null, 'mailed' => false];
        }

        return ['email' => (string) $invite['manager']->email, 'status' => self::CREATED, 'message' => null, 'url' => $invite['url'], 'mailed' => $invite['mailed']];
    }

    public static function normalize(string $domain): string
    {
        return strtolower(rtrim(trim($domain), '.'));
    }
}
