<?php

namespace App\Http\Requests\Mahasiswa;

use Illuminate\Foundation\Http\FormRequest;

class StoreKrsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->mahasiswa !== null;
    }

    public function rules(): array
    {
        return [
            'kelas_id' => ['sometimes', 'required', 'integer', 'exists:kelas,id', 'prohibits:kelas_ids'],
            'kelas_ids' => ['sometimes', 'array', 'max:50'],
            'kelas_ids.*' => ['required', 'integer', 'distinct', 'exists:kelas,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'kelas_id.exists' => 'Kelas yang dipilih tidak tersedia.',
            'kelas_id.prohibits' => 'Gunakan satu cara pemilihan kelas.',
            'kelas_ids.array' => 'Pilihan kelas harus berupa daftar.',
            'kelas_ids.max' => 'Maksimal 50 kelas dalam satu pilihan.',
            'kelas_ids.*.required' => 'Pilih kelas yang valid.',
            'kelas_ids.*.integer' => 'Pilihan kelas tidak valid.',
            'kelas_ids.*.distinct' => 'Kelas tidak boleh dipilih lebih dari sekali.',
            'kelas_ids.*.exists' => 'Kelas yang dipilih tidak tersedia.',
        ];
    }
}
