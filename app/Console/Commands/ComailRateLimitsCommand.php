<?php

namespace App\Console\Commands;

use App\Models\MailPackage;
use App\Models\MailServer;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailRateLimits;
use App\Services\Comail\MailcowClient;
use App\Services\Comail\MailcowException;
use Illuminate\Console\Command;

/**
 * Var olan alan adlarının saatlik gönderim sınırını paketle eşitler. --apply
 * verilmezse mailcow'a yazmaz, yalnız tabloyu gösterir. Plane'de kaydı olmayan alan adına ve elle
 * ayarlanmış sınıra (özel sınır girilmemişse) dokunmaz.
 */
class ComailRateLimitsCommand extends Command
{
    protected $signature = 'ops:comail-rate-limits
        {--domain= : Yalnız bu alan adı}
        {--apply : Sınırları mailcow\'a yaz}';

    protected $description = 'Compare the hourly send limits of the CoMail domains with their package (dry run unless --apply)';

    public function handle(ComailRateLimits $limits): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && ! ComailRateLimits::enforced()) {
            $this->error('Sınır uygulaması kapalı (COMAIL_RATE_LIMITS_ENFORCED). Açılmadan --apply çalışmaz; hiçbir şey yazılmadı.');

            return self::FAILURE;
        }

        $server = MailServer::comail();
        if (! $server instanceof MailServer) {
            $this->error('CoMail sunucusu yok: /mail-servers altında etkin bir CoMail (mailcow) sunucusu ekleyin.');

            return self::FAILURE;
        }

        $query = SiteComailDomain::query()->with('site.mailPackage')->where('status', SiteComailDomain::STATUS_ACTIVE)->orderBy('domain');
        $only = strtolower(trim((string) $this->option('domain')));
        if ($this->option('domain') !== null) {
            $query->where('domain', $only);
        }
        $rows = $query->get();
        if ($rows->isEmpty()) {
            $this->error($this->option('domain') !== null ? 'Plane’de etkin CoMail alan adı değil: '.$only : 'Etkin CoMail alan adı yok.');

            return self::FAILURE;
        }

        $client = MailcowClient::forServer($server);
        $table = [];
        $changes = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $site = $row->site;
            if (! $site instanceof Site) {
                continue;
            }
            $package = MailPackage::forSite($site);
            $custom = (int) $row->rate_limit_override > 0;
            try {
                $plan = $apply ? $limits->apply($row, $client, $package) : $limits->plan($row, $client, $package);
            } catch (MailcowException $exception) {
                $failed++;
                $table[] = [$row->domain, $package->name, '?', $limits->effective($row, $package).'/saat', 'hata: '.$exception->turkishMessage()];

                continue;
            }

            if ($plan['action'] === ComailRateLimits::SAME) {
                // Also in a dry run: only Plane's own note, mailcow is not written.
                $limits->remember($row, $plan['target']);
            }

            $changes += $plan['action'] === ComailRateLimits::CHANGE ? 1 : 0;
            $table[] = [
                $row->domain,
                $package->name,
                $plan['current'] === null ? 'yok' : $plan['current'].'/'.($plan['frame'] === ComailRateLimits::FRAME ? 'saat' : $plan['frame']),
                $plan['action'] === ComailRateLimits::MANUAL ? '-' : $plan['target'].'/saat'.($custom ? ' (özel)' : ''),
                match ($plan['action']) {
                    ComailRateLimits::CHANGE => $apply ? 'yazıldı' : 'değişecek',
                    ComailRateLimits::SAME => 'aynı',
                    default => 'elle ayarlı, atlandı',
                },
            ];
        }

        $this->table(['Alan adı', 'Paket', 'Mevcut (alıcı)', 'Yeni (alıcı)', 'Durum'], $table);
        $this->info($apply
            ? $changes.' alan adının sınırı yazıldı.'
            : $changes.' alan adının sınırı değişecek (deneme, mailcow’a hiçbir şey yazılmadı).');
        if ($failed > 0) {
            $this->error($failed.' alan adında mailcow hatası.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
