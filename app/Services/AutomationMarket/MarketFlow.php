<?php

namespace App\Services\AutomationMarket;

/**
 * Where the data of a flow graph comes from and goes to. Pure, and works on any array: parts
 * that are not a step or a connection are left out and reported by $damaged.
 */
final class MarketFlow
{
    /** Outputs that give an input back under another name (CMS actions); same names always count. */
    private const ECHOES = [
        'tags' => ['tag'],
        'recipients' => ['to'],
        'new_price' => ['value'],
        'new_status' => ['status'],
        'source_campaign_id' => ['campaign_id'],
    ];

    private const RECIPIENT = '/^(?:to|cc|bcc|from|sender|reply_?to|recipients?|e?_?mails?|.+_e?mails?|phones?|phone_.+|.+_phones?|gsm|whatsapp|chat_id|channel)$/i';

    /** Fields that pick a record or set a number or a state. */
    private const DECISION = '/^(?:ids?|uuid|.+_ids?|.+_uuid|.+_no|(?:.+_)?(?:price|value|amount|status|mode|quantity|qty|stock|discount|rate|total|limit|rounding))$|[a-z]Ids?$/i';

    private const URL = '/(?:urls?|href|links?)$/i';

    /** @var array<string, array<mixed>> by id, in the order of the file */
    public readonly array $nodes;

    /** @var list<array{from: string, to: string, branch: string}> */
    public readonly array $edges;

    public readonly bool $damaged;

    /**
     * @param  array<mixed>  $graph
     */
    public function __construct(array $graph)
    {
        $damaged = false;
        $nodes = $edges = [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            $id = is_array($node) ? ($node['id'] ?? null) : null;
            if (! is_string($id) || $id === '' || isset($nodes[$id]) || ! is_string($node['type'] ?? null)) {
                $damaged = true;

                continue;
            }
            $nodes[$id] = $node;
        }
        foreach (is_array($graph['edges'] ?? null) ? $graph['edges'] : [] as $edge) {
            $from = is_array($edge) ? ($edge['from'] ?? null) : null;
            $to = is_array($edge) ? ($edge['to'] ?? null) : null;
            if (! is_string($from) || ! is_string($to) || ! isset($nodes[$from], $nodes[$to])) {
                $damaged = true;

                continue;
            }
            $edges[] = ['from' => $from, 'to' => $to, 'branch' => is_string($edge['branch'] ?? null) ? $edge['branch'] : ''];
        }
        $this->nodes = $nodes;
        $this->edges = $edges;
        $this->damaged = $damaged || $nodes === [];
    }

    /**
     * Steps in running order, each branch to its end before the next one starts. Steps of a
     * cycle come last, so no step is ever left out.
     *
     * @return list<string>
     */
    public function order(): array
    {
        $incoming = array_fill_keys(array_keys($this->nodes), 0);
        $next = [];
        foreach ($this->edges as $edge) {
            $incoming[$edge['to']]++;
            $next[$edge['from']][] = $edge['to'];
        }
        $order = [];
        $ready = array_keys(array_filter($incoming, static fn (int $count): bool => $count === 0));
        while ($ready !== []) {
            $id = (string) array_shift($ready);
            $order[$id] = $id;
            $following = [];
            foreach ($next[$id] ?? [] as $to) {
                if (--$incoming[$to] === 0) {
                    $following[] = $to;
                }
            }
            $ready = [...$following, ...$ready];
        }

        return array_values(array_map(strval(...), $order + array_combine(array_keys($this->nodes), array_keys($this->nodes))));
    }

    /**
     * Inputs of an action, one entry per text or number, with the names of the fields around it.
     *
     * @return list<array{names: list<string>, value: scalar}>
     */
    public function inputs(string $id): array
    {
        $input = $this->input($id);

        return $input === [] ? [] : self::leaves($input, []);
    }

