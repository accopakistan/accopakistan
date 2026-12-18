<?php

namespace App\Console\Commands;

use App\LiveEditor\LiveEditor;
use App\Models\BlogPost;
use App\Models\LiveChange;
use App\Models\Page;
use App\Models\Project;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Support\LightImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Puts the search texts of database/data/seo.json on every project, service and
 * article, takes internal SEO notes out of the visible text, replaces the stock
 * share picture and makes light copies of heavy pictures. Text changes can be
 * undone under Admin > Claude Changes.
 */
class ApplySeo extends Command
{
    private const TYPES = ['project' => Project::class, 'service' => Service::class, 'blog_post' => BlogPost::class];

    protected $signature = 'site:apply-seo {--apply : Really change the site; without this it only counts}';

    protected $description = 'Apply search titles and descriptions and clean up for search engines';

    public function handle(LiveEditor $editor): int
    {
        $user = User::permission('live_editor.use')->where('is_active', true)->first();
        if (! $user) {
            $this->error('No active administrator found.');

            return self::FAILURE;
        }

        auth()->setUser($user);
        $apply = $this->option('apply');
        $count = ['texts' => 0, 'cleaned' => 0, 'light' => 0, 'problems' => 0];

        foreach (File::json(database_path('data/seo.json')) as $type => $items) {
            foreach ($items as $slug => $fields) {
                $record = self::TYPES[$type]::with('seo')->firstWhere('slug', $slug);
                if (! $record) {
                    $this->line("- not on this site: {$type} {$slug}");

                    continue;
                }

                try {
                    if ($record->seo?->title !== $fields['title'] || $record->seo?->description !== $fields['description']) {
                        $count['texts']++;
                        $apply && $this->settle($editor, $editor->updateSeo($user, $type, $record->id, $fields), $user);
                    }
                    $content = $this->clean((string) $record->content);
                    if ($content !== (string) $record->content) {
                        $count['cleaned']++;
                        $apply && $this->settle($editor, $editor->updateContent($user, $type, $record->id, ['content' => $content]), $user);
                    }
                } catch (Throwable $e) {
                    $count['problems']++;
                    $this->warn("- problem with {$slug}: ".$e->getMessage());
                }
            }
        }

        if ($apply) {
            $this->sharePicture();
            $count['light'] = $this->lightCopies($count['problems']);
        }

        $this->line(collect($count)->map(fn ($n, $what) => "{$what}: {$n}")->implode(', '));

        return $count['problems'] ? self::FAILURE : self::SUCCESS;
    }

    private function settle(LiveEditor $editor, LiveChange $change, User $user): void
    {
        if ($change->status === LiveChange::PENDING) {
            $editor->approve($change, $user);
        }
    }

    /** Remove the "SEO Details" block only, and send www. links to the real address. */
    private function clean(string $html): string
    {
        $html = preg_replace(
            '~\s*<h[1-6][^>]*>\s*SEO Details\s*</h[1-6]>(?:\s*<p>\s*<strong>\s*(?:SEO Title|Meta Description|Meta Title|Keywords?|Focus Keywords?|Slug)\s*:?\s*</strong>(?:(?!</p>).)*</p>)+~is',
            '', $html) ?? $html;

        return str_replace('href="https://www.accopakistan.com/', 'href="/', $html);
    }

    /** The seeded share picture was a stock photo; keep one that an admin chose. */
    private function sharePicture(): void
    {
        $current = (string) Setting::get('default_og_image');
        if ($current === '' || $current === 'settings/acco-og-default.jpg') {
            Storage::disk('public')->put('settings/acco-share.png', File::get(public_path('images/share.png')));
            Setting::set('default_og_image', 'settings/acco-share.png', 'seo', 'image');
            $this->line('- share picture replaced');
        }
    }

    private function lightCopies(int &$problems): int
    {
        $jobs = [];
        foreach (Media::where('disk', 'public')->where('mime_type', 'like', 'image/%')->whereIn('model_type', [
            ...array_values(self::TYPES), Page::class,
        ])->get() as $media) {
            $jobs[] = [$media->getPathRelativeToRoot(), LightImage::LARGE];
            if ($media->collection_name === 'featured_image') {
                $jobs[] = [$media->getPathRelativeToRoot(), LightImage::CARD];
            }
        }
        foreach (Setting::where('type', 'image')->whereNotNull('value')->pluck('value') as $path) {
            $jobs[] = [$path, LightImage::LARGE];
        }

        $made = 0;
        foreach ($jobs as [$path, $width]) {
            try {
                $made += (int) LightImage::make($path, $width);
            } catch (Throwable $e) {
                $problems++;
                $this->warn("- picture {$path}: ".$e->getMessage());
            }
        }

        return $made;
    }
}
