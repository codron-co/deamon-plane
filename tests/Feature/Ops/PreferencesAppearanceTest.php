<?php

namespace Tests\Feature\Ops;

use App\Enums\Appearance;
use App\Enums\OpsRole;
use App\Models\User;
use App\Support\OpsAppearance;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreferencesAppearanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_get_appearance_redirects_to_preferences(): void
    {
        $this->actingAs($this->operator())
            ->get('/account/appearance')
            ->assertRedirect(route('ops.account.preferences'));
    }

    public function test_post_appearance_does_not_500_and_sets_cookie(): void
    {
        $user = $this->operator();

        $this->actingAs($user)
            ->from(route('ops.fleet'))
            ->post(route('ops.account.appearance'), [
                'appearance' => Appearance::SemiDark->value,
            ])
            ->assertRedirect(route('ops.fleet'))
            ->assertCookie(OpsAppearance::COOKIE, Appearance::SemiDark->value);

        $this->assertSame(Appearance::SemiDark, $user->fresh()->appearance);
    }

    public function test_json_appearance_and_locale_update_without_navigating_to_get_route(): void
    {
        $user = $this->operator();

        $this->actingAs($user)
            ->postJson(route('ops.account.appearance'), [
                'appearance' => Appearance::Light->value,
            ])
            ->assertOk()
            ->assertJson([
                'appearance' => Appearance::Light->value,
                'reload' => false,
            ]);

        $this->actingAs($user)
            ->postJson(route('ops.account.locale'), [
                'locale' => 'tr',
            ])
            ->assertOk()
            ->assertJson([
                'locale' => 'tr',
                'reload' => true,
            ]);

        $this->assertSame('tr', $user->fresh()->locale);
        $this->assertSame(Appearance::Light, $user->fresh()->appearance);
    }

    public function test_header_offers_every_appearance_and_saves_to_the_account(): void
    {
        $response = $this->actingAs($this->operator())
            ->get(route('ops.fleet'))
            ->assertOk()
            ->assertSee('data-ops-appearance-url="'.route('ops.account.appearance').'"', false);

        foreach (Appearance::cases() as $appearance) {
            $response->assertSee('data-ops-appearance="'.$appearance->value.'"', false);
        }
    }

    public function test_new_accounts_start_in_semi_dark_and_system_can_be_saved(): void
    {
        $operator = $this->operator();
        $this->assertSame(Appearance::SemiDark->value, $operator->fresh()->appearanceValue());

        $this->actingAs($operator)
            ->postJson(route('ops.account.appearance'), ['appearance' => 'system'])
            ->assertSuccessful();

        $this->assertSame('system', $operator->fresh()->appearanceValue());
    }

    private function operator(): User
    {
        $operator = User::factory()->create();
        $operator->assignRole(OpsRole::Operator->value);

        return $operator;
    }
}
