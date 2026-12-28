<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\LocationPoint;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LocationPointAdministrationService
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array{latitude:float,longitude:float,source:string,warning:bool,message:?string,final_url:?string}  $coordinates
     */
    public function create(User $actor, array $data, array $coordinates): LocationPoint
    {
        return DB::transaction(function () use ($actor, $data, $coordinates): LocationPoint {
            $point = LocationPoint::query()->create($this->attributes($data, $coordinates));
            $this->syncRelations($point, $data);
            $point->load(['branches:id,name', 'projects:id,project_name']);
            $this->audit($actor, $point, 'location_point_created', [], $this->snapshot($point));

            return $point;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{latitude:float,longitude:float,source:string,warning:bool,message:?string,final_url:?string}  $coordinates
     */
    public function update(User $actor, LocationPoint $point, array $data, array $coordinates): LocationPoint
    {
        return DB::transaction(function () use ($actor, $point, $data, $coordinates): LocationPoint {
            $point->load(['branches:id,name', 'projects:id,project_name']);
            $old = $this->snapshot($point);
            $data['is_active'] = $point->is_active;
            $point->fill($this->attributes($data, $coordinates));
            $point->save();
            $this->syncRelations($point, $data);
            $point->load(['branches:id,name', 'projects:id,project_name']);
            $this->audit($actor, $point, 'location_point_updated', $old, $this->snapshot($point));

            return $point;
        });
    }

    public function setActive(User $actor, LocationPoint $point, bool $active): LocationPoint
    {
        return DB::transaction(function () use ($actor, $point, $active): LocationPoint {
            $point->load(['branches:id,name', 'projects:id,project_name']);
            $old = $this->snapshot($point);
            $point->update(['is_active' => $active]);
            $point->load(['branches:id,name', 'projects:id,project_name']);
            $this->audit($actor, $point, $active ? 'location_point_activated' : 'location_point_deactivated', $old, $this->snapshot($point));

            return $point;
        });
    }

    /** @param array<string, mixed> $data */
    private function attributes(array $data, array $coordinates): array
    {
        return [
            'name' => $data['name'],
            'latitude' => $coordinates['latitude'],
            'longitude' => $coordinates['longitude'],
            'radius_meter' => (int) ($data['radius_meter'] ?? 150),
            'is_active' => $data['is_active'] ?? true,
            'maps_url' => filter_var($data['location_input'], FILTER_VALIDATE_URL) !== false ? $data['location_input'] : null,
        ];
    }

    /** @param array<string, mixed> $data */
    private function syncRelations(LocationPoint $point, array $data): void
    {
        $point->branches()->sync($this->ids($data['branch_ids'] ?? []));
        $point->projects()->sync($this->ids($data['project_ids'] ?? []));
    }

    private function ids(mixed $values): array
    {
        return collect(is_array($values) ? $values : [])
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function snapshot(LocationPoint $point): array
    {
        return [
            'name' => $point->name,
            'latitude' => (string) $point->latitude,
            'longitude' => (string) $point->longitude,
            'radius_meter' => (int) $point->radius_meter,
            'is_active' => (bool) $point->is_active,
            'maps_url' => $point->maps_url,
            'branch_ids' => $point->branches->pluck('id')->sort()->values()->all(),
            'project_ids' => $point->projects->pluck('id')->sort()->values()->all(),
        ];
    }

    /** @param array<string, mixed> $old @param array<string, mixed> $new */
    private function audit(User $actor, LocationPoint $point, string $event, array $old, array $new): void
    {
        ActivityLog::query()->create([
            'causer_id' => $actor->id,
            'subject_type' => LocationPoint::class,
            'subject_id' => $point->id,
            'event' => $event,
            'description' => match ($event) {
                'location_point_created' => 'Titik lokasi absen ditambahkan.',
                'location_point_updated' => 'Titik lokasi absen diperbarui.',
                'location_point_activated' => 'Titik lokasi absen diaktifkan.',
                'location_point_deactivated' => 'Titik lokasi absen dinonaktifkan.',
                default => 'Titik lokasi absen berubah.',
            },
            'properties' => [
                'actor_id' => $actor->id,
                'old' => $old,
                'new' => $new,
            ],
        ]);
    }
}
