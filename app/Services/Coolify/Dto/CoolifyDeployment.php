<?php

namespace App\Services\Coolify\Dto;

use Carbon\CarbonImmutable;
use Throwable;

final class CoolifyDeployment
{
    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>|null  $errors
     */
    public function __construct(
        public readonly string $uuid,
        public readonly ?string $status,
        public readonly ?string $commit,
        public readonly ?string $applicationUuid,
        public readonly array $raw,
        public readonly ?string $message = null,
        public readonly ?array $errors = null,
        public readonly ?string $logsExcerpt = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        $uuid = (string) ($payload['uuid'] ?? $payload['deployment_uuid'] ?? '');
        $raw = $payload;
        unset($raw['logs'], $raw['output']);

        $errors = $payload['errors'] ?? null;
        $errors = is_array($errors) ? $errors : null;

        $message = $payload['message'] ?? $payload['error'] ?? $payload['error_message'] ?? null;
        $message = is_string($message) && trim($message) !== '' ? trim($message) : null;

        return new self(
            uuid: $uuid,
            status: isset($payload['status']) ? (string) $payload['status'] : null,
            commit: isset($payload['commit']) ? (string) $payload['commit'] : (isset($payload['commit_sha']) ? (string) $payload['commit_sha'] : null),
            // `application_id` is Coolify's numeric row id on a deployment; only older payloads put a uuid there.
            applicationUuid: match (true) {
                filled($payload['application_uuid'] ?? null) => (string) $payload['application_uuid'],
                filled($payload['application_id'] ?? null) => (string) $payload['application_id'],
                default => null,
            },
            raw: $raw,
            message: $message,
            errors: $errors,
            logsExcerpt: self::excerpt(self::stringifyLogs($payload['logs'] ?? $payload['output'] ?? null)),
        );
    }

    public function startedAt(): ?CarbonImmutable
    {
        return $this->parseTime($this->raw['created_at'] ?? $this->raw['started_at'] ?? null);
    }

    public function finishedAt(): ?CarbonImmutable
    {
        return $this->parseTime($this->raw['finished_at'] ?? $this->raw['updated_at'] ?? null);
    }

    public function mergedWith(self $other): self
    {
        return new self(
            uuid: $this->uuid !== '' ? $this->uuid : $other->uuid,
            status: $this->status ?? $other->status,
            commit: filled($this->commit) ? $this->commit : $other->commit,
            applicationUuid: filled($this->applicationUuid) ? $this->applicationUuid : $other->applicationUuid,
            raw: $this->raw !== [] ? $this->raw : $other->raw,
            message: filled($this->message) ? $this->message : $other->message,
            errors: ($this->errors !== null && $this->errors !== []) ? $this->errors : $other->errors,
            logsExcerpt: filled($this->logsExcerpt) ? $this->logsExcerpt : $other->logsExcerpt,
        );
    }

    private function parseTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            // Coolify emits UTC instants; naive strings must not inherit APP_TIMEZONE
            // (Europe/Istanbul) or finished_at lands ~3h before Plane started_at.
            return CarbonImmutable::parse(trim($value), 'UTC');
        } catch (Throwable) {
            return null;
        }
    }

    private static function stringifyLogs(mixed $logs): ?string
    {
        if (is_string($logs)) {
            $trimmed = trim($logs);

            return $trimmed === '' ? null : $logs;
        }

        if (! is_array($logs) || $logs === []) {
            return null;
        }

        $json = json_encode($logs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : null;
    }

    private static function excerpt(?string $logs): ?string
    {
        if ($logs === null) {
            return null;
        }

        $text = $logs;
        if (trim($text) === '') {
            return null;
        }

        $max = max(1024, (int) config('ops.provision.log_excerpt_bytes', 16000));
        if (strlen($text) <= $max) {
            return $text;
        }

        $omitted = strlen($text) - $max;

        return "[truncated {$omitted} earlier bytes]\n\n".substr($text, -$max);
    }
}
