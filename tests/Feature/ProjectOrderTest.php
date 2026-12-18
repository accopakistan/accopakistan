<?php

use App\Models\Project;

test('projects are listed from newest to oldest, undated last', function () {
    foreach (['Old' => '2022-01-12', 'Undated' => null, 'Newest' => '2026-10-03', 'Middle' => '2025-03-03'] as $title => $date) {
        Project::create(['title' => "{$title} Hospital", 'slug' => strtolower($title), 'status' => 'published', 'completion_date' => $date]);
    }
    $expected = ['Newest Hospital', 'Middle Hospital', 'Old Hospital', 'Undated Hospital'];

    expect($this->get('/projects')->assertOk()->viewData('projects')->pluck('title')->all())->toBe($expected);
    expect($this->get('/')->assertOk()->viewData('featuredProjects')->pluck('title')->all())->toBe($expected);
});
