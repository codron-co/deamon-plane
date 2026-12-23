<?php

namespace App\Services\SearchConsole;

/** What a host answered when Plane asked whether it serves a site. */
enum HostProof
{
    /** It holds the site's agent secret. */
    case Proven;

    /** It answered without a valid proof, or the name does not exist. */
    case Refused;

    /** It could not be asked just now; this says nothing about whose host it is. */
    case Unknown;
}
