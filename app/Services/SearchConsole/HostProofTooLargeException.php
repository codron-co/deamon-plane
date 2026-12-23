<?php

namespace App\Services\SearchConsole;

use RuntimeException;

/** Stops a download: a proof is a few bytes. */
final class HostProofTooLargeException extends RuntimeException {}
