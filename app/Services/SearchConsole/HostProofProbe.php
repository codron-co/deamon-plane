<?php

namespace App\Services\SearchConsole;

use App\Models\Site;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Asks a host for a proof that it serves a site. The host may be anybody's, so it only gets a
 * random challenge: no signature, no site id, nothing it could use elsewhere.
 */
class HostProofProbe
{
    public const PATH = '/.well-known/deamon-host-proof';

    private const MAX_BYTES = 4096;

    /**
     * @param  list<string>  $hosts  one proven host is enough
     */
    public function check(Site $site, array $hosts): HostProof
    {
        if (! $site->hasAgentSecret()) {
            return HostProof::Refused;
        }

        $result = HostProof::Refused;
        foreach ($hosts as $host) {
            $answer = $this->ask((string) $site->agent_secret_encrypted, $host);
            if ($answer === HostProof::Proven) {
                return $answer;
            }
            if ($answer === HostProof::Unknown) {
                $result = $answer;
            }
        }

        return $result;
    }

    public static function proof(#[\SensitiveParameter] string $secret, string $host, string $challenge): string
    {
        return hash_hmac('sha256', 'deamon-host-proof|'.strtolower($host).'|'.$challenge, $secret);
    }

    private function ask(#[\SensitiveParameter] string $secret, string $host): HostProof
    {
        $challenge = bin2hex(random_bytes(32));
        $status = null;

        try {
            // No redirects: a foreign domain that forwards to this site is not this site.
            $response = Http::timeout(4)->connectTimeout(2)
                ->acceptJson()
                ->withUserAgent('Deamon-Plane-HostProof/1')
                ->withOptions([
                    'allow_redirects' => false,
                    'decode_content' => false,
                    'on_headers' => static function (ResponseInterface $headers) use (&$status): void {
                        $status = $headers->getStatusCode();
                    },
                    'progress' => static function (int $size, int $loaded): void {
                        if ($size > self::MAX_BYTES || $loaded > self::MAX_BYTES) {
                            throw new HostProofTooLargeException;
                        }
                    },
                ])
                ->get('https://'.$host.self::PATH, ['challenge' => $challenge]);
        } catch (HostProofTooLargeException) {
            return self::withoutProof($status);
        } catch (ConnectionException|TransferException $exception) {
            return self::isNameError($exception) && $this->resolverWorks() ? HostProof::Refused : HostProof::Unknown;
        }

        $proof = $response->status() === 200 && strlen($response->body()) <= self::MAX_BYTES ? $response->json('proof') : null;

        return is_string($proof) && hash_equals(self::proof($secret, $host, $challenge), $proof)
            ? HostProof::Proven
            : self::withoutProof($response->status());
    }

    /** curl says "could not resolve" for a missing name and for a dead resolver alike. */
    protected function resolverWorks(): bool
    {
        return gethostbyname('www.googleapis.com') !== 'www.googleapis.com';
    }

    private static function withoutProof(?int $status): HostProof
    {
        return $status === null || $status === 429 || $status >= 500 ? HostProof::Unknown : HostProof::Refused;
    }

    private static function isNameError(\Throwable $exception): bool
    {
        return str_contains($exception->getMessage(), 'cURL error 6:');
    }
}
