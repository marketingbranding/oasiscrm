<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\LocationPoint;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationPointManagementTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $roleSlug): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            'password_changed_at' => now(),
            'account_status' => 'active',
            'is_active' => true,
        ]);
    }

    public function test_wp255_only_superadmin_can_open_location_point_settings(): void
    {
        foreach (['sales', 'manager', 'pusat'] as $roleSlug) {
            $this->actingAs($this->user($roleSlug))
                ->get(route('admin.location-points.index'))
                ->assertForbidden();
        }

        $this->actingAs($this->user('superadmin'))
            ->get(route('admin.location-points.index'))
            ->assertOk()
            ->assertSee('Titik Lokasi Absen');
    }

    public function test_wp255_superadmin_can_create_one_point_with_separate_branch_and_project_relations(): void
    {
        $superadmin = $this->user('superadmin');
        $branch = Branch::query()->create(['code' => 'MGL', 'name' => 'KC Magelang', 'is_active' => true]);
        $project = LeadMaster::query()->create(['branch_id' => $branch->id, 'project_name' => 'Perumahan OASIS', 'is_active' => true]);

        $this->actingAs($superadmin)
            ->post(route('admin.location-points.store'), [
                'name' => 'Kantor KC Magelang',
                'location_input' => '-7.479734, 110.217697',
                'radius_meter' => 150,
                'branch_ids' => [$branch->id],
                'project_ids' => [$project->id],
            ])
            ->assertRedirect(route('admin.location-points.index'));

        $point = LocationPoint::query()->firstOrFail();
        $this->assertSame('Kantor KC Magelang', $point->name);
        $this->assertSame('150', (string) $point->radius_meter);
        $this->assertTrue($point->branches->contains($branch));
        $this->assertTrue($point->projects->contains($project));
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => LocationPoint::class,
            'subject_id' => $point->id,
            'event' => 'location_point_created',
        ]);
    }

    public function test_wp255_radius_outside_30_to_1000_is_rejected(): void
    {
        $superadmin = $this->user('superadmin');

        $this->actingAs($superadmin)
            ->from(route('admin.location-points.index'))
            ->post(route('admin.location-points.store'), [
                'name' => 'Titik Invalid',
                'location_input' => '-7.479734, 110.217697',
                'radius_meter' => 29,
            ])
            ->assertRedirect(route('admin.location-points.index'))
            ->assertSessionHasErrors('radius_meter');
    }

    public function test_wp255_update_audits_old_and_new_values_and_status_toggle_never_deletes(): void
    {
        $superadmin = $this->user('superadmin');
        $branch = Branch::query()->create(['code' => 'SMG', 'name' => 'KC Semarang', 'is_active' => true]);
        $otherBranch = Branch::query()->create(['code' => 'SLO', 'name' => 'KC Solo', 'is_active' => true]);
        $project = LeadMaster::query()->create(['branch_id' => $branch->id, 'project_name' => 'Proyek Lama', 'is_active' => true]);
        $point = LocationPoint::query()->create([
            'name' => 'Titik Lama',
            'latitude' => -7.0,
            'longitude' => 110.0,
            'radius_meter' => 150,
            'is_active' => true,
        ]);
        $point->branches()->attach($branch);
        $point->projects()->attach($project);

        $this->actingAs($superadmin)
            ->put(route('admin.location-points.update', $point), [
                'name' => 'Titik Baru',
                'location_input' => '-7.479734, 110.217697',
                'radius_meter' => 300,
                'branch_ids' => [$otherBranch->id],
                'project_ids' => [],
            ])
            ->assertRedirect(route('admin.location-points.index'));

        $point->refresh();
        $this->assertSame('Titik Baru', $point->name);
        $this->assertSame(300, $point->radius_meter);
        $this->assertTrue($point->branches->contains($otherBranch));
        $this->assertTrue($point->projects->isEmpty());
        $audit = ActivityLog::query()->where('subject_id', $point->id)->where('event', 'location_point_updated')->latest('id')->firstOrFail();
        $this->assertSame('Titik Lama', $audit->properties['old']['name']);
        $this->assertSame('Titik Baru', $audit->properties['new']['name']);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $point->id, 'event' => 'location_point_updated']);

        $this->actingAs($superadmin)
            ->patch(route('admin.location-points.toggle', $point))
            ->assertRedirect(route('admin.location-points.index'));

        $this->assertDatabaseHas('location_points', ['id' => $point->id, 'is_active' => false]);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $point->id, 'event' => 'location_point_deactivated']);
    }
}
