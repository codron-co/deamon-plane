<?php

namespace Tests\Feature\AppInstances;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Runs the host scripts with a fake `docker` in front of them. A refusal by Plane and a
 * Plane that does not answer (restarting for its own deploy) must never look the same.
 */
class HostScriptRunTest extends TestCase
{
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const ONE = 'onexxxxxxxxxxxxxxxxxxxx1';

    private const TWO = 'twoxxxxxxxxxxxxxxxxxxxx2';

    private const POOL = 'poolxxxxxxxxxxxxxxxxxxx3';

    private const FINISHED = "✅ Yayın Bitti\nDeamon yayını (beta) *bitti*.\n\n2 site aaaaaaaa sürümünde";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/host-scripts-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->dir.'/bin', 0700, true);
        File::put($this->dir.'/builders', "beta builder-uuid\n");
        File::put($this->dir.'/down', '0');
        File::put($this->dir.'/sites', self::ONE.' '.self::TWO);

        $this->fake('docker', <<<'SH'
            echo "$*" >> "$FAKE/docker.log"
            plane=app-d6ovbjzxgpao23faam3vrcve
            name=$plane-old; [ -f "$FAKE/restarted" ] && name=$plane-new
            case "$*" in
              "ps "*) [ -f "$FAKE/gone" ] || echo "$name"; for u in $(cat "$FAKE/running"); do echo "app-$u-1"; done;;
              "exec coolify-db "*"q.commit"*) echo "$SHA";;
              "exec coolify-db "*"SELECT name"*) sed "s/.*uuid = '\([a-z0-9]*\)'.*/Site-\1/" <<< "$*";;
              "exec coolify-db "*) echo 0;;
              "image inspect "*) ;;
              "inspect "*Config.Image*) echo "deamon-cms:$SHA";;
              "inspect "*Health*) echo healthy;;
              "exec $plane-"*)
                left=$(cat "$FAKE/down")
                if [ "$left" -gt 0 ]; then
                  echo $((left - 1)) > "$FAKE/down"; touch "$FAKE/restarted"
                  echo "Error response from daemon: container is not running" >&2; exit 1
                fi
                [ "$2" = "$name" ] || { echo "Error response from daemon: No such container: $2" >&2; exit 1; }
                case "$*" in
                  *ops:app-guard*) [ -f "$FAKE/old-plane" ] && { echo 'Command "ops:app-guard" is not defined.' >&2; exit 1; }
                    case "$*" in *pool*) echo "APP_GUARD=refused This application is a shared pool." >&2; exit 1;; *) echo "APP_GUARD=ok";; esac;;
                  *tinker*) echo "SITES=$(cat "$FAKE/sites")";;
                esac;;
              *"curl "*) printf 200;;
            esac
            SH);
        foreach (['sleep', 'flock', 'curl'] as $command) {
            $this->fake($command, 'exit 0');
        }
        // wa-alert.sh --title <title> --mark <mark> <body>; a call in the old one-line form shows up as such.
        $this->fake('alert', '[ "$1$3$#" = "--title--mark5" ] && printf "%s %s\\n%s\\036" "$4" "$2" "$5" >> "$FAKE/alerts" || printf "UNSTRUCTURED %s\\036" "$*" >> "$FAKE/alerts"');
        // macOS pads the count with spaces, the server does not.
        $this->fake('wc', '/usr/bin/wc "$@" | tr -d " "');
        $this->fake('move', 'echo "$*" >> "$FAKE/moves"');
        File::copy($this->dir.'/bin/sleep', $this->dir.'/tag-images.sh');
        File::chmod($this->dir.'/tag-images.sh', 0700);
        File::put($this->dir.'/running', self::ONE.' '.self::TWO);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_a_release_covers_every_site_and_says_so_once(): void
    {
        $this->assertSame(0, $this->release());

        $this->assertSame([self::FINISHED], $this->alerts());
    }

    public function test_a_release_waits_for_a_restarting_plane_and_leaves_no_site_out(): void
    {
        foreach ([1, 3, 6] as $failures) {
            File::delete([$this->dir.'/restarted', $this->dir.'/alerts']);
            File::put($this->dir.'/down', (string) $failures);

            $this->assertSame(0, $this->release());
            $this->assertSame([self::FINISHED], $this->alerts());
        }
    }

    public function test_a_restart_between_two_sites_leaves_no_site_out(): void
    {
        // A list file: the first call to Plane is the check itself.
        File::put($this->dir.'/list', self::ONE."\n".self::TWO."\n");
        File::put($this->dir.'/down', '4');

        $this->assertSame(0, $this->release($this->dir.'/list'));
        $this->assertSame([self::FINISHED], $this->alerts());
    }

    public function test_a_release_stops_with_one_alert_when_plane_does_not_come_back(): void
    {
        File::put($this->dir.'/list', self::ONE."\n".self::TWO."\n");
        foreach ([null, $this->dir.'/list'] as $list) {
            File::delete($this->dir.'/alerts');
            File::put($this->dir.'/down', '9999');

            $this->assertSame(1, $this->release($list));
            $this->assertCount(1, $this->alerts());
            $this->assertSame("🔴 Yayın Başlamadı\nDeamon yayını (beta) *başlamadı*: Plane cevap vermiyor.\n\nHiçbir siteye dokunulmadı", $this->alerts()[0]);
        }
    }

    public function test_a_plane_without_the_command_stops_the_release(): void
    {
        File::put($this->dir.'/old-plane', '');

        $this->assertSame(1, $this->release());
        $this->assertCount(1, $this->alerts());
        $this->assertStringContainsString('Plane cevap vermiyor', $this->alerts()[0]);
    }

    public function test_refused_sites_are_reported_together_and_in_the_last_message(): void
    {
        $second = 'poolxxxxxxxxxxxxxxxxxxx4';
        File::put($this->dir.'/sites', implode(' ', [self::POOL, self::ONE, $second]));

        $this->assertSame(0, $this->release());

        $list = '* Site-'.self::POOL.' ('.self::POOL.")\n* Site-{$second} ({$second})";
        $this->assertSame([
            "🔴 Yayına Alınmayan Siteler\nDeamon yayını (beta): Plane 2 uygulamayı *reddetti* (ortak ya da Plane'de tanımsız).\n\n*Yayına alınmadı*\n{$list}",
            "✅ Yayın Bitti\nDeamon yayını (beta) *bitti*.\n\n1 site aaaaaaaa sürümünde\n\n*Yayına alınmadı (2)*\n{$list}",
        ], $this->alerts());
    }

    public function test_only_refused_sites_is_not_a_finished_release(): void
    {
        File::put($this->dir.'/sites', self::POOL);

        $this->assertSame(1, $this->release());
        $this->assertCount(1, $this->alerts());
        $this->assertStringNotContainsString('bitti', $this->alerts()[0]);
    }

    public function test_the_fleet_run_tells_a_refusal_from_a_silent_plane(): void
    {
        File::put($this->dir.'/none', "# none\n");
        File::put($this->dir.'/list', self::ONE."\n".self::POOL."\n");

        $this->assertSame(1, $this->fleet());
        $this->assertCount(1, $this->alerts());
        $this->assertSame("🔴 Gece İşi Durdu\nDeamon gece işi *durdu*: Plane reddetti (ortak ya da Plane'de tanımsız uygulama)\n\nHiçbir siteye dokunulmadı\n\n*Reddedilen*\n* Site-".self::POOL.' ('.self::POOL.')', $this->alerts()[0]);

        File::delete($this->dir.'/alerts');
        File::put($this->dir.'/down', '9999');
        $this->assertSame(1, $this->fleet());
        $this->assertCount(1, $this->alerts());
        $this->assertSame("🔴 Gece İşi Durdu\nDeamon gece işi *durdu*: Plane cevap vermiyor\n\nHiçbir siteye dokunulmadı", $this->alerts()[0]);
        $this->assertFileDoesNotExist($this->dir.'/moves');

        File::delete([$this->dir.'/alerts', $this->dir.'/restarted']);
        File::put($this->dir.'/list', self::ONE."\n");
        File::put($this->dir.'/down', '2');
        $this->assertSame(0, $this->fleet());
        $this->assertSame(self::ONE." --yes\n", File::get($this->dir.'/moves'));
        $this->assertSame(["✅ Gece İşi Bitti\nDeamon gece işi *bitti*.\n\n1 site paylaşılan MySQL'e taşındı"], $this->alerts());

        File::delete($this->dir.'/alerts');
        $this->fake('move', 'exit 1');
        $this->assertSame(0, $this->fleet());
        $this->assertSame(["✅ Gece İşi Bitti\nDeamon gece işi *bitti*.\n\n0 site paylaşılan MySQL'e taşındı\n\n*Atlanan/geri alınan*\n* Site-".self::ONE], $this->alerts());
    }

    public function test_a_missing_image_stops_the_release(): void
    {
        $this->fake('curl', 'exit 22');

        $this->assertSame(1, $this->release());
        $this->assertSame(["🔴 Yayın Başlamadı\nDeamon yayını (beta) *başlamadı*: imaj registry'de yok.\n\nİmaj: 127.0.0.1:5000/deamon-cms:aaaaaaaa"], $this->alerts());
    }

    public function test_the_docker_image_fleet_reports_in_the_same_format(): void
    {
        File::put($this->dir.'/list', self::ONE."\n".self::POOL."\n");
        File::put($this->dir.'/to-dockerimage.sh', "#!/usr/bin/env bash\ncase \"\$1\" in *pool*) exit 1;; esac\n");
        File::chmod($this->dir.'/to-dockerimage.sh', 0700);
        $script = base_path('tools/ops/deamon-image/to-dockerimage-fleet.sh');

        $this->assertSame(1, $this->bash([$script, $this->dir.'/list'])->exitCode());
        $this->assertSame("🔴 Dockerimage Geçişi Durdu\nDeamon dockerimage geçişi *durdu*.\n\nDuran site: ".self::POOL." (2/2)\nÖnceki 1 site taşındı\nAyrıntı: {$this->dir}/to-dockerimage.log", $this->alerts()[0]);

        File::delete($this->dir.'/alerts');
        File::put($this->dir.'/list', self::ONE."\n");
        $this->assertSame(0, $this->bash([$script, $this->dir.'/list'])->exitCode());
        $this->assertSame(["✅ Dockerimage Geçişi Bitti\nDeamon dockerimage geçişi *bitti*.\n\n1 site kesintisiz deploy'a geçti"], $this->alerts());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function oneSiteScripts(): array
    {
        return [
            'retire' => ['retire-site.sh'],
            'channel' => ['switch-site-channel.sh'],
            'database move' => ['move-site-db.sh'],
            'redis move' => ['move-site-redis.sh'],
            'docker image' => ['deamon-image/to-dockerimage.sh'],
        ];
    }

    /**
     * These need root and /opt, so only their check runs here, cut out of the script.
     */
    #[DataProvider('oneSiteScripts')]
    public function test_a_script_for_one_site_stops_and_names_the_right_reason(string $script): void
    {
        $code = File::get(base_path('tools/ops/'.$script));
        $this->assertSame(1, preg_match('/^guard=\$\(.*?^esac$/ms', $code, $check));
        $head = 'set -euo pipefail; plane=app-d6ovbjzxgpao23faam3vrcve-old; die() { echo "DIE $*"; exit 1; }'
            .'; art() { docker exec "$plane" php artisan "$@"; }; artisan() { art "$@"; }; SLUG=$1 SITE=$1 UUID=$1 OLD=$1'."\n";
        File::put($this->dir.'/check.sh', $head.$check[0]."\necho PASSED\n");

        $this->assertSame("PASSED\n", $this->bash([$this->dir.'/check.sh', self::ONE])->output());

        $refused = $this->bash([$this->dir.'/check.sh', self::POOL]);
        $this->assertSame(1, $refused->exitCode());
        $this->assertStringContainsString('refuses', $refused->output());
        $this->assertStringContainsString('shared pool', $refused->output());

        File::put($this->dir.'/down', '1');
        $silent = $this->bash([$this->dir.'/check.sh', self::ONE]);
        $this->assertSame(1, $silent->exitCode());
        $this->assertStringContainsString('no answer', $silent->output());
        $this->assertStringNotContainsString('refuses', $silent->output());
    }

    #[DataProvider('oneSiteScripts')]
    public function test_a_missing_plane_container_is_not_a_silent_exit(string $script): void
    {
        File::put($this->dir.'/gone', '');
        $this->assertSame(1, preg_match('/^plane=.*(?:\n\[ -n "\$plane" \].*)?$/m', File::get(base_path('tools/ops/'.$script)), $line));
        File::put($this->dir.'/check.sh', "set -euo pipefail\ndie() { echo \"DIE \$*\"; exit 1; }\n".$line[0]."\necho \"GUARD [\$plane]\"\n");

        // Either its own message, or on to the check, which reports that Plane gave no answer.
        $this->assertMatchesRegularExpression('/^(DIE Plane container not found|GUARD \[\])$/', trim($this->bash([$this->dir.'/check.sh'])->output()));
    }

    private function release(?string $list = null): ?int
    {
        return $this->bash(array_filter([base_path('tools/ops/deamon-image/release.sh'), 'beta', $list]))->exitCode();
    }

    private function fleet(): ?int
    {
        return $this->bash([base_path('tools/ops/fleet-db-rollout.sh'), $this->dir.'/none', $this->dir.'/list'])->exitCode();
    }

    /**
     * @param  list<string>  $command
     */
    private function bash(array $command): ProcessResult
    {
        return Process::timeout(60)->env([
            'PATH' => $this->dir.'/bin:'.getenv('PATH'),
            'FAKE' => $this->dir,
            'SHA' => self::SHA,
            'IMAGE_DIR' => $this->dir,
            'ROLLOUT_LOG' => $this->dir.'/rollout.log',
            'WA_ALERT' => $this->dir.'/bin/alert',
            'MOVE_SCRIPT' => $this->dir.'/bin/move',
        ])->run(['bash', ...$command]);
    }

    /**
     * @return list<string>
     */
    private function alerts(): array
    {
        $file = $this->dir.'/alerts';

        return is_file($file) ? array_values(array_filter(explode("\x1e", File::get($file)))) : [];
    }

    private function fake(string $command, string $body): void
    {
        File::put($this->dir.'/bin/'.$command, "#!/usr/bin/env bash\n".$body."\n");
        File::chmod($this->dir.'/bin/'.$command, 0700);
    }
}
