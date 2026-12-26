<?php

namespace Tests\Feature\SiteAssistant;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\SiteAssistantRun;
use App\Models\SiteAssistantSetting;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\SiteAssistant\Worker\AssistantOutcome;
use App\Services\SiteAssistant\Worker\AssistantWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** A made-up site and a made-up model service; both follow a script and remember what they were asked. */
abstract class WorkerTestCase extends TestCase
{
    use RefreshDatabase;

    protected const REQUEST = '01KD8Y3V5N7Q9S1T3W5X7Z9ABC';

    protected const CLAIM = '01KD8Y3V5N7Q9S1T3W5X7Z9DEF';

    protected const KEY = 'sk-ant-made-up-key-0123456789';

    protected const TOKEN = 'dasc_madeUpMadeUpMadeUpMadeUpMadeUpMadeUp';

    protected const MODEL_URL = 'https://api.anthropic.com/v1/messages';

    protected Site $site;

    /** Status of the request on the site. */
    protected string $status = 'new';

    protected string $requestText = 'Cumartesi 14:00 kapanıyoruz';

    /** @var list<mixed> answers of the model service, in order; a closure gets the request */
    protected array $model = [];

    /** @var array<string, mixed> tool => text, response or closure */
    protected array $tools = [];

    /** @var array<string, mixed> signed path => response or closure */
    protected array $signed = [];

    /** @var list<array{tool: string, arguments: mixed, url: string, authorization: string}> */
    protected array $toolCalls = [];

    /** @var list<array<string, mixed>> what the model service was sent */
    protected array $prompts = [];

    /** @var array<string, array<string, mixed>> address => client options of the last call */
    protected array $options = [];

    /** @var list<string> what was logged, with its context */
    protected array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        Log::listen(function (object $message): void {
            $this->logged[] = $message->message.' '.json_encode($message->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        config(['site_assistant.api_key' => self::KEY]);
        SiteAssistantSetting::query()->whereKey(1)->update(['worker_enabled' => true]);
        $this->site = $this->makeSite('shop');
        Http::fake(function (Request $request, array $options): mixed {
            $this->options[$request->url()] = $options + ['accepts' => $request->header('Accept-Encoding')];

            return $request->url() === self::MODEL_URL ? $this->modelAnswers($request) : $this->siteAnswers($request);
        });
    }

    protected function makeSite(string $slug): Site
    {
        $site = Site::factory()->create(['slug' => $slug, 'primary_domain' => $slug.'.test', 'status' => SiteStatus::Active]);
        $site->forceFill(['agent_secret_encrypted' => 'assistant-secret-'.$slug, 'assistant_enabled' => true, 'assistant_revision' => 1, 'assistant_pushed_revision' => 1, 'assistant_waiting_at' => now()->subMinute()])->save();

        return $site;
    }

    protected function work(?string $model = null): AssistantOutcome
    {
        return app(AssistantWorker::class)->run($this->site, self::REQUEST, model: $model);
    }

    protected function assertRun(string $result, ?string $reason = null): SiteAssistantRun
    {
        $run = SiteAssistantRun::query()->latest('id')->firstOrFail();
        $this->assertSame([SiteAssistantRun::DONE, $result, $reason], [$run->state, $run->result, $run->reason]);
        $this->assertSame(0, $run->reserved_micros);

        return $run;
    }

    /** @param  list<array<string, mixed>>  $content */
    protected static function answer(array $content, string $stop = 'tool_use', array $usage = []): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-6', 'content' => $content, 'stop_reason' => $stop,
            'usage' => $usage + ['input_tokens' => 100, 'cache_creation_input_tokens' => 1000, 'cache_read_input_tokens' => 20000, 'output_tokens' => 200]];
    }

    /** One model answer that calls the given tools. */
    protected static function calls(array ...$calls): array
    {
        return self::answer(array_map(static fn (array $call, int $index): array => ['type' => 'tool_use', 'id' => 'toolu_'.$call[0].'_'.$index, 'name' => $call[0], 'input' => (object) ($call[1] ?? [])], $calls, array_keys($calls)));
    }

    /** @return list<string> tools the model had called on the site */
    protected function called(): array
    {
        return array_slice(array_column($this->toolCalls, 'tool'), 1);
    }

    /** @return list<array<string, mixed>> results in the last message the model got */
    protected function lastResults(): array
    {
        $last = end($this->prompts);

        return end($last['messages'])['content'];
    }

    protected function signedCalls(string $path): int
    {
        return Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), ControlPlaneAgentContract::SITE_ASSISTANT_PATH.$path))->count();
    }

    /** @return array<string, mixed> */
    protected function lastFinish(): array
    {
        return json_decode(Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/finish'))->last()[0]->body(), true);
    }

    private function modelAnswers(Request $request): mixed
    {
        $this->prompts[] = json_decode($request->body(), true);
        $next = array_shift($this->model);
        $this->assertNotNull($next, 'The model was called more often than expected.');
        $next = $next instanceof \Closure ? $next($request) : $next;

        return is_array($next) ? Http::response($next) : $next;
    }

    private function siteAnswers(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (str_starts_with($path, ControlPlaneAgentContract::SITE_ASSISTANT_PATH)) {
            $path = substr($path, strlen(ControlPlaneAgentContract::SITE_ASSISTANT_PATH));
            $override = $this->signed[$path] ?? null;
            if ($override !== null) {
                return $override instanceof \Closure ? $override($request) : $override;
            }

            return Http::response(['ok' => true] + match ($path) {
                '/requests' => ['requests' => in_array($this->status, ['new', 'drafting'], true) ? [['id' => self::REQUEST, 'status' => $this->status, 'waiting_since' => null, 'claims_used' => 0, 'claimed_until' => null]] : []],
                '/claim' => ['claim' => ['id' => self::CLAIM, 'request' => json_decode($request->body(), true)['request'], 'token' => self::TOKEN, 'expires_in' => 900, 'max_expires_in' => 3600]],
                '/renew' => ['claim' => ['id' => self::CLAIM, 'expires_in' => 900, 'max_expires_in' => 3000]],
                '/finish' => ['request' => ['id' => self::REQUEST, 'status' => $this->status = json_decode($request->body(), true)['hand_over'] && in_array($this->status, ['new', 'drafting'], true) ? 'team' : $this->status, 'handed_over' => $this->status === 'team']],
            });
        }

        $rpc = json_decode($request->body(), true);
        if ($rpc['method'] === 'tools/list') {
            return Http::response((string) file_get_contents(__DIR__.'/../../Fixtures/site-assistant-tools.json'));
        }
        $tool = $rpc['params']['name'];
        $this->toolCalls[] = ['tool' => $tool, 'arguments' => json_decode($request->body())->params->arguments, 'url' => $request->url(), 'authorization' => $request->header('Authorization')[0]];
        $answer = $this->tools[$tool] ?? null;
        $answer = $answer instanceof \Closure ? $answer($request) : $answer;
        if ($answer !== null && ! is_string($answer)) {
            return $answer;
        }
        $this->status = ['submit_draft' => 'ready', 'propose_revert' => 'ready', 'ask_customer' => 'question', 'hand_over' => 'team'][$tool] ?? 'drafting';
        $answer ??= $tool === 'get_change_request'
            ? json_encode(['status' => 'drafting', 'messages' => [['from' => 'site_owner', 'text' => $this->requestText, 'images' => []]], 'draft' => ['steps' => [], 'steps_left' => 40]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            : '{"ok":true}';

        return self::toolAnswer($answer);
    }

    protected static function toolAnswer(string $text, bool $isError = false): mixed
    {
        return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]]);
    }
}
