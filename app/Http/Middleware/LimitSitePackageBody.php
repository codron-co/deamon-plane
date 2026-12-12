<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Internal\SitePackageRequestController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Before the signature check: an oversized body is refused without hashing it. */
class LimitSitePackageBody
{
    /** 5 MB is 7 MB as base64; the rest is room for the escaped slashes of json_encode. */
    public const RECEIPT_BYTES = 8 * 1024 * 1024;

    public const OTHER_BYTES = 64 * 1024;

    public function handle(Request $request, Closure $next): Response
    {
        $receipt = $request->is('*/receipt');
        $max = $receipt ? self::RECEIPT_BYTES : self::OTHER_BYTES;
        if ((int) $request->header('Content-Length', '0') <= $max && strlen($request->getContent()) <= $max) {
            return $next($request);
        }

        return $receipt
            ? SitePackageRequestController::error('receipt_too_large', 'Dekont en çok 5 MB olabilir.', 422)
            : SitePackageRequestController::error('validation_failed', 'Gönderilen bilgiler çok uzun.', 422);
    }
}
