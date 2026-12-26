<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\SiteAssistant\AssistantQueue;
use App\Services\SiteAssistant\AssistantSwitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A site says that a request waits for the assistant (docs/modules/site-assistant.md). Nothing about the request is sent. */
class SiteAssistantController extends Controller
{
    public function waiting(Request $request): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site || $request->json()->all() !== ['action' => 'assistant.waiting']) {
            return response()->json(['ok' => false, 'error' => 'validation_failed'], 422);
        }
        if (AssistantSwitch::allows($site)) {
            AssistantQueue::markWaiting($site);
        }

        return response()->json(['ok' => true]);
    }
}
