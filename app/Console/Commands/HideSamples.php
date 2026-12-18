<?php

namespace App\Console\Commands;

use App\LiveEditor\LiveEditor;
use App\LiveEditor\LiveEditorException;
use App\Models\BlogPost;
use App\Models\Client;
use App\Models\JobPosting;
use App\Models\LiveChange;
use App\Models\Project;
use App\Models\Setting;
use App\Models\TeamMember;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Hides the content that came with DemoContentSeeder. Only records that still
 * match the sample are touched, nothing is deleted, and every step is recorded
 * under Admin > Claude Changes, where it can be undone.
 */
class HideSamples extends Command
{
    protected $signature = 'site:hide-samples {--apply : Really hide them; without this it only lists them}';

    protected $description = 'Hide the sample projects, testimonials, team, clients, awards and jobs';

    private const PROJECTS = [
        'Blue Horizon Business Tower' => 'Zenith Business Park',
        'Al-Shifa Hospital Expansion' => 'Al-Shifa Healthcare Trust',
        'Meridian Business Park' => 'Continental Retail Group',
        'Northline Textile Manufacturing Plant' => 'Faisalabad Textile Mills',
        'Willowgate Residences' => 'Willowgate Properties',
        'Riverside Medical Center' => 'Riverside Healthcare Trust',
        'National Skills Institute Campus' => 'National Skills Foundation',
    ];

    private const TESTIMONIALS = [
        'Kamran Sheikh' => 'ACCO delivered Blue Horizon Tower',
        'Dr. Nadia Hussain' => 'Building a surgical wing while',
        'Omar Chaudhry' => 'As our design-build partner, ACCO',
        'Rabia Aslam' => 'The structural team designed our production floor',
        'Dr. Imran Qureshi' => 'ACCO designed a facility that respected',
        'Farhan Ali' => 'Every villa in the Willowgate',
    ];

    private const TEAM = [
        'Ahmed Khan' => 'Chief Architect',
        'Sana Malik' => 'Managing Director',
        'Bilal Raza' => 'Principal Structural Engineer',
        'Fatima Malik' => 'Director of Construction',
        'Usman Tariq' => 'Head of Interior Design',
        'Dr. Ayesha Siddiqui' => 'Healthcare Design Lead',
        'Hamza Farooq' => 'Director of Project Management',
    ];

    private const CLIENTS = [
        'Zenith Business Park', 'Al-Shifa Healthcare Trust', 'Continental Retail Group', 'Faisalabad Textile Mills',
        'Willowgate Properties', 'National Skills Foundation', 'Riverside Healthcare Trust', 'Metro Health Group',
    ];

    private const JOBS = [
        'Senior Structural Engineer' => 'ACCO Pakistan is looking for a Senior Structural Engineer',
        'Project Architect' => "We're hiring a Project Architect",
        'Healthcare Planning Consultant' => 'ACCO is seeking a Healthcare Planning Consultant',
    ];

    /** Sentences in otherwise useful articles that present a sample project as real. */
    private const SENTENCES = [
        'From our landmark projects—such as the Al-Shifa Hospital expansion—to' => 'From hospital projects to',
        'healthcare infrastructure—such as our work on the Al-Shifa Hospital expansion—<strong>' => 'healthcare infrastructure, <strong>',
        'From our landmark project deliveries—such as the acclaimed Al-Shifa Hospital expansion—to' => 'From hospital projects to',
        'On our Willowgate Residences project, we combined all three strategies — orientation, shading, and cross-ventilation — and owners have reported noticeably lower cooling costs compared to conventional homes in the same area.' => 'Combining all three strategies — orientation, shading, and cross-ventilation — works better than relying on any one of them alone.',
        'On our Meridian Business Park project, ACCO acted as design-build lead across three interconnected commercial blocks. Because the same engineers who designed the structural system also managed procurement and site sequencing, design changes during construction were resolved in days rather than the weeks a traditional tender process often requires.' => 'Because the same team that designs the structural system also manages procurement and site sequencing, design questions during construction can be settled directly, without the back-and-forth between separate firms that a traditional tender process often involves.',
        'On our Riverside Medical Center project, we designed the outpatient department with a single, legible circulation spine rather than a maze of connecting corridors, specifically to reduce the anxiety patients often feel navigating an unfamiliar healthcare facility.' => 'An outpatient department planned around a single, legible circulation spine, rather than a maze of connecting corridors, reduces the anxiety patients often feel navigating an unfamiliar healthcare facility.',
        "For taller structures like Blue Horizon Business Tower, our structural team incorporated shear walls to manage lateral loads that moment frames alone can't efficiently resist at height." => "Taller structures often need shear walls to manage lateral loads that moment frames alone can't efficiently resist at height.",
    ];

