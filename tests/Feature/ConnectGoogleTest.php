<?php

use App\Console\Commands\AddAnalyticsNotice;
use App\Models\LiveChange;
use App\Models\Setting;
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

test('the analytics notice is added once and keeps the existing policy', function () {
    $this->seed(RolePermissionSeeder::class);
    User::factory()->create(['is_active' => true])->assignRole('Super Admin');
    Setting::set('privacy_policy_content', 'Our own policy.', 'legal', 'text');

    $this->artisan('site:add-analytics-notice')->assertSuccessful();
    $this->artisan('site:add-analytics-notice')->assertSuccessful();

    expect(Setting::get('privacy_policy_content'))->toBe("Our own policy.\n\n".AddAnalyticsNotice::NOTICE)->and(LiveChange::count())->toBe(1);
    $this->get('/privacy-policy')->assertOk()->assertSee('Our own policy.')->assertSee('Google Analytics');
});
