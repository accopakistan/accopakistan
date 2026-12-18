<?php

namespace App\LiveEditor;

use App\Models\JobApplication;
use App\Models\LiveChange;
use App\Models\MediaFolder;
use App\Models\Setting;
use App\Models\User;
use App\Services\AiAssistant\ImageGenerationClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Every change Claude makes goes through here: it is checked, recorded, then
 * either applied at once or held until an admin approves it on the website.
 */
class LiveEditor
{
    public function __construct(
        private DesignStore $design,
        private ImageGenerationClient $images,
    ) {}

    // ----- Requests from Claude -------------------------------------------

    public function createContent(User $user, string $type, array $fields): LiveChange
    {
        $definition = ContentTypes::get($type);

        if (isset($definition['fields']['slug']) && empty($fields['slug'])) {
            $fields['slug'] = $this->uniqueSlug($definition['model'], (string) ($fields['title'] ?? $fields['name'] ?? ''));
        }

        // New records start hidden unless publishing was asked for explicitly.
        if (isset($definition['fields']['is_active'])) {
            $fields['is_active'] ??= false;
        }
        if (isset($definition['fields']['status'])) {
            $fields['status'] ??= $type === 'job_posting' ? 'closed' : 'draft';
        }

        $fields = ContentTypes::validate($type, $fields);
        $record = new $definition['model']($fields);

        return $this->submit($user, 'create', ['type' => $type, 'fields' => $fields],
            "Create {$type} \"".ContentTypes::label($record).'"',
            ContentTypes::isLive($type, $record) ? 'Publishes something new.' : $this->riskReason($fields));
    }

    public function updateContent(User $user, string $type, int $id, array $fields): LiveChange
    {
        $record = ContentTypes::find($type, $id);
        $fields = ContentTypes::validate($type, $fields, $record);
        $wasLive = ContentTypes::isLive($type, $record);
        $changed = (clone $record)->fill($fields);

        $reason = match (true) {
            ! $wasLive && ContentTypes::isLive($type, $changed) => 'Publishes something that was hidden.',
            $wasLive && isset($fields['slug']) && $fields['slug'] !== $record->slug => 'Changes the web address of a live page; old links stop working.',
            default => $this->riskReason($fields),
        };

        return $this->submit($user, 'update', ['type' => $type, 'id' => $id, 'fields' => $fields],
            "Update {$type} \"".ContentTypes::label($record).'": '.implode(', ', array_keys($fields)), $reason,
            Arr::only($record->getRawOriginal(), array_keys($changed->getDirty())));
    }

    public function deleteContent(User $user, string $type, int $id): LiveChange
    {
        $record = ContentTypes::find($type, $id);

        if (! ContentTypes::canSoftDelete($type)) {
            throw new LiveEditorException("A {$type} cannot be deleted from here because it could not be fully restored. Hide it with is_active: false if it has that field, or delete it in the admin panel.");
        }

        return $this->submit($user, 'delete', ['type' => $type, 'id' => $id],
            "Delete {$type} \"".ContentTypes::label($record).'"', 'Removes content from the site.');
    }

    public function updateSeo(User $user, string $type, int $id, array $fields): LiveChange
    {
        $record = ContentTypes::find($type, $id);

        if (! method_exists($record, 'seo')) {
            throw new LiveEditorException("A {$type} has no SEO fields.");
        }

        $limits = ['title' => 255, 'description' => 500, 'keywords' => 255];
        $fields = array_intersect_key($fields, $limits);

        foreach ($fields as $field => $value) {
            if ($value !== null && (! is_string($value) || mb_strlen($value) > $limits[$field])) {
                throw new LiveEditorException("SEO {$field} must be text of at most {$limits[$field]} characters.");
            }
        }
        if ($fields === []) {
            throw new LiveEditorException('Give at least one of: title, description, keywords.');
        }

        return $this->submit($user, 'seo', ['type' => $type, 'id' => $id, 'fields' => $fields],
            "Update SEO of {$type} \"".ContentTypes::label($record).'"');
    }

