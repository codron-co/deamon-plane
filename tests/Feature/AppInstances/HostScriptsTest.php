<?php

namespace Tests\Feature\AppInstances;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Host scripts stop containers, write Coolify's database and drop schemas without
 * CoolifyClient, so each asks `ops:app-guard` before its first change.
 */
class HostScriptsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function scripts(): array
    {
        return [
            'retire' => ['retire-site.sh', 'mysqldump -uroot'],
            'channel' => ['switch-site-channel.sh', 'patchApplication'],
            'database move' => ['move-site-db.sh', 'artisan ops:site-db prepare'],
            'redis move' => ['move-site-redis.sh', 'artisan ops:site-redis prepare'],
            'fleet' => ['fleet-db-rollout.sh', '->deploy('],
            'release' => ['deamon-image/release.sh', 'UPDATE application_settings'],
            'docker image' => ['deamon-image/to-dockerimage.sh', "cool('POST'"],
        ];
    }

    #[DataProvider('scripts')]
    public function test_the_guard_runs_before_the_first_change(string $script, string $change): void
    {
        $code = (string) file_get_contents(base_path('tools/ops/'.$script));
        $guard = strpos($code, 'php artisan ops:app-guard') ?: strpos($code, 'art ops:app-guard') ?: strpos($code, 'artisan ops:app-guard');

        $this->assertIsInt($guard);
        $this->assertIsInt(strpos($code, $change));
        $this->assertLessThan(strpos($code, $change), $guard);
    }

    public function test_a_script_that_touches_coolify_applications_is_listed_here(): void
    {
        $known = array_column(self::scripts(), 0);
        // tag-images.sh sets one setting on every Deamon app by name (docs/modules/app-instances.md).
        $known[] = 'deamon-image/tag-images.sh';

        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('tools/ops'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = (string) file_get_contents($file->getPathname());
            if ($file->getExtension() === 'sh' && preg_match('/CoolifyApplicationService|cool\(\'|UPDATE application|force-recreate/', $code) === 1) {
                $found[] = str_replace(base_path('tools/ops').'/', '', $file->getPathname());
            }
        }

        $this->assertSame([], array_values(array_diff($found, $known)));
    }
}
