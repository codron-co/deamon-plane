<?php

namespace App\Enums;

/**
 * Who a Coolify application belongs to.
 */
enum AppInstanceKind: string
{
    /** One Coolify application, one site (every site before the shared pool). */
    case Dedicated = 'dedicated';

    /** One Coolify application that serves many sites. */
    case Pool = 'pool';
}
