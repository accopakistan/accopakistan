<?php

namespace App\Console\Commands;

use App\LiveEditor\LiveEditor;
use App\LiveEditor\LiveEditorException;
use App\Models\BlogPost;
use App\Models\Client;
use App\Models\Faq;
use App\Models\JobPosting;
use App\Models\LiveChange;
use App\Models\Project;
use App\Models\SeoMeta;
use App\Models\Service;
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

    protected $description = 'Hide sample content, reword sample claims and repair localhost links';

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

    /** Sentences in otherwise useful text that present a sample project as real. */
    private const SENTENCES = [
        'Our architects have designed everything from single private residences to multi-building commercial campuses exceeding PKR 3 billion in value, and we scope' => 'Our architects work on projects of every size, and we scope',
        'This integrated approach has let us deliver complex structures &mdash; including a 14-storey column-free office tower and multiple healthcare facilities with specialist medical gas systems &mdash; without the change-order chaos that typically comes' => 'This integrated approach lets us handle complex structures, including healthcare facilities with specialist medical gas systems, without the change-order chaos that typically comes',
        'We manage upward of 40 subcontractors on our larger projects, coordinated' => 'On larger projects we manage all subcontractors ourselves, coordinated',
        'is what has let us deliver projects like a 14-storey office tower on a 22-month program and a live hospital expansion without disrupting patient care &mdash; see the full stories on our' => 'keeps the finished building true to the design &mdash; see our work on our',
        'but our larger commercial projects have involved coordinating over 40 subcontractors across structure, facade, and MEP fit-out under a single point of accountability.' => 'but on larger projects we coordinate all subcontractors across structure, facade, and MEP fit-out under a single point of accountability.',
        'renovation engagements, having coordinated projects including a phased hospital expansion delivered without disrupting patient care, building a realistic' => 'renovation engagements, building a realistic',
        'team has direct experience delivering major hospital expansions without disrupting patient care, including a surgical wing and isolation ward expansion delivered in phases over an operating hospital campus &mdash; see the full story on our' => 'team plans hospital expansions in phases, so that patient care can continue throughout &mdash; see our healthcare work on our',
        'and we have delivered projects ranging from a 120-bed hospital expansion to a new-build community medical center &mdash; both visible on our' => 'and you can see our hospital and clinic projects on our',
        'For one recent textile manufacturing client, this meant engineering the structural column grid specifically around the weaving machine layout rather than a standard industrial column spacing &mdash; ensuring the structure supported the process, not the other way around.' => 'In a textile plant, for example, this means engineering the structural column grid around the weaving machine layout rather than a standard industrial column spacing &mdash; so the structure supports the process, not the other way around.',
        'has delivered facilities like a textile manufacturing plant engineered around specific weaving machine layouts, visible on our' => 'means the building is engineered around the equipment it will hold. You can see our work on our',
        'Our project portfolio ranges from single-villa residential projects to multi-building commercial campuses exceeding PKR 3 billion in value.' => 'We take on projects of every size, from a single clinic or villa to a complete hospital.',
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

        $texts = [
            ['blog_post', BlogPost::where('status', 'published')->get(), ['content']],
            ['service', Service::published()->get(), ['content', 'faqs']],
            ['project', Project::published()->get(), ['content']],
            ['faq', Faq::where('is_active', true)->get(), ['answer']],
        ];
        foreach ($texts as [$type, $records, $fields]) {
            foreach ($records as $record) {
                $changed = collect($fields)
                    ->mapWithKeys(fn ($field) => [$field => $this->clean($record->{$field})])
                    ->filter(fn ($value, $field) => $value !== $record->{$field});
                if ($changed->isNotEmpty()) {
                    $this->step("{$type} text: ".($record->title ?? $record->question), fn () => $editor->updateContent($this->user, $type, $record->id, $changed->all()));
                }
            }
        }

        // Structured data for search engines: only the address is corrected.
        foreach (SeoMeta::whereNotNull('schema_json')->get() as $seo) {
            $schema = $this->clean($seo->schema_json, rtrim((string) config('app.url'), '/'));
            if ($schema !== $seo->schema_json) {
                $this->count++;
                $this->line("- search data address: {$seo->title}");
                if ($this->option('apply')) {
                    $seo->update(['schema_json' => $schema]);
                }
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

    /** Reword sample claims and repair links that were saved on a developer's computer. */
    private function clean(mixed $value, string $base = ''): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->clean($item, $base), $value);
        }
        if (! is_string($value)) {
            return $value;
        }
        $value = strtr($value, self::SENTENCES);

        return preg_replace_callback(
            '~http://localhost(?::\d+)?(?:/ACCOPakistan/public)?(?=(/[^\s"\'<]*)?)~i',
            fn ($m) => $base !== '' || isset($m[1]) ? $base : '/',
            $value
        );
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
