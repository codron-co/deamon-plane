<?php

namespace Tests\Unit\AutomationMarket;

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
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private static function action(array $input = []): array
    {
        return ['id' => 'a1', 'type' => 'action', 'key' => 'core.send_email', 'input' => $input];
    }
}
