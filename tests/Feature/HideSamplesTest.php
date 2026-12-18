<?php

use App\Models\BlogPost;
use App\Models\LiveChange;
use App\Models\Project;
use App\Models\Service;
use App\Models\Setting;
use App\Models\TeamMember;
use App\Models\Testimonial;
use App\Models\User;
use Database\Seeders\DefaultSettingsSeeder;
use Database\Seeders\RolePermissionSeeder;

test('only untouched samples are hidden, and each can be undone', function () {
    $this->seed([RolePermissionSeeder::class, DefaultSettingsSeeder::class]);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('Super Admin');

    $sample = Project::create(['title' => 'Blue Horizon Business Tower', 'slug' => 'a', 'client' => 'Zenith Business Park', 'status' => 'published']);
    $edited = Project::create(['title' => 'Willowgate Residences', 'slug' => 'b', 'client' => 'A Real Client', 'status' => 'published']);
    $real = Project::create(['title' => 'FFJ Hospital', 'slug' => 'c', 'status' => 'published']);
    $quote = Testimonial::create(['client_name' => 'Farhan Ali', 'quote' => 'Every villa in the Willowgate development stays cooler.', 'is_active' => true]);
    $sameName = Testimonial::create(['client_name' => 'Kamran Sheikh', 'quote' => 'A genuine quote.', 'is_active' => true]);
    $person = TeamMember::create(['name' => 'Ahmed Khan', 'position' => 'Site Engineer', 'is_active' => true]);
    $post = BlogPost::create(['title' => 'P', 'slug' => 'p', 'status' => 'published', 'content' => '<p>From our landmark projects—such as the Al-Shifa Hospital expansion—to clinics.</p>']);
    Setting::set('award2_title', 'Our Real Award', 'awards');

    $this->artisan('site:hide-samples')->assertSuccessful();
    expect(LiveChange::count())->toBe(0)->and($sample->fresh()->status)->toBe('published');

    $this->artisan('site:hide-samples --apply')->assertSuccessful();
    expect($sample->fresh()->status)->toBe('draft')->and($quote->fresh()->is_active)->toBeFalse();
    expect($edited->fresh()->status)->toBe('published')->and($real->fresh()->status)->toBe('published');
    expect($sameName->fresh()->is_active)->toBeTrue()->and($person->fresh()->is_active)->toBeTrue();
    expect($post->fresh()->content)->toBe('<p>From hospital projects to clinics.</p>');
    expect(Setting::get('award1_title'))->toBe('')->and(Setting::get('award2_title'))->toBe('Our Real Award');

    $count = LiveChange::count();
    $this->artisan('site:hide-samples --apply');
    expect(LiveChange::count())->toBe($count);

    $change = LiveChange::where('summary', 'like', '%Blue Horizon%')->first();
    $this->actingAs($admin)->post("/admin/live-changes/{$change->id}/undo")->assertSessionHasNoErrors();
    expect($sample->fresh()->status)->toBe('published');
});

test('the homepage leaves out the awards figure when it is zero', function () {
    $this->seed(DefaultSettingsSeeder::class);
    $this->get('/')->assertSee('Awards Won');
    Setting::set('awards_won', '0', 'homepage', 'integer');
    $this->get('/')->assertOk()->assertDontSee('Awards Won')->assertSee('Happy Clients');
});

test('sample claims are reworded and localhost links repaired', function () {
    $this->seed([RolePermissionSeeder::class, DefaultSettingsSeeder::class]);
    User::factory()->create(['is_active' => true])->assignRole('Super Admin');
    $service = Service::create(['title' => 'S', 'slug' => 's', 'status' => 'published',
        'content' => '<p>See our <a href="http://localhost/ACCOPakistan/public/projects">projects page</a> or <a href="http://localhost/ACCOPakistan/public">home</a>, <a href="http://localhost:8000/about">about</a>. <a href="https://www.pec.org.pk/">PEC</a></p>',
        'faqs' => [['question' => 'Q', 'answer' => 'It varies by project size, but our larger commercial projects have involved coordinating over 40 subcontractors across structure, facade, and MEP fit-out under a single point of accountability.']]]);
    $service->saveSeo(['title' => 'S', 'schema_json' => ['url' => 'http://localhost/ACCOPakistan/public/services/s', 'provider' => ['url' => 'http://localhost/ACCOPakistan/public']]]);
    config(['app.url' => 'https://accopakistan.com/']);

    $this->artisan('site:hide-samples --apply')->assertSuccessful();
    $service->refresh();
    expect($service->content)->toBe('<p>See our <a href="/projects">projects page</a> or <a href="/">home</a>, <a href="/about">about</a>. <a href="https://www.pec.org.pk/">PEC</a></p>');
    expect($service->faqs[0]['answer'])->not->toContain('40 subcontractors')->toStartWith('It varies by project size');
    expect($service->seo()->first()->schema_json)->toBe(['url' => 'https://accopakistan.com/services/s', 'provider' => ['url' => 'https://accopakistan.com']]);
});
