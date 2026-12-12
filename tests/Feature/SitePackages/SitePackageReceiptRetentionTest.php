<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Models\Site;
use App\Models\SitePackageRequest;
use App\Models\SitePackageRequestReceipt;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

class SitePackageReceiptRetentionTest extends SitePackageRequestTestCase
{
    private function decided(string $slug, string $status, ?int $daysAgo, int $createdDaysAgo = 800): SitePackageRequest
    {
        $site = $this->site(['slug' => $slug, 'primary_domain' => $slug.'.example.test']);
        $request = $this->ask($site);
        $this->sendReceipt($site, $request->id, $this->pdf())->assertOk();
        $request->refresh()->forceFill([
            'status' => $status,
            'open_site_id' => $daysAgo === null ? $site->id : null,
            'decided_at' => $daysAgo === null ? null : now()->subDays($daysAgo),
            'created_at' => now()->subDays($createdDaysAgo),
            'receipt_at' => now()->subDays($createdDaysAgo),
        ])->save();

        return $request;
    }

    private function prune(): void
    {
        $this->artisan('model:prune', ['--model' => [SitePackageRequestReceipt::class]])->assertSuccessful();
    }

    private function stored(SitePackageRequest $request): bool
    {
        return SitePackageRequestReceipt::query()->whereKey($request->id)->exists();
    }

    public function test_a_receipt_goes_after_its_period_counted_from_the_decision(): void
    {
        $this->freezeTime();
        $kept = [
            $this->decided('approved-364', 'approved', 364),
            $this->decided('declined-29', 'declined', 29),
            // Waiting for longer than any period.
            $this->decided('receipt-sent', 'receipt_sent', null),
            $this->decided('open', 'open', null),
        ];
        $gone = [
            $this->decided('approved-366', 'approved', 366),
            $this->decided('declined-31', 'declined', 31),
        ];

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });
        $this->prune();
        // Deleted in the database; no receipt was read.
        $this->assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "site_package_request_receipts"'))));

        foreach ($kept as $request) {
            $this->assertTrue($this->stored($request), $request->site->slug);
        }
        foreach ($gone as $request) {
            $this->assertFalse($this->stored($request), $request->site->slug);
            $this->assertSame(['dekont.pdf', 'application/pdf', true, true], [$request->refresh()->receipt_name, $request->receipt_mime, $request->hasReceipt(), $request->receiptExpired()]);
        }
        $this->assertSame(6, SitePackageRequest::query()->count());
    }

    public function test_a_missing_or_zero_period_keeps_the_files(): void
    {
        $approved = $this->decided('approved', 'approved', 4000);
        $declined = $this->decided('declined', 'declined', 4000);

        config(['ops.package_requests' => []]);
        $this->prune();
        $this->assertTrue($this->stored($approved) && $this->stored($declined));

        config(['ops.package_requests' => ['receipt_days_approved' => 0, 'receipt_days_declined' => 30]]);
        $this->prune();
        $this->assertSame([true, false], [$this->stored($approved), $this->stored($declined)]);
    }

    public function test_the_page_the_download_and_the_tools_after_the_file_is_gone(): void
    {
        $request = $this->decided('shop', 'declined', 31);
        $admin = $this->user(OpsRole::SuperAdmin);
        $show = route('ops.site-package-requests.show', $request);
        $file = route('ops.site-package-requests.receipt', $request);
        $expired = __('site_package_requests.detail.receipt_expired');

        $this->actingAs($admin)->get($show)->assertOk()->assertSee($file, false)->assertDontSee($expired);
        $this->assertTrue($this->mcp($admin, 'get_site_package_request', ['request' => $request->reference])['structuredContent']['request']['receipt']['stored']);

        $this->prune();

        $this->actingAs($admin)->get($show)->assertOk()->assertSee($expired)->assertSee('dekont.pdf')->assertDontSee($file, false);
        $this->actingAs($admin)->get($file)->assertNotFound();
        $answer = $this->mcp($admin, 'get_site_package_request', ['request' => $request->reference])['structuredContent']['request'];
        $this->assertSame([true, false, 'application/pdf'], [$answer['has_receipt'], $answer['receipt']['stored'], $answer['receipt']['type']]);
        $this->assertFalse($this->mcp($admin, 'list_site_package_requests', [])['isError'] ?? false);
        $this->cms('GET', '/options', Site::query()->where('slug', 'shop')->sole())->assertOk()
            ->assertJsonPath('last_request.reference', $request->reference)->assertJsonPath('last_request.has_receipt', true);
    }

    public function test_it_runs_every_day(): void
    {
        $event = collect(app(Schedule::class)->events())->first(static fn (Event $event): bool => $event->description === 'ops-prune-package-receipts');

        $this->assertSame('20 3 * * *', $event?->expression);
        $this->assertStringContainsString('SitePackageRequestReceipt', (string) $event->command);
    }
}
