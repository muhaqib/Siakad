<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OnlineLearningRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'online.enroll' => ['mahasiswa_ids' => ['required', 'array', 'min:1'], 'mahasiswa_ids.*' => ['required', 'integer', 'exists:mahasiswa,id'], 'starts_at' => ['required', 'date', 'after:now'], 'ends_at' => ['nullable', 'date', 'after:starts_at']],
            'online.join' => ['accepted' => ['required', 'accepted']],
            'online.session' => ['starts_at' => ['required', 'date', 'after:now'], 'ends_at' => ['required', 'date', 'after:starts_at']],
            'online.correct' => ['status' => ['required', 'in:hadir,izin,sakit,alpa'], 'reason' => ['required', 'string', 'min:5', 'max:1000']],
            'online.resolve' => ['identity_key' => ['required', 'string', 'size:64'], 'mahasiswa_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1000']],
            'online.verify' => ['registrant_id' => ['required', 'string', 'max:255'], 'reason' => ['required', 'string', 'min:5', 'max:1000']],
            default => [],
        };
    }

    public function messages(): array
    {
        return ['accepted.accepted' => 'Setujui ketentuan sebelum masuk Zoom.', 'reason.required' => 'Alasan koreksi/verifikasi wajib diisi.', 'starts_at.after' => 'Perubahan hanya berlaku untuk pertemuan berikutnya.', 'mahasiswa_ids.required' => 'Pilih peserta kelas yang akan mengikuti kuliah online.'];
    }
}
