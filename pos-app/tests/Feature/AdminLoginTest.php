<?php

use Livewire\Livewire;

it('blocks fillDemo and hides demo box outside local and testing environments', function () {
    $originalEnv = app()['env'];

    try {
        app()['env'] = 'production';

        Livewire::test('admin.login')
            ->assertOk()
            ->assertDontSee('Akun Demo')
            ->assertDontSee('Isi Otomatis');

        Livewire::test('admin.login')
            ->call('fillDemo')
            ->assertStatus(403)
            ->assertSet('email', '')
            ->assertSet('password', '');
    } finally {
        app()['env'] = $originalEnv;
    }
});

it('allows fillDemo in testing environment', function () {
    Livewire::test('admin.login')
        ->assertSee('Isi Otomatis')
        ->call('fillDemo')
        ->assertSet('email', 'admin@kopitime.local')
        ->assertSet('password', 'password');
});
