<?php

use App\Models\LiveChange;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

test('the acco.com.pk projects are imported once, with images', function () {
    $this->seed(RolePermissionSeeder::class);
    User::factory()->create(['is_active' => true])->assignRole('Super Admin');
    foreach (['healthcare', 'commercial', 'residential'] as $slug) {
        ProjectCategory::create(['name' => ucfirst($slug), 'slug' => $slug]);
    }
    Storage::fake('public');
    $picture = UploadedFile::fake()->image('p.png', 2000, 1000);
    $items = File::json(database_path('data/acco-com-pk-projects.json'));
    $broken = $items[0]['image'];
    Http::fake([
        $broken => Http::sequence()->push('not an image')->whenEmpty(Http::response(file_get_contents($picture->getPathname()))),
        '*' => Http::response(file_get_contents($picture->getPathname())),
    ]);

    $this->artisan('site:import-projects')->assertSuccessful();
    expect(Project::count())->toBe(0);

    // One broken image does not stop the rest, and a second run repairs it.
    $this->artisan('site:import-projects --apply')->assertFailed();
    expect(Project::published()->count())->toBe(count($items));
    $this->artisan('site:import-projects --apply')->assertSuccessful();
    expect(Project::count())->toBe(count($items))->and(LiveChange::where('status', 'applied')->count())->toBe(count($items));

    foreach (Project::with('seo', 'category')->get() as $project) {
        $image = $project->getFirstMedia('featured_image');
        expect($image->mime_type)->toBe('image/jpeg')->and($project->completion_date)->toBeNull()
            ->and($project->category)->not->toBeNull()->and($project->seo->description)->not->toBeEmpty();
        expect(getimagesizefromstring(Storage::disk('public')->get($image->getPathRelativeToRoot()))[0])->toBe(1600);
    }
    $this->get('/projects/general-hospital-swat')->assertOk()->assertSee('illustrative visualisation')->assertDontSee('var /*');
});
