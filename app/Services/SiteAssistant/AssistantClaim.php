<?php

namespace App\Services\SiteAssistant;

use Carbon\CarbonImmutable;
use LogicException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * One request a worker holds, with the key that opens only that request. Lives in the memory of the
 * worker: it is not stored, queued, cached or logged, and a dump or serialisation does not show the key.
 */
final class AssistantClaim
{
    private readonly SensitiveParameterValue $token;

    private CarbonImmutable $expiresAt;

    public function __construct(
        public readonly string $siteId,
        public readonly string $id,
        public readonly string $request,
        public readonly string $worker,
        /** Full address of the request's MCP endpoint. */
        public readonly string $endpoint,
        #[SensitiveParameter] string $token,
        int $expiresIn,
        public readonly CarbonImmutable $lastsUntil,
    ) {
        $this->token = new SensitiveParameterValue($token);
        $this->extend($expiresIn);
    }

    /** Value of the Authorization header; send it to `endpoint` only, without following redirects. */
    public function authorization(): string
    {
        return 'Bearer '.$this->token->getValue();
    }

    /** By Plane's own clock: the CMS sends the seconds left, so the two clocks need not agree. */
    public function expiresAt(): CarbonImmutable
    {
        return $this->expiresAt;
    }

    public function extend(int $expiresIn): void
    {
        $this->expiresAt = CarbonImmutable::now()->addSeconds($expiresIn);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['siteId' => $this->siteId, 'id' => $this->id, 'request' => $this->request, 'token' => '[hidden]'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('An assistant claim is never stored or queued.');
    }
}
