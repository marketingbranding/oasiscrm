<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\Role;
use App\Models\User;
use App\Services\HttpErrorLogger;
use App\Services\OptimisticLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Psr\Log\AbstractLogger;
use Tests\TestCase;

class HttpErrorHandlingWp239Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $sales;

    private ContentItem $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['name' => 'Jepara', 'code' => 'JPR', 'is_active' => true]);
        $this->sales = $this->user('sales', 'Sales Jepara');
        $this->agenda = ContentItem::create([
            'branch_id' => $this->branch->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'title' => 'Kunjungan WP239',
            'sales_activity_category' => 'Cek Lokasi',
            'scheduled_date' => now()->toDateString(),
            'status' => 'planned',
            'owner_user_id' => $this->sales->id,
            'created_by' => $this->sales->id,
        ]);
    }

    public function test_get_to_post_evidence_endpoint_redirects_to_return_home(): void
    {
        $this->actingAs($this->sales)
            ->get(route('sales-agendas.evidence.store', $this->agenda))
            ->assertRedirect(route('return-home', ['dari' => 405]));
    }

    public function test_get_to_post_agenda_tasks_endpoint_redirects_to_return_home(): void
    {
        $this->actingAs($this->sales)
            ->get(route('sales-agendas.tasks.store', $this->agenda))
            ->assertRedirect(route('return-home', ['dari' => 405]));
    }

    public function test_get_to_post_endpoint_as_guest_redirects_to_return_home_then_login(): void
    {
        $this->get(route('sales-agendas.evidence.store', $this->agenda))
            ->assertRedirect(route('return-home', ['dari' => 405]));

        $this->followingRedirects()
            ->get(route('sales-agendas.evidence.store', $this->agenda))
            ->assertOk()
            ->assertSee('Lupa password?');
    }

    public function test_real_login_flow_get_to_post_endpoint_ends_on_role_home_with_flash(): void
    {
        $this->post(route('login'), [
            'email' => $this->sales->email,
            'password' => 'password',
        ])->assertRedirect();

        $this->followingRedirects()
            ->get(route('sales-agendas.evidence.store', $this->agenda))
            ->assertOk()
            ->assertSee('Halaman tadi tidak bisa dibuka langsung. Data yang sudah tersimpan aman.')
            ->assertSee('Buku Saku Saya');
    }

    public function test_return_home_redirects_to_role_landing_with_flash(): void
    {
        $this->actingAs($this->sales)
            ->get(route('return-home'))
            ->assertRedirect(route('sales-pocketbook.index'))
            ->assertSessionHas('warning', 'Halaman tadi tidak bisa dibuka langsung. Data yang sudah tersimpan aman.');
    }

    public function test_404_for_logged_in_user_via_real_login_shows_neutral_button(): void
    {
        config(['app.debug' => false]);

        $this->post(route('login'), [
            'email' => $this->sales->email,
            'password' => 'password',
        ])->assertRedirect();

        $this->get('/halaman-yang-tidak-ada-wp2391')
            ->assertStatus(404)
            ->assertSee('Kembali ke OASIS')
            ->assertDontSee('>Masuk<', false)
            ->assertDontSee('Oops');
    }

    public function test_json_get_to_post_endpoint_stays_405_json(): void
    {
        $this->actingAs($this->sales)
            ->getJson(route('sales-agendas.evidence.store', $this->agenda))
            ->assertStatus(405)
            ->assertJsonStructure(['message']);
    }

    public function test_405_is_logged_without_sensitive_data(): void
    {
        $capture = new class extends AbstractLogger
        {
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $this->app->instance(HttpErrorLogger::class, new HttpErrorLogger($capture));

        $this->actingAs($this->sales)
            ->withHeaders([
                'Referer' => 'http://localhost/buku-saku-sales?token=rahasia123',
                'User-Agent' => 'Mozilla/5.0 WP239TestAgent',
            ])
            ->getJson(route('sales-agendas.evidence.store', $this->agenda).'?token=rahasia123')
            ->assertStatus(405);

        $record = collect($capture->records)->firstWhere('message', 'http_error_405');
        $this->assertNotNull($record, 'Log 405 tidak tercatat.');

        $encoded = json_encode($record);
        $this->assertStringNotContainsString('rahasia123', $encoded);
        $this->assertStringNotContainsString('token', $encoded);
        $this->assertSame('GET', $record['context']['method']);
        $this->assertSame('/buku-saku-sales/agendas/'.$this->agenda->id.'/evidence', $record['context']['path']);
        $this->assertSame($this->sales->id, $record['context']['user_id']);
        $this->assertSame('sales', $record['context']['role']);
        $this->assertSame('Jepara', $record['context']['branch']);
        $this->assertSame('/buku-saku-sales', $record['context']['referer_path']);
        $this->assertStringContainsString('WP239TestAgent', $record['context']['user_agent']);
    }

    public function test_419_is_logged_and_renders_indonesian_page(): void
    {
        config(['app.debug' => false]);

        $capture = new class extends AbstractLogger
        {
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $this->app->instance(HttpErrorLogger::class, new HttpErrorLogger($capture));

        Route::middleware('web')->get('/__wp239-419', fn () => abort(419));

        $this->actingAs($this->sales)
            ->get('/__wp239-419?password=rahasia123')
            ->assertStatus(419)
            ->assertSee('Sesi Anda habis')
            ->assertSee('Silakan login ulang; isian yang belum tersimpan perlu diisi lagi.')
            ->assertSee('Login ulang')
            ->assertSee('Kembali ke OASIS')
            ->assertDontSee('Oops');

        $record = collect($capture->records)->firstWhere('message', 'http_error_419');
        $this->assertNotNull($record, 'Log 419 tidak tercatat.');
        $this->assertStringNotContainsString('rahasia123', json_encode($record));
        $this->assertSame($this->sales->id, $record['context']['user_id']);
    }

    public function test_404_and_500_pages_are_indonesian_without_technical_detail(): void
    {
        config(['app.debug' => false]);

        Route::middleware('web')->get('/__wp239-500', function (): void {
            throw new \RuntimeException('detail teknis rahasia database');
        });

        $this->actingAs($this->sales)
            ->get('/halaman-yang-tidak-ada-wp239')
            ->assertStatus(404)
            ->assertSee('Halaman tidak ditemukan')
            ->assertSee('Kembali ke OASIS')
            ->assertDontSee('>Masuk<', false)
            ->assertDontSee('Oops');

        $this->actingAs($this->sales)
            ->get('/__wp239-500')
            ->assertStatus(500)
            ->assertSee('Terjadi gangguan')
            ->assertDontSee('detail teknis rahasia database')
            ->assertDontSee('Oops');
    }

    public function test_photo_upload_and_validation_failure_end_with_redirect(): void
    {
        Storage::fake('agenda_evidence');
        Storage::fake('agenda_evidence_archives');

        $this->actingAs($this->sales)
            ->post(route('sales-agendas.evidence.store', $this->agenda), [])
            ->assertRedirect()
            ->assertSessionHasErrors('photo');

        $this->actingAs($this->sales)
            ->post(route('sales-agendas.evidence.store', $this->agenda), [
                'photo' => UploadedFile::fake()->image('bukti.jpg'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($this->sales)
            ->patch(route('sales-agendas.update', $this->agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($this->agenda),
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('activity_result');

        $this->actingAs($this->sales)
            ->patch(route('sales-agendas.update', $this->agenda), [
                'activity_result' => 'Selesai kunjungan',
                'expected_updated_at' => app(OptimisticLockService::class)->token($this->agenda),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    private function user(string $role, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'password' => 'password',
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'branch_id' => $this->branch->id,
            'is_active' => true,
            'account_status' => 'active',
            'password_changed_at' => now(),
        ]);
        $user->branches()->syncWithoutDetaching([$this->branch->id => [
            'membership_role' => 'primary', 'can_view' => true, 'can_edit' => false, 'can_sync' => false, 'can_manage_members' => false,
        ]]);

        return $user;
    }
}
