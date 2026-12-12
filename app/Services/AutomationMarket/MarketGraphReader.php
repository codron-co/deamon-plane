<?php

namespace App\Services\AutomationMarket;

/**
 * Turns a flow graph into what an operator needs to judge it: the steps in the order they
 * run, every text in it, the data it reads and where it sends or writes something.
 * Labels come from lang files; everything from the graph stays plain text for Blade to escape.
 */
final class MarketGraphReader
{
    /** Actions that only read or keep notes inside the site. Anything else is listed as an effect. */
    private const QUIET_ACTIONS = ['core.log', 'scraping.get_results'];

    private const MAIL_ACTIONS = ['core.send_email', 'newsletter.send_campaign', 'newsletter.send_template_email'];

    private const TARGET_FIELDS = '/^(?:to|cc|bcc|from|reply_?to|recipients?|e?_?mails?|.*_emails?|phone.*|channel|chat_id|url|.*_url|webhook.*|host|domain|.*_id|ids?|list|tag|status|price|value)$/i';

    /**
     * @param  array<string, mixed>  $graph
     * @return array{
     *     steps: list<array{id: string, number: int, type: string, title: string, label: string, detail: list<string>, next: list<array{branch: string, number: int}>}>,
     *     reads: list<array{path: string, steps: list<int>}>,
     *     effects: list<array{number: int, title: string, key: string, kind: string, targets: list<array{field: string, value: string}>}>,
     *     texts: list<array{number: int, field: string, value: string}>,
     * }
     */
    public function read(array $graph): array
    {
        $nodes = [];
        foreach ($graph['nodes'] ?? [] as $node) {
            $nodes[(string) $node['id']] = $node;
        }
        $edges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        $numbers = array_flip($this->order($nodes, $edges));
        $numbers = array_map(static fn (int $index): int => $index + 1, $numbers);

        $steps = $effects = $texts = $reads = [];
        foreach ($numbers as $id => $number) {
            $node = $nodes[$id];
            $type = (string) $node['type'];
            $key = (string) ($node['key'] ?? '');
            $title = $this->title($type, $key);

            $next = [];
            foreach ($edges as $edge) {
                if ($edge['from'] === (string) $id) {
                    $next[] = ['branch' => (string) ($edge['branch'] ?? ''), 'number' => $numbers[$edge['to']]];
                }
            }
            $steps[] = [
                'id' => (string) $id, 'number' => $number, 'type' => $type, 'title' => $title,
                'label' => (string) ($node['label'] ?? ''), 'detail' => $this->detail($type, $node), 'next' => $next,
            ];

            // Fields with a fixed set of values are in the step itself, they are not somebody's text.
            $written = array_diff_key($node, ['id' => 1, 'type' => 1, 'key' => 1, 'position' => 1, 'match' => 1, 'schedule' => 1, 'duration' => 1]);
            foreach ($this->strings($written) as $field => $value) {
                if ($type === 'condition' && preg_match('/\Arules\.\d+\.op\z/', $field) === 1) {
                    continue;
                }
                $texts[] = ['number' => $number, 'field' => $field, 'value' => $value];
                foreach (MarketTextScanner::expressions($value) as $path) {
                    $reads[$path][$number] = true;
                }
            }
            foreach ($type === 'condition' ? (array) ($node['rules'] ?? []) : [] as $rule) {
                $path = trim((string) ($rule['field'] ?? ''), "{} \t");
                if ($path !== '') {
                    $reads[$path][$number] = true;
                }
            }
            if ($type === 'action' && ! in_array($key, self::QUIET_ACTIONS, true)) {
                $effects[] = [
                    'number' => $number, 'title' => $title, 'key' => $key, 'kind' => $this->kind($key),
                    'targets' => $this->targets(is_array($node['input'] ?? null) ? $node['input'] : []),
                ];
            }
        }
        ksort($reads);

        return [
            'steps' => $steps,
            'reads' => array_map(
                static fn (string $path, array $at): array => ['path' => $path, 'steps' => array_keys($at)],
                array_map(strval(...), array_keys($reads)),
                array_values($reads),
            ),
            'effects' => $effects,
            'texts' => $texts,
        ];
    }

    public function title(string $type, string $key): string
    {
        if (! in_array($type, ['trigger', 'action'], true)) {
            return (string) __('automation_market.types.'.$type);
        }
        $name = 'automation_market.keys.'.$key;
        $label = __($name);

        return is_string($label) && $label !== $name ? $label : $key;
    }

