<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\SitemapBuilder;
use Illuminate\Contracts\View\View;

class SeoToolsController extends Controller
{
    public function index(SitemapBuilder $sitemap): View
    {
        return view('admin.seo.index', ['sitemapUrlCount' => count($sitemap->build()->getTags())]);
    }
}
