<?php

namespace App\Providers;

use App\LiveEditor\DesignStore;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if ($path = config('live-editor.key_path')) {
            Passport::loadKeysFrom($path);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::authorizationView('oauth.authorize');
        Passport::tokensExpireIn(now()->addHours(8));
        Passport::refreshTokensExpireIn(now()->addDays(30));

        // Design edits approved on the live site take priority over the Git templates.
        $this->app->make(DesignStore::class)->registerViewPath();
    }
}
