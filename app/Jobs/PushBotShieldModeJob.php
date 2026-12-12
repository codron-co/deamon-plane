<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\BotShield\BotShieldResult;
use App\Services\BotShield\BotShieldSwitch;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pushes the requested bot shield mode to one site. The mode is not part of the
 * job: it is read when the push runs, so a late retry sends the current one.
 */
class PushBotShieldModeJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const BUSY_RELEASE_SECONDS = 15;

    public int $tries = 6;

    public int $timeout = 60;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $siteId) {}

    public function uniqueId(): string
    {
        return $this->siteId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 180, 600];
    }

    public function handle(BotShieldSwitch $switch): void
    {
        $site = Site::query()->find($this->siteId);
        $result = $site === null ? null : $switch->pushRequested($site);
        if ($result === null || $result->ok) {
            return;
        }

        if ($result->error === BotShieldResult::BUSY) {
            $this->release(self::BUSY_RELEASE_SECONDS);

            return;
        }

        if (in_array(Str::before((string) $result->error, ':'), BotShieldSwitch::PERMANENT_ERRORS, true)) {
            return;
        }

        throw new RuntimeException('Bot shield push failed for site '.$this->siteId.'.');
    }
}
