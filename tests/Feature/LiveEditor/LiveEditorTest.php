<?php

use App\LiveEditor\DesignStore;
use App\Models\BlogPost;
use App\Models\Faq;
use App\Models\Lead;
use App\Models\LiveChange;
use App\Models\MediaFolder;
use App\Models\Project;
use App\Models\Service;
use App\Models\Setting;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\AiAssistant\ImageGenerationClient;
use Database\Seeders\DefaultSettingsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use phpseclib4\Crypt\RSA;

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, DefaultSettingsSeeder::class]);
    $this->admin = User::factory()->create(['is_active' => true]);
    $this->admin->assignRole('Super Admin');

    $this->designPath = storage_path('framework/testing/live-editor-'.Str::random(8));
    config(['live-editor.design_path' => $this->designPath]);

    // Throwaway signing keys, so tests never depend on keys on disk.
    static $keys;
    $keys ??= (function () {
        $key = RSA::createKey(2048);

        return [$key->toString('PKCS8'), $key->getPublicKey()->toString('PKCS8')];
    })();
    config(['passport.private_key' => $keys[0], 'passport.public_key' => $keys[1]]);
});

afterEach(fn () => File::deleteDirectory($this->designPath));

function rpc($test, string $method, array $params = [], array $headers = [])
{
    return $test->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params],
        ['Accept' => 'application/json, text/event-stream', ...$headers]);
}

/** Call a tool over the real HTTP endpoint and return its decoded answer. */
function tool($test, string $name, array $arguments = []): array
{
    Passport::actingAs($test->admin, ['mcp:use'], 'api');
    $result = rpc($test, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments])->assertOk()->json('result');
    $text = $result['content'][0]['text'];

    return ($result['isError'] ?? false) ? ['error' => $text] : json_decode($text, true);
}

function service(array $attributes = []): Service
{
    return Service::create(['title' => 'Interior Design', 'slug' => 'interior-design', 'excerpt' => 'Old text', 'status' => 'published', ...$attributes]);
}

// ----- Access -----

test('the endpoint refuses visitors and tells Claude where to sign in', function () {
    rpc($this, 'tools/list')->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    $this->get('/mcp')->assertStatus(405);
    // Also for a client that does not ask for JSON: a redirect would break the sign-in.
    $this->post('/mcp')->assertUnauthorized()->assertHeader('WWW-Authenticate');
});

test('a signed-in user without the permission is refused', function (string $role) {
    $user = User::factory()->create(['is_active' => true]);
    if ($role !== 'none') {
        $user->assignRole($role);
    }
    Passport::actingAs($user, ['mcp:use'], 'api');
    rpc($this, 'tools/list')->assertForbidden();
})->with(['none', 'Content Editor', 'Viewer', 'Administrator']);

test('a deactivated admin and a token without the scope are refused', function () {
    Passport::actingAs($this->admin, [], 'api');
    rpc($this, 'tools/list')->assertForbidden();
    $this->admin->update(['is_active' => false]);
    Passport::actingAs($this->admin, ['mcp:use'], 'api');
    rpc($this, 'tools/list')->assertForbidden();
});

test('being logged in to the website does not open the endpoint', function () {
    $this->actingAs($this->admin, 'web');
    rpc($this, 'tools/list')->assertUnauthorized();
});

test('public sign-up is closed', function () {
    $this->get('/register')->assertNotFound();
    $this->post('/register', [])->assertStatus(405);
});

test('only Claude addresses can register as an OAuth client', function () {
    $this->postJson('/oauth/register', ['client_name' => 'Evil', 'redirect_uris' => ['https://evil.example/cb']])->assertStatus(400);
    $this->postJson('/oauth/register', ['client_name' => 'Evil', 'redirect_uris' => ['https://claude.ai.evil.example/cb']])->assertStatus(400);
    $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated();
});

