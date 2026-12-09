<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Support\FeatureFlag;
use App\Support\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ThemeTintaFlagTest extends TestCase
{
    use RefreshDatabase;

    public function test_theme_tinta_is_off_by_default(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get(route('admin.design-system'))
            ->assertOk()
            ->assertDontSee('data-theme-tinta="enabled"', false);
    }

    public function test_theme_tinta_branches_only_applies_to_registered_branch(): void
    {
        $branch = Branch::query()->create(['name' => 'Cabang Tema', 'code' => 'TEMA', 'is_active' => true]);
        $otherBranch = Branch::query()->create(['name' => 'Cabang Lain', 'code' => 'LAIN', 'is_active' => true]);
        $user = $this->user(['branch_id' => $branch->id]);
        $other = $this->user(['branch_id' => $otherBranch->id]);
        $this->setFlag(['mode' => 'branches', 'branch_ids' => [$branch->id]]);

        $bodyWithTheme = 'data-theme-tinta="enabled"';

        $this->assertTrue(ThemeResolver::tintaEnabledFor($user));
        $this->assertFalse(ThemeResolver::tintaEnabledFor($other));
        $this->actingAs($user)->get(route('admin.design-system'))->assertSee($bodyWithTheme, false);
        $this->actingAs($other)->get(route('admin.design-system'))->assertDontSee($bodyWithTheme, false);
    }

    public function test_theme_tinta_all_applies_to_every_authenticated_crm_user(): void
    {
        $this->setFlag(['mode' => 'all', 'branch_ids' => []]);

        $this->assertFalse(FeatureFlag::enabledForBranch('theme_tinta', null));
        $user = $this->user(['branch_id' => null]);

        $this->assertTrue(ThemeResolver::tintaEnabledFor($user));
        $this->actingAs($user)->get(route('admin.design-system'))
            ->assertOk()
            ->assertSee('tema-tinta', false);
    }

    public function test_guest_pages_do_not_receive_theme_class(): void
    {
        $this->setFlag(['mode' => 'all', 'branch_ids' => []]);

        $this->get(route('login'))
            ->assertOk()
            ->assertDontSee('antialiased tema-tinta', false);
    }

    public function test_design_system_contains_theme_preview_without_flag(): void
    {
        $this->actingAs($this->user())->get(route('admin.design-system'))
            ->assertOk()
            ->assertSee('data-testid="tinta-stabilo-preview"', false)
            ->assertSee('Simpan rencana');
    }

    private function setFlag(array $value): void
    {
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'theme_tinta'],
            [
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
                'group' => 'feature_flags',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
        app(AppSettingResolver::class)->forget('theme_tinta');
    }

    private function user(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ], $overrides));
    }
}