    public function updateSetting(User $user, string $key, ?string $value): LiveChange
    {
        [$group, $meta] = $this->setting($key);

        if ($meta['type'] === 'image') {
            throw new LiveEditorException("\"{$key}\" is an image. Use set_image with type \"setting\".");
        }
        if ($meta['type'] === 'integer' && ! preg_match('/^\d+\+?$/', (string) $value)) {
            throw new LiveEditorException("\"{$key}\" must be a number.");
        }
        if (mb_strlen((string) $value) > 20000) {
            throw new LiveEditorException('The value is too long.');
        }

        $protected = in_array($key, config('live-editor.protected_settings'), true);

        return $this->submit($user, 'setting', ['key' => $key, 'group' => $group, 'type' => $meta['type'], 'value' => $value],
            "Change setting \"{$meta['label']}\"",
            $protected ? 'This setting can add code to the site or redirect enquiries.' : $this->riskReason(['value' => $value]),
            $this->settingValue($key));
    }

    public function setImage(User $user, string $type, int|string $target, ?int $mediaId, ?string $prompt): LiveChange
    {
        if (($mediaId === null) === ($prompt === null)) {
            throw new LiveEditorException('Give either media_id (an existing image) or prompt (to generate one), not both.');
        }

        if ($type === 'setting') {
            [$group, $meta] = $this->setting((string) $target);
            if ($meta['type'] !== 'image') {
                throw new LiveEditorException("\"{$target}\" is not an image setting.");
            }
            $payload = ['type' => 'setting', 'key' => $target, 'group' => $group];
            $label = $meta['label'];
        } else {
            if (! in_array($type, ContentTypes::withImages(), true)) {
                throw new LiveEditorException("A {$type} has no image.");
            }
            if ($prompt !== null && in_array($type, ['team_member', 'testimonial', 'client'], true)) {
                throw new LiveEditorException('Photos of people and client logos must be real. Upload the file in the admin Media Library, then pass its media_id.');
            }
            $record = ContentTypes::find($type, (int) $target);
            $payload = ['type' => $type, 'id' => $record->getKey()];
            $label = "{$type} \"".ContentTypes::label($record).'"';
        }

        if ($mediaId !== null) {
            $media = Media::find($mediaId);
            if (! $media || $media->model_type === JobApplication::class || ! str_starts_with((string) $media->mime_type, 'image/')) {
                throw new LiveEditorException("No image with media_id {$mediaId}. Use list_media.");
            }
            $payload['media_id'] = $mediaId;
        } else {
            $payload['prompt'] = Str::limit($prompt, 1500, '');
        }

        return $this->submit($user, 'image', $payload, "Change image of {$label}");
    }

    public function updateCss(User $user, string $css): LiveChange
    {
        $this->design->checkCss($css);

        return $this->submit($user, 'css', ['css' => $css], 'Change the custom CSS of the site',
            'Changes the design of the live site.', ['css' => $this->design->css()]);
    }

    public function updateTemplate(User $user, string $name, string $source): LiveChange
    {
        $source = str_replace("\r\n", "\n", $source);
        $this->design->checkTemplate($name, $source);
        $this->design->preview($name, $source);

        return $this->submit($user, 'template', ['template' => $name, 'source' => $source], "Change the template {$name}",
            'Changes the design of the live site.', ['source' => $this->design->override($name)]);
    }

    // ----- Approval, rejection and undo -----------------------------------

    public function approve(LiveChange $change, User $reviewer): LiveChange
    {
        $change = $this->claim($change, LiveChange::PENDING, 'working');
        $change->update(['reviewed_by' => $reviewer->id, 'reviewed_at' => now()]);

        return $this->apply($change);
    }

