<?php

namespace App\Services\Sites;

use App\Jobs\PushDeskronJob;
use App\Jobs\SyncSiteTurnstileJob;
use App\Models\CoolifyConnection;
use App\Models\DeskronSetting;
use App\Models\Site;
use App\Models\User;
use App\Services\Coolify\CoolifyApiException;
use App\Services\Coolify\CoolifyAppGuard;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Turnstile\SiteTurnstileSync;
use Illuminate\Support\Str;

class SiteAgentSecretInjector
{
    public function inject(Site $site, ?User $actor = null, ?string $ip = null, bool $rotate = false): void
    {
        // Before the secret is rotated in Plane: the CMS would keep the old one.
        app(CoolifyAppGuard::class)->assertSiteAs(SiteProvisionException::class, $site);

        if (blank($site->coolify_app_uuid)) {
            throw new SiteProvisionException('Coolify uygulama UUID’si yok. Önce provision edin veya mevcut uygulamayı bağlayın.');
        }

        $connection = $site->coolifyConnection ?: CoolifyConnection::default();
        if ($connection === null) {
            throw new SiteProvisionException('Coolify bağlantısı yok. Coolify menüsünden bir bağlantı ekleyin.');
        }

        if ($rotate || blank($site->agent_secret_encrypted)) {
            $site->agent_secret_encrypted = Str::password(64, symbols: false);
            $site->save();
        }

        try {
            CoolifyApplicationService::forConnection($connection, $site)->updateEnvs((string) $site->coolify_app_uuid, [
                'CONTROL_PLANE_AGENT_SECRET' => (string) $site->agent_secret_encrypted,
            ]);
        } catch (CoolifyApiException $exception) {
            throw new SiteProvisionException('Agent secret Coolify env’e yazılamadı: '.$exception->getMessage());
        }

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $rotate ? 'site.agent_secret_rotated' : 'site.agent_secret_injected',
            'after' => [
                'coolify_app_uuid' => $site->coolify_app_uuid,
                'injected' => true,
                'rotated' => $rotate,
            ],
            'ip' => $ip,
        ]);

        // A new agent secret means a new (or re-keyed) CMS: hand it the DeskRon
        // application once its agent routes are up. The job retries until then.
        if (DeskronSetting::current()->isReady()) {
            PushDeskronJob::dispatch((string) $site->id)->delay(now()->addMinutes(2));
        }

        // Bot koruması (Turnstile): yeni site kendiliğinden kaydolur; widget'lar
        // ayrılır ve anahtarlar CMS açılınca itilir. Hesap Turnstile izni yoksa
        // hata site sayfasında görünür, provision etkilenmez.
        if ((bool) config('ops.turnstile.auto_enroll', true) && app(SiteTurnstileSync::class)->accountFor($site) !== null) {
            app(SiteTurnstileSync::class)->enroll($site, $actor?->id);
            SyncSiteTurnstileJob::dispatch((string) $site->id)->delay(now()->addMinutes(2));
        }
    }
}
