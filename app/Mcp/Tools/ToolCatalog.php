<?php

namespace App\Mcp\Tools;

use App\LiveEditor\ContentTypes;
use App\LiveEditor\DesignStore;
use App\LiveEditor\LiveEditor;
use App\LiveEditor\LiveEditorException;
use App\Models\JobApplication;
use App\Models\LiveChange;
use App\Models\Menu;
use App\Models\Setting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class ToolCatalog
{
    public function __construct(private LiveEditor $editor, private DesignStore $design) {}

    /** @return LiveTool[] */
    public function tools(): array
    {
        $types = ContentTypes::names();
        $type = fn (JsonSchema $s) => $s->string()->enum($types)->required();
        $id = fn (JsonSchema $s) => $s->integer()->min(1)->required();

        return [
            // ----- Reading -----
            $this->read('site_overview', 'Start here. Shows the site address, every content type with its editable fields and how many records it has, the menus, and changes waiting for approval.',
                fn () => [], fn () => $this->overview()),

            $this->read('list_content', 'List records of one content type, with id, title and whether visitors can see it.',
                fn ($s) => ['type' => $type($s), 'search' => $s->string()->description('Text to look for in the title or name.'), 'limit' => $s->integer()->min(1)->max(100), 'offset' => $s->integer()->min(0)],
                fn (Request $r) => $this->listContent($r)),

            $this->read('get_content', 'Read every field of one record, including its SEO fields and image. Read a record before editing it.',
                fn ($s) => ['type' => $type($s), 'id' => $id($s)],
                fn (Request $r) => $this->details($r->get('type'), $this->int($r, 'id'))),

            $this->read('list_settings', 'List site settings with current values: contact details, social links, homepage texts, about page, awards, page banners and more. Without a group it returns only the group names.',
                fn ($s) => ['group' => $s->string()->enum(array_keys(config('site-settings')))],
                fn (Request $r) => $this->settings($r->get('group'))),

            $this->read('list_media', 'List images that can be used with set_image. To use a new photo, the admin uploads it in the Media Library first.',
                fn ($s) => ['search' => $s->string()->description('Part of the file name.'), 'limit' => $s->integer()->min(1)->max(100), 'offset' => $s->integer()->min(0)],
                fn (Request $r) => $this->media($r)),

            $this->read('get_custom_css', 'Read the live custom CSS. It is loaded after the main stylesheet on every public page.',
                fn () => [], fn () => ['css' => $this->design->css()]),

            $this->read('list_templates', 'List the page templates that can be edited, and which ones already have a live edit.',
                fn () => [], fn () => array_map(fn ($name) => [
                    'template' => $name,
                    'edited_live' => $this->design->override($name) !== null,
                    'newer_version_in_git' => $this->design->isStale($name),
                ], $this->design->templateNames())),

            $this->read('get_template', 'Read the current source of one page template (Laravel Blade).',
                fn ($s) => ['template' => $s->string()->enum($this->design->templateNames())->required()],
                fn (Request $r) => ['template' => $r->get('template'), 'source' => $this->design->template((string) $r->get('template'))]),

            $this->read('list_changes', 'List recent changes made through Claude and their status: pending (waiting for approval), applied, rejected, undone or failed.',
                fn ($s) => ['status' => $s->string()->enum(['pending', 'applied', 'rejected', 'undone', 'failed']), 'limit' => $s->integer()->min(1)->max(50)],
                fn (Request $r) => LiveChange::with('user')->when($r->get('status'), fn ($q, $status) => $q->where('status', $status))
                    ->latest('id')->limit($this->int($r, 'limit', 20, 50))->get()->map(fn ($c) => $this->describe($c))->all()),

            // ----- Writing -----
            $this->write('create_content', 'Create a record. It is created hidden (draft or inactive) unless you set the field that publishes it, in which case it waits for approval. See site_overview for the fields of each type.',
                fn ($s) => ['type' => $type($s), 'fields' => $s->object()->description('Field names and values.')->required()],
                fn (Request $r) => $this->editor->createContent($r->user(), (string) $r->get('type'), $this->fields($r))),

            $this->write('update_content', 'Change fields of an existing record. Ordinary edits go live immediately. Publishing, changing a live page\'s slug, or adding embeds waits for approval. Send only the fields to change; a list field is replaced as a whole.',
                fn ($s) => ['type' => $type($s), 'id' => $id($s), 'fields' => $s->object()->description('Only the fields to change.')->required()],
                fn (Request $r) => $this->editor->updateContent($r->user(), (string) $r->get('type'), $this->int($r, 'id'), $this->fields($r))),

            $this->write('delete_content', 'Ask to delete a service, project, blog post, page or job posting. Always waits for approval and can be undone. For other types, set is_active to false instead.',
                fn ($s) => ['type' => $type($s), 'id' => $id($s)],
                fn (Request $r) => $this->editor->deleteContent($r->user(), (string) $r->get('type'), $this->int($r, 'id'))),

            $this->write('update_seo', 'Set the search title, description or keywords of a service, project, blog post, page or job posting. Goes live immediately.',
                fn ($s) => ['type' => $type($s), 'id' => $id($s),
                    'title' => $s->string()->description('Ideally under 60 characters.'),
                    'description' => $s->string()->description('Ideally under 160 characters.'),
                    'keywords' => $s->string()->description('Comma separated.')],
                fn (Request $r) => $this->editor->updateSeo($r->user(), (string) $r->get('type'), $this->int($r, 'id'), Arr::except($r->all(), ['type', 'id']))),

            $this->write('update_setting', 'Change one text or number setting from list_settings. Goes live immediately, except settings that add code to the site or redirect enquiries.',
                fn ($s) => ['key' => $s->string()->required(), 'value' => $s->string()->required()],
                fn (Request $r) => $this->editor->updateSetting($r->user(), (string) $r->get('key'), is_scalar($r->get('value')) ? (string) $r->get('value') : throw new LiveEditorException('value must be text.'))),

            $this->write('set_image', 'Replace the main image of a record, or an image setting such as hero_image. Use media_id for an existing image, or prompt to generate a new one (takes up to a minute). Goes live immediately. Photos of people and client logos cannot be generated.',
                fn ($s) => [
                    'type' => $s->string()->enum([...ContentTypes::withImages(), 'setting'])->required(),
                    'id' => $s->integer()->description('Record id. Leave out for type "setting".'),
                    'key' => $s->string()->description('Setting key, only for type "setting".'),
                    'media_id' => $s->integer(),
                    'prompt' => $s->string()->description('A specific visual description: building type, place, light, "architectural photography".'),
                ],
                fn (Request $r) => $this->setImage($r)),

            $this->write('update_custom_css', 'Replace the whole custom CSS. Read it first and send the complete new version. Always waits for approval, with a preview for the admin. Public page styles are scoped under ".site".',
                fn ($s) => ['css' => $s->string()->required()],
                fn (Request $r) => $this->editor->updateCss($r->user(), (string) $r->get('css'))),

            $this->write('update_template', 'Replace one page template. Send the complete new source. You can change HTML, classes, order and __(\'text\'), but not add new PHP, Blade logic or scripts. The page is test-rendered first, then waits for approval. Prefer CSS or content edits when they are enough.',
                fn ($s) => ['template' => $s->string()->enum($this->design->templateNames())->required(), 'source' => $s->string()->required()],
                fn (Request $r) => $this->editor->updateTemplate($r->user(), (string) $r->get('template'), (string) $r->get('source'))),

            $this->write('undo_change', 'Undo an applied change by its change_id, or withdraw one that is still pending. Refuses if someone edited the same thing afterwards.',
                fn ($s) => ['change_id' => $s->integer()->min(1)->required()],
                fn (Request $r) => $this->editor->undo(LiveChange::find($this->int($r, 'change_id')) ?? throw new LiveEditorException('No change with that id.'))),
        ];
    }

    private function read(string $name, string $description, \Closure $schema, \Closure $handler): LiveTool
    {
        return new LiveTool($name, $description, true, $schema, $handler);
    }

    private function write(string $name, string $description, \Closure $schema, \Closure $handler): LiveTool
    {
        return new LiveTool($name, $description, false, $schema, fn (Request $r) => $this->describe($handler($r)));
    }

    private function describe(LiveChange $change): array
    {
        $pending = $change->status === LiveChange::PENDING;

        return array_filter([
            'change_id' => $change->id,
            'status' => $change->status,
            'summary' => $change->summary,
            'why_approval_is_needed' => $pending ? $change->reason : null,
            'next_step' => $pending ? 'NOT live yet. Tell the user to review and approve it at '.route('admin.live-changes.show', $change) : null,
            'record_id' => $change->action === 'create' ? ($change->after['id'] ?? null) : null,
            'image_url' => $change->action === 'image' ? ($change->after['url'] ?? null) : null,
            'error' => $change->error,
            'when' => $change->created_at?->toDateTimeString(),
        ], fn ($v) => $v !== null);
    }

    private function overview(): array
    {
        return [
            'site' => Setting::get('site_name', config('app.name')),
            'url' => url('/'),
            'content_types' => collect(ContentTypes::all())->map(fn (array $t) => array_filter([
                'records' => $t['model']::count(),
                'fields' => array_keys($t['fields']),
                'required_to_create' => $t['required'],
                'visible_to_visitors_when' => $t['live'] ?: 'always',
                'notes' => $t['notes'] ?? null,
            ]))->all(),
            'menus' => Menu::get(['id', 'name', 'location'])->toArray(),
            'pending_approvals' => LiveChange::where('status', LiveChange::PENDING)->count(),
            'approvals_page' => route('admin.live-changes.index'),
        ];
    }

    private function listContent(Request $r): array
    {
        $type = (string) $r->get('type');
        $model = ContentTypes::get($type)['model'];
        $column = collect(['title', 'name', 'question', 'client_name'])->first(fn ($c) => isset(ContentTypes::get($type)['fields'][$c]));
        $query = $model::query()->when($column && $r->get('search'), fn ($q) => $q->where($column, 'like', '%'.addcslashes((string) $r->get('search'), '%_\\').'%'));

        return [
            'total' => $query->count(),
            'records' => $query->orderBy('id')->offset($this->int($r, 'offset', 0))->limit($this->int($r, 'limit', 50, 100))->get()
                ->map(fn (Model $m) => array_filter([
                    'id' => $m->getKey(),
                    'title' => ContentTypes::label($m),
                    'slug' => $m->slug ?? null,
                    'parent_id' => $m->page_id ?? $m->menu_id ?? null,
                    'visible' => ContentTypes::isLive($type, $m),
                ], fn ($v) => $v !== null))->all(),
        ];
    }

    private function details(mixed $type, int $id): array
    {
        $type = (string) $type;
        $record = ContentTypes::find($type, $id);
        $definition = ContentTypes::get($type);

        return array_filter([
            'id' => $id,
            'visible' => ContentTypes::isLive($type, $record),
            'fields' => Arr::only($record->toArray(), array_keys($definition['fields'])),
            'seo' => method_exists($record, 'seo') ? $record->seo?->only(['title', 'description', 'keywords']) : null,
            'image_url' => isset($definition['image']) ? ($record->getFirstMediaUrl($definition['image']) ?: null) : null,
        ], fn ($v) => $v !== null);
    }

    private function settings(?string $group): array
    {
        $schema = config('site-settings');

        if ($group === null) {
            return ['groups' => array_keys($schema)];
        }
        if (! isset($schema[$group])) {
            throw new LiveEditorException('Unknown group. Use one of: '.implode(', ', array_keys($schema)).'.');
        }

        return collect($schema[$group])->map(fn (array $meta, string $key) => [
            'key' => $key, 'label' => $meta['label'], 'type' => $meta['type'],
            'value' => Setting::get($key, $meta['default'] ?? null),
        ])->values()->all();
    }

    private function media(Request $r): array
    {
        $query = Media::query()->where('model_type', '!=', JobApplication::class)->where('mime_type', 'like', 'image/%')
            ->when($r->get('search'), fn ($q, $search) => $q->where('file_name', 'like', '%'.addcslashes((string) $search, '%_\\').'%'));

        return [
            'total' => $query->count(),
            'images' => $query->latest('id')->offset($this->int($r, 'offset', 0))->limit($this->int($r, 'limit', 40, 100))->get()
                ->map(fn (Media $m) => ['media_id' => $m->id, 'file' => $m->file_name, 'used_by' => Str::headline(class_basename($m->model_type)), 'url' => $m->getUrl()])->all(),
        ];
    }

    private function setImage(Request $r): LiveChange
    {
        $type = (string) $r->get('type');

        return $this->editor->setImage($r->user(), $type,
            $type === 'setting' ? (string) $r->get('key') : $this->int($r, 'id'),
            $r->get('media_id') === null ? null : $this->int($r, 'media_id'),
            $r->get('prompt') === null ? null : (string) $r->get('prompt'));
    }

    private function fields(Request $r): array
    {
        $fields = $r->get('fields');

        // Some clients send nested objects as a JSON string.
        if (is_string($fields)) {
            $fields = json_decode($fields, true);
        }
        if (! is_array($fields) || array_is_list($fields)) {
            throw new LiveEditorException('"fields" must be an object of field names and values.');
        }

        return $fields;
    }

    private function int(Request $r, string $key, ?int $default = null, int $max = PHP_INT_MAX): int
    {
        $value = $r->get($key) ?? $default;

        if (Validator::make([$key => $value], [$key => 'required|integer|min:0'])->fails()) {
            throw new LiveEditorException("\"{$key}\" must be a whole number.");
        }

        return min((int) $value, $max);
    }
}
