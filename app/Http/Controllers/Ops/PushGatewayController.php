<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PushCredential;
use App\Models\PushDailyCount;
use App\Models\PushGatewaySetting;
use App\Models\SiteMobileApp;
use App\Services\Push\ApnsGateway;
use App\Services\Push\ApnsKey;
use App\Services\Push\FcmAccount;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Apple and Google keys of the push gateway and its stop switch (docs/modules/push-gateway.md).
 * A key only comes in, as a file; no answer, audit row or log line ever holds it.
 */
class PushGatewayController extends Controller
{
    private const MAX_KILOBYTES = 16;

    public function edit(Request $request): View|JsonResponse
    {
        $settings = PushGatewaySetting::current();
        $credentials = PushCredential::query()->orderBy('kind')->orderBy('label')->get();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'paused' => $settings->isPaused(),
                'paused_at' => $settings->paused_at?->toIso8601String(),
                'http2' => ApnsGateway::supportsHttp2(),
                'keys' => $credentials->map(fn (PushCredential $credential): array => $credential->summary() + ['apps' => $credential->apps()->count()])->all(),
                'apps' => SiteMobileApp::query()->count(),
                'apps_push_enabled' => SiteMobileApp::query()->where('push_enabled', true)->count(),
                'last_7_days' => PushDailyCount::summary(),
            ]);
        }

        return view('ops.push-gateway.edit', [
            'settings' => $settings,
            'credentials' => $credentials,
            'http2' => ApnsGateway::supportsHttp2(),
            'summary' => PushDailyCount::summary(),
            'canEdit' => $request->user()?->can('ops.danger') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');

        $kind = $request->validate(['kind' => ['required', Rule::in([PushCredential::KIND_APNS, PushCredential::KIND_FCM])]])['kind'];
        $credential = PushCredential::query()->create(['kind' => $kind] + $this->label($request) + $this->key($request, $kind));
        $this->audit($request, 'push_gateway.key_added', $credential, null, $credential->summary());

        return $this->back('status', 'key_added');
    }

    /** Puts a new key in the place of the old one; every app that uses it goes on with the new one. */
    public function replace(Request $request, PushCredential $credential): RedirectResponse
    {
        $this->authorize('ops.danger');

        $before = $credential->summary();
        $new = $this->key($request, $credential->kind);
        // Apps rely on the environment and the Apple team of the key they were given.
        unset($new['environment']);
        $old = $credential->apnsKey();
        if ($old !== null && $old->teamId !== $new['secret']['team_id'] && $credential->apps()->whereNotNull('apple_team_id')->exists()) {
            throw ValidationException::withMessages(['team_id' => __('push_gateway.errors.other_team')]);
        }
        $credential->update($new);
        $this->audit($request, 'push_gateway.key_replaced', $credential, $before, $credential->summary());

        return $this->back('status', 'key_replaced');
    }

    public function destroy(Request $request, PushCredential $credential): RedirectResponse
    {
        $this->authorize('ops.danger');

        $deleted = DB::transaction(function () use ($credential): bool {
            PushCredential::query()->whereKey($credential->id)->lockForUpdate()->first();

            return ! $credential->apps()->exists() && $credential->delete();
        });
        if (! $deleted) {
            return $this->back('error', 'key_in_use');
        }
        $this->audit($request, 'push_gateway.key_deleted', $credential, $credential->summary(), null);

        return $this->back('status', 'key_deleted');
    }

    /** The one switch: stops or restarts every notification of every site. */
    public function pause(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');

        $paused = (bool) $request->validate(['paused' => ['required', 'boolean']])['paused'];
        $settings = PushGatewaySetting::current();
        $before = ['paused' => $settings->isPaused()];
        PushGatewaySetting::query()->updateOrCreate(['id' => 1], ['paused_at' => $paused ? ($settings->paused_at ?? now()) : null]);
        $this->audit($request, $paused ? 'push_gateway.paused' : 'push_gateway.resumed', null, $before, ['paused' => $paused]);

        return $this->back('status', $paused ? 'paused' : 'resumed');
    }

    /** @return array{label: string} */
    private function label(Request $request): array
    {
        return $request->validate(['label' => ['required', 'string', 'max:80', 'not_regex:/PRIVATE KEY/i']], ['not_regex' => __('ops.invalid_format')], (array) __('push_gateway.fields'));
    }

    /**
     * Reads and checks the uploaded key. Messages name the field, never the content.
     *
     * @return array<string, mixed>
     */
    private function key(Request $request, string $kind): array
    {
        $names = (array) __('push_gateway.fields');

        if ($kind === PushCredential::KIND_FCM) {
            $request->validate(['account_file' => ['required', 'file', 'max:'.self::MAX_KILOBYTES]], [], $names);
            $json = json_decode(self::content($request->file('account_file')), true);
            $account = FcmAccount::from(is_array($json) ? $json : []);
            if ($account === null) {
                throw ValidationException::withMessages(['account_file' => __('push_gateway.errors.account_file')]);
            }

            return ['environment' => null, 'last4' => substr($account->keyId, -4), 'secret' => $account->toSecret()];
        }

        $data = $request->validate([
            'key_id' => ['required', 'string', 'regex:/^[A-Z0-9]{10}$/D'],
            'team_id' => ['required', 'string', 'regex:/^[A-Z0-9]{10}$/D'],
            'environment' => [$request->isMethod('POST') ? 'required' : 'nullable', Rule::in(PushCredential::ENVIRONMENTS)],
            'key_file' => ['required', 'file', 'max:'.self::MAX_KILOBYTES],
        ], ['regex' => __('ops.invalid_format')], $names);
        $pem = trim(self::content($request->file('key_file')))."\n";
        if (ApnsKey::from($data['key_id'], $data['team_id'], $pem) === null) {
            throw ValidationException::withMessages(['key_file' => __('push_gateway.errors.key_file')]);
        }

        return [
            'environment' => $data['environment'] ?? null,
            'last4' => substr($data['key_id'], -4),
            'secret' => ['key_id' => $data['key_id'], 'team_id' => $data['team_id'], 'private_key' => $pem],
        ];
    }

    private static function content(mixed $file): string
    {
        return $file instanceof UploadedFile ? (string) $file->get() : '';
    }

    private function back(string $level, string $flash): RedirectResponse
    {
        return redirect()->route('ops.push-gateway.edit')->with($level, __('push_gateway.flash.'.$flash));
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(Request $request, string $action, ?PushCredential $credential, ?array $before, ?array $after): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'subject_type' => $credential === null ? PushGatewaySetting::class : PushCredential::class,
            'subject_id' => $credential === null ? '1' : $credential->id,
            'before' => $before,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }
}