test('the whole sign-in works from registration to a tool call', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', url('/mcp'));
    $server = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();
    $redirect = 'https://claude.ai/api/mcp/auth_callback';
    $client = $this->postJson($server['registration_endpoint'], ['client_name' => 'Claude', 'redirect_uris' => [$redirect]])->json('client_id');

    $verifier = Str::random(64);
    $query = http_build_query([
        'client_id' => $client, 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => 'mcp:use', 'state' => 'abc',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
    ]);
    $this->get('/oauth/authorize?'.$query)->assertRedirect(route('login'));

    $page = $this->actingAs($this->admin, 'web')->get('/oauth/authorize?'.$query)->assertOk()->assertSee('claude.ai');
    preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $m);
    $location = $this->post('/oauth/authorize', ['state' => 'abc', 'client_id' => $client, 'auth_token' => $m[1]])->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith($redirect);
    parse_str(parse_url($location, PHP_URL_QUERY), $callback);
    expect($callback['state'])->toBe('abc');

    $token = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => $redirect,
        'code_verifier' => $verifier, 'code' => $callback['code'],
    ])->assertOk()->json();

    $this->app['auth']->forgetGuards();
    $bearer = ['Authorization' => 'Bearer '.$token['access_token']];
    $names = collect(rpc($this, 'tools/list', [], $bearer)->assertOk()->json('result.tools'))->pluck('name');
    expect($names)->toHaveCount(18)->toContain('site_overview', 'update_content', 'undo_change');

    // "Disconnect Claude" on the website cuts the connection at once.
    $this->app['auth']->forgetGuards();
    $this->actingAs($this->admin, 'web')->get('/admin/live-changes')->assertOk()->assertSee('Disconnect Claude');
    $this->post('/admin/live-changes/disconnect')->assertRedirect();
    $this->app['auth']->forgetGuards();
    rpc($this, 'tools/list', [], $bearer)->assertUnauthorized();
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $token['refresh_token']])->assertStatus(400);
});

// ----- Content -----

test('every read tool answers', function () {
    $service = service();
    expect(tool($this, 'site_overview')['content_types'])->toHaveKeys(['service', 'project', 'blog_post'])->not->toHaveKeys(['lead', 'user']);
    expect(tool($this, 'list_content', ['type' => 'service', 'search' => 'Interior'])['records'][0]['id'])->toBe($service->id);
    expect(tool($this, 'get_content', ['type' => 'service', 'id' => $service->id])['fields']['excerpt'])->toBe('Old text');
    expect(tool($this, 'list_settings')['groups'])->toContain('homepage');
    expect(collect(tool($this, 'list_settings', ['group' => 'homepage']))->pluck('key'))->toContain('hero_heading');
    expect(tool($this, 'list_media'))->toHaveKey('images');
    expect(tool($this, 'get_custom_css'))->toBe(['css' => '']);
    expect(collect(tool($this, 'list_templates'))->pluck('template'))->toContain('site/home');
    expect(tool($this, 'get_template', ['template' => 'site/home'])['source'])->toContain('HERO');
    expect(tool($this, 'list_changes'))->toBe([]);
});

test('leads, users and unknown types or fields are out of reach', function () {
    Lead::create(['name' => 'Secret Person', 'email' => 's@example.com', 'message' => 'x']);
    foreach (['lead', 'user', 'job_application'] as $type) {
        expect(tool($this, 'list_content', ['type' => $type]))->toHaveKey('error');
    }
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => service()->id, 'fields' => ['deleted_at' => null]])['error'])->toContain('Unknown field');
});

test('an ordinary edit is live at once and can be undone', function () {
    $service = service(['benefits' => [['title' => 'A', 'description' => 'B']]]);
    $change = tool($this, 'update_content', ['type' => 'service', 'id' => $service->id, 'fields' => ['excerpt' => 'New text', 'benefits' => [['title' => 'C', 'description' => 'D']]]]);

    expect($change['status'])->toBe('applied');
    $this->get('/services/interior-design')->assertSee('New text');
    expect(tool($this, 'undo_change', ['change_id' => $change['change_id']])['status'])->toBe('undone');
    expect($service->fresh()->excerpt)->toBe('Old text')->and($service->fresh()->benefits)->toBe([['title' => 'A', 'description' => 'B']]);
    expect(tool($this, 'undo_change', ['change_id' => $change['change_id']]))->toHaveKey('error');
});

test('undo refuses to overwrite a later edit by a person', function () {
    $service = service();
    $change = tool($this, 'update_content', ['type' => 'service', 'id' => $service->id, 'fields' => ['excerpt' => 'Claude']]);
    $service->fresh()->update(['excerpt' => 'A person']);
    expect(tool($this, 'undo_change', ['change_id' => $change['change_id']])['error'])->toContain('changed by someone else');
    expect($service->fresh()->excerpt)->toBe('A person');
});

