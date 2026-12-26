<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Jobs\LaunchSiteJob;
use App\Models\SiteAgreement;
use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use App\Services\SiteOrders\SiteLauncher;
use App\Services\SiteOrders\SiteOrderAddress;
use App\Services\SiteOrders\SiteOrderRefused;
use App\Services\SiteOrders\SiteOrders;
use App\Services\SiteOrders\StarterTheme;
use App\Support\Lists\ListFragment;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Self-service sites in the panel (docs/modules/site-orders.md). Super Admin only: it holds customer data and builds sites. */
class SiteOrderController extends Controller
{
    /** Filter values that are not a status of their own. */
    private const DELETION = 'deletion_pending';

    public function index(Request $request): Response
    {
        $this->authorize('ops.packages');

        $statuses = [...SiteOrder::STATUSES, self::DELETION];
        $status = $request->query('status', '');
        $filters = [
            'q' => mb_substr(trim($request->string('q')->toString()), 0, 100),
            'status' => is_string($status) && in_array($status, $statuses, true) ? $status : '',
        ];

        $rows = SiteOrder::query()
            ->with('package')
            ->when($filters['status'] === self::DELETION, fn (Builder $query) => $query->whereNotNull('deletion_pending_at'))
            ->when($filters['status'] !== '' && $filters['status'] !== self::DELETION, fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $like = '%'.addcslashes($filters['q'], '%_\\').'%';
                $query->where(fn (Builder $any) => $any
                    ->where('order_no', 'like', $like)
                    ->orWhere('host', 'like', $like)
                    ->orWhere('site_name', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_email', 'like', $like));
            })
            // What waits for a person on top, then the newest.
            ->orderByRaw("case when status = 'failed' then 0 else 1 end")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $chips = [];
        foreach (array_filter($filters, static fn (string $value): bool => $value !== '') as $key => $value) {
            $chips[] = [
                'key' => $key,
                'label' => (string) __('site_orders.filters.'.$key),
                'value' => $key === 'status' ? (string) __('site_orders.statuses.'.$value) : $value,
                'url' => route('ops.site-orders.index', array_filter([...$filters, $key => ''])),
            ];
        }

        return ListFragment::respond($request, 'ops.site-orders.index', 'ops.site-orders._region', [
            'orders' => $rows,
            'statuses' => $statuses,
            'filters' => $filters,
            'activeFilters' => $chips,
            'filtersActive' => $chips !== [],
            'total' => $rows->total() > 0 ? $rows->total() : SiteOrder::query()->count(),
            'enabled' => SiteOrderSetting::isOn(),
        ]);
    }

    public function show(Request $request, SiteOrder $order): Response
    {
        $this->authorize('ops.packages');
        $order->load(['site', 'package', 'payments' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id')]);
        $settings = SiteOrderSetting::current();

        return ListFragment::respond($request, 'ops.site-orders.show', 'ops.site-orders._detail', [
            'order' => $order,
            'enabled' => $settings->enabled,
            'choice' => $order->applied_theme === null ? StarterTheme::for($order, $settings) : null,
        ]);
    }

    public function create(): View
    {
        $this->authorize('ops.packages');
        $settings = SiteOrderSetting::current();

        return view('ops.site-orders.create', [
            'settings' => $settings,
            'packages' => SitePackage::query()->where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, SiteOrders $orders): RedirectResponse
    {
        $this->authorize('ops.packages');
        $line = 'not_regex:/[\r\n]/';
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:160', $line],
            'customer_email' => ['required', 'string', 'email:rfc', 'max:190'],
            'customer_phone' => ['nullable', 'string', 'max:40', 'regex:/\A[0-9+() .-]+\z/'],
            'site_name' => ['required', 'string', 'max:160', $line],
            'subdomain' => ['nullable', 'string', 'min:2', 'max:34', 'regex:'.SiteOrderAddress::LABEL],
            'site_package_id' => ['required', Rule::exists('site_packages', 'id')->where('is_active', true)],
            'period' => ['required', Rule::in(SiteAgreement::PERIODS)],
        ], [], (array) __('site_orders.fields'));

        // The panel says so instead of quietly opening `name-2`.
        if (filled($data['subdomain'] ?? null) && ! SiteOrderAddress::isFree($data['subdomain'], SiteOrderSetting::current()->domain())) {
            throw ValidationException::withMessages(['subdomain' => __('site_orders.create.taken')]);
        }

        try {
            $order = $orders->open($data, $request->user(), $request->ip());
        } catch (SiteOrderRefused $refused) {
            return redirect()->route('ops.site-orders.create')->withInput()->with('error', $refused->getMessage());
        }

        return $this->to($order, 'status', __('site_orders.flash.opened', ['host' => $order->host]));
    }

    public function retry(Request $request, SiteOrder $order, SiteLauncher $launcher): RedirectResponse
    {
        $this->authorize('ops.packages');

        try {
            $launcher->retry($order, $request->user(), $request->ip());
        } catch (SiteOrderRefused $refused) {
            return $this->to($order, 'error', $refused->getMessage());
        }
        LaunchSiteJob::dispatch((string) $order->id);

        return $this->to($order, 'status', __('site_orders.flash.retried'));
    }

    /** A payment that did not come through the shop. */
    public function payment(Request $request, SiteOrder $order, SiteOrders $orders): RedirectResponse
    {
        $this->authorize('ops.packages');
        $data = $request->validate([
            'payment_no' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]{2,63}\z/'],
            'period' => ['required', Rule::in(SiteAgreement::PERIODS)],
        ], [], (array) __('site_orders.fields'));

        try {
            $renewed = $orders->recordPayment($order, $data['period'], $data['payment_no'], $request->user(), $request->ip());
        } catch (SiteOrderRefused $refused) {
            return $this->to($order, 'error', $refused->getMessage());
        }

        return $this->to($order, 'status', __('site_orders.flash.renewed', ['date' => $renewed->period_end?->format('d.m.Y')]));
    }

    private function to(SiteOrder $order, string $kind, mixed $message): RedirectResponse
    {
        return redirect()->route('ops.site-orders.show', $order)->with($kind, $message);
    }
}
