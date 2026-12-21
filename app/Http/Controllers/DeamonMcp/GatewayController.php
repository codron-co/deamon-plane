<?php

namespace App\Http\Controllers\DeamonMcp;

use App\Http\Controllers\Controller;
use App\Services\DeamonMcp\DeamonMcpGateway;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /mcp/deamon` — the public Deamon MCP server (Streamable HTTP). Stateless: every
 * request is forwarded to the linked site. GET (server stream) and DELETE (session end) are 405.
 */
class GatewayController extends Controller
{
    public function __invoke(Request $request, DeamonMcpGateway $gateway): Response
    {
        if (! $request->isMethod('POST')) {
            return response()->json(['error' => 'method_not_allowed'], 405, ['Allow' => 'POST']);
        }

        return $gateway->handle($request);
    }
}
