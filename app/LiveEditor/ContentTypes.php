<?php

namespace App\LiveEditor;

use App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The single list of what Claude may touch. Leads, job applications, users and
 * roles are left out on purpose: they hold personal data or control access.
 */
class ContentTypes
{
    private const PAIRS = 'list of objects with "title" and "description"';

    public static function all(): array
    {
        $url = ['nullable', 'string', 'max:255', 'regex:~^(https?://|/|#|mailto:|tel:)~i'];
        $text = ['nullable', 'string', 'max:255'];
        $long = ['nullable', 'string', 'max:200000'];
        $bool = ['boolean'];
        $order = ['integer', 'min:0'];
        $status = [Rule::in(['draft', 'published'])];
        $excerpt = ['nullable', 'string', 'max:1000'];

        return [
            'service' => ['model' => Models\Service::class, 'live' => ['status' => 'published'], 'image' => 'featured_image', 'required' => ['title'], 'fields' => [
                'title' => ['string', 'max:255'], 'slug' => ['string'], 'icon' => ['nullable', 'string', 'max:100'],
                'hero_tagline' => $text, 'excerpt' => $excerpt, 'content' => $long,
                'benefits' => ['nullable', 'array'], 'process_steps' => ['nullable', 'array'],
                'comparison_table' => ['nullable', 'array'], 'faqs' => ['nullable', 'array'],
                'status' => $status, 'is_featured' => $bool, 'order' => $order,
            ], 'nested' => [
                'benefits.*.title' => ['required', 'string'], 'benefits.*.description' => ['present', 'nullable', 'string'],
                'process_steps.*.title' => ['required', 'string'], 'process_steps.*.description' => ['present', 'nullable', 'string'],
                'comparison_table.title' => ['nullable', 'string'], 'comparison_table.headers' => ['array'],
                'comparison_table.rows' => ['required_with:comparison_table', 'array'], 'comparison_table.rows.*' => ['array'],
                'faqs.*.question' => ['required', 'string'], 'faqs.*.answer' => ['required', 'string'],
            ], 'notes' => 'content is HTML without an <h1>. benefits and process_steps: '.self::PAIRS.'. faqs: list of {question, answer}. comparison_table: {title, headers: [..], rows: [[..]]}.'],

            'project' => ['model' => Models\Project::class, 'live' => ['status' => 'published'], 'image' => 'featured_image', 'required' => ['title'], 'fields' => [
                'title' => ['string', 'max:255'], 'slug' => ['string'],
                'project_category_id' => ['nullable', 'integer', 'exists:project_categories,id'],
                'client' => $text, 'location' => $text, 'completion_date' => ['nullable', 'date'],
                'project_value' => $text, 'area' => $text, 'scope' => $long, 'features' => $long,
                'milestones' => ['nullable', 'array'], 'services_involved' => ['nullable', 'array'],
                'excerpt' => $excerpt, 'content' => $long, 'status' => $status, 'is_featured' => $bool, 'order' => $order,
            ], 'nested' => [
                'milestones.*.title' => ['required', 'string'], 'milestones.*.date' => ['present', 'nullable', 'string'],
                'services_involved.*' => ['string'],
            ], 'notes' => 'content is HTML or plain text without an <h1>. milestones: list of {title, date}. services_involved: list of service titles.'],

            'blog_post' => ['model' => Models\BlogPost::class, 'live' => ['status' => 'published'], 'image' => 'featured_image', 'required' => ['title'], 'fields' => [
                'title' => ['string', 'max:255'], 'slug' => ['string'],
                'blog_category_id' => ['nullable', 'integer', 'exists:blog_categories,id'],
                'excerpt' => $excerpt, 'content' => $long, 'status' => $status,
                'published_at' => ['nullable', 'date'], 'is_featured' => $bool,
            ], 'notes' => 'content is HTML without an <h1>; <h2> headings build the table of contents. published_at may be in the future to schedule (UTC).'],

            'page' => ['model' => Models\Page::class, 'live' => ['status' => 'published'], 'image' => 'featured_image', 'required' => ['title'], 'fields' => [
                'title' => ['string', 'max:255'], 'slug' => ['string'], 'excerpt' => $excerpt, 'status' => $status,
            ], 'notes' => 'The body of a page is made of page_block records.'],

            'page_block' => ['model' => Models\PageBlock::class, 'live' => ['is_active' => true], 'required' => ['page_id', 'type', 'data'], 'fields' => [
                'page_id' => ['integer', 'exists:pages,id'], 'type' => [Rule::in(['heading_text', 'image', 'cta', 'gallery'])],
                'data' => ['array'], 'order' => $order, 'is_active' => $bool,
            ], 'nested' => ['data.button_url' => $url, 'data.url' => $url, 'data.images' => ['array'], 'data.images.*' => ['string', 'regex:~^(https?://|/)~i']],
                'notes' => 'data by type: heading_text {heading, body}; image {url, alt, caption}; cta {heading, button_text, button_url}; gallery {images: [urls]}.'],

            'faq' => ['model' => Models\Faq::class, 'live' => ['is_active' => true], 'required' => ['question', 'answer'], 'fields' => [
                'question' => ['string', 'max:255'], 'answer' => ['string', 'max:3000'], 'category' => ['nullable', 'string', 'max:100'],
                'order' => $order, 'is_active' => $bool,
            ]],

            'testimonial' => ['model' => Models\Testimonial::class, 'live' => ['is_active' => true], 'image' => 'photo', 'required' => ['client_name', 'quote'], 'fields' => [
                'client_name' => ['string', 'max:255'], 'client_position' => $text, 'company' => $text, 'quote' => ['string', 'max:2000'],
                'rating' => ['nullable', 'integer', 'between:1,5'], 'project_id' => ['nullable', 'integer', 'exists:projects,id'],
                'order' => $order, 'is_active' => $bool,
            ], 'notes' => 'Only real quotes from real clients. Never invent one.'],

            'client' => ['model' => Models\Client::class, 'live' => ['is_active' => true], 'image' => 'logo', 'required' => ['name'], 'fields' => [
                'name' => ['string', 'max:255'], 'website_url' => $url, 'order' => $order, 'is_active' => $bool,
            ]],

            'team_member' => ['model' => Models\TeamMember::class, 'live' => ['is_active' => true], 'image' => 'photo', 'required' => ['name'], 'fields' => [
                'name' => ['string', 'max:255'], 'position' => $text, 'department' => $text, 'bio' => ['nullable', 'string', 'max:2000'],
                'linkedin_url' => $url, 'twitter_url' => $url, 'order' => $order, 'is_active' => $bool,
            ]],

            'job_posting' => ['model' => Models\JobPosting::class, 'live' => ['status' => 'open'], 'required' => ['title', 'status'], 'fields' => [
                'title' => ['string', 'max:255'], 'slug' => ['string'], 'department' => $text, 'location' => $text,
                'type' => [Rule::in(['full-time', 'part-time', 'contract', 'internship'])],
                'description' => $long, 'requirements' => $long, 'status' => [Rule::in(['open', 'closed'])], 'closing_date' => ['nullable', 'date'],
            ], 'notes' => 'description and requirements are plain text, one paragraph per line.'],

            'menu_item' => ['model' => Models\MenuItem::class, 'live' => ['is_active' => true], 'required' => ['menu_id', 'title'], 'fields' => [
                'menu_id' => ['integer', 'exists:menus,id'], 'title' => ['string', 'max:255'],
                'page_id' => ['nullable', 'integer', 'exists:pages,id'], 'url' => $url, 'target' => [Rule::in(['_self', '_blank'])],
                'order' => $order, 'is_active' => $bool,
            ], 'notes' => 'Only the footer menu is built from these. The header menu is in the template layouts/partials/site-header.'],

            'project_category' => ['model' => Models\ProjectCategory::class, 'live' => [], 'required' => ['name'], 'fields' => [
                'name' => ['string', 'max:255'], 'slug' => ['string'], 'order' => $order,
            ]],

            'blog_category' => ['model' => Models\BlogCategory::class, 'live' => [], 'required' => ['name'], 'fields' => [
                'name' => ['string', 'max:255'], 'slug' => ['string'], 'order' => $order,
            ]],
        ];
    }

