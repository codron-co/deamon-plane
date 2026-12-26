<?php

namespace App\Services\SiteAssistant;

/** What the site page says about the assistant of one site. */
enum AssistantState: string
{
    case Off = 'off';
    case On = 'on';
    /** Opened, or closed, in Plane; the site has not confirmed it yet. */
    case Opening = 'opening';
    case Closing = 'closing';
    case Failed = 'failed';
    /** Open for this site, held back by "stop on all sites". */
    case Stopped = 'stopped';
    case Unsupported = 'unsupported';
    case ModuleOff = 'module_off';
    case NoAgent = 'no_agent';

    /** The site cannot take the assistant, whatever Plane wants. */
    public function impossible(): bool
    {
        return in_array($this, [self::Unsupported, self::ModuleOff, self::NoAgent], true);
    }

    public function tone(): string
    {
        return match ($this) {
            self::On => 'ok',
            self::Failed => 'error',
            self::Opening, self::Closing, self::Stopped => 'warning',
            default => 'unknown',
        };
    }

    public function label(): string
    {
        return (string) __('site_assistant.states.'.$this->value);
    }
}
