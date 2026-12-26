<?php

namespace App\Services\SiteAssistant\Worker;

use App\Services\SiteAssistant\AssistantClaim;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use stdClass;

/**
 * MCP calls to the one request a claim opens. The address is the claim's own: nothing the model, the
 * customer or the site writes can change it, and redirects are not followed.
 */
final class SiteTools
{
    /** Longer answers are cut: what the model reads leaves Plane and is paid for in every later call. */
    public const MAX_RESULT_BYTES = 32_000;

    private const TIMEOUT = 30;

    private const MAX_BYTES = 4_000_000;

    private const MAX_PAGES = 5;

    private const MAX_TOOLS = 150;

    private const MAX_TOOLS_BYTES = 150_000;

    private const RATE_LIMIT_TRIES = 3;

    /**
     * The tools of the request in the form the model takes, always in the same order. Null: none could be read.
     *
     * @return list<array<string, mixed>>|null
     */
    public function list(AssistantClaim $claim): ?array
    {
        $tools = [];
        $cursor = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $answer = $this->rpc($claim, 'tools/list', $cursor === null ? new stdClass : (object) ['cursor' => $cursor]);
            $rows = $answer instanceof stdClass ? ($answer->result->tools ?? null) : null;
            if (! is_array($rows)) {
                return null;
            }
            foreach ($rows as $row) {
                if (! $row instanceof stdClass || ! is_string($row->name ?? null) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $row->name) !== 1
                    || ! ($row->inputSchema ?? null) instanceof stdClass) {
                    continue;
                }
                // Titles, hints and output shapes stay behind: they cost tokens and say nothing new.
                $tools[$row->name] = [
                    'name' => $row->name,
                    'description' => is_string($row->description ?? null) ? $row->description : '',
                    'input_schema' => $row->inputSchema,
                ];
            }
            $cursor = $answer->result->nextCursor ?? null;
            if (! is_string($cursor) || $cursor === '') {
                break;
            }
        }
        ksort($tools, SORT_STRING);
        $tools = array_values($tools);

        return $tools === [] || count($tools) > self::MAX_TOOLS || strlen(ModelClient::json($tools)) > self::MAX_TOOLS_BYTES ? null : $tools;
    }

    public function call(AssistantClaim $claim, string $name, stdClass $arguments): ToolResult
    {
        $answer = $this->rpc($claim, 'tools/call', (object) ['name' => $name, 'arguments' => $arguments]);
        if ($answer === ToolResult::LOST) {
            return new ToolResult(ToolResult::LOST, '', true);
        }
        if ($answer instanceof stdClass && is_string($answer->error->message ?? null)) {
            return new ToolResult(ToolResult::ANSWERED, self::cut($answer->error->message, 1000), true);
        }
        if (! $answer instanceof stdClass || ! is_array($answer->result->content ?? null)) {
            return new ToolResult(ToolResult::UNKNOWN, 'Siteden cevap gelmedi. İşlem yapılmış da olabilir: yeniden denemeden önce get_change_request ile taslaktaki adımlara bak.', true);
        }

        $texts = [];
        foreach ($answer->result->content as $block) {
            if (($block->type ?? null) === 'text' && is_string($block->text ?? null)) {
                $texts[] = $block->text;
            }
        }

        return new ToolResult(ToolResult::ANSWERED, self::cut(implode("\n", $texts), self::MAX_RESULT_BYTES), ($answer->result->isError ?? false) === true);
    }

    /** @return stdClass|string the JSON-RPC answer, or LOST / UNKNOWN */
    private function rpc(AssistantClaim $claim, string $method, stdClass $params): stdClass|string
    {
        $body = ModelClient::json(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
        for ($try = 1; ; $try++) {
            try {
                $response = $this->post($claim, $body);
            } catch (ConnectionException|TransferException|RuntimeException) {
                return ToolResult::UNKNOWN;
            }
            // Refused before it ran, so it may be sent again.
            if ($response->status() !== 429 || $try >= self::RATE_LIMIT_TRIES) {
                break;
            }
            $wait = $response->header('Retry-After');
            Sleep::for(ctype_digit($wait) ? min(30, max(1, (int) $wait)) : 5)->seconds();
        }

        return match (true) {
            // 404 and 405: the module was switched off or the site moved.
            in_array($response->status(), [401, 403, 404, 405], true) || $response->redirect() => ToolResult::LOST,
            in_array($response->status(), [200, 400], true) => self::decode($response),
            default => ToolResult::UNKNOWN,
        };
    }

    private function post(AssistantClaim $claim, string $body): Response
    {
        return Http::withHeaders(['Authorization' => $claim->authorization(), 'Accept' => 'application/json, text/event-stream'])
            ->withoutRedirecting()
            ->connectTimeout(5)->timeout(self::TIMEOUT)
            ->withOptions(['progress' => static function (int $size, int $loaded): void {
                if ($size > self::MAX_BYTES || $loaded > self::MAX_BYTES) {
                    throw new RuntimeException('too_large');
                }
            }])
            ->withBody($body, 'application/json')
            ->post($claim->endpoint);
    }

    /** Plain JSON, or the last message of an event stream. */
    private static function decode(Response $response): stdClass|string
    {
        $body = $response->body();
        if (str_starts_with(strtolower($response->header('Content-Type')), 'text/event-stream')) {
            preg_match_all('/^data: ?(.+)$/m', $body, $lines);
            $body = (string) end($lines[1]);
        }
        // Objects, not arrays: an empty `{}` in a schema must not become `[]`.
        $json = json_decode($body, false, 256);

        return $json instanceof stdClass ? $json : ToolResult::UNKNOWN;
    }

    private static function cut(string $text, int $bytes): string
    {
        if (strlen($text) <= $bytes) {
            return $text;
        }

        return mb_strcut($text, 0, $bytes, 'UTF-8')
            ."\n[KESİLDİ: cevabın yalnız başı görünüyor. Daha dar bir araçla oku. Bütününü görmediğin bir alanın üzerine yazma.]";
    }
}
