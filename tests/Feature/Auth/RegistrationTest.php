<?php

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('public sign-up is closed', function () {
    $this->get('/register')->assertNotFound();

    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
});

test('no page offers sign-up', function () {
    $this->get(route('home'))->assertInertia(fn ($page) => $page->where('canRegister', false));
    $this->get(route('login'))->assertInertia(fn ($page) => $page->where('canRegister', false));
});
