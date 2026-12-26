<?php

namespace App\Services\SiteAssistant\Worker;

use App\Models\Site;
use App\Models\SiteAssistantRun;
use App\Models\SiteAssistantSetting;
use App\Services\SiteAssistant\AssistantClaim;
use App\Services\SiteAssistant\AssistantQueue;
use App\Services\SiteAssistant\AssistantResult;
use App\Services\SiteAssistant\AssistantSwitch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Prepares one request (docs/modules/site-assistant.md): claim, tools, model, tool calls to the claimed
 * address, until the request is submitted, asked back or handed over. The conversation exists in the memory
 * of this process only.
 */
final class AssistantWorker
{
    /** Tools that end the assistant's work on the site. */
    private const ENDING = [
        'submit_draft' => SiteAssistantRun::SUBMITTED,
        'propose_revert' => SiteAssistantRun::SUBMITTED,
        'ask_customer' => SiteAssistantRun::ASKED,
        'hand_over' => SiteAssistantRun::HANDED_OVER,
    ];

    /** Status of the request on the site => outcome of the run. */
    private const STATUSES = [
        'ready' => SiteAssistantRun::SUBMITTED,
        'question' => SiteAssistantRun::ASKED,
        'team' => SiteAssistantRun::HANDED_OVER,
        'new' => SiteAssistantRun::GAVE_BACK,
        'drafting' => SiteAssistantRun::GAVE_BACK,
    ];

    /** Below RunSiteAssistantJob::$timeout, so a run ends by itself. */
    private const RUN_SECONDS = 720;

    private const MODEL_TIMEOUT = 300;

    /** With less time left no model call is started. */
    private const MIN_MODEL_SECONDS = 45;

    private const MAX_MODEL_CALLS = 40;

    /** The site allows 200 per claim. */
    private const MAX_TOOL_CALLS = 120;

    public const MAX_TOKENS = 8_000;

    /** Second try after an answer that was cut off. */
    private const MORE_TOKENS = 16_000;

    private const MODEL_TRIES = 3;

    private const MAX_WAIT_SECONDS = 60;

    /** What the service adds to the prompt by itself, with room to spare. */
    private const PROMPT_MARGIN = 2_000;

    private const MAX_SILENT_CALLS = 3;

    /**
     * What all tool results of one answer may hold together. New text is booked a byte a token: ten long reads at
     * once would pass the limit of a request on paper, though it had money left.
     */
    public const MAX_RESULTS_BYTES = 64_000;

    /** Left for each result when the others took it all; enough for the answer of a tool that writes. */
    private const MIN_RESULT_BYTES = 500;

    public function __construct(
        private readonly AssistantQueue $queue,
        private readonly AssistantLedger $ledger,
        private readonly SiteTools $tools,
        private readonly ModelClient $model,
        private readonly AssistantAlerts $alerts,
    ) {}

    /** Why the worker may not make any outside call; null when it may. Asked again at every step. */
    public static function blocked(): ?string
    {
        $settings = SiteAssistantSetting::current();

        return match (true) {
            ! ModelClient::hasKey() => 'no_key',
            ! $settings->worker_enabled => 'off',
            $settings->stopped => 'stopped',
            ! AssistantModels::knows($settings->modelId()) => 'unknown_model',
            default => null,
        };
    }

    /**
     * @param  string|null  $model  measuring only; otherwise the one in the settings
     */
    public function run(Site $site, string $request, string $source = SiteAssistantRun::FROM_QUEUE, ?string $model = null): AssistantOutcome
    {
        $model ??= SiteAssistantSetting::current()->modelId();
        $blocked = self::blocked() ?? (AssistantModels::knows($model) ? null : 'unknown_model');
        if ($blocked !== null) {
            return new AssistantOutcome(null, $blocked);
        }
        $limit = $this->ledger->full($site, $model, $request);
        if ($limit !== null) {
            $this->alerts->limit($site, $limit);

            return new AssistantOutcome(null, $limit);
        }
        if ($this->ledger->crowded($site, $model, $request)) {
            return new AssistantOutcome(null, 'budget_booked');
        }
        $run = $this->ledger->start($site, $request, $model, $source);
        if ($run === null) {
            return new AssistantOutcome(null, 'busy');
        }

        $claim = $this->claim($site, $request);
        if (! $claim instanceof AssistantClaim) {
            $this->ledger->finish($run, SiteAssistantRun::LOST, $claim->error);

            return new AssistantOutcome($run, $claim->error);
        }

        $text = null;
        $done = null;
        $ended = null;
        try {
            $done = $this->work($site, $claim, $run, $text);
        } catch (RunEnded $exception) {
            $ended = $exception;
        } catch (Throwable $exception) {
            // The message could hold content of the site: only the kind of error is written down.
            Log::error('Site assistant run failed', ['site_id' => $site->id, 'run_id' => $run->id, 'exception' => $exception::class, 'at' => basename($exception->getFile()).':'.$exception->getLine()]);
            $ended = new RunEnded('internal_error', handOver: true);
        }
        $this->close($site, $claim, $run, $done, $ended);

        return new AssistantOutcome($run, $run->reason, $text);
    }

