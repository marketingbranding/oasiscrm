<?php

namespace App\Support;

use App\Models\SalesAgendaRevision;

final class SalesAgendaRevisionFormatter
{
    /**
     * @var array<string, string>
     */
    public const LABELS = [
        'sales_activity_category' => 'Kategori',
        'title' => 'Kegiatan',
        'start_time' => 'Waktu mulai',
        'end_time' => 'Waktu selesai',
        'duration_minutes' => 'Durasi',
        'location' => 'Lokasi',
    ];

    /**
     * @return list<array{field: string, label: string, before: mixed, after: mixed}>
     */
    public function changedFields(SalesAgendaRevision $revision): array
    {
        $before = $revision->before_snapshot ?? [];
        $after = $revision->after_snapshot ?? [];

        return collect(self::LABELS)
            ->map(function (string $label, string $field) use ($before, $after): ?array {
                $beforeValue = $before[$field] ?? null;
                $afterValue = $after[$field] ?? null;

                if ($beforeValue === $afterValue) {
                    return null;
                }

                return [
                    'field' => $field,
                    'label' => $label,
                    'before' => $beforeValue,
                    'after' => $afterValue,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    public function value(mixed $value, string $field): string
    {
        if ($field === 'duration_minutes' && $value !== null) {
            return $value.' menit';
        }

        if (in_array($field, ['start_time', 'end_time'], true) && filled($value)) {
            return substr((string) $value, 0, 5);
        }

        return filled($value) ? (string) $value : 'belum diisi';
    }
}
