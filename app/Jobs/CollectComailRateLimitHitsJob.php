<?php

namespace App\Jobs;

use App\Models\MailServer;
use App\Services\Comail\ComailRateLimitLog;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads mailcow's rate-limit log (never writes to mailcow). A mailcow that does
 * not answer is logged by the client and read again on the next run.
 */
class CollectComailRateLimitHitsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(ComailRateLimitLog $log): void
    {
        $server = MailServer::comail();
        if (! $server instanceof MailServer) {
            return;
        }

        try {
            $log->collect(MailcowClient::forServer($server));
        } catch (MailcowException) {
            return;
        }
    }
}
