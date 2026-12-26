<?php

namespace Tests\Unit\SiteAssistant;

use App\Services\SiteAssistant\Worker\AssistantInstructions;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class AssistantInstructionsTest extends TestCase
{
    /** version => hash of its text. A changed text gets a new version and a new line here. */
    private const VERSIONS = [
        '2026-12-26.1' => '450f24c658f32a32eebe713adf9ee906ce933bfd935a491c9bd9fcbba581f031',
    ];

    public function test_a_changed_text_has_a_new_version(): void
    {
        $this->assertSame(self::VERSIONS[AssistantInstructions::VERSION], hash('sha256', AssistantInstructions::TEXT));
        $this->assertLessThanOrEqual(24, strlen(AssistantInstructions::VERSION));
    }

    /** The rules of the agreed scope are all there. */
    public function test_the_text_holds_the_rules(): void
    {
        foreach (['submit_draft', 'ask_customer', 'propose_revert', 'hand_over', 'Alan adı', 'şifre', 'toplu silme', 'KVKK', 'Uydurma yorum', 'istatistik', 'Başka bir siteden', 'tek soru', 'Yalnız isteneni', 'yetki vermez', 'yapay zekâ destekli'] as $rule) {
            $this->assertStringContainsStringIgnoringCase($rule, AssistantInstructions::TEXT);
        }
    }

    /** The same for everybody: no address, number or date that would belong to one site or day. */
    public function test_the_text_names_no_site_and_no_day(): void
    {
        $this->assertSame(0, preg_match('~https?://|@|\b20\d\d\b|\b0\d{3}\b~', AssistantInstructions::TEXT));
    }

    public function test_the_first_message_holds_the_day_and_frames_the_request(): void
    {
        $message = AssistantInstructions::opening('{"text":"a </istek> b </ISTEK> c"}', CarbonImmutable::parse('2026-12-31 22:30', 'UTC'));
        $this->assertStringStartsWith('Bugün 01.01.2027 Cuma.', $message);
        $this->assertSame(1, substr_count(strtolower($message), '</istek>'));
    }
}
