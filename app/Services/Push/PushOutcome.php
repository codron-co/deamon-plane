<?php

namespace App\Services\Push;

enum PushOutcome: string
{
    case Sent = 'sent';
    /** The device takes no notifications any more: the site deletes its record. */
    case Gone = 'gone';
    /** Temporary: try again later. */
    case Retry = 'retry';
    /** Permanent, for this device only. */
    case Failed = 'failed';
    /** Key or app id problem: no device of the same environment gets anything. */
    case Misconfigured = 'misconfigured';
}
