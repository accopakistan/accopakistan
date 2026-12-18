<?php

use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->dir = storage_path('framework/testing/mail-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    File::put($this->dir.'/.env', "MAIL_MAILER=log\nDB_PASSWORD=\"a\$1b\"\nMAIL_FROM_ADDRESS=\"hello@example.com\"\n");
    $this->app->useEnvironmentPath($this->dir);
    Setting::set('email', 'office@accopakistan.com');
    config(['mail.default' => 'log', 'app.url' => 'https://accopakistan.com/', 'mail.mailers.sendmail.transport' => 'array']);
});

afterEach(fn () => File::deleteDirectory($this->dir));

test('a successful test email switches real sending on', function () {
    $this->artisan('site:setup-mail')->assertSuccessful();
    $sent = Mail::mailer('sendmail')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('office@accopakistan.com')
        ->and($sent[0]->getOriginalMessage()->getFrom()[0]->getAddress())->toBe('office@accopakistan.com');
    expect(File::get($this->dir.'/.env'))->toBe("MAIL_MAILER=sendmail\nDB_PASSWORD=\"a\$1b\"\nMAIL_FROM_ADDRESS=\"office@accopakistan.com\"\nMAIL_SENDMAIL_PATH=\"/usr/sbin/sendmail -t -i\"\n");
});

test('a failed test email changes nothing', function () {
    config(['mail.mailers.sendmail.transport' => 'missing']);
    $this->artisan('site:setup-mail')->assertFailed();
    expect(File::get($this->dir.'/.env'))->toContain('MAIL_MAILER=log');
});

test('it leaves a working mail setup alone', function () {
    config(['mail.default' => 'smtp']);
    $this->artisan('site:setup-mail')->assertSuccessful();
    expect(File::get($this->dir.'/.env'))->toContain('MAIL_MAILER=log');
});