    private function kind(string $key): string
    {
        return match (true) {
            in_array($key, self::MAIL_ACTIONS, true) => 'mail',
            __('automation_market.keys.'.$key) === 'automation_market.keys.'.$key => 'unknown',
            $key === 'scraping.run' => 'fetch',
            $key === 'core.admin_notification' => 'notify',
            default => 'write',
        };
    }

    /**
     * Steps in running order; on a tie the order of the file.
     *
     * @param  array<string, array<string, mixed>>  $nodes
     * @param  array<mixed>  $edges
     * @return list<string>
     */
    private function order(array $nodes, array $edges): array
    {
        $incoming = array_fill_keys(array_keys($nodes), 0);
        foreach ($edges as $edge) {
            $incoming[$edge['to']]++;
        }
        $order = [];
        $ready = array_keys(array_filter($incoming, static fn (int $count): bool => $count === 0));
        while ($ready !== []) {
            $id = (string) array_shift($ready);
            $order[] = $id;
            $next = [];
            foreach ($edges as $edge) {
                if ($edge['from'] === $id && --$incoming[$edge['to']] === 0) {
                    $next[] = $edge['to'];
                }
            }
            // Follow a branch to its end before the next one starts.
            $ready = [...$next, ...$ready];
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function detail(string $type, array $node): array
    {
        if ($type === 'schedule') {
            $schedule = (array) ($node['schedule'] ?? []);
            if (filled($schedule['cron'] ?? null)) {
                return [(string) __('automation_market.detail.cron', ['cron' => $schedule['cron']])];
            }
            $every = (string) ($schedule['every'] ?? 'day');
            $parts = [(string) __('automation_market.detail.every.'.$every)];
            if ($every === 'week' && filled($schedule['weekday'] ?? null)) {
                $parts[] = (string) __('automation_market.detail.weekdays.'.((((int) $schedule['weekday'] + 6) % 7) + 1));
            }
            if ($every === 'month' && filled($schedule['day'] ?? null)) {
                $parts[] = (string) __('automation_market.detail.day_of_month', ['day' => $schedule['day']]);
            }
            if (filled($schedule['time'] ?? null)) {
                $parts[] = (string) $schedule['time'];
            }

            return [implode(', ', $parts)];
        }
        if ($type === 'wait') {
            return [((string) ($node['duration']['amount'] ?? '')).' '.__('automation_market.detail.units.'.((string) ($node['duration']['unit'] ?? 'minutes')))];
        }
        if ($type === 'foreach') {
            $items = $node['items'] ?? '';

            return [
                (string) __('automation_market.detail.items', ['items' => is_string($items) ? $items : $this->show($items)]),
                ...(isset($node['limit']) ? [(string) __('automation_market.detail.limit', ['limit' => $node['limit']])] : []),
            ];
        }
        if ($type === 'condition') {
            $rules = (array) ($node['rules'] ?? []);
            $lines = count($rules) > 1 ? [(string) __('automation_market.detail.match.'.((string) ($node['match'] ?? 'all')))] : [];
            foreach ($rules as $rule) {
                $op = (string) ($rule['op'] ?? 'eq');
                $value = in_array($op, ['empty', 'not_empty'], true) ? '' : ' '.$this->show($rule['value'] ?? '');
                $lines[] = ((string) ($rule['field'] ?? '') ?: '?').' '.__('automation_market.detail.operators.'.$op).$value;
            }

            return $lines;
        }
        if ($type === 'action') {
            $lines = [];
            foreach ((array) ($node['input'] ?? []) as $field => $value) {
                $lines[] = $field.': '.$this->show($value);
            }

            return $lines;
        }

        return [];
    }

    /**
     * @param  array<mixed>  $input
     * @return list<array{field: string, value: string}>
     */
    private function targets(array $input): array
    {
        $targets = [];
        foreach ($input as $field => $value) {
            if (preg_match(self::TARGET_FIELDS, (string) $field) === 1) {
                $targets[] = ['field' => (string) $field, 'value' => $this->show($value)];
            }
        }

        return $targets;
    }

    /** One value for reading; an emptied field says who fills it in. */
    private function show(mixed $value): string
    {
        return match (true) {
            $value === null, $value === '', $value === [] => (string) __('automation_market.detail.empty_value'),
            is_bool($value) => (string) __($value ? 'automation_market.detail.yes' : 'automation_market.detail.no'),
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    /**
     * Every non-empty string below a node, keyed by its place.
     *
     * @param  array<mixed>  $values
     * @return array<string, string>
     */
    private function strings(array $values, string $prefix = ''): array
    {
        $found = [];
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $found += $this->strings($value, $path);
            } elseif (is_string($value) && trim($value) !== '') {
                $found[$path] = $value;
            }
        }

        return $found;
    }
}
