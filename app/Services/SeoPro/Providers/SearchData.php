<?php

namespace App\Services\SeoPro\Providers;

use App\Services\SeoPro\Measured;
use App\Services\SeoPro\ProviderException;
use App\Services\SeoPro\QueuedTask;

/** Google search data for Turkey: keywords, ranks, map results and backlinks. */
interface SearchData
{
    /**
     * @param  list<string>  $seeds
     *
     * @throws ProviderException
     */
    public function keywords(array $seeds, int $limit): Measured;

    /**
     * @param  list<string>  $hosts  the site's own hosts, matched exactly
     *
     * @throws ProviderException
     */
    public function rank(string $keyword, string $device, array $hosts): Measured;

    /**
     * The same measurement through the provider's cheaper queue. This is what gets charged.
     *
     * @throws ProviderException
     */
    public function queueRank(string $keyword, string $device): QueuedTask;

    /**
     * Result of a queued rank, in the form of rank(); null while it is not ready. Free.
     *
     * @param  list<string>  $hosts
     *
     * @throws ProviderException
     */
    public function queuedRank(string $taskId, array $hosts): ?Measured;

    /** @throws ProviderException */
    public function mapPoint(string $keyword, float $lat, float $lng, int $zoom, ?string $placeId, ?string $name): Measured;

    /** @throws ProviderException */
    public function backlinks(string $host, int $limit): Measured;
}
