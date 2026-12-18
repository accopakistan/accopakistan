<?php

namespace App\View\Components;

use App\Models\BlogPost;
use App\Models\Setting;
use App\Support\LightImage;
use App\Support\PageSeo;
use App\Support\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\Component;
use Illuminate\View\View;

class SeoMeta extends Component
{
    /** Google cuts off longer titles. */
    private const TITLE_LENGTH = 65;

    public string $metaTitle;

    public string $metaDescription;

    public ?string $metaKeywords;

    public string $canonicalUrl;

    public string $robots;

    public ?string $ogImage;

    public ?array $schemaJson;

    public bool $isArticle;

    public function __construct(
        public mixed $seoable = null,
        public ?string $title = null,
        public ?string $description = null,
        bool $noindex = false,
    ) {
        $siteName = (string) Setting::get('site_name', config('app.name'));
        $seo = $seoable?->seo;
        $page = new PageSeo(request());

        $this->metaTitle = ($noindex ? null : ($seo?->title ?: $page->title))
            ?: $this->title
            ?: ($seoable?->title ?? $seoable?->name ?? null)
            ?: $siteName;

        $full = "{$this->metaTitle} | {$siteName}";
        if (! str_contains($this->metaTitle, $siteName) && mb_strlen($full) <= self::TITLE_LENGTH) {
            $this->metaTitle = $full;
        }

        $this->metaDescription = $this->plain(($noindex ? null : ($seo?->description ?: $page->description))
            ?: $this->description
            ?: ($seoable?->excerpt ?? null)
            ?: (string) Setting::get('default_meta_description', ''));

        $this->metaKeywords = $seo?->keywords;
        $this->canonicalUrl = $seo?->canonical_url ?: $page->canonical;
        $this->robots = match (true) {
            $noindex, ! $page->index => 'noindex,follow',
            (bool) $seo?->robots => $seo->robots,
            default => 'index,follow,max-image-preview:large',
        };
        $this->isArticle = $seoable instanceof BlogPost;

        $featuredImage = ($seoable !== null && method_exists($seoable, 'featuredImageUrl'))
            ? $seoable->featuredImageUrl()
            : null;

        $ogImage = $seo?->og_image ?: $featuredImage ?: Setting::get('default_og_image');

        $this->ogImage = match (true) {
            ! $ogImage => null,
            str_starts_with($ogImage, 'http') => $ogImage,
            str_starts_with($ogImage, '/') => url($ogImage),
            default => url(Storage::disk('public')->exists($ogImage) ? LightImage::url($ogImage) : Storage::disk('public')->url($ogImage)),
        };
        $this->schemaJson = $seo?->schema_json ?: Schema::forPage($seoable, $this->canonicalUrl, $this->metaDescription, $this->ogImage);
    }

    public function render(): View
    {
        return view('components.seo-meta');
    }

    private function plain(string $text): string
    {
        $text = Str::squish(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));

        return mb_strlen($text) <= 165 ? $text : rtrim(Str::limit($text, 157, '', preserveWords: true), ' ,;:—–-').'…';
    }
}
