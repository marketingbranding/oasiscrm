<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\AppSettingCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AppSettingService
{
    public function __construct(private readonly AppSettingResolver $resolver) {}

    /**
     * @return array<string, array{group:string,type:string,default:mixed,label:string,description:string,rules:array<int, mixed>,feature_flag?:bool,value:mixed}>
     */
    public function definitions(): array
    {
        return collect(AppSettingCatalog::definitions())
            ->map(fn (array $definition, string $key): array => [...$definition, 'key' => $key, 'value' => $this->resolver->value($key)])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(User $actor, array $values): void
    {
        $this->assertCanManage($actor);
        // Pengaturan read-only (mis. sales_agenda.break_excluded_from) tidak
        // boleh diubah dari layar; nilai kiriman apa pun diabaikan.
        foreach (AppSettingCatalog::definitions() as $key => $definition) {
            if (($definition['readonly'] ?? false) === true) {
                unset($values[$key]);
            }
        }
        $normalized = $this->normalizeValues($values);
        $current = collect(array_keys(AppSettingCatalog::definitions()))
            ->mapWithKeys(fn (string $key): array => [$key => $normalized[$key] ?? $this->resolver->value($key)])
            ->all();
        $calendarErrors = AppSettingCatalog::calendarValidationErrors($current);
        if ($calendarErrors !== []) {
            throw ValidationException::withMessages($calendarErrors);
        }

        DB::transaction(function () use ($actor, $normalized): void {
            $changedKeys = [];

            foreach ($normalized as $key => $value) {
                $definition = AppSettingCatalog::definition($key);
                $setting = AppSetting::query()->firstOrNew(['key' => $key]);
                $oldValue = $setting->exists ? $setting->value : $definition['default'];

                if ($oldValue === $value) {
                    continue;
                }

                if ($value === null) {
                    // Nullable settings (mis. target bawaan) use absence of a row
                    // for "belum diatur"; the resolver falls back to the null default.
                    $setting->delete();
                } else {
                    $setting->fill([
                        'value' => $value,
                        'group' => $definition['group'],
                        'updated_by' => $actor->id,
                    ])->save();
                }

                ActivityLog::query()->create([
                    'causer_id' => $actor->id,
                    'subject_type' => AppSetting::class,
                    'subject_id' => $setting->id,
                    'event' => 'app_setting_updated',
                    'description' => "Pengaturan {$key} diperbarui.",
                    'properties' => [
                        'key' => $key,
                        'group' => $definition['group'],
                        'old_value' => $oldValue,
                        'new_value' => $value,
                        'actor_id' => $actor->id,
                    ],
                ]);

                $changedKeys[] = $key;
            }

            DB::afterCommit(function () use ($changedKeys): void {
                foreach ($changedKeys as $key) {
                    $this->resolver->forget($key);
                }
            });
        });
    }

    /** @return array{mode: string, branch_ids: list<int>} */
    private function normalizeScopedFeatureFlag(string $key, mixed $value): array
    {
        if (! is_array($value) || ! in_array($value['mode'] ?? null, ['off', 'branches', 'all'], true)) {
            throw ValidationException::withMessages([$key => 'Mode rollout tidak valid.']);
        }

        $branchIds = $value['branch_ids'] ?? [];
        if (! is_array($branchIds) || ! array_is_list($branchIds)) {
            throw ValidationException::withMessages([$key => 'Daftar cabang tidak valid.']);
        }

        $branchIds = collect($branchIds)->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
        if ($value['mode'] === 'branches' && $branchIds === []) {
            throw ValidationException::withMessages([$key.'.branch_ids' => 'Pilih minimal satu cabang.']);
        }

        $activeIds = DB::table('branches')->where('is_active', true)->whereIn('id', $branchIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (count($activeIds) !== count($branchIds)) {
            throw ValidationException::withMessages([$key.'.branch_ids' => 'Cabang tidak aktif atau tidak ditemukan.']);
        }

        return ['mode' => $value['mode'], 'branch_ids' => $branchIds];
    }

    public function assertCanManage(User $actor): void
    {
        abort_unless(
            $actor->isAccountActive() && $actor->is_active && $actor->isSuperadmin() && $actor->hasPermission('system.settings_manage'),
            403,
            'Akses pengaturan aturan tidak diizinkan.',
        );
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, int|bool|string|array<mixed>>
     */
    private function normalizeValues(array $values): array
    {
        $unknown = array_diff(array_keys($values), array_keys(AppSettingCatalog::definitions()));
        if ($unknown !== []) {
            throw ValidationException::withMessages(
                collect($unknown)->mapWithKeys(fn (string $key): array => [$key => 'Pengaturan tidak dikenal.'])->all(),
            );
        }

        $normalized = [];
        foreach ($values as $key => $value) {
            $definition = AppSettingCatalog::definition($key);

            if (in_array('nullable', $definition['rules'], true) && ($value === null || $value === '')) {
                $normalized[$key] = null;

                continue;
            }
            $normalizedValue = match ($definition['type']) {
                'integer' => is_int($value) || (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false)
                    ? (int) $value
                    : throw ValidationException::withMessages([$key => 'Nilai harus berupa bilangan bulat.']),
                'boolean' => match (true) {
                    is_bool($value) => $value,
                    $value === '0' || $value === 0 => false,
                    $value === '1' || $value === 1 => true,
                    default => throw ValidationException::withMessages([$key => 'Nilai harus berupa ya atau tidak.']),
                },
                'string' => is_string($value) ? $value : throw ValidationException::withMessages([$key => 'Nilai harus berupa teks.']),
                'list' => is_string($value)
                    ? array_values(array_filter(array_map('trim', preg_split('/\R/', $value) ?: []), filled(...)))
                    : (is_array($value) && array_is_list($value) ? $value : throw ValidationException::withMessages([$key => 'Nilai harus berupa daftar.'])),
                'scoped_feature_flag' => $this->normalizeScopedFeatureFlag($key, $value),
                default => throw new InvalidArgumentException("Unsupported application setting type [{$definition['type']}]."),
            };

            Validator::make(['value' => $normalizedValue], ['value' => $definition['rules']])->validate();
            $normalized[$key] = $normalizedValue;
        }

        return $normalized;
    }
}
