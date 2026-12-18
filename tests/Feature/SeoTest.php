<?php

use App\Models\BlogPost;
use App\Models\LiveChange;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\Setting;
use App\Models\User;
use App\Support\LightImage;
use App\Support\Schema;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->category = ProjectCategory::create(['name' => 'Healthcare', 'slug' => 'healthcare']);
    ProjectCategory::create(['name' => 'Industrial', 'slug' => 'industrial']);
    $this->project = Project::create(['title' => 'City Hospital', 'slug' => 'city-hospital', 'status' => 'published', 'project_category_id' => $this->category->id, 'excerpt' => 'A hospital.', 'location' => 'Lahore']);
});

function headTag(string $html, string $pattern): ?string
{
    return preg_match($pattern, $html, $m) ? html_entity_decode($m[1], ENT_QUOTES) : null;
}

const CANONICAL = '/rel="canonical" href="([^"]+)/';
const ROBOTS = '/name="robots" content="([^"]+)/';
const TITLE = '/<title>([^<]+)/';

test('every public page has its own title, description, canonical address and valid structured data', function () {
    $titles = $descriptions = [];
    foreach (['/', '/about', '/services', '/projects', '/projects?category=healthcare', '/blog', '/careers', '/contact', '/faqs', '/privacy-policy', '/terms', '/projects/city-hospital'] as $path) {
        $html = $this->get($path)->assertOk()->getContent();
        $titles[] = $title = headTag($html, TITLE);
        $descriptions[] = $description = headTag($html, '/name="description" content="([^"]+)/');
        expect(mb_strlen($title))->toBeLessThanOrEqual(65)->and(mb_strlen($description))->toBeLessThanOrEqual(165)
            ->and(headTag($html, CANONICAL))->toBe(rtrim('http://localhost'.$path, '/'))
            ->and(headTag($html, ROBOTS))->toStartWith('index,follow');
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $blocks);
        expect($blocks[1])->not->toBeEmpty();
        foreach ($blocks[1] as $json) {
            expect(json_decode($json, true))->toBeArray()->toHaveKey('@context');
        }
    }
    expect(array_unique($titles))->toHaveCount(count($titles))->and(array_unique($descriptions))->toHaveCount(count($descriptions));
});

test('page texts can be changed in the settings', function () {
    Setting::set('seo_about_title', 'Our Story', 'seo_pages');
    expect(headTag($this->get('/about')->getContent(), TITLE))->toStartWith('Our Story');
    $admin = User::factory()->create(['is_active' => true])->assignRole('Super Admin');
    $this->actingAs($admin)->get(route('admin.settings.edit', 'seo_pages'))->assertOk()->assertSee('Our Story');
});

test('empty or unknown categories, filters, error and login pages stay out of the index', function () {
    foreach (['/projects?category=industrial', '/projects?category=nope', '/blog?category=x', '/login'] as $path) {
        expect(headTag($this->get($path)->assertOk()->getContent(), ROBOTS))->toStartWith('noindex');
    }
    expect(headTag($this->get('/projects/missing')->assertNotFound()->getContent(), ROBOTS))->toBe('noindex,follow');
});

test('later list pages have their own address and title', function () {
    foreach (range(1, 12) as $i) {
        Project::create(['title' => "P{$i}", 'slug' => "p{$i}", 'status' => 'published']);
    }
    $html = $this->get('/projects?page=2')->assertOk()->getContent();
    expect(headTag($html, CANONICAL))->toBe('http://localhost/projects?page=2')->and(headTag($html, TITLE))->toContain('Page 2');
});

test('www, public and index.php addresses lead to the one real address', function () {
    $this->get('http://www.localhost/about?a=1')->assertStatus(301)->assertRedirect('http://localhost/about?a=1');
    foreach (['/public/index.php' => '/public/about', '/index.php' => '/index.php/about'] as $script => $uri) {
        $this->call('GET', 'http://localhost'.$uri.'?a=1', [], [], [], ['SCRIPT_NAME' => $script, 'SCRIPT_FILENAME' => '/srv'.$script, 'PHP_SELF' => $script, 'REQUEST_URI' => $uri.'?a=1', 'QUERY_STRING' => 'a=1'])
            ->assertStatus(301)->assertRedirect('http://localhost/about?a=1');
    }
    $this->get('http://localhost/about')->assertOk();
});