    public function reject(LiveChange $change, ?User $reviewer = null): LiveChange
    {
        $change = $this->claim($change, LiveChange::PENDING, LiveChange::REJECTED);
        $change->update(['reviewed_by' => $reviewer?->id, 'reviewed_at' => now()]);

        return $change;
    }

    public function undo(LiveChange $change): LiveChange
    {
        if ($change->status === LiveChange::PENDING) {
            return $this->reject($change);
        }

        $change = $this->claim($change, LiveChange::APPLIED, 'working');

        try {
            DB::transaction(fn () => $this->revert($change));
            $change->update(['status' => LiveChange::UNDONE]);
        } catch (Throwable $e) {
            $change->update(['status' => LiveChange::APPLIED]);
            throw $e;
        } finally {
            Cache::forget('settings.all');
        }

        return $change;
    }

    // ----- Internals ------------------------------------------------------

    private function submit(User $user, string $action, array $payload, string $summary, ?string $reason = null, ?array $before = null): LiveChange
    {
        $change = LiveChange::create([
            'user_id' => $user->id,
            'action' => $action,
            'summary' => Str::limit($summary, 490),
            'reason' => $reason,
            'status' => $reason ? LiveChange::PENDING : 'working',
            'payload' => $payload,
            'before' => $before,
        ]);

        return $reason ? $change : $this->apply($change);
    }

    /** Move a change between states atomically, so two clicks can't run it twice. */
    private function claim(LiveChange $change, string $from, string $to): LiveChange
    {
        if (! LiveChange::whereKey($change->id)->where('status', $from)->update(['status' => $to])) {
            throw new LiveEditorException("Change #{$change->id} is already {$change->fresh()?->status}, so this is no longer possible.");
        }

        return $change->fresh();
    }

    private function apply(LiveChange $change): LiveChange
    {
        try {
            DB::transaction(function () use ($change) {
                [$before, $after] = $this->{'apply'.ucfirst($change->action)}($change->payload, $change->before);
                $change->update(['before' => $before, 'after' => $after, 'status' => LiveChange::APPLIED, 'error' => null]);
            });
        } catch (Throwable $e) {
            if (! $e instanceof LiveEditorException) {
                report($e);
                $e = new LiveEditorException('The change could not be applied because of an unexpected error. Nothing was changed.', 0, $e);
            }
            LiveChange::whereKey($change->id)->update(['status' => LiveChange::FAILED, 'error' => Str::limit($e->getMessage(), 900)]);
            throw $e;
        } finally {
            // A rolled-back write may already have refreshed the settings cache.
            Cache::forget('settings.all');
        }

        return $change;
    }

    private function applyCreate(array $p): array
    {
        $fields = ContentTypes::validate($p['type'], $p['fields']);
        $model = ContentTypes::get($p['type'])['model'];
        $record = new $model($this->withDerived($p['type'], $fields));

        if (isset(ContentTypes::get($p['type'])['fields']['order']) && ! isset($fields['order'])) {
            $record->order = ((int) $model::max('order')) + 1;
        }
        $record->save();

        return [null, ['id' => $record->getKey()]];
    }

    private function applyUpdate(array $p, ?array $seen): array
    {
        $record = ContentTypes::find($p['type'], $p['id']);
        $fields = ContentTypes::validate($p['type'], $p['fields'], $record);

        $record->fill($this->withDerived($p['type'], $fields, $record));
        $keys = array_keys($record->getDirty());
        $before = Arr::only($record->getRawOriginal(), $keys);
        $this->assertUnchanged($seen, Arr::only($record->getRawOriginal(), array_keys($seen ?? [])));
        $record->save();

        return [$before, Arr::only($record->fresh()->getRawOriginal(), $keys)];
    }

    private function applyDelete(array $p): array
    {
        ContentTypes::find($p['type'], $p['id'])->delete();

        return [null, ['id' => $p['id']]];
    }

    private function applySeo(array $p): array
    {
        $record = ContentTypes::find($p['type'], $p['id']);
        $before = $this->seoValues($record, array_keys($p['fields']));
        $record->saveSeo($p['fields']);

        return [$before, $p['fields']];
    }

