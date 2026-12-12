<?php

namespace Tests\Unit\AutomationMarket;

use App\Services\AutomationMarket\MarketFlow;
use App\Services\AutomationMarket\MarketGraphChecker;
use App\Services\AutomationMarket\MarketTextScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarketGraphCheckerTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $graph
     */
    #[DataProvider('cleanGraphs')]
    public function test_ordinary_flows_pass(array $graph): void
    {
        $this->assertSame([], $this->check($graph));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cleanGraphs(): array
    {
        $schedule = static fn (array $schedule): array => self::graph([['id' => 's1', 'type' => 'schedule', 'schedule' => $schedule], self::action()], [['from' => 's1', 'to' => 'a1']]);

        return [
            'price drop' => [self::graph()],
            'monthly' => [$schedule(['every' => 'month', 'day' => 1, 'time' => '10:00'])],
            'weekly' => [$schedule(['every' => 'week', 'weekday' => 7, 'time' => '09:00'])],
            'hourly' => [$schedule(['every' => 'hour'])],
            'cron' => [$schedule(['cron' => '*/15 8-18 1,15 * mon-fri'])],
            'every node type' => [self::graph([
                ['id' => 'm1', 'type' => 'manual', 'position' => ['x' => -120, 'y' => 40.5]],
                ['id' => 'w1', 'type' => 'wait', 'duration' => ['amount' => 2, 'unit' => 'hours']],
                ['id' => 'l1', 'type' => 'foreach', 'items' => '{{ steps.a1.items }}', 'limit' => 500],
                ['id' => 'c1', 'type' => 'condition', 'match' => 'any', 'rules' => [
                    ['field' => '{{ item.email }}', 'op' => 'not_empty'],
                    ['field' => 'trigger.city', 'op' => 'in', 'value' => ['Ankara', 'İzmir', 'Muş']],
                ]],
                self::action(['subject' => 'Sipariş no: {{ trigger.order_no }}', 'body' => "1.250,00 TL yerine %30 indirim\nSaat 09:00", 'days' => 365, 'html' => false, 'list' => '']),
            ], [
                ['from' => 'm1', 'to' => 'w1'],
                ['from' => 'w1', 'to' => 'l1'],
                ['from' => 'l1', 'to' => 'c1', 'branch' => 'each'],
                ['from' => 'c1', 'to' => 'a1', 'branch' => 'yes'],
            ])],
        ];
    }

    /**
     * @param  array<string, mixed>  $graph
     */
    #[DataProvider('brokenShapes')]
    public function test_broken_shapes_are_refused(array $graph, string $reason): void
    {
        $this->assertStringContainsString($reason, implode(' ', $this->check($graph)));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function brokenShapes(): array
    {
        $trigger = ['id' => 't1', 'type' => 'trigger', 'key' => 'orders.created'];
        $edge = ['from' => 't1', 'to' => 'a1'];
        $deep = 'x';
        for ($i = 0; $i < 14; $i++) {
            $deep = ['a' => $deep];
        }
        $many = [$trigger];
        for ($i = 0; $i < 50; $i++) {
            $many[] = ['id' => 'a'.$i] + self::action();
        }

        return [
            'version' => [['version' => 2] + self::graph(), 'sürümü desteklenmiyor'],
            'no nodes' => [self::graph([], []), 'okunamadı'],
            'nodes as a map' => [self::graph(['a' => $trigger], []), 'okunamadı'],
            'node is a text' => [self::graph([$trigger, 'x'], []), '2. adım: kimliği geçersiz'],
            'too many nodes' => [self::graph($many, []), 'en çok 50 adım'],
            'too deep' => [self::graph([$trigger, self::action(['a' => $deep])], [$edge]), 'çok derin'],
            'too large' => [self::graph([$trigger, self::action(['body' => str_repeat('uzun metin ', 6500)])], [$edge]), '64 KB'],
            'unknown type' => [self::graph([$trigger, ['id' => 'a1', 'type' => 'webhook']], [$edge]), 'türü bilinmiyor'],
            'bad key' => [self::graph([['id' => 't1', 'type' => 'trigger', 'key' => 'Orders Created'], self::action()], [$edge]), 'anahtarı geçersiz'],
            'same id twice' => [self::graph([$trigger, ['id' => 't1'] + self::action()], []), 'başka bir adımda'],
            'two starts' => [self::graph([$trigger, ['id' => 'm1', 'type' => 'manual'], self::action()], [$edge]), 'tek bir başlangıç'],
            'no start' => [self::graph([self::action()], []), 'tek bir başlangıç'],
            'edge to nowhere' => [self::graph([$trigger, self::action()], [['from' => 't1', 'to' => 'yok']]), 'geçersiz bir bağlantı'],
            'branch on an action' => [self::graph([$trigger, self::action()], [$edge + ['branch' => 'yes']]), 'geçersiz bir bağlantı'],
            'text in an edge' => [self::graph([$trigger, self::action()], [$edge + ['note' => 'satis@ornek.com']]), 'geçersiz bir bağlantı'],
            'cycle' => [self::graph([$trigger, self::action(), ['id' => 'a2'] + self::action()], [$edge, ['from' => 'a1', 'to' => 'a2'], ['from' => 'a2', 'to' => 'a1']]), 'döngü'],
            'operator' => [self::graph([$trigger, ['id' => 'a1', 'type' => 'condition', 'rules' => [['field' => 'trigger.a', 'op' => 'eval', 'value' => 1]]]], [$edge]), 'karşılaştırma türü'],
            'rule field' => [self::graph([$trigger, ['id' => 'a1', 'type' => 'condition', 'rules' => [['field' => 'config.app.key', 'op' => 'eq', 'value' => 1]]]], [$edge]), 'kural alanı'],
            'wait unit' => [self::graph([$trigger, ['id' => 'a1', 'type' => 'wait', 'duration' => ['amount' => 1, 'unit' => 'years']]], [$edge]), 'bekleme süresi'],
            'phone as cron' => [self::graph([['id' => 't1', 'type' => 'schedule', 'schedule' => ['cron' => '0532 123 45 67 1']], self::action()], [$edge]), 'zamanlaması geçersiz'],
            'text in a schedule' => [self::graph([['id' => 't1', 'type' => 'schedule', 'schedule' => ['every' => 'day', 'note' => 'ornek.com']], self::action()], [$edge]), 'zamanlaması geçersiz'],
            'text in a position' => [self::graph([['position' => ['x' => 'ornek.com', 'y' => 0]] + $trigger, self::action()], [$edge]), 'ekrandaki yeri'],
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    #[DataProvider('hiddenTexts')]
    public function test_contacts_are_found_wherever_they_hide(array $node): void
    {
        $graph = self::graph([['id' => 't1', 'type' => 'trigger', 'key' => 'orders.created'], $node], [['from' => 't1', 'to' => 'a1']]);

        $this->assertStringContainsString('2. adım', implode(' ', $this->check($graph)));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function hiddenTexts(): array
    {
        return [
            'input value' => [self::action(['to' => 'satis@ornek.com'])],
            'nested value' => [self::action(['a' => ['b' => [['c' => 'https://ornek.com']]]])],
            'array key' => [self::action(['satis@ornek.com' => true])],
            'nested array key' => [self::action(['headers' => ['www.ornek.com' => 'x']])],
            'list pieces' => [self::action(['parts' => ['satis', '@', 'ornek', '.com']])],
            'phone as a number' => [self::action(['phone' => 905321234567])],
            'label' => [['label' => 'Ara: 0532 123 45 67'] + self::action()],
            'unknown field' => [['note' => 'ornek.com.tr'] + self::action()],
            'step key' => [['key' => 'core.www_ornek_com.com'] + self::action()],
            'rule value' => [['id' => 'a1', 'type' => 'condition', 'rules' => [['field' => 'trigger.email', 'op' => 'eq', 'value' => 'a@b.com']]]],
            'rule list value' => [['id' => 'a1', 'type' => 'condition', 'rules' => [['field' => 'trigger.email', 'op' => 'in', 'value' => ['x', 'a@b.com']]]]],
            'foreach items' => [['id' => 'a1', 'type' => 'foreach', 'items' => ['a@b.com']]],
            'expression with code' => [self::action(['body' => '{{ config("app.key") }}'])],
            'html' => [self::action(['body' => '<a href=x>tıkla</a>'])],
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    #[DataProvider('extraFields')]
    public function test_each_step_type_carries_only_its_own_fields(array $node, string $reason): void
    {
        $start = in_array($node['type'], ['trigger', 'schedule', 'manual'], true);
        $graph = self::graph($start ? [$node] : [['id' => 't1', 'type' => 'trigger', 'key' => 'orders.created'], $node], $start ? [] : [['from' => 't1', 'to' => $node['id']]]);

        $this->assertStringContainsString($reason, implode(' ', $this->check($graph)));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function extraFields(): array
    {
        $extra = 'olmayan bir alan';
        $rule = ['field' => 'trigger.a', 'op' => 'eq', 'value' => 1];

        return [
            'key on a condition' => [['id' => 'c1', 'type' => 'condition', 'rules' => [$rule], 'key' => ['x' => 'y']], $extra],
            'input on a trigger' => [['id' => 't1', 'type' => 'trigger', 'key' => 'orders.created', 'input' => []], $extra],
            'key on a manual start' => [['id' => 'm1', 'type' => 'manual', 'key' => 'orders.created'], $extra],
            'rules on an action' => [['rules' => []] + self::action(), $extra],
            'input on a wait' => [['id' => 'w1', 'type' => 'wait', 'duration' => ['amount' => 1, 'unit' => 'hours'], 'input' => []], $extra],
            'key on a loop' => [['id' => 'l1', 'type' => 'foreach', 'items' => '', 'key' => 'a.b'], $extra],
            'number as a field name' => [['5321234567' => 1] + self::action(), $extra],
            'input as a text' => [['input' => 'x'] + self::action(), 'girdileri geçersiz'],
            'match as a list' => [['id' => 'c1', 'type' => 'condition', 'rules' => [$rule], 'match' => ['all']], 'eşleşme biçimi'],
            'extra field in a rule' => [['id' => 'c1', 'type' => 'condition', 'rules' => [$rule + ['note' => 1]]], 'kuralları geçersiz'],
            'rule value as a map' => [['id' => 'c1', 'type' => 'condition', 'rules' => [['value' => ['a' => 'b']] + $rule]], 'kuralları geçersiz'],
            'loop over a fixed list' => [['id' => 'l1', 'type' => 'foreach', 'items' => ['https', 'kotusite']], 'listesi yalnız bir değişken'],
            'loop over an object' => [['id' => 'l1', 'type' => 'foreach', 'items' => [['a' => '{{ trigger.x }}']]], 'listesi yalnız bir değişken'],
            'every next to cron' => [['id' => 's1', 'type' => 'schedule', 'schedule' => ['cron' => '0 9 * * *', 'every' => 'day']], 'zamanlaması geçersiz'],
            'any text as every next to cron' => [['id' => 's1', 'type' => 'schedule', 'schedule' => ['cron' => '0 9 * * *', 'every' => 'kotusite']], 'zamanlaması geçersiz'],
        ];
    }

    public function test_digits_as_field_names_are_read(): void
    {
        foreach ([['05321234567' => 'x'], ['5321234567' => 'x'], ['a' => ['905321234567' => true]], ['a' => [532, 123, 45, 67]]] as $input) {
            $graph = json_decode((string) json_encode(self::graph([['id' => 'm1', 'type' => 'manual'], self::action($input)], [['from' => 'm1', 'to' => 'a1']])), true);
            $this->assertStringContainsString('telefon', implode(' ', $this->check($graph)), (string) json_encode($input));
        }
        $this->assertSame([], $this->check(self::graph([['id' => 'm1', 'type' => 'manual'], self::action(['steps' => [500, 250, 100], '10' => 'x'])], [['from' => 'm1', 'to' => 'a1']])));
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    #[DataProvider('chains')]
    public function test_an_address_cannot_be_put_together_from_pieces(array $nodes): void
    {
        $this->assertNotSame([], $this->check(self::chain($nodes)));
    }

    /**
     * @return array<string, array{list<array<string, mixed>>}>
     */
    public static function chains(): array
    {
        $log = static fn (string $id, mixed $message): array => ['id' => $id, 'type' => 'action', 'key' => 'core.log', 'input' => ['message' => $message]];
        $mail = static fn (array $input): array => ['id' => 'm1', 'type' => 'action', 'key' => 'core.send_email', 'input' => $input];

        return [
            'two echoes in one text' => [[$log('a', 'https sitesi'), $log('b', 'giriş yapın'), $mail(['body' => 'Bakın {{ steps.a.message }}{{ steps.b.message }}'])]],
            'one echo' => [[$log('a', 'merhaba dünya'), $mail(['body' => '{{ steps.a.message }}'])]],
            'the whole output' => [[$log('a', 'merhaba dünya'), $mail(['body' => '{{ steps.a }}'])]],
            'all steps' => [[$log('a', 'merhaba dünya'), $mail(['body' => '{{ steps }}'])]],
            'an echo of an echo' => [[$log('a', 'x {{ steps.b.message }}'), $log('b', '{{ trigger.a }}'), $mail(['body' => '{{ steps.a.message }}'])]],
            'part of a list' => [[$log('a', ['bir iki', 'uc dort']), $mail(['body' => '{{ steps.a.message.0 }}'])]],
            'in a nested field' => [[$log('a', 'merhaba dünya'), $mail(['blocks' => [['text' => ['{{ steps.a.message }}']]]])]],
            'as a rule value' => [[$log('a', 'merhaba dünya'), ['id' => 'c1', 'type' => 'condition', 'rules' => [['field' => 'trigger.a', 'op' => 'eq', 'value' => '{{ steps.a.message }}']]]]],
            'through a loop' => [[$log('a', ['bir iki', 'uc dort']), ['id' => 'l1', 'type' => 'foreach', 'items' => '{{ steps.a.message }}'], $mail(['body' => '{{ item }}'])]],
            'under another name' => [[['id' => 'a', 'type' => 'action', 'key' => 'orders.add_tag', 'input' => ['tag' => 'kotu']], $mail(['body' => '{{ steps.a.tags }}'])]],
            'step output in a url field' => [[['id' => 'a', 'type' => 'action', 'key' => 'ai.write', 'input' => []], $mail(['button_url' => '{{ steps.a.text }}'])]],
            'step output in a link field' => [[['id' => 'a', 'type' => 'action', 'key' => 'ai.write', 'input' => []], $mail(['link' => '{{ steps.a.text }}'])]],
            'step output in a nested url field' => [[['id' => 'a', 'type' => 'action', 'key' => 'ai.write', 'input' => []], $mail(['button' => ['URL' => 'a {{ steps.a.text }}']])]],
            'single words in a row' => [[$log('a', 'https'), $log('b', ':/'), $log('c', '/kotusite.'), $log('d', 'com/giris')]],
            'single words in one step' => [[$mail(['a' => 'https', 'b' => ':/', 'c' => '/kotusite.', 'd' => 'com/giris'])]],
        ];
    }

    public function test_data_of_earlier_steps_may_be_used(): void
    {
        $list = ['id' => 'a', 'type' => 'action', 'key' => 'scraping.leads', 'input' => ['run_id' => '{{ trigger.run_id }}', 'limit' => 50, 'email' => '']];

        $this->assertSame([], $this->check(self::chain([
            $list,
            ['id' => 'l1', 'type' => 'foreach', 'items' => '{{ steps.a.items }}', 'limit' => 100],
            ['id' => 'm1', 'type' => 'action', 'key' => 'core.send_email', 'input' => ['to' => '{{ item.email }}', 'subject' => 'Merhaba {{ item.name }}', 'body' => '{{ steps.a.count }} kayıt, {{ steps.a.run_id }}', 'button_url' => '{{ trigger.product_url }}']],
        ])));
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    #[DataProvider('visitorFlows')]
    public function test_a_visitor_decides_neither_records_nor_amounts(array $nodes, bool $passes): void
    {
        $this->assertSame($passes, $this->check(self::chain($nodes, 'forms.submitted')) === []);
        // The same steps after a trigger the site itself fires are fine.
        $this->assertSame([], $this->check(self::chain($nodes, 'orders.created')));
    }

    /**
     * @return array<string, array{list<array<string, mixed>>, bool}>
     */
    public static function visitorFlows(): array
    {
        $step = static fn (array $input, string $id = 'a1'): array => ['id' => $id, 'type' => 'action', 'key' => 'orders.change', 'input' => $input];
        $flows = ['reply' => [[$step(['to' => '{{ trigger.email }}', 'subject' => 'Merhaba {{ trigger.fields.name }}', 'body' => 'Mesajınızı aldık.'])], true]];
        foreach (['order_id', 'id', 'price', 'value', 'amount', 'status', 'mode', 'quantity', 'stock'] as $field) {
            $flows[$field] = [[$step([$field => '{{ trigger.fields.no }}'])], false];
        }

        return $flows + [
            'nested' => [[$step(['lines' => [['product_id' => '{{ trigger.fields.no }}']]])], false],
            'through a step' => [[$step(['note' => '{{ trigger.fields.no }}'], 'a0'), $step(['order_id' => '{{ steps.a0.note }}'])], false],
            'through a loop' => [[['id' => 'l1', 'type' => 'foreach', 'items' => '{{ trigger.fields.list }}'], $step(['order_id' => '{{ item }}'])], false],
            'mail with data of another step' => [[$step(['days' => 30], 'a0'), $step(['to' => '{{ trigger.email }}', 'body' => '{{ steps.a0.items }}'])], false],
            'mail to the site with data of another step' => [[$step(['days' => 30], 'a0'), $step(['to' => '', 'body' => '{{ steps.a0.items }} {{ trigger.email }}'])], true],
        ];
    }

    public function test_the_fingerprint_ignores_looks_but_not_content(): void
    {
        $print = static fn (array $graph): string => (new MarketFlow($graph))->fingerprint();
        $graph = self::chain([self::action(['body' => 'Merhaba {{ steps.x.a }}', 'days' => 5, 'empty' => ''])]);
        $same = $graph;
        $same['nodes'][1] = ['position' => ['x' => 5, 'y' => 6], 'label' => 'Ad', 'input' => ['days' => '5', 'body' => ' Merhaba  {{steps.x.a}}'], 'id' => 'zz', 'key' => 'core.send_email', 'type' => 'action'];
        $same['edges'][0]['to'] = 'zz';
        $other = $graph;
        $other['nodes'][1]['input']['days'] = 6;

        $this->assertSame($print($graph), $print($same));
        $this->assertNotSame($print($graph), $print($other));
    }

    public function test_keys_name_the_start_and_each_action_once(): void
    {
        $graph = self::graph([['id' => 'm1', 'type' => 'manual'], self::action(), ['id' => 'a2'] + self::action()], [['from' => 'm1', 'to' => 'a1'], ['from' => 'a1', 'to' => 'a2']]);

        $this->assertSame(['trigger' => 'manual', 'actions' => ['core.send_email']], MarketGraphChecker::keys($graph));
    }

    /**
     * @param  array<mixed>  $graph
     * @return list<string>
     */
    private function check(array $graph): array
    {
        return (new MarketGraphChecker(new MarketTextScanner))->check($graph);
    }

    /**
     * @param  array<mixed>|null  $nodes
     * @param  list<array<string, string>>|null  $edges
     * @return array<string, mixed>
     */
    private static function graph(?array $nodes = null, ?array $edges = null): array
    {
        return [
            'version' => 1,
            'nodes' => $nodes ?? [
                ['id' => 't1', 'type' => 'trigger', 'key' => 'catalog.product_price_changed', 'label' => 'Fiyat değişti', 'position' => ['x' => 0, 'y' => 0]],
                ['id' => 'c1', 'type' => 'condition', 'label' => '%30+ düşüş', 'match' => 'all', 'rules' => [['field' => 'trigger.change_percent', 'op' => 'lte', 'value' => -30]]],
                self::action(['to' => '', 'subject' => '{{ trigger.product_name }} şimdi %{{ trigger.discount_percent }} indirimde']),
            ],
            'edges' => $edges ?? [['from' => 't1', 'to' => 'c1'], ['from' => 'c1', 'to' => 'a1', 'branch' => 'yes']],
        ];
    }

    /**
     * Steps one after another.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return array<string, mixed>
     */
    private static function chain(array $nodes, string $trigger = 'orders.created'): array
    {
        $edges = [];
        $from = ['id' => 't1', 'type' => 'trigger'];
        foreach ($nodes as $node) {
            $edges[] = ['from' => $from['id'], 'to' => $node['id']] + match ($from['type']) {
                'condition' => ['branch' => 'yes'],
                'foreach' => ['branch' => 'each'],
                default => [],
            };
            $from = $node;
        }

        return self::graph([['id' => 't1', 'type' => 'trigger', 'key' => $trigger], ...$nodes], $edges);
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private static function action(array $input = []): array
    {
        return ['id' => 'a1', 'type' => 'action', 'key' => 'core.send_email', 'input' => $input];
    }
}
