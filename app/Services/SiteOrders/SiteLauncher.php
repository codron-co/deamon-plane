<?php

namespace App\Services\SiteOrders;

use App\Enums\Channel;
use App\Enums\SiteStatus;
use App\Enums\ThemeInstallationStatus;
use App\Models\CoolifyConnection;
use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Models\User;
use App\Services\Agent\AdminAgentResult;
use App\Services\Agent\SiteAgentClient;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\Sites\SiteDomainSync;
use App\Services\Sites\SiteProvisioner;
use App\Services\Sites\SiteProvisionException;
use App\Services\Themes\ThemeRolloutException;
use App\Services\Themes\ThemeRolloutService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Takes an order from paid to delivered, one step at a time (docs/modules/site-orders.md).
 *
 * Every step first looks at what already exists, so running it again after a crash continues
 * instead of building twice. A step answers true (done) or false (wait: the next minute looks
 * again); StepFailed stops the order until somebody presses "Yeniden dene".
 */
final class SiteLauncher
{
    /** A step that only waits is given up after this long. */
    public const STALL_MINUTES = 120;

    public function __construct(
        private readonly SiteDomainSync $domains,
        private readonly SiteAgreementManager $agreements,
        private readonly SiteProvisioner $provisioner,
        private readonly ThemeRolloutService $themes,
        private readonly SiteAgentClient $agent,
        private readonly SiteOrderMailer $mailer,
    ) {}

    /** One lock per order for building, stopping and starting. */
    public static function lock(string $orderId): Lock
    {
        return Cache::lock('site-order:'.$orderId, 300);
    }

