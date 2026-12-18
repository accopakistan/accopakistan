<?php

namespace App\Support;

use App\Models\BlogPost;
use App\Models\JobPosting;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

/** Structured data (schema.org) that tells search engines what a page is about. */
class Schema
{
    /** Only facts that the page itself shows. */
    public static function forPage(mixed $record, string $url, string $description, ?string $image): ?array
    {
        $publisher = ['@id' => url('/').'#organization'];

        $data = match (true) {
            $record instanceof BlogPost => [
                '@type' => 'BlogPosting',
                'headline' => $record->title,
                'datePublished' => $record->published_at?->toIso8601String(),
                'dateModified' => $record->updated_at?->toIso8601String(),
                'author' => $record->author ? ['@type' => 'Person', 'name' => $record->author->name] : $publisher,
                'publisher' => $publisher,
                'mainEntityOfPage' => $url,
            ],
            $record instanceof Project => [
                '@type' => 'CreativeWork',
                'name' => $record->title,
                'genre' => $record->category?->name,
                'creator' => $publisher,
                'dateModified' => $record->updated_at?->toIso8601String(),
                'locationCreated' => $record->location ? ['@type' => 'Place', 'name' => $record->location] : null,
            ],
            $record instanceof JobPosting && $record->status === 'open' => [
                '@type' => 'JobPosting',
                'title' => $record->title,
                'datePosted' => $record->created_at?->toDateString(),
                'hiringOrganization' => $publisher,
                'jobLocation' => ['@type' => 'Place', 'address' => array_filter(['@type' => 'PostalAddress', 'addressLocality' => $record->location, 'addressCountry' => 'PK'])],
            ],
            default => null,
        };

        return $data ? array_filter(['@context' => 'https://schema.org', ...$data, 'url' => $url, 'description' => $description, 'image' => $image]) : null;
    }

    public static function site(): array
    {
        $name = Setting::get('site_name', config('app.name'));
        $logo = Setting::get('logo_dark') ?: Setting::get('logo');
        $id = url('/').'#organization';

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                array_filter([
                    '@type' => ['Organization', 'GeneralContractor'],
                    '@id' => $id,
                    'name' => $name,
                    'url' => url('/'),
                    'description' => Setting::get('default_meta_description'),
                    'logo' => $logo ? url(Storage::disk('public')->url($logo)) : null,
                    'image' => $logo ? url(Storage::disk('public')->url($logo)) : null,
                    'telephone' => preg_replace('/[^+0-9]/', '', (string) Setting::get('phone')),
                    'email' => Setting::get('email'),
                    'address' => self::address((string) Setting::get('address')),
                    'areaServed' => ['@type' => 'Country', 'name' => 'Pakistan'],
                    'sameAs' => array_values(array_filter(array_map(
                        fn ($key) => Setting::get($key),
                        ['facebook_url', 'instagram_url', 'linkedin_url', 'youtube_url', 'twitter_url'],
                    ), fn ($link) => is_string($link) && preg_match('~^https?://[^/]+/.+~', $link))),
                ]),
                ['@type' => 'WebSite', '@id' => url('/').'#website', 'url' => url('/'), 'name' => $name, 'publisher' => ['@id' => $id], 'inLanguage' => 'en'],
            ],
        ];
    }

    public static function breadcrumbs(array $crumbs): array
    {
        $items = [[__('Home'), route('home')]];
        foreach ($crumbs as $label => $url) {
            $items[] = [(string) $label, $url];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect($items)->map(fn ($item, $i) => array_filter([
                '@type' => 'ListItem', 'position' => $i + 1, 'name' => $item[0], 'item' => $item[1],
            ]))->all(),
        ];
    }

    public static function faqs(iterable $faqs): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => collect($faqs)->map(fn ($faq) => [
                '@type' => 'Question',
                'name' => $faq['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['answer']],
            ])->values()->all(),
        ];
    }

    /** Safe inside a script tag, whatever the text holds. */
    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    /** "Office 2, Bigcity Plaza, Gulberg-III, Lahore, Pakistan" */
    private static function address(string $text): ?array
    {
        $parts = array_map('trim', explode(',', $text));
        if (count($parts) < 3 || strcasecmp(end($parts), 'Pakistan') !== 0) {
            return $text ? ['@type' => 'PostalAddress', 'streetAddress' => $text] : null;
        }

        return [
            '@type' => 'PostalAddress',
            'streetAddress' => implode(', ', array_slice($parts, 0, -2)),
            'addressLocality' => $parts[count($parts) - 2],
            'addressCountry' => 'PK',
        ];
    }
}
