<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\Holiday;
use App\Models\LocationPoint;
use App\Models\Role;
use App\Models\SalesAttendance;
use App\Models\SalesAttendanceLeave;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\NavigationService;
use App\Services\OrganizationGraphService;
use App\Services\SalesAttendanceService;
use App\Support\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SalesAttendanceRecapTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_wp260_catalog_maps_recap_permission_only_to_approved_roles(): void
    {
        $slug = 'sales_attendance.view_recap';

        $this->assertContains($slug, collect(PermissionCatalog::permissions())->pluck('slug')->all());
        foreach (['admin', 'sales_coordinator', 'supervisor', 'branch_manager', 'pusat'] as $role) {
            $this->assertContains($slug, PermissionCatalog::rolePermissions()[$role] ?? [], $role);
        }
        foreach (['sales', 'manager', 'ass_manager', 'staff', 'sas', 'sam'] as $role) {
            $this->assertNotContains($slug, PermissionCatalog::rolePermissions()[$role] ?? [], $role);
        }
    }

    public function test_wp260_coordinator_sees_only_current_team_with_summary_and_photos(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        Storage::fake('agenda_evidence');
        Storage::disk('agenda_evidence')->put('attendance/team-in.webp', 'photo');
        Storage::disk('agenda_evidence')->put('attendance/team-out.webp', 'photo');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $coordinator = $this->user('sales_coordinator', $branch);
        $lateSales = $this->ojtSales($branch, 'Sales Tepat Tim');
        $absentSales = $this->ojtSales($branch, 'Sales Belum Tim');
        $otherCoordinator = $this->user('sales_coordinator', $branch);
        $otherSales = $this->ojtSales($branch, 'Sales Tim Lain');
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $lateSales->id]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $absentSales->id]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $otherCoordinator->id, 'sales_user_id' => $otherSales->id]);
        $attendance = $this->attendance($lateSales, '2026-12-28', [
            'check_in_photo_path' => 'attendance/team-in.webp',
            'check_out_at' => '2026-12-28 17:00:00',
            'check_out_status' => 'tepat_waktu',
            'check_out_location_name' => 'Kantor',
            'check_out_distance_meter' => 90,
            'check_out_accuracy_meter' => 6,
            'check_out_photo_path' => 'attendance/team-out.webp',
        ]);
        $otherAttendance = $this->attendance($otherSales, '2026-12-28');

        $response = $this->actingAs($coordinator)->get(route('sales-attendance-recap.index'))
            ->assertOk()
            ->assertSeeText('Sales Tepat Tim')
            ->assertSeeText('Sales Belum Tim')
            ->assertSeeText('Terlambat')
            ->assertSeeText('Belum absen')
            ->assertDontSeeText('Sales Tim Lain')
            ->assertSee('href="'.e(route('sales-attendance-recap.photo', [$attendance, 'check_in'])).'"', false);
        $this->assertSame(['checked_in' => 1, 'late' => 1, 'not_yet' => 1, 'izin' => 0, 'sakit' => 0, 'pending' => 0], $response->viewData('summary'));

        $this->get(route('sales-attendance-recap.photo', [$attendance, 'check_in']))->assertOk();
        $this->get(route('sales-attendance-recap.photo', [$attendance, 'check_out']))->assertOk();
        $this->get(route('sales-attendance-recap.photo', [$otherAttendance, 'check_in']))->assertForbidden();
    }

    public function test_wp260_migration_backfills_existing_attendances_from_their_own_users(): void
    {
        $migration = require database_path('migrations/2026_12_30_114251_add_branch_id_to_sales_attendances_table.php');
        $migration->down();
        $branch = $this->branch();
        $sales = $this->ojtSales($branch, 'Sales Lama');
        $unassigned = $this->user('sales', $branch, ['branch_id' => null]);
        $legacy = SalesAttendance::create(['user_id' => $sales->id, 'attendance_date' => '2026-12-28']);
        $unknown = SalesAttendance::create(['user_id' => $unassigned->id, 'attendance_date' => '2026-12-28']);

        $migration->up();
        $sales->update(['branch_id' => $this->branch()->id]);

        $this->assertSame($branch->id, $legacy->fresh()->branch_id);
        $this->assertNull($unknown->fresh()->branch_id);
    }

    public function test_wp260_transfer_keeps_recap_calendar_and_photos_in_the_check_in_branch(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        Storage::fake('agenda_evidence')->put('attendance/default-in.webp', 'photo');
        $old = $this->branch();
        $old->update(['name' => 'Kantor Asal']);
        $new = $this->branch();
        $this->enableFlag([$old->id, $new->id]);
        Holiday::create(['date' => '2026-12-28', 'name' => 'Libur Asal', 'branch_id' => $old->id]);
        $sales = $this->ojtSales($old, 'Sales Mutasi');
        $attendance = $this->attendance($sales, '2026-12-28');
        $this->travelTo('2026-12-29 09:00:00');
        $sales->update(['branch_id' => $new->id]);
        $recap = route('sales-attendance-recap.index', ['date' => '2026-12-28']);
        $photo = route('sales-attendance-recap.photo', [$attendance, 'check_in']);

        $this->actingAs($this->user('branch_manager', $old))->get($recap)
            ->assertSeeText('Sales Mutasi')->assertSeeText('Kantor Asal')->assertSeeText('Absen tambahan')
            ->assertViewHas('summary', ['checked_in' => 1, 'late' => 0, 'not_yet' => 0, 'izin' => 0, 'sakit' => 0, 'pending' => 0]);
        $this->get($photo)->assertOk();
        $this->actingAs($this->user('branch_manager', $new))->get($recap)
            ->assertOk()->assertDontSeeText('Sales Mutasi')->assertViewHas('rows', []);
        $this->get($photo)->assertForbidden();
        $this->get(route('sales-attendance-recap.index'))->assertSeeText('Sales Mutasi')->assertSeeText('Belum absen');

        $this->actingAs($this->user('pusat', $new))->get(route('sales-attendance-recap.index', ['date' => '2026-12-28', 'branch_id' => $old->id]))
            ->assertSeeText('Sales Mutasi')->assertSee('<td>Kantor Asal</td>', false);
        $this->enableFlag([$new->id]);
        $this->get($recap)->assertOk()->assertViewHas('rows', []);
        $this->get($photo)->assertForbidden();
    }

    public function test_wp260_coordinator_needs_both_current_team_and_access_to_the_record_branch(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        Storage::fake('agenda_evidence')->put('attendance/default-in.webp', 'photo');
        $old = $this->branch();
        $new = $this->branch();
        $this->enableFlag([$old->id, $new->id]);
        $sales = $this->ojtSales($old, 'Sales Dua Cabang');
        $attendance = $this->attendance($sales, '2026-12-28');
        $sales->update(['branch_id' => $new->id]);
        $coordinator = $this->user('sales_coordinator', $new);
        $membership = SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $recap = route('sales-attendance-recap.index');
        $photo = route('sales-attendance-recap.photo', [$attendance, 'check_in']);

        $this->actingAs($coordinator)->get($recap)->assertOk()->assertViewHas('rows', []);
        $this->get($photo)->assertForbidden();
        $coordinator->branches()->attach($old->id, ['is_current' => true, 'can_view' => true]);
        $this->actingAs($coordinator->fresh())->get(route('sales-attendance-recap.index', ['branch_id' => $old->id]))
            ->assertSeeText('Sales Dua Cabang');
        $this->get($photo)->assertOk();
        $this->enableFlag([$new->id]);
        $this->get($recap)->assertOk()->assertViewHas('rows', []);
        $this->get($photo)->assertForbidden();
        $this->enableFlag([$old->id, $new->id]);
        $coordinator->branches()->updateExistingPivot($new->id, ['is_current' => false]);
        $this->actingAs($coordinator->fresh())->get($recap)->assertOk()->assertSeeText('Sales Dua Cabang');
        $this->get($photo)->assertOk();
        $membership->update(['is_active' => false]);
        $this->get($photo)->assertForbidden();
    }

    public function test_wp260_same_day_transfer_keeps_the_check_in_calendar_until_checkout(): void
    {
        $this->travelTo('2026-12-28 17:30:00');
        Storage::fake('agenda_evidence');
        $old = $this->branch();
        $new = $this->branch();
        $this->enableFlag([$old->id, $new->id]);
        Holiday::create(['date' => '2026-12-28', 'name' => 'Libur Tujuan', 'branch_id' => $new->id]);
        $sales = $this->ojtSales($old, 'Sales Pindah Siang');
        $attendance = $this->attendance($sales, '2026-12-28');
        $sales->update(['branch_id' => $new->id]);
        $point = LocationPoint::create(['name' => 'Kantor Baru', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $point->branches()->attach($new);
        $service = app(SalesAttendanceService::class);

        $result = $service->checkOut($sales, $attendance, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 5], UploadedFile::fake()->image('foto.jpg'));

        $this->assertSame($old->id, $result->branch_id);
        $this->assertNotNull($result->check_out_status);
        $this->assertFalse($service->state($sales, CarbonImmutable::now())['is_free_day']);
        $this->assertFalse($service->todayCardState($sales)['is_free_day']);
    }

    public function test_wp260_unknown_record_branch_never_falls_back_to_the_current_branch(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $attendance = $this->attendance($this->ojtSales($branch, 'Sales Tanpa Cabang'), '2026-12-28', ['branch_id' => null]);

        $this->actingAs($this->user('pusat', $branch))->get(route('sales-attendance-recap.index'))->assertOk()->assertViewHas('rows', []);
        $this->get(route('sales-attendance-recap.photo', [$attendance, 'check_in']))->assertForbidden();
    }

    public function test_wp260_supervisor_and_branch_manager_see_whole_branch_not_other_branches(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        Storage::fake('agenda_evidence');
        Storage::disk('agenda_evidence')->put('attendance/own-in.webp', 'photo');
        $branchA = $this->branch();
        $branchB = $this->branch();
        $this->enableFlag([$branchA->id, $branchB->id]);
        $supervisor = $this->user('supervisor', $branchA);
        $branchManager = $this->user('branch_manager', $branchA);
        $salesA = $this->ojtSales($branchA, 'Sales Cabang A');
        $salesB = $this->ojtSales($branchB, 'Sales Cabang B');
        $attendanceA = $this->attendance($salesA, '2026-12-28', ['check_in_photo_path' => 'attendance/own-in.webp']);
        $attendanceB = $this->attendance($salesB, '2026-12-28');

        $this->actingAs($supervisor)->get(route('sales-attendance-recap.index'))
            ->assertOk()
            ->assertSeeText('Sales Cabang A')
            ->assertDontSeeText('Sales Cabang B');
        $this->actingAs($branchManager)->get(route('sales-attendance-recap.index'))
            ->assertOk()
            ->assertSeeText('Sales Cabang A')
            ->assertDontSeeText('Sales Cabang B');
        $this->actingAs($supervisor)->get(route('sales-attendance-recap.index', ['branch_id' => $branchB->id]))
            ->assertForbidden();
        $this->get(route('sales-attendance-recap.photo', [$attendanceA, 'check_in']))->assertOk();
        $this->get(route('sales-attendance-recap.photo', [$attendanceB, 'check_in']))->assertForbidden();
    }

    public function test_wp260_admin_cabang_profiles_see_branch_but_other_staff_types_and_managers_are_denied(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $sales = $this->ojtSales($branch, 'Sales Cabang Admin');
        $attendance = $this->attendance($sales, '2026-12-28');

        foreach ([
            $this->user('admin', $branch),
            $this->user('staff', $branch, ['staff_type' => 'admin_cabang']),
            $this->user('pusat', $branch),
            $this->user('superadmin', $branch, ['role_id' => Role::firstOrCreate(['slug' => 'superadmin'], ['name' => 'Superadmin', 'is_superadmin' => true])->id]),
        ] as $allowed) {
            $this->actingAs($allowed)->get(route('sales-attendance-recap.index'))
                ->assertOk()
                ->assertSeeText('Sales Cabang Admin');
        }

        foreach ([
            $this->user('staff', $branch, ['staff_type' => 'umum']),
            $this->user('staff', $branch, ['staff_type' => 'sales']),
            $this->user('staff', $branch, ['staff_type' => 'marketing']),
            $this->user('manager', $branch),
            $this->user('ass_manager', $branch),
            $this->user('sas', $branch),
            $this->user('sam', $branch),
        ] as $denied) {
            $this->actingAs($denied)->get(route('sales-attendance-recap.index'))->assertForbidden();
            $this->get(route('sales-attendance-recap.photo', [$attendance, 'check_in']))->assertForbidden();
        }

        $supplemental = $this->user('staff', $branch, ['staff_type' => 'umum']);
        $supplemental->roles()->attach(Role::query()->where('slug', 'supervisor')->value('id'));
        $supplemental->roles()->attach(Role::query()->where('slug', 'pusat')->value('id'));
        $this->actingAs($supplemental)->get(route('sales-attendance-recap.index'))->assertForbidden();
        $this->get(route('sales-attendance-recap.photo', [$attendance, 'check_in']))->assertForbidden();
    }

    public function test_wp260_flag_off_branch_is_unavailable_and_excluded_for_pusat(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branchOn = $this->branch();
        $branchOff = $this->branch();
        $this->enableFlag([$branchOn->id]);
        $supervisorOff = $this->user('supervisor', $branchOff);
        $pusat = $this->user('pusat', $branchOn);
        $salesOn = $this->ojtSales($branchOn, 'Sales Flag Nyala');
        $salesOff = $this->ojtSales($branchOff, 'Sales Flag Mati');
        $this->attendance($salesOn, '2026-12-28');
        $attendanceOff = $this->attendance($salesOff, '2026-12-28');

        $this->actingAs($supervisorOff)->get(route('sales-attendance-recap.index'))->assertForbidden();
        $this->actingAs($pusat)->get(route('sales-attendance-recap.index'))
            ->assertOk()
            ->assertSeeText('Sales Flag Nyala')
            ->assertDontSeeText('Sales Flag Mati');
        $this->actingAs($pusat)->get(route('sales-attendance-recap.index', ['branch_id' => $branchOff->id]))
            ->assertForbidden();
        $this->actingAs($pusat)->get(route('sales-attendance-recap.photo', [$attendanceOff, 'check_in']))
            ->assertForbidden();
    }

    public function test_wp260_free_day_only_shows_attended_rows_and_former_ojt_history_stays_visible(): void
    {
        $this->travelTo('2026-12-27 10:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $supervisor = $this->user('supervisor', $branch);
        $attended = $this->ojtSales($branch, 'Sales Hadir Minggu');
        $absent = $this->ojtSales($branch, 'Sales Tidak Hadir Minggu');
        $former = $this->ojtSales($branch, 'Sales Mantan OJT');
        $this->attendance($attended, '2026-12-27', ['check_in_status' => null]);
        $this->attendance($former, '2026-12-27', ['check_in_status' => null]);
        $former->update(['sales_category' => SalesCategory::Inhouse->value]);

        $response = $this->actingAs($supervisor)->get(route('sales-attendance-recap.index'))
            ->assertOk()
            ->assertSeeText('Sales Hadir Minggu')
            ->assertSeeText('Sales Mantan OJT')
            ->assertSeeText('Absen tambahan')
            ->assertDontSeeText('Sales Tidak Hadir Minggu');
        $this->assertSame(0, $response->viewData('summary')['not_yet'] ?? null);

        $this->travelTo('2026-12-28 09:00:00');
        $this->attendance($former, '2026-12-28');
        $this->actingAs($supervisor)->get(route('sales-attendance-recap.index', ['date' => '2026-12-28']))
            ->assertOk()
            ->assertSeeText('Sales Mantan OJT');
    }

    public function test_wp260_branch_specific_holiday_only_affects_that_branch_for_pusat(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branchA = $this->branch();
        $branchB = $this->branch();
        $this->enableFlag([$branchA->id, $branchB->id]);
        Holiday::create(['date' => '2026-12-28', 'name' => 'Libur Cabang A', 'branch_id' => $branchA->id]);
        $pusat = $this->user('pusat', $branchA);
        $salesA = $this->ojtSales($branchA, 'Sales A Hadir Libur');
        $this->ojtSales($branchA, 'Sales A Absen Libur');
        $this->ojtSales($branchB, 'Sales B Belum Regular');

        $this->attendance($salesA, '2026-12-28', ['check_in_status' => null]);

        $response = $this->actingAs($pusat)->get(route('sales-attendance-recap.index'))
            ->assertOk()
            ->assertSeeText('Sales A Hadir Libur')
            ->assertSeeText('Absen tambahan')
            ->assertDontSeeText('Sales A Absen Libur')
            ->assertSeeText('Sales B Belum Regular');
        $this->assertSame(['checked_in' => 1, 'late' => 0, 'not_yet' => 1, 'izin' => 0, 'sakit' => 0, 'pending' => 0], $response->viewData('summary'));
    }

    public function test_wp260_supervisor_workspace_branch_assignment_expands_visible_branches(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branchA = $this->branch();
        $branchB = $this->branch();
        $this->enableFlag([$branchA->id, $branchB->id]);
        $supervisor = $this->user('supervisor', $branchA);
        $supervisor->branches()->attach($branchB->id, ['is_current' => true, 'can_view' => true]);
        $salesB = $this->ojtSales($branchB, 'Sales Cabang Tugas');
        $this->attendance($salesB, '2026-12-28');

        $this->actingAs($supervisor)->get(route('sales-attendance-recap.index'))
            ->assertOk()
            ->assertSeeText('Sales Cabang Tugas');
        $this->actingAs($supervisor)->get(route('sales-attendance-recap.index', ['branch_id' => $branchB->id]))
            ->assertOk()
            ->assertSeeText('Sales Cabang Tugas');
    }

    public function test_wp260_coordinator_without_current_workspace_cannot_use_team_to_access_recap_or_photo(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $coordinator = $this->user('sales_coordinator', $branch);
        $coordinator->branches()->updateExistingPivot($branch->id, ['is_current' => false, 'can_view' => true]);
        $sales = $this->ojtSales($branch, 'Sales Cabang Lama');
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $attendance = $this->attendance($sales, '2026-12-28');

        $this->actingAs($coordinator)->get(route('sales-attendance-recap.index'))->assertForbidden();
        $this->get(route('sales-attendance-recap.photo', [$attendance, 'check_in']))->assertForbidden();
    }

    public function test_wp260_graph_branch_uses_the_same_current_team_for_rows_and_photos(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        Storage::fake('agenda_evidence')->put('attendance/default-in.webp', 'photo');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        config([
            'app.env' => 'local',
            'organization.graph_mode' => 'graph',
            'organization.graph_branch_ids' => [$branch->id],
            'organization.graph_user_ids' => '',
        ]);
        $coordinator = $this->user('sales_coordinator', $branch);
        $legacy = $this->ojtSales($branch, 'Sales Legacy');
        $graph = $this->ojtSales($branch, 'Sales Graf');
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $legacy->id]);
        app(OrganizationGraphService::class)->assignSalesTeamMember($graph, $coordinator);
        $allowed = $this->attendance($graph, '2026-12-28');
        $denied = $this->attendance($legacy, '2026-12-28');

        $this->actingAs($coordinator)->get(route('sales-attendance-recap.index'))
            ->assertOk()->assertSeeText('Sales Graf')->assertDontSeeText('Sales Legacy');
        $this->get(route('sales-attendance-recap.photo', [$allowed, 'check_in']))->assertOk();
        $this->get(route('sales-attendance-recap.photo', [$denied, 'check_in']))->assertForbidden();
    }

    public function test_wp260_coordinator_past_date_uses_current_team_only(): void
    {
        $this->travelTo('2026-12-29 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $coordinator = $this->user('sales_coordinator', $branch);
        $supervisor = $this->user('supervisor', $branch);
        $this->travelTo('2026-12-28 23:59:00');
        $currentSales = $this->ojtSales($branch, 'Sales Tim Sekarang');
        $formerSales = $this->ojtSales($branch, 'Sales Sudah Keluar Tim');
        $this->travelTo('2026-12-29 09:00:00');
        $newSales = $this->ojtSales($branch, 'Sales Baru Terdaftar');
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $newSales->id]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $currentSales->id]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $formerSales->id,
            'is_active' => false,
            'started_at' => '2026-12-01',
            'ended_at' => '2026-12-27',
        ]);
        $this->attendance($formerSales, '2026-12-28');

        $this->actingAs($coordinator)->get(route('sales-attendance-recap.index', ['date' => '2026-12-28']))
            ->assertOk()
            ->assertSeeText('Sales Tim Sekarang')
            ->assertDontSeeText('Sales Sudah Keluar Tim')
            ->assertDontSeeText('Sales Baru Terdaftar');
        $this->actingAs($supervisor)->get(route('sales-attendance-recap.index', ['date' => '2026-12-28']))
            ->assertOk()
            ->assertSeeText('Sales Sudah Keluar Tim')
            ->assertDontSeeText('Sales Baru Terdaftar');
    }

    public function test_wp260_filters_by_name_and_date(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $supervisor = $this->user('supervisor', $branch);
        $alpha = $this->ojtSales($branch, 'Alpha Sales');
        $beta = $this->ojtSales($branch, 'Beta Sales');
        $this->attendance($alpha, '2026-12-28');
        $this->attendance($beta, '2026-12-28');
        $this->attendance($alpha, '2026-12-27', ['check_in_status' => null]);

        $response = $this->actingAs($supervisor)->get(route('sales-attendance-recap.index', ['q' => 'Alpha']))
            ->assertOk()
            ->assertSeeText('Alpha Sales')
            ->assertDontSeeText('Beta Sales');
        $this->assertSame(['checked_in' => 1, 'late' => 1, 'not_yet' => 0, 'izin' => 0, 'sakit' => 0, 'pending' => 0], $response->viewData('summary'));
        $this->actingAs($supervisor)->get(route('sales-attendance-recap.index', ['date' => '2026-12-27']))
            ->assertOk()
            ->assertSeeText('Absen tambahan');
    }

    public function test_wp260_sales_role_is_denied_recap_but_keeps_own_attendance_page(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $sales = $this->ojtSales($branch, 'Sales Sendiri');
        $attendance = $this->attendance($sales, '2026-12-28');

        $this->actingAs($sales)->get(route('sales-attendance-recap.index'))->assertForbidden();
        $this->get(route('sales-attendance-recap.photo', [$attendance, 'check_in']))->assertForbidden();
        $this->actingAs($sales)->get(route('sales-attendance.index'))->assertOk();
    }

    public function test_wp260_navigation_and_buku_saku_link_follow_access(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $coordinator = $this->user('sales_coordinator', $branch);
        $teamSales = $this->ojtSales($branch, 'Sales Tim Navigasi');
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $teamSales->id]);
        $staffUmum = $this->user('staff', $branch, ['staff_type' => 'umum']);

        $this->assertContains('Rekap Absensi OJT', $this->navigationLabels($coordinator));
        $this->assertNotContains('Rekap Absensi OJT', $this->navigationLabels($staffUmum));

        $this->actingAs($coordinator);
        $html = view('crm.sales-pocketbook.partials.attendance-recap-link')->render();
        $this->assertStringContainsString('Rekap Absensi OJT', $html);
        $this->assertStringContainsString(route('sales-attendance-recap.index'), $html);

        $this->actingAs($staffUmum);
        $html = view('crm.sales-pocketbook.partials.attendance-recap-link')->render();
        $this->assertStringNotContainsString('Rekap Absensi OJT', $html);

        $this->enableFlag([]);
        $this->actingAs($coordinator);
        $html = view('crm.sales-pocketbook.partials.attendance-recap-link')->render();
        $this->assertStringNotContainsString('Rekap Absensi OJT', $html);
    }

    public function test_wp262_recap_counts_only_team_leave_without_private_details(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $coordinator = $this->user('sales_coordinator', $branch);
        foreach (['Alpha' => 'approved', 'Beta' => 'approved', 'Delta' => 'pending', 'Gamma' => 'cancelled', 'Omega' => 'rejected'] as $name => $status) {
            $sales = $this->ojtSales($branch, $name);
            SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
            $this->leave($sales, $status, $name === 'Beta' ? 'sakit' : 'izin');
        }
        $this->leave($this->ojtSales($branch, 'Tim lain'), 'approved');

        $response = $this->actingAs($coordinator)->get(route('sales-attendance-recap.index'))
            ->assertSeeTextInOrder(['Alpha', 'Izin', 'Beta', 'Sakit', 'Delta', 'Menunggu persetujuan', 'Gamma', 'Belum absen', 'Omega', 'Belum absen'])
            ->assertDontSeeText('Tim lain')->assertDontSee('alasan privat')->assertDontSee('bukti-privat.jpg')
            ->assertViewHas('summary', ['checked_in' => 0, 'late' => 0, 'not_yet' => 2, 'izin' => 1, 'sakit' => 1, 'pending' => 1]);
        $this->assertCount(5, $response->viewData('rows'));
        $this->assertStringNotContainsString('privat', serialize($response->viewData('rows')));
    }

    public function test_wp262_transfer_hides_leave_in_destination_and_actual_check_in_wins_across_filters(): void
    {
        $this->travelTo('2026-12-28 09:00:00');
        $origin = $this->branch();
        $destination = $this->branch();
        $this->enableFlag([$origin->id, $destination->id]);
        $sales = $this->ojtSales($origin, 'Sales Mutasi');
        $this->leave($sales, 'pending');
        $sales->update(['branch_id' => $destination->id]);
        $all = route('sales-attendance-recap.index');
        $atOrigin = route('sales-attendance-recap.index', ['branch_id' => $origin->id]);
        $atDestination = route('sales-attendance-recap.index', ['branch_id' => $destination->id]);

        $this->actingAs($this->user('pusat', $destination))->get($atOrigin)
            ->assertSeeTextInOrder(['Sales Mutasi', 'Menunggu persetujuan']);
        $this->get($atDestination)->assertViewHas('rows', []);
        $this->enableFlag([$destination->id]);
        $this->get($all)->assertViewHas('rows', []);
        $this->get($atOrigin)->assertForbidden();

        $this->enableFlag([$origin->id, $destination->id]);
        $this->attendance($sales, '2026-12-28');
        $this->get($atOrigin)->assertViewHas('rows', []);
        $this->get($atDestination)->assertSeeTextInOrder(['Sales Mutasi', '08:05']);
        $this->get($all)->assertViewHas('summary', ['checked_in' => 1, 'late' => 1, 'not_yet' => 0, 'izin' => 0, 'sakit' => 0, 'pending' => 0]);
        $this->get(route('sales-attendance-recap.index', ['date' => '2026-12-29']))
            ->assertSeeTextInOrder(['Sales Mutasi', 'Menunggu persetujuan']);
    }

    public function test_wp262_br08_br09_leave_follows_current_calendar_of_request_branch(): void
    {
        $this->travelTo('2026-12-25 09:00:00');
        $origin = $this->branch();
        $destination = $this->branch();
        $this->enableFlag([$origin->id, $destination->id]);
        $sales = $this->ojtSales($origin, 'Sales Kalender');
        $this->leave($sales, 'approved', 'sakit');
        $sales->update(['branch_id' => $destination->id]);
        Holiday::create(['date' => '2026-12-25', 'name' => 'Libur tujuan', 'branch_id' => $destination->id]);
        Holiday::create(['date' => '2026-12-29', 'name' => 'Libur nasional']);
        $monday = route('sales-attendance-recap.index', ['date' => '2026-12-28']);

        $this->actingAs($this->user('branch_manager', $origin))->get(route('sales-attendance-recap.index'))
            ->assertSeeTextInOrder(['Sales Kalender', 'Sakit']);
        foreach (['2026-12-26', '2026-12-27', '2026-12-29'] as $date) {
            $this->get(route('sales-attendance-recap.index', ['date' => $date]))->assertViewHas('rows', []);
        }
        $this->get($monday)->assertSeeTextInOrder(['Sales Kalender', 'Sakit']);
        Holiday::create(['date' => '2026-12-28', 'name' => 'Libur asal', 'branch_id' => $origin->id]);
        $this->get($monday)->assertViewHas('rows', []);
    }

    public function test_wp262_recap_links_only_reviewers_to_the_approval_queue(): void
    {
        $branch = $this->branch();
        $this->enableFlag([$branch->id]);
        $recap = route('sales-attendance-recap.index');
        $queue = route('sales-attendance-approvals.index');

        $this->actingAs($this->user('branch_manager', $branch))->get($recap)->assertSee($queue);
        $this->actingAs($this->user('superadmin', $branch))->get($recap)->assertSee($queue);
        $this->actingAs($this->user('pusat', $branch))->get($recap)->assertOk()->assertDontSee($queue);
    }

    private function leave(User $sales, string $status, string $type = 'izin'): void
    {
        SalesAttendanceLeave::create([
            'user_id' => $sales->id,
            'branch_id' => $sales->branch_id,
            'type' => $type,
            'status' => $status,
            'start_date' => '2026-12-25',
            'end_date' => '2026-12-29',
            'reason' => 'alasan privat',
            'photo_path' => 'bukti-privat.jpg',
        ]);
    }

    /** @return list<string> */
    private function navigationLabels(User $user): array
    {
        return collect(app(NavigationService::class)->forUser($user))
            ->flatMap(fn (array $group): array => $group['children'])
            ->pluck('label')
            ->all();
    }

    private function branch(): Branch
    {
        return Branch::create(['code' => fake()->unique()->bothify('RC###'), 'name' => 'Cabang Rekap', 'is_active' => true]);
    }

    /** @param  list<int>  $branchIds */
    private function enableFlag(array $branchIds): void
    {
        AppSetting::updateOrCreate(
            ['key' => 'sales_attendance_ojt'],
            ['value' => ['mode' => 'branches', 'branch_ids' => $branchIds], 'group' => 'feature_flags'],
        );
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
    }

    private function user(string $roleSlug, Branch $branch, array $overrides = []): User
    {
        $role = Role::firstOrCreate(['slug' => $roleSlug], ['name' => ucfirst(str_replace('_', ' ', $roleSlug))]);

        return User::factory()->create(array_merge([
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'account_status' => AccountStatus::Active->value,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
            'must_change_password' => false,
            'is_active' => true,
        ], $overrides));
    }

    private function ojtSales(Branch $branch, string $name): User
    {
        return $this->user('sales', $branch, [
            'name' => $name,
            'sales_category' => SalesCategory::Ojt->value,
        ]);
    }

    private function attendance(User $sales, string $date, array $overrides = []): SalesAttendance
    {
        return SalesAttendance::create(array_merge([
            'user_id' => $sales->id,
            'branch_id' => $sales->branch_id,
            'attendance_date' => $date,
            'check_in_at' => "{$date} 08:05:00",
            'check_in_latitude' => 0,
            'check_in_longitude' => 0,
            'check_in_accuracy_meter' => 5,
            'check_in_distance_meter' => 120,
            'check_in_status' => 'terlambat',
            'check_in_photo_path' => 'attendance/default-in.webp',
            'check_in_location_name' => 'Kantor',
            'check_in_radius_meter' => 150,
        ], $overrides));
    }
}