    public function advance(string $orderId): void
    {
        $lock = self::lock($orderId);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->run($orderId);
        } finally {
            $lock->release();
        }
    }

    /** Puts a failed order back to work at the step it stopped at. */
    public function retry(SiteOrder $order, User $actor, ?string $ip): void
    {
        if (! SiteOrderSetting::isOn()) {
            throw SiteOrderRefused::because('closed', 503);
        }

        DB::transaction(function () use ($order, $actor, $ip): void {
            /** @var SiteOrder $locked */
            $locked = SiteOrder::query()->lockForUpdate()->findOrFail($order->id);
            $step = $locked->currentStep();
            if ($locked->status !== SiteOrder::FAILED || $step === null) {
                throw SiteOrderRefused::because('not_failed', 409);
            }

            $locked->status = SiteOrder::LAUNCHING;
            $locked->putStep($step, ['state' => 'pending', 'started_at' => null, 'asked' => false, 'error' => null]);
            $locked->audit('site_order.retried', ['step' => $step], $actor, $ip);
        });
    }

    private function run(string $orderId): void
    {
        $settings = SiteOrderSetting::current();
        $order = SiteOrder::query()->find($orderId);
        if (! $settings->enabled || ! $order instanceof SiteOrder || $order->status !== SiteOrder::LAUNCHING) {
            return;
        }

        while (($step = $order->currentStep()) !== null) {
            $order->unsetRelation('site');
            if ($step !== 'create_site' && $order->site === null) {
                // Deleted by hand: the order never builds a second one.
                $order->close();

                return;
            }

            if (($order->step($step)['started_at'] ?? null) === null) {
                $order->putStep($step, [
                    'state' => 'running',
                    'started_at' => now()->toIso8601String(),
                    'attempts' => (int) ($order->step($step)['attempts'] ?? 0) + 1,
                    'error' => null,
                ]);
            }

            try {
                if ($order->site?->trashed()) {
                    throw StepFailed::because('site_stopped');
                }
                $done = $this->perform($step, $order, $settings);
                if (! $done && now()->diffInMinutes($order->step($step)['started_at'], true) >= self::STALL_MINUTES) {
                    throw StepFailed::because('stalled.'.$step);
                }
            } catch (Throwable $exception) {
                $this->fail($order, $step, $exception);

                return;
            }

            if (! $done) {
                return;
            }
            $order->putStep($step, ['state' => 'done', 'finished_at' => now()->toIso8601String(), 'error' => null]);
        }

        $order->fill(['status' => SiteOrder::ACTIVE, 'launched_at' => now()])->save();
        $order->audit('site_order.launched');
    }

    private function perform(string $step, SiteOrder $order, SiteOrderSetting $settings): bool
    {
        return match ($step) {
            'create_site' => $this->createSite($order, $settings),
            'provision' => $this->provision($order, $order->site),
            'address' => $this->agent->health($order->site)->ok,
            'theme' => $this->theme($order, $order->site, $settings),
            'admin_invite' => $this->invite($order, $order->site),
            'welcome_mail' => $this->welcome($order),
        };
    }

    /** The site and the link to it are written together: a crash leaves both or neither. */
    private function createSite(SiteOrder $order, SiteOrderSetting $settings): bool
    {
        DB::transaction(function () use ($order, $settings): void {
            /** @var SiteOrder $locked */
            $locked = SiteOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->site_id !== null) {
                return;
            }

            $package = $locked->package;
            if (! $package instanceof SitePackage) {
                throw StepFailed::because('package_gone');
            }

            // Another site may have taken the name since the order came in.
            $domain = substr($locked->host, strlen($locked->label) + 1);
            if (! SiteOrderAddress::isFree($locked->label, $domain, $locked)) {
                $locked->label = SiteOrderAddress::allocate($locked->label, $locked->site_name, $domain, $locked);
                $locked->host = $locked->label.'.'.$domain;
            }

            $connection = CoolifyConnection::default();
            $site = Site::query()->create([
                'slug' => $locked->label,
                'name' => $locked->site_name,
                'primary_domain' => $locked->host,
                'channel' => Channel::Beta,
                'status' => SiteStatus::Draft,
                'coolify_connection_id' => $connection?->id,
                'coolify_server_uuid' => $connection?->default_server_uuid ?: config('ops.coolify.default_server_uuid'),
                'cloudflare_setting_id' => $settings->cloudflare_setting_id,
            ]);
            $this->domains->sync($site, $locked->host, []);
            $site->auditLogs()->create([
                'actor_user_id' => $locked->created_by,
                'action' => 'site.created',
                'after' => ['slug' => $site->slug, 'name' => $site->name, 'primary_domain' => $site->primary_domain, 'order' => $locked->order_no],
            ]);
            $this->agreements->save($site, $package, [
                'mode' => SiteAgreement::MODE_ENFORCE,
                'period' => $locked->period,
                'starts_at' => $locked->period_start?->toDateString(),
                'ends_at' => $locked->period_end?->toDateString(),
            ], null, null);

            $locked->site_id = $site->id;
            $locked->save();
        });
        $order->refresh();

        return true;
    }

    private function provision(SiteOrder $order, Site $site): bool
    {
        // `asked` is written before the start, so a crash in between never hides a failed build.
        $asked = (bool) ($order->step('provision')['asked'] ?? false);
        if ($site->status === SiteStatus::Draft || ($site->status === SiteStatus::Error && ! $asked)) {
            $order->putStep('provision', ['asked' => true]);

            try {
                $this->provisioner->start($site);
            } catch (SiteProvisionException $exception) {
                throw new StepFailed($exception->getMessage(), 0, $exception);
            }
            $site->refresh();
        }

        return match ($site->status) {
            SiteStatus::Active => ! $site->deployments()->whereNull('finished_at')->exists(),
            SiteStatus::Error => throw new StepFailed($site->lastFailureMessage() ?? StepFailed::text('provision')),
            SiteStatus::Stopped, SiteStatus::Archived => throw StepFailed::because('site_stopped'),
            default => false,
        };
    }

    private function theme(SiteOrder $order, Site $site, SiteOrderSetting $settings): bool
    {
        $active = $site->themeInstallations()->with('theme')->where('is_active', true)->first();
        if ($active instanceof SiteThemeInstallation && $active->status === ThemeInstallationStatus::Active && ! $active->pending_sync_after_deploy) {
            $order->fill(['applied_theme' => $active->theme?->theme_id])->save();

            return true;
        }

        $choice = StarterTheme::for($order, $settings);
        if (! $choice->theme instanceof Theme) {
            throw blank($settings->starter_theme_id)
                ? StepFailed::because('no_starter_theme')
                : StepFailed::because('starter_theme_missing', ['theme' => (string) $settings->starter_theme_id]);
        }

        $asked = (bool) ($order->step('theme')['asked'] ?? false);
        $installation = $site->themeInstallations()->where('theme_id', $choice->theme->id)->first();
        if ($asked && $installation?->status === ThemeInstallationStatus::Error) {
            throw new StepFailed($installation->last_error ?: StepFailed::text('theme'));
        }
        if ($asked && $installation instanceof SiteThemeInstallation) {
            return false;
        }

        $order->fill(['theme_fallback' => $choice->fallback]);
        $order->putStep('theme', ['asked' => true]);

        try {
            $this->themes->assign($site, $choice->theme, null, null, ['activate' => true, 'sync' => true, 'confirmed' => true]);
        } catch (ThemeRolloutException $exception) {
            throw new StepFailed($exception->getMessage(), 0, $exception);
        }

        $installation = $site->themeInstallations()->where('theme_id', $choice->theme->id)->first();

        return $installation?->status === ThemeInstallationStatus::Error || ($installation?->is_active && $installation->status === ThemeInstallationStatus::Active)
            ? $this->theme($order, $site, $settings)
            : false;
    }

    private function invite(SiteOrder $order, Site $site): bool
    {
        $list = $this->agent->listAdmins($site);
        if (! $list->ok) {
            return $this->waitOrFail($list);
        }

        $admin = collect($list->admins)->first(fn (array $row): bool => strcasecmp((string) $row['email'], $order->customer_email) === 0);
        if ($admin !== null && ($admin['password_is_set'] || ($order->step('admin_invite')['asked'] ?? false))) {
            return true;
        }

        $result = $admin === null
            ? $this->agent->createAdmin($site, ['name' => $order->customer_name, 'email' => $order->customer_email, 'password_mode' => 'invite'])
            : $this->agent->sendAdminPasswordInvite($site, (int) $admin['id']);
        if (! $result->ok) {
            return $this->waitOrFail($result);
        }
        $order->putStep('admin_invite', ['asked' => true]);

        return true;
    }

    /** A site that is busy, or whose mail settings Plane has not pushed yet, is asked again. */
    private function waitOrFail(AdminAgentResult $result): bool
    {
        $status = $result->httpStatus;
        if ($status === null || $status === 429 || $status >= 500 || in_array($result->errorCode, ['mail_not_configured', 'mail_send_failed'], true)) {
            return false;
        }

        throw new StepFailed($result->safeMessage);
    }

    private function welcome(SiteOrder $order): bool
    {
        if (! $this->mailer->isReady()) {
            throw StepFailed::because('mail_not_ready');
        }

        try {
            $this->mailer->send($order, SiteOrderMailer::WELCOME);
        } catch (Throwable $exception) {
            throw StepFailed::because('mail', ['reason' => $this->mailer->reason($exception)], $exception);
        }

        return true;
    }

    private function fail(SiteOrder $order, string $step, Throwable $exception): void
    {
        $message = match (true) {
            $exception instanceof StepFailed, $exception instanceof SiteOrderRefused, $exception instanceof ValidationException => $exception->getMessage(),
            default => StepFailed::text('unexpected'),
        };
        if (! $exception instanceof StepFailed) {
            report($exception);
        }

        $order->refresh();
        $order->status = SiteOrder::FAILED;
        $order->putStep($step, ['state' => 'failed', 'error' => mb_substr($message, 0, 1000)]);
        $order->audit('site_order.step_failed', ['step' => $step, 'error' => mb_substr($message, 0, 500)]);
        $this->mailer->alert($order, 'Kurulum durdu: '.$order->order_no, 'Adım: '.__('site_orders.steps.'.$step, [], 'tr')."\n".'Hata: '.$message);
    }
}