    public static function get(string $type): array
    {
        return self::all()[$type]
            ?? throw new LiveEditorException("Unknown type \"{$type}\". Use one of: ".implode(', ', self::names()).'.');
    }

    public static function names(): array
    {
        return array_keys(self::all());
    }

    public static function withImages(): array
    {
        return array_keys(array_filter(self::all(), fn (array $t) => isset($t['image'])));
    }

    public static function find(string $type, int $id): Model
    {
        return self::get($type)['model']::find($id)
            ?? throw new LiveEditorException("No {$type} with id {$id}.");
    }

    public static function label(Model $record): string
    {
        return (string) ($record->title ?? $record->name ?? $record->question ?? $record->client_name ?? '#'.$record->getKey());
    }

    /** Is this record visible to site visitors? */
    public static function isLive(string $type, Model $record): bool
    {
        foreach (self::get($type)['live'] as $field => $value) {
            if ($record->{$field} !== $value) {
                return false;
            }
        }

        return true;
    }

    public static function canSoftDelete(string $type): bool
    {
        return method_exists(self::get($type)['model'], 'bootSoftDeletes');
    }

    /** Validate fields with the same limits as the admin forms. */
    public static function validate(string $type, array $fields, ?Model $record = null): array
    {
        $definition = self::get($type);
        $rules = $definition['fields'];

        if ($unknown = array_diff(array_keys($fields), array_keys($rules))) {
            throw new LiveEditorException('Unknown field(s) for '.$type.': '.implode(', ', $unknown).'. Allowed: '.implode(', ', array_keys($rules)).'.');
        }

        if ($fields === []) {
            throw new LiveEditorException('No fields were given.');
        }

        if (isset($rules['slug'])) {
            $table = (new $definition['model'])->getTable();
            $rules['slug'] = ['string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique($table, 'slug')->ignore($record?->getKey())];
        }

        foreach ($rules as $field => $rule) {
            if (! $record && in_array($field, $definition['required'], true)) {
                array_unshift($rule, 'required');
            } else {
                array_unshift($rule, 'sometimes');
                if ($record && in_array($field, $definition['required'], true)) {
                    $rule[] = 'filled';
                }
            }
            $rules[$field] = $rule;
        }

        foreach ($definition['nested'] ?? [] as $field => $rule) {
            if (array_key_exists(strtok($field, '.'), $fields) && $fields[strtok($field, '.')] !== null) {
                $rules[$field] = $rule;
            }
        }

        $validator = Validator::make($fields, $rules);
        if ($validator->fails()) {
            throw new LiveEditorException(implode(' ', $validator->errors()->all()));
        }

        return $fields;
    }
}