    private function applySetting(array $p, ?array $seen): array
    {
        $before = $this->settingValue($p['key']);
        $this->assertUnchanged($seen, $before);
        Setting::set($p['key'], $p['value'], $p['group'], $p['type']);

        return [$before, ['value' => $p['value']]];
    }

    private function applyImage(array $p): array
    {
        $source = isset($p['media_id']) ? Media::findOrFail($p['media_id']) : null;
        $generated = $source ? null : $this->images->generate($p['prompt']);
        $extension = $source
            ? strtolower(pathinfo($source->file_name, PATHINFO_EXTENSION))
            : match (strtok($generated['mime_type'], ';')) {
                'image/jpeg' => 'jpg',
                'image/webp' => 'webp',
                'image/png' => 'png',
                default => throw new LiveEditorException('The image service returned an unsupported file type.'),
            };

        if ($p['type'] === 'setting') {
            // The old file stays on disk so the change can be undone.
            $before = $this->settingValue($p['key']);
            $path = 'settings/'.$p['key'].'-'.uniqid().'.'.$extension;
            $data = $source ? Storage::disk($source->disk)->get($source->getPathRelativeToRoot()) : $generated['data'];
            Storage::disk('public')->put($path, $data ?? throw new LiveEditorException('The image file is missing on the server.'));
            Setting::set($p['key'], $path, $p['group'], 'image');

            return [$before, ['value' => $path, 'url' => Storage::disk('public')->url($path)]];
        }

        $record = ContentTypes::find($p['type'], $p['id']);
        $collection = ContentTypes::get($p['type'])['image'];

        // Replacing a single image deletes the old file, so keep a copy first.
        $kept = $record->getFirstMedia($collection)?->copy($this->archive(), 'files');
        $media = $source
            ? $source->copy($record, $collection)
            : $record->addMediaFromString($generated['data'])
                ->usingFileName("{$p['type']}-{$record->getKey()}-".uniqid().".{$extension}")
                ->toMediaCollection($collection);

        return [['media_id' => $kept?->id], ['media_id' => $media->id, 'url' => $media->getUrl()]];
    }

    private function applyCss(array $p, ?array $seen): array
    {
        $this->design->checkCss($p['css']);
        $before = ['css' => $this->design->css()];
        $this->assertUnchanged($seen, $before);
        $this->design->writeCss($p['css']);

        return [$before, ['css' => $p['css']]];
    }

    private function applyTemplate(array $p, ?array $seen): array
    {
        $this->design->checkTemplate($p['template'], $p['source']);
        $this->design->preview($p['template'], $p['source']);
        $before = ['source' => $this->design->override($p['template'])];
        $this->assertUnchanged($seen, $before);
        $this->design->writeTemplate($p['template'], $p['source']);

        return [$before, ['source' => $p['source']]];
    }

    private function revert(LiveChange $change): void
    {
        $p = $change->payload;
        $before = $change->before;
        $after = $change->after;

        switch ($change->action) {
            case 'create':
                ContentTypes::find($p['type'], $after['id'])->delete();
                break;

            case 'update':
                $record = ContentTypes::find($p['type'], $p['id']);
                $this->assertUnchanged($after, Arr::only($record->getRawOriginal(), array_keys($after)));
                $record->setRawAttributes(array_merge($record->getAttributes(), $before));
                $record->save();
                break;

            case 'delete':
                $record = ContentTypes::get($p['type'])['model']::withTrashed()->find($p['id'])
                    ?? throw new LiveEditorException('The deleted record no longer exists.');
                $record->restore();
                break;

            case 'seo':
                $record = ContentTypes::find($p['type'], $p['id']);
                $this->assertUnchanged($after, $this->seoValues($record, array_keys($after)));
                $record->saveSeo($before);
                break;

            case 'setting':
                $this->assertUnchanged($after, $this->settingValue($p['key']));
                Setting::set($p['key'], $before['value'], $p['group'], $p['type']);
                break;

            case 'image':
                $this->revertImage($p, $before, $after);
                break;

            case 'css':
                $this->assertUnchanged($after, ['css' => $this->design->css()]);
                $this->design->writeCss($before['css']);
                break;

            case 'template':
                $this->assertUnchanged($after, ['source' => $this->design->override($p['template'])]);
                $this->design->writeTemplate($p['template'], $before['source']);
                break;
        }
    }

