<?php

use App\Models\Dosen;
use App\Models\Kelas;
use App\Models\Krs;
use App\Models\Mahasiswa;
use App\Models\MataKuliah;
use App\Models\Prodi;
use App\Models\TahunAkademik;

beforeEach(function () {
    $this->tahun = TahunAkademik::factory()->create(['tahun' => '2026/2027', 'semester' => 'Ganjil', 'is_active' => true]);
    $this->mahasiswa = Mahasiswa::factory()->create(['angkatan' => 2025, 'is_krs_unlocked' => true]);
    $this->dosen = Dosen::factory()->create();
    $this->actingAs($this->mahasiswa->user);
    $this->createKelas = function (array $course = [], array $kelas = []): Kelas {
        $mataKuliah = MataKuliah::create(array_merge([
            'kode_mk' => fake()->unique()->bothify('MK####'), 'nama_mk' => fake()->unique()->words(3, true),
            'sks' => 3, 'semester' => 3, 'prodi_id' => $this->mahasiswa->prodi_id,
        ], $course));

        return Kelas::create(array_merge([
            'mata_kuliah_id' => $mataKuliah->id, 'dosen_id' => $this->dosen->id,
            'tahun_akademik_id' => $this->tahun->id, 'nama_kelas' => 'A', 'kapasitas' => 30,
        ], $kelas));
    };
});

it('shows checkboxes only for the student semester prodi and active academic year', function () {
    $valid = ($this->createKelas)();
    $otherSemester = ($this->createKelas)(['semester' => 1]);
    $otherProdi = ($this->createKelas)(['prodi_id' => Prodi::factory()->create()->id]);
    $oldYear = ($this->createKelas)([], ['tahun_akademik_id' => TahunAkademik::factory()->create(['is_active' => false])->id]);

    $this->get(route('mahasiswa.krs.index'))->assertSuccessful()
        ->assertSee('name="kelas_ids[]"', false)
        ->assertSee($valid->mataKuliah->nama_mk)
        ->assertDontSee($otherSemester->mataKuliah->nama_mk)
        ->assertDontSee($otherProdi->mataKuliah->nama_mk)
        ->assertDontSee($oldYear->mataKuliah->nama_mk);
});

it('saves multiple selections and removes unchecked classes together', function () {
    $classes = collect(range(1, 3))->map(fn () => ($this->createKelas)());
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => $classes->pluck('id')->all()])->assertSessionHas('success');
    $krs = Krs::where('mahasiswa_id', $this->mahasiswa->id)->firstOrFail();
    expect($krs->krsDetail()->count())->toBe(3);
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$classes->first()->id]])->assertSessionHas('success');
    expect($krs->krsDetail()->pluck('kelas_id')->all())->toBe([$classes->first()->id]);
    $this->post(route('mahasiswa.krs.store'), [])->assertSessionHas('success');
    expect($krs->krsDetail()->count())->toBe(0);
});

it('rejects classes outside the student context', function (string $mismatch) {
    $course = match ($mismatch) {
        'semester' => ['semester' => 1],
        'prodi' => ['prodi_id' => Prodi::factory()->create()->id],
        default => [],
    };
    $kelas = ($this->createKelas)($course, $mismatch === 'year' ? ['tahun_akademik_id' => TahunAkademik::factory()->create(['is_active' => false])->id] : []);
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$kelas->id]])->assertSessionHas('error');
    $this->assertDatabaseCount('krs_detail', 0);
})->with(['semester', 'prodi', 'year']);

it('rolls back the whole selection if a class is full or the SKS limit is exceeded', function (string $failure) {
    $original = ($this->createKelas)();
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$original->id]])->assertSessionHas('success');
    $valid = ($this->createKelas)();
    $invalid = ($this->createKelas)(['sks' => $failure === 'sks' ? 24 : 3], ['kapasitas' => $failure === 'full' ? 0 : 30]);
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$valid->id, $invalid->id]])->assertSessionHas('error');
    expect(Krs::first()->krsDetail()->pluck('kelas_id')->all())->toBe([$original->id]);
})->with(['full', 'sks']);

it('rejects duplicate and nonexistent selections', function () {
    $kelas = ($this->createKelas)();
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$kelas->id, $kelas->id]])->assertSessionHasErrors('kelas_ids.0');
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [999999]])->assertSessionHasErrors('kelas_ids.0');
});

it('allows submitting after exhausting the selection request limit and locks pending KRS', function () {
    $kelas = ($this->createKelas)();
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$kelas->id]])->assertSessionHas('success');
    }
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$kelas->id]])->assertTooManyRequests();
    $this->post(route('mahasiswa.krs.submit'))->assertSessionHas('success');
    expect(Krs::first()->status)->toBe('pending');
    $this->post(route('mahasiswa.krs.submit'))->assertSessionHas('error');
});

it('does not modify submitted KRS', function () {
    $kelas = ($this->createKelas)();
    $this->post(route('mahasiswa.krs.store'), ['kelas_ids' => [$kelas->id]])->assertSessionHas('success');
    $this->post(route('mahasiswa.krs.submit'))->assertSessionHas('success');
    $this->post(route('mahasiswa.krs.store'), [])->assertSessionHas('error');
    $this->assertDatabaseCount('krs_detail', 1);
});
