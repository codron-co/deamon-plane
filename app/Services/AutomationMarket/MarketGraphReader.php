<?php

namespace App\Services\AutomationMarket;

/**
 * Turns a flow graph into what an operator needs to judge it: the steps in the order they
 * run, every text in it, the data it reads and where it sends or writes something.
 * Labels come from lang files; everything from the graph stays plain text for Blade to escape.
 * Reads any stored graph: what is broken is left out and `damaged` says so.
 */
final class MarketGraphReader
{
    /** Actions that only read or keep notes inside the site. Anything else is listed as an effect. */
    private const QUIET_ACTIONS = ['core.log', 'scraping.get_results'];

    private const MAIL_ACTIONS = ['core.send_email', 'newsletter.send_campaign', 'newsletter.send_template_email'];

    private const TARGET_FIELDS = '/^(?:to|cc|bcc|from|reply_?to|recipients?|e?_?mails?|.*_emails?|phone.*|channel|chat_id|url|.*_url|webhook.*|host|domain|.*_id|ids?|list|tag|status|price|value)$/i';

    /**
     * @param  array<mixed>  $graph
     * @return array{
     *     steps: list<array{id: string, number: int, type: string, title: string, label: string, detail: list<string>, warnings: list<string>, next: list<array{branch: string, number: int}>}>,
     *     reads: list<array{path: string, steps: list<int>}>,
     *     effects: list<array{number: int, title: string, key: string, kind: string, targets: list<array{field: string, value: string}>}>,
     *     texts: list<array{number: int, field: string, value: string}>,
     *     damaged: bool,
     * }
     */
    public function read(array $graph): array
    {
        $flow = new MarketFlow($graph);
        $numbers = array_map(static fn (int $index): int => $index + 1, array_flip($flow->order()));

        $steps = $effects = $texts = $reads = [];
        foreach ($numbers as $id => $number) {
            $node = $flow->nodes[$id];
            $type = self::text($node['type']);
            $key = self::text($node['key'] ?? null);
            $title = $this->title($type, $key);

            $next = [];
            foreach ($flow->edges as $edge) {
                if ($edge['from'] === (string) $id) {
                    $next[] = ['branch' => $edge['branch'], 'number' => $numbers[$edge['to']]];
                }
            }
            $steps[] = [
                'id' => (string) $id, 'number' => $number, 'type' => $type, 'title' => $title,
                'label' => self::text($node['label'] ?? null), 'detail' => $this->detail($type, $node),
                'warnings' => $this->warnings($flow, (string) $id), 'next' => $next,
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
            foreach ($type === 'condition' ? self::rows($node['rules'] ?? null) : [] as $rule) {
                $path = trim(self::text($rule['field'] ?? null), "{} \t");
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
            'damaged' => $flow->damaged,
        ];
    }

    public function title(string $type, string $key): string
    {
        if (! in_array($type, ['trigger', 'action'], true)) {
            return self::label('types.'.$type);
        }
        $name = 'automation_market.keys.'.$key;
        $label = __($name);

        return is_string($label) && $label !== $name ? $label : $key;
    }

    private function kind(string $key): string
    {
        return match (true) {
            in_array($key, self::MAIL_ACTIONS, true) => 'mail',
            ! is_string(__('automation_market.keys.'.$key)), __('automation_market.keys.'.$key) === 'automation_market.keys.'.$key => 'unknown',
            $key === 'scraping.run' => 'fetch',
            $key === 'core.admin_notification' => 'notify',
            default => 'write',
        };
    }

    /**
     * What the person who fills in the form decides in this step.
     *
     * @return list<string>
     */
    private function warnings(MarketFlow $flow, string $id): array
    {
        $decides = $flow->visitorDecides($id);

        return [
            ...($decides['recipient'] ? [self::label('warnings.visitor_recipient')] : []),
            ...($decides['decision'] || $decides['url'] ? [self::label('warnings.visitor_value')] : []),
        ];
    }

    /**
     * @param  array<mixed>  $node
     * @return list<string>
     */
    private function detail(string $type, array $node): array
    {
        if ($type === 'schedule') {
            $schedule = is_array($node['schedule'] ?? null) ? $node['schedule'] : [];
            $cron = self::text($schedule['cron'] ?? null);
            if ($cron !== '') {
                return [self::label('detail.cron', ['cron' => $cron])];
            }
            $every = self::text($schedule['every'] ?? 'day');
            $weekday = self::text($schedule['weekday'] ?? null);
            $day = self::text($schedule['day'] ?? null);
            $parts = [self::label('detail.every.'.$every)];
            if ($every === 'week' && $weekday !== '') {
                $parts[] = self::label('detail.weekdays.'.((((int) $weekday + 6) % 7) + 1));
            }
            if ($every === 'month' && $day !== '') {
                $parts[] = self::label('detail.day_of_month', ['day' => $day]);
            }
            $parts[] = self::text($schedule['time'] ?? null);

            return [implode(', ', array_filter($parts, static fn (string $part): bool => $part !== ''))];
        }
        if ($type === 'wait') {
            $duration = is_array($node['duration'] ?? null) ? $node['duration'] : [];

            return [self::text($duration['amount'] ?? null).' '.self::label('detail.units.'.self::text($duration['unit'] ?? 'minutes'))];
        }
        if ($type === 'foreach') {
            $limit = self::text($node['limit'] ?? null);

            return [
                self::label('detail.items', ['items' => $this->show($node['items'] ?? '')]),
                ...($limit !== '' ? [self::label('detail.limit', ['limit' => $limit])] : []),
            ];
        }
        if ($type === 'condition') {
            $rules = self::rows($node['rules'] ?? null);
            $lines = count($rules) > 1 ? [self::label('detail.match.'.self::text($node['match'] ?? 'all'))] : [];
            foreach ($rules as $rule) {
                $op = self::text($rule['op'] ?? 'eq');
                $value = in_array($op, ['empty', 'not_empty'], true) ? '' : ' '.$this->show($rule['value'] ?? '');
                $lines[] = (self::text($rule['field'] ?? null) ?: '?').' '.self::label('detail.operators.'.$op).$value;
            }

            return $lines;
        }
        if ($type === 'action') {
            $lines = [];
            foreach (is_array($node['input'] ?? null) ? $node['input'] : [] as $field => $value) {
                $lines[] = $field.': '.$this->show($value);
            }

            return $lines;
        }

        return [];
    }

    /**
     * @return list<array<mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function label(string $name, array $replace = []): string
    {
        $label = __('automation_market.'.$name, $replace);

        return is_string($label) ? $label : $name;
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
            $value === null, $value === '', $value === [] => self::label('detail.empty_value'),
            is_bool($value) => self::label($value ? 'detail.yes' : 'detail.no'),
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
