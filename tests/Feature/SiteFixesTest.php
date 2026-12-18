<?php

use App\Mail\NewLeadNotification;
use App\Models\BlogPost;
use App\Models\Lead;
use App\Models\Page;
use App\Models\Project;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Dom\HTMLDocument;
use Dom\XPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->create(['is_active' => true]);
    $this->admin->assignRole('Super Admin');
});

/** Submit a page's form the way a browser would: by the button that was pressed. */
function pressButton(string $html, string $xpath): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
    $find = new XPath($dom);
    $find->registerNamespace('h', 'http://www.w3.org/1999/xhtml');
    $button = $find->query($xpath)->item(0);
    $id = $button->getAttribute('form');
    $form = $id ? $dom->getElementById($id) : $button->closest('form');
    $fields = [];
    foreach ($form?->querySelectorAll('input[name]') ?? [] as $input) {
        if ($input->getAttribute('type') !== 'checkbox' || $input->hasAttribute('checked')) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return ['action' => $form?->getAttribute('action'), 'fields' => $fields];
}

test('in the project editor, the image button removes only the image and Save still saves', function () {
    Storage::fake('public');
    $project = Project::create(['title' => 'Tower', 'slug' => 'tower', 'status' => 'published']);
    $media = $project->addMedia(UploadedFile::fake()->image('a.jpg'))->toMediaCollection('gallery');
    $html = $this->actingAs($this->admin)->get(route('admin.projects.edit', $project))->assertOk()->getContent();

    $save = pressButton($html, '//h:button[contains(., "Save Project")]');
    expect($save['action'])->toBe(route('admin.projects.update', $project))->and($save['fields']['_method'])->toBe('put');

    $remove = pressButton($html, '//h:button[@aria-label="Remove this image"]');
    expect($remove['action'])->toBe(route('admin.projects.gallery.destroy', [$project, $media->id]))->and($remove['fields']['_method'])->toBe('delete');
    $this->post($remove['action'], $remove['fields'])->assertRedirect();
    expect($project->fresh()->getMedia('gallery'))->toHaveCount(0)->and(Project::find($project->id))->not->toBeNull();
});

test('featured can be switched off in every editor', function (string $type) {
    $model = ['projects' => Project::class, 'services' => Service::class, 'blog' => BlogPost::class][$type];
    $record = $model::create(['title' => 'A', 'slug' => 'a', 'status' => 'draft', 'is_featured' => true]);
    $html = $this->actingAs($this->admin)->get(route("admin.{$type}.edit", $record))->assertOk()->getContent();
    expect($html)->toContain('type="hidden" name="is_featured" value="0"');

    $this->put(route("admin.{$type}.update", $record), ['title' => 'A', 'slug' => 'a', 'status' => 'draft', 'is_featured' => '0'])->assertSessionHasNoErrors();
    expect($record->fresh()->is_featured)->toBeFalse();
})->with(['projects', 'services', 'blog']);

test('the sitemap lists published content with the real address', function () {
    Project::create(['title' => 'Live', 'slug' => 'live-project', 'status' => 'published']);
    Project::create(['title' => 'Draft', 'slug' => 'draft-project', 'status' => 'draft']);
    Page::create(['title' => 'CMS', 'slug' => 'cms-page', 'status' => 'published']);

    $response = $this->get('https://accopakistan.com/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml');
    $urls = collect(simplexml_load_string($response->getContent())->url)->map(fn ($u) => (string) $u->loc);
    expect($response->getContent())->toContain('https://accopakistan.com/projects/live-project', 'https://accopakistan.com/cms-page')
        ->not->toContain('draft-project')->not->toContain('localhost');
    $this->actingAs($this->admin)->get('/admin/seo')->assertOk()->assertSee('Always up to date');
});

test('a contact message is saved and emailed without a queue worker', function () {
    Mail::fake();
    Queue::fake();
    Setting::set('email', 'office@example.com');
    $this->post('/contact', ['name' => 'Ali', 'email' => 'ali@example.com', 'message' => 'Hello'])->assertSessionHas('status');

    Mail::assertSent(NewLeadNotification::class, fn ($mail) => $mail->hasTo('office@example.com') && $mail->hasReplyTo('ali@example.com'));
    Mail::assertNothingQueued();
    expect(Lead::count())->toBe(1);
});

test('a mail problem never loses the lead or shows an error', function () {
    Setting::set('email', 'office@example.com');
    Mail::shouldReceive('to')->andThrow(new RuntimeException('mail server down'));
    $this->post('/contact', ['name' => 'Ali', 'email' => 'ali@example.com', 'message' => 'Hello'])->assertRedirect()->assertSessionHas('status');
    expect(Lead::count())->toBe(1);
});