test('publishing waits for approval and Claude cannot approve it', function () {
    $draft = tool($this, 'create_content', ['type' => 'blog_post', 'fields' => ['title' => 'Hello World', 'content' => '<h2>Hi</h2>']]);
    expect($draft['status'])->toBe('applied');
    expect(BlogPost::find($draft['record_id'])->status)->toBe('draft');

    $change = tool($this, 'update_content', ['type' => 'blog_post', 'id' => $draft['record_id'], 'fields' => ['status' => 'published']]);
    expect($change['status'])->toBe('pending')->and($change['next_step'])->toContain('NOT live');
    $this->get('/blog/hello-world')->assertNotFound();

    // The API login must not work on the approval page.
    $this->app['auth']->forgetGuards();
    $this->app['auth']->shouldUse('web');
    $this->post("/admin/live-changes/{$change['change_id']}/approve")->assertRedirect(route('login'));
    expect(BlogPost::find($draft['record_id'])->status)->toBe('draft');

    $this->actingAs($this->admin, 'web');
    $this->get("/admin/live-changes/{$change['change_id']}")->assertOk()->assertSee('Approve and make live');
    $this->post("/admin/live-changes/{$change['change_id']}/approve")->assertSessionHasNoErrors()->assertRedirect();
    $this->get('/blog/hello-world')->assertOk();
    $this->post("/admin/live-changes/{$change['change_id']}/approve")->assertSessionHasErrors('change');
});

test('creating something already published waits too', function () {
    expect(tool($this, 'create_content', ['type' => 'faq', 'fields' => ['question' => 'Q?', 'answer' => 'A', 'is_active' => true]])['status'])->toBe('pending');
    expect(Faq::count())->toBe(0);
});

test('rejected changes never apply', function () {
    $change = tool($this, 'create_content', ['type' => 'faq', 'fields' => ['question' => 'Q?', 'answer' => 'A', 'is_active' => true]]);
    $this->actingAs($this->admin, 'web')->post("/admin/live-changes/{$change['change_id']}/reject")->assertRedirect();
    $this->post("/admin/live-changes/{$change['change_id']}/approve")->assertSessionHasErrors('change');
    expect(Faq::count())->toBe(0);
});

test('deleting waits, then can be restored', function () {
    $project = Project::create(['title' => 'Tower', 'slug' => 'tower', 'status' => 'published']);
    $change = tool($this, 'delete_content', ['type' => 'project', 'id' => $project->id]);
    expect($change['status'])->toBe('pending')->and(Project::find($project->id))->not->toBeNull();

    $this->actingAs($this->admin, 'web')->post("/admin/live-changes/{$change['change_id']}/approve");
    expect(Project::find($project->id))->toBeNull();
    $this->post("/admin/live-changes/{$change['change_id']}/undo")->assertSessionHasNoErrors();
    expect(Project::find($project->id))->not->toBeNull();

    $faq = Faq::create(['question' => 'Q', 'answer' => 'A', 'is_active' => true]);
    expect(tool($this, 'delete_content', ['type' => 'faq', 'id' => $faq->id]))->toHaveKey('error');
});

test('code hidden in content needs approval', function (string $html) {
    $service = service();
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => $service->id, 'fields' => ['content' => $html]])['status'])->toBe('pending');
    expect($service->fresh()->content)->toBeNull();
})->with([
    '<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '<img/src=x/onerror=alert(1)>', '<a href="java&#115;cript:alert(1)">x</a>',
    "<a href=\"java\nscript:alert(1)\">x</a>", '<iframe src="https://example.com"></iframe>', '<svg/onload=alert(1)>',
]);

test('normal formatting does not need approval', function () {
    $html = '<h2>On site</h2><p>One = two. <a href="https://example.com/?on=1">Link</a></p><table><tr><td>1</td></tr></table>';
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => service()->id, 'fields' => ['content' => $html]])['status'])->toBe('applied');
});

test('changing the address of a live page waits', function () {
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => service()->id, 'fields' => ['slug' => 'interiors']])['status'])->toBe('pending');
});

