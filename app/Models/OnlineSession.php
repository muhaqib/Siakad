<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OnlineSession extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['start_url', 'identity_mappings', 'unmatched_participants'];

    protected function casts(): array
    {
        return ['schedule_audit' => 'array', 'unmatched_participants' => 'encrypted:array', 'identity_mappings' => 'encrypted:array', 'roster_frozen' => 'boolean', 'report_seen_at' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'synced_at' => 'datetime', 'instances' => 'array', 'start_url' => 'encrypted'];
    }

    public function pertemuan(): BelongsTo
    {
        return $this->belongsTo(Pertemuan::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(OnlineParticipant::class)->where('is_eligible', true);
    }

    public function freezeRoster(): void
    {
        if (now()->lt($this->starts_at) || $this->roster_frozen) {
            return;
        }
        $this->getConnection()->transaction(function (): void {
            $locked = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($locked->roster_frozen) {
                return;
            }
            $kelas = $this->pertemuan->jadwalKuliah->kelas;
            $enrollments = OnlineEnrollment::query()->where('kelas_id', $kelas->id)->where('starts_at', '<=', $this->starts_at)->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $this->starts_at))->get();
            $eligibleIds = [];
            foreach ($enrollments as $enrollment) {
                if ($enrollment->mahasiswa->krs()->where('tahun_akademik_id', $kelas->tahun_akademik_id)->where('status', 'approved')->whereHas('krsDetail', fn ($q) => $q->where('kelas_id', $kelas->id))->exists()) {
                    $eligibleIds[] = $enrollment->mahasiswa_id;
                    OnlineParticipant::query()->updateOrCreate(['online_session_id' => $this->id, 'mahasiswa_id' => $enrollment->mahasiswa_id], ['is_eligible' => true]);
                }
            }
            OnlineParticipant::query()->where('online_session_id', $this->id)->whereNotIn('mahasiswa_id', $eligibleIds)->update(['is_eligible' => false]);
            $locked->update(['roster_frozen' => true]);
        });
    }

    public function stateLabel(): string
    {
        return match ($this->state) {
            'ready' => 'Meeting siap',
            'cancelled' => 'Dibatalkan',
            'rescheduling' => 'Jadwal sedang diperbarui',
            'creation_uncertain' => 'Pembuatan meeting perlu diperiksa admin',
            default => 'Meeting belum siap',
        };
    }

    public function syncLabel(): string
    {
        return match ($this->sync_state) {
            'complete' => 'Sinkronisasi selesai',
            'verification' => 'Perlu Verifikasi',
            'error' => 'Integrasi sedang bermasalah; Menunggu Sinkronisasi',
            'host_conflict' => 'Jadwal melebihi batas meeting bersamaan host; admin perlu menyesuaikan jadwal',
            'short_session' => 'Durasi sesi kurang dari 30 menit; perlu penanganan dosen',
            default => 'Menunggu Sinkronisasi',
        };
    }
}
