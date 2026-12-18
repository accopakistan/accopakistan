<?php

namespace App\Support;

use App\Models\ProjectCategory;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Search texts of pages that are not database records: home, lists, categories. */
class PageSeo
{
    public ?string $title = null;

    public ?string $description = null;

    public bool $index = true;

    public string $canonical;

    public function __construct(Request $request)
    {
        $route = (string) $request->route()?->getName();
        $key = str_replace('.index', '', $route);
        $query = [];

        if ($route === 'projects.index' && $request->filled('category')) {
            $slug = $request->string('category')->toString();
            if (self::categories()->contains('slug', $slug)) {
                $query['category'] = $slug;
                $key = 'projects_'.str_replace('-', '_', $slug);
            } else {
                $this->index = false;
            }
        }
        // Article filters only repeat the article list.
        if ($route === 'blog.index' && ($request->filled('category') || $request->filled('tag'))) {
            $this->index = false;
        }

        $this->title = self::text($key, 'title');
        $this->description = self::text($key, 'description');

        if (str_ends_with($route, '.index') && ($page = $request->integer('page')) > 1) {
            $query['page'] = $page;
            $this->title = $this->title ? "{$this->title} – Page {$page}" : null;
            $this->description = $this->description ? "Page {$page}. {$this->description}" : null;
        }

        $this->canonical = $request->url().($query ? '?'.http_build_query($query) : '');
    }

    /** Project categories that have something to show. */
    public static function categories(): Collection
    {
        return ProjectCategory::whereHas('projects', fn ($q) => $q->published())->orderBy('name')->get();
    }

    private static function text(string $page, string $field): ?string
    {
        $key = "seo_{$page}_{$field}";

        return Setting::get($key) ?: config("site-settings.seo_pages.{$key}.default");
    }
}
