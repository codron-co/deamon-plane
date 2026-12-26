<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\SiteAssistantRun;
use App\Models\SiteAssistantSetting;
use App\Services\SiteAssistant\AssistantQueue;
use App\Services\SiteAssistant\Worker\AssistantLedger;
use App\Services\SiteAssistant\Worker\AssistantModels;
use App\Services\SiteAssistant\Worker\AssistantPause;
use App\Services\SiteAssistant\Worker\AssistantWorker;
use App\Services\SiteAssistant\Worker\SampleRequests;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Runs the sample requests that wait on the test site and shows result, tokens, cost, time and tool calls
 * (docs/modules/site-assistant.md, "Measuring"). The requests are written in the panel of the test site first.
 */
class MeasureSiteAssistantCommand extends Command
{
    /** The only site this command works on. */
    public const TEST_SITE = 'test';

    protected $signature = 'site-assistant:measure
        {--site=test : Slug of the site; only the test site is accepted}
        {--model= : Model for this measurement instead of the one in the settings}
        {--max-usd=3 : Stop once this measurement has cost so much}
        {--dry-run : Show the samples and whether everything is ready; nothing is called or changed}
        {--report : Only show the measurements of the last days}
        {--days=7 : Days for --report}';

    protected $description = 'Run the 20 sample requests on the test site and measure result, tokens, cost and time';

    public function handle(AssistantQueue $queue, AssistantWorker $worker, AssistantLedger $ledger): int
    {
        if ($this->option('site') !== self::TEST_SITE) {
            $this->error('Ölçüm yalnız test sitesinde yapılır (slug: '.self::TEST_SITE.').');

            return self::INVALID;
        }
        $model = (string) ($this->option('model') ?: SiteAssistantSetting::current()->modelId());
        if (! AssistantModels::knows($model)) {
            $this->error('İzinli modeller: '.implode(', ', array_keys(AssistantModels::names())).'.');

            return self::INVALID;
        }
        if (! is_numeric($this->option('max-usd')) || (float) $this->option('max-usd') <= 0 || ! ctype_digit((string) $this->option('days'))) {
            $this->error('--max-usd ve --days sayı olmalı.');

            return self::INVALID;
        }
        $site = Site::query()->where('slug', self::TEST_SITE)->first();
        if ($site === null) {
            $this->error('Test sitesi bulunamadı.');

            return self::FAILURE;
        }

        if ($this->option('report')) {
            $this->results(SiteAssistantRun::query()->where('site_id', $site->id)->where('source', SiteAssistantRun::FROM_MEASURE)
                ->where('started_at', '>=', now()->subDays((int) $this->option('days')))->orderBy('model')->orderBy('sample')->orderBy('started_at')->get());

            return self::SUCCESS;
        }

        $blocked = AssistantWorker::blocked() ?? ($site->assistant_enabled ? null : 'site_closed') ?? AssistantPause::reason();
        if ($this->option('dry-run')) {
            $this->plan($model, $blocked, $ledger);

            return self::SUCCESS;
        }
        if ($blocked !== null) {
            $this->error('Çalışamaz: '.$this->reason($blocked).'.');

            return self::FAILURE;
        }

        return $this->measure($site, $model, (int) round((float) $this->option('max-usd') * 1_000_000), $queue, $worker);
    }

    private function measure(Site $site, string $model, int $maxMicros, AssistantQueue $queue, AssistantWorker $worker): int
    {
        // Keeps the regular worker away from the same requests while this runs.
        AssistantPause::site($site, 6 * 3600);
        /** @var Collection<int, SiteAssistantRun> $runs */
        $runs = new Collection;
        $seen = [];
        try {
            while (true) {
                if ($runs->sum(static fn (SiteAssistantRun $run): int => $run->bookedMicros()) >= $maxMicros) {
                    $this->warn('Bu ölçümün sınırı doldu.');
                    break;
                }
                $answer = $queue->requests($site);
                if (! $answer->ok) {
                    $this->error('Test sitesi cevap vermedi ('.$answer->error.').');
                    break;
                }
                // Each request once: one that came back unfinished is not paid for again and again.
                $next = array_values(array_diff(array_column($answer->data['requests'], 'id'), $seen))[0] ?? null;
                if ($next === null) {
                    break;
                }
                $seen[] = $next;
                $outcome = $worker->run($site, $next, SiteAssistantRun::FROM_MEASURE, $model);
                if ($outcome->run === null) {
                    $this->error('Durdu: '.$this->reason((string) $outcome->reason).'.');
                    break;
                }
                $outcome->run->sample = SampleRequests::match($outcome->requestText);
                $outcome->run->save();
                $runs->push($outcome->run);
                $this->line(($outcome->run->sample === null ? 'Örnek dışı istek' : 'Örnek '.$outcome->run->sample).': '.$this->resultText($outcome->run));
                if (AssistantPause::reason() !== null) {
                    $this->error('Durdu: '.$this->reason((string) AssistantPause::reason()).'.');
                    break;
                }
            }
        } finally {
            AssistantPause::liftSite($site);
        }
        $this->results($runs->sortBy(static fn (SiteAssistantRun $run): int => $run->sample ?? 99)->values());

        return self::SUCCESS;
    }

