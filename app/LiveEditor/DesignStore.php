<?php

namespace App\LiveEditor;

use App\Models\BlogPost;
use App\Models\JobPosting;
use App\Models\Page;
use App\Models\Project;
use App\Models\Service;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Throwable;

/**
 * Custom CSS and template overrides. They are stored outside Git, so a deploy
 * never overwrites them, and the Git version is always there to fall back to.
 */
class DesignStore
{
    public const MAX_CSS = 60000;

    public function registerViewPath(): void
    {
        $finder = View::getFinder();

        if (config('live-editor.design_enabled') && File::isDirectory($this->viewPath())
            && ! in_array($this->viewPath(), $finder->getPaths(), true)) {
            $finder->prependLocation($this->viewPath());
        }
    }

    public function css(): string
    {
        $file = config('live-editor.design_path').'/custom.css';

        return File::exists($file) ? File::get($file) : '';
    }

    /** CSS to print on the page: a preview if one is being rendered, else the live version. */
    public function cssForPage(): string
    {
        if (app()->bound('live-editor.preview-css')) {
            return app('live-editor.preview-css');
        }

        return config('live-editor.design_enabled') ? $this->css() : '';
    }

    public function writeCss(string $css): void
    {
        File::ensureDirectoryExists(config('live-editor.design_path'));
        File::put(config('live-editor.design_path').'/custom.css', $css, true);
    }

    public function checkCss(string $css): void
    {
        if (strlen($css) > self::MAX_CSS) {
            throw new LiveEditorException('Custom CSS is limited to '.self::MAX_CSS.' characters. Larger redesigns belong in the Git source.');
        }

        // Decode escapes and drop comments first, so "\75rl(" cannot hide a url().
        $plain = preg_replace_callback('/\\\\([0-9a-f]{1,6})\s?/i', fn ($m) => mb_chr((int) hexdec($m[1])) ?: '', $css);
        $plain = preg_replace('~/\*.*?\*/~s', '', $plain);

        if (str_contains($css, '<') || str_contains($plain, '<')) {
            throw new LiveEditorException('CSS may not contain "<".');
        }
        if (preg_match('~@import|@charset|expression\s*\(|javascript:|-moz-binding|behavior\s*:~i', $plain)) {
            throw new LiveEditorException('CSS may not use @import, expression() or scripts.');
        }
        if (preg_match('~(?:url|src)\(\s*["\']?\s*(?!/(?!/)|data:image/(?:png|jpeg|webp|gif)|#)[^\s"\']~i', $plain)
            || preg_match('~["\']\s*(?:https?:)?//~i', $plain)) {
            throw new LiveEditorException('CSS may only load files from this site, using paths that start with a single "/".');
        }
        if (substr_count($plain, '{') !== substr_count($plain, '}')) {
            throw new LiveEditorException('The CSS has unbalanced { } braces.');
        }
    }

    public function templateNames(): array
    {
        return config('live-editor.templates');
    }

    public function gitTemplate(string $name): string
    {
        $this->assertAllowed($name);

        return File::get(resource_path("views/{$name}.blade.php"));
    }

    public function override(string $name): ?string
    {
        $this->assertAllowed($name);
        $file = $this->viewPath()."/{$name}.blade.php";

        return File::exists($file) ? File::get($file) : null;
    }

    public function template(string $name): string
    {
        return $this->override($name) ?? $this->gitTemplate($name);
    }

    /** True when Git has changed the template since the live override was made. */
    public function isStale(string $name): bool
    {
        $base = $this->viewPath()."/{$name}.base";

        return $this->override($name) !== null && File::exists($base)
            && trim(File::get($base)) !== sha1($this->gitTemplate($name));
    }

