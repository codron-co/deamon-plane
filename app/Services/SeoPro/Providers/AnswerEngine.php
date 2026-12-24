<?php

namespace App\Services\SeoPro\Providers;

use App\Services\SeoPro\Measured;
use App\Services\SeoPro\ProviderException;

/** An answer engine that searches the web before it answers. */
interface AnswerEngine extends ProviderCheck
{
    /** @throws ProviderException */
    public function ask(string $question): Measured;
}
