<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Site;
use App\Services\BotShield\BotShieldClient;
use App\Services\BotShield\BotShieldMode;
use App\Services\BotShield\BotShieldResult;
use App\Services\BotShield\BotShieldSwitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * CMS bot shield ("Bot Koruması"): the site detail card, one site's mode and the
 * fleet switch (MCP get_bot_shield / set_bot_shield / set_bot_shield_fleet).
 */
class BotShieldController extends Controller
{
    /**
     * HTML fragment for the site detail card, fetched after the page so a slow or
     * unreachable CMS never holds the detail page open.
     */
    public function panel(Request $request, Site $site, BotShieldClient $client): Response
    {
        $this->authorize('view', $site);

        return response()->view('ops.sites._bot-shield_body', $this->panelData($request, $site, $client->get($site)));
    }

    /** With `site`: that CMS read live. Without: the stored outcome of the last push per live site. */
    public function index(Request $request, BotShieldClient $client): JsonResponse
    {
        $validated = $request->validate(['site' => ['nullable', 'string', 'max:255']]);
        if (blank($validated['site'] ?? null)) {
            $this->authorize('ops.write');

            return response()->json(['ok' => true, 'fleet' => BotShieldSwitch::summary()]);
        }

        $site = Site::query()->where('slug', strtolower($validated['site']))->orWhere('id', $validated['site'])->firstOrFail();
        $this->authorize('view', $site);

        return $this->answer($site, $client->get($site));
    }

    public function update(Request $request, Site $site, BotShieldSwitch $switch): JsonResponse
    {
        $this->authorize('update', $site);

        $mode = $this->validatedMode($request);
        $before = $site->getAttribute('bot_shield_mode');
        $result = $switch->apply($site, $mode);

        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $result->ok ? 'site.bot_shield.mode_changed' : 'site.bot_shield.mode_failed',
            'before' => ['mode' => $before],
            'after' => ['mode' => $mode->value, 'effective_mode' => $result->state['effective_mode'] ?? null, 'error' => $result->error],
            'ip' => $request->ip(),
        ]);

        // The panel swaps its card with this instead of reading the CMS again.
        $extra = $result->ok && $request->boolean('fragment')
            ? ['html' => view('ops.sites._bot-shield_body', $this->panelData($request, $site, $result))->render()]
            : [];

        return $this->answer($site, $result, (string) __('bot_shield.flash.saved', ['mode' => $mode->label()]), $extra);
    }

    /** Every live site, through the queue. Lifts or raises bot protection platform-wide. */
    public function updateFleet(Request $request, BotShieldSwitch $switch): JsonResponse
    {
        $this->authorize('ops.danger');

        $mode = $this->validatedMode($request);
        $request->validate(['confirmed' => ['accepted']], ['confirmed.accepted' => __('bot_shield.errors.confirm_fleet')]);

        $sites = $switch->queueFleet($mode);
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'bot_shield.fleet_requested',
            'subject_type' => Site::class,
            'subject_id' => 'fleet',
            'after' => ['mode' => $mode->value] + $sites,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'ok' => true,
            'message' => __('bot_shield.flash.fleet_queued', ['mode' => $mode->label(), 'count' => count($sites['queued'])]),
            'mode' => $mode->value,
            'queued_sites' => count($sites['queued']),
            'no_agent_secret' => $sites['no_agent_secret'],
            'next' => 'Pushes run in the background: call get_bot_shield without `site` until no site is pending.',
        ]);
    }

    private function validatedMode(Request $request): BotShieldMode
    {
        $validated = $request->validate(['mode' => ['required', 'string', Rule::in(BotShieldMode::values())]]);

        return BotShieldMode::from($validated['mode']);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function answer(Site $site, BotShieldResult $result, string $message = '', array $extra = []): JsonResponse
    {
        if ($result->failed()) {
            return response()->json([
                'ok' => false,
                'type' => 'error',
                'error' => $result->error,
                'message' => $result->message(),
            ], $result->error === BotShieldResult::BUSY ? 409 : 502);
        }

        // An older CMS is an answer, not an error: `supported: false` and nothing applied.
        return response()->json([
            'ok' => true,
            'type' => $result->unsupported() ? 'warning' : 'status',
            'message' => $result->unsupported() ? $result->message() : $message,
            'supported' => ! $result->unsupported(),
            'bot_shield' => $result->state,
            'plane' => BotShieldSwitch::stored($site->refresh()),
        ] + $extra);
    }

    /**
     * @return array<string, mixed>
     */
    private function panelData(Request $request, Site $site, BotShieldResult $result): array
    {
        return [
            'site' => $site,
            'result' => $result,
            'canEdit' => $request->user()?->can('update', $site) ?? false,
        ];
    }
}
