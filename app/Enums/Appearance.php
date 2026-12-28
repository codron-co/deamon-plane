<?php

namespace App\Enums;

enum Appearance: string
{
    case Light = 'light';
    case SemiDark = 'semidark';
    case Dark = 'dark';
    case System = 'system';

    /** What a user who never chose gets; the CMS admin has the same default. */
    public const DEFAULT = self::SemiDark;

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $appearance) => $appearance->value, self::cases());
    }

    public function label(): string
    {
        return __('account.appearance_modes.'.$this->value);
    }

    /** The name the shared admin shell uses (html class, localStorage "theme"). */
    public function theme(): string
    {
        return $this === self::SemiDark ? 'semi-dark' : $this->value;
    }
}