test('bad values are refused with a reason', function () {
    $id = service()->id;
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => $id, 'fields' => ['status' => 'live']]))->toHaveKey('error');
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => $id, 'fields' => ['title' => '']]))->toHaveKey('error');
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => $id, 'fields' => ['comparison_table' => ['title' => 'No rows']]]))->toHaveKey('error');
    expect(tool($this, 'update_content', ['type' => 'service', 'id' => 999, 'fields' => ['title' => 'x']]))->toHaveKey('error');
    expect(tool($this, 'create_content', ['type' => 'menu_item', 'fields' => ['menu_id' => 999, 'title' => 'x']]))->toHaveKey('error');
    expect(LiveChange::count())->toBe(0);
});

test('seo and settings can be changed and undone', function () {
    $service = service();
    $seo = tool($this, 'update_seo', ['type' => 'service', 'id' => $service->id, 'title' => 'Best Interiors']);
    $this->get('/services/interior-design')->assertSee('Best Interiors', false);
    tool($this, 'undo_change', ['change_id' => $seo['change_id']]);
    expect($service->seo()->first()->title)->toBeNull();

    $old = Setting::get('hero_heading');
    $change = tool($this, 'update_setting', ['key' => 'hero_heading', 'value' => 'We Build Pakistan']);
    $this->get('/')->assertSee('We Build Pakistan');
    tool($this, 'undo_change', ['change_id' => $change['change_id']]);
    expect(Setting::get('hero_heading'))->toBe($old);

    expect(tool($this, 'update_setting', ['key' => 'email', 'value' => 'thief@example.com'])['status'])->toBe('pending');
    expect(tool($this, 'update_setting', ['key' => 'google_tag_manager_id', 'value' => 'GTM-X'])['status'])->toBe('pending');
    expect(tool($this, 'update_setting', ['key' => 'app_key', 'value' => 'x']))->toHaveKey('error');
});

test('images can be replaced and undone', function () {
    Storage::fake('public');
    $service = service();
    $service->addMedia(UploadedFile::fake()->image('old.jpg'))->toMediaCollection('featured_image');
    $library = MediaFolder::create(['name' => 'General', 'slug' => 'general'])
        ->addMedia(UploadedFile::fake()->image('new.jpg'))->toMediaCollection('files');

    $change = tool($this, 'set_image', ['type' => 'service', 'id' => $service->id, 'media_id' => $library->id]);
    expect($change['status'])->toBe('applied')->and($service->fresh()->getFirstMedia('featured_image')->file_name)->toBe('new.jpg');
    expect(tool($this, 'undo_change', ['change_id' => $change['change_id']])['status'])->toBe('undone');
    expect($service->fresh()->getFirstMedia('featured_image')->file_name)->toBe('old.jpg');
    Storage::disk('public')->assertExists($service->fresh()->getFirstMedia('featured_image')->getPathRelativeToRoot());

    $picture = UploadedFile::fake()->image('g.png');
    $this->mock(ImageGenerationClient::class)->shouldReceive('generate')->once()
        ->andReturn(['data' => file_get_contents($picture->getPathname()), 'mime_type' => 'image/png']);
    expect(tool($this, 'set_image', ['type' => 'setting', 'key' => 'hero_image', 'prompt' => 'A tower at dusk'])['status'])->toBe('applied');
    expect(Setting::get('hero_image'))->toStartWith('settings/hero_image-');
});

test('faces and logos cannot be generated', function () {
    Http::fake();
    $member = TeamMember::create(['name' => 'Real Person', 'is_active' => true]);
    expect(tool($this, 'set_image', ['type' => 'team_member', 'id' => $member->id, 'prompt' => 'a smiling man'])['error'])->toContain('must be real');
    Http::assertNothingSent();
});

// ----- Design -----

test('css waits for approval, previews, goes live and can be undone', function () {
    $css = '.site .hero__title { color: gold; }';
    $change = tool($this, 'update_custom_css', ['css' => $css]);
    expect($change['status'])->toBe('pending');
    $this->get('/')->assertDontSee('color: gold', false);

    $this->actingAs($this->admin, 'web');
    $this->get("/admin/live-changes/{$change['change_id']}/preview")->assertOk()->assertSee('color: gold', false);
    $this->get('/')->assertDontSee('color: gold', false);
    $this->post("/admin/live-changes/{$change['change_id']}/approve")->assertSessionHasNoErrors();
    $this->get('/')->assertSee('color: gold', false);
    $this->post("/admin/live-changes/{$change['change_id']}/undo")->assertSessionHasNoErrors();
    $this->get('/')->assertDontSee('color: gold', false);
});

