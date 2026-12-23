<?php

namespace App\Http\Controllers\Ops;

use App\Enums\SiteStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ApplyComailPackageJob;
use App\Models\MailManagerAccess;
use App\Models\MailPackage;
use App\Models\Site;
use App\Services\Comail\ComailException;
use App\Services\Comail\MailcowException;
use App\Services\MailCustomers\MailCustomerList;
use App\Services\MailCustomers\MailCustomerSetup;
use App\Services\MailCustomers\MailCustomerState;
use App\Services\MailCustomers\MailManagers;
use App\Services\MailCustomers\MailPortal;
use App\Support\Lists\ListFragment;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

/**
 * Customers who only buy corporate mail (docs/modules/mail-customers.md): list, creation and the
 * customer page. Mailboxes, aliases and DNS on that page are the shared mail panel over
 * StaffMailCustomerApi. The JSON answers serve the MCP tools and the page's own forms.
 */
class MailCustomerController extends Controller
{
    private const PER_PAGE = 50;

    private const LOCAL_PART = '/\A[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?\z/';

    private const HOSTNAME = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/';

    public function index(Request $request): Response|JsonResponse
    {
        $this->authorize('viewAny', Site::class);

        $q = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $view = $request->string('view')->toString();
        $view = in_array($view, MailCustomerList::VIEWS, true) ? $view : '';

        // The views are read from stored JSON and dates; there are few enough customers to do it here.
        $matching = MailCustomerList::search($q)
            ->when($view === MailCustomerList::VIEW_CLOSED, static fn ($query) => $query->withTrashed())
            ->with(['comailDomains', 'mailPackage'])
            ->get()
            ->filter(static fn (Site $site): bool => MailCustomerList::inView($site, $view))
            ->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $customers = (new LengthAwarePaginator($matching->forPage($page, self::PER_PAGE)->values(), $matching->count(), self::PER_PAGE, $page, ['path' => $request->url()]))->withQueryString();

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'customers' => $customers->getCollection()->map(MailCustomerList::row(...))->all(),
                'page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'total' => $customers->total(),
                'packages' => $this->packages()->map(static fn (MailPackage $package): array => $package->only([
                    'id', 'slug', 'name', 'mailbox_limit', 'storage_mb', 'mailbox_max_quota_mb', 'alias_limit', 'domain_limit', 'price_monthly', 'price_yearly', 'currency',
                ]))->all(),
            ]);
        }

        return ListFragment::respond($request, 'ops.mail-customers.index', 'ops.mail-customers._region', [
            'customers' => $customers,
            'filters' => ['q' => $q, 'view' => $view],
            'filtersActive' => $q !== '' || $view !== '',
            'total' => Site::mailOnly()->withTrashed()->count(),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Site::class);

        return response()->view('ops.mail-customers.create', ['packages' => $this->packages()]);
    }

    /**
     * The page answers the POST itself: its links are shown once and must not wait in the session.
     */
    public function store(Request $request, MailCustomerSetup $setup): Response|JsonResponse|RedirectResponse
    {
        $this->authorize('create', Site::class);

        $request->merge([
            'domain' => MailCustomerSetup::normalize((string) $request->input('domain')),
            'manager_email' => MailManagers::normalize((string) $request->input('manager_email')),
            // An untouched row of the form is no mailbox.
            'mailboxes' => collect((array) $request->input('mailboxes'))
                ->filter(static fn (mixed $row): bool => is_array($row) && filled($row['local_part'] ?? null))
                ->map(static fn (array $row): array => ['local_part' => strtolower(trim((string) $row['local_part'])), 'quota_mb' => $row['quota_mb'] ?? null])
                ->values()->all(),
        ]);
        $domain = (string) $request->input('domain');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'domain' => ['required', 'string', 'max:253', 'regex:'.self::HOSTNAME],
            'mail_package_id' => ['required', 'string', $this->packageRule()],
            'mailboxes' => ['array', 'max:50'],
            'mailboxes.*.local_part' => ['required', 'string', 'max:64', 'distinct', 'regex:'.self::LOCAL_PART],
            'mailboxes.*.quota_mb' => ['nullable', 'integer', 'min:1'],
            'manager_name' => ['nullable', 'string', 'max:160'],
            'manager_email' => ['nullable', 'email', 'max:190', static function (string $attribute, mixed $value, Closure $fail) use ($domain): void {
                if ($domain !== '' && str_ends_with((string) $value, '@'.$domain)) {
                    $fail(__('mail_customers.errors.manager_inside', ['domain' => $domain]));
                }
            }],
        ], [
            'domain.regex' => __('mail_customers.errors.domain'),
            'mail_package_id.required' => __('mail_customers.errors.package'),
            'mailboxes.*.local_part.regex' => __('mail_customers.errors.local_part'),
            'mailboxes.*.local_part.distinct' => __('mail_customers.errors.local_part_twice'),
        ], [
            'name' => __('mail_customers.create.name'),
            'domain' => __('mail_customers.create.domain'),
            'mailboxes.*.quota_mb' => __('mail_customers.create.quota'),
            'manager_email' => __('mail_customers.create.manager_email'),
        ]);
        $package = MailPackage::query()->findOrFail($data['mail_package_id']);
        $boxes = array_map(
            static fn (array $box): array => ['local_part' => (string) $box['local_part'], 'quota_mb' => filled($box['quota_mb'] ?? null) ? (int) $box['quota_mb'] : null],
            $data['mailboxes'] ?? [],
        );
        $this->assertFits($package, $boxes);

        try {
            $result = $setup->create(
                (string) $data['name'],
                $domain,
                $package,
                $boxes,
                filled($data['manager_email'] ?? null) ? ['email' => (string) $data['manager_email'], 'name' => $data['manager_name'] ?? null] : null,
                (string) $request->user()->email,
                fn (Site $site, string $action, array $after) => $this->audit($site, $request, $action, $after),
            );
        } catch (ComailException|MailcowException $exception) {
            throw ValidationException::withMessages(['domain' => MailCustomerState::message($exception)]);
        }

        if ($request->expectsJson()) {
            return $this->createdJson($result);
        }

        return response()->view('ops.mail-customers.created', ['result' => $result, 'site' => $result['site']])
            ->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, Site $mailCustomer, MailManagers $managers): Response|JsonResponse
    {
        $this->authorize('view', $mailCustomer);
        $mailCustomer->load(['comailDomains' => static fn ($domains) => $domains->orderByDesc('is_primary')->orderBy('domain'), 'mailPackage']);
        $people = $managers->forSite($mailCustomer);

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'customer' => MailCustomerList::row($mailCustomer),
                'managers' => $people->map(static fn (MailManagerAccess $access): array => [
                    'email' => (string) $access->manager?->email,
                    'name' => $access->manager?->name,
                    'status' => $access->status(),
                ])->all(),
                'portal_url' => MailPortal::url('kutular'),
            ]);
        }

        $write = $request->user()->can('update', $mailCustomer);
        $danger = $request->user()->can('ops.danger');

        return ListFragment::respond($request, 'ops.mail-customers.show', 'ops.mail-customers._side', [
            'site' => $mailCustomer,
            'state' => MailCustomerState::of($mailCustomer),
            'managers' => $people,
            'packages' => $write ? $this->packages($mailCustomer->mail_package_id) : collect(),
            'canWrite' => $write && ! $mailCustomer->trashed(),
            'canDanger' => $danger,
            'portalUrl' => MailPortal::host() === '' ? null : MailPortal::url('kutular'),
            'panel' => $mailCustomer->trashed() ? null : [
                'base' => route('ops.mail-customers.show', $mailCustomer, false).'/api',
                'csrf' => csrf_token(),
                'page' => 'kutular',
                'features' => [
                    'manage' => $write,
                    'remove' => $danger,
                    'passwordLink' => $write && MailPortal::host() !== '' && $mailCustomer->mailIsOpen(),
                    'webmail' => $danger,
                    'domains' => true,
                    'migration' => $write,
                    // The package is set next to the panel; orders are the customer's.
                    'billing' => false,
                ],
            ],
        ]);
    }

    public function package(Request $request, Site $mailCustomer): JsonResponse|RedirectResponse
    {
        $this->authorizeOpen('update', $mailCustomer);
        $data = $request->validate([
            'mail_package_id' => ['required', 'string', $this->packageRule($mailCustomer->mail_package_id)],
        ], ['mail_package_id.required' => __('mail_customers.errors.package')]);

        $before = $mailCustomer->mail_package_id;
        $mailCustomer->forceFill(['mail_package_id' => (string) $data['mail_package_id']])->save();
        $mailCustomer->unsetRelation('mailPackage');
        $this->audit($mailCustomer, $request, 'comail.package_changed', [
            'from' => $before,
            'to' => $mailCustomer->mail_package_id,
            'package' => $mailCustomer->mailPackage?->slug,
        ]);
        // Also for the same package: an adopted domain keeps its old limits until this is saved once.
        ApplyComailPackageJob::dispatch((string) $mailCustomer->id);

        return $this->answer($request, $mailCustomer, 'status', __('mail_customers.flash.package', ['package' => $mailCustomer->mailPackage?->name]));
    }

    public function open(Request $request, Site $mailCustomer, MailCustomerState $state): JsonResponse|RedirectResponse
    {
        $this->authorizeOpen('update', $mailCustomer);
        $data = $request->validate([
            'domain' => ['nullable', 'string', Rule::exists('site_comail_domains', 'domain')->where('site_id', $mailCustomer->id)],
        ]);

        try {
            $result = $state->open($mailCustomer, $data['domain'] ?? null);
        } catch (ComailException|MailcowException $exception) {
            return $this->answer($request, $mailCustomer, 'error', MailCustomerState::message($exception), $exception->error);
        }

        $this->audit($mailCustomer, $request, 'mail_customer.opened', ['domains' => $result['changed'], 'failed' => array_keys($result['failed'])]);

        return $result['failed'] === []
            ? $this->answer($request, $mailCustomer, 'status', __('mail_customers.flash.opened'))
            : $this->answer($request, $mailCustomer, 'warning', __('mail_customers.flash.opened_partly', ['failed' => self::reasons($result['failed'])]));
    }

    public function close(Request $request, Site $mailCustomer, MailCustomerState $state): JsonResponse|RedirectResponse
    {
        $this->authorizeOpen('ops.danger', $mailCustomer);

        try {
            $result = $state->close($mailCustomer);
        } catch (ComailException|MailcowException $exception) {
            return $this->answer($request, $mailCustomer, 'error', MailCustomerState::message($exception), $exception->error);
        }

        if ($result['failed'] !== []) {
            $this->audit($mailCustomer, $request, 'mail_customer.close_failed', ['domains' => $result['changed'], 'failed' => array_keys($result['failed'])]);

            return $this->answer($request, $mailCustomer, 'error', __('mail_customers.flash.close_failed', ['failed' => self::reasons($result['failed'])]), 'close_failed');
        }
        $this->audit($mailCustomer, $request, 'mail_customer.closed', ['domains' => $result['changed']]);

        return $this->answer($request, $mailCustomer, 'status', __('mail_customers.flash.closed'));
    }

    /**
     * Plane only: mailcow keeps the domains (off), mailboxes and mail.
     */
    public function archive(Request $request, Site $mailCustomer): JsonResponse|RedirectResponse
    {
        $this->authorizeOpen('ops.danger', $mailCustomer);
        if ($mailCustomer->status !== SiteStatus::Stopped) {
            return $this->answer($request, $mailCustomer, 'error', __('mail_customers.errors.close_first'), 'customer_open');
        }

        $mailCustomer->delete();
        $this->audit($mailCustomer, $request, 'mail_customer.archived', ['domain' => $mailCustomer->primary_domain]);

        return $this->answer($request, $mailCustomer, 'status', __('mail_customers.flash.archived'));
    }

    public function restore(Request $request, Site $mailCustomer): JsonResponse|RedirectResponse
    {
        $this->authorize('ops.danger');
        abort_unless($mailCustomer->trashed(), 404);

        $mailCustomer->restore();
        $this->audit($mailCustomer, $request, 'mail_customer.restored', ['domain' => $mailCustomer->primary_domain]);

        return $this->answer($request, $mailCustomer, 'status', __('mail_customers.flash.restored'));
    }

    public function addDomain(Request $request, Site $mailCustomer, MailCustomerSetup $setup): JsonResponse|RedirectResponse
    {
        $this->authorizeOpen('update', $mailCustomer);
        $request->merge(['domain' => MailCustomerSetup::normalize((string) $request->input('domain'))]);
        $data = $request->validate(
            ['domain' => ['required', 'string', 'max:253', 'regex:'.self::HOSTNAME]],
            ['domain.regex' => __('mail_customers.errors.domain')],
            ['domain' => __('mail_customers.create.domain')],
        );
        $domain = (string) $data['domain'];

        try {
            $added = $setup->addDomain($mailCustomer, $domain);
        } catch (ComailException|MailcowException $exception) {
            return $this->answer($request, $mailCustomer, 'error', MailCustomerState::message($exception), $exception->error);
        }
        $this->audit($mailCustomer, $request, 'comail.domain_added', ['domain' => $domain, 'adopted' => $added['adopted']]);

        $message = __($added['adopted'] ? 'mail_customers.flash.domain_adopted' : 'mail_customers.flash.domain_added', ['domain' => $domain]);

        return $added['row']->isMailcowActive()
            ? $this->answer($request, $mailCustomer, 'status', $message)
            : $this->answer($request, $mailCustomer, 'warning', $message.' '.__('mail_customers.flash.domain_closed'));
    }

    public function checkDns(Request $request, Site $mailCustomer, MailCustomerSetup $setup): JsonResponse|RedirectResponse
    {
        $this->authorizeOpen('update', $mailCustomer);

        $done = $setup->checkDns($mailCustomer->comailDomains()->get());
        $mailCustomer->unsetRelation('comailDomains');
        $missing = MailCustomerList::dnsMissing($mailCustomer);

        return match (true) {
            ! $done => $this->answer($request, $mailCustomer, 'error', __('mail_customers.flash.dns_failed'), 'dns_check_failed'),
            $missing > 0 => $this->answer($request, $mailCustomer, 'warning', trans_choice('mail_customers.flash.dns_missing', (int) $missing, ['count' => $missing])),
            default => $this->answer($request, $mailCustomer, 'status', __('mail_customers.flash.dns_ok')),
        };
    }

    /**
     * JSON only: the link is shown once and must not wait in the session. MailManagers audits.
     */
    public function invite(Request $request, Site $mailCustomer, MailManagers $managers): JsonResponse
    {
        $this->authorizeOpen('update', $mailCustomer);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'name' => ['nullable', 'string', 'max:160'],
        ], [], ['email' => __('mail_customers.managers.email'), 'name' => __('mail_customers.managers.name')]);

        try {
            $invite = $managers->invite($mailCustomer, (string) $data['email'], $data['name'] ?? null, (string) $request->user()->email);
        } catch (ComailException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->error, 'message' => $exception->getMessage()], $exception->status);
        }

        return response()->json([
            'ok' => true,
            'message' => __($invite['mailed'] ? 'mail_customers.flash.invite_mailed' : 'mail_customers.flash.invited', ['email' => $invite['manager']->email]),
            'mailed' => $invite['mailed'],
            'once' => ['manager_invite_url' => $invite['url']],
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, Site $mailCustomer, string $manager, MailManagers $managers): JsonResponse|RedirectResponse
    {
        $this->authorizeOpen('update', $mailCustomer);
        $access = $managers->forSite($mailCustomer)->firstWhere('mail_manager_id', $manager);
        abort_if($access?->manager === null, 404);

        $managers->revoke($mailCustomer, $access->manager, (string) $request->user()->email);

        return $this->answer($request, $mailCustomer, 'status', __('mail_customers.flash.revoked', ['email' => $access->manager->email]));
    }

    /**
     * An archived customer can only be looked at and restored.
     */
    private function authorizeOpen(string $ability, Site $customer): void
    {
        $this->authorize($ability, $ability === 'ops.danger' ? [] : $customer);
        abort_if($customer->trashed(), 404);
    }

    /**
     * Refused before anything exists; what an adopted domain already holds is checked box by box.
     *
     * @param  list<array{local_part: string, quota_mb: int|null}>  $boxes
     */
    private function assertFits(MailPackage $package, array $boxes): void
    {
        if (count($boxes) > $package->mailbox_limit) {
            throw ValidationException::withMessages(['mailboxes' => __('mail_customers.errors.too_many_boxes', ['limit' => $package->mailbox_limit])]);
        }
        foreach ($boxes as $index => $box) {
            if ($box['quota_mb'] !== null && $box['quota_mb'] > $package->mailbox_max_quota_mb) {
                throw ValidationException::withMessages(["mailboxes.{$index}.quota_mb" => __('mail_customers.errors.quota', ['limit' => $package->mailbox_max_quota_mb])]);
            }
        }
        if (array_sum(array_column($boxes, 'quota_mb')) > $package->storage_mb) {
            throw ValidationException::withMessages(['mailboxes' => __('mail_customers.errors.storage', ['limit' => $package->storage_mb])]);
        }
    }

    /**
     * Packages on sale, plus the one the customer already has.
     */
    private function packageRule(?string $current = null): Exists
    {
        return Rule::exists('mail_packages', 'id')->where(static fn ($query) => $query->where(static fn ($inner) => $inner->where('is_active', true)->orWhere('id', $current)));
    }

    /**
     * @return Collection<int, MailPackage>
     */
    private function packages(?string $current = null): Collection
    {
        return MailPackage::query()->where(static fn ($query) => $query->where('is_active', true)->orWhere('id', $current))->orderBy('sort')->orderBy('name')->get();
    }

    /**
     * @param  array<string, mixed>  $result  MailCustomerSetup::create()
     */
    private function createdJson(array $result): JsonResponse
    {
        $links = collect($result['mailboxes'])->whereNotNull('url')
            ->map(static fn (array $row): array => ['address' => $row['address'], 'url' => $row['url'], 'expires_at' => $row['expires_at']])->values()->all();
        $manager = $result['manager'];

        return response()->json([
            'ok' => true,
            'type' => $result['complete'] ? 'status' : 'warning',
            'message' => __($result['complete'] ? 'mail_customers.created.done' : 'mail_customers.created.partly', ['name' => $result['site']->name]),
            'complete' => $result['complete'],
            'customer' => MailCustomerList::row($result['site']),
            'adopted' => $result['adopted'],
            'found' => $result['found'],
            'mailboxes' => array_map(static fn (array $row): array => array_diff_key($row, ['url' => 1, 'expires_at' => 1]), $result['mailboxes']),
            'manager' => $manager === null ? null : array_diff_key($manager, ['url' => 1]),
            'once' => array_filter(['password_links' => $links, 'manager_invite_url' => $manager['url'] ?? null]),
        ], 201)->header('Cache-Control', 'no-store');
    }

    private function answer(Request $request, Site $customer, string $type, string $message, ?string $error = null): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(
                ['ok' => $error === null, 'type' => $type, 'message' => $message] + ($error === null ? [] : ['error' => $error]),
                $error === null ? 200 : 422,
            );
        }

        return redirect()->route('ops.mail-customers.show', $customer)->with($type, $message);
    }

    /**
     * @param  array<string, string>  $failed  domain => reason
     */
    private static function reasons(array $failed): string
    {
        return collect($failed)->map(static fn (string $reason, string $domain): string => $domain.': '.$reason)->implode(' ');
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(Site $customer, Request $request, string $action, array $after): void
    {
        $customer->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'after' => $after + ['site_id' => $customer->id],
            'ip' => $request->ip(),
        ]);
    }
}
