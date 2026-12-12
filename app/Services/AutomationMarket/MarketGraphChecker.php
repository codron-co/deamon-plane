<?php

namespace App\Services\AutomationMarket;

/**
 * Checks a customer's flow graph (v1) before it is shown to other sites: its shape, and every
 * text, number and array key in it. Pure; rejects, never repairs.
 */
final class MarketGraphChecker
{
    public const START_TYPES = ['trigger', 'schedule', 'manual'];

    public const NODE_TYPES = ['trigger', 'schedule', 'manual', 'condition', 'action', 'wait', 'foreach'];

    public const OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'contains', 'not_contains', 'empty', 'not_empty', 'in'];

    public const WAIT_UNITS = ['minutes', 'hours', 'days'];

    public const BRANCHES = ['condition' => ['yes', 'no'], 'foreach' => ['each', 'done']];

    public const MAX_NODES = 50;

    public const MAX_EDGES = 100;

    public const MAX_BYTES = 65536;

    public const MAX_DEPTH = 12;

    /** Fields a step of each kind may carry, next to id, type, label and position. */
    private const FIELDS = [
        'trigger' => ['key' => 1],
        'schedule' => ['schedule' => 1],
        'manual' => [],
        'condition' => ['match' => 1, 'rules' => 1],
        'action' => ['key' => 1, 'input' => 1],
        'wait' => ['duration' => 1],
        'foreach' => ['items' => 1, 'limit' => 1],
    ];

    private const MAX_ERRORS = 10;

    private const ID = '/\A[a-z0-9_]{1,32}\z/';

    public const KEY = '/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)+\z/';

    private const PATH = '/\A(?:trigger|steps|item|now|loop)(?:\.[A-Za-z0-9_]{1,64}){0,10}\z/';

    /** @var array<string, true> */
    private array $errors = [];

    public function __construct(private readonly MarketTextScanner $scanner) {}

    /**
     * @param  array<mixed>  $graph  decoded with associative arrays
     * @return list<string> Turkish reasons; empty when the graph may be shown
     */
    public function check(array $graph): array
    {
        $this->errors = [];

        $json = json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! is_string($json) || strlen($json) > self::MAX_BYTES) {
            return ['Akış çok büyük: en çok 64 KB olabilir.'];
        }
        if (self::depth($graph) > self::MAX_DEPTH) {
            return ['Akışta iç içe alanlar çok derin: en çok '.self::MAX_DEPTH.' seviye olabilir.'];
        }

        $nodes = $graph['nodes'] ?? null;
        $edges = $graph['edges'] ?? null;
        if (($graph['version'] ?? null) !== 1) {
            return ['Akış sürümü desteklenmiyor (yalnız 1).'];
        }
        if (! is_array($nodes) || ! array_is_list($nodes) || $nodes === [] || ! is_array($edges) || ! array_is_list($edges)) {
            return ['Akışın adım ve bağlantı listesi okunamadı.'];
        }
        if (count($nodes) > self::MAX_NODES) {
            return ['Bir akışta en çok '.self::MAX_NODES.' adım olabilir.'];
        }
        if (count($edges) > self::MAX_EDGES) {
            return ['Bir akışta en çok '.self::MAX_EDGES.' bağlantı olabilir.'];
        }

        $types = [];
        foreach ($nodes as $index => $node) {
            $this->node($index + 1, $node, $types);
        }
        $this->starts($types);
        $this->edges($edges, $types);

        if (array_diff_key($graph, ['version' => 1, 'nodes' => 1, 'edges' => 1]) !== []) {
            $this->errors['Akışta bilinmeyen bir alan var.'] = true;
        }
        if ($this->errors === []) {
            $this->dataPaths(new MarketFlow($graph));
        }

        return array_slice(array_keys($this->errors), 0, self::MAX_ERRORS);
    }

    /**
     * Turkish reasons for one text outside the graph (name, summary, description, publisher).
     *
     * @return list<string>
     */
    public function text(string $where, string $text): array
    {
        return array_map(static fn (string $problem): string => $where.': '.self::reason($problem).'.', $this->scanner->scan($text));
    }

    public static function reason(string $problem): string
    {
        return match ($problem) {
            MarketTextScanner::EMAIL => 'e-posta adresi ya da @ işareti kullanılamaz',
            MarketTextScanner::URL => 'web adresi kullanılamaz',
            MarketTextScanner::PHONE => 'telefon numarası kullanılamaz',
            MarketTextScanner::IBAN => 'IBAN kullanılamaz',
            MarketTextScanner::SECRET => 'anahtar ya da şifre benzeri uzun bir dizi var',
            MarketTextScanner::HTML => 'HTML etiketi kullanılamaz',
            MarketTextScanner::INVISIBLE => 'görünmeyen ya da yön değiştiren karakter var',
            MarketTextScanner::EXPRESSION => '{{ }} içinde yalnız alan adı olabilir, ör. {{ trigger.order_no }}',
            default => 'metin okunamadı',
        };
    }

    /**
     * Start kind and step keys, taken from a graph that passed check().
     *
     * @param  array<mixed>  $graph
     * @return array{trigger: string, actions: list<string>}
     */
    public static function keys(array $graph): array
    {
        $trigger = '';
        $actions = [];
        foreach ($graph['nodes'] ?? [] as $node) {
            if ($node['type'] === 'trigger') {
                $trigger = (string) $node['key'];
            } elseif (in_array($node['type'], self::START_TYPES, true)) {
                $trigger = (string) $node['type'];
            } elseif ($node['type'] === 'action') {
                $actions[(string) $node['key']] = true;
            }
        }

        return ['trigger' => $trigger, 'actions' => array_map(strval(...), array_keys($actions))];
    }

    /**
     * @param  array<string, string>  $types  node id => type, filled here
     */
    private function node(int $number, mixed $node, array &$types): void
    {
        $where = $number.'. adım';
        $id = is_array($node) ? ($node['id'] ?? null) : null;
        if (! is_array($node) || ! is_string($id) || preg_match(self::ID, $id) !== 1) {
            $this->add($where, 'kimliği geçersiz');

            return;
        }
        if (isset($types[$id])) {
            $this->add($where, 'kimliği başka bir adımda da kullanılmış');

            return;
        }

        $type = $node['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::NODE_TYPES, true)) {
            $this->add($where, 'türü bilinmiyor');
            $type = '';
        }
        $types[$id] = $type;
        $this->identifier($where, $id, ignoreSecret: true);

        $label = $node['label'] ?? '';
        if (! is_string($label) || mb_strlen($label) > 120) {
            $this->add($where, 'adı en çok 120 karakter olabilir');
        } else {
            $this->scan($label, $where);
        }
        if ($type !== '' && array_diff_key($node, ['id' => 1, 'type' => 1, 'label' => 1, 'position' => 1], self::FIELDS[$type]) !== []) {
            $this->add($where, 'bu adım türünde olmayan bir alan var');
        }

        switch ($type) {
            case 'trigger':
            case 'action':
                $key = $node['key'] ?? null;
                if (! is_string($key) || strlen($key) > 120 || preg_match(self::KEY, $key) !== 1) {
                    $this->add($where, 'anahtarı geçersiz');
                } else {
                    $this->identifier($where, $key);
                }
                $input = $node['input'] ?? [];
                if ($type === 'action' && ! is_array($input)) {
                    $this->add($where, 'girdileri geçersiz');
                } elseif ($type === 'action') {
                    $this->walk($input, $where);
                }
                break;
            case 'schedule':
                $this->schedule($where, $node['schedule'] ?? null);
                break;
            case 'condition':
                $this->rules($where, $node['rules'] ?? null);
                if (! in_array($node['match'] ?? 'all', ['all', 'any'], true)) {
                    $this->add($where, 'eşleşme biçimi geçersiz');
                }
                break;
            case 'wait':
                $duration = $node['duration'] ?? null;
                if (! is_array($duration) || array_diff_key($duration, ['amount' => 1, 'unit' => 1]) !== []
                    || ! self::intBetween($duration['amount'] ?? null, 1, 43200)
                    || ! in_array($duration['unit'] ?? null, self::WAIT_UNITS, true)) {
                    $this->add($where, 'bekleme süresi geçersiz');
                }
                break;
            case 'foreach':
                $items = $node['items'] ?? '';
                if (! self::isItemList($items)) {
                    $this->add($where, 'listesi yalnız bir değişken olabilir, ör. {{ steps.a1.items }}');
                }
                $this->walk([$items], $where);
                if (isset($node['limit']) && ! self::intBetween($node['limit'], 1, 500)) {
                    $this->add($where, 'kayıt sınırı geçersiz');
                }
                break;
        }

        if (array_key_exists('position', $node)) {
            $position = $node['position'];
            if ($position !== null && $position !== [] && (! is_array($position) || array_diff_key($position, ['x' => 1, 'y' => 1]) !== []
                || ! self::coordinate($position['x'] ?? 0) || ! self::coordinate($position['y'] ?? 0))) {
                $this->add($where, 'ekrandaki yeri geçersiz');
            }
        }
    }

    /** Empty, variables, or a list of variables: the CMS empties fixed lists before it sends them. */
    private static function isItemList(mixed $items): bool
    {
        if (is_array($items)) {
            return array_is_list($items) && array_filter($items, static fn (mixed $item): bool => ! is_string($item) || MarketFlow::isFixed($item)) === [];
        }

        return is_string($items) && ! MarketFlow::isFixed(str_replace(',', ' ', $items));
    }

    /**
     * What variables may carry from one place to another. Texts are read one by one, so a step
     * must not put an address together from pieces that other steps hold, and the visitor who
     * fills in a form must not decide which record changes or collect what other steps read.
     */
    private function dataPaths(MarketFlow $flow): void
    {
        $numbers = array_flip(array_map(strval(...), array_keys($flow->nodes)));
        $pieces = [];
        foreach ($flow->order() as $id) {
            $node = $flow->nodes[$id];
            $where = ($numbers[$id] + 1).'. adım';
            $values = match ($node['type']) {
                'action' => $node['input'] ?? null,
                'foreach' => $node['items'] ?? null,
                'condition' => array_column($node['rules'], 'value'),
                default => null,
            };
            foreach (MarketFlow::paths($values) as $path) {
                if ($flow->readsFixedInput($path)) {
                    $this->add($where, 'başka bir adıma yazılan sabit metin değişkenle geri okunamaz');
                }
            }

            $mailsVisitor = $readsSteps = false;
            foreach ($flow->inputs($id) as $input) {
                $paths = MarketFlow::paths($input['value']);
                $recipient = MarketFlow::isRecipient($input['names']);
                if (MarketFlow::isUrl($input['names']) && preg_grep('/^steps(?:\.|$)/', $paths) !== []) {
                    $this->add($where, 'adres alanında başka bir adımın verisi kullanılamaz');
                }
                $mailsVisitor = $mailsVisitor || ($recipient && array_filter($paths, $flow->readsVisitor(...)) !== []);
                $readsSteps = $readsSteps || (! $recipient && array_filter($paths, $flow->readsSteps(...)) !== []);
                if (is_string($input['value']) && preg_match('/\A\S{1,60}\z/u', trim($input['value'])) === 1) {
                    $pieces[] = trim($input['value']);
                }
            }
            if ($mailsVisitor && $readsSteps) {
                $this->add($where, 'alıcıyı formu dolduran kişi belirliyor, bu yüzden metinde başka adımların verisi kullanılamaz');
            }
            if ($flow->visitorDecides($id)['decision']) {
                $this->add($where, 'kimlik, tutar ya da durum alanını formu dolduran kişi belirleyemez');
            }
        }

        // "https", "://ornek.", "com": single words in running order, read as one.
        if (count($pieces) > 1 && array_intersect($this->scanner->scan(implode('', $pieces)), [MarketTextScanner::URL, MarketTextScanner::EMAIL]) !== []) {
            $this->errors['Akışta parçalara bölünmüş bir adres var.'] = true;
        }
    }

    private function schedule(string $where, mixed $schedule): void
    {
        $valid = is_array($schedule) && $schedule !== []
            && array_diff_key($schedule, ['every' => 1, 'day' => 1, 'weekday' => 1, 'time' => 1, 'cron' => 1]) === [];
        if ($valid && ($schedule['cron'] ?? '') !== '') {
            // The CMS runs the cron line alone; anything next to it would say something else.
            $valid = count($schedule) === 1 && self::cron($schedule['cron']);
        } elseif ($valid) {
            $valid = in_array($schedule['every'] ?? null, ['hour', 'day', 'week', 'month'], true);
        }
        if ($valid) {
            $time = $schedule['time'] ?? '';
            $valid = ($time === '' || (is_string($time) && preg_match('/\A(?:[01]?\d|2[0-3]):[0-5]\d\z/', $time) === 1))
                && (($schedule['day'] ?? '') === '' || self::intBetween($schedule['day'], 1, 31))
                && (($schedule['weekday'] ?? '') === '' || self::intBetween($schedule['weekday'], 0, 7));
        }
        if (! $valid) {
            $this->add($where, 'zamanlaması geçersiz');
        }
    }

    /** Five cron fields; numbers stay small, so a phone number cannot hide in them. */
    private static function cron(mixed $cron): bool
    {
        if (! is_string($cron) || strlen($cron) > 64) {
            return false;
        }
        $part = '(?:\*|(?:[0-5]?\d|mon|tue|wed|thu|fri|sat|sun|jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)(?:-(?:[0-5]?\d|[a-z]{3}))?)(?:\/[0-5]?\d)?';

        return preg_match('/\A'.$part.'(?:,'.$part.')*(?: +'.$part.'(?:,'.$part.')*){4}\z/i', trim($cron)) === 1;
    }

    private function rules(string $where, mixed $rules): void
    {
        if (! is_array($rules) || ! array_is_list($rules)) {
            $this->add($where, 'kuralları geçersiz');

            return;
        }

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                $this->add($where, 'kuralları geçersiz');

                continue;
            }
            $field = $rule['field'] ?? '';
            $bare = is_string($field) ? trim((string) preg_replace('/\A\{\{\s*|\s*\}\}\z/', '', $field)) : null;
            if ($bare === null || ($bare !== '' && preg_match(self::PATH, $bare) !== 1)) {
                $this->add($where, 'kural alanı geçersiz');
            } else {
                $this->identifier($where, $bare);
            }
            if (! in_array($rule['op'] ?? null, self::OPERATORS, true)) {
                $this->add($where, 'karşılaştırma türü geçersiz');
            }
            $value = $rule['value'] ?? null;
            $values = is_array($value) ? $value : [$value];
            if (array_diff_key($rule, ['field' => 1, 'op' => 1, 'value' => 1]) !== [] || ! array_is_list($values)
                || array_filter($values, static fn (mixed $item): bool => $item !== null && ! is_scalar($item)) !== []) {
                $this->add($where, 'kuralları geçersiz');
            }
            $this->walk([$value], $where);
        }
    }

    /**
     * @param  array<string, string>  $types
     */
    private function starts(array $types): void
    {
        $starts = array_intersect($types, self::START_TYPES);
        if (count($starts) !== 1) {
            $this->errors['Akışta tek bir başlangıç adımı olmalı.'] = true;
        }
    }

    /**
     * @param  list<mixed>  $edges
     * @param  array<string, string>  $types
     */
    private function edges(array $edges, array $types): void
    {
        $next = array_fill_keys(array_keys($types), []);
        $incoming = array_fill_keys(array_keys($types), 0);
        $seen = [];

        foreach ($edges as $edge) {
            $from = is_array($edge) ? ($edge['from'] ?? null) : null;
            $to = is_array($edge) ? ($edge['to'] ?? null) : null;
            if (! is_string($from) || ! is_string($to) || ! isset($types[$from], $types[$to]) || $from === $to
                || array_diff_key($edge, ['from' => 1, 'to' => 1, 'branch' => 1]) !== []) {
                $this->errors['Akışta geçersiz bir bağlantı var.'] = true;

                continue;
            }

            $branch = $edge['branch'] ?? null;
            $branch = $branch === '' ? null : $branch;
            $allowed = self::BRANCHES[$types[$from]] ?? [null];
            $pair = $from.'>'.$to.'>'.(is_string($branch) ? $branch : '');
            if (! in_array($branch, $allowed, true) || isset($seen[$pair]) || in_array($types[$to], self::START_TYPES, true)) {
                $this->errors['Akışta geçersiz bir bağlantı var.'] = true;

                continue;
            }

            $seen[$pair] = true;
            $next[$from][] = $to;
            $incoming[$to]++;
        }

        $queue = array_keys(array_filter($incoming, static fn (int $count): bool => $count === 0));
        $visited = 0;
        while ($queue !== []) {
            $id = array_shift($queue);
            $visited++;
            foreach ($next[$id] as $target) {
                if (--$incoming[$target] === 0) {
                    $queue[] = $target;
                }
            }
        }
        if ($visited !== count($types)) {
            $this->errors['Akışta döngü var: bir adım kendisine geri dönemez.'] = true;
        }
    }

    /**
     * Every key and value below this point is read as text.
     *
     * @param  array<mixed>  $values
     */
    private function walk(array $values, string $where): void
    {
        $list = array_is_list($values);
        $strings = $numbers = [];
        foreach ($values as $key => $value) {
            // "5321234567" comes out of JSON as a number when it is a key.
            if (! $list) {
                $this->scan((string) $key, $where);
            }
            if (is_array($value)) {
                $this->walk($value, $where);
            } elseif (is_string($value)) {
                $this->scan($value, $where);
                $strings[] = $value;
            } elseif (is_int($value) || is_float($value)) {
                $this->scan((string) json_encode($value), $where);
                $numbers[] = json_encode($value);
            }
        }

        // A list becomes one text when it runs: [532, 123, 45, 67].
        if ($list && count($numbers) > 1) {
            $this->scan(implode(' ', $numbers), $where);
        }

        // An address cut into list items: ["ornek", ".com"].
        if ($list && count($strings) > 1 && preg_match('/\p{L}/u', implode('', $strings)) === 1) {
            $this->scan(implode('', $strings), $where);
        }
    }

    private function scan(string $text, string $where): void
    {
        foreach ($this->scanner->scan($text) as $problem) {
            $this->add($where, self::reason($problem));
        }
    }

    private function identifier(string $where, string $value, bool $ignoreSecret = false): void
    {
        foreach ($this->scanner->scanIdentifier($value) as $problem) {
            if (! $ignoreSecret || $problem !== MarketTextScanner::SECRET) {
                $this->add($where, self::reason($problem));
            }
        }
    }

    private function add(string $where, string $reason): void
    {
        $this->errors[$where.': '.$reason.'.'] = true;
    }

    private static function intBetween(mixed $value, int $min, int $max): bool
    {
        $int = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return $int !== false && $int >= $min && $int <= $max;
    }

    private static function coordinate(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && abs($value) <= 100000;
    }

    private static function depth(mixed $value): int
    {
        if (! is_array($value)) {
            return 0;
        }
        $deepest = 0;
        foreach ($value as $child) {
            $deepest = max($deepest, self::depth($child));
        }

        return $deepest + 1;
    }
}