test('articles are marked as articles and hostile text cannot leave the structured data', function () {
    BlogPost::create(['title' => 'Bad </script><script>alert(1)</script>', 'slug' => 'bad', 'status' => 'published', 'published_at' => now()->subDay(), 'content' => '<p>x</p>']);
    $html = $this->get('/blog/bad')->assertOk()->getContent();
    expect($html)->toContain('"BlogPosting"')->toContain('og:type" content="article"')->not->toContain('<script>alert(1)');
});

test('the sitemap lists filled categories and leaves empty ones out', function () {
    $this->get('/sitemap.xml')->assertOk()->assertSee('category=healthcare', false)->assertDontSee('category=industrial', false);
});

test('the address becomes structured data', function () {
    Setting::set('address', 'Office 2, Bigcity Plaza, Gulberg-III, Lahore, Pakistan');
    expect(Schema::site()['@graph'][0]['address'])->toMatchArray(['streetAddress' => 'Office 2, Bigcity Plaza, Gulberg-III', 'addressLocality' => 'Lahore', 'addressCountry' => 'PK']);
});

test('heavy pictures get a light copy and keep the original', function () {
    Storage::fake('public');
    $public = storage_path('framework/testing/public-'.uniqid());
    File::makeDirectory($public, 0755, true);
    app()->usePublicPath($public);

    $noise = imagecreatetruecolor(1800, 900);
    for ($i = 0; $i < 60000; $i++) {
        imagesetpixel($noise, random_int(0, 1799), random_int(0, 899), random_int(0, 0xFFFFFF));
    }
    ob_start();
    imagepng($noise);
    Storage::disk('public')->put('settings/My Big.png', $png = ob_get_clean());
    Storage::disk('public')->put('settings/small.png', 'tiny');

    expect(LightImage::url('settings/My Big.png'))->toContain('My Big.png')
        ->and(LightImage::make('settings/My Big.png', 800))->toBeTrue()
        ->and(LightImage::make('settings/My Big.png', 800))->toBeFalse()
        ->and(LightImage::make('settings/small.png', 800))->toBeFalse();
    $url = LightImage::url('settings/My Big.png', 800);
    expect($url)->toContain('/light/my-big-')->toEndWith('-800.webp')
        ->and(getimagesize($public.'/light/'.basename($url))[0])->toBe(800)
        ->and(Storage::disk('public')->get('settings/My Big.png'))->toBe($png);
    File::deleteDirectory($public);
});

test('the SEO command sets texts, removes only the internal notes, and can be undone', function () {
    User::factory()->create(['is_active' => true])->assignRole('Super Admin');
    Storage::fake('public');
    $body = '<p>Real text.</p>';
    $project = Project::create(['title' => 'Al Kausar', 'slug' => 'al-kausar-hospital-complete-hospital-design', 'status' => 'published',
        'content' => $body."\n<h2>SEO Details</h2>\n<p><strong>SEO Title:</strong> X | Y</p>\n<p><strong>Meta Description:</strong> Z.</p>\n\n<p>After <a href=\"https://www.accopakistan.com/services\">us</a></p>"]);

    $this->artisan('site:apply-seo')->assertSuccessful();
    expect(LiveChange::count())->toBe(0);
    $this->artisan('site:apply-seo --apply')->assertSuccessful();
    expect($project->fresh()->content)->toBe($body."\n\n<p>After <a href=\"/services\">us</a></p>")
        ->and($project->fresh()->seo->title)->toBe('Al Kausar Hospital Design, Mandi Bahauddin')
        ->and(Setting::get('default_og_image'))->toBe('settings/acco-share.png');
    $changes = LiveChange::where('status', 'applied')->count();
    $this->artisan('site:apply-seo --apply')->assertSuccessful();
    expect($changes)->toBe(2)->and(LiveChange::count())->toBe(2);
});