    public function writeTemplate(string $name, ?string $source): void
    {
        $this->assertAllowed($name);
        $file = $this->viewPath()."/{$name}.blade.php";
        $base = $this->viewPath()."/{$name}.base";

        if ($source === null) {
            File::delete([$file, $base]);
        } else {
            File::ensureDirectoryExists(dirname($file));
            File::put($file, $source, true);
            File::put($base, sha1($this->gitTemplate($name)), true);
        }

        // Drop the compiled copy, including the one PHP keeps in memory.
        $compiled = Blade::getCompiledPath($file);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($compiled, true);
        }
        File::delete($compiled);

        $this->registerViewPath();
        View::flushFinderCache();
    }

    /**
     * Claude may rearrange and restyle a template, but may not introduce PHP.
     * Every piece of PHP the new version compiles to must already exist in one
     * of this site's own public templates. Translated text is the one exception.
     */
    public function checkTemplate(string $name, string $source): void
    {
        $this->assertAllowed($name);

        if (strlen($source) > 200000) {
            throw new LiveEditorException('The template is too large.');
        }

        $allowed = [];
        $markup = [];
        foreach ($this->templateNames() as $template) {
            $original = $this->gitTemplate($template);
            $allowed += array_flip($this->phpSegments($original));
            $markup = array_merge($markup, $this->activeMarkup($original));
        }

        foreach ($this->phpSegments($source) as $segment) {
            if (! isset($allowed[$segment])) {
                throw new LiveEditorException('This edit adds new PHP or Blade code, which is not allowed here: '.Str::limit($segment, 200).' Reuse code that already exists in the site templates, or make the change through Git.');
            }
        }

        if ($new = array_diff($this->activeMarkup($source), $markup)) {
            throw new LiveEditorException('This edit adds a script, embed or event handler, which is not allowed here: '.Str::limit((string) reset($new), 200));
        }
    }

    private function phpSegments(string $source): array
    {
        try {
            $tokens = token_get_all(Blade::compileString($source), TOKEN_PARSE);
        } catch (Throwable $e) {
            throw new LiveEditorException('The template has a syntax error: '.$e->getMessage());
        }

        $segments = [];
        $current = null;

        foreach ($tokens as $i => $token) {
            [$id, $text] = is_array($token) ? $token : [null, $token];

            if ($id === T_OPEN_TAG || $id === T_OPEN_TAG_WITH_ECHO) {
                $current = $id === T_OPEN_TAG ? '' : 'echo ';
            } elseif ($id === T_CLOSE_TAG) {
                $segments[] = trim((string) $current);
                $current = null;
            } elseif ($current !== null && ! in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                if ($id === T_CONSTANT_ENCAPSED_STRING && $this->isTranslation($tokens, $i)) {
                    $text = "'TEXT'";
                }
                $current .= $text.' ';
            }
        }

        if ($current !== null) {
            $segments[] = trim($current);
        }

        return array_values(array_unique(array_filter($segments, fn ($s) => $s !== '')));
    }

    /** Matches exactly  __('some text'  as a plain function call. */
    private function isTranslation(array $tokens, int $i): bool
    {
        $code = fn (int $n) => is_array($tokens[$n] ?? null) ? $tokens[$n][1] : ($tokens[$n] ?? '');
        $before = is_array($tokens[$i - 3] ?? null) ? $tokens[$i - 3][0] : null;

        return $code($i - 1) === '(' && $code($i - 2) === '__'
            && ! in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NS_SEPARATOR, T_FUNCTION], true)
            && in_array($code($i + 1), [')', ','], true);
    }

    private function activeMarkup(string $source): array
    {
        preg_match_all(
            '~<\s*script\b.*?(?:<\s*/\s*script\s*>|$)'
            .'|<\s*(?:iframe|object|embed|applet|base|meta|link)\b[^>]*>?'
            .'|[\s"\'/]on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)'
            .'|(?:javascript|vbscript)\s*:[^"\'\s>]*~is',
            html_entity_decode($source),
            $matches
        );

        return array_map('trim', $matches[0]);
    }

    /**
     * Render the affected pages with a candidate change, without publishing it.
     * Returns the HTML of the first page, or throws if any page breaks.
     */
    public function preview(?string $name, ?string $source, ?string $css = null): string
    {
        $finder = View::getFinder();
        $paths = $finder->getPaths();
        $candidate = config('live-editor.design_path').'/preview/'.Str::random(16);
        $html = null;

        try {
            if ($name !== null) {
                $this->assertAllowed($name);
                File::ensureDirectoryExists(dirname("{$candidate}/{$name}"));
                File::put("{$candidate}/{$name}.blade.php", $source);
                $finder->prependLocation($candidate);
            }
            View::flushFinderCache();

            // Forms expect this; a request from Claude has no browser session to provide it.
            if (! View::shared('errors')) {
                View::share('errors', new ViewErrorBag);
            }
            if ($css !== null) {
                app()->instance('live-editor.preview-css', $css);
            }

            foreach ($this->pagesUsing($name) as $render) {
                $page = $render();
                $html ??= $page;
            }
        } catch (LiveEditorException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Leave out the "(View: /path/on/server)" part of the message.
            $message = preg_replace('~\s*\(View: [^)]*\)~', '', $e->getMessage());
            throw new LiveEditorException('The page breaks with this change: '.Str::limit($message, 400));
        } finally {
            foreach (File::isDirectory($candidate) ? File::allFiles($candidate) : [] as $file) {
                File::delete(Blade::getCompiledPath($candidate.'/'.str_replace('\\', '/', $file->getRelativePathname())));
            }
            File::deleteDirectory($candidate);
            $finder->setPaths($paths);
            View::flushFinderCache();
            app()->forgetInstance('live-editor.preview-css');
        }

        return $html ?? '';
    }

    private function pagesUsing(?string $name): array
    {
        $call = fn (string $controller, string $method, array $args = []): Closure => fn () => app()->call([app("App\\Http\\Controllers\\{$controller}"), $method], $args)->render();
        $with = fn ($record, Closure $make) => $record ? $make($record) : null;
        $request = ['request' => Request::create('/')];

        $pages = [
            'site/home' => $call('HomeController', '__invoke'),
            'site/about' => $call('SiteController', 'about'),
            'site/privacy' => $call('SiteController', 'privacy'),
            'site/terms' => $call('SiteController', 'terms'),
            'site/contact' => $call('ContactController', 'show'),
            'site/faqs' => $call('FaqController', 'index'),
            'site/services/index' => $call('ServiceController', 'index'),
            'site/projects/index' => $call('ProjectController', 'index', $request),
            'site/blog/index' => $call('BlogController', 'index', $request),
            'site/careers/index' => $call('CareerController', 'index'),
            'site/services/show' => $with(Service::published()->first(), fn ($r) => $call('ServiceController', 'show', ['service' => $r])),
            'site/projects/show' => $with(Project::published()->first(), fn ($r) => $call('ProjectController', 'show', ['project' => $r])),
            'site/blog/show' => $with(BlogPost::published()->first(), fn ($r) => $call('BlogController', 'show', ['post' => $r])),
            'site/careers/show' => $with(JobPosting::open()->first(), fn ($r) => $call('CareerController', 'show', ['jobPosting' => $r])),
            'site/page' => $with(Page::published()->first(), fn ($r) => $call('PageController', 'show', ['page' => $r])),
        ];

        return array_filter(match (true) {
            $name === null => [$pages['site/home']],
            $name === 'site/partials/contact-form' => [$pages['site/contact'], $pages['site/home']],
            isset($pages[$name]) => [$pages[$name]],
            array_key_exists($name, $pages) => throw new LiveEditorException("There is no published record to test {$name} with. Publish one first."),
            // The header, footer and banner appear everywhere, so test every page.
            default => $pages,
        });
    }

    private function viewPath(): string
    {
        return config('live-editor.design_path').'/views';
    }

    private function assertAllowed(string $name): void
    {
        if (! in_array($name, $this->templateNames(), true)) {
            throw new LiveEditorException("The template \"{$name}\" cannot be edited here. Use list_templates to see which can.");
        }
    }
}
