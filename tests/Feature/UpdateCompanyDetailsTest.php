<?php

use App\Models\Client;
use App\Models\Faq;
use App\Models\LiveChange;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;

test('the company year is corrected and missing details are added once', function () {
    $this->seed(RolePermissionSeeder::class);
    User::factory()->create(['is_active' => true])->assignRole('Super Admin');
    Storage::fake('public');
    Setting::set('intro_content', 'ACCO is a firm. Since 2009, we have delivered over 100 projects.', 'homepage', 'text');
    Setting::set('story1_year', '2009', 'story');
    Setting::set('facebook_url', 'https://www.facebook.com/own/', 'social');
    Setting::set('projects_completed', '300+', 'homepage', 'string');
    $service = Service::create(['title' => 'Design', 'slug' => 'design', 'status' => 'published', 'content' => '<p>Founded in 2009, ACCO has grown. A 2009 building code applies.</p>']);
    $faq = Faq::create(['question' => 'How long?', 'answer' => 'ACCO Private Limited was founded in 2009 and has grown.', 'is_active' => true]);

    $this->artisan('site:update-company')->assertSuccessful();
    expect(LiveChange::count())->toBe(0);
    $this->artisan('site:update-company --apply')->assertSuccessful();

    expect(Setting::get('intro_content'))->toBe('ACCO is a firm. Registered in 2004, we have delivered over 100 projects.')
        ->and(Setting::get('story1_year'))->toBe('2004')
        ->and(Setting::get('facebook_url'))->toBe('https://www.facebook.com/own/')
        ->and(Setting::get('projects_completed'))->toBe('300+')
        ->and($service->fresh()->content)->toBe('<p>Registered in 2004, ACCO has grown. A 2009 building code applies.</p>')
        ->and($faq->fresh()->answer)->toBe('ACCO Private Limited was registered in 2004 and has grown.')
        ->and(Client::where('is_active', true)->count())->toBe(15);
    Client::all()->each(fn ($client) => expect($client->logoUrl())->not->toBeNull());

    $changes = LiveChange::count();
    $this->artisan('site:update-company --apply')->assertSuccessful();
    expect(LiveChange::count())->toBe($changes)->and(Client::count())->toBe(15);

    $this->get('/')->assertOk()->assertSee('alt="Descon"', false)->assertSee('PEC Registration: 7659 C3');
    $this->get('/faqs')->assertOk()->assertSee('grey structure and turnkey');
});
