<?php

namespace App\Services\BotShield;

/**
 * Modes an operator can push to a CMS. `auto` removes Plane's override: the CMS
 * gets `null` and falls back to the site owner's own setting.
 */
enum BotShieldMode: string
{
    case Off = 'off';
    case Observe = 'observe';
    case Enforce = 'enforce';
    case Auto = 'auto';

    /** Value in the agent body (`{"mode": ...}`) and in `plane_mode` of the answer. */
    public function wire(): ?string
    {
        return $this === self::Auto ? null : $this->value;
    }

    public function label(): string
    {
        return (string) __('bot_shield.modes.'.$this->value);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $mode): string => $mode->value, self::cases());
    }
}