    private int $count = 0;

    private ?User $user = null;

    public function handle(LiveEditor $editor): int
    {
        $this->user = User::permission('live_editor.use')->where('is_active', true)->first();
        if (! $this->user) {
            $this->error('No active administrator found.');

            return self::FAILURE;
        }

        $hide = fn (string $type, $records, array $fields) => $records->each(fn ($record) => $this->step(
            "{$type}: ".($record->title ?? $record->name ?? $record->client_name),
            fn () => $editor->updateContent($this->user, $type, $record->id, $fields)
        ));

        $hide('project', Project::published()->get()->filter(fn ($p) => (self::PROJECTS[$p->title] ?? null) === $p->client && $p->client !== null
            || $p->slug === 'Alius-cunctatio-aeternus-praesentium'), ['status' => 'draft']);
        $hide('testimonial', Testimonial::where('is_active', true)->get()->filter(fn ($t) => isset(self::TESTIMONIALS[$t->client_name])
            && str_starts_with($t->quote, self::TESTIMONIALS[$t->client_name])), ['is_active' => false]);
        $hide('team_member', TeamMember::where('is_active', true)->get()
            ->filter(fn ($m) => isset(self::TEAM[$m->name]) && self::TEAM[$m->name] === $m->position), ['is_active' => false]);
        $hide('client', Client::where('is_active', true)->whereIn('name', self::CLIENTS)->get(), ['is_active' => false]);
        $hide('job_posting', JobPosting::open()->get()->filter(fn ($j) => isset(self::JOBS[$j->title])
            && str_starts_with((string) $j->description, self::JOBS[$j->title])), ['status' => 'closed']);
        $hide('blog_post', BlogPost::where('status', 'published')->where('slug', 'acco-pakistan-completes-al-shifa-hospital-expansion')->get(), ['status' => 'draft']);

        foreach (BlogPost::where('status', 'published')->get() as $post) {
            $content = strtr((string) $post->content, self::SENTENCES);
            if ($content !== (string) $post->content) {
                $this->step("blog_post text: {$post->title}", fn () => $editor->updateContent($this->user, 'blog_post', $post->id, ['content' => $content]));
            }
        }

        $hidden = 0;
        foreach (range(1, 6) as $i) {
            $sample = config("site-settings.awards.award{$i}_title.default");
            if ($sample && Setting::where('key', "award{$i}_title")->value('value') === $sample) {
                $this->step("award: {$sample}", fn () => $editor->updateSetting($this->user, "award{$i}_title", ''));
                $hidden++;
            }
        }
        if ($hidden === 6 && preg_match('/^12\+?$/', (string) Setting::where('key', 'awards_won')->value('value'))) {
            $this->step('statistic: 12+ awards won', fn () => $editor->updateSetting($this->user, 'awards_won', '0'));
        }

        $this->line(($this->option('apply') ? 'Hidden or edited: ' : 'Would hide or edit: ').$this->count);
        $this->line('Projects visitors see now: '.Project::published()->count());

        return self::SUCCESS;
    }

    private function step(string $label, \Closure $action): void
    {
        if ($this->option('apply')) {
            try {
                $change = $action();
                if ($change->status !== LiveChange::APPLIED) {
                    $this->warn("{$label}: {$change->status}");

                    return;
                }
            } catch (LiveEditorException $e) {
                $this->warn("{$label}: {$e->getMessage()}");

                return;
            }
        }
        $this->count++;
        $this->line('- '.$label);
    }
}
