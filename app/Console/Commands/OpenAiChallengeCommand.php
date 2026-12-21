<?php

namespace App\Console\Commands;

use App\Http\Controllers\Ops\DeamonMcpController;
use App\Models\DeamonMcpSetting;
use Illuminate\Console\Command;

/**
 * OpenAI apps domain verification token(s) of the Deamon MCP gateway. Stored in Plane's DB
 * (no env key); `/.well-known/openai-apps-challenge` serves the `deamon` one.
 */
class OpenAiChallengeCommand extends Command
{
    protected $signature = 'plane:openai-challenge
        {token? : The token OpenAI shows for domain verification}
        {--plugin=deamon : Key the token is stored under (only `deamon` is served)}
        {--clear : Remove the token of --plugin}';

    protected $description = 'Set or clear the OpenAI apps domain verification token served by the Deamon MCP gateway';

    public function handle(): int
    {
        $key = strtolower(trim((string) $this->option('plugin')));
        $tokens = DeamonMcpSetting::current()->challengeTokens();

        if ($this->option('clear')) {
            unset($tokens[$key]);
        } else {
            $token = trim((string) $this->argument('token'));
            if (! DeamonMcpController::validChallenge($key, $token)) {
                $this->error('Give a token without spaces (and a lowercase --plugin key).');

                return self::INVALID;
            }
            $tokens[$key] = $token;
        }

        DeamonMcpSetting::put(['openai_challenge_tokens' => $tokens === [] ? null : $tokens]);
        $this->info($this->option('clear') ? "Token `{$key}` removed." : "Token `{$key}` saved.");

        return self::SUCCESS;
    }
}
