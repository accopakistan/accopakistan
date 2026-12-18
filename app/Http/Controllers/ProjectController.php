<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\Service;
use App\Support\PageSeo;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    public function index(Request $request): View
    {
        $projects = Project::published()
            ->when($request->filled('category'), fn ($q) => $q->whereHas('category', fn ($c) => $c->where('slug', $request->string('category'))))
            ->with('category')
            ->newestFirst()
            ->paginate(9)
            ->withQueryString();

        return view('site.projects.index', [
            'projects' => $projects,
            'categories' => PageSeo::categories(),
            'activeCategory' => ProjectCategory::firstWhere('slug', (string) $request->query('category')),
        ]);
    }

    public function show(Project $project): View
    {
        abort_unless($project->status === 'published', 404);

        $project->load('seo', 'category');

        return view('site.projects.show', [
            'project' => $project,
            'relatedProjects' => Project::published()->where('id', '!=', $project->id)
                ->orderByRaw('project_category_id = ? desc', [$project->project_category_id ?? 0])
                ->inRandomOrder()->limit(3)->get(),
            'serviceLinks' => $this->serviceLinks($project->services_involved ?? []),
        ]);
    }

    /** Which service page each listed service belongs to; every page is linked once. */
    private function serviceLinks(array $names): array
    {
        $published = Service::published()->pluck('slug', 'title');
        $topics = [
            'Interior' => 'interior-design',
            'Structural|MEP' => 'structural-mep-engineering',
            'Hospital|Healthcare|Clinical|Operation Theatre|OT Complex' => 'healthcare-facility-design',
            'Architect' => 'architectural-design',
        ];
        $links = [];

        foreach ($names as $name) {
            $slug = $published[$name] ?? null;
            foreach ($slug ? [] : $topics as $words => $page) {
                if (preg_match("/{$words}/i", (string) $name) && $published->contains($page)) {
                    $slug = $page;
                    break;
                }
            }
            if ($slug && ! in_array($slug, $links, true)) {
                $links[$name] = $slug;
            }
        }

        return $links;
    }
}
