<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Content of the bank receipt of one request, base64. Kept in the database because only
 * storage/app/public and storage/app/backups outlive a deploy of the Plane container,
 * and the first of them is served to everybody.
 *
 * Deleted by the daily model:prune some time after the decision (ops.package_requests);
 * the request keeps the name, type and size. Pruned in bulk, so no content is ever loaded.
 *
 * @property string $site_package_request_id
 * @property string $content
 */
class SitePackageRequestReceipt extends Model
{
    use MassPrunable;

    protected $primaryKey = 'site_package_request_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['site_package_request_id', 'content'];

    /** Never in an array, a log or an answer by accident. */
    protected $hidden = ['content'];

    /**
     * @return BelongsTo<SitePackageRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SitePackageRequest::class, 'site_package_request_id');
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $days = array_filter([
            SitePackageRequest::STATUS_APPROVED => (int) config('ops.package_requests.receipt_days_approved'),
            SitePackageRequest::STATUS_DECLINED => (int) config('ops.package_requests.receipt_days_declined'),
        ], static fn (int $days): bool => $days > 0);

        return static::query()->whereHas('request', function (Builder $request) use ($days): void {
            // Matches nothing by itself: a missing setting keeps the files.
            $request->where(function (Builder $query) use ($days): void {
                $query->whereRaw('1 = 0');
                foreach ($days as $status => $count) {
                    $query->orWhere(fn (Builder $one) => $one->where('status', $status)->where('decided_at', '<', now()->subDays($count)));
                }
            });
        });
    }
}
