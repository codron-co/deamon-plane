<?php

namespace App\Services\Sites\Runtime;

use App\Enums\TenantState;
use LogicException;
use WeakMap;

/**
 * One tenant record of the shared pool (contract v1, docs/modules/app-instances.md).
 *
 * `env` holds the site's secrets in clear text. toJson() is the only way out, for the
 * transport. The values are kept beside the object, not in a property: dump(), dd() and
 * var_export() read private properties too. The object cannot be serialized into a
 * queue payload or a cache.
 */
final class TenantRecord
{
    public const VERSION = 1;

    public const SLUG = '/\A[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?\z/';

    /** @var WeakMap<self, array<string, string>>|null */
    private static ?WeakMap $env = null;

    /**
     * @param  list<string>  $hosts
     * @param  array{web_children: int, ops_children: int, memory_mb: int}  $limits
     * @param  array<string, string>  $env
     */
    public function __construct(
        public readonly string $slug,
        public readonly int $revision,
        public readonly TenantState $state,
        public readonly array $hosts,
        public readonly array $limits,
        #[\SensitiveParameter] array $env,
    ) {
        self::$env ??= new WeakMap;
        self::$env[$this] = $env;
    }

    /**
     * @return list<string>
     */
    public function envKeys(): array
    {
        return array_keys($this->env());
    }

    /**
     * The file content, secrets included. Never log it.
     */
    public function toJson(): string
    {
        return json_encode([
            'version' => self::VERSION,
            'slug' => $this->slug,
            'revision' => $this->revision,
            'state' => $this->state->value,
            'hosts' => $this->hosts,
            'limits' => $this->limits,
            'env' => $this->env(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Safe for logs and audit rows.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'version' => self::VERSION,
            'slug' => $this->slug,
            'revision' => $this->revision,
            'state' => $this->state->value,
            'hosts' => $this->hosts,
            'limits' => $this->limits,
            'env_keys' => $this->envKeys(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->summary();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A tenant record holds secrets and must not be serialized.');
    }

    public function __clone()
    {
        throw new LogicException('A tenant record is not copied; build a new one.');
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        return self::$env[$this] ?? throw new LogicException('A tenant record without its env.');
    }
}
