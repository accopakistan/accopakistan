<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Switches the site from writing emails to the log to really sending them,
 * through the hosting's own mail system, so no mailbox password is needed.
 */
class SetupMail extends Command
{
    protected $signature = 'site:setup-mail';

    protected $description = 'Send a test email and, if that works, turn on real email sending';

    private const SENDMAIL = '/usr/sbin/sendmail -t -i';

    public function handle(): int
    {
        $to = Setting::get('email');
        $host = preg_replace('/^www\./', '', (string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if (! $to || ! $host || $host === 'localhost') {
            $this->error('A website email setting and a public APP_URL are needed.');

            return self::FAILURE;
        }
        if (config('mail.default') !== 'log') {
            $this->info('Email is already set to "'.config('mail.default').'". Nothing was changed.');

            return self::SUCCESS;
        }

        // The sender must be on the site's own domain, or mail lands in spam.
        $from = str_ends_with(strtolower($to), '@'.$host) ? $to : 'noreply@'.$host;
        config([
            'mail.default' => 'sendmail',
            'mail.mailers.sendmail.path' => self::SENDMAIL,
            'mail.from.address' => $from,
        ]);

        try {
            Mail::purge();
            Mail::raw("This is a test from your website.\n\nEmail sending now works. Messages from the contact form will arrive at this address.", function ($message) use ($to) {
                $message->to($to)->subject('Website email test');
            });
        } catch (Throwable $e) {
            $this->error('The test email could not be sent, so nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->writeEnv([
            'MAIL_MAILER' => 'sendmail',
            'MAIL_SENDMAIL_PATH' => '"'.self::SENDMAIL.'"',
            'MAIL_FROM_ADDRESS' => '"'.$from.'"',
        ]);

        $this->info('Test email handed over and real sending switched on.');
        $this->line('Leads never emailed, still marked new in the admin panel: '.Lead::where('status', 'new')->count());
        $this->line('Old emails waiting in the queue: '.DB::table('jobs')->count());

        return self::SUCCESS;
    }

    private function writeEnv(array $values): void
    {
        $file = $this->laravel->environmentFilePath();
        $env = File::get($file);

        foreach ($values as $key => $value) {
            $env = preg_match("/^{$key}=/m", $env)
                ? preg_replace_callback("/^{$key}=.*$/m", fn () => "{$key}={$value}", $env, 1)
                : rtrim($env)."\n{$key}={$value}\n";
        }

        File::replace($file, $env);
    }
}