test('dangerous css is refused', function (string $css) {
    expect(tool($this, 'update_custom_css', ['css' => $css]))->toHaveKey('error');
})->with([
    '</style><script>alert(1)</script>', '@import "https://evil.example/x.css";', 'a{background:url(https://evil.example/x)}',
    'a{background:url(//evil.example/x)}', 'a{background:\75rl(https://evil.example/x)}', 'a{background:u/**/rl("https://evil.example")}',
    'a{background:image-set("https://evil.example/x" 1x)}', 'a{color:red',
]);

test('css may use files from this site', function () {
    expect(tool($this, 'update_custom_css', ['css' => ".site a{background:url('/storage/settings/a.png')}"])['status'])->toBe('pending');
});

test('a template edit waits, previews, goes live and can be undone', function () {
    $source = str_replace("{{ __('Our Values') }}", "{{ __('What We Believe') }}", tool($this, 'get_template', ['template' => 'site/about'])['source']);
    $change = tool($this, 'update_template', ['template' => 'site/about', 'source' => $source]);
    expect($change['status'])->toBe('pending');
    $this->get('/about')->assertSee('Our Values');

    $this->actingAs($this->admin, 'web');
    $this->get("/admin/live-changes/{$change['change_id']}/preview")->assertOk()->assertSee('What We Believe');
    $this->get('/about')->assertSee('Our Values');
    $this->post("/admin/live-changes/{$change['change_id']}/approve")->assertSessionHasNoErrors();
    $this->get('/about')->assertSee('What We Believe')->assertDontSee('Our Values');
    $this->post("/admin/live-changes/{$change['change_id']}/undo")->assertSessionHasNoErrors();
    $this->get('/about')->assertSee('Our Values');
});

test('pages with forms can be edited without a browser session', function (string $name) {
    // Must be the first request of the test: a page visit would hide the problem.
    $source = File::get(resource_path("views/{$name}.blade.php"));
    expect(tool($this, 'update_template', ['template' => $name, 'source' => $source."\n<!-- note -->"])['status'] ?? null)->toBe('pending');
})->with(['site/contact', 'site/partials/contact-form', 'layouts/partials/site-header']);

test('every editable template passes its own safety check unchanged', function () {
    $store = app(DesignStore::class);
    foreach ($store->templateNames() as $name) {
        $store->checkTemplate($name, $store->gitTemplate($name));
    }
    expect(true)->toBeTrue();
});

test('templates cannot gain code', function (string $payload) {
    $source = File::get(resource_path('views/site/about.blade.php'));
    expect(tool($this, 'update_template', ['template' => 'site/about', 'source' => $source.$payload]))->toHaveKey('error');
    expect(LiveChange::count())->toBe(0);
})->with([
    '<?php system("id"); ?>', '<?= config("app.key") ?>', '@php phpinfo(); @endphp', '{{ config("app.key") }}', '{!! env("DB_PASSWORD") !!}',
    '{{ __(config("app.key")) }}', '{{ __(\'a\').config(\'app.key\') }}', '{{ $x->__(\'system\') }}', '@include(\'admin.users.index\')',
    '{{ App\Models\Setting::get(\'email\') . env(\'APP_KEY\') }}', '<script>alert(1)</script>', '<img src=x onerror=alert(1)>',
    '<iframe src="https://evil.example"></iframe>', '@if(true)', '<x-dynamic-component :component="\'admin-layout\'" />',
]);

test('only listed templates can be read or written', function () {
    foreach (['layouts/site', '../../.env', 'admin/layouts/app', 'site/../../../.env'] as $name) {
        expect(tool($this, 'get_template', ['template' => $name]))->toHaveKey('error');
        expect(tool($this, 'update_template', ['template' => $name, 'source' => 'x']))->toHaveKey('error');
    }
});

test('the design switch falls back to the Git version', function () {
    app(DesignStore::class)->writeCss('.x{color:red}');
    $this->get('/')->assertSee('.x{color:red}', false);
    config(['live-editor.design_enabled' => false]);
    $this->get('/')->assertDontSee('.x{color:red}', false);
});

test('the approval pages need the approve permission', function () {
    $user = User::factory()->create(['is_active' => true]);
    $user->assignRole('Administrator');
    $this->actingAs($user, 'web')->get('/admin/live-changes')->assertForbidden();
    $this->actingAs($this->admin, 'web')->get('/admin')->assertOk()->assertSee('Claude Changes');
});
