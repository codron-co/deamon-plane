<?php

namespace App\Services\Sites\Runtime;

use App\Enums\TenantState;
use LogicException;
use WeakMap;

/**
 * One tenant record of the shared pool (contract v1.1, docs/modules/app-instances.md).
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
     * @param  array{web_children: int, ops_children: int, memory_mb: int}|array{}  $limits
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
        if ($state === TenantState::Removed && [...$hosts, ...$limits, ...$env] !== []) {
            throw new LogicException('A removed tenant has no settings.');
        }

        self::$env ??= new WeakMap;
        self::$env[$this] = $env;
    }

    /**
     * The tombstone of a tenant (contract v1.1).
     */
    public static function removed(string $slug, int $revision): self
    {
        return new self($slug, $revision, TenantState::Removed, [], [], []);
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
        $settings = ['hosts' => $this->hosts, 'limits' => $this->limits, 'env' => $this->env()];

        return json_encode($this->head() + ($this->state === TenantState::Removed ? [] : $settings), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Safe for logs and audit rows.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $settings = ['hosts' => $this->hosts, 'limits' => $this->limits, 'env_keys' => $this->envKeys()];

        return $this->head() + ($this->state === TenantState::Removed ? [] : $settings);
    }

    /**
     * @return array{version: int, slug: string, revision: int, state: string}
     */
    private function head(): array
    {
        return ['version' => self::VERSION, 'slug' => $this->slug, 'revision' => $this->revision, 'state' => $this->state->value];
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
