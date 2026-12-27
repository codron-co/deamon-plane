<?php

namespace Database\Factories;

use App\Enums\AppInstanceKind;
use App\Enums\AppInstanceStatus;
use App\Enums\Channel;
use App\Models\AppInstance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppInstance>
 */
class AppInstanceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => AppInstanceKind::Dedicated,
            'name' => fake()->unique()->slug(2),
            'channel' => Channel::Alpha,
            'coolify_uuid' => null,
            'conflict_uuid' => null,
            'status' => AppInstanceStatus::Pending,
        ];
    }

    public function pool(?string $coolifyUuid = null): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => AppInstanceKind::Pool,
            'name' => 'pool-'.fake()->unique()->slug(1),
            'coolify_uuid' => $coolifyUuid,
            'status' => $coolifyUuid === null ? AppInstanceStatus::Pending : AppInstanceStatus::Active,
        ]);
    }
}
