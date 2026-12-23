<?php

namespace App\Services\MailCustomers;

use App\Models\AuditLog;
use App\Models\MailManager;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who acts through the shared mail controllers when it is not a signed CMS call. The middleware
 * that authenticated the person puts it on the request (attribute, never input); every audit row
 * written during that request is then stamped with it (AuditLog::creating), whatever the row says.
 */
final class MailActor
{
    public const ATTRIBUTE = 'mailActor';

    private function __construct(
        public readonly string $source,
        public readonly string $label,
        public readonly ?int $userId = null,
        public readonly ?string $managerId = null,
        /** Where a card checkout ends; null = the address the caller sent (checked per site). */
        public readonly ?string $returnUrl = null,
    ) {}

    public static function manager(MailManager $manager): self
    {
        return new self('portal', (string) $manager->email, null, (string) $manager->id, MailPortal::url('paket'));
    }

    public static function staff(User $user): self
    {
        return new self('ops', (string) $user->email, (int) $user->getKey());
    }

    public static function of(Request $request): ?self
    {
        $actor = $request->attributes->get(self::ATTRIBUTE);

        return $actor instanceof self ? $actor : null;
    }

    public static function stamp(AuditLog $log): void
    {
        $actor = self::of(request());
        if ($actor === null) {
            return;
        }

        $log->actor_user_id ??= $actor->userId;
        $after = is_array($log->after) ? $log->after : [];
        $after['source'] = $actor->source;
        if ($actor->managerId !== null) {
            $after['manager_id'] = $actor->managerId;
            $after['manager'] = $actor->label;
        }
        $log->after = $after;
    }
}
