<?php

namespace App\Console\Commands;

use App\LiveEditor\LiveEditor;
use App\LiveEditor\LiveEditorException;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Copies the portfolio of acco.com.pk that this site did not have yet. Safe to
 * run again: existing projects are skipped and only missing images are fetched.
 * Each project can be undone under Admin > Claude Changes.
 */
class ImportAccoComPkProjects extends Command
{
    protected $signature = 'site:import-projects {--apply : Really import; without this it only lists them}';

    protected $description = 'Import the projects of acco.com.pk with their images';

    public function handle(LiveEditor $editor): int
    {
        $user = User::permission('live_editor.use')->where('is_active', true)->first();
        if (! $user) {
            $this->error('No active administrator found.');

            return self::FAILURE;
        }

        auth()->setUser($user);
        $categories = ProjectCategory::pluck('id', 'slug');
        $added = $images = $failed = 0;

        // Oldest first, so that newer projects get a higher order number.
        foreach (File::json(database_path('data/acco-com-pk-projects.json')) as $item) {
            $project = Project::withTrashed()->firstWhere('slug', $item['slug']);

            if ($project?->trashed()) {
                $this->line("- skipped, was deleted here: {$item['title']}");

                continue;
            }
            if (! $this->option('apply')) {
                $this->line('- '.($project ? 'exists: ' : 'new: ').$item['title']);

                continue;
            }

            try {
                if (! $project) {
                    $fields = Arr::only($item, ['title', 'slug', 'client', 'location', 'area', 'scope', 'features', 'services_involved', 'excerpt', 'content']);
                    $change = $editor->createContent($user, 'project', [
                        ...array_filter($fields, fn ($value) => $value !== null),
                        'project_category_id' => $categories[$item['category']] ?? null,
                        'status' => 'published',
                    ]);
                    $change = $editor->approve($change, $user);
                    $project = Project::findOrFail($change->after['id']);
                    $project->saveSeo(['title' => $item['title'].' | ACCO Pakistan', 'description' => $item['excerpt']]);
                    $added++;
                    $this->line("- added: {$item['title']}");
                }

                if (! $project->getFirstMedia('featured_image')) {
                    $this->attach($project, $item['image'], 'featured_image', $item['slug']);
                    $images++;
                }
                if ($project->getMedia('gallery')->isEmpty()) {
                    foreach ($item['gallery'] as $n => $url) {
                        $this->attach($project, $url, 'gallery', $item['slug'].'-'.($n + 2));
                        $images++;
                    }
                }
            } catch (Throwable $e) {
                if (! $e instanceof LiveEditorException) {
                    report($e);
                }
                $failed++;
                $this->warn("- problem with {$item['title']}: ".$e->getMessage());
            }
        }

        $this->line("Added: {$added}, images: {$images}, problems: {$failed}");
        $this->line('Projects visitors see now: '.Project::published()->count());

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** The originals are PNGs of over 2 MB; a JPEG looks the same at a tenth of that. */
    private function attach(Project $project, string $url, string $collection, string $name): void
    {
        $data = Http::timeout(60)->retry(3, 1000)->get($url)->throw()->body();
        $image = @imagecreatefromstring($data);
        if (! $image) {
            throw new LiveEditorException("No usable image at {$url}");
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, 1600 / max($width, $height));
        $canvas = imagecreatetruecolor((int) round($width * $scale), (int) round($height * $scale));
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);

        ob_start();
        imagejpeg($canvas, null, 84);
        $project->addMediaFromString(ob_get_clean())->usingFileName("{$name}.jpg")->toMediaCollection($collection);
    }
}
