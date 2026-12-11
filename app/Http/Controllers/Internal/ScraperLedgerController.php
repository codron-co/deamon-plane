<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Scraper\ScraperException;
use App\Services\Scraper\ScraperLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Credit ledger API for the deamon-scraper worker (deamon docs/modules/scraping.md,
 * "Plane defter API'si"). Service token checked by EnsureScraperServiceToken.
 */
class ScraperLedgerController extends Controller
{
    public function __construct(private readonly ScraperLedger $ledger) {}

    public function reserve(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'site' => ['required', 'string', 'max:100'],
            'run_ref' => ['required', 'string', 'max:100'],
            'credits' => ['required', 'integer', 'min:1', 'max:10000000'],
            'places' => ['required', 'integer', 'min:0', 'max:10000000'],
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $site = $this->site((string) $data['site']);
        if ($site === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }

        try {
            $reservation = $this->ledger->reserve($site, (string) $data['run_ref'], (int) $data['credits'], (int) $data['places']);
        } catch (ScraperException $exception) {
            return $this->failure($exception);
        }

        return response()->json(['ok' => true, 'reservation_id' => $reservation->id]);
    }

    public function settle(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'reservation_id' => ['required', 'string', 'size:26'],
            'credits' => ['required', 'integer', 'min:0', 'max:10000000'],
            'places' => ['required', 'integer', 'min:0', 'max:10000000'],
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        try {
            $result = $this->ledger->settle((string) $data['reservation_id'], (int) $data['credits'], (int) $data['places']);
        } catch (ScraperException $exception) {
            return $this->failure($exception);
        }

        return response()->json([
            'ok' => true,
            'status' => $result['status'],
            'refunded' => $result['refunded'],
            'charged' => $result['charged'],
            'shortfall' => $result['shortfall'],
        ]);
    }

    public function release(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'reservation_id' => ['required', 'string', 'size:26'],
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        try {
            $refunded = $this->ledger->release((string) $data['reservation_id']);
        } catch (ScraperException $exception) {
            return $this->failure($exception);
        }

        return response()->json(['ok' => true, 'refunded' => $refunded]);
    }

    public function balance(Request $request): JsonResponse
    {
        $data = $this->validated($request, ['site' => ['required', 'string', 'max:100']]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $site = $this->site((string) $data['site']);
        if ($site === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }

        return response()->json($this->ledger->balance($site));
    }

    private function site(string $slug): ?Site
    {
        return Site::query()->where('slug', strtolower(trim($slug)))->first();
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>|JsonResponse
     */
    private function validated(Request $request, array $rules): array|JsonResponse
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json([
                'error' => 'validation_failed',
                'message' => (string) $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        return $validator->validated();
    }

    private function failure(ScraperException $exception): JsonResponse
    {
        $body = ['error' => $exception->error];
        if ($exception->balance !== null) {
            $body['balance'] = $exception->balance;
        }

        return response()->json($body, $exception->status);
    }
}
