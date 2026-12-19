<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kelas_id')->constrained('kelas')->cascadeOnDelete();
            $table->foreignId('mahasiswa_id')->constrained('mahasiswa')->cascadeOnDelete();
            $table->foreignId('linked_by')->constrained('users');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->json('audit')->nullable();
            $table->timestamps();
            $table->unique(['kelas_id', 'mahasiswa_id']);
        });
        Schema::create('online_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pertemuan_id')->unique()->constrained('pertemuan')->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('meeting_id')->nullable()->index();
            $table->string('host_zoom_id')->nullable();
            $table->string('report_fingerprint', 64)->nullable();
            $table->dateTime('report_seen_at')->nullable();
            $table->boolean('roster_frozen')->default(false);
            $table->text('start_url')->nullable();
            $table->string('state')->default('pending');
            $table->string('sync_state')->default('waiting');
            $table->json('instances')->nullable();
            $table->json('schedule_audit')->nullable();
            $table->longText('unmatched_participants')->nullable();
            $table->longText('identity_mappings')->nullable();
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();
        });
        Schema::create('online_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('online_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mahasiswa_id')->constrained('mahasiswa')->cascadeOnDelete();
            $table->boolean('is_eligible')->default(true);
            $table->string('registrant_id')->nullable();
            $table->text('join_url')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->string('terms_version')->nullable();
            $table->json('verification_audit')->nullable();
            $table->dateTime('first_join_at')->nullable();
            $table->dateTime('last_leave_at')->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('state')->default('Belum masuk');
            $table->timestamps();
            $table->unique(['online_session_id', 'mahasiswa_id']);
            $table->unique(['online_session_id', 'registrant_id']);
        });
        Schema::create('zoom_events', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('meeting_id')->nullable()->index();
            $table->string('instance_uuid')->nullable()->index();
            $table->longText('payload');
            $table->boolean('processed')->default(false);
            $table->timestamps();
        });
        Schema::table('presensi', function (Blueprint $table) {
            $table->string('method')->nullable();
            $table->boolean('manual_override')->default(false);
            $table->json('online_audit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('presensi', fn (Blueprint $table) => $table->dropColumn(['method', 'manual_override', 'online_audit']));
        Schema::dropIfExists('zoom_events');
        Schema::dropIfExists('online_participants');
        Schema::dropIfExists('online_sessions');
        Schema::dropIfExists('online_enrollments');
    }
};
