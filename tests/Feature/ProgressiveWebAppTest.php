<?php

use App\Models\Mahasiswa;
use App\Models\TahunAkademik;
use App\Models\User;

it('provides an installable manifest for guests and students', function (): void {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
    expect($manifest['start_url'])->toBe(route('dashboard', absolute: false))
        ->and($manifest['scope'])->toBe('/')
        ->and($manifest['display'])->toBe('standalone')
        ->and(array_column($manifest['icons'], 'sizes'))->toContain('192x192', '512x512');

    foreach ($manifest['icons'] as $icon) {
        $image = getimagesize(public_path(ltrim($icon['src'], '/')));
        expect($image['mime'])->toBe($icon['type'])
            ->and("{$image[0]}x{$image[1]}")->toBe($icon['sizes']);
    }

    $this->withoutVite();
    $this->get(route('login'))->assertSuccessful()->assertSee('rel="manifest" href="/manifest.webmanifest"', false);
    TahunAkademik::factory()->create(['is_active' => true]);
    $this->actingAs(Mahasiswa::factory()->create()->user)->get(route('mahasiswa.dashboard'))
        ->assertSuccessful()->assertSee('rel="manifest" href="/manifest.webmanifest"', false);
});

it('requires login on launch and uses the current account after logout', function (): void {
    $launch = route('dashboard');
    $this->get($launch)->assertRedirectToRoute('login');
    $student = User::factory()->create(['role' => 'mahasiswa']);
    $this->post(route('login'), ['email' => $student->email, 'password' => 'password'])
        ->assertRedirect($launch);
    $this->get($launch)->assertRedirectToRoute('mahasiswa.dashboard');
    $this->post(route('logout'))->assertRedirect('/');
    $this->assertGuest();
    $this->get(route('login'))->assertSuccessful()->assertDontSee($student->email);
    $this->get($launch)->assertRedirectToRoute('login');
    $lecturer = User::factory()->create(['role' => 'dosen']);
    $this->post(route('login'), ['email' => $lecturer->email, 'password' => 'password'])
        ->assertRedirect($launch);
    $this->assertAuthenticatedAs($lecturer);
    $this->get($launch)->assertRedirectToRoute('dosen.dashboard');
});
