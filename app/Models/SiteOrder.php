<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An order that exists before its site (docs/modules/site-orders.md).
 *
 * launching → active, or failed with the error of one step; active → grace → suspended → active
 * with the payments; closed once the site is gone. Never deletes anything.
 *
 * @property string $id
 * @property string $order_no
 * @property string $source
 * @property string|null $fingerprint
 * @property string $customer_name
 * @property string $customer_email
 * @property string|null $customer_phone
 * @property string|null $site_package_id
 * @property string $period
 * @property string|null $amount
 * @property int $vat_rate
 * @property string|null $total
 * @property string $currency
 * @property string $site_name
 * @property string $label
 * @property string $host
 * @property string|null $custom_domain
 * @property string|null $requested_theme
 * @property list<string>|null $requested_modules
 * @property string|null $applied_theme
 * @property string|null $theme_fallback
 * @property string $status
 * @property string|null $site_id
 * @property array<string, array<string, mixed>>|null $steps
 * @property Carbon|null $launched_at
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property Carbon|null $grace_ends_at
 * @property Carbon|null $suspended_at
 * @property Carbon|null $deletion_pending_at
 * @property bool $stopped_site
 * @property string|null $access_error
 * @property Carbon|null $access_tried_at
 * @property array<string, string>|null $notified
 * @property string|null $mail_error
 * @property int|null $created_by
 * @property Carbon $created_at
 */
class SiteOrder extends Model
{
    use HasUlids;

    public const SOURCE_WEBHOOK = 'webhook';

    public const SOURCE_MANUAL = 'manual';

    public const LAUNCHING = 'launching';

    public const FAILED = 'failed';

    public const ACTIVE = 'active';

    public const GRACE = 'grace';

    public const SUSPENDED = 'suspended';

    public const CLOSED = 'closed';

    public const STATUSES = [self::LAUNCHING, self::FAILED, self::ACTIVE, self::GRACE, self::SUSPENDED, self::CLOSED];

    /** In the order they run. The address comes before the theme: the site agent is reached through it. */
    public const STEPS = ['create_site', 'provision', 'address', 'theme', 'admin_invite', 'welcome_mail'];

    /** @var list<string> */
    protected $fillable = [
        'order_no', 'source', 'fingerprint', 'customer_name', 'customer_email', 'customer_phone', 'site_package_id',
        'period', 'amount', 'vat_rate', 'total', 'currency', 'site_name', 'label', 'host', 'custom_domain',
        'requested_theme', 'requested_modules', 'applied_theme', 'theme_fallback', 'status', 'site_id', 'steps',
        'launched_at', 'period_start', 'period_end', 'grace_ends_at', 'suspended_at', 'deletion_pending_at',
        'stopped_site', 'access_error', 'access_tried_at', 'notified', 'mail_error', 'created_by',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['stopped_site' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'total' => 'decimal:2',
            'vat_rate' => 'integer',
            'requested_modules' => 'array',
            'steps' => 'array',
            'notified' => 'array',
            'stopped_site' => 'boolean',
            'launched_at' => 'datetime',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'grace_ends_at' => 'datetime',
            'suspended_at' => 'datetime',
            'deletion_pending_at' => 'datetime',
            'access_tried_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /** @return BelongsTo<SitePackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(SitePackage::class, 'site_package_id');
    }

    /** @return HasMany<SiteOrderPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SiteOrderPayment::class);
    }

    public function url(): string
    {
        return 'https://'.$this->host;
    }

    public function stepDone(string $step): bool
    {
        return ($this->steps[$step]['state'] ?? null) === 'done';
    }

    /** @return array<string, mixed> */
    public function step(string $step): array
    {
        return $this->steps[$step] ?? [];
    }

    /** @param  array<string, mixed>  $values */
    public function putStep(string $step, array $values): void
    {
        $steps = $this->steps ?? [];
        $steps[$step] = [...($steps[$step] ?? []), ...$values];
        $this->steps = $steps;
        $this->save();
    }

    /** The first step that is not done; null once the site is delivered. */
    public function currentStep(): ?string
    {
        foreach (self::STEPS as $step) {
            if (! $this->stepDone($step)) {
                return $step;
            }
        }

        return null;
    }

    /** The site is gone for good; nothing is built, mailed or charged for this order any more. */
    public function close(): void
    {
        $this->fill(['status' => self::CLOSED, 'grace_ends_at' => null, 'deletion_pending_at' => null])->save();
        $this->audit('site_order.closed');
    }

    /** @param  array<string, mixed>  $after */
    public function audit(string $action, array $after = [], ?User $actor = null, ?string $ip = null): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'subject_type' => self::class,
            'subject_id' => (string) $this->id,
            'before' => null,
            'after' => ['order' => $this->order_no, 'host' => $this->host, 'status' => $this->status] + $after,
            'ip' => $ip,
        ]);
    }
}
