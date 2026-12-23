<?php

namespace App\Models;

use App\Services\Push\ApnsKey;
use App\Services\Push\FcmAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * An Apple (.p8) or Google (service account) key of the push gateway. The key is stored encrypted
 * and never leaves Plane: screens, audit and API only get the label and the last four characters
 * of its id (docs/modules/push-gateway.md).
 */
class PushCredential extends Model
{
    use HasUlids;

    public const KIND_APNS = 'apns';

    public const KIND_FCM = 'fcm';

    public const ENVIRONMENTS = ['all', 'production', 'sandbox'];

    /** @var list<string> */
    protected $fillable = ['kind', 'label', 'environment', 'last4', 'secret'];

    /** @var list<string> */
    protected $hidden = ['secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['secret' => 'encrypted:array'];
    }

    public function serves(string $environment): bool
    {
        return in_array($this->environment, ['all', $environment], true);
    }

    /** Null when the stored key cannot be read any more. */
    public function apnsKey(): ?ApnsKey
    {
        $secret = $this->kind === self::KIND_APNS ? $this->readSecret() : [];

        return ApnsKey::from((string) ($secret['key_id'] ?? ''), (string) ($secret['team_id'] ?? ''), (string) ($secret['private_key'] ?? ''));
    }

    public function fcmAccount(): ?FcmAccount
    {
        return $this->kind === self::KIND_FCM ? FcmAccount::from($this->readSecret()) : null;
    }

    /** @return Builder<SiteMobileApp> */
    public function apps(): Builder
    {
        return SiteMobileApp::query()->where(fn (Builder $query): Builder => $query
            ->where('apns_production_credential_id', $this->id)
            ->orWhere('apns_sandbox_credential_id', $this->id)
            ->orWhere('fcm_credential_id', $this->id));
    }

    /** @return array{id: string, kind: string, label: string, environment: string|null, defined: bool, last4: string} */
    public function summary(): array
    {
        return [
            'id' => (string) $this->id,
            'kind' => $this->kind,
            'label' => $this->label,
            'environment' => $this->environment,
            'defined' => true,
            'last4' => $this->last4,
        ];
    }

    /** @return array<string, mixed> */
    private function readSecret(): array
    {
        try {
            return (array) $this->getAttribute('secret');
        } catch (Throwable) {
            return [];
        }
    }
}
