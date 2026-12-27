<?php

namespace Tests\Feature\AppInstances;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Scans the code for a way to Coolify that does not pass CoolifyClient::request().
 */
class CoolifyAccessTest extends TestCase
{
    public function test_only_the_client_sends_requests_to_the_coolify_api(): void
    {
        $found = $this->filesMatching('/Coolify(Credentials|Connection)|coolify/i', '/\bHttp::|PendingRequest|GuzzleHttp|curl_init|file_get_contents\(\s*[\'"]http|fsockopen/');

        $this->assertSame([
            'app/Services/Agent/SiteAgentClient.php', // the signed agent inside a site's CMS
            'app/Services/Coolify/CoolifyClient.php',
            'app/Services/Sites/BuiltImageCommits.php', // reads the image registry
            'app/Services/Sites/SiteLiveProbe.php', // opens the public site
        ], $found);
    }

    public function test_code_that_builds_its_own_client_or_connection_service_is_known(): void
    {
        $this->assertSame([
            'app/Http/Controllers/Ops/CoolifyConnectionController.php', // connection test, lists servers
            'app/Services/Coolify/CoolifyApplicationService.php',
        ], $this->filesMatching('/new CoolifyClient\(/', '/new CoolifyClient\(/'));

        // forConnection() without a site checks only the application in each write.
        // These callers only read.
        $this->assertSame([
            'app/Jobs/PollDeploymentJob.php',
            'app/Services/Coolify/CoolifyInventorySync.php',
            'app/Services/Coolify/CoolifyProvisionPreflight.php',
            'app/Services/Ops/OpsCoolifyDeployQueue.php',
            'app/Services/Sites/SiteAttacher.php',
        ], $this->filesMatching('/forConnection\(/', '/CoolifyApplicationService::forConnection\((?![^)]*, \$site\))/'));
    }

    /**
     * @return list<string>
     */
    private function filesMatching(string $first, string $second): array
    {
        $files = [];
        foreach (Finder::create()->files()->name('*.php')->in([base_path('app'), base_path('routes'), base_path('bootstrap'), base_path('config')])->notPath('cache') as $file) {
            $code = $file->getContents();
            if (preg_match($first, $code) === 1 && preg_match($second, $code) === 1) {
                $files[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
        sort($files);

        return $files;
    }
}