    private function plan(string $model, ?string $blocked, AssistantLedger $ledger): void
    {
        $this->info('Kuru çalışma: hiçbir çağrı yapılmadı.');
        $settings = SiteAssistantSetting::current();
        $this->line('Model: '.AssistantModels::names()[$model]);
        $this->line('Hazır mı: '.($blocked === null ? 'evet' : 'hayır, '.$this->reason($blocked)));
        $this->line('Bu ay: '.self::usd($ledger->spentMicros()).' / '.self::usd($settings->monthlyCapMicros()).'; istek başına en çok '.self::usd($settings->requestCapMicros()));
        $this->table(['No', 'İstek', 'Görsel', 'Beklenen', 'Elle bakılacak'], array_map(fn (array $sample): array => [
            $sample['no'], Str::limit($sample['text'], 60), $sample['images'] ?: '', $this->expected($sample), $sample['check'],
        ], SampleRequests::all()));
    }

    /** @param  Collection<int, SiteAssistantRun>  $runs */
    private function results(Collection $runs): void
    {
        if ($runs->isEmpty()) {
            $this->line('Ölçüm yok. Örnek istekleri önce test sitesinin panelinden yazın.');

            return;
        }
        $samples = SampleRequests::all();
        $this->table(
            ['No', 'Model', 'İstek', 'Beklenen', 'Sonuç', 'Uyum', 'Model çağrısı', 'Araç', 'Girdi', 'Önb. yazma', 'Önb. okuma', 'Çıktı', 'Maliyet', 'Süre'],
            $runs->map(function (SiteAssistantRun $run) use ($samples): array {
                $sample = $samples[$run->sample ?? 0] ?? null;

                return [
                    $run->sample ?? '-', $run->model, $sample === null ? '(örnek dışı)' : Str::limit($sample['text'], 32), $sample === null ? '' : $this->expected($sample),
                    $this->resultText($run), $sample === null ? '' : (in_array($run->result, $sample['expect'], true) ? 'evet' : 'HAYIR'),
                    $run->model_calls, $run->tool_calls, $run->input_tokens, $run->cache_write_tokens, $run->cache_read_tokens, $run->output_tokens,
                    self::usd($run->bookedMicros()), $run->seconds().' sn',
                ];
            })->all(),
        );
        $total = (int) $runs->sum(static fn (SiteAssistantRun $run): int => $run->bookedMicros());
        $this->line($runs->count().' çalışma, toplam '.self::usd($total).', ortalama '.self::usd(intdiv($total, $runs->count())).'.');
        $this->line('"Uyum" yalnız işin nasıl bittiğini karşılaştırır. Taslağın içeriğine sitede elle bakın.');
    }

    /** @param  array{expect: list<string>}  $sample */
    private function expected(array $sample): string
    {
        return implode(' / ', array_map(static fn (string $result): string => (string) __('site_assistant.worker.results.'.$result, locale: 'tr'), $sample['expect']));
    }

    private function resultText(SiteAssistantRun $run): string
    {
        return __('site_assistant.worker.results.'.$run->outcome(), locale: 'tr').($run->reason === null ? '' : ' ('.$this->reason($run->reason).')');
    }

    private function reason(string $code): string
    {
        $key = 'site_assistant.worker.reasons.'.$code;
        $text = __($key, locale: 'tr');

        return $text === $key ? $code : (string) $text;
    }

    private static function usd(int $micros): string
    {
        return '$'.number_format($micros / 1_000_000, 4, ',', '.');
    }
}
