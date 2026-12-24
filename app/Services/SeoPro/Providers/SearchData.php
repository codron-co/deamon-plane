<?php

namespace App\Services\SeoPro\Providers;

use App\Services\SeoPro\Measured;
use App\Services\SeoPro\ProviderException;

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

    /** @throws ProviderException */
    public function mapPoint(string $keyword, float $lat, float $lng, int $zoom, ?string $placeId, ?string $name): Measured;

    /** @throws ProviderException */
    public function backlinks(string $host, int $limit): Measured;
}
