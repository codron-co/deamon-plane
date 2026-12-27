<?php

namespace App\Enums;

enum AppInstanceStatus: string
{
    /** No Coolify application yet. */
    case Pending = 'pending';

    case Active = 'active';

    /** Another site holds the same Coolify uuid; the uuid is in `conflict_uuid`. */
    case Conflict = 'conflict';
}
