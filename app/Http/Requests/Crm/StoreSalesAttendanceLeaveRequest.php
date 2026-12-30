<?php

namespace App\Http\Requests\Crm;

use App\Models\SalesAttendanceLeave;
use Illuminate\Foundation\Http\FormRequest;

class StoreSalesAttendanceLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', SalesAttendanceLeave::class);
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'in:izin,sakit'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:2000'],
            'photo' => ['required_if:type,sakit', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.*' => 'Pilih Izin atau Sakit.',
            'start_date.*' => 'Isi tanggal mulai yang valid.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh mendahului tanggal mulai.',
            'end_date.*' => 'Isi tanggal selesai yang valid.',
            'reason.required' => 'Alasan wajib diisi.',
            'reason.*' => 'Tulis alasan maksimal 2.000 karakter.',
            'photo.required_if' => 'Foto bukti wajib untuk Sakit.',
            'photo.*' => 'Gunakan foto JPEG, PNG, atau WebP maksimal 10 MB.',
        ];
    }
}
