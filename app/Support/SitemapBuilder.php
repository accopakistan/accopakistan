<?php

namespace App\Support;

use App\Models\BlogPost;
use App\Models\Page;
use App\Models\Project;
use App\Models\Service;
use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\Tags\Url;

class SitemapBuilder
{
    public function build(): Sitemap
    {
        $sitemap = Sitemap::create();

        foreach ([
            ['route' => 'home', 'priority' => 1.0],
            ['route' => 'about', 'priority' => 0.8],
            ['route' => 'services.index', 'priority' => 0.9],
            ['route' => 'projects.index', 'priority' => 0.9],
            ['route' => 'blog.index', 'priority' => 0.7],
            ['route' => 'careers.index', 'priority' => 0.6],
            ['route' => 'faqs.index', 'priority' => 0.5],
            ['route' => 'contact', 'priority' => 0.7],
            ['route' => 'privacy', 'priority' => 0.2],
            ['route' => 'terms', 'priority' => 0.2],
        ] as $entry) {
            $sitemap->add(
                Url::create(route($entry['route']))
                    ->setPriority($entry['priority'])
                    ->setChangeFrequency(Url::CHANGE_FREQUENCY_WEEKLY)
            );
        }

        foreach (PageSeo::categories() as $category) {
            $sitemap->add(
                Url::create(route('projects.index', ['category' => $category->slug]))
                    ->setPriority(0.8)
                    ->setChangeFrequency(Url::CHANGE_FREQUENCY_WEEKLY)
            );
        }

        Page::published()->get()->each(function (Page $page) use ($sitemap) {
            $sitemap->add($this->withImage(
                Url::create(route('page.show', $page))
                    ->setLastModificationDate($page->updated_at)
                    ->setPriority(0.6),
                $page
            ));
        });

        Service::published()->get()->each(function (Service $service) use ($sitemap) {
            $sitemap->add($this->withImage(
                Url::create(route('services.show', $service))
                    ->setLastModificationDate($service->updated_at)
                    ->setPriority(0.7),
                $service
            ));
        });

        Project::published()->get()->each(function (Project $project) use ($sitemap) {
            $sitemap->add($this->withImage(
                Url::create(route('projects.show', $project))
                    ->setLastModificationDate($project->updated_at)
                    ->setPriority(0.7),
                $project
            ));
        });

        BlogPost::published()->get()->each(function (BlogPost $post) use ($sitemap) {
            $sitemap->add($this->withImage(
                Url::create(route('blog.show', $post))
                    ->setLastModificationDate($post->updated_at)
                    ->setPriority(0.6),
                $post
            ));
        });

        return $sitemap;
    }

    private function withImage(Url $url, Page|Service|Project|BlogPost $record): Url
    {
        $image = $record->featuredImageUrl();

        return $image ? $url->addImage(url($image), title: $record->title) : $url;
    }
}
