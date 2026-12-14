<?php

namespace App\Http\Requests\Crm;

use App\Models\ContentItem;
use App\Services\CoordinatorSalesMonitoringService;
use App\Services\FallbackCoordinatorService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSubmittedSalesAgendaRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $agenda = $this->route('agenda');

        if ($user !== null && $agenda instanceof ContentItem
            && ! $user->isSales()
            && app(FallbackCoordinatorService::class)->isLeader($user)) {
            // WP-2.27 G7: atasan hanya mengubah kegiatan buatannya sendiri.
            return app(CoordinatorSalesMonitoringService::class)->canManageAgenda($user, $agenda);
        }

        return $user?->isSales() === true
            && (int) $agenda?->owner_user_id === (int) $user->id
            && $user->can('updateSalesAgenda', $agenda) === true;
    }

    public function rules(): array
    {
        return [
            'sales_activity_category' => ['required', 'string', Rule::in(ContentItem::SALES_ACTIVITY_CATEGORIES)],
            'title' => ['required', 'string', 'max:255'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'location' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'expected_updated_at' => ['required', 'string', 'max:40'],
        ];
    }

    public function messages(): array
    {
        return [
            'sales_activity_category.required' => 'Kategori kegiatan wajib dipilih.',
            'sales_activity_category.string' => 'Kategori kegiatan tidak valid.',
            'sales_activity_category.in' => 'Kategori kegiatan tidak tersedia.',
            'title.required' => 'Judul kegiatan wajib diisi.',
            'title.string' => 'Judul kegiatan harus berupa teks.',
            'title.max' => 'Judul kegiatan maksimal 255 karakter.',
            'start_time.required' => 'Waktu mulai wajib diisi.',
            'start_time.date_format' => 'Format waktu mulai harus HH:MM.',
            'end_time.required' => 'Waktu selesai wajib diisi.',
            'end_time.date_format' => 'Format waktu selesai harus HH:MM.',
            'end_time.after' => 'Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.',
            'location.string' => 'Lokasi harus berupa teks.',
            'location.max' => 'Lokasi maksimal 255 karakter.',
            'reason.required' => 'Alasan perubahan wajib diisi.',
            'reason.string' => 'Alasan perubahan harus berupa teks.',
            'reason.min' => 'Alasan perubahan minimal 10 karakter.',
            'reason.max' => 'Alasan perubahan maksimal 2.000 karakter.',
            'expected_updated_at.required' => 'Token pembaruan agenda wajib diisi.',
            'expected_updated_at.string' => 'Token pembaruan agenda tidak valid.',
            'expected_updated_at.max' => 'Token pembaruan agenda tidak valid.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'start_time' => filled($this->input('start_time')) ? substr((string) $this->input('start_time'), 0, 5) : null,
            'end_time' => filled($this->input('end_time')) ? substr((string) $this->input('end_time'), 0, 5) : null,
        ]);
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $start = CarbonImmutable::createFromFormat('H:i', (string) $this->input('start_time'));
            $end = CarbonImmutable::createFromFormat('H:i', (string) $this->input('end_time'));
            $duration = $start->diffInMinutes($end);

            if ($duration < 5 || $duration % 5 !== 0) {
                $validator->errors()->add('end_time', 'Durasi agenda harus minimal 5 menit dan kelipatan 5 menit.');
            }
        }];
    }
}
