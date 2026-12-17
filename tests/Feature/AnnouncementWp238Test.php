<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AnnouncementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnnouncementWp238Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
    }

    public function test_only_target_roles_see_the_popup(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $sales = $this->user('sales', 'Sales Solo');
        $manager = $this->user('manager', 'Manager Solo');

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertSee('Saya mengerti')
            ->assertSee($announcement->title);

        $this->actingAs($manager)->get($this->page($manager))
            ->assertOk()
            ->assertDontSee('Saya mengerti')
            ->assertDontSee($announcement->title);
    }

    public function test_inactive_users_are_not_recipients_or_counted(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $this->user('sales', 'Sales Aktif');
        $this->user('sales', 'Sales Nonaktif', active: false);

        $stats = app(AnnouncementService::class)->readStats($announcement);

        $this->assertCount(1, $stats['recipients']);
        $this->assertSame(1, $stats['recipients']->count());
    }

    public function test_acknowledging_marks_read_and_hides_the_popup(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $sales = $this->user('sales', 'Sales Solo');

        $this->actingAs($sales)->postJson(route('announcements.read', $announcement))->assertOk();

        $this->assertDatabaseHas('announcement_reads', [
            'announcement_id' => $announcement->id,
            'user_id' => $sales->id,
            'display_version' => 1,
        ]);

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertDontSee($announcement->title)
            ->assertDontSee('Saya mengerti');
    }

    public function test_two_announcements_are_queued_oldest_first(): void
    {
        $first = $this->sent(['title' => 'Pengumuman Pertama', 'sent_at' => now()->subHour()]);
        $second = $this->sent(['title' => 'Pengumuman Kedua', 'sent_at' => now()]);
        $sales = $this->user('sales', 'Sales Solo');

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertSeeInOrder(['Pengumuman Pertama', 'Pengumuman Kedua']);

        $this->actingAs($sales)->postJson(route('announcements.read', $first))->assertOk();
        $this->actingAs($sales)->postJson(route('announcements.read', $second))->assertOk();
    }

    public function test_save_without_reshow_does_not_reopen_for_previous_readers(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $sales = $this->user('sales', 'Sales Solo');
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);

        $this->actingAs($sales)->postJson(route('announcements.read', $announcement))->assertOk();

        $this->actingAs($superadmin)->put(route('admin.announcements.update', $announcement), [
            'title' => 'Judul diperbarui',
            'body' => 'Isi diperbarui',
            'target_roles' => ['sales'],
            'mode' => 'save',
        ])->assertRedirect();

        $this->assertSame(1, $announcement->fresh()->display_version);

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertDontSee('Judul diperbarui');
    }

    public function test_reshow_reopens_for_users_who_already_read(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $sales = $this->user('sales', 'Sales Solo');
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);

        $this->actingAs($sales)->postJson(route('announcements.read', $announcement))->assertOk();

        $this->actingAs($superadmin)->put(route('admin.announcements.update', $announcement), [
            'title' => 'Judul ditampilkan ulang',
            'body' => 'Isi baru',
            'target_roles' => ['sales'],
            'mode' => 'reshow',
        ])->assertRedirect();

        $this->assertSame(2, $announcement->fresh()->display_version);

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertSee('Judul ditampilkan ulang')
            ->assertSee('Saya mengerti');
    }

    public function test_draft_and_deleted_announcements_are_not_shown(): void
    {
        $draft = $this->announcement(['title' => 'Pengumuman Draf', 'status' => Announcement::STATUS_DRAFT, 'sent_at' => null]);
        $deleted = $this->sent(['title' => 'Pengumuman Dihapus']);
        $deleted->delete();

        $sales = $this->user('sales', 'Sales Solo');

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertDontSee($draft->title)
            ->assertDontSee($deleted->title);
    }

    public function test_read_stats_follow_the_current_display_version(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $sales = $this->user('sales', 'Sales Solo');
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);

        $this->actingAs($sales)->postJson(route('announcements.read', $announcement))->assertOk();
        $this->assertSame(1, app(AnnouncementService::class)->readStats($announcement)['read_count']);

        $this->actingAs($superadmin)->put(route('admin.announcements.update', $announcement), [
            'title' => $announcement->title,
            'body' => $announcement->body,
            'target_roles' => ['sales'],
            'mode' => 'reshow',
        ])->assertRedirect();

        $stats = app(AnnouncementService::class)->readStats($announcement->fresh());
        $this->assertSame(0, $stats['read_count']);
        $this->assertCount(1, $stats['unread']);

        $this->assertDatabaseHas('announcement_reads', [
            'announcement_id' => $announcement->id,
            'user_id' => $sales->id,
            'display_version' => 1,
        ]);
    }

    public function test_non_superadmin_cannot_open_or_change_management_endpoints(): void
    {
        $announcement = $this->sent();
        $manager = $this->user('manager', 'Manager Solo');

        $this->actingAs($manager)->get(route('admin.announcements.index'))->assertForbidden();
        $this->actingAs($manager)->post(route('admin.announcements.store'), [
            'title' => 'Tidak boleh',
            'body' => 'Isi',
            'target_roles' => ['sales'],
            'mode' => 'send',
        ])->assertForbidden();
        $this->actingAs($manager)->put(route('admin.announcements.update', $announcement), [
            'title' => 'Tidak boleh',
            'body' => 'Isi',
            'target_roles' => ['sales'],
            'mode' => 'save',
        ])->assertForbidden();
        $this->actingAs($manager)->delete(route('admin.announcements.destroy', $announcement))->assertForbidden();
    }

    public function test_impersonation_hides_popup_blocks_read_and_blocks_management(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $sales = $this->user('sales', 'Sales Solo');
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);

        $this->actingAs($sales)->withSession([
            'impersonation.original_user_id' => $superadmin->id,
            'impersonation.target_user_id' => $sales->id,
            'impersonation.started_at' => now()->toIso8601String(),
        ])->get($this->page($sales))
            ->assertOk()
            ->assertDontSee('Saya mengerti');

        $this->actingAs($sales)->withSession([
            'impersonation.original_user_id' => $superadmin->id,
            'impersonation.target_user_id' => $sales->id,
            'impersonation.started_at' => now()->toIso8601String(),
        ])->postJson(route('announcements.read', $announcement))->assertForbidden();

        $this->assertDatabaseMissing('announcement_reads', [
            'announcement_id' => $announcement->id,
            'user_id' => $sales->id,
        ]);

        $this->actingAs($superadmin)->withSession([
            'impersonation.original_user_id' => $superadmin->id,
            'impersonation.target_user_id' => $sales->id,
            'impersonation.started_at' => now()->toIso8601String(),
        ])->post(route('admin.announcements.store'), [
            'title' => 'Diblokir',
            'body' => 'Isi',
            'target_roles' => ['sales'],
            'mode' => 'send',
        ])->assertForbidden();
    }

    public function test_read_only_page_escapes_html_and_renders_limited_markup(): void
    {
        $announcement = $this->sent([
            'title' => 'Format aman',
            'body' => "<script>alert('x')</script>\n**Tebal**\n- Satu\n1. Dua",
        ]);
        $sales = $this->user('sales', 'Sales Solo');

        $response = $this->actingAs($sales)->get(route('announcements.show', $announcement))->assertOk();

        $response->assertDontSee("<script>alert('x')</script>", false)
            ->assertSee('&lt;script&gt;', false)
            ->assertSee('<strong>Tebal</strong>', false)
            ->assertSee('<ul>', false)
            ->assertSee('<ol>', false);

        $this->assertDatabaseHas('announcement_reads', [
            'announcement_id' => $announcement->id,
            'user_id' => $sales->id,
            'display_version' => 1,
        ]);
    }

    public function test_opening_the_notification_url_marks_the_announcement_read(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $sales = $this->user('sales', 'Sales Solo');

        $this->actingAs($sales)->get(route('announcements.show', $announcement))->assertOk();

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertDontSee('Saya mengerti');
    }

    public function test_management_page_shows_read_progress_for_superadmin(): void
    {
        $announcement = $this->sent(['target_roles' => ['sales']]);
        $this->user('sales', 'Sales Satu');
        $this->user('sales', 'Sales Dua');
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);

        $this->actingAs($superadmin)->get(route('admin.announcements.index', ['pilih' => $announcement->id]))
            ->assertOk()
            ->assertSee('Terkirim / 0/2 sudah membaca')
            ->assertSee('Sudah dibaca (0/2)');
    }

    public function test_sending_creates_bell_notification_without_duplicates_on_reshow(): void
    {
        $sales = $this->user('sales', 'Sales Solo');
        $manager = $this->user('manager', 'Manager Solo');
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);
        $announcement = $this->sent(['target_roles' => ['sales']]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $sales->id,
            'type' => 'announcement',
            'related_type' => 'announcement',
            'related_id' => $announcement->id,
        ]);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $manager->id,
            'type' => 'announcement',
            'related_id' => $announcement->id,
        ]);

        $this->actingAs($superadmin)->put(route('admin.announcements.update', $announcement), [
            'title' => 'Judul baru',
            'body' => 'Isi baru',
            'target_roles' => ['sales'],
            'mode' => 'reshow',
        ])->assertRedirect();

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $sales->id)
            ->where('type', 'announcement')
            ->where('related_id', $announcement->id)
            ->count());
    }

    public function test_bell_notification_for_announcement_is_visible_to_sales(): void
    {
        $sales = $this->user('sales', 'Sales Solo');
        $announcement = $this->sent(['target_roles' => ['sales']]);

        $this->actingAs($sales)->getJson(route('notifications.index'))
            ->assertOk()
            ->assertJsonFragment(['title' => 'Pengumuman: '.$announcement->title]);
    }

    public function test_target_role_without_active_users_still_sends_but_reaches_nobody(): void
    {
        $announcement = $this->sent(['target_roles' => ['supervisor']]);
        $sales = $this->user('sales', 'Sales Solo');

        $this->actingAs($sales)->get($this->page($sales))
            ->assertOk()
            ->assertDontSee($announcement->title);
    }

    public function test_staff_admin_cabang_receives_admin_target_with_counts_and_stats(): void
    {
        $staff = $this->user('staff', 'Admin Staff', staffType: 'admin_cabang');
        $announcement = $this->sent(['target_roles' => ['admin']]);
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);

        $this->actingAs($staff)->get($this->page($staff))
            ->assertOk()
            ->assertSee($announcement->title)
            ->assertSee('Saya mengerti');

        $this->assertSame(1, app(AnnouncementService::class)->activeUserCountByRole()['admin']);
        $this->assertSame(1, app(AnnouncementService::class)->readStats($announcement)['recipients']->count());

        $this->actingAs($superadmin)->get(route('admin.announcements.index', ['pilih' => $announcement->id]))
            ->assertOk()
            ->assertSee('Admin cabang (1)')
            ->assertSee('Terkirim / 0/1 sudah membaca');

        $this->actingAs($staff)->postJson(route('announcements.read', $announcement))->assertOk();
        $this->assertSame(1, app(AnnouncementService::class)->readStats($announcement)['read_count']);
    }

    public function test_staff_with_other_staff_type_does_not_receive_admin_target(): void
    {
        $staffSales = $this->user('staff', 'Staff Sales', staffType: 'sales');
        $staffMarketing = $this->user('staff', 'Staff Marketing', staffType: 'marketing');
        $staffUmum = $this->user('staff', 'Staff Umum', staffType: 'umum');
        $announcement = $this->sent(['target_roles' => ['admin']]);

        foreach ([$staffSales, $staffMarketing, $staffUmum] as $staff) {
            $this->actingAs($staff)->get($this->page($staff))
                ->assertOk()
                ->assertDontSee($announcement->title);
        }

        $this->assertSame(0, app(AnnouncementService::class)->activeUserCountByRole()['admin'] ?? 0);
    }

    public function test_format_toolbar_uses_indonesian_labels(): void
    {
        $superadmin = $this->user('superadmin', 'Super Admin', branch: null);

        $this->actingAs($superadmin)->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertSee('aria-label="Tebal"', false)
            ->assertSee('aria-label="Daftar"', false)
            ->assertSee('aria-label="Nomor"', false)
            ->assertSee('title="Tebal"', false)
            ->assertSee('title="Daftar"', false)
            ->assertSee('title="Nomor"', false);
    }

    private function page(User $user): string
    {
        return $user->isSales() ? route('sales-pocketbook.index') : route('dashboard');
    }

    private function sent(array $overrides = []): Announcement
    {
        return tap($this->announcement($overrides), function (Announcement $announcement): void {
            app(AnnouncementService::class)->send($announcement, $this->user('superadmin', 'Super Admin', branch: null));
        });
    }

    private function announcement(array $overrides = []): Announcement
    {
        return Announcement::query()->create([
            'title' => $overrides['title'] ?? 'Pengumuman Ujian',
            'body' => $overrides['body'] ?? 'Isi pengumuman ujian.',
            'target_roles' => $overrides['target_roles'] ?? ['sales'],
            'status' => $overrides['status'] ?? Announcement::STATUS_SENT,
            'sent_at' => $overrides['sent_at'] ?? now(),
            'display_version' => 1,
        ]);
    }

    private function user(string $role, string $name, ?Branch $branch = null, bool $active = true, ?string $staffType = null): User
    {
        return User::factory()->create([
            'name' => $name,
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'branch_id' => ($branch ?? $this->branch)?->id,
            'staff_type' => $staffType,
            'is_active' => $active,
            'account_status' => $active ? 'active' : 'inactive',
            'password_changed_at' => now(),
        ]);
    }
}
