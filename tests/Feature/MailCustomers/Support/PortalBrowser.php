<?php

namespace Tests\Feature\MailCustomers\Support;

use App\Http\Middleware\VerifyMailPortalCsrfToken;
use App\Models\MailManager;
use App\Models\Site;
use App\Services\MailCustomers\MailManagers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/**
 * Requests as a browser makes them: only the cookies the server set for that host go back, and
 * nothing (session, signed-in user) survives in the process between two requests.
 */
trait PortalBrowser
{
    protected const PORTAL = 'https://posta.codron.co';

    protected const PASSWORD = 'uzun-bir-sifre-1';

    /** @var array<string, array<string, string>> host => cookie name => encrypted value */
    protected array $jar = [];

    protected function setUpBrowser(): void
    {
        config(['session.driver' => 'database']);
        // A refused sign-in waits (MailManagers::REFUSAL_MICROSECONDS).
        Sleep::fake();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    protected function browse(string $method, string $url, array $data = [], array $headers = [], bool $json = false): TestResponse
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('redirect');
        Auth::forgetGuards();
        Cookie::flushQueuedCookies();

        $server = $this->transformHeadersToServerVars($headers + ($json ? ['Accept' => 'application/json', 'Content-Type' => 'application/json'] : []));
        $response = $this->call($method, $url, $json ? [] : $data, $this->jar[$host] ?? [], [], $server, $json ? (string) json_encode($data) : null);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->jar[$host][$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->browse($method, self::PORTAL.'/api'.$path, $data, json: true);
    }

    protected function manager(Site $site, string $email = 'ayse@example.com'): MailManager
    {
        $managers = app(MailManagers::class);

        return $managers->accept(basename($managers->invite($site, $email, 'Ayşe', 'ops')['url']), self::PASSWORD)->manager;
    }

    protected function signInTo(string $email = 'ayse@example.com', string $password = self::PASSWORD): TestResponse
    {
        return $this->browse('POST', self::PORTAL.'/giris', ['email' => $email, 'password' => $password]);
    }

    /**
     * Laravel skips the CSRF check in tests; this turns it on.
     */
    protected function withCsrfCheck(): void
    {
        $this->app->bind(VerifyMailPortalCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyMailPortalCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }
}
