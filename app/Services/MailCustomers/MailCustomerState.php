<?php

namespace App\Services\MailCustomers;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Comail\ComailException;
use App\Services\Comail\MailcowException;

/**
 * Opens and closes a mail-only customer. Closing switches its domains off in mailcow (senders
 * get a temporary error and try again) and stops the managers' access; nothing is deleted.
 */
final class MailCustomerState
{
    public const OPEN = 'open';

    /** The customer is open but a domain is still off in mailcow (adopted that way). */
    public const MAIL_CLOSED = 'mail_closed';

    public const CLOSED = 'closed';

    public const ARCHIVED = 'archived';

    public function __construct(private readonly ComailDomainProvisioner $provisioner) {}

    public static function of(Site $site): string
    {
        return match (true) {
            $site->trashed() || $site->status === SiteStatus::Archived => self::ARCHIVED,
            $site->status !== SiteStatus::Active => self::CLOSED,
            $site->comailDomains->contains(static fn (SiteComailDomain $row): bool => ! $row->isMailcowActive()) => self::MAIL_CLOSED,
            default => self::OPEN,
        };
    }

    /**
     * Opens every closed domain, or only `$domain`. The customer opens with the first of them.
     *
     * @return array{changed: list<string>, failed: array<string, string>} failed: domain => reason
     *
     * @throws ComailException|MailcowException when no domain could be opened
     */
    public function open(Site $site, ?string $domain = null): array
    {
        $rows = $site->comailDomains()->orderByDesc('is_primary')->orderBy('domain')->get();
        $closed = $rows->reject(static fn (SiteComailDomain $row): bool => $row->isMailcowActive())
            ->when($domain !== null, static fn ($list) => $list->where('domain', strtolower((string) $domain)));

        [$result, $first] = $this->switch($closed, true);
        if ($first !== null && $result['changed'] === []) {
            throw $first;
        }
        if ($rows->contains(static fn (SiteComailDomain $row): bool => $row->isMailcowActive())) {
            $site->forceFill(['status' => SiteStatus::Active])->save();
        }
        $site->unsetRelation('comailDomains');

        return $result;
    }

    /**
     * The customer counts as closed only once every domain is off; after a failure it stays
     * open and the call can be repeated.
     *
     * @return array{changed: list<string>, failed: array<string, string>}
     */
    public function close(Site $site): array
    {
        $open = $site->comailDomains()->orderByDesc('is_primary')->orderBy('domain')->get()
            ->filter(static fn (SiteComailDomain $row): bool => $row->isMailcowActive());

        [$result] = $this->switch($open, false);
        if ($result['failed'] === []) {
            $site->forceFill(['status' => SiteStatus::Stopped])->save();
        }
        $site->unsetRelation('comailDomains');

        return $result;
    }

    /**
     * @param  iterable<SiteComailDomain>  $rows
     * @return array{0: array{changed: list<string>, failed: array<string, string>}, 1: ComailException|MailcowException|null}
     */
    private function switch(iterable $rows, bool $active): array
    {
        $result = ['changed' => [], 'failed' => []];
        $first = null;
        foreach ($rows as $row) {
            try {
                $this->provisioner->setActive($row, $active);
                $result['changed'][] = (string) $row->domain;
            } catch (ComailException|MailcowException $exception) {
                $first ??= $exception;
                $result['failed'][(string) $row->domain] = self::message($exception);
            }
        }

        return [$result, $first];
    }

    public static function message(ComailException|MailcowException $exception): string
    {
        return $exception instanceof MailcowException ? $exception->turkishMessage() : $exception->getMessage();
    }
}
