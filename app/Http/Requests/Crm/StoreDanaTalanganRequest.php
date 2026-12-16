<?php

namespace App\Http\Requests\Crm;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class StoreDanaTalanganRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $nominal = $this->input('nominal');
        if (is_string($nominal) && preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', trim($nominal))) {
            $this->merge(['nominal' => str_replace(',', '.', str_replace('.', '', trim($nominal)))]);
        }
    }

    public function rules(): array
    {
        if ($this->input('form_mode') === 'payment') {
            throw ValidationException::withMessages(['form_mode' => 'Mode pembayaran tidak dapat membuat Dana Talangan baru.']);
        }

        $user = Auth::user();

        return [
            'tanggal' => 'required|date',
            'nama_konsumen' => 'required|string|max:255',
            'kav' => 'nullable|string|max:100',
            'id_transaksi' => 'nullable|string|max:80',
            'id_psjb' => 'nullable|string|max:150',
            'consumer_application_id' => 'nullable|integer|exists:consumer_applications,id',
            'kavling_id' => 'nullable|integer|exists:kavlings,id',
            'branch_id' => $user->canViewAllBranches() ? 'required|exists:branches,id' : 'nullable',
            'project_name' => 'required|string|max:255',
            'pinjam_nama' => 'nullable|boolean',
            'pekerjaan' => 'nullable|string|max:255',
            'status_perkawinan' => 'nullable|string|max:100',
            'keterangan_status_kawin' => 'nullable|string|max:60',
            'umur' => 'nullable|integer|min:0|max:150',
            'nama_marketing' => 'nullable|string|max:255',
            'tgl_komitmen' => 'nullable|date',
            'nominal' => 'nullable|numeric|min:0|max:9999999999999.99',
            'penyelesaian' => 'nullable|string',
            'konfirmasi_keuangan' => 'nullable|boolean',
            'status' => 'required|in:belum_ditentukan,sanggup,tidak_sanggup,lunas',
        ];
    }
}
