<?php

namespace App\View\Components;

use Illuminate\View\Component;
use Illuminate\View\View;

class SiteLayout extends Component
{
    public function __construct(
        public mixed $seoable = null,
        public ?string $title = null,
        public ?string $description = null,
        public bool $noindex = false,
    ) {}

    public function render(): View
    {
        return view('layouts.site');
    }
}