    /**
     * The one case in which a request is claimed although there is no money for it: to give it to the team at
     * once, so that it does not wait for the next month. Neither the model nor a tool is called. Only for a full
     * limit; a problem of the model service is no reason. False: nothing (more) can be handed over now.
     */
    public function handOver(Site $site, string $request, string $limit): bool
    {
        if (! in_array($limit, AssistantLedger::LIMITS, true) || self::blocked() !== null || ! AssistantSwitch::allows($site)) {
            return false;
        }
        $run = $this->ledger->start($site, $request, SiteAssistantSetting::current()->modelId(), SiteAssistantRun::FROM_QUEUE);
        if ($run === null) {
            return false;
        }
        $claim = $this->claim($site, $request);
        if (! $claim instanceof AssistantClaim) {
            $this->ledger->finish($run, SiteAssistantRun::LOST, $claim->error);

            return false;
        }
        $this->close($site, $claim, $run, null, new RunEnded($limit, handOver: true));

        return true;
    }

    /** The same worker name again when the answer got lost: the site then gives the same claim a new key. */
    private function claim(Site $site, string $request): AssistantClaim|AssistantResult
    {
        $worker = 'plane-'.strtolower((string) Str::ulid());
        $claim = $this->queue->claim($site, $request, $worker);

        return $claim instanceof AssistantResult && in_array($claim->error, ['timeout', 'invalid_response'], true)
            ? $this->queue->claim($site, $request, $worker)
            : $claim;
    }

