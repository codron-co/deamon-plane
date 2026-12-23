<?php

namespace App\Services\MailCustomers;

use App\Models\MailServer;
use App\Models\Site;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailLimits;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;

/**
 * Keeps the mailbox count and storage of mail-only customers on their Plane row, so the list
 * and the filters never call mailcow. A failed read keeps the last measurement.
 */
final class MailCustomerUsage
{
    /** Used share of the package storage from which a customer counts as filling up. */
    public const FULL_PERCENT = 90;

    public function __construct(private readonly ComailLimits $limits) {}

    /**
     * @throws MailcowException
     */
    public function refresh(Site $site): void
    {
        $server = MailServer::comail();
        if (! $server instanceof MailServer || ! $site->isMailOnly()) {
            return;
        }

        $this->store($site, $this->limits->usage(new ComailDirectory($site, MailcowClient::forServer($server))));
    }

    /**
     * @return bool false when mailcow did not answer
     */
    public function refreshQuietly(Site $site): bool
    {
        try {
            $this->refresh($site);

            return true;
        } catch (MailcowException) {
            return false;
        }
    }

    /**
     * @param  array{mailboxes: int, storage_allocated_mb: int, storage_used_bytes: int}  $usage  ComailLimits::usage()
     */
    public function store(Site $site, array $usage): void
    {
        // Not an edit of the customer: updated_at stays.
        $site->forceFill([
            'comail_mailbox_count' => $usage['mailboxes'],
            'comail_used_bytes' => $usage['storage_used_bytes'],
            'comail_allocated_mb' => $usage['storage_allocated_mb'],
            'comail_usage_at' => now(),
        ]);
        $site->timestamps = false;
        $site->saveQuietly();
        $site->timestamps = true;
    }
}