    /**
     * True when the variable gives back a fixed text another step was given, which would let a
     * refused text be put together from harmless pieces.
     */
    public function readsFixedInput(string $path): bool
    {
        $parts = explode('.', $path);
        if ($parts[0] !== 'steps') {
            return false;
        }
        foreach (isset($parts[1]) ? [$parts[1]] : array_map(strval(...), array_keys($this->nodes)) as $id) {
            foreach ($this->sources($id, $parts[2] ?? null) as $value) {
                if (self::isFixed($value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Output of an earlier step, directly or as an item of a list taken from one. */
    public function readsSteps(string $path): bool
    {
        return $this->reaches($path, static fn (string $path): bool => self::root($path) === 'steps');
    }

    /** What the person who filled in the form wrote, directly or through other steps. */
    public function readsVisitor(string $path): bool
    {
        return $this->startedByVisitor() && $this->reaches($path, static fn (string $path): bool => self::root($path) === 'trigger');
    }

    /**
     * Fields of an action that the visitor who filled in the form decides.
     *
     * @return array{recipient: bool, decision: bool, url: bool}
     */
    public function visitorDecides(string $id): array
    {
        $found = ['recipient' => false, 'decision' => false, 'url' => false];
        foreach ($this->inputs($id) as $input) {
            foreach (self::paths($input['value']) as $path) {
                if ($this->readsVisitor($path)) {
                    $found['recipient'] = $found['recipient'] || self::isRecipient($input['names']);
                    $found['decision'] = $found['decision'] || self::named($input['names'], self::DECISION);
                    $found['url'] = $found['url'] || self::isUrl($input['names']);
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $names
     */
    public static function isRecipient(array $names): bool
    {
        return self::named($names, self::RECIPIENT);
    }

    /**
     * @param  list<string>  $names
     */
    public static function isUrl(array $names): bool
    {
        return self::named($names, self::URL);
    }

    /**
     * Variable paths in a value, lists included.
     *
     * @return list<string>
     */
    public static function paths(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_unique(array_merge([], ...array_map(self::paths(...), array_values($value)))));
        }

        return is_string($value) ? MarketTextScanner::expressions($value) : [];
    }

    /** Holds something besides variables: a text or a number somebody wrote. */
    public static function isFixed(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, self::isFixed(...)) !== [];
        }

        return is_int($value) || is_float($value) || (is_string($value) && MarketTextScanner::withoutExpressions($value) !== '');
    }

    /**
     * Same steps, same hash: positions, step names, ids, the order in the file, empty fields
     * and spacing make no difference.
     */
    public function fingerprint(): string
    {
        $content = [];
        foreach ($this->nodes as $id => $node) {
            $content[$id] = self::plain(array_diff_key($node, ['id' => 1, 'label' => 1, 'position' => 1]));
        }

        // Equal-looking starts and branches are put in the order of their content, not of the file.
        $sortKeys = array_map(static fn (mixed $node): string => self::json(self::renamed($node, static fn (): string => '')), $content);
        $incoming = array_fill_keys(array_keys($content), 0);
        foreach ($this->edges as $edge) {
            $incoming[$edge['to']]++;
        }
        $names = [];
        $ready = array_filter($incoming, static fn (int $count): bool => $count === 0);
        while ($ready !== []) {
            $ids = array_map(strval(...), array_keys($ready));
            usort($ids, static fn (string $a, string $b): int => $sortKeys[$a] <=> $sortKeys[$b]);
            $id = $ids[0];
            unset($ready[$id]);
            $names[$id] = 'n'.count($names);
            foreach ($this->edges as $edge) {
                if ($edge['from'] === $id && --$incoming[$edge['to']] === 0) {
                    $ready[$edge['to']] = 0;
                }
            }
        }

        $name = static fn (string $id): string => $names[$id] ?? $id;
        $nodes = $edges = [];
        foreach ($content as $id => $node) {
            $nodes[$name((string) $id)] = self::renamed($node, $name);
        }
        ksort($nodes);
        foreach ($this->edges as $edge) {
            $edges[] = $name($edge['from']).'>'.$name($edge['to']).'>'.$edge['branch'];
        }
        sort($edges);

        return hash('sha256', self::json([$nodes, $edges]));
    }

    private function startedByVisitor(): bool
    {
        foreach ($this->nodes as $node) {
            if ($node['type'] === 'trigger' && is_string($node['key'] ?? null) && str_starts_with($node['key'], 'forms.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Follows a variable back through step outputs and loop items.
     *
     * @param  callable(string): bool  $found
     */
    private function reaches(string $path, callable $found): bool
    {
        $seen = [];
        $open = [$path];
        while ($open !== []) {
            $path = array_pop($open);
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            if ($found($path)) {
                return true;
            }
            $parts = explode('.', $path);
            if ($parts[0] === 'steps') {
                foreach (isset($parts[1]) ? [$parts[1]] : array_map(strval(...), array_keys($this->nodes)) as $id) {
                    array_push($open, ...self::paths($this->sources($id, $parts[2] ?? null)));
                }
            } elseif ($parts[0] === 'item') {
                // Which loop it belongs to does not matter: one list from there is enough.
                foreach ($this->nodes as $node) {
                    if ($node['type'] === 'foreach') {
                        array_push($open, ...self::paths($node['items'] ?? null));
                    }
                }
            }
        }

        return false;
    }

    /**
     * Inputs of a step that come back in one of its outputs; all of them without an output name.
     *
     * @return array<mixed>
     */
    private function sources(string $id, ?string $output): array
    {
        $input = $this->input($id);

        return $output === null ? $input : array_intersect_key($input, array_flip([$output, ...(self::ECHOES[$output] ?? [])]));
    }

    /**
     * @return array<mixed>
     */
    private function input(string $id): array
    {
        $node = $this->nodes[$id] ?? null;

        return $node !== null && $node['type'] === 'action' && is_array($node['input'] ?? null) ? $node['input'] : [];
    }

    /**
     * @param  array<mixed>  $values
     * @param  list<string>  $names
     * @return list<array{names: list<string>, value: scalar}>
     */
    private static function leaves(array $values, array $names): array
    {
        $leaves = [];
        foreach ($values as $key => $value) {
            $at = is_string($key) ? [...$names, $key] : $names;
            if (is_array($value)) {
                array_push($leaves, ...self::leaves($value, $at));
            } elseif (is_scalar($value)) {
                $leaves[] = ['names' => $at, 'value' => $value];
            }
        }

        return $leaves;
    }

    /**
     * @param  list<string>  $names
     */
    private static function named(array $names, string $pattern): bool
    {
        return preg_grep($pattern, $names) !== [];
    }

    private static function root(string $path): string
    {
        return explode('.', $path, 2)[0];
    }

    /** Numbers as text, single spaces, no empty fields, fields in alphabetical order. */
    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_map(self::plain(...), $value);
            if (array_is_list($value)) {
                return $value;
            }
            $value = array_filter($value, static fn (mixed $item): bool => ! in_array($item, [null, '', []], true));
            ksort($value);

            return $value;
        }
        if (is_string($value)) {
            $value = trim((string) preg_replace(['/\s+/u', '/\{\{\s*/', '/\s*\}\}/'], [' ', '{{', '}}'], $value));
        }

        return is_int($value) || is_float($value) ? (string) $value : $value;
    }

    /**
     * @param  callable(string): string  $name
     */
    private static function renamed(mixed $value, callable $name): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::renamed($item, $name), $value);
        }

        return is_string($value)
            ? (string) preg_replace_callback('/(?<=\{\{steps\.|\Asteps\.)[a-z0-9_]{1,32}(?=\.|\}\}|\z)/', static fn (array $match): string => $name($match[0]), $value)
            : $value;
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