    private function revertImage(array $p, array $before, array $after): void
    {
        if ($p['type'] === 'setting') {
            $this->assertUnchanged(['value' => $after['value']], $this->settingValue($p['key']));
            Setting::set($p['key'], $before['value'], $p['group'], 'image');

            return;
        }

        $record = ContentTypes::find($p['type'], $p['id']);
        $collection = ContentTypes::get($p['type'])['image'];
        $this->assertUnchanged(['id' => $after['media_id']], ['id' => $record->getFirstMedia($collection)?->id]);

        if ($before['media_id'] === null) {
            $record->clearMediaCollection($collection);

            return;
        }

        $kept = Media::find($before['media_id'])
            ?? throw new LiveEditorException('The previous image is no longer in the Media Library.');
        $kept->copy($record, $collection);
    }

    private function archive(): MediaFolder
    {
        return MediaFolder::firstOrCreate(['slug' => 'replaced-images'], ['name' => 'Replaced images']);
    }

    /** Refuse to overwrite something a person edited in the meantime. */
    private function assertUnchanged(?array $expected, array $current): void
    {
        foreach ($expected ?? [] as $key => $value) {
            if (array_key_exists($key, $current) && $this->normal($current[$key]) !== $this->normal($value)) {
                throw new LiveEditorException('This was changed by someone else in the meantime, so it was left alone. Look at the current version and try again.');
            }
        }
    }

    /** JSON columns can come back with different spacing or key order. */
    private function normal(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^\s*[\[{]/', $value) && is_array($decoded = json_decode($value, true))) {
            $value = $decoded;
        }
        if (is_array($value)) {
            return json_encode($this->sortKeys($value));
        }

        return $value === null ? null : (string) $value;
    }

    private function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => is_array($item) ? $this->sortKeys($item) : $item, $value);
    }

    private function settingValue(string $key): array
    {
        return ['value' => Setting::where('key', $key)->value('value')];
    }

    private function seoValues(Model $record, array $keys): array
    {
        $seo = $record->seo()->first();

        return collect($keys)->mapWithKeys(fn ($key) => [$key => $seo?->getRawOriginal($key)])->all();
    }

    private function withDerived(string $type, array $fields, ?Model $record = null): array
    {
        if ($type === 'blog_post') {
            if (isset($fields['content'])) {
                $fields['reading_time'] = max(1, (int) ceil(str_word_count(strip_tags($fields['content'])) / 200));
            }
            if (($fields['status'] ?? null) === 'published' && ! array_key_exists('published_at', $fields) && ! $record?->published_at) {
                $fields['published_at'] = now();
            }
        }
        if (! $record && in_array($type, ['blog_post', 'page'], true)) {
            $fields['author_id'] = auth()->id();
        }

        return $fields;
    }

    private function riskReason(array $fields): ?string
    {
        return HtmlRisk::found($fields) ? 'Contains code, an embed or a form.' : null;
    }

    private function setting(string $key): array
    {
        foreach (config('site-settings') as $group => $fields) {
            if (isset($fields[$key])) {
                return [$group, $fields[$key]];
            }
        }

        throw new LiveEditorException("Unknown setting \"{$key}\". Use list_settings.");
    }

    private function uniqueSlug(string $model, string $title): string
    {
        $base = Str::slug($title) ?: 'item';
        $table = (new $model)->getTable();
        $slug = $base;

        for ($i = 2; DB::table($table)->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
