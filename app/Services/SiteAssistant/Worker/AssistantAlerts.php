<?php

namespace App\Services\SiteAssistant\Worker;

use App\Models\AuditLog;
use App\Models\Site;
use App\Models\SiteAssistantSetting;
use App\Services\Mail\PlatformNotificationCatalog;
use App\Services\Mail\PlatformOpsMailer;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells the operators that the worker stopped for a reason they have to know. Each reason once: a limit per
 * month, a problem with the account once a day. The mail holds nothing of the customer's request.
 */
final class AssistantAlerts
{
    public function __construct(private readonly PlatformOpsMailer $mailer) {}

    /** The limit of a single request is no news for the team: the request itself goes to it. */
    public function limit(Site $site, string $limit): void
    {
        if ($limit === AssistantLedger::LIMIT_REQUEST) {
            return;
        }
        $forSite = $limit === AssistantLedger::LIMIT_SITE;
        $cap = SiteAssistantSetting::current();
        $dollars = number_format(($forSite ? $cap->siteCapMicros() : $cap->monthlyCapMicros()) / 1_000_000, 2, ',', '.');
        $this->once(
            $limit.':'.AssistantLedger::month().($forSite ? ':'.$site->id : ''),
            40 * 86400,
            $site,
            $limit,
            'Site asistanı: aylık harcama sınırı doldu',
            $forSite
                ? $site->name.' için bu ayki sınır ('.$dollars.' dolar) doldu. Bu sitede bekleyen ve yeni gelen istekleri ay sonuna kadar asistan almaz; ekibin bakması gerekir.'
                : 'Bütün siteler için bu ayki sınır ('.$dollars.' dolar) doldu. Ay sonuna kadar model çağrılmaz ve istek alınmaz; bekleyen ve yeni gelen isteklere ekibin bakması gerekir.',
        );
    }

    public function problem(Site $site, string $error): void
    {
        $this->once('problem:'.$error, 86400, $site, $error, 'Site asistanı çalışamıyor', 'Model servisi çağrıyı kabul etmedi (kod: '.$error.'). Anahtarı, bakiyeyi ve hesabın harcama sınırını kontrol edin.');
    }

    public function notHandedOver(Site $site): void
    {
        $this->once('not-handed-over:'.$site->id, 86400, $site, 'not_handed_over', 'Site asistanı: bir istek sahipsiz kaldı', $site->name.' sitesinde asistan bir isteği bitiremedi, site de ekibe geçirmedi. Site İstekleri ekranından bakın.');
    }

    private function once(string $key, int $seconds, Site $site, string $reason, string $subject, string $text): void
    {
        try {
            if (! Cache::add('site-assistant:alert:'.$key, true, $seconds)) {
                return;
            }
            AuditLog::query()->create([
                'actor_user_id' => null,
                'action' => 'site_assistant.worker_blocked',
                'subject_type' => SiteAssistantSetting::class,
                'subject_id' => '1',
                'before' => [],
                'after' => ['reason' => $reason, 'site' => $site->slug],
                'ip' => null,
            ]);
            $this->mailer->send($site, PlatformNotificationCatalog::SITE_ASSISTANT_ATTENTION, $subject, $text."\n\nPlane: ".route('ops.settings').'#site-assistant-heading', operatorsOnly: true);
        } catch (Throwable $exception) {
            // A mail problem must not break the run.
            report($exception);
        }
    }
}
