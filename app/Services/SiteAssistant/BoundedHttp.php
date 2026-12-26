<?php

namespace App\Services\SiteAssistant;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * An outside answer that cannot fill the memory of the process. The size is counted while it is loaded, so the
 * answer must come uncompressed: a few kilobytes on the line could otherwise unpack to gigabytes.
 */
final class BoundedHttp
{
    public static function limit(PendingRequest $request, int $maxBytes): PendingRequest
    {
        return $request->withHeaders(['Accept-Encoding' => 'identity'])->withOptions([
            // Without this the client unpacks whatever arrives, asked for or not.
            'decode_content' => false,
            'progress' => static function (int $size, int $loaded) use ($maxBytes): void {
                if ($size > $maxBytes || $loaded > $maxBytes) {
                    throw new RuntimeException('too_large');
                }
            },
        ]);
    }

    /** The body, or an empty text when it came compressed all the same: such an answer is not valid. */
    public static function body(Response $response): string
    {
        return in_array(strtolower(trim($response->header('Content-Encoding'))), ['', 'identity'], true) ? $response->body() : '';
    }
}
