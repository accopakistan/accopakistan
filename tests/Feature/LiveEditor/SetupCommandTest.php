<?php

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->dir = storage_path('framework/testing/setup-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    File::put($this->dir.'/.env', "APP_NAME=x\nAPP_DEBUG=true\nDB_PASSWORD=\"a#b\\1$2\"\n");
    $this->app->useEnvironmentPath($this->dir);
    Passport::loadKeysFrom($this->dir);
});

afterEach(fn () => File::deleteDirectory($this->dir));

test('setup turns debug off on a public site and changes nothing else in .env', function () {
    config(['app.debug' => true, 'app.url' => 'https://example.com']);
    $this->artisan('live-editor:setup')->expectsOutputToContain('Debug mode switched off');
    expect(File::get($this->dir.'/.env'))->toBe("APP_NAME=x\nAPP_DEBUG=false\nDB_PASSWORD=\"a#b\\1$2\"\n");
});

test('setup leaves a local site alone', function () {
    config(['app.debug' => true, 'app.url' => 'http://localhost:8000']);
    $this->artisan('live-editor:setup');
    expect(File::get($this->dir.'/.env'))->toContain('APP_DEBUG=true');
});
