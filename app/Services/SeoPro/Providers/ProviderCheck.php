<?php

namespace App\Services\SeoPro\Providers;

use App\Services\SeoPro\ProviderException;

/** "Bağlantıyı dene": the cheapest call that shows whether the stored key works. */
interface ProviderCheck
{
    /** @throws ProviderException */
    public function check(): void;
}
