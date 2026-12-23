<?php

namespace App\Services\SearchConsole;

use RuntimeException;

/** The message is a short code (`search_console.errors.*`), never text or data from Google. */
final class GoogleOAuthException extends RuntimeException {}
