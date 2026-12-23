<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\InstagramDeletionRequest;
use App\Models\InstagramLiveSetting;
use App\Services\Instagram\InstagramSignedRequest;
use App\Services\InstagramLive\InstagramLive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Meta's callbacks of the Facebook Login app (Deauthorize callback URL, Data deletion request URL), signed
 * with the Facebook app secret. All the data is in Plane, so it is gone when the answer leaves.
 */
class InstagramLiveMetaController extends Controller
{
    public function __construct(private readonly InstagramLive $live) {}

    public function deauthorize(Request $request): JsonResponse
    {
        return $this->forget($request, InstagramDeletionRequest::TYPE_DEAUTHORIZE) === null
            ? response()->json(['error' => 'invalid_signed_request'], 400)
            : response()->json(['ok' => true]);
    }

    public function dataDeletion(Request $request): JsonResponse
    {
        $deletion = $this->forget($request, InstagramDeletionRequest::TYPE_DELETION);

        return $deletion === null
            ? response()->json(['error' => 'invalid_signed_request'], 400)
            : response()->json(['url' => $deletion->statusUrl(), 'confirmation_code' => $deletion->confirmation_code]);
    }

    private function forget(Request $request, string $type): ?InstagramDeletionRequest
    {
        $settings = InstagramLiveSetting::current();
        $signed = $request->input('signed_request');
        $payload = InstagramSignedRequest::parse(is_string($signed) ? $signed : '', $settings->isReady() ? (string) $settings->app_secret : '');
        $userId = is_scalar($payload['user_id'] ?? null) ? (string) $payload['user_id'] : '';
        if (preg_match('/^\d{1,64}$/D', $userId) !== 1) {
            return null;
        }

        $sites = $this->live->forgetPerson($userId, $type === InstagramDeletionRequest::TYPE_DELETION ? 'deleted' : 'revoked');
        $deletion = InstagramDeletionRequest::open($type, $userId);
        $deletion->forceFill([
            'status' => InstagramDeletionRequest::STATUS_COMPLETED, 'site_ids' => $sites, 'note' => 'facebook_login', 'completed_at' => now(),
        ])->save();
        AuditLog::query()->create([
            'actor_user_id' => null, 'action' => 'instagram_live.'.$type, 'subject_type' => InstagramDeletionRequest::class, 'subject_id' => $deletion->id,
            'before' => null, 'after' => ['site_ids' => $sites], 'ip' => null,
        ]);

        return $deletion;
    }
}
