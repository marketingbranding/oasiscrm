<?php

namespace App\Http\Requests\Crm;

use Illuminate\Foundation\Http\FormRequest;

class StoreSalesAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'photo.required' => 'Ambil foto kamera terlebih dahulu.',
            'photo.mimes' => 'Foto harus berasal dari kamera dalam format JPEG, PNG, atau WebP.',
            'photo.max' => 'Ukuran foto maksimal 10 MB.',
            'latitude.required' => 'Lokasi GPS belum tersedia.',
            'longitude.required' => 'Lokasi GPS belum tersedia.',
            'accuracy.max' => 'Akurasi GPS harus 100 meter atau lebih baik.',
        ];
    }
}
