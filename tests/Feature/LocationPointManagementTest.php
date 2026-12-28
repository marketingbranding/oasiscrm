<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\LocationPoint;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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

        $point = LocationPoint::query()->create([
            'name' => 'Titik Dialog',
            'latitude' => -7.0,
            'longitude' => 110.0,
            'radius_meter' => 150,
            'is_active' => true,
        ]);

        $this->actingAs($this->user('superadmin'))
            ->get(route('admin.location-points.index'))
            ->assertOk()
            ->assertSee('Titik Lokasi Absen')
            ->assertSee('formnovalidate')
            ->assertSee('aria-haspopup="dialog"', false)
            ->assertSee('aria-controls="crm-modal-location-point-toggle-'.$point->id.'"', false);
    }

    public function test_wp255_direct_preview_store_update_and_toggle_requests_require_superadmin(): void
    {
        $point = LocationPoint::query()->create([
            'name' => 'Titik Otorisasi',
            'latitude' => -7.0,
            'longitude' => 110.0,
            'radius_meter' => 150,
            'is_active' => true,
        ]);
        $payload = [
            'name' => 'Titik Ditolak',
            'location_input' => '-7.479734, 110.217697',
            'radius_meter' => 150,
        ];

        foreach (['sales', 'manager', 'pusat'] as $roleSlug) {
            $this->actingAs($this->user($roleSlug))
                ->post(route('admin.location-points.preview'), $payload)
                ->assertForbidden();

            $this->actingAs($this->user($roleSlug))
                ->post(route('admin.location-points.store'), $payload)
                ->assertForbidden();

            $this->actingAs($this->user($roleSlug))
                ->put(route('admin.location-points.update', $point), $payload)
                ->assertForbidden();

            $this->actingAs($this->user($roleSlug))
                ->patch(route('admin.location-points.toggle', $point))
                ->assertForbidden();
        }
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

    public function test_wp255_radius_defaults_to_150_when_omitted(): void
    {
        $superadmin = $this->user('superadmin');

        $this->actingAs($superadmin)
            ->post(route('admin.location-points.store'), [
                'name' => 'Titik Bawaan',
                'location_input' => '-7.479734, 110.217697',
            ])
            ->assertRedirect(route('admin.location-points.index'));

        $this->assertDatabaseHas('location_points', [
            'name' => 'Titik Bawaan',
            'radius_meter' => 150,
        ]);
    }

    public function test_wp255_map_center_confirmation_is_bound_to_resolved_preview_coordinates(): void
    {
        $superadmin = $this->user('superadmin');
        $locationInput = 'https://maps.app.goo.gl/office';

        Http::fakeSequence()
            ->push('', 302, ['Location' => 'https://www.google.com/maps/@-6.2,106.8,17z'])
            ->push('', 200)
            ->push('', 302, ['Location' => 'https://www.google.com/maps/@-6.3,106.9,17z'])
            ->push('', 200);

        $preview = $this->actingAs($superadmin)->post(route('admin.location-points.preview'), [
            'location_input' => $locationInput,
        ]);
        preg_match('/name="location_preview_signature" value="([^"]+)"/', $preview->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null);

        $this->actingAs($superadmin)
            ->from(route('admin.location-points.index'))
            ->post(route('admin.location-points.store'), [
                'name' => 'Titik Redirect Berubah',
                'location_input' => $locationInput,
                'radius_meter' => 150,
                'confirm_map_center' => '1',
                'location_preview_signature' => $matches[1],
            ])
            ->assertRedirect(route('admin.location-points.index'))
            ->assertSessionHasErrors('confirm_map_center');

        $this->assertDatabaseMissing('location_points', ['name' => 'Titik Redirect Berubah']);
    }

    public function test_wp255_map_center_requires_explicit_confirmation_before_save(): void
    {
        $superadmin = $this->user('superadmin');
        $payload = [
            'name' => 'Titik Pusat Layar',
            'location_input' => 'https://www.google.com/maps/@-6.175,106.827,17z',
            'radius_meter' => 150,
        ];

        $this->actingAs($superadmin)
            ->from(route('admin.location-points.index'))
            ->post(route('admin.location-points.store'), $payload)
            ->assertRedirect(route('admin.location-points.index'))
            ->assertSessionHasErrors('confirm_map_center');

        $this->assertDatabaseMissing('location_points', ['name' => 'Titik Pusat Layar']);

        $preview = $this->actingAs($superadmin)->post(route('admin.location-points.preview'), [
            'location_input' => $payload['location_input'],
        ]);
        preg_match('/name="location_preview_signature" value="([^"]+)"/', $preview->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null);

        $changedPayload = array_replace($payload, [
            'location_input' => 'https://www.google.com/maps/@-6.2,106.8,17z',
            'confirm_map_center' => '1',
            'location_preview_signature' => $matches[1],
        ]);

        $this->actingAs($superadmin)
            ->from(route('admin.location-points.index'))
            ->post(route('admin.location-points.store'), $changedPayload)
            ->assertRedirect(route('admin.location-points.index'))
            ->assertSessionHasErrors('confirm_map_center');

        $preview = $this->actingAs($superadmin)->post(route('admin.location-points.preview'), [
            'location_input' => $changedPayload['location_input'],
        ]);
        preg_match('/name="location_preview_signature" value="([^"]+)"/', $preview->getContent(), $matches);

        $this->actingAs($superadmin)
            ->post(route('admin.location-points.store'), array_replace($changedPayload, [
                'location_preview_signature' => $matches[1],
            ]))
            ->assertRedirect(route('admin.location-points.index'));

        $this->assertDatabaseHas('location_points', ['name' => 'Titik Pusat Layar', 'latitude' => -6.2, 'longitude' => 106.8]);
    }

    public function test_wp2551_belum_punya_titik_only_considers_active_points(): void
    {
        $superadmin = $this->user('superadmin');
        $branchWithoutActivePoint = Branch::query()->create(['code' => 'BDG', 'name' => 'KC Bandung', 'is_active' => true]);
        $branchWithAnotherActivePoint = Branch::query()->create(['code' => 'SBY', 'name' => 'KC Surabaya', 'is_active' => true]);
        $projectWithoutActivePoint = LeadMaster::query()->create(['branch_id' => $branchWithoutActivePoint->id, 'project_name' => 'Proyek Bandung', 'is_active' => true]);
        $projectWithAnotherActivePoint = LeadMaster::query()->create(['branch_id' => $branchWithAnotherActivePoint->id, 'project_name' => 'Proyek Surabaya', 'is_active' => true]);
        $pointToDisable = LocationPoint::query()->create([
            'name' => 'Titik Bandung',
            'latitude' => -6.9175,
            'longitude' => 107.6191,
            'radius_meter' => 150,
            'is_active' => true,
        ]);
        $activePoint = LocationPoint::query()->create([
            'name' => 'Titik Surabaya',
            'latitude' => -7.2575,
            'longitude' => 112.7521,
            'radius_meter' => 150,
            'is_active' => true,
        ]);
        $pointToDisable->branches()->attach($branchWithoutActivePoint);
        $pointToDisable->projects()->attach($projectWithoutActivePoint);
        $activePoint->branches()->attach($branchWithAnotherActivePoint);
        $activePoint->projects()->attach($projectWithAnotherActivePoint);

        $this->actingAs($superadmin)
            ->patch(route('admin.location-points.toggle', $pointToDisable))
            ->assertRedirect(route('admin.location-points.index'));

        $response = $this->actingAs($superadmin)->get(route('admin.location-points.index'));

        $this->assertTrue($response->viewData('branchesWithoutPoint')->contains('id', $branchWithoutActivePoint->id));
        $this->assertFalse($response->viewData('branchesWithoutPoint')->contains('id', $branchWithAnotherActivePoint->id));
        $this->assertTrue($response->viewData('projectsWithoutPoint')->contains('id', $projectWithoutActivePoint->id));
        $this->assertFalse($response->viewData('projectsWithoutPoint')->contains('id', $projectWithAnotherActivePoint->id));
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
