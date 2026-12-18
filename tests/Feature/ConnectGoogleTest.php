<?php

use App\Models\LiveChange;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

test('the Google IDs reach every public page once, and only real IDs are accepted', function () {
    $this->seed(RolePermissionSeeder::class);
    User::factory()->create(['is_active' => true])->assignRole('Super Admin');
    expect($this->get('/about')->getContent())->not->toContain('googletagmanager.com');

    $this->artisan('site:connect-google', ['analytics' => "G-ABC123');alert(1);//", 'tagmanager' => 'GTM-ABC1234'])->assertFailed();
    expect(LiveChange::count())->toBe(0);

    $this->artisan('site:connect-google G-ABC1234567 GTM-ABC1234')->assertSuccessful();
    $this->artisan('site:connect-google G-ABC1234567 GTM-ABC1234')->assertSuccessful();
    expect(LiveChange::count())->toBe(2);

    $html = $this->get('/about')->assertOk()->getContent();
    expect(substr_count($html, "gtag('config', 'G-ABC1234567')"))->toBe(1)
        ->and(substr_count($html, "'dataLayer','GTM-ABC1234'"))->toBe(1)
        ->and(substr_count($html, 'ns.html?id=GTM-ABC1234'))->toBe(1);
    expect($this->get('/login')->getContent())->not->toContain('googletagmanager.com');
});
