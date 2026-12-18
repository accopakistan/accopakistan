<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;

/**
 * Run once after deploying the Claude connection. Safe to run again: it only
 * does what is still missing and never replaces existing signing keys.
 */
class SetupLiveEditor extends Command
{
    protected $signature = 'live-editor:setup {--check : Only report, change nothing} {--restore-cache : Put back the config cache that was removed}';

    protected $description = 'Prepare the server for the Claude live editor';

    public function handle(): int
    {
        $config = $this->laravel->getCachedConfigPath();
        $backup = storage_path('app/private/old-config-cache.php');

        if ($this->option('restore-cache')) {
            File::exists($backup) ? File::copy($backup, $config) : $this->warn('There is no saved cache.');
            $this->info('Done.');

            return self::SUCCESS;
        }

        // Hosting keeps old caches through a deploy. A cached config would hide
        // the new settings from this very process, so clear it and start again.
        if ($this->laravel->configurationIsCached() || $this->laravel->routesAreCached()) {
            if ($this->option('check')) {
                $this->warn('Old config or route cache is present. Run without --check first.');

                return self::FAILURE;
            }
            if (File::exists($config)) {
                File::copy($config, $backup);
            }
            File::delete([$config, $this->laravel->getCachedRoutesPath()]);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($config, true);
            }
            $this->info('Old caches removed. Run this command once more to finish.');

            return self::SUCCESS;
        }

        if (! $this->option('check')) {
            $this->call('view:clear');
            $this->call('migrate', ['--force' => true]);
            $this->createKeys();
            $this->turnOffDebug();
        }

        $admins = User::permission('live_editor.use')->where('is_active', true)->count();
        $checks = [
            'PHP '.PHP_VERSION => true,
            'Laravel '.app()->version() => true,
            'Signing keys readable' => is_readable(Passport::keyPath('oauth-private.key')) && is_readable(Passport::keyPath('oauth-public.key')),
            'Signing keys outside the web folder' => ! str_starts_with((string) realpath(Passport::keyPath('oauth-private.key')), base_path()),
            'Claude address /mcp is on' => collect(Route::getRoutes()->getRoutes())->contains(fn ($route) => $route->uri() === 'mcp'),
            'Site address is https ('.config('app.url').')' => str_starts_with((string) config('app.url'), 'https://'),
            'Debug mode is off' => ! config('app.debug'),
            "Accounts that may connect: {$admins}" => $admins > 0,
            'Design folder writable' => is_writable(storage_path('app/private')),
        ];

        foreach ($checks as $label => $passed) {
            $this->line(($passed ? 'OK    ' : 'CHECK ').$label);
        }

        // The database answered with the fresh config, so the saved copy of the
        // old one, which contains passwords, is no longer needed.
        if (! $this->option('check')) {
            File::delete($backup);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }

    /** Error pages of a public site must not show code, queries or settings. */
    private function turnOffDebug(): void
    {
        $file = $this->laravel->environmentFilePath();

        if (! config('app.debug') || ! str_starts_with((string) config('app.url'), 'https://') || ! is_writable($file)) {
            return;
        }

        $updated = preg_replace('/^APP_DEBUG=.*$/m', 'APP_DEBUG=false', File::get($file), 1, $count);
        if ($count === 1) {
            File::replace($file, $updated);
            config(['app.debug' => false]);
            $this->info('Debug mode switched off in .env.');
        }
    }

    private function createKeys(): void
    {
        $private = Passport::keyPath('oauth-private.key');

        if (File::exists($private)) {
            return;
        }

        File::ensureDirectoryExists(dirname($private), 0700);
        $this->callSilently('passport:keys');
        $this->info('Signing keys created.');
    }
}
