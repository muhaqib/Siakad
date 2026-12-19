<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnlineParticipant extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['join_url'];

    protected function casts(): array
    {
        return ['is_eligible' => 'boolean', 'verification_audit' => 'array', 'first_join_at' => 'datetime', 'last_leave_at' => 'datetime', 'accepted_at' => 'datetime', 'join_url' => 'encrypted'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(OnlineSession::class, 'online_session_id');
    }

    public function mahasiswa(): BelongsTo
    {
        return $this->belongsTo(Mahasiswa::class);
    }
}