    /**
     * @return string outcome
     *
     * @throws RunEnded
     */
    private function work(Site $site, AssistantClaim $claim, SiteAssistantRun $run, ?string &$text): string
    {
        $deadline = CarbonImmutable::now()->addSeconds(self::RUN_SECONDS);
        $tools = $this->tools->list($claim);
        $request = $tools === null ? null : $this->tools->call($claim, 'get_change_request', new stdClass);
        if ($request?->succeeded() !== true) {
            AssistantPause::site($site);
            throw new RunEnded('site_unreachable');
        }
        $text = self::firstMessage($request->text);
        $names = array_column($tools, 'name');
        $messages = [['role' => 'user', 'content' => AssistantInstructions::opening(PersonalNumbers::hide($request->text), CarbonImmutable::now())]];

        // Upper bound of the next prompt: a token is at least one byte. Once an answer told the real size,
        // only what was added since is counted in bytes.
        $known = null;
        $maxTokens = self::MAX_TOKENS;
        $reminded = false;
        $toolCalls = 0;
        $silent = 0;
        for ($calls = 0; $calls < self::MAX_MODEL_CALLS; $calls++) {
            $body = ModelClient::body($run->model, AssistantInstructions::TEXT, $tools, $messages, $maxTokens);
            $bound = ($known === null ? strlen($body) : $known['tokens'] + strlen(ModelClient::json(array_slice($messages, $known['messages'])))) + self::PROMPT_MARGIN;
            $answer = $this->ask($site, $claim, $run, $body, $bound, $maxTokens, $deadline);

            if ($answer->stopReason === 'max_tokens') {
                // A tool call may be cut in half: the answer is dropped and asked for once more.
                if ($maxTokens === self::MORE_TOKENS) {
                    throw new RunEnded('answer_too_long', handOver: true);
                }
                $maxTokens = self::MORE_TOKENS;

                continue;
            }
            if (! in_array($answer->stopReason, ['tool_use', 'end_turn', 'pause_turn'], true)) {
                // `refusal`, `schema_enforcement_failed`, `model_context_window_exceeded` and what may come later.
                throw new RunEnded($answer->stopReason === 'refusal' ? 'refusal' : 'unexpected_stop', handOver: true);
            }

            if ($answer->content !== []) {
                $messages[] = ['role' => 'assistant', 'content' => $answer->content];
            }
            $known = $answer->usage === null ? null : ['tokens' => $answer->usage->promptTokens() + $answer->usage->output, 'messages' => count($messages)];
            if ($answer->stopReason === 'pause_turn' && $answer->content !== []) {
                continue;
            }

            $wanted = $answer->stopReason === 'tool_use' ? $answer->toolCalls() : [];
            if ($wanted === []) {
                if ($reminded) {
                    throw new RunEnded('no_ending', handOver: true);
                }
                $reminded = true;
                $messages[] = ['role' => 'user', 'content' => AssistantInstructions::reminder()];

                continue;
            }

            $toolCalls += count($wanted);
            if ($toolCalls > self::MAX_TOOL_CALLS) {
                throw new RunEnded('too_many_steps', handOver: true);
            }
            [$results, $done, $silent] = $this->callTools($site, $claim, $run, $wanted, $names, $silent, $deadline);
            if ($done !== null) {
                return $done;
            }
            // All results in one message, in the order of the calls.
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        throw new RunEnded('too_many_steps', handOver: true);
    }

    /**
     * One model call, booked before and corrected after, with a few tries while the service is busy.
     *
     * @throws RunEnded
     */
    private function ask(Site $site, AssistantClaim $claim, SiteAssistantRun $run, string $body, int $promptTokens, int $maxTokens, CarbonImmutable $deadline): ModelAnswer
    {
        $worst = AssistantModels::worstMicros($run->model, $promptTokens, $maxTokens);
        for ($try = 1; ; $try++) {
            $timeout = min(self::MODEL_TIMEOUT, (int) CarbonImmutable::now()->diffInSeconds($deadline));
            if ($timeout < self::MIN_MODEL_SECONDS) {
                throw new RunEnded('time_limit');
            }
            $this->assertAllowed($site);
            $this->keepClaim($site, $claim, $timeout + 60);
            $limit = $this->ledger->reserve($run, $worst);
            if ($limit === AssistantLedger::MONTH_OVER) {
                throw new RunEnded($limit);
            }
            if ($limit !== null) {
                $full = $this->ledger->fullFor($run, $worst);
                if ($full === null) {
                    // Only the open booking of another run is in the way; most of it comes back.
                    AssistantPause::site($site);
                    throw new RunEnded('budget_booked');
                }
                $this->alerts->limit($site, $full);
                throw new RunEnded($full, handOver: true);
            }

            try {
                $answer = $this->model->send($body, $timeout);
                AssistantPause::accepted();
                $answer->usage === null ? $this->ledger->keep($run, $worst) : $this->ledger->settle($run, $worst, $answer->usage);

                return $answer;
            } catch (ModelFailure $failure) {
                $failure->maybeCharged ? $this->ledger->keep($run, $worst) : $this->ledger->release($run, $worst);
                $wait = $failure->retryAfter ?? 5 * 3 ** ($try - 1) + random_int(0, 3);
                if ($failure->kind !== ModelFailure::PASSING || $try >= self::MODEL_TRIES || $wait > self::MAX_WAIT_SECONDS) {
                    throw $this->giveUp($site, $run, $failure);
                }
                Sleep::for($wait)->seconds();
            }
        }
    }

    private function giveUp(Site $site, SiteAssistantRun $run, ModelFailure $failure): RunEnded
    {
        if ($failure->kind === ModelFailure::REQUEST && AssistantPause::refused($site->id.':'.$run->request)) {
            // Not this request's fault: sound ones must not go to the team one after the other.
            AssistantPause::all($failure->error, AssistantPause::ACCOUNT_SECONDS);
            $this->alerts->refused($site, $failure->error);

            return new RunEnded($failure->error);
        }
        if ($failure->kind !== ModelFailure::PASSING) {
            $this->alerts->problem($site, $failure->error);
        }
        if ($failure->kind === ModelFailure::REQUEST) {
            return new RunEnded($failure->error, handOver: true);
        }
        AssistantPause::all($failure->error, $failure->kind === ModelFailure::ACCOUNT ? AssistantPause::ACCOUNT_SECONDS : AssistantPause::PASSING_SECONDS);

        return new RunEnded($failure->error);
    }

    /**
     * The calls of one answer, one after the other (the site takes one at a time). A tool that ends the work
     * runs last, and a draft is not submitted when another call of the same answer failed.
     *
     * @param  list<stdClass>  $wanted
     * @param  list<string>  $names  tools the site offered
     * @return array{0: list<array<string, mixed>>, 1: string|null, 2: int} results, outcome when the work is over, calls in a row without an answer
     *
     * @throws RunEnded
     */
    private function callTools(Site $site, AssistantClaim $claim, SiteAssistantRun $run, array $wanted, array $names, int $silent, CarbonImmutable $deadline): array
    {
        $results = [];
        $room = self::MAX_RESULTS_BYTES;
        $failed = false;
        $ends = static fn (stdClass $call): bool => isset(self::ENDING[$call->name]);
        $ordered = [...array_filter($wanted, static fn (stdClass $call): bool => ! $ends($call)), ...array_filter($wanted, $ends)];
        foreach ($ordered as $call) {
            $input = $call->input ?? null;
            if (! in_array($call->name, $names, true) || ! $input instanceof stdClass) {
                $results[$call->id] = new ToolResult(ToolResult::ANSWERED, 'Böyle bir araç yok ya da girdisi okunamadı.', true);
                $failed = true;

                continue;
            }
            if ($failed && in_array($call->name, ['submit_draft', 'propose_revert'], true)) {
                $results[$call->id] = new ToolResult(ToolResult::ANSWERED, 'Gönderilmedi: aynı anda istenen başka bir işlem hata verdi. Önce onu düzelt, sonra yeniden gönder.', true);

                continue;
            }

            // The job is killed soon after: nothing is begun that could outlast it.
            if (CarbonImmutable::now()->gte($deadline)) {
                throw new RunEnded('time_limit');
            }
            $this->assertAllowed($site);
            $this->keepClaim($site, $claim, 90);
            $this->ledger->countTool($run);
            $result = $this->tools->call($claim, $call->name, $input);
            if ($result->state === ToolResult::LOST) {
                throw new RunEnded('claim_lost');
            }
            $silent = $result->state === ToolResult::UNKNOWN ? $silent + 1 : 0;
            if ($ends($call)) {
                if ($result->succeeded()) {
                    return [[], self::ENDING[$call->name], 0];
                }
                if ($result->state === ToolResult::UNKNOWN) {
                    // It may have worked; the status of the request tells (close()).
                    throw new RunEnded('ending_unknown');
                }
            }
            if ($silent >= self::MAX_SILENT_CALLS) {
                AssistantPause::site($site);
                throw new RunEnded('site_unreachable');
            }
            $failed = $failed || $result->isError;
            $text = in_array($call->name, PersonalNumbers::TOOLS, true) ? PersonalNumbers::hide($result->text) : $result->text;
            $text = SiteTools::cut($text, max(self::MIN_RESULT_BYTES, $room), 'Aynı anda istenen cevaplar birlikte sığmadı: okumaları ayrı ayrı iste.');
            $room -= strlen($text);
            $results[$call->id] = new ToolResult($result->state, $text, $result->isError);
        }

        return [array_map(static fn (stdClass $call): array => [
            'type' => 'tool_result',
            'tool_use_id' => $call->id,
            // An empty text is refused by the service.
            'content' => $results[$call->id]->text === '' ? '(boş)' : $results[$call->id]->text,
            ...($results[$call->id]->isError ? ['is_error' => true] : []),
        ], $wanted), null, $silent];
    }

    /** @throws RunEnded */
    private function assertAllowed(Site $site): void
    {
        $blocked = self::blocked() ?? (AssistantSwitch::allows($site) ? null : 'site_closed');
        if ($blocked !== null) {
            throw new RunEnded($blocked);
        }
    }

    /** @throws RunEnded */
    private function keepClaim(Site $site, AssistantClaim $claim, int $seconds): void
    {
        if ($claim->expiresAt()->gte(now()->addSeconds($seconds))) {
            return;
        }
        if (! $this->queue->renew($site, $claim)) {
            throw new RunEnded('claim_lost');
        }
    }

    /** Always tells the site that the run is over; the status it answers with is what counts. */
    private function close(Site $site, AssistantClaim $claim, SiteAssistantRun $run, ?string $done, ?RunEnded $ended): void
    {
        $handOver = $ended !== null && $ended->handOver;
        $answer = $this->queue->finish($site, $claim, $handOver);
        if (in_array($answer->error, ['timeout', 'http_error', 'invalid_response', 'http_500', 'http_502', 'http_503', 'http_504'], true)) {
            $answer = $this->queue->finish($site, $claim, $handOver);
        }
        $result = $done
            ?? ($answer->ok ? self::STATUSES[$answer->data['status']] ?? SiteAssistantRun::LOST : SiteAssistantRun::LOST);

        // The site may not have handed it over (another worker, the customer wrote again) or did not say.
        if ($handOver && $done === null && ($answer->ok ? ! $answer->data['handed_over'] && $result === SiteAssistantRun::GAVE_BACK : true)) {
            $this->alerts->notHandedOver($site);
        }

        $this->ledger->finish($run, $result, $ended?->reason);
        Log::info('Site assistant run', ['run_id' => $run->id, 'site_id' => $site->id, 'result' => $result, 'reason' => $ended?->reason, 'model_calls' => $run->model_calls, 'tool_calls' => $run->tool_calls, 'cost_micros' => $run->bookedMicros()]);
    }

    /** First thing the site owner wrote; to recognise a sample request. */
    private static function firstMessage(string $request): ?string
    {
        foreach (json_decode($request, true)['messages'] ?? [] as $message) {
            if (($message['from'] ?? null) === 'site_owner' && is_string($message['text'] ?? null)) {
                return $message['text'];
            }
        }

        return null;
    }
}
