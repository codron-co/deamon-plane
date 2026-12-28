<?php

namespace Tests\Feature\Ops;

use App\Enums\OpsRole;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpsMobileLayerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_mobile_sheet_loads_after_every_other_sheet(): void
    {
        $this->seed(RoleSeeder::class);

        $html = $this->actingAs($this->operator())->get(route('ops.sites'))->assertOk()->getContent();

        preg_match_all('#/css/([a-z/-]+)\.css#', $html, $sheets);
        $this->assertSame('ops-mobile', end($sheets[1]));
        $this->assertStringContainsString('js/ops-mobile.js', $html);
    }

    public function test_an_unknown_address_shows_the_plain_not_found_page_to_a_guest(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertSee(__('errors.not_found.title'))
            ->assertSee(__('errors.not_found.home'));
    }

    private function operator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(OpsRole::Operator->value);

        return $user;
    }
}
